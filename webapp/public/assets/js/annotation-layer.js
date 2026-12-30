/**
 * Disegno di annotazioni, misure, oggetti rilevati e barra di scala sulla copia
 * di lavoro (analyze.js). La vista a schermo e il file salvato o condiviso
 * usano le STESSE funzioni, a risoluzioni diverse: quello che si vede è quello
 * che finisce nel file.
 *
 * Le annotazioni sono in frazioni dell'immagine, le misure in pixel della tela
 * a schermo: `k` porta questi, gli spessori e i caratteri alla destinazione.
 *
 * In node (test): module.exports = AnnotationLayer.
 */
const AnnotationLayer = (() => {
  const FONT = 'px "Share Tech Mono", monospace';
  const COLORS = { annotation: '#00fff2', measure: '#ffb020' };
  const DETECTION_COLORS = { plane: '#ff4fd8', helicopter: '#ffb020', ship: '#38ffb0', 'large vehicle': '#7aa7ff', 'small vehicle': '#7aa7ff' };

  function path(ctx, points, close) {
    ctx.beginPath();
    points.forEach(([x, y], i) => (i ? ctx.lineTo(x, y) : ctx.moveTo(x, y)));
    if (close) ctx.closePath();
    ctx.stroke();
  }
  function dots(ctx, points, radius) {
    points.forEach(([x, y]) => { ctx.beginPath(); ctx.arc(x, y, radius, 0, Math.PI * 2); ctx.fill(); });
  }
  function glow(ctx, color, width, blur) {
    ctx.strokeStyle = color;
    ctx.lineWidth = width;
    ctx.shadowColor = color;
    ctx.shadowBlur = blur;
  }

  /**
   * @param {object[]} o.annotations
   * @param {object[]} o.measurements
   * @param {function} o.format metri → testo della misura
   * @param {number} o.k pixel della destinazione per pixel della tela a schermo
   * @param {?object} o.live solo a schermo, mai in un file: { mode, radius } e le
   *   maniglie degli elementi modificabili in quella modalità, { draft, draftColor }
   *   la spezzata che si sta disegnando
   */
  function draw(ctx, w, h, { annotations, measurements, format, k, live = null }) {
    // Scritte sempre dentro l'immagine: vicino al bordo destro (l'altezza da
    // un'ombra è lunga) o in alto uscivano, anche nella copia salvata.
    const text = (t, x, y, size, color) => {
      ctx.font = (size * k) + FONT;
      ctx.fillStyle = color;
      ctx.shadowBlur = 0;
      const maxX = w - ctx.measureText(t).width - 3 * k;
      ctx.fillText(t, Math.max(3 * k, Math.min(x, maxX)), Math.max(size * k, Math.min(y, h - 3 * k)));
    };
    // Le maniglie dicono che un elemento già esistente si può ridimensionare o
    // spostare trascinando, non solo cancellare dall'elenco.
    const handles = (mode, points, color) => {
      if (!live || live.mode !== mode) return;
      ctx.shadowBlur = 0;
      ctx.fillStyle = color;
      dots(ctx, points, live.radius * k);
    };

    annotations.forEach((a) => {
      const color = a.color || COLORS.annotation;
      let points;
      if (AnnotationShapes.isPoly(a) && a.coords && Array.isArray(a.coords.points)) {
        points = a.coords.points.map(([fx, fy]) => [fx * w, fy * h]);
        if (points.length < 2) return;
        glow(ctx, color, 2 * k, 6 * k);
        path(ctx, points, a.shape_type === 'polygon');
      } else {
        const c = a.coords, box = [c.x * w, c.y * h, c.w * w, c.h * h];
        points = AnnotationShapes.corners(box);
        glow(ctx, color, 2 * k, 6 * k);
        ctx.strokeRect(...box);
      }
      if (a.label) text(a.label, points[0][0] + 3 * k, points[0][1] - 4 * k, 11, color);
      handles('annotate', points, color);
    });

    if (live && live.draft && live.draft.points.length) {
      const points = live.draft.points.map(([x, y]) => [x * k, y * k]);
      ctx.shadowBlur = 0;
      ctx.strokeStyle = live.draftColor;
      ctx.fillStyle = live.draftColor;
      ctx.lineWidth = 2 * k;
      ctx.setLineDash([4 * k, 3 * k]);
      path(ctx, points, live.draft.shape === 'polygon' && points.length > 2);
      ctx.setLineDash([]);
      dots(ctx, points, live.radius * k);
    }

    measurements.forEach((m) => {
      const color = m.color || COLORS.measure;
      const ends = [[m.x1 * k, m.y1 * k], [m.x2 * k, m.y2 * k]];
      glow(ctx, color, 2 * k, 4 * k);
      path(ctx, ends);
      const length = format(m.distanceM);
      text(m.label ? `${m.label} — ${length}` : length, (ends[0][0] + ends[1][0]) / 2 + 6 * k, (ends[0][1] + ends[1][1]) / 2 - 6 * k, 12, color);
      handles('measure', ends, color);
    });
    ctx.shadowBlur = 0; // l'alone è delle annotazioni, non di ciò che si disegna dopo
  }

  /** Contorno misurato di un oggetto: la sagoma (silhouette.py) o, per le navi, lo scafo (hull.py). */
  function outline(d) {
    const measured = d.silhouette && d.silhouette.quality === 'ok' ? d.silhouette
      : (d.hull && ['ok', 'media'].includes(d.hull.quality) ? d.hull : null);
    return measured && measured.outline && measured.outline.length > 2 ? measured.outline : null;
  }

  /**
   * Oggetti del rilevamento automatico: solo a schermo, mai in un file (per
   * incorporarli si salvano come annotazioni).
   * @param {number} o.selected indice dell'oggetto scelto, -1 nessuno
   * @param {object} o.marks esito della verifica per indice: '✓' o '✗'
   */
  function detections(ctx, w, h, { objects, selected, marks }) {
    const place = (points) => points.map(([fx, fy]) => [fx * w, fy * h]);
    objects.forEach((d, i) => {
      const color = DETECTION_COLORS[d.class] || '#c0c8d0';
      const sel = i === selected;
      const points = place(d.polygon);
      ctx.strokeStyle = color;
      ctx.lineWidth = sel ? 3 : 1.5;
      ctx.setLineDash(sel ? [] : [5, 3]);
      path(ctx, points, true);
      ctx.setLineDash([]);
      // Il contorno da cui vengono le misure, per giudicare a vista se sono credibili.
      const measured = outline(d);
      if (measured) {
        ctx.lineWidth = sel ? 2 : 1;
        path(ctx, place(measured), true);
      }
      ctx.font = 10 + FONT;
      ctx.fillStyle = color;
      const top = points.reduce((a, b) => (b[1] < a[1] ? b : a));
      ctx.fillText('#' + d.n + (marks[i] ? ' ' + marks[i] : ''), top[0] + 2, top[1] - 3);
    });
  }

  /**
   * Barra di scala, come su una cartina: una distanza tonda, circa il 20% di
   * ciò che si vede, che si adatta quindi all'ingrandimento.
   *
   * @param {number} o.x o.y estremo sinistro
   * @param {number} o.width larghezza di ciò che si vede, in pixel della destinazione
   * @param {number} o.metersPerPx metri per pixel della destinazione
   * @param {number} o.unit spessore di "1 px" nella destinazione
   */
  function scaleBar(ctx, { x, y, width, metersPerPx, unit }) {
    const meters = OrbitalMeasure.nice(width * metersPerPx * 0.2);
    const length = meters / metersPerPx;
    if (!isFinite(length) || length <= 0) return;
    const tick = 6 * unit;

    ctx.save();
    ctx.strokeStyle = '#ffffff';
    ctx.fillStyle = '#ffffff';
    ctx.lineWidth = 2 * unit;
    ctx.shadowColor = 'rgba(0,0,0,0.85)';
    ctx.shadowBlur = 3 * unit;
    path(ctx, [[x, y], [x + length, y]]);
    [x, x + length].forEach((end) => path(ctx, [[end, y - tick / 2], [end, y + tick / 2]]));
    ctx.font = (12 * unit) + FONT;
    ctx.textAlign = 'center';
    ctx.fillText(meters >= 1000 ? (meters / 1000) + ' km' : meters + ' m', x + length / 2, y - tick - 4 * unit);
    ctx.restore();
  }

  return { COLORS, DETECTION_COLORS, draw, detections, scaleBar };
})();

if (typeof module !== 'undefined') module.exports = AnnotationLayer;
