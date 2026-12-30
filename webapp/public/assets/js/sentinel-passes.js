/**
 * Copernicus: Sentinel-2 o Sentinel-1, e l'elenco dei passaggi sull'area, da
 * scaricare uno per uno.
 *
 * @param {HTMLFormElement} deps.form
 * @param {function} deps.area fn(): studio, fonte e area del modulo
 * @param {function} deps.download fn({ pass_datetime })
 */
function setupSentinelPasses({ form, area, download }) {
  const { esc, dateTime } = OrbitalText;
  const listEl = form.querySelector('.pass-list');
  const status = form.querySelector('.fetch-status');
  const searchBtn = form.querySelector('.pass-search-btn');
  const isRadar = () => form.dataset.source === 'sentinel1';
  const pct = (v) => (v == null ? '—' : Math.round(v * 100) + '%');
  let searchToken = 0;

  // I risultati valgono per l'area e la fonte con cui sono stati cercati: il
  // loro "Scarica" partirebbe con quelle nuove. Rende true se ce n'erano.
  function dropResults() {
    const had = searchBtn.disabled || !!listEl.firstChild;
    searchToken++;
    listEl.innerHTML = '';
    searchBtn.disabled = false;
    return had;
  }
  form.addEventListener('areachange', () => { if (dropResults()) status.textContent = 'Area cambiata: cerca di nuovo i passaggi.'; });

  function applyMission() {
    const mission = form.querySelector('input[name="mission"]:checked').value;
    form.dataset.source = mission;
    form.querySelector('input[name="source"]').value = mission;
    form.querySelectorAll('.s2-only').forEach((el) => (el.style.display = isRadar() ? 'none' : ''));
    form.querySelectorAll('.s1-only').forEach((el) => (el.style.display = isRadar() ? '' : 'none'));
    dropResults();
    status.textContent = '';
    form.dispatchEvent(new CustomEvent('sourcechange'));
  }
  form.querySelectorAll('input[name="mission"]').forEach((r) => r.addEventListener('change', applyMission));
  // Il browser può ripristinare la scelta del satellite dopo un ricaricamento:
  // fonte e campi vanno allineati al radio selezionato anche all'avvio.
  applyMission();

  searchBtn.addEventListener('click', async () => {
    const radar = isRadar();
    const { bbox } = area();
    const fd = new FormData(form);
    const token = ++searchToken; // se cambia (dropResults), questa ricerca è superata
    searchBtn.disabled = true;
    status.textContent = 'Cerco i passaggi' + (radar ? '' : ' e calcolo le nuvole sull\'area') + '...';
    listEl.innerHTML = '';
    try {
      const data = await apiRequest('api/imagery_catalog.php', { action: radar ? 'sentinel1' : 'sentinel2', bbox, date_from: fd.get('date_from'), date_to: fd.get('date_to') });
      if (token !== searchToken) return;
      const passes = data.passes || [];
      status.textContent = passes.length
        ? passes.length + ' passaggi nel periodo.' + (data.stats_error ? ' Nuvole sull\'area non disponibili (' + data.stats_error + '): mostro quelle del tassello.' : '')
        : 'Nessun passaggio sull\'area nel periodo.';
      if (passes.length) render(passes, radar, parseFloat(fd.get('max_cloud_coverage')) / 100);
    } catch (err) {
      if (token === searchToken) status.textContent = 'Errore: ' + err.message;
    } finally {
      if (token === searchToken) searchBtn.disabled = false;
    }
  });

  function radarCells(p) {
    const direction = { ascending: 'ascendente', descending: 'discendente' }[p.orbit_state] || '';
    return `<td>${esc(p.relative_orbit)} ${direction}</td>`;
  }
  function opticalCells(p, maxCloud) {
    const cloud = p.aoi_cloud ?? p.scene_cloud;
    const badge = cloud == null ? '' : (cloud <= 0.1 ? 'badge-green' : cloud <= maxCloud ? 'badge-amber' : 'badge-magenta');
    const partial = p.aoi_coverage != null && p.aoi_coverage < 0.95;
    return `<td><span class="badge ${badge}" title="${p.aoi_cloud == null ? 'Nuvole del tassello intero' : 'Nuvole sulla tua area'}">${pct(cloud)}</span></td>
      <td>${partial ? `<span class="badge badge-amber" title="Il passaggio copre solo parte dell'area: il resto sarà trasparente">${pct(p.aoi_coverage)}</span>` : pct(p.aoi_coverage)}</td>`;
  }

  function render(passes, radar, maxCloud) {
    const rows = passes.map((p) => `<tr><td>${esc(dateTime(p.datetime))}</td><td>${esc(p.platform)}</td>
      ${radar ? radarCells(p) : opticalCells(p, maxCloud)}
      <td><button type="button" class="btn btn-sm pass-dl-btn" data-dt="${esc(p.datetime)}">Scarica</button></td></tr>`).join('');
    listEl.innerHTML = (radar ? '<div class="hint" style="margin-bottom:6px;">Per confrontare due riprese radar scegli passaggi della stessa orbita: stessa geometria di vista.</div>' : '')
      + `<div class="table-responsive pass-table"><table><thead><tr><th>Data e ora (UTC)</th><th>Satellite</th>
        ${radar ? '<th>Orbita</th>' : '<th>Nuvole sull\'area</th><th>Copertura</th>'}<th></th></tr></thead><tbody>${rows}</tbody></table></div>`;
    listEl.querySelectorAll('.pass-dl-btn').forEach((btn) => btn.addEventListener('click', () => download({ pass_datetime: btn.dataset.dt })));
  }
}
