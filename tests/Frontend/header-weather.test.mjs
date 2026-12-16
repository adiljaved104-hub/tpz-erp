import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { WeatherHeader, installWeatherHeader, validWeather, CONDITIONS, LIMITS } from '../../resources/js/header-weather.js';

function fixture() {
    let clock = 0, serial = 0, focused = true, occluded = false, draws = 0;
    const epoch = 1800000000000;
    const tasks = new Map(), targets = [], observers = [];
    const target = () => {
        const listeners = new Map();
        const t = {
            addEventListener(type, fn) { if (!listeners.has(type)) listeners.set(type, new Set()); listeners.get(type).add(fn); },
            removeEventListener(type, fn) { listeners.get(type)?.delete(fn); },
            emit(type, detail) { for (const fn of [...(listeners.get(type) ?? [])]) fn({ detail }); },
            count() { return [...listeners.values()].reduce((n, set) => n + set.size, 0); },
        };
        targets.push(t); return t;
    };
    const header = { isConnected: true, children: [], contains(el) { return el === this; },
        getBoundingClientRect: () => ({ left: 0, right: 3000, width: 3000, height: 160, top: 0, bottom: 160 }),
        append(el) { this.children.push(el); },
    };
    const motion = Object.assign(target(), { matches: false });
    class Observer {
        constructor(callback) { this.callback = callback; this.connected = false; observers.push(this); }
        observe() { this.connected = true; }
        disconnect() { this.connected = false; }
    }
    const doc = Object.assign(target(), { visibilityState: 'visible', readyState: 'complete',
        documentElement: {}, hasFocus: () => focused, elementFromPoint: () => occluded ? {} : header,
        createElement() { const canvas = { width: 0, height: 0, setAttribute() {}, remove() { header.children = header.children.filter(c => c !== this); },
            getContext() { return { clearRect() { draws++; }, beginPath() {}, moveTo() {}, lineTo() {}, stroke() {}, arc() {}, fill() {}, ellipse() {}, fillRect() {} }; } }; return canvas; },
    });
    const schedule = (fn, delay, raf = false) => { const id = ++serial; tasks.set(id, { fn, due: clock + delay, raf }); return id; };
    const win = Object.assign(target(), {
        innerHeight: 900, performance: { now: () => clock }, matchMedia: () => motion,
        setTimeout: (fn, delay) => schedule(fn, delay), clearTimeout: id => tasks.delete(id),
        requestAnimationFrame: fn => schedule(fn, 1, true), cancelAnimationFrame: id => tasks.delete(id),
        queueMicrotask: fn => fn(), getComputedStyle: () => ({ color: '#e1eeff' }),
        IntersectionObserver: Observer, ResizeObserver: Observer, MutationObserver: Observer,
    });
    const advance = milliseconds => {
        const end = clock + milliseconds;
        let iterations = 0;
        while (tasks.size) {
            const [id, task] = [...tasks].sort((a, b) => a[1].due - b[1].due)[0];
            if (task.due > end) break;
            assert.ok(iterations++ < 10000, 'bounded callback count');
            clock = task.due; tasks.delete(id); task.fn(task.raf ? clock : undefined);
        }
        clock = end;
    };
    const state = condition => ({ condition, expiresAt: epoch + clock + 1800000 });
    const create = condition => new WeatherHeader(header, state(condition), { window: win, document: doc, now: () => epoch + clock, random: () => .5 });
    const intersect = (engine, visible) => engine.observer.callback([{ target: header, isIntersecting: visible }]);
    return { win, doc, motion, header, tasks, observers, targets, advance, state, create, intersect,
        focused: value => { focused = value; }, occluded: value => { occluded = value; }, draws: () => draws,
    };
}

for (const condition of CONDITIONS) test(`${condition}: strict frame, particle and backing-store limits`, () => {
    const f = fixture(), engine = f.create(condition);
    f.intersect(engine, true); f.advance(1000);
    assert.ok(f.draws() > 0 && f.draws() <= LIMITS.fps);
    assert.ok(engine.particles.length <= LIMITS.particles);
    assert.equal(engine.canvas.width, 1280); assert.equal(engine.canvas.height, 80);
    engine.destroy(); assert.equal(f.tasks.size, 0); assert.equal(f.header.children.length, 0);
    assert.ok(f.observers.every(o => !o.connected));
    assert.ok(f.targets.every(t => t.count() === 0));
});

test('a conservative v2 false visibility signal does not veto a genuinely visible header', () => {
    const f = fixture(), engine = f.create('foggy');
    engine.observer.callback([{ target: f.header, isIntersecting: true, isVisible: false }]);
    f.advance(100);
    assert.equal(engine.running, true);
    assert.equal(f.header.children.length, 1);
    assert.ok(f.draws() > 0);
    engine.destroy();
    assert.equal(f.tasks.size, 0);
});

test('DOM-driven overlay occlusion pauses and resumes even while v2 stays false, without clicks or polling', () => {
    const f = fixture(), engine = f.create('foggy');
    engine.observer.callback([{ target: f.header, isIntersecting: true, isVisible: false }]);
    f.advance(100);
    const overlay = {};
    f.occluded(true);
    engine.occlusion.callback([{ type: 'childList', addedNodes: [overlay], removedNodes: [] }]);
    assert.equal(engine.running, false); assert.equal(engine.canvas, null); assert.equal(f.tasks.size, 0);
    const frames = f.draws(); f.advance(10000); assert.equal(f.draws(), frames);
    f.occluded(false);
    engine.occlusion.callback([{ type: 'childList', addedNodes: [], removedNodes: [overlay] }]);
    f.advance(100); assert.ok(engine.running); assert.ok(f.draws() > frames);
    f.focused(false); f.win.emit('blur');
    engine.occlusion.callback([{ type: 'attributes', target: overlay }]);
    assert.equal(f.tasks.size, 0); assert.equal(engine.canvas, null);
    engine.destroy(); assert.ok(f.observers.every(o => !o.connected));
});

test('invisible ancestors pause; visible compositing is allowed without per-frame layout reads or canvas mutation loops', () => {
    const f = fixture(), engine = f.create('foggy'), ancestor = {};
    f.header.parentElement = ancestor;
    let opacity = '0.99', reads = 0;
    f.win.getComputedStyle = element => { reads++; return { color: '#e1eeff', opacity: element === ancestor ? opacity : '1', visibility: 'visible' }; };
    engine.observer.callback([{ target: f.header, isIntersecting: true, isVisible: false }]);
    const initial = reads, canvas = engine.canvas;
    f.advance(1000); assert.ok(f.draws() > 0); assert.equal(reads, initial);
    engine.occlusion.callback([{ type: 'childList', addedNodes: [canvas], removedNodes: [] }]);
    assert.equal(reads, initial); assert.equal(engine.canvas, canvas);
    opacity = '0';
    engine.occlusion.callback([{ type: 'attributes', target: ancestor }]);
    assert.equal(engine.canvas, null); assert.equal(f.tasks.size, 0);
    opacity = '1';
    engine.occlusion.callback([{ type: 'attributes', target: ancestor }]);
    assert.ok(engine.running);
    const beforeBatch = reads;
    engine.occlusion.callback(Array.from({ length: 1000 }, () => ({ type: 'attributes', target: ancestor })));
    assert.equal(reads - beforeBatch, 2, 'one batched visibility pass, not one pass per record');
    engine.destroy(); assert.equal(f.tasks.size, 0);
});

test('blur, hidden/minimized, offscreen, occlusion and reduced motion cancel ALL animation work; resume automatically', () => {
    const f = fixture(), engine = f.create('snowy');
    f.intersect(engine, true); f.advance(100);
    const paused = () => { const count = f.draws(); assert.equal(f.tasks.size, 0); assert.equal(engine.canvas, null); f.advance(60000); assert.equal(f.draws(), count); };
    f.focused(false); f.win.emit('blur'); paused();
    f.focused(true); f.win.emit('focus'); f.advance(100); assert.ok(engine.running);
    f.doc.visibilityState = 'hidden'; f.doc.emit('visibilitychange'); paused();
    f.doc.visibilityState = 'visible'; f.doc.emit('visibilitychange'); f.advance(100); assert.ok(engine.running);
    f.intersect(engine, false); paused(); f.intersect(engine, true); f.advance(100);
    f.occluded(true); f.win.emit('click'); paused(); f.occluded(false); f.win.emit('click'); f.advance(100);
    f.motion.matches = true; f.motion.emit('change'); paused();
    f.motion.matches = false; f.motion.emit('change'); f.advance(100); assert.ok(engine.running);
    engine.destroy(); paused();
});

test('cached weather expires without polling and disconnected headers stop', () => {
    const f = fixture(), engine = f.create('rainy');
    engine.state.expiresAt -= 1799800; f.intersect(engine, true); f.advance(250);
    assert.equal(f.tasks.size, 0); assert.equal(engine.canvas, null);
    engine.state = f.state('rainy'); engine.reconcile(); f.advance(50);
    f.header.isConnected = false; f.advance(100); assert.equal(f.tasks.size, 0);
    engine.destroy();
});

test('an idle focused browser releases rendering resources and resumes on activity without polling', () => {
    const f = fixture(), engine = f.create('snowy');
    f.intersect(engine, true); f.advance(LIMITS.idleMs + 100);
    assert.equal(f.tasks.size, 0); assert.equal(engine.canvas, null); assert.equal(engine.idle, true);
    const frames = f.draws(); f.advance(60000); assert.equal(f.draws(), frames);
    f.win.emit('pointermove'); f.advance(100); assert.ok(engine.running); assert.ok(f.draws() > frames);
    engine.destroy(); assert.equal(f.tasks.size, 0);
});

test('malformed, stale and unknown weather never activates', () => {
    assert.equal(validWeather(null), false);
    assert.equal(validWeather({ condition: 'unknown', expiresAt: Date.now() + 100 }), false);
    assert.equal(validWeather({ condition: 'snowy', expiresAt: Date.now() - 1 }), false);
    const f = fixture(), engine = f.create('unknown'); f.intersect(engine, true); f.advance(1000);
    assert.equal(f.draws(), 0); assert.equal(f.tasks.size, 0); engine.destroy();
});

test('sunlight remains visible but bounded after canvas opacity without weakening header isolation', () => {
    const css = readFileSync(new URL('../../resources/css/filament/admin/header-weather.css', import.meta.url), 'utf8');
    const opacity = Number(css.match(/\.tpz-header-weather\s*\{[^}]*\bopacity:([\d.]+)/)[1]);
    const f = fixture(), engine = f.create('sunny');
    f.intersect(engine, true);
    const alpha = [];
    engine.ctx.fill = function () { alpha.push(this.globalAlpha * opacity); };
    for (let elapsed = 0; elapsed <= 60; elapsed += .25) engine.draw(.1, elapsed);
    assert.ok(alpha.length > 0);
    assert.ok(alpha.every(value => value >= .10 && value <= .16), 'sunlight composite alpha stays between 10% and 16%');
    assert.match(css, /pointer-events:none!important/);
    assert.match(css, /z-index:-1/);
    assert.match(css, /clip-path:inset\(0\)/);
    assert.match(css, /@media\(prefers-reduced-motion:reduce\)/);
    assert.equal(LIMITS.fps, 20);
    assert.equal(LIMITS.particles, 24);
    engine.destroy();
    assert.equal(f.tasks.size, 0);
});

test('repeated SPA navigation/settings changes never duplicate loops or retain old canvases/listeners', () => {
    const f = fixture();
    f.doc.querySelector = () => ({ dataset: { weather: JSON.stringify({ condition: 'cloudy', expiresAt: Date.now() + 1000000 }) } });
    f.doc.querySelectorAll = () => [f.header];
    installWeatherHeader(f.win, f.doc); installWeatherHeader(f.win, f.doc);
    const baseListeners = f.doc.count() + f.win.count();
    for (let i = 0; i < 50; i++) {
        f.doc.emit('livewire:navigated');
        f.observers.filter(o => o.connected)[0].callback([{ target: f.header, isIntersecting: true }]);
        f.advance(20); assert.equal(f.header.children.length, 1);
        f.doc.emit('livewire:navigating'); assert.equal(f.tasks.size, 0); assert.equal(f.header.children.length, 0);
        assert.ok(f.observers.every(o => !o.connected));
    }
    f.win.emit('header-weather-settings-saved', { state: null });
    assert.equal(f.tasks.size, 0); assert.ok(f.doc.count() + f.win.count() < baseListeners);
});
