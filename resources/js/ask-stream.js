const INITIAL_RECONNECT_DELAY_MS = 1000;
const MAX_RECONNECT_DELAY_MS = 30_000;

export default function createAskStream() {
    return {
        conversationId: null,
        pendingMessageId: null,
        serverSequence: 0,
        lastAppliedSequence: 0,
        highestSeenSequence: 0,
        streamedChunks: [],
        streamedText: '',
        decidedPermissions: {},
        pendingDecisionIds: {},
        socketConnected: false,
        subscribedChannel: null,
        refreshInFlight: false,
        refreshQueued: false,
        reconnectTimer: null,
        reconnectAttempt: 0,
        isDestroyed: false,
        stopConnectionListener: null,
        attributeObserver: null,

        init() {
            this.isDestroyed = false;
            this.syncFromDom();
            this.observeDomState();
            this.setupEcho();
        },

        destroy() {
            this.isDestroyed = true;
            this.clearReconnectTimer();
            this.attributeObserver?.disconnect();
            this.attributeObserver = null;
            this.stopConnectionListener?.();
            this.stopConnectionListener = null;
            this.leaveChannel();
        },

        observeDomState() {
            this.attributeObserver = new MutationObserver(() => {
                this.syncFromDom();
            });

            this.attributeObserver.observe(this.$el, {
                attributes: true,
                attributeFilter: [
                    'data-conversation-id',
                    'data-pending-message-id',
                    'data-pending-sequence',
                ],
            });
        },

        syncFromDom() {
            const nextConversationId = this.parseOptionalInt(this.$el.dataset.conversationId);
            const nextPendingMessageId = this.parseOptionalInt(this.$el.dataset.pendingMessageId);
            const nextServerSequence = Math.max(0, this.parseOptionalInt(this.$el.dataset.pendingSequence) ?? 0);

            const conversationChanged = nextConversationId !== this.conversationId;
            const messageChanged = nextPendingMessageId !== this.pendingMessageId;

            this.conversationId = nextConversationId;
            this.pendingMessageId = nextPendingMessageId;
            this.serverSequence = nextServerSequence;

            if (conversationChanged || messageChanged) {
                this.resetStreamBuffer(nextServerSequence);
            } else {
                this.reconcileWithServerSequence(nextServerSequence);
            }

            this.syncSubscription();
        },

        parseOptionalInt(value) {
            if (value === undefined || value === null || value === '') {
                return null;
            }

            const parsed = Number.parseInt(value, 10);

            return Number.isNaN(parsed) ? null : parsed;
        },

        resetStreamBuffer(serverSequence) {
            this.lastAppliedSequence = serverSequence;
            this.highestSeenSequence = serverSequence;
            this.streamedChunks = [];
            this.streamedText = '';
            this.decidedPermissions = {};
            this.pendingDecisionIds = {};
        },

        reconcileWithServerSequence(serverSequence) {
            if (serverSequence > this.lastAppliedSequence) {
                this.lastAppliedSequence = serverSequence;
            }

            if (serverSequence > this.highestSeenSequence) {
                this.highestSeenSequence = serverSequence;
            }

            this.streamedChunks = this.streamedChunks.filter(
                (chunk) => chunk.sequence > serverSequence,
            );
            this.streamedText = this.streamedChunks
                .map((chunk) => chunk.text)
                .join('');
        },

        setupEcho() {
            const echo = window.Echo;

            if (! echo) {
                this.socketConnected = false;

                return;
            }

            const applyStatus = (status) => {
                const rawState = echo.connector?.pusher?.connection?.state;
                const connected = status === 'connected';
                const becameConnected = connected && ! this.socketConnected;
                const shouldReconnect =
                    rawState === 'unavailable'
                    || rawState === 'failed'
                    || status === 'failed';

                this.socketConnected = connected;

                if (connected) {
                    this.clearReconnectTimer();
                    this.reconnectAttempt = 0;
                } else if (shouldReconnect) {
                    this.scheduleReconnect();
                }

                const needsLivewireSync = Boolean(this.$wire.echoConnected) !== connected;

                if (needsLivewireSync) {
                    this.$wire.set('echoConnected', connected);
                }

                this.syncSubscription();

                if (becameConnected && ! needsLivewireSync && this.pendingMessageId !== null) {
                    this.refreshFromServer();
                }
            };

            if (typeof echo.connector?.onConnectionChange === 'function') {
                this.stopConnectionListener = echo.connector.onConnectionChange(applyStatus);
            }

            const initialStatus = typeof echo.connectionStatus === 'function'
                ? echo.connectionStatus()
                : 'disconnected';

            applyStatus(initialStatus);
        },

        clearReconnectTimer() {
            if (this.reconnectTimer !== null) {
                clearTimeout(this.reconnectTimer);
                this.reconnectTimer = null;
            }
        },

        scheduleReconnect() {
            if (this.isDestroyed || this.reconnectTimer !== null) {
                return;
            }

            const pusher = window.Echo?.connector?.pusher;

            if (! pusher || typeof pusher.connect !== 'function') {
                return;
            }

            const delayMs = Math.min(
                INITIAL_RECONNECT_DELAY_MS * (2 ** this.reconnectAttempt),
                MAX_RECONNECT_DELAY_MS,
            );
            this.reconnectAttempt += 1;

            this.reconnectTimer = setTimeout(() => {
                this.reconnectTimer = null;
                this.attemptReconnect();
            }, delayMs);
        },

        attemptReconnect() {
            if (this.isDestroyed) {
                return;
            }

            const pusher = window.Echo?.connector?.pusher;

            if (! pusher || typeof pusher.connect !== 'function') {
                return;
            }

            const state = pusher.connection?.state;

            if (state === 'connected' || state === 'connecting') {
                return;
            }

            if (state !== 'disconnected' && typeof pusher.disconnect === 'function') {
                pusher.disconnect();
            }

            pusher.connect();
        },

        syncSubscription() {
            const echo = window.Echo;
            const targetChannel =
                echo && this.socketConnected && this.conversationId !== null && this.pendingMessageId !== null
                    ? `conversation.${this.conversationId}`
                    : null;

            if (this.subscribedChannel === targetChannel) {
                return;
            }

            this.leaveChannel();

            if (targetChannel === null) {
                return;
            }

            this.subscribedChannel = targetChannel;
            echo.private(targetChannel)
                .listen('.ask.chunks.appended', (payload) => {
                    this.handleChunkEvent(payload);
                })
                .listen('.ask.permission.created', (payload) => {
                    this.handlePermissionCreatedEvent(payload);
                })
                .listen('.ask.permission.decided', (payload) => {
                    this.handlePermissionDecidedEvent(payload);
                });
        },

        leaveChannel() {
            if (this.subscribedChannel === null) {
                return;
            }

            window.Echo?.leave(this.subscribedChannel);
            this.subscribedChannel = null;
        },

        isEventForActivePendingMessage(payload) {
            if (! payload || typeof payload !== 'object') {
                return false;
            }

            const conversationId = Number(payload.conversationId);
            const messageId = Number(payload.messageId);

            return Number.isInteger(conversationId)
                && Number.isInteger(messageId)
                && conversationId === this.conversationId
                && this.pendingMessageId !== null
                && messageId === this.pendingMessageId;
        },

        handleChunkEvent(payload) {
            if (! this.isEventForActivePendingMessage(payload)) {
                return;
            }

            const sequence = Number(payload.sequence);
            const text = typeof payload.text === 'string' ? payload.text : '';

            if (! Number.isInteger(sequence) || sequence < 1) {
                return;
            }

            if (sequence <= this.lastAppliedSequence) {
                return;
            }

            if (sequence > this.lastAppliedSequence + 1) {
                this.highestSeenSequence = Math.max(this.highestSeenSequence, sequence);
                this.refreshFromServer();

                return;
            }

            this.lastAppliedSequence = sequence;
            this.highestSeenSequence = Math.max(this.highestSeenSequence, sequence);
            this.streamedChunks.push({ sequence, text });
            this.streamedText += text;
        },

        handlePermissionCreatedEvent(payload) {
            if (! this.isEventForActivePendingMessage(payload)) {
                return;
            }

            const permissionId = Number(payload.permissionId);

            if (! Number.isInteger(permissionId) || permissionId < 1) {
                return;
            }

            this.refreshFromServer();
        },

        handlePermissionDecidedEvent(payload) {
            if (! this.isEventForActivePendingMessage(payload)) {
                return;
            }

            const permissionId = Number(payload.permissionId);
            const status = typeof payload.status === 'string' ? payload.status : '';

            if (! Number.isInteger(permissionId) || permissionId < 1 || status === '') {
                return;
            }

            this.decidedPermissions = {
                ...this.decidedPermissions,
                [permissionId]: status,
            };

            this.refreshFromServer();
        },

        decidedPermissionStatus(permissionId) {
            return this.decidedPermissions[permissionId] ?? null;
        },

        isPermissionDecided(permissionId) {
            return this.decidedPermissionStatus(permissionId) !== null;
        },

        isPermissionLocked(permissionId) {
            return this.isPermissionDecided(permissionId) || Boolean(this.pendingDecisionIds[permissionId]);
        },

        async submitPermissionDecision(permissionId, approve) {
            if (this.isPermissionLocked(permissionId)) {
                return;
            }

            this.pendingDecisionIds = {
                ...this.pendingDecisionIds,
                [permissionId]: true,
            };

            try {
                if (approve) {
                    await this.$wire.approvePermission(permissionId);
                } else {
                    await this.$wire.denyPermission(permissionId);
                }
            } finally {
                const { [permissionId]: _, ...remaining } = this.pendingDecisionIds;
                this.pendingDecisionIds = remaining;
            }
        },

        async refreshFromServer() {
            if (this.refreshInFlight) {
                this.refreshQueued = true;

                return;
            }

            this.refreshInFlight = true;
            this.refreshQueued = false;

            try {
                await this.$wire.$refresh();
            } finally {
                this.refreshInFlight = false;
            }

            if (this.pendingMessageId !== null && (this.refreshQueued || this.highestSeenSequence > this.lastAppliedSequence)) {
                this.refreshQueued = false;
                await this.refreshFromServer();
            }
        },
    };
}
