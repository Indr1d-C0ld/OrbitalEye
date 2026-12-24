/** Pagina "Rapporti" (report.php): elenco e modifica di un rapporto. */
document.addEventListener('DOMContentLoaded', () => {
  const CFG = window.REPORT;
  const { api, busy } = PAGE;
  const $ = (s) => document.querySelector(s);
  const status = $('#report-status');

  // ==================== Elenco ====================
  if (!CFG.id) {
    $('#report-create').addEventListener('click', (e) => busy(e.target, status, 'Preparazione…', async () => {
      window.location.href = 'report.php?id=' + (await api('api/reports.php', { action: 'create', study_id: CFG.studyId })).id;
    }));
    document.querySelectorAll('[data-remove]').forEach((b) => b.addEventListener('click', () => {
      if (!window.confirm(`Eliminare il rapporto "${b.dataset.title}" e tutte le sue edizioni emesse?`)) return;
      busy(b, status, '', async () => { await api('api/reports.php', { id: +b.dataset.remove }, 'DELETE'); window.location.reload(); });
    }));
    return;
  }

  // ==================== Un rapporto ====================
  const form = $('#report-form'), box = $('#judgments'), add = $('#judgment-add');
  let dirty = false, revision = 0, writing = null;
  // Copia di ciò che non è salvato, in questa scheda del browser: se la sessione
  // scade o la pagina si chiude per sbaglio, il testo si può riprendere.
  const KEY = `oe-report-${CFG.id}`;
  const store = {
    get: () => { try { return JSON.parse(sessionStorage.getItem(KEY)); } catch (e) { return null; } },
    set: (v) => { try { sessionStorage.setItem(KEY, JSON.stringify(v)); } catch (e) { /* spazio finito o vietato: si salva solo sul server */ } },
    clear: () => { clearTimeout(writing); try { sessionStorage.removeItem(KEY); } catch (e) { /* idem */ } },
  };
  const touched = () => {
    dirty = true;
    revision++;
    status.classList.remove('text-danger');
    status.textContent = 'Modifiche non salvate.';
    clearTimeout(writing);
    writing = setTimeout(() => store.set(content()), 400);
  };

  function renumber() {
    [...box.children].forEach((j, i) => { j.querySelector('.judgment-n').textContent = i + 1; });
    add.style.display = box.children.length >= CFG.max ? 'none' : '';
  }
  function judgment(j) {
    const el = $('#judgment-template').content.firstElementChild.cloneNode(true);
    el.querySelectorAll('[data-k]').forEach((f, i) => {
      if (j) f.value = j[f.dataset.k];
      f.id = `j-${Date.now()}-${box.children.length}-${i}`;
      f.closest('.field').querySelector('label').htmlFor = f.id;
    });
    el.querySelector('[data-drop]').addEventListener('click', () => {
      if ([...el.querySelectorAll('textarea')].some((t) => t.value.trim()) && !window.confirm('Togliere questo giudizio?')) return;
      el.remove();
      renumber();
      touched();
    });
    box.appendChild(el);
    renumber();
    return el;
  }
  CFG.judgments.forEach(judgment);
  if (!CFG.judgments.length) judgment();
  add.addEventListener('click', () => judgment().querySelector('textarea').focus());

  const all = (name) => [...form.querySelectorAll(`[name="${name}"]:checked`)].map((c) => c.value);
  function content() {
    const p = { action: 'save', id: CFG.id };
    ['title', 'tlp', 'area', 'from', 'to', 'author', 'reference', 'question', 'summary', 'gaps', 'outlook'].forEach((k) => { p[k] = form.elements[k].value; });
    p.judgments = [...box.children].map((j) => Object.fromEntries([...j.querySelectorAll('[data-k]')].map((f) => [f.dataset.k, f.value])));
    p.captures = all('captures').map(Number);
    p.comparisons = all('comparisons').map(Number);
    p.sections = all('sections');
    p.ratings = Object.fromEntries([...form.querySelectorAll('[data-rating]')].map((s) => [s.dataset.rating, s.value]));
    p.coordinates = form.elements.coordinates.checked;
    return p;
  }
  /** Rimette nel modulo una copia fatta da content(). */
  function restore(p) {
    [...form.elements].forEach((f) => {
      if (!f.name) return;
      if (f.name === 'coordinates') f.checked = !!p.coordinates;
      else if (f.type === 'checkbox') f.checked = (p[f.name] || []).map(String).includes(f.value);
      else if (typeof p[f.name] === 'string') f.value = p[f.name];
    });
    form.querySelectorAll('[data-rating]').forEach((s) => { if (p.ratings[s.dataset.rating]) s.value = p.ratings[s.dataset.rating]; });
    box.textContent = '';
    p.judgments.forEach(judgment);
    renumber();
    touched();
  }
  async function save() {
    const mine = revision;
    try {
      await api('api/reports.php', content());
    } catch (e) {
      // 401: sessione scaduta; 403: accesso rifatto in un'altra scheda.
      if (e.status === 401 || e.status === 403) {
        store.set(content());
        dirty = false; // ricaricare è proprio ciò che serve: senza chiedere conferma
        e.message += ' Il testo resta in questa scheda: dopo l\'accesso potrai riprenderlo da qui.';
      }
      throw e;
    }
    // Ciò che si è scritto durante il salvataggio non è ancora salvato.
    if (mine === revision) { dirty = false; store.clear(); status.textContent = 'Salvato.'; }
  }
  const draft = store.get();
  if (draft && draft.id === CFG.id) {
    status.textContent = 'In questa scheda c\'è del testo non salvato. ';
    status.append(PAGE.button('Riprendilo', () => restore(draft)), ' ', PAGE.button('Lascialo perdere', () => { store.clear(); status.textContent = ''; }));
  }
  // Mentre si scrive la pagina non chiede niente al server, e la sessione scadrebbe.
  setInterval(() => { fetch('api/jobs.php?study_id=' + CFG.studyId).catch(() => {}); }, 4 * 60000);
  const buttons = [form.querySelector('[type="submit"]'), $('#report-issue')];

  form.addEventListener('input', touched);
  form.addEventListener('submit', (e) => { e.preventDefault(); busy(buttons, status, 'Salvataggio…', save); });
  window.addEventListener('beforeunload', (e) => { if (dirty) e.preventDefault(); });

  // L'anteprima mostra ciò che è salvato: prima si salva, poi si apre. La
  // scheda si apre subito, dentro il clic, o il browser la bloccherebbe.
  $('#report-preview').addEventListener('click', (e) => {
    if (!dirty) return;
    e.preventDefault();
    const win = window.open('', '_blank');
    busy(buttons, status, 'Salvataggio…', async () => { await save(); if (win) win.location = e.target.href; }).then(() => { if (win && status.textContent.startsWith('Errore')) win.close(); });
  });

  $('#report-issue').addEventListener('click', () => {
    if (!window.confirm('Emettere questa edizione? Ne resta una copia che non cambia più, con l\'impronta nel registro di custodia.')) return;
    form.inert = true; // ciò che si scrive adesso non finirebbe nell'edizione
    busy(buttons, status, 'Emissione…', async () => {
      await save();
      status.textContent = 'Emissione…'; // con molte immagini dura qualche secondo
      const r = await api('api/reports.php', { action: 'issue', id: CFG.id });
      status.textContent = `Edizione ${r.issue.number} emessa.`;
      window.location.reload();
    }).finally(() => { form.inert = false; });
  });
});
