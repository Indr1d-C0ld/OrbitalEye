(function () {
  const state = {
    selectedA: null,
    selectedB: null,
    currentComparison: null, // { comparisonId, stats, regions, urls }
    currentView: 'overlay',
    alignMode: 'auto', // 'auto' | 'manual' — vedi editor punti di controllo
    manualControlPoints: [], // punti già salvati per la coppia A/B selezionata
  };

  const $ = (sel, root) => (root || document).querySelector(sel);
  const $$ = (sel, root) => Array.from((root || document).querySelectorAll(sel));

  // ---------- Tab switching (upload / Sentinel Hub / Esri) ----------
  // Sentinel Hub ed Esri sono due sezioni indipendenti e paritetiche (non
  // una opzione dentro l'altra): ciascuna ha la propria mappa/area e i
  // propri campi, inizializzati la prima volta che la relativa tab viene
  // aperta.
  const mapPickers = {}; // { 'tab-sentinelhub': controller, 'tab-esri': controller }
  const MAP_PICKER_CONFIG = {
    'tab-sentinelhub': {
      div: 'sh-map-picker',
      fields: { minLon: 'sh-min-lon', minLat: 'sh-min-lat', maxLon: 'sh-max-lon', maxLat: 'sh-max-lat' },
      toggles: {
        draw: 'sh-map-draw', pan: 'sh-map-pan', mapView: 'sh-map-osm', satView: 'sh-map-sat',
        rotation: 'sh-map-rotation', rotationOut: 'sh-map-rotation-out', rotationReset: 'sh-map-rotation-reset',
        defaultSizeKm: 5,
      },
    },
    'tab-esri': {
      div: 'esri-map-picker',
      fields: { minLon: 'esri-min-lon', minLat: 'esri-min-lat', maxLon: 'esri-max-lon', maxLat: 'esri-max-lat' },
      toggles: {
        draw: 'esri-map-draw', pan: 'esri-map-pan', mapView: 'esri-map-osm', satView: 'esri-map-sat',
        rotation: 'esri-map-rotation', rotationOut: 'esri-map-rotation-out', rotationReset: 'esri-map-rotation-reset',
        defaultSizeKm: 1,
      },
    },
    'tab-tiles': {
      div: 'tiles-map-picker',
      fields: { minLon: 'tiles-min-lon', minLat: 'tiles-min-lat', maxLon: 'tiles-max-lon', maxLat: 'tiles-max-lat' },
      toggles: {
        draw: 'tiles-map-draw', pan: 'tiles-map-pan', mapView: 'tiles-map-osm', satView: 'tiles-map-sat',
        rotation: 'tiles-map-rotation', rotationOut: 'tiles-map-rotation-out', rotationReset: 'tiles-map-rotation-reset',
        defaultSizeKm: 1,
      },
    },
  };
  $$('.tab-btn').forEach((btn) => {
    btn.addEventListener('click', () => {
      $$('.tab-btn').forEach((b) => b.classList.remove('active'));
      btn.classList.add('active');
      $$('.tab-pane').forEach((p) => (p.style.display = 'none'));
      $('#' + btn.dataset.tab).style.display = '';

      const cfg = MAP_PICKER_CONFIG[btn.dataset.tab];
      if (cfg && typeof initMapPicker === 'function') {
        if (!mapPickers[btn.dataset.tab]) {
          mapPickers[btn.dataset.tab] = initMapPicker(cfg.div, cfg.fields, cfg.toggles);
        } else {
          mapPickers[btn.dataset.tab].invalidateSize();
        }
      }
    });
  });

  // ---------- Capture selection ----------
  function refreshSelectionUI() {
    $$('.thumb-card').forEach((card) => {
      const id = parseInt(card.dataset.captureId, 10);
      card.classList.remove('selected');
      let badge = card.querySelector('.sel-badge');
      if (badge) badge.remove();
      let text = null;
      if (id === state.selectedA) text = 'A · PRIMA';
      if (id === state.selectedB) text = 'B · DOPO';
      if (text) {
        card.classList.add('selected');
        const meta = card.querySelector('.meta');
        const b = document.createElement('div');
        b.className = 'badge badge-cyan sel-badge';
        b.style.marginTop = '4px';
        b.textContent = text;
        meta.appendChild(b);
      }
    });
    const pair = state.selectedA && state.selectedB;
    $('#compare-panel').style.display = pair ? '' : 'none';
    const viewerLink = $('#open-viewer-link');
    viewerLink.style.display = pair ? '' : 'none';
    if (pair) viewerLink.href = `viewer.php?a=${state.selectedA}&b=${state.selectedB}`;

    // Se la selezione corrente non è più la stessa coppia di riprese del
    // risultato mostrato, nascondi il pannello invece di lasciarlo "congelato"
    // su un confronto ormai non corrispondente a ciò che è selezionato adesso.
    if (
      state.currentComparison &&
      (state.currentComparison.captureAId !== state.selectedA || state.currentComparison.captureBId !== state.selectedB)
    ) {
      $('#results-panel').style.display = 'none';
      state.currentComparison = null;
      // Il titolo apparteneva al confronto mostrato: lasciato nel campo
      // (nascosto), il confronto successivo lo ereditava in cronologia e
      // in libreria.
      const titleEl = $('#result-title');
      if (titleEl) titleEl.value = '';
    }

    if (typeof window.closeControlPointsEditorIfStale === 'function') {
      window.closeControlPointsEditorIfStale();
    }
    if (typeof window.refreshManualAlignStatus === 'function') {
      window.refreshManualAlignStatus();
    }
  }

  $$('.thumb-card').forEach((card) => {
    card.addEventListener('click', (e) => {
      // I pulsanti della scheda fanno la loro azione, non scelgono la ripresa.
      if (e.target.closest('.btn-row')) return;
      const id = parseInt(card.dataset.captureId, 10);
      if (state.selectedA === id) { state.selectedA = null; }
      else if (state.selectedB === id) { state.selectedB = null; }
      else if (!state.selectedA) { state.selectedA = id; }
      else if (!state.selectedB) { state.selectedB = id; }
      else { state.selectedA = id; state.selectedB = null; }
      refreshSelectionUI();
    });
  });

  // Funzioni definite più sotto: si cercano al momento del clic.
  $$('[data-enhance]').forEach((btn) => btn.addEventListener('click', () => {
    window.openEnhancePanel(parseInt(btn.dataset.enhance, 10), btn.dataset.url, btn.dataset.label);
  }));
  $$('[data-spectral]').forEach((btn) => btn.addEventListener('click', () => {
    window.openSpectralPanel(parseInt(btn.dataset.id, 10), btn.dataset.spectral, btn.dataset.label);
  }));
  $$('[data-load-comparison]').forEach((btn) => btn.addEventListener('click', () => {
    window.loadComparison(parseInt(btn.dataset.loadComparison, 10));
  }));

  // ---------- Upload form ----------
  const uploadForm = $('#upload-form');
  if (uploadForm) {
    uploadForm.addEventListener('submit', async (e) => {
      e.preventDefault();
      const status = $('#upload-status');
      const submitBtn = uploadForm.querySelector('button[type="submit"]');
      if (uploadForm.dataset.busy === '1') return;
      uploadForm.dataset.busy = '1';
      if (submitBtn) submitBtn.disabled = true;
      status.textContent = 'Caricamento in corso...';
      try {
        const res = await fetch('api/upload_capture.php', { method: 'POST', body: new FormData(uploadForm) });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        if (!reloadWhenFree(status, 'Caricato.')) {
          uploadForm.dataset.busy = '';
          if (submitBtn) submitBtn.disabled = false;
        }
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
        uploadForm.dataset.busy = '';
        if (submitBtn) submitBtn.disabled = false;
      }
    });
  }

  // ---------- Fetch (Copernicus / Esri) — stessa logica per entrambe le
  // sezioni, ciascuna con il proprio form e i propri campi ----------
  function areaPayload(form) {
    // Coordinate in qualunque formato → gradi decimali (map-picker.js); un
    // errore resta visibile sotto i campi, e il server rifiuta l'area.
    if (typeof normalizeAreaFields === 'function') normalizeAreaFields(form);
    const fd = new FormData(form);
    const payload = {
      study_id: parseInt(fd.get('study_id'), 10),
      source: form.dataset.source,
      bbox: [fd.get('min_lon'), fd.get('min_lat'), fd.get('max_lon'), fd.get('max_lat')],
    };
    // Rotazione area (vedi map-picker.js): 0/assente = comportamento
    // invariato, nessuna area aggiuntiva scaricata né alcun ritaglio.
    const rotationRaw = fd.has('rotation') ? parseFloat(fd.get('rotation')) : 0;
    if (rotationRaw) payload.rotation = rotationRaw;
    return payload;
  }

  /** Scarica una ripresa: dal periodo del form (passaggio migliore / immagine
   * attuale) o, con `extra`, un passaggio o una versione storica precisi
   * scelti dagli elenchi qui sotto. */
  async function runFetch(form, extra) {
    const status = form.querySelector('.fetch-status');
    // Un download Sentinel/Esri dura diversi secondi: un secondo clic (o
    // Invio) ne avviava un altro, con una ripresa duplicata e quota spesa.
    if (form.dataset.busy === '1') return;
    form.dataset.busy = '1';
    const buttons = Array.from(form.querySelectorAll('button[type="submit"], .pass-dl-btn, .wayback-dl-btn'));
    buttons.forEach((b) => (b.disabled = true));
    status.textContent = 'Richiesta al servizio di analisi in corso (può richiedere qualche secondo)...';
    const fd = new FormData(form);
    const payload = areaPayload(form);
    if (!extra) {
      if (fd.has('date_from')) payload.date_from = fd.get('date_from');
      if (fd.has('date_to')) payload.date_to = fd.get('date_to');
      if (fd.has('max_cloud_coverage')) payload.max_cloud_coverage = fd.get('max_cloud_coverage');
      if (fd.has('tile_source_id')) {
        payload.tile_source_id = fd.get('tile_source_id');
        payload.zoom = fd.get('zoom');
        payload.capture_date = fd.get('capture_date');
      }
    }
    Object.assign(payload, extra || {});
    payload.label = { sentinelhub: 'Scaricamento Sentinel-2', sentinel1: 'Scaricamento Sentinel-1', esri: payload.wayback_release ? 'Scaricamento Esri (archivio)' : 'Scaricamento Esri', tiles: 'Scaricamento da fonte personale' }[payload.source] || 'Scaricamento';
    try {
      // Lavoro in background: la pagina mostra l'avanzamento (vedi Job.php).
      await runJob('fetch', payload, status);
      if (!reloadWhenFree(status, 'Ripresa scaricata.')) {
        form.dataset.busy = '';
        buttons.forEach((b) => (b.disabled = false));
      }
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
      form.dataset.busy = '';
      buttons.forEach((b) => (b.disabled = false));
    }
  }

  $$('.fetch-form').forEach((form) => {
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      runFetch(form, null);
    });
  });

  const esc = (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  const pct = (v) => (v === null || v === undefined ? '—' : Math.round(v * 100) + '%');
  const itDate = (iso) => (iso ? iso.slice(8, 10) + '/' + iso.slice(5, 7) + '/' + iso.slice(0, 4) : '—');
  const itDateTime = (iso) => (iso ? itDate(iso) + ' ' + iso.slice(11, 16) : '—');

  async function catalogRequest(body) {
    const res = await fetch('api/imagery_catalog.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Errore');
    return data;
  }

  // ---------- Fonte personale a tasselli ----------
  // Stime e tetti di tiles_client.py (MAX_TILES, MAX_SIDE, MAX_IMAGE_PIXELS):
  // il servizio ricontrolla comunque, qui serve a sapere prima cosa si chiede.
  (function setupTileEstimate() {
    const form = $('#tiles-form');
    if (!form) return;
    const sourceEl = $('#tiles-source');
    const zoomEl = $('#tiles-zoom');
    const out = $('#tiles-estimate');
    const MAX_TILES = 600;
    const MAX_SIDE = 8000;
    const MAX_PIXELS = 25000000;
    const lonToX = (lon, z) => ((lon + 180) / 360) * 2 ** z;
    const latToY = (lat, z) => {
      const r = (Math.max(-85.05112878, Math.min(85.05112878, lat)) * Math.PI) / 180;
      return ((1 - Math.log(Math.tan(r) + 1 / Math.cos(r)) / Math.PI) / 2) * 2 ** z;
    };
    const option = () => sourceEl.options[sourceEl.selectedIndex];
    function measure(b, z) {
      // Tasselli più grandi (WMS): stessa risoluzione, griglia più rada.
      const g = Math.max(0, z - Math.log2((parseInt(option() && option().dataset.tilePx, 10) || 256) / 256));
      const tiles = (Math.floor(lonToX(b[2], g)) - Math.floor(lonToX(b[0], g)) + 1)
        * (Math.floor(latToY(b[1], g)) - Math.floor(latToY(b[3], g)) + 1);
      const lat = (((b[1] + b[3]) / 2) * Math.PI) / 180;
      const w = ((b[2] - b[0]) / 360) * 256 * 2 ** z;
      const h = (w * (b[3] - b[1])) / (b[2] - b[0]) / Math.cos(lat);
      const fits = tiles <= MAX_TILES && w * h <= MAX_PIXELS && Math.max(w, h) <= MAX_SIDE;
      return { tiles, w, h, fits, mpp: (40075016.686 * Math.cos(lat)) / (256 * 2 ** z) };
    }
    const maxZoom = () => parseInt(option() && option().dataset.maxZoom, 10) || 19;
    // Un livello con immagini di date diverse: la data si chiede alla fonte.
    function showDates() {
      const dates = option() && option().dataset.dates;
      form.elements.capture_date.required = !!dates;
      $('#tiles-dates').textContent = dates ? `Questa fonte ha immagini di date diverse: indica quella che vuoi. Date dichiarate: ${dates}.` : '';
    }
    function fillZooms() {
      const keep = zoomEl.value;
      const max = maxZoom();
      zoomEl.innerHTML = '<option value="">Automatico</option>';
      for (let z = max; z >= 1; z--) zoomEl.add(new Option(String(z), String(z)));
      if (keep && parseInt(keep, 10) <= max) zoomEl.value = keep;
    }
    function update() {
      const b = ['min_lon', 'min_lat', 'max_lon', 'max_lat'].map((n) => parseFloat(String(form.elements[n].value).replace(',', '.')));
      if (b.some((v) => !Number.isFinite(v)) || b[0] >= b[2] || b[1] >= b[3]) {
        out.textContent = '';
        return;
      }
      const num = (v) => Math.round(v).toLocaleString('it-IT');
      let z = parseInt(zoomEl.value, 10);
      if (!z) {
        for (z = maxZoom(); z > 1 && !measure(b, z).fits; z--);
      }
      const m = measure(b, z);
      if (m.fits) {
        out.textContent = `Zoom ${z}: ${num(m.tiles)} ${m.tiles === 1 ? 'tassello' : 'tasselli'}, circa ${num(m.w)} × ${num(m.h)} px, ${m.mpp.toLocaleString('it-IT', { maximumFractionDigits: 2 })} m/pixel.`;
      } else {
        let best = z;
        while (best > 1 && !measure(b, best).fits) best--;
        out.textContent = `Zoom ${z}: troppo per una ripresa (${num(m.tiles)} tasselli). Per quest'area il massimo è ${best}.`;
      }
    }
    fillZooms();
    showDates();
    sourceEl.addEventListener('change', () => { fillZooms(); showDates(); update(); });
    zoomEl.addEventListener('change', update);
    // La mappa scrive i campi senza generare eventi.
    setInterval(() => { if (form.offsetParent !== null) update(); }, 700);
    update();
  })();

  // Archivio di tasselli: a pezzi, per non dipendere dal limite di caricamento
  // di PHP, poi l'import come lavoro in background (vedi TileImporter).
  // Archivi di tasselli e GeoTIFF: file fino a 2 GB, inviati a pezzi.
  $$('.chunked-form').forEach((form) => {
    const CHUNK_BYTES = 1500000;
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (form.dataset.busy === '1') return;
      const status = form.querySelector('.chunked-status');
      const submitBtn = form.querySelector('button[type="submit"]');
      const fd = new FormData(form);
      const file = fd.get('archive');
      form.dataset.busy = '1';
      submitBtn.disabled = true;
      try {
        // Un GeoTIFF già arrivato sul server e non importato (manca il codice
        // EPSG, bande sbagliate) non si rimanda da capo.
        const key = [file.name, file.size, file.lastModified].join('|');
        let uploadId = form.dataset.kind === 'geotiff' && form.sent && form.sent.key === key ? form.sent.id : null;
        form.sent = null;
        for (let offset = uploadId ? file.size : 0; offset < file.size; offset += CHUNK_BYTES) {
          status.textContent = `Invio del file: ${Math.floor((offset / file.size) * 100)}%`;
          const part = new FormData();
          part.append('chunk', file.slice(offset, offset + CHUNK_BYTES), 'chunk');
          part.append('offset', String(offset));
          part.append('kind', form.dataset.kind);
          if (uploadId) part.append('upload_id', uploadId);
          const res = await fetch('api/import_tiles.php', { method: 'POST', body: part });
          let data;
          try { data = await res.json(); } catch (err) { throw new Error('il server non ha accettato il file (HTTP ' + res.status + ')'); }
          if (!res.ok) throw new Error(data.error || 'Errore');
          uploadId = data.upload_id;
        }
        form.sent = { key, id: uploadId };
        const params = Object.fromEntries([...fd].filter(([k]) => k !== 'archive' && k !== '_csrf'));
        await runJob(form.dataset.job, {
          ...params,
          study_id: parseInt(params.study_id, 10),
          upload_id: uploadId,
          filename: file.name,
          size: file.size,
        }, status);
        if (!reloadWhenFree(status, 'Ripresa importata.')) {
          form.dataset.busy = '';
          submitBtn.disabled = false;
        }
      } catch (err) {
        if (/ripeti il caricamento/.test(err.message)) form.sent = null;
        status.textContent = 'Errore: ' + err.message;
        form.dataset.busy = '';
        submitBtn.disabled = false;
      }
    });
  });

  // ---------- Copernicus: Sentinel-2 / Sentinel-1 e passaggi ----------
  (function setupCopernicus() {
    const form = $('#sentinelhub-form');
    if (!form) return;
    const listEl = form.querySelector('.pass-list');
    const status = form.querySelector('.fetch-status');
    const searchBtn = form.querySelector('.pass-search-btn');

    let searchToken = 0; // prima di applyMission(), che lo usa già all'avvio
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
      const isS1 = mission === 'sentinel1';
      form.querySelectorAll('.s2-only').forEach((el) => (el.style.display = isS1 ? 'none' : ''));
      form.querySelectorAll('.s1-only').forEach((el) => (el.style.display = isS1 ? '' : 'none'));
      dropResults();
      status.textContent = '';
      form.dispatchEvent(new CustomEvent('sourcechange'));
    }
    form.querySelectorAll('input[name="mission"]').forEach((r) => r.addEventListener('change', applyMission));
    // Il browser può ripristinare la scelta del satellite dopo un ricaricamento:
    // fonte e campi vanno allineati al radio selezionato anche all'avvio.
    applyMission();

    searchBtn.addEventListener('click', async () => {
      const fd = new FormData(form);
      const isS1 = form.dataset.source === 'sentinel1';
      const bbox = areaPayload(form).bbox;
      const token = ++searchToken; // se cambia (dropResults), questa ricerca è superata
      searchBtn.disabled = true;
      status.textContent = 'Cerco i passaggi' + (isS1 ? '' : ' e calcolo le nuvole sull\'area') + '...';
      listEl.innerHTML = '';
      try {
        const data = await catalogRequest({
          action: isS1 ? 'sentinel1' : 'sentinel2',
          bbox,
          date_from: fd.get('date_from'),
          date_to: fd.get('date_to'),
        });
        if (token !== searchToken) return;
        const passes = data.passes || [];
        status.textContent = passes.length
          ? passes.length + ' passaggi nel periodo.' + (data.stats_error ? ' Nuvole sull\'area non disponibili (' + data.stats_error + '): mostro quelle del tassello.' : '')
          : 'Nessun passaggio sull\'area nel periodo.';
        if (passes.length) renderPasses(passes, isS1, parseFloat(fd.get('max_cloud_coverage')) / 100);
      } catch (err) {
        if (token === searchToken) status.textContent = 'Errore: ' + err.message;
      } finally {
        if (token === searchToken) searchBtn.disabled = false;
      }
    });

    function renderPasses(passes, isS1, maxCloud) {
      const head = isS1
        ? '<th>Data e ora (UTC)</th><th>Satellite</th><th>Orbita</th><th></th>'
        : '<th>Data e ora (UTC)</th><th>Satellite</th><th>Nuvole sull\'area</th><th>Copertura</th><th></th>';
      const rows = passes.map((p) => {
        if (isS1) {
          const dir = { ascending: 'ascendente', descending: 'discendente' }[p.orbit_state] || '';
          return `<tr><td>${esc(itDateTime(p.datetime))}</td><td>${esc(p.platform)}</td>
            <td>${esc(p.relative_orbit)} ${esc(dir)}</td>
            <td><button type="button" class="btn btn-sm pass-dl-btn" data-dt="${esc(p.datetime)}">Scarica</button></td></tr>`;
        }
        const cloud = p.aoi_cloud ?? p.scene_cloud;
        const cls = cloud === null || cloud === undefined ? '' : (cloud <= 0.1 ? 'badge-green' : cloud <= maxCloud ? 'badge-amber' : 'badge-magenta');
        const partial = p.aoi_coverage !== null && p.aoi_coverage !== undefined && p.aoi_coverage < 0.95;
        return `<tr><td>${esc(itDateTime(p.datetime))}</td><td>${esc(p.platform)}</td>
          <td><span class="badge ${cls}" title="${p.aoi_cloud === null || p.aoi_cloud === undefined ? 'Nuvole del tassello intero' : 'Nuvole sulla tua area'}">${esc(pct(cloud))}</span></td>
          <td>${partial ? '<span class="badge badge-amber" title="Il passaggio copre solo parte dell\'area: il resto sarà trasparente">' + esc(pct(p.aoi_coverage)) + '</span>' : esc(pct(p.aoi_coverage))}</td>
          <td><button type="button" class="btn btn-sm pass-dl-btn" data-dt="${esc(p.datetime)}">Scarica</button></td></tr>`;
      }).join('');
      listEl.innerHTML = (isS1 ? '<div class="hint" style="margin-bottom:6px;">Per confrontare due riprese radar scegli passaggi della stessa orbita: stessa geometria di vista.</div>' : '')
        + `<div class="table-responsive pass-table"><table><thead><tr>${head}</tr></thead><tbody>${rows}</tbody></table></div>`;
      listEl.querySelectorAll('.pass-dl-btn').forEach((btn) => {
        btn.addEventListener('click', () => runFetch(form, { pass_datetime: btn.dataset.dt }));
      });
    }
  })();

  // ---------- Esri: versioni storiche (archivio Wayback) ----------
  (function setupWayback() {
    const form = $('#esri-form');
    if (!form) return;
    const btn = form.querySelector('.wayback-search-btn');
    const listEl = form.querySelector('.wayback-list');
    const status = form.querySelector('.fetch-status');
    let searchToken = 0;
    // Le versioni trovate valgono per l'area cercata (vedi setupCopernicus).
    form.addEventListener('areachange', () => {
      const had = btn.disabled || listEl.firstChild;
      searchToken++;
      listEl.innerHTML = '';
      btn.disabled = false;
      if (had) status.textContent = 'Area cambiata: cerca di nuovo le versioni storiche.';
    });

    btn.addEventListener('click', async () => {
      const bbox = areaPayload(form).bbox;
      const token = ++searchToken;
      btn.disabled = true;
      status.textContent = 'Cerco nell\'archivio Wayback le versioni con un\'immagine diversa (può richiedere una ventina di secondi)...';
      listEl.innerHTML = '';
      try {
        const data = await catalogRequest({ action: 'wayback', bbox });
        if (token !== searchToken) return;
        const versions = data.versions || [];
        status.textContent = versions.length
          ? versions.length + ' versioni dell\'archivio con tasselli diversi: leggo la data reale di ciascuna...'
          : 'Nessuna versione storica trovata per quest\'area.';
        if (!versions.length) return;
        listEl.innerHTML = `<div class="table-responsive pass-table"><table><thead><tr>
            <th>Versione archivio</th><th>Immagine del</th><th>Dettagli</th><th></th>
          </tr></thead><tbody>${versions.map((v) => `<tr data-release="${esc(v.release)}">
            <td>${esc(itDate(v.date))}</td><td class="wb-date hint">…</td><td class="wb-detail hint"></td>
            <td><button type="button" class="btn btn-sm wayback-dl-btn" data-release="${esc(v.release)}">Scarica</button></td>
          </tr>`).join('')}</tbody></table></div>`;
        listEl.querySelectorAll('.wayback-dl-btn').forEach((b) => {
          b.addEventListener('click', () => runFetch(form, { wayback_release: parseInt(b.dataset.release, 10) }));
        });
        // Date reali: una richiesta per versione, al massimo 4 alla volta.
        const queue = versions.slice();
        const signatures = {};
        const worker = async () => {
          while (queue.length && token === searchToken) {
            const v = queue.shift();
            const row = listEl.querySelector(`tr[data-release="${CSS.escape(String(v.release))}"]`);
            try {
              const info = await catalogRequest({ action: 'wayback_imagery', bbox, release: v.release });
              signatures[v.release] = info.signature || null;
              row.querySelector('.wb-date').textContent = info.date_min === info.date_max
                ? itDate(info.dominant_date)
                : itDate(info.date_min) + ' – ' + itDate(info.date_max);
              row.querySelector('.wb-date').classList.remove('hint');
              row.querySelector('.wb-detail').textContent = info.detail || '';
            } catch (err) {
              row.querySelector('.wb-date').textContent = 'non disponibile';
            }
          }
        };
        await Promise.all([worker(), worker(), worker(), worker()]);
        if (token !== searchToken) return;

        // Versioni consecutive con la stessa acquisizione (rielaborata, o col
        // fornitore rinominato): una riga sola, la versione più recente.
        let kept = null;
        let groups = 0;
        versions.forEach((v) => {
          const row = listEl.querySelector(`tr[data-release="${CSS.escape(String(v.release))}"]`);
          const sig = signatures[v.release];
          if (kept && sig && sig === signatures[kept.release]) {
            row.style.display = 'none';
            kept.same.push(itDate(v.date));
            return;
          }
          if (kept && kept.same.length) {
            kept.row.querySelector('td').title = 'Stessa immagine anche nelle versioni del ' + kept.same.join(', ');
            kept.row.querySelector('td').textContent += ' (+' + kept.same.length + ')';
          }
          kept = { release: v.release, row, same: [] };
          groups++;
        });
        if (kept && kept.same.length) {
          kept.row.querySelector('td').title = 'Stessa immagine anche nelle versioni del ' + kept.same.join(', ');
          kept.row.querySelector('td').textContent += ' (+' + kept.same.length + ')';
        }
        status.textContent = groups + ' immagini diverse nell\'archivio al centro dell\'area, dalla più recente'
          + (groups < versions.length ? ' (' + versions.length + ' versioni: quelle con la stessa acquisizione sono raggruppate, "+N" sulla prima).' : '.');
      } catch (err) {
        if (token === searchToken) status.textContent = 'Errore: ' + err.message;
      } finally {
        if (token === searchToken) btn.disabled = false;
      }
    });
  })();

  // ---------- Lavori in corso (vedi Job.php) ----------
  // Riaprendo la pagina si ritrovano i lavori dello studio ancora in corso
  // (scaricamenti, confronti, rilevamenti avviati prima): avanzamento e, a
  // lavoro finito, un invito ad aggiornare la pagina per vederne il frutto.
  (async function resumeJobs() {
    let jobs = [];
    try {
      const res = await fetch('api/jobs.php?study_id=' + encodeURIComponent(window.ORBITALEYE.studyId));
      jobs = (await res.json()).jobs || [];
    } catch (e) { return; }
    if (!jobs.length) return;
    const box = document.createElement('div');
    box.className = 'jobs-box';
    box.innerHTML = '<strong>⏳ Lavori in corso</strong>';
    const anchorEl = document.querySelector('.grid.grid-2');
    if (!anchorEl) return;
    anchorEl.parentNode.insertBefore(box, anchorEl);
    let finished = 0;
    jobs.forEach((job) => {
      const row = document.createElement('div');
      row.className = 'hint';
      const label = document.createElement('span');
      label.textContent = (job.label || job.type) + ': ';
      const st = document.createElement('span');
      row.append(label, st);
      box.appendChild(row);
      waitJob(job, st).then(() => {
        st.textContent = 'completato.';
      }).catch((err) => {
        st.textContent = 'non riuscito — ' + err.message;
      }).finally(() => {
        if (++finished === jobs.length) {
          const btn = document.createElement('button');
          btn.type = 'button';
          btn.className = 'btn btn-sm';
          btn.style.marginTop = '6px';
          btn.textContent = '↻ Aggiorna la pagina';
          btn.addEventListener('click', () => window.location.reload());
          box.appendChild(btn);
        }
      });
    });
  })();

  // ---------- Storico dell'area (vedi AreaHistory.php) ----------
  (function setupAreaHistory() {
    const panel = $('#area-history-panel');
    if (!panel) return;
    const tableEl = $('#area-history-table'), chartEl = $('#area-history-chart');
    const status = $('#area-history-status'), detectAllBtn = $('#area-history-detect-all');
    const studyId = window.ORBITALEYE.studyId;
    let rows = [], classes = {}, zones = [], zoneId = '', series = 'velivoli';
    // Serie del grafico: gruppo di classi con colore.
    const SERIES = {
      velivoli: [['plane', 'aerei', '#ff4fd8'], ['helicopter', 'elicotteri', '#ffb020']],
      navi: [['ship', 'navi', '#4fc3ff']],
      veicoli: [['large vehicle', 'veicoli grandi', '#9be15d'], ['small vehicle', 'veicoli piccoli', '#c8c8c8']],
    };
    // Zone di conteggio (StudyZone): selettore sopra la tabella; con una
    // zona scelta tabella e grafico contano solo gli oggetti al suo interno.
    const zoneBar = document.createElement('div');
    zoneBar.className = 'tag-row';
    zoneBar.style.margin = '6px 0';
    tableEl.parentNode.insertBefore(zoneBar, tableEl);

    // Conteggi della ripresa per la vista attuale (area intera o zona), con
    // la copertura della zona ('full', 'partial', 'none').
    function countsOf(r) {
      if (!zoneId) return { counts: r.counts, coverage: 'full' };
      const z = r.zones && r.zones[zoneId];
      if (!r.counts) return { counts: null, coverage: 'full' };
      if (!z) return { counts: null, coverage: 'nogeo' };
      return { counts: z.counts, coverage: z.coverage };
    }

    function renderZoneBar() {
      const seriesSel = `<label class="hint" for="area-history-series">Grafico:</label>
        <select id="area-history-series">${Object.keys(SERIES).map((k) => `<option value="${k}"${k === series ? ' selected' : ''}>${k}</option>`).join('')}</select>`;
      if (!zones.length) {
        zoneBar.innerHTML = seriesSel + ' <span class="hint">Per contare gli oggetti in una parte dell\'area (un piazzale, una banchina, un deposito), disegna un rettangolo o un poligono su una ripresa e usa ▦ nell\'elenco delle annotazioni.</span>';
        zoneBar.querySelector('#area-history-series').addEventListener('change', (e) => { series = e.target.value; renderChart(); });
        return;
      }
      zoneBar.innerHTML = seriesSel + ` <label class="hint" for="area-history-zone">Conteggi per:</label>
        <select id="area-history-zone"><option value="">tutta l'area di ogni ripresa</option>${zones.map((z) => `<option value="${z.id}"${String(z.id) === zoneId ? ' selected' : ''}>zona: ${esc(z.name)}</option>`).join('')}</select>
        ${zoneId ? '<button type="button" class="btn btn-sm btn-danger" id="area-history-zone-del" title="Elimina questa zona di conteggio">✕ zona</button>' : ''}`;
      zoneBar.querySelector('#area-history-zone').addEventListener('change', (e) => { zoneId = e.target.value; renderZoneBar(); renderTable(); renderChart(); });
      zoneBar.querySelector('#area-history-series').addEventListener('change', (e) => { series = e.target.value; renderChart(); });
      const del = zoneBar.querySelector('#area-history-zone-del');
      if (del) {
        del.addEventListener('click', async () => {
          const z = zones.find((x) => String(x.id) === zoneId);
          if (!z || !window.confirm('Eliminare la zona di conteggio "' + z.name + '"? Le annotazioni restano.')) return;
          const res = await fetch('api/zones.php', { method: 'DELETE', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ id: z.id }) });
          if (!res.ok) { status.textContent = 'Zona non eliminata.'; return; }
          zoneId = '';
          await load();
        });
      }
    }

    function typesText(types) {
      return Object.entries(types || {}).map(([t, n]) => (n > 1 ? `${t} ×${n}` : t)).join(', ');
    }

    function renderChart() {
      const pts = rows.map((r) => ({ ...r, counts: countsOf(r).counts, partial: countsOf(r).coverage === 'partial' })).filter((r) => r.counts && r.date);
      if (pts.length < 1) {
        chartEl.innerHTML = '<div class="hint">Il grafico compare quando almeno una ripresa con data nota ha un rilevamento automatico.</div>';
        return;
      }
      const W = 700, H = 170, L = 34, R = 10, T = 12, B = 28;
      const t = (d) => Date.parse(d + 'T00:00:00Z');
      const t0 = Math.min(...pts.map((p) => t(p.date))), t1 = Math.max(...pts.map((p) => t(p.date)));
      const span = Math.max(t1 - t0, 30 * 86400000);
      const x = (d) => L + (pts.length === 1 ? (W - L - R) / 2 : ((t(d) - t0) / span) * (W - L - R));
      const ser = SERIES[series];
      const maxV = Math.max(1, ...pts.map((p) => Math.max(...ser.map(([k]) => p.counts[k] || 0))));
      const y = (v) => H - B - (v / maxV) * (H - T - B);
      let svg = `<svg viewBox="0 0 ${W} ${H}" style="width:100%; max-width:${W}px; height:auto;" role="img" aria-label="${esc(series)} rilevati nel tempo">`;
      svg += `<line x1="${L}" y1="${H - B}" x2="${W - R}" y2="${H - B}" stroke="var(--line-bright)"/>`;
      [0, Math.ceil(maxV / 2), maxV].forEach((v) => {
        svg += `<text x="${L - 6}" y="${y(v) + 3}" fill="var(--text-muted)" font-size="10" text-anchor="end">${v}</text>`
          + `<line x1="${L}" y1="${y(v)}" x2="${W - R}" y2="${y(v)}" stroke="var(--line)" stroke-dasharray="2 3"/>`;
      });
      const years = new Set();
      pts.forEach((p) => {
        const px = x(p.date), bw = 10 / ser.length;
        ser.forEach(([k, label, color], j) => {
          const v = p.counts[k] || 0;
          svg += `<rect x="${px - 5 + j * bw}" y="${y(v)}" width="${bw}" height="${y(0) - y(v)}" fill="${color}"${p.partial ? ' fill-opacity="0.45"' : ''}><title>${esc(p.date)}: ${v} ${label}${p.partial ? ' (zona coperta solo in parte)' : ''}</title></rect>`;
        });
        years.add(p.date.slice(0, 4));
      });
      [...years].forEach((yr) => {
        const d = Math.max(t0, Date.parse(yr + '-01-01T00:00:00Z'));
        const px = pts.length === 1 ? x(pts[0].date) : L + ((d - t0) / span) * (W - L - R);
        svg += `<text x="${px}" y="${H - 10}" fill="var(--text-muted)" font-size="10" text-anchor="middle">${yr}</text>`;
      });
      svg += '</svg><div class="hint">' + ser.map(([, label, color]) => `<span style="color:${color};">■</span> ${label}`).join(' &nbsp; ')
        + ' — per data reale dell\'immagine' + (zoneId ? ', nella zona scelta (barre chiare: ripresa che copre la zona solo in parte)' : '') + '</div>';
      chartEl.innerHTML = svg;
    }

    function renderTable() {
      if (!rows.length) { tableEl.innerHTML = '<div class="empty-state">Nessuna ripresa in questo studio.</div>'; return; }
      const cls = Object.keys(classes);
      tableEl.innerHTML = '<div class="table-responsive"><table><thead><tr><th>Immagine del</th><th>Ripresa</th>'
        + cls.map((k) => `<th>${esc(classes[k])}</th>`).join('') + '<th>Tipi identificati</th><th></th></tr></thead><tbody>'
        + rows.map((r) => {
          const view = countsOf(r);
          const partial = view.coverage === 'partial' ? ' <span class="hint" title="La ripresa copre solo una parte della zona: conteggio parziale">*</span>' : '';
          const cells = view.counts ? cls.map((k) => `<td>${view.counts[k]}${partial}</td>`).join('')
            : `<td colspan="${cls.length}" class="hint">${!r.counts ? (r.detectable ? 'non ancora rilevato' : 'risoluzione insufficiente (' + String(r.mpp).replace('.', ',') + ' m/pixel)')
              : (view.coverage === 'none' ? 'la ripresa non copre la zona' : 'ripresa senza coordinate: zona non applicabile')}</td>`;
          const action = r.detectable
            ? `<button type="button" class="btn btn-sm hist-detect-btn" data-id="${r.capture_id}" title="${r.counts ? 'Ripeti il rilevamento' : 'Esegui il rilevamento automatico'}">${r.counts ? '↻' : '🎯'}</button>`
            : '';
          return `<tr><td>${r.date ? esc(r.date.split('-').reverse().join('/')) : '—'}</td>
            <td><a href="analyze_capture.php?id=${r.capture_id}" title="Apri nella vista di analisi">${esc(r.label)}</a> <span class="hint">${esc(r.source)}</span>${r.verification ? ` <span class="badge badge-green" title="I conteggi tengono conto delle tue verifiche">✓ ${esc(r.verification)}</span>` : ''}</td>
            ${cells}<td>${esc(typesText(r.types)) || '<span class="hint">—</span>'}</td><td>${action}</td></tr>`;
        }).join('') + '</tbody></table></div>';
      tableEl.querySelectorAll('.hist-detect-btn').forEach((b) => b.addEventListener('click', async () => {
        b.disabled = true;
        status.textContent = 'Rilevamento in corso…';
        const err = await detectOne(+b.dataset.id, status);
        status.textContent = err ? 'Errore: ' + err : 'Fatto.';
        await load();
      }));
      const missing = rows.filter((r) => r.detectable && !r.counts).length;
      detectAllBtn.style.display = missing ? '' : 'none';
      detectAllBtn.textContent = '🎯 Rileva sulle riprese mancanti (' + missing + ')';
    }

    async function detectOne(captureId, statusEl) {
      try {
        await runJob('detect', { capture_id: captureId, confidence: 0.25, label: 'Rilevamento' }, statusEl);
        return null;
      } catch (e) {
        return e.message;
      }
    }

    async function load() {
      try {
        const res = await fetch('api/area_history.php?study_id=' + encodeURIComponent(studyId));
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        rows = data.rows || [];
        classes = data.classes || {};
        zones = data.zones || [];
        if (zoneId && !zones.some((z) => String(z.id) === zoneId)) zoneId = '';
        renderZoneBar();
        renderTable();
        renderChart();
      } catch (e) {
        tableEl.innerHTML = '<div class="hint">Storico non disponibile: ' + esc(e.message) + '</div>';
      }
    }

    detectAllBtn.addEventListener('click', async () => {
      const todo = rows.filter((r) => r.detectable && !r.counts);
      if (!todo.length || detectAllBtn.disabled) return;
      detectAllBtn.disabled = true;
      let errors = 0;
      for (let i = 0; i < todo.length; i++) {
        const step = document.createElement('span');
        status.textContent = `Rilevamento ${i + 1} di ${todo.length} (${todo[i].label}): `;
        status.appendChild(step);
        if (await detectOne(todo[i].capture_id, step)) errors++;
      }
      status.textContent = 'Completato' + (errors ? `, ${errors} non riusciti` : '') + '.';
      detectAllBtn.disabled = false;
      await load();
    });

    load();
  })();

  // ---------- Scaricamento automatico pianificato (vedi ScheduledDownload.php
  // + cli/run_scheduled_downloads.php) — stessa area/form di sopra, un
  // pannello indipendente per attivare il controllo periodico e vedere le
  // pianificazioni già attive per questa sezione. ----------
  $$('.fetch-form').forEach((form) => {
    const panel = form.querySelector('.schedule-panel');
    if (!panel) return;
    const toggle = panel.querySelector('.schedule-toggle');
    const saveBtn = panel.querySelector('.schedule-save-btn');
    const status = panel.querySelector('.schedule-status');
    const listEl = panel.querySelector('.schedule-list');
    // La sezione Copernicus cambia fonte (Sentinel-2 / Sentinel-1): letta
    // al momento dell'uso, non fissata qui.
    const currentSource = () => form.dataset.source;
    const sourceNames = { sentinelhub: 'Sentinel-2', sentinel1: 'Sentinel-1', esri: 'Esri' };

    toggle.addEventListener('change', () => {
      panel.querySelectorAll('.schedule-fields').forEach((el) => (el.style.display = toggle.checked ? '' : 'none'));
      saveBtn.style.display = toggle.checked ? '' : 'none';
    });
    form.addEventListener('sourcechange', () => loadSchedules());

    function renderScheduleList(schedules) {
      const source = currentSource();
      const mine = schedules.filter((s) => s.source === source);
      if (!mine.length) { listEl.innerHTML = ''; return; }
      listEl.innerHTML = '<div class="hint" style="margin-bottom:6px;">Pianificazioni ' + esc(sourceNames[source] || source) + ' per quest\'area:</div>' + mine.map((s) => {
        const lastResultLabel = { new: '✓ nuova ripresa', duplicate: '= scartata (duplicato)', no_new: '= niente di nuovo', pending: '… aggiornamento da confermare', error: '✕ errore' }[s.last_result] || 'in attesa del primo controllo';
        const lastRun = s.last_run_at ? new Date(s.last_run_at.replace(' ', 'T') + 'Z').toLocaleString('it-IT') : 'mai eseguita';
        return `<div class="hint" style="display:flex; justify-content:space-between; align-items:center; gap:8px; padding:6px 0; border-bottom:1px solid var(--line);">
          <span>Ogni ${s.interval_days} giorni · ultimo controllo: ${lastRun} (${lastResultLabel})${s.is_active ? '' : ' · <b>disattivata</b>'}</span>
          <span style="display:flex; gap:4px;">
            <button type="button" class="btn btn-sm sched-toggle-btn" data-id="${s.id}">${s.is_active ? 'Sospendi' : 'Riattiva'}</button>
            <button type="button" class="btn btn-sm btn-danger sched-delete-btn" data-id="${s.id}">Elimina</button>
          </span>
        </div>`;
      }).join('');
      listEl.querySelectorAll('.sched-toggle-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
          await fetch('api/schedule_download.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'toggle', id: parseInt(btn.dataset.id, 10) }),
          });
          loadSchedules();
        });
      });
      listEl.querySelectorAll('.sched-delete-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
          if (!confirm('Eliminare questa pianificazione? Le riprese già scaricate restano, solo il controllo automatico si ferma.')) return;
          await fetch('api/schedule_download.php', {
            method: 'POST', headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ action: 'delete', id: parseInt(btn.dataset.id, 10) }),
          });
          loadSchedules();
        });
      });
    }

    async function loadSchedules() {
      try {
        const res = await fetch('api/schedule_download.php?study_id=' + encodeURIComponent(form.querySelector('[name=study_id]').value));
        const data = await res.json();
        renderScheduleList(data.schedules || []);
      } catch (e) { /* pannello secondario: un errore qui non deve interrompere il resto della pagina */ }
    }
    loadSchedules();

    saveBtn.addEventListener('click', async () => {
      // Un doppio clic creava due pianificazioni, ognuna col proprio primo
      // scaricamento di base.
      if (saveBtn.disabled) return;
      if (typeof normalizeAreaFields === 'function') normalizeAreaFields(form);
      const fd = new FormData(form);
      const intervalUnit = parseInt(panel.querySelector('.schedule-interval-unit').value, 10);
      const intervalValue = parseInt(panel.querySelector('.schedule-interval-value').value, 10) || 1;
      const source = currentSource();
      const thresholdInput = panel.querySelector('.schedule-threshold');
      const payload = {
        action: 'create',
        study_id: parseInt(fd.get('study_id'), 10),
        source,
        bbox: [fd.get('min_lon'), fd.get('min_lat'), fd.get('max_lon'), fd.get('max_lat')],
        interval_days: intervalValue * intervalUnit,
        // 0 è un valore valido ("tieni ogni ripresa, anche identica"): con
        // "|| 0.5" diventava in silenzio 0.5%. Le pianificazioni Copernicus
        // non la usano (ogni passaggio nuovo si tiene).
        duplicate_threshold: (() => {
          const v = thresholdInput ? parseFloat(thresholdInput.value) : NaN;
          return (Number.isFinite(v) ? v : 0.5) / 100;
        })(),
      };
      const rotationRaw = fd.has('rotation') ? parseFloat(fd.get('rotation')) : 0;
      if (rotationRaw) payload.rotation = rotationRaw;
      if (source === 'sentinelhub' || source === 'sentinel1') {
        const windowInput = panel.querySelector('.schedule-window-days');
        payload.date_window_days = windowInput ? (parseInt(windowInput.value, 10) || 30) : 30;
      }
      if (source === 'sentinelhub') payload.max_cloud_coverage = fd.get('max_cloud_coverage');

      status.textContent = 'Attivo la pianificazione e scarico la prima ripresa di base (può richiedere qualche secondo)...';
      saveBtn.disabled = true;
      try {
        const res = await fetch('api/schedule_download.php', {
          method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(payload),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        status.textContent = data.warning || 'Pianificazione attiva.';
        toggle.checked = false;
        panel.querySelectorAll('.schedule-fields').forEach((el) => (el.style.display = 'none'));
        saveBtn.style.display = 'none';
        loadSchedules();
        if (!data.warning) reloadWhenFree(status, 'Pianificazione attiva.', 600);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      } finally {
        saveBtn.disabled = false;
      }
    });
  });

  // ---------- Range input live values ----------
  const rangeBindings = [
    ['opt-threshold', 'val-threshold'],
    ['opt-minarea', 'val-minarea'],
    ['opt-morph', 'val-morph'],
    ['opt-alpha', 'val-alpha'],
    ['opt-gamma', 'val-gamma'],
    ['opt-sharpen-amount', 'val-sharpen'],
    ['opt-desaturate-amount', 'val-desaturate'],
    ['opt-clahe-clip', 'val-clahe-clip'],
    ['opt-clahe-grid', 'val-clahe-grid'],
  ];
  rangeBindings.forEach(([inputId, outId]) => {
    const input = $('#' + inputId);
    const out = $('#' + outId);
    if (input && out) input.addEventListener('input', () => (out.textContent = input.value));
  });

  // Solo gli slider di enhancement pre-analisi (non le soglie di
  // sensibilità threshold/minarea/morph/alpha, che hanno già i loro preset
  // dedicati poco sopra e non vanno toccate da questo pulsante).
  const optEnhanceDefaults = [
    ['opt-gamma', 'val-gamma', '1.0'],
    ['opt-sharpen-amount', 'val-sharpen', '1.0'],
    ['opt-desaturate-amount', 'val-desaturate', '1.0'],
    ['opt-clahe-clip', 'val-clahe-clip', '2.0'],
    ['opt-clahe-grid', 'val-clahe-grid', '8'],
  ];
  const optResetBtn = $('#opt-values-reset-btn');
  if (optResetBtn) {
    optResetBtn.addEventListener('click', () => {
      optEnhanceDefaults.forEach(([inputId, outId, def]) => {
        const input = $('#' + inputId);
        const out = $('#' + outId);
        if (input) input.value = def;
        if (out) out.textContent = def;
      });
    });
  }

  // ---------- Preset di sensibilità ----------
  $$('.sensitivity-preset').forEach((btn) => {
    btn.addEventListener('click', () => {
      const map = [
        ['opt-threshold', 'val-threshold', btn.dataset.threshold],
        ['opt-minarea', 'val-minarea', btn.dataset.minarea],
        ['opt-morph', 'val-morph', btn.dataset.morph],
      ];
      map.forEach(([inputId, outId, value]) => {
        const input = $('#' + inputId);
        const out = $('#' + outId);
        input.value = value;
        out.textContent = value;
      });
      $('#opt-otsu').checked = false;
    });
  });

  // ---------- Run comparison ----------
  const runBtn = $('#run-compare-btn');
  if (runBtn) {
    runBtn.addEventListener('click', async () => {
      if (!state.selectedA || !state.selectedB) return;
      if (state.alignMode === 'manual' && state.manualControlPoints.length < 3) {
        $('#compare-status').textContent = 'Servono almeno 3 punti di controllo salvati per usare l\'allineamento manuale su questa coppia di riprese.';
        return;
      }
      const status = $('#compare-status');
      runBtn.disabled = true;
      status.textContent = 'Elaborazione in corso: allineamento, calcolo differenze, filtri...';

      const payload = {
        study_id: window.ORBITALEYE.studyId,
        capture_a_id: state.selectedA,
        capture_b_id: state.selectedB,
        align: $('#opt-align').checked,
        align_mode: state.alignMode,
        diff_method: $('#opt-diff-method').value,
        threshold: $('#opt-threshold').value,
        use_otsu: $('#opt-otsu').checked,
        morph_kernel: $('#opt-morph').value,
        open_iterations: 1,
        close_iterations: 2,
        min_blob_area: $('#opt-minarea').value,
        objects: $('#opt-objects') ? $('#opt-objects').checked : true,
        zone_id: $('#opt-zone') && $('#opt-zone').value ? +$('#opt-zone').value : null,
        mask_clouds: $('#opt-mask-clouds') ? $('#opt-mask-clouds').checked : true,
        overlay_alpha: $('#opt-alpha').value,
        title: $('#result-title') ? $('#result-title').value : '',
        enhance: {
          white_balance: $('#opt-wb').checked,
          denoise: $('#opt-denoise').checked,
          denoise_method: $('#opt-denoise-method').value,
          denoise_strength: $('#opt-denoise-strength').value,
          clahe: $('#opt-clahe').checked,
          clahe_clip: $('#opt-clahe-clip').value,
          clahe_grid: $('#opt-clahe-grid').value,
          hist_eq: $('#opt-hist-eq').checked,
          gamma_enabled: $('#opt-gamma-enabled').checked,
          gamma: $('#opt-gamma').value,
          sharpen: $('#opt-sharpen').checked,
          sharpen_amount: $('#opt-sharpen-amount').value,
          desaturate: $('#opt-desaturate').checked,
          desaturate_amount: $('#opt-desaturate-amount').value,
        },
      };

      try {
        payload.label = 'Confronto';
        const data = await runJob('compare', payload, status);
        status.textContent = 'Completato.';
        renderResult({
          comparisonId: data.comparison_id,
          // Gli id con cui è stata FATTA la richiesta, non la selezione
          // attuale: se nel frattempo l'analista ha cambiato riprese, il
          // risultato non deve essere attribuito alla nuova coppia.
          captureAId: payload.capture_a_id,
          captureBId: payload.capture_b_id,
          stats: data.stats,
          regions: data.regions,
          urls: data.urls,
          registration: data.registration,
          params: data.params,
          objects: data.objects,
        });
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      } finally {
        runBtn.disabled = false;
      }
    });
  }

  // ---------- Load a past comparison from history ----------
  window.loadComparison = function (comparisonId) {
    const cmp = window.ORBITALEYE.comparisons.find((c) => parseInt(c.id, 10) === comparisonId);
    if (!cmp) return;
    const urls = {};
    Object.keys(cmp.result_paths).forEach((k) => {
      urls[k] = window.ORBITALEYE.mediaBase + encodeURIComponent(cmp.result_paths[k]);
    });
    // Fondamentale: senza questo, "Originale A/B" e il visore A/B non
    // sanno più quali riprese sono state usate (restano su null), quindi
    // falliscono silenziosamente o mostrano la stessa immagine due volte.
    state.selectedA = parseInt(cmp.capture_a_id, 10);
    state.selectedB = parseInt(cmp.capture_b_id, 10);
    renderResult({
      comparisonId: cmp.id,
      captureAId: state.selectedA,
      captureBId: state.selectedB,
      stats: cmp.stats,
      regions: cmp.regions,
      urls,
      registration: (() => { try { return JSON.parse(cmp.registration_json || 'null'); } catch (e) { return null; } })(),
      params: (() => { try { return JSON.parse(cmp.params_json || 'null'); } catch (e) { return null; } })(),
      objects: (() => { try { return JSON.parse(cmp.objects_json || 'null'); } catch (e) { return null; } })(),
    });
    refreshSelectionUI();
    $('#result-title').value = cmp.title || '';
    $('#results-panel').scrollIntoView({ behavior: 'smooth' });
  };

  // Come sono state allineate le due riprese (vedi ComparisonRunner).
  const ALIGN_LABELS = {
    'geo': ['dalle coordinate', 'Allineate dalle coordinate geografiche delle due riprese.'],
    'geo+ecc': ['coordinate + immagini', 'Allineate dalle coordinate geografiche, poi rifinite confrontando le immagini.'],
    'orb+ecc': ['dalle immagini', 'Allineate cercando punti in comune nelle due immagini, con rifinitura.'],
    'orb': ['dalle immagini', 'Allineate cercando punti in comune nelle due immagini.'],
    'ecc-affine': ['dalle immagini (correlazione)', 'Allineate massimizzando la correlazione fra le due immagini: verifica a vista.'],
    'manual-affine': ['punti manuali', 'Allineate con i punti di controllo indicati a mano.'],
    'manual-homography': ['punti manuali', 'Allineate con i punti di controllo indicati a mano.'],
    'none': ['non riuscito', 'Nessun allineamento affidabile trovato: le differenze possono dipendere dal disallineamento. Prova i punti di controllo.'],
    'skipped': ['disattivato', 'Allineamento disattivato: le riprese sono confrontate così come sono.'],
  };
  function alignTile(reg) {
    if (!reg || !reg.method) return '';
    let [label, tip] = ALIGN_LABELS[reg.method] || [reg.method, ''];
    // Come Comparison::alignmentDoubtful.
    const doubtful = reg.doubtful || (/^orb/.test(reg.method) && !(reg.confidence >= 0.35));
    if (doubtful) {
      label += ', incerto';
      tip += ' Le due immagini si somigliano poco: controlla con la tendina che strade ed edifici coincidano, o indica i punti di controllo.';
    }
    const warn = doubtful || reg.method === 'none' || reg.method === 'ecc-affine';
    return `<div class="stat-tile" title="${esc(tip)}"><div class="value" style="font-size:16px;${warn ? ' color:var(--amber);' : ''}">${esc(label)}</div><div class="label">Allineamento</div></div>`;
  }

  // Metodo di confronto effettivo (vedi ComparisonRunner::DIFF_METHODS).
  const DIFF_LABELS = {
    robust: ['robusto', 'Colori uniformati e confronto di colore e luminosità a celle di qualche metro: non risente della trama del terreno né di piccoli scarti fra le fonti, ma non vede oggetti più piccoli della scala.'],
    ssim: ['SSIM', 'Struttura locale pixel per pixel.'],
    absdiff: ['differenza assoluta', 'Differenza diretta dei pixel.'],
  };
  function methodTile(params) {
    if (!params || !params.diff_method) return '';
    const [label, tip] = DIFF_LABELS[params.diff_method] || [params.diff_method, ''];
    const scale = params.diff_method === 'robust' && params.analysis_scale_m
      ? ' · ' + String(params.analysis_scale_m).replace('.', ',') + ' m' : '';
    return `<div class="stat-tile" title="${esc(tip)}"><div class="value" style="font-size:16px;">${esc(label + scale)}</div><div class="label">Confronto</div></div>`;
  }

  function cloudTile(s) {
    if (s.cloud_excluded_ratio == null) return '';
    return `<div class="stat-tile" title="Area coperta da nuvole, veli o ombre in una delle due riprese: non confrontata, e non contata nella percentuale."><div class="value">${(s.cloud_excluded_ratio * 100).toFixed(1).replace('.', ',')}%</div><div class="label">Escluso per nuvole</div></div>`;
  }

  // Quanto ci si può fidare della percentuale: lo SSIM sotto il metro e le
  // variazioni su gran parte dell'area vanno dette prima che il numero
  // venga letto o pubblicato come cambiamento reale.
  function reliabilityNotes(result) {
    const p = result.params || {};
    const s = result.stats || {};
    const mpp = p.mpp_x && p.mpp_y ? Math.max(p.mpp_x, p.mpp_y) : null;
    const notes = [];
    if ((p.diff_method === 'ssim' || p.diff_method === 'absdiff') && mpp && mpp < 1.5) {
      notes.push('⚠ Confronto pixel per pixel su riprese ad alta risoluzione (' + mpp.toFixed(2).replace('.', ',')
        + ' m/pixel): fra epoche o sensori diversi la trama del terreno e scarti di 1–2 m bastano a far risultare '
        + 'cambiata quasi tutta l\'area. Usa il metodo Automatico o Robusto.');
    }
    const unknownClouds = p.clouds_unknown || [];
    if (unknownClouds.length) {
      notes.push('⚠ Nuvole non note per ' + (unknownClouds.length === 2 ? 'le due riprese Sentinel-2' : 'la ripresa Sentinel-2 ' + unknownClouds[0])
        + ' (ritaglio, o scaricata prima che venissero salvate): nuvole e ombre possono risultare come cambiamenti. '
        + 'Riscaricala per escluderle.');
    }
    // Dettaglio reale molto diverso: il servizio porta entrambe a quello più
    // grossolano, e ciò che si vede solo nella più nitida non viene confrontato.
    const resA = p.res_a_m, resB = p.res_b_m;
    if (resA && resB && Math.max(resA, resB) / Math.min(resA, resB) > 2) {
      const m = (v) => String(Math.round(v * 100) / 100).replace('.', ',') + ' m';
      notes.push('⚠ Dettaglio reale molto diverso (A ' + m(resA) + ', B ' + m(resB) + '): il confronto avviene al dettaglio '
        + 'della più grossolana, quindi ciò che è più piccolo non viene visto.');
    }
    if (p.zone_name) notes.push('ℹ Limitato alla zona "' + p.zone_name + '": percentuali, superfici e oggetti valgono solo lì dentro.');
    if (s.changed_ratio > 0.35) {
      notes.push('⚠ Risulta variata una quota molto ampia dell\'area (' + Math.round(s.changed_ratio * 100) + '%): oltre ai cambiamenti reali '
        + 'possono contare stagione e vegetazione, ombre e angolo di vista. Verifica con il visore A/B prima di '
        + 'trarre conclusioni o pubblicare.');
    }
    if (p.diff_method === 'robust' && notes.length === 0 && s.changed_ratio > 0) {
      notes.push('ℹ Confronto a celle di ' + String(p.analysis_scale_m || 2).replace('.', ',') + ' m: oggetti più piccoli '
        + '(veicoli) possono sfuggire; ombre, inclinazione degli edifici e vegetazione possono comparire come variazioni.');
    }
    return notes;
  }

  // ---------- Confronto per oggetti (vedi ObjectChange.php) ----------
  const OBJECT_STATUS = {
    appeared: { label: 'comparso', sign: '+', color: '#3dff8a' },
    disappeared: { label: 'sparito', sign: '−', color: '#ff3d5a' },
    unchanged: { label: 'rimasto', sign: '=', color: '#9aa4b2' },
  };
  // Bruciato, vegetazione e acqua in ettari (vedi IndexChange.php).
  function indexSize(o) {
    return o.area_m2 == null ? (o.share * 100).toFixed(1).replace('.', ',') + '%'
      : o.area_m2 >= 10000 ? (o.area_m2 / 10000).toLocaleString('it-IT', { maximumFractionDigits: o.area_m2 >= 1e6 ? 0 : 1 }) + ' ha'
        : Math.round(o.area_m2).toLocaleString('it-IT') + ' m²';
  }
  /** Colori delle mappe degli indici: gli stessi di index_change.py. */
  function indexLegend(view) {
    const ix = (state.currentComparison && state.currentComparison.stats.indices) || {};
    let keys = [];
    if (view === 'burn_change' && ix.burn) {
      keys = ix.burn.classes.filter((c) => c.color).map((c) => [c.color, c.label, c]);
    } else if (view === 'vegetation_change' && ix.vegetation) {
      keys = [['#e63c3c', 'Persa', ix.vegetation.lost], ['#46c850', 'Cresciuta', ix.vegetation.grown]];
    } else if (view === 'water_change' && ix.water) {
      keys = [['#00c8ff', 'Comparsa', ix.water.appeared], ['#dc7828', 'Ritirata', ix.water.receded], ['#285a96', 'In entrambe le riprese']];
    }
    const box = $('#stage-legend');
    box.style.display = keys.length ? '' : 'none';
    box.textContent = '';
    if (keys.length) keys.push(['#464646', 'Escluso (nuvole, neve, senza dati)']);
    keys.forEach(([color, label, area]) => {
      const item = box.appendChild(document.createElement('span'));
      item.className = 'item';
      const key = item.appendChild(document.createElement('span'));
      key.className = 'key key-box';
      key.style.background = color;
      item.append(`${label}${area ? ' ' + indexSize(area) : ''}`);
    });
  }
  function indexTiles(ix) {
    if (!ix) return '';
    const size = indexSize;
    const tile = (value, label, tip) => `<div class="stat-tile" title="${esc(tip)}"><div class="value" style="font-size:16px;">${esc(value)}</div><div class="label">${esc(label)}</div></div>`;
    let out = '';
    if (ix.burn) {
      const detail = ix.burn.classes.filter((c) => c.key !== 'unburned' && c.key !== 'regrowth').map((c) => c.label + ' ' + size(c)).join(', ');
      out += tile(size(ix.burn.burned), 'Bruciato', 'Superficie con dNBR di almeno 0,27 (gravità medio-bassa o più). ' + detail + '.');
    }
    if (ix.vegetation) out += tile('−' + size(ix.vegetation.lost) + ' / +' + size(ix.vegetation.grown), 'Vegetazione', 'Superficie dove l\'NDVI è sceso o salito di almeno 0,2.');
    if (ix.water) out += tile('+' + size(ix.water.appeared) + ' / −' + size(ix.water.receded), 'Acqua', 'Superficie d\'acqua comparsa e ritirata (NDWI).');
    if (ix.snow && ix.snow.share >= 0.005) out += tile(size(ix.snow), 'Neve esclusa', 'Parte dell\'area con neve in una delle due riprese: sotto non si vede, e il disgelo sembrerebbe un incendio.');
    if (ix.reversed) out += tile('B → A', 'Verso di bruciato, vegetazione, acqua', 'La ripresa B è più vecchia della A: queste superfici dicono che cosa è cambiato da B ad A, in ordine di tempo.');
    return out;
  }

  function objectsTile(objects) {
    if (!objects) return '';
    if (!objects.available) {
      return `<div class="stat-tile" title="${esc(objects.reason || '')}"><div class="value" style="font-size:16px; color:var(--text-muted);">non disponibile</div><div class="label">Oggetti</div></div>`;
    }
    const n = { appeared: 0, disappeared: 0, unchanged: 0 };
    (objects.objects || []).forEach((o) => { n[o.status]++; });
    return `<div class="stat-tile" title="${esc(objects.summary || '')}"><div class="value" style="font-size:16px;">`
      + `<span style="color:${OBJECT_STATUS.appeared.color};">+${n.appeared}</span> `
      + `<span style="color:${OBJECT_STATUS.disappeared.color};">−${n.disappeared}</span> `
      + `<span style="color:${OBJECT_STATUS.unchanged.color};">=${n.unchanged}</span>`
      + `</div><div class="label">Oggetti</div></div>`;
  }

  function objectBox(o, img) {
    const pts = (o.polygon && o.polygon.length ? o.polygon : [o.center]);
    const xs = pts.map((p) => p[0] * img.naturalWidth);
    const ys = pts.map((p) => p[1] * img.naturalHeight);
    // Senza contorno (oggetti rimasti) si inquadra un intorno del centro.
    const pad = o.polygon && o.polygon.length ? 12 : 60;
    const x = Math.min(...xs) - pad, y = Math.min(...ys) - pad;
    return { x, y, w: Math.max(...xs) + pad - x, h: Math.max(...ys) + pad - y };
  }

  function focusObject(index, view) {
    const objects = state.currentComparison && state.currentComparison.objects;
    const o = objects && objects.objects ? objects.objects[index] : null;
    if (!o) return;
    if (view) setView(view);
    if (focusInViewer(objectBox(o, $('#stage-img')))) {
      $$('.object-item').forEach((el) => el.classList.toggle('selected', Number(el.dataset.objectIndex) === index));
      return;
    }
    whenStageReady(() => {
      const img = $('#stage-img');
      const box = objectBox(o, img);
      flashRegion(box);
      if (activeZoom && activeZoom.focusRegion) {
        activeZoom.focusRegion(box.x, box.y, box.w, box.h, img.naturalWidth, img.naturalHeight);
      }
      $$('.object-item').forEach((el) => el.classList.toggle('selected', Number(el.dataset.objectIndex) === index));
    });
  }

  function renderObjectChange(objects) {
    const section = $('#object-change-section');
    if (!section) return;
    const list = $('#object-list');
    list.innerHTML = '';
    if (!objects) {
      section.style.display = 'none';
      return;
    }
    section.style.display = '';
    const hint = $('#object-change-hint');
    if (!objects.available) {
      hint.textContent = 'Confronto per oggetti non disponibile: ' + (objects.reason || '');
      return;
    }
    hint.textContent = (objects.verified ? 'Oggetti verificati da te su entrambe le riprese' : 'Rilevamento automatico su entrambe le riprese, corretto con le tue verifiche')
      + ', confidenza ≥ ' + Math.round(objects.confidence * 100) + '%, abbinati per posizione, categoria e dimensioni. '
      + '"Rimasto" vuol dire stesso posto e misure compatibili: può essere un altro esemplare. '
      + 'Un oggetto spostato risulta sparito da un posto e comparso in un altro'
      + (objects.verified ? '.' : '; verifica a vista prima di trarre conclusioni.')
      + ((objects.objects || []).some((o) => (o.compatible || []).length) ? ' I tipi compatibili vengono dalle sole misure, che tipi molto diversi possono avere quasi uguali.' : '')
      + ((objects.notes || []).length ? ' ' + objects.notes.join(' ') : '');
    if (!(objects.objects || []).length) {
      list.innerHTML = '<div class="hint">Nessun velivolo, nave o veicolo rilevato nell\'area comune.</div>';
      return;
    }
    objects.objects.forEach((o, i) => {
      const st = OBJECT_STATUS[o.status] || OBJECT_STATUS.unchanged;
      const size = o.size_m ? ` ${String(o.size_m[0]).replace('.', ',')}×${String(o.size_m[1]).replace('.', ',')} m` : '';
      const div = document.createElement('div');
      div.className = 'region-item object-item';
      div.dataset.objectIndex = i;
      div.innerHTML = `
        <span><span style="color:${st.color}; font-weight:bold;">${st.sign} ${esc(st.label)}</span> — ${esc(o.label)}${esc(size)}`
        + (o.type ? ` <strong>${esc(o.type)}</strong>` : o.compatible
          ? ` <span style="color:var(--text-muted);">(${o.compatible.length
            ? 'compatibili per misure: ' + o.compatible.map((c) => `${esc(c.name)} ${Math.round(c.compatibility * 100)}%`).join(', ')
            : 'tipo non determinabile dalle misure'})</span>` : '')
        + (o.verified ? ' <span class="badge badge-green" title="Confermato nelle tue verifiche">✓</span>' : '')
        + `</span>
        <span style="display:flex; gap:4px; flex-wrap:wrap;">
          <button type="button" class="btn btn-sm" data-object-view="original-a" title="Mostra nella ripresa A (prima)">📷 A</button>
          <button type="button" class="btn btn-sm" data-object-view="original-b" title="Mostra nella ripresa B (dopo), allineata su A">📷 B</button>
        </span>`;
      div.addEventListener('click', (e) => {
        if (e.target.closest('button')) return;
        focusObject(i, null);
      });
      div.querySelectorAll('[data-object-view]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
          e.stopPropagation();
          focusObject(i, btn.dataset.objectView);
        });
      });
      list.appendChild(div);
    });
  }

  // Disegnati con le annotazioni (vedi redrawAnnotations), nel sistema di
  // A: lo stesso delle viste del confronto (B è allineata su A).
  function drawObjectChange(ctx, canvas) {
    const objects = state.currentComparison && state.currentComparison.objects;
    const toggle = $('#show-objects');
    if (!objects || !objects.available || !objects.objects || (toggle && !toggle.checked)) return;
    ctx.save();
    ctx.lineWidth = 2;
    ctx.font = 'bold 12px "Share Tech Mono", monospace';
    objects.objects.forEach((o) => {
      const st = OBJECT_STATUS[o.status] || OBJECT_STATUS.unchanged;
      const pts = o.polygon && o.polygon.length ? o.polygon : null;
      ctx.strokeStyle = st.color;
      ctx.fillStyle = st.color;
      ctx.shadowColor = st.color;
      ctx.shadowBlur = o.status === 'unchanged' ? 0 : 6;
      ctx.setLineDash(o.status === 'disappeared' ? [5, 4] : []);
      if (pts) {
        ctx.beginPath();
        pts.forEach((p, k) => (k ? ctx.lineTo(p[0] * canvas.width, p[1] * canvas.height) : ctx.moveTo(p[0] * canvas.width, p[1] * canvas.height)));
        ctx.closePath();
        ctx.stroke();
      } else {
        // Rimasti: solo il centro.
        ctx.beginPath();
        ctx.arc(o.center[0] * canvas.width, o.center[1] * canvas.height, 5, 0, 2 * Math.PI);
        ctx.stroke();
      }
      ctx.setLineDash([]);
      ctx.shadowBlur = 0;
      const top = pts ? Math.min(...pts.map((p) => p[1])) : o.center[1];
      ctx.fillText(st.sign + o.n, o.center[0] * canvas.width - 6, top * canvas.height - 4);
    });
    ctx.restore();
  }
  const showObjectsToggle = $('#show-objects');
  if (showObjectsToggle) showObjectsToggle.addEventListener('change', () => redrawAnnotations());

  function renderResult(result) {
    state.currentComparison = result;
    $('#results-panel').style.display = '';
    const exportBtn = $('#export-comparison-btn');
    if (exportBtn) exportBtn.href = 'export_comparison.php?id=' + result.comparisonId;
    $('#comparison-viewer-link').href = 'viewer.php?cmp=' + result.comparisonId;
    $$('#comparison-gis [data-gis]').forEach((a) => { a.href = a.dataset.gis + '&cmp=' + result.comparisonId; });

    const s = result.stats;
    const fmtArea = (m2) => (m2 >= 1e6 ? (m2 / 1e6).toFixed(2) + ' km²' : Math.round(m2).toLocaleString('it-IT') + ' m²');
    // Se la scala reale della ripresa è nota, mostra le aree in m²/km²
    // (più leggibili di "px²"); altrimenti resta il conteggio in pixel.
    const changedTile = (s.changed_area_m2 != null)
      ? `<div class="stat-tile"><div class="value">${fmtArea(s.changed_area_m2)}</div><div class="label">Area variata reale</div></div>`
      : `<div class="stat-tile"><div class="value">${s.changed_pixels}</div><div class="label">Pixel variati</div></div>`;
    const largestTile = (s.largest_region_area_m2 != null)
      ? `<div class="stat-tile"><div class="value">${fmtArea(s.largest_region_area_m2)}</div><div class="label">Regione più estesa</div></div>`
      : `<div class="stat-tile"><div class="value">${s.largest_region_area}</div><div class="label">Area regione max (px²)</div></div>`;
    $('#result-stats').innerHTML = `
      <div class="stat-tile"><div class="value">${(s.changed_ratio * 100).toFixed(2)}%</div><div class="label">Superficie variata</div></div>
      <div class="stat-tile"><div class="value">${s.num_regions}</div><div class="label">Regioni rilevate</div></div>
      ${largestTile}
      ${changedTile}
      ${alignTile(result.registration)}
      ${methodTile(result.params)}
      ${cloudTile(s)}
      ${objectsTile(result.objects)}
      ${indexTiles(s.indices)}
    `;
    // Le viste dalle bande esistono solo fra due riprese Sentinel-2 che le hanno.
    $$('#results-panel [data-needs-view]').forEach((el) => { el.style.display = result.urls[el.dataset.needsView] ? '' : 'none'; });
    const relWarn = $('#cmp-reliability-warning');
    if (relWarn) {
      const notes = reliabilityNotes(result);
      relWarn.style.display = notes.length ? '' : 'none';
      relWarn.textContent = notes.join(' ');
      const isWarning = notes.some((n) => n.startsWith('⚠'));
      relWarn.classList.toggle('alert-warning', isWarning);
      relWarn.classList.toggle('alert-info', !isWarning);
    }

    renderRegionList(result.regions);
    renderObjectChange(result.objects);
    stageZoom.reset();
    abViewer.setView({ scale: 1, cx: 0.5, cy: 0.5 });
    abLoaded = null;
    setView('overlay');
    geoBar.refresh();

    // Didascalia di default per la condivisione (vedi blocco "Condividi
    // confronto" più sotto): dati generici non sensibili (percentuale/
    // conteggio già mostrati nell'interfaccia), MAI coordinate — modificabile
    // dall'analista prima dell'invio.
    const cmpCaptionEl = $('#cmp-share-caption');
    const prov = pairProvenance(result.captureAId, result.captureBId);
    state.currentProvenance = prov;
    if (cmpCaptionEl) {
      const objs = result.objects && result.objects.available ? result.objects : null;
      cmpCaptionEl.value = `Confronto satellitare — variazione rilevata: ${(s.changed_ratio * 100).toFixed(2)}%${(result.params || {}).zone_name ? ' della zona scelta' : ''} (${s.num_regions} regioni) — OrbitalEye`
        + (objs && objs.summary ? '\nOggetti (rilevamento automatico) — ' + objs.summary + '.' : '')
        + (prov.captionLines ? '\n' + prov.captionLines : '');
    }
    const esriNotice = $('#cmp-esri-notice');
    if (esriNotice) esriNotice.style.display = prov.isEsri ? '' : 'none';

    // Due riprese della STESSA acquisizione (tipico con Esri, il cui mosaico
    // cambia di rado: scaricare la stessa area in giorni diversi restituisce
    // la stessa foto): qualunque "variazione" misurata viene da risoluzione,
    // ritaglio o elaborazione, non da un cambiamento sul terreno — e va
    // detto prima che venga letta o pubblicata come tale.
    const sameWarn = $('#same-acquisition-warning');
    if (sameWarn) {
      const all = window.ORBITALEYE.imagery || {};
      const a = all[result.captureAId], b = all[result.captureBId];
      // Stessa acquisizione, non solo stessa data: due passaggi radar dello
      // stesso giorno, o un'immagine Sentinel e una Esri con la stessa data,
      // sono foto diverse.
      const same = a && b && a.acquisition && a.acquisition === b.acquisition;
      // Radar da orbite diverse: il satellite vede le strutture da un'altra
      // direzione, e quasi tutto risulta "cambiato".
      const otherGeometry = a && b && a.view_geometry && b.view_geometry && a.view_geometry !== b.view_geometry;
      sameWarn.style.display = same || otherGeometry ? '' : 'none';
      if (same) {
        sameWarn.textContent = '⚠ Le due riprese provengono dalla stessa acquisizione ('
          + a.date.split('-').reverse().join('/') + '): le differenze rilevate sono dovute a risoluzione, '
          + 'ritaglio o elaborazione, non a cambiamenti reali sul terreno.';
      } else if (otherGeometry) {
        sameWarn.textContent = '⚠ Riprese radar da orbite diverse (' + a.view_geometry + ' / ' + b.view_geometry
          + '): il satellite vede le strutture da direzioni diverse, quindi gran parte delle differenze è dovuta '
          + 'alla geometria di vista e non a cambiamenti sul terreno. Confronta passaggi della stessa orbita.';
      }
    }
  }

  // Provenienza della coppia confrontata (date reali delle due immagini,
  // attribuzione delle fonti), dai dati preparati lato server per ogni
  // ripresa (ImageryAttribution): stesso formato di forCaptures() in PHP.
  function pairProvenance(aId, bId) {
    const all = window.ORBITALEYE.imagery || {};
    const fmt = (iso) => (iso ? iso.split('-').reverse().join('/') : 'data non nota');
    const parts = [];
    const stripParts = [];
    const credits = [];
    const sentences = [];
    let isEsri = false;
    [['Prima', aId], ['Dopo', bId]].forEach(([name, id]) => {
      const info = all[id];
      if (!info) return;
      isEsri = isEsri || !!info.is_esri;
      parts.push(name + ': ' + (info.date_label || 'data non nota'));
      stripParts.push(name + ' ' + fmt(info.date));
      if (info.credit && !credits.includes(info.credit)) credits.push(info.credit);
      if (info.credit_sentence && !sentences.includes(info.credit_sentence)) sentences.push(info.credit_sentence);
    });
    return {
      isEsri,
      strip: stripParts.concat(credits).join(' · '),
      captionLines: parts.length
        ? [parts.join('; ').replace(/^./, (c) => c.toUpperCase()) + '.'].concat(sentences).join('\n')
        : '',
    };
  }

  function renderRegionList(regions) {
    const list = $('#region-list');
    list.innerHTML = '';
    regions.forEach((r, i) => {
      const div = document.createElement('div');
      div.className = 'region-item';
      div.dataset.regionIndex = i;
      const areaLabel = (r.area_m2 != null)
        ? (r.area_m2 >= 1e6 ? (r.area_m2 / 1e6).toFixed(2) + ' km²' : Math.round(r.area_m2).toLocaleString('it-IT') + ' m²')
        : r.area + 'px²';
      div.innerHTML = `
        <span>#${i + 1} — ${r.w}×${r.h}px <span style="color:var(--text-muted);">(${areaLabel})</span></span>
        <span style="display:flex; gap:4px; flex-wrap:wrap;">
          <button type="button" class="btn btn-sm" data-jump-original="a" data-region="${i}" title="Vai alla ripresa A originale (senza filtri/overlay), zoomata su questa regione">📷 A</button>
          <button type="button" class="btn btn-sm" data-jump-original="b" data-region="${i}" title="Vai alla ripresa B originale (senza filtri/overlay), zoomata su questa regione">📷 B</button>
          <button type="button" class="btn btn-sm" data-annotate-region="${i}" title="Crea un'annotazione da questa regione rilevata">✎ Annota</button>
        </span>`;
      div.addEventListener('click', (e) => {
        if (e.target.closest('button')) return;
        selectRegion(i);
      });
      div.querySelectorAll('[data-jump-original]').forEach((btn) => {
        btn.addEventListener('click', (e) => {
          e.stopPropagation();
          jumpToOriginal(i, btn.dataset.jumpOriginal);
        });
      });
      div.querySelector('[data-annotate-region]').addEventListener('click', (e) => {
        e.stopPropagation();
        quickAnnotateRegion(i);
      });
      list.appendChild(div);
    });
  }

  // Aspetta che l'immagine dello stage principale sia effettivamente
  // caricata prima di procedere (serve quando selectRegion deve prima
  // uscire dal visore A/B, che non mostra le regioni).
  function whenStageReady(callback) {
    const img = $('#stage-img');
    if (state.currentView === 'swipe') {
      setView('overlay');
    }
    // naturalWidth da solo non basta: appena cambiata vista è ancora quello
    // dell'immagine precedente, e ciò che si disegnava spariva al caricamento.
    if (img.naturalWidth && !stageLoading) {
      callback();
      return;
    }
    // Eventi load/error invece di un'attesa attiva senza fine: se
    // l'immagine non si carica (file mancante) si rinuncia, invece di
    // interrogarla ogni 30 ms per sempre ed eseguire poi tutte le richieste
    // accumulate al primo caricamento successivo.
    const onLoad = () => { cleanup(); callback(); };
    const onError = () => cleanup();
    const cleanup = () => {
      img.removeEventListener('load', onLoad);
      img.removeEventListener('error', onError);
    };
    img.addEventListener('load', onLoad);
    img.addEventListener('error', onError);
  }

  function highlightRegionListItem(index) {
    $$('.region-item').forEach((el) => el.classList.toggle('selected', Number(el.dataset.regionIndex) === index));
    const active = $(`.region-item[data-region-index="${index}"]`);
    if (!active) return;
    // Scorre solo l'elenco: con scrollIntoView si muoveva la pagina intera, e
    // sul telefono l'immagine appena toccata scappava da sotto il dito.
    const list = active.parentElement, box = list.getBoundingClientRect(), row = active.getBoundingClientRect();
    if (row.top < box.top) list.scrollTop -= box.top - row.top;
    else if (row.bottom > box.bottom) list.scrollTop += row.bottom - box.bottom;
  }

  function selectRegion(index) {
    if (!state.currentComparison) return;
    const region = state.currentComparison.regions[index];
    if (!region) return;
    if (focusInViewer(region)) {
      highlightRegionListItem(index);
      return;
    }
    whenStageReady(() => {
      flashRegion(region);
      const img = $('#stage-img');
      if (activeZoom && activeZoom.focusRegion) {
        activeZoom.focusRegion(region.x, region.y, region.w, region.h, img.naturalWidth, img.naturalHeight);
      }
      highlightRegionListItem(index);
    });
  }

  // Nel visore A/B le regioni non si disegnano: si porta il punto al centro
  // dei due riquadri, senza uscire dalla vista. Restituisce false altrove.
  function focusInViewer(box) {
    const img = $('#stage-img');
    if (state.currentView !== 'swipe' || !img.naturalWidth) return false;
    const [w, h] = [img.naturalWidth, img.naturalHeight];
    const fit = Math.min(w / (box.w * 2.2), h / (box.h * 2.2));
    abViewer.setView({ scale: Math.max(1, Math.min(8, fit)), cx: (box.x + box.w / 2) / w, cy: (box.y + box.h / 2) / h });
    return true;
  }

  // Scorciatoia: salta direttamente alla ripresa originale (A o B, senza
  // overlay/heatmap/filtri) già zoomata sulla regione scelta — utile per
  // verificare a colpo d'occhio cosa mostra davvero la foto in quel punto,
  // senza l'evidenziazione grafica del confronto.
  function jumpToOriginal(index, which) {
    if (!state.currentComparison) return;
    const region = state.currentComparison.regions[index];
    if (!region) return;
    setView(which === 'a' ? 'original-a' : 'original-b');
    whenStageReady(() => {
      flashRegion(region);
      const img = $('#stage-img');
      if (activeZoom && activeZoom.focusRegion) {
        activeZoom.focusRegion(region.x, region.y, region.w, region.h, img.naturalWidth, img.naturalHeight);
      }
      highlightRegionListItem(index);
    });
  }

  async function quickAnnotateRegion(index) {
    if (!state.currentComparison) return;
    const region = state.currentComparison.regions[index];
    if (!region) return;

    whenStageReady(async () => {
      const img = $('#stage-img');
      const saved = await annotate(`Etichetta annotazione per la regione #${index + 1}:`, {
        x: region.x / img.naturalWidth,
        y: region.y / img.naturalHeight,
        w: region.w / img.naturalWidth,
        h: region.h / img.naturalHeight,
      }, '#ffb020');
      if (saved) highlightRegionListItem(index);
    });
  }

  /** Chiede etichetta e note e salva un'annotazione sulla vista corrente. @return {Promise<boolean>} salvata? */
  async function annotate(question, coords, color) {
    const label = prompt(question, '');
    if (label === null) return false;
    const notes = prompt('Note (opzionale):', '') || '';
    const target = targetKey();
    const data = await saveOrRetry('Annotazione non salvata', () => apiRequest('api/annotations.php', {
      study_id: window.ORBITALEYE.studyId,
      comparison_id: state.currentComparison.comparisonId,
      target_image: target,
      shape_type: 'rect',
      coords, color, label, notes,
    }));
    if (!data) return false;
    if (targetKey() !== target) return true; // vista cambiata nel frattempo: è di quella di prima
    annotations.push({ id: data.id, coords, color, label, notes });
    redrawAnnotations();
    renderAnnotationList();
    return true;
  }

  // ---------- Zoom & pan ----------
  // Per lo stage principale (overlay/heatmap/maschera), dove convive con il
  // tool di annotazione tramite un toggle di modalità. Il visore A/B ha il suo
  // (ab-viewer.js); i due si passano l'inquadratura con getView/setView.
  function createZoomPan(viewport, content, opts) {
    opts = opts || {};
    const MIN_SCALE = 1, MAX_SCALE = 8, STEP = 1.25;
    let scale = 1, tx = 0, ty = 0;
    let mode = opts.mode || 'pan';

    function apply() {
      content.style.transform = `translate(${tx}px, ${ty}px) scale(${scale})`;
      content.style.setProperty('--zoom', scale);
      OrbitalGestures.pageScroll(viewport, mode === 'pan' && scale <= 1.001);
      if (opts.onChange) opts.onChange(scale);
    }

    function clampPan() {
      const vw = viewport.clientWidth, vh = viewport.clientHeight;
      const cw = vw * scale, ch = vh * scale;
      tx = Math.max(Math.min(0, vw - cw), Math.min(0, tx));
      ty = Math.max(Math.min(0, vh - ch), Math.min(0, ty));
    }

    function zoomAt(cx, cy, factor) {
      const newScale = Math.max(MIN_SCALE, Math.min(MAX_SCALE, scale * factor));
      if (newScale === scale) return;
      const contentX = (cx - tx) / scale;
      const contentY = (cy - ty) / scale;
      tx = cx - contentX * newScale;
      ty = cy - contentY * newScale;
      scale = newScale;
      clampPan();
      apply();
    }

    viewport.addEventListener('wheel', (e) => {
      if (!state.currentComparison) return;
      e.preventDefault();
      const rect = viewport.getBoundingClientRect();
      zoomAt(e.clientX - rect.left, e.clientY - rect.top, e.deltaY < 0 ? STEP : 1 / STEP);
    }, { passive: false });

    if (opts.enablePan !== false) {
      let panning = false, panStartX = 0, panStartY = 0, startTx = 0, startTy = 0;
      viewport.addEventListener('mousedown', (e) => {
        if (e.button !== 0 || mode !== 'pan' || scale <= 1.001) return;
        panning = true;
        panStartX = e.clientX; panStartY = e.clientY;
        startTx = tx; startTy = ty;
        viewport.classList.add('panning');
      });
      window.addEventListener('mousemove', (e) => {
        if (!panning) return;
        tx = startTx + (e.clientX - panStartX);
        ty = startTy + (e.clientY - panStartY);
        clampPan();
        apply();
      });
      window.addEventListener('mouseup', () => {
        if (!panning) return;
        panning = false;
        viewport.classList.remove('panning');
      });

      // Touch: un dito trascina (solo in modalità "pan"), stesso codice del mouse.
      let touchPanning = false, touchStartX = 0, touchStartY = 0, touchStartTx = 0, touchStartTy = 0;
      viewport.addEventListener('touchstart', (e) => {
        if (e.touches.length !== 1 || mode !== 'pan' || scale <= 1.001) return;
        touchPanning = true;
        const t = e.touches[0];
        touchStartX = t.clientX; touchStartY = t.clientY;
        touchStartTx = tx; touchStartTy = ty;
        viewport.classList.add('panning');
      }, { passive: true });
      viewport.addEventListener('touchmove', (e) => {
        if (!touchPanning || e.touches.length !== 1) return;
        e.preventDefault();
        const t = e.touches[0];
        tx = touchStartTx + (t.clientX - touchStartX);
        ty = touchStartTy + (t.clientY - touchStartY);
        clampPan();
        apply();
      }, { passive: false });
      ['touchend', 'touchcancel'].forEach((type) => viewport.addEventListener(type, () => {
        if (!touchPanning) return;
        touchPanning = false;
        viewport.classList.remove('panning');
      }));
    }

    // Pinch-to-zoom (due dita): attivo sempre, indipendentemente dalla
    // modalità — equivalente touch della rotellina del mouse.
    let pinchStartDist = null, pinchStartScale = 1;
    function touchDist(t1, t2) {
      return Math.hypot(t1.clientX - t2.clientX, t1.clientY - t2.clientY);
    }
    viewport.addEventListener('touchstart', (e) => {
      if (e.touches.length === 2) {
        pinchStartDist = touchDist(e.touches[0], e.touches[1]);
        pinchStartScale = scale;
      }
    }, { passive: true });
    viewport.addEventListener('touchmove', (e) => {
      if (e.touches.length !== 2 || !pinchStartDist) return;
      e.preventDefault();
      const rect = viewport.getBoundingClientRect();
      const mid = {
        x: (e.touches[0].clientX + e.touches[1].clientX) / 2 - rect.left,
        y: (e.touches[0].clientY + e.touches[1].clientY) / 2 - rect.top,
      };
      const targetScale = Math.max(MIN_SCALE, Math.min(MAX_SCALE, pinchStartScale * (touchDist(e.touches[0], e.touches[1]) / pinchStartDist)));
      zoomAt(mid.x, mid.y, targetScale / scale);
    }, { passive: false });
    ['touchend', 'touchcancel'].forEach((type) => viewport.addEventListener(type, (e) => {
      if (e.touches.length < 2) pinchStartDist = null;
    }));
    apply();

    return {
      zoomIn() { const r = viewport.getBoundingClientRect(); zoomAt(r.width / 2, r.height / 2, STEP); },
      zoomOut() { const r = viewport.getBoundingClientRect(); zoomAt(r.width / 2, r.height / 2, 1 / STEP); },
      reset() { scale = 1; tx = 0; ty = 0; apply(); },
      setMode(m) { mode = m; viewport.classList.toggle('mode-pan', m === 'pan'); apply(); },
      getScale() { return scale; },
      // Inquadratura {scale, cx, cy} (vedi ab-viewer.js): ingrandimento e
      // punto al centro in frazioni, valida in qualunque visore della stessa
      // immagine.
      getView() {
        const vw = viewport.clientWidth, vh = viewport.clientHeight;
        return vw && vh ? { scale, cx: (vw / 2 - tx) / (vw * scale), cy: (vh / 2 - ty) / (vh * scale) } : { scale: 1, cx: 0.5, cy: 0.5 };
      },
      setView(v) {
        const vw = viewport.clientWidth, vh = viewport.clientHeight;
        scale = Math.max(MIN_SCALE, Math.min(MAX_SCALE, v.scale));
        tx = vw / 2 - v.cx * vw * scale;
        ty = vh / 2 - v.cy * vh * scale;
        clampPan();
        apply();
      },
      focus(fx, fy, minScale = 4) { this.setView({ scale: Math.max(scale, minScale), cx: fx, cy: fy }); },
      // Centra e ingrandisce lo stage su una regione data in coordinate
      // pixel dell'immagine originale (px, py, pw, ph in natW×natH) — usato
      // per lo "zoom automatico" quando si seleziona una regione rilevata,
      // dalla lista o direttamente cliccando il suo riquadro sull'immagine.
      focusRegion(px, py, pw, ph, natW, natH) {
        if (!natW || !natH) return;
        const vw = viewport.clientWidth, vh = viewport.clientHeight;
        const PAD = 2.2; // margine attorno alla regione, in multipli della sua dimensione
        const regionContentX = (px / natW) * vw;
        const regionContentY = (py / natH) * vh;
        const regionContentW = Math.max(1, (pw / natW) * vw);
        const regionContentH = Math.max(1, (ph / natH) * vh);
        const centerX = regionContentX + regionContentW / 2;
        const centerY = regionContentY + regionContentH / 2;
        const targetScale = Math.max(MIN_SCALE, Math.min(MAX_SCALE, Math.min(vw / (regionContentW * PAD), vh / (regionContentH * PAD))));
        scale = targetScale;
        tx = vw / 2 - centerX * scale;
        ty = vh / 2 - centerY * scale;
        clampPan();
        apply();
      },
    };
  }

  const stageZoom = createZoomPan($('#stage-viewport'), $('#stage-content'), {
    mode: 'pan',
    onChange: (s) => { $('#zoom-level').textContent = Math.round(s * 100) + '%'; },
  });
  // Visore A/B: le due riprese così come usate nel calcolo, B già portata nella
  // griglia di A. Le immagini si caricano la prima volta che lo si apre.
  const abViewer = createABViewer($('#stage-ab'), { active: () => state.currentView === 'swipe' });
  let abLoaded = null;
  let activeZoom = stageZoom;

  // Coordinate sotto il cursore: tutte le viste sono nella griglia di A.
  const geoBar = OrbitalGeo.bar($('#cmp-geo-bar'), {
    affine: () => {
      const cmp = state.currentComparison;
      const a = cmp && window.ORBITALEYE.captures.find((c) => c.id === cmp.captureAId);
      return a ? a.geo_affine : null;
    },
    surfaces: [{ viewport: $('#stage-viewport'), content: $('#stage-content') }, ...abViewer.surfaces],
    focus: (fx, fy) => activeZoom.focus(fx, fy),
    active: () => !!state.currentComparison,
  });
  // Sposta di default (non Annota): appena apri un confronto vuoi prima
  // esplorarlo/zoomarci dentro, l'annotazione è un'azione volontaria
  // successiva — partire già in modalità disegno rischiava annotazioni
  // accidentali durante la prima esplorazione.
  let stageMode = 'pan';

  $$('#mode-toggle .mode-btn').forEach((btn) => {
    btn.addEventListener('click', () => {
      stageMode = btn.dataset.mode;
      stageZoom.setMode(stageMode);
      $$('#mode-toggle .mode-btn').forEach((b) => b.classList.toggle('active', b === btn));
    });
  });
  $('#zoom-in').addEventListener('click', () => activeZoom.zoomIn());
  $('#zoom-out').addEventListener('click', () => activeZoom.zoomOut());
  $('#zoom-reset').addEventListener('click', () => activeZoom.reset());

  // ---------- View switching (overlay / heatmap / visore A/B / mask) ----------
  $$('.view-tab-btn').forEach((btn) => {
    btn.addEventListener('click', () => setView(btn.dataset.view));
  });

  // Le riprese scaricate prima delle dimensioni proporzionate al terreno sono
  // stirate in orizzontale: si mostrano con le proporzioni reali. Le immagini di
  // un confronto sono tutte nella griglia della ripresa A.
  function applyAspect(img, captureId) {
    const c = window.ORBITALEYE.captures.find((cap) => cap.id === parseInt(captureId, 10));
    img.style.aspectRatio = c && c.display_ratio ? String(c.display_ratio) : '';
  }

  function setView(view) {
    if (!state.currentComparison) return;
    state.currentView = view;
    highlightedRegion = null;
    const framing = activeZoom.getView();
    applyAspect($('#stage-img'), state.currentComparison.captureAId);
    $$('.view-tab-btn').forEach((b) => b.classList.toggle('active', b.dataset.view === view));
    indexLegend(view);

    const single = $('#stage-single');
    const swipe = $('#stage-ab');
    // Il visore A/B ha i suoi comandi e prende tutta la larghezza.
    $('#stage-toolbar').style.display = view === 'swipe' ? 'none' : '';
    $('#result-grid').classList.toggle('ab-wide', view === 'swipe');

    // "Originale A" mostra enhanced_a: la ripresa A così come è stata
    // effettivamente usata nel calcolo (con gli stessi filtri di enhancement
    // pre-analisi applicati anche a B), non il file grezzo — altrimenti,
    // confrontandola con "Originale B" (che riflette sempre enhance_b),
    // sembrerebbe che l'enhancement agisca solo su una delle due riprese.
    // Fallback alla ripresa grezza solo per i confronti salvati prima
    // dell'introduzione di enhanced_a, che non ce l'hanno.
    function captureAUrl() {
      if (state.currentComparison && state.currentComparison.urls.enhanced_a) {
        return state.currentComparison.urls.enhanced_a;
      }
      const captureA = window.ORBITALEYE.captures.find((c) => c.id === state.selectedA);
      return captureA ? window.ORBITALEYE.mediaBase + encodeURIComponent(captureA.relative_path) : null;
    }

    if (view === 'swipe') {
      single.style.display = 'none';
      swipe.style.display = '';
      if (abLoaded !== state.currentComparison) {
        abLoaded = state.currentComparison;
        const captures = window.ORBITALEYE.captures;
        const [a, b] = [abLoaded.captureAId, abLoaded.captureBId].map((id) => captures.find((c) => c.id === id) || {});
        const name = (c) => [c.capture_date ? c.capture_date.split('-').reverse().join('/') : '', c.label || ''].filter(Boolean).join(' — ');
        abViewer.load({
          a: { url: captureAUrl() || abLoaded.urls.aligned_b, label: name(a) || 'prima' },
          b: { url: abLoaded.urls.aligned_b, label: name(b) || 'dopo' },
          ratio: a.display_ratio || (a.width && a.height ? a.width / a.height : 1),
        });
      }
      activeZoom = abViewer;
      $('#mode-toggle').style.display = 'none';
      $('#stage-hint').textContent = '';
    } else if (view === 'original-a' || view === 'original-b') {
      // Ripresa satellitare così come usata nel confronto: stessi filtri di
      // enhancement pre-analisi applicati (per A) e stessa correzione
      // geometrica di allineamento (per B), nello stesso sistema di
      // coordinate delle regioni rilevate — non il file grezzo non filtrato.
      single.style.display = '';
      swipe.style.display = 'none';
      let url = null;
      if (view === 'original-a') {
        url = captureAUrl();
      } else {
        url = state.currentComparison.urls.aligned_b;
      }
      if (!url) {
        alert('Immagine originale non disponibile per questo confronto.');
        setView('overlay');
        return;
      }
      showOnStage(url);
      activeZoom = stageZoom;
      $('#mode-toggle').style.display = '';
      $('#stage-hint').innerHTML = 'Ripresa satellitare originale, senza overlay/heatmap/filtri di enhancing. Rotellina del mouse per zoomare, trascina per spostarti. Clicca (senza trascinare) dentro un riquadro numerato per ingrandirlo automaticamente.';
    } else {
      single.style.display = '';
      swipe.style.display = 'none';
      const url = state.currentComparison.urls[view];
      if (!url) {
        // Confronti salvati prima dell'introduzione di questa vista (es.
        // "Contorni") non hanno l'immagine corrispondente: avvisa invece di
        // tornare in silenzio sull'overlay, che da fuori sembra un bottone
        // rotto piuttosto che un limite dei dati salvati in precedenza.
        const labels = { overlay: 'Overlay differenze', heatmap: 'Heatmap', mask: 'Maschera', edges: 'Contorni', burn_change: 'Bruciato', vegetation_change: 'Vegetazione', water_change: 'Acqua' };
        alert(`Questo confronto è stato salvato prima che la vista "${labels[view] || view}" fosse disponibile, quindi non è mai stata generata per lui. Riesegui il confronto (stessi parametri o nuovi) per ottenerla.`);
        setView('overlay');
        return;
      }
      showOnStage(url);
      activeZoom = stageZoom;
      $('#mode-toggle').style.display = '';
      $('#stage-hint').innerHTML = 'Modalità <strong>Annota</strong>: trascina per disegnare un’annotazione. Modalità <strong>Sposta</strong>: trascina per spostare l’immagine quando sei ingrandito. Rotellina del mouse per zoomare (o i pulsanti +/−). Clicca (senza trascinare) dentro un riquadro numerato per ingrandirlo automaticamente.';
    }
    // Tutte le viste mostrano la stessa area: cambiando vista l'inquadratura
    // resta, per vedere lo stesso punto prima e dopo.
    activeZoom.setView(framing);
    if (view === 'swipe') abViewer.show();
  }

  // Riquadro della regione o dell'oggetto scelto: ridisegnato con il resto
  // (caricamento dell'immagine, annotazioni che arrivano dal server) finché
  // non si cambia vista o scelta.
  let highlightedRegion = null;
  let stageLoading = false;
  function showOnStage(url) {
    const img = $('#stage-img');
    stageLoading = true;
    img.onload = () => {
      stageLoading = false;
      resizeCanvas();
      loadAnnotations();
    };
    img.onerror = () => { stageLoading = false; };
    img.src = url;
  }

  function flashRegion(region) {
    if (state.currentView === 'swipe') return;
    highlightedRegion = region;
    redrawAnnotations();
  }
  function drawHighlightedRegion(ctx, canvas) {
    const img = $('#stage-img');
    if (!highlightedRegion || !img.naturalWidth) return;
    const region = highlightedRegion;
    const scaleX = canvas.width / img.naturalWidth;
    const scaleY = canvas.height / img.naturalHeight;
    ctx.strokeStyle = '#ff2b6d';
    ctx.lineWidth = 3;
    ctx.shadowColor = '#ff2b6d';
    ctx.shadowBlur = 10;
    ctx.strokeRect(region.x * scaleX, region.y * scaleY, region.w * scaleX, region.h * scaleY);
  }

  // ---------- Save to library ----------
  const saveBtn = $('#save-library-btn');
  if (saveBtn) {
    saveBtn.addEventListener('click', async () => {
      if (!state.currentComparison) return;
      const titleInput = $('#result-title');
      const comparisonId = state.currentComparison.comparisonId;
      const res = await fetch('api/save_comparison.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          comparison_id: comparisonId,
          saved: true,
          title: titleInput ? titleInput.value : '',
        }),
      });
      if (!res.ok) {
        alert('Salvataggio in libreria fallito.');
        return;
      }
      saveBtn.textContent = '✔ Salvato, ricarico...';
      // La tabella "Storico confronti dello studio" è generata da PHP al
      // caricamento pagina: ricarichiamo (riaprendo lo stesso confronto via
      // ?comparison=) così titolo aggiornato e stato "libreria" sono visibili
      // subito, invece di restare nella vista non aggiornata di questa pagina.
      window.location.href = 'study.php?id=' + window.ORBITALEYE.studyId + '&comparison=' + comparisonId;
    });
  }

  // ---------- Condividi (Telegram / X) ----------
  // Due contesti indipendenti: il confronto attualmente visualizzato (vista
  // corrente: overlay/heatmap/maschera/contorni/originali) e il riepilogo di
  // studio (sempre l'ultimo confronto salvato, pannello in cima alla pagina).
  // In entrambi i casi l'immagine esiste già come file salvato sul server
  // (a differenza della singola ripresa in analyze.js, qui non ci sono
  // regolazioni "live" da cuocere client-side): il server la risolve da
  // comparison_id/vista, nessun upload di bytes necessario per Telegram —
  // solo per il "copia negli appunti" serve scaricare i bytes nel browser.
  // Blocchi "Condividi" di confronto e riepilogo: le immagini partono dal
  // server, che le compone nel formato scelto (vedi PublicationBuilder);
  // qui solo la richiesta, l'anteprima e la copia per X.
  function setupShareBlock({ prefix, getComparisonId, getView, getStudyId, getProvenance }) {
    const provenance = () => (getProvenance && getProvenance()) || { strip: '', isEsri: false };
    const captionEl = $('#' + prefix + '-share-caption');
    const statusEl = $('#' + prefix + '-share-status');
    const telegramBtn = $('#' + prefix + '-share-telegram-btn');
    const copyBtn = $('#' + prefix + '-share-copy-btn');
    const twitterBtn = $('#' + prefix + '-share-twitter-btn');
    const previewBtn = $('#' + prefix + '-share-preview-btn');
    if (!captionEl || !telegramBtn) return;
    const kind = prefix === 'study' ? 'study' : 'comparison';

    function publishForm() {
      const comparisonId = getComparisonId();
      if (!comparisonId) throw new Error('Nessun confronto disponibile.');
      const form = new FormData();
      form.append('kind', kind);
      form.append('ref_id', kind === 'study' ? getStudyId() : comparisonId);
      form.append('study_id', getStudyId());
      form.append('view', getView());
      form.append('caption', captionEl.value);
      appendPublishOptions(form, prefix);
      return form;
    }

    telegramBtn.addEventListener('click', async () => {
      if (telegramBtn.disabled) return; // evita invii duplicati su doppio click/tap
      let form;
      try { form = publishForm(); } catch (e) { statusEl.textContent = e.message; return; }
      if (!confirmEsriPublishing(provenance().isEsri)) return;
      telegramBtn.disabled = true;
      statusEl.textContent = 'Composizione e invio in corso...';
      try {
        statusEl.textContent = await sendPublication(form);
      } catch (err) {
        statusEl.textContent = 'Errore: ' + err.message;
      } finally {
        telegramBtn.disabled = false;
      }
    });

    if (previewBtn) {
      previewBtn.addEventListener('click', () => {
        let form;
        try { form = publishForm(); } catch (e) { statusEl.textContent = e.message; return; }
        openPublicationPreview(form, statusEl);
      });
    }

    if (copyBtn) {
      copyBtn.addEventListener('click', async () => {
        if (copyBtn.disabled) return;
        let form;
        try { form = publishForm(); } catch (e) { statusEl.textContent = e.message; return; }
        copyBtn.disabled = true;
        try {
          await copyPublicationImage(form, statusEl);
        } finally {
          copyBtn.disabled = false;
        }
      });
    }

    if (twitterBtn) {
      twitterBtn.addEventListener('click', () => {
        if (!confirmEsriPublishing(provenance().isEsri)) return;
        const comparisonId = getComparisonId();
        const text = encodeURIComponent(captionEl.value);
        window.open('https://twitter.com/intent/tweet?text=' + text, '_blank');
        const form = new FormData();
        form.append('platform', 'twitter');
        form.append('kind', kind);
        form.append('ref_id', kind === 'study' ? getStudyId() : (comparisonId || ''));
        form.append('study_id', getStudyId());
        form.append('caption', captionEl.value);
        fetch('api/share.php', { method: 'POST', body: form }).catch(() => {});
      });
    }
  }

  setupShareBlock({
    prefix: 'cmp',
    getComparisonId: () => state.currentComparison && state.currentComparison.comparisonId,
    getView: () => state.currentView,
    getProvenance: () => state.currentProvenance,
    getStudyId: () => window.ORBITALEYE.studyId,
  });

  setupShareBlock({
    prefix: 'study',
    // Stesso confronto che il server usa per Telegram: l'ultimo SALVATO in
    // libreria, non l'ultimo eseguito (che può essere un tentativo
    // esplorativo mai salvato).
    getComparisonId: () => window.ORBITALEYE.latestSavedComparisonId,
    getProvenance: () => window.ORBITALEYE.summaryImagery,
    getView: () => 'overlay',
    getStudyId: () => window.ORBITALEYE.studyId,
  });

  // ---------- Annotation canvas ----------
  let annotations = [];
  let annotationsError = null; // ultima lettura non riuscita

  function targetKey() {
    if (!state.currentComparison) return null;
    return 'cmp' + state.currentComparison.comparisonId + '_' + state.currentView;
  }

  function resizeCanvas() {
    const img = $('#stage-img');
    const canvas = $('#annotate-canvas');
    canvas.width = img.clientWidth;
    canvas.height = img.clientHeight;
    redrawAnnotations();
  }
  window.addEventListener('resize', () => { if (state.currentView !== 'swipe') resizeCanvas(); });

  async function loadAnnotations() {
    if (!state.currentComparison) return;
    const key = targetKey();
    let rows = [], error = null;
    try {
      rows = (await apiRequest(`api/annotations.php?study_id=${window.ORBITALEYE.studyId}&target_image=${encodeURIComponent(key)}`)).annotations || [];
    } catch (err) {
      error = err;
    }
    // Cambiando vista in fretta, una risposta lenta per la vista precedente
    // mostrava le sue annotazioni su quella nuova.
    if (targetKey() !== key) return;
    annotations = rows;
    annotationsError = error;
    redrawAnnotations();
    renderAnnotationList();
  }

  function redrawAnnotations() {
    const canvas = $('#annotate-canvas');
    const ctx = canvas.getContext('2d');
    ctx.clearRect(0, 0, canvas.width, canvas.height);
    annotations.forEach((a) => {
      const c = a.coords;
      ctx.strokeStyle = a.color || '#00fff2';
      ctx.lineWidth = 2;
      ctx.shadowColor = a.color || '#00fff2';
      ctx.shadowBlur = 6;
      ctx.strokeRect(c.x * canvas.width, c.y * canvas.height, c.w * canvas.width, c.h * canvas.height);
      if (a.label) {
        ctx.font = '11px "Share Tech Mono", monospace';
        ctx.fillStyle = a.color || '#00fff2';
        ctx.shadowBlur = 0;
        ctx.fillText(a.label, c.x * canvas.width + 3, c.y * canvas.height - 4);
      }
    });
    drawObjectChange(ctx, canvas);
    drawHighlightedRegion(ctx, canvas);
  }

  function renderAnnotationList() {
    const container = $('#annotation-list');
    if (!container) return;
    if (!annotations.length && !annotationsError) {
      container.innerHTML = '<div class="hint">Nessuna annotazione su questa vista.</div>';
      return;
    }
    container.innerHTML = '';
    if (annotationsError) container.appendChild(notLoadedRow('Annotazioni non caricate', annotationsError, loadAnnotations));
    annotations.forEach((a) => {
      const div = document.createElement('div');
      div.className = 'region-item';
      // Etichetta/note/colore sono testo libero scritto dall'analista e
      // riletto dal database: vanno inseriti come TESTO, mai come HTML.
      // Con innerHTML un'etichetta tipo <img src=x onerror=...> veniva
      // eseguita, e il colore (non validato lato server) usciva
      // dall'attributo style. Stesso approccio già usato in analyze.js.
      const label = document.createElement('span');
      label.textContent = (a.label ? a.label : 'senza etichetta') + (a.notes ? ' — ' + a.notes : '');
      const swatch = document.createElement('span');
      swatch.textContent = '■';
      // Assegnato via style.color (non per concatenazione in una stringa
      // HTML): un valore non valido viene semplicemente ignorato dal
      // browser, senza poter introdurre altri attributi.
      swatch.style.color = a.color || '';
      const actions = document.createElement('span');
      actions.style.display = 'flex';
      actions.style.gap = '6px';
      actions.appendChild(swatch);
      const button = (text, title, cls, onClick) => {
        const b = document.createElement('button');
        b.type = 'button';
        b.className = 'btn btn-sm' + cls;
        b.textContent = text;
        b.title = title;
        b.addEventListener('click', (e) => { e.stopPropagation(); onClick(); });
        actions.appendChild(b);
      };
      button('✎', 'Modifica etichetta e note', '', () => editAnnotation(a));
      button('✕', 'Elimina annotazione', ' btn-danger', () => removeAnnotation(a));
      div.appendChild(label);
      div.appendChild(actions);
      container.appendChild(div);
    });
  }

  // Un'annotazione sbagliata su un confronto non si poteva correggere né togliere.
  async function editAnnotation(a) {
    const label = prompt('Etichetta annotazione:', a.label || '');
    if (label === null) return;
    const notes = prompt('Note (opzionale):', a.notes || '') ?? a.notes;
    if (!await saveOrRetry('Modifica non salvata', () => apiRequest('api/annotations.php', { id: a.id, label, notes }, 'PUT'))) return;
    Object.assign(a, { label, notes });
    redrawAnnotations();
    renderAnnotationList();
  }
  async function removeAnnotation(a) {
    if (!confirm('Eliminare questa annotazione?')) return;
    try {
      await apiRequest('api/annotations.php?id=' + a.id, null, 'DELETE');
    } catch (err) {
      if (err.status !== 404) { alert('Annotazione non eliminata: ' + err.message); return; } // 404: non c'è già più
    }
    annotations = annotations.filter((x) => x !== a);
    redrawAnnotations();
    renderAnnotationList();
  }

  // Converte le coordinate del mouse (pixel sullo schermo) in coordinate
  // interne del canvas: necessario perché quando lo stage è ingrandito via
  // zoom (transform CSS) le dimensioni "a schermo" del canvas non coincidono
  // più con la sua risoluzione di disegno interna (canvas.width/height).
  function toCanvasCoords(e, canvas) {
    const rect = canvas.getBoundingClientRect();
    const scaleX = canvas.width / rect.width;
    const scaleY = canvas.height / rect.height;
    return [(e.clientX - rect.left) * scaleX, (e.clientY - rect.top) * scaleY];
  }

  (function setupDrawing() {
    const canvas = $('#annotate-canvas');
    if (!canvas) return;
    let drawing = false;
    let startX = 0, startY = 0;

    function canStartDrawing() {
      return !(state.currentView === 'swipe' || !state.currentComparison || stageMode !== 'annotate');
    }

    function previewRect(x, y) {
      redrawAnnotations();
      const ctx = canvas.getContext('2d');
      ctx.strokeStyle = '#ffb020';
      ctx.lineWidth = 2;
      ctx.setLineDash([4, 3]);
      ctx.strokeRect(Math.min(startX, x), Math.min(startY, y), Math.abs(x - startX), Math.abs(y - startY));
      ctx.setLineDash([]);
    }

    async function finishDrawing(rawX, rawY) {
      const endX = Math.max(0, Math.min(canvas.width, rawX));
      const endY = Math.max(0, Math.min(canvas.height, rawY));
      const x = Math.min(startX, endX), y = Math.min(startY, endY);
      const w = Math.abs(endX - startX), h = Math.abs(endY - startY);
      // Soglia in pixel dello schermo: a 8× un velivolo occupa pochi pixel del canvas.
      const zoom = stageZoom.getScale();
      if (w * zoom < 6 || h * zoom < 6) { redrawAnnotations(); return; }
      const coords = { x: x / canvas.width, y: y / canvas.height, w: w / canvas.width, h: h / canvas.height };
      if (!await annotate('Etichetta annotazione (es. "Nuova struttura"):', coords, '#00fff2')) redrawAnnotations();
    }

    canvas.addEventListener('mousedown', (e) => {
      if (e.button !== 0 || !canStartDrawing()) return;
      const [x, y] = toCanvasCoords(e, canvas);
      startX = x;
      startY = y;
      drawing = true;
    });
    canvas.addEventListener('mousemove', (e) => {
      if (!drawing) return;
      const [x, y] = toCanvasCoords(e, canvas);
      previewRect(x, y);
    });
    window.addEventListener('mouseup', (e) => {
      if (!drawing) return;
      drawing = false;
      const [rawX, rawY] = toCanvasCoords(e, canvas);
      finishDrawing(rawX, rawY);
    });

    // Touch: stessa logica del mouse, un dito solo. Il pinch è dello zoom:
    // prima il suo primo dito lasciava un'annotazione da confermare.
    OrbitalGestures.onDrag(canvas, {
      enabled: canStartDrawing,
      point: (t) => toCanvasCoords(t, canvas),
      start: ([x, y]) => { startX = x; startY = y; },
      move: ([x, y]) => previewRect(x, y),
      end: ([x, y]) => finishDrawing(x, y),
      cancel: redrawAnnotations,
    });
  })();

  // ---------- Tap/click su un box rilevato per selezionarlo ----------
  // Funziona in qualunque modalità (Annota o Sposta): un tocco/click senza
  // trascinamento apprezzabile dentro i confini di una regione la seleziona
  // (zoom automatico + evidenziazione), mentre un vero trascinamento (per
  // disegnare un'annotazione o spostare la vista) viene ignorato qui.
  (function setupRegionTap() {
    const canvas = $('#annotate-canvas');
    if (!canvas) return;
    let startClientX = 0, startClientY = 0;

    function hitTestRegion(clientX, clientY) {
      if (!state.currentComparison || state.currentView === 'swipe') return null;
      const img = $('#stage-img');
      if (!img.naturalWidth) return null;
      const rect = canvas.getBoundingClientRect();
      const natX = ((clientX - rect.left) / rect.width) * img.naturalWidth;
      const natY = ((clientY - rect.top) / rect.height) * img.naturalHeight;
      // Fra riquadri uno dentro l'altro, il più piccolo: quello grande si prende altrove.
      let best = null, bestArea = Infinity;
      state.currentComparison.regions.forEach((r, i) => {
        if (natX < r.x || natX > r.x + r.w || natY < r.y || natY > r.y + r.h || r.w * r.h >= bestArea) return;
        best = i;
        bestArea = r.w * r.h;
      });
      return best;
    }

    canvas.addEventListener('mousedown', (e) => {
      startClientX = e.clientX;
      startClientY = e.clientY;
    });
    canvas.addEventListener('click', (e) => {
      if (Math.hypot(e.clientX - startClientX, e.clientY - startClientY) > OrbitalGestures.TAP) return;
      const idx = hitTestRegion(e.clientX, e.clientY);
      if (idx !== null) selectRegion(idx);
    });
    OrbitalGestures.onTap(canvas, (t) => {
      const idx = hitTestRegion(t.clientX, t.clientY);
      if (idx !== null) selectRegion(idx);
      return idx !== null;
    });
  })();

  // ---------- Miglioramento immagine singola (nessun confronto) ----------
  (function setupEnhancePanel() {
    const panel = $('#enhance-panel');
    if (!panel) return;

    let currentCaptureId = null;
    let currentOriginalUrl = null;
    let lastPreviewPath = null;
    let lastSteps = null;
    // Numero dell'ultima richiesta di anteprima: una risposta lenta per una
    // ripresa (o per parametri) precedente non deve sovrascrivere quella
    // corrente — prima "Salva" poteva creare "Enhanced: Y" con i pixel di X.
    let enhanceSeq = 0;

    window.openEnhancePanel = function (captureId, imgUrl, label) {
      enhanceSeq++;
      currentCaptureId = captureId;
      currentOriginalUrl = imgUrl;
      lastPreviewPath = null;
      $('#enhance-target-label').textContent = label || ('ripresa #' + captureId);
      $('#enhance-preview-row').style.display = 'none';
      $('#enhance-status').textContent = '';
      panel.style.display = '';
      panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };

    $('#enhance-close-btn').addEventListener('click', () => {
      panel.style.display = 'none';
    });

    const ehRangeBindings = [
      ['eh-gamma', 'eh-val-gamma', '1.0'],
      ['eh-sharpen-amount', 'eh-val-sharpen', '1.0'],
      ['eh-desaturate-amount', 'eh-val-desaturate', '1.0'],
      ['eh-clahe-clip', 'eh-val-clahe-clip', '2.0'],
      ['eh-clahe-grid', 'eh-val-clahe-grid', '8'],
      ['eh-edge-low', 'eh-val-edge-low', '50'],
      ['eh-edge-high', 'eh-val-edge-high', '150'],
    ];
    ehRangeBindings.forEach(([inputId, outId]) => {
      const input = $('#' + inputId);
      const out = $('#' + outId);
      if (input && out) input.addEventListener('input', () => (out.textContent = input.value));
    });
    const ehResetBtn = $('#eh-values-reset-btn');
    if (ehResetBtn) {
      ehResetBtn.addEventListener('click', () => {
        ehRangeBindings.forEach(([inputId, outId, def]) => {
          const input = $('#' + inputId);
          const out = $('#' + outId);
          if (input) input.value = def;
          if (out) out.textContent = def;
        });
      });
    }

    function buildEnhanceSteps() {
      return {
        white_balance: $('#eh-wb').checked,
        denoise: $('#eh-denoise').checked,
        denoise_method: $('#eh-denoise-method').value,
        denoise_strength: $('#eh-denoise-strength').value,
        clahe: $('#eh-clahe').checked,
        clahe_clip: $('#eh-clahe-clip').value,
        clahe_grid: $('#eh-clahe-grid').value,
        hist_eq: $('#eh-hist-eq').checked,
        edge: $('#eh-edge').checked,
        edge_low: $('#eh-edge-low').value,
        edge_high: $('#eh-edge-high').value,
        gamma_enabled: $('#eh-gamma-enabled').checked,
        gamma: $('#eh-gamma').value,
        sharpen: $('#eh-sharpen').checked,
        sharpen_amount: $('#eh-sharpen-amount').value,
        desaturate: $('#eh-desaturate').checked,
        desaturate_amount: $('#eh-desaturate-amount').value,
      };
    }

    // Stessa logica di build_enhance_steps lato server (api/compare.php),
    // riprodotta qui perché l'endpoint /analysis/enhance del servizio Python
    // si aspetta la lista già pronta, non l'oggetto con le sole spunte. I
    // parametri di clahe/edge_detect ora sono passati esplicitamente (prima
    // arrivavano sempre {}, usando i default nascosti nel servizio Python).
    function stepsToPipeline(opts) {
      const steps = [];
      if (opts.white_balance) steps.push({ filter: 'white_balance', params: {} });
      if (opts.denoise) steps.push({ filter: 'denoise', params: { method: opts.denoise_method, strength: parseInt(opts.denoise_strength, 10) } });
      if (opts.clahe) steps.push({ filter: 'clahe', params: { clip_limit: parseFloat(opts.clahe_clip), tile_grid_size: parseInt(opts.clahe_grid, 10) } });
      if (opts.hist_eq) steps.push({ filter: 'histogram_equalization', params: {} });
      if (opts.edge) steps.push({ filter: 'edge_detect', params: { low: parseInt(opts.edge_low, 10), high: parseInt(opts.edge_high, 10) } });
      if (opts.gamma_enabled) steps.push({ filter: 'gamma', params: { gamma: parseFloat(opts.gamma) } });
      if (opts.sharpen) steps.push({ filter: 'sharpen', params: { amount: parseFloat(opts.sharpen_amount) } });
      if (opts.desaturate) steps.push({ filter: 'desaturate', params: { amount: parseFloat(opts.desaturate_amount) } });
      return steps;
    }

    $('#enhance-apply-btn').addEventListener('click', async () => {
      if (!currentCaptureId) return;
      const status = $('#enhance-status');
      const opts = buildEnhanceSteps();
      const steps = stepsToPipeline(opts);
      if (!steps.length) {
        status.textContent = 'Seleziona almeno un filtro.';
        return;
      }
      status.textContent = 'Elaborazione in corso...';
      const seq = ++enhanceSeq;
      const applyBtn = $('#enhance-apply-btn');
      applyBtn.disabled = true;
      try {
        const res = await fetch('api/enhance_capture.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ capture_id: currentCaptureId, steps, preview: true }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        if (seq !== enhanceSeq) return; // risposta superata
        lastPreviewPath = data.relative_path;
        lastSteps = steps;
        $('#enhance-save-btn').disabled = false;
        ['#enhance-img-before', '#enhance-img-after'].forEach((sel) => applyAspect($(sel), currentCaptureId));
        $('#enhance-img-before').src = currentOriginalUrl;
        $('#enhance-img-after').src = data.url + '&_=' + Date.now(); // evita cache su rielaborazioni successive
        $('#enhance-preview-row').style.display = '';
        status.textContent = 'Anteprima generata. Se ti convince, salvala come nuova ripresa.';
      } catch (err) {
        if (seq === enhanceSeq) status.textContent = 'Errore: ' + err.message;
      } finally {
        applyBtn.disabled = false;
      }
    });

    // Resta spento dopo il salvataggio: la stessa anteprima si salva una volta.
    $('#enhance-save-btn').addEventListener('click', async (e) => {
      if (!lastPreviewPath) return;
      const status = $('#enhance-status');
      e.target.disabled = true;
      status.textContent = 'Salvataggio in corso...';
      try {
        const res = await fetch('api/save_enhanced_capture.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            source_capture_id: currentCaptureId,
            relative_path: lastPreviewPath,
            label: $('#enhance-save-label').value,
            steps: lastSteps,
          }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        reloadWhenFree(status, 'Salvata come nuova ripresa.', 500);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
        e.target.disabled = false;
      }
    });
  })();

  // ---------- Indici spettrali, falsi colori, fuochi ----------
  // Disponibili solo per riprese Sentinel-2 scaricate con le bande in più
  // (vedi fetch_red_nir e fetch_swir lato servizio Python); i pulsanti sulla
  // scheda ripresa compaiono solo per le bande presenti.
  (function setupSpectralPanel() {
    const panel = $('#spectral-panel');
    if (!panel) return;

    const TITLES = {
      ndvi: 'NDVI (vigore vegetazione)', ndwi: 'NDWI (corpi d\'acqua)', false_color_ir: 'Falso colore infrarosso',
      swir: 'Falso colore a onde corte', fire: 'Fuochi attivi', nbr: 'NBR (terreno bruciato)', ndmi: 'NDMI (umidità della vegetazione)',
    };
    const HINTS = {
      ndvi: 'Verde = vegetazione densa/in salute, giallo/bruno = vegetazione scarsa o assente (suolo nudo, superfici artificiali, acqua).',
      ndwi: 'Blu = acqua, bruno/grigio = terra/vegetazione: utile per individuare corpi d\'acqua o allagamenti a colpo d\'occhio, invece di dedurli per esclusione dalla sola mappa NDVI.',
      false_color_ir: 'La vegetazione viva appare in rosso acceso (riflette molto il vicino infrarosso): utile per distinguere vegetazione reale da superfici solo apparentemente verdi, o viceversa.',
      swir: 'Bande a onde corte e infrarosso: il fumo diventa quasi trasparente, i fuochi sono arancio e gialli, il terreno bruciato di recente è rosso-bruno, la vegetazione verde, l\'acqua nera.',
      fire: 'In ciano il contorno dei punti roventi al momento del passaggio, sul falso colore a onde corte. Lo stesso segnale viene da incendi, torce di gas, altiforni e lava; tetti metallici molto riflettenti possono dare falsi allarmi isolati. Il passaggio è a metà mattina: un fuoco notturno non si vede.',
      nbr: 'Verde = vegetazione sana, giallo e arancio = rada o secca, rosso-bruno = bruciata o suolo nudo; grigio-blu = acqua o ombra piena, dove l\'indice non vale. Un solo passaggio non distingue il bruciato dal terreno arato: per misurarlo confronta un prima e un dopo.',
      ndmi: 'Blu = vegetazione ricca d\'acqua, bianco = intermedia, bruno = secca o suolo nudo: irrigazione, siccità, stress delle piante.',
    };

    // Elenco dei fuochi trovati, con le coordinate da copiare.
    function renderFire(fire) {
      const box = $('#spectral-fire');
      box.style.display = fire ? '' : 'none';
      if (!fire) return;
      const area = (m2) => (m2 == null ? '—' : m2 >= 10000 ? (m2 / 10000).toFixed(1).replace('.', ',') + ' ha' : Math.round(m2) + ' m²');
      if (!fire.groups.length) {
        box.innerHTML = '<div class="hint">Nessun punto rovente in questa ripresa. Fuochi piccoli, coperti da nuvole o accesi in altre ore non si vedono.</div>';
        return;
      }
      const rows = fire.groups.map((g, i) => {
        const where = g.lat == null ? '' : g.lat.toFixed(5) + ', ' + g.lon.toFixed(5);
        return `<tr><td>${i + 1}</td><td>${esc(area(g.area_m2))}</td><td class="mono">${esc(where || '—')}</td>`
          + `<td>${where ? `<button type="button" class="btn btn-sm" data-copy="${esc(where)}">Copia</button>` : ''}</td></tr>`;
      });
      box.innerHTML = `<h3>${fire.total_groups === 1 ? 'Un gruppo di punti roventi' : fire.total_groups + ' gruppi di punti roventi'}, ${esc(area(fire.area_m2))} in tutto${fire.total_groups > fire.groups.length ? ` (qui i ${fire.groups.length} più estesi)` : ''}</h3>`
        + '<div class="table-responsive"><table><thead><tr><th>#</th><th>Superficie</th><th>Coordinate</th><th></th></tr></thead><tbody>'
        + rows.join('') + '</tbody></table></div>';
      box.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', async () => {
        try {
          await navigator.clipboard.writeText(b.dataset.copy);
          b.textContent = 'Copiate';
        } catch (e) {
          b.textContent = 'Non copiate';
        }
      }));
    }

    window.openSpectralPanel = async function (captureId, mode, label) {
      const capture = window.ORBITALEYE.captures.find((c) => c.id === captureId);
      // Solo il nodo di testo: textContent sull'intestazione cancellava anche
      // l'icona del pannello collassabile aggiunta da common.js.
      const spectralTitle = $('#spectral-title');
      const titleText = TITLES[mode] || 'Indice spettrale';
      if (spectralTitle.firstChild && spectralTitle.firstChild.nodeType === 3) spectralTitle.firstChild.nodeValue = titleText;
      else spectralTitle.insertBefore(document.createTextNode(titleText), spectralTitle.firstChild);
      $('#spectral-hint').textContent = HINTS[mode] || '';
      $('#spectral-result-title').textContent = (TITLES[mode] || 'Risultato') + ' — ' + (label || ('ripresa #' + captureId));
      ['#spectral-img-before', '#spectral-img-after'].forEach((sel) => applyAspect($(sel), captureId));
      $('#spectral-img-before').src = capture ? window.ORBITALEYE.mediaBase + encodeURIComponent(capture.relative_path) : '';
      $('#spectral-img-after').src = '';
      $('#spectral-save-label').value = '';
      $('#spectral-status').textContent = 'Calcolo in corso...';
      renderFire(null);
      panel.style.display = '';
      panel.scrollIntoView({ behavior: 'smooth', block: 'start' });

      panel.dataset.captureId = captureId;
      panel.dataset.mode = mode;
      panel.dataset.relativePath = '';
      // Stesso principio del pannello filtri: solo l'ultima richiesta conta.
      const reqToken = String(Date.now()) + Math.random();
      panel.dataset.reqToken = reqToken;

      try {
        const res = await fetch('api/spectral_view.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ capture_id: captureId, mode }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        if (panel.dataset.reqToken !== reqToken) return; // superata da un'altra apertura
        $('#spectral-img-after').src = data.url + '&_=' + Date.now();
        panel.dataset.relativePath = data.relative_path;
        $('#spectral-save-btn').disabled = false;
        renderFire(data.fire);
        if (data.note) $('#spectral-hint').textContent = `${HINTS[mode] || ''} ⚠ ${data.note}`;
        $('#spectral-status').textContent = 'Fatto.';
      } catch (err) {
        if (panel.dataset.reqToken === reqToken) $('#spectral-status').textContent = 'Errore: ' + err.message;
      }
    };

    $('#spectral-close-btn').addEventListener('click', () => { panel.style.display = 'none'; });

    $('#spectral-save-btn').addEventListener('click', async (e) => {
      const relativePath = panel.dataset.relativePath;
      const captureId = parseInt(panel.dataset.captureId, 10);
      if (!relativePath || !captureId) return;
      const status = $('#spectral-status');
      e.target.disabled = true; // come sopra, nei filtri
      status.textContent = 'Salvataggio in corso...';
      try {
        const res = await fetch('api/save_enhanced_capture.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            source_capture_id: captureId,
            relative_path: relativePath,
            label: $('#spectral-save-label').value || (TITLES[panel.dataset.mode] || 'Indice spettrale'),
            steps: [{ filter: panel.dataset.mode, params: {} }],
          }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        reloadWhenFree(status, 'Salvata come nuova ripresa.', 500);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
        e.target.disabled = false;
      }
    });
  })();

  // ---------- Editor punti di controllo (allineamento manuale) ----------
  // Fallback assistito per quando il motore automatico (ORB+ECC) non trova
  // corrispondenze affidabili tra le due riprese, tipicamente tra fonti
  // visivamente molto diverse (es. Esri World Imagery vs Sentinel Hub).
  // I punti sono legati alla COPPIA di riprese selezionata, non al singolo
  // confronto: restano salvati e riutilizzabili finché non li modifichi.
  (function setupControlPointsEditor() {
    const panel = $('#control-points-panel');
    if (!panel) return;

    const POINT_COLORS = ['#00fff2', '#ff5f5f', '#ffd23f', '#7cff5f', '#c77dff', '#5fb8ff', '#ff8fd8', '#ffab5f'];

    let points = []; // [{ax, ay, bx, by}] in pixel immagine originale
    let draft = null; // {ax, ay} in attesa del punto corrispondente su B
    // Coppia di riprese per cui l'editor è stato APERTO: anteprima e
    // salvataggio usano questa, non la selezione corrente. Prima, cambiando
    // selezione con l'editor aperto, i punti piazzati su una coppia venivano
    // salvati per un'altra (e usati poi per allinearla).
    let editorPair = null;
    window.closeControlPointsEditorIfStale = function () {
      if (editorPair && panel.style.display !== 'none'
          && (editorPair.a !== state.selectedA || editorPair.b !== state.selectedB)) {
        panel.style.display = 'none';
        editorPair = null;
      }
    };
    let natA = { w: 0, h: 0 };
    let natB = { w: 0, h: 0 };
    let cpMode = 'point'; // 'point' (clic piazza un punto) | 'pan' (trascina per spostare la vista)

    $$('.cp-mode-btn').forEach((btn) => {
      btn.addEventListener('click', () => {
        cpMode = btn.dataset.mode;
        $$('.cp-mode-btn').forEach((b) => b.classList.toggle('active', b === btn));
        ['a', 'b'].forEach((side) => {
          $('#cp-scroll-' + side).style.cursor = cpMode === 'pan' ? 'grab' : '';
        });
      });
    });

    // ---------- Pan a trascinamento (mouse + touch) sui contenitori scroll ----------
    // Attivo solo in modalità "Sposta": in modalità "Punto" lo scroll nativo
    // (barre di scorrimento / touch-scroll) resta comunque disponibile, ma il
    // trascinamento esplicito qui evita di dover cercare le scrollbar quando
    // si è ingranditi molto per posizionare un punto con precisione.
    function setupPan(side) {
      const scroll = $('#cp-scroll-' + side);
      let dragging = false;
      let startX = 0, startY = 0, startLeft = 0, startTop = 0;

      scroll.addEventListener('mousedown', (e) => {
        if (cpMode !== 'pan') return;
        dragging = true;
        startX = e.clientX; startY = e.clientY;
        startLeft = scroll.scrollLeft; startTop = scroll.scrollTop;
        scroll.style.cursor = 'grabbing';
        e.preventDefault();
      });
      window.addEventListener('mousemove', (e) => {
        if (!dragging) return;
        scroll.scrollLeft = startLeft - (e.clientX - startX);
        scroll.scrollTop = startTop - (e.clientY - startY);
      });
      window.addEventListener('mouseup', () => {
        if (!dragging) return;
        dragging = false;
        scroll.style.cursor = 'grab';
      });

      scroll.addEventListener('touchstart', (e) => {
        if (cpMode !== 'pan' || e.touches.length !== 1) return;
        dragging = true;
        const t = e.touches[0];
        startX = t.clientX; startY = t.clientY;
        startLeft = scroll.scrollLeft; startTop = scroll.scrollTop;
      }, { passive: true });
      scroll.addEventListener('touchmove', (e) => {
        if (!dragging || e.touches.length !== 1) return;
        e.preventDefault();
        const t = e.touches[0];
        scroll.scrollLeft = startLeft - (t.clientX - startX);
        scroll.scrollTop = startTop - (t.clientY - startY);
      }, { passive: false });
      scroll.addEventListener('touchend', () => { dragging = false; });
    }
    setupPan('a');
    setupPan('b');

    const alignModeBtns = $$('.align-mode-btn');
    const manualBlock = $('#manual-align-block');
    const alignStatus = $('#manual-align-status');
    const alignRow = $('#opt-align-row');

    alignModeBtns.forEach((btn) => {
      btn.addEventListener('click', () => {
        state.alignMode = btn.dataset.mode;
        alignModeBtns.forEach((b) => b.classList.toggle('active', b === btn));
        if (alignRow) alignRow.style.display = state.alignMode === 'manual' ? 'none' : '';
        manualBlock.style.display = state.alignMode === 'manual' ? '' : 'none';
        if (state.alignMode === 'manual') loadPointsForPair();
      });
    });

    // Chiamato da refreshSelectionUI() ad ogni cambio di selezione A/B, così
    // lo stato mostrato resta coerente con la coppia effettivamente scelta
    // (i punti sono legati alla coppia, non al confronto).
    window.refreshManualAlignStatus = function () {
      if (!state.selectedA || !state.selectedB) {
        state.manualControlPoints = [];
        updateStatusText();
        return;
      }
      loadPointsForPair();
    };

    async function loadPointsForPair() {
      if (!state.selectedA || !state.selectedB) return;
      const [a, b] = [state.selectedA, state.selectedB];
      let points = [];
      try {
        const res = await fetch(`api/control_points.php?capture_a_id=${a}&capture_b_id=${b}`);
        const data = await res.json();
        if (Array.isArray(data.points)) points = data.points;
      } catch (e) { /* nessun punto */ }
      // Coppia cambiata mentre si aspettava: i punti di un'altra coppia
      // allineerebbero queste riprese nel posto sbagliato.
      if (state.selectedA !== a || state.selectedB !== b) return;
      state.manualControlPoints = points;
      updateStatusText();
    }

    function updateStatusText() {
      if (!alignStatus) return;
      const n = state.manualControlPoints.length;
      if (n === 0) {
        alignStatus.textContent = 'Nessun punto salvato per questa coppia di riprese.';
      } else {
        alignStatus.textContent = n + (n === 1 ? ' punto di controllo salvato' : ' punti di controllo salvati') + ' per questa coppia.';
      }
    }

    function captureUrl(id) {
      const c = window.ORBITALEYE.captures.find((cap) => cap.id === id);
      return c ? window.ORBITALEYE.mediaBase + encodeURIComponent(c.relative_path) : null;
    }

    const openBtn = $('#open-control-points-btn');
    if (openBtn) {
      openBtn.addEventListener('click', () => {
        if (!state.selectedA || !state.selectedB) return;
        openEditor();
      });
    }

    function openEditor() {
      points = (state.manualControlPoints || []).map((p) => ({ ax: p.ax, ay: p.ay, bx: p.bx, by: p.by }));
      draft = null;
      natA = { w: 0, h: 0 };
      natB = { w: 0, h: 0 };
      cpMode = 'point';
      $$('.cp-mode-btn').forEach((b) => b.classList.toggle('active', b.dataset.mode === 'point'));
      ['a', 'b'].forEach((side) => { $('#cp-scroll-' + side).style.cursor = ''; });
      $('#cp-preview-row').style.display = 'none';
      $('#cp-status').textContent = '';

      const imgA = $('#cp-img-a');
      const imgB = $('#cp-img-b');
      imgA.onload = () => { natA = { w: imgA.naturalWidth, h: imgA.naturalHeight }; setZoom('a', 'fit'); };
      imgB.onload = () => { natB = { w: imgB.naturalWidth, h: imgB.naturalHeight }; setZoom('b', 'fit'); };
      editorPair = { a: state.selectedA, b: state.selectedB };
      imgA.src = captureUrl(editorPair.a);
      imgB.src = captureUrl(editorPair.b);

      panel.style.display = '';
      panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    const closeBtn = $('#cp-close-btn');
    if (closeBtn) closeBtn.addEventListener('click', () => { panel.style.display = 'none'; });

    $$('.cp-zoom-btn').forEach((btn) => {
      btn.addEventListener('click', () => setZoom(btn.dataset.target, btn.dataset.zoom));
    });

    ['a', 'b'].forEach((side) => {
      const slider = $('#cp-zoom-slider-' + side);
      if (!slider) return;
      slider.addEventListener('input', () => setZoom(side, parseInt(slider.value, 10) / 100));
    });

    function setZoom(target, spec) {
      const img = $('#cp-img-' + target);
      const scroll = $('#cp-scroll-' + target);
      const nat = target === 'a' ? natA : natB;
      if (!nat.w) return;
      const factor = spec === 'fit' ? (Math.min(1, scroll.clientWidth / nat.w) || 1) : parseFloat(spec);
      const capture = window.ORBITALEYE.captures.find((c) => c.id === (editorPair || {})[target]);
      const ratio = (capture && capture.display_ratio) || nat.w / nat.h;
      img.style.width = Math.round(nat.w * factor) + 'px';
      img.style.height = Math.round((nat.w * factor) / ratio) + 'px';
      $$('.cp-zoom-btn[data-target="' + target + '"]').forEach((b) => b.classList.toggle('active', b.dataset.zoom === spec));
      // Slider e pulsanti restano sincronizzati indipendentemente da quale dei
      // due ha innescato il cambio di zoom (slider trascinato o preset cliccato).
      const slider = $('#cp-zoom-slider-' + target);
      const label = $('#cp-zoom-val-' + target);
      const pct = Math.round(factor * 100);
      if (slider) slider.value = Math.min(800, Math.max(10, pct));
      if (label) label.textContent = pct + '%';
      renderMarkers();
    }

    function clientToNatural(img, nat, clientX, clientY) {
      const rect = img.getBoundingClientRect();
      const xFrac = (clientX - rect.left) / rect.width;
      const yFrac = (clientY - rect.top) / rect.height;
      return { x: xFrac * nat.w, y: yFrac * nat.h };
    }

    function pairColor(index) {
      return POINT_COLORS[index % POINT_COLORS.length];
    }

    function addMarker(wrap, leftPct, topPct, label, color, dashed) {
      const m = document.createElement('div');
      m.className = 'cp-marker';
      m.style.cssText = 'position:absolute; left:' + leftPct + '%; top:' + topPct + '%; width:22px; height:22px; '
        + 'margin:-11px 0 0 -11px; border-radius:50%; border:2px ' + (dashed ? 'dashed' : 'solid') + ' ' + color + '; '
        + 'background:rgba(0,0,0,0.5); color:' + color + '; font-size:11px; font-weight:bold; display:flex; '
        + 'align-items:center; justify-content:center; pointer-events:none; z-index:5;';
      m.textContent = label;
      wrap.appendChild(m);
    }

    function renderMarkers() {
      ['a', 'b'].forEach((side) => {
        const wrap = $('#cp-wrap-' + side);
        wrap.querySelectorAll('.cp-marker').forEach((m) => m.remove());
        const nat = side === 'a' ? natA : natB;
        if (!nat.w) return;
        points.forEach((p, i) => {
          const x = side === 'a' ? p.ax : p.bx;
          const y = side === 'a' ? p.ay : p.by;
          addMarker(wrap, (x / nat.w) * 100, (y / nat.h) * 100, i + 1, pairColor(i));
        });
        if (draft && side === 'a') {
          addMarker(wrap, (draft.ax / nat.w) * 100, (draft.ay / nat.h) * 100, '…', '#ffffff', true);
        }
      });
    }

    $('#cp-img-a').addEventListener('click', (e) => {
      if (!natA.w || cpMode !== 'point') return;
      const p = clientToNatural(e.target, natA, e.clientX, e.clientY);
      draft = { ax: p.x, ay: p.y };
      $('#cp-status').textContent = 'Punto impostato su A — ora clicca il punto corrispondente su B.';
      renderMarkers();
    });

    $('#cp-img-b').addEventListener('click', (e) => {
      if (!natB.w || cpMode !== 'point') return;
      if (!draft) {
        $('#cp-status').textContent = 'Clicca prima il punto su A, poi quello corrispondente qui su B.';
        return;
      }
      const p = clientToNatural(e.target, natB, e.clientX, e.clientY);
      points.push({ ax: draft.ax, ay: draft.ay, bx: p.x, by: p.y });
      draft = null;
      $('#cp-status').textContent = 'Punto ' + points.length + ' aggiunto. Clicca su A per aggiungerne un altro (minimo 3 per salvare).';
      renderMarkers();
    });

    $('#cp-undo-btn').addEventListener('click', () => {
      if (draft) {
        draft = null;
        $('#cp-status').textContent = 'Punto in sospeso su A annullato.';
      } else {
        points.pop();
        $('#cp-status').textContent = 'Ultima coppia di punti annullata.';
      }
      renderMarkers();
    });

    $('#cp-clear-btn').addEventListener('click', () => {
      points = [];
      draft = null;
      renderMarkers();
      $('#cp-status').textContent = 'Tutti i punti cancellati (non ancora salvato: chiudi senza salvare per annullare).';
    });

    $('#cp-preview-btn').addEventListener('click', async () => {
      if (points.length < 3) {
        $('#cp-status').textContent = "Servono almeno 3 punti per generare un'anteprima.";
        return;
      }
      $('#cp-status').textContent = 'Calcolo anteprima allineamento...';
      try {
        const res = await fetch('api/register_manual_preview.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ capture_a_id: editorPair.a, capture_b_id: editorPair.b, points }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        ['#cp-preview-aligned', '#cp-preview-blend'].forEach((sel) => applyAspect($(sel), editorPair.a));
        $('#cp-preview-aligned').src = data.urls.aligned_b + '&_=' + Date.now();
        $('#cp-preview-blend').src = data.urls.blend + '&_=' + Date.now();
        $('#cp-preview-row').style.display = '';
        $('#cp-status').textContent = 'Anteprima generata (' + data.method + '). Se i contorni nel blend sono nitidi senza sdoppiamenti, l\'allineamento è buono.';
      } catch (err) {
        $('#cp-status').textContent = 'Errore: ' + err.message;
      }
    });

    $('#cp-save-btn').addEventListener('click', async () => {
      if (points.length < 3) {
        $('#cp-status').textContent = 'Servono almeno 3 punti per salvare.';
        return;
      }
      $('#cp-status').textContent = 'Salvataggio in corso...';
      try {
        const res = await fetch('api/control_points.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ capture_a_id: editorPair.a, capture_b_id: editorPair.b, points }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.error || 'Errore');
        state.manualControlPoints = points.slice();
        updateStatusText();
        $('#cp-status').textContent = 'Salvati ' + data.count + ' punti di controllo per questa coppia di riprese.';
      } catch (err) {
        $('#cp-status').textContent = 'Errore: ' + err.message;
      }
    });
  })();

  refreshSelectionUI();

  const urlParams = new URLSearchParams(window.location.search);
  const cmpParam = urlParams.get('comparison');
  if (cmpParam) {
    window.loadComparison(parseInt(cmpParam, 10));
  }
})();
