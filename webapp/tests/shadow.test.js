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

/** Azimut del sole con un'altra strada (declinazione ed equazione del tempo di Spencer), per controllare la prima. */
function spencerAzimuth(lat, lon, date) {
  const rad = Math.PI / 180;
  const start = Date.UTC(date.getUTCFullYear(), 0, 1);
  const hours = date.getUTCHours() + date.getUTCMinutes() / 60;
  const g = (2 * Math.PI * (Math.floor((date - start) / 86400000) + (hours - 12) / 24)) / 365;
  const eot = 229.18 * (0.000075 + 0.001868 * Math.cos(g) - 0.032077 * Math.sin(g) - 0.014615 * Math.cos(2 * g) - 0.040849 * Math.sin(2 * g));
  const decl = 0.006918 - 0.399912 * Math.cos(g) + 0.070257 * Math.sin(g) - 0.006758 * Math.cos(2 * g) + 0.000907 * Math.sin(2 * g) - 0.002697 * Math.cos(3 * g) + 0.00148 * Math.sin(3 * g);
  const ha = ((hours * 60 + eot + 4 * lon) / 4 - 180) * rad;
  const p = lat * rad;
  const zen = Math.acos(Math.sin(p) * Math.sin(decl) + Math.cos(p) * Math.cos(decl) * Math.cos(ha));
  const az = Math.acos(Math.max(-1, Math.min(1, (Math.sin(p) * Math.cos(zen) - Math.sin(decl)) / (Math.cos(p) * Math.sin(zen))))) / rad;
  return Math.sin(ha) > 0 ? (az + 180) % 360 : (540 - az) % 360;
}
const minutes = (hhmm) => +hhmm.slice(0, 2) * 60 + +hhmm.slice(3);

test('direzione del sole: come una seconda formula, in tutto il mondo', () => {
  for (const [lat, lon] of [[52, 5], [37.4, 14.9], [34, -118.5], [-33.9, 151.2], [-51.7, -57.9]]) {
    for (const day of ['2024-03-20', '2024-06-21', '2024-11-05']) {
      for (const h of [9, 10.5, 13]) {
        const t = new Date(Date.parse(day + 'T00:00:00Z') + (h - lon / 15) * 3600e3);
        const diff = Math.abs(((S.sunPosition(lat, lon, t).azimuth - spencerAzimuth(lat, lon, t) + 540) % 360) - 180);
        assert.ok(diff < 0.8, `${lat},${lon} ${day} ${h}: ${diff}`);
      }
    }
  }
});

test('ora dall\'ombra: si ritrova quella di partenza', () => {
  for (const [lat, lon, day, time] of [[37.4, 14.9, '2024-06-21', '09:36'], [34.05, -118.5, '2025-01-08', '18:42'], [-33.9, 151.2, '2024-12-01', '00:20'], [65, 25, '2024-04-10', '09:50']]) {
    const az = S.sunPosition(lat, lon, new Date(`${day}T${time}:00Z`)).azimuth;
    const found = S.timesFromAzimuth(lat, lon, day, az, 1);
    assert.strictEqual(found.length, 1);
    near(minutes(found[0].time), minutes(time), 1, `${lat},${lon}`);
    assert.ok(found[0].usual && minutes(found[0].from) < minutes(time) && minutes(time) < minutes(found[0].to));
  }
});

test('ora dall\'ombra: più soluzioni ai tropici, nessuna dove il sole non arriva', () => {
  // Quando il sole passa a nord dello zenit l'azimut torna sui suoi passi.
  const two = S.timesFromAzimuth(8, 100, '2024-06-21', 67.5, 0.15);
  assert.strictEqual(two.length, 2);
  assert.ok(two[0].solar > two[1].solar, 'prima quella più vicina a metà mattina');
  // Alle nostre latitudini il sole non sta mai a nord; di notte non ci sono ombre.
  assert.deepStrictEqual(S.timesFromAzimuth(45, 10, '2024-12-21', 0, 3), []);
  assert.deepStrictEqual(S.timesFromAzimuth(45, 10, '', 180, 3), []);
  // Al pomeriggio: si trova, ma non è un'ora da satellite.
  const late = S.timesFromAzimuth(45, 10, '2024-06-21', 280, 1);
  assert.strictEqual(late[0].usual, false);
});

test('direzione dall\'ombra tracciata: opposta al sole, più precisa se è lunga', () => {
  near(S.sunFromShadow(-10, 10, 50).azimuth, 135, 1e-9); // ombra a nord-ovest, sole a sud-est
  near(S.sunFromShadow(0, 10, 50).azimuth, 180, 1e-9);
  assert.ok(S.sunFromShadow(0, 10, 200).tolerance < 1.1 && S.sunFromShadow(0, 10, 10).tolerance > 10);
});
