/**
 * Verifiche dell'analista e oggetti del rilevamento automatico: quale verifica
 * appartiene a quale oggetto, e quanti oggetti restano. Solo calcoli.
 *
 * Sono le stesse regole del server (DetectionReview::match e VerifiedObjects):
 * tests/detection-match.json contiene casi che le due versioni devono risolvere
 * allo stesso modo.
 *
 * In node (test): module.exports = DetectionReviews.
 */
const DetectionReviews = (() => {
  const MIN_RADIUS = 0.004;
  const MAX_RADIUS_RATIO = 2.5;

  /** Centro e raggio (metà del lato maggiore), con i punti riportati nell'immagine. */
  function circle(polygon) {
    const clamp = (v) => Math.max(0, Math.min(1, v));
    const xs = polygon.map((p) => clamp(p[0])), ys = polygon.map((p) => clamp(p[1]));
    const [x0, x1, y0, y1] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)];
    return [(x0 + x1) / 2, (y0 + y1) / 2, Math.max(MIN_RADIUS, Math.max(x1 - x0, y1 - y0) / 2)];
  }

  /**
   * Una verifica sta su una posizione, non su un numero di oggetto: va al più
   * vicino, uno a uno, se i raggi sono confrontabili (un veicolo segnato sotto
   * l'ala non è l'aereo) e i centri entro il 60% del raggio minore.
   * @return {object} indice dell'oggetto → indice della verifica
   */
  function match(objects, reviews) {
    const pairs = [];
    objects.forEach((o, i) => {
      const [x, y, radius] = circle(o.polygon);
      reviews.forEach((r, j) => {
        const min = Math.min(radius, r.radius);
        if (Math.max(radius, r.radius) > MAX_RADIUS_RATIO * min) return;
        const distance = Math.hypot(x - r.center_x, y - r.center_y);
        if (distance <= min * 0.6) pairs.push([distance, i, j]);
      });
    });
    pairs.sort((a, b) => a[0] - b[0]);
    const matched = {}, used = new Set();
    pairs.forEach(([, i, j]) => {
      if (matched[i] !== undefined || used.has(j)) return;
      matched[i] = j;
      used.add(j);
    });
    return matched;
  }

  /**
   * Quanti oggetti per nome, come li contano storico, zone e confronti: senza
   * gli scartati, con la classe confermata e gli aggiunti a mano. Con la
   * verifica completa, un oggetto non giudicato è un falso.
   * @param {object} classes classe → nome (DetectionReview::CLASSES)
   * @return {object} nome → quanti
   */
  function counts(objects, reviews, matched, complete, classes) {
    const out = {};
    const add = (label) => { out[label] = (out[label] || 0) + 1; };
    const judged = (r, label) => { if (r.verdict === 'confirmed') add(classes[r.class] || label); };
    objects.forEach((o, i) => {
      if (matched[i] !== undefined) judged(reviews[matched[i]], o.label);
      else if (!complete) add(o.label);
    });
    const used = new Set(Object.values(matched));
    reviews.forEach((r, j) => { if (!used.has(j)) judged(r, ''); });
    return out;
  }

  return { circle, match, counts };
})();

if (typeof module !== 'undefined') module.exports = DetectionReviews;
