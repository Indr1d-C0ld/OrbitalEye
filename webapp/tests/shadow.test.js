// Altezza dall'ombra: node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const S = require('../public/assets/js/shadow.js');

const near = (a, b, tol, msg) => assert.ok(Math.abs(a - b) <= tol, `${msg || ''} atteso ${b} ± ${tol}, ottenuto ${a}`);
const tan = (d) => Math.tan((d * Math.PI) / 180);

test('altezza del sole: mezzogiorno di solstizio ed equinozio', () => {
  near(S.solarElevationDeg(51.4779, 0, new Date('2024-06-20T12:02:00Z')), 61.96, 0.3);
  near(S.solarElevationDeg(0, 0, new Date('2024-03-20T12:07:00Z')), 90, 0.5);
});

test('ora nota: un valore solo', () => {
  const sun = S.sunRange(37.4, 14.9, '2024-06-21', '09:36');
  assert.strictEqual(sun[0], sun[1]);
  near(S.heightRange(10, sun)[0], 10 * tan(sun[0]), 1e-9);
  assert.match(S.label(10, sun, '10.0 m'), /^altezza ≈ [\d.]+ m \(ombra 10\.0 m, sole [\d.]+°\)$/);
});

test('ora non nota: intervallo sulle ore solari del posto, non sulle 10:00 UTC', () => {
  // Shanghai, solstizio d'inverno: alle 10:00 UTC è sera. Il valore vero (10:30 solari) sta nell'intervallo.
  const sun = S.sunRange(31.2, 121.5, '2024-12-21', '');
  const real = S.solarElevationDeg(31.2, 121.5, new Date('2024-12-21T02:24:00Z'));
  assert.ok(sun[0] < real && real < sun[1], `${sun} non contiene ${real}`);
  assert.ok(sun[0] > 20, 'il sole di metà mattina non è al tramonto');
  // Ovunque, anche dove le 10:30 locali cadono in un altro giorno UTC.
  for (const lon of [-175, -115, 0, 56, 178]) {
    const r = S.sunRange(36, lon, '2024-06-21', null);
    near(r[1], 90 - 36 + 23.44, 1, 'mezzogiorno a ' + lon);
    assert.ok(r[0] > 45 && r[0] < r[1]);
  }
  assert.match(S.label(10, sun, '10.0 m'), /^altezza ≈ [\d.]+–[\d.]+ m \(ombra 10\.0 m, sole [\d.]+–[\d.]+°, ora non nota\)$/);
});

test('sole troppo basso o data mancante: nessuna altezza', () => {
  assert.strictEqual(S.heightRange(10, S.sunRange(78, 15, '2024-12-21', '')), null);
  assert.strictEqual(S.label(10, S.sunRange(37, 15, '2024-06-21', '23:00'), '10.0 m'), null);
  assert.strictEqual(S.sunRange(37, 15, '', '10:00'), null);
  assert.strictEqual(S.sunRange(37, 15, '2024-06-21', 'xx'), null);
});

test('ombra corretta: l\'altezza nell\'etichetta si aggiorna, il resto no', () => {
  for (const time of ['09:36', '']) {
    const sun = S.sunRange(37.4, 14.9, '2024-06-21', time);
    const before = S.label(10, sun, '10.0 m');
    const after = S.relabel('Hangar: ' + before, 20, '20.0 m');
    const [, h1] = /≈ ([\d.]+)/.exec(before), [, h2] = /≈ ([\d.]+)/.exec(after);
    near(parseFloat(h2), 2 * parseFloat(h1), 0.15);
    assert.ok(after.startsWith('Hangar: altezza') && after.includes('ombra 20.0 m'));
    assert.strictEqual(after.includes('ora non nota'), time === '');
  }
  assert.strictEqual(S.relabel('apertura alare', 20, '20.0 m'), 'apertura alare');
  assert.strictEqual(S.relabel('', 20, '20.0 m'), '');
});
