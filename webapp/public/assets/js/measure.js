/**
 * Misure sull'immagine (analyze.js): dai pixel ai metri, e come si scrivono.
 *
 * mppX e mppY sono i metri per pixel sui due assi, prima della rotazione: per
 * una ripresa scaricata ruotata gli assi dell'immagine non seguono più lon/lat,
 * e lo spostamento va riportato indietro prima di applicarli. Senza, l'errore
 * arriva al rapporto fra le due scale, tanto più quanto l'angolo è vicino a 45°.
 *
 * In node (test): module.exports = OrbitalMeasure.
 */
const OrbitalMeasure = {
  /**
   * Metri fra due punti distanti dx, dy pixel dell'immagine originale; null se
   * la scala non è nota.
   * @param {number} rotation gradi in senso orario
   */
  distance(dx, dy, mppX, mppY, rotation = 0) {
    if (!mppX || !mppY) return null;
    const r = (rotation * Math.PI) / 180;
    return Math.hypot((dx * Math.cos(r) - dy * Math.sin(r)) * mppX, (dx * Math.sin(r) + dy * Math.cos(r)) * mppY);
  },

  /** Metri per pixel lungo l'orizzontale dell'immagine, per la barra di scala. */
  horizontal(mppX, mppY, rotation = 0) {
    return rotation && mppY ? OrbitalMeasure.distance(1, 0, mppX, mppY, rotation) : mppX;
  },

  /** Distanza "tonda" vicina a quella data: 1, 2 o 5 per una potenza di 10. */
  nice(meters) {
    if (!meters || !isFinite(meters) || meters <= 0) return 1;
    const magnitude = Math.pow(10, Math.floor(Math.log10(meters)));
    const residual = meters / magnitude;
    return (residual < 1.5 ? 1 : residual < 3.5 ? 2 : residual < 7.5 ? 5 : 10) * magnitude;
  },

  /** Una misura senza scala si scrive lo stesso: le liste non devono restare vuote. */
  format(m) {
    if (typeof m !== 'number' || !isFinite(m)) return '— (scala non nota)';
    return m >= 1000 ? (m / 1000).toFixed(2) + ' km' : m.toFixed(1) + ' m';
  },
};

if (typeof module !== 'undefined') module.exports = OrbitalMeasure;
