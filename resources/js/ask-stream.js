const INITIAL_RECONNECT_DELAY_MS = 1000;
const MAX_RECONNECT_DELAY_MS = 30_000;

export default function createAskStream() {
    return {
        conversationId: null,
        pendingMessageIds: [],
        messageStreams: {},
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
                    'data-pending-message-ids',
                    'data-pending-sequences',
                ],
            });
        },

        syncFromDom() {
            const nextConversationId = this.parseOptionalInt(this.$el.dataset.conversationId);
            const nextPendingIds = this.parseIdList(this.$el.dataset.pendingMessageIds);
            const nextServerSequences = this.parseSequenceMap(this.$el.dataset.pendingSequences);
            const conversationChanged = nextConversationId !== this.conversationId;

            this.conversationId = nextConversationId;
            this.pendingMessageIds = nextPendingIds;

            if (conversationChanged) {
                this.decidedPermissions = {};
                this.pendingDecisionIds = {};
                this.messageStreams = {};
            }

            const nextStreams = {};

            for (const id of nextPendingIds) {
                const serverSequence = nextServerSequences[id] ?? 0;
                const existing = this.messageStreams[id];

                nextStreams[id] = existing
                    ? this.reconcileStreamState(existing, serverSequence)
                    : this.createStreamState(serverSequence);
            }

            this.messageStreams = nextStreams;
            this.syncSubscription();
        },

        parseOptionalInt(value) {
            if (value === undefined || value === null || value === '') {
                return null;
            }

            const parsed = Number.parseInt(value, 10);

            return Number.isNaN(parsed) ? null : parsed;
        },

        parseIdList(value) {
            if (typeof value !== 'string' || value.trim() === '') {
                return [];
            }

            const ids = [];

            for (const part of value.split(',')) {
                const parsed = Number.parseInt(part.trim(), 10);

                if (Number.isInteger(parsed) && parsed > 0 && ! ids.includes(parsed)) {
                    ids.push(parsed);
                }
            }

            return ids;
        },

        parseSequenceMap(value) {
            if (typeof value !== 'string' || value.trim() === '') {
                return {};
            }

            try {
                const parsed = JSON.parse(value);

                if (! parsed || typeof parsed !== 'object' || Array.isArray(parsed)) {
                    return {};
                }

                const sequences = {};

                for (const [rawId, rawSequence] of Object.entries(parsed)) {
                    const id = Number.parseInt(rawId, 10);
                    const sequence = Number.parseInt(String(rawSequence), 10);

                    if (Number.isInteger(id) && id > 0 && Number.isInteger(sequence) && sequence >= 0) {
                        sequences[id] = sequence;
                    }
                }

                return sequences;
            } catch {
                return {};
            }
        },

        createStreamState(serverSequence) {
            return {
                lastAppliedSequence: serverSequence,
                highestSeenSequence: serverSequence,
                chunks: [],
                text: '',
            };
        },

        reconcileStreamState(existing, serverSequence) {
            const chunks = existing.chunks.filter((chunk) => chunk.sequence > serverSequence);

            return {
                lastAppliedSequence: Math.max(existing.lastAppliedSequence, serverSequence),
                highestSeenSequence: Math.max(existing.highestSeenSequence, serverSequence),
                chunks,
                text: chunks.map((chunk) => chunk.text).join(''),
            };
        },

        hasPendingMessages() {
            return this.pendingMessageIds.length > 0;
        },

        isPendingMessage(messageId) {
            return this.pendingMessageIds.includes(messageId);
        },

        streamedTextFor(messageId) {
            return this.messageStreams[messageId]?.text ?? '';
        },

        hasPendingSequenceGap() {
            return this.pendingMessageIds.some((id) => {
                const stream = this.messageStreams[id];

                return stream !== undefined && stream.highestSeenSequence > stream.lastAppliedSequence;
            });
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

                if (becameConnected && ! needsLivewireSync && this.hasPendingMessages()) {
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
                echo && this.socketConnected && this.conversationId !== null && this.hasPendingMessages()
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
                })
                .listen('.ask.message.finished', (payload) => {
                    this.handleMessageFinishedEvent(payload);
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
                && this.isPendingMessage(messageId);
        },

        handleChunkEvent(payload) {
            if (! this.isEventForActivePendingMessage(payload)) {
                return;
            }

            const messageId = Number(payload.messageId);
            const sequence = Number(payload.sequence);
            const text = typeof payload.text === 'string' ? payload.text : '';

            if (! Number.isInteger(sequence) || sequence < 1) {
                return;
            }

            const stream = this.messageStreams[messageId] ?? this.createStreamState(0);

            if (sequence <= stream.lastAppliedSequence) {
                return;
            }

            if (sequence > stream.lastAppliedSequence + 1) {
                this.messageStreams = {
                    ...this.messageStreams,
                    [messageId]: {
                        ...stream,
                        highestSeenSequence: Math.max(stream.highestSeenSequence, sequence),
                    },
                };
                this.refreshFromServer();

                return;
            }

            const nextChunks = [...stream.chunks, { sequence, text }];

            this.messageStreams = {
                ...this.messageStreams,
                [messageId]: {
                    lastAppliedSequence: sequence,
                    highestSeenSequence: Math.max(stream.highestSeenSequence, sequence),
                    chunks: nextChunks,
                    text: stream.text + text,
                },
            };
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

        handleMessageFinishedEvent(payload) {
            if (! this.isEventForActivePendingMessage(payload)) {
                return;
            }

            const messageId = Number(payload.messageId);

            this.pendingMessageIds = this.pendingMessageIds.filter((id) => id !== messageId);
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

            if (this.hasPendingMessages() && (this.refreshQueued || this.hasPendingSequenceGap())) {
                this.refreshQueued = false;
                await this.refreshFromServer();
            }
        },
    };
}
