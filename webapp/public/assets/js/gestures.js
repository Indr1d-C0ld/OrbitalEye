/**
 * Gesti a tocco, uguali sulla mappa, sul confronto e in analisi (map-picker.js,
 * study.js, analyze.js; caricato da partials/head.php): un dito disegna o
 * trascina, due ingrandiscono. Un pinch comincia sempre con un dito solo: il
 * gesto parte al primo movimento, e all'arrivo del secondo dito si annulla.
 */
const OrbitalGestures = (() => {
  const TAP = 6; // px dello schermo

  /**
   * Il gesto a un dito, senza il DOM. `touches` sono le dita sullo schermo.
   *  start(p)   al primo movimento, o al rilascio se è un tocco fermo
   *  move(p), end(p)
   *  cancel()   secondo dito, o il sistema si è preso il gesto: tutto com'era
   * down, move e up dicono se il gesto è loro.
   */
  function oneFinger({ start, move, end, cancel }) {
    let state = 'idle', first = null; // idle, pending, active, aborted
    function abort(left) {
      const active = state === 'active';
      state = left ? 'aborted' : 'idle';
      if (active) cancel();
    }
    return {
      down(touches, p) {
        abort(touches);
        if (touches !== 1) return false;
        state = 'pending';
        first = p;
        return true;
      },
      move(touches, p) {
        if (state !== 'pending' && state !== 'active') return false;
        if (touches !== 1) { abort(touches); return false; }
        if (state === 'pending') { state = 'active'; start(first); }
        move(p);
        return true;
      },
      up(left, p) {
        if (state !== 'pending' && state !== 'active') {
          if (!left) state = 'idle';
          return false;
        }
        if (state === 'pending') start(first);
        state = left ? 'aborted' : 'idle';
        end(p);
        return true;
      },
      cancel: abort,
    };
  }

  /**
   * Gesto a un dito su un elemento. `enabled()` dice se in questo momento il
   * dito è del disegno; `point(touch)` dà il punto nelle coordinate di chi chiama.
   */
  function onDrag(el, { enabled, point, ...handlers }) {
    const g = oneFinger(handlers);
    el.addEventListener('touchstart', (e) => {
      if (e.touches.length === 1 && !enabled()) return;
      if (g.down(e.touches.length, point(e.touches[0]))) e.preventDefault();
    }, { passive: false });
    el.addEventListener('touchmove', (e) => {
      if (g.move(e.touches.length, point(e.touches[0])) && e.cancelable) e.preventDefault();
    }, { passive: false });
    el.addEventListener('touchend', (e) => g.up(e.touches.length, point(e.changedTouches[0])));
    el.addEventListener('touchcancel', (e) => g.cancel(e.touches.length));
  }

  /**
   * Tocco fermo di un dito solo. fn(touch) rende true se lo ha usato: allora il
   * clic che il browser simula subito dopo non parte (l'immagine nel frattempo
   * si è mossa, e cadrebbe su un altro punto).
   */
  function onTap(el, fn) {
    let first = null, still = false, tapped = false;
    const point = (t) => [t.clientX, t.clientY];
    const near = (p) => Math.hypot(p[0] - first[0], p[1] - first[1]) <= TAP;
    const g = oneFinger({
      start(p) { first = p; still = true; },
      move(p) { still = still && near(p); },
      end(p) { tapped = still && near(p); },
      cancel() {},
    });
    el.addEventListener('touchstart', (e) => { g.down(e.touches.length, point(e.touches[0])); }, { passive: true });
    el.addEventListener('touchmove', (e) => { g.move(e.touches.length, point(e.touches[0])); }, { passive: true });
    el.addEventListener('touchcancel', (e) => g.cancel(e.touches.length));
    el.addEventListener('touchend', (e) => {
      tapped = false;
      g.up(e.touches.length, point(e.changedTouches[0]));
      if (tapped && fn(e.changedTouches[0]) && e.cancelable) e.preventDefault();
    });
  }

  /**
   * Il dito che scorre sull'immagine fa scorrere la pagina? Sì, quando lì non
   * ha altro da fare (modalità Sposta, immagine intera): un'immagine alta
   * quanto lo schermo altrimenti è una trappola. Vedi .page-scroll in style.css.
   */
  function pageScroll(viewport, on) {
    viewport.classList.toggle('page-scroll', on);
  }

  return { TAP, oneFinger, onDrag, onTap, pageScroll };
})();

if (typeof module !== 'undefined') module.exports = OrbitalGestures;
