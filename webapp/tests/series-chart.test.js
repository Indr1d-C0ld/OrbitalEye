// Grafico delle serie temporali: node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const C = require('../public/assets/js/series-chart.js');

test('asse dei valori: divisioni tonde, tutte dentro gli estremi', () => {
  assert.deepStrictEqual(C.ticks(0, 1), [0, 0.25, 0.5, 0.75, 1]);
  assert.deepStrictEqual(C.ticks(-0.13, 0.52), [0, 0.2, 0.4]);
  for (const [a, b] of [[-17.3, -11.9], [0.0012, 0.0019], [-0.4, 0.9], [3, 3000]]) {
    const t = C.ticks(a, b);
    assert.ok(t.length >= 2 && t.length <= 6 && t[0] >= a && t[t.length - 1] <= b, `${a}…${b}: ${t}`);
  }
  assert.deepStrictEqual(C.ticks(2, 2), [2]);
});

test('estremi: comprendono la fascia dell\'atteso e non esagerano le variazioni minime', () => {
  const [lo, hi] = C.extent([{ value: 0.5, low: 0.3, high: 0.6 }, { value: 0.55, low: null, high: null }], 0.1);
  assert.ok(lo < 0.3 && hi > 0.6);
  const flat = C.extent([{ value: 0.5, low: null, high: null }], 0.2);
  assert.ok(flat[1] - flat[0] >= 0.2 && flat[0] < 0.5 && flat[1] > 0.5);
});

test('asse del tempo: mesi, trimestri o anni secondo la durata', () => {
  const at = (s) => Date.parse(s + 'T00:00:00Z');
  const labels = (a, b) => C.dateTicks(at(a), at(b)).map(C.dateLabel);
  assert.deepStrictEqual(labels('2024-11-10', '2025-02-10'), ['dic', '2025', 'feb']);
  assert.deepStrictEqual(labels('2024-01-01', '2024-12-31'), ['2024', 'apr', 'lug', 'ott']);
  assert.deepStrictEqual(labels('2022-03-05', '2024-03-01'), ['lug', '2023', 'lug', '2024']);
  assert.deepStrictEqual(labels('2020-03-05', '2025-03-01'), ['2021', '2022', '2023', '2024', '2025']);
});

test('linea: si interrompe dove mancano passaggi per mesi', () => {
  const p = ['2024-01-01', '2024-01-11', '2024-06-01', '2024-06-06'].map((date) => ({ date }));
  assert.deepStrictEqual(C.segments(p).map((s) => s.length), [2, 2]);
  assert.deepStrictEqual(C.segments([]), []);
});

test('cursore: il passaggio più vicino', () => {
  const p = ['2024-01-01', '2024-01-11'].map((date) => ({ date }));
  assert.strictEqual(C.nearest(p, C.time('2024-01-07')).date, '2024-01-11');
  assert.strictEqual(C.nearest([], 0), null);
});
