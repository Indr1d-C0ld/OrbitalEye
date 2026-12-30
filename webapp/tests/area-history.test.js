// Storico dell'area (area-history.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
global.OrbitalText = require('../public/assets/js/text.js');
const H = require('../public/assets/js/area-history.js');

const row = (date, plane, zones) => ({ date, counts: plane === null ? null : { plane, helicopter: 0, ship: 1 }, zones });
const bars = (svg) => [...svg.matchAll(/<rect x="([\d.]+)" y="([\d.]+)" width="([\d.]+)" height="([\d.]+)"([^>]*)><title>([^<]+)/g)].map((m) => ({ x: +m[1], h: +m[4], partial: /opacity/.test(m[5]), title: m[6] }));

test('storico: conteggi dell\'area intera, della zona e quando la zona non si può applicare', () => {
  const r = row('2026-01-01', 7, { 4: { counts: { plane: 2 }, coverage: 'partial' } });
  assert.strictEqual(H.countsOf(r, '').counts.plane, 7);
  assert.deepStrictEqual(H.countsOf(r, '4'), { counts: { plane: 2 }, coverage: 'partial' });
  assert.deepStrictEqual(H.countsOf(r, '9'), { counts: null, coverage: 'nogeo' });
  assert.deepStrictEqual(H.countsOf(row('2026-01-01', null), '4'), { counts: null, coverage: 'full' });
});

test('storico: tipi identificati con il numero solo se più d\'uno', () => {
  assert.strictEqual(H.types({ 'P-8 Poseidon': 2, 'C-130': 1 }), 'P-8 Poseidon ×2, C-130');
  assert.strictEqual(H.types(null), '');
});

test('storico: barre in ordine di data, alte quanto i conteggi, senza le riprese senza data o senza rilevamento', () => {
  const rows = [row('2020-01-01', 10), row('2024-01-01', 5), row(null, 99), row('2022-01-01', null)];
  const planes = bars(H.chart(rows, '', 'velivoli')).filter((b) => /aerei/.test(b.title));
  assert.deepStrictEqual(planes.map((b) => b.title), ['2020-01-01: 10 aerei', '2024-01-01: 5 aerei']);
  assert.ok(planes[0].x < planes[1].x && Math.abs(planes[0].h - 2 * planes[1].h) < 1e-9);
});

test('storico: una sola data al centro, e la zona coperta in parte si vede', () => {
  const one = H.chart([row('2024-06-01', 3, { 4: { counts: { ship: 1 }, coverage: 'partial' } })], '4', 'navi');
  const [bar] = bars(one);
  assert.ok(bar.partial && /zona coperta solo in parte/.test(bar.title) && bar.x > 330 && bar.x < 390);
  assert.match(one, />2024</);
});

test('storico: niente da disegnare, si dice perché', () => {
  assert.match(H.chart([row('2024-06-01', null)], '', 'navi'), /quando almeno una ripresa/);
});
