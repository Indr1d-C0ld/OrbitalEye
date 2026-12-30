/**
 * Stima dell'altezza da un'ombra, e dell'ora dello scatto dalla sua direzione
 * (pagina di analisi). I calcoli sono in shadow.js: con l'ora ignota l'altezza è
 * un intervallo. Il pannello "arma" la prossima linea tracciata in modalità
 * Misura; chi la traccia gliela passa.
 *
 * @param {object} deps.cfg ORBITALEYE_ANALYZE
 * @param {function} deps.enterMeasure passa alla modalità Misura
 */
function setupShadowPanel({ cfg, enterMeasure }) {
  const $ = (id) => document.getElementById('an-shadow-' + id);
  const dateEl = $('date'), timeEl = $('time'), elevEl = $('elev'), status = $('status');
  if (!dateEl) return { disarm() {}, readTime: () => false, heightLabel: () => '' };

  let armed = null; // la prossima linea è un'ombra: 'height' (altezza) o 'time' (ora dello scatto)

  const bb = cfg.geoBbox; // [minLon, minLat, maxLon, maxLat]
  const center = bb ? [(bb[1] + bb[3]) / 2, (bb[0] + bb[2]) / 2] : null;
  const sun = () => (center ? OrbitalShadow.sunRange(center[0], center[1], dateEl.value, timeEl.value) : null);
  function refreshElevation() {
    const s = sun();
    elevEl.textContent = s === null ? '' : 'sole ' + OrbitalShadow.formatSun(s);
  }
  function arm(what, hint) {
    enterMeasure();
    armed = what;
    status.textContent = hint;
  }

  if (cfg.captureDate && /^\d{4}-\d{2}-\d{2}/.test(cfg.captureDate)) dateEl.value = cfg.captureDate.slice(0, 10);
  // Passaggio Sentinel: l'ora esatta è nota.
  const known = (cfg.captureDatetime || '').match(/T(\d{2}:\d{2})/);
  if (known) timeEl.value = known[1];
  [dateEl, timeEl].forEach((el) => el.addEventListener('input', refreshElevation));
  refreshElevation();

  const NO_PLACE = 'Nessuna posizione geografica nota per questa ripresa.';
  $('measure-btn').addEventListener('click', () => {
    if (!center) { status.textContent = NO_PLACE; return; }
    const s = sun();
    if (s === null || s[1] < OrbitalShadow.MIN_ELEVATION) { status.textContent = 'Sole troppo basso o data/ora non valide: l\'ombra non dà una stima affidabile.'; return; }
    arm('height', 'Traccia la lunghezza dell\'ombra sulla copia di lavoro (dalla base dell\'oggetto alla punta dell\'ombra).');
  });
  $('time-btn').addEventListener('click', () => {
    if (!center || !cfg.geoAffine) { status.textContent = NO_PLACE; return; }
    if (!dateEl.value) { status.textContent = 'Indica prima la data di acquisizione.'; return; }
    arm('time', 'Traccia l\'ombra di un oggetto verticale e sottile (palo, antenna, ciminiera, spigolo di un edificio), dalla base alla punta dell\'ombra. Più è lunga, più l\'ora è precisa.');
  });

  return {
    /** Si passa ad altro senza aver tracciato l'ombra: la prossima misura non deve diventare un'altezza. */
    disarm() {
      if (!armed) return;
      armed = null;
      status.textContent = '';
    },

    /**
     * Ora dello scatto dalla linea tracciata, se era quello che si aspettava:
     * serve la direzione, non la lunghezza, e la linea non diventa una misura.
     * @param {number} fx fy spostamento in frazioni dell'immagine
     * @param {number} pixels lunghezza in pixel dell'immagine originale
     * @return {boolean} la linea è stata usata?
     */
    readTime(fx, fy, pixels) {
      if (armed !== 'time') return false;
      armed = null;
      const g = cfg.geoAffine;
      const s = OrbitalShadow.sunFromShadow((g[1] * fx + g[2] * fy) * Math.cos((center[0] * Math.PI) / 180), g[4] * fx + g[5] * fy, pixels);
      const found = OrbitalShadow.timesFromAzimuth(center[0], center[1], dateEl.value, s.azimuth, s.tolerance);
      const where = `Sole a ${s.azimuth.toFixed(0)}° da nord (± ${s.tolerance.toFixed(1)}°)`;
      if (!found.length) {
        status.textContent = `${where}: quel giorno il sole non è mai stato lì. Traccia dalla base dell'oggetto alla punta dell'ombra, e controlla la data.`;
        return true;
      }
      const best = found[0];
      timeEl.value = best.time;
      refreshElevation();
      status.textContent = `${where}: scatto verso le ${best.time} UTC, fra le ${best.from} e le ${best.to}.`
        + found.slice(1).map((o) => ` Possibile anche verso le ${o.time}.`).join('')
        + (best.usual ? '' : ' È fuori dalle ore in cui passano di solito i satelliti ottici: ricontrolla il verso della linea e la data.')
        + ' L\'ora è nel campo qui sopra: ripeti con un altro oggetto per conferma, poi misura le altezze.';
      return true;
    },

    /** Etichetta con l'altezza, se la misura appena tracciata è un'ombra; altrimenti ''. */
    heightLabel(distanceM) {
      if (armed !== 'height') return '';
      armed = null;
      const s = sun();
      const label = (distanceM && s && OrbitalShadow.label(distanceM, s, OrbitalMeasure.format(distanceM))) || '';
      status.textContent = label
        ? `Altezza stimata ≈ ${OrbitalShadow.formatHeight(distanceM, s)}.`
          + (timeEl.value ? '' : ' È un intervallo perché l\'ora dello scatto non è nota: vale per un passaggio fra le 9:30 e le 14 solari del posto. Se la conosci, scrivila e rimisura.')
        : 'Sole troppo basso o data/ora non valide: nessuna altezza stimata.';
      return label;
    },
  };
}
