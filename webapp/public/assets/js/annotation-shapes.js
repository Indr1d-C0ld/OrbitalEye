/**
 * Annotazioni e misure sotto il puntatore (analyze.js): che cosa si prende
 * cliccando in un punto, e dove finisce trascinandolo. Solo calcoli.
 *
 * Le annotazioni sono in frazioni dell'immagine, le misure e i punti in pixel
 * della tela; la tela è [larghezza, altezza], `radius` la distanza entro cui una
 * maniglia si prende.
 *
 * In node (test): module.exports = AnnotationShapes.
 */
const AnnotationShapes = (() => {
  const clamp = (v, min, max) => Math.max(min, Math.min(max, v));
  const near = (x, y, [hx, hy], radius) => Math.hypot(x - hx, y - hy) <= radius;
  const isPoly = (a) => a.shape_type === 'polyline' || a.shape_type === 'polygon';
  const box = (a, [w, h]) => [a.coords.x * w, a.coords.y * h, a.coords.w * w, a.coords.h * h];
  // Nell'ordine in cui si provano; l'opposto è quello alla stessa distanza dalla fine.
  const corners = ([x, y, w, h]) => [[x, y], [x + w, y], [x, y + h], [x + w, y + h]];

  /** Angolo di un rettangolo: con quello opposto, che trascinando resta fermo. */
  function corner(annotations, size, x, y, radius) {
    for (const ann of annotations) {
      if (isPoly(ann)) continue;
      const points = corners(box(ann, size));
      const i = points.findIndex((p) => near(x, y, p, radius));
      if (i !== -1) return { ann, fixed: points[3 - i] };
    }
    return null;
  }

  /**
   * Rettangolo da spostare: si prende dal bordo. L'interno di uno grande (una
   * base intera) resta libero per annotarci dentro: prima ogni nuovo disegno
   * lì sopra spostava, e salvava, il rettangolo grande. Uno piccolo si prende
   * ovunque; fra più rettangoli sovrapposti, il più piccolo.
   */
  function body(annotations, size, x, y, radius) {
    let best = null, bestArea = Infinity;
    for (const ann of annotations) {
      if (isPoly(ann)) continue;
      const [rx, ry, rw, rh] = box(ann, size);
      if (x < rx || x > rx + rw || y < ry || y > ry + rh) continue;
      if (Math.min(x - rx, rx + rw - x, y - ry, ry + rh - y) > radius) continue;
      if (rw * rh < bestArea) { best = ann; bestArea = rw * rh; }
    }
    return best;
  }

  /** Vertice di una spezzata o di un poligono. */
  function vertex(annotations, [w, h], x, y, radius) {
    for (const ann of annotations) {
      if (!isPoly(ann) || !ann.coords || !Array.isArray(ann.coords.points)) continue;
      const idx = ann.coords.points.findIndex(([fx, fy]) => near(x, y, [fx * w, fy * h], radius));
      if (idx !== -1) return { ann, idx };
    }
    return null;
  }

  /** Estremo di una misura: 1 o 2. */
  function endpoint(measurements, x, y, radius) {
    for (const m of measurements) {
      if (near(x, y, [m.x1, m.y1], radius)) return { m, end: 1 };
      if (near(x, y, [m.x2, m.y2], radius)) return { m, end: 2 };
    }
    return null;
  }

  /** Rettangolo fra due punti, in qualunque verso: [x, y, larghezza, altezza]. */
  const between = ([ax, ay], [bx, by]) => [Math.min(ax, bx), Math.min(ay, by), Math.abs(bx - ax), Math.abs(by - ay)];

  /** Coordinate in frazioni di un rettangolo della tela. */
  const fractions = ([x, y, rw, rh], [w, h]) => ({ x: x / w, y: y / h, w: rw / w, h: rh / h });

  /** Rettangolo con l'angolo in alto a sinistra portato in (x, y): dentro l'immagine per intero, fuori non ci sono coordinate. */
  function moved(coords, [w, h], x, y) {
    return { x: clamp(x, 0, w * (1 - coords.w)) / w, y: clamp(y, 0, h * (1 - coords.h)) / h, w: coords.w, h: coords.h };
  }

  /**
   * Rettangolo della tela nei pixel interi dell'immagine, e sempre dentro: il
   * frammento salvato corrisponde esattamente alle coordinate che eredita.
   */
  function nativeRect([x, y, rw, rh], [w, h], [natW, natH]) {
    const sx = clamp(Math.round((x / w) * natW), 0, natW - 1);
    const sy = clamp(Math.round((y / h) * natH), 0, natH - 1);
    return {
      sx, sy,
      sw: clamp(Math.round((rw / w) * natW), 1, natW - sx),
      sh: clamp(Math.round((rh / h) * natH), 1, natH - sy),
    };
  }

  return { isPoly, corners, corner, body, vertex, endpoint, between, fractions, moved, nativeRect };
})();

if (typeof module !== 'undefined') module.exports = AnnotationShapes;
