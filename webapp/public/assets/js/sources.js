/** Pagina "Fonti incrociate" (sources.php): passaggi, aerei, punti di calore, navi e cronologia di uno studio. */
document.addEventListener('DOMContentLoaded', () => {
  const CFG = window.SOURCES;
  const $ = (s) => document.querySelector(s);
  const { node, it, when, num, units, api, table, fillTable, button, busy, latest } = PAGE;
  const area = $('#src-area');
  const daysAgo = (n) => new Date(Date.now() - n * 86400000).toISOString().slice(0, 10);
  const query = (o) => Object.entries(o).filter(([, v]) => v !== '' && v !== null && v !== undefined).map(([k, v]) => k + '=' + encodeURIComponent(v)).join('&');
  const submit = (form) => form.querySelector('[type="submit"]');
  const changed = () => window.dispatchEvent(new Event('oe-sources-changed')); // la cronologia va riletta
  const compass = (deg) => ['N', 'NE', 'E', 'SE', 'S', 'SO', 'O', 'NO'][Math.round(deg / 45) % 8];

  function tiles(box, list) {
    box.textContent = '';
    list.forEach(([value, label]) => {
      const d = box.appendChild(node('div', undefined, 'stat-tile'));
      d.appendChild(node('div', value, 'value')).style.fontSize = '18px';
      d.appendChild(node('div', label, 'label'));
    });
  }

  // ==================== Mappa ====================
  const map = PAGE.map('sources-map', $('#map-sat'), () => frame());
  const groups = Object.fromEntries(['radar', 'frame', 'hotspots', 'ships', 'aircraft', 'mark'].map((k) => [k, L.layerGroup().addTo(map)]));
  ['hotspots', 'aircraft', 'ships', 'radar'].forEach((k) => {
    const box = $('#map-' + k), sync = () => (box.checked ? groups[k].addTo(map) : map.removeLayer(groups[k]));
    box.addEventListener('change', sync);
    sync();
  });
  function frame() {
    groups.frame.clearLayers();
    const b = CFG.areas[area.value];
    if (!b) { map.setView([42, 12], 5); return; }
    L.rectangle(PAGE.bounds(b), { fill: false, color: '#d9f6f5', weight: 1.5, dashArray: '6 4' }).addTo(groups.frame);
    map.fitBounds(PAGE.bounds(b), { padding: [30, 30], maxZoom: 16 });
  }
  /** Porta la mappa su un punto, segnandolo. */
  function show(lat, lon, zoom) {
    groups.mark.clearLayers();
    L.circleMarker([lat, lon], { radius: 16, color: '#ffffff', weight: 2, fill: false }).addTo(groups.mark);
    map.setView([lat, lon], zoom);
    $('#sources-map').scrollIntoView({ behavior: 'smooth', block: 'center' });
  }
  const place = (lat, lon, zoom, digits = 4) => button(lat.toFixed(digits) + ', ' + lon.toFixed(digits), () => show(lat, lon, zoom), 'link-btn mono', 'Mostra sulla mappa');
  /** Riquadro di spiegazione di un segno: solo testo, i nomi vengono da fuori. */
  const popup = (...lines) => { const d = node('div'); lines.filter(Boolean).forEach((l, i) => d.appendChild(node(i ? 'div' : 'strong', l))); return d; };
  const dot = (lat, lon, radius, color, ...lines) => L.circleMarker([lat, lon], { radius, color: '#060a10', weight: 1.5, fillColor: color, fillOpacity: 0.95 }).bindPopup(popup(...lines));
  frame();

  // Riaprendo la pagina si ritrovano i lavori ancora in corso.
  const running = fetch('api/jobs.php?study_id=' + CFG.studyId).then((r) => r.json()).then((d) => d.jobs || []).catch(() => []);

  // ==================== Passaggi ====================
  (function passes() {
    const form = $('#passes-form'), status = $('#passes-status'), list = $('#passes-list'), ics = $('#passes-ics');
    const fresh = latest();
    const link = () => { if (ics) ics.href = 'api/passes.php?' + query({ study_id: CFG.studyId, area: area.value }); };
    area.addEventListener('change', () => { fresh(); link(); list.textContent = ''; status.textContent = ''; });
    link();
    // Scaricato da qui: se le orbite non rispondono l'errore si legge nella pagina.
    if (ics) ics.addEventListener('click', (e) => {
      e.preventDefault();
      if (ics.dataset.busy) return;
      ics.dataset.busy = '1';
      busy([], status, 'Preparazione del calendario…', async () => {
        const res = await fetch(ics.href);
        if (!res.ok) throw new Error((await res.json()).error);
        const a = node('a');
        a.href = URL.createObjectURL(await res.blob());
        a.download = `orbitaleye_passaggi_${CFG.studyId}.ics`;
        a.click();
        setTimeout(() => URL.revokeObjectURL(a.href), 10000);
        status.textContent = 'Calendario scaricato: i prossimi 10 giorni di Sentinel e Landsat.';
      }).finally(() => { delete ics.dataset.busy; });
    });
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const chosen = [...form.querySelectorAll('[name="groups"]:checked')].map((c) => c.value);
      const [start, days] = form.period.value.split(',').map(Number);
      busy(submit(form), status, 'Lettura delle orbite e calcolo…', async () => {
        list.textContent = '';
        const mine = fresh();
        const r = await api('api/passes.php', { study_id: CFG.studyId, area: area.value, groups: chosen, start_day: start, days });
        if (!mine()) return; // intanto è cambiata l'area
        status.textContent = `${r.area_name}: ${r.passes.length === 1 ? 'un passaggio' : r.passes.length + ' passaggi'}. Gli orari sono in UTC, con un margine di pochi secondi. ${r.credit}.` + (r.errors.length ? ' ' + r.errors.join(' ') : '');
        const now = new Date().toISOString();
        const rows = r.passes.map((p) => {
          const c = node('span', CFG.certainty[p.certainty][0], 'badge ' + ({ planned: 'badge-green', likely: 'badge-cyan', edge: 'badge-amber' }[p.certainty] || ''));
          c.title = CFG.certainty[p.certainty][1];
          return [when(p.time) + (p.time < now ? ' (passato)' : ''), p.satellite === p.name ? p.name : `${p.name} · ${p.satellite}`, c, (p.sensor === 'radar' ? 'radar' : p.sun > 0 ? 'ottico, di giorno' : 'ottico, di notte') + `, ${num(p.gsd, p.gsd % 1 ? 1 : 0)} m`,
            `da ${compass(p.azimuth)}, ${num(p.sensor === 'radar' ? p.incidence : p.tilt)}°`];
        });
        list.className = rows.length > 14 ? 'scroll-box' : '';
        fillTable(list, ['Quando (UTC)', 'Satellite', '', 'Sensore', 'Guarda'], rows, 'Nessun passaggio nel periodo.');
      });
    });
  })();

  // ==================== Sorveglianze ====================
  function watcher(kind, box, info, marginOf, note, status) {
    const draw = (w) => {
      box.checked = !!w;
      info.textContent = '';
      if (!w) return;
      info.append(`${w.area_name}, dal ${when(w.since)} UTC. ` + (w.last_ok_at ? `Ultima lettura ${when(w.last_ok_at)} UTC.` : 'In attesa della prima lettura.'));
      info.append(' Per cambiare area o margine, spegnila e riaccendila.');
      if (w.error) info.append(node('div', 'Ultimo errore: ' + w.error, 'text-danger'));
      if (!w.sampler) info.append(node('div', note, 'text-warning'));
    };
    box.addEventListener('change', () => {
      const on = box.checked;
      busy(box, status, '', async () => {
        const r = await api('api/source_watch.php', { study_id: CFG.studyId, kind, area: area.value, margin_m: marginOf() }, on ? 'POST' : 'DELETE');
        draw(r.watch);
        status.textContent = on ? 'Sorveglianza avviata.' : 'Sorveglianza fermata: ciò che è già registrato resta.';
      }).then(() => { if (status.textContent.startsWith('Errore')) box.checked = !on; });
    });
    return draw;
  }

  // ==================== Aerei ====================
  (function aircraft() {
    const form = $('#aircraft-form'), status = $('#aircraft-status'), days = $('#aircraft-days'), military = $('#aircraft-military');
    const drawWatch = watcher('aircraft', $('#aircraft-watch'), $('#aircraft-watch-info'), () => +form.margin_m.value,
      'Il controllo ogni quarto d\'ora non risulta attivo: senza, si legge solo ogni sei ore e quasi tutti i passaggi sfuggono. Va aggiunta la riga del cron per webapp/cli/sample_sources.php (vedi README).', status);
    const icon = (a) => L.divIcon({
      className: 'plane-icon' + (a.military ? ' military' : ''), iconSize: [22, 22],
      html: `<svg viewBox="0 0 24 24" width="22" height="22" style="transform:rotate(${+a.track || 0}deg)"><path d="M12 1.5l2 7.5 8.5 5v2.2L14 13.8l-.7 5 2.7 2v1.6L12 21.2l-4 1.2v-1.6l2.7-2-.7-5-8.5 2.4V14L10 9z"/></svg>`,
    });
    const what = (a) => a.description || a.type || '—';
    const height = (a) => (a.on_ground ? 'a terra' : a.altitude_m === null ? '—' : num(a.altitude_m) + ' m');

    form.addEventListener('submit', (e) => {
      e.preventDefault();
      busy(submit(form), status, 'Lettura…', async () => {
        const r = await api('api/aircraft.php', { study_id: CFG.studyId, area: area.value, margin_m: +form.margin_m.value });
        groups.aircraft.clearLayers();
        r.aircraft.forEach((a) => L.marker([a.lat, a.lon], { icon: icon(a), title: a.callsign || a.registration || a.hex })
          .bindPopup(popup(a.callsign || a.registration || a.hex, what(a), [a.registration, a.operator].filter(Boolean).join(' · '), height(a) + (a.speed_kmh ? `, ${num(a.speed_kmh)} km/h` : ''), a.military ? 'militare' : '')).addTo(groups.aircraft));
        if (r.aircraft.length) map.fitBounds(PAGE.bounds(r.bbox));
        const at = new Date(Date.now() - r.age_s * 1000).toISOString();
        status.textContent = (r.aircraft.length ? `Sopra l'area: ${r.aircraft.length}. ` : 'Nessuno sopra l\'area. ') + `Letto alle ${at.slice(11, 19)} UTC; ${r.in_zone} nel raggio di ${r.zone_km} km`
          + (r.in_zone ? '.' : ': qui forse non ci sono ricevitori.') + ' ' + r.credit + '.';
        const box = $('#aircraft-now');
        box.className = r.aircraft.length > 12 ? 'scroll-box' : '';
        fillTable(box, ['Nominativo', 'Velivolo', 'Marche', 'Quota', 'Velocità', '', 'Posizione'], r.aircraft.map((a) => [a.callsign || '—', what(a), `${a.registration || '—'} · ${a.hex}`, height(a),
          a.speed_kmh === null ? '—' : num(a.speed_kmh) + ' km/h', a.military ? node('span', 'militare', 'badge badge-magenta') : '', place(a.lat, a.lon, 12)]), '');
      });
    });

    const fresh = latest();
    async function load() {
      const mine = fresh();
      const p = { study_id: CFG.studyId, from: daysAgo(days.value - 1), military: military.checked ? 1 : '' };
      const r = await api('api/aircraft.php?' + query(p));
      if (!mine()) return;
      drawWatch(r.watch);
      // Anche con il periodo vuoto: il resto del registro si deve poter vedere e svuotare.
      $('#aircraft-log').style.display = r.any || r.watch ? '' : 'none';
      $('#aircraft-csv').href = 'api/aircraft.php?' + query({ ...p, format: 'csv' });
      const sum = (k) => r.days.reduce((s, d) => s + d[k], 0);
      tiles($('#aircraft-stats'), [[num(sum('total')), 'Velivoli (uno per giorno)'], [num(sum('military')), 'Militari'], [num(sum('ground')), 'Visti a terra'], [String(r.days.length), 'Giorni con passaggi']]);
      fillTable($('#aircraft-regulars'), ['Velivolo', 'Marche', 'Giorni', 'Di cui a terra', 'Ultimo', 'Nominativi'], r.regulars.map((a) => [(a.description || a.type || '—') + (a.military ? ' (militare)' : ''), `${a.registration || '—'} · ${a.hex}`,
        String(a.days), String(a.ground_days), it(a.last), (a.callsigns || '—').split(',').slice(0, 4).join(', ')]), 'Nessuno visto in più di un giorno nel periodo.');
      fillTable($('#aircraft-rows'), ['Data', 'Ore (UTC)', 'Nominativo', 'Velivolo', 'Marche', 'Quota minima', ''], r.rows.map((a) => [it(a.date), a.first_seen.slice(11, 16) + (a.samples > 1 ? '–' + a.last_seen.slice(11, 16) : ''), a.callsign || '—',
        a.description || a.type || '—', `${a.registration || '—'} · ${a.hex}`, a.ground ? 'a terra' : a.min_altitude_m === null ? '—' : num(+a.min_altitude_m) + ' m', a.military ? node('span', 'militare', 'badge badge-magenta') : '']), 'Nessun passaggio registrato nel periodo.');
      $('#aircraft-more').textContent = r.total > r.rows.length ? `Le ${r.rows.length} righe più recenti di ${num(r.total)}: le altre sono nel CSV.` : '';
    }
    const reload = () => busy([], status, '', load);
    days.addEventListener('change', reload);
    military.addEventListener('change', reload);
    $('#aircraft-watch').addEventListener('change', () => setTimeout(reload, 1500));
    $('#aircraft-clear').addEventListener('click', () => {
      if (!window.confirm('Cancellare tutto il registro degli aerei di questo studio?')) return;
      busy([], status, '', async () => { await api('api/aircraft.php', { study_id: CFG.studyId }, 'DELETE'); status.textContent = 'Registro svuotato.'; await load(); changed(); });
    });
    reload();
  })();

  // ==================== Punti di calore ====================
  (function hotspots() {
    const form = $('#hotspots-form'), status = $('#hotspots-status'), days = $('#hotspots-days');
    const drawWatch = watcher('hotspots', $('#hotspots-watch'), $('#hotspots-watch-info'), () => +form.margin_m.value, '', status);
    // Un campo nascosto con una data non valida bloccherebbe "Leggi" senza dirlo.
    const dates = () => {
      const on = form.period.value === 'dates';
      $('#hf-dates').style.display = on ? '' : 'none';
      $('#hf-from').disabled = $('#hf-to').disabled = !on;
    };
    form.period.addEventListener('change', dates);
    dates();

    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const chosen = form.period.value === 'dates';
      const p = { study_id: CFG.studyId, area: area.value, margin_m: +form.margin_m.value, ...(chosen ? { from: $('#hf-from').value, to: $('#hf-to').value } : { days: +form.period.value }) };
      if (chosen && (!p.from || !p.to)) { status.textContent = 'Indica le due date.'; return; }
      busy(submit(form), status, 'Lettura da NASA FIRMS…', async () => {
        const r = await api('api/hotspots.php', p);
        status.textContent = (r.found ? (r.found === 1 ? 'Un punto' : `${num(r.found)} punti`) : 'Nessun punto di calore') + ` fra il ${it(r.from)} e il ${it(r.to)}. ${r.credit}.` + (r.errors.length ? ' ' + r.errors.join(' ') : '');
        days.value = '0';
        await load();
        changed();
        if (r.found) map.fitBounds(PAGE.bounds(r.bbox));
      });
    });

    const fresh = latest();
    async function load() {
      const mine = fresh();
      const p = { study_id: CFG.studyId, from: +days.value ? daysAgo(days.value - 1) : '' };
      const r = await api('api/hotspots.php?' + query(p));
      if (!mine()) return;
      drawWatch(r.watch);
      groups.hotspots.clearLayers();
      r.points.forEach(([lon, lat, time, satellite, frp, confidence, night]) => dot(lat, lon, Math.min(14, 4 + Math.sqrt(frp)), '#ff8f26',
        `${num(frp, 1)} MW`, `${when(time)} UTC, ${night ? 'di notte' : 'di giorno'}`, `${satellite}, confidenza ${CFG.confidence[confidence]}`).addTo(groups.hotspots));
      if (r.total || +days.value) $('#hotspots-view').style.display = '';
      if (!r.total && !+days.value) $('#hotspots-view').style.display = 'none';
      $('#hotspots-count').textContent = r.total === 1 ? 'un rilevamento' : `${num(r.total)} rilevamenti in ${r.places_total === 1 ? 'un luogo' : num(r.places_total) + ' luoghi'}`;
      document.querySelectorAll('[data-hotspots]').forEach((a) => { a.href = 'api/hotspots.php?' + query({ ...p, format: a.dataset.hotspots }); });
      fillTable($('#hotspots-places'), ['Centro', 'Rilevamenti', 'Giorni diversi', 'Potenza massima', 'Primo (UTC)', 'Ultimo (UTC)', 'Confidenza'], r.places.map((q) => [place(q.lat, q.lon, 13), String(q.count), String(q.days), num(q.frp_mw, 1) + ' MW',
        when(q.first), when(q.last), CFG.confidence[q.confidence]]), 'Nessuno nel periodo.');
      $('#hotspots-more').textContent = [r.total > r.points.length ? `Sulla mappa i ${num(r.points.length)} punti più recenti.` : '', r.places_total > r.places.length ? `Nella tabella i ${r.places.length} luoghi più intensi.` : '',
        r.total > r.points.length || r.places_total > r.places.length ? 'Nei file da scaricare ci sono tutti.' : ''].filter(Boolean).join(' ');
    }
    const reload = () => busy([], status, '', load);
    days.addEventListener('change', reload);
    $('#hotspots-clear').addEventListener('click', () => {
      if (!window.confirm('Togliere dallo studio tutti i punti di calore letti?')) return;
      busy([], status, '', async () => { await api('api/hotspots.php', { study_id: CFG.studyId }, 'DELETE'); status.textContent = 'Punti tolti dallo studio.'; days.value = '0'; await load(); changed(); });
    });
    reload();
  })();

  // ==================== Navi ====================
  (function ships() {
    const form = $('#ships-form'), status = $('#ships-status'), planBox = $('#ships-plan'), select = $('#ships-select');
    const fresh = latest();
    let scans = CFG.scans, current = 0;

    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const p = { study_id: CFG.studyId, area: area.value, margin_m: +form.margin_m.value };
      busy(submit(form), status, 'Ricerca dei passaggi…', async () => {
        planBox.textContent = '';
        const mine = fresh(), r = await api('api/ships.php', p);
        status.textContent = '';
        // Intanto è cambiata l'area o il margine: quel piano cercherebbe altrove.
        if (mine()) plan(r.plan, p);
      });
    });
    [form, area].forEach((x) => x.addEventListener('change', () => { fresh(); planBox.textContent = ''; }));

    function plan(r, p) {
      const line = planBox.appendChild(node('div', undefined, 'sentinel-toolbar'));
      line.appendChild(node('label', 'Passaggio', 'hint')).htmlFor = 'ships-when';
      const choose = line.appendChild(node('select'));
      choose.id = 'ships-when';
      r.choices.forEach((c) => { const o = node('option', when(c.datetime) + ' UTC'); o.value = c.datetime; choose.appendChild(o); });
      const go = line.appendChild(button('Cerca le navi', () => busy([go, submit(form)], status, '', async () => {
        const done = await runJob('ships', { ...p, when: choose.value, label: 'Navi dal radar' }, status);
        await finished(done);
      }), 'btn btn-primary'));
      line.appendChild(node('span', `Circa ${units(r.units)}: legge questo passaggio e ${r.earlier.length} di quelli prima. Un paio di minuti.`, 'hint'));
    }
    async function finished(r) {
      const s = (await api('api/ships.php?id=' + r.scan_id)).scan;
      scans = [{ id: s.id, pass_at: s.pass_at, summary: s.summary, area_name: s.area_name }, ...scans.filter((x) => x.id !== s.id)].sort((a, b) => b.pass_at.localeCompare(a.pass_at));
      planBox.textContent = '';
      status.textContent = `Trovate: ${s.summary}.`;
      fill(s.id);
      await open(s.id, true);
      changed();
    }
    running.then((jobs) => jobs.filter((j) => j.type === 'ships').forEach((j) => busy(submit(form), status, '', async () => finished(await waitJob(j, status)))));

    function fill(id) {
      select.textContent = '';
      scans.forEach((s) => { const o = node('option', `${when(s.pass_at)} UTC — ${s.summary}`); o.value = s.id; select.appendChild(o); });
      if (id) select.value = id;
      $('#ships-view').style.display = scans.length ? '' : 'none';
    }

    async function open(id, focus) {
      current = id;
      const s = (await api('api/ships.php?id=' + id)).scan;
      if (current !== id) return;
      groups.ships.clearLayers();
      groups.radar.clearLayers();
      L.imageOverlay(s.radar_url, PAGE.bounds(s.bbox), { attribution: 'Sentinel-1: dati Copernicus modificati' }).addTo(groups.radar);
      s.ships.forEach((x) => dot(x.lat, x.lon, x.fixed ? 4 : 6, x.fixed ? '#9aa4b2' : '#38ffb0', x.fixed ? 'Già lì nei passaggi prima' : 'Nave', `lunga circa ${num(x.length_m)} m` + (x.axis_deg === null ? '' : `, asse ${x.axis_deg}°`),
        x.near_shore ? 'vicino alla riva: può essere un\'altra struttura' : '').addTo(groups.ships));
      if (focus) map.fitBounds(PAGE.bounds(s.bbox));
      tiles($('#ships-stats'), [[num(s.stats.moving), 'Navi'], [num(s.stats.fixed), 'Punti fissi'], [num(s.stats.sea_km2, 1) + ' km²', 'Acqua cercata'], [String(s.stats.compared), 'Passaggi di confronto']]);
      const rows = [...s.ships].sort((a, b) => a.fixed - b.fixed || b.length_m - a.length_m).map((x) => [x.fixed ? 'punto fisso' : 'nave', '~' + num(x.length_m) + ' m', x.axis_deg === null ? '—' : x.axis_deg + '°', num(x.contrast_db, 1) + ' dB',
        x.near_shore ? 'vicino alla riva' : '', place(x.lat, x.lon, 15, 5)]);
      fillTable($('#ships-list'), ['', 'Lunghezza', 'Asse', 'Contrasto', '', 'Posizione'], rows, 'Nessuna nave su questo tratto di mare.');
      $('#ships-note').textContent = 'Le lunghezze hanno un errore di 20-30 metri. L\'asse dice come è orientata la nave, non da che parte va.'
        + (s.stats.covered < 0.98 ? ` Il passaggio copre solo il ${num(s.stats.covered * 100)}% dell'acqua dell'area.` : '')
        + (s.stats.compared ? '' : ' Mancano passaggi di confronto: boe e piattaforme non si distinguono dalle navi.')
        + (s.stats.compared && s.stats.unchecked ? ` ${s.stats.unchecked === 1 ? 'Un punto è' : num(s.stats.unchecked) + ' punti sono'} dove nessun passaggio di confronto arriva: può essere una boa.` : '');
      document.querySelectorAll('[data-ships]').forEach((a) => { a.href = `api/ships.php?id=${s.id}&format=${a.dataset.ships}`; });
      const day = s.pass_at.slice(0, 10), next = new Date(Date.parse(day) + 86400000).toISOString().slice(0, 10);
      const [x0, y0, x1, y1] = s.bbox;
      $('#ships-ais').href = 'https://globalfishingwatch.org/map/?' + query({ latitude: ((y0 + y1) / 2).toFixed(2), longitude: ((x0 + x1) / 2).toFixed(2), zoom: 9, start: day + 'T00:00:00.000Z', end: next + 'T00:00:00.000Z' });
    }
    select.addEventListener('change', () => busy([], status, '', () => open(+select.value, true)));
    $('#ships-delete').addEventListener('click', () => {
      if (!window.confirm('Eliminare questa ricerca?')) return;
      busy([], status, '', async () => {
        await api('api/ships.php', { id: +select.value }, 'DELETE');
        scans = scans.filter((x) => x.id !== +select.value);
        groups.ships.clearLayers();
        groups.radar.clearLayers();
        status.textContent = 'Ricerca eliminata.';
        fill();
        if (scans.length) await open(scans[0].id);
        changed();
      });
    });
    const wanted = +new URLSearchParams(location.search).get('scan');
    fill(scans.some((s) => s.id === wanted) ? wanted : undefined);
    if (scans.length) busy([], status, '', () => open(+select.value, !!wanted));
  })();

  // ==================== Cronologia ====================
  (function timeline() {
    const status = $('#timeline-status'), days = $('#timeline-days'), list = $('#timeline-list'), chart = $('#timeline-chart');
    const kinds = () => [...document.querySelectorAll('#cronologia [name="kinds"]:checked')].map((c) => c.value);
    const fresh = latest();
    let events = [], filtered = false;

    function rows(chosen) {
      fillTable(list, ['Data', 'Fonte', 'Che cosa', 'Dettaglio'], chosen.map((e) => {
        const a = node('a', e.title);
        a.href = e.link;
        const [name, icon] = CFG.kinds[e.kind];
        return [it(e.date) + (e.time ? ' ' + e.time + ' UTC' : '') + (e.until && e.until !== e.date ? ' – ' + it(e.until) : ''), icon + ' ' + name, a, e.detail];
      }), filtered ? 'Nessun evento con le fonti e il periodo scelti.' : 'Nessun evento: scarica riprese, crea serie o leggi una delle fonti qui sopra.');
    }
    function draw() {
      TimelineChart.draw(chart, events, CFG.kinds, (picked) => {
        rows(picked);
        status.textContent = picked.length === 1 ? 'Un evento scelto dal grafico. ' : `${picked.length} eventi scelti dal grafico. `;
        status.appendChild(button('Mostra tutti', () => { rows(events); status.textContent = ''; }));
      });
    }
    async function load() {
      const mine = fresh(), k = kinds();
      const p = { study_id: CFG.studyId, from: +days.value ? daysAgo(+days.value) : '', kinds: k.join(',') };
      // Nessuna fonte scelta: senza indirizzo il pulsante è spento, o il CSV le conterrebbe tutte.
      if (k.length) $('#timeline-csv').href = 'api/timeline.php?' + query({ ...p, format: 'csv' });
      else $('#timeline-csv').removeAttribute('href');
      const r = k.length ? await api('api/timeline.php?' + query(p)) : { events: [], total: 0 };
      if (!mine()) return;
      events = r.events;
      filtered = +days.value > 0 || k.length < Object.keys(CFG.kinds).length;
      status.textContent = r.total > events.length ? `I ${events.length} più recenti di ${num(r.total)}: gli altri sono nel CSV.` : '';
      rows(events);
      draw();
    }
    const reload = () => busy([], status, '', load);
    document.querySelectorAll('#cronologia [name="kinds"]').forEach((c) => c.addEventListener('change', reload));
    days.addEventListener('change', reload);
    window.addEventListener('oe-sources-changed', reload);
    let resize = null;
    PAGE.onWidth(chart, () => { clearTimeout(resize); resize = setTimeout(draw, 150); });
    reload();
  })();

  area.addEventListener('change', frame);
});
