/**
 * Il riquadro di un confronto: le sue viste (differenze, mappa di calore,
 * maschera, contorni, mappe degli indici, originali e visore A/B), lo zoom, le
 * coordinate sotto il cursore e la regione o l'oggetto messo in evidenza.
 *
 * Tutte le viste sono nella griglia della ripresa A: cambiando vista
 * l'inquadratura resta sullo stesso punto.
 *
 * @param {object[]} deps.captures riprese dello studio
 * @param {function} deps.comparison fn(): confronto aperto, o null
 * @param {function} deps.captureUrl fn(id ripresa): indirizzo del file, o null
 * @param {function} deps.applyAspect fn(img, id ripresa): proporzioni reali
 * @param {function} deps.draw fn(ctx, canvas): annotazioni e oggetti, sotto l'evidenza
 * @param {function} deps.onImage fn(): immagine di una vista caricata
 * @param {function} deps.onRegion fn(indice): regione toccata sull'immagine
 */
function createComparisonStage({ captures, comparison, captureUrl, applyAspect, draw, onImage, onRegion }) {
  const $ = (sel) => document.querySelector(sel);
  const $$ = (sel) => Array.from(document.querySelectorAll(sel));
  const img = $('#stage-img'), canvas = $('#annotate-canvas');
  const captureOf = (id) => captures.find((c) => c.id === id);
  let view = 'overlay';
  // Sposta di default: appena aperto un confronto lo si esplora, e partire già
  // in modalità disegno lasciava annotazioni accidentali.
  let mode = 'pan';
  let loading = false;
  let highlighted = null; // regione o oggetto in evidenza, finché non cambia vista o scelta

  // Riquadro (immagine e tela) e visore A/B (ab-viewer.js) si passano
  // l'inquadratura con getView/setView.
  const zoom = createZoomPan([{ viewport: $('#stage-viewport'), content: $('#stage-content') }], {
    enabled: () => !!comparison(),
    onChange: (s) => { $('#zoom-level').textContent = Math.round(s * 100) + '%'; },
  });
  const viewer = createABViewer($('#stage-ab'), { active: () => view === 'swipe' });
  let inViewer = null; // confronto caricato nel visore: le immagini si prendono la prima volta che lo si apre
  const active = () => (view === 'swipe' ? viewer : zoom);

  const geoBar = OrbitalGeo.bar($('#cmp-geo-bar'), {
    affine: () => {
      const a = comparison() && captureOf(comparison().captureAId);
      return a ? a.geo_affine : null;
    },
    surfaces: [{ viewport: $('#stage-viewport'), content: $('#stage-content') }, ...viewer.surfaces],
    focus: (fx, fy) => active().focus(fx, fy),
    active: () => !!comparison(),
  });

  $$('#mode-toggle .mode-btn').forEach((btn) => btn.addEventListener('click', () => {
    mode = btn.dataset.mode;
    zoom.setMode(mode);
    $$('#mode-toggle .mode-btn').forEach((b) => b.classList.toggle('active', b === btn));
  }));
  $('#zoom-in').addEventListener('click', () => active().zoomIn());
  $('#zoom-out').addEventListener('click', () => active().zoomOut());
  $('#zoom-reset').addEventListener('click', () => active().reset());
  $$('.view-tab-btn').forEach((btn) => btn.addEventListener('click', () => setView(btn.dataset.view)));

  // ---------- Viste ----------
  const HINTS = {
    original: 'Ripresa satellitare originale, senza overlay/heatmap/filtri di enhancing. Rotellina del mouse per zoomare, trascina per spostarti. Clicca (senza trascinare) dentro un riquadro numerato per ingrandirlo automaticamente.',
    result: 'Modalità <strong>Annota</strong>: trascina per disegnare un’annotazione. Modalità <strong>Sposta</strong>: trascina per spostare l’immagine quando sei ingrandito. Rotellina del mouse per zoomare (o i pulsanti +/−). Clicca (senza trascinare) dentro un riquadro numerato per ingrandirlo automaticamente.',
  };
  const NAMES = { overlay: 'Overlay differenze', heatmap: 'Heatmap', mask: 'Maschera', edges: 'Contorni', burn_change: 'Bruciato', vegetation_change: 'Vegetazione', water_change: 'Acqua' };
  const isOriginal = (v) => v === 'original-a' || v === 'original-b';

  /**
   * Immagine di una vista. "Originale A" è enhanced_a, la ripresa A come è
   * entrata nel calcolo: con il file grezzo, accanto a "Originale B" (sempre
   * elaborata e riallineata), sembrerebbe che i filtri agiscano su una sola.
   * Il file grezzo resta per i confronti salvati prima di enhanced_a.
   */
  function urlOf(v) {
    const { urls, captureAId } = comparison();
    if (v === 'original-a') return urls.enhanced_a || captureUrl(captureAId);
    return urls[v === 'original-b' ? 'aligned_b' : v];
  }

  function setView(next) {
    if (!comparison()) return;
    const url = next === 'swipe' ? null : urlOf(next);
    if (next !== 'swipe' && !url) {
      // Dirlo, invece di tornare in silenzio sull'overlay: sembrerebbe un
      // pulsante rotto, non un limite dei dati salvati allora.
      alert(isOriginal(next) ? 'Immagine originale non disponibile per questo confronto.'
        : `Questo confronto è stato salvato prima che la vista "${NAMES[next] || next}" fosse disponibile, quindi non è mai stata generata per lui. Riesegui il confronto (stessi parametri o nuovi) per ottenerla.`);
      if (next !== 'overlay') setView('overlay');
      return;
    }
    const framing = active().getView();
    view = next;
    highlighted = null;
    const swipe = view === 'swipe';
    $$('.view-tab-btn').forEach((b) => b.classList.toggle('active', b.dataset.view === view));
    // Il visore A/B ha i suoi comandi e prende tutta la larghezza.
    $('#stage-toolbar').style.display = swipe ? 'none' : '';
    $('#mode-toggle').style.display = swipe ? 'none' : '';
    $('#result-grid').classList.toggle('ab-wide', swipe);
    $('#stage-single').style.display = swipe ? 'none' : '';
    $('#stage-ab').style.display = swipe ? '' : 'none';
    $('#stage-hint').innerHTML = swipe ? '' : HINTS[isOriginal(view) ? 'original' : 'result'];
    showLegend();
    applyAspect(img, comparison().captureAId);
    if (swipe) loadViewer();
    else loadImage(url);
    active().setView(framing);
    if (swipe) viewer.show();
  }

  function showLegend() {
    const keys = ComparisonSummary.legend(view, comparison().stats.indices);
    const box = $('#stage-legend');
    box.style.display = keys.length ? '' : 'none';
    box.textContent = '';
    keys.forEach(([color, text]) => {
      const item = box.appendChild(document.createElement('span'));
      item.className = 'item';
      const key = item.appendChild(document.createElement('span'));
      key.className = 'key key-box';
      key.style.background = color;
      item.append(text);
    });
  }

  function loadImage(url) {
    loading = true;
    img.onload = () => {
      loading = false;
      resize();
      onImage();
    };
    img.onerror = () => { loading = false; };
    img.src = url;
  }

  // Le due riprese così come usate nel calcolo, B già portata nella griglia di A.
  function loadViewer() {
    const cmp = comparison();
    if (inViewer === cmp) return;
    inViewer = cmp;
    const a = captureOf(cmp.captureAId) || {}, b = captureOf(cmp.captureBId) || {};
    const name = (c) => [c.capture_date ? OrbitalText.date(c.capture_date) : '', c.label || ''].filter(Boolean).join(' — ');
    viewer.load({
      a: { url: urlOf('original-a') || cmp.urls.aligned_b, label: name(a) || 'prima' },
      b: { url: cmp.urls.aligned_b, label: name(b) || 'dopo' },
      ratio: a.display_ratio || (a.width && a.height ? a.width / a.height : 1),
    });
  }

  /** Un altro confronto: vista e zoom di partenza. */
  function open() {
    zoom.reset();
    viewer.setView({ scale: 1, cx: 0.5, cy: 0.5 });
    inViewer = null;
    setView('overlay');
    geoBar.refresh();
  }

  // ---------- Disegno sull'immagine ----------
  function resize() {
    canvas.width = img.clientWidth;
    canvas.height = img.clientHeight;
    redraw();
  }
  window.addEventListener('resize', () => { if (view !== 'swipe') resize(); });

  function redraw() {
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    ctx.save();
    draw(ctx, canvas);
    if (highlighted && img.naturalWidth) {
      const sx = canvas.width / img.naturalWidth, sy = canvas.height / img.naturalHeight;
      ctx.strokeStyle = ctx.shadowColor = '#ff2b6d';
      ctx.lineWidth = 3;
      ctx.shadowBlur = 10;
      ctx.strokeRect(highlighted.x * sx, highlighted.y * sy, highlighted.w * sx, highlighted.h * sy);
    }
    ctx.restore();
  }

  /** Dal puntatore ai pixel della tela, che con lo zoom (transform CSS) non sono quelli a schermo. */
  function toCanvas(e) {
    const r = canvas.getBoundingClientRect();
    return [(e.clientX - r.left) * (canvas.width / r.width), (e.clientY - r.top) * (canvas.height / r.height)];
  }

  // ---------- Inquadrare una regione o un oggetto ----------
  /** Chiama fn quando l'immagine è caricata, uscendo prima dal visore A/B (che non mostra le regioni). */
  function whenReady(fn) {
    if (view === 'swipe') setView('overlay');
    // naturalWidth da solo non basta: appena cambiata vista è ancora quello
    // dell'immagine precedente, e ciò che si disegnava spariva al caricamento.
    if (img.naturalWidth && !loading) { fn(); return; }
    // Se l'immagine non si carica (file mancante) si rinuncia.
    const settled = (e) => {
      img.removeEventListener('load', settled);
      img.removeEventListener('error', settled);
      if (e.type === 'load') fn();
    };
    img.addEventListener('load', settled);
    img.addEventListener('error', settled);
  }

  /**
   * Porta in vista un riquadro e lo mette in evidenza; nel visore A/B, dove i
   * riquadri non si disegnano, ne porta il centro in mezzo senza cambiare vista.
   *
   * @param {function} boxOf fn(larghezza, altezza dell'immagine): { x, y, w, h } in pixel dell'immagine
   * @param {string} [options.view] vista in cui mostrarlo; senza, quella aperta
   * @param {function} [options.done] fn(): riquadro in vista
   */
  function focus(boxOf, { view: wanted, done = () => {} } = {}) {
    if (wanted) setView(wanted);
    if (view === 'swipe' && img.naturalWidth) {
      const [w, h] = [img.naturalWidth, img.naturalHeight], box = boxOf(w, h);
      const fit = Math.min(w / (box.w * 2.2), h / (box.h * 2.2));
      viewer.setView({ scale: Math.max(1, Math.min(8, fit)), cx: (box.x + box.w / 2) / w, cy: (box.y + box.h / 2) / h });
      done();
      return;
    }
    whenReady(() => {
      const [w, h] = [img.naturalWidth, img.naturalHeight], box = boxOf(w, h);
      highlighted = box;
      redraw();
      zoom.focusRegion(box.x, box.y, box.w, box.h, w, h);
      done();
    });
  }

  // ---------- Tocco su una regione rilevata ----------
  // In qualunque modalità: un clic o un tocco fermo dentro un riquadro lo
  // sceglie, un trascinamento (annotazione o spostamento) no.
  function regionAt({ clientX, clientY }) {
    if (!comparison() || view === 'swipe' || !img.naturalWidth) return null;
    const r = canvas.getBoundingClientRect();
    const x = ((clientX - r.left) / r.width) * img.naturalWidth;
    const y = ((clientY - r.top) / r.height) * img.naturalHeight;
    // Fra riquadri uno dentro l'altro, il più piccolo: quello grande si prende altrove.
    let best = null, bestArea = Infinity;
    comparison().regions.forEach((box, i) => {
      if (x < box.x || x > box.x + box.w || y < box.y || y > box.y + box.h || box.w * box.h >= bestArea) return;
      best = i;
      bestArea = box.w * box.h;
    });
    return best;
  }
  function pick(e) {
    const index = regionAt(e);
    if (index !== null) onRegion(index);
    return index !== null;
  }
  let pressed = [0, 0];
  canvas.addEventListener('mousedown', (e) => { pressed = [e.clientX, e.clientY]; });
  canvas.addEventListener('click', (e) => {
    if (Math.hypot(e.clientX - pressed[0], e.clientY - pressed[1]) <= OrbitalGestures.TAP) pick(e);
  });
  OrbitalGestures.onTap(canvas, pick);

  return {
    canvas,
    view: () => view,
    open, focus, whenReady, redraw, toCanvas,
    /** Ingrandimento attuale dell'immagine. */
    scale: () => zoom.getScale(),
    /** Si può disegnare un'annotazione? */
    annotating: () => view !== 'swipe' && !!comparison() && mode === 'annotate',
    /** Dimensioni dell'immagine della vista. */
    imageSize: () => [img.naturalWidth, img.naturalHeight],
  };
}
