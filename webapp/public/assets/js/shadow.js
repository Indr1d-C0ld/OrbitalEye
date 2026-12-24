/**
 * Altezza di un oggetto dalla lunghezza della sua ombra e dalla posizione del
 * sole (analyze.js, pannello "Altezza da un'ombra"), e ora dello scatto dalla
 * direzione dell'ombra: la data si sa quasi sempre, l'ora quasi mai.
 *
 * L'ora dello scatto è nota solo per i passaggi Sentinel e per chi la scrive a
 * mano: Esri dà soltanto la data. Finché manca, l'altezza è un INTERVALLO, non
 * un numero: i satelliti ottici passano di giorno, attorno a metà mattina o al
 * primo pomeriggio, ora solare del posto. Un'ora fissa in UTC (prima erano le
 * 10:00 per tutti) dava un'altezza precisa e sbagliata: a Shanghai sono le sei
 * di sera, e l'altezza risultava dodici volte più bassa.
 *
 * In node (test): module.exports = OrbitalShadow.
 */
const OrbitalShadow = (() => {
  /** Ore solari locali fra cui passano di norma i satelliti ottici. */
  const PASS_FROM_H = 9.5;
  const PASS_TO_H = 14;
  /** Sotto quest'altezza del sole l'ombra non dà una stima affidabile. */
  const MIN_ELEVATION = 3;

  // Posizione del sole per lat/lon e istante UTC: elevazione sull'orizzonte e
  // azimut da nord in senso orario, in gradi. Algoritmo solare semplificato
  // (NOAA), precisione ~0.5° — più che sufficiente vista l'incertezza
  // intrinseca nel tracciare un'ombra.
  function sunPosition(lat, lon, date) {
    const rad = Math.PI / 180;
    const n = date.getTime() / 86400000 + 2440587.5 - 2451545.0; // giorni da J2000
    const L = (280.460 + 0.9856474 * n) % 360;
    const g = ((357.528 + 0.9856003 * n) % 360) * rad;
    const lambda = (L + 1.915 * Math.sin(g) + 0.020 * Math.sin(2 * g)) * rad;
    const eps = (23.439 - 0.0000004 * n) * rad;
    const decl = Math.asin(Math.sin(eps) * Math.sin(lambda));
    const ra = Math.atan2(Math.cos(eps) * Math.sin(lambda), Math.cos(lambda));
    const gmst = ((18.697374558 + 24.06570982441908 * n) % 24 + 24) % 24;
    const ha = (gmst * 15 + lon) * rad - ra;
    const latR = lat * rad;
    const sinAlt = Math.sin(latR) * Math.sin(decl) + Math.cos(latR) * Math.cos(decl) * Math.cos(ha);
    const az = Math.atan2(-Math.cos(decl) * Math.sin(ha), Math.sin(decl) * Math.cos(latR) - Math.cos(decl) * Math.sin(latR) * Math.cos(ha)) / rad;
    return { elevation: Math.asin(Math.max(-1, Math.min(1, sinAlt))) / rad, azimuth: (az + 360) % 360 };
  }
  const solarElevationDeg = (lat, lon, date) => sunPosition(lat, lon, date).elevation;

  /** Differenza fra due direzioni, fra -180 e 180. */
  const turn = (a, b) => ((a - b + 540) % 360) - 180;

  /**
   * Quando, in quel giorno, il sole stava nella direzione sunAz (± tolDeg).
   * L'ombra di un oggetto verticale punta sempre dalla parte opposta al sole,
   * qualunque sia la sua altezza. Ai tropici le soluzioni possono essere due.
   *
   * @return {Array<{time:string, from:string, to:string, solar:number, elevation:number, usual:boolean}>}
   *   ore UTC "HH:MM"; solar: ora solare media del posto; usual: è un'ora in cui
   *   passano di norma i satelliti ottici. Le più probabili prima.
   */
  function timesFromAzimuth(lat, lon, dateStr, sunAz, tolDeg = 2) {
    const midnight = /^\d{4}-\d{2}-\d{2}$/.test(dateStr || '') ? new Date(dateStr + 'T00:00:00Z').getTime() : NaN;
    if (isNaN(midnight) || !isFinite(sunAz)) return [];
    const at = (min) => new Date(midnight + min * 60e3 - (lon / 15) * 3600e3); // min: minuti solari del posto
    const clock = (min) => new Date(Math.round(at(min).getTime() / 60e3) * 60e3).toISOString().slice(11, 16);
    const spans = [];
    let span = null;
    for (let min = 0; min < 1440; min++) {
      const sun = sunPosition(lat, lon, at(min));
      const off = Math.abs(turn(sun.azimuth, sunAz));
      if (sun.elevation >= MIN_ELEVATION && off <= tolDeg) {
        if (!span) spans.push(span = { from: min, to: min, best: min, off });
        span.to = min;
        if (off < span.off) Object.assign(span, { best: min, off });
      } else {
        span = null;
      }
    }
    return spans.map((s) => ({
      time: clock(s.best), from: clock(s.from), to: clock(s.to), solar: s.best / 60,
      elevation: sunPosition(lat, lon, at(s.best)).elevation,
      usual: s.to / 60 >= PASS_FROM_H && s.from / 60 <= PASS_TO_H,
    })).sort((a, b) => b.usual - a.usual || Math.abs(a.solar - 10.5) - Math.abs(b.solar - 10.5));
  }

  /**
   * Direzione del sole (gradi da nord) da un'ombra tracciata dalla base alla
   * punta, e incertezza: due pixel ai due capi, più mezzo grado di orientamento.
   */
  function sunFromShadow(eastM, northM, lengthPx) {
    const shadow = (Math.atan2(eastM, northM) * 180) / Math.PI;
    return { azimuth: (shadow + 540) % 360, tolerance: 0.5 + (Math.atan2(2, Math.max(1, lengthPx)) * 180) / Math.PI };
  }

  /**
   * Altezza del sole sul posto: [minima, massima] in gradi. Con l'ora (UTC,
   * "HH:MM") le due coincidono; senza, sono gli estremi nella fascia oraria
   * dei satelliti ottici. null se la data non è valida.
   */
  function sunRange(lat, lon, dateStr, timeStr) {
    if (!/^\d{4}-\d{2}-\d{2}$/.test(dateStr || '')) return null;
    if (timeStr) {
      const t = new Date(dateStr + 'T' + timeStr + ':00Z');
      if (isNaN(t.getTime())) return null;
      const el = solarElevationDeg(lat, lon, t);
      return [el, el];
    }
    const midnight = new Date(dateStr + 'T00:00:00Z').getTime();
    if (isNaN(midnight)) return null;
    let min = Infinity, max = -Infinity;
    for (let h = PASS_FROM_H; h <= PASS_TO_H + 1e-9; h += 0.25) {
      // Da ora solare media locale a UTC: 15° di longitudine per ora.
      const el = solarElevationDeg(lat, lon, new Date(midnight + (h - lon / 15) * 3600e3));
      min = Math.min(min, el);
      max = Math.max(max, el);
    }
    return [min, max];
  }

  const isRange = (sun) => sun[1] - sun[0] > 0.05;
  const deg = (v) => v.toFixed(1);

  /** "45.2°" oppure "38.0–62.5°". */
  function formatSun(sun) {
    return isRange(sun) ? `${deg(sun[0])}–${deg(sun[1])}°` : `${deg(sun[0])}°`;
  }

  /** Altezza [minima, massima] in metri; null se il sole è troppo basso. */
  function heightRange(shadowM, sun) {
    if (!sun || !(shadowM > 0) || sun[1] < MIN_ELEVATION) return null;
    const h = (el) => shadowM * Math.tan((Math.max(el, MIN_ELEVATION) * Math.PI) / 180);
    return [h(sun[0]), h(sun[1])];
  }

  function formatHeight(shadowM, sun) {
    const h = heightRange(shadowM, sun);
    if (!h) return null;
    return isRange(sun) ? `${h[0].toFixed(1)}–${h[1].toFixed(1)} m` : `${h[0].toFixed(1)} m`;
  }

  /**
   * Etichetta della misura: contiene l'altezza del sole usata, così l'altezza
   * si può ricalcolare quando si corregge l'ombra, anche dopo aver ricaricato
   * la pagina.
   */
  function label(shadowM, sun, shadowText) {
    const h = formatHeight(shadowM, sun);
    return h && `altezza ≈ ${h} (ombra ${shadowText}, sole ${formatSun(sun)}${isRange(sun) ? ', ora non nota' : ''})`;
  }

  const LABEL = /altezza ≈ [\d.]+(?:–[\d.]+)? m \(ombra [^,()]*, sole ([\d.]+)(?:–([\d.]+))?°(?:, ora non nota)?\)/;

  /** L'etichetta con l'altezza rifatta sulla nuova lunghezza dell'ombra; invariata se non è un'altezza da ombra. */
  function relabel(text, shadowM, shadowText) {
    const m = LABEL.exec(text || '');
    if (!m) return text;
    const from = parseFloat(m[1]);
    const next = label(shadowM, [from, m[2] ? parseFloat(m[2]) : from], shadowText);
    return next ? text.replace(m[0], () => next) : text;
  }

  return { sunPosition, solarElevationDeg, timesFromAzimuth, sunFromShadow, sunRange, heightRange, formatHeight, formatSun, label, relabel, MIN_ELEVATION };
})();

if (typeof module !== 'undefined') module.exports = OrbitalShadow;
