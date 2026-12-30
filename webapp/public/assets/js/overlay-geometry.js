/**
 * Geometria dell'immagine sovrapposta alla copia di lavoro (image-overlay.js):
 * dove cadono le sue maniglie e che cosa cambia trascinandole. Solo calcoli.
 *
 * La sovrapposizione `o` ha il centro (cx, cy) e la dimensione a scala 1
 * (baseWFrac, baseHFrac) in frazioni della tela, poi scale, rotation, skewX,
 * skewY (gradi) e opacity (0-1). La tela è [larghezza, altezza]. L'ordine è
 * quello di CSS rotate() skew(): prima l'inclinazione, poi la rotazione.
 *
 * In node (test): module.exports = OverlayGeometry.
 */
const OverlayGeometry = (() => {
  // Distanze a schermo (divise per lo zoom, come i raggi delle maniglie).
  const ROTATE_GAP = 28; // oltre il lato in alto
  const OPACITY_GAP = 28; // oltre il lato in basso
  const clamp = (v, min, max) => Math.max(min, Math.min(max, v));

  /** Dimensione di partenza comoda: il lato maggiore occupa ~40% della tela. */
  function fit(imageAspect, [w, h]) {
    // baseWFrac/baseHFrac sono frazioni di larghezza e altezza della tela
    // RISPETTIVAMENTE (non dello stesso lato): su una tela non quadrata (un
    // ritaglio rettangolare) il rapporto va riferito al suo, o la
    // sovrapposizione risultava distorta.
    const aspect = imageAspect / (w / h);
    return aspect >= 1 ? { baseWFrac: 0.4, baseHFrac: 0.4 / aspect } : { baseHFrac: 0.4, baseWFrac: 0.4 * aspect };
  }

  function halfExtents(o, [w, h]) {
    return [(o.baseWFrac * o.scale * w) / 2, (o.baseHFrac * o.scale * h) / 2];
  }

  /** Da un punto relativo al centro, prima di inclinazione e rotazione, alla tela. */
  function toCanvas(o, [w, h], lx, ly) {
    const skewedX = lx + Math.tan((o.skewX * Math.PI) / 180) * ly;
    const skewedY = Math.tan((o.skewY * Math.PI) / 180) * lx + ly;
    const r = (o.rotation * Math.PI) / 180;
    return [
      o.cx * w + (skewedX * Math.cos(r) - skewedY * Math.sin(r)),
      o.cy * h + (skewedX * Math.sin(r) + skewedY * Math.cos(r)),
    ];
  }

  /**
   * Punto della tela relativo al centro, tolta solo la rotazione: dice quanto
   * il trascinamento è scorso lungo gli assi propri dell'immagine.
   */
  function unrotated(o, [w, h], x, y) {
    const dx = x - o.cx * w, dy = y - o.cy * h;
    const r = (-o.rotation * Math.PI) / 180;
    return [dx * Math.cos(r) - dy * Math.sin(r), dx * Math.sin(r) + dy * Math.cos(r)];
  }

  /**
   * Inversa di toCanvas. Serve alla maniglia dell'opacità, la cui posizione
   * lungo la guida va letta senza inclinazione: con skewX = 20° un clic a metà
   * guida dava 73% invece di 50%.
   */
  function toLocal(o, size, x, y) {
    const [sx, sy] = unrotated(o, size, x, y);
    const tx = Math.tan((o.skewX * Math.PI) / 180), ty = Math.tan((o.skewY * Math.PI) / 180);
    const det = 1 - tx * ty;
    if (Math.abs(det) < 1e-6) return [sx, sy];
    return [(sx - tx * sy) / det, (sy - ty * sx) / det];
  }

  /** Maniglie sulla tela, per disegnarle e per prenderle. @param {number} zoom ingrandimento della vista */
  function handles(o, size, zoom) {
    const [hw, hh] = halfExtents(o, size);
    const at = (lx, ly) => toCanvas(o, size, lx, ly);
    const track = hh + OPACITY_GAP / zoom;
    return {
      corners: { nw: at(-hw, -hh), ne: at(hw, -hh), sw: at(-hw, hh), se: at(hw, hh) },
      // Metà dei lati: trascinandole si inclina l'immagine lungo il proprio
      // asse, in orizzontale (sopra e sotto) o in verticale (ai fianchi).
      edges: { n: at(0, -hh), s: at(0, hh), w: at(-hw, 0), e: at(hw, 0) },
      topMid: at(0, -hh),
      rotate: at(0, -hh - ROTATE_GAP / zoom),
      // Piccola guida sotto il lato inferiore: la posizione lungo la guida (da
      // sinistra a destra) È il valore di opacità, da 0 a 1.
      opacityTrack: [at(-hw, track), at(hw, track)],
      opacity: at(-hw + o.opacity * 2 * hw, track),
    };
  }

  /** Maniglia sotto il punto: 'rotate', 'opacity', 'nw'…'se', 'n'…'e', o null. */
  function hit(o, size, zoom, x, y, radius) {
    const { corners, edges, rotate, opacity } = handles(o, size, zoom);
    const all = [['rotate', rotate], ['opacity', opacity], ...Object.entries(corners), ...Object.entries(edges)];
    const found = all.find(([, [hx, hy]]) => Math.hypot(x - hx, y - hy) <= radius);
    return found ? found[0] : null;
  }

  /** Che cosa diventa la sovrapposizione portando quella maniglia nel punto: [voce, valore]. */
  function drag(o, size, handle, x, y) {
    const [w, h] = size;
    if (handle === 'rotate') {
      let deg = (Math.atan2(y - o.cy * h, x - o.cx * w) * 180) / Math.PI + 90;
      if (deg > 180) deg -= 360;
      if (deg < -180) deg += 360;
      return ['rotation', deg];
    }
    const [hw, hh] = halfExtents(o, size);
    if (handle === 'opacity') {
      const [lx] = toLocal(o, size, x, y);
      return ['opacity', clamp((lx + hw) / (2 * hw), 0, 1)];
    }
    const [lx, ly] = unrotated(o, size, x, y);
    // Lo scostamento lungo il lato alto (y = -hh) vale -hh·tan(skewX), lungo
    // il basso +hh·tan(skewX); lo stesso ai fianchi con skewY. Fino a ±45°,
    // come i cursori.
    const angle = (shift, half) => clamp((Math.atan2(shift, half) * 180) / Math.PI, -45, 45);
    switch (handle) {
      case 'n': return ['skewX', angle(-lx, hh)];
      case 's': return ['skewX', angle(lx, hh)];
      case 'w': return ['skewY', angle(-ly, hw)];
      case 'e': return ['skewY', angle(ly, hw)];
      // Angoli: dal centro e in proporzione. L'inclinazione qui si ignora,
      // perché il ridimensionamento resti uniforme e prevedibile.
      default: return ['scale', clamp(Math.hypot(lx, ly) / Math.hypot((o.baseWFrac * w) / 2, (o.baseHFrac * h) / 2), 0.1, 3)];
    }
  }

  return { fit, halfExtents, toCanvas, unrotated, toLocal, handles, hit, drag };
})();

if (typeof module !== 'undefined') module.exports = OverlayGeometry;
