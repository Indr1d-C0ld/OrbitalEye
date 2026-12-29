// Zoom e spostamento (zoom-pan.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const { ZoomPan, createZoomPan } = require('../public/assets/js/zoom-pan.js');

global.OrbitalGestures = require('../public/assets/js/gestures.js');

/** Riquadro finto 400 × 300: ascoltatori, classi e stile. */
function fakeSurface(extra = {}) {
  const on = {}, classes = new Set();
  const viewport = {
    clientWidth: 400, clientHeight: 300, classes,
    classList: { add: (c) => classes.add(c), remove: (c) => classes.delete(c), toggle: (c, v) => (v ? classes.add(c) : classes.delete(c)) },
    addEventListener(type, fn) { (on[type] = on[type] || []).push(fn); },
    getBoundingClientRect: () => ({ left: 10, top: 20 }),
    fire(type, e) { (on[type] || []).forEach((fn) => fn({ preventDefault() {}, ...e })); },
  };
  return { viewport, content: { style: { setProperty() {} } }, ...extra };
}
function fakeWindow() {
  const on = {};
  global.window = { addEventListener(type, fn) { (on[type] = on[type] || []).push(fn); } };
  return (type, e) => (on[type] || []).forEach((fn) => fn(e));
}
const at = (clientX, clientY) => ({ clientX, clientY });

test('zoom: il punto sotto il cursore resta dov\'è', () => {
  const before = { scale: 2, tx: -100, ty: -50 };
  const after = ZoomPan.zoomAt(before, 150, 120, 5, 400, 300);
  const point = (v) => [(150 - v.tx) / v.scale, (120 - v.ty) / v.scale];
  point(before).forEach((c, i) => assert.ok(Math.abs(c - point(after)[i]) < 1e-9));
});

test('zoom: l\'immagine copre sempre il riquadro', () => {
  assert.deepStrictEqual(ZoomPan.clamp({ scale: 2, tx: 50, ty: -900 }, 400, 300), { scale: 2, tx: 0, ty: -300 });
  assert.deepStrictEqual(ZoomPan.centre(0, 1, 4, 400, 300), { scale: 4, tx: 0, ty: -900 });
});

test('zoom: due riquadri, una sola inquadratura, entro il massimo', () => {
  fakeWindow();
  const seen = [], left = fakeSurface({ lookOnly: true }), right = fakeSurface();
  const z = createZoomPan([left, right], { maxScale: 10, onChange: (s, dragging) => seen.push([s, dragging]) });
  assert.deepStrictEqual(seen, [], 'chi lo crea non è ancora pronto a ridisegnare');
  left.viewport.fire('wheel', { ...at(210, 170), deltaY: -1 });
  assert.strictEqual(z.getScale(), 1.25);
  assert.strictEqual(left.content.style.transform, right.content.style.transform);
  for (let i = 0; i < 30; i++) z.zoomIn();
  assert.strictEqual(z.getScale(), 10);
  assert.strictEqual(seen.at(-1)[0], 10);
  z.reset();
  assert.strictEqual(right.content.style.transform, 'translate(0px, 0px) scale(1)');
});

test('trascinamento: solo ingrandita e in modalità Sposta, e dice quando finisce', () => {
  const fire = fakeWindow();
  const seen = [], s = fakeSurface();
  const z = createZoomPan([s], { onChange: (scale, dragging) => seen.push(dragging) });
  const drag = () => { s.viewport.fire('mousedown', { button: 0, ...at(200, 150) }); fire('mousemove', at(180, 140)); fire('mouseup', {}); };
  drag();
  assert.deepStrictEqual(seen, [], 'intera non si sposta');
  z.focus(0.5, 0.5);
  const before = z.getView();
  drag();
  assert.deepStrictEqual(seen, [false, true, false]);
  assert.ok(Math.abs(z.getView().cx - before.cx - 20 / 1600) < 1e-9);
  z.setMode('annotate');
  drag();
  assert.strictEqual(seen.length, 3, 'in disegno il trascinamento è di chi disegna');
});

test('tocco: due dita ingrandiscono in ogni modalità, e la pagina scorre solo se intera', () => {
  fakeWindow();
  const left = fakeSurface({ lookOnly: true }), right = fakeSurface();
  const z = createZoomPan([left, right]);
  const scrolls = () => [left, right].map((s) => s.viewport.classes.has('page-scroll'));
  assert.deepStrictEqual(scrolls(), [true, true]);
  z.setMode('annotate');
  assert.deepStrictEqual(scrolls(), [true, false]);
  right.viewport.fire('touchstart', { touches: [at(100, 100), at(200, 100)] });
  right.viewport.fire('touchmove', { touches: [at(50, 100), at(250, 100)] });
  right.viewport.fire('touchend', { touches: [] });
  assert.strictEqual(z.getScale(), 2);
  assert.deepStrictEqual(scrolls(), [false, false]);
});

test('inquadratura: andata e ritorno, regione, parte visibile', () => {
  fakeWindow();
  const z = createZoomPan([fakeSurface()]);
  z.setView({ scale: 3, cx: 0.4, cy: 0.6 });
  const v = z.getView();
  assert.ok(Math.abs(v.cx - 0.4) < 1e-9 && Math.abs(v.cy - 0.6) < 1e-9 && v.scale === 3);
  z.focusRegion(900, 400, 100, 100, 2000, 1500);
  const seen = z.visible();
  assert.ok(seen.x < 180 && seen.x + seen.w > 200 && seen.y < 80 && seen.y + seen.h > 100, 'la regione si vede tutta');
  z.focusRegion(1, 1, 1, 1, 0, 0);
  assert.strictEqual(z.visible().x, seen.x, 'immagine non ancora caricata');
});
