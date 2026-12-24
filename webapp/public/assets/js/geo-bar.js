/**
 * Coordinate sulle immagini georiferite: posizione sotto il cursore, "vai a
 * coordinata", segnaposto. Usata dal visore dei confronti (study.js), dalla
 * vista di analisi (analyze.js) e dal visore A/B (ab-viewer.js); il
 * riconoscimento di ciò che si scrive è in coords.js.
 *
 * Una georeferenza è l'elenco dei sei coefficienti di Capture::affine():
 *   lon = a + b·fx + c·fy,  lat = d + e·fx + f·fy
 * con fx, fy frazioni dell'immagine (0,0 in alto a sinistra).
 *
 * In node (test): module.exports = OrbitalGeo.
 */
const OrbitalGeo = (() => {
  const toLonLat = (g, fx, fy) => [g[0] + g[1] * fx + g[2] * fy, g[3] + g[4] * fx + g[5] * fy];

  function toFrac(g, lon, lat) {
    const det = g[1] * g[5] - g[2] * g[4];
    const x = lon - g[0], y = lat - g[3];
    return [(x * g[5] - y * g[2]) / det, (g[1] * y - g[4] * x) / det];
  }

  /**
   * Come disporre l'immagine B sopra la A (stessa posizione a terra): matrice
   * [m11, m12, m21, m22, tx, ty] che porta le frazioni di B in quelle di A,
   *   ax = m11·bx + m12·by + tx,  ay = m21·bx + m22·by + ty.
   */
  function onto(ga, gb) {
    const at = (x, y) => toFrac(ga, ...toLonLat(gb, x, y));
    const [o, x, y] = [at(0, 0), at(1, 0), at(0, 1)];
    return [x[0] - o[0], y[0] - o[0], x[1] - o[1], y[1] - o[1], o[0], o[1]];
  }

  /** Quanta parte di A è coperta da B, a campione. */
  function overlap(ga, gb) {
    let n = 0;
    for (let i = 0; i < 400; i++) {
      const [fx, fy] = toFrac(gb, ...toLonLat(ga, ((i % 20) + 0.5) / 20, (Math.floor(i / 20) + 0.5) / 20));
      if (fx >= 0 && fx <= 1 && fy >= 0 && fy <= 1) n++;
    }
    return n / 400;
  }

  /** Distanza in metri (sfera) fra due punti [lon, lat]. */
  function distance([lon1, lat1], [lon2, lat2]) {
    const r = Math.PI / 180;
    const h = Math.sin((lat2 - lat1) * r / 2) ** 2 + Math.cos(lat1 * r) * Math.cos(lat2 * r) * Math.sin((lon2 - lon1) * r / 2) ** 2;
    return 2 * 6371000 * Math.asin(Math.min(1, Math.sqrt(h)));
  }

  /** Direzione da un punto a un altro, in parole. */
  function heading([lon1, lat1], [lon2, lat2]) {
    const dx = (lon2 - lon1) * Math.cos((lat1 + lat2) / 2 * Math.PI / 180), dy = lat2 - lat1;
    const names = ['nord', 'nord-est', 'est', 'sud-est', 'sud', 'sud-ovest', 'ovest', 'nord-ovest'];
    return names[(Math.round(Math.atan2(dx, dy) / (Math.PI / 4)) + 8) % 8];
  }

  const meters = (m) => (m >= 1000 ? (m / 1000).toFixed(m >= 100000 ? 0 : 1).replace('.', ',') + ' km' : Math.round(m) + ' m');

  /**
   * Dove cade un punto rispetto all'immagine.
   * @return {{inside:boolean, fx:number, fy:number, text:string}}
   */
  function locate(g, lon, lat) {
    const [fx, fy] = toFrac(g, lon, lat);
    if (fx >= 0 && fx <= 1 && fy >= 0 && fy <= 1) return { inside: true, fx, fy, text: '' };
    const edge = toLonLat(g, Math.max(0, Math.min(1, fx)), Math.max(0, Math.min(1, fy)));
    return { inside: false, fx, fy, text: `Fuori dalla ripresa: ${meters(distance(edge, [lon, lat]))} a ${heading(edge, [lon, lat])} del bordo.` };
  }

  const FORMATS = ['dd', 'dms', 'utm', 'mgrs'];

  /**
   * Collega una barra (partials/geo_bar.php) a uno o più riquadri che mostrano
   * la stessa area.
   *
   * @param {Element} el la barra
   * @param {object} opts
   *   affine    funzione che restituisce la georeferenza corrente, o null
   *   surfaces  [{viewport, content}]: content è l'elemento grande quanto
   *             l'immagine, che zoom e spostamento trasformano (senza ruotarlo)
   *   focus     fn(fx, fy): porta il punto al centro
   *   active    facoltativa: il visore è quello mostrato?
   */
  function bar(el, opts) {
    if (!el) return null;
    const $ = (name) => el.querySelector(`[data-geo="${name}"]`);
    const readout = $('readout'), format = $('format'), form = $('form'), input = $('input'), clear = $('clear'), status = $('status');
    const active = opts.active || (() => true);
    let marker = null; // [lon, lat]
    let hover = null;

    try {
      const saved = localStorage.getItem('oe_coord_format');
      if (FORMATS.includes(saved)) format.value = saved;
    } catch (e) { /* non ricordato */ }

    const say = (text, bad) => {
      status.textContent = text;
      status.classList.toggle('warn', !!bad);
    };
    const text = ([lon, lat]) => OrbitalCoords.display(lat, lon, format.value);

    function render() {
      const g = opts.affine();
      el.classList.toggle('no-geo', !g);
      input.disabled = !g;
      if (!g) {
        readout.textContent = 'coordinate non disponibili per questa ripresa';
      } else {
        readout.textContent = hover ? text(hover) : marker ? '◎ ' + text(marker) : '—';
      }
      clear.style.display = marker ? '' : 'none';
      const at = g && marker ? toFrac(g, marker[0], marker[1]) : null;
      const shown = at && at[0] >= 0 && at[0] <= 1 && at[1] >= 0 && at[1] <= 1;
      opts.surfaces.forEach(({ content }) => {
        let pin = content.querySelector(':scope > .geo-marker');
        if (!shown) {
          if (pin) pin.remove();
          return;
        }
        if (!pin) {
          pin = document.createElement('div');
          pin.className = 'geo-marker';
          content.appendChild(pin);
        }
        pin.style.left = at[0] * 100 + '%';
        pin.style.top = at[1] * 100 + '%';
      });
    }

    function pointAt(content, e) {
      const g = opts.affine();
      const r = content.getBoundingClientRect();
      if (!g || !r.width || !r.height) return null;
      const fx = (e.clientX - r.left) / r.width, fy = (e.clientY - r.top) / r.height;
      return fx >= 0 && fx <= 1 && fy >= 0 && fy <= 1 ? toLonLat(g, fx, fy) : null;
    }

    async function copy(point) {
      try {
        await navigator.clipboard.writeText(text(point));
        say('Copiata: ' + text(point));
      } catch (e) {
        // Senza HTTPS il browser non dà gli appunti: resta scritta nel campo.
        input.value = text(point);
        input.select();
        say('Appunti non disponibili: la coordinata è nel campo, copiala da lì.');
      }
    }

    opts.surfaces.forEach(({ viewport, content }) => {
      viewport.addEventListener('mousemove', (e) => { hover = pointAt(content, e); render(); });
      viewport.addEventListener('mouseleave', () => { hover = null; render(); });
      // Tasto destro: segnaposto nel punto e coordinata negli appunti.
      viewport.addEventListener('contextmenu', (e) => {
        const p = pointAt(content, e);
        if (!p) return;
        e.preventDefault();
        marker = p;
        render();
        copy(p);
      });
    });

    document.addEventListener('keydown', (e) => {
      if (!hover || !active() || e.ctrlKey || e.metaKey || e.altKey || (e.key !== 'c' && e.key !== 'C')) return;
      if (e.target instanceof Element && e.target.closest('input, textarea, select, [contenteditable]')) return;
      copy(hover);
    });

    format.addEventListener('change', () => {
      try { localStorage.setItem('oe_coord_format', format.value); } catch (e) { /* non ricordato */ }
      render();
    });
    readout.addEventListener('click', () => { if (marker) copy(marker); });
    clear.addEventListener('click', () => { marker = null; say(''); render(); });
    form.addEventListener('submit', (e) => {
      e.preventDefault();
      const g = opts.affine();
      if (!g) return;
      const p = OrbitalCoords.parsePoint(input.value);
      if (!p.ok) {
        say(p.error === 'vuoto' ? 'Scrivi una coordinata.' : 'Coordinata non letta: ' + p.error, true);
        return;
      }
      const where = locate(g, p.lon, p.lat);
      marker = [p.lon, p.lat];
      render();
      if (!where.inside) {
        say(where.text, true);
        return;
      }
      opts.focus(where.fx, where.fy);
      say(p.note || '');
    });

    render();
    // La ripresa mostrata è cambiata: il segnaposto è geografico e resta.
    return { refresh() { hover = null; say(''); render(); } };
  }

  return { toLonLat, toFrac, onto, overlap, distance, heading, locate, meters, bar };
})();

if (typeof module !== 'undefined') module.exports = OrbitalGeo;
