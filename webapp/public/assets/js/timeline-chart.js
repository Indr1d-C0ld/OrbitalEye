/**
 * Cronologia a corsie (sources.php): una riga per fonte sullo stesso asse del
 * tempo. Segni di fonti diverse uno sopra l'altro sono ciò che si cerca: due
 * osservazioni indipendenti negli stessi giorni.
 *
 * In node (test): module.exports = TimelineChart (solo le funzioni di calcolo).
 */
const TimelineChart = (() => {
  const DAY = 86400000;
  const at = (date) => Date.parse(date + 'T12:00:00Z');

  /** Estremi del tempo: tutti gli eventi, mai meno di 30 giorni. */
  function span(events) {
    const t = events.flatMap((e) => [at(e.date), at(e.until || e.date)]);
    let lo = Math.min(...t), hi = Math.max(...t);
    const missing = 30 * DAY - (hi - lo);
    if (missing > 0) { lo -= missing / 2; hi += missing / 2; }
    const pad = (hi - lo) * 0.02;
    return [lo - pad, hi + pad];
  }

  /** Date dell'asse: ogni settimana (o due) sui periodi brevi, altrimenti mesi e anni come nelle serie. */
  function ticks(t0, t1) {
    const days = (t1 - t0) / DAY;
    if (days > 120) return SeriesChart.dateTicks(t0, t1).map((t) => [t, SeriesChart.dateLabel(t)]);
    const step = (days > 50 ? 14 : 7) * DAY, out = [];
    // Da lunedì a lunedì: il 5 gennaio 1970 era un lunedì.
    for (let t = Math.ceil((t0 - 4 * DAY) / step) * step + 4 * DAY; t <= t1; t += step) out.push([t, new Date(t).toISOString().slice(5, 10).split('-').reverse().join('/')]);
    return out;
  }

  /**
   * Segni di una corsia: gli eventi che cadrebbero a meno di `gap` pixel dal
   * precedente si fondono in uno solo, con il loro numero.
   */
  function marks(events, x, gap = 14) {
    const out = [];
    events.map((e) => ({ x0: x(at(e.date)), x1: x(at(e.until || e.date)), e })).sort((a, b) => a.x0 - b.x0).forEach((m) => {
      const last = out[out.length - 1];
      if (last && m.x0 - last.x1 < gap) {
        last.x1 = Math.max(last.x1, m.x1);
        last.events.push(m.e);
      } else {
        out.push({ x0: m.x0, x1: m.x1, events: [m.e] });
      }
    });
    return out;
  }

  const NS = 'http://www.w3.org/2000/svg';
  const svg = (tag, attrs, text) => {
    const e = document.createElementNS(NS, tag);
    Object.entries(attrs).forEach(([k, v]) => e.setAttribute(k, v));
    if (text !== undefined) e.textContent = text;
    return e;
  };

  /**
   * @param {HTMLElement} box
   * @param {Array} events eventi (vedi StudyTimeline)
   * @param {Object} kinds tipo => [nome, simbolo], nell'ordine delle corsie
   * @param {(events: Array) => void} onPick clic su un segno
   */
  function draw(box, events, kinds, onPick) {
    box.textContent = '';
    if (!events.length) return;
    const lanes = Object.keys(kinds).filter((k) => events.some((e) => e.kind === k));
    const narrow = box.clientWidth < 560;
    const W = Math.max(280, box.clientWidth), left = narrow ? 34 : 150, right = 14, lane = 30, H = lanes.length * lane + 26;
    const [t0, t1] = span(events);
    const x = (t) => left + ((t - t0) / (t1 - t0)) * (W - left - right);
    const root = svg('svg', { width: W, height: H, viewBox: `0 0 ${W} ${H}`, class: 'series-svg', role: 'group', 'aria-label': 'Cronologia per fonte' });
    const axis = ticks(t0, t1);
    const every = Math.ceil(axis.length / ((W - left) / 46));
    axis.forEach(([t, label], i) => {
      root.appendChild(svg('line', { x1: x(t), x2: x(t), y1: 4, y2: H - 22, class: 'series-grid' }));
      if (i % every === 0) root.appendChild(svg('text', { x: x(t), y: H - 7, 'text-anchor': 'middle', class: 'series-tick' }, label));
    });
    const tip = document.createElement('div');
    tip.className = 'series-tip timeline-tip';
    tip.style.display = 'none';
    lanes.forEach((k, i) => {
      const y = i * lane + lane / 2 + 4;
      root.appendChild(svg('line', { x1: left, x2: W - right, y1: y, y2: y, class: 'series-axis' }));
      root.appendChild(svg('text', { x: 4, y: y + 4, class: 'timeline-lane' }, narrow ? kinds[k][1] : kinds[k][1] + ' ' + kinds[k][0]));
      marks(events.filter((e) => e.kind === k), x).forEach((m) => {
        const text = m.events.length === 1 ? m.events[0].title : m.events.length + ' eventi';
        const days = [...new Set(m.events.map((e) => e.date))].sort();
        const label = PAGE.it(days[0]) + (days.length > 1 ? ' – ' + PAGE.it(days[days.length - 1]) : '') + ': ' + text;
        const g = svg('g', { class: 'timeline-mark', tabindex: 0, role: 'button', 'aria-label': kinds[k][0] + ', ' + label });
        // Area di tocco più grande del segno.
        g.appendChild(svg('rect', { x: m.x0 - 12, y: y - 14, width: m.x1 - m.x0 + 24, height: 28, fill: 'transparent' }));
        g.appendChild(svg('rect', { x: m.x0 - 5, y: y - 5, width: m.x1 - m.x0 + 10, height: 10, rx: 5, class: 'timeline-dot' }));
        const show = () => {
          tip.textContent = '';
          tip.append(Object.assign(document.createElement('strong'), { textContent: text }), document.createElement('br'), label.split(': ')[0]);
          tip.style.display = '';
          tip.style.top = Math.max(0, y - 58) + 'px';
          const w = tip.offsetWidth;
          tip.style.left = Math.min(W - w - 4, Math.max(4, (m.x0 + m.x1) / 2 - w / 2)) + 'px';
        };
        const hide = () => { tip.style.display = 'none'; };
        g.addEventListener('pointerenter', show);
        g.addEventListener('pointerleave', hide);
        g.addEventListener('focus', show);
        g.addEventListener('blur', hide);
        const pick = () => onPick(m.events);
        g.addEventListener('click', pick);
        g.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); pick(); } });
        root.appendChild(g);
      });
    });
    box.append(root, tip);
  }

  return { span, ticks, marks, draw };
})();
if (typeof module !== 'undefined') module.exports = TimelineChart;
