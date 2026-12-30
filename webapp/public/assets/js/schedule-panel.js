/**
 * Scaricamento automatico pianificato (ScheduledDownload.php,
 * cli/run_scheduled_downloads.php): attiva il controllo periodico con l'area
 * del modulo ed elenca le pianificazioni già attive per la sua fonte.
 *
 * @param {HTMLFormElement} deps.form
 * @param {function} deps.area fn(): studio, fonte e area del modulo
 */
function setupSchedulePanel({ form, area }) {
  const panel = form.querySelector('.schedule-panel');
  if (!panel) return;
  const { esc } = OrbitalText;
  const toggle = panel.querySelector('.schedule-toggle');
  const saveBtn = panel.querySelector('.schedule-save-btn');
  const status = panel.querySelector('.schedule-status');
  const listEl = panel.querySelector('.schedule-list');
  const NAMES = { sentinelhub: 'Sentinel-2', sentinel1: 'Sentinel-1', esri: 'Esri' };
  const RESULTS = { new: '✓ nuova ripresa', duplicate: '= scartata (duplicato)', no_new: '= niente di nuovo', pending: '… aggiornamento da confermare', error: '✕ errore' };
  // La sezione Copernicus cambia fonte (Sentinel-2 / Sentinel-1): letta al
  // momento dell'uso, non fissata qui.
  const source = () => form.dataset.source;
  const send = (body) => apiRequest('api/schedule_download.php', body);

  function showFields(on) {
    panel.querySelectorAll('.schedule-fields').forEach((el) => (el.style.display = on ? '' : 'none'));
    saveBtn.style.display = on ? '' : 'none';
  }
  toggle.addEventListener('change', () => showFields(toggle.checked));
  form.addEventListener('sourcechange', load);

  function render(schedules) {
    const mine = schedules.filter((s) => s.source === source());
    listEl.innerHTML = '';
    if (!mine.length) return;
    listEl.innerHTML = '<div class="hint" style="margin-bottom:6px;">Pianificazioni ' + esc(NAMES[source()] || source()) + ' per quest\'area:</div>' + mine.map((s) => {
      const lastRun = s.last_run_at ? new Date(s.last_run_at.replace(' ', 'T') + 'Z').toLocaleString('it-IT') : 'mai eseguita';
      return `<div class="hint" style="display:flex; justify-content:space-between; align-items:center; gap:8px; padding:6px 0; border-bottom:1px solid var(--line);">
        <span>Ogni ${s.interval_days} giorni · ultimo controllo: ${lastRun} (${RESULTS[s.last_result] || 'in attesa del primo controllo'})${s.is_active ? '' : ' · <b>disattivata</b>'}</span>
        <span style="display:flex; gap:4px;">
          <button type="button" class="btn btn-sm sched-toggle-btn" data-id="${s.id}">${s.is_active ? 'Sospendi' : 'Riattiva'}</button>
          <button type="button" class="btn btn-sm btn-danger sched-delete-btn" data-id="${s.id}">Elimina</button>
        </span>
      </div>`;
    }).join('');
    const act = async (action, btn) => {
      try { await send({ action, id: parseInt(btn.dataset.id, 10) }); } catch (err) { status.textContent = 'Errore: ' + err.message; }
      load();
    };
    listEl.querySelectorAll('.sched-toggle-btn').forEach((btn) => btn.addEventListener('click', () => act('toggle', btn)));
    listEl.querySelectorAll('.sched-delete-btn').forEach((btn) => btn.addEventListener('click', () => {
      if (confirm('Eliminare questa pianificazione? Le riprese già scaricate restano, solo il controllo automatico si ferma.')) act('delete', btn);
    }));
  }

  async function load() {
    try {
      const data = await apiRequest('api/schedule_download.php?study_id=' + encodeURIComponent(form.querySelector('[name=study_id]').value));
      render(data.schedules || []);
    } catch (e) { /* pannello secondario: un errore qui non deve interrompere il resto della pagina */ }
  }
  load();

  /** Numero intero di un campo, o il predefinito (campo assente, vuoto o zero). */
  const whole = (selector, fallback) => parseInt((panel.querySelector(selector) || {}).value, 10) || fallback;

  function newSchedule() {
    const threshold = parseFloat((panel.querySelector('.schedule-threshold') || {}).value);
    const schedule = {
      action: 'create',
      ...area(),
      interval_days: whole('.schedule-interval-value', 1) * whole('.schedule-interval-unit', 1),
      // 0 è un valore valido ("tieni ogni ripresa, anche identica"). Le
      // pianificazioni Copernicus non la usano (ogni passaggio nuovo si tiene).
      duplicate_threshold: (Number.isFinite(threshold) ? threshold : 0.5) / 100,
    };
    if (source() !== 'esri') schedule.date_window_days = whole('.schedule-window-days', 30);
    if (source() === 'sentinelhub') schedule.max_cloud_coverage = form.elements.max_cloud_coverage.value;
    return schedule;
  }

  saveBtn.addEventListener('click', async () => {
    // Un doppio clic creava due pianificazioni, ognuna col proprio primo
    // scaricamento di base.
    if (saveBtn.disabled) return;
    const schedule = newSchedule();
    status.textContent = 'Attivo la pianificazione e scarico la prima ripresa di base (può richiedere qualche secondo)...';
    saveBtn.disabled = true;
    try {
      const { warning } = await send(schedule);
      status.textContent = warning || 'Pianificazione attiva.';
      toggle.checked = false;
      showFields(false);
      load();
      if (!warning) reloadWhenFree(status, 'Pianificazione attiva.', 600);
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    } finally {
      saveBtn.disabled = false;
    }
  });
}
