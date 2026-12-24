/*
 * `barChart`: an Alpine component that draws a Chart.js bar chart into its
 * `canvas` ref from the config it is given (resources/js/charts.js). The
 * library is imported on first use, so only a page with a chart loads it.
 *
 *     <div x-data="barChart(@js($config))"><canvas x-ref="canvas"></canvas></div>
 *
 * Give the element a wire:key that changes with its data: Livewire then
 * replaces it, and the old chart is destroyed with it.
 */
document.addEventListener('alpine:init', () => {
    window.Alpine.data('barChart', (config) => ({
        chart: null,

        async init() {
            const { drawBarChart } = await import('./charts.js');

            this.chart = drawBarChart(this.$refs.canvas, config);
        },

        destroy() {
            this.chart?.destroy();
        },
    }));

    /*
     * `chatThread`: one chat's messages on the staff inbox, read and sent
     * through Firestore (resources/js/chat-inbox.js), imported on first use.
     *
     *     <div x-data="chatThread(@js(['config' => …, 'tokenUrl' => …, 'chatPath' => …]))">
     *
     * Give the element a wire:key per chat, so switching chats starts afresh.
     * With `open` true it also calls the page's chatEnded() once the chat ends.
     */
    window.Alpine.data('chatThread', (options) => ({
        messages: [],
        draft: '',
        uid: null,
        status: 'connecting',
        sending: false,
        chat: null,

        async init() {
            try {
                const { openChat } = await import('./chat-inbox.js');

                this.chat = await openChat(options, (messages) => {
                    // Follow new messages to the bottom on opening, or when already
                    // there; leave the reader in place while they read older ones.
                    const list = this.$refs.messages;
                    const follow = this.status !== 'ready'
                        || !list
                        || list.scrollHeight - list.scrollTop - list.clientHeight < 80;

                    this.messages = messages;
                    this.status = 'ready';

                    if (follow) {
                        this.$nextTick(() => list?.scrollTo({ top: list.scrollHeight }));
                    }
                }, () => {
                    this.status = 'failed';
                }, () => this.$wire.chatEnded());
                this.uid = this.chat.uid;
            } catch {
                this.status = 'failed';
            }
        },

        mine(message) {
            return message.sender === this.uid;
        },

        time(message) {
            return message.sentAt?.toLocaleTimeString([], { hour: 'numeric', minute: '2-digit' }) ?? '';
        },

        async send() {
            const text = this.draft.trim();

            if (text === '' || this.sending || !this.chat) {
                return;
            }

            this.sending = true;

            try {
                await this.chat.send(text);
                this.draft = '';
            } catch {
                this.status = 'unsent';
            } finally {
                this.sending = false;
            }
        },

        destroy() {
            this.chat?.close();
        },
    }));
});
