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
  const MIN_SCALE = 1, MAX_SCALE = 10, STEP = 1.25;
  let scale = 1, tx = 0, ty = 0;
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

  function applyTransform() {
    const t = `translate(${tx}px, ${ty}px) scale(${scale})`;
    contentLeft.style.transform = t;
    contentRight.style.transform = t;
    [contentLeft, contentRight].forEach((c) => c.style.setProperty('--zoom', scale));
    $('#an-zoom-level').textContent = Math.round(scale * 100) + '%';
    syncViewports();
  }

  // Sull'originale (a sinistra) non si disegna: intero, lascia sempre scorrere la pagina.
  function syncViewports() {
    [viewportLeft, viewportRight].forEach((v) => {
      v.classList.toggle('mode-pan', mode === 'pan');
      OrbitalGestures.pageScroll(v, scale <= 1.001 && (mode === 'pan' || v === viewportLeft));
    });
  }

  function clampPan(viewport) {
    const vw = viewport.clientWidth, vh = viewport.clientHeight;
    const cw = vw * scale, ch = vh * scale;
    tx = Math.max(Math.min(0, vw - cw), Math.min(0, tx));
    ty = Math.max(Math.min(0, vh - ch), Math.min(0, ty));
  }

  function zoomAt(viewport, cx, cy, factor) {
    const newScale = Math.max(MIN_SCALE, Math.min(MAX_SCALE, scale * factor));
    if (newScale === scale) return;
    const contentX = (cx - tx) / scale;
    const contentY = (cy - ty) / scale;
    tx = cx - contentX * newScale;
    ty = cy - contentY * newScale;
    scale = newScale;
    clampPan(viewport);
    applyTransform();
    resizeAnnotateCanvas();
  }

  [viewportLeft, viewportRight].forEach((viewport) => {
    viewport.addEventListener('wheel', (e) => {
      e.preventDefault();
      const rect = viewport.getBoundingClientRect();
      zoomAt(viewport, e.clientX - rect.left, e.clientY - rect.top, e.deltaY < 0 ? STEP : 1 / STEP);
    }, { passive: false });
  });

  $('#an-zoom-in').addEventListener('click', () => zoomAt(viewportRight, viewportRight.clientWidth / 2, viewportRight.clientHeight / 2, STEP));
  $('#an-zoom-out').addEventListener('click', () => zoomAt(viewportRight, viewportRight.clientWidth / 2, viewportRight.clientHeight / 2, 1 / STEP));
  $('#an-zoom-reset').addEventListener('click', () => {
    scale = 1; tx = 0; ty = 0;
    applyTransform();
    resizeAnnotateCanvas();
  });

  // ---------- Pan a trascinamento (mouse + touch), attivo solo in modalità Sposta ----------
  function setupPan(viewport) {
    let panning = false, startX = 0, startY = 0, startTx = 0, startTy = 0;
    viewport.addEventListener('mousedown', (e) => {
      if (e.button !== 0 || mode !== 'pan' || scale <= 1.001) return;
      panning = true;
      startX = e.clientX; startY = e.clientY;
      startTx = tx; startTy = ty;
      viewport.classList.add('panning');
    });
    window.addEventListener('mousemove', (e) => {
      if (!panning) return;
      tx = startTx + (e.clientX - startX);
      ty = startTy + (e.clientY - startY);
      clampPan(viewport);
      applyTransform();
      // La barra di scala live è ancorata all'area visibile: durante il pan
      // va ridisegnata per restare nell'angolo, il resto del canvas overlay
      // si sposta già col transform CSS.
      if (showScaleBar) redrawAnnotations();
    });
    window.addEventListener('mouseup', () => {
      if (!panning) return;
      panning = false;
      viewport.classList.remove('panning');
      resizeAnnotateCanvas();
    });

    viewport.addEventListener('touchstart', (e) => {
      if (e.touches.length !== 1 || mode !== 'pan' || scale <= 1.001) return;
      panning = true;
      const t = e.touches[0];
      startX = t.clientX; startY = t.clientY;
      startTx = tx; startTy = ty;
    }, { passive: true });
    viewport.addEventListener('touchmove', (e) => {
      if (!panning || e.touches.length !== 1) return;
      e.preventDefault();
      const t = e.touches[0];
      tx = startTx + (t.clientX - startX);
      ty = startTy + (t.clientY - startY);
      clampPan(viewport);
      applyTransform();
      if (showScaleBar) redrawAnnotations();
    }, { passive: false });
    ['touchend', 'touchcancel'].forEach((type) => viewport.addEventListener(type, () => {
      if (!panning) return;
      panning = false;
      resizeAnnotateCanvas();
    }));

    // Pinch-to-zoom (due dita), equivalente touch della rotellina.
    let pinchStartDist = null, pinchStartScale = 1;
    const dist = (a, b) => Math.hypot(a.clientX - b.clientX, a.clientY - b.clientY);
    viewport.addEventListener('touchstart', (e) => {
      if (e.touches.length === 2) { pinchStartDist = dist(e.touches[0], e.touches[1]); pinchStartScale = scale; }
    }, { passive: true });
    viewport.addEventListener('touchmove', (e) => {
      if (e.touches.length !== 2 || !pinchStartDist) return;
      e.preventDefault();
      const rect = viewport.getBoundingClientRect();
      const mid = { x: (e.touches[0].clientX + e.touches[1].clientX) / 2 - rect.left, y: (e.touches[0].clientY + e.touches[1].clientY) / 2 - rect.top };
      const targetScale = Math.max(MIN_SCALE, Math.min(MAX_SCALE, pinchStartScale * (dist(e.touches[0], e.touches[1]) / pinchStartDist)));
      zoomAt(viewport, mid.x, mid.y, targetScale / scale);
    }, { passive: false });
    ['touchend', 'touchcancel'].forEach((type) => viewport.addEventListener(type, (e) => { if (e.touches.length < 2) pinchStartDist = null; }));
  }
  setupPan(viewportLeft);
  setupPan(viewportRight);

  // ---------- Coordinate sotto il cursore, "vai a coordinata" (geo-bar.js) ----------
  OrbitalGeo.bar($('#an-geo-bar'), {
    affine: () => CFG.geoAffine,
    surfaces: [{ viewport: viewportLeft, content: contentLeft }, { viewport: viewportRight, content: contentRight }],
    focus(fx, fy) {
      const vw = viewportRight.clientWidth, vh = viewportRight.clientHeight;
      scale = Math.max(scale, 4);
      tx = vw / 2 - fx * vw * scale;
      ty = vh / 2 - fy * vh * scale;
      clampPan(viewportRight);
      applyTransform();
      resizeAnnotateCanvas();
    },
  });

  $$('#an-mode-toggle .mode-btn').forEach((btn) => {
    btn.addEventListener('click', () => {
      mode = btn.dataset.mode;
      $$('#an-mode-toggle .mode-btn').forEach((b) => b.classList.toggle('active', b === btn));
      syncViewports();
      // Le maniglie (annotazioni/misure/overlay) dipendono da `mode` per
      // decidere se disegnarsi: al cambio modalità vanno ridisegnate subito,
      // altrimenti restano quelle (assenti o presenti) della modalità
      // precedente fino al prossimo evento che tocchi il canvas.
      if (mode !== 'annotate' && typeof cancelPolyDraft === 'function') cancelPolyDraft();
      if (mode !== 'measure') disarmShadowMeasure();
      redrawAnnotations();
      renderOverlay();
    });
  });
  syncViewports();

  // ---------- Regolazioni in tempo reale (CSS + filtro SVG, zero rete) ----------
  // Luminosità/contrasto/saturazione: funzioni filter() native del browser,
  // istantanee. Nitidezza: nessuna funzione CSS nativa esiste, quindi si usa
  // un filtro SVG feConvolveMatrix (kernel di sharpening) il cui kernelMatrix
  // viene ricalcolato ad ogni movimento dello slider — anch'esso applicato
  // dal browser in tempo reale, senza alcuna chiamata al servizio di analisi.
  const svgNS = 'http://www.w3.org/2000/svg';
  const svg = document.createElementNS(svgNS, 'svg');
  svg.setAttribute('width', '0');
  svg.setAttribute('height', '0');
  svg.style.position = 'absolute';

  const filterEl = document.createElementNS(svgNS, 'filter');
  filterEl.setAttribute('id', 'an-sharpen-filter');
  // I filtri SVG lavorano per default in spazio colore lineare, mentre il
  // salvataggio (applyPixelAdjustments) e il servizio di analisi lavorano in
  // sRGB: senza questo, nitidezza e gamma dell'anteprima non coincidevano
  // con il file salvato.
  filterEl.setAttribute('color-interpolation-filters', 'sRGB');
  const convolve = document.createElementNS(svgNS, 'feConvolveMatrix');
  convolve.setAttribute('order', '3');
  convolve.setAttribute('divisor', '1');
  convolve.setAttribute('bias', '0');
  convolve.setAttribute('edgeMode', 'duplicate');
  convolve.setAttribute('preserveAlpha', 'true');
  filterEl.appendChild(convolve);
  svg.appendChild(filterEl);

  // Gamma: anche qui nessuna funzione CSS filter() nativa esiste, ma SVG ha
  // esattamente feComponentTransfer type="gamma" per questo (stessa formula
  // usata server-side in enhance.py: C' = C^(1/gamma)), quindi anche questo
  // resta un aggiustamento istantaneo lato browser, nessuna chiamata al
  // servizio di analisi.
  const gammaFilterEl = document.createElementNS(svgNS, 'filter');
  gammaFilterEl.setAttribute('id', 'an-gamma-filter');
  gammaFilterEl.setAttribute('color-interpolation-filters', 'sRGB');
  const gammaTransfer = document.createElementNS(svgNS, 'feComponentTransfer');
  const gammaFuncs = ['feFuncR', 'feFuncG', 'feFuncB'].map((tag) => {
    const fn = document.createElementNS(svgNS, tag);
    fn.setAttribute('type', 'gamma');
    fn.setAttribute('amplitude', '1');
    fn.setAttribute('offset', '0');
    gammaTransfer.appendChild(fn);
    return fn;
  });
  gammaFilterEl.appendChild(gammaTransfer);
  svg.appendChild(gammaFilterEl);

  document.body.appendChild(svg);

  function sharpenKernel(amount) {
    // amount: 0-100 dallo slider -> k: 0-2 (0 = nessun effetto).
    const k = (amount / 100) * 2;
    return `0 ${-k} 0 ${-k} ${1 + 4 * k} ${-k} 0 ${-k} 0`;
  }

  const adjust = { brightness: 100, contrast: 100, saturate: 100, sharpen: 0, gamma: 1.0 };

  function applyLiveFilters() {
    let f = `brightness(${adjust.brightness}%) contrast(${adjust.contrast}%) saturate(${adjust.saturate}%)`;
    if (adjust.gamma !== 1.0) {
      const exponent = 1 / adjust.gamma;
      gammaFuncs.forEach((fn) => fn.setAttribute('exponent', exponent));
      f += ' url(#an-gamma-filter)';
    }
    if (adjust.sharpen > 0) {
      convolve.setAttribute('kernelMatrix', sharpenKernel(adjust.sharpen));
      f += ' url(#an-sharpen-filter)';
    }
    imgRight.style.filter = f;
  }

  const SLIDER_MAP = [
    ['an-brightness', 'an-val-brightness', 'brightness', (v) => v + '%'],
    ['an-contrast', 'an-val-contrast', 'contrast', (v) => v + '%'],
    ['an-saturate', 'an-val-saturate', 'saturate', (v) => v + '%'],
    ['an-sharpen', 'an-val-sharpen', 'sharpen', (v) => v],
    ['an-gamma', 'an-val-gamma', 'gamma', (v) => v.toFixed(1)],
  ];
  SLIDER_MAP.forEach(([inputId, outId, key, fmt]) => {
    const input = $('#' + inputId);
    const out = $('#' + outId);
    input.addEventListener('input', () => {
      adjust[key] = parseFloat(input.value);
      out.textContent = fmt(adjust[key]);
      applyLiveFilters();
    });
  });

  function resetSliders() {
    adjust.brightness = 100; adjust.contrast = 100; adjust.saturate = 100; adjust.sharpen = 0; adjust.gamma = 1.0;
    SLIDER_MAP.forEach(([inputId, outId, key, fmt]) => {
      $('#' + inputId).value = adjust[key];
      $('#' + outId).textContent = fmt(adjust[key]);
    });
    applyLiveFilters();
  }
  $('#an-reset-btn').addEventListener('click', resetSliders);

  // ---------- Salva come nuova ripresa ----------
  // Riproduce via canvas, pixel per pixel e alla risoluzione originale, le
  // stesse formule usate dai filtri CSS/SVG live (stesso ordine di
  // applicazione: luminosità -> contrasto -> saturazione -> gamma ->
  // nitidezza), così il file salvato corrisponde esattamente a quanto visto
  // in anteprima. Se sono stati applicati filtri avanzati (server-side),
  // imgRight punta già al risultato elaborato: questa funzione parte sempre
  // dall'immagine correntemente caricata, qualunque essa sia.
  // Applica le regolazioni correnti (adjust.*) direttamente sui pixel di un
  // canvas già disegnato — riusata sia per il salvataggio dell'intera copia
  // di lavoro (renderAdjustedCanvas) sia per il ritaglio per la ricerca
  // inversa (renderCropFromSelection), così il frammento ritagliato riflette
  // le stesse regolazioni visibili in anteprima, non l'immagine "nuda".
  function clamp255(v) { return v < 0 ? 0 : (v > 255 ? 255 : v); }

  function applyPixelAdjustments(ctx, w, h) {
    const imageData = ctx.getImageData(0, 0, w, h);
    const data = imageData.data;

    const b = adjust.brightness / 100;
    const c = adjust.contrast / 100;
    const s = adjust.saturate / 100;
    const invGamma = 1 / adjust.gamma;
    // Matrice di saturazione preservante la luminanza (stessa usata dal
    // filtro SVG/CSS saturate() nativo dei browser).
    const sm = [
      0.213 + 0.787 * s, 0.715 - 0.715 * s, 0.072 - 0.072 * s,
      0.213 - 0.213 * s, 0.715 + 0.285 * s, 0.072 - 0.072 * s,
      0.213 - 0.213 * s, 0.715 - 0.715 * s, 0.072 + 0.928 * s,
    ];
    // LUT gamma (0-255 -> 0-255): identica alla formula server-side in
    // enhance.py gamma_correction().
    const gammaLut = new Float64Array(256);
    for (let v = 0; v < 256; v++) gammaLut[v] = Math.pow(v / 255, invGamma) * 255;

    for (let i = 0; i < data.length; i += 4) {
      let r = data[i], g = data[i + 1], bl = data[i + 2];
      // Limite a 0-255 dopo OGNI passo, come fa il browser fra un filtro CSS
      // e il successivo: con un solo limite finale, luminosità alta seguita
      // da contrasto basso dava un file salvato visibilmente più chiaro di
      // quello visto in anteprima (es. 200 -> 191 a schermo, 255 nel file).
      r = clamp255(r * b); g = clamp255(g * b); bl = clamp255(bl * b); // luminosità
      r = clamp255((r - 128) * c + 128); g = clamp255((g - 128) * c + 128); bl = clamp255((bl - 128) * c + 128); // contrasto
      const r2 = sm[0] * r + sm[1] * g + sm[2] * bl;
      const g2 = sm[3] * r + sm[4] * g + sm[5] * bl;
      const b2 = sm[6] * r + sm[7] * g + sm[8] * bl; // saturazione
      const ri = Math.max(0, Math.min(255, Math.round(r2)));
      const gi = Math.max(0, Math.min(255, Math.round(g2)));
      const bi = Math.max(0, Math.min(255, Math.round(b2)));
      data[i] = adjust.gamma !== 1.0 ? gammaLut[ri] : ri; // gamma
      data[i + 1] = adjust.gamma !== 1.0 ? gammaLut[gi] : gi;
      data[i + 2] = adjust.gamma !== 1.0 ? gammaLut[bi] : bi;
    }

    if (adjust.sharpen > 0) {
      const k = (adjust.sharpen / 100) * 2;
      const kernel = [0, -k, 0, -k, 1 + 4 * k, -k, 0, -k, 0];
      const src = new Uint8ClampedArray(data); // copia pre-convoluzione
      for (let y = 0; y < h; y++) {
        for (let x = 0; x < w; x++) {
          for (let ch = 0; ch < 3; ch++) {
            let sum = 0, ki = 0;
            for (let ky = -1; ky <= 1; ky++) {
              for (let kx = -1; kx <= 1; kx++, ki++) {
                const sx = Math.min(w - 1, Math.max(0, x + kx));
                const sy = Math.min(h - 1, Math.max(0, y + ky));
                sum += src[(sy * w + sx) * 4 + ch] * kernel[ki];
              }
            }
            data[(y * w + x) * 4 + ch] = Math.max(0, Math.min(255, sum));
          }
        }
      }
    }

    ctx.putImageData(imageData, 0, 0);
  }

  // Pixel della ripresa non quadrati a terra (vedi Capture::pixelAspect): la
  // vista la mostra con le proporzioni reali, il file resta nella sua griglia.
  // Annotazioni, misure, testi e sovrapposizione si disegnano quindi nello
  // spazio della vista e si riportano nella griglia del file: rivedendo la copia
  // salvata — mostrata anch'essa corretta — cerchi e scritte tornano giusti.
  const PIXEL_ASPECT = CFG.pixelAspect || 1;
  function drawInViewSpace(ctx, w, h, draw) {
    ctx.save();
    ctx.scale(1, PIXEL_ASPECT);
    draw(w, h / PIXEL_ASPECT);
    ctx.restore();
  }

  // Copia a pixel quadrati, per ciò che esce dalla piattaforma dal browser
  // (appunti, scaricamento): ciò che si pubblica lo corregge il server.
  function squarePixels(source) {
    if (PIXEL_ASPECT === 1) return source;
    const out = document.createElement('canvas');
    out.width = source.width;
    out.height = Math.max(1, Math.round(source.height / PIXEL_ASPECT));
    const ctx = out.getContext('2d');
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(source, 0, 0, out.width, out.height);
    return out;
  }

  function renderAdjustedCanvas() {
    const canvas = document.createElement('canvas');
    canvas.width = imgRight.naturalWidth;
    canvas.height = imgRight.naturalHeight;
    const ctx = canvas.getContext('2d');
    ctx.drawImage(imgRight, 0, 0);
    applyPixelAdjustments(ctx, canvas.width, canvas.height);
    // La sovrapposizione (se caricata) va sopra, fuori dalle regolazioni
    // pixel della ripresa base: è un riferimento esterno, non fa parte
    // della ripresa satellitare e non va storto da luminosità/contrasto/ecc.
    drawInViewSpace(ctx, canvas.width, canvas.height, (w, h) => drawOverlayOnto(ctx, w, h));
    // Annotazioni/misurazioni/scala: livello aggiuntivo, incorporato SOLO se
    // l'analista lo sceglie esplicitamente (checkbox "Includi annotazioni/
    // misurazioni/scala") — mai per default, per non far trapelare segni di
    // lavoro in un salvataggio/condivisione senza accorgersene. Niente
    // maniglie di modifica: non sono contenuto, solo un aiuto mentre si
    // lavora dal vivo.
    const includeOverlayLayerEl = $('#an-include-overlay-layer');
    if (includeOverlayLayerEl && includeOverlayLayerEl.checked) {
      drawInViewSpace(ctx, canvas.width, canvas.height, (w, h) => drawOverlayLayer(ctx, w, h, false));
    }
    return canvas;
  }

  const saveBtn = $('#an-save-btn');
  saveBtn.addEventListener('click', () => {
    // Un doppio clic caricava due riprese identiche: il pulsante resta
    // disattivato finché il salvataggio non termina (o fallisce).
    if (saveBtn.disabled) return;
    saveBtn.disabled = true;
    const status = $('#an-status');
    status.textContent = 'Rendering in corso...';
    const canvas = renderAdjustedCanvas();
    canvas.toBlob(async (blob) => {
      if (!blob) { status.textContent = 'Errore: impossibile generare l\'immagine.'; saveBtn.disabled = false; return; }
      status.textContent = 'Salvataggio in corso...';
      const form = new FormData();
      form.append('study_id', CFG.studyId);
      form.append('image', blob, 'analisi_' + CFG.captureId + '.png');
      form.append('label', $('#an-save-label').value || ('Analisi di ripresa #' + CFG.captureId));
      // Eredita la scala reale (metri/pixel) di questa ripresa: nessuna
      // regolazione qui la modifica (stesse dimensioni pixel), ma senza
      // indicare la sorgente la nuova ripresa non avrebbe alcuna scala
      // propria — vedi Capture::resolveMpp lato server.
      form.append('source_capture_id', CFG.captureId);
      try {
        const res = await fetch('api/upload_capture.php', { method: 'POST', body: form });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        status.textContent = 'Salvata come nuova ripresa. Torno allo studio...';
        setTimeout(() => { window.location.href = 'study.php?id=' + CFG.studyId; }, 700);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
        saveBtn.disabled = false;
      }
    }, 'image/png');
  });

  // ---------- Filtri avanzati (elaborati dal servizio di analisi) ----------
  // A differenza delle regolazioni sopra, questi (bilanciamento del bianco,
  // riduzione rumore, CLAHE, equalizzazione istogramma, contorni) richiedono
  // statistiche sull'intera immagine o algoritmi troppo pesanti per un vero
  // tempo reale in JS: si riusa lo stesso endpoint/algoritmo di "Migliora",
  // per garantire lo stesso risultato ovunque nella piattaforma. Il risultato
  // diventa la nuova base su cui le regolazioni in tempo reale continuano ad
  // agire (imgRight viene semplicemente ripuntata al file elaborato).
  function buildAdvancedSteps() {
    const steps = [];
    if ($('#an-wb').checked) steps.push({ filter: 'white_balance', params: {} });
    if ($('#an-denoise').checked) {
      steps.push({
        filter: 'denoise',
        params: { method: $('#an-denoise-method').value, strength: parseInt($('#an-denoise-strength').value, 10) },
      });
    }
    if ($('#an-clahe').checked) {
      steps.push({
        filter: 'clahe',
        params: { clip_limit: parseFloat($('#an-clahe-clip').value), tile_grid_size: parseInt($('#an-clahe-grid').value, 10) },
      });
    }
    if ($('#an-hist-eq').checked) steps.push({ filter: 'histogram_equalization', params: {} });
    if ($('#an-edge').checked) {
      steps.push({
        filter: 'edge_detect',
        params: { low: parseInt($('#an-edge-low').value, 10), high: parseInt($('#an-edge-high').value, 10) },
      });
    }
    if ($('#an-desaturate').checked) steps.push({ filter: 'desaturate', params: { amount: parseFloat($('#an-desaturate-amount').value) } });
    return steps;
  }

  // Aggiornamento del valore mostrato accanto agli slider dei filtri
  // avanzati (stesso schema minimale già usato per le regolazioni in tempo
  // reale, qui applicato ai parametri prima nascosti di CLAHE/Canny/
  // desaturazione).
  const ADVANCED_SLIDER_DEFAULTS = [
    ['an-clahe-clip', 'an-val-clahe-clip', '2.0'],
    ['an-clahe-grid', 'an-val-clahe-grid', '8'],
    ['an-edge-low', 'an-val-edge-low', '50'],
    ['an-edge-high', 'an-val-edge-high', '150'],
    ['an-desaturate-amount', 'an-val-desaturate', '1.0'],
  ];
  ADVANCED_SLIDER_DEFAULTS.forEach(([inputId, outId]) => {
    const input = $('#' + inputId);
    const out = $('#' + outId);
    if (input && out) input.addEventListener('input', () => (out.textContent = input.value));
  });

  // Riporta solo i VALORI degli slider ai default (senza deselezionare i
  // filtri già spuntati né toccare l'immagine): utile dopo aver provato
  // parametri estremi e voler ripartire da un punto noto, senza il "reset
  // totale" più drastico di "Ripristina originale" qui sotto.
  $('#an-advanced-values-reset-btn').addEventListener('click', () => {
    ADVANCED_SLIDER_DEFAULTS.forEach(([inputId, outId, def]) => {
      const input = $('#' + inputId);
      const out = $('#' + outId);
      if (input) input.value = def;
      if (out) out.textContent = def;
    });
  });

  // Numero dell'ultima richiesta di filtri avanzati: una risposta che arriva
  // quando nel frattempo è partita un'altra richiesta — o l'analista ha
  // premuto "Ripristina originale" — è superata e va ignorata. Prima una
  // risposta lenta sovrascriveva l'originale appena ripristinato.
  let advancedRequestSeq = 0;
  // Filtri avanzati che formano la base attuale della copia di lavoro: per
  // il riquadro dei dati tecnici delle pubblicazioni (processingInfo).
  let appliedAdvancedSteps = [];
  const advancedApplyBtn = $('#an-advanced-apply-btn');
  advancedApplyBtn.addEventListener('click', async () => {
    const steps = buildAdvancedSteps();
    const status = $('#an-advanced-status');
    if (!steps.length) {
      status.textContent = 'Seleziona almeno un filtro.';
      return;
    }
    const prevSrc = imgRight.src; // per l'undo: potrebbe già essere un risultato di un'applicazione precedente
    const seq = ++advancedRequestSeq;
    advancedApplyBtn.disabled = true; // niente doppi invii
    status.textContent = 'Elaborazione in corso...';
    try {
      const res = await fetch('api/enhance_capture.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ capture_id: CFG.captureId, steps, preview: true }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Errore');
      if (seq !== advancedRequestSeq) return; // superata da un'azione successiva
      imgRight.src = data.url + '&_=' + Date.now();
      const prevSteps = appliedAdvancedSteps;
      appliedAdvancedSteps = steps.map((st) => st.filter);
      status.textContent = 'Filtri applicati: ora sono la nuova base per le regolazioni in tempo reale sopra.';
      pushUndo(() => {
        imgRight.src = prevSrc;
        appliedAdvancedSteps = prevSteps;
        status.textContent = 'Filtri avanzati annullati.';
      });
    } catch (err) {
      if (seq === advancedRequestSeq) status.textContent = 'Errore: ' + err.message;
    } finally {
      advancedApplyBtn.disabled = false;
    }
  });

  $('#an-advanced-reset-btn').addEventListener('click', () => {
    advancedRequestSeq++; // invalida un'eventuale elaborazione ancora in corso
    const prevSrc = imgRight.src;
    const prevAdjust = { ...adjust };
    const prevChecks = {};
    ['an-wb', 'an-denoise', 'an-clahe', 'an-hist-eq', 'an-edge', 'an-desaturate'].forEach((id) => { prevChecks[id] = $('#' + id).checked; });

    const prevSteps = appliedAdvancedSteps;
    imgRight.src = CFG.imageUrl;
    appliedAdvancedSteps = [];
    resetSliders();
    ['an-wb', 'an-denoise', 'an-clahe', 'an-hist-eq', 'an-edge', 'an-desaturate'].forEach((id) => { $('#' + id).checked = false; });
    $('#an-advanced-status').textContent = 'Ripristinata la ripresa originale.';

    pushUndo(() => {
      imgRight.src = prevSrc;
      appliedAdvancedSteps = prevSteps;
      Object.assign(adjust, prevAdjust);
      SLIDER_MAP.forEach(([inputId, outId, key, fmt]) => {
        $('#' + inputId).value = adjust[key];
        $('#' + outId).textContent = fmt(adjust[key]);
      });
      applyLiveFilters();
      Object.entries(prevChecks).forEach(([id, checked]) => { $('#' + id).checked = checked; });
      $('#an-advanced-status').textContent = 'Ripristino annullato.';
    });
  });

  // ---------- Annotazioni (sulla copia di lavoro, a destra) ----------
  let annotations = [];
  // Dichiarati qui (non più giù insieme al resto della logica di scala/
  // misurazione) perché redrawAnnotations() li referenzia e può essere
  // invocata già in modo sincrono più sotto (resizeAnnotateCanvas se
  // l'immagine è già in cache) — dichiararli più in basso darebbe un errore
  // "cannot access before initialization" (temporal dead zone).
  let mppX = null, mppY = null, scaleSource = null; // scaleSource: 'geo' | 'manual' | null
  let showScaleBar = false; // barra grafica della scala, in un angolo, come su una cartina
  const measurements = [];
  // Rilevamento automatico (vedi più sotto): oggetti in coordinate
  // frazionarie, disegnati solo nella vista live (mai negli export: per
  // incorporarli vanno salvati come annotazioni).
  let detections = [];
  let showDetections = true;
  let selectedDetection = -1;
  // Esito della verifica per oggetto (indice → '✓' | '✗'), per l'etichetta sulla ripresa.
  let detectionReviewMarks = {};
  const canvas = $('#an-annotate-canvas');

  // ---------- Colore corrente per nuove annotazioni/misurazioni ----------
  // Scelto prima di disegnare (come in un editor grafico), per far risaltare
  // meglio i segni a seconda dello sfondo della ripresa. Gli elementi già
  // esistenti si ricolorano singolarmente dallo swatch nella loro lista, non
  // cambiano retroattivamente quando si sceglie un nuovo colore qui.
  let currentAnnotateColor = '#00fff2';
  let currentMeasureColor = '#ffb020';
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
    let id;
    try {
      id = await createAnnotationServer(coords, color, null, null, shape);
    } catch (err) {
      draft.saving = false;
      return; // errore già segnalato in pagina da persistFetch
    }
    if (polyDraft === draft) cancelPolyDraft();
    const a = { id, shape_type: shape, coords, color, label: null, notes: null };
    annotations.push(a);
    redrawAnnotations();
    renderAnnotationList();
    pushUndo(async () => {
      await deleteAnnotationServer(a.id);
      const idx = annotations.indexOf(a);
      if (idx !== -1) annotations.splice(idx, 1);
      redrawAnnotations();
      renderAnnotationList();
    });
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

  // Stato sovrapposizione immagine (vedi sezione dedicata più sotto per il
  // resto della logica): dichiarato qui, non più giù, per lo stesso motivo
  // di annotations/measurements sopra — resizeAnnotateCanvas() lo referenzia
  // (tramite renderOverlay) e può scattare in modo sincrono già durante il
  // caricamento della pagina.
  const overlayImgEl = $('#an-overlay-img');
  const overlay = {
    img: null,
    loaded: false,
    cx: 0.5, cy: 0.5, // centro, frazione di canvas.width/height
    baseWFrac: 0.3, baseHFrac: 0.3, // dimensione "1x" calcolata al caricamento dal rapporto d'aspetto reale
    scale: 1.0,
    rotation: 0, // gradi
    skewX: 0, skewY: 0, // gradi
    opacity: 0.7,
    // Trasparenza selettiva per colore ("chroma key"): utile quando l'immagine
    // sovrapposta è una mappa/diagramma con uno sfondo a tinta unita (bianco,
    // verde...) che si vuole far scomparire per vedere solo i tratti/markup
    // utili sopra la ripresa satellitare. displaySource è la versione
    // effettivamente disegnata (con la chiave colore applicata se attiva):
    // sia l'anteprima live (overlayImgEl) sia il disegno finale in
    // drawOverlayOnto() la usano, per restare sempre pixel-coerenti.
    chromaKeyEnabled: false,
    chromaKeyColor: '#ffffff',
    chromaKeyTolerance: 20, // 0-100
    displaySource: null,
  };

  // Rende trasparenti i pixel dell'immagine sorgente entro una certa
  // distanza euclidea RGB dal colore scelto, con un margine di sfumatura
  // (1.4x la soglia) per evitare un bordo netto "a scaletta" attorno
  // all'area resa trasparente. Richiede un'immagine same-origin (qui sempre
  // vera: l'overlay viene sempre da un file locale via
  // URL.createObjectURL, mai da un URL remoto) altrimenti getImageData
  // fallirebbe per canvas "tainted".
  function applyChromaKey(sourceImg, hexColor, tolerancePercent) {
    const w = sourceImg.naturalWidth || sourceImg.width;
    const h = sourceImg.naturalHeight || sourceImg.height;
    const canvas = document.createElement('canvas');
    canvas.width = w;
    canvas.height = h;
    const ctx = canvas.getContext('2d');
    ctx.drawImage(sourceImg, 0, 0, w, h);
    const imageData = ctx.getImageData(0, 0, w, h);
    const data = imageData.data;
    const r0 = parseInt(hexColor.slice(1, 3), 16);
    const g0 = parseInt(hexColor.slice(3, 5), 16);
    const b0 = parseInt(hexColor.slice(5, 7), 16);
    const maxDist = Math.sqrt(3 * 255 * 255);
    const threshold = (tolerancePercent / 100) * maxDist;
    const featherEnd = threshold * 1.4;
    for (let i = 0; i < data.length; i += 4) {
      const dr = data[i] - r0, dg = data[i + 1] - g0, db = data[i + 2] - b0;
      const dist = Math.sqrt(dr * dr + dg * dg + db * db);
      if (dist <= threshold) {
        data[i + 3] = 0;
      } else if (dist < featherEnd) {
        data[i + 3] = Math.round(data[i + 3] * ((dist - threshold) / (featherEnd - threshold)));
      }
    }
    ctx.putImageData(imageData, 0, 0);
    return canvas;
  }

  // Ricalcola overlay.displaySource (con o senza chiave colore applicata) e
  // aggiorna l'anteprima live: va richiamata al caricamento di una nuova
  // immagine e ogni volta che i controlli della chiave colore cambiano.
  // Non va richiamata per scala/rotazione/inclinazione/opacità, che non
  // toccano i pixel e restano gestite via CSS transform su overlayImgEl.
  function refreshOverlayDisplay() {
    if (!overlay.loaded) return;
    overlay.displaySource = overlay.chromaKeyEnabled
      ? applyChromaKey(overlay.img, overlay.chromaKeyColor, overlay.chromaKeyTolerance)
      : overlay.img;
    overlayImgEl.src = overlay.displaySource === overlay.img ? overlay.img.src : overlay.displaySource.toDataURL();
  }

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
    renderOverlay();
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
      annotations = rows.filter((r) => r.shape_type !== 'measure').map((r) => known.get(r.id) || r);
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

  // Nonostante il nome (storico, condiviso con study.js), ridisegna sia le
  // annotazioni persistenti sia le misurazioni correnti: condividono lo
  // stesso canvas overlay sulla copia di lavoro.
  // Raggio delle maniglie: regolabile dallo slider "Dimensione maniglie"
  // nella toolbar (non più fisso) — quel che va bene su un monitor grande
  // può risultare ingombrante su uno piccolo, o viceversa scomodo al tocco.
  let HANDLE_R = 5;
  const handleSizeInput = $('#an-handle-size');
  if (handleSizeInput) {
    HANDLE_R = parseFloat(handleSizeInput.value) || HANDLE_R;
    handleSizeInput.addEventListener('input', () => {
      HANDLE_R = parseFloat(handleSizeInput.value);
      redrawAnnotations();
    });
  }

  // Disegna annotazioni + misurazioni + barra di scala su un contesto
  // qualunque risoluzione (targetW/targetH): la vista live (canvas.width/
  // height, coordinate "CSS") e l'incorporazione in un salvataggio/
  // condivisione (risoluzione nativa) usano la STESSA funzione, così
  // quello che si vede è sempre esattamente quello che finisce nel file —
  // stesso principio già seguito per regolazioni/sovrapposizione immagine.
  // k: fattore di scala dalla risoluzione CSS di riferimento a targetW/H,
  // usato per spessori/font (le annotazioni sono già in coordinate
  // frazionarie, le misurazioni no: coordinate assolute in spazio CSS).
  // includeHandles: false per un'esportazione (le maniglie di modifica non
  // sono contenuto, solo un aiuto visivo mentre si lavora dal vivo).
  function drawOverlayLayer(ctx, targetW, targetH, includeHandles, opts = {}) {
    const k = targetW / canvas.width;
    // Scritte sempre dentro l'immagine: vicino al bordo destro (l'altezza da
    // un'ombra è lunga) o in alto uscivano, anche nella copia salvata.
    const text = (t, x, y, size) => {
      const maxX = targetW - ctx.measureText(t).width - 3 * k;
      ctx.fillText(t, Math.max(3 * k, Math.min(x, maxX)), Math.max(size * k, Math.min(y, targetH - 3 * k)));
    };
    annotations.forEach((a) => {
      const col = a.color || '#00fff2';
      // ----- Polilinea / poligono -----
      if ((a.shape_type === 'polyline' || a.shape_type === 'polygon') && a.coords && Array.isArray(a.coords.points)) {
        const pts = a.coords.points.map(([fx, fy]) => [fx * targetW, fy * targetH]);
        if (pts.length < 2) return;
        ctx.strokeStyle = col;
        ctx.lineWidth = 2 * k;
        ctx.shadowColor = col;
        ctx.shadowBlur = 6 * k;
        ctx.beginPath();
        ctx.moveTo(pts[0][0], pts[0][1]);
        for (let i = 1; i < pts.length; i++) ctx.lineTo(pts[i][0], pts[i][1]);
        if (a.shape_type === 'polygon') ctx.closePath();
        ctx.stroke();
        ctx.shadowBlur = 0;
        if (a.label) {
          ctx.font = (11 * k) + 'px "Share Tech Mono", monospace';
          ctx.fillStyle = col;
          text(a.label, pts[0][0] + 3 * k, pts[0][1] - 4 * k, 11);
        }
        if (includeHandles && mode === 'annotate') {
          ctx.fillStyle = col;
          pts.forEach(([hx, hy]) => {
            ctx.beginPath(); ctx.arc(hx, hy, handleDrawR() * k, 0, Math.PI * 2); ctx.fill();
          });
        }
        return;
      }
      // ----- Rettangolo -----
      const c = a.coords;
      const rx = c.x * targetW, ry = c.y * targetH, rw = c.w * targetW, rh = c.h * targetH;
      ctx.strokeStyle = col;
      ctx.lineWidth = 2 * k;
      ctx.shadowColor = col;
      ctx.shadowBlur = 6 * k;
      ctx.strokeRect(rx, ry, rw, rh);
      if (a.label) {
        ctx.font = (11 * k) + 'px "Share Tech Mono", monospace';
        ctx.fillStyle = col;
        ctx.shadowBlur = 0;
        text(a.label, rx + 3 * k, ry - 4 * k, 11);
      }
      // Maniglie d'angolo: visibili solo in modalità Annota, per far capire
      // che un'annotazione già esistente si può ridimensionare/spostare
      // trascinando, non solo cancellare dalla lista sotto.
      if (includeHandles && mode === 'annotate') {
        ctx.shadowBlur = 0;
        ctx.fillStyle = col;
        [[rx, ry], [rx + rw, ry], [rx, ry + rh], [rx + rw, ry + rh]].forEach(([hx, hy]) => {
          ctx.beginPath();
          ctx.arc(hx, hy, handleDrawR() * k, 0, Math.PI * 2);
          ctx.fill();
        });
      }
    });
    // Poligono/polilinea in fase di disegno (vertici cliccati finora).
    if (includeHandles && polyDraft && polyDraft.points.length) {
      ctx.strokeStyle = currentAnnotateColor;
      ctx.fillStyle = currentAnnotateColor;
      ctx.lineWidth = 2 * k;
      ctx.setLineDash([4 * k, 3 * k]);
      ctx.beginPath();
      ctx.moveTo(polyDraft.points[0][0] * k, polyDraft.points[0][1] * k);
      for (let i = 1; i < polyDraft.points.length; i++) ctx.lineTo(polyDraft.points[i][0] * k, polyDraft.points[i][1] * k);
      if (polyDraft.shape === 'polygon' && polyDraft.points.length > 2) ctx.closePath();
      ctx.stroke();
      ctx.setLineDash([]);
      polyDraft.points.forEach(([hx, hy]) => {
        ctx.beginPath(); ctx.arc(hx * k, hy * k, handleDrawR() * k, 0, Math.PI * 2); ctx.fill();
      });
    }
    measurements.forEach((m) => {
      const x1 = m.x1 * k, y1 = m.y1 * k, x2 = m.x2 * k, y2 = m.y2 * k;
      const mColor = m.color || '#ffb020';
      ctx.strokeStyle = mColor;
      ctx.lineWidth = 2 * k;
      ctx.shadowColor = mColor;
      ctx.shadowBlur = 4 * k;
      ctx.beginPath();
      ctx.moveTo(x1, y1);
      ctx.lineTo(x2, y2);
      ctx.stroke();
      ctx.shadowBlur = 0;
      ctx.font = (12 * k) + 'px "Share Tech Mono", monospace';
      ctx.fillStyle = mColor;
      const mLabelText = m.label ? `${m.label} — ${formatDistance(m.distanceM)}` : formatDistance(m.distanceM);
      text(mLabelText, (x1 + x2) / 2 + 6 * k, (y1 + y2) / 2 - 6 * k, 12);
      // Maniglie agli estremi: visibili solo in modalità Misura, trascinabili
      // per aggiustare la linea senza doverla cancellare e ridisegnare.
      if (includeHandles && mode === 'measure') {
        ctx.fillStyle = mColor;
        [[x1, y1], [x2, y2]].forEach(([hx, hy]) => {
          ctx.beginPath();
          ctx.arc(hx, hy, handleDrawR() * k, 0, Math.PI * 2);
          ctx.fill();
        });
      }
    });
    if (includeHandles && showDetections && detections.length) drawDetections(ctx, targetW, targetH, k);
    // includeHandles distingue perfettamente vista live (true) da
    // incorporazione in un export (false): la barra di scala lo riusa come
    // flag "live" per decidere se adattarsi allo zoom o restare a distanza
    // fissa sull'immagine intera.
    if (opts.scaleBar !== false) drawScaleBar(ctx, targetW, targetH, includeHandles);
  }

  const DETECTION_COLORS = { plane: '#ff4fd8', helicopter: '#ffb020', ship: '#38ffb0', 'large vehicle': '#7aa7ff', 'small vehicle': '#7aa7ff' };
  function drawDetections(ctx, targetW, targetH, k) {
    detections.forEach((d, i) => {
      const col = DETECTION_COLORS[d.class] || '#c0c8d0';
      const sel = i === selectedDetection;
      const pts = d.polygon.map(([fx, fy]) => [fx * targetW, fy * targetH]);
      ctx.strokeStyle = col;
      ctx.lineWidth = (sel ? 3 : 1.5) * k;
      ctx.setLineDash(sel ? [] : [5 * k, 3 * k]);
      ctx.beginPath();
      ctx.moveTo(pts[0][0], pts[0][1]);
      for (let j = 1; j < pts.length; j++) ctx.lineTo(pts[j][0], pts[j][1]);
      ctx.closePath();
      ctx.stroke();
      ctx.setLineDash([]);
      // Sagoma misurata (silhouette.py): il contorno da cui vengono apertura
      // e lunghezza, per giudicare a vista se la misura è credibile.
      // Per le navi lo scafo misurato (hull.py).
      const measured = d.silhouette && d.silhouette.quality === 'ok' ? d.silhouette
        : (d.hull && ['ok', 'media'].includes(d.hull.quality) ? d.hull : null);
      if (measured && measured.outline && measured.outline.length > 2) {
        const so = measured.outline.map(([fx, fy]) => [fx * targetW, fy * targetH]);
        ctx.lineWidth = (sel ? 2 : 1) * k;
        ctx.beginPath();
        ctx.moveTo(so[0][0], so[0][1]);
        for (let j = 1; j < so.length; j++) ctx.lineTo(so[j][0], so[j][1]);
        ctx.closePath();
        ctx.stroke();
      }
      ctx.font = (10 * k) + 'px "Share Tech Mono", monospace';
      ctx.fillStyle = col;
      const top = pts.reduce((a, b) => (b[1] < a[1] ? b : a));
      ctx.fillText('#' + d.n + (detectionReviewMarks[i] ? ' ' + detectionReviewMarks[i] : ''), top[0] + 2 * k, top[1] - 3 * k);
    });
  }

  function redrawAnnotations() {
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    drawOverlayLayer(ctx, canvas.width, canvas.height, true);
    // Le maniglie della sovrapposizione stanno sullo stesso canvas: vanno
    // ridisegnate a OGNI pulizia, non solo da renderOverlay(). Prima un
    // semplice ridisegno (dimensione maniglie, barra di scala, pan) le
    // cancellava in modalità Sovrapponi.
    if (mode === 'overlay' && overlay.loaded) drawOverlayHandles();
  }

  // ---------- Barra di scala (come su una cartina) ----------
  // Arrotonda una distanza a un valore "leggibile" (1/2/5 × potenza di 10),
  // stessa convenzione delle barre di scala di qualunque software GIS.
  function niceScaleDistance(targetMeters) {
    if (!targetMeters || !isFinite(targetMeters) || targetMeters <= 0) return 1;
    const magnitude = Math.pow(10, Math.floor(Math.log10(targetMeters)));
    const residual = targetMeters / magnitude;
    let nice;
    if (residual < 1.5) nice = 1;
    else if (residual < 3.5) nice = 2;
    else if (residual < 7.5) nice = 5;
    else nice = 10;
    return nice * magnitude;
  }

  // Disegnata nello stesso canvas di annotazioni/misurazioni (coordinate
  // "CSS", cioè canvas.width/height = imgRight.clientWidth/Height).
  //
  // live=true (vista a schermo): adatta la distanza rappresentata allo zoom
  // corrente — la barra rappresenta sempre ~20% dell'AREA VISIBILE (quindi
  // "10 m" da vicino, "200 m" da lontano) e resta ancorata in basso a
  // sinistra del riquadro visibile anche quando si è ingranditi e spostati.
  // Spessori/font divisi per lo zoom, così a schermo restano costanti.
  //
  // live=false (incorporazione in un salvataggio/condivisione): nessuno
  // zoom, distanza fissa ~20% della larghezza dell'immagine, ancorata in
  // basso a sinistra dell'immagine intera; spessori scalati col fattore k
  // verso la risoluzione nativa (WYSIWYG rispetto alla vista).
  // Metri per pixel NATIVO lungo l'orizzontale dell'immagine. Per una
  // ripresa ruotata nello spazio dei gradi (riprese precedenti al modello
  // metrico, vedi ImageRotateCrop) l'orizzontale dell'immagine è una
  // direzione obliqua sul terreno, lungo cui la scala è una combinazione dei
  // due assi — usare mppX da solo sbagliava fino al 20%. Per le riprese
  // non ruotate o ruotate in spazio metrico si riduce esattamente a mppX.
  function horizontalMpp() {
    if (!CFG.rotation || !mppY) return mppX;
    const r = (CFG.rotation * Math.PI) / 180;
    return Math.hypot(Math.cos(r) * mppX, Math.sin(r) * mppY);
  }

  // opts (solo non-live): nativePerTarget = pixel nativi per pixel del
  // bersaglio; unit = spessore di "1 px" nel bersaglio. Servono per disegnare
  // la barra su un frammento ritagliato, con la stessa scala e lo stesso
  // aspetto che avrebbe sull'immagine intera.
  function drawScaleBar(ctx, targetW, targetH, live, opts = {}) {
    if (!showScaleBar || !mppX || !imgRight.naturalWidth || !targetW) return;

    let metersPerPx, niceMeters, x0, y0, sc;
    if (live) {
      sc = scale || 1;
      metersPerPx = horizontalMpp() * (imgRight.naturalWidth / canvas.width); // per pixel canvas
      const visibleWidthM = (canvas.width / sc) * metersPerPx;
      niceMeters = niceScaleDistance(visibleWidthM * 0.2);
      const xVisMin = -tx / sc, yVisMax = (canvas.height - ty) / sc;
      x0 = xVisMin + 14 / sc;
      y0 = yVisMax - 30 / sc;
    } else {
      sc = opts.unit ? 1 / opts.unit : canvas.width / targetW; // divisore comune: k = 1/sc
      metersPerPx = horizontalMpp() * (opts.nativePerTarget || imgRight.naturalWidth / targetW);
      niceMeters = niceScaleDistance(metersPerPx * targetW * 0.2);
      x0 = targetW * 0.03;
      y0 = targetH - targetH * 0.05;
    }
    const barPx = niceMeters / metersPerPx;
    if (!isFinite(barPx) || barPx <= 0) return;
    const x1 = x0 + barPx;
    const u = 1 / sc; // unità "1 pixel a schermo/nativo" espressa in pixel canvas
    const tickH = 6 * u;
    const label = niceMeters >= 1000 ? (niceMeters / 1000) + ' km' : niceMeters + ' m';

    ctx.save();
    ctx.strokeStyle = '#ffffff';
    ctx.fillStyle = '#ffffff';
    ctx.lineWidth = 2 * u;
    ctx.shadowColor = 'rgba(0,0,0,0.85)';
    ctx.shadowBlur = 3 * u;
    ctx.beginPath();
    ctx.moveTo(x0, y0);
    ctx.lineTo(x1, y0);
    ctx.stroke();
    [x0, x1].forEach((x) => {
      ctx.beginPath();
      ctx.moveTo(x, y0 - tickH / 2);
      ctx.lineTo(x, y0 + tickH / 2);
      ctx.stroke();
    });
    ctx.font = (12 * u) + 'px "Share Tech Mono", monospace';
    ctx.textAlign = 'center';
    ctx.fillText(label, (x0 + x1) / 2, y0 - tickH - 4 * u);
    ctx.restore();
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
    await deleteAnnotationServer(a.id);
    const idx = annotations.indexOf(a);
    if (idx !== -1) annotations.splice(idx, 1);
    redrawAnnotations();
    renderAnnotationList();
    pushUndo(async () => {
      // La forma va ripassata: senza, un poligono o una polilinea ripristinati
      // venivano salvati come 'rect' con coordinate a punti — invisibili dopo
      // un ricaricamento ed esportati come un rettangolo degenere.
      a.id = await createAnnotationServer(a.coords, a.color, a.label, a.notes, a.shape_type || 'rect');
      annotations.push(a);
      redrawAnnotations();
      renderAnnotationList();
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
    redrawAnnotations();
    renderAnnotationList();
    pushUndo(async () => {
      await updateAnnotationServer(a.id, { label: prevLabel, notes: prevNotes });
      a.label = prevLabel;
      a.notes = prevNotes;
      redrawAnnotations();
      renderAnnotationList();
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
      redrawAnnotations();
      renderAnnotationList();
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
      if ((a.shape_type === 'rect' || a.shape_type === 'polygon' || !a.shape_type) && window.markMissedObject) {
        const miss = document.createElement('button');
        miss.type = 'button';
        miss.className = 'btn btn-sm';
        miss.textContent = '🎯';
        miss.title = 'Segna come oggetto non trovato dal rilevamento automatico (per misurarne la qualità)';
        miss.addEventListener('click', () => window.markMissedObject(a, div));
        right.appendChild(miss);
      }
      // Zona di conteggio (StudyZone): lo storico dell'area conterà gli
      // oggetti rilevati dentro questa area in ogni ripresa dello studio.
      if ((a.shape_type === 'rect' || a.shape_type === 'polygon' || !a.shape_type) && a.id && CFG.hasGeoRef && CFG.captureId) {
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
      const res = await fetch('api/zones.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ annotation_id: a.id, name: name.trim() }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'errore ' + res.status);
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

  function formatDistance(m) {
    // Una misura senza scala nota (distanceM null: scala non ancora
    // calcolata, o calibrazione manuale non più attiva dopo un
    // ricaricamento) prima faceva lanciare un'eccezione a m.toFixed: le
    // liste di annotazioni e misurazioni restavano vuote, come se il lavoro
    // salvato fosse andato perso.
    if (typeof m !== 'number' || !isFinite(m)) return '— (scala non nota)';
    return m >= 1000 ? (m / 1000).toFixed(2) + ' km' : m.toFixed(1) + ' m';
  }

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
    // Tendine dell'identificazione velivolo (definite più sotto: all'avvio
    // possono non esserci ancora).
    if (window.refreshAircraftIdOptions) window.refreshAircraftIdOptions();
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
      left.textContent = `#${i + 1} — ${formatDistance(m.distanceM)}`;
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
          if (window.refreshAircraftIdOptions) window.refreshAircraftIdOptions();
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

  // ---------- Stima altezza da ombra ----------
  // Calcoli in shadow.js: con l'ora ignota l'altezza è un intervallo.
  // La prossima linea tracciata è un'ombra: 'height' (altezza) o 'time' (ora dello scatto).
  let shadowMeasureArmed = null;
  const shadowDateEl = $('#an-shadow-date');
  const shadowTimeEl = $('#an-shadow-time');
  const shadowElevEl = $('#an-shadow-elev');
  const shadowStatusEl = $('#an-shadow-status');

  function captureCenterLatLon() {
    const bb = CFG.geoBbox;
    if (!bb) return null;
    const [minLon, minLat, maxLon, maxLat] = bb;
    return [(minLat + maxLat) / 2, (minLon + maxLon) / 2];
  }
  function currentShadowSun() {
    const ll = captureCenterLatLon();
    return ll ? OrbitalShadow.sunRange(ll[0], ll[1], shadowDateEl.value, shadowTimeEl.value) : null;
  }
  function refreshShadowElevLabel() {
    const sun = currentShadowSun();
    shadowElevEl.textContent = sun === null ? '' : 'sole ' + OrbitalShadow.formatSun(sun);
  }
  // Fine della misura dell'ombra senza averla tracciata (si passa ad altro):
  // la prossima misura non deve diventare un'altezza.
  function disarmShadowMeasure() {
    if (!shadowMeasureArmed) return;
    shadowMeasureArmed = null;
    shadowStatusEl.textContent = '';
  }
  function armShadow(what, hint) {
    const measBtn = $('#an-mode-toggle .mode-btn[data-mode="measure"]');
    if (measBtn && mode !== 'measure') measBtn.click();
    shadowMeasureArmed = what;
    shadowStatusEl.textContent = hint;
  }
  // Ora dello scatto dalla direzione dell'ombra appena tracciata.
  function shadowTime(x1, y1, x2, y2) {
    const ll = captureCenterLatLon(), g = CFG.geoAffine;
    const fx = (x2 - x1) / canvas.width, fy = (y2 - y1) / canvas.height;
    const { dxPx, dyPx } = pixelDistance(x1, y1, x2, y2);
    const sun = OrbitalShadow.sunFromShadow((g[1] * fx + g[2] * fy) * Math.cos((ll[0] * Math.PI) / 180), g[4] * fx + g[5] * fy, Math.hypot(dxPx, dyPx));
    const found = OrbitalShadow.timesFromAzimuth(ll[0], ll[1], shadowDateEl.value, sun.azimuth, sun.tolerance);
    const where = `Sole a ${sun.azimuth.toFixed(0)}° da nord (± ${sun.tolerance.toFixed(1)}°)`;
    if (!found.length) {
      shadowStatusEl.textContent = `${where}: quel giorno il sole non è mai stato lì. Traccia dalla base dell'oggetto alla punta dell'ombra, e controlla la data.`;
      return;
    }
    const best = found[0];
    shadowTimeEl.value = best.time;
    refreshShadowElevLabel();
    shadowStatusEl.textContent = `${where}: scatto verso le ${best.time} UTC, fra le ${best.from} e le ${best.to}.`
      + found.slice(1).map((s) => ` Possibile anche verso le ${s.time}.`).join('')
      + (best.usual ? '' : ' È fuori dalle ore in cui passano di solito i satelliti ottici: ricontrolla il verso della linea e la data.')
      + ' L\'ora è nel campo qui sopra: ripeti con un altro oggetto per conferma, poi misura le altezze.';
  }
  if (shadowDateEl) {
    if (CFG.captureDate && /^\d{4}-\d{2}-\d{2}/.test(CFG.captureDate)) shadowDateEl.value = CFG.captureDate.slice(0, 10);
    // Passaggio Sentinel: l'ora esatta è nota.
    if (CFG.captureDatetime && /T(\d{2}:\d{2})/.test(CFG.captureDatetime)) shadowTimeEl.value = CFG.captureDatetime.match(/T(\d{2}:\d{2})/)[1];
    [shadowDateEl, shadowTimeEl].forEach((el) => el.addEventListener('input', refreshShadowElevLabel));
    refreshShadowElevLabel();
    $('#an-shadow-measure-btn').addEventListener('click', () => {
      if (!captureCenterLatLon()) { shadowStatusEl.textContent = 'Nessuna posizione geografica nota per questa ripresa.'; return; }
      const sun = currentShadowSun();
      if (sun === null || sun[1] < OrbitalShadow.MIN_ELEVATION) { shadowStatusEl.textContent = 'Sole troppo basso o data/ora non valide: l\'ombra non dà una stima affidabile.'; return; }
      armShadow('height', 'Traccia la lunghezza dell\'ombra sulla copia di lavoro (dalla base dell\'oggetto alla punta dell\'ombra).');
    });
    $('#an-shadow-time-btn').addEventListener('click', () => {
      if (!captureCenterLatLon() || !CFG.geoAffine) { shadowStatusEl.textContent = 'Nessuna posizione geografica nota per questa ripresa.'; return; }
      if (!shadowDateEl.value) { shadowStatusEl.textContent = 'Indica prima la data di acquisizione.'; return; }
      armShadow('time', 'Traccia l\'ombra di un oggetto verticale e sottile (palo, antenna, ciminiera, spigolo di un edificio), dalla base alla punta dell\'ombra. Più è lunga, più l\'ora è precisa.');
    });
  }

  function pixelDistance(x1, y1, x2, y2) {
    // Converte lo spostamento in pixel canvas in pixel dell'immagine
    // originale (naturalWidth/Height), poi in metri reali per asse.
    const natW = imgLeft.naturalWidth, natH = imgLeft.naturalHeight;
    const dxPx = ((x2 - x1) / canvas.width) * natW;
    const dyPx = ((y2 - y1) / canvas.height) * natH;
    if (mppX && mppY) {
      // Se la ripresa è stata scaricata ruotata (vedi ImageRotateCrop.php),
      // gli assi pixel dell'immagine non sono più allineati a lon/lat: "un
      // passo a destra" nell'immagine corrisponde sul terreno a una
      // direzione ruotata di CFG.rotation rispetto a est, non più pura
      // longitudine. mppX/mppY restano validi solo nel sistema LOCALE
      // (allineato a lon/lat, quello di prima della rotazione): riportiamo
      // lo spostamento lì (ruotandolo indietro di CFG.rotation, inversa
      // esatta della trasformazione applicata in fase di ritaglio) prima di
      // applicare le due scale per asse — altrimenti la distanza calcolata
      // è sistematicamente sbagliata, tanto più quanto più l'angolo si
      // avvicina a 45°/135° (verificato: senza questa correzione l'errore
      // può arrivare a un fattore ~mppX/mppY, non un semplice offset).
      let localDxPx = dxPx, localDyPx = dyPx;
      if (CFG.rotation) {
        const rad = (CFG.rotation * Math.PI) / 180;
        localDxPx = dxPx * Math.cos(rad) - dyPx * Math.sin(rad);
        localDyPx = dxPx * Math.sin(rad) + dyPx * Math.cos(rad);
      }
      const dxM = localDxPx * mppX, dyM = localDyPx * mppY;
      return { distanceM: Math.sqrt(dxM * dxM + dyM * dyM), dxPx, dyPx };
    }
    return { distanceM: null, dxPx, dyPx };
  }

  // ---------- Identificazione velivolo dalle misure ----------
  // Tabella locale lato server (AircraftCatalog): qui solo la scelta delle
  // misure e la presentazione dei tipi compatibili.
  const escHtml = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const fmtM = (v) => (v === null || v === undefined ? '—' : String(Math.round(v * 10) / 10).replace('.', ','));
  const parseM = (v) => { const n = parseFloat(String(v || '').replace(',', '.')); return Number.isFinite(n) && n > 0 ? n : null; };
  function meanMpp() { return mppX && mppY ? (mppX + mppY) / 2 : null; }

  // Classificatore MAR20 (TypeClassifier): i tipi più probabili fra i 20
  // militari di MAR20, per aspetto. ★ solo se il primo è molto probabile e
  // le misure sono vicine a quelle del tipo: un aereo di un tipo che MAR20
  // non conosce riceve comunque uno dei 20.
  function mar20Html(d, chosen) {
    const g = d.type_guess;
    if (!g || !g.types || !g.types.length) return '';
    const fmtC = (t) => (t.compatibility === null || t.compatibility === undefined ? 'misure incompatibili' : 'compatibilità delle misure ' + Math.round(t.compatibility * 100) + '%');
    return `<div class="hint" style="margin-top:4px;" title="Classificatore addestrato su MAR20 (Yu, Cheng et al. 2022, licenza CC BY-NC 4.0): conosce 20 tipi militari, soprattutto statunitensi e russi (C-130, C-17, C-5, KC-135, KC-10, E-3, E-8, P-3, B-1, B-52, F-15, F-16, F-22, F/A-18, Su-24, Su-34, Su-35, Tu-22M, Tu-95, Tu-160), con le loro varianti (C-130J, F-15E, Super Hornet, RC-135, Su-27/30). Un aereo di un altro tipo (A400M, A330, Eurofighter…) riceve comunque uno di questi: per questo la ★ compare solo se il primo tipo è molto probabile e le misure sono compatibili. È un indizio, non un verdetto.">🛩 MAR20${g.reliable ? '' : ' (' + escHtml(g.reason || 'indizio debole') + ')'}: ${g.types.map((t, k) => `<button type="button" class="btn btn-sm det-cand-btn${chosen[d.n] === t.type ? ' btn-primary' : ''}" data-n="${d.n}" data-name="${escHtml(t.type)}" title="Probabilità secondo il classificatore MAR20, ${fmtC(t)}. Clic per usarlo come etichetta.">${k === 0 && g.reliable ? '★ ' : ''}${escHtml(t.type)} ${Math.round(t.p * 100)}%</button>`).join(' ')}</div>`;
  }

  function candidatesTable(list, opts = {}) {
    if (!list.length) return '<div class="hint">Nessun tipo compatibile nella tabella.</div>';
    return '<div class="table-responsive pass-table"><table><thead><tr><th>Tipo</th><th>Categoria · ali</th><th>Dimensioni (m)</th><th>Compatibilità</th>'
      + (opts.annotate ? '<th></th>' : '') + '</tr></thead><tbody>'
      + list.map((c, i) => {
        const dims = c.category === 'elicottero'
          ? 'rotore ' + fmtM(c.rotor_m) + ' · lungh. ' + fmtM(c.length_m)
          : fmtM(c.span_m) + (c.span_min_m ? ' (' + fmtM(c.span_min_m) + ' a freccia)' : '') + ' × ' + fmtM(c.length_m);
        const pct = Math.round(c.compatibility * 100);
        return `<tr><td><a href="${escHtml(c.wiki_url)}" target="_blank" rel="noopener noreferrer" title="Scheda tecnica (Wikipedia, si apre in una nuova scheda)">${escHtml(((c.maker || '') + ' ' + c.name).trim())} ↗</a>${c.note ? ' <span class="hint">(' + escHtml(c.note) + ')</span>' : ''}</td>
          <td class="hint">${escHtml(c.category)}${c.wing && c.wing !== 'rotore' ? ' · ali ' + escHtml(c.wing) : ''}</td><td>${escHtml(dims)}</td>
          <td><span class="badge ${pct >= 70 ? 'badge-green' : pct >= 30 ? 'badge-amber' : 'badge-magenta'}">${pct}%</span></td>
          ${opts.annotate ? `<td><button type="button" class="btn btn-sm id-annotate-btn" data-i="${i}" title="Crea un'annotazione con il nome del tipo intorno alle misure scelte">🏷 Annota</button></td>` : ''}</tr>`;
      }).join('') + '</tbody></table></div>';
  }

  (function setupAircraftId() {
    const spanSel = $('#an-id-span-sel'), lenSel = $('#an-id-length-sel');
    const spanIn = $('#an-id-span'), lenIn = $('#an-id-length');
    const status = $('#an-id-status'), results = $('#an-id-results');
    if (!spanSel) return;

    // Le tendine seguono la lista delle misurazioni. La scelta è un
    // riferimento alla misura (non la sua posizione: cancellandone una le
    // altre scalano), e il valore si rilegge dalla misura a ogni ricerca
    // (un estremo trascinato cambia la distanza). Un valore scritto a mano
    // non viene mai sovrascritto; le misure etichettate "apertura"/"rotore" e
    // "lunghezza" vengono proposte da sole finché non si sceglie altro.
    const chosenM = { span: null, length: null };
    const typed = { span: false, length: false };
    const fields = [['span', spanSel, spanIn, /apert|rotor|span/i], ['length', lenSel, lenIn, /lungh|length/i]];
    window.refreshAircraftIdOptions = function () {
      fields.forEach(([key, sel, inp, re]) => {
        if (chosenM[key] && !measurements.includes(chosenM[key])) {
          chosenM[key] = null;
          if (!typed[key]) inp.value = '';
        }
        if (!chosenM[key] && !typed[key]) chosenM[key] = measurements.find((m) => re.test(m.label || '')) || null;
        sel.innerHTML = '<option value="">— misura —</option>' + measurements.map((m, i) =>
          `<option value="${i}">#${i + 1} — ${escHtml(formatDistance(m.distanceM))}${m.label ? ' · ' + escHtml(m.label) : ''}</option>`).join('');
        sel.value = chosenM[key] ? String(measurements.indexOf(chosenM[key])) : '';
        if (chosenM[key]) inp.value = fmtM(chosenM[key].distanceM);
      });
    };
    fields.forEach(([key, sel, inp]) => {
      sel.addEventListener('change', () => {
        chosenM[key] = sel.value === '' ? null : (measurements[+sel.value] || null);
        typed[key] = false;
        inp.value = chosenM[key] ? fmtM(chosenM[key].distanceM) : '';
      });
      inp.addEventListener('input', () => {
        typed[key] = true;
        chosenM[key] = null;
        sel.value = '';
      });
    });
    window.refreshAircraftIdOptions();

    // Elicotteri: la forma delle ali non si applica.
    const filterSel = $('#an-id-filter'), wingSel = $('#an-id-wing');
    filterSel.addEventListener('change', () => { wingSel.disabled = filterSel.value === 'elicottero'; });

    let lastCandidates = [];
    $('#an-id-btn').addEventListener('click', async () => {
      window.refreshAircraftIdOptions(); // distanze correnti delle misure scelte
      const span = parseM(spanIn.value), length = parseM(lenIn.value);
      if (!span && !length) { status.textContent = 'Indica almeno una misura.'; return; }
      status.textContent = 'Cerco…';
      const q = new URLSearchParams({ filter: filterSel.value });
      if (filterSel.value !== 'elicottero' && wingSel.value) q.set('wing', wingSel.value);
      if (span) q.set('span', span);
      if (length) q.set('length', length);
      if (meanMpp()) q.set('mpp', meanMpp());
      try {
        const res = await fetch('api/aircraft_match.php?' + q);
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        lastCandidates = data.candidates || [];
        status.textContent = lastCandidates.length
          ? lastCandidates.length + ' tipi compatibili su ' + data.types + ', dal più compatibile. Da confermare guardando forma e dettagli.'
          : 'Nessuno dei ' + data.types + ' tipi in tabella è compatibile con queste misure.';
        results.innerHTML = candidatesTable(lastCandidates, { annotate: true });
        results.querySelectorAll('.id-annotate-btn').forEach((b) => b.addEventListener('click', () => annotateFromMeasures(lastCandidates[+b.dataset.i])));
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      }
    });

    // Annotazione rettangolare che racchiude le misure scelte (il velivolo),
    // con il nome del tipo: compare sulla ripresa e nello storico dell'area.
    async function annotateFromMeasures(c) {
      const used = [chosenM.span, chosenM.length].filter((m) => m && measurements.includes(m));
      if (!used.length) { status.textContent = 'Per annotare scegli le misure dalle tendine (non solo i valori a mano).'; return; }
      const xs = used.flatMap((m) => [m.x1, m.x2]), ys = used.flatMap((m) => [m.y1, m.y2]);
      const pad = 4;
      const x0 = Math.max(0, Math.min(...xs) - pad), y0 = Math.max(0, Math.min(...ys) - pad);
      const x1 = Math.min(canvas.width, Math.max(...xs) + pad), y1 = Math.min(canvas.height, Math.max(...ys) + pad);
      const coords = { x: x0 / canvas.width, y: y0 / canvas.height, w: (x1 - x0) / canvas.width, h: (y1 - y0) / canvas.height };
      const label = c.name + '?';
      try {
        const notes = 'Tipo compatibile con le misure (' + Math.round(c.compatibility * 100) + '%), da confermare';
        const id = await createAnnotationServer(coords, currentAnnotateColor, label, notes, 'rect');
        const a = { id, shape_type: 'rect', coords, color: currentAnnotateColor, label, notes };
        annotations.push(a);
        redrawAnnotations();
        renderAnnotationList();
        status.textContent = 'Annotazione "' + label + '" creata.';
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      }
    }
  })();

  // ---------- Rilevamento automatico ----------
  (function setupDetection() {
    const btn = $('#an-detect-btn');
    if (!btn) return;
    const status = $('#an-detect-status'), summary = $('#an-detect-summary'), list = $('#an-detect-list');
    const confIn = $('#an-detect-conf'), confOut = $('#an-detect-conf-out');
    const annotateAll = $('#an-detect-annotate-all');
    confIn.addEventListener('input', () => { confOut.textContent = String(confIn.value).replace('.', ','); });
    $('#an-detect-show').addEventListener('change', (e) => { showDetections = e.target.checked; redrawAnnotations(); });
    const chosen = {}; // n -> nome del tipo scelto fra i compatibili
    const reviewBox = $('#an-review-box'), completeIn = $('#an-review-complete'), manualBox = $('#an-review-manual');
    const REVIEW_CLASSES = CFG.reviewClasses || {};
    let reviews = [];
    let lastDet = null;
    let editing = null; // n dell'oggetto in correzione
    const typesList = $('#an-aircraft-types');
    if (typesList) typesList.innerHTML = (CFG.aircraftTypes || []).map((t) => `<option value="${escHtml(t)}">`).join('');
    // Tipi ammessi per classe (DetectionReview::typesFor): un elenco per
    // classe; per le classi senza tabella dei tipi il campo è disattivato.
    const REVIEW_TYPES = CFG.reviewTypes || {};
    const typesListId = (c) => 'an-types-' + String(c).replace(/[^a-z0-9]+/gi, '-');
    if (typesList) {
      typesList.insertAdjacentHTML('afterend', Object.entries(REVIEW_TYPES).map(([c, names]) =>
        `<datalist id="${typesListId(c)}">${names.map((t) => `<option value="${escHtml(t)}">`).join('')}</datalist>`).join(''));
    }
    function bindTypeInput(select, input) {
      const update = () => {
        const has = !!REVIEW_TYPES[select.value];
        input.disabled = !has;
        if (has) {
          input.setAttribute('list', typesListId(select.value));
        } else {
          input.value = '';
          input.removeAttribute('list');
        }
        input.placeholder = has ? 'tipo (facoltativo)' : 'nessun tipo per questa classe';
      };
      select.addEventListener('change', update);
      update();
    }

    function labelFor(d) {
      return chosen[d.n] ? chosen[d.n] + '?' : d.label;
    }

    // Stesso abbinamento di DetectionReview::match (PHP): una verifica sta su
    // una posizione, non su un numero di oggetto.
    function circleOf(poly) {
      // Punti riportati nell'immagine, come in DetectionReview::polygon.
      const cl = (v) => Math.max(0, Math.min(1, v));
      const xs = poly.map((p) => cl(p[0])), ys = poly.map((p) => cl(p[1]));
      return [(Math.min(...xs) + Math.max(...xs)) / 2, (Math.min(...ys) + Math.max(...ys)) / 2,
        Math.max(0.004, Math.max(Math.max(...xs) - Math.min(...xs), Math.max(...ys) - Math.min(...ys)) / 2)];
    }
    function matchReviews() {
      const pairs = [];
      detections.forEach((d, i) => {
        const [ox, oy, or] = circleOf(d.polygon);
        reviews.forEach((r, j) => {
          // Raggi confrontabili e centri vicini (vedi DetectionReview::sameObject).
          if (Math.max(or, r.radius) > 2.5 * Math.min(or, r.radius)) return;
          const dist = Math.hypot(ox - r.center_x, oy - r.center_y);
          if (dist <= Math.min(or, r.radius) * 0.6) pairs.push([dist, i, j]);
        });
      });
      pairs.sort((a, b) => a[0] - b[0]);
      const byObj = {}, used = {};
      pairs.forEach(([, i, j]) => { if (byObj[i] === undefined && !used[j]) { byObj[i] = j; used[j] = true; } });
      return byObj;
    }

    async function reviewRequest(payload) {
      const res = await fetch('api/detection_reviews.php', {
        method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload),
      });
      const data = await res.json().catch(() => ({}));
      if (!res.ok) throw new Error(data.error || 'Errore ' + res.status);
      return data;
    }
    async function saveReview(payload) {
      try {
        const data = await reviewRequest({ action: 'save', capture_id: CFG.captureId, ...payload });
        reviews = data.reviews || [];
        editing = null;
        // Un tipo confermato è un nuovo riferimento della libreria visiva:
        // i suggerimenti degli altri oggetti possono cambiare.
        const fresh = await fetch('api/detect.php?capture_id=' + encodeURIComponent(CFG.captureId)).then((r) => r.json()).catch(() => ({}));
        render(fresh.detection || lastDet);
      } catch (err) {
        status.textContent = 'Verifica non salvata: ' + err.message;
      }
    }
    async function deleteReview(id) {
      try {
        const data = await reviewRequest({ action: 'delete', id });
        reviews = data.reviews || [];
        render(lastDet);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      }
    }
    completeIn.addEventListener('change', async () => {
      const unjudged = detections.length - Object.keys(matchReviews()).length;
      if (completeIn.checked && unjudged > 0
        && !confirm(`${unjudged} oggett${unjudged === 1 ? 'o' : 'i'} non ancora giudicat${unjudged === 1 ? 'o' : 'i'}: con la verifica completa ${unjudged === 1 ? 'conta come falso' : 'contano come falsi'}. Continuare?`)) {
        completeIn.checked = false;
        return;
      }
      try {
        const data = await reviewRequest({ action: 'complete', capture_id: CFG.captureId, complete: completeIn.checked });
        completeIn.checked = !!data.complete;
        render(lastDet);
      } catch (err) {
        completeIn.checked = !completeIn.checked;
        status.textContent = 'Errore: ' + err.message;
      }
    });

    function reviewLabel(r) {
      if (r.verdict === 'rejected') return '<span class="badge badge-magenta">✗ falso</span>';
      return `<span class="badge badge-green">✓ ${escHtml(REVIEW_CLASSES[r.class] || r.class)}${r.type_name ? ' · ' + escHtml(r.type_name) : ''}</span>`;
    }
    function classOptions(selected) {
      return Object.entries(REVIEW_CLASSES).map(([k, v]) => `<option value="${escHtml(k)}"${k === selected ? ' selected' : ''}>${escHtml(v)}</option>`).join('');
    }

    // Oggetto non trovato dal rilevamento, da un'annotazione (rettangolo o
    // poligono): vedi renderAnnotationList.
    window.markMissedObject = function (a, container) {
      // Rettangoli (anche quelli salvati prima che esistesse shape_type) e poligoni.
      const poly = a.shape_type !== 'polygon'
        ? [[a.coords.x, a.coords.y], [a.coords.x + a.coords.w, a.coords.y], [a.coords.x + a.coords.w, a.coords.y + a.coords.h], [a.coords.x, a.coords.y + a.coords.h]]
        : (a.coords.points || []);
      if (poly.length < 3) return;
      container.querySelectorAll('.missed-form').forEach((f) => f.remove());
      const form = document.createElement('div');
      form.className = 'missed-form tag-row';
      form.style.marginTop = '6px';
      form.style.flexBasis = '100%';
      form.innerHTML = `<select class="mf-class">${classOptions('plane')}</select>
        <input class="mf-type" placeholder="tipo (facoltativo)" style="max-width:200px;">
        <button type="button" class="btn btn-sm btn-primary mf-save">Aggiungi come oggetto non rilevato</button>`;
      bindTypeInput(form.querySelector('.mf-class'), form.querySelector('.mf-type'));
      form.querySelector('.mf-save').addEventListener('click', () => saveReview({
        verdict: 'confirmed', source: 'manual', polygon: poly,
        class: form.querySelector('.mf-class').value, type_name: form.querySelector('.mf-type').value.trim(),
      }));
      container.appendChild(form);
    };

    function renderManual(matched) {
      const usedIdx = new Set(Object.values(matched));
      const manual = reviews.map((r, j) => [r, j]).filter(([r, j]) => !usedIdx.has(j));
      manualBox.innerHTML = manual.length
        ? '<div class="hint">Verifiche senza un rilevamento corrispondente (oggetti aggiunti a mano o non più trovati):</div>'
          + manual.map(([r]) => `<div class="tag-row" style="margin-top:4px;">${reviewLabel(r)} <span class="hint">${r.source === 'manual' ? 'aggiunto a mano' : 'non più rilevato'}</span>
            <button type="button" class="btn btn-sm rv-del" data-id="${r.id}" title="Elimina questa verifica">↺</button></div>`).join('')
        : '';
      manualBox.querySelectorAll('.rv-del').forEach((b) => b.addEventListener('click', () => deleteReview(+b.dataset.id)));
    }

    function render(det) {
      lastDet = det;
      detections = (det && det.result && det.result.objects) || [];
      selectedDetection = -1;
      const matched = matchReviews();
      detectionReviewMarks = {};
      Object.entries(matched).forEach(([i, j]) => { detectionReviewMarks[i] = reviews[j].verdict === 'rejected' ? '✗' : '✓'; });
      redrawAnnotations();
      reviewBox.style.display = det ? '' : 'none';
      if (det) renderManual(matched);
      if (!det) { summary.innerHTML = ''; list.innerHTML = ''; annotateAll.style.display = 'none'; return; }
      // Come li contano storico, zone e confronti (VerifiedObjects.php):
      // senza gli scartati, con la classe confermata e gli aggiunti a mano.
      const counts = {};
      const add = (label) => { counts[label] = (counts[label] || 0) + 1; };
      const judged = (r, label) => { if (r.verdict === 'confirmed') add(REVIEW_CLASSES[r.class] || label); };
      const matchedReviews = new Set(Object.values(matched));
      detections.forEach((d, i) => {
        if (matched[i] !== undefined) judged(reviews[matched[i]], d.label);
        else if (!completeIn.checked) add(d.label);
      });
      reviews.forEach((r, j) => { if (!matchedReviews.has(j)) judged(r, ''); });
      summary.innerHTML = Object.keys(counts).length
        ? Object.entries(counts).sort((a, b) => b[1] - a[1]).map(([k, v]) => `<span class="badge badge-cyan">${escHtml(k)}: ${v}</span>`).join(' ')
        : '<span class="hint">Nessun oggetto sopra la soglia di confidenza.</span>';
      const when = det.created_at ? new Date(det.created_at.replace(' ', 'T') + 'Z').toLocaleString('it-IT') : '';
      status.textContent = 'Rilevamento del ' + when + ' · confidenza ≥ ' + String(det.confidence).replace('.', ',')
        + (det.small_objects ? ' · oggetti piccoli' : '') + (det.result.mpp ? '' : ' · scala non nota: niente misure né tipi');
      const relevant = detections.filter((d) => ['plane', 'helicopter', 'ship'].includes(d.class));
      annotateAll.style.display = relevant.length ? '' : 'none';
      list.innerHTML = detections.length ? '<div class="table-responsive pass-table"><table><thead><tr><th>#</th><th>Oggetto</th><th>Conf.</th><th>Misure (m)</th><th>Tipi compatibili</th><th></th><th>Verifica</th></tr></thead><tbody>'
        + detections.map((d, i) => {
          const cands = (d.candidates || []).slice(0, 3);
          const sil = d.silhouette;
          const silOk = sil && sil.quality === 'ok';
          // Dalla sagoma: apertura × lunghezza vere; altrimenti i lati del
          // riquadro, che includono margine e ombra.
          const hull = d.hull;
          const hullOk = hull && ['ok', 'media'].includes(hull.quality) && hull.length_m;
          const vs = d.vehicle_size;
          const measures = (silOk
            ? `${fmtM(sil.span_m)} × ${fmtM(sil.length_m)} <span class="hint" title="Apertura × lunghezza misurate sulla sagoma (contorno sulla ripresa), con l'ombra tolta">sagoma</span>`
            : hullOk
              ? `${fmtM(hull.length_m)} × ${hull.quality === 'ok' ? fmtM(hull.beam_m) : '≈' + fmtM(hull.beam_m)} <span class="hint" title="Lunghezza × larghezza dello scafo, separato dall'acqua${hull.quality === 'media' ? '. Larghezza indicativa: ' + escHtml(hull.reason || '') + '; le classi si cercano per lunghezza' : ''}">scafo</span>`
              : (d.size_m ? `${fmtM(d.size_m[0])} × ${fmtM(d.size_m[1])} <span class="hint" title="Lati del riquadro del rilevamento: includono margine e ombra${d.class === 'plane' ? ", e non dicono quale sia l'apertura" : ''}${sil && sil.reason ? '. Sagoma non usata: ' + escHtml(sil.reason) : ''}${hull && hull.reason ? '. Scafo non misurato: ' + escHtml(hull.reason) : ''}">riquadro</span>` : '—'))
            + (vs ? `<div class="hint" title="Classe di lunghezza dal riquadro (circa ${fmtM(vs.length_m)} m): a questa risoluzione il tipo esatto di un veicolo non si riconosce">${escHtml(vs.key)}: ${escHtml(vs.label)}</div>` : '');
          const j = matched[i];
          const r = j !== undefined ? reviews[j] : null;
          const reviewCell = r
            ? `${reviewLabel(r)} <button type="button" class="btn btn-sm rv-del" data-id="${r.id}" title="Annulla la verifica">↺</button>`
            : `<button type="button" class="btn btn-sm rv-ok" data-i="${i}" title="Conferma: oggetto giusto${['plane', 'helicopter'].includes(d.class) ? ' (con il tipo scelto fra i compatibili, se c\'è)' : ''}">✓</button>
               <button type="button" class="btn btn-sm rv-no" data-i="${i}" title="Falso: qui non c'è questo oggetto">✗</button>
               <button type="button" class="btn btn-sm rv-edit" data-i="${i}" title="Correggi classe o tipo">✎</button>`;
          const editRow = editing === d.n
            ? `<tr class="rv-edit-row"><td></td><td colspan="6"><div class="tag-row"><select class="rv-class">${classOptions(REVIEW_CLASSES[d.class] ? d.class : 'other')}</select>
                <input class="rv-type" placeholder="tipo (facoltativo)" value="${escHtml(chosen[d.n] || '')}" style="max-width:220px;">
                <button type="button" class="btn btn-sm btn-primary rv-save" data-i="${i}">Salva verifica</button>
                <button type="button" class="btn btn-sm rv-cancel">Annulla</button></div></td></tr>`
            : '';
          // Libreria visiva (VisualLibrary): i tipi dei velivoli già
          // identificati più simili a questo. ★ sul candidato per misure che
          // è anche il più simile per aspetto.
          const visual = d.visual || [];
          // ★ solo se il più simile stacca chiaramente il secondo tipo
          // (VisualLibrary::CLEAR_MARGIN): le somiglianze assolute sono
          // tutte alte, conta il distacco.
          const topVisual = visual.length && visual[0].clear ? visual[0].type : null;
          const cHtml = (cands.length
            ? cands.map((c) => `<button type="button" class="btn btn-sm det-cand-btn${chosen[d.n] === c.name ? ' btn-primary' : ''}" data-n="${d.n}" data-name="${escHtml(c.name)}" title="${escHtml(((c.maker || '') + ' ' + c.name).trim())} — compatibilità ${Math.round(c.compatibility * 100)}%${c.note ? ' (' + escHtml(c.note) + ')' : ''}${c.name === topVisual ? '. È anche il più simile nella libreria visiva' : ''}. Clic per usarlo come etichetta.">${c.name === topVisual ? '★ ' : ''}${escHtml(c.name)} ${Math.round(c.compatibility * 100)}%</button>`).join(' ')
            : (['plane', 'helicopter'].includes(d.class) && d.size_m ? '<span class="hint">nessuno in tabella</span>'
              : (d.class === 'ship' && d.id_from ? '<span class="hint">nessuna classe in tabella</span>' : '')))
            + (visual.length
              ? `<div class="hint" style="margin-top:4px;" title="Libreria visiva: i velivoli che hai già identificato più simili a questo, per aspetto e non per misure. Propone solo tipi già identificati almeno una volta: un tipo mai identificato non può comparire. Le percentuali sono tutte alte anche fra tipi diversi: conta il distacco fra il primo e il secondo; sotto i 5 punti il suggerimento è incerto.">👁 simile a, fra i tipi già identificati${visual.length && !visual[0].clear ? ' (incerto)' : ''}: ${visual.map((v) => `<button type="button" class="btn btn-sm det-cand-btn${chosen[d.n] === v.type ? ' btn-primary' : ''}" data-n="${d.n}" data-name="${escHtml(v.type)}" title="Velivolo identificato più simile di questo tipo: ${escHtml(v.label)} (${escHtml(v.study)}${v.date ? ', ' + escHtml(v.date.split('-').reverse().join('/')) : ''}). Somiglianza dell'immagine, non delle misure. Clic per usarlo come etichetta.">${escHtml(v.type)} ${Math.round(v.similarity * 100)}%</button>`).join(' ')}</div>`
              : '')
            + mar20Html(d, chosen);
          return `<tr data-i="${i}" class="det-row" style="cursor:pointer;"><td>${d.n}</td><td>${escHtml(d.label)}</td><td>${Math.round(d.confidence * 100)}%</td>
            <td>${measures}</td><td>${cHtml}</td>
            <td><button type="button" class="btn btn-sm det-annotate-btn" data-i="${i}" title="Salva questo oggetto come annotazione (poligono)">🏷</button></td>
            <td style="white-space:nowrap;">${reviewCell}</td></tr>${editRow}`;
        }).join('') + '</tbody></table></div>' : '';
      const stop = (e) => e.stopPropagation();
      list.querySelectorAll('.rv-ok').forEach((b) => b.addEventListener('click', (e) => {
        stop(e);
        const d = detections[+b.dataset.i];
        saveReview({ verdict: 'confirmed', class: REVIEW_CLASSES[d.class] ? d.class : 'other', type_name: chosen[d.n] || '', polygon: d.polygon });
      }));
      list.querySelectorAll('.rv-no').forEach((b) => b.addEventListener('click', (e) => {
        stop(e);
        saveReview({ verdict: 'rejected', polygon: detections[+b.dataset.i].polygon });
      }));
      list.querySelectorAll('.rv-edit').forEach((b) => b.addEventListener('click', (e) => {
        stop(e);
        editing = detections[+b.dataset.i].n;
        render(lastDet);
      }));
      list.querySelectorAll('.rv-save').forEach((b) => b.addEventListener('click', (e) => {
        stop(e);
        const row = b.closest('tr');
        saveReview({ verdict: 'confirmed', class: row.querySelector('.rv-class').value, type_name: row.querySelector('.rv-type').value.trim(), polygon: detections[+b.dataset.i].polygon });
      }));
      list.querySelectorAll('.rv-cancel').forEach((b) => b.addEventListener('click', (e) => { stop(e); editing = null; render(lastDet); }));
      list.querySelectorAll('.rv-del').forEach((b) => b.addEventListener('click', (e) => { stop(e); deleteReview(+b.dataset.id); }));
      list.querySelectorAll('.rv-edit-row').forEach((row) => {
        row.addEventListener('click', stop);
        bindTypeInput(row.querySelector('.rv-class'), row.querySelector('.rv-type'));
      });
      list.querySelectorAll('.det-row').forEach((row) => row.addEventListener('click', () => {
        selectedDetection = +row.dataset.i === selectedDetection ? -1 : +row.dataset.i;
        list.querySelectorAll('.det-row').forEach((r) => r.classList.toggle('active', +r.dataset.i === selectedDetection));
        redrawAnnotations();
      }));
      list.querySelectorAll('.det-cand-btn').forEach((b) => b.addEventListener('click', (e) => {
        e.stopPropagation();
        const n = +b.dataset.n;
        chosen[n] = chosen[n] === b.dataset.name ? undefined : b.dataset.name;
        render(det);
      }));
      list.querySelectorAll('.det-annotate-btn').forEach((b) => b.addEventListener('click', async (e) => {
        e.stopPropagation();
        await saveAsAnnotations([detections[+b.dataset.i]]);
      }));
      annotateAll.onclick = () => saveAsAnnotations(relevant);
    }

    // Già salvato? Stesso poligono di un'annotazione esistente: un secondo
    // clic (o "salva tutti" dopo un salvataggio singolo) non deve creare
    // doppioni, che gonfierebbero i tipi contati nello storico dell'area.
    function alreadySaved(d) {
      const [x, y] = d.polygon[0];
      return annotations.some((a) => a.shape_type === 'polygon' && a.coords && Array.isArray(a.coords.points)
        && a.coords.points.length === d.polygon.length
        && Math.abs(a.coords.points[0][0] - x) < 1e-6 && Math.abs(a.coords.points[0][1] - y) < 1e-6);
    }
    let saving = false;
    async function saveAsAnnotations(items) {
      if (saving) return;
      saving = true;
      annotateAll.disabled = true;
      let ok = 0, skipped = 0;
      for (const d of items) {
        if (alreadySaved(d)) { skipped++; continue; }
        // Copia: l'annotazione si modifica trascinandone i vertici, il
        // riquadro rilevato no.
        const coords = { points: d.polygon.map((pt) => pt.slice()) };
        const color = DETECTION_COLORS[d.class] || currentAnnotateColor;
        const label = labelFor(d);
        const notes = 'Rilevamento automatico #' + d.n + ', confidenza ' + Math.round(d.confidence * 100) + '%'
          + (d.size_m ? ', riquadro ' + fmtM(d.size_m[0]) + ' × ' + fmtM(d.size_m[1]) + ' m' : '');
        try {
          const id = await createAnnotationServer(coords, color, label, notes, 'polygon');
          annotations.push({ id, shape_type: 'polygon', coords, color, label, notes });
          ok++;
        } catch (err) {
          status.textContent = 'Errore: ' + err.message;
          break;
        }
      }
      saving = false;
      annotateAll.disabled = false;
      redrawAnnotations();
      renderAnnotationList();
      if (ok || skipped) {
        status.textContent = (ok === 0 ? 'Nessuna nuova annotazione.' : ok === 1 ? 'Annotazione creata.' : ok + ' annotazioni create.')
          + (skipped ? ' ' + (skipped === 1 ? 'Una era già salvata' : skipped + ' erano già salvate') + ', saltate.' : '');
      }
    }

    // Lavoro in background, con avanzamento (vedi Job.php).
    async function follow(start, small) {
      btn.disabled = true;
      try {
        const data = await start();
        Object.keys(chosen).forEach((k) => delete chosen[k]);
        render(data.detection);
        if (small && !data.detection.small_objects) {
          status.textContent += ' · ingrandimento non applicato: a questa risoluzione (o senza scala nota) non serve';
        }
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      } finally {
        btn.disabled = false;
      }
    }
    btn.addEventListener('click', () => {
      if (btn.disabled) return;
      const small = $('#an-detect-small').checked;
      status.textContent = 'Rilevamento in corso sul server' + (small ? ' (oggetti piccoli: può richiedere un paio di minuti)' : ' (da qualche secondo a un minuto)') + '…';
      const model = $('#an-detect-model') ? $('#an-detect-model').value : 's';
      follow(() => runJob('detect', { capture_id: CFG.captureId, confidence: parseFloat(confIn.value), small_objects: small, model, label: 'Rilevamento' }, status), small);
    });
    // Riaprendo la pagina si ritrova il rilevamento di questa ripresa ancora in
    // corso: prima sembrava mai partito, e lo si rilanciava.
    async function resume() {
      const { jobs } = await apiRequest('api/jobs.php?study_id=' + encodeURIComponent(CFG.studyId));
      const job = (jobs || []).find((j) => j.type === 'detect' && j.params && Number(j.params.capture_id) === Number(CFG.captureId));
      if (job && !btn.disabled) follow(() => waitJob(job, status), false);
    }

    // Stesso limite del server (Detection::MAX_MPP): il modello è addestrato
    // su immagini fra ~0,1 e ~1 m/pixel.
    if (CFG.detectMpp && CFG.detectMpp > 2) {
      btn.disabled = true;
      status.textContent = 'Risoluzione troppo bassa per il rilevamento ('
        + String(Math.round(CFG.detectMpp * 10) / 10).replace('.', ',')
        + ' m/pixel): serve una ripresa più dettagliata, fino a 2 m/pixel.';
    }

    Promise.all([
      fetch('api/detect.php?capture_id=' + encodeURIComponent(CFG.captureId)).then((r) => r.json()),
      fetch('api/detection_reviews.php?capture_id=' + encodeURIComponent(CFG.captureId)).then((r) => r.json()).catch(() => ({})),
    ]).then(([data, rv]) => {
      reviews = rv.reviews || [];
      completeIn.checked = !!rv.complete;
      if (data.detection) render(data.detection);
    }).catch(() => {}).then(() => pageReady).then(resume).catch(() => {});
  })();

  // ---------- Ritaglio per ricerca inversa per immagini ----------
  let lastCropBlobUrl = null;
  let lastCropBlob = null; // frammento "pulito", per anteprima e come base del livello opzionale
  let lastCropCanvas = null; // riferimento al canvas pulito, per ricomporre al volo col livello
  let lastCropNativeRect = null; // {sx,sy,sw,sh} in pixel nativi, per ritagliare la stessa area dal livello
  let lastCropProcessing = null; // regolazioni "cotte" nel frammento quando è stato ritagliato

  function renderCropFromSelection(x, y, w, h) {
    const natW = imgRight.naturalWidth, natH = imgRight.naturalHeight;
    // Pixel interi e dentro l'immagine: il frammento salvato corrisponde
    // esattamente alle coordinate che eredita.
    const sx = Math.max(0, Math.min(natW - 1, Math.round((x / canvas.width) * natW)));
    const sy = Math.max(0, Math.min(natH - 1, Math.round((y / canvas.height) * natH)));
    const sw = Math.max(1, Math.min(natW - sx, Math.round((w / canvas.width) * natW)));
    const sh = Math.max(1, Math.min(natH - sy, Math.round((h / canvas.height) * natH)));
    lastCropNativeRect = { sx, sy, sw, sh };

    const cropCanvas = document.createElement('canvas');
    cropCanvas.width = Math.max(1, Math.round(sw));
    cropCanvas.height = Math.max(1, Math.round(sh));
    const ctx = cropCanvas.getContext('2d');
    // Ritaglia dalla copia di lavoro così com'è mostrata (base server-side +
    // regolazioni live "cotte" dentro, stessa logica di renderAdjustedCanvas
    // ma limitata al solo rettangolo selezionato).
    ctx.drawImage(imgRight, sx, sy, sw, sh, 0, 0, cropCanvas.width, cropCanvas.height);
    applyPixelAdjustments(ctx, cropCanvas.width, cropCanvas.height);
    lastCropCanvas = cropCanvas;
    lastCropProcessing = { adjust: { ...adjust }, steps: appliedAdvancedSteps.slice(), overlay: false };

    // Il frammento in anteprima è quello che le azioni useranno davvero: se
    // "includi livello" è già spuntato, va mostrato con il livello (prima si
    // vedeva il frammento pulito mentre copia/salva/condividi usavano l'altro).
    const previewBlob = buildCropBlob();
    previewBlob.then((blob) => {
      if (!blob) return;
      if (lastCropBlobUrl) URL.revokeObjectURL(lastCropBlobUrl);
      lastCropBlobUrl = URL.createObjectURL(blob);
      lastCropBlob = blob;
      $('#an-crop-preview').style.aspectRatio = PIXEL_ASPECT === 1 ? '' : String((cropCanvas.width * PIXEL_ASPECT) / cropCanvas.height);
      $('#an-crop-preview').src = lastCropBlobUrl;
      $('#an-crop-result').style.display = '';
      // Un nuovo ritaglio selezionato invalida gli stati di salvataggio/invio
      // del ritaglio precedente: niente conferme "fantasma" per un frammento
      // che non è più quello mostrato in anteprima.
      const saveStatus = $('#an-crop-save-status');
      const shareStatus = $('#an-crop-share-status');
      if (saveStatus) saveStatus.textContent = '';
      if (shareStatus) shareStatus.textContent = '';
    });
  }

  // Ricompone al volo il frammento col livello annotazioni/misurazioni/
  // scala, SOLO se la checkbox dedicata è spuntata (mai per default):
  // disegna il livello a piena risoluzione nativa (stessa area/dimensioni
  // dell'intera copia di lavoro) e ne ritaglia la stessa area del
  // frammento, cioè lo stesso rettangolo sorgente già usato per il
  // frammento "pulito" — così i due restano sempre perfettamente allineati.
  // Nessuna maniglia di modifica: non è contenuto, solo un aiuto dal vivo.
  // Data, fonte e scheda non si disegnano qui: le aggiunge il server solo a
  // ciò che si pubblica (vedi PublicationBuilder), così il frammento resta
  // pulito per la ricerca inversa e per il salvataggio come nuova ripresa.
  // square: a pixel quadrati, per copia e scaricamento; altrimenti nella griglia
  // della ripresa, come serve al server per salvarlo o pubblicarlo.
  function buildCropBlob(square = false) {
    return new Promise((resolve) => {
      if (!lastCropCanvas) { resolve(null); return; }
      const includeLayerEl = $('#an-crop-include-overlay-layer');
      const includeLayer = !!(includeLayerEl && includeLayerEl.checked && lastCropNativeRect);
      if (!includeLayer) {
        (square ? squarePixels(lastCropCanvas) : lastCropCanvas).toBlob(resolve, 'image/png');
        return;
      }
      const finalCanvas = document.createElement('canvas');
      finalCanvas.width = lastCropCanvas.width;
      finalCanvas.height = lastCropCanvas.height;
      const fctx = finalCanvas.getContext('2d');
      fctx.drawImage(lastCropCanvas, 0, 0);
      if (includeLayer) {
        const { sx, sy, sw, sh } = lastCropNativeRect;
        const fullLayer = document.createElement('canvas');
        fullLayer.width = imgRight.naturalWidth;
        fullLayer.height = imgRight.naturalHeight;
        // Annotazioni e misurazioni si ritagliano dal livello a piena
        // risoluzione; la barra di scala no: sull'immagine intera sta in basso
        // a sinistra, e nel frammento compariva solo se il ritaglio includeva
        // proprio quell'angolo. Viene ridisegnata sul frammento, alla stessa
        // scala e con lo stesso aspetto.
        const lctx = fullLayer.getContext('2d');
        drawInViewSpace(lctx, fullLayer.width, fullLayer.height, (w, h) => drawOverlayLayer(lctx, w, h, false, { scaleBar: false }));
        fctx.drawImage(fullLayer, sx, sy, sw, sh, 0, 0, finalCanvas.width, finalCanvas.height);
        drawInViewSpace(fctx, finalCanvas.width, finalCanvas.height, (w, h) => drawScaleBar(fctx, w, h, false, {
          nativePerTarget: sw / finalCanvas.width,
          unit: imgRight.naturalWidth / canvas.width,
        }));
      }
      (square ? squarePixels(finalCanvas) : finalCanvas).toBlob(resolve, 'image/png');
    });
  }

  // Avviso Esri prima di pubblicare (confirmEsriPublishing in common.js).
  const imageryIsEsri = !!(CFG.imagery && CFG.imagery.isEsri);

  // Aggiorna anche l'anteprima del frammento quando si spunta/sspunta la
  // checkbox, così quello che si vede combacia sempre con quello che le
  // azioni sotto (copia/scarica/salva/condividi) useranno davvero.
  const cropIncludeOverlayEl = $('#an-crop-include-overlay-layer');
  [cropIncludeOverlayEl].filter(Boolean).forEach((el) => {
    el.addEventListener('change', async () => {
      if (!lastCropCanvas) return;
      const blob = await buildCropBlob();
      if (!blob) return;
      if (lastCropBlobUrl) URL.revokeObjectURL(lastCropBlobUrl);
      lastCropBlobUrl = URL.createObjectURL(blob);
      lastCropBlob = blob;
      $('#an-crop-preview').src = lastCropBlobUrl;
    });
  });

  $('#an-crop-download-btn').addEventListener('click', async () => {
    const blob = await buildCropBlob(true);
    if (!blob) return;
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'frammento_ripresa' + CFG.captureId + '.png';
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
  });

  // Copia il frammento negli appunti, così su Google Lens (confermato
  // dall'uso reale) basta Ctrl+V nella pagina invece di cercare il file
  // appena scaricato — se per qualche motivo non funzionasse resta
  // comunque disponibile "Scarica frammento" come sempre. Richiede un
  // contesto sicuro (HTTPS o localhost): su HTTP semplice l'API non esiste
  // proprio.
  $('#an-crop-copy-btn').addEventListener('click', async () => {
    const status = $('#an-crop-copy-status');
    if (!lastCropBlob) return;
    if (!window.isSecureContext || !navigator.clipboard || !navigator.clipboard.write || typeof ClipboardItem === 'undefined') {
      status.textContent = 'Copia negli appunti non disponibile in questo browser/connessione (serve HTTPS): usa "Scarica frammento".';
      return;
    }
    try {
      const blob = await buildCropBlob(true);
      if (!blob) { status.textContent = 'Errore: impossibile generare l\'immagine.'; return; }
      await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
      status.textContent = 'Copiato. Ora vai su Google Lens e premi Ctrl+V.';
    } catch (err) {
      status.textContent = 'Copia non riuscita (' + err.message + '): usa "Scarica frammento".';
    }
  });

  // Apre solo la pagina di Google Lens: l'invio del file resta sempre un
  // gesto manuale ed esplicito dell'analista (incolla/trascina il
  // frammento), mai automatico — importante quando si maneggiano riprese
  // potenzialmente sensibili. Unico motore supportato per scelta
  // dell'analista dopo uso reale: il più efficace per il riconoscimento,
  // con incolla da appunti confermato funzionante (gli altri motori
  // provati in precedenza sono stati rimossi).
  $('#an-crop-open-lens').addEventListener('click', () => window.open('https://lens.google.com/', '_blank'));

  // Google Gemini, subito dopo Lens: stesso percorso manuale di tutte le
  // altre destinazioni (apre solo la pagina, il frammento si incolla a mano
  // dagli appunti). Utile come complemento a Lens, che riconosce, mentre
  // qui si può chiedere un'interpretazione.
  $('#an-crop-open-gemini').addEventListener('click', () => window.open('https://gemini.google.com/app', '_blank'));

  // Stesso identico percorso di Google Lens, seconda destinazione a scelta
  // dell'analista: apre una chat Claude vuota, il frammento va incollato lì
  // (stesso "Copia negli appunti" qui sopra, nessuna chiamata API/backend
  // dedicata) e accompagnato da una domanda scritta a mano. Nessun invio
  // automatico, nessuna chiave API coinvolta: è solo un'apertura di pagina,
  // esattamente come per Lens.
  $('#an-crop-open-claude').addEventListener('click', () => window.open('https://claude.ai/new', '_blank'));

  // Stesso identico percorso di Lens/Claude, ulteriori destinazioni a scelta
  // dell'analista: aprono solo la pagina, l'incolla resta un gesto manuale
  // (nessuna chiamata API/backend dedicata per nessuna di queste due).
  $('#an-crop-open-chatgpt').addEventListener('click', () => window.open('https://chatgpt.com/', '_blank'));
  $('#an-crop-open-deepseek').addEventListener('click', () => window.open('https://chat.deepseek.com/', '_blank'));

  // ---------- Salva e condividi il ritaglio ----------
  // Stessa infrastruttura già in uso per la ripresa intera: api/upload_capture.php
  // (identico a "Salva come nuova ripresa") e api/share.php (identico al
  // pannello "Condividi" più sotto), qui applicati al solo frammento
  // ritagliato invece che alla copia di lavoro intera. Il ritaglio NON deve
  // essere salvato prima di poter essere condiviso: sono due azioni indipendenti,
  // esattamente come per la ricerca inversa qui sopra.
  const cropSaveBtn = $('#an-crop-save-btn');
  const cropShareTelegramBtn = $('#an-crop-share-telegram-btn');
  const cropShareTwitterBtn = $('#an-crop-share-twitter-btn');

  // Riscarica l'area del ritaglio alla risoluzione nativa (vedi DetailFetcher).
  const cropDetailBtn = $('#an-crop-detail-btn');
  if (cropDetailBtn) {
    cropDetailBtn.addEventListener('click', async () => {
      if (cropDetailBtn.disabled || !lastCropNativeRect) return;
      const status = $('#an-crop-save-status');
      const { sx, sy, sw, sh } = lastCropNativeRect;
      const natW = imgRight.naturalWidth, natH = imgRight.naturalHeight;
      cropDetailBtn.disabled = true;
      try {
        const result = await runJob('detail', {
          capture_id: CFG.captureId,
          crop: { x: sx / natW, y: sy / natH, w: sw / natW, h: sh / natH },
          label: 'Dettaglio di un\'area',
        }, status);
        status.textContent = '';
        const a = document.createElement('a');
        a.href = 'analyze_capture.php?id=' + encodeURIComponent(result.capture_id);
        a.textContent = 'Apri il dettaglio scaricato';
        status.append('Scaricato a ' + String(result.meters_per_pixel).replace('.', ',') + ' m/pixel'
          + (result.limited ? ' (la nativa è ' + String(result.native_meters_per_pixel).replace('.', ',')
            + ' m: area troppo grande per scaricarla tutta a quella risoluzione)' : '') + '. ', a);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      } finally {
        cropDetailBtn.disabled = false;
      }
    });
  }

  cropSaveBtn.addEventListener('click', async () => {
    if (cropSaveBtn.disabled) return; // evita salvataggi duplicati su doppio click/tap
    if (!lastCropBlob) return;
    const status = $('#an-crop-save-status');
    cropSaveBtn.disabled = true;
    status.textContent = 'Salvataggio in corso...';
    try {
      const blob = await buildCropBlob();
      if (!blob) throw new Error('impossibile generare l\'immagine');
      const form = new FormData();
      form.append('study_id', CFG.studyId);
      form.append('image', blob, 'ritaglio_ripresa' + CFG.captureId + '.png');
      form.append('label', $('#an-crop-save-label').value || ('Ritaglio di ripresa #' + CFG.captureId));
      // Eredita la scala reale (metri/pixel) della ripresa sorgente: il
      // ritaglio è estratto 1:1 senza ridimensionamento (vedi
      // renderCropFromSelection), quindi la stessa densità di pixel resta
      // valida identica. Senza questo il ritaglio non aveva alcuna scala
      // propria e la vista di analisi ricadeva sulla bbox generica dello
      // studio — sbagliata di molto per un'area così più piccola (bug
      // segnalato e corretto: vedi Capture::resolveMpp lato server).
      form.append('source_capture_id', CFG.captureId);
      // Rettangolo del ritaglio in frazioni dell'immagine: il server ne ricava
      // l'area geografica esatta del frammento (export KML/GeoJSON, stima
      // ombre), invece di ereditare quella dell'intera ripresa o dello studio.
      if (lastCropNativeRect && imgRight.naturalWidth && imgRight.naturalHeight) {
        const { sx, sy, sw, sh } = lastCropNativeRect;
        form.append('crop_x', sx / imgRight.naturalWidth);
        form.append('crop_y', sy / imgRight.naturalHeight);
        form.append('crop_w', sw / imgRight.naturalWidth);
        form.append('crop_h', sh / imgRight.naturalHeight);
      }
      const res = await fetch('api/upload_capture.php', { method: 'POST', body: form });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Errore');
      status.innerHTML = 'Ritaglio salvato come nuova ripresa. <a href="study.php?id=' + CFG.studyId + '">Vai allo studio →</a>';
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    } finally {
      cropSaveBtn.disabled = false;
    }
  });

  // Richiesta di pubblicazione del ritaglio: il frammento "pulito" e la sua
  // larghezza in pixel della ripresa originale (per la barra di scala).
  async function cropPublishForm() {
    const blob = await buildCropBlob();
    if (!blob) throw new Error('impossibile generare l\'immagine');
    const form = new FormData();
    form.append('kind', 'capture');
    form.append('ref_id', CFG.captureId);
    form.append('study_id', CFG.studyId);
    form.append('caption', $('#an-crop-share-caption').value);
    form.append('image', blob, 'ritaglio_ripresa' + CFG.captureId + '.png');
    if (lastCropNativeRect) {
      form.append('natural_width', lastCropNativeRect.sw);
      // Area e oggetti del riquadro dei dati tecnici: quelli del frammento.
      const { sx, sy, sw, sh } = lastCropNativeRect;
      form.append('crop_x', sx / imgRight.naturalWidth);
      form.append('crop_y', sy / imgRight.naturalHeight);
      form.append('crop_w', sw / imgRight.naturalWidth);
      form.append('crop_h', sh / imgRight.naturalHeight);
    }
    const layerEl = $('#an-crop-include-overlay-layer');
    form.append('processing', JSON.stringify({ ...(lastCropProcessing || {}), layer: !!(layerEl && layerEl.checked) }));
    appendPublishOptions(form, 'an-crop');
    return form;
  }

  cropShareTelegramBtn.addEventListener('click', async () => {
    if (cropShareTelegramBtn.disabled) return; // evita invii duplicati su doppio click/tap
    if (!lastCropBlob) return;
    if (!confirmEsriPublishing(imageryIsEsri)) return;
    const status = $('#an-crop-share-status');
    cropShareTelegramBtn.disabled = true;
    status.textContent = 'Composizione e invio in corso...';
    try {
      status.textContent = await sendPublication(await cropPublishForm());
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    } finally {
      cropShareTelegramBtn.disabled = false;
    }
  });

  $('#an-crop-share-preview-btn').addEventListener('click', () => {
    if (!lastCropBlob) return;
    openPublicationPreview(cropPublishForm(), $('#an-crop-share-status'));
  });

  $('#an-crop-share-copy-btn').addEventListener('click', async () => {
    if (!lastCropBlob) return;
    const status = $('#an-crop-share-status');
    try {
      await copyPublicationImage(cropPublishForm(), status);
    } catch (err) {
      status.textContent = 'Copia non riuscita: ' + err.message;
    }
  });

  cropShareTwitterBtn.addEventListener('click', () => {
    if (!confirmEsriPublishing(imageryIsEsri)) return;
    // Stesso schema del pannello "Condividi" qui sotto: l'intent di X non
    // supporta l'allegato di un'immagine via URL, solo testo — l'analista
    // incolla/trascina lui il ritaglio (pulsante "Copia per X", nel formato
    // scelto). L'invio resta un gesto manuale.
    const text = encodeURIComponent($('#an-crop-share-caption').value);
    window.open('https://twitter.com/intent/tweet?text=' + text, '_blank');
    const form = new FormData();
    form.append('platform', 'twitter');
    form.append('kind', 'capture');
    form.append('ref_id', CFG.captureId);
    form.append('study_id', CFG.studyId);
    form.append('caption', $('#an-crop-share-caption').value);
    fetch('api/share.php', { method: 'POST', body: form }).catch(() => {});
  });

  // ---------- Condividi (Telegram / X) ----------
  // Condivide la copia di lavoro CON le regolazioni correnti applicate
  // (stesso renderAdjustedCanvas() di "Salva come nuova ripresa", mai
  // l'immagine "nuda"). Anteprima/didascalia sono sempre modificabili
  // prima dell'invio — mai una pubblicazione automatica, coerente con lo
  // stesso principio già seguito per la ricerca inversa per immagini.
  const shareCaptionEl = $('#an-share-caption');
  const shareStatusEl = $('#an-share-status');

  // La copia di lavoro così com'è: il formato (scheda, striscia...) lo
  // applica il server, uguale per Telegram, copia e anteprima.
  function shareCanvasBlob() {
    const shareCanvas = renderAdjustedCanvas();
    return new Promise((resolve) => shareCanvas.toBlob(resolve, 'image/jpeg', 0.92));
  }

  async function capturePublishForm() {
    const blob = await shareCanvasBlob();
    if (!blob) throw new Error('impossibile generare l\'immagine');
    const form = new FormData();
    form.append('kind', 'capture');
    form.append('ref_id', CFG.captureId);
    form.append('study_id', CFG.studyId);
    form.append('caption', shareCaptionEl.value);
    form.append('image', blob, 'ripresa_' + CFG.captureId + '.jpg');
    form.append('natural_width', imgRight.naturalWidth);
    // Cosa contiene la copia di lavoro (regolazioni, filtri, livelli), per
    // il riquadro dei dati tecnici: le stesse voci di renderAdjustedCanvas.
    const layerEl = $('#an-include-overlay-layer');
    form.append('processing', JSON.stringify({
      adjust: { ...adjust }, steps: appliedAdvancedSteps, overlay: !!overlay.loaded, layer: !!(layerEl && layerEl.checked),
    }));
    appendPublishOptions(form, 'an');
    return form;
  }

  const shareTelegramBtn = $('#an-share-telegram-btn');
  const shareCopyBtn = $('#an-share-copy-btn');

  shareTelegramBtn.addEventListener('click', async () => {
    if (shareTelegramBtn.disabled) return; // evita invii duplicati su doppio click/tap
    if (!confirmEsriPublishing(imageryIsEsri)) return;
    shareTelegramBtn.disabled = true;
    shareStatusEl.textContent = 'Composizione e invio in corso...';
    try {
      shareStatusEl.textContent = await sendPublication(await capturePublishForm());
    } catch (err) {
      shareStatusEl.textContent = 'Errore: ' + err.message;
    } finally {
      shareTelegramBtn.disabled = false;
    }
  });

  $('#an-share-preview-btn').addEventListener('click', () => {
    openPublicationPreview(capturePublishForm(), shareStatusEl);
  });

  shareCopyBtn.addEventListener('click', async () => {
    if (shareCopyBtn.disabled) return;
    shareCopyBtn.disabled = true;
    try {
      await copyPublicationImage(capturePublishForm(), shareStatusEl);
    } catch (err) {
      shareStatusEl.textContent = 'Copia non riuscita: ' + err.message;
    } finally {
      shareCopyBtn.disabled = false;
    }
  });

  $('#an-share-twitter-btn').addEventListener('click', () => {
    if (!confirmEsriPublishing(imageryIsEsri)) return;
    // L'intent di composizione X non supporta l'allegato di un'immagine via
    // URL, solo testo: l'analista incolla/trascina lui l'immagine (vedi
    // pulsante "Copia negli appunti" qui sopra) — l'invio a un servizio
    // esterno resta un gesto manuale ed esplicito, mai automatico.
    const text = encodeURIComponent(shareCaptionEl.value);
    window.open('https://twitter.com/intent/tweet?text=' + text, '_blank');
    const form = new FormData();
    form.append('platform', 'twitter');
    form.append('kind', 'capture');
    form.append('ref_id', CFG.captureId);
    form.append('study_id', CFG.studyId);
    form.append('caption', shareCaptionEl.value);
    fetch('api/share.php', { method: 'POST', body: form }).catch(() => {}); // solo registro, un fallimento qui non blocca l'analista
  });

  // ---------- Sovrapposizione di un'immagine propria ----------
  // Resta interamente lato browser (nessun upload al servizio, nessuna
  // persistenza) finché non si preme "Salva come nuova ripresa": a quel
  // punto viene incorporata definitivamente nel file salvato (vedi
  // drawOverlayOnto, chiamata da renderAdjustedCanvas). Geometria salvata
  // come frazioni di canvas.width/height (stessa convenzione delle
  // annotazioni), così resta valida a qualunque livello di zoom senza
  // bisogno di ricalcoli. (overlayImgEl/overlay dichiarati più in alto, vedi
  // commento vicino a "let annotations" — resizeAnnotateCanvas() li
  // referenzia e può scattare in modo sincrono già durante il caricamento.)

  function renderOverlay() {
    if (!overlay.loaded) { overlayImgEl.style.display = 'none'; return; }
    const w = overlay.baseWFrac * overlay.scale * canvas.width;
    const h = overlay.baseHFrac * overlay.scale * canvas.height;
    const left = overlay.cx * canvas.width - w / 2;
    const top = overlay.cy * canvas.height - h / 2;
    overlayImgEl.style.display = '';
    overlayImgEl.style.width = w + 'px';
    overlayImgEl.style.height = h + 'px';
    overlayImgEl.style.left = left + 'px';
    overlayImgEl.style.top = top + 'px';
    overlayImgEl.style.transform = `rotate(${overlay.rotation}deg) skew(${overlay.skewX}deg, ${overlay.skewY}deg)`;
    overlayImgEl.style.opacity = overlay.opacity;
    if (mode === 'overlay') {
      // Le maniglie si disegnano sul canvas condiviso con annotazioni/
      // misurazioni: senza ripulirlo prima, ogni chiamata a renderOverlay()
      // (una per ogni mossa di trascinamento o scatto di slider) le
      // accumulava sopra le precedenti — il "ghosting" segnalato.
      // redrawAnnotations() fa il clear + ridisegna il resto del livello,
      // poi le maniglie vanno sopra, pulite.
      redrawAnnotations(); // include le maniglie
    }
  }

  // Distanze a schermo (divise per lo zoom dove usate, come i raggi delle maniglie).
  const OVERLAY_ROTATE_HANDLE_OFFSET = 28; // px, oltre il lato in alto
  const OVERLAY_OPACITY_HANDLE_OFFSET = 28; // px canvas, oltre il lato in basso

  // Riporta un punto canvas nel sistema "pre-rotazione" relativo al centro
  // dell'overlay (inverte solo la rotazione, non lo skew): usato dalle
  // maniglie di skew/opacità per ricavare quanto ha "shearato"/scorso il
  // trascinamento lungo gli assi propri dell'immagine.
  function canvasToOverlayUnrotated(px, py) {
    const dx = px - overlay.cx * canvas.width;
    const dy = py - overlay.cy * canvas.height;
    const r = (-overlay.rotation * Math.PI) / 180;
    return [dx * Math.cos(r) - dy * Math.sin(r), dx * Math.sin(r) + dy * Math.cos(r)];
  }

  // Inversa completa di overlayLocalToCanvas: da coordinate canvas al
  // sistema locale PRIMA di inclinazione e rotazione. Serve alla maniglia
  // dell'opacità, la cui posizione lungo la guida va letta senza skew: con
  // skewX = 20° un clic a metà guida dava 73% invece di 50%.
  function canvasToOverlayLocal(px, py) {
    const [sx, sy] = canvasToOverlayUnrotated(px, py);
    const tx = Math.tan((overlay.skewX * Math.PI) / 180);
    const ty = Math.tan((overlay.skewY * Math.PI) / 180);
    const det = 1 - tx * ty;
    if (Math.abs(det) < 1e-6) return [sx, sy];
    return [(sx - tx * sy) / det, (sy - ty * sx) / det];
  }

  // Trasforma un punto "locale" (relativo al centro dell'overlay, in pixel
  // canvas, PRIMA di scala/skew/rotazione) nelle coordinate canvas correnti
  // — stessa composizione skew-poi-rotazione di renderOverlay()/
  // drawOverlayOnto(), così le maniglie disegnate seguono esattamente la
  // forma visibile qualunque sia la trasformazione corrente.
  function overlayLocalToCanvas(lx, ly) {
    const skewXRad = (overlay.skewX * Math.PI) / 180;
    const skewYRad = (overlay.skewY * Math.PI) / 180;
    const skewedX = lx + Math.tan(skewXRad) * ly;
    const skewedY = Math.tan(skewYRad) * lx + ly;
    const rotRad = (overlay.rotation * Math.PI) / 180;
    const rotX = skewedX * Math.cos(rotRad) - skewedY * Math.sin(rotRad);
    const rotY = skewedX * Math.sin(rotRad) + skewedY * Math.cos(rotRad);
    return [overlay.cx * canvas.width + rotX, overlay.cy * canvas.height + rotY];
  }

  function overlayHalfExtents() {
    return [
      (overlay.baseWFrac * overlay.scale * canvas.width) / 2,
      (overlay.baseHFrac * overlay.scale * canvas.height) / 2,
    ];
  }

  // Angoli (per il ridimensionamento) + maniglia di rotazione, in coordinate
  // canvas correnti — usata sia per disegnarle sia per il loro hit-test.
  function overlayHandlePoints() {
    const [hw, hh] = overlayHalfExtents();
    const corners = {
      nw: overlayLocalToCanvas(-hw, -hh),
      ne: overlayLocalToCanvas(hw, -hh),
      sw: overlayLocalToCanvas(-hw, hh),
      se: overlayLocalToCanvas(hw, hh),
    };
    // Metà dei lati: trascinandole si inclina (skew) l'immagine lungo il
    // proprio asse — lati alto/basso = inclinazione orizzontale (skewX),
    // lati sinistro/destro = inclinazione verticale (skewY).
    const edges = {
      n: overlayLocalToCanvas(0, -hh),
      s: overlayLocalToCanvas(0, hh),
      w: overlayLocalToCanvas(-hw, 0),
      e: overlayLocalToCanvas(hw, 0),
    };
    const rotate = overlayLocalToCanvas(0, -hh - OVERLAY_ROTATE_HANDLE_OFFSET / scale);
    // Maniglia opacità: piccola guida sotto il lato inferiore, la posizione
    // lungo la guida (da sinistra a destra) È il valore di opacità 0→1.
    const opacityTrackL = overlayLocalToCanvas(-hw, hh + OVERLAY_OPACITY_HANDLE_OFFSET / scale);
    const opacityTrackR = overlayLocalToCanvas(hw, hh + OVERLAY_OPACITY_HANDLE_OFFSET / scale);
    const opacity = overlayLocalToCanvas(-hw + overlay.opacity * 2 * hw, hh + OVERLAY_OPACITY_HANDLE_OFFSET / scale);
    return { corners, edges, rotate, opacityTrackL, opacityTrackR, opacity };
  }

  function drawOverlayHandles() {
    const ctx = canvas.getContext('2d');
    const { corners, edges, rotate, opacityTrackL, opacityTrackR, opacity } = overlayHandlePoints();
    const topMid = overlayLocalToCanvas(0, -overlayHalfExtents()[1]);

    ctx.save();
    ctx.strokeStyle = '#00fff2';
    ctx.setLineDash([3, 3]);
    ctx.lineWidth = 1;
    // Contorno della selezione (i 4 lati), per far capire subito cosa si sta
    // manipolando quando si passa a modalità Sovrapponi.
    ctx.beginPath();
    ctx.moveTo(...corners.nw); ctx.lineTo(...corners.ne); ctx.lineTo(...corners.se); ctx.lineTo(...corners.sw); ctx.closePath();
    ctx.stroke();
    ctx.setLineDash([]);
    // Linea guida dal centro-alto alla maniglia di rotazione.
    ctx.beginPath();
    ctx.moveTo(...topMid); ctx.lineTo(...rotate);
    ctx.stroke();
    // Guida dell'opacità sotto il lato inferiore.
    ctx.beginPath();
    ctx.moveTo(...opacityTrackL); ctx.lineTo(...opacityTrackR);
    ctx.stroke();

    // Angoli: cerchi pieni (ridimensiona).
    ctx.fillStyle = '#00fff2';
    Object.values(corners).forEach(([hx, hy]) => {
      ctx.beginPath(); ctx.arc(hx, hy, handleDrawR(), 0, Math.PI * 2); ctx.fill();
    });
    // Metà lati: quadratini (inclina/skew), per distinguerli dagli angoli.
    Object.values(edges).forEach(([hx, hy]) => {
      ctx.fillRect(hx - handleDrawR(), hy - handleDrawR(), handleDrawR() * 2, handleDrawR() * 2);
    });
    // Rotazione: cerchio vuoto sopra.
    ctx.beginPath();
    ctx.arc(rotate[0], rotate[1], handleDrawR(), 0, Math.PI * 2);
    ctx.fillStyle = '#0a0a0a';
    ctx.fill();
    ctx.lineWidth = 2;
    ctx.stroke();
    // Opacità: cerchio pieno che scorre lungo la guida in basso.
    ctx.beginPath();
    ctx.arc(opacity[0], opacity[1], handleDrawR(), 0, Math.PI * 2);
    ctx.fillStyle = '#00fff2';
    ctx.fill();
    ctx.strokeStyle = '#0a0a0a';
    ctx.lineWidth = 1;
    ctx.stroke();
    ctx.restore();
  }

  function hitOverlayHandle(x, y) {
    if (!overlay.loaded || mode !== 'overlay') return null;
    const { corners, edges, rotate, opacity } = overlayHandlePoints();
    if (Math.hypot(x - rotate[0], y - rotate[1]) <= handleHitR()) return { type: 'rotate' };
    if (Math.hypot(x - opacity[0], y - opacity[1]) <= handleHitR()) return { type: 'opacity' };
    for (const [name, [hx, hy]] of Object.entries(corners)) {
      if (Math.hypot(x - hx, y - hy) <= handleHitR()) return { type: 'resize-corner', corner: name };
    }
    for (const [name, [hx, hy]] of Object.entries(edges)) {
      if (Math.hypot(x - hx, y - hy) <= handleHitR()) return { type: 'skew-edge', edge: name };
    }
    return null;
  }

  $('#an-overlay-file').addEventListener('change', (e) => {
    const file = e.target.files && e.target.files[0];
    if (!file) return;
    const url = URL.createObjectURL(file);
    const img = new Image();
    img.onload = () => {
      overlay.img = img;
      overlay.loaded = true;
      // Dimensione di partenza comoda: il lato maggiore occupa ~40% del
      // riquadro, rapporto d'aspetto reale dell'immagine caricata preservato.
      // baseWFrac/baseHFrac sono frazioni di canvas.width/canvas.height
      // RISPETTIVAMENTE (non dello stesso lato): su un canvas non quadrato
      // (es. un ritaglio rettangolare, ancora più comune da quando esiste
      // la rotazione dell'area — vedi ImageRotateCrop.php) moltiplicarle
      // ciascuna per la propria dimensione del canvas altera il rapporto
      // d'aspetto voluto di un fattore canvas.width/canvas.height se non lo
      // si compensa qui: da cui la sovrapposizione risultava distorta su
      // ogni ripresa non quadrata, non solo su quelle ruotate.
      const aspect = img.naturalWidth / img.naturalHeight;
      const canvasAspect = canvas.width / canvas.height;
      const relativeAspect = aspect / canvasAspect;
      if (relativeAspect >= 1) { overlay.baseWFrac = 0.4; overlay.baseHFrac = 0.4 / relativeAspect; }
      else { overlay.baseHFrac = 0.4; overlay.baseWFrac = 0.4 * relativeAspect; }
      overlay.cx = 0.5; overlay.cy = 0.5;
      refreshOverlayDisplay();
      renderOverlay();
      // Passa subito a modalità Sovrapponi: appena caricata un'immagine si
      // vuole quasi sempre posizionarla, e le maniglie di trascinamento/
      // ridimensionamento/rotazione compaiono solo in questa modalità.
      // Riusa lo stesso click del pulsante, così stato e classe "active"
      // restano coerenti.
      const overlayModeBtn = $('#an-mode-toggle .mode-btn[data-mode="overlay"]');
      if (overlayModeBtn && mode !== 'overlay') overlayModeBtn.click();
      $('#an-overlay-status').textContent = 'Immagine caricata (modalità Sovrapponi attiva): trascina il corpo per spostarla, gli angoli per ridimensionarla, il cerchietto in alto per ruotarla.';
    };
    img.src = url;
  });

  // toStored: converte il valore grezzo dello slider (quello mostrato in
  // etichetta) nell'unità usata internamente da overlay.* (scale/opacity
  // sono frazioni 0-x, rotazione/inclinazione restano in gradi as-is).
  const OVERLAY_SLIDER_MAP = [
    ['an-overlay-scale', 'an-val-overlay-scale', 'scale', (raw) => raw / 100, (raw) => Math.round(raw) + '%'],
    ['an-overlay-rotation', 'an-val-overlay-rotation', 'rotation', (raw) => raw, (raw) => Math.round(raw) + '°'],
    ['an-overlay-skewx', 'an-val-overlay-skewx', 'skewX', (raw) => raw, (raw) => Math.round(raw) + '°'],
    ['an-overlay-skewy', 'an-val-overlay-skewy', 'skewY', (raw) => raw, (raw) => Math.round(raw) + '°'],
    ['an-overlay-opacity', 'an-val-overlay-opacity', 'opacity', (raw) => raw / 100, (raw) => Math.round(raw) + '%'],
  ];
  OVERLAY_SLIDER_MAP.forEach(([inputId, outId, key, toStored, fmt]) => {
    const input = $('#' + inputId);
    const out = $('#' + outId);
    input.addEventListener('input', () => {
      const raw = parseFloat(input.value);
      overlay[key] = toStored(raw);
      out.textContent = fmt(raw);
      renderOverlay();
    });
  });

  // Aggiorna slider + etichetta a partire da overlay[key] già impostato
  // direttamente da un trascinamento maniglia (scala/rotazione/skew/
  // opacità), così maniglie e slider restano sempre coerenti tra loro. La
  // conversione stored->raw è l'inversa di toStored: identità per rotazione
  // e skew (gradi), ×100 per scala e opacità (frazione -> percentuale).
  function syncOverlaySliderFromStored(key) {
    const entry = OVERLAY_SLIDER_MAP.find((e) => e[2] === key);
    if (!entry) return;
    const [inputId, outId, , , fmt] = entry;
    const raw = (key === 'scale' || key === 'opacity') ? overlay[key] * 100 : overlay[key];
    $('#' + inputId).value = raw;
    $('#' + outId).textContent = fmt(raw);
  }

  // ---------- Chroma key (trasparenza per colore) ----------
  const chromaKeyEnabledEl = $('#an-overlay-chromakey-enabled');
  const chromaKeyFieldsEl = $('#an-overlay-chromakey-fields');
  const chromaKeyColorEl = $('#an-overlay-chromakey-color');
  const chromaKeyToleranceEl = $('#an-overlay-chromakey-tolerance');
  const chromaKeyToleranceValEl = $('#an-val-overlay-chromakey-tolerance');

  chromaKeyEnabledEl.addEventListener('change', () => {
    overlay.chromaKeyEnabled = chromaKeyEnabledEl.checked;
    chromaKeyFieldsEl.style.display = overlay.chromaKeyEnabled ? '' : 'none';
    refreshOverlayDisplay();
  });
  chromaKeyColorEl.addEventListener('input', () => {
    overlay.chromaKeyColor = chromaKeyColorEl.value;
    if (overlay.chromaKeyEnabled) refreshOverlayDisplay();
  });
  chromaKeyToleranceEl.addEventListener('input', () => {
    overlay.chromaKeyTolerance = parseInt(chromaKeyToleranceEl.value, 10);
    chromaKeyToleranceValEl.textContent = chromaKeyToleranceEl.value;
    if (overlay.chromaKeyEnabled) refreshOverlayDisplay();
  });

  $('#an-overlay-reset-btn').addEventListener('click', () => {
    overlay.cx = 0.5; overlay.cy = 0.5; overlay.scale = 1.0; overlay.rotation = 0; overlay.skewX = 0; overlay.skewY = 0; overlay.opacity = 0.7;
    $('#an-overlay-scale').value = 100; $('#an-val-overlay-scale').textContent = '100%';
    $('#an-overlay-rotation').value = 0; $('#an-val-overlay-rotation').textContent = '0°';
    $('#an-overlay-skewx').value = 0; $('#an-val-overlay-skewx').textContent = '0°';
    $('#an-overlay-skewy').value = 0; $('#an-val-overlay-skewy').textContent = '0°';
    $('#an-overlay-opacity').value = 70; $('#an-val-overlay-opacity').textContent = '70%';
    renderOverlay();
    $('#an-overlay-status').textContent = 'Trasformazioni azzerate (posizione, scala, rotazione, inclinazione, opacità).';
  });

  $('#an-overlay-remove-btn').addEventListener('click', () => {
    if (!overlay.loaded) return;
    const prev = { ...overlay, img: overlay.img };
    overlay.loaded = false;
    renderOverlay();
    $('#an-overlay-status').textContent = 'Sovrapposizione rimossa.';
    pushUndo(() => {
      Object.assign(overlay, prev);
      overlay.loaded = true;
      // Se nel frattempo era stata caricata un'altra immagine, l'elemento a
      // schermo mostra ancora quella: va riallineato all'immagine ripristinata
      // (altrimenti il salvataggio incorporava A mentre a schermo c'era B),
      // insieme a slider e chroma key.
      refreshOverlayDisplay();
      OVERLAY_SLIDER_MAP.forEach(([, , key]) => syncOverlaySliderFromStored(key));
      const chromaEl = $('#an-overlay-chromakey-enabled');
      if (chromaEl) chromaEl.checked = !!overlay.chromaKeyEnabled;
      renderOverlay();
      $('#an-overlay-status').textContent = 'Rimozione sovrapposizione annullata.';
    });
  });

  // Disegna l'immagine sovrapposta (posizione/scala/rotazione/inclinazione/
  // opacità correnti) su un canvas di destinazione qualunque risoluzione:
  // le coordinate sono frazioni, quindi si adattano automaticamente sia
  // all'anteprima a schermo sia al canvas a piena risoluzione del salvataggio.
  function drawOverlayOnto(ctx, targetW, targetH) {
    if (!overlay.loaded) return;
    const w = overlay.baseWFrac * overlay.scale * targetW;
    const h = overlay.baseHFrac * overlay.scale * targetH;
    const cx = overlay.cx * targetW, cy = overlay.cy * targetH;
    ctx.save();
    ctx.globalAlpha = overlay.opacity;
    ctx.translate(cx, cy);
    ctx.rotate((overlay.rotation * Math.PI) / 180);
    // Stessa matrice della funzione CSS skew(skewX, skewY): shear lungo X in
    // base a Y (tan(skewY)) e lungo Y in base a X (tan(skewX)).
    ctx.transform(1, Math.tan((overlay.skewY * Math.PI) / 180), Math.tan((overlay.skewX * Math.PI) / 180), 1, 0, 0);
    ctx.drawImage(overlay.displaySource || overlay.img, -w / 2, -h / 2, w, h);
    ctx.restore();
  }

  // ---------- Hit-test delle maniglie (angoli annotazioni, estremi misure) ----------
  // Funzione (non costante) perché HANDLE_R ora cambia dinamicamente con lo
  // slider "Dimensione maniglie": l'area cliccabile deve restare sempre un
  // po' più larga del solo disegno, comoda al dito/mouse a qualunque taglia.
  // Raggi in pixel del canvas, divisi per lo zoom: le maniglie e l'area in
  // cui "prenderle" devono avere la stessa dimensione A SCHERMO a qualunque
  // ingrandimento. Prima a 10× apparivano dieci volte più grandi, coprendo
  // proprio i dettagli per cui si era zoomato, e vicino a elementi esistenti
  // si agganciava una maniglia invece di iniziare un nuovo disegno.
  function handleDrawR() { return HANDLE_R / scale; }
  function handleHitR() { return Math.max(8, HANDLE_R * 3) / scale; }
  const OPPOSITE_CORNER = { tl: 'br', tr: 'bl', bl: 'tr', br: 'tl' };

  function cornerPoint(rx, ry, rw, rh, name) {
    if (name === 'tl') return [rx, ry];
    if (name === 'tr') return [rx + rw, ry];
    if (name === 'bl') return [rx, ry + rh];
    return [rx + rw, ry + rh];
  }

  const isPoly = (a) => a.shape_type === 'polyline' || a.shape_type === 'polygon';

  function hitAnnotationHandle(x, y) {
    for (const a of annotations) {
      if (isPoly(a)) continue;
      const c = a.coords;
      const rx = c.x * canvas.width, ry = c.y * canvas.height, rw = c.w * canvas.width, rh = c.h * canvas.height;
      for (const name of ['tl', 'tr', 'bl', 'br']) {
        const [hx, hy] = cornerPoint(rx, ry, rw, rh, name);
        if (Math.hypot(x - hx, y - hy) <= handleHitR()) {
          const [fx, fy] = cornerPoint(rx, ry, rw, rh, OPPOSITE_CORNER[name]);
          return { ann: a, fixedX: fx, fixedY: fy };
        }
      }
    }
    return null;
  }

  // Rettangolo da spostare: si prende dal bordo. L'interno di uno grande (una
  // base intera) resta libero per annotarci dentro: prima ogni nuovo disegno
  // lì sopra spostava, e salvava, il rettangolo grande. Uno piccolo si prende
  // ovunque; fra più rettangoli sovrapposti, il più piccolo.
  function hitAnnotationBody(x, y) {
    const edge = handleHitR();
    let best = null, bestArea = Infinity;
    for (const a of annotations) {
      if (isPoly(a)) continue;
      const c = a.coords;
      const rx = c.x * canvas.width, ry = c.y * canvas.height, rw = c.w * canvas.width, rh = c.h * canvas.height;
      if (x < rx || x > rx + rw || y < ry || y > ry + rh) continue;
      if (Math.min(x - rx, rx + rw - x, y - ry, ry + rh - y) > edge) continue;
      if (rw * rh < bestArea) { best = a; bestArea = rw * rh; }
    }
    return best;
  }

  // Vertice di una polilinea/poligono esistente sotto il cursore (in
  // modalità Annota), per poterlo trascinare.
  function hitPolyVertex(x, y) {
    for (const a of annotations) {
      if (!isPoly(a) || !a.coords || !Array.isArray(a.coords.points)) continue;
      for (let i = 0; i < a.coords.points.length; i++) {
        const [fx, fy] = a.coords.points[i];
        if (Math.hypot(x - fx * canvas.width, y - fy * canvas.height) <= handleHitR()) return { ann: a, idx: i };
      }
    }
    return null;
  }

  function hitMeasureHandle(x, y) {
    for (const m of measurements) {
      if (Math.hypot(x - m.x1, y - m.y1) <= handleHitR()) return { m, end: 1 };
      if (Math.hypot(x - m.x2, y - m.y2) <= handleHitR()) return { m, end: 2 };
    }
    return null;
  }

  (function setupDrawing() {
    let startX = 0, startY = 0;
    let dragState = null; // vedi handleStart per le forme possibili

    function previewRect(x, y) {
      redrawAnnotations();
      const ctx = canvas.getContext('2d');
      ctx.strokeStyle = '#ffb020';
      ctx.lineWidth = 2;
      ctx.setLineDash([4, 3]);
      ctx.strokeRect(Math.min(startX, x), Math.min(startY, y), Math.abs(x - startX), Math.abs(y - startY));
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
        ctx.fillText(formatDistance(distanceM), (x1 + x2) / 2 + 6, (y1 + y2) / 2 - 6);
      }
    }

    async function finishAnnotate(x, y) {
      const w = Math.abs(x - startX), h = Math.abs(y - startY);
      const rx = Math.min(startX, x), ry = Math.min(startY, y);
      if (w * scale < 6 || h * scale < 6) { redrawAnnotations(); return; } // soglie in px a schermo, indipendenti dallo zoom

      const label = prompt('Etichetta annotazione (es. "Nuova struttura"):', '');
      if (label === null) { redrawAnnotations(); return; }
      const notes = prompt('Note (opzionale):', '') || '';

      const coords = { x: rx / canvas.width, y: ry / canvas.height, w: w / canvas.width, h: h / canvas.height };
      const color = currentAnnotateColor;
      const id = await saveOrRetry('Annotazione non salvata', () => createAnnotationServer(coords, color, label, notes));
      if (!id) { redrawAnnotations(); return; }
      const a = { id, coords, color, label, notes };
      annotations.push(a);
      redrawAnnotations();
      renderAnnotationList();
      pushUndo(async () => {
        await deleteAnnotationServer(a.id);
        const idx = annotations.indexOf(a);
        if (idx !== -1) annotations.splice(idx, 1);
        redrawAnnotations();
        renderAnnotationList();
      });
    }

    function finishMeasure(x, y) {
      const pixelLen = Math.hypot(x - startX, y - startY);
      if (pixelLen * scale < 6) { redrawAnnotations(); return; } // a 10× una misura di pochi px canvas è legittima
      if (shadowMeasureArmed === 'time') {
        // Serve la direzione, non la lunghezza: la linea non diventa una misura.
        shadowMeasureArmed = null;
        shadowTime(startX, startY, x, y);
        redrawAnnotations();
        return;
      }

      if (!mppX || !mppY) {
        const known = prompt('Nessuna scala geografica nota per questa ripresa. Indica la lunghezza reale (in metri) di questa linea per calibrare la scala:', '');
        const knownM = parseM(known); // anche con la virgola: "12,9"
        if (!knownM) {
          if (known) window.alert('Lunghezza non valida: scrivi un numero di metri, per esempio 12,9.');
          redrawAnnotations();
          return;
        }
        const { dxPx, dyPx } = pixelDistance(startX, startY, x, y);
        const pixelLenNat = Math.hypot(dxPx, dyPx);
        mppX = mppY = knownM / pixelLenNat;
        scaleSource = 'manual';
        updateScaleStatus();
        recomputeMeasurementDistances();
      }

      const { distanceM } = pixelDistance(startX, startY, x, y);
      let label = '';
      // Modalità ombra→altezza: la linea appena tracciata è la lunghezza
      // dell'ombra; altezza ≈ ombra × tan(elevazione solare).
      if (shadowMeasureArmed) {
        shadowMeasureArmed = null;
        const sun = currentShadowSun();
        label = (distanceM && sun && OrbitalShadow.label(distanceM, sun, formatDistance(distanceM))) || '';
        shadowStatusEl.textContent = label
          ? `Altezza stimata ≈ ${OrbitalShadow.formatHeight(distanceM, sun)}.`
            + (shadowTimeEl.value ? '' : ' È un intervallo perché l\'ora dello scatto non è nota: vale per un passaggio fra le 9:30 e le 14 solari del posto. Se la conosci, scrivila e rimisura.')
          : 'Sole troppo basso o data/ora non valide: nessuna altezza stimata.';
      }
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
      const w = Math.abs(x - startX), h = Math.abs(y - startY);
      const rx = Math.min(startX, x), ry = Math.min(startY, y);
      redrawAnnotations();
      if (w * scale < 10 || h * scale < 10) return;
      renderCropFromSelection(rx, ry, w, h);
    }

    function handleStart(x, y) {
      if (mode === 'annotate') {
        // Trascinamento di un vertice di una polilinea/poligono già esistente.
        const vHit = hitPolyVertex(x, y);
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
        const handleHit = hitAnnotationHandle(x, y);
        if (handleHit) {
          dragState = { type: 'resize', ann: handleHit.ann, fixedX: handleHit.fixedX, fixedY: handleHit.fixedY, prevCoords: { ...handleHit.ann.coords } };
          return;
        }
        const bodyHit = hitAnnotationBody(x, y);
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
        const handleHit = hitMeasureHandle(x, y);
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
        if (!overlay.loaded) { dragState = null; return; }
        const overlayHandleHit = hitOverlayHandle(x, y);
        if (overlayHandleHit && overlayHandleHit.type === 'rotate') {
          dragState = { type: 'rotate-overlay' };
          return;
        }
        if (overlayHandleHit && overlayHandleHit.type === 'resize-corner') {
          const hw0 = (overlay.baseWFrac * canvas.width) / 2;
          const hh0 = (overlay.baseHFrac * canvas.height) / 2;
          dragState = { type: 'resize-overlay', baseDiag: Math.hypot(hw0, hh0) };
          return;
        }
        if (overlayHandleHit && overlayHandleHit.type === 'skew-edge') {
          dragState = { type: 'skew-overlay', edge: overlayHandleHit.edge };
          return;
        }
        if (overlayHandleHit && overlayHandleHit.type === 'opacity') {
          dragState = { type: 'opacity-overlay' };
          return;
        }
        dragState = {
          type: 'move-overlay',
          grabDX: x - overlay.cx * canvas.width,
          grabDY: y - overlay.cy * canvas.height,
        };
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
        const rx = Math.min(dragState.fixedX, x), ry = Math.min(dragState.fixedY, y);
        const rw = Math.abs(x - dragState.fixedX), rh = Math.abs(y - dragState.fixedY);
        dragState.ann.coords = { x: rx / canvas.width, y: ry / canvas.height, w: rw / canvas.width, h: rh / canvas.height };
        redrawAnnotations();
      } else if (dragState.type === 'move') {
        const c = dragState.prevCoords;
        // Dentro l'immagine per intero: fuori non ci sono coordinate.
        const newRx = Math.max(0, Math.min(canvas.width * (1 - c.w), x - dragState.grabDX));
        const newRy = Math.max(0, Math.min(canvas.height * (1 - c.h), y - dragState.grabDY));
        dragState.ann.coords = { x: newRx / canvas.width, y: newRy / canvas.height, w: c.w, h: c.h };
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
        if (distanceM) m.label = OrbitalShadow.relabel(m.label, distanceM, formatDistance(distanceM));
        redrawAnnotations();
      } else if (dragState.type === 'move-overlay') {
        overlay.cx = (x - dragState.grabDX) / canvas.width;
        overlay.cy = (y - dragState.grabDY) / canvas.height;
        renderOverlay();
      } else if (dragState.type === 'resize-overlay') {
        const cx = overlay.cx * canvas.width, cy = overlay.cy * canvas.height;
        const rotRad = (overlay.rotation * Math.PI) / 180;
        const dx = x - cx, dy = y - cy;
        // Riporta il punto nel sistema locale non ruotato (inverte la
        // rotazione corrente); lo skew viene ignorato qui come
        // approssimazione accettata, per mantenere il ridimensionamento
        // un'operazione uniforme e prevedibile dal centro.
        const lx = dx * Math.cos(-rotRad) - dy * Math.sin(-rotRad);
        const ly = dx * Math.sin(-rotRad) + dy * Math.cos(-rotRad);
        const newScale = Math.hypot(lx, ly) / dragState.baseDiag;
        overlay.scale = Math.max(0.1, Math.min(3, newScale));
        syncOverlaySliderFromStored('scale');
        renderOverlay();
      } else if (dragState.type === 'rotate-overlay') {
        const cx = overlay.cx * canvas.width, cy = overlay.cy * canvas.height;
        let deg = (Math.atan2(y - cy, x - cx) * 180) / Math.PI + 90;
        if (deg > 180) deg -= 360;
        if (deg < -180) deg += 360;
        overlay.rotation = deg;
        syncOverlaySliderFromStored('rotation');
        renderOverlay();
      } else if (dragState.type === 'skew-overlay') {
        // Punto trascinato nel sistema pre-rotazione, relativo al centro.
        // CSS skew(ax,ay): x += y*tan(ax), y += x*tan(ay). Per il lato alto
        // (y locale = -hh) lo scostamento orizzontale del punto vale
        // -hh*tan(skewX); per il lato basso +hh*tan(skewX); simmetrico per
        // i lati sinistro/destro con skewY. Angolo limitato a ±45° come gli
        // slider.
        const [lx, ly] = canvasToOverlayUnrotated(x, y);
        const [hw, hh] = overlayHalfExtents();
        const clampDeg = (d) => Math.max(-45, Math.min(45, d));
        if (dragState.edge === 'n' || dragState.edge === 's') {
          const s = dragState.edge === 'n' ? -1 : 1;
          overlay.skewX = clampDeg((Math.atan2(s * lx, hh) * 180) / Math.PI);
          syncOverlaySliderFromStored('skewX');
        } else {
          const s = dragState.edge === 'w' ? -1 : 1;
          overlay.skewY = clampDeg((Math.atan2(s * ly, hw) * 180) / Math.PI);
          syncOverlaySliderFromStored('skewY');
        }
        renderOverlay();
      } else if (dragState.type === 'opacity-overlay') {
        // Posizione lungo il lato inferiore (da sinistra = 0 a destra = 1),
        // nel sistema pre-rotazione.
        const [lx] = canvasToOverlayLocal(x, y);
        const [hw] = overlayHalfExtents();
        overlay.opacity = Math.max(0, Math.min(1, (lx + hw) / (2 * hw)));
        syncOverlaySliderFromStored('opacity');
        renderOverlay();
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
        redrawAnnotations();
        renderAnnotationList();
        pushUndo(async () => {
          await updateAnnotationServer(a.id, { coords: prevCoords });
          a.coords = prevCoords;
          redrawAnnotations();
          renderAnnotationList();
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
        // redrawAnnotations() pulisce l'intero canvas overlay (stesso
        // canvas usato dalle maniglie di overlay); in modalità Sovrapponi
        // vanno quindi rimesse a schermo, altrimenti spariscono a ogni fine
        // trascinamento (move/resize/rotate) fino al prossimo slider.
        if (mode === 'overlay') renderOverlay();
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
      } else if (s && s.type.endsWith('-overlay')) {
        Object.assign(overlay, before.overlay);
        OVERLAY_SLIDER_MAP.forEach(([, , key]) => syncOverlaySliderFromStored(key));
        renderOverlay();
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
        before = { overlay: { ...overlay }, vertices: polyDraft ? polyDraft.points.length : 0 };
        handleStart(x, y);
      },
      move: ([x, y]) => handleMove(x, y),
      end: ([x, y]) => { handleEnd(x, y); },
      cancel: cancelDrag,
    });
  })();

  // ---------- Mini-anteprima flottante ----------
  // Il pannello "Anteprima" in cima alla pagina copriva tutto quando era
  // "sticky" per l'intero scroll (bug corretto rimuovendolo): questa è la
  // sostituzione sicura, una piccola miniatura in basso a destra che
  // compare SOLO quando l'anteprima vera è fuori vista (IntersectionObserver
  // sul pannello, nessun costo per-scroll), rispecchia lo stesso src e gli
  // stessi filtri CSS live di imgRight (MutationObserver su src/style: così
  // resta sincronizzata da qualunque punto del codice la aggiorni, senza
  // dover intercettare ogni singolo punto che tocca imgRight).
  (function setupFloatingPreview() {
    const floating = $('#an-floating-preview');
    const floatingImg = $('#an-floating-preview-img');
    const previewPanel = $('#an-preview-panel');
    const closeBtn = $('#an-floating-preview-close');
    const dragHandle = $('#an-floating-preview-drag');
    if (!floating || !floatingImg || !previewPanel || !closeBtn || !dragHandle) return;

    let dismissed = false;

    // Riempie il riquadro come object-fit: contain, ma con le proporzioni
    // reali (contain userebbe quelle del file).
    if (PIXEL_ASPECT !== 1 && imgRight.style.aspectRatio) {
      const ratio = parseFloat(imgRight.style.aspectRatio);
      floatingImg.parentElement.style.containerType = 'size';
      floatingImg.style.cssText += `width:min(100cqw, ${100 * ratio}cqh); height:auto; aspect-ratio:${ratio}; object-fit:fill; margin:0 auto;`;
    }

    function syncImage() {
      floatingImg.src = imgRight.src;
      floatingImg.style.filter = imgRight.style.filter || '';
    }
    syncImage();
    new MutationObserver(syncImage).observe(imgRight, { attributes: true, attributeFilter: ['src', 'style'] });

    const observer = new IntersectionObserver(([entry]) => {
      if (entry.isIntersecting) {
        floating.classList.remove('visible');
        dismissed = false; // torna disponibile per la prossima volta che scorri via
      } else if (!dismissed) {
        floating.classList.add('visible');
      }
    }, { threshold: 0 });
    observer.observe(previewPanel);

    const back = () => previewPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    floatingImg.addEventListener('click', back);
    floatingImg.addEventListener('keydown', (e) => {
      if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); back(); }
    });
    closeBtn.addEventListener('click', () => {
      dismissed = true;
      floating.classList.remove('visible');
    });

    // ---------- Posizione/dimensione: trascinabile e ridimensionabile ----------
    // Ricordate per pagina (una mini-anteprima diversa per ogni ripresa
    // avrebbe poco senso condividere la stessa posizione), sopravvivono al
    // ricaricamento. Il ridimensionamento è quello nativo del browser (CSS
    // resize:both sull'angolo in basso a destra, vedi style.css): qui basta
    // osservarlo con un ResizeObserver per salvare la nuova dimensione.
    const posKey = 'oe_floating_preview_pos:' + location.pathname;

    function applyStoredGeometry() {
      try {
        const raw = localStorage.getItem(posKey);
        if (!raw) return;
        const g = JSON.parse(raw);
        if (typeof g.left === 'number' && typeof g.top === 'number') {
          // Posizione salvata su una finestra più grande: va riportata dentro
          // lo schermo attuale, altrimenti la mini-anteprima restava fuori
          // vista, irraggiungibile.
          const w = typeof g.width === 'number' ? g.width : 200;
          const h = typeof g.height === 'number' ? g.height : 150;
          const left = Math.max(0, Math.min(g.left, window.innerWidth - Math.min(w, window.innerWidth)));
          const top = Math.max(0, Math.min(g.top, window.innerHeight - Math.min(h, window.innerHeight)));
          floating.style.left = left + 'px';
          floating.style.top = top + 'px';
          floating.style.right = 'auto';
          floating.style.bottom = 'auto';
        }
        if (typeof g.width === 'number') floating.style.width = g.width + 'px';
        if (typeof g.height === 'number') floating.style.height = g.height + 'px';
      } catch (e) { /* geometria salvata corrotta: ignora, restano i default CSS */ }
    }
    applyStoredGeometry();

    function saveGeometry() {
      const rect = floating.getBoundingClientRect();
      if (!rect.width || !rect.height) return; // nascosta: niente da salvare
      try {
        localStorage.setItem(posKey, JSON.stringify({
          left: rect.left, top: rect.top, width: rect.width, height: rect.height,
        }));
      } catch (e) { /* archivio del browser non disponibile: solo non ricordata */ }
    }

    // Trascinamento dalla sola intestazione (non dall'immagine, che apre
    // l'anteprima completa al click): converte subito right/bottom in
    // left/top espliciti, altrimenti trascinare non avrebbe alcun effetto
    // visibile finché l'elemento resta ancorato con right/bottom.
    let dragOffsetX = 0, dragOffsetY = 0, dragging = false;
    dragHandle.addEventListener('pointerdown', (e) => {
      dragging = true;
      const rect = floating.getBoundingClientRect();
      floating.style.left = rect.left + 'px';
      floating.style.top = rect.top + 'px';
      floating.style.right = 'auto';
      floating.style.bottom = 'auto';
      dragOffsetX = e.clientX - rect.left;
      dragOffsetY = e.clientY - rect.top;
      dragHandle.setPointerCapture(e.pointerId);
      e.preventDefault();
    });
    dragHandle.addEventListener('pointermove', (e) => {
      if (!dragging) return;
      const maxLeft = window.innerWidth - floating.offsetWidth;
      const maxTop = window.innerHeight - floating.offsetHeight;
      floating.style.left = Math.min(Math.max(0, e.clientX - dragOffsetX), Math.max(0, maxLeft)) + 'px';
      floating.style.top = Math.min(Math.max(0, e.clientY - dragOffsetY), Math.max(0, maxTop)) + 'px';
    });
    // Il puntatore catturato si libera da solo alla fine, anche se il telefono
    // interrompe il gesto (pointercancel): prima restava agganciata al dito.
    ['pointerup', 'pointercancel'].forEach((type) => dragHandle.addEventListener(type, () => {
      if (!dragging) return;
      dragging = false;
      saveGeometry();
    }));

    // Ridimensionamento nativo (resize:both): niente evento dedicato del
    // browser per "fine ridimensionamento", un ResizeObserver con un piccolo
    // debounce fa lo stesso lavoro in modo affidabile.
    let resizeSaveTimer = null;
    new ResizeObserver(() => {
      if (!floating.classList.contains('visible')) return; // ignora il resize "silenzioso" a display:none
      clearTimeout(resizeSaveTimer);
      resizeSaveTimer = setTimeout(saveGeometry, 300);
    }).observe(floating);
  })();

  applyTransform();
  applyLiveFilters();
  loadAnnotations();
})();
