// Filtri del servizio di analisi (enhance-steps.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const EnhanceSteps = require('../public/assets/js/enhance-steps.js');
const contract = require('../../python-service/contract.json');

const box = (checked) => ({ type: 'checkbox', checked, value: 'on' });
const input = (value) => ({ type: 'range', value, listen: [], addEventListener(type, fn) { this.listen.push(fn); } });
const ALL = {
  wb: box(true), denoise: box(true), 'denoise-method': input('bilateral'), 'denoise-strength': input('4'),
  clahe: box(true), 'clahe-clip': input('2.5'), 'clahe-grid': input('8'), 'hist-eq': box(true),
  edge: box(true), 'edge-low': input('50'), 'edge-high': input('150'), 'gamma-enabled': box(true), gamma: input('1.2'),
  sharpen: box(true), 'sharpen-amount': input('0.5'), desaturate: box(true), 'desaturate-amount': input('0.3'),
};

test('filtri: nomi e parametri sono quelli che il servizio accetta', () => {
  const steps = EnhanceSteps.read((name) => ALL[name] || null);
  assert.deepStrictEqual(steps.map((s) => s.filter).sort(), Object.keys(contract.filters).sort());
  steps.forEach((s) => assert.deepStrictEqual(Object.keys(s.params).sort(), [...contract.filters[s.filter]].sort(), s.filter));
});

test('filtri: numeri come numeri, solo quelli spuntati', () => {
  const some = { ...ALL, wb: box(false), 'hist-eq': box(false), edge: box(false), 'gamma-enabled': box(false), sharpen: box(false), desaturate: box(false) };
  assert.deepStrictEqual(EnhanceSteps.read((name) => some[name] || null), [
    { filter: 'denoise', params: { method: 'bilateral', strength: 4 } },
    { filter: 'clahe', params: { clip_limit: 2.5, tile_grid_size: 8 } },
  ]);
});

test('filtri: in analisi il cursore della nitidezza non è una spunta', () => {
  const live = { wb: box(true), sharpen: input('40'), gamma: input('1.4') };
  assert.deepStrictEqual(EnhanceSteps.read((name) => live[name] || null), [{ filter: 'white_balance', params: {} }]);
});

test('filtri: il valore accanto al cursore, e il ritorno a quello iniziale', () => {
  let reset;
  const f = { gamma: input('1.0'), 'val-gamma': { textContent: '1.0' } };
  EnhanceSteps.bindSliders((name) => f[name], ['gamma'], { addEventListener(type, fn) { reset = fn; } });
  f.gamma.value = '2.2';
  f.gamma.listen.forEach((fn) => fn());
  assert.strictEqual(f['val-gamma'].textContent, '2.2');
  reset();
  assert.deepStrictEqual([f.gamma.value, f['val-gamma'].textContent], ['1.0', '1.0']);
});
