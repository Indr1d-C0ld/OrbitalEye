// Client delle API (request.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/request.js'), 'utf8');

/** @param {Function} reply (url, options) => {status, body} | Error  @param {boolean[]} answers risposte a "Riprovare?" */
function page(reply, answers = []) {
  const calls = [], asked = [];
  const context = vm.createContext({
    window: { confirm: (text) => { asked.push(text); return answers.shift() || false; } },
    fetch: async (url, options) => {
      calls.push({ url, options });
      const r = reply(calls.length);
      if (r instanceof Error) throw r;
      return { ok: r.status < 400, status: r.status, json: async () => (typeof r.body === 'string' ? JSON.parse(r.body) : r.body) };
    },
  });
  vm.runInContext(source + '\n;globalThis.api = { apiRequest, saveOrRetry };', context);
  return { ...context.api, calls, asked };
}

test('richiesta: GET senza corpo, POST con, e il metodo che si chiede', async () => {
  const p = page(() => ({ status: 200, body: { ok: true } }));
  assert.strictEqual((await p.apiRequest('api/a.php')).ok, true);
  await p.apiRequest('api/a.php', { x: 1 });
  await p.apiRequest('api/a.php', { x: 1 }, 'PUT');
  await p.apiRequest('api/a.php?id=1', null, 'DELETE');
  assert.deepStrictEqual(p.calls.map((c) => (c.options ? c.options.method : 'GET')), ['GET', 'POST', 'PUT', 'DELETE']);
  assert.strictEqual(p.calls[1].options.body, '{"x":1}');
  assert.strictEqual(p.calls[3].options.body, undefined);
});

test('richiesta: errori in italiano, con lo stato', async () => {
  await assert.rejects(page(() => new TypeError('Failed to fetch')).apiRequest('x'), (e) => /il server non risponde/.test(e.message) && e.status === undefined);
  await assert.rejects(page(() => ({ status: 404, body: { error: 'Annotazione non trovata' } })).apiRequest('x'), (e) => e.message === 'Annotazione non trovata' && e.status === 404);
  await assert.rejects(page(() => ({ status: 500, body: '<html>' })).apiRequest('x'), (e) => /risposta non valida.*500/.test(e.message) && e.status === 500);
  await assert.rejects(page(() => ({ status: 503, body: null })).apiRequest('x'), /errore 503/);
});

test('salvataggio: si riprova con gli stessi dati, finché riesce', async () => {
  const p = page((n) => (n < 3 ? new TypeError('x') : { status: 200, body: { id: 7 } }), [true, true]);
  const saved = await p.saveOrRetry('Annotazione non salvata', () => p.apiRequest('api/annotations.php', { label: 'Hangar' }));
  assert.strictEqual(saved.id, 7);
  assert.strictEqual(p.asked.length, 2);
  assert.match(p.asked[0], /^Annotazione non salvata: il server non risponde/);
  assert.ok(p.calls.every((c) => c.options.body === '{"label":"Hangar"}'));
});

test('salvataggio: se si rinuncia si ferma', async () => {
  const p = page(() => new TypeError('x'), [false]);
  assert.strictEqual(await p.saveOrRetry('X', () => p.apiRequest('x', {})), undefined);
  assert.strictEqual(p.calls.length, 1);
});
