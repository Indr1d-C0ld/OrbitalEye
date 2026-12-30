/**
 * Annotazioni di un confronto: ogni vista ha le sue. Si disegnano trascinando,
 * si creano da una regione rilevata, si correggono e si eliminano dall'elenco.
 *
 * @param {number} deps.studyId
 * @param {function} deps.comparison fn(): confronto aperto, o null
 * @param {object} deps.stage riquadro del confronto (comparison-stage.js)
 * @return {{load: function, draw: function, create: function}}
 */
function setupComparisonAnnotations({ studyId, comparison, stage }) {
  const canvas = stage.canvas;
  const container = document.getElementById('annotation-list');
  let annotations = [];
  let loadError = null; // ultima lettura non riuscita

  const target = () => (comparison() ? 'cmp' + comparison().comparisonId + '_' + stage.view() : null);

  function refresh() {
    stage.redraw();
    renderList();
  }

  async function load() {
    const key = target();
    if (!key) return;
    let rows = [], error = null;
    try {
      rows = (await apiRequest(`api/annotations.php?study_id=${studyId}&target_image=${encodeURIComponent(key)}`)).annotations || [];
    } catch (err) {
      error = err;
    }
    // Cambiando vista in fretta, una risposta lenta per la vista precedente
    // mostrava le sue annotazioni su quella nuova.
    if (target() !== key) return;
    annotations = rows;
    loadError = error;
    refresh();
  }

  function draw(ctx) {
    annotations.forEach((a) => {
      const color = a.color || '#00fff2', { x, y, w, h } = a.coords;
      ctx.strokeStyle = ctx.fillStyle = ctx.shadowColor = color;
      ctx.lineWidth = 2;
      ctx.shadowBlur = 6;
      ctx.strokeRect(x * canvas.width, y * canvas.height, w * canvas.width, h * canvas.height);
      if (!a.label) return;
      ctx.font = '11px "Share Tech Mono", monospace';
      ctx.shadowBlur = 0;
      ctx.fillText(a.label, x * canvas.width + 3, y * canvas.height - 4);
    });
  }

  // Etichetta, note e colore sono testo libero riletto dal database: sempre
  // come TESTO, mai come HTML. Un colore non valido, assegnato così, il browser
  // lo ignora.
  function row(a) {
    const div = document.createElement('div');
    div.className = 'region-item';
    div.appendChild(document.createElement('span')).textContent = (a.label || 'senza etichetta') + (a.notes ? ' — ' + a.notes : '');
    const actions = div.appendChild(document.createElement('span'));
    actions.style.display = 'flex';
    actions.style.gap = '6px';
    const swatch = actions.appendChild(document.createElement('span'));
    swatch.textContent = '■';
    swatch.style.color = a.color || '';
    const button = (text, title, cls, onClick) => {
      const b = actions.appendChild(document.createElement('button'));
      b.type = 'button';
      b.className = 'btn btn-sm' + cls;
      b.textContent = text;
      b.title = title;
      b.addEventListener('click', () => onClick(a));
    };
    button('✎', 'Modifica etichetta e note', '', edit);
    button('✕', 'Elimina annotazione', ' btn-danger', remove);
    return div;
  }

  function renderList() {
    container.innerHTML = '';
    if (loadError) container.appendChild(notLoadedRow('Annotazioni non caricate', loadError, load));
    else if (!annotations.length) container.innerHTML = '<div class="hint">Nessuna annotazione su questa vista.</div>';
    container.append(...annotations.map(row));
  }

  /**
   * Chiede etichetta e note e salva un'annotazione sulla vista corrente.
   *
   * @param {string} question
   * @param {{x: number, y: number, w: number, h: number}} coords frazioni dell'immagine
   * @return {Promise<boolean>} salvata?
   */
  async function create(question, coords, color) {
    const label = prompt(question, '');
    if (label === null) return false;
    const notes = prompt('Note (opzionale):', '') || '';
    const key = target();
    const data = await saveOrRetry('Annotazione non salvata', () => apiRequest('api/annotations.php', {
      study_id: studyId,
      comparison_id: comparison().comparisonId,
      target_image: key,
      shape_type: 'rect',
      coords, color, label, notes,
    }));
    if (!data) return false;
    if (target() !== key) return true; // vista cambiata nel frattempo: è di quella di prima
    annotations.push({ id: data.id, coords, color, label, notes });
    refresh();
    return true;
  }

  async function edit(a) {
    const label = prompt('Etichetta annotazione:', a.label || '');
    if (label === null) return;
    const notes = prompt('Note (opzionale):', a.notes || '') ?? a.notes;
    if (!await saveOrRetry('Modifica non salvata', () => apiRequest('api/annotations.php', { id: a.id, label, notes }, 'PUT'))) return;
    Object.assign(a, { label, notes });
    refresh();
  }

  async function remove(a) {
    if (!confirm('Eliminare questa annotazione?')) return;
    try {
      await apiRequest('api/annotations.php?id=' + a.id, null, 'DELETE');
    } catch (err) {
      if (err.status !== 404) { alert('Annotazione non eliminata: ' + err.message); return; } // 404: non c'è già più
    }
    annotations = annotations.filter((x) => x !== a);
    refresh();
  }

  // ---------- Disegno ----------
  let from = null; // punto di partenza del trascinamento, in pixel della tela
  const rect = ([x, y]) => [Math.min(from[0], x), Math.min(from[1], y), Math.abs(x - from[0]), Math.abs(y - from[1])];

  function preview(point) {
    stage.redraw();
    const ctx = canvas.getContext('2d');
    ctx.strokeStyle = '#ffb020';
    ctx.lineWidth = 2;
    ctx.setLineDash([4, 3]);
    ctx.strokeRect(...rect(point));
    ctx.setLineDash([]);
  }

  async function finish([rawX, rawY]) {
    const [x, y, w, h] = rect([Math.max(0, Math.min(canvas.width, rawX)), Math.max(0, Math.min(canvas.height, rawY))]);
    from = null;
    // Soglia in pixel dello schermo: a 8× un velivolo occupa pochi pixel della tela.
    const big = Math.min(w, h) * stage.scale() >= 6;
    const coords = { x: x / canvas.width, y: y / canvas.height, w: w / canvas.width, h: h / canvas.height };
    if (!big || !await create('Etichetta annotazione (es. "Nuova struttura"):', coords, '#00fff2')) stage.redraw();
  }

  canvas.addEventListener('mousedown', (e) => { if (e.button === 0 && stage.annotating()) from = stage.toCanvas(e); });
  canvas.addEventListener('mousemove', (e) => { if (from) preview(stage.toCanvas(e)); });
  window.addEventListener('mouseup', (e) => { if (from) finish(stage.toCanvas(e)); });
  // Touch: un dito solo. Il pinch è dello zoom: prima il suo primo dito
  // lasciava un'annotazione da confermare.
  OrbitalGestures.onDrag(canvas, {
    enabled: stage.annotating,
    point: stage.toCanvas,
    start: (point) => { from = point; },
    move: preview,
    end: finish,
    cancel: () => { from = null; stage.redraw(); },
  });

  return { load, draw, create };
}
