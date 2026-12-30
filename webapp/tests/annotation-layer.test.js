// Disegno di annotazioni, misure e scala (annotation-layer.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
global.AnnotationShapes = require('../public/assets/js/annotation-shapes.js');
global.OrbitalMeasure = require('../public/assets/js/measure.js');
const Layer = require('../public/assets/js/annotation-layer.js');

/** Contesto finto: ricorda ciò che si disegna. Ogni carattere è largo 6 px a grandezza 10. */
function sheet() {
  const seen = { texts: [], dots: 0, rects: [], strokes: 0 };
  return {
    seen,
    measureText(t) { return { width: t.length * 0.6 * parseFloat(this.font) }; },
    fillText(t, x, y) { seen.texts.push([t, x, y]); },
    arc() { seen.dots++; },
    strokeRect(...r) { seen.rects.push(r); },
    stroke() { seen.strokes++; },
    beginPath() {}, closePath() {}, moveTo() {}, lineTo() {}, fill() {}, setLineDash() {}, save() {}, restore() {},
  };
}
const HANGAR = { shape_type: 'rect', coords: { x: 0.5, y: 0.5, w: 0.1, h: 0.2 }, label: 'Hangar' };
const FENCE = { shape_type: 'polygon', coords: { points: [[0.1, 0.1], [0.2, 0.1], [0.2, 0.2]] } };
const SPAN = { x1: 10, y1: 50, x2: 90, y2: 50, distanceM: 35.8, label: 'apertura' };
const drawn = (o, w = 200, h = 100) => {
  const ctx = sheet();
  Layer.draw(ctx, w, h, { annotations: [], measurements: [], format: (m) => m + ' m', k: 1, ...o });
  return ctx.seen;
};

test('disegno: a piena risoluzione tutto è nello stesso punto, più grande', () => {
  const o = { annotations: [HANGAR], measurements: [SPAN] };
  const screen = drawn(o), file = drawn({ ...o, k: 4 }, 800, 400);
  assert.deepStrictEqual(file.rects[0], screen.rects[0].map((v) => v * 4));
  file.texts.forEach(([t, x, y], i) => {
    assert.strictEqual(t, screen.texts[i][0]);
    assert.ok(Math.abs(x - screen.texts[i][1] * 4) < 1e-9 && Math.abs(y - screen.texts[i][2] * 4) < 1e-9);
  });
  assert.strictEqual(screen.texts[1][0], 'apertura — 35.8 m');
});

test('disegno: in un file niente maniglie; a schermo solo quelle della modalità', () => {
  const o = { annotations: [HANGAR, FENCE], measurements: [SPAN] };
  const dots = (mode) => drawn({ ...o, live: mode && { mode, radius: 5 } }).dots;
  assert.deepStrictEqual([null, 'pan', 'annotate', 'measure'].map(dots), [0, 0, 4 + 3, 2]);
});

test('disegno: le scritte restano dentro l\'immagine, a destra e in alto', () => {
  const edge = { ...HANGAR, coords: { x: 0.95, y: 0, w: 0.05, h: 0.1 }, label: 'altezza stimata da un\'ombra' };
  const [, x, y] = drawn({ annotations: [edge] }).texts[0];
  assert.ok(x >= 3 && x + edge.label.length * 6.6 <= 200, String(x));
  assert.strictEqual(y, 11);
});

test('disegno: l\'alone di un\'annotazione senza etichetta non passa agli oggetti rilevati', () => {
  const ctx = sheet();
  Layer.draw(ctx, 100, 100, { annotations: [FENCE, { ...HANGAR, label: '' }], measurements: [], format: String, k: 1, live: { mode: 'pan', radius: 5 } });
  assert.strictEqual(ctx.shadowBlur, 0);
});

test('disegno: una forma con un solo punto non si disegna, quella in corso sì', () => {
  assert.strictEqual(drawn({ annotations: [{ shape_type: 'polyline', coords: { points: [[0.5, 0.5]] }, label: 'x' }] }).texts.length, 0);
  assert.strictEqual(drawn({ live: { mode: 'annotate', radius: 5, draftColor: '#fff', draft: { shape: 'polygon', points: [[1, 1], [2, 2]] } } }).dots, 2);
});

test('rilevati: numero ed esito della verifica; il contorno misurato solo se è affidabile', () => {
  const square = [[0.1, 0.1], [0.2, 0.1], [0.2, 0.2], [0.1, 0.2]];
  const objects = [
    { n: 1, class: 'plane', polygon: square, silhouette: { quality: 'ok', outline: square } },
    { n: 2, class: 'ship', polygon: square, hull: { quality: 'media', outline: square } },
    { n: 3, class: 'plane', polygon: square, silhouette: { quality: 'scarsa', outline: square } },
  ];
  const ctx = sheet();
  Layer.detections(ctx, 100, 100, { objects, selected: 1, marks: { 0: '✓', 2: '✗' } });
  assert.deepStrictEqual(ctx.seen.texts.map((t) => t[0]), ['#1 ✓', '#2', '#3 ✗']);
  assert.strictEqual(ctx.seen.strokes, 3 + 2);
});

test('scala: una distanza tonda, circa un quinto di ciò che si vede', () => {
  const label = (width, metersPerPx) => {
    const ctx = sheet();
    Layer.scaleBar(ctx, { x: 10, y: 90, width, metersPerPx, unit: 1 });
    return ctx.seen.texts.map((t) => t[0]).join();
  };
  assert.deepStrictEqual([label(500, 0.5), label(50, 0.5), label(500, 20), label(500, NaN)], ['50 m', '5 m', '2 km', '']);
});
