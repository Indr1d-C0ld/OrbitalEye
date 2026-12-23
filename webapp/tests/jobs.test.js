// Attesa dei lavori in background (common.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/common.js'), 'utf8');

/** common.js con un orologio finto: ogni attesa scorre subito. replies: una funzione per richiesta. */
function page(replies) {
  let now = 0, reloads = 0, calls = 0;
  const node = () => ({ appendChild() {}, addEventListener() {}, classList: { add() {}, remove() {}, toggle() {} }, style: {}, dataset: {}, setAttribute() {}, textContent: '' });
  const document = { ...node(), createElement: node, createTextNode: (t) => t, querySelector: () => null, querySelectorAll: () => [], getElementById: () => null, body: node() };
  const window = { addEventListener() {}, location: { reload: () => { reloads++; } } };
  const context = vm.createContext({
    document, window, console, URLSearchParams, FormData, localStorage: { getItem: () => null, setItem() {} },
    Date: { now: () => now },
    setTimeout: (fn, ms) => { now += ms || 0; setImmediate(fn); },
    clearTimeout() {}, setInterval: () => 0, clearInterval() {},
    fetch: async () => { const r = replies(calls++, now); if (r instanceof Error) throw r; return { ok: r.status === 200, status: r.status, json: async () => r.body }; },
  });
  vm.runInContext(source + '\n;globalThis.api = { waitJob, reloadWhenFree };', context);
  return { ...context.api, status: node, get reloads() { return reloads; }, get now() { return now; } };
}
const job = { id: 1, status: 'running', progress: 10 };
const done = { status: 200, body: { job: { id: 1, status: 'done', result: 'ok' } } };

test('lavoro: due minuti senza rete non lo danno per fallito', async () => {
  const p = page((i, now) => (now < 120000 ? new TypeError('Failed to fetch') : done));
  assert.strictEqual(await p.waitJob(job, p.status()), 'ok');
});

test('lavoro: eliminato o sessione scaduta, si smette subito', async () => {
  const p = page(() => ({ status: 404, body: { error: 'Lavoro non trovato' } }));
  await assert.rejects(p.waitJob(job, p.status()), /Lavoro non trovato/);
  assert.ok(p.now < 5000);
});

test('lavoro: server irraggiungibile, prima o poi lo si dice', async () => {
  const p = page(() => ({ status: 502, body: {} }));
  await assert.rejects(p.waitJob(job, p.status()), /può essere finito lo stesso/);
});

test('ricarica: non mentre un altro lavoro è in corso', async () => {
  let finish = false;
  const p = page(() => (finish ? done : { status: 200, body: { job } }));
  const running = p.waitJob(job, p.status());
  const status = p.status();
  assert.strictEqual(p.reloadWhenFree(status, 'Caricato.'), false);
  assert.match(status.textContent, /altro lavoro in corso/);
  finish = true;
  await running;
  assert.strictEqual(p.reloadWhenFree(status, 'Caricato.'), true);
  await new Promise(setImmediate);
  assert.strictEqual(p.reloads, 1);
});
