// Stima dei tasselli (tile-estimate.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const fs = require('node:fs');
const path = require('node:path');
const T = require('../public/assets/js/tile-estimate.js');

const AREA = [16.0, 41.0, 16.01, 41.008]; // circa 840 × 890 m

test('tasselli: i tetti sono quelli del servizio di analisi', () => {
  const read = (file) => fs.readFileSync(path.join(__dirname, '../../python-service/app/core', file), 'utf8');
  const limit = (source, name) => Number(source.match(new RegExp(`^${name} = ([\\d_]+)`, 'm'))[1].replaceAll('_', ''));
  assert.strictEqual(T.MAX_TILES, limit(read('tiles_client.py'), 'MAX_TILES'));
  assert.strictEqual(T.MAX_SIDE, limit(read('tiles_client.py'), 'MAX_SIDE'));
  assert.strictEqual(T.MAX_PIXELS, limit(read('utils.py'), 'MAX_IMAGE_PIXELS'));
});

test('tasselli: a ogni zoom in più i pixel raddoppiano per lato e i metri per pixel si dimezzano', () => {
  const a = T.measure(AREA, 15), b = T.measure(AREA, 16);
  assert.ok(Math.abs(b.w / a.w - 2) < 1e-9 && Math.abs(b.h / a.h - 2) < 1e-9 && Math.abs(a.mpp / b.mpp - 2) < 1e-9);
  // Pixel quadrati a terra: 0,01° di longitudine a 41° sono 840 m.
  assert.ok(Math.abs(b.w * b.mpp - 840) < 5 && Math.abs(b.h * b.mpp - 890) < 5, `${b.w * b.mpp} × ${b.h * b.mpp}`);
});

test('tasselli: più grandi (WMS), stessa risoluzione e griglia più rada', () => {
  const small = T.measure(AREA, 18), big = T.measure(AREA, 18, 512);
  assert.deepStrictEqual([big.w, big.h, big.mpp], [small.w, small.h, small.mpp]);
  assert.ok(big.tiles < small.tiles / 2);
});

test('tasselli: lo zoom proposto è il più alto che ci sta', () => {
  const wide = [16.0, 41.0, 16.3, 41.2];
  const z = T.largest(wide, 20);
  assert.ok(T.measure(wide, z).fits && !T.measure(wide, z + 1).fits, String(z));
  assert.strictEqual(T.largest(AREA, 17), 17); // mai oltre quello della fonte
  assert.strictEqual(T.largest([-180, -85, 180, 85], 20) >= 1, true);
});
