/**
 * Pannello "Migliora" dello studio: filtri su una sola ripresa, senza confronto,
 * con l'anteprima prima/dopo e il salvataggio come nuova ripresa.
 *
 * @param {function} deps.applyAspect fn(img, id ripresa): proporzioni reali (study.js)
 * @return {{open: function}} open(id ripresa, indirizzo dell'immagine, etichetta)
 */
function setupEnhancePanel({ applyAspect }) {
  const $ = (sel) => document.querySelector(sel);
  const panel = $('#enhance-panel');

  let currentCaptureId = null;
  let currentOriginalUrl = null;
  let lastPreviewPath = null;
  let lastSteps = null;
  // Numero dell'ultima richiesta di anteprima: una risposta lenta per una
  // ripresa (o per parametri) precedente non deve sovrascrivere quella
  // corrente — prima "Salva" poteva creare "Enhanced: Y" con i pixel di X.
  let enhanceSeq = 0;

  function open(captureId, imgUrl, label) {
    enhanceSeq++;
    currentCaptureId = captureId;
    currentOriginalUrl = imgUrl;
    lastPreviewPath = null;
    $('#enhance-target-label').textContent = label || ('ripresa #' + captureId);
    $('#enhance-preview-row').style.display = 'none';
    $('#enhance-status').textContent = '';
    panel.style.display = '';
    panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  $('#enhance-close-btn').addEventListener('click', () => {
    panel.style.display = 'none';
  });

  const field = (name) => $('#eh-' + name);
  EnhanceSteps.bindSliders(field, ['clahe-clip', 'clahe-grid', 'edge-low', 'edge-high', 'gamma', 'sharpen-amount', 'desaturate-amount'], $('#eh-values-reset-btn'));

  $('#enhance-apply-btn').addEventListener('click', async () => {
    if (!currentCaptureId) return;
    const status = $('#enhance-status');
    const steps = EnhanceSteps.read(field);
    if (!steps.length) {
      status.textContent = 'Seleziona almeno un filtro.';
      return;
    }
    status.textContent = 'Elaborazione in corso...';
    const seq = ++enhanceSeq;
    const applyBtn = $('#enhance-apply-btn');
    applyBtn.disabled = true;
    try {
      const res = await fetch('api/enhance_capture.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ capture_id: currentCaptureId, steps, preview: true }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Errore');
      if (seq !== enhanceSeq) return; // risposta superata
      lastPreviewPath = data.relative_path;
      lastSteps = steps;
      $('#enhance-save-btn').disabled = false;
      ['#enhance-img-before', '#enhance-img-after'].forEach((sel) => applyAspect($(sel), currentCaptureId));
      $('#enhance-img-before').src = currentOriginalUrl;
      $('#enhance-img-after').src = data.url + '&_=' + Date.now(); // evita cache su rielaborazioni successive
      $('#enhance-preview-row').style.display = '';
      status.textContent = 'Anteprima generata. Se ti convince, salvala come nuova ripresa.';
    } catch (err) {
      if (seq === enhanceSeq) status.textContent = 'Errore: ' + err.message;
    } finally {
      applyBtn.disabled = false;
    }
  });

  // Resta spento dopo il salvataggio: la stessa anteprima si salva una volta.
  $('#enhance-save-btn').addEventListener('click', async (e) => {
    if (!lastPreviewPath) return;
    const status = $('#enhance-status');
    e.target.disabled = true;
    status.textContent = 'Salvataggio in corso...';
    try {
      const res = await fetch('api/save_enhanced_capture.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          source_capture_id: currentCaptureId,
          relative_path: lastPreviewPath,
          label: $('#enhance-save-label').value,
          steps: lastSteps,
        }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Errore');
      reloadWhenFree(status, 'Salvata come nuova ripresa.', 500);
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
      e.target.disabled = false;
    }
  });

  return { open };
}
