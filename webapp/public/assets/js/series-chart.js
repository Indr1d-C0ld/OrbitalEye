/**
 * Grafico di una serie temporale (sentinel.php): la linea dei valori, la fascia
 * di ciò che ci si aspettava e i passaggi fuori dall'atteso. Una grandezza per
 * grafico, mai due scale insieme; i grafici della pagina condividono il cursore.
 *
 * In node (test): module.exports = SeriesChart (solo le funzioni di calcolo).
 */
const SeriesChart = (() => {
  const DAY = 86400000;
  const time = (date) => Date.parse(date + 'T00:00:00Z');

  /** Divisioni tonde dell'asse fra min e max, circa n. */
  function ticks(min, max, n = 4) {
    const span = max - min;
    if (!(span > 0)) return [min];
    const raw = span / n;
    const mag = 10 ** Math.floor(Math.log10(raw));
    const step = [1, 2, 2.5, 5, 10].map((k) => k * mag).find((s) => s >= raw * 0.999);
    const out = [];
    for (let i = Math.ceil(min / step - 1e-9); i * step <= max + step * 1e-9; i++) out.push(+(i * step).toPrecision(12));
    return out;
  }

  /** Estremi dell'asse: tutti i valori e la fascia, mai meno di minSpan. */
  function extent(points, minSpan) {
    let lo = Infinity, hi = -Infinity;
    points.forEach((p) => {
      lo = Math.min(lo, p.value, p.low ?? Infinity);
      hi = Math.max(hi, p.value, p.high ?? -Infinity);
    });
    if (hi - lo < minSpan) {
      const mid = (hi + lo) / 2;
      lo = mid - minSpan / 2;
      hi = mid + minSpan / 2;
    }
    const pad = (hi - lo) * 0.06;
    return [lo - pad, hi + pad];
  }

  /** Date dell'asse: inizi di anno, trimestre o mese secondo la durata. */
  function dateTicks(t0, t1) {
    const days = (t1 - t0) / DAY;
    const step = days > 1500 ? 12 : days > 500 ? 6 : days > 200 ? 3 : 1;
    const out = [];
    const d = new Date(t0);
    for (let y = d.getUTCFullYear(), m = Math.ceil(d.getUTCMonth() / step) * step; ; m += step) {
      const t = Date.UTC(y, m, 1);
      if (t > t1) return out;
      if (t >= t0) out.push(t);
    }
  }

  const MONTHS = ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];
  function dateLabel(t) {
    const d = new Date(t);
    return d.getUTCMonth() === 0 ? String(d.getUTCFullYear()) : MONTHS[d.getUTCMonth()];
  }

  /** Tratti di linea: si interrompe dove mancano passaggi da oltre maxGap giorni. */
  function segments(points, maxGap = 60) {
    const out = [];
    points.forEach((p, i) => {
      if (i === 0 || time(p.date) - time(points[i - 1].date) > maxGap * DAY) out.push([]);
      out[out.length - 1].push(p);
    });
    return out;
  }

  /** Il punto più vicino nel tempo; null se non ce ne sono. */
  function nearest(points, t) {
    let best = null;
    points.forEach((p) => { if (!best || Math.abs(time(p.date) - t) < Math.abs(time(best.date) - t)) best = p; });
    return best;
  }

  const SVG = 'http://www.w3.org/2000/svg';
  function el(name, attrs, parent, text) {
    const e = document.createElementNS(SVG, name);
    Object.entries(attrs || {}).forEach(([k, v]) => e.setAttribute(k, v));
    if (text !== undefined) e.textContent = text;
    if (parent) parent.appendChild(e);
    return e;
  }

  /**
   * Disegna un grafico in box e restituisce {show(t), hide()} per il cursore.
   * @param {object} o
   *   points  [{date, value, low, high, sign}]
   *   events  anomalie confermate: [{from, to, sign, text}]
   *   from, to  estremi in millisecondi, uguali per tutti i grafici
   *   format  fn(valore) -> testo
   *   minSpan ampiezza minima dell'asse
   *   label   descrizione per chi non vede il grafico
   *   onMove  fn(millisecondi | null): il cursore si è spostato
   */
  function draw(box, o) {
    box.textContent = '';
    const W = Math.max(280, box.clientWidth || 640), H = 150, L = 52, R = 10, T = 10, B = 22;
    const pts = o.points.filter((p) => time(p.date) >= o.from && time(p.date) <= o.to);
    if (!pts.length) {
      const none = document.createElement('div');
      none.className = 'hint';
      none.textContent = 'Nessun passaggio leggibile in questo periodo.';
      box.appendChild(none);
      return { show() {}, hide() {} };
    }
    const [lo, hi] = extent(pts, o.minSpan);
    const x = (t) => L + ((t - o.from) / Math.max(DAY, o.to - o.from)) * (W - L - R);
    const y = (v) => H - B - ((v - lo) / (hi - lo)) * (H - T - B);
    const n = (v) => v.toFixed(1);
    const svg = el('svg', { viewBox: `0 0 ${W} ${H}`, width: '100%', height: H, role: 'img', tabindex: '0', 'aria-label': o.label, class: 'series-svg' }, box);

    ticks(lo, hi).forEach((v) => {
      el('line', { x1: L, x2: W - R, y1: n(y(v)), y2: n(y(v)), class: 'series-grid' }, svg);
      el('text', { x: L - 6, y: n(y(v) + 3.5), 'text-anchor': 'end', class: 'series-tick' }, svg, o.format(v));
    });
    let lastLabel = -100;
    dateTicks(o.from, o.to).forEach((t) => {
      el('line', { x1: n(x(t)), x2: n(x(t)), y1: H - B, y2: H - B + 4, class: 'series-axis' }, svg);
      if (x(t) - lastLabel > 34 && x(t) < W - 14) {
        el('text', { x: n(x(t)), y: H - 6, 'text-anchor': 'middle', class: 'series-tick' }, svg, dateLabel(t));
        lastLabel = x(t);
      }
    });
    el('line', { x1: L, x2: W - R, y1: H - B, y2: H - B, class: 'series-axis' }, svg);

    segments(pts).forEach((s) => {
      segments(s.filter((p) => p.low !== null)).forEach((b) => {
        if (b.length < 2) return;
        el('path', { d: 'M' + b.map((p) => `${n(x(time(p.date)))},${n(y(p.high))}`).join('L') + 'L'
          + [...b].reverse().map((p) => `${n(x(time(p.date)))},${n(y(p.low))}`).join('L') + 'Z', class: 'series-band' }, svg);
      });
    });
    segments(pts).forEach((s) => {
      if (s.length > 1) el('path', { d: 'M' + s.map((p) => `${n(x(time(p.date)))},${n(y(p.value))}`).join('L'), class: 'series-line' }, svg);
      else el('circle', { cx: n(x(time(s[0].date))), cy: n(y(s[0].value)), r: 2.5, class: 'series-dot' }, svg);
    });
    // Triangolo (non solo colore) per le anomalie confermate: la punta dice la direzione.
    pts.forEach((p) => {
      if (!p.sign || !o.events.some((e) => e.sign === p.sign && p.date >= e.from && p.date <= e.to)) return;
      const cx = x(time(p.date)), cy = y(p.value), s = p.sign;
      el('path', { d: `M${n(cx)},${n(cy - 6 * s)}L${n(cx + 5.5)},${n(cy + 4 * s)}L${n(cx - 5.5)},${n(cy + 4 * s)}Z`, class: 'series-anomaly' }, svg);
    });

    const cursor = el('g', { style: 'display:none' }, svg);
    const hair = el('line', { y1: T, y2: H - B, class: 'series-hair' }, cursor);
    const dot = el('circle', { r: 4.5, class: 'series-dot series-dot-on' }, cursor);
    const tip = document.createElement('div');
    tip.className = 'series-tip';
    tip.style.display = 'none';
    box.appendChild(tip);

    let current = null;
    function show(t) {
      const p = nearest(pts, t);
      current = p;
      const px = x(time(p.date));
      cursor.style.display = '';
      hair.setAttribute('x1', px); hair.setAttribute('x2', px);
      dot.setAttribute('cx', px); dot.setAttribute('cy', y(p.value));
      tip.textContent = '';
      const strong = document.createElement('strong');
      strong.textContent = o.format(p.value);
      tip.append(strong, document.createTextNode(' ' + p.date.split('-').reverse().join('/')));
      const second = document.createElement('div');
      second.textContent = p.low === null ? 'troppo pochi passaggi per dire l\'atteso'
        : `atteso ${o.format(p.low)} – ${o.format(p.high)}` + (p.sign ? (p.sign < 0 ? ', sotto' : ', sopra') : '');
      tip.appendChild(second);
      tip.style.display = '';
      const scale = (box.clientWidth || W) / W;
      const left = px * scale + 12;
      tip.style.left = Math.max(0, left + tip.offsetWidth > box.clientWidth ? px * scale - tip.offsetWidth - 12 : left) + 'px';
    }
    function hide() {
      current = null;
      cursor.style.display = 'none';
      tip.style.display = 'none';
    }
    const at = (ev) => {
      const r = svg.getBoundingClientRect();
      return o.from + (((ev.clientX - r.left) / r.width * W - L) / (W - L - R)) * (o.to - o.from);
    };
    svg.addEventListener('pointermove', (ev) => o.onMove(at(ev)));
    svg.addEventListener('pointerdown', (ev) => o.onMove(at(ev)));
    svg.addEventListener('pointerleave', () => o.onMove(null));
    svg.addEventListener('focus', () => { if (!current) o.onMove(o.to); });
    svg.addEventListener('blur', () => o.onMove(null));
    svg.addEventListener('keydown', (ev) => {
      const step = { ArrowLeft: -1, ArrowRight: 1 }[ev.key];
      if (!step || !current) return;
      ev.preventDefault();
      const next = pts[pts.indexOf(current) + step];
      if (next) o.onMove(time(next.date));
    });
    return { show, hide };
  }

  return { draw, ticks, extent, dateTicks, dateLabel, segments, nearest, time };
})();

if (typeof module !== 'undefined') module.exports = SeriesChart;
