/**
 * Zoom e spostamento di un'immagine nel suo riquadro: rotellina, trascinamento,
 * pinch, pulsanti. Lo usano lo stage dei confronti (study.js) e l'analisi
 * (analyze.js), dove due riquadri affiancati condividono la stessa inquadratura.
 * Il visore A/B ha il suo (ab-viewer.js): lì le proporzioni sono libere.
 *
 * L'immagine a scala 1 riempie il riquadro in larghezza e altezza; tx e ty sono
 * i pixel di schermo di cui è spostata.
 *
 * In node (test): module.exports = { ZoomPan, createZoomPan }.
 */
const ZoomPan = {
  /** Spostamento consentito: l'immagine copre sempre tutto il riquadro. */
  clamp({ scale, tx, ty }, vw, vh) {
    return {
      scale,
      tx: Math.max(Math.min(0, vw - vw * scale), Math.min(0, tx)),
      ty: Math.max(Math.min(0, vh - vh * scale), Math.min(0, ty)),
    };
  },
  /** Ingrandisce tenendo fermo sullo schermo il punto (px, py) del riquadro. */
  zoomAt(view, px, py, scale, vw, vh) {
    const k = scale / view.scale;
    return ZoomPan.clamp({ scale, tx: px - (px - view.tx) * k, ty: py - (py - view.ty) * k }, vw, vh);
  },
  /** Porta al centro il punto (cx, cy) dell'immagine, in frazioni. */
  centre(cx, cy, scale, vw, vh) {
    return ZoomPan.clamp({ scale, tx: vw / 2 - cx * vw * scale, ty: vh / 2 - cy * vh * scale }, vw, vh);
  },
};

/**
 * @param {object[]} surfaces riquadri con la stessa inquadratura: { viewport, content },
 *   e lookOnly: true dove non si disegna (intera, l'immagine lascia sempre
 *   scorrere la pagina)
 * @param {object} opts
 *   maxScale  ingrandimento massimo (predefinito 8)
 *   enabled   fn(): c'è un'immagine da ingrandire? (per la rotellina)
 *   onChange  fn(scala, trascinando): dopo ogni cambio; trascinando è vero
 *             finché il dito o il mouse non si alza
 */
function createZoomPan(surfaces, opts = {}) {
  const STEP = 1.25, WHOLE = 1.001; // fino a qui l'immagine è intera
  const maxScale = opts.maxScale || 8;
  const enabled = opts.enabled || (() => true);
  const main = surfaces[surfaces.length - 1].viewport;
  let view = { scale: 1, tx: 0, ty: 0 };
  let mode = 'pan'; // 'pan' o una modalità di disegno, che si tiene il trascinamento

  const limit = (scale) => Math.max(1, Math.min(maxScale, scale));

  // In disegno un dito traccia; altrimenti, se l'immagine è intera, scorre la pagina.
  function syncMode() {
    surfaces.forEach(({ viewport, lookOnly }) => {
      viewport.classList.toggle('mode-pan', mode === 'pan');
      OrbitalGestures.pageScroll(viewport, view.scale <= WHOLE && (mode === 'pan' || !!lookOnly));
    });
  }

  function show() {
    surfaces.forEach(({ content }) => {
      content.style.transform = `translate(${view.tx}px, ${view.ty}px) scale(${view.scale})`;
      content.style.setProperty('--zoom', view.scale);
    });
    syncMode();
  }

  function set(next, dragging = false) {
    view = next;
    show();
    if (opts.onChange) opts.onChange(view.scale, dragging);
  }

  function zoomAt(viewport, x, y, scale) {
    const to = limit(scale);
    if (to !== view.scale) set(ZoomPan.zoomAt(view, x, y, to, viewport.clientWidth, viewport.clientHeight));
  }

  function centre(cx, cy, scale) {
    set(ZoomPan.centre(cx, cy, limit(scale), main.clientWidth, main.clientHeight));
  }

  surfaces.forEach(({ viewport }) => {
    viewport.addEventListener('wheel', (e) => {
      if (!enabled()) return;
      e.preventDefault();
      const rect = viewport.getBoundingClientRect();
      zoomAt(viewport, e.clientX - rect.left, e.clientY - rect.top, view.scale * (e.deltaY < 0 ? STEP : 1 / STEP));
    }, { passive: false });

    // ---------- Trascinamento: mouse, o un dito ----------
    let from = null; // { x, y, tx, ty }
    const start = (p) => {
      if (mode !== 'pan' || view.scale <= WHOLE) return;
      from = { x: p.clientX, y: p.clientY, tx: view.tx, ty: view.ty };
      viewport.classList.add('panning');
    };
    const drag = (p) => set(ZoomPan.clamp({ scale: view.scale, tx: from.tx + p.clientX - from.x, ty: from.ty + p.clientY - from.y },
      viewport.clientWidth, viewport.clientHeight), true);
    const stop = () => {
      if (!from) return;
      from = null;
      viewport.classList.remove('panning');
      if (opts.onChange) opts.onChange(view.scale, false);
    };
    viewport.addEventListener('mousedown', (e) => { if (e.button === 0) start(e); });
    window.addEventListener('mousemove', (e) => { if (from) drag(e); });
    window.addEventListener('mouseup', stop);

    // ---------- Tocco: un dito trascina, due ingrandiscono in ogni modalità ----------
    let pinch = null; // { distance, scale } all'arrivo del secondo dito
    const distance = (t) => Math.hypot(t[0].clientX - t[1].clientX, t[0].clientY - t[1].clientY);
    viewport.addEventListener('touchstart', (e) => {
      if (e.touches.length === 1) start(e.touches[0]);
      if (e.touches.length === 2) pinch = { distance: distance(e.touches), scale: view.scale };
    }, { passive: true });
    viewport.addEventListener('touchmove', (e) => {
      if (from && e.touches.length === 1) {
        e.preventDefault();
        drag(e.touches[0]);
      } else if (pinch && e.touches.length === 2) {
        e.preventDefault();
        const a = e.touches[0], b = e.touches[1];
        const rect = viewport.getBoundingClientRect();
        zoomAt(viewport, (a.clientX + b.clientX) / 2 - rect.left, (a.clientY + b.clientY) / 2 - rect.top, pinch.scale * (distance(e.touches) / pinch.distance));
      }
    }, { passive: false });
    ['touchend', 'touchcancel'].forEach((type) => viewport.addEventListener(type, (e) => {
      stop();
      if (e.touches.length < 2) pinch = null;
    }));
  });
  show();

  const step = (k) => zoomAt(main, main.clientWidth / 2, main.clientHeight / 2, view.scale * k);
  return {
    zoomIn() { step(STEP); },
    zoomOut() { step(1 / STEP); },
    reset() { set({ scale: 1, tx: 0, ty: 0 }); },
    setMode(m) { mode = m; syncMode(); },
    getScale() { return view.scale; },
    /** Angolo in alto a sinistra e lati della parte visibile, in pixel dell'immagine a scala 1. */
    visible() {
      return { x: -view.tx / view.scale, y: -view.ty / view.scale, w: main.clientWidth / view.scale, h: main.clientHeight / view.scale };
    },
    // Inquadratura {scale, cx, cy} (vedi ab-viewer.js): ingrandimento e punto
    // al centro in frazioni, valida in qualunque visore della stessa immagine.
    getView() {
      const vw = main.clientWidth, vh = main.clientHeight;
      return vw && vh ? { scale: view.scale, cx: (vw / 2 - view.tx) / (vw * view.scale), cy: (vh / 2 - view.ty) / (vh * view.scale) } : { scale: 1, cx: 0.5, cy: 0.5 };
    },
    setView(v) { centre(v.cx, v.cy, v.scale); },
    focus(fx, fy, minScale = 4) { centre(fx, fy, Math.max(view.scale, minScale)); },
    /** Inquadra una regione in pixel dell'immagine originale (natW × natH), con un po' di margine attorno. */
    focusRegion(x, y, w, h, natW, natH) {
      if (!natW || !natH) return;
      const PAD = 2.2; // in multipli della regione
      const vw = main.clientWidth, vh = main.clientHeight;
      const rw = Math.max(1, (w / natW) * vw), rh = Math.max(1, (h / natH) * vh);
      centre((x / natW * vw + rw / 2) / vw, (y / natH * vh + rh / 2) / vh, Math.min(vw / (rw * PAD), vh / (rh * PAD)));
    },
  };
}

if (typeof module !== 'undefined') module.exports = { ZoomPan, createZoomPan };
