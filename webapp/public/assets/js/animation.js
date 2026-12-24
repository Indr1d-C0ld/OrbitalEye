/** Pagina "Animazioni" (animation.php). */
document.addEventListener('DOMContentLoaded', () => {
  const studyId = window.ANIMATION.studyId;
  const form = document.getElementById('animation-form'), status = document.getElementById('animation-status');
  const { api, busy } = PAGE;
  const submit = form.querySelector('[type="submit"]');
  const checked = (name) => [...form.querySelectorAll(`[name="${name}"]:checked`)].map((c) => +c.value);

  // Da dove parte ciascun archivio, e un periodo che ha senso con la cadenza scelta.
  const START = { landsat: '1984-01-01', sentinel2: '2016-01-01' };
  let chosen = false; // la data scritta a mano non si tocca, finché l'archivio ci arriva
  function period() {
    const source = form.source.value;
    if (!START[source]) return;
    const monthly = form.every.value === 'month';
    const twoYears = new Date(Date.now() - 2 * 365 * 86400000).toISOString().slice(0, 10);
    form.from.min = form.to.min = START[source];
    if (chosen && form.from.value >= START[source]) return;
    form.from.value = monthly ? twoYears : START[source];
  }
  function sync() {
    const archive = form.source.value !== 'captures';
    form.querySelectorAll('[data-for]').forEach((e) => {
      const on = (e.dataset.for === 'archive') === archive;
      e.style.display = on ? '' : 'none';
      // Un campo nascosto con un valore non valido bloccherebbe l'invio senza dirlo.
      e.querySelectorAll('input, select').forEach((f) => { f.disabled = !on; });
    });
  }
  function count() {
    const n = checked('captures').length;
    document.getElementById('nf-count').textContent = n === 1 ? 'una scelta' : `${n} scelte`;
  }
  form.source.addEventListener('change', () => { sync(); period(); });
  form.every.addEventListener('change', period);
  form.from.addEventListener('input', () => { chosen = true; });
  form.addEventListener('change', count);
  sync();
  period();
  count();

  // Ricaricando si perderebbe ciò che intanto si prepara per l'animazione dopo.
  let preparing = false;
  form.addEventListener('input', () => { preparing = true; });
  const show = (r) => { window.location.href = `animation.php?id=${studyId}#animation-${r.animation_id}`; window.location.reload(); };
  const done = (r) => {
    if (!preparing) { show(r); return; }
    status.textContent = 'Animazione pronta. ';
    status.appendChild(PAGE.button('Mostra', () => show(r)));
  };

  form.addEventListener('submit', (e) => {
    e.preventDefault();
    const f = form.elements, archive = f.source.value !== 'captures';
    const params = {
      study_id: studyId, source: f.source.value, area: f.area.value, margin_m: +f.margin_m.value, seconds: +f.seconds.value, side: +f.side.value, title: f.title.value,
      fade: f.fade.checked, label: 'Animazione',
      ...(archive ? { every: f.every.value, from: f.from.value, to: f.to.value, months: checked('months') } : { capture_ids: checked('captures'), steady: f.steady.checked }),
    };
    if (archive && (!params.from || !params.to)) { status.textContent = 'Indica il periodo.'; return; }
    if (!archive && params.capture_ids.length < 2) { status.textContent = 'Scegli almeno due riprese.'; return; }
    preparing = false;
    busy(submit, status, '', async () => done(await runJob('animation', params, status)));
  });

  // Riaprendo la pagina si ritrova il lavoro ancora in corso.
  fetch('api/jobs.php?study_id=' + studyId).then((r) => r.json()).then((d) => {
    const job = (d.jobs || []).find((j) => j.type === 'animation');
    if (job) busy(submit, status, '', async () => done(await waitJob(job, status)));
  }).catch(() => {});

  document.querySelectorAll('[data-rename]').forEach((b) => b.addEventListener('click', () => {
    const title = window.prompt('Titolo dell\'animazione', b.dataset.title);
    if (title === null || !title.trim()) return;
    busy(b, status, '', async () => { await api('api/animations.php', { id: +b.dataset.rename, title }); window.location.reload(); });
  }));
  document.querySelectorAll('[data-remove]').forEach((b) => b.addEventListener('click', () => {
    if (!window.confirm(`Eliminare l'animazione "${b.dataset.title}"?`)) return;
    busy(b, status, '', async () => { await api('api/animations.php', { id: +b.dataset.remove }, 'DELETE'); window.location.reload(); });
  }));
});
