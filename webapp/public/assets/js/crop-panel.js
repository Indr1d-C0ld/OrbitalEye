/**
 * Ritaglio della copia di lavoro (pagina di analisi): anteprima del frammento,
 * ricerca inversa per immagini, salvataggio come nuova ripresa, condivisione e
 * riscaricamento alla risoluzione nativa.
 *
 * @param {HTMLImageElement} deps.image copia di lavoro
 * @param {object} deps.cfg ORBITALEYE_ANALYZE
 * @param {object} deps.copy createWorkingCopy()
 * @param {function} deps.drawMarks fn(ctx, w, h): annotazioni e misure dell'intera ripresa
 * @param {function} deps.drawScale fn(ctx, w, h, nativePerPx): barra di scala su un frammento
 * @param {function} deps.isEsri
 */
function setupCropPanel({ image, cfg, copy, drawMarks, drawScale, isEsri }) {
  const $ = (id) => document.getElementById('an-crop-' + id);
  const preview = $('preview'), layerBox = $('include-overlay-layer');
  const withLayer = () => !!(layerBox && layerBox.checked);

  // Il ritaglio corrente: { canvas: frammento "pulito", rect: {sx,sy,sw,sh} in
  // pixel nativi, processing: regolazioni cotte dentro quando è stato fatto }.
  let crop = null;
  let previewUrl = null;

  const newCanvas = (w, h) => Object.assign(document.createElement('canvas'), { width: w, height: h });

  /** @param {object} rect rettangolo nei pixel dell'immagine (AnnotationShapes.nativeRect) */
  async function select(rect) {
    const { sx, sy, sw, sh } = rect;
    const canvas = newCanvas(sw, sh);
    const ctx = canvas.getContext('2d');
    // Dalla copia di lavoro così com'è mostrata: base del server e regolazioni
    // dal vivo cotte dentro, come copy.render() ma sul solo rettangolo.
    ctx.drawImage(image, sx, sy, sw, sh, 0, 0, sw, sh);
    copy.applyTo(ctx, sw, sh);
    crop = { canvas, rect, processing: { ...copy.processing(), overlay: false } };
    if (!await showPreview()) return;
    const aspect = cfg.pixelAspect || 1;
    preview.style.aspectRatio = aspect === 1 ? '' : String((sw * aspect) / sh);
    $('result').style.display = '';
    // Niente conferme "fantasma" per un frammento che non è più in anteprima.
    ['save-status', 'share-status'].forEach((id) => { if ($(id)) $(id).textContent = ''; });
  }

  // L'anteprima è il frammento che le azioni useranno davvero, livello compreso.
  async function showPreview() {
    const blob = await toBlob();
    if (!blob) return false;
    if (previewUrl) URL.revokeObjectURL(previewUrl);
    previewUrl = URL.createObjectURL(blob);
    preview.src = previewUrl;
    return true;
  }
  if (layerBox) layerBox.addEventListener('change', () => { if (crop) showPreview(); });

  // Il frammento, con annotazioni, misure e scala SOLO se la casella è spuntata.
  // Data, fonte e scheda non si disegnano qui: le aggiunge il server a ciò che
  // si pubblica (PublicationBuilder), così il frammento resta pulito per la
  // ricerca inversa e per il salvataggio.
  // square: a pixel quadrati, per copia e scaricamento; altrimenti nella griglia
  // della ripresa, come serve al server per salvarlo o pubblicarlo.
  function toBlob(square = false) {
    return new Promise((resolve) => {
      if (!crop) { resolve(null); return; }
      let out = crop.canvas;
      if (withLayer()) {
        const { sx, sy, sw, sh } = crop.rect;
        out = newCanvas(sw, sh);
        const ctx = out.getContext('2d');
        ctx.drawImage(crop.canvas, 0, 0);
        // Annotazioni e misure si ritagliano dal livello a piena risoluzione,
        // allineate per costruzione; la barra di scala no: sull'immagine intera
        // sta in basso a sinistra, e nel frammento compariva solo se il ritaglio
        // includeva proprio quell'angolo.
        const layer = newCanvas(image.naturalWidth, image.naturalHeight);
        copy.inViewSpace(layer.getContext('2d'), layer.width, layer.height, drawMarks);
        ctx.drawImage(layer, sx, sy, sw, sh, 0, 0, sw, sh);
        copy.inViewSpace(ctx, sw, sh, (c, w, h) => drawScale(c, w, h, 1));
      }
      (square ? copy.squarePixels(out) : out).toBlob(resolve, 'image/png');
    });
  }

  // Rettangolo del ritaglio in frazioni dell'immagine: il server ne ricava
  // l'area geografica esatta del frammento.
  const area = () => ({
    x: crop.rect.sx / image.naturalWidth, y: crop.rect.sy / image.naturalHeight,
    w: crop.rect.sw / image.naturalWidth, h: crop.rect.sh / image.naturalHeight,
  });
  const appendArea = (form) => Object.entries(area()).forEach(([k, v]) => form.append('crop_' + k, v));
  const fileName = () => 'ritaglio_ripresa' + cfg.captureId + '.png';

  // ---------- Ricerca inversa per immagini ----------
  $('download-btn').addEventListener('click', async () => {
    const blob = await toBlob(true);
    if (!blob) return;
    const url = URL.createObjectURL(blob);
    const a = document.createElement('a');
    a.href = url;
    a.download = 'frammento_ripresa' + cfg.captureId + '.png';
    document.body.appendChild(a);
    a.click();
    a.remove();
    URL.revokeObjectURL(url);
  });

  // Negli appunti, così su Google Lens basta Ctrl+V. L'API esiste solo in un
  // contesto sicuro (HTTPS o localhost): altrimenti resta "Scarica frammento".
  $('copy-btn').addEventListener('click', async () => {
    const status = $('copy-status');
    if (!crop) return;
    if (!window.isSecureContext || !navigator.clipboard || !navigator.clipboard.write || typeof ClipboardItem === 'undefined') {
      status.textContent = 'Copia negli appunti non disponibile in questo browser/connessione (serve HTTPS): usa "Scarica frammento".';
      return;
    }
    try {
      const blob = await toBlob(true);
      if (!blob) { status.textContent = 'Errore: impossibile generare l\'immagine.'; return; }
      await navigator.clipboard.write([new ClipboardItem({ 'image/png': blob })]);
      status.textContent = 'Copiato. Ora vai su Google Lens e premi Ctrl+V.';
    } catch (err) {
      status.textContent = 'Copia non riuscita (' + err.message + '): usa "Scarica frammento".';
    }
  });

  // Si apre solo la pagina: incollare il frammento resta un gesto manuale
  // dell'analista, importante con riprese potenzialmente sensibili. Lens è
  // l'unico motore di ricerca per immagini (il più efficace dopo l'uso reale);
  // gli altri sono assistenti a cui chiedere un'interpretazione.
  const DESTINATIONS = {
    lens: 'https://lens.google.com/',
    gemini: 'https://gemini.google.com/app',
    claude: 'https://claude.ai/new',
    chatgpt: 'https://chatgpt.com/',
    deepseek: 'https://chat.deepseek.com/',
  };
  Object.entries(DESTINATIONS).forEach(([id, url]) => $('open-' + id).addEventListener('click', () => window.open(url, '_blank')));

  // ---------- Dettaglio alla risoluzione nativa (vedi DetailFetcher) ----------
  const detailBtn = $('detail-btn');
  if (detailBtn) {
    detailBtn.addEventListener('click', async () => {
      if (detailBtn.disabled || !crop) return;
      const status = $('save-status');
      const metres = (v) => String(v).replace('.', ',');
      detailBtn.disabled = true;
      try {
        const result = await runJob('detail', { capture_id: cfg.captureId, crop: area(), label: 'Dettaglio di un\'area' }, status);
        status.textContent = '';
        const a = document.createElement('a');
        a.href = 'analyze_capture.php?id=' + encodeURIComponent(result.capture_id);
        a.textContent = 'Apri il dettaglio scaricato';
        status.append('Scaricato a ' + metres(result.meters_per_pixel) + ' m/pixel'
          + (result.limited ? ' (la nativa è ' + metres(result.native_meters_per_pixel)
            + ' m: area troppo grande per scaricarla tutta a quella risoluzione)' : '') + '. ', a);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      } finally {
        detailBtn.disabled = false;
      }
    });
  }

  // ---------- Salva come nuova ripresa ----------
  const saveBtn = $('save-btn');
  saveBtn.addEventListener('click', async () => {
    if (saveBtn.disabled || !crop) return; // evita salvataggi duplicati su doppio clic o tocco
    const status = $('save-status');
    saveBtn.disabled = true;
    status.textContent = 'Salvataggio in corso...';
    try {
      const blob = await toBlob();
      if (!blob) throw new Error('impossibile generare l\'immagine');
      const form = new FormData();
      form.append('study_id', cfg.studyId);
      form.append('image', blob, fileName());
      form.append('label', $('save-label').value || ('Ritaglio di ripresa #' + cfg.captureId));
      // Il ritaglio è estratto 1:1: eredita la scala reale della sorgente e,
      // con l'area, le sue coordinate. Senza, la vista di analisi ricadeva sul
      // riquadro dello studio, sbagliato di molto (vedi Capture::resolveMpp).
      form.append('source_capture_id', cfg.captureId);
      appendArea(form);
      const res = await fetch('api/upload_capture.php', { method: 'POST', body: form });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Errore');
      status.innerHTML = 'Ritaglio salvato come nuova ripresa. <a href="study.php?id=' + cfg.studyId + '">Vai allo studio →</a>';
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    } finally {
      saveBtn.disabled = false;
    }
  });

  // ---------- Condividi ----------
  // Non serve averlo salvato prima: sono due azioni indipendenti.
  setupShareBlock({
    prefix: 'an-crop',
    subject: () => ({ kind: 'capture', ref_id: cfg.captureId, study_id: cfg.studyId }),
    missing: () => (crop ? '' : 'Seleziona prima un ritaglio.'),
    isEsri,
    async content(form) {
      const { rect, processing } = crop, layer = withLayer();
      appendArea(form);
      const blob = await toBlob();
      if (!blob) throw new Error('impossibile generare l\'immagine');
      form.append('image', blob, fileName());
      form.append('natural_width', rect.sw); // per la barra di scala
      form.append('processing', JSON.stringify({ ...processing, layer }));
    },
  });

  return { select };
}
