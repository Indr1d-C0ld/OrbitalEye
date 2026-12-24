// Geometria del visore A/B (public/assets/js/ab-viewer.js).
const test = require('node:test');
const assert = require('node:assert');
const V = require('../public/assets/js/ab-viewer.js');

test('immagine intera nel riquadro, qualunque proporzione', () => {
  assert.deepStrictEqual(V.fit(2, 1000, 500), [1000, 500]);
  assert.deepStrictEqual(V.fit(1, 1000, 500), [500, 500]);
  assert.deepStrictEqual(V.fit(4, 1000, 500), [1000, 250]);
});

test('spostamento: centrata se più piccola del riquadro, senza bordi vuoti se più grande', () => {
  assert.strictEqual(V.clampCentre(0.1, 400, 500), 0.5);
  assert.strictEqual(V.clampCentre(0.1, 1000, 500), 0.25);
  assert.strictEqual(V.clampCentre(0.95, 1000, 500), 0.75);
  assert.strictEqual(V.clampCentre(0.6, 1000, 500), 0.6);
});

test('il punto scelto finisce al centro del riquadro', () => {
  const [tx, ty] = V.place(0.3, 0.7, 2000, 1000, 800, 600);
  assert.strictEqual(tx + 0.3 * 2000, 400);
  assert.strictEqual(ty + 0.7 * 1000, 300);
});
