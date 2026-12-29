/** Presentation only: no requests, read markers, notification events or timers. */
export class ChatWorkspace {
    constructor(root, win = window) {
        this.root = root;
        this.win = win;
        this.positions = new Map();
        this.frame = null;
        this.destroyed = false;
        this.schedule = () => {
            if (this.frame !== null || this.destroyed) return;
            this.frame = win.requestAnimationFrame(() => {
                this.frame = null;
                this.update();
            });
        };
        this.mutations = new win.MutationObserver(this.schedule);
        this.mutations.observe(root, { childList: true, subtree: true, attributes: true, attributeFilter: ['data-chat-conversation'] });
        this.resize = new win.ResizeObserver(this.schedule);
        this.resize.observe(root);
        win.addEventListener('resize', this.schedule);
        win.visualViewport?.addEventListener('resize', this.schedule);
        win.visualViewport?.addEventListener('scroll', this.schedule);
        this.onScroll = event => {
            const state = this.positions.get(event.target);
            if (state && event.target.clientHeight > 0) {
                state.atBottom = this.atBottom(event.target);
                state.scrollTop = event.target.scrollTop;
                state.anchor = this.anchor(event.target);
            }
        };
        root.addEventListener('scroll', this.onScroll, true);
        this.update();
    }

    atBottom(pane) {
        return pane.scrollHeight - pane.clientHeight - pane.scrollTop <= 48;
    }

    anchor(pane) {
        if (!pane.getBoundingClientRect || !pane.querySelectorAll) return null;
        const top = pane.getBoundingClientRect().top;
        const message = [...pane.querySelectorAll('[data-message-id]')]
            .find(node => node.getBoundingClientRect().bottom > top);
        return message ? { id: message.dataset.messageId, offset: message.getBoundingClientRect().top - top } : null;
    }

    update() {
        if (this.destroyed) return;
        const viewport = this.win.visualViewport;
        const top = Math.max(this.root.getBoundingClientRect().top, viewport?.offsetTop ?? 0);
        // Reserve a separate footer lane for the existing Assistant launcher.
        const bottom = (viewport?.height ?? this.win.innerHeight) + (viewport?.offsetTop ?? 0);
        const height = Math.max(160, Math.floor(bottom - top - 80));
        this.root.style.setProperty('--chat-height', `${height}px`);
        this.root.dataset.chatCompact = String(height < 360);
        const conversation = this.root.dataset.chatConversation;
        const panes = [...this.root.querySelectorAll('[data-chat-scroll]')];
        for (const pane of panes) {
            const latest = pane.querySelector('[data-message-id]:last-child');
            const lastId = latest?.dataset.messageId ?? '';
            const identity = `${conversation}:${pane.dataset.chatScroll}`;
            const previous = this.positions.get(pane);
            if (pane.clientHeight === 0) {
                if (previous) previous.hidden = true;
                continue;
            }
            const changed = !previous || previous.identity !== identity;
            const appended = previous && previous.lastId !== lastId;
            const follow = changed || previous.atBottom || (appended && latest?.dataset.ownMessage === 'true');
            if (follow) pane.scrollTop = pane.scrollHeight;
            else {
                if (previous.hidden) pane.scrollTop = previous.scrollTop;
                // The server retains the latest 100 roots. When that window
                // advances, keeping only scrollTop would jump the reader.
                const anchor = previous.anchor && [...pane.querySelectorAll('[data-message-id]')]
                    .find(node => node.dataset.messageId === previous.anchor.id);
                if (anchor) pane.scrollTop += anchor.getBoundingClientRect().top - pane.getBoundingClientRect().top - previous.anchor.offset;
            }
            this.positions.set(pane, { identity, lastId, atBottom: this.atBottom(pane), scrollTop: pane.scrollTop, anchor: this.anchor(pane) });
        }
        for (const pane of this.positions.keys()) {
            if (!panes.includes(pane)) this.positions.delete(pane);
        }
    }

    destroy() {
        this.destroyed = true;
        this.mutations.disconnect();
        this.resize.disconnect();
        if (this.frame !== null) this.win.cancelAnimationFrame(this.frame);
        this.win.removeEventListener('resize', this.schedule);
        this.win.visualViewport?.removeEventListener('resize', this.schedule);
        this.win.visualViewport?.removeEventListener('scroll', this.schedule);
        this.root.removeEventListener('scroll', this.onScroll, true);
        this.positions.clear();
    }
}

export function installChatWorkspace(doc = document, win = window) {
    let current = null;
    const stop = () => { current?.destroy(); current = null; };
    const start = () => {
        stop();
        const root = doc.querySelector('[data-chat-workspace]');
        if (root) current = new ChatWorkspace(root, win);
    };
    doc.addEventListener('livewire:navigating', stop);
    doc.addEventListener('livewire:navigated', start);
    if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', start, { once: true });
    else start();
}
