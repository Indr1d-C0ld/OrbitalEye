/**
 * Riaprendo la pagina si ritrovano i lavori dello studio ancora in corso
 * (scaricamenti, confronti, rilevamenti avviati prima, vedi Job.php): il loro
 * avanzamento e, alla fine, un invito ad aggiornare la pagina per vederne il
 * frutto.
 *
 * @param {number} deps.studyId
 * @param {HTMLElement} deps.before il riquadro compare prima di questo elemento
 */
async function setupRunningJobs({ studyId, before }) {
  let jobs = [];
  try {
    jobs = (await apiRequest('api/jobs.php?study_id=' + encodeURIComponent(studyId))).jobs || [];
  } catch (e) { return; }
  if (!jobs.length || !before) return;

  const box = document.createElement('div');
  box.className = 'jobs-box';
  box.innerHTML = '<strong>⏳ Lavori in corso</strong>';
  before.parentNode.insertBefore(box, before);
  await Promise.all(jobs.map(async (job) => {
    const row = box.appendChild(document.createElement('div'));
    row.className = 'hint';
    row.appendChild(document.createElement('span')).textContent = (job.label || job.type) + ': ';
    const status = row.appendChild(document.createElement('span'));
    try {
      await waitJob(job, status);
      status.textContent = 'completato.';
    } catch (err) {
      status.textContent = 'non riuscito — ' + err.message;
    }
  }));
  const btn = box.appendChild(document.createElement('button'));
  btn.type = 'button';
  btn.className = 'btn btn-sm';
  btn.style.marginTop = '6px';
  btn.textContent = '↻ Aggiorna la pagina';
  btn.addEventListener('click', () => window.location.reload());
}
