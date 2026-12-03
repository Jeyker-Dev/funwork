export default function createAskStream() {
    return {
        conversationId: null,
        pendingMessageId: null,
        serverSequence: 0,
        lastAppliedSequence: 0,
        highestSeenSequence: 0,
        streamedChunks: [],
        streamedText: '',
        socketConnected: false,
        subscribedChannel: null,
        refreshInFlight: false,
        stopConnectionListener: null,
        attributeObserver: null,

        init() {
            this.syncFromDom();
            this.observeDomState();
            this.setupEcho();
        },

        destroy() {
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
                const connected = status === 'connected';
                const becameConnected = connected && ! this.socketConnected;

                this.socketConnected = connected;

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
            echo.private(targetChannel).listen('.ask.chunks.appended', (payload) => {
                this.handleChunkEvent(payload);
            });
        },

        leaveChannel() {
            if (this.subscribedChannel === null) {
                return;
            }

            window.Echo?.leave(this.subscribedChannel);
            this.subscribedChannel = null;
        },

        handleChunkEvent(payload) {
            if (! payload || typeof payload !== 'object') {
                return;
            }

            const conversationId = Number(payload.conversationId);
            const messageId = Number(payload.messageId);
            const sequence = Number(payload.sequence);
            const text = typeof payload.text === 'string' ? payload.text : '';

            if (
                ! Number.isInteger(conversationId)
                || ! Number.isInteger(messageId)
                || ! Number.isInteger(sequence)
                || sequence < 1
            ) {
                return;
            }

            if (conversationId !== this.conversationId || this.pendingMessageId === null || messageId !== this.pendingMessageId) {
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

        async refreshFromServer() {
            if (this.refreshInFlight) {
                return;
            }

            this.refreshInFlight = true;

            try {
                await this.$wire.$refresh();
            } finally {
                this.refreshInFlight = false;
            }

            if (this.pendingMessageId !== null && this.highestSeenSequence > this.lastAppliedSequence) {
                await this.refreshFromServer();
            }
        },
    };
}
