// Verifiche e oggetti rilevati (detection-reviews.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const R = require('../public/assets/js/detection-reviews.js');
const { cases } = require('./detection-match.json'); // gli stessi di DetectionQualityTest.php

const square = ([x, y, r]) => ({ polygon: [[x - r, y - r], [x + r, y - r], [x + r, y + r], [x - r, y + r]], label: 'aereo' });
const review = ([center_x, center_y, radius]) => ({ center_x, center_y, radius });

for (const c of cases) {
  test('verifiche: ' + c.name, () => {
    assert.deepStrictEqual(R.match(c.objects.map(square), c.reviews.map(review)), Object.fromEntries(Object.entries(c.matched)));
  });
}

test('conteggi: tolti gli scartati, con la classe confermata e gli aggiunti a mano', () => {
  const objects = [{ label: 'aereo' }, { label: 'aereo' }, { label: 'nave' }, { label: 'aereo' }];
  const reviews = [{ verdict: 'rejected' }, { verdict: 'confirmed', class: 'helicopter' }, { verdict: 'confirmed', class: 'plane' }, { verdict: 'rejected' }];
  const classes = { plane: 'aereo', helicopter: 'elicottero' };
  const matched = { 0: 0, 1: 1 }; // la terza è aggiunta a mano, la quarta uno scartato non più rilevato
  assert.deepStrictEqual(R.counts(objects, reviews, matched, false, classes), { elicottero: 1, nave: 1, aereo: 2 });
  // Verifica completa: gli oggetti non giudicati sono falsi.
  assert.deepStrictEqual(R.counts(objects, reviews, matched, true, classes), { elicottero: 1, aereo: 1 });
});
