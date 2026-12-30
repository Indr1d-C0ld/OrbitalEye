/**
 * Scaricamento di riprese dai moduli Copernicus, Esri e fonte personale: stessa
 * logica per tutti, ciascuno con la propria area e i propri campi.
 *
 * I passaggi Sentinel (sentinel-passes.js), le versioni storiche di Esri
 * (wayback-versions.js) e le pianificazioni (schedule-panel.js) usano la stessa
 * area e lo stesso scaricamento.
 */
function setupImageryFetch() {
  const LABELS = { sentinelhub: 'Scaricamento Sentinel-2', sentinel1: 'Scaricamento Sentinel-1', esri: 'Scaricamento Esri', tiles: 'Scaricamento da fonte personale' };

  /** Studio, fonte e area di un modulo. */
  function areaPayload(form) {
    // Coordinate in qualunque formato → gradi decimali (map-picker.js); un
    // errore resta visibile sotto i campi, e il server rifiuta l'area.
    normalizeAreaFields(form);
    const fd = new FormData(form);
    const payload = {
      study_id: parseInt(fd.get('study_id'), 10),
      source: form.dataset.source,
      bbox: [fd.get('min_lon'), fd.get('min_lat'), fd.get('max_lon'), fd.get('max_lat')],
    };
    // Assente o 0: nessuna area aggiuntiva scaricata, nessun ritaglio.
    const rotation = parseFloat(fd.get('rotation'));
    if (rotation) payload.rotation = rotation;
    return payload;
  }

  /** Il periodo di Copernicus o lo zoom e la data della fonte personale: solo i campi che il modulo ha. */
  function formChoice(form) {
    const fd = new FormData(form);
    const names = ['date_from', 'date_to', 'max_cloud_coverage'].concat(fd.has('tile_source_id') ? ['tile_source_id', 'zoom', 'capture_date'] : []);
    return Object.fromEntries(names.filter((n) => fd.has(n)).map((n) => [n, fd.get(n)]));
  }

  /**
   * Scarica una ripresa: dal periodo del modulo (passaggio migliore / immagine
   * attuale) o, con `chosen`, un passaggio o una versione storica precisi.
   */
  async function download(form, chosen = null) {
    const status = form.querySelector('.fetch-status');
    // Dura diversi secondi: un secondo clic (o Invio) ne avviava un altro, con
    // una ripresa duplicata e quota spesa.
    if (form.dataset.busy === '1') return;
    const buttons = Array.from(form.querySelectorAll('button[type="submit"], .pass-dl-btn, .wayback-dl-btn'));
    const busy = (on) => {
      form.dataset.busy = on ? '1' : '';
      buttons.forEach((b) => (b.disabled = on));
    };
    busy(true);
    status.textContent = 'Richiesta al servizio di analisi in corso (può richiedere qualche secondo)...';
    const payload = { ...areaPayload(form), ...(chosen || formChoice(form)) };
    payload.label = (LABELS[payload.source] || 'Scaricamento') + (payload.wayback_release ? ' (archivio)' : '');
    try {
      // Lavoro in background: la pagina mostra l'avanzamento (vedi Job.php).
      await runJob('fetch', payload, status);
      if (!reloadWhenFree(status, 'Ripresa scaricata.')) busy(false);
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
      busy(false);
    }
  }

  document.querySelectorAll('.fetch-form').forEach((form) => {
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      download(form);
    });
    const deps = { form, area: () => areaPayload(form), download: (chosen) => download(form, chosen) };
    if (form.id === 'sentinelhub-form') setupSentinelPasses(deps);
    if (form.id === 'esri-form') setupWaybackVersions(deps);
    setupSchedulePanel(deps);
  });
  setupTileEstimate();
}
