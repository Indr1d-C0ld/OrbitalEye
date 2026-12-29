// Regolazioni sui pixel (image-adjust.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const ImageAdjust = require('../public/assets/js/image-adjust.js');

const NEUTRAL = { brightness: 100, contrast: 100, saturate: 100, sharpen: 0, gamma: 1 };
const px = (...rgb) => Uint8ClampedArray.from([...rgb, 255]);
const adjusted = (data, change, w = 1, h = 1) => { ImageAdjust.apply(data, w, h, { ...NEUTRAL, ...change }); return Array.from(data); };

test('regolazioni: ai valori neutri l\'immagine non cambia', () => {
  assert.deepStrictEqual(adjusted(px(12, 130, 251), {}), [12, 130, 251, 255]);
});

test('regolazioni: il limite a 255 vale dopo ogni passo, come nei filtri del browser', () => {
  // 200 × 2 = 400 → 255; (255 − 128) × 0,5 + 128 = 191,5. Con un solo limite alla fine: 255.
  assert.deepStrictEqual(adjusted(px(200, 200, 200), { brightness: 200, contrast: 50 }), [192, 192, 192, 255]);
});

test('regolazioni: senza saturazione resta la luminanza, il gamma schiarisce', () => {
  assert.deepStrictEqual(adjusted(px(255, 0, 0), { saturate: 0 }), [54, 54, 54, 255]);
  assert.strictEqual(adjusted(px(64, 64, 64), { gamma: 2 })[0], Math.round(Math.sqrt(64 / 255) * 255));
});

test('nitidezza: l\'uniforme resta com\'è, un punto risalta, l\'opacità non si tocca', () => {
  const flat = new Uint8ClampedArray(9 * 4).fill(90);
  assert.deepStrictEqual(adjusted(flat.slice(), { sharpen: 50 }, 3, 3), Array.from(flat));
  const dot = flat.slice();
  dot.set([120, 120, 120], 4 * 4);
  const out = adjusted(dot, { sharpen: 50 }, 3, 3);
  assert.deepStrictEqual([out[4 * 4], out[1 * 4], out[0], out[4 * 4 + 3]], [240, 60, 90, 90]);
  assert.strictEqual(ImageAdjust.sharpenKernel(50).reduce((a, b) => a + b), 1);
});

test('sfondo trasparente: il colore sparisce, quello lontano resta, in mezzo sfuma', () => {
  const data = Uint8ClampedArray.from([255, 255, 255, 255, 0, 0, 0, 255, 200, 200, 200, 255]);
  ImageAdjust.chromaKey(data, '#ffffff', 20);
  assert.strictEqual(data[3], 0);
  assert.strictEqual(data[7], 255);
  assert.ok(data[11] > 0 && data[11] < 255);
});
