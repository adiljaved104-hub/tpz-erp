export const LIMITS = Object.freeze({ fps: 20, particles: 24, width: 1280, height: 80, idleMs: 60000 });
export const CONDITIONS = Object.freeze(['sunny', 'cloudy', 'rainy', 'snowy', 'thunderstorm', 'foggy', 'clear-night']);
const FRAME_MS = 1000 / LIMITS.fps;

export function validWeather(state, now = Date.now()) {
    return !!state && CONDITIONS.includes(state.condition) && Number.isSafeInteger(state.expiresAt)
        && state.expiresAt > now && state.expiresAt <= now + 1800000;
}

/** No network, geolocation, telemetry, CSS animations, GPU filters or WebGL. */
export class WeatherHeader {
    constructor(header, state, { window: win = window, document: doc = document, now = Date.now, random = Math.random } = {}) {
        this.win = win; this.doc = doc; this.header = header; this.state = state;
        this.now = now; this.random = random; this.canvas = null; this.ctx = null;
        this.frame = null; this.timer = null; this.expiry = null; this.running = false;
        this.idleTimer = null; this.idle = false; this.lastActivity = -Infinity;
        this.frameMs = ['rainy', 'snowy', 'thunderstorm'].includes(state?.condition) ? FRAME_MS : 125;
        this.particles = []; this.intersecting = false; this.destroyed = false;
        this.motion = win.matchMedia('(prefers-reduced-motion: reduce)');
        this.listeners = [];
        if (!this.motion.addEventListener || !win.queueMicrotask || !win.requestAnimationFrame) return;
        try {
        const listen = (target, event, handler) => {
            target.addEventListener(event, handler);
            this.listeners.push(() => target.removeEventListener(event, handler));
        };
        const update = () => this.reconcile();
        listen(doc, 'visibilitychange', update);
        listen(win, 'focus', () => { this.idle = false; update(); }); listen(win, 'blur', () => this.stop());
        listen(win, 'resize', () => { this.stop(); this.reconcile(); });
        // Re-evaluate occlusion after UI interactions, without a polling timer.
        const afterInteraction = () => {
            if (doc.visibilityState !== 'visible' || !doc.hasFocus()) return;
            this.activity();
            win.queueMicrotask(update);
        };
        listen(win, 'click', afterInteraction); listen(win, 'keyup', afterInteraction);
        listen(win, 'pointermove', () => this.activity());
        listen(this.motion, 'change', update);
        this.observer = new win.IntersectionObserver(entries => {
            // v2 may conservatively report false for a visibly composited header.
            // Keep its notifications, but use explicit style/hit tests as the gate.
            this.intersecting = entries.some(entry => entry.target === header && entry.isIntersecting);
            update();
        }, { threshold: 0, ...(win.IntersectionObserverEntry && 'isVisible' in win.IntersectionObserverEntry.prototype ? { trackVisibility: true, delay: 250 } : {}) });
        this.observer.observe(header);
        this.resize = typeof win.ResizeObserver === 'function' ? new win.ResizeObserver(() => {
            this.stop(); this.reconcile();
        }) : null;
        this.resize?.observe(header);
        this.theme = new win.MutationObserver(() => {
            if (this.canvas) this.ink = win.getComputedStyle(header).color;
            update();
        });
        this.theme.observe(doc.documentElement, { attributes: true, attributeFilter: ['class'] });
        const recheckOcclusion = () => {
            if (!this.destroyed && !this.idle && doc.visibilityState === 'visible' && doc.hasFocus()) update();
        };
        listen(win, 'transitionend', recheckOcclusion); listen(win, 'animationend', recheckOcclusion);
        // Batched DOM notifications cover overlays even while v2 stays false.
        // Ignore our own canvas insert/removal so starting cannot cause a loop.
        const ownCanvas = node => node?.classList?.contains('tpz-header-weather') || node?.className === 'tpz-header-weather';
        this.occlusion = new win.MutationObserver(records => {
            if (records.some(record => record.type === 'attributes' ? !ownCanvas(record.target)
                : [...(record.addedNodes ?? []), ...(record.removedNodes ?? [])].some(node => !ownCanvas(node)))) recheckOcclusion();
        });
        this.occlusion.observe(doc.documentElement, { childList: true, subtree: true, attributes: true,
            attributeFilter: ['class', 'style', 'hidden', 'open', 'aria-hidden'] });
        } catch { this.destroy(); }
    }

    visible() {
        if (this.destroyed || this.idle || !this.header.isConnected || this.doc.visibilityState !== 'visible'
            || !this.doc.hasFocus() || !this.intersecting || this.motion.matches || !validWeather(this.state, this.now())) return false;
        const box = this.header.getBoundingClientRect();
        if (box.width <= 0 || box.height <= 0 || box.bottom <= 0 || box.top >= this.win.innerHeight) return false;
        for (let element = this.header; element; element = element.parentElement) {
            const style = this.win.getComputedStyle(element);
            if (style.display === 'none' || style.visibility === 'hidden' || style.visibility === 'collapse'
                || Number(style.opacity) === 0 || style.contentVisibility === 'hidden') return false;
        }
        const top = this.doc.elementFromPoint(Math.min(box.right - 1, Math.max(0, box.left + box.width / 2)), Math.max(0, box.top) + Math.min(4, box.height / 2));
        return !!top && (top === this.header || this.header.contains(top));
    }

    reconcile() {
        try {
            if (!this.visible()) { this.stop(); return; }
            if (this.running) return;
            const box = this.header.getBoundingClientRect();
            this.canvas = this.doc.createElement('canvas');
            this.canvas.className = 'tpz-header-weather';
            this.canvas.setAttribute('aria-hidden', 'true');
            this.canvas.setAttribute('role', 'presentation');
            this.canvas.width = Math.min(LIMITS.width, Math.ceil(box.width));
            this.canvas.height = Math.min(LIMITS.height, Math.ceil(box.height));
            this.ctx = this.canvas.getContext('2d', { alpha: true });
            if (!this.ctx) { this.destroy(); return; }
            this.header.append(this.canvas);
            this.ink = this.win.getComputedStyle(this.header).color;
            const count = { rainy: 24, thunderstorm: 24, snowy: 16, sunny: 6, cloudy: 4, foggy: 3, 'clear-night': 12 }[this.state.condition];
            this.particles = Array.from({ length: count }, () => ({ x: this.random(), y: this.random(), size: .6 + this.random(), phase: this.random() * Math.PI * 2 }));
            this.running = true;
            this.started = this.win.performance.now(); this.last = this.started - this.frameMs;
            this.armIdle();
            this.expiry = this.win.setTimeout(() => this.stop(), Math.max(0, this.state.expiresAt - this.now()));
            this.queue(0);
        } catch { this.stop(); }
    }

    queue(delay) {
        if (!this.running) return;
        this.timer = this.win.setTimeout(() => {
            this.timer = null;
            if (!this.running) return;
            this.frame = this.win.requestAnimationFrame(time => { this.frame = null; this.tick(time); });
        }, delay);
    }

    armIdle() {
        if (this.idleTimer !== null) this.win.clearTimeout(this.idleTimer);
        this.lastActivity = this.win.performance.now();
        this.idleTimer = this.win.setTimeout(() => { this.idle = true; this.stop(); }, LIMITS.idleMs);
    }

    activity() {
        if (this.destroyed || this.doc.visibilityState !== 'visible' || !this.doc.hasFocus()) return;
        const wasIdle = this.idle;
        this.idle = false;
        if (this.running && this.win.performance.now() - this.lastActivity >= 1000) this.armIdle();
        else if (wasIdle) this.reconcile();
    }

    tick(time) {
        // No layout/style reads in the frame loop. Activity/visibility is event-driven.
        if (!this.running || this.doc.visibilityState !== 'visible' || !this.doc.hasFocus()
            || this.motion.matches || !this.header.isConnected || !validWeather(this.state, this.now())) { this.stop(); return; }
        if (time - this.last < this.frameMs) { this.queue(this.frameMs - (time - this.last)); return; }
        try {
            const dt = Math.min(.1, Math.max(0, (time - this.last) / 1000));
            this.last = time;
            this.draw(dt, (time - this.started) / 1000);
            this.queue(this.frameMs);
        } catch { this.stop(); }
    }

    draw(dt, elapsed) {
        const ctx = this.ctx, w = this.canvas.width, h = this.canvas.height, condition = this.state.condition;
        ctx.clearRect(0, 0, w, h);
        ctx.fillStyle = this.ink; ctx.strokeStyle = this.ink; ctx.lineWidth = .8;
        for (const p of this.particles) {
            if (condition === 'rainy' || condition === 'thunderstorm') {
                p.y = (p.y + dt * 1.3) % 1; p.x = (p.x + dt * .008) % 1;
                ctx.globalAlpha = .36; ctx.beginPath(); ctx.moveTo(p.x * w, p.y * h); ctx.lineTo(p.x * w - 2, p.y * h + 7); ctx.stroke();
            } else if (condition === 'snowy') {
                p.y = (p.y + dt * .12) % 1;
                ctx.globalAlpha = .55; ctx.beginPath(); ctx.arc(p.x * w + Math.sin(elapsed * .4 + p.phase) * 5, p.y * h, p.size, 0, Math.PI * 2); ctx.fill();
            } else if (condition === 'cloudy' || condition === 'foggy') {
                p.x = (p.x + dt * .003) % 1;
                ctx.globalAlpha = condition === 'foggy' ? .09 : .15;
                ctx.beginPath(); ctx.ellipse(p.x * w, p.y * h, condition === 'foggy' ? w * .25 : 38 * p.size, condition === 'foggy' ? 8 : 10 * p.size, 0, 0, Math.PI * 2); ctx.fill();
            } else if (condition === 'clear-night') {
                ctx.globalAlpha = .22 + .12 * Math.sin(elapsed * .4 + p.phase);
                ctx.beginPath(); ctx.arc(p.x * w, p.y * h, p.size * .65, 0, Math.PI * 2); ctx.fill();
            } else {
                // Small, slowly breathing sunlight halos, not full-header brightness.
                ctx.fillStyle = '#eab75b'; ctx.globalAlpha = .20 + .04 * Math.sin(elapsed * .15 + p.phase);
                ctx.beginPath(); ctx.ellipse(p.x * w, p.y * h, 18 * p.size, 18 * p.size, 0, 0, Math.PI * 2); ctx.fill();
            }
        }
        if (condition === 'thunderstorm') {
            // One very low-opacity, 2-second glow every 30s, never a flash/strobe.
            const phase = elapsed % 30;
            if (phase >= 15 && phase < 17) {
                ctx.globalAlpha = .025 * Math.sin((phase - 15) * Math.PI / 2) ** 2;
                ctx.fillStyle = '#d3dff0'; ctx.fillRect(w * .12, 0, Math.min(180, w * .2), h);
            }
        }
        ctx.globalAlpha = 1;
    }

    stop() {
        this.running = false;
        if (this.timer !== null) this.win.clearTimeout(this.timer);
        if (this.frame !== null) this.win.cancelAnimationFrame(this.frame);
        if (this.expiry !== null) this.win.clearTimeout(this.expiry);
        if (this.idleTimer !== null) this.win.clearTimeout(this.idleTimer);
        this.timer = this.frame = this.expiry = this.idleTimer = null;
        if (this.canvas) { this.canvas.width = 0; this.canvas.height = 0; this.canvas.remove(); }
        this.canvas = this.ctx = null; this.particles = [];
    }

    destroy() {
        this.destroyed = true; this.stop();
        this.observer?.disconnect(); this.resize?.disconnect(); this.theme?.disconnect(); this.occlusion?.disconnect();
        this.listeners.forEach(remove => remove()); this.listeners = [];
    }
}

export function installWeatherHeader(win = globalThis.window, doc = globalThis.document) {
    if (!win || !doc || win.__tpzWeatherHeaderInstalled || !win.IntersectionObserver || !win.MutationObserver || !win.matchMedia) return;
    win.__tpzWeatherHeaderInstalled = true;
    let current = null;
    const stop = () => { current?.destroy(); current = null; };
    const read = () => {
        try { return JSON.parse(doc.querySelector('[data-tpz-header-weather]')?.dataset.weather ?? 'null'); } catch { return null; }
    };
    const start = (state = read()) => {
        stop();
        if (!validWeather(state)) return;
        const header = [...doc.querySelectorAll('.tpz-accounting-topbar, .fi-topbar')].find(el => el.getBoundingClientRect().height > 0);
        if (!header) return;
        try { current = new WeatherHeader(header, state, { window: win, document: doc }); } catch { stop(); }
    };
    doc.addEventListener('livewire:navigating', stop);
    doc.addEventListener('livewire:navigated', () => start());
    win.addEventListener('header-weather-settings-saved', event => start(event.detail?.state ?? null));
    if (doc.readyState === 'loading') doc.addEventListener('DOMContentLoaded', () => start(), { once: true });
    else start();
}
