// Versioni storiche di Esri (wayback-versions.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const { group } = require('../public/assets/js/wayback-versions.js');

const versions = (...releases) => releases.map((release) => ({ release, date: `20${release}-01-01` }));
const releases = (groups) => groups.map((g) => [g.version.release, g.same.map((v) => v.release)]);

test('versioni: consecutive con la stessa acquisizione in un gruppo solo, la più recente davanti', () => {
  assert.deepStrictEqual(releases(group(versions(26, 25, 24, 23), { 26: 'x', 25: 'x', 24: 'x', 23: 'y' })), [[26, [25, 24]], [23, []]]);
});

test('versioni: la stessa immagine tornata dopo un\'altra resta una riga sua', () => {
  assert.deepStrictEqual(releases(group(versions(26, 25, 24), { 26: 'x', 25: 'y', 24: 'x' })), [[26, []], [25, []], [24, []]]);
});

test('versioni: senza impronta (data non letta) non si raggruppa', () => {
  assert.deepStrictEqual(releases(group(versions(26, 25, 24), { 26: null, 25: null })), [[26, []], [25, []], [24, []]]);
  assert.deepStrictEqual(group([], {}), []);
});
