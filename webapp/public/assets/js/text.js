/**
 * Testo per le pagine (analyze.js, study.js e i loro pannelli).
 *
 * In node (test): module.exports = OrbitalText.
 */
const OrbitalText = {
  /** Testo dentro l'HTML: nomi, etichette e risposte dei servizi non devono poterlo scrivere. */
  esc: (v) => String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c])),

  /** Numero già arrotondato, con la virgola. */
  comma: (v) => String(v).replace('.', ','),

  /** Giorno e giorno con l'ora (UTC, com'è scritta) da una data ISO; "—" se manca. */
  date: (iso) => (iso ? iso.slice(0, 10).split('-').reverse().join('/') : '—'),
  dateTime: (iso) => (iso ? OrbitalText.date(iso) + ' ' + iso.slice(11, 16) : '—'),

  /** Metri con un decimale e la virgola; "—" se mancano. */
  metres: (v) => (v === null || v === undefined ? '—' : String(Math.round(v * 10) / 10).replace('.', ',')),

  /** Metri scritti a mano, anche con la virgola: null se non è un numero positivo. */
  parseMetres(v) {
    const n = parseFloat(String(v || '').replace(',', '.'));
    return Number.isFinite(n) && n > 0 ? n : null;
  },
};

if (typeof module !== 'undefined') module.exports = OrbitalText;
