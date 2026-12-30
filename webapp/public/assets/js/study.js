/**
 * Pagina dello studio (study.php): scelta delle riprese, confronto e suo
 * risultato. Il resto sta in un file per ciascuna parte: come arrivano le
 * riprese (capture-import.js, imagery-fetch.js), storico dell'area, pannelli
 * delle singole riprese, riquadro del confronto con annotazioni e oggetti.
 */
(function () {
  const { studyId, captures, comparisons, imagery, mediaBase, latestSavedComparisonId, summaryIsEsri } = window.ORBITALEYE;
  const $ = (sel) => document.querySelector(sel);
  const $$ = (sel) => Array.from(document.querySelectorAll(sel));

  const state = {
    selectedA: null,
    selectedB: null,
    current: null, // confronto aperto: { comparisonId, captureAId, captureBId, stats, regions, urls, registration, params, objects }
    isEsri: false, // il confronto aperto ha un'immagine Esri?
    alignMode: 'auto', // 'auto' | 'features' | 'manual' (control-points.js)
    manualControlPoints: [], // punti già salvati per la coppia A/B scelta
  };

  const mediaUrl = (path) => mediaBase + encodeURIComponent(path);

  // Le riprese scaricate prima delle dimensioni proporzionate al terreno sono
  // stirate in orizzontale: si mostrano con le proporzioni reali.
  function applyAspect(img, captureId) {
    const c = captures.find((cap) => cap.id === parseInt(captureId, 10));
    img.style.aspectRatio = c && c.display_ratio ? String(c.display_ratio) : '';
  }

  // ---------- Schede dell'acquisizione ----------
  // Ogni fonte ha la propria mappa e i propri campi, preparati la prima volta
  // che si apre la sua scheda.
  const MAPS = { 'tab-sentinelhub': { prefix: 'sh', defaultSizeKm: 5 }, 'tab-esri': { prefix: 'esri', defaultSizeKm: 1 }, 'tab-tiles': { prefix: 'tiles', defaultSizeKm: 1 } };
  const maps = {};
  function showMap(tab) {
    if (maps[tab]) { maps[tab].invalidateSize(); return; }
    const { prefix, defaultSizeKm } = MAPS[tab];
    const id = (name) => `${prefix}-${name}`;
    maps[tab] = initMapPicker(
      id('map-picker'),
      { minLon: id('min-lon'), minLat: id('min-lat'), maxLon: id('max-lon'), maxLat: id('max-lat') },
      {
        draw: id('map-draw'), pan: id('map-pan'), mapView: id('map-osm'), satView: id('map-sat'),
        rotation: id('map-rotation'), rotationOut: id('map-rotation-out'), rotationReset: id('map-rotation-reset'),
        defaultSizeKm,
      },
    );
  }
  $$('.tab-btn').forEach((btn) => btn.addEventListener('click', () => {
    $$('.tab-btn').forEach((b) => b.classList.toggle('active', b === btn));
    $$('.tab-pane').forEach((p) => (p.style.display = p.id === btn.dataset.tab ? '' : 'none'));
    if (MAPS[btn.dataset.tab]) showMap(btn.dataset.tab);
  }));

  // ---------- Scelta delle riprese ----------
  function refreshSelection() {
    $$('.thumb-card').forEach((card) => {
      const id = parseInt(card.dataset.captureId, 10);
      const text = id === state.selectedB ? 'B · DOPO' : id === state.selectedA ? 'A · PRIMA' : null;
      card.classList.toggle('selected', !!text);
      card.querySelectorAll('.sel-badge').forEach((b) => b.remove());
      if (!text) return;
      const badge = card.querySelector('.meta').appendChild(document.createElement('div'));
      badge.className = 'badge badge-cyan sel-badge';
      badge.style.marginTop = '4px';
      badge.textContent = text;
    });
    const pair = state.selectedA && state.selectedB;
    $('#compare-panel').style.display = pair ? '' : 'none';
    const viewerLink = $('#open-viewer-link');
    viewerLink.style.display = pair ? '' : 'none';
    if (pair) viewerLink.href = `viewer.php?a=${state.selectedA}&b=${state.selectedB}`;

    // Il risultato a schermo è di un'altra coppia: si nasconde, invece di
    // lasciarlo "congelato" accanto a riprese che non sono le sue.
    if (state.current && (state.current.captureAId !== state.selectedA || state.current.captureBId !== state.selectedB)) {
      $('#results-panel').style.display = 'none';
      state.current = null;
      // Lasciato nel campo (nascosto), il titolo passava al confronto
      // successivo, in cronologia e in libreria.
      $('#result-title').value = '';
    }
    controlPoints.pairChanged();
  }

  $$('.thumb-card').forEach((card) => card.addEventListener('click', (e) => {
    // I pulsanti della scheda fanno la loro azione, non scelgono la ripresa.
    if (e.target.closest('.btn-row')) return;
    const id = parseInt(card.dataset.captureId, 10);
    if (state.selectedA === id) state.selectedA = null;
    else if (state.selectedB === id) state.selectedB = null;
    else if (!state.selectedA) state.selectedA = id;
    else if (!state.selectedB) state.selectedB = id;
    else { state.selectedA = id; state.selectedB = null; }
    refreshSelection();
  }));

  // ---------- Riquadro del confronto ----------
  const stage = createComparisonStage({
    captures,
    applyAspect,
    comparison: () => state.current,
    captureUrl: (id) => { const c = captures.find((cap) => cap.id === id); return c ? mediaUrl(c.relative_path) : null; },
    draw: (ctx, canvas) => { annotations.draw(ctx); objects.draw(ctx, canvas); },
    onImage: () => annotations.load(),
    onRegion: selectRegion,
  });
  const annotations = setupComparisonAnnotations({ studyId, stage, comparison: () => state.current });
  const objects = setupComparisonObjects({ stage });

  // ---------- Regioni ----------
  function markRegion(index) {
    $$('.region-item').forEach((el) => el.classList.toggle('selected', Number(el.dataset.regionIndex) === index));
    const active = $(`.region-item[data-region-index="${index}"]`);
    if (!active) return;
    // Scorre solo l'elenco: con scrollIntoView si muoveva la pagina intera, e
    // sul telefono l'immagine appena toccata scappava da sotto il dito.
    const list = active.parentElement, box = list.getBoundingClientRect(), row = active.getBoundingClientRect();
    if (row.top < box.top) list.scrollTop -= box.top - row.top;
    else if (row.bottom > box.bottom) list.scrollTop += row.bottom - box.bottom;
  }

  /** Inquadra una regione; `view` è 'original-a' o 'original-b' per vedere la foto senza evidenziazioni del confronto. */
  function selectRegion(index, view) {
    stage.focus(() => state.current.regions[index], { view, done: () => markRegion(index) });
  }

  function annotateRegion(index) {
    const { x, y, w, h } = state.current.regions[index];
    stage.whenReady(async () => {
      const [width, height] = stage.imageSize();
      const saved = await annotations.create(`Etichetta annotazione per la regione #${index + 1}:`, { x: x / width, y: y / height, w: w / width, h: h / height }, '#ffb020');
      if (saved) markRegion(index);
    });
  }

  function regionRow(r, i) {
    const div = document.createElement('div');
    div.className = 'region-item';
    div.dataset.regionIndex = i;
    div.innerHTML = `
      <span>#${i + 1} — ${r.w}×${r.h}px <span style="color:var(--text-muted);">(${r.area_m2 != null ? ComparisonSummary.area(r.area_m2) : r.area + 'px²'})</span></span>
      <span style="display:flex; gap:4px; flex-wrap:wrap;">
        <button type="button" class="btn btn-sm" data-jump-original="a" data-region="${i}" title="Vai alla ripresa A originale (senza filtri/overlay), zoomata su questa regione">📷 A</button>
        <button type="button" class="btn btn-sm" data-jump-original="b" data-region="${i}" title="Vai alla ripresa B originale (senza filtri/overlay), zoomata su questa regione">📷 B</button>
        <button type="button" class="btn btn-sm" data-annotate-region="${i}" title="Crea un'annotazione da questa regione rilevata">✎ Annota</button>
      </span>`;
    div.addEventListener('click', (e) => {
      const button = e.target.closest('button');
      if (!button) selectRegion(i);
      else if (button.dataset.jumpOriginal) selectRegion(i, 'original-' + button.dataset.jumpOriginal);
      else annotateRegion(i);
    });
    return div;
  }

  // ---------- Risultato ----------
  function showResult(result) {
    state.current = result;
    const a = imagery[result.captureAId], b = imagery[result.captureBId];
    $('#results-panel').style.display = '';
    $('#export-comparison-btn').href = 'export_comparison.php?id=' + result.comparisonId;
    $('#comparison-viewer-link').href = 'viewer.php?cmp=' + result.comparisonId;
    $$('#comparison-gis [data-gis]').forEach((link) => { link.href = link.dataset.gis + '&cmp=' + result.comparisonId; });
    // Le viste dalle bande esistono solo fra due riprese Sentinel-2 che le hanno.
    $$('#results-panel [data-needs-view]').forEach((el) => { el.style.display = result.urls[el.dataset.needsView] ? '' : 'none'; });

    $('#result-stats').innerHTML = ComparisonSummary.tiles(result);
    const notes = ComparisonSummary.notes(result);
    showAlert('#cmp-reliability-warning', notes.join(' '), notes.some((n) => n.startsWith('⚠')));
    showAlert('#same-acquisition-warning', ComparisonSummary.sameScene(a, b), true);

    $('#region-list').replaceChildren(...result.regions.map(regionRow));
    objects.show(result.objects);
    stage.open();

    const source = ComparisonSummary.provenance(a, b);
    state.isEsri = source.isEsri;
    $('#cmp-share-caption').value = ComparisonSummary.caption(result, source);
    $('#cmp-esri-notice').style.display = source.isEsri ? '' : 'none';
  }

  function showAlert(selector, text, warning) {
    const box = $(selector);
    box.style.display = text ? '' : 'none';
    box.textContent = text;
    box.classList.toggle('alert-warning', warning);
    box.classList.toggle('alert-info', !warning);
  }

  /** Riapre un confronto dello storico. */
  function loadComparison(id) {
    const cmp = comparisons.find((c) => parseInt(c.id, 10) === id);
    if (!cmp) return;
    const json = (text) => { try { return JSON.parse(text || 'null'); } catch (e) { return null; } };
    // La scelta torna alle riprese del confronto: il risultato resta a schermo
    // finché corrisponde a quella.
    state.selectedA = parseInt(cmp.capture_a_id, 10);
    state.selectedB = parseInt(cmp.capture_b_id, 10);
    showResult({
      comparisonId: cmp.id,
      captureAId: state.selectedA,
      captureBId: state.selectedB,
      stats: cmp.stats,
      regions: cmp.regions,
      urls: Object.fromEntries(Object.entries(cmp.result_paths).map(([view, path]) => [view, mediaUrl(path)])),
      registration: json(cmp.registration_json),
      params: json(cmp.params_json),
      objects: json(cmp.objects_json),
    });
    refreshSelection();
    $('#result-title').value = cmp.title || '';
    $('#results-panel').scrollIntoView({ behavior: 'smooth' });
  }
  $$('[data-load-comparison]').forEach((btn) => btn.addEventListener('click', () => loadComparison(parseInt(btn.dataset.loadComparison, 10))));

  // ---------- Libreria ----------
  const saveBtn = $('#save-library-btn');
  saveBtn.addEventListener('click', async () => {
    if (!state.current) return;
    const { comparisonId } = state.current;
    try {
      await apiRequest('api/save_comparison.php', { comparison_id: comparisonId, saved: true, title: $('#result-title').value });
    } catch (err) {
      alert('Salvataggio in libreria fallito: ' + err.message);
      return;
    }
    saveBtn.textContent = '✔ Salvato, ricarico...';
    // Lo storico dei confronti lo scrive PHP al caricamento: si riapre lo
    // stesso confronto, con titolo e stato aggiornati.
    window.location.href = 'study.php?id=' + studyId + '&comparison=' + comparisonId;
  });

  // ---------- Condividi ----------
  // L'immagine è già un file sul server, che la ricava dal confronto e dalla
  // vista: nessun invio di pixel da qui.
  setupShareBlock({
    prefix: 'cmp',
    subject: () => ({ kind: 'comparison', ref_id: state.current ? state.current.comparisonId : '', study_id: studyId }),
    content: (form) => form.append('view', stage.view()),
    missing: () => (state.current ? '' : 'Nessun confronto disponibile.'),
    isEsri: () => state.isEsri,
  });
  // Riepilogo: lo stesso confronto che usa il server per Telegram, l'ultimo
  // SALVATO in libreria e non l'ultimo eseguito.
  setupShareBlock({
    prefix: 'study',
    subject: () => ({ kind: 'study', ref_id: studyId, study_id: studyId }),
    content: (form) => form.append('view', 'overlay'),
    missing: () => (latestSavedComparisonId ? '' : 'Nessun confronto disponibile.'),
    isEsri: () => summaryIsEsri,
  });

  // ---------- Parti con un file loro ----------
  setupCaptureImport();
  setupImageryFetch();
  setupRunningJobs({ studyId, before: $('.grid.grid-2') });
  setupAreaHistory({ studyId });
  setupCompareForm({ studyId, state, onResult: showResult });
  const enhancePanel = setupEnhancePanel({ applyAspect });
  $$('[data-enhance]').forEach((btn) => btn.addEventListener('click', () => enhancePanel.open(parseInt(btn.dataset.enhance, 10), btn.dataset.url, btn.dataset.label)));
  const spectralPanel = setupSpectralPanel({ applyAspect });
  $$('[data-spectral]').forEach((btn) => btn.addEventListener('click', () => spectralPanel.open(parseInt(btn.dataset.id, 10), btn.dataset.spectral, btn.dataset.label)));
  const controlPoints = setupControlPointsEditor({ state, applyAspect });

  refreshSelection();
  const reopened = parseInt(new URLSearchParams(window.location.search).get('comparison'), 10);
  if (reopened) loadComparison(reopened);
})();
