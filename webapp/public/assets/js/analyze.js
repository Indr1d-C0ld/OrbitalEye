(function () {
  const CFG = window.ORBITALEYE_ANALYZE;
  if (!CFG) return;

  const $ = (sel, root) => (root || document).querySelector(sel);
  const $$ = (sel, root) => Array.from((root || document).querySelectorAll(sel));

  const TARGET_KEY = 'capture' + CFG.captureId + '_analyze';
  // common.js (waitJob, runJob) è l'ultimo script della pagina.
  const pageReady = new Promise((ok) => { document.addEventListener('DOMContentLoaded', ok, { once: true }); });

  // ---------- Zoom/pan sincronizzato tra i due riquadri ----------
  // A differenza del visualizzatore dei confronti (un solo riquadro), qui i
  // due pannelli (originale a sinistra, copia di lavoro a destra) condividono
  // UN SOLO stato di zoom/pan: zoomare o spostarsi in uno dei due sposta
  // identicamente anche l'altro, per confrontare a colpo d'occhio lo stesso
  // dettaglio prima/dopo le regolazioni.
  // Sposta di default (non Annota): appena apri la pagina vuoi prima
  // esplorare/zoomare, annotare/misurare/ritagliare/sovrapporre sono azioni
  // volontarie successive.
  let mode = 'pan';

  const viewportLeft = $('#an-viewport-left');
  const viewportRight = $('#an-viewport-right');
  const contentLeft = $('#an-content-left');
  const contentRight = $('#an-content-right');
  const imgLeft = $('#an-img-left');
  const imgRight = $('#an-img-right');

  const zoom = createZoomPan([
    { viewport: viewportLeft, content: contentLeft, lookOnly: true },
    { viewport: viewportRight, content: contentRight },
  ], {
    maxScale: 10,
    onChange(scale, dragging) {
      $('#an-zoom-level').textContent = Math.round(scale * 100) + '%';
      // Trascinando si muove tutto con il transform CSS: si ridisegna solo la
      // barra di scala, che resta nell'angolo dell'area visibile.
      if (!dragging) resizeAnnotateCanvas();
      else if (showScaleBar) redrawAnnotations();
    },
  });
  $('#an-zoom-in').addEventListener('click', zoom.zoomIn);
  $('#an-zoom-out').addEventListener('click', zoom.zoomOut);
  $('#an-zoom-reset').addEventListener('click', zoom.reset);

  // ---------- Coordinate sotto il cursore, "vai a coordinata" (geo-bar.js) ----------
  OrbitalGeo.bar($('#an-geo-bar'), {
    affine: () => CFG.geoAffine,
    surfaces: [{ viewport: viewportLeft, content: contentLeft }, { viewport: viewportRight, content: contentRight }],
    focus: (fx, fy) => zoom.focus(fx, fy),
  });

  // Dal pulsante, così stato della pagina e classe "active" restano coerenti.
  function enterMode(name) {
    const btn = $(`#an-mode-toggle .mode-btn[data-mode="${name}"]`);
    if (btn && mode !== name) btn.click();
  }
  $$('#an-mode-toggle .mode-btn').forEach((btn) => {
    btn.addEventListener('click', () => {
      mode = btn.dataset.mode;
      $$('#an-mode-toggle .mode-btn').forEach((b) => b.classList.toggle('active', b === btn));
      zoom.setMode(mode);
      // Le maniglie (annotazioni/misure/overlay) dipendono da `mode` per
      // decidere se disegnarsi: al cambio modalità vanno ridisegnate subito,
      // altrimenti restano quelle (assenti o presenti) della modalità
      // precedente fino al prossimo evento che tocchi il canvas.
      if (mode !== 'annotate') cancelPolyDraft();
      if (mode !== 'measure') shadow.disarm();
      redrawAnnotations();
      overlay.render();
    });
  });

  // ---------- Annotazioni (sulla copia di lavoro, a destra) ----------
  // Sempre gli stessi vettori: i pannelli ne tengono il riferimento.
  // Le annotazioni sono in coordinate frazionarie, le misurazioni in pixel
  // della tela (vedi measureCoordsFrac).
  const annotations = [];
  const measurements = [];
  let mppX = null, mppY = null, scaleSource = null; // scaleSource: 'geo' | 'manual' | null
  let showScaleBar = false; // barra grafica della scala, in un angolo, come su una cartina
  // Oggetti del rilevamento automatico, tenuti da detection-panel.js. Solo a
  // schermo, mai nei file: per incorporarli vanno salvati come annotazioni.
  const detected = { objects: [], shown: true, selected: -1, marks: {} };
  const canvas = $('#an-annotate-canvas');

  // ---------- Colore corrente per nuove annotazioni/misurazioni ----------
  // Scelto prima di disegnare (come in un editor grafico), per far risaltare
  // meglio i segni a seconda dello sfondo della ripresa. Gli elementi già
  // esistenti si ricolorano singolarmente dallo swatch nella loro lista, non
  // cambiano retroattivamente quando si sceglie un nuovo colore qui.
  let currentAnnotateColor = AnnotationLayer.COLORS.annotation;
  let currentMeasureColor = AnnotationLayer.COLORS.measure;
  const annotateColorInput = $('#an-annotate-color');
  const measureColorInput = $('#an-measure-color');
  if (annotateColorInput) annotateColorInput.addEventListener('input', () => { currentAnnotateColor = annotateColorInput.value; });
  if (measureColorInput) measureColorInput.addEventListener('input', () => { currentMeasureColor = measureColorInput.value; });

  // Forma dell'annotazione in corso ('rect' = trascina; 'polyline'/'polygon'
  // = clic per aggiungere vertici, poi "Termina forma"/Invio, Esc annulla).
  const annotateShapeInput = $('#an-annotate-shape');
  let annotateShape = annotateShapeInput ? annotateShapeInput.value : 'rect';
  let polyDraft = null; // { shape, points: [[cx,cy],...] } in pixel canvas durante il disegno
  if (annotateShapeInput) {
    annotateShapeInput.addEventListener('change', () => {
      annotateShape = annotateShapeInput.value;
      cancelPolyDraft();
    });
  }
  function cancelPolyDraft() {
    polyDraft = null;
    const btn = $('#an-annotate-finish-shape');
    if (btn) btn.style.display = 'none';
    redrawAnnotations();
  }
  async function finishPolyDraft() {
    if (!polyDraft || polyDraft.saving) return;
    const min = polyDraft.shape === 'polygon' ? 3 : 2;
    if (polyDraft.points.length < min) { cancelPolyDraft(); return; }
    const draft = polyDraft;
    const coords = { points: draft.points.map(([cx, cy]) => [cx / canvas.width, cy / canvas.height]) };
    const shape = draft.shape;
    const color = currentAnnotateColor;
    // La forma resta sullo schermo finché il server non l'ha salvata: se il
    // salvataggio fallisce si può riprovare con "Termina forma", senza
    // ridisegnarla.
    draft.saving = true;
    let a;
    try {
      a = await addAnnotation({ shape_type: shape, coords, color });
    } catch (err) {
      draft.saving = false;
      return; // errore già segnalato in pagina da persistFetch
    }
    if (polyDraft === draft) cancelPolyDraft();
    annotationsChanged();
    undoCreation(a);
  }
  const finishShapeBtn = $('#an-annotate-finish-shape');
  if (finishShapeBtn) finishShapeBtn.addEventListener('click', finishPolyDraft);
  // Tasti rapidi solo quando il fuoco NON è in un campo di testo: scrivendo
  // una didascalia o un'etichetta, Ctrl+Z deve annullare il testo (non
  // cancellare dal server l'ultima annotazione) e Invio/Esc non devono
  // chiudere o annullare il poligono in corso.
  function isTypingTarget(el) {
    return !!el && (el.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(el.tagName));
  }
  document.addEventListener('keydown', (e) => {
    if (!polyDraft || isTypingTarget(e.target)) return;
    if (e.key === 'Enter') { e.preventDefault(); finishPolyDraft(); }
    else if (e.key === 'Escape') { e.preventDefault(); cancelPolyDraft(); }
  });

  // Dimensione delle maniglie: regolabile, perché quel che va bene su un monitor
  // grande può essere ingombrante su uno piccolo, o scomodo al tocco. L'area in
  // cui si prendono resta sempre più larga del disegno. Raggi in pixel della
  // tela, divisi per lo zoom: la stessa dimensione A SCHERMO a qualunque
  // ingrandimento. Prima a 10× coprivano proprio i dettagli per cui si era
  // zoomato, e vicino a un elemento si prendeva lui invece di disegnare.
  let handleSize = 5;
  const handleSizeInput = $('#an-handle-size');
  if (handleSizeInput) {
    handleSize = parseFloat(handleSizeInput.value) || handleSize;
    handleSizeInput.addEventListener('input', () => {
      handleSize = parseFloat(handleSizeInput.value);
      redrawAnnotations();
    });
  }
  const handleDrawR = () => handleSize / zoom.getScale();
  const handleHitR = () => Math.max(8, handleSize * 3) / zoom.getScale();

  // ---------- Undo globale ----------
  // Pila di azioni "strutturali" (creare/eliminare/spostare un'annotazione o
  // una misurazione, applicare filtri avanzati): ogni voce sa da sola come
  // disfarsi. Le regolazioni in tempo reale restano fuori (hanno già un loro
  // "Reset regolazioni" dedicato, e includerle intaserebbe la pila ad ogni
  // singolo movimento di uno slider).
  // Ogni voce passa prima dal server e solo dopo cambia lo schermo: se non
  // riesce resta tutto com'è, si vede l'errore (persistFetch) e si riprova.
  const undoBtn = $('#an-undo-btn');
  const undoStack = createUndoStack(({ size, running }) => { if (undoBtn) undoBtn.disabled = running || !size; });
  const pushUndo = undoStack.push;
  if (undoBtn) undoBtn.addEventListener('click', undoStack.undo);
  window.addEventListener('keydown', (e) => {
    if (isTypingTarget(e.target)) return;
    // Solo Ctrl/Cmd+Z: con Maiusc è "ripeti" (non supportato), che prima
    // eseguiva comunque un annullamento.
    if ((e.ctrlKey || e.metaKey) && !e.shiftKey && e.key.toLowerCase() === 'z') {
      e.preventDefault();
      undoStack.undo();
    }
  });

  // ---------- Immagine sovrapposta (image-overlay.js) e copia di lavoro (working-copy.js) ----------
  const overlay = createImageOverlay({
    canvas,
    active: () => mode === 'overlay',
    scale: () => zoom.getScale(),
    drawRadius: handleDrawR,
    hitRadius: handleHitR,
    redraw: () => redrawAnnotations(),
    pushUndo,
    enter: () => enterMode('overlay'),
  });
  const copy = createWorkingCopy({
    image: imgRight,
    cfg: CFG,
    pushUndo,
    drawOverlay: overlay.drawOnto,
    drawLayer(ctx, w, h) {
      drawMarks(ctx, w, h);
      drawScaleBar(ctx, w, h);
    },
  });

  function resizeAnnotateCanvas() {
    const prevW = canvas.width, prevH = canvas.height;
    const nextW = imgRight.clientWidth, nextH = imgRight.clientHeight;
    // Immagine nascosta (pannello "Anteprima" chiuso, pagina non ancora
    // disposta): dimensioni zero. Portare il canvas a 0×0 schiacciava tutte
    // le misurazioni nell'origine e, alla prima modifica, quelle coordinate
    // sbagliate venivano salvate sul server. Si lascia il canvas com'è: il
    // ResizeObserver qui sotto lo riallinea appena l'immagine torna visibile.
    if (nextW === 0 || nextH === 0) return;

    canvas.width = nextW;
    canvas.height = nextH;

    // Le annotazioni sono memorizzate in coordinate frazionarie e seguono da
    // sole qualunque nuova dimensione. Le misurazioni invece vivono in pixel
    // canvas ASSOLUTI (tutto il disegno, l'hit-test e il trascinamento
    // lavorano così): se il canvas cambia dimensione — ridimensionamento
    // della finestra, pannello che si apre/chiude — restando ferme ai vecchi
    // pixel finiscono per indicare un punto diverso del terreno, e la prima
    // modifica successiva salva sul server le coordinate sbagliate.
    // Vanno quindi riscalate insieme al canvas.
    if (prevW > 0 && prevH > 0 && nextW > 0 && nextH > 0 && (prevW !== nextW || prevH !== nextH)) {
      const sx = nextW / prevW, sy = nextH / prevH;
      measurements.forEach((m) => {
        m.x1 *= sx; m.y1 *= sy;
        m.x2 *= sx; m.y2 *= sy;
      });
      // Lo stesso vale per il poligono in corso.
      if (polyDraft) polyDraft.points = polyDraft.points.map(([x, y]) => [x * sx, y * sy]);
    }

    redrawAnnotations();
    overlay.render();
  }
  window.addEventListener('resize', resizeAnnotateCanvas);
  // Qualunque cambio di dimensione dell'immagine, non solo quello della
  // finestra: apertura del pannello "Anteprima", cambi di layout.
  if (typeof ResizeObserver !== 'undefined') {
    new ResizeObserver(() => {
      if (imgRight.clientWidth !== canvas.width || imgRight.clientHeight !== canvas.height) resizeAnnotateCanvas();
    }).observe(imgRight);
  }
  imgRight.addEventListener('load', resizeAnnotateCanvas);
  imgLeft.addEventListener('load', () => { resizeAnnotateCanvas(); computeGeoScale(); });
  if (imgRight.complete) resizeAnnotateCanvas();
  // La scala già risolta lato server (CFG.mppX/mppY) non dipende dal
  // caricamento dell'immagine: va applicata subito. Prima arrivava solo
  // all'evento load, e al primo accesso (immagine non in cache) le
  // annotazioni venivano caricate prima, senza scala.
  if (imgLeft.complete || (CFG.mppX && CFG.mppY)) computeGeoScale();

  // Misurazioni <-> righe annotations (shape_type 'measure'): internamente
  // le misurazioni restano in pixel canvas assoluti (tutto il disegno/hit-
  // test/drag li usa così), la conversione a/da frazioni avviene solo al
  // confine con il server, per renderle indipendenti dalla risoluzione
  // come le annotazioni.
  function measureCoordsFrac(m) {
    return {
      x1: m.x1 / canvas.width, y1: m.y1 / canvas.height,
      x2: m.x2 / canvas.width, y2: m.y2 / canvas.height,
    };
  }
  // Rimette una misurazione dov'era, da coordinate frazionarie: è la forma in
  // cui l'annulla deve ricordarle. In pixel, dopo un ridimensionamento della
  // finestra indicavano un altro punto del terreno, e quello veniva salvato.
  function placeMeasure(m, frac) {
    m.x1 = frac.x1 * canvas.width; m.y1 = frac.y1 * canvas.height;
    m.x2 = frac.x2 * canvas.width; m.y2 = frac.y2 * canvas.height;
    m.distanceM = pixelDistance(m.x1, m.y1, m.x2, m.y2).distanceM;
  }
  function measureFromRow(row) {
    const c = row.coords || {};
    const m = {
      id: row.id,
      x1: (c.x1 || 0) * canvas.width, y1: (c.y1 || 0) * canvas.height,
      x2: (c.x2 || 0) * canvas.width, y2: (c.y2 || 0) * canvas.height,
      color: row.color || '#ffb020',
      label: row.label || '',
      distanceM: null,
    };
    const { distanceM } = pixelDistance(m.x1, m.y1, m.x2, m.y2);
    m.distanceM = distanceM;
    return m;
  }

  let annotationsError = null; // ultima lettura non riuscita
  async function loadAnnotations() {
    try {
      const rows = (await apiRequest(`api/annotations.php?study_id=${CFG.studyId}&target_image=${encodeURIComponent(TARGET_KEY)}`)).annotations || [];
      // Stessa tabella per annotazioni (rect/polyline/polygon) e misurazioni
      // persistenti (shape_type 'measure'): si smistano al caricamento. Quelle
      // già a schermo restano gli stessi oggetti: l'annulla li riconosce così.
      const known = new Map(annotations.concat(measurements).map((x) => [x.id, x]));
      annotations.splice(0, annotations.length, ...rows.filter((r) => r.shape_type !== 'measure').map((r) => known.get(r.id) || r));
      const lines = rows.filter((r) => r.shape_type === 'measure').map((r) => known.get(r.id) || measureFromRow(r));
      measurements.splice(0, measurements.length, ...lines);
      annotationsError = null;
    } catch (err) {
      annotationsError = err;
    }
    redrawAnnotations();
    renderAnnotationList();
    renderMeasurementList();
  }

  // ---------- Disegno (annotation-layer.js) ----------
  /** Annotazioni e misure, su una tela di qualunque risoluzione. */
  function drawMarks(ctx, w, h, live = null) {
    AnnotationLayer.draw(ctx, w, h, { annotations, measurements, format: OrbitalMeasure.format, k: w / canvas.width, live });
  }

  /** Metri per pixel in orizzontale, su una tela larga `width` che mostra l'intera ripresa. */
  function metersPerPx(width) {
    return OrbitalMeasure.horizontal(mppX, mppY, CFG.rotation) * (imgRight.naturalWidth / width);
  }
  function canDrawScale() {
    return showScaleBar && mppX && imgRight.naturalWidth && canvas.width;
  }

  // In un file: ferma, in basso a sinistra, circa il 20% dell'immagine; stesso
  // aspetto che ha sulla vista. `whole` è la larghezza dell'immagine intera alla
  // risoluzione di ctx, diversa da w per un frammento ritagliato.
  function drawScaleBar(ctx, w, h, whole = w) {
    if (!canDrawScale()) return;
    AnnotationLayer.scaleBar(ctx, { x: w * 0.03, y: h - h * 0.05, width: w, metersPerPx: metersPerPx(whole), unit: whole / canvas.width });
  }
  // A schermo: segue lo zoom ("10 m" da vicino, "200 m" da lontano) e resta
  // nell'angolo dell'area visibile, con spessori costanti.
  function drawLiveScaleBar(ctx) {
    if (!canDrawScale()) return;
    const scale = zoom.getScale(), seen = zoom.visible();
    AnnotationLayer.scaleBar(ctx, {
      x: seen.x + 14 / scale, y: seen.y + (canvas.height - 30) / scale,
      width: canvas.width / scale, metersPerPx: metersPerPx(canvas.width), unit: 1 / scale,
    });
  }

  // Tutto ciò che sta sulla tela: annotazioni, misure, oggetti rilevati, scala e
  // maniglie della sovrapposizione, che vanno rimesse a OGNI pulizia.
  function redrawAnnotations() {
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    drawMarks(ctx, canvas.width, canvas.height, { mode, radius: handleDrawR(), draft: polyDraft, draftColor: currentAnnotateColor });
    if (detected.shown) AnnotationLayer.detections(ctx, canvas.width, canvas.height, detected);
    drawLiveScaleBar(ctx);
    overlay.drawHandles(ctx);
  }

  // ---------- Chiamate server per le annotazioni (create/update/delete) ----------
  // Un salvataggio fallito (sessione scaduta, servizio giù, errore di rete)
  // DEVE essere visibile: annotazioni e misurazioni sono lavoro d'analisi,
  // e un fallimento silenzioso le fa sparire al ricaricamento senza che
  // nulla lo abbia mai segnalato. Qui si centralizza la segnalazione: ogni
  // chiamata di persistenza passa da persistFetch().
  const persistStatusEl = $('#an-persist-status');
  function showPersistError(message) {
    if (!persistStatusEl) return;
    persistStatusEl.textContent = '⚠ ' + message;
    persistStatusEl.style.display = '';
  }
  function clearPersistError() {
    if (!persistStatusEl) return;
    persistStatusEl.textContent = '';
    persistStatusEl.style.display = 'none';
  }

  async function persistFetch(url, body, method, azione) {
    try {
      const data = await apiRequest(url, body, method);
      clearPersistError();
      return data;
    } catch (err) {
      showPersistError(`${azione} non salvata: ${err.message}${err.status ? '' : ' Il lavoro NON è archiviato.'}`);
      throw err;
    }
  }

  async function createAnnotationServer(coords, color, label, notes, shapeType) {
    const data = await persistFetch('api/annotations.php',
      { study_id: CFG.studyId, capture_id: CFG.captureId, target_image: TARGET_KEY, shape_type: shapeType || 'rect', coords, color, label, notes },
      'POST', shapeType === 'measure' ? 'Misurazione' : 'Annotazione');
    return data.id;
  }
  /** Crea un'annotazione sul server e la aggiunge a quelle della ripresa. */
  async function addAnnotation({ shape_type, coords, color, label = null, notes = null }) {
    const id = await createAnnotationServer(coords, color, label, notes, shape_type);
    const a = { id, shape_type, coords, color, label, notes };
    annotations.push(a);
    return a;
  }
  function annotationsChanged() {
    redrawAnnotations();
    renderAnnotationList();
  }
  /** Toglie un'annotazione dal server e dall'elenco. */
  async function dropAnnotation(a) {
    await deleteAnnotationServer(a.id);
    const idx = annotations.indexOf(a);
    if (idx !== -1) annotations.splice(idx, 1);
    annotationsChanged();
  }
  const undoCreation = (a) => pushUndo(() => dropAnnotation(a));
  /** changes: solo ciò che cambia (coords, label, notes, color); il resto sul server resta com'è. */
  function updateAnnotationServer(id, changes) {
    return persistFetch('api/annotations.php', { id, ...changes }, 'PUT', 'Modifica');
  }
  async function deleteAnnotationServer(id) {
    try {
      await persistFetch('api/annotations.php?id=' + id, null, 'DELETE', 'Eliminazione');
    } catch (err) {
      if (err.status !== 404) throw err;
      clearPersistError(); // non c'era già più: è quello che si voleva
    }
  }

  async function removeAnnotation(a) {
    if (!confirm('Eliminare questa annotazione?')) return;
    await dropAnnotation(a);
    pushUndo(async () => {
      // La forma va ripassata: senza, un poligono o una polilinea ripristinati
      // venivano salvati come 'rect' con coordinate a punti — invisibili dopo
      // un ricaricamento ed esportati come un rettangolo degenere.
      a.id = await createAnnotationServer(a.coords, a.color, a.label, a.notes, a.shape_type || 'rect');
      annotations.push(a);
      annotationsChanged();
    });
  }

  async function editAnnotationText(a) {
    const newLabel = prompt('Etichetta annotazione:', a.label || '');
    if (newLabel === null) return;
    const newNotes = prompt('Note (opzionale):', a.notes || '') ?? a.notes;
    const prevLabel = a.label, prevNotes = a.notes;
    if (!await saveOrRetry('Modifica non salvata', () => updateAnnotationServer(a.id, { label: newLabel, notes: newNotes }))) return;
    a.label = newLabel;
    a.notes = newNotes;
    annotationsChanged();
    pushUndo(async () => {
      await updateAnnotationServer(a.id, { label: prevLabel, notes: prevNotes });
      a.label = prevLabel;
      a.notes = prevNotes;
      annotationsChanged();
    });
  }

  async function recolorAnnotation(a, newColor) {
    const prevColor = a.color;
    if (newColor === prevColor) return;
    await updateAnnotationServer(a.id, { color: newColor });
    a.color = newColor;
    redrawAnnotations();
    pushUndo(async () => {
      await updateAnnotationServer(a.id, { color: prevColor });
      a.color = prevColor;
      annotationsChanged();
    });
  }

  function renderAnnotationList() {
    const container = $('#an-annotation-list');
    if (!annotations.length && !annotationsError) {
      container.innerHTML = '<div class="hint">Nessuna annotazione su questa ripresa.</div>';
      return;
    }
    container.innerHTML = '';
    if (annotationsError) container.appendChild(notLoadedRow('Annotazioni non caricate', annotationsError, loadAnnotations));
    annotations.forEach((a) => {
      const div = document.createElement('div');
      div.className = 'region-item';
      const left = document.createElement('span');
      left.textContent = (a.label ? a.label : 'senza etichetta') + (a.notes ? ' — ' + a.notes : '');
      const right = document.createElement('span');
      right.style.display = 'flex';
      right.style.alignItems = 'center';
      right.style.gap = '8px';
      const dot = document.createElement('input');
      dot.type = 'color';
      dot.value = a.color || '#00fff2';
      dot.title = 'Cambia il colore di questa annotazione';
      dot.style.width = '24px';
      dot.style.height = '24px';
      dot.style.padding = '0';
      dot.style.border = 'none';
      dot.style.background = 'none';
      // Anteprima durante il trascinamento nel selettore, salvataggio (e voce
      // di annullamento) solo alla conferma: prima ogni colore intermedio
      // generava una richiesta e una voce nella pila dell'annulla.
      let committedColor = a.color;
      dot.addEventListener('input', () => { a.color = dot.value; redrawAnnotations(); });
      dot.addEventListener('change', () => {
        const target = dot.value;
        a.color = committedColor;
        recolorAnnotation(a, target)
          .then(() => { committedColor = target; })
          .catch(() => { dot.value = a.color; redrawAnnotations(); });
      });
      const edit = document.createElement('button');
      edit.type = 'button';
      edit.className = 'btn btn-sm';
      edit.textContent = '✎';
      edit.title = 'Modifica etichetta/note (per spostarla o ridimensionarla, trascina le sue maniglie in modalità Annota)';
      edit.addEventListener('click', () => editAnnotationText(a));
      const del = document.createElement('button');
      del.type = 'button';
      del.className = 'btn btn-sm btn-danger';
      del.textContent = '✕';
      del.title = 'Elimina annotazione';
      del.addEventListener('click', () => removeAnnotation(a).catch(() => {})); // errore già in pagina (persistFetch)
      right.appendChild(dot);
      right.appendChild(edit);
      // Un oggetto che il rilevamento non ha trovato, segnato a mano: conta
      // nella verifica (vedi DetectionReview e il pannello del rilevamento).
      if (a.shape_type !== 'polyline' && detection) {
        const miss = document.createElement('button');
        miss.type = 'button';
        miss.className = 'btn btn-sm';
        miss.textContent = '🎯';
        miss.title = 'Segna come oggetto non trovato dal rilevamento automatico (per misurarne la qualità)';
        miss.addEventListener('click', () => detection.markMissed(a, div));
        right.appendChild(miss);
      }
      // Zona di conteggio (StudyZone): lo storico dell'area conterà gli
      // oggetti rilevati dentro questa area in ogni ripresa dello studio.
      if (a.shape_type !== 'polyline' && a.id && CFG.hasGeoRef && CFG.captureId) {
        const zone = document.createElement('button');
        zone.type = 'button';
        zone.className = 'btn btn-sm';
        zone.textContent = '▦';
        zone.title = 'Usa come zona di conteggio: lo storico dell\'area conterà aerei, navi e veicoli rilevati qui dentro in ogni ripresa dello studio';
        zone.addEventListener('click', () => createZone(a));
        right.appendChild(zone);
      }
      right.appendChild(del);
      div.appendChild(left);
      div.appendChild(right);
      container.appendChild(div);
    });
  }

  async function createZone(a) {
    const name = window.prompt('Nome della zona di conteggio (es. "Piazzale nord", "Banchina 5"):', a.label || '');
    if (name === null) return;
    try {
      const data = await apiRequest('api/zones.php', { annotation_id: a.id, name: name.trim() });
      window.alert('Zona "' + data.zone.name + '" creata: i conteggi sono nello storico dell\'area, nella pagina dello studio.');
    } catch (e) {
      window.alert('Zona non creata: ' + e.message);
    }
  }

  function toCanvasCoords(e) {
    const rect = canvas.getBoundingClientRect();
    const scaleX = canvas.width / rect.width;
    const scaleY = canvas.height / rect.height;
    return [(e.clientX - rect.left) * scaleX, (e.clientY - rect.top) * scaleY];
  }

  // ---------- Scala e misurazione distanze ----------
  // meters-per-pixel calcolato separatamente per X e Y (non assunto uguale):
  // la bbox scaricata potrebbe avere un rapporto d'aspetto diverso da
  // larghezza/altezza dell'immagine richiesta, quindi i "pixel" non sono
  // necessariamente quadrati sul terreno. (mppX/mppY/scaleSource/measurements
  // dichiarati più in alto, vedi commento vicino a "let annotations".)
  function computeGeoScale() {
    // Risolta dal server (Detection::resolveMpp): la stessa per misure,
    // rilevamento e pubblicazione. Se manca, si calibra a mano.
    if (!CFG.mppX || !CFG.mppY) return;
    mppX = CFG.mppX;
    mppY = CFG.mppY;
    scaleSource = 'geo';
    updateScaleStatus();
    onScaleKnown();
  }

  function onScaleKnown() {
    if (!measurements.length) return;
    recomputeMeasurementDistances();
    redrawAnnotations();
    renderMeasurementList();
  }

  function updateScaleStatus() {
    const el = $('#an-scale-status');
    if (!el) return;
    if (scaleSource === 'geo') {
      el.textContent = `Scala da coordinate geografiche: ~${mppX.toFixed(2)} × ${mppY.toFixed(2)} m/pixel.`;
    } else if (scaleSource === 'manual') {
      el.textContent = `Scala da calibrazione manuale: ~${mppX.toFixed(2)} m/pixel (uniforme). Ricarica la pagina per ricalibrare.`;
    } else {
      el.textContent = 'Nessuna scala geografica nota per questa ripresa: la prima misurazione chiederà una lunghezza reale nota per calibrare la scala.';
    }
  }
  updateScaleStatus();

  // Ricalcola la distanza di ogni misurazione con la scala corrente: va
  // fatto ogni volta che la scala diventa nota (geografica o calibrata a
  // mano), perché le misure caricate prima di quel momento non ne avevano.
  function recomputeMeasurementDistances() {
    measurements.forEach((m) => {
      m.distanceM = pixelDistance(m.x1, m.y1, m.x2, m.y2).distanceM;
    });
  }

  // Una misura appena disegnata ha il suo id solo quando il server risponde:
  // modifiche ed eliminazione aspettano m.createPromise. Prima, fatte in
  // quell'intervallo, venivano saltate in silenzio, e una misura annullata
  // subito ricompariva al ricaricamento.
  function createMeasureOnServer(m) {
    m.id = undefined;
    const created = createAnnotationServer(measureCoordsFrac(m), m.color, m.label || null, null, 'measure')
      .then((id) => { m.id = id; });
    m.createPromise = created.catch(() => {}); // errore già segnalato in pagina da persistFetch
    return created;
  }
  /** Una misurazione disegnata senza rete sul server non c'è ancora: la prima modifica la crea. */
  async function updateMeasure(m, changes) {
    await m.createPromise;
    if (!m.id) await createMeasureOnServer(m);
    await updateAnnotationServer(m.id, changes);
  }
  /** Rimette sul server, e poi in elenco, una misurazione eliminata. */
  async function restoreMeasure(m, frac) {
    placeMeasure(m, frac);
    await createMeasureOnServer(m);
    placeMeasure(m, frac); // la finestra può essere cambiata durante l'attesa
    measurements.push(m);
    redrawAnnotations();
    renderMeasurementList();
  }

  function renderMeasurementList() {
    aircraftId.refresh();
    const container = $('#an-measurement-list');
    if (!measurements.length && !annotationsError) {
      container.innerHTML = '<div class="hint">Nessuna misurazione. Passa a modalità Misura e trascina sulla copia di lavoro.</div>';
      return;
    }
    container.innerHTML = '';
    if (annotationsError) container.appendChild(notLoadedRow('Misurazioni non caricate', annotationsError, loadAnnotations));
    measurements.forEach((m, i) => {
      const div = document.createElement('div');
      div.className = 'region-item';
      const left = document.createElement('span');
      left.textContent = `#${i + 1} — ${OrbitalMeasure.format(m.distanceM)}`;
      const labelInput = document.createElement('input');
      labelInput.type = 'text';
      labelInput.value = m.label || '';
      labelInput.placeholder = 'etichetta (opz.), es. "apertura alare"';
      labelInput.title = 'Etichetta di questa misurazione: appare anche sulla ripresa, accanto alla distanza.';
      labelInput.style.flex = '1';
      labelInput.style.minWidth = '140px';
      labelInput.addEventListener('click', (e) => e.stopPropagation()); // non selezionare/deselezionare la misurazione mentre si scrive
      labelInput.addEventListener('change', async () => {
        const label = labelInput.value, prevLabel = m.label || '';
        const show = (text) => {
          m.label = text;
          redrawAnnotations();
          aircraftId.refresh();
        };
        const save = (text) => updateMeasure(m, { label: text || null }).then(() => true);
        show(label);
        if (!await saveOrRetry('Etichetta non salvata', () => save(label))) {
          show(prevLabel);
          renderMeasurementList();
          return;
        }
        pushUndo(async () => {
          await save(prevLabel);
          show(prevLabel);
          renderMeasurementList(); // la casella di allora può non essere più in pagina
        });
      });
      const right = document.createElement('span');
      right.style.display = 'flex';
      right.style.alignItems = 'center';
      right.style.gap = '8px';
      const swatch = document.createElement('input');
      swatch.type = 'color';
      swatch.value = m.color || '#ffb020';
      swatch.title = 'Cambia il colore di questa misurazione';
      swatch.style.width = '24px';
      swatch.style.height = '24px';
      swatch.style.padding = '0';
      swatch.style.border = 'none';
      swatch.style.background = 'none';
      // 'input' scatta di continuo mentre si trascina nel selettore: lì solo
      // l'anteprima. Salvataggio e voce di annullamento su 'change' (colore
      // confermato): prima ogni passaggio intermedio mandava una richiesta —
      // che potevano arrivare fuori ordine lasciando salvato un colore
      // intermedio — e riempiva la pila dell'annulla.
      let colorBefore = m.color;
      swatch.addEventListener('input', () => {
        m.color = swatch.value;
        redrawAnnotations();
      });
      swatch.addEventListener('change', async () => {
        const prevColor = colorBefore, color = swatch.value;
        const save = (c) => updateMeasure(m, { color: c });
        colorBefore = m.color = color;
        redrawAnnotations();
        try {
          await save(color);
        } catch (err) { // errore già in pagina: a schermo torna quello archiviato
          colorBefore = m.color = swatch.value = prevColor;
          redrawAnnotations();
          return;
        }
        pushUndo(async () => {
          await save(prevColor);
          m.color = prevColor;
          redrawAnnotations();
          renderMeasurementList();
        });
      });
      const del = document.createElement('button');
      del.type = 'button';
      del.className = 'btn btn-sm btn-danger';
      del.textContent = '✕';
      del.title = 'Rimuovi misurazione';
      del.addEventListener('click', async () => {
        del.disabled = true;
        try {
          const frac = await dropMeasure(m);
          pushUndo(() => restoreMeasure(m, frac));
        } catch (err) { // errore già in pagina: la misura c'è ancora
          del.disabled = false;
        }
      });
      right.appendChild(swatch);
      right.appendChild(del);
      div.appendChild(left);
      div.appendChild(labelInput);
      div.appendChild(right);
      container.appendChild(div);
    });
  }

  /** Toglie una misurazione, dall'elenco solo quando il server l'ha eliminata. @return {Promise<object>} dov'era */
  async function dropMeasure(m) {
    await m.createPromise;
    if (m.id) await deleteAnnotationServer(m.id);
    const frac = measureCoordsFrac(m), idx = measurements.indexOf(m);
    if (idx !== -1) measurements.splice(idx, 1);
    redrawAnnotations();
    renderMeasurementList();
    return frac;
  }

  $('#an-measure-clear-btn').addEventListener('click', async (e) => {
    if (!measurements.length || !confirm('Cancellare tutte le misurazioni? Vengono rimosse anche dall\'archivio; con Annulla tornano tutte insieme.')) return;
    const removed = [];
    e.target.disabled = true;
    try {
      for (const m of measurements.slice()) removed.push([m, await dropMeasure(m)]);
    } catch (err) { /* già segnalato in pagina: le altre restano in elenco */ }
    e.target.disabled = false;
    if (!removed.length) return;
    pushUndo(async () => {
      // Chi è già tornata esce dall'elenco: se la rete cade a metà, riprovando
      // tornano solo le altre.
      while (removed.length) {
        await restoreMeasure(...removed[0]);
        removed.shift();
      }
    });
  });

  $('#an-show-scale-bar').addEventListener('change', (e) => {
    showScaleBar = e.target.checked;
    redrawAnnotations();
  });

  function pixelDistance(x1, y1, x2, y2) {
    // Converte lo spostamento in pixel canvas in pixel dell'immagine
    // originale (naturalWidth/Height), poi in metri reali per asse.
    const natW = imgLeft.naturalWidth, natH = imgLeft.naturalHeight;
    const dxPx = ((x2 - x1) / canvas.width) * natW;
    const dyPx = ((y2 - y1) / canvas.height) * natH;
    return { distanceM: OrbitalMeasure.distance(dxPx, dyPx, mppX, mppY, CFG.rotation), dxPx, dyPx };
  }

  // ---------- Pannelli ----------
  const shadow = setupShadowPanel({ cfg: CFG, enterMeasure: () => enterMode('measure') });

  const aircraftId = setupAircraftId({
    measurements,
    mpp: () => (mppX && mppY ? (mppX + mppY) / 2 : null),
    // Rettangolo che racchiude le misure scelte (il velivolo), con il nome del
    // tipo: compare sulla ripresa e nello storico dell'area.
    async annotate(used, type) {
      const xs = used.flatMap((m) => [m.x1, m.x2]), ys = used.flatMap((m) => [m.y1, m.y2]);
      const pad = 4;
      const box = AnnotationShapes.between(
        [Math.max(0, Math.min(...xs) - pad), Math.max(0, Math.min(...ys) - pad)],
        [Math.min(canvas.width, Math.max(...xs) + pad), Math.min(canvas.height, Math.max(...ys) + pad)],
      );
      const label = type.name + '?';
      await addAnnotation({
        shape_type: 'rect', coords: AnnotationShapes.fractions(box, [canvas.width, canvas.height]), color: currentAnnotateColor, label,
        notes: 'Tipo compatibile con le misure (' + Math.round(type.compatibility * 100) + '%), da confermare',
      });
      annotationsChanged();
      return label;
    },
  });

  const detection = setupDetectionPanel({
    cfg: CFG,
    view: detected,
    redraw: redrawAnnotations,
    annotations,
    annotate: (a) => addAnnotation({ shape_type: 'polygon', ...a }),
    annotated: annotationsChanged,
    defaultColor: () => currentAnnotateColor,
    ready: pageReady,
  });

  const imageryIsEsri = () => !!(CFG.imagery && CFG.imagery.isEsri);
  const crop = setupCropPanel({
    image: imgRight, cfg: CFG, copy, isEsri: imageryIsEsri,
    drawMarks: (ctx, w, h) => drawMarks(ctx, w, h),
    drawScale: (ctx, w, h) => drawScaleBar(ctx, w, h, imgRight.naturalWidth),
  });

  // La copia di lavoro CON le regolazioni correnti, mai l'immagine "nuda".
  setupShareBlock({
    prefix: 'an',
    subject: () => ({ kind: 'capture', ref_id: CFG.captureId, study_id: CFG.studyId }),
    isEsri: imageryIsEsri,
    async content(form) {
      // Che cosa contiene, per il riquadro dei dati tecnici.
      const processing = { ...copy.processing(), overlay: overlay.loaded, layer: copy.withLayer() };
      const rendered = copy.render();
      const blob = await new Promise((resolve) => rendered.toBlob(resolve, 'image/jpeg', 0.92));
      if (!blob) throw new Error('impossibile generare l\'immagine');
      form.append('image', blob, 'ripresa_' + CFG.captureId + '.jpg');
      form.append('natural_width', imgRight.naturalWidth);
      form.append('processing', JSON.stringify(processing));
    },
  });

  // ---------- Disegno con il puntatore ----------
  (function setupDrawing() {
    let startX = 0, startY = 0;
    let dragState = null; // vedi handleStart per le forme possibili

    const size = () => [canvas.width, canvas.height];
    const selection = (x, y) => AnnotationShapes.between([startX, startY], [x, y]);

    function previewRect(x, y) {
      redrawAnnotations();
      const ctx = canvas.getContext('2d');
      ctx.strokeStyle = '#ffb020';
      ctx.lineWidth = 2;
      ctx.setLineDash([4, 3]);
      ctx.strokeRect(...selection(x, y));
      ctx.setLineDash([]);
    }

    function previewLine(x1, y1, x2, y2) {
      redrawAnnotations();
      const ctx = canvas.getContext('2d');
      ctx.strokeStyle = currentMeasureColor;
      ctx.lineWidth = 2;
      ctx.setLineDash([4, 3]);
      ctx.beginPath();
      ctx.moveTo(x1, y1);
      ctx.lineTo(x2, y2);
      ctx.stroke();
      ctx.setLineDash([]);
      const { distanceM } = pixelDistance(x1, y1, x2, y2);
      if (distanceM !== null) {
        ctx.font = '12px "Share Tech Mono", monospace';
        ctx.fillStyle = currentMeasureColor;
        ctx.fillText(OrbitalMeasure.format(distanceM), (x1 + x2) / 2 + 6, (y1 + y2) / 2 - 6);
      }
    }

    async function finishAnnotate(x, y) {
      const box = selection(x, y);
      if (Math.min(box[2], box[3]) * zoom.getScale() < 6) { redrawAnnotations(); return; } // soglie in px a schermo, indipendenti dallo zoom

      const label = prompt('Etichetta annotazione (es. "Nuova struttura"):', '');
      if (label === null) { redrawAnnotations(); return; }
      const notes = prompt('Note (opzionale):', '') || '';

      const fresh = { shape_type: 'rect', coords: AnnotationShapes.fractions(box, size()), color: currentAnnotateColor, label, notes };
      const a = await saveOrRetry('Annotazione non salvata', () => addAnnotation(fresh));
      if (!a) { redrawAnnotations(); return; }
      annotationsChanged();
      undoCreation(a);
    }

    function finishMeasure(x, y) {
      const pixelLen = Math.hypot(x - startX, y - startY);
      if (pixelLen * zoom.getScale() < 6) { redrawAnnotations(); return; } // a 10× una misura di pochi px canvas è legittima
      const { dxPx, dyPx } = pixelDistance(startX, startY, x, y);
      if (shadow.readTime((x - startX) / canvas.width, (y - startY) / canvas.height, Math.hypot(dxPx, dyPx))) {
        redrawAnnotations();
        return;
      }

      if (!mppX || !mppY) {
        const known = prompt('Nessuna scala geografica nota per questa ripresa. Indica la lunghezza reale (in metri) di questa linea per calibrare la scala:', '');
        const knownM = OrbitalText.parseMetres(known); // anche con la virgola: "12,9"
        if (!knownM) {
          if (known) window.alert('Lunghezza non valida: scrivi un numero di metri, per esempio 12,9.');
          redrawAnnotations();
          return;
        }
        mppX = mppY = knownM / Math.hypot(dxPx, dyPx);
        scaleSource = 'manual';
        updateScaleStatus();
        recomputeMeasurementDistances();
      }

      const { distanceM } = pixelDistance(startX, startY, x, y);
      const label = shadow.heightLabel(distanceM);
      const m = { x1: startX, y1: startY, x2: x, y2: y, distanceM, color: currentMeasureColor, label };
      measurements.push(m);
      redrawAnnotations();
      renderMeasurementList();
      // Persistite come le annotazioni (riga annotations shape_type
      // 'measure'): sopravvivono al ricaricamento della pagina.
      saveOrRetry('Misurazione non salvata', () => createMeasureOnServer(m));
      pushUndo(() => dropMeasure(m));
    }

    function finishCrop(x, y) {
      const box = selection(x, y);
      redrawAnnotations();
      if (Math.min(box[2], box[3]) * zoom.getScale() < 10) return;
      crop.select(AnnotationShapes.nativeRect(box, size(), [imgRight.naturalWidth, imgRight.naturalHeight]));
    }

    function handleStart(x, y) {
      if (mode === 'annotate') {
        // Trascinamento di un vertice di una polilinea/poligono già esistente.
        const vHit = AnnotationShapes.vertex(annotations, size(), x, y, handleHitR());
        if (vHit) {
          dragState = { type: 'drag-poly-vertex', ann: vHit.ann, idx: vHit.idx, prevCoords: { points: vHit.ann.coords.points.map((p) => p.slice()) } };
          return;
        }
        // Disegno polilinea/poligono: ogni clic aggiunge un vertice.
        if (annotateShape === 'polyline' || annotateShape === 'polygon') {
          dragState = null;
          if (polyDraft && polyDraft.saving) return;
          if (!polyDraft) polyDraft = { shape: annotateShape, points: [] };
          polyDraft.points.push([x, y]);
          const btn = $('#an-annotate-finish-shape');
          if (btn) btn.style.display = '';
          redrawAnnotations();
          dragState = null;
          return;
        }
        const handleHit = AnnotationShapes.corner(annotations, size(), x, y, handleHitR());
        if (handleHit) {
          dragState = { type: 'resize', ann: handleHit.ann, fixed: handleHit.fixed, prevCoords: { ...handleHit.ann.coords } };
          return;
        }
        const bodyHit = AnnotationShapes.body(annotations, size(), x, y, handleHitR());
        if (bodyHit) {
          const c = bodyHit.coords;
          dragState = {
            type: 'move', ann: bodyHit, prevCoords: { ...c },
            grabDX: x - c.x * canvas.width, grabDY: y - c.y * canvas.height,
          };
          return;
        }
        dragState = { type: 'draw-annotate' };
        startX = x; startY = y;
      } else if (mode === 'measure') {
        const handleHit = AnnotationShapes.endpoint(measurements, x, y, handleHitR());
        if (handleHit) {
          dragState = { type: 'drag-endpoint', m: handleHit.m, end: handleHit.end, prev: measureCoordsFrac(handleHit.m), prevLabel: handleHit.m.label };
          return;
        }
        dragState = { type: 'draw-measure' };
        startX = x; startY = y;
      } else if (mode === 'crop') {
        dragState = { type: 'draw-crop' };
        startX = x; startY = y;
      } else if (mode === 'overlay') {
        const grabbed = overlay.grab(x, y);
        dragState = grabbed && { type: 'overlay', grabbed };
      } else {
        dragState = null;
      }
    }

    function handleMove(x, y) {
      if (!dragState) return;
      if (dragState.type === 'draw-annotate' || dragState.type === 'draw-crop') {
        previewRect(x, y);
      } else if (dragState.type === 'draw-measure') {
        previewLine(startX, startY, x, y);
      } else if (dragState.type === 'resize') {
        dragState.ann.coords = AnnotationShapes.fractions(AnnotationShapes.between(dragState.fixed, [x, y]), size());
        redrawAnnotations();
      } else if (dragState.type === 'move') {
        dragState.ann.coords = AnnotationShapes.moved(dragState.prevCoords, size(), x - dragState.grabDX, y - dragState.grabDY);
        redrawAnnotations();
      } else if (dragState.type === 'drag-poly-vertex') {
        dragState.ann.coords.points[dragState.idx] = [x / canvas.width, y / canvas.height];
        redrawAnnotations();
      } else if (dragState.type === 'drag-endpoint') {
        const m = dragState.m;
        if (dragState.end === 1) { m.x1 = x; m.y1 = y; } else { m.x2 = x; m.y2 = y; }
        const { distanceM } = pixelDistance(m.x1, m.y1, m.x2, m.y2);
        m.distanceM = distanceM;
        // Ombra corretta: l'altezza nell'etichetta va rifatta con lei.
        if (distanceM) m.label = OrbitalShadow.relabel(m.label, distanceM, OrbitalMeasure.format(distanceM));
        redrawAnnotations();
      } else if (dragState.type === 'overlay') {
        overlay.drag(dragState.grabbed, x, y);
      }
    }

    async function handleEnd(x, y) {
      if (!dragState) return;
      const state = dragState;
      dragState = null;

      if (state.type === 'draw-annotate') { await finishAnnotate(x, y); return; }
      if (state.type === 'draw-measure') { finishMeasure(x, y); return; }
      if (state.type === 'draw-crop') { finishCrop(x, y); return; }

      if (state.type === 'resize' || state.type === 'move' || state.type === 'drag-poly-vertex') {
        const a = state.ann;
        const newCoords = state.type === 'drag-poly-vertex'
          ? { points: a.coords.points.map((p) => p.slice()) }
          : { ...a.coords };
        const prevCoords = state.prevCoords;
        try {
          await updateAnnotationServer(a.id, { coords: newCoords });
        } catch (err) {
          // Non salvata: torna dov'è in archivio, invece di sembrare spostata.
          a.coords = prevCoords;
          redrawAnnotations();
          return;
        }
        annotationsChanged();
        pushUndo(async () => {
          await updateAnnotationServer(a.id, { coords: prevCoords });
          a.coords = prevCoords;
          annotationsChanged();
        });
      } else if (state.type === 'drag-endpoint') {
        const m = state.m;
        renderMeasurementList();
        const restore = () => { placeMeasure(m, state.prev); m.label = state.prevLabel; };
        // L'etichetta con le coordinate: l'altezza da un'ombra si rifà con la linea.
        const save = (coords, label) => updateMeasure(m, { coords, label: label || null });
        try {
          await save(measureCoordsFrac(m), m.label);
        } catch (err) {
          restore();
          redrawAnnotations();
          renderMeasurementList();
          return;
        }
        pushUndo(async () => {
          await save(state.prev, state.prevLabel);
          restore();
          redrawAnnotations();
          renderMeasurementList();
        });
      } else {
        redrawAnnotations();
      }
    }

    // Punto del trascinamento riportato dentro l'immagine: il mouse può
    // uscirne, e un ritaglio "oltre il bordo" prendeva le coordinate
    // dell'immagine intera. La sovrapposizione invece può sporgere.
    function pointAt(e) {
      const [x, y] = toCanvasCoords(e);
      if (mode === 'overlay') return [x, y];
      return [Math.max(0, Math.min(canvas.width, x)), Math.max(0, Math.min(canvas.height, y))];
    }

    function canInteract() {
      return mode === 'annotate' || mode === 'measure' || mode === 'crop' || mode === 'overlay';
    }

    canvas.addEventListener('mousedown', (e) => {
      if (e.button !== 0 || !canInteract()) return; // il destro mette il segnaposto (geo-bar.js)
      const [x, y] = pointAt(e);
      handleStart(x, y);
    });
    canvas.addEventListener('mousemove', (e) => {
      if (!dragState) return;
      const [x, y] = pointAt(e);
      handleMove(x, y);
    });
    window.addEventListener('mouseup', (e) => {
      if (!dragState) return;
      const [x, y] = pointAt(e);
      handleEnd(x, y);
    });

    // Touch (gestures.js): il gesto a un dito parte solo al primo movimento, o
    // al rilascio se è un tocco, e il secondo dito lo annulla.
    let before = null; // sovrapposizione e vertici prima del gesto
    // Tutto com'era: prima un'annotazione interrotta a metà restava spostata
    // solo a schermo, e la modifica successiva ne salvava la posizione.
    function cancelDrag() {
      const s = dragState;
      dragState = null;
      if (s && s.prevCoords) {
        s.ann.coords = s.prevCoords;
      } else if (s && s.type === 'drag-endpoint') {
        placeMeasure(s.m, s.prev);
        s.m.label = s.prevLabel;
      } else if (s && s.type === 'overlay') {
        overlay.restore(before.overlay);
      } else if (polyDraft && !polyDraft.saving && polyDraft.points.length > before.vertices) {
        polyDraft.points.length = before.vertices; // il vertice messo dal primo dito
        if (!before.vertices) cancelPolyDraft();
      }
      redrawAnnotations();
    }
    OrbitalGestures.onDrag(canvas, {
      enabled: canInteract,
      point: pointAt,
      start([x, y]) {
        before = { overlay: overlay.snapshot(), vertices: polyDraft ? polyDraft.points.length : 0 };
        handleStart(x, y);
      },
      move: ([x, y]) => handleMove(x, y),
      end: ([x, y]) => { handleEnd(x, y); },
      cancel: cancelDrag,
    });
  })();

  setupFloatingPreview({ image: imgRight, pixelAspect: CFG.pixelAspect || 1 });
  loadAnnotations();
})();
