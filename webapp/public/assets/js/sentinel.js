/** Pagina "Sentinel nel tempo" (sentinel.php): serie temporali e danni dal radar. */
document.addEventListener('DOMContentLoaded', () => {
  const CFG = window.SENTINEL;
  const $ = (s) => document.querySelector(s);
  const node = (tag, text, cls) => {
    const e = document.createElement(tag);
    if (text !== undefined) e.textContent = text;
    if (cls) e.className = cls;
    return e;
  };
  const it = (date) => (date ? date.split('-').reverse().join('/') : '—');
  const num = (v, d) => v.toLocaleString('it-IT', { minimumFractionDigits: d, maximumFractionDigits: d });
  const area = (m2) => (m2 >= 1e6 ? num(m2 / 1e6, 2) + ' km²' : m2 >= 10000 ? num(m2 / 10000, 1) + ' ha' : num(m2, 0) + ' m²');
  const units = (u) => num(Math.ceil(u), 0) + ' unità Copernicus';

  async function api(url, body, method) {
    const res = await fetch(url, body ? { method: method || 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : undefined);
    let data;
    try { data = await res.json(); } catch (e) { throw new Error('risposta non valida dal server (HTTP ' + res.status + ')'); }
    if (!res.ok) throw new Error(data.error || 'Errore ' + res.status);
    return data;
  }

  /** Tabella da righe di celle: testo o nodo. */
  function table(head, rows) {
    const t = node('table'), tr = node('tr');
    head.forEach((h) => tr.appendChild(node('th', h)));
    t.appendChild(node('thead')).appendChild(tr);
    const body = t.appendChild(node('tbody'));
    rows.forEach((cells) => {
      const r = body.appendChild(node('tr'));
      cells.forEach((c) => {
        const td = r.appendChild(node('td'));
        if (c instanceof Node) td.appendChild(c); else td.textContent = c;
      });
    });
    return t;
  }

  // Riaprendo la pagina si ritrovano i lavori ancora in corso: senza, si
  // rilancerebbero, pagandoli due volte.
  const running = fetch('api/jobs.php?study_id=' + CFG.studyId).then((r) => r.json()).then((d) => d.jobs || []).catch(() => []);

  // ==================== Serie temporali ====================
  (function series() {
    const form = $('#series-form'), status = $('#series-status'), cost = $('#series-cost');
    const select = $('#series-select'), range = $('#series-range'), orbit = $('#series-orbit');
    let list = [], data = null, charts = [];

    const params = () => ({
      study_id: CFG.studyId, area: form.area.value, name: form.name.value, years: +form.years.value,
      sensors: [...form.querySelectorAll('[name="sensors"]:checked')].map((c) => c.value), watch: form.watch.checked,
    });

    // Costo previsto, a ogni cambio delle scelte: solo l'ultima risposta conta.
    let asked = 0;
    async function estimate() {
      const mine = ++asked, p = params();
      if (!p.area || !p.sensors.length) { cost.textContent = p.sensors.length ? '' : 'Scegli almeno un sensore.'; return; }
      try {
        const e = await api('api/series.php', { action: 'estimate', ...p });
        if (mine === asked) cost.textContent = `Costo previsto: circa ${units(e.units)}, pixel di ${num(e.res_m, 0)} m.`;
      } catch (err) {
        if (mine === asked) cost.textContent = 'Costo non stimabile: ' + err.message;
      }
    }
    form.addEventListener('change', (e) => { if (e.target.name !== 'name' && e.target.name !== 'watch') estimate(); });
    if (form.area.value) estimate();

    async function follow(start, message) {
      const buttons = [form.querySelector('[type="submit"]'), $('#series-refresh')].filter((b) => !b.disabled);
      buttons.forEach((b) => { b.disabled = true; });
      try {
        const r = await start();
        status.textContent = message(r);
        await load(r.series_id);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
        await load().catch(() => {}); // una serie letta in parte resta in elenco
      } finally {
        buttons.forEach((b) => { b.disabled = false; });
      }
    }
    const job = (p, message) => follow(() => runJob('series', p, status), message);
    running.then(async (jobs) => {
      for (const j of jobs.filter((x) => x.type === 'series')) {
        await follow(() => waitJob(j, status), (r) => `Serie pronta: ${r.new_points} passaggi letti.`);
      }
    });
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const p = params();
      if (!p.sensors.length) { status.textContent = 'Scegli almeno un sensore.'; return; }
      job({ ...p, label: 'Serie temporale' }, (r) => `Serie creata: ${r.new_points} passaggi letti.`);
    });

    async function load(wanted) {
      list = (await api('api/series.php?study_id=' + CFG.studyId)).series;
      $('#series-view').style.display = list.length ? '' : 'none';
      if (!list.length) return;
      const keep = wanted || +select.value;
      select.textContent = '';
      list.forEach((s) => {
        const o = node('option', s.name + (s.watch ? ' · sorvegliata' : ''));
        o.value = s.id;
        select.appendChild(o);
      });
      select.value = list.some((s) => s.id === keep) ? keep : list[list.length - 1].id;
      await open(+select.value);
    }

    async function open(id) {
      const got = await api('api/series.php?id=' + id);
      if (+select.value !== id) return; // nel frattempo se n'è scelta un'altra
      data = got;
      const s = data.series;
      $('#series-csv').href = 'api/series.php?format=csv&id=' + id;
      $('#series-watch').checked = s.watch;
      $('#series-sensitivity').value = s.sensitivity;
      const used = data.passes.reduce((a, p) => a + p.used, 0), read = data.passes.reduce((a, p) => a + p.read, 0);
      $('#series-info').textContent = `${area(s.km2 * 1e6)}, dal ${it(s.date_from)}. ${used} passaggi usati su ${read}`
        + (read > used ? ' (gli altri coperti in parte dalle nuvole o fuori fascia)' : '') + '.'
        + (s.last_error ? ' Ultimo aggiornamento non riuscito: ' + s.last_error : '');
      const orbits = [...new Set(data.tracks.filter((t) => t.orbit).map((t) => t.orbit))];
      const before = +orbit.value;
      orbit.textContent = '';
      orbits.forEach((n) => { const o = node('option', String(n)); o.value = n; orbit.appendChild(o); });
      if (orbits.includes(before)) orbit.value = before;
      $('#series-orbit-box').style.display = orbits.length > 1 ? '' : 'none';
      render();
    }

    const format = (metric) => {
      const unit = CFG.metrics[metric].unit;
      return (v) => (unit === '%' ? (v * 100).toLocaleString('it-IT', { maximumFractionDigits: 1 }) + '%' : unit === 'dB' ? num(v, 1) + ' dB' : num(v, 2)).replace('-', '−');
    };

    function render() {
      const box = $('#series-charts');
      box.textContent = '';
      charts = [];
      const tracks = data.tracks.filter((t) => !t.orbit || t.orbit === +orbit.value || !$('#series-orbit').options.length);
      const dates = tracks.flatMap((t) => t.points.map((p) => p.date)).sort();
      $('#series-events').textContent = $('#series-table').textContent = '';
      if (!dates.length) { box.appendChild(node('div', 'Nessun passaggio leggibile.', 'hint')); return; }
      const to = SeriesChart.time(dates[dates.length - 1]);
      const days = +range.value;
      const from = days ? to - days * 86400000 : SeriesChart.time(dates[0]);
      // Cursore comune: la stessa data su tutti i grafici.
      const move = (t) => charts.forEach((c) => (t === null ? c.hide() : c.show(Math.max(from, Math.min(to, t)))));
      // Prima tutti i riquadri, poi i disegni: la larghezza dipende da quanti sono.
      const plots = tracks.map((t) => {
        const m = CFG.metrics[t.metric];
        const card = box.appendChild(node('div', undefined, 'series-card'));
        const title = card.appendChild(node('div', undefined, 'series-title'));
        title.appendChild(node('strong', m.name));
        title.appendChild(node('span', ' ' + m.what + (t.orbit ? ', orbita ' + t.orbit : '')));
        return card.appendChild(node('div', undefined, 'series-plot'));
      });
      tracks.forEach((t, i) => {
        const m = CFG.metrics[t.metric];
        const events = data.events.filter((e) => e.metric === t.metric && e.orbit === t.orbit);
        const last = t.points[t.points.length - 1];
        charts.push(SeriesChart.draw(plots[i], {
          points: t.points, events, from, to, minSpan: m.min * 2, format: format(t.metric), onMove: move,
          label: `${m.name}, ${m.what}: ${t.points.length} passaggi, ultimo valore ${last ? format(t.metric)(last.value) + ' il ' + it(last.date) : 'non disponibile'}, ${events.length} anomalie`,
        }));
      });

      const evBox = $('#series-events');
      evBox.textContent = '';
      if (!data.events.length) {
        evBox.appendChild(node('div', 'Nessun valore fuori dall\'atteso confermato da due passaggi di fila.', 'hint'));
      } else {
        const wrap = evBox.appendChild(node('div', undefined, 'table-responsive'));
        const rows = data.events.slice(0, 40).map((e) => [it(e.from), e.open ? 'in corso' : it(e.to), (e.sign < 0 ? '▼ ' : '▲ ') + e.text + (e.orbit ? ` (orbita ${e.orbit})` : '')]);
        wrap.appendChild(table(['Dal', 'Al', 'Che cosa'], rows));
        if (data.events.length > 40) evBox.appendChild(node('div', `Le 40 più recenti di ${data.events.length}: se sono troppe abbassa la sensibilità.`, 'hint'));
      }

      const byDate = new Map();
      tracks.forEach((t) => t.points.forEach((p) => {
        if (!byDate.has(p.date)) byDate.set(p.date, {});
        byDate.get(p.date)[t.metric + t.orbit] = format(t.metric)(p.value);
      }));
      const tBox = $('#series-table');
      tBox.textContent = '';
      tBox.appendChild(table(['Data', ...tracks.map((t) => CFG.metrics[t.metric].name + (t.orbit ? ' ' + t.orbit : ''))],
        [...byDate.keys()].sort().reverse().map((d) => [it(d), ...tracks.map((t) => byDate.get(d)[t.metric + t.orbit] ?? '')])));
    }

    const guarded = (fn) => async () => { try { await fn(); } catch (err) { status.textContent = 'Errore: ' + err.message; } };
    select.addEventListener('change', guarded(() => open(+select.value)));
    [range, orbit].forEach((e) => e.addEventListener('change', render));
    const watch = guarded(async () => {
      const id = +select.value;
      const on = $('#series-watch').checked;
      await api('api/series.php', { action: 'watch', id, watch: on, sensitivity: $('#series-sensitivity').value });
      status.textContent = on ? 'Serie sorvegliata: si aggiorna da sola e avvisa delle anomalie nuove, non di quelle già in elenco.' : 'Serie non sorvegliata.';
      await load(id);
    });
    $('#series-watch').addEventListener('change', watch);
    $('#series-sensitivity').addEventListener('change', watch);
    $('#series-refresh').addEventListener('click', () => job({ study_id: CFG.studyId, series_id: +select.value, label: 'Serie temporale' },
      (r) => `Aggiornata: ${r.new_points} passaggi letti, compresi gli ultimi giorni già noti.`));
    $('#series-delete').addEventListener('click', guarded(async () => {
      const s = list.find((x) => x.id === +select.value);
      if (!s || !window.confirm(`Eliminare la serie "${s.name}" e tutti i suoi valori?`)) return;
      await api('api/series.php', { id: s.id }, 'DELETE');
      status.textContent = 'Serie eliminata.';
      await load();
    }));
    let resize = null;
    window.addEventListener('resize', () => { clearTimeout(resize); resize = setTimeout(() => { if (data && list.length) render(); }, 200); });
    guarded(() => load(+new URLSearchParams(location.search).get('series')))();
  })();

  // ==================== Danni dal radar ====================
  (function damage() {
    const form = $('#damage-form'), status = $('#damage-status'), planBox = $('#damage-plan');
    const select = $('#damage-select'), threshold = $('#damage-threshold');
    // Una tinta sola, più chiara dove il cambiamento è più netto: sul satellite,
    // che è scuro, risalta ciò che conta.
    const CLASSES = [[2, '#7d3410'], [3.3, '#c2560f'], [4, '#ff8f26'], [5, '#ffdc9e']];
    let map = null, layers = {}, current = null, levels = null, maps = CFG.maps;

    const params = () => ({
      study_id: CFG.studyId, area: form.area.value, margin_m: +form.margin_m.value, event: form.event.value,
      post_months: +form.post_months.value, title: form.title.value, built_mask: form.built_mask.checked,
    });

    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const p = params(), button = form.querySelector('[type="submit"]');
      planBox.style.display = 'none';
      button.disabled = true;
      status.textContent = 'Ricerca dei passaggi…';
      try {
        showPlan((await api('api/damage.php', p)).plan, p);
        status.textContent = '';
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      } finally {
        button.disabled = false;
      }
    });
    form.addEventListener('change', () => { planBox.style.display = 'none'; });

    async function follow(start) {
      const button = form.querySelector('[type="submit"]');
      button.disabled = true;
      try {
        const r = await start();
        status.textContent = 'Mappa calcolata.';
        planBox.style.display = 'none';
        const m = (await api('api/damage.php?id=' + r.damage_id)).map;
        maps = [{ id: m.id, title: m.title }, ...maps.filter((x) => x.id !== m.id)];
        fill(m.id);
        await open(m.id);
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
        throw err;
      } finally {
        button.disabled = false;
      }
    }
    running.then(async (jobs) => {
      for (const j of jobs.filter((x) => x.type === 'damage')) await follow(() => waitJob(j, status)).catch(() => {});
    });

    function showPlan(plan, p) {
      planBox.textContent = '';
      planBox.style.display = '';
      const usable = plan.orbits.filter((o) => o.usable);
      const dir = { ascending: 'ascendente', descending: 'discendente' };
      if (plan.orbits.length) {
        planBox.appendChild(table(['Orbita', 'Passaggi prima', 'Passaggi dopo', ''], plan.orbits.map((o) => [
          `${o.relative_orbit} ${dir[o.orbit_state] || ''}`, String(o.pre.length), String(o.post.length),
          o.usable ? '✓ usata' : `servono almeno ${plan.min_pre} prima e ${plan.min_post} dopo`])));
      }
      if (!usable.length) {
        planBox.appendChild(node('div', 'Con questi passaggi la mappa non si può fare. Se l\'evento è recente, riprova fra qualche giorno.', 'alert alert-warning'));
        return;
      }
      const line = planBox.appendChild(node('div', undefined, 'tag-row'));
      line.style.margin = '10px 0';
      const go = line.appendChild(node('button', 'Calcola la mappa', 'btn btn-primary'));
      go.type = 'button';
      line.appendChild(node('span', `${plan.passes} passaggi da leggere, circa ${units(plan.units)}: può richiedere diversi minuti, la pagina si può chiudere.`, 'hint'));
      go.addEventListener('click', async () => {
        go.disabled = true;
        try { await follow(() => runJob('damage', { ...p, label: 'Danni dal radar' }, status)); } catch (err) { go.disabled = false; }
      });
    }

    function fill(id) {
      select.textContent = '';
      maps.forEach((m) => { const o = node('option', m.title); o.value = m.id; select.appendChild(o); });
      if (id) select.value = id;
      $('#damage-view').style.display = maps.length ? '' : 'none';
    }

    function ensureMap() {
      if (map) return;
      map = L.map('damage-map', { attributionControl: true });
      const esri = (name) => L.tileLayer(`https://server.arcgisonline.com/ArcGIS/rest/services/${name}/MapServer/tile/{z}/{y}/{x}`,
        { attribution: 'Tiles © Esri', maxZoom: 19 });
      layers.sat = esri('World_Imagery');
      layers.street = esri('World_Street_Map');
      base();
    }
    function base() {
      const on = $('#damage-sat').checked;
      map.removeLayer(on ? layers.street : layers.sat);
      (on ? layers.sat : layers.street).addTo(map).bringToBack();
    }

    /** Finché una mappa non è letta non se ne mostra un'altra al suo posto. */
    let shown = null;
    async function open(id) {
      if (!current || current.id !== id) {
        current = null;
        ['overlay', 'frame', 'mark'].forEach((k) => { if (layers[k]) { map.removeLayer(layers[k]); layers[k] = null; } });
        ['#damage-stats', '#damage-legend', '#damage-note', '#damage-spots'].forEach((s) => { $(s).textContent = ''; });
        document.querySelectorAll('[data-damage]').forEach((a) => a.removeAttribute('href'));
      }
      const m = (await api('api/damage.php?id=' + id)).map;
      const img = new Image();
      img.src = m.levels_url;
      try { await img.decode(); } catch (e) { throw new Error('l\'immagine della mappa non si legge più.'); }
      if (+select.value !== id) return;
      const c = document.createElement('canvas');
      c.width = img.naturalWidth;
      c.height = img.naturalHeight;
      const ctx = c.getContext('2d', { willReadFrequently: true });
      ctx.drawImage(img, 0, 0);
      const px = ctx.getImageData(0, 0, c.width, c.height).data;
      // Rosso: T dopo l'evento; verde: T di controllo, prima dell'evento.
      const band = (k) => Float32Array.from({ length: c.width * c.height }, (_, i) => px[i * 4 + k] * m.plan.t_per_level);
      levels = { w: c.width, h: c.height, t: band(0), control: band(1) };
      if (shown !== m.id) threshold.value = String(m.stats.suggested);
      shown = m.id;
      current = m;
      const controlled = m.stats.thresholds[0].control_share !== null;
      $('#damage-control-box').style.display = controlled ? '' : 'none';
      if (!controlled) $('#damage-control').checked = false;
      ensureMap();
      map.invalidateSize();
      map.fitBounds([[m.bbox[1], m.bbox[0]], [m.bbox[3], m.bbox[2]]]);
      paint();
    }

    function paint() {
      if (!current) return;
      const m = current, min = +threshold.value;
      const c = document.createElement('canvas');
      c.width = levels.w;
      c.height = levels.h;
      const ctx = c.getContext('2d'), out = ctx.createImageData(levels.w, levels.h);
      const values = $('#damage-control').checked ? levels.control : levels.t;
      const rgb = CLASSES.map(([t, hex]) => [t, ...[1, 3, 5].map((k) => parseInt(hex.slice(k, k + 2), 16))]);
      for (let i = 0; i < values.length; i++) {
        const t = values[i];
        if (t <= min) continue;
        const k = rgb.reduce((a, r) => (t > r[0] ? r : a), rgb[0]);
        out.data.set([k[1], k[2], k[3], 255], i * 4);
      }
      ctx.putImageData(out, 0, 0);
      const bounds = [[m.bbox[1], m.bbox[0]], [m.bbox[3], m.bbox[2]]];
      ['overlay', 'frame', 'mark'].forEach((k) => { if (layers[k]) { map.removeLayer(layers[k]); layers[k] = null; } });
      layers.overlay = L.imageOverlay(c.toDataURL(), bounds, {
        opacity: $('#damage-opacity').value / 100, className: 'damage-overlay',
        attribution: 'Sentinel-1: dati Copernicus modificati' + (m.stats.masked ? ' · ESA WorldCover 2021' : ''),
      }).addTo(map);
      layers.frame = L.rectangle(bounds, { fill: false, color: '#7fa3ab', weight: 1 }).addTo(map);

      const s = m.stats, at = s.thresholds.find((x) => Math.abs(x.threshold - min) < 0.01);
      const tiles = $('#damage-stats');
      tiles.textContent = '';
      const tile = (value, label) => {
        const d = tiles.appendChild(node('div', undefined, 'stat-tile'));
        d.appendChild(node('div', value, 'value')).style.fontSize = '18px';
        d.appendChild(node('div', label, 'label'));
      };
      tile(area(at.area_m2), 'Superficie cambiata');
      tile(num(at.share * 100, 1) + '%', s.masked ? 'Del costruito' : 'Dell\'area');
      tile(at.control_share === null ? '—' : num(at.control_share * 100, 1) + '%', 'Già prima dell\'evento');
      tile(String(m.plan.passes - (s.failed_passes || 0)), 'Passaggi radar');

      const legend = $('#damage-legend');
      legend.textContent = '';
      CLASSES.filter(([t]) => t >= min).forEach(([t, color], i, all) => {
        const item = legend.appendChild(node('span', undefined, 'item'));
        item.appendChild(node('span', undefined, 'key key-box')).style.background = color;
        item.append(`T ${all[i + 1] ? 'da ' + num(t, 1) + ' a ' + num(all[i + 1][0], 1) : 'oltre ' + num(t, 1)}`);
      });
      const [precision, recall] = CFG.accuracy[threshold.value];
      const before = at.control_share;
      $('#damage-note').textContent = (before === null
        ? 'I passaggi prima dell\'evento non bastano per un controllo: tratta questi valori con prudenza. '
        : `Superficie oltre questa soglia negli ultimi passaggi prima dell'evento, quando non era successo niente: ${num(before * 100, 1)}%. Dopo: ${num(at.share * 100, 1)}%. `
          + (at.share <= 0 ? '' : before > at.share / 2 ? 'La differenza è piccola: con questa soglia, qui, un evento non si distingue dal rumore. '
            : `Quota di rumore stimata in ciò che è segnato: ${num((before / at.share) * 100, 0)}%. `))
        + `Con questa soglia, nelle verifiche degli autori del metodo su edifici controllati a mano, ${precision} segnalazioni su 100 erano danni veri e si trovavano ${recall} danni su 100. `
        + 'I falsi allarmi si concentrano vicino ai danni veri.'
        + (s.mask_note ? ' ' + s.mask_note : '') + (s.failed_passes ? ` ${s.failed_passes} passaggi non letti.` : '');

      const box = $('#damage-spots');
      box.textContent = '';
      if (!at.spots.length) box.appendChild(node('div', 'Nessuna zona oltre la soglia.', 'hint'));
      else {
        const rows = at.spots.slice(0, 20).map((q, i) => {
          const [lon, lat] = q.center, where = lat.toFixed(5) + ', ' + lon.toFixed(5);
          const show = node('button', where, 'link-btn mono');
          show.type = 'button';
          show.title = 'Mostra sulla mappa';
          show.addEventListener('click', () => {
            if (layers.mark) map.removeLayer(layers.mark);
            layers.mark = L.circleMarker([lat, lon], { radius: 14, color: '#00fff2', weight: 2, fill: false }).addTo(map);
            map.setView([lat, lon], 17);
            $('#damage-map').scrollIntoView({ behavior: 'smooth', block: 'center' });
          });
          return [String(i + 1), show, area(q.area_m2), num(q.t_max, 1)];
        });
        box.appendChild(node('div', undefined, 'table-responsive')).appendChild(table(['#', 'Centro', 'Superficie', 'T massimo'], rows));
        if (at.spots.length > 20) box.appendChild(node('div', 'Le altre sono nei file KML e GeoJSON.', 'hint'));
      }
      document.querySelectorAll('[data-damage]').forEach((a) => { a.href = `api/damage.php?id=${m.id}&format=${a.dataset.damage}&threshold=${min}`; });
    }

    const guarded = (fn) => async () => { try { await fn(); } catch (err) { status.textContent = 'Errore: ' + err.message; } };
    select.addEventListener('change', guarded(() => open(+select.value)));
    threshold.addEventListener('change', paint);
    $('#damage-control').addEventListener('change', paint);
    $('#damage-opacity').addEventListener('input', (e) => { if (layers.overlay) layers.overlay.setOpacity(e.target.value / 100); });
    $('#damage-sat').addEventListener('change', base);
    $('#damage-delete').addEventListener('click', guarded(async () => {
      const m = maps.find((x) => x.id === +select.value);
      if (!m || !window.confirm(`Eliminare la mappa "${m.title}"?`)) return;
      await api('api/damage.php', { id: m.id }, 'DELETE');
      maps = maps.filter((x) => x.id !== m.id);
      status.textContent = 'Mappa eliminata.';
      fill();
      if (maps.length) await open(+select.value);
    }));
    fill();
    if (maps.length) guarded(() => open(+select.value))();
  })();
});
