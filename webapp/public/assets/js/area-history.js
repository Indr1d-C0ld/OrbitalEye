/**
 * Storico dell'area (AreaHistory.php): quanti oggetti ha ogni ripresa dello
 * studio, nell'area intera o in una zona di conteggio (StudyZone.php).
 *
 * In node (test): module.exports = AreaHistory.
 */
const AreaHistory = (() => {
  // Serie del grafico: classi, nome e colore.
  const SERIES = {
    velivoli: [['plane', 'aerei', '#ff4fd8'], ['helicopter', 'elicotteri', '#ffb020']],
    navi: [['ship', 'navi', '#4fc3ff']],
    veicoli: [['large vehicle', 'veicoli grandi', '#9be15d'], ['small vehicle', 'veicoli piccoli', '#c8c8c8']],
  };

  /** Conteggi di una ripresa nell'area intera (zoneId vuoto) o in una zona, e quanto la ripresa la copre. */
  function countsOf(row, zoneId) {
    if (!zoneId || !row.counts) return { counts: row.counts, coverage: 'full' };
    return (row.zones && row.zones[zoneId]) || { counts: null, coverage: 'nogeo' };
  }

  /** Tipi identificati: "P-8 Poseidon ×2, C-130". */
  const types = (counts) => Object.entries(counts || {}).map(([type, n]) => (n > 1 ? `${type} ×${n}` : type)).join(', ');

  /** Istogramma nel tempo, per data reale dell'immagine. @return {string} HTML */
  function chart(rows, zoneId, series) {
    const points = rows.map((r) => ({ date: r.date, ...countsOf(r, zoneId) })).filter((p) => p.counts && p.date);
    if (!points.length) return '<div class="hint">Il grafico compare quando almeno una ripresa con data nota ha un rilevamento automatico.</div>';

    const { esc } = OrbitalText;
    const W = 700, H = 170, L = 34, R = 10, T = 12, B = 28;
    const bars = SERIES[series];
    const time = (day) => Date.parse(day + 'T00:00:00Z');
    const start = Math.min(...points.map((p) => time(p.date))), end = Math.max(...points.map((p) => time(p.date)));
    const span = Math.max(end - start, 30 * 86400000);
    const x = (t) => (points.length === 1 ? L + (W - L - R) / 2 : L + ((t - start) / span) * (W - L - R));
    const top = Math.max(1, ...points.map((p) => Math.max(...bars.map(([k]) => p.counts[k] || 0))));
    const y = (v) => H - B - (v / top) * (H - T - B);

    let svg = `<svg viewBox="0 0 ${W} ${H}" style="width:100%; max-width:${W}px; height:auto;" role="img" aria-label="${esc(series)} rilevati nel tempo">`;
    svg += `<line x1="${L}" y1="${H - B}" x2="${W - R}" y2="${H - B}" stroke="var(--line-bright)"/>`;
    [0, Math.ceil(top / 2), top].forEach((v) => {
      svg += `<text x="${L - 6}" y="${y(v) + 3}" fill="var(--text-muted)" font-size="10" text-anchor="end">${v}</text>`
        + `<line x1="${L}" y1="${y(v)}" x2="${W - R}" y2="${y(v)}" stroke="var(--line)" stroke-dasharray="2 3"/>`;
    });
    points.forEach((p) => {
      const partial = p.coverage === 'partial', width = 10 / bars.length;
      bars.forEach(([k, label, color], j) => {
        const v = p.counts[k] || 0;
        svg += `<rect x="${x(time(p.date)) - 5 + j * width}" y="${y(v)}" width="${width}" height="${y(0) - y(v)}" fill="${color}"${partial ? ' fill-opacity="0.45"' : ''}><title>${esc(p.date)}: ${v} ${label}${partial ? ' (zona coperta solo in parte)' : ''}</title></rect>`;
      });
    });
    new Set(points.map((p) => p.date.slice(0, 4))).forEach((year) => {
      svg += `<text x="${x(Math.max(start, time(year + '-01-01')))}" y="${H - 10}" fill="var(--text-muted)" font-size="10" text-anchor="middle">${year}</text>`;
    });
    return svg + '</svg><div class="hint">' + bars.map(([, label, color]) => `<span style="color:${color};">■</span> ${label}`).join(' &nbsp; ')
      + ' — per data reale dell\'immagine' + (zoneId ? ', nella zona scelta (barre chiare: ripresa che copre la zona solo in parte)' : '') + '</div>';
  }

  return { SERIES, countsOf, types, chart };
})();

/** Pannello dello storico: zona, serie, tabella, grafico e rilevamento sulle riprese che non l'hanno. */
function setupAreaHistory({ studyId }) {
  const $ = (id) => document.getElementById('area-history-' + id);
  if (!$('panel')) return;
  const { esc, comma, date } = OrbitalText;
  const tableEl = $('table'), status = $('status'), detectAllBtn = $('detect-all');
  let rows = [], classes = {}, zones = [], zoneId = '', series = 'velivoli';
  const zoneBar = document.createElement('div');
  zoneBar.className = 'tag-row';
  zoneBar.style.margin = '6px 0';
  tableEl.parentNode.insertBefore(zoneBar, tableEl);

  const renderChart = () => { $('chart').innerHTML = AreaHistory.chart(rows, zoneId, series); };
  function render() {
    renderZoneBar();
    renderTable();
    renderChart();
  }

  function renderZoneBar() {
    const option = (value, text, chosen) => `<option value="${value}"${chosen ? ' selected' : ''}>${esc(text)}</option>`;
    zoneBar.innerHTML = `<label class="hint" for="area-history-series">Grafico:</label>
      <select id="area-history-series">${Object.keys(AreaHistory.SERIES).map((k) => option(k, k, k === series)).join('')}</select> `
      + (zones.length
        ? `<label class="hint" for="area-history-zone">Conteggi per:</label>
          <select id="area-history-zone"><option value="">tutta l'area di ogni ripresa</option>${zones.map((z) => option(z.id, 'zona: ' + z.name, String(z.id) === zoneId)).join('')}</select>
          ${zoneId ? '<button type="button" class="btn btn-sm btn-danger" id="area-history-zone-del" title="Elimina questa zona di conteggio">✕ zona</button>' : ''}`
        : '<span class="hint">Per contare gli oggetti in una parte dell\'area (un piazzale, una banchina, un deposito), disegna un rettangolo o un poligono su una ripresa e usa ▦ nell\'elenco delle annotazioni.</span>');
    $('series').addEventListener('change', (e) => { series = e.target.value; renderChart(); });
    if ($('zone')) $('zone').addEventListener('change', (e) => { zoneId = e.target.value; render(); });
    if ($('zone-del')) $('zone-del').addEventListener('click', removeZone);
  }

  async function removeZone() {
    const zone = zones.find((z) => String(z.id) === zoneId);
    if (!zone || !window.confirm('Eliminare la zona di conteggio "' + zone.name + '"? Le annotazioni restano.')) return;
    try {
      await apiRequest('api/zones.php', { id: zone.id }, 'DELETE');
    } catch (err) {
      status.textContent = 'Zona non eliminata: ' + err.message;
      return;
    }
    zoneId = '';
    await load();
  }

  function rowHtml(r, keys) {
    const { counts, coverage } = AreaHistory.countsOf(r, zoneId);
    const partial = coverage === 'partial' ? ' <span class="hint" title="La ripresa copre solo una parte della zona: conteggio parziale">*</span>' : '';
    const why = !r.counts ? (r.detectable ? 'non ancora rilevato' : r.mpp == null ? 'risoluzione non nota' : 'risoluzione insufficiente (' + comma(r.mpp) + ' m/pixel)')
      : coverage === 'none' ? 'la ripresa non copre la zona' : 'ripresa senza coordinate: zona non applicabile';
    const cells = counts ? keys.map((k) => `<td>${counts[k]}${partial}</td>`).join('') : `<td colspan="${keys.length}" class="hint">${why}</td>`;
    const action = r.detectable
      ? `<button type="button" class="btn btn-sm hist-detect-btn" data-id="${r.capture_id}" title="${r.counts ? 'Ripeti il rilevamento' : 'Esegui il rilevamento automatico'}">${r.counts ? '↻' : '🎯'}</button>`
      : '';
    return `<tr><td>${esc(date(r.date))}</td>
      <td><a href="analyze_capture.php?id=${r.capture_id}" title="Apri nella vista di analisi">${esc(r.label)}</a> <span class="hint">${esc(r.source)}</span>${r.verification ? ` <span class="badge badge-green" title="I conteggi tengono conto delle tue verifiche">✓ ${esc(r.verification)}</span>` : ''}</td>
      ${cells}<td>${esc(AreaHistory.types(r.types)) || '<span class="hint">—</span>'}</td><td>${action}</td></tr>`;
  }

  const missing = () => rows.filter((r) => r.detectable && !r.counts);

  function renderTable() {
    if (!rows.length) { tableEl.innerHTML = '<div class="empty-state">Nessuna ripresa in questo studio.</div>'; return; }
    const keys = Object.keys(classes);
    tableEl.innerHTML = '<div class="table-responsive"><table><thead><tr><th>Immagine del</th><th>Ripresa</th>'
      + keys.map((k) => `<th>${esc(classes[k])}</th>`).join('') + '<th>Tipi identificati</th><th></th></tr></thead><tbody>'
      + rows.map((r) => rowHtml(r, keys)).join('') + '</tbody></table></div>';
    tableEl.querySelectorAll('.hist-detect-btn').forEach((b) => b.addEventListener('click', async () => {
      b.disabled = true;
      status.textContent = 'Rilevamento in corso…';
      const err = await detect(+b.dataset.id, status);
      status.textContent = err ? 'Errore: ' + err : 'Fatto.';
      await load();
    }));
    detectAllBtn.style.display = missing().length ? '' : 'none';
    detectAllBtn.textContent = '🎯 Rileva sulle riprese mancanti (' + missing().length + ')';
  }

  /** @return {Promise<string|null>} messaggio d'errore, o null */
  async function detect(captureId, statusEl) {
    try {
      await runJob('detect', { capture_id: captureId, confidence: 0.25, label: 'Rilevamento' }, statusEl);
      return null;
    } catch (e) {
      return e.message;
    }
  }

  async function load() {
    try {
      const data = await apiRequest('api/area_history.php?study_id=' + encodeURIComponent(studyId));
      rows = data.rows || [];
      classes = data.classes || {};
      zones = data.zones || [];
      if (!zones.some((z) => String(z.id) === zoneId)) zoneId = '';
      render();
    } catch (e) {
      tableEl.innerHTML = '<div class="hint">Storico non disponibile: ' + esc(e.message) + '</div>';
    }
  }

  detectAllBtn.addEventListener('click', async () => {
    const todo = missing();
    if (!todo.length || detectAllBtn.disabled) return;
    detectAllBtn.disabled = true;
    let errors = 0;
    for (let i = 0; i < todo.length; i++) {
      status.textContent = `Rilevamento ${i + 1} di ${todo.length} (${todo[i].label}): `;
      if (await detect(todo[i].capture_id, status.appendChild(document.createElement('span')))) errors++;
    }
    status.textContent = 'Completato' + (errors ? `, ${errors} non riusciti` : '') + '.';
    detectAllBtn.disabled = false;
    await load();
  });

  load();
}

if (typeof module !== 'undefined') module.exports = AreaHistory;
