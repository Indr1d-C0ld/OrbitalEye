// Gesti a tocco (gestures.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const G = require('../public/assets/js/gestures.js');

/** Un gesto che annota ciò che gli succede. */
function recorder() {
  const log = [];
  const g = G.oneFinger({
    start: (p) => log.push('start ' + p), move: (p) => log.push('move ' + p),
    end: (p) => log.push('end ' + p), cancel: () => log.push('cancel'),
  });
  return { g, log };
}

test('un dito: parte dal punto toccato, al primo movimento', () => {
  const { g, log } = recorder();
  assert.strictEqual(g.down(1, 'a'), true);
  assert.deepStrictEqual(log, []);
  g.move(1, 'b');
  g.up(0, 'c');
  assert.deepStrictEqual(log, ['start a', 'move b', 'end c']);
});

test('un tocco fermo è un gesto intero (vertice di un poligono)', () => {
  const { g, log } = recorder();
  g.down(1, 'a');
  g.up(0, 'a');
  assert.deepStrictEqual(log, ['start a', 'end a']);
});

test('pinch: se il primo dito non si è mosso non succede niente', () => {
  const { g, log } = recorder();
  g.down(1, 'a');
  assert.strictEqual(g.down(2, 'a'), false);
  g.move(2, 'b');
  g.up(1, 'b');
  g.up(0, 'b');
  assert.deepStrictEqual(log, []);
});

test('pinch a disegno iniziato: si annulla una volta, e non riparte col dito rimasto', () => {
  const { g, log } = recorder();
  g.down(1, 'a');
  g.move(1, 'b');
  g.down(2, 'b');
  g.move(2, 'c');
  g.up(1, 'c');
  assert.strictEqual(g.move(1, 'd'), false);
  g.up(0, 'd');
  assert.deepStrictEqual(log, ['start a', 'move b', 'cancel']);
  g.down(1, 'e');
  g.up(0, 'e');
  assert.deepStrictEqual(log.slice(3), ['start e', 'end e'], 'il gesto dopo funziona');
});

test('secondo dito fuori dall\'elemento: lo si scopre dal movimento', () => {
  const { g, log } = recorder();
  g.down(1, 'a');
  g.move(1, 'b');
  g.move(2, 'c');
  g.up(0, 'c');
  assert.deepStrictEqual(log, ['start a', 'move b', 'cancel']);
});

test('gesto interrotto dal telefono (touchcancel): annullato, il successivo è pulito', () => {
  const { g, log } = recorder();
  g.down(1, 'a');
  g.move(1, 'b');
  g.cancel(0);
  g.cancel(0);
  assert.deepStrictEqual(log, ['start a', 'move b', 'cancel']);
  g.down(1, 'c');
  g.move(1, 'd');
  assert.deepStrictEqual(log.slice(3), ['start c', 'move d']);
});

/** Un elemento finto che riceve eventi a tocco. */
function element() {
  const on = {};
  return {
    addEventListener: (type, fn) => { (on[type] ??= []).push(fn); },
    fire(type, touches, changed = touches) {
      const t = ([clientX, clientY]) => ({ clientX, clientY });
      const e = { touches: touches.map(t), changedTouches: changed.map(t), cancelable: true, prevented: false, preventDefault() { this.prevented = true; } };
      (on[type] || []).forEach((fn) => fn(e));
      return e.prevented;
    },
  };
}

test('tocco: usato, il clic simulato non parte; non usato, sì', () => {
  const el = element(), hits = [];
  let used = true;
  G.onTap(el, (t) => { hits.push([t.clientX, t.clientY]); return used; });
  el.fire('touchstart', [[10, 10]]);
  assert.strictEqual(el.fire('touchend', [], [[12, 11]]), true);
  used = false;
  el.fire('touchstart', [[50, 50]]);
  assert.strictEqual(el.fire('touchend', [], [[50, 50]]), false);
  assert.deepStrictEqual(hits, [[12, 11], [50, 50]]);
});

test('tocco: non lo sono un trascinamento, nemmeno se torna al punto di partenza, né un pinch', () => {
  const el = element();
  let hits = 0;
  G.onTap(el, () => { hits++; return true; });
  el.fire('touchstart', [[10, 10]]);
  el.fire('touchmove', [[80, 10]]);
  el.fire('touchend', [], [[10, 10]]);
  el.fire('touchstart', [[10, 10]]);
  el.fire('touchstart', [[10, 10], [90, 90]]);
  el.fire('touchend', [[10, 10]], [[90, 90]]);
  el.fire('touchend', [], [[10, 10]]);
  assert.strictEqual(hits, 0);
});

test('trascinamento: fuori dal disegno il dito resta alla pagina', () => {
  const el = element(), log = [];
  let on = false;
  G.onDrag(el, {
    enabled: () => on, point: (t) => t && t.clientX,
    start: (x) => log.push('start ' + x), move: (x) => log.push('move ' + x), end: (x) => log.push('end ' + x), cancel: () => log.push('cancel'),
  });
  assert.strictEqual(el.fire('touchstart', [[1, 1]]), false);
  assert.strictEqual(el.fire('touchmove', [[2, 1]]), false);
  el.fire('touchend', [], [[2, 1]]);
  on = true;
  assert.strictEqual(el.fire('touchstart', [[3, 1]]), true);
  assert.strictEqual(el.fire('touchmove', [[4, 1]]), true);
  el.fire('touchcancel', [], [[4, 1]]);
  assert.deepStrictEqual(log, ['start 3', 'move 4', 'cancel']);
});
