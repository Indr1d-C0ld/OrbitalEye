// Cronologia a corsie: node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const T = require('../public/assets/js/timeline-chart.js');
const DAY = 86400000;

test('estremi: tutti gli eventi, anche la fine di quelli lunghi, e almeno 30 giorni', () => {
  const [a, b] = T.span([{ date: '2026-01-10' }]);
  assert.ok(b - a >= 30 * DAY && a < Date.parse('2026-01-10') && b > Date.parse('2026-01-11'));
  const [c, d] = T.span([{ date: '2025-01-01' }, { date: '2025-06-01', until: '2026-02-01' }]);
  assert.ok(c < Date.parse('2025-01-02') && d > Date.parse('2026-02-01'));
});

test('segni: quelli che si toccherebbero diventano uno, con tutti i suoi eventi', () => {
  const x = (t) => (t - Date.parse('2026-01-01T12:00:00Z')) / DAY * 4; // 4 pixel al giorno
  const e = (date, until) => ({ date, until });
  const m = T.marks([e('2026-03-01'), e('2026-01-01'), e('2026-01-03'), e('2026-01-20', '2026-02-20'), e('2026-02-01')], x);
  assert.deepStrictEqual(m.map((k) => k.events.length), [2, 2, 1]);
  assert.strictEqual(m[1].x1, x(Date.parse('2026-02-20T12:00:00Z')), 'un evento dentro un periodo non lo accorcia');
});

test('asse: lunedì sui periodi brevi, mesi e anni sui lunghi', () => {
  globalThis.SeriesChart = require('../public/assets/js/series-chart.js');
  const at = (s) => Date.parse(s + 'T00:00:00Z');
  assert.deepStrictEqual(T.ticks(at('2026-12-01'), at('2026-12-30')).map(([, l]) => l), ['07/12', '14/12', '21/12', '28/12']);
  assert.deepStrictEqual(T.ticks(at('2026-01-10'), at('2026-07-20')).map(([, l]) => l), ['feb', 'mar', 'apr', 'mag', 'giu', 'lug']);
});
