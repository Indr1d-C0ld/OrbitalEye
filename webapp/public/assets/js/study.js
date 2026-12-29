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

  // ---------- Zoom & pan (zoom-pan.js) ----------
  // Lo stage principale (overlay/heatmap/maschera) e il visore A/B
  // (ab-viewer.js) si passano l'inquadratura con getView/setView.
  const stageZoom = createZoomPan([{ viewport: $('#stage-viewport'), content: $('#stage-content') }], {
    enabled: () => !!state.currentComparison,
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

  // ---------- Pannelli con un file loro ----------
  setupEnhancePanel({ applyAspect });
  setupSpectralPanel({ applyAspect, esc });
  setupControlPointsEditor({ state, applyAspect });

  refreshSelectionUI();

  const urlParams = new URLSearchParams(window.location.search);
  const cmpParam = urlParams.get('comparison');
  if (cmpParam) {
    window.loadComparison(parseInt(cmpParam, 10));
  }
})();
