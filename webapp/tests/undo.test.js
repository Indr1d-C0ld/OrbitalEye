// Pila dell'annulla (undo.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const { createUndoStack } = require('../public/assets/js/undo.js');

test('annulla: dall\'ultima, e dice quante ne restano', async () => {
  const seen = [], done = [];
  const u = createUndoStack((s) => seen.push(`${s.size}${s.running ? ' in corso' : ''}`));
  u.push(() => done.push('prima'));
  u.push(() => done.push('seconda'));
  assert.strictEqual(await u.undo(), true);
  assert.strictEqual(await u.undo(), true);
  assert.strictEqual(await u.undo(), false);
  assert.deepStrictEqual(done, ['seconda', 'prima']);
  assert.deepStrictEqual(seen, ['1', '2', '2 in corso', '1', '1 in corso', '0']);
});

test('annulla senza rete: la voce resta, e riprovando riesce', async () => {
  let offline = true, done = 0;
  const u = createUndoStack();
  u.push(async () => { if (offline) throw new Error('il server non risponde'); done++; });
  assert.strictEqual(await u.undo(), false);
  offline = false;
  assert.strictEqual(await u.undo(), true);
  assert.strictEqual(done, 1);
});

test('annulla: due volte di fila mentre la prima è in corso, se ne fa una', async () => {
  let free, done = 0;
  const wait = new Promise((ok) => { free = ok; });
  const u = createUndoStack();
  u.push(() => { done++; });
  u.push(async () => { await wait; done++; });
  const first = u.undo();
  assert.strictEqual(await u.undo(), false);
  free();
  assert.strictEqual(await first, true);
  assert.strictEqual(done, 1);
});

test('annulla: una voce arrivata nel frattempo non viene persa', async () => {
  let free;
  const wait = new Promise((ok) => { free = ok; }), done = [];
  const u = createUndoStack();
  u.push(async () => { await wait; done.push('vecchia'); });
  const first = u.undo();
  u.push(() => { done.push('nuova'); });
  free();
  await first;
  await u.undo();
  assert.deepStrictEqual(done, ['vecchia', 'nuova']);
});

test('annulla: ciò che sul server non c\'è più non blocca le voci sotto', async () => {
  let done = 0;
  const u = createUndoStack();
  u.push(() => { done++; });
  u.push(async () => { throw Object.assign(new Error('non trovata'), { status: 404 }); });
  assert.strictEqual(await u.undo(), false);
  assert.strictEqual(await u.undo(), true);
  assert.strictEqual(done, 1);
});
