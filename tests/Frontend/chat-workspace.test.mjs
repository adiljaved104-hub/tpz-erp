import { test } from 'node:test';
import assert from 'node:assert/strict';
import { ChatWorkspace } from '../../resources/js/chat-workspace.js';

function fixture() {
    const listeners = new Map();
    const target = () => ({
        addEventListener: (name, fn) => listeners.set(fn, name),
        removeEventListener: (name, fn) => listeners.delete(fn),
    });
    let serial = 0;
    const frames = new Map();
    class Observer {
        constructor(callback) { this.callback = callback; }
        observe() {}
        disconnect() { this.disconnected = true; }
    }
    const win = Object.assign(target(), {
        innerHeight: 900, visualViewport: Object.assign(target(), { height: 900, offsetTop: 0 }),
        MutationObserver: Observer, ResizeObserver: Observer,
        requestAnimationFrame: fn => { frames.set(++serial, fn); return serial; },
        cancelAnimationFrame: id => frames.delete(id),
    });
    const pane = (name = 'history') => {
        let top = 0;
        return {
            dataset: { chatScroll: name }, scrollHeight: 1400, clientHeight: 400,
            latest: { dataset: { messageId: '10', ownMessage: 'false' } },
            get scrollTop() { return top; },
            set scrollTop(value) { top = Math.min(value, this.scrollHeight - this.clientHeight); },
            querySelector() { return this.latest; },
        };
    };
    const history = pane();
    const styles = new Map();
    const root = Object.assign(target(), {
        dataset: { chatConversation: '1' }, panes: [history],
        getBoundingClientRect: () => ({ top: 180 }),
        style: { setProperty: (name, value) => styles.set(name, value) },
        querySelectorAll() { return this.panes; },
    });
    const controller = new ChatWorkspace(root, win);
    const scroll = value => { history.scrollTop = value; controller.onScroll({ target: history }); };
    const append = (mine = false) => {
        history.latest = { dataset: { messageId: String(Number(history.latest.dataset.messageId) + 1), ownMessage: String(mine) } };
        history.scrollHeight += 100;
        controller.update();
    };
    return { win, root, history, controller, scroll, append, pane, frames, styles, listeners };
}

test('opening a long conversation reveals the latest message and reserves the Assistant lane', () => {
    const f = fixture();
    assert.equal(f.history.scrollTop, 1000);
    assert.equal(f.styles.get('--chat-height'), '640px');
});

test('incoming messages follow only while the reader is at the bottom', () => {
    const f = fixture();
    f.append();
    assert.equal(f.history.scrollTop, 1100);
    f.scroll(100);
    f.append();
    assert.equal(f.history.scrollTop, 100);
});

test('sending a message returns to the latest message without requiring new polling', () => {
    const f = fixture();
    f.scroll(100);
    f.append(true);
    assert.equal(f.history.scrollTop, 1100);
});

test('polls, reaction changes and resizing preserve older-history reading position', () => {
    const f = fixture();
    f.scroll(240);
    f.controller.update();
    f.win.visualViewport.height = 650;
    f.controller.update();
    assert.equal(f.history.scrollTop, 240);
    assert.equal(f.styles.get('--chat-height'), '390px');
});

test('switching conversations follows the selected conversation even if IDs repeat', () => {
    const f = fixture();
    f.scroll(100);
    f.root.dataset.chatConversation = '2';
    f.controller.update();
    assert.equal(f.history.scrollTop, 1000);
});

test('thread scrolling is independent and detached thread state is released', () => {
    const f = fixture();
    const thread = f.pane('thread-20');
    f.root.panes.push(thread);
    f.scroll(200);
    f.controller.update();
    assert.equal(thread.scrollTop, 1000);
    assert.equal(f.history.scrollTop, 200);
    f.root.panes.pop();
    f.controller.update();
    assert.equal(f.controller.positions.size, 1);
});

test('viewport changes account for keyboard panning without unbounded work', () => {
    const f = fixture();
    f.win.visualViewport.height = 380;
    f.win.visualViewport.offsetTop = 90;
    f.controller.schedule(); f.controller.schedule();
    assert.equal(f.frames.size, 1);
    [...f.frames.values()][0]();
    assert.equal(f.styles.get('--chat-height'), '210px');
    assert.equal(f.root.dataset.chatCompact, 'true');
});

test('a narrow thread temporarily hides history without losing the older-message position', () => {
    const f = fixture();
    f.scroll(240);
    f.history.clientHeight = 0;
    f.controller.update();
    f.history.scrollTop = 0;
    f.controller.onScroll({ target: f.history });
    f.history.clientHeight = 400;
    f.controller.update();
    assert.equal(f.history.scrollTop, 240);
});

test('a sliding latest-message window preserves the visible message and its offset', () => {
    const f = fixture();
    const ids = Array.from({ length: 10 }, (_, i) => String(i + 1));
    f.history.getBoundingClientRect = () => ({ top: 60 });
    f.history.querySelectorAll = () => ids.map((id, index) => ({
        dataset: { messageId: id },
        getBoundingClientRect: () => ({ top: 60 + index * 100 - f.history.scrollTop, bottom: 160 + index * 100 - f.history.scrollTop }),
    }));
    f.scroll(440);
    assert.equal(f.controller.positions.get(f.history).anchor.id, '5');
    ids.shift(); ids.push('11');
    f.history.latest = { dataset: { messageId: '11', ownMessage: 'false' } };
    f.controller.update();
    assert.equal(f.history.scrollTop, 340);
    assert.deepEqual(f.controller.positions.get(f.history).anchor, { id: '5', offset: -40 });
});

test('navigation cleanup cancels pending work, observers and listeners', () => {
    const f = fixture();
    f.controller.schedule();
    f.controller.destroy();
    assert.equal(f.frames.size, 0);
    assert.equal(f.listeners.size, 0);
    assert.equal(f.controller.mutations.disconnected, true);
    assert.equal(f.controller.resize.disconnected, true);
    f.controller.schedule();
    assert.equal(f.frames.size, 0);
});
