/**
 * Copia di lavoro della pagina di analisi: l'immagine a destra, con le
 * regolazioni dal vivo, i filtri avanzati e il salvataggio come nuova ripresa.
 *
 * Luminosità, contrasto e saturazione sono funzioni filter() del browser; gamma
 * e nitidezza filtri SVG: tutto istantaneo, senza chiamate al server. Il file
 * salvato rifà gli stessi conti sui pixel (image-adjust.js).
 *
 * @param {HTMLImageElement} deps.image
 * @param {object} deps.cfg ORBITALEYE_ANALYZE
 * @param {function} deps.pushUndo voce per l'annulla
 * @param {function} deps.drawOverlay fn(ctx, w, h): immagine sovrapposta
 * @param {function} deps.drawLayer fn(ctx, w, h): annotazioni, misure e scala
 */
function createWorkingCopy({ image, cfg, pushUndo, drawOverlay, drawLayer }) {
  const $ = (id) => document.getElementById('an-' + id);

  // ---------- Filtri SVG: nitidezza e gamma ----------
  const svgEl = (tag, attributes, parent) => {
    const el = document.createElementNS('http://www.w3.org/2000/svg', tag);
    Object.entries(attributes).forEach(([k, v]) => el.setAttribute(k, v));
    if (parent) parent.appendChild(el);
    return el;
  };
  const svg = svgEl('svg', { width: '0', height: '0' });
  svg.style.position = 'absolute';
  // I filtri SVG lavorano per default in spazio colore lineare, mentre il
  // salvataggio e il servizio di analisi lavorano in sRGB: senza questo,
  // nitidezza e gamma dell'anteprima non coincidevano con il file salvato.
  const SRGB = { 'color-interpolation-filters': 'sRGB' };
  const convolve = svgEl('feConvolveMatrix', { order: '3', divisor: '1', bias: '0', edgeMode: 'duplicate', preserveAlpha: 'true' },
    svgEl('filter', { id: 'an-sharpen-filter', ...SRGB }, svg));
  // Stessa formula di enhance.py: C' = C^(1/gamma).
  const gammaTransfer = svgEl('feComponentTransfer', {}, svgEl('filter', { id: 'an-gamma-filter', ...SRGB }, svg));
  const gammaFuncs = ['feFuncR', 'feFuncG', 'feFuncB'].map((tag) => svgEl(tag, { type: 'gamma', amplitude: '1', offset: '0' }, gammaTransfer));
  document.body.appendChild(svg);

  // ---------- Regolazioni in tempo reale ----------
  const NEUTRAL = { brightness: 100, contrast: 100, saturate: 100, sharpen: 0, gamma: 1.0 };
  const adjust = { ...NEUTRAL };

  function applyLive() {
    let f = `brightness(${adjust.brightness}%) contrast(${adjust.contrast}%) saturate(${adjust.saturate}%)`;
    if (adjust.gamma !== 1.0) {
      gammaFuncs.forEach((fn) => fn.setAttribute('exponent', 1 / adjust.gamma));
      f += ' url(#an-gamma-filter)';
    }
    if (adjust.sharpen > 0) {
      convolve.setAttribute('kernelMatrix', ImageAdjust.sharpenKernel(adjust.sharpen).join(' '));
      f += ' url(#an-sharpen-filter)';
    }
    image.style.filter = f;
  }

  const percent = (v) => v + '%';
  const SLIDERS = { brightness: percent, contrast: percent, saturate: percent, sharpen: String, gamma: (v) => v.toFixed(1) };
  const readout = (key) => { $('val-' + key).textContent = SLIDERS[key](adjust[key]); };
  Object.keys(SLIDERS).forEach((key) => $(key).addEventListener('input', () => {
    adjust[key] = parseFloat($(key).value);
    readout(key);
    applyLive();
  }));
  function setAdjust(values) {
    Object.assign(adjust, values);
    Object.keys(SLIDERS).forEach((key) => { $(key).value = adjust[key]; readout(key); });
    applyLive();
  }
  $('reset-btn').addEventListener('click', () => setAdjust(NEUTRAL));

  // ---------- Filtri avanzati (elaborati dal servizio di analisi) ----------
  // Bilanciamento del bianco, riduzione rumore, CLAHE, equalizzazione e
  // contorni richiedono statistiche sull'intera immagine o algoritmi troppo
  // pesanti per il tempo reale: stesso servizio di "Migliora", stesso risultato
  // ovunque. Il risultato diventa la nuova base delle regolazioni dal vivo.
  const field = (name) => $(name);
  const CHECKS = ['wb', 'denoise', 'clahe', 'hist-eq', 'edge', 'desaturate'];
  const advancedStatus = $('advanced-status');
  EnhanceSteps.bindSliders(field, ['clahe-clip', 'clahe-grid', 'edge-low', 'edge-high', 'desaturate-amount'], $('advanced-values-reset-btn'));

  // Numero dell'ultima richiesta: una risposta che arriva dopo un'altra
  // richiesta, o dopo "Ripristina originale", è superata e va ignorata. Prima
  // una risposta lenta sovrascriveva l'originale appena ripristinato.
  let requestSeq = 0;
  // Filtri che formano la base attuale: per il riquadro dei dati tecnici delle
  // pubblicazioni (processing).
  let steps = [];
  const applyBtn = $('advanced-apply-btn');
  applyBtn.addEventListener('click', async () => {
    const chosen = EnhanceSteps.read(field);
    if (!chosen.length) {
      advancedStatus.textContent = 'Seleziona almeno un filtro.';
      return;
    }
    const prevSrc = image.src; // per l'annulla: può essere già il risultato di altri filtri
    const seq = ++requestSeq;
    applyBtn.disabled = true; // niente doppi invii
    advancedStatus.textContent = 'Elaborazione in corso...';
    try {
      const data = await apiRequest('api/enhance_capture.php', { capture_id: cfg.captureId, steps: chosen, preview: true });
      if (seq !== requestSeq) return; // superata da un'azione successiva
      image.src = data.url + '&_=' + Date.now();
      const prevSteps = steps;
      steps = chosen.map((s) => s.filter);
      advancedStatus.textContent = 'Filtri applicati: ora sono la nuova base per le regolazioni in tempo reale sopra.';
      pushUndo(() => {
        image.src = prevSrc;
        steps = prevSteps;
        advancedStatus.textContent = 'Filtri avanzati annullati.';
      });
    } catch (err) {
      if (seq === requestSeq) advancedStatus.textContent = 'Errore: ' + err.message;
    } finally {
      applyBtn.disabled = false;
    }
  });

  $('advanced-reset-btn').addEventListener('click', () => {
    requestSeq++; // invalida un'eventuale elaborazione ancora in corso
    const prev = { src: image.src, steps, adjust: { ...adjust }, checks: CHECKS.map((id) => $(id).checked) };
    image.src = cfg.imageUrl;
    steps = [];
    setAdjust(NEUTRAL);
    CHECKS.forEach((id) => { $(id).checked = false; });
    advancedStatus.textContent = 'Ripristinata la ripresa originale.';

    pushUndo(() => {
      image.src = prev.src;
      steps = prev.steps;
      setAdjust(prev.adjust);
      CHECKS.forEach((id, i) => { $(id).checked = prev.checks[i]; });
      advancedStatus.textContent = 'Ripristino annullato.';
    });
  });

  // ---------- Immagine finale ----------
  /**
   * Regolazioni correnti sui pixel di un canvas già disegnato: stesse formule e
   * stesso ordine dei filtri dell'anteprima, così il file è ciò che si vede.
   */
  function applyTo(ctx, w, h) {
    const imageData = ctx.getImageData(0, 0, w, h);
    ImageAdjust.apply(imageData.data, w, h, adjust);
    ctx.putImageData(imageData, 0, 0);
  }

  // Pixel della ripresa non quadrati a terra (vedi Capture::pixelAspect): la
  // vista la mostra con le proporzioni reali, il file resta nella sua griglia.
  // Annotazioni, misure, testi e sovrapposizione si disegnano quindi nello
  // spazio della vista e si riportano nella griglia del file: rivedendo la copia
  // salvata, mostrata anch'essa corretta, cerchi e scritte tornano giusti.
  const aspect = cfg.pixelAspect || 1;
  function inViewSpace(ctx, w, h, draw) {
    ctx.save();
    ctx.scale(1, aspect);
    draw(ctx, w, h / aspect);
    ctx.restore();
  }

  // Copia a pixel quadrati, per ciò che esce dalla piattaforma dal browser
  // (appunti, scaricamento): ciò che si pubblica lo corregge il server.
  function squarePixels(source) {
    if (aspect === 1) return source;
    const out = document.createElement('canvas');
    out.width = source.width;
    out.height = Math.max(1, Math.round(source.height / aspect));
    const ctx = out.getContext('2d');
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(source, 0, 0, out.width, out.height);
    return out;
  }

  const layerBox = $('include-overlay-layer');
  const withLayer = () => !!(layerBox && layerBox.checked);

  /** La copia di lavoro intera, a piena risoluzione. */
  function render() {
    const canvas = document.createElement('canvas');
    canvas.width = image.naturalWidth;
    canvas.height = image.naturalHeight;
    const ctx = canvas.getContext('2d');
    ctx.drawImage(image, 0, 0);
    applyTo(ctx, canvas.width, canvas.height);
    // La sovrapposizione va sopra, fuori dalle regolazioni: è un riferimento
    // esterno, non fa parte della ripresa e non va storto da luminosità ecc.
    inViewSpace(ctx, canvas.width, canvas.height, drawOverlay);
    // Annotazioni, misure e scala: SOLO se l'analista lo sceglie, mai per
    // default, per non far trapelare segni di lavoro senza accorgersene.
    if (withLayer()) inViewSpace(ctx, canvas.width, canvas.height, drawLayer);
    return canvas;
  }

  // ---------- Salva come nuova ripresa ----------
  const saveBtn = $('save-btn');
  saveBtn.addEventListener('click', () => {
    // Un doppio clic caricava due riprese identiche: il pulsante resta
    // disattivato finché il salvataggio non termina (o fallisce).
    if (saveBtn.disabled) return;
    saveBtn.disabled = true;
    const status = $('status');
    status.textContent = 'Rendering in corso...';
    render().toBlob(async (blob) => {
      if (!blob) { status.textContent = 'Errore: impossibile generare l\'immagine.'; saveBtn.disabled = false; return; }
      status.textContent = 'Salvataggio in corso...';
      const form = new FormData();
      form.append('study_id', cfg.studyId);
      form.append('image', blob, 'analisi_' + cfg.captureId + '.png');
      form.append('label', $('save-label').value || ('Analisi di ripresa #' + cfg.captureId));
      // Eredita la scala reale (metri/pixel) di questa ripresa: le dimensioni
      // in pixel sono le stesse, ma senza la sorgente la nuova non avrebbe
      // alcuna scala propria (vedi Capture::resolveMpp).
      form.append('source_capture_id', cfg.captureId);
      try {
        const res = await fetch('api/upload_capture.php', { method: 'POST', body: form });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        status.textContent = 'Salvata come nuova ripresa. Torno allo studio...';
        setTimeout(() => { window.location.href = 'study.php?id=' + cfg.studyId; }, 700);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
        saveBtn.disabled = false;
      }
    }, 'image/png');
  });

  applyLive();
  return {
    applyTo,
    inViewSpace,
    squarePixels,
    render,
    withLayer,
    /** Regolazioni e filtri di adesso, per il riquadro dei dati tecnici. */
    processing: () => ({ adjust: { ...adjust }, steps: steps.slice() }),
  };
}
