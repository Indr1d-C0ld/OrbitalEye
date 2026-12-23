// Token della sessione sulle fetch (security.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../public/assets/js/security.js'), 'utf8');

function page(token = 'abc') {
  const calls = [];
  const window = { location: { origin: 'https://casa.test' }, fetch: async (input, init) => { calls.push({ input, headers: new Headers((init && init.headers) || {}), init }); } };
  const document = { baseURI: 'https://casa.test/orbitaleye/study.php', querySelector: () => (token ? { content: token } : null) };
  vm.runInContext(source, vm.createContext({ window, document, URL, Headers, Request }));
  return { fetch: window.fetch, calls };
}

test('token: sulle richieste che modificano, con le intestazioni già presenti', async () => {
  const p = page();
  await p.fetch('api/delete.php', { method: 'post', headers: { 'Content-Type': 'application/json' }, body: '{}' });
  assert.strictEqual(p.calls[0].headers.get('X-CSRF-Token'), 'abc');
  assert.strictEqual(p.calls[0].headers.get('Content-Type'), 'application/json');
  assert.strictEqual(p.calls[0].init.body, '{}');
  await p.fetch(new Request('https://casa.test/orbitaleye/api/zones.php', { method: 'DELETE' }));
  assert.strictEqual(p.calls[1].headers.get('X-CSRF-Token'), 'abc');
});

test('token: mai nelle letture né verso altri siti', async () => {
  const p = page();
  await p.fetch('api/jobs.php?id=1');
  await p.fetch('https://nominatim.openstreetmap.org/search?q=x', { method: 'POST' });
  await p.fetch('//altro.test/api/', { method: 'POST' });
  assert.deepStrictEqual(p.calls.map((c) => c.headers.get('X-CSRF-Token')), [null, null, null]);
});
