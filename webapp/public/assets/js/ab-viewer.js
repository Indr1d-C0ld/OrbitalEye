/**
 * Visore A/B: due immagini della stessa area con zoom e spostamento comuni.
 *
 *  - affiancate: due riquadri che si muovono insieme, con il cursore di uno
 *    riportato nell'altro;
 *  - tendina: A a sinistra della linea, B a destra; la linea resta dove la si
 *    mette mentre l'immagine scorre sotto;
 *  - alternanza: A e B una dopo l'altra nello stesso punto. L'occhio coglie
 *    subito ciò che si muove, anche dove una differenza calcolata non arriva;
 *  - dissolvenza: B sopra A con l'opacità a scelta.
 *
 * Le immagini possono avere area, risoluzione e rotazione diverse: la A fa da
 * riferimento, la B le va sopra con la matrice di OrbitalGeo.onto (la stessa
 * posizione a terra finisce nello stesso punto dello schermo).
 *
 * L'inquadratura è {scale, cx, cy}: ingrandimento rispetto all'immagine A
 * intera e punto di A al centro, in frazioni. Non dipende dalla larghezza del
 * riquadro, quindi si passa da un visore all'altro (vedi study.js).
 *
 * In node (test): module.exports = { fit, place, clampCentre }.
 */
const ABGeometry = {
  /** Dimensioni di un'immagine di proporzioni `ratio` che entra per intero in vw × vh. */
  fit(ratio, vw, vh) {
    return vw / vh > ratio ? [vh * ratio, vh] : [vw, vw / ratio];
  },
  /** Centro consentito su un asse: niente bordo vuoto finché l'immagine riempie il riquadro. */
  clampCentre(c, size, view) {
    if (size <= view) return 0.5;
    const half = view / 2 / size;
    return Math.max(half, Math.min(1 - half, c));
  },
  /** Traslazione (px) che porta il punto (cx, cy) al centro del riquadro. */
  place(cx, cy, w, h, vw, vh) {
    return [vw / 2 - cx * w, vh / 2 - cy * h];
  },
};

const AB_MODES = {
  side: ['Affiancate', 'Rotellina per ingrandire, trascina per spostarti: i due riquadri si muovono insieme.'],
  swipe: ['Tendina', 'A sinistra della linea la ripresa A, a destra la B. Trascina la linea per spostarla, l\'immagine per muoverti.'],
  blink: ['Alternanza', 'Le due riprese si alternano nello stesso punto: ciò che è cambiato lampeggia. Spazio ferma e riparte, X passa all\'altra a mano.'],
  fade: ['Dissolvenza', 'Muovi il cursore per passare gradualmente dalla A alla B.'],
};

/**
 * @param {Element} root dove costruire il visore
 * @param {object} opts
 *   modes     modi disponibili (predefinito: tutti)
 *   maxScale  ingrandimento massimo (predefinito 40)
 *   onView    fn(inquadratura) a ogni zoom o spostamento
 *   active    fn(): il visore è quello mostrato? (per la tastiera)
 */
function createABViewer(root, opts = {}) {
  const modes = opts.modes || Object.keys(AB_MODES);
  const maxScale = opts.maxScale || 40;
  const STEP = 1.25;
  root.classList.add('ab-viewer');
  root.innerHTML = `
    <div class="ab-toolbar">
      <div class="mode-toggle" role="group" aria-label="Modo di confronto">${modes.map((m) => `<button type="button" class="mode-btn" data-ab-mode="${m}">${AB_MODES[m][0]}</button>`).join('')}</div>
      <div class="ab-options">
        <label data-for="blink">Ritmo <input type="range" data-ab="speed" min="0.5" max="2.5" step="0.25" value="1"><span class="val" data-ab="speed-val"></span></label>
        <button type="button" class="btn btn-sm" data-for="blink" data-ab="play">⏸ Ferma</button>
        <button type="button" class="btn btn-sm" data-for="blink" data-ab="flip">⇄ Altra ripresa</button>
        <label data-for="fade">A <input type="range" data-ab="fade" min="0" max="100" value="50" aria-label="Dissolvenza fra A e B"> B</label>
      </div>
      <div class="zoom-controls">
        <button type="button" class="btn btn-sm" data-ab="out" title="Riduci zoom">−</button>
        <span class="zoom-level" data-ab="level">100%</span>
        <button type="button" class="btn btn-sm" data-ab="in" title="Aumenta zoom">+</button>
        <button type="button" class="btn btn-sm" data-ab="reset" title="Tutta l'immagine">Reset</button>
      </div>
    </div>
    <div class="ab-panes">
      ${[0, 1].map(() => `<div class="ab-pane">
        ${['a', 'b'].map((k) => `<div class="ab-layer" data-layer="${k}"><div class="ab-content"><img alt="" draggable="false"></div></div>`).join('')}
        <div class="ab-layer ab-top"><div class="ab-content"></div></div>
        <div class="ab-line" role="slider" aria-label="Linea di confronto" aria-valuemin="0" aria-valuemax="100" tabindex="0"></div>
        <div class="ab-cross"></div>
        <span class="ab-tag"></span><span class="ab-tag ab-tag-right"></span>
      </div>`).join('')}
    </div>
    <div class="hint ab-hint"></div>`;

  const q = (name) => root.querySelector(`[data-ab="${name}"]`);
  const panes = Array.from(root.querySelectorAll('.ab-pane')).map((pane) => ({
    pane,
    layers: { a: pane.querySelector('[data-layer="a"]'), b: pane.querySelector('[data-layer="b"]'), top: pane.querySelector('.ab-top') },
    line: pane.querySelector('.ab-line'),
    cross: pane.querySelector('.ab-cross'),
    tags: Array.from(pane.querySelectorAll('.ab-tag')),
  }));
  const contents = Array.from(root.querySelectorAll('.ab-content'));

  let pair = null; // { a: {url, label}, b: {url, label}, ratio, matrix }
  let mode = modes[0];
  let view = { scale: 1, cx: 0.5, cy: 0.5 };
  let nudge = [0, 0]; // correzione a mano di B, in frazioni di A
  let split = 50;
  let showing = 'a';
  let timer = null;
  // Chi ha chiesto al sistema meno movimento parte da fermo.
  let playing = !(window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches);
  let base = [1, 1]; // immagine A intera nel riquadro, px

  // ---------- Disegno ----------
  function layout() {
    if (!pair) return;
    const w = panes[0].pane.clientWidth;
    if (!w) return; // nascosto
    const h = Math.round(Math.min(w / pair.ratio, Math.max(260, window.innerHeight * 0.78)));
    panes.forEach((p) => { p.pane.style.height = h + 'px'; });
    base = ABGeometry.fit(pair.ratio, w, h);
    contents.forEach((c) => { c.style.width = base[0] + 'px'; c.style.height = base[1] + 'px'; });
    // La matrice agisce su frazioni di A: nei pixel del riquadro va scalata sui due lati.
    const [m11, m12, m21, m22, tx, ty] = pair.matrix;
    const [bw, bh] = base;
    root.querySelectorAll('[data-layer="b"] img').forEach((img) => {
      img.style.transform = `matrix(${m11}, ${m21 * bh / bw}, ${m12 * bw / bh}, ${m22}, ${(tx + nudge[0]) * bw}, ${(ty + nudge[1]) * bh})`;
    });
    apply();
  }

  function apply() {
    const vw = panes[0].pane.clientWidth, vh = panes[0].pane.clientHeight;
    const w = base[0] * view.scale, h = base[1] * view.scale;
    view.cx = ABGeometry.clampCentre(view.cx, w, vw);
    view.cy = ABGeometry.clampCentre(view.cy, h, vh);
    const [tx, ty] = ABGeometry.place(view.cx, view.cy, w, h, vw, vh);
    contents.forEach((c) => {
      c.style.transform = `translate(${tx}px, ${ty}px) scale(${view.scale})`;
      c.style.setProperty('--zoom', view.scale);
    });
    q('level').textContent = Math.round(view.scale * 100) + '%';
    // Intera, un dito fa scorrere la pagina (vedi .page-scroll in style.css).
    panes.forEach((p) => p.pane.classList.toggle('page-scroll', view.scale <= 1.001));
    root.querySelectorAll('.ab-content > img').forEach((img) => {
      // Da qui in su si guardano i pixel: meglio netti che sfumati.
      img.classList.toggle('pixels', img.naturalWidth > 0 && w / img.naturalWidth >= 3);
    });
    if (opts.onView) opts.onView({ ...view });
  }

  function paint() {
    const single = mode !== 'side';
    root.dataset.mode = mode;
    panes[1].pane.style.display = single ? 'none' : '';
    const [one, two] = panes;
    const both = mode === 'swipe' || mode === 'fade';
    one.layers.a.style.visibility = both || mode === 'side' || showing === 'a' ? '' : 'hidden';
    one.layers.b.style.visibility = both || (mode === 'blink' && showing === 'b') ? '' : 'hidden';
    one.layers.b.style.opacity = mode === 'fade' ? q('fade').value / 100 : '';
    one.layers.b.style.clipPath = mode === 'swipe' ? `inset(0 0 0 ${split}%)` : '';
    two.layers.a.style.visibility = 'hidden';
    two.layers.b.style.visibility = '';
    one.line.style.display = mode === 'swipe' ? '' : 'none';
    two.line.style.display = 'none';
    one.line.style.left = split + '%';
    one.line.setAttribute('aria-valuenow', Math.round(split));
    if (pair) {
      const tag = (el, k) => {
        el.textContent = k ? `${k.toUpperCase()} · ${pair[k].label}` : '';
        el.dataset.k = k || '';
        el.style.display = k ? '' : 'none';
      };
      tag(one.tags[0], mode === 'blink' ? showing : 'a');
      tag(one.tags[1], both ? 'b' : null);
      tag(two.tags[0], 'b');
      tag(two.tags[1], null);
    }
    root.querySelectorAll('[data-for]').forEach((el) => { el.style.display = el.dataset.for === mode ? '' : 'none'; });
    root.querySelectorAll('[data-ab-mode]').forEach((b) => {
      b.classList.toggle('active', b.dataset.abMode === mode);
      b.setAttribute('aria-pressed', b.dataset.abMode === mode ? 'true' : 'false');
    });
    q('play').textContent = playing ? '⏸ Ferma' : '▶ Avvia';
    q('speed-val').textContent = q('speed').value.replace('.', ',') + ' al secondo';
    root.querySelector('.ab-hint').textContent = AB_MODES[mode][1];
  }

  // ---------- Alternanza ----------
  // Al più 2,5 passaggi al secondo: resta sotto i tre lampi al secondo oltre i
  // quali un'immagine intermittente può scatenare crisi epilettiche (WCAG 2.3.1).
  function schedule() {
    clearInterval(timer);
    timer = null;
    if (mode === 'blink' && playing && pair && root.offsetParent !== null) {
      timer = setInterval(() => {
        if (root.offsetParent === null) { schedule(); return; } // visore nascosto
        flip();
      }, 1000 / parseFloat(q('speed').value));
    }
  }
  function flip() {
    showing = showing === 'a' ? 'b' : 'a';
    paint();
  }

  function setMode(m) {
    if (!modes.includes(m)) return;
    mode = m;
    paint();
    layout(); // il riquadro cambia larghezza fra uno e due
    schedule();
  }

  // ---------- Zoom e spostamento ----------
  function zoomAt(pane, x, y, factor) {
    const next = Math.max(1, Math.min(maxScale, view.scale * factor));
    if (next === view.scale) return;
    const vw = pane.clientWidth, vh = pane.clientHeight;
    // Il punto sotto il cursore resta sotto il cursore.
    const fx = view.cx + (x - vw / 2) / (base[0] * view.scale), fy = view.cy + (y - vh / 2) / (base[1] * view.scale);
    view = { scale: next, cx: fx - (x - vw / 2) / (base[0] * next), cy: fy - (y - vh / 2) / (base[1] * next) };
    apply();
  }
  const zoomCentre = (f) => zoomAt(panes[0].pane, panes[0].pane.clientWidth / 2, panes[0].pane.clientHeight / 2, f);

  panes.forEach((p, i) => {
    const pointers = new Map();
    let last = null, lineDrag = false;
    const at = (e) => {
      const r = p.pane.getBoundingClientRect();
      return [e.clientX - r.left, e.clientY - r.top, r];
    };
    p.pane.addEventListener('wheel', (e) => {
      if (!pair) return;
      e.preventDefault();
      const [x, y] = at(e);
      zoomAt(p.pane, x, y, e.deltaY < 0 ? STEP : 1 / STEP);
    }, { passive: false });
    p.pane.addEventListener('pointerdown', (e) => {
      if (!pair || (e.pointerType === 'mouse' && e.button !== 0)) return;
      lineDrag = !!e.target.closest('.ab-line');
      pointers.set(e.pointerId, [e.clientX, e.clientY]);
      p.pane.setPointerCapture(e.pointerId);
      last = null;
      p.pane.classList.add('panning');
    });
    p.pane.addEventListener('pointermove', (e) => {
      const [x, y, r] = at(e);
      // Il cursore riportato nell'altro riquadro.
      panes.forEach((o, j) => {
        o.cross.style.display = mode === 'side' && j !== i && e.pointerType === 'mouse' ? 'block' : 'none';
        o.cross.style.left = x + 'px';
        o.cross.style.top = y + 'px';
      });
      if (!pointers.has(e.pointerId)) return;
      if (lineDrag) {
        split = Math.max(0, Math.min(100, x / r.width * 100));
        paint();
        return;
      }
      const before = pointers.get(e.pointerId);
      pointers.set(e.pointerId, [e.clientX, e.clientY]);
      if (pointers.size === 2) {
        const [[ax, ay], [bx, by]] = pointers.values();
        const now = { d: Math.hypot(ax - bx, ay - by), x: (ax + bx) / 2 - r.left, y: (ay + by) / 2 - r.top };
        if (last) zoomAt(p.pane, now.x, now.y, now.d / Math.max(1, last.d));
        last = now;
      } else if (pointers.size === 1) {
        view.cx -= (e.clientX - before[0]) / (base[0] * view.scale);
        view.cy -= (e.clientY - before[1]) / (base[1] * view.scale);
        apply();
      }
    });
    const end = (e) => {
      pointers.delete(e.pointerId);
      last = null;
      if (!pointers.size) { lineDrag = false; p.pane.classList.remove('panning'); }
    };
    p.pane.addEventListener('pointerup', end);
    p.pane.addEventListener('pointercancel', end);
    p.pane.addEventListener('pointerleave', () => panes.forEach((o) => { o.cross.style.display = 'none'; }));
  });
  panes[0].line.addEventListener('keydown', (e) => {
    const d = { ArrowLeft: -2, ArrowRight: 2 }[e.key];
    if (!d) return;
    e.preventDefault();
    split = Math.max(0, Math.min(100, split + d));
    paint();
  });

  // ---------- Comandi ----------
  root.querySelectorAll('[data-ab-mode]').forEach((b) => b.addEventListener('click', () => setMode(b.dataset.abMode)));
  q('in').addEventListener('click', () => zoomCentre(STEP));
  q('out').addEventListener('click', () => zoomCentre(1 / STEP));
  q('reset').addEventListener('click', () => { view = { scale: 1, cx: 0.5, cy: 0.5 }; apply(); });
  q('fade').addEventListener('input', paint);
  q('speed').addEventListener('input', () => { paint(); schedule(); });
  const togglePlay = () => { playing = !playing; paint(); schedule(); };
  q('play').addEventListener('click', togglePlay);
  const manualFlip = () => { playing = false; flip(); schedule(); };
  q('flip').addEventListener('click', manualFlip);
  document.addEventListener('keydown', (e) => {
    if (mode !== 'blink' || !pair || root.offsetParent === null || (opts.active && !opts.active()) || e.ctrlKey || e.metaKey || e.altKey) return;
    if (e.target instanceof Element && e.target.closest('input, textarea, select, button, a, [contenteditable]')) return;
    if (e.key === ' ') { e.preventDefault(); togglePlay(); }
    if (e.key === 'x' || e.key === 'X') manualFlip();
  });
  if (window.ResizeObserver) new ResizeObserver(() => layout()).observe(root);
  window.addEventListener('resize', layout);

  paint();

  return {
    /**
     * @param {object} p a, b: {url, label}; ratio: larghezza/altezza con cui
     *   mostrare A; matrix: B in frazioni di A (assente: già nella stessa griglia)
     */
    load(p) {
      pair = { ...p, matrix: p.matrix || [1, 0, 0, 1, 0, 0] };
      nudge = [0, 0];
      root.querySelectorAll('[data-layer="a"] img').forEach((img) => { img.src = p.a.url; });
      root.querySelectorAll('[data-layer="b"] img').forEach((img) => { img.src = p.b.url; });
      paint();
      layout();
      schedule();
    },
    /** Da chiamare quando il visore torna visibile. */
    show() { layout(); schedule(); },
    setMode,
    getMode: () => mode,
    getView: () => ({ ...view }),
    setView(v) { view = { ...v, scale: Math.max(1, Math.min(maxScale, v.scale)) }; layout(); },
    focus(fx, fy, minScale = 4) { view = { scale: Math.max(view.scale, minScale), cx: fx, cy: fy }; apply(); },
    /** Sposta B di (dx, dy) frazioni di A; senza argomenti azzera. */
    nudge(dx, dy) { nudge = dx === undefined ? [0, 0] : [nudge[0] + dx, nudge[1] + dy]; layout(); return nudge.slice(); },
    /** Riquadri per la barra delle coordinate (geo-bar.js). */
    surfaces: panes.map((p) => ({ viewport: p.pane, content: p.layers.top.firstElementChild })),
  };
}

if (typeof module !== 'undefined') module.exports = ABGeometry;
