/**
 * Rilevamento automatico nella pagina di analisi: avvio, elenco degli oggetti
 * con misure e tipi compatibili, verifica dell'analista, salvataggio come
 * annotazioni. Il disegno sulla ripresa è in annotation-layer.js.
 *
 * @param {object} deps.cfg ORBITALEYE_ANALYZE
 * @param {object} deps.view ciò che si disegna, tenuto aggiornato qui: { objects, selected, marks, shown }
 * @param {function} deps.redraw
 * @param {object[]} deps.annotations quelle della ripresa (sempre lo stesso vettore)
 * @param {function} deps.annotate fn({ coords, color, label, notes }): crea un poligono, promessa
 * @param {function} deps.annotated da richiamare dopo averne creati
 * @param {function} deps.defaultColor colore scelto per le annotazioni
 * @param {Promise} deps.ready la pagina è pronta (common.js caricato)
 * @return {?{ markMissed: function }} null se la pagina non ha il pannello
 */
function setupDetectionPanel({ cfg, view, redraw, annotations, annotate, annotated, defaultColor, ready }) {
  const $ = (id) => document.getElementById('an-' + id);
  const btn = $('detect-btn');
  if (!btn) return null;
  const { esc, metres } = OrbitalText;
  const status = $('detect-status'), summary = $('detect-summary'), list = $('detect-list');
  const confIn = $('detect-conf'), annotateAll = $('detect-annotate-all');
  const completeIn = $('review-complete'), manualBox = $('review-manual');
  const CLASSES = cfg.reviewClasses || {};
  const TYPES = cfg.reviewTypes || {}; // tipi ammessi per classe (DetectionReview::typesFor)

  const chosen = {}; // n → nome del tipo scelto fra i compatibili
  let reviews = [];
  let detection = null;
  let editing = null; // n dell'oggetto in correzione

  confIn.addEventListener('input', () => { $('detect-conf-out').textContent = String(confIn.value).replace('.', ','); });
  $('detect-show').addEventListener('change', (e) => { view.shown = e.target.checked; redraw(); });

  // ---------- Classi e tipi ----------
  const options = (names) => names.map((t) => `<option value="${esc(t)}">`).join('');
  const typesListId = (c) => 'an-types-' + String(c).replace(/[^a-z0-9]+/gi, '-');
  const typesList = $('aircraft-types');
  if (typesList) {
    typesList.innerHTML = options(cfg.aircraftTypes || []);
    typesList.insertAdjacentHTML('afterend', Object.entries(TYPES).map(([c, names]) => `<datalist id="${typesListId(c)}">${options(names)}</datalist>`).join(''));
  }
  // Per le classi senza tabella dei tipi il campo è disattivato.
  function bindTypeInput(select, input) {
    const update = () => {
      const has = !!TYPES[select.value];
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
  const reviewClass = (d) => (CLASSES[d.class] ? d.class : 'other');
  const classOptions = (selected) => Object.entries(CLASSES)
    .map(([k, v]) => `<option value="${esc(k)}"${k === selected ? ' selected' : ''}>${esc(v)}</option>`).join('');

  // ---------- Verifiche ----------
  const reviewRequest = (payload) => apiRequest('api/detection_reviews.php', payload);
  async function saveReview(payload) {
    try {
      reviews = (await reviewRequest({ action: 'save', capture_id: cfg.captureId, ...payload })).reviews || [];
      editing = null;
      // Un tipo confermato è un nuovo riferimento della libreria visiva: i
      // suggerimenti degli altri oggetti possono cambiare.
      const fresh = await loadDetection().catch(() => ({}));
      render(fresh.detection || detection);
    } catch (err) {
      status.textContent = 'Verifica non salvata: ' + err.message;
    }
  }
  async function deleteReview(id) {
    try {
      reviews = (await reviewRequest({ action: 'delete', id })).reviews || [];
      render(detection);
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    }
  }
  completeIn.addEventListener('change', async () => {
    const unjudged = view.objects.length - Object.keys(DetectionReviews.match(view.objects, reviews)).length;
    if (completeIn.checked && unjudged > 0
      && !confirm(`${unjudged} oggett${unjudged === 1 ? 'o' : 'i'} non ancora giudicat${unjudged === 1 ? 'o' : 'i'}: con la verifica completa ${unjudged === 1 ? 'conta come falso' : 'contano come falsi'}. Continuare?`)) {
      completeIn.checked = false;
      return;
    }
    try {
      completeIn.checked = !!(await reviewRequest({ action: 'complete', capture_id: cfg.captureId, complete: completeIn.checked })).complete;
      render(detection);
    } catch (err) {
      completeIn.checked = !completeIn.checked;
      status.textContent = 'Errore: ' + err.message;
    }
  });

  // Oggetto non trovato dal rilevamento, da un'annotazione (rettangolo o poligono).
  function markMissed(a, container) {
    const polygon = a.shape_type === 'polygon' ? (a.coords.points || [])
      : [[a.coords.x, a.coords.y], [a.coords.x + a.coords.w, a.coords.y], [a.coords.x + a.coords.w, a.coords.y + a.coords.h], [a.coords.x, a.coords.y + a.coords.h]];
    if (polygon.length < 3) return;
    container.querySelectorAll('.missed-form').forEach((f) => f.remove());
    const form = document.createElement('div');
    form.className = 'missed-form tag-row';
    form.style.marginTop = '6px';
    form.style.flexBasis = '100%';
    form.innerHTML = `<select class="mf-class">${classOptions('plane')}</select>
      <input class="mf-type" placeholder="tipo (facoltativo)" style="max-width:200px;">
      <button type="button" class="btn btn-sm btn-primary mf-save">Aggiungi come oggetto non rilevato</button>`;
    const select = form.querySelector('.mf-class'), type = form.querySelector('.mf-type');
    bindTypeInput(select, type);
    form.querySelector('.mf-save').addEventListener('click', () => saveReview({
      verdict: 'confirmed', source: 'manual', polygon, class: select.value, type_name: type.value.trim(),
    }));
    container.appendChild(form);
  }

  // ---------- Celle dell'elenco ----------
  function reviewLabel(r) {
    if (r.verdict === 'rejected') return '<span class="badge badge-magenta">✗ falso</span>';
    return `<span class="badge badge-green">✓ ${esc(CLASSES[r.class] || r.class)}${r.type_name ? ' · ' + esc(r.type_name) : ''}</span>`;
  }

  // Dalla sagoma o dallo scafo: misure vere; altrimenti i lati del riquadro,
  // che includono margine e ombra.
  function measuresHtml(d) {
    const { silhouette: sil, hull, vehicle_size: vehicle, size_m: box } = d;
    let html = '—';
    if (sil && sil.quality === 'ok') {
      html = `${metres(sil.span_m)} × ${metres(sil.length_m)} <span class="hint" title="Apertura × lunghezza misurate sulla sagoma (contorno sulla ripresa), con l'ombra tolta">sagoma</span>`;
    } else if (hull && ['ok', 'media'].includes(hull.quality) && hull.length_m) {
      html = `${metres(hull.length_m)} × ${hull.quality === 'ok' ? '' : '≈'}${metres(hull.beam_m)} <span class="hint" title="Lunghezza × larghezza dello scafo, separato dall'acqua${hull.quality === 'media' ? '. Larghezza indicativa: ' + esc(hull.reason || '') + '; le classi si cercano per lunghezza' : ''}">scafo</span>`;
    } else if (box) {
      html = `${metres(box[0])} × ${metres(box[1])} <span class="hint" title="Lati del riquadro del rilevamento: includono margine e ombra${d.class === 'plane' ? ", e non dicono quale sia l'apertura" : ''}${sil && sil.reason ? '. Sagoma non usata: ' + esc(sil.reason) : ''}${hull && hull.reason ? '. Scafo non misurato: ' + esc(hull.reason) : ''}">riquadro</span>`;
    }
    return html + (vehicle ? `<div class="hint" title="Classe di lunghezza dal riquadro (circa ${metres(vehicle.length_m)} m): a questa risoluzione il tipo esatto di un veicolo non si riconosce">${esc(vehicle.key)}: ${esc(vehicle.label)}</div>` : '');
  }

  const typeButton = (d, name, title, text) =>
    `<button type="button" class="btn btn-sm det-cand-btn${chosen[d.n] === name ? ' btn-primary' : ''}" data-n="${d.n}" data-name="${esc(name)}" title="${title}. Clic per usarlo come etichetta.">${text}</button>`;
  const percent = (v) => Math.round(v * 100) + '%';

  // Tipi compatibili per misure; ★ su quello che è anche il più simile per aspetto.
  function candidatesHtml(d) {
    const candidates = (d.candidates || []).slice(0, 3), visual = d.visual || [];
    // ★ solo se il più simile stacca chiaramente il secondo tipo
    // (VisualLibrary::CLEAR_MARGIN): le somiglianze assolute sono tutte alte.
    const top = visual.length && visual[0].clear ? visual[0].type : null;
    if (candidates.length) {
      return candidates.map((c) => typeButton(d, c.name,
        `${esc(((c.maker || '') + ' ' + c.name).trim())} — compatibilità ${percent(c.compatibility)}${c.note ? ' (' + esc(c.note) + ')' : ''}${c.name === top ? '. È anche il più simile nella libreria visiva' : ''}`,
        `${c.name === top ? '★ ' : ''}${esc(c.name)} ${percent(c.compatibility)}`)).join(' ');
    }
    if (['plane', 'helicopter'].includes(d.class) && d.size_m) return '<span class="hint">nessuno in tabella</span>';
    return d.class === 'ship' && d.id_from ? '<span class="hint">nessuna classe in tabella</span>' : '';
  }

  // Libreria visiva (VisualLibrary): i tipi dei velivoli già identificati più simili.
  function visualHtml(d) {
    const visual = d.visual || [];
    if (!visual.length) return '';
    return `<div class="hint" style="margin-top:4px;" title="Libreria visiva: i velivoli che hai già identificato più simili a questo, per aspetto e non per misure. Propone solo tipi già identificati almeno una volta: un tipo mai identificato non può comparire. Le percentuali sono tutte alte anche fra tipi diversi: conta il distacco fra il primo e il secondo; sotto i 5 punti il suggerimento è incerto.">👁 simile a, fra i tipi già identificati${visual[0].clear ? '' : ' (incerto)'}: ${visual.map((v) => typeButton(d, v.type,
      `Velivolo identificato più simile di questo tipo: ${esc(v.label)} (${esc(v.study)}${v.date ? ', ' + esc(v.date.split('-').reverse().join('/')) : ''}). Somiglianza dell'immagine, non delle misure`,
      `${esc(v.type)} ${percent(v.similarity)}`)).join(' ')}</div>`;
  }

  // Classificatore MAR20 (TypeClassifier): i tipi più probabili fra i 20
  // militari di MAR20, per aspetto. ★ solo se il primo è molto probabile e le
  // misure sono vicine a quelle del tipo: un aereo di un tipo che MAR20 non
  // conosce riceve comunque uno dei 20.
  function mar20Html(d) {
    const g = d.type_guess;
    if (!g || !g.types || !g.types.length) return '';
    const fits = (t) => (t.compatibility === null || t.compatibility === undefined ? 'misure incompatibili' : 'compatibilità delle misure ' + percent(t.compatibility));
    return `<div class="hint" style="margin-top:4px;" title="Classificatore addestrato su MAR20 (Yu, Cheng et al. 2022, licenza CC BY-NC 4.0): conosce 20 tipi militari, soprattutto statunitensi e russi (C-130, C-17, C-5, KC-135, KC-10, E-3, E-8, P-3, B-1, B-52, F-15, F-16, F-22, F/A-18, Su-24, Su-34, Su-35, Tu-22M, Tu-95, Tu-160), con le loro varianti (C-130J, F-15E, Super Hornet, RC-135, Su-27/30). Un aereo di un altro tipo (A400M, A330, Eurofighter…) riceve comunque uno di questi: per questo la ★ compare solo se il primo tipo è molto probabile e le misure sono compatibili. È un indizio, non un verdetto.">🛩 MAR20${g.reliable ? '' : ' (' + esc(g.reason || 'indizio debole') + ')'}: ${g.types.map((t, k) => typeButton(d, t.type,
      `Probabilità secondo il classificatore MAR20, ${fits(t)}`,
      `${k === 0 && g.reliable ? '★ ' : ''}${esc(t.type)} ${percent(t.p)}`)).join(' ')}</div>`;
  }

  function reviewHtml(d, i, r) {
    if (r) return `${reviewLabel(r)} <button type="button" class="btn btn-sm rv-del" data-id="${r.id}" title="Annulla la verifica">↺</button>`;
    return `<button type="button" class="btn btn-sm rv-ok" data-i="${i}" title="Conferma: oggetto giusto${['plane', 'helicopter'].includes(d.class) ? ' (con il tipo scelto fra i compatibili, se c\'è)' : ''}">✓</button>
             <button type="button" class="btn btn-sm rv-no" data-i="${i}" title="Falso: qui non c'è questo oggetto">✗</button>
             <button type="button" class="btn btn-sm rv-edit" data-i="${i}" title="Correggi classe o tipo">✎</button>`;
  }

  const editRowHtml = (d, i) => `<tr class="rv-edit-row"><td></td><td colspan="6"><div class="tag-row"><select class="rv-class">${classOptions(reviewClass(d))}</select>
              <input class="rv-type" placeholder="tipo (facoltativo)" value="${esc(chosen[d.n] || '')}" style="max-width:220px;">
              <button type="button" class="btn btn-sm btn-primary rv-save" data-i="${i}">Salva verifica</button>
              <button type="button" class="btn btn-sm rv-cancel">Annulla</button></div></td></tr>`;

  const rowHtml = (d, i, r) => `<tr data-i="${i}" class="det-row" style="cursor:pointer;"><td>${d.n}</td><td>${esc(d.label)}</td><td>${percent(d.confidence)}</td>
          <td>${measuresHtml(d)}</td><td>${candidatesHtml(d)}${visualHtml(d)}${mar20Html(d)}</td>
          <td><button type="button" class="btn btn-sm det-annotate-btn" data-i="${i}" title="Salva questo oggetto come annotazione (poligono)">🏷</button></td>
          <td style="white-space:nowrap;">${reviewHtml(d, i, r)}</td></tr>${editing === d.n ? editRowHtml(d, i) : ''}`;

  // ---------- Elenco ----------
  function renderManual(matched) {
    const used = new Set(Object.values(matched));
    const manual = reviews.filter((r, j) => !used.has(j));
    manualBox.innerHTML = manual.length
      ? '<div class="hint">Verifiche senza un rilevamento corrispondente (oggetti aggiunti a mano o non più trovati):</div>'
        + manual.map((r) => `<div class="tag-row" style="margin-top:4px;">${reviewLabel(r)} <span class="hint">${r.source === 'manual' ? 'aggiunto a mano' : 'non più rilevato'}</span>
          <button type="button" class="btn btn-sm rv-del" data-id="${r.id}" title="Elimina questa verifica">↺</button></div>`).join('')
      : '';
    manualBox.querySelectorAll('.rv-del').forEach((b) => b.addEventListener('click', () => deleteReview(+b.dataset.id)));
  }

  function render(det) {
    detection = det;
    const objects = (det && det.result && det.result.objects) || [];
    const matched = DetectionReviews.match(objects, reviews);
    view.objects = objects;
    view.selected = -1;
    view.marks = {};
    Object.entries(matched).forEach(([i, j]) => { view.marks[i] = reviews[j].verdict === 'rejected' ? '✗' : '✓'; });
    redraw();
    $('review-box').style.display = det ? '' : 'none';
    if (!det) { summary.innerHTML = ''; list.innerHTML = ''; annotateAll.style.display = 'none'; return; }
    renderManual(matched);
    const counts = Object.entries(DetectionReviews.counts(objects, reviews, matched, completeIn.checked, CLASSES)).sort((a, b) => b[1] - a[1]);
    summary.innerHTML = counts.length
      ? counts.map(([k, v]) => `<span class="badge badge-cyan">${esc(k)}: ${v}</span>`).join(' ')
      : '<span class="hint">Nessun oggetto sopra la soglia di confidenza.</span>';
    const when = det.created_at ? new Date(det.created_at.replace(' ', 'T') + 'Z').toLocaleString('it-IT') : '';
    status.textContent = 'Rilevamento del ' + when + ' · confidenza ≥ ' + String(det.confidence).replace('.', ',')
      + (det.small_objects ? ' · oggetti piccoli' : '') + (det.result.mpp ? '' : ' · scala non nota: niente misure né tipi');
    const relevant = objects.filter((d) => ['plane', 'helicopter', 'ship'].includes(d.class));
    annotateAll.style.display = relevant.length ? '' : 'none';
    annotateAll.onclick = () => saveAsAnnotations(relevant);
    list.innerHTML = objects.length ? '<div class="table-responsive pass-table"><table><thead><tr><th>#</th><th>Oggetto</th><th>Conf.</th><th>Misure (m)</th><th>Tipi compatibili</th><th></th><th>Verifica</th></tr></thead><tbody>'
      + objects.map((d, i) => rowHtml(d, i, matched[i] !== undefined ? reviews[matched[i]] : null)).join('') + '</tbody></table></div>' : '';
    bindList(objects);
  }

  function bindList(objects) {
    // I pulsanti stanno dentro righe che, al clic, evidenziano l'oggetto.
    const on = (selector, fn) => list.querySelectorAll(selector).forEach((b) => b.addEventListener('click', (e) => {
      e.stopPropagation();
      fn(objects[+b.dataset.i], b);
    }));
    on('.rv-ok', (d) => saveReview({ verdict: 'confirmed', class: reviewClass(d), type_name: chosen[d.n] || '', polygon: d.polygon }));
    on('.rv-no', (d) => saveReview({ verdict: 'rejected', polygon: d.polygon }));
    on('.rv-edit', (d) => { editing = d.n; render(detection); });
    on('.rv-save', (d, b) => {
      const row = b.closest('tr');
      saveReview({ verdict: 'confirmed', class: row.querySelector('.rv-class').value, type_name: row.querySelector('.rv-type').value.trim(), polygon: d.polygon });
    });
    on('.rv-cancel', () => { editing = null; render(detection); });
    on('.rv-del', (d, b) => deleteReview(+b.dataset.id));
    on('.det-cand-btn', (d, b) => {
      const n = +b.dataset.n;
      chosen[n] = chosen[n] === b.dataset.name ? undefined : b.dataset.name;
      render(detection);
    });
    on('.det-annotate-btn', (d) => saveAsAnnotations([d]));
    on('.rv-edit-row', () => {});
    list.querySelectorAll('.rv-edit-row').forEach((row) => bindTypeInput(row.querySelector('.rv-class'), row.querySelector('.rv-type')));
    const rows = list.querySelectorAll('.det-row');
    rows.forEach((row) => row.addEventListener('click', () => {
      view.selected = +row.dataset.i === view.selected ? -1 : +row.dataset.i;
      rows.forEach((r) => r.classList.toggle('active', +r.dataset.i === view.selected));
      redraw();
    }));
  }

  // ---------- Oggetti come annotazioni ----------
  // Già salvato? Stesso poligono di un'annotazione esistente: un secondo clic
  // (o "salva tutti" dopo un salvataggio singolo) non deve creare doppioni, che
  // gonfierebbero i tipi contati nello storico dell'area.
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
      try {
        await annotate({
          // Copia: l'annotazione si modifica trascinandone i vertici, il
          // riquadro rilevato no.
          coords: { points: d.polygon.map((p) => p.slice()) },
          color: AnnotationLayer.DETECTION_COLORS[d.class] || defaultColor(),
          label: chosen[d.n] ? chosen[d.n] + '?' : d.label,
          notes: 'Rilevamento automatico #' + d.n + ', confidenza ' + percent(d.confidence)
            + (d.size_m ? ', riquadro ' + metres(d.size_m[0]) + ' × ' + metres(d.size_m[1]) + ' m' : ''),
        });
        ok++;
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
        break;
      }
    }
    saving = false;
    annotateAll.disabled = false;
    annotated();
    if (ok || skipped) {
      status.textContent = (ok === 0 ? 'Nessuna nuova annotazione.' : ok === 1 ? 'Annotazione creata.' : ok + ' annotazioni create.')
        + (skipped ? ' ' + (skipped === 1 ? 'Una era già salvata' : skipped + ' erano già salvate') + ', saltate.' : '');
    }
  }

  // ---------- Avvio, in background e con avanzamento (vedi Job.php) ----------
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
    const small = $('detect-small').checked;
    status.textContent = 'Rilevamento in corso sul server' + (small ? ' (oggetti piccoli: può richiedere un paio di minuti)' : ' (da qualche secondo a un minuto)') + '…';
    const model = $('detect-model') ? $('detect-model').value : 's';
    follow(() => runJob('detect', { capture_id: cfg.captureId, confidence: parseFloat(confIn.value), small_objects: small, model, label: 'Rilevamento' }, status), small);
  });
  // Riaprendo la pagina si ritrova il rilevamento di questa ripresa ancora in
  // corso: prima sembrava mai partito, e lo si rilanciava.
  async function resume() {
    const { jobs } = await apiRequest('api/jobs.php?study_id=' + encodeURIComponent(cfg.studyId));
    const job = (jobs || []).find((j) => j.type === 'detect' && j.params && Number(j.params.capture_id) === Number(cfg.captureId));
    if (job && !btn.disabled) follow(() => waitJob(job, status), false);
  }

  // Stesso limite del server (Detection::MAX_MPP): il modello è addestrato su
  // immagini fra ~0,1 e ~1 m/pixel.
  if (cfg.detectMpp && cfg.detectMpp > 2) {
    btn.disabled = true;
    status.textContent = 'Risoluzione troppo bassa per il rilevamento (' + metres(cfg.detectMpp)
      + ' m/pixel): serve una ripresa più dettagliata, fino a 2 m/pixel.';
  }

  const loadDetection = () => apiRequest('api/detect.php?capture_id=' + encodeURIComponent(cfg.captureId));
  Promise.all([
    loadDetection(),
    apiRequest('api/detection_reviews.php?capture_id=' + encodeURIComponent(cfg.captureId)).catch(() => ({})),
  ]).then(([data, saved]) => {
    reviews = saved.reviews || [];
    completeIn.checked = !!saved.complete;
    if (data.detection) render(data.detection);
  }).catch(() => {}).then(() => ready).then(resume).catch(() => {});

  return { markMissed };
}
