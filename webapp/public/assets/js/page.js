/** Attrezzi comuni alle pagine di uno studio (Sentinel nel tempo, Fonti incrociate, Animazioni, Rapporti). */
const PAGE = (() => {
  const node = (tag, text, cls) => {
    const e = document.createElement(tag);
    if (text !== undefined && text !== null) e.textContent = text;
    if (cls) e.className = cls;
    return e;
  };
  const it = (date) => (date ? date.slice(0, 10).split('-').reverse().join('/') : '—');
  /** "2026-12-24T09:41:00Z" (o con lo spazio, come in SQLite) => "24/12/2026 09:41" */
  const when = (utc) => (utc ? it(utc) + ' ' + utc.slice(11, 16) : '—');
  const num = (v, d = 0) => v.toLocaleString('it-IT', { minimumFractionDigits: d, maximumFractionDigits: d });
  const area = (m2) => (m2 >= 1e6 ? num(m2 / 1e6, 2) + ' km²' : m2 >= 10000 ? num(m2 / 10000, 1) + ' ha' : num(m2) + ' m²');
  const units = (u) => num(Math.ceil(u)) + ' unità Copernicus';

  async function api(url, body, method) {
    let res;
    try {
      res = await fetch(url, body ? { method: method || 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) } : undefined);
    } catch (e) {
      throw new Error('il server non risponde. Controlla la connessione e riprova.'); // il browser lo direbbe in inglese
    }
    let data;
    try { data = await res.json(); } catch (e) { throw new Error('risposta non valida dal server (HTTP ' + res.status + ')'); }
    if (!res.ok) throw Object.assign(new Error(data.error || 'Errore ' + res.status), { status: res.status });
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
  /** Mette la tabella nel contenitore, o la frase se non ci sono righe. */
  function fillTable(box, head, rows, empty) {
    box.textContent = '';
    if (!rows.length) box.appendChild(node('div', empty, 'hint'));
    else box.appendChild(node('div', undefined, 'table-responsive')).appendChild(table(head, rows));
  }

  function button(text, onClick, cls = 'link-btn', title = '') {
    const b = node('button', text, cls);
    b.type = 'button';
    if (title) b.title = title;
    b.addEventListener('click', onClick);
    return b;
  }

  /** Esegue fn con i pulsanti spenti; l'errore finisce nello stato. */
  async function busy(buttons, status, text, fn) {
    const off = [].concat(buttons).filter((b) => b && !b.disabled);
    off.forEach((b) => { b.disabled = true; });
    status.classList.remove('text-danger');
    if (text) status.textContent = text;
    try {
      return await fn();
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
      status.classList.add('text-danger');
      return undefined;
    } finally {
      off.forEach((b) => { b.disabled = false; });
    }
  }

  /**
   * Richieste di cui conta solo l'ultima: cambiando in fretta una scelta può
   * arrivare per ultima la risposta di prima.
   * Uso: const fresh = latest(); … const mine = fresh(); await …; if (!mine()) return;
   */
  function latest() {
    let n = 0;
    return () => { const me = ++n; return () => me === n; };
  }

  /** Chiama fn quando cambia la larghezza di un elemento: finestra ridotta, o pannello riaperto (da 0). */
  function onWidth(el, fn) {
    let width = el.clientWidth;
    new ResizeObserver(() => {
      if (el.clientWidth === width) return;
      const before = width;
      width = el.clientWidth;
      if (width) fn(before);
    }).observe(el);
  }

  /**
   * Mappa con satellite e strade di Esri, fra cui sceglie la casella `satellite`.
   * @param {Function} [shown] quando compare davvero, se il pannello era chiuso
   */
  function map(id, satellite, shown) {
    const m = L.map(id, { attributionControl: true });
    const esri = (name) => L.tileLayer(`https://server.arcgisonline.com/ArcGIS/rest/services/${name}/MapServer/tile/{z}/{y}/{x}`,
      { attribution: 'Tiles © Esri', maxZoom: 19 });
    const sat = esri('World_Imagery'), street = esri('World_Street_Map');
    const base = () => {
      m.removeLayer(satellite.checked ? street : sat);
      (satellite.checked ? sat : street).addTo(m).bringToBack();
    };
    satellite.addEventListener('change', base);
    base();
    onWidth(m.getContainer(), (before) => { m.invalidateSize(); if (!before && shown) shown(); });
    return m;
  }
  const bounds = (b) => [[b[1], b[0]], [b[3], b[2]]];

  return { node, it, when, num, area, units, api, table, fillTable, button, busy, latest, onWidth, map, bounds };
})();
