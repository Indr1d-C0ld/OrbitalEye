// Annotazioni e misure sotto il puntatore (annotation-shapes.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const S = require('../public/assets/js/annotation-shapes.js');

const SIZE = [1000, 500];
const rect = (x, y, w, h) => ({ shape_type: 'rect', coords: { x, y, w, h } });
const BASE = rect(0.1, 0.1, 0.8, 0.8); // una base intera
const HANGAR = { coords: { x: 0.12, y: 0.12, w: 0.02, h: 0.04 } }; // salvata prima che esistesse shape_type
const ROAD = { shape_type: 'polyline', coords: { points: [[0.2, 0.2], [0.5, 0.9]] } };

test('annotazioni: preso un angolo, resta fermo quello opposto', () => {
  const cases = [[100, 50, [900, 450]], [900, 50, [100, 450]], [100, 450, [900, 50]], [900, 450, [100, 50]]];
  for (const [x, y, fixed] of cases) {
    const hit = S.corner([ROAD, BASE], SIZE, x + 3, y - 3, 8);
    assert.strictEqual(hit.ann, BASE);
    hit.fixed.forEach((v, i) => assert.ok(Math.abs(v - fixed[i]) < 1e-9, `${hit.fixed}`));
  }
  assert.strictEqual(S.corner([BASE], SIZE, 500, 250, 8), null);
});

test('annotazioni: un rettangolo grande si sposta dal bordo, dentro si può disegnare', () => {
  assert.strictEqual(S.body([BASE], SIZE, 105, 250, 8), BASE);
  assert.strictEqual(S.body([BASE], SIZE, 500, 250, 8), null);
  assert.strictEqual(S.body([BASE], SIZE, 95, 250, 8), null); // appena fuori
});

test('annotazioni: fra due sovrapposte si prende la più piccola, in qualunque ordine', () => {
  for (const list of [[BASE, HANGAR], [HANGAR, BASE]]) assert.strictEqual(S.body(list, SIZE, 122, 62, 30), HANGAR);
});

test('annotazioni: vertici delle spezzate ed estremi delle misure, mai i rettangoli', () => {
  assert.deepStrictEqual(S.vertex([BASE, ROAD], SIZE, 502, 449, 8), { ann: ROAD, idx: 1 });
  assert.strictEqual(S.vertex([BASE], SIZE, 100, 50, 8), null);
  assert.strictEqual(S.vertex([{ shape_type: 'polygon', coords: null }], SIZE, 0, 0, 8), null);
  const m = { x1: 10, y1: 10, x2: 200, y2: 100 };
  assert.deepStrictEqual(S.endpoint([m], 12, 9, 8), { m, end: 1 });
  assert.deepStrictEqual(S.endpoint([m], 199, 104, 8), { m, end: 2 });
  assert.strictEqual(S.endpoint([m], 100, 55, 8), null);
});

test('annotazioni: spostata oltre il bordo resta intera dentro l\'immagine', () => {
  assert.deepStrictEqual(S.moved({ x: 0.1, y: 0.1, w: 0.25, h: 0.5 }, SIZE, 5000, -30), { x: 0.75, y: 0, w: 0.25, h: 0.5 });
  assert.deepStrictEqual(S.moved({ x: 0.1, y: 0.1, w: 0.25, h: 0.5 }, SIZE, 200, 100), { x: 0.2, y: 0.2, w: 0.25, h: 0.5 });
});

test('annotazioni: un trascinamento vale in qualunque verso', () => {
  for (const [a, b] of [[[10, 20], [40, 60]], [[40, 60], [10, 20]], [[40, 20], [10, 60]]]) assert.deepStrictEqual(S.between(a, b), [10, 20, 30, 40]);
  assert.deepStrictEqual(S.fractions([100, 50, 500, 250], SIZE), { x: 0.1, y: 0.1, w: 0.5, h: 0.5 });
});

test('ritaglio: pixel interi, dentro l\'immagine, mai vuoto', () => {
  assert.deepStrictEqual(S.nativeRect([100, 50, 250, 125], SIZE, [3000, 1500]), { sx: 300, sy: 150, sw: 750, sh: 375 });
  assert.deepStrictEqual(S.nativeRect([0, 0, 1000, 500], SIZE, [333, 777]), { sx: 0, sy: 0, sw: 333, sh: 777 });
  assert.deepStrictEqual(S.nativeRect([999.9, 499.9, 0.1, 0.1], SIZE, [100, 100]), { sx: 99, sy: 99, sw: 1, sh: 1 });
});
