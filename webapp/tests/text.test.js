// Testo per le pagine (text.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const { esc, comma, date, dateTime, metres, parseMetres } = require('../public/assets/js/text.js');

test('testo: un\'etichetta non può scrivere HTML, e un valore mancante è vuoto', () => {
  assert.strictEqual(esc('<img src="x" onerror=\'a&b\'>'), '&lt;img src=&quot;x&quot; onerror=&#39;a&amp;b&#39;&gt;');
  assert.deepStrictEqual([esc(null), esc(undefined), esc(0)], ['', '', '0']);
});

test('metri: un decimale e la virgola, "—" se mancano', () => {
  assert.deepStrictEqual([metres(35.79), metres(12), metres(0), metres(null), metres(undefined)], ['35,8', '12', '0', '—', '—']);
});

test('metri scritti a mano: virgola o punto, mai zero, negativi o parole', () => {
  assert.deepStrictEqual(['12,9', '12.9', ' 7 ', '0', '-3', 'dieci', '', null].map(parseMetres), [12.9, 12.9, 7, null, null, null, null, null]);
});

test('date: come si leggono in Italia, senza spostarle di fuso', () => {
  assert.deepStrictEqual([date('2026-12-05'), date('2026-12-05T23:50:31Z'), dateTime('2026-12-05T23:50:31Z')], ['05/12/2026', '05/12/2026', '05/12/2026 23:50']);
  assert.deepStrictEqual([date(null), date(''), dateTime(undefined)], ['—', '—', '—']);
  assert.strictEqual(comma(2.5), '2,5');
});
