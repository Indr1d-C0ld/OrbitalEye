/**
 * Configurazione ed esecuzione di un confronto (ComparisonRunner.php): soglie,
 * preset di sensibilità, filtri prima dell'analisi.
 *
 * @param {number} deps.studyId
 * @param {object} deps.state stato della pagina (study.js): riprese scelte, modo di allineamento e punti di controllo
 * @param {function} deps.onResult fn(risultato): confronto riuscito, con captureAId e captureBId
 */
function setupCompareForm({ studyId, state, onResult }) {
  const $ = (id) => document.getElementById(id);
  const runBtn = $('run-compare-btn');
  if (!runBtn) return;
  const status = $('compare-status');
  const value = (name) => $('opt-' + name).value;
  const checked = (name) => $('opt-' + name).checked;

  // Cursori: nome del controllo → scritta col valore.
  const SENSITIVITY = { threshold: 'threshold', minarea: 'minarea', morph: 'morph' };
  const FILTERS = { gamma: 'gamma', 'sharpen-amount': 'sharpen', 'desaturate-amount': 'desaturate', 'clahe-clip': 'clahe-clip', 'clahe-grid': 'clahe-grid' };
  const FILTER_DEFAULTS = { gamma: '1.0', 'sharpen-amount': '1.0', 'desaturate-amount': '1.0', 'clahe-clip': '2.0', 'clahe-grid': '8' };
  const outputs = { ...SENSITIVITY, alpha: 'alpha', ...FILTERS };
  const set = (name, v) => {
    $('opt-' + name).value = v;
    $('val-' + outputs[name]).textContent = v;
  };
  Object.keys(outputs).forEach((name) => $('opt-' + name).addEventListener('input', () => set(name, value(name))));

  // Solo i filtri: le soglie di sensibilità hanno i loro preset.
  $('opt-values-reset-btn').addEventListener('click', () => Object.entries(FILTER_DEFAULTS).forEach(([name, v]) => set(name, v)));
  document.querySelectorAll('.sensitivity-preset').forEach((btn) => btn.addEventListener('click', () => {
    Object.keys(SENSITIVITY).forEach((name) => set(name, btn.dataset[name]));
    $('opt-otsu').checked = false;
  }));

  const filters = () => ({
    white_balance: checked('wb'),
    denoise: checked('denoise'),
    denoise_method: value('denoise-method'),
    denoise_strength: value('denoise-strength'),
    clahe: checked('clahe'),
    clahe_clip: value('clahe-clip'),
    clahe_grid: value('clahe-grid'),
    hist_eq: checked('hist-eq'),
    gamma_enabled: checked('gamma-enabled'),
    gamma: value('gamma'),
    sharpen: checked('sharpen'),
    sharpen_amount: value('sharpen-amount'),
    desaturate: checked('desaturate'),
    desaturate_amount: value('desaturate-amount'),
  });

  runBtn.addEventListener('click', async () => {
    if (!state.selectedA || !state.selectedB) return;
    if (state.alignMode === 'manual' && state.manualControlPoints.length < 3) {
      status.textContent = 'Servono almeno 3 punti di controllo salvati per usare l\'allineamento manuale su questa coppia di riprese.';
      return;
    }
    runBtn.disabled = true;
    status.textContent = 'Elaborazione in corso: allineamento, calcolo differenze, filtri...';
    const payload = {
      label: 'Confronto',
      study_id: studyId,
      capture_a_id: state.selectedA,
      capture_b_id: state.selectedB,
      align: checked('align'),
      align_mode: state.alignMode,
      diff_method: value('diff-method'),
      threshold: value('threshold'),
      use_otsu: checked('otsu'),
      morph_kernel: value('morph'),
      open_iterations: 1,
      close_iterations: 2,
      min_blob_area: value('minarea'),
      objects: checked('objects'),
      zone_id: $('opt-zone') && value('zone') ? +value('zone') : null, // lo studio può non avere zone
      mask_clouds: checked('mask-clouds'),
      overlay_alpha: value('alpha'),
      title: $('result-title').value,
      enhance: filters(),
    };
    try {
      const { comparison_id: comparisonId, ...result } = await runJob('compare', payload, status);
      status.textContent = 'Completato.';
      // Gli id con cui è stata FATTA la richiesta, non la selezione attuale:
      // cambiando riprese nel frattempo, il risultato non deve passare alla
      // nuova coppia.
      onResult({ ...result, comparisonId, captureAId: payload.capture_a_id, captureBId: payload.capture_b_id });
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    } finally {
      runBtn.disabled = false;
    }
  });
}
