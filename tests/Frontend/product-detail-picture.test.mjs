import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import test from 'node:test';
import vm from 'node:vm';

const template = readFileSync(new URL('../../resources/views/components/products/detail-picture.blade.php', import.meta.url), 'utf8');
const expression = template.match(/x-data="([\s\S]*?)">/)[1];

function fixture(points, unavailable = false, outputSize = [320, 224]) {
    const pixels = new Uint8ClampedArray(800 * 800 * 4).fill(255);
    for (const [x, y, color = 20] of points) {
        const offset = (y * 800 + x) * 4;
        pixels[offset] = color;
    }
    const before = pixels.slice();
    const draws = [];
    const document = { createElement: () => ({
        getContext: () => ({
            drawImage() {},
            getImageData() {
                if (unavailable) throw new Error('Canvas unavailable');
                return { data: pixels };
            },
        }),
    }) };
    const component = vm.runInNewContext(`(${expression})`, { document });
    component.$refs = {
        photo: { complete: true, naturalWidth: 800, naturalHeight: 800, src: '/product-images/123' },
        fitted: { width: outputSize[0], height: outputSize[1], getContext: () => ({ fillRect() {}, drawImage: (...args) => draws.push(args) }) },
    };
    component.fit();
    assert.deepEqual(pixels, before);
    assert.equal(component.$refs.photo.src, '/product-images/123');
    return { component, draw: draws[0] };
}

test('wide white margins are fitted without losing the laptop or pale edge pixels', () => {
    const { component, draw } = fixture([[275, 325], [524, 474], [270, 320, 254], [529, 479, 254]]);
    assert.equal(component.ready, true);
    const [, x, y, width, height, dx, dy, drawnWidth, drawnHeight] = draw;
    assert.ok(x < 270 && y < 320 && x + width > 529 && y + height > 479);
    assert.ok(dx >= 8 && dy >= 8 && dx + drawnWidth <= 312 && dy + drawnHeight <= 216);
    assert.ok(250 * drawnWidth / width / 2 > 120); // Visible laptop at 160px CSS width, previously about 41px.
    assert.ok(Math.abs(drawnWidth / drawnHeight - width / height) < 1e-9);
});

test('tight framing retains all four source edges and the original aspect ratio', () => {
    const { component, draw } = fixture([[0, 0], [799, 0], [0, 799], [799, 799]]);
    assert.equal(component.ready, true);
    assert.deepEqual(draw.slice(1, 5), [0, 0, 800, 800]);
    assert.equal(draw[7], draw[8]);
});

test('a white image or unavailable canvas keeps the full original image fallback', () => {
    assert.equal(fixture([]).component.ready, false);
    assert.equal(fixture([[100, 100]], true).component.ready, false);
});

test('80 by 60 list preview makes a padded laptop readable while retaining pale edges', () => {
    const { component, draw } = fixture([[275, 325], [524, 474], [270, 320, 254], [529, 479, 254]], false, [160, 120]);
    assert.equal(component.ready, true);
    const [, x, y, width, height, dx, dy, drawnWidth, drawnHeight] = draw;
    assert.ok(x < 270 && y < 320 && x + width > 529 && y + height > 479);
    assert.ok(250 * drawnWidth / width / 2 > 60); // Actual laptop, not just its 80px container.
    assert.ok(dx >= 8 && dy >= 8 && dx + drawnWidth <= 152 && dy + drawnHeight <= 112);
    assert.ok(Math.abs(drawnWidth / drawnHeight - width / height) < 1e-9);
    const tight = fixture([[0, 0], [799, 0], [0, 799], [799, 799]], false, [160, 120]);
    assert.deepEqual(tight.draw.slice(1, 5), [0, 0, 800, 800]);
});
