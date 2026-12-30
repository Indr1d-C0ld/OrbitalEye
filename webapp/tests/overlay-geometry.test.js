// Immagine sovrapposta (overlay-geometry.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const G = require('../public/assets/js/overlay-geometry.js');

const SIZE = [800, 500];
const plain = { cx: 0.5, cy: 0.5, baseWFrac: 0.4, baseHFrac: 0.4, scale: 1, rotation: 0, skewX: 0, skewY: 0, opacity: 0.7 };
const twisted = { ...plain, cx: 0.4, cy: 0.6, scale: 1.3, rotation: 33, skewX: 20, skewY: -12 };
const close = (actual, expected, what) => actual.forEach((v, i) => assert.ok(Math.abs(v - expected[i]) < 1e-6, `${what || ''} ${actual} ≠ ${expected}`));

test('sovrapposta: alla partenza il lato maggiore è il 40% e le proporzioni sono quelle vere, su qualunque tela', () => {
  for (const size of [[800, 500], [300, 900], [500, 500]]) {
    for (const aspect of [3, 1, 0.25]) {
      const { baseWFrac, baseHFrac } = G.fit(aspect, size);
      assert.ok(Math.abs((baseWFrac * size[0]) / (baseHFrac * size[1]) - aspect) < 1e-9, `${size} ${aspect}`);
      assert.strictEqual(Math.max(baseWFrac, baseHFrac), 0.4);
    }
  }
});

test('sovrapposta: dalla tela all\'immagine e ritorno, anche ruotata e inclinata', () => {
  for (const [x, y] of [[0, 0], [40, -25], [-120, 80]]) close(G.toLocal(twisted, SIZE, ...G.toCanvas(twisted, SIZE, x, y)), [x, y]);
});

test('sovrapposta: maniglie dove si vedono gli angoli, e quella di rotazione sempre alla stessa distanza a schermo', () => {
  const at1 = G.handles(plain, SIZE, 1), at4 = G.handles(plain, SIZE, 4);
  close(at1.corners.nw, [240, 150]);
  close(at1.corners.se, [560, 350]);
  close(at1.rotate, [400, 122]);
  close(at4.rotate, [400, 143]); // 28 px a schermo, a 4× sono 7 della tela
  close(at1.opacity, [240 + 0.7 * 320, 378]);
});

test('sovrapposta: ogni maniglia si prende nel suo punto, il corpo no', () => {
  const h = G.handles(twisted, SIZE, 2);
  const all = { rotate: h.rotate, opacity: h.opacity, ...h.corners, ...h.edges };
  for (const [name, [x, y]] of Object.entries(all)) assert.strictEqual(G.hit(twisted, SIZE, 2, x + 2, y - 2, 7), name);
  assert.strictEqual(G.hit(twisted, SIZE, 2, 320, 300, 7), null);
});

test('sovrapposta: trascinare una maniglia dov\'è già non cambia nulla', () => {
  // Gli angoli ignorano l'inclinazione: si provano senza.
  const straight = { ...twisted, skewX: 0, skewY: 0 };
  const cases = [
    [twisted, 'opacity', ['opacity', 0.7]],
    [twisted, 'n', ['skewX', 20]], [twisted, 's', ['skewX', 20]], [twisted, 'w', ['skewY', -12]], [twisted, 'e', ['skewY', -12]],
    [straight, 'se', ['scale', 1.3]], [straight, 'nw', ['scale', 1.3]],
  ];
  for (const [o, handle, expected] of cases) {
    const h = G.handles(o, SIZE, 1);
    const [key, value] = G.drag(o, SIZE, handle, ...(h.corners[handle] || h.edges[handle] || h[handle]));
    assert.strictEqual(key, expected[0], handle);
    assert.ok(Math.abs(value - expected[1]) < 1e-6, `${handle}: ${value}`);
  }
});

test('sovrapposta: rotazione verso il puntatore, sempre fra -180 e 180', () => {
  const angle = (x, y) => G.drag(plain, SIZE, 'rotate', x, y)[1];
  assert.deepStrictEqual([angle(400, 100), angle(600, 250), angle(400, 400)], [0, 90, 180]);
  assert.ok(Math.abs(angle(200, 250) - -90) < 1e-9);
});

test('sovrapposta: scala, inclinazione e opacità restano nei limiti dei cursori', () => {
  assert.deepStrictEqual(G.drag(plain, SIZE, 'se', 400, 250), ['scale', 0.1]);
  assert.deepStrictEqual(G.drag(plain, SIZE, 'se', 9000, 9000), ['scale', 3]);
  assert.deepStrictEqual(G.drag(plain, SIZE, 'n', 5000, 150), ['skewX', -45]);
  assert.deepStrictEqual(G.drag(plain, SIZE, 'opacity', -50, 378), ['opacity', 0]);
  assert.deepStrictEqual(G.drag(plain, SIZE, 'opacity', 5000, 378), ['opacity', 1]);
});
