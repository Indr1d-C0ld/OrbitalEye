// Misure sull'immagine (measure.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const OrbitalMeasure = require('../public/assets/js/measure.js');

const near = (a, b, tol = 1e-9) => assert.ok(Math.abs(a - b) <= tol, `${a} invece di ${b}`);

test('misure: ogni asse con la sua scala', () => {
  near(OrbitalMeasure.distance(100, 0, 0.5, 0.8), 50);
  near(OrbitalMeasure.distance(0, 100, 0.5, 0.8), 80);
  near(OrbitalMeasure.distance(30, 40, 1, 1), 50);
  assert.strictEqual(OrbitalMeasure.distance(30, 40, null, null), null, 'scala non nota');
});

test('misure: in una ripresa ruotata si torna agli assi della scala', () => {
  // A 90° l'orizzontale dell'immagine è la verticale del terreno.
  near(OrbitalMeasure.distance(100, 0, 0.5, 0.8, 90), 80);
  near(OrbitalMeasure.horizontal(0.5, 0.8, 90), 0.8);
  near(OrbitalMeasure.horizontal(0.5, 0.8, 0), 0.5);
  near(OrbitalMeasure.distance(100, 0, 0.7, 0.7, 33), 70, 1e-9);
});

test('barra di scala: valori tondi', () => {
  assert.deepStrictEqual([1.2, 3, 6, 8, 47, 180, 1300].map(OrbitalMeasure.nice), [1, 2, 5, 10, 50, 200, 1000]);
  assert.deepStrictEqual([0, -5, NaN, Infinity, null].map(OrbitalMeasure.nice), [1, 1, 1, 1, 1]);
});

test('misure: come si scrivono, anche senza scala', () => {
  assert.deepStrictEqual([12.34, 999.94, 1500, null, NaN].map(OrbitalMeasure.format), ['12.3 m', '999.9 m', '1.50 km', '— (scala non nota)', '— (scala non nota)']);
});
