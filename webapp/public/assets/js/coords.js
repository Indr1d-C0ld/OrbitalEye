/**
 * Riconoscimento delle coordinate scritte o incollate dall'analista nei
 * campi dell'area (map-picker.js), in qualunque formato comune:
 *  - gradi decimali, anche con la virgola: 37.4077 · 37,4077 · -14.91
 *  - gradi, minuti, secondi: 37°24'27.6"N · 37 24 27.6 N · N 37° 24′ 27″
 *  - gradi e minuti decimali: 37°24.46'N · 37 24.46 N · 37-24.46N
 *  - forma compatta di NOTAM e carte: 372428N0145446E · 3724N 01455E
 *  - emisfero con N/S/E/W (O = ovest) prima o dopo, oppure il segno
 *  - coppie lat, lon (o lon, lat se l'emisfero o i valori lo dicono)
 *  - UTM: 33S 495000 4140000 · 33N 495000E 4140000N · UTM 21 SUD 400260 4257680
 *  - MGRS/USNG: 33SVB1234567890 · 33S VB 12345 67890 (centro del quadrato)
 *  - link di Google Maps, Google Earth, OpenStreetMap, Bing, Apple Maps,
 *    Yandex, Copernicus Browser, Zoom Earth, Wikimapia, Esri Wayback e geo:
 *
 * Tutto nel browser, nessuna richiesta esterna. Le funzioni restituiscono
 * { ok: true, ... } oppure { ok: false, error: 'messaggio' }.
 *
 * In node (test): module.exports = OrbitalCoords.
 */
const OrbitalCoords = (() => {
  // ---------------- Coordinate singole e coppie ----------------

  /** Simboli di gradi/minuti/secondi uniformati, maiuscole, spazi semplici. */
  function normalize(text) {
    // "37.4 e 14.9": la congiunzione italiana, non l'emisfero est.
    const plain = /[NSWO]/i.test(text) ? String(text) : String(text).replace(/(\d[°'"]?)\s+e\s+([-+]?\d)/, '$1, $2');
    return plain
      .replace(/[   ]/g, ' ')
      .replace(/[º˚ᵒ]/g, '°')
      .replace(/''|[″”“]/g, '"')
      .replace(/[′’‘´`]/g, "'")
      .replace(/[−–—]/g, '-')
      .toUpperCase()
      .replace(/\b(LATITUDINE|LATITUDE|LONGITUDINE|LONGITUDE|LAT|LONG|LON|LNG)\b\s*[:=]?/g, ' ')
      .trim();
  }

  /**
   * Virgole decimali: con un punto nel testo le virgole separano; senza,
   * "37,4077 14,9129" e "37,4077, 14,9129" hanno virgole decimali. In una
   * coppia, una sola virgola fra due interi ("37,14") separa.
   */
  function decimalCommas(s, expectPair) {
    if (s.includes('.')) return s;
    const between = (s.match(/\d,\d/g) || []).length;
    if (expectPair && between === 1 && !/\s/.test(s)) return s; // "37,14": due interi
    if (between === 3 && !/\s/.test(s)) {
      // "37,4077,14,9129": decimale, separatore, decimale
      let n = 0;
      return s.replace(/(\d),(\d)/g, (m, a, b) => (++n === 2 ? `${a} ${b}` : `${a}.${b}`));
    }
    return s.replace(/(\d),(\d)/g, '$1.$2');
  }

  const HEMI = { N: 'lat', S: 'lat', E: 'lon', W: 'lon', O: 'lon' };

  /**
   * Scritture in cui il trattino o le cifre attaccate separano gradi, minuti e
   * secondi: 37-24-28N 014-54-46E, 372428N0145446E, 37 24 14 54.
   */
  function expand(s) {
    // Compatta: due cifre di gradi per la latitudine, tre per la longitudine.
    const lat = '(\\d{2})(\\d{2})(\\d{2}(?:\\.\\d+)?)?\\s*([NS])', lon = '(\\d{3})(\\d{2})(\\d{2}(?:\\.\\d+)?)?\\s*([EWO])';
    const packed = s.match(new RegExp(`^${lat}[\\s,;/]*${lon}$`));
    if (packed) {
      const [, d1, m1, s1 = '0', h1, d2, m2, s2 = '0', h2] = packed;
      return `${d1} ${m1} ${s1} ${h1} ${d2} ${m2} ${s2} ${h2}`;
    }
    const one = s.match(new RegExp(`^(?:${lat}|${lon})$`));
    if (one) return one[4] ? `${one[1]} ${one[2]} ${one[3] || 0} ${one[4]}` : `${one[5]} ${one[6]} ${one[7] || 0} ${one[8]}`;
    // Quattro interi e nient'altro: gradi e primi di due coordinate.
    const four = s.match(/^(-?\d{1,3}) (\d{1,2}) (-?\d{1,3}) (\d{1,2})$/);
    if (four) return `${four[1]}° ${four[2]}', ${four[3]}° ${four[4]}'`;
    // Con l'emisfero scritto un trattino fra due cifre non è un segno, e
    // nemmeno quello dopo la lettera ("37.4N - 14.9E").
    if (/[NSEWO]/.test(s)) {
      return s.replace(/(\d)-(?=\d)/g, '$1 ').replace(/([\d°'"]\s*[NSEWO])\s*-\s*(?=\d)/g, '$1 ');
    }
    return s;
  }

  /**
   * Coordinate (una o più) in un testo già normalizzato, senza UTM/MGRS.
   * @return {Array<{value:number, axis:'lat'|'lon'|null}>|{error:string}}
   */
  function tokens(s) {
    const re = /(\d+(?:\.\d+)?)|([NSEWO])(?![A-Z])|([°'"])|([-+])|([,;/|])|(\s+)|(.)/g;
    const out = [];
    let cur = null;
    let pendingSign = 1;
    let pendingHemi = null;
    const close = () => {
      if (!cur) return;
      out.push(cur);
      cur = null;
    };
    let m;
    while ((m = re.exec(s))) {
      const [, num, hemi, unit, sign, sep, space, other] = m;
      if (other) return { error: `carattere non riconosciuto: "${other}"` };
      if (space) continue;
      if (sep) { close(); continue; }
      if (sign) {
        close();
        pendingSign = sign === '-' ? -1 : 1;
        continue;
      }
      if (hemi) {
        if (cur && !cur.hemi && !cur.prefixHemi) {
          cur.hemi = hemi; // suffisso: 37.4N
          close();
        } else {
          close();
          pendingHemi = hemi; // prefisso: N37.4
        }
        continue;
      }
      if (unit) {
        // Gradi, minuti, secondi si leggono in ordine; i secondi chiudono.
        if (!cur) return { error: `simbolo ${unit} senza numero` };
        if (unit === '"') cur.done = true;
        continue;
      }
      // Numero: nuova coordinata se la corrente è completa (tre valori,
      // secondi indicati, oppure un decimale, che chiude sempre).
      const isDec = num.includes('.');
      if (cur && (cur.done || cur.parts.length >= 3 || cur.lastDecimal)) close();
      if (!cur) {
        cur = { parts: [], sign: pendingSign, prefixHemi: pendingHemi, hemi: null, lastDecimal: false, done: false };
        pendingSign = 1;
        pendingHemi = null;
      }
      cur.parts.push(parseFloat(num));
      cur.lastDecimal = isDec;
    }
    close();
    if (pendingHemi) {
      // "37.4 N" già chiuso, emisfero rimasto senza numero: è un suffisso.
      const last = out[out.length - 1];
      if (last && !last.hemi && !last.prefixHemi) last.hemi = pendingHemi;
      else return { error: `"${pendingHemi}" senza un valore` };
    }
    const coords = [];
    for (const c of out) {
      const [d, mi = 0, se = 0] = c.parts;
      if (c.parts.length > 1 && (mi >= 60 || se >= 60)) return { error: 'minuti e secondi devono essere minori di 60' };
      if (c.parts.length > 1 && !Number.isInteger(d)) return { error: 'gradi decimali seguiti da minuti' };
      const h = c.hemi || c.prefixHemi;
      let v = d + mi / 60 + se / 3600;
      if (c.sign < 0 || h === 'S' || h === 'W' || h === 'O') v = -v;
      coords.push({ value: v, axis: h ? HEMI[h] : null });
    }
    return coords;
  }

  function inRange(lat, lon) {
    return Math.abs(lat) <= 90 && Math.abs(lon) <= 180;
  }

  /** Due coordinate in [lat, lon], secondo gli emisferi o i valori. */
  function assignPair(a, b) {
    let lat, lon, note = '';
    if (a.axis && b.axis && a.axis === b.axis) return { ok: false, error: `due ${a.axis === 'lat' ? 'latitudini' : 'longitudini'}` };
    if (a.axis === 'lon' || b.axis === 'lat') {
      [lat, lon] = [b.value, a.value];
    } else if (!a.axis && !b.axis && Math.abs(a.value) > 90 && Math.abs(b.value) <= 90) {
      [lat, lon] = [b.value, a.value];
      note = 'letta come longitudine, latitudine (il primo valore supera 90)';
    } else {
      [lat, lon] = [a.value, b.value];
    }
    if (!inRange(lat, lon)) return { ok: false, error: 'fuori range: latitudine fra -90 e 90, longitudine fra -180 e 180' };
    return { ok: true, lat, lon, note };
  }

  // ---------------- UTM e MGRS ----------------

  const A = 6378137;
  const F = 1 / 298.257223563;
  const E2 = F * (2 - F);
  const EP2 = E2 / (1 - E2);
  const K0 = 0.9996;
  const BANDS = 'CDEFGHJKLMNPQRSTUVWX';

  /** UTM (WGS84) in gradi: formule di Snyder, errore sotto il centimetro nella zona. */
  function utmToLatLon(zone, north, easting, northing) {
    const x = easting - 500000;
    const y = north ? northing : northing - 10000000;
    const mu = y / K0 / (A * (1 - E2 / 4 - 3 * E2 * E2 / 64 - 5 * E2 ** 3 / 256));
    const e1 = (1 - Math.sqrt(1 - E2)) / (1 + Math.sqrt(1 - E2));
    const p1 = mu + (3 * e1 / 2 - 27 * e1 ** 3 / 32) * Math.sin(2 * mu)
      + (21 * e1 * e1 / 16 - 55 * e1 ** 4 / 32) * Math.sin(4 * mu)
      + (151 * e1 ** 3 / 96) * Math.sin(6 * mu)
      + (1097 * e1 ** 4 / 512) * Math.sin(8 * mu);
    const sin = Math.sin(p1), cos = Math.cos(p1), tan = Math.tan(p1);
    const n1 = A / Math.sqrt(1 - E2 * sin * sin);
    const t1 = tan * tan;
    const c1 = EP2 * cos * cos;
    const r1 = A * (1 - E2) / (1 - E2 * sin * sin) ** 1.5;
    const d = x / (n1 * K0);
    const lat = p1 - (n1 * tan / r1) * (d * d / 2
      - (5 + 3 * t1 + 10 * c1 - 4 * c1 * c1 - 9 * EP2) * d ** 4 / 24
      + (61 + 90 * t1 + 298 * c1 + 45 * t1 * t1 - 252 * EP2 - 3 * c1 * c1) * d ** 6 / 720);
    const lon = (d - (1 + 2 * t1 + c1) * d ** 3 / 6
      + (5 - 2 * c1 + 28 * t1 - 3 * c1 * c1 + 8 * EP2 + 24 * t1 * t1) * d ** 5 / 120) / cos;
    return { lat: lat * 180 / Math.PI, lon: (zone - 1) * 6 - 180 + 3 + lon * 180 / Math.PI };
  }

  /** Nord UTM (metri, contati come nell'emisfero della latitudine) sul meridiano centrale. */
  function northingAt(latDeg) {
    const p = latDeg * Math.PI / 180;
    const m = A * ((1 - E2 / 4 - 3 * E2 * E2 / 64 - 5 * E2 ** 3 / 256) * p
      - (3 * E2 / 8 + 3 * E2 * E2 / 32 + 45 * E2 ** 3 / 1024) * Math.sin(2 * p)
      + (15 * E2 * E2 / 256 + 45 * E2 ** 3 / 1024) * Math.sin(4 * p)
      - (35 * E2 ** 3 / 3072) * Math.sin(6 * p));
    return K0 * m + (latDeg < 0 ? 10000000 : 0);
  }

  /** Il punto cade nella fascia di latitudine della lettera (C–X)? */
  function inBand(lat, band) {
    const i = BANDS.indexOf(band);
    const south = -80 + 8 * i;
    const north = band === 'X' ? 84 : south + 8;
    return lat >= south - 0.5 && lat <= north + 0.5;
  }

  // Zone UTM con terre emerse fra 50° e 58° sud: Patagonia e Falkland, Georgia
  // e Sandwich Australi, Bouvet, Heard, isole a sud della Nuova Zelanda.
  const SOUTH_LAND = [18, 19, 20, 21, 24, 25, 26, 31, 43, 57, 58, 59];

  function parseUtm(s) {
    const m = s.match(/^(?:UTM\s*)?(?:ZON[AE]\s*)?(\d{1,2})\s*(NORD|NORTH|SUD|SOUTH|[C-HJ-NP-X])\s+(\d{1,7}(?:\.\d+)?)\s*(?:M?E)?\s*[,;]?\s+(\d{1,8}(?:\.\d+)?)\s*(?:M?N)?$/);
    if (!m) return null;
    const e = parseFloat(m[3]), n = parseFloat(m[4]);
    // "45 N 7 40", "37 S 14 54": gradi con l'emisfero, non metri.
    if (e < 1000 && n < 1000) return null;
    const zone = parseInt(m[1], 10);
    if (zone < 1 || zone > 60) return { ok: false, error: 'zona UTM fra 1 e 60' };
    if (e < 100000 || e > 900000) return { ok: false, error: 'est UTM fuori dalla zona (100000–900000 m)' };
    if (m[2].length > 1) {
      const north = m[2][0] === 'N';
      const p = utmToLatLon(zone, north, e, n);
      return inRange(p.lat, p.lon) && (north ? p.lat >= 0 : p.lat < 0) ? { ok: true, lat: p.lat, lon: p.lon, format: 'UTM', note: '' }
        : { ok: false, error: 'coordinate UTM incoerenti con la zona o l\'emisfero' };
    }
    const letter = m[2];
    // La lettera è la fascia di latitudine (C–X) o, nella notazione più
    // semplice, l'emisfero (N/S): S è anche la fascia 32–40° nord, si
    // sceglie quella in cui il punto cade davvero. Fra 50° e 58° sud il nord
    // va bene per entrambe: si legge come fascia e, dove l'altra lettura non
    // è mare aperto, la si dice.
    let note = '';
    if (letter === 'S' && SOUTH_LAND.includes(zone)) {
      const other = utmToLatLon(zone, false, e, n);
      if (inBand(utmToLatLon(zone, true, e, n).lat, 'S') && other.lat < 0 && other.lat > -80) {
        note = `S letta come fascia 32–40° nord; se è l'emisfero sud (${format(other.lat, other.lon)}) scrivi "${zone} SUD"`;
      }
    }
    const tries = letter === 'N' ? [true] : letter === 'S' ? [true, false] : [BANDS.indexOf(letter) >= BANDS.indexOf('N')];
    for (const north of tries) {
      const p = utmToLatLon(zone, north, e, n);
      const ok = letter === 'N' ? p.lat >= 0 : (letter === 'S' && !north) ? p.lat < 0 : inBand(p.lat, letter);
      if (ok && inRange(p.lat, p.lon)) return { ok: true, lat: p.lat, lon: p.lon, format: 'UTM', note };
    }
    return { ok: false, error: 'coordinate UTM incoerenti con la zona o la fascia' };
  }

  /** Zona UTM di un punto, con le eccezioni di Norvegia e Svalbard. */
  function utmZone(lat, lon) {
    const l = ((lon + 540) % 360) - 180;
    if (lat >= 56 && lat < 64 && l >= 3 && l < 12) return 32;
    if (lat >= 72 && l >= 0 && l < 42) return l < 9 ? 31 : l < 21 ? 33 : l < 33 ? 35 : 37;
    return Math.min(60, Math.floor((l + 180) / 6) + 1);
  }

  /**
   * Da gradi a UTM (WGS84): formule di Snyder, l'inverso di utmToLatLon.
   * Null oltre 84° nord e 80° sud, dove la griglia UTM non esiste.
   */
  function toUtm(lat, lon) {
    if (!inRange(lat, lon) || lat > 84 || lat < -80) return null;
    const zone = utmZone(lat, lon);
    const p = lat * Math.PI / 180;
    let dl = lon - ((zone - 1) * 6 - 177);
    if (dl > 180) dl -= 360;
    if (dl < -180) dl += 360;
    const sin = Math.sin(p), cos = Math.cos(p), tan = Math.tan(p);
    const n = A / Math.sqrt(1 - E2 * sin * sin);
    const t = tan * tan, c = EP2 * cos * cos, a = cos * dl * Math.PI / 180;
    const easting = K0 * n * (a + (1 - t + c) * a ** 3 / 6 + (5 - 18 * t + t * t + 72 * c - 58 * EP2) * a ** 5 / 120) + 500000;
    const northing = northingAt(lat) + K0 * n * tan * (a * a / 2 + (5 - t + 9 * c + 4 * c * c) * a ** 4 / 24
      + (61 - 58 * t + t * t + 600 * c - 330 * EP2) * a ** 6 / 720);
    return { zone, band: BANDS[Math.min(19, Math.floor((lat + 80) / 8))], north: lat >= 0, easting, northing };
  }

  /** Da gradi a MGRS, al metro (quadrato che contiene il punto). Null fuori dalla griglia. */
  function toMgrs(lat, lon) {
    const u = toUtm(lat, lon);
    if (!u) return null;
    const set = ((u.zone - 1) % 6) + 1;
    const col = COLS[(set - 1) % 3][Math.floor(u.easting / 100000) - 1];
    const row = ROWS[(Math.floor(u.northing / 100000) + (set % 2 === 0 ? 5 : 0)) % 20];
    const five = (v) => String(Math.floor(v % 100000)).padStart(5, '0');
    return `${u.zone}${u.band} ${col}${row} ${five(u.easting)} ${five(u.northing)}`;
  }

  /** 37°24'27.6"N 14°54'46.4"E: arrotondato prima di dividere, così non escono 60 secondi. */
  function toDms(lat, lon) {
    const one = (v, pos, neg) => {
      const tenths = Math.round(Math.abs(v) * 36000);
      const s = (tenths % 600) / 10;
      return `${Math.floor(tenths / 36000)}°${String(Math.floor(tenths / 600) % 60).padStart(2, '0')}'${s.toFixed(1).padStart(4, '0')}"${v < 0 ? neg : pos}`;
    };
    return `${one(lat, 'N', 'S')} ${one(lon, 'E', 'W')}`;
  }

  /** Un punto nel formato scelto: 'dd' (gradi decimali), 'dms', 'utm', 'mgrs'. */
  function display(lat, lon, kind) {
    if (kind === 'dms') return toDms(lat, lon);
    if (kind === 'mgrs') return toMgrs(lat, lon) || 'fuori dalla griglia MGRS';
    if (kind === 'utm') {
      const u = toUtm(lat, lon);
      return u ? `${u.zone}${u.band} ${Math.round(u.easting)} ${Math.round(u.northing)}` : 'fuori dalla griglia UTM';
    }
    return `${lat.toFixed(6)}, ${lon.toFixed(6)}`;
  }

  const COLS = ['ABCDEFGH', 'JKLMNPQR', 'STUVWXYZ'];
  const ROWS = 'ABCDEFGHJKLMNPQRSTUV';

  function parseMgrs(s) {
    // "21 SUD 400260 4257680": l'emisfero in una coppia UTM, non il quadrato UD.
    if (/^\d{1,2}\s*SUD\s+\d{6}(\.\d+)?\s*(M?E)?[\s,;]+\d/.test(s)) return null;
    const compact = s.replace(/\s+/g, '');
    const m = compact.match(/^(\d{1,2})([C-HJ-NP-X])([A-HJ-NP-Z])([A-HJ-NP-V])(\d*)$/);
    if (!m) return null;
    const zone = parseInt(m[1], 10);
    const band = m[2];
    const digits = m[5];
    if (zone < 1 || zone > 60) return { ok: false, error: 'zona MGRS fra 1 e 60' };
    if (digits.length % 2 || digits.length > 10) return { ok: false, error: 'MGRS: servono cifre pari (est e nord con la stessa precisione)' };
    const set = ((zone - 1) % 6) + 1;
    const col = COLS[(set - 1) % 3].indexOf(m[3]);
    if (col < 0) return { ok: false, error: `MGRS: colonna "${m[3]}" non valida per la zona ${zone}` };
    const rowIdx = ROWS.indexOf(m[4]);
    const row = ((rowIdx - (set % 2 === 0 ? 5 : 0)) % 20 + 20) % 20;
    const prec = digits.length / 2;
    const unit = 10 ** (5 - prec);
    // Centro del quadrato indicato (MGRS dà l'angolo sud-ovest).
    const e = (col + 1) * 100000 + (prec ? parseInt(digits.slice(0, prec), 10) * unit : 0) + unit / 2;
    const n0 = row * 100000 + (prec ? parseInt(digits.slice(prec), 10) * unit : 0) + unit / 2;
    const north = BANDS.indexOf(band) >= BANDS.indexOf('N');
    // Il nord MGRS si ripete ogni 2000 km e una fascia ne copre al più 1300:
    // vale quello più vicino al centro della fascia. Provarli tutti fino al
    // primo "nella fascia" ne accettava uno vicino al polo, dove le formule
    // non valgono più: longitudine -117232 per un punto della Namibia.
    const south = -80 + 8 * BANDS.indexOf(band);
    const middle = (northingAt(south) + northingAt(south === 72 ? 84 : south === -8 ? -1e-9 : south + 8)) / 2;
    const p = utmToLatLon(zone, north, e, n0 + Math.round((middle - n0) / 2000000) * 2000000);
    // Le zone sono larghe 6°, fino a 12° attorno a Norvegia e Svalbard; il
    // centro di un quadrato di 100 km può stare poco oltre il bordo.
    const offAxis = Math.abs(p.lon - ((zone - 1) * 6 - 177));
    if (inBand(p.lat, band) && offAxis <= (band === 'V' || band === 'X' ? 9 : 5)) return { ok: true, lat: p.lat, lon: ((p.lon + 540) % 360) - 180, format: 'MGRS' };
    return { ok: false, error: 'MGRS: quadrato incoerente con la fascia di latitudine' };
  }

  // ---------------- Link delle mappe ----------------

  function parseUrl(raw) {
    const s = String(raw).trim();
    if (!/^(https?:\/\/|geo:)/i.test(s)) return null;
    let text = s;
    try { text = decodeURIComponent(s); } catch (e) { /* lasciato com'è */ }
    const num = '(-?\\d{1,3}(?:\\.\\d+)?)';
    // Yandex ed Esri Wayback mettono prima la longitudine, tutti gli altri la
    // latitudine: con l'ordine sbagliato Mosca finiva in Iran.
    const host = (s.match(/^https?:\/\/([^/?#]+)/i) || ['', ''])[1].toLowerCase();
    const patterns = /(^|\.)yandex\.[a-z.]+$/.test(host) ? [
      [new RegExp(`[?&](?:whatshere|poi)\\[point\\]=${num},\\s*${num}`, 'i'), 2, 1], // il punto scelto
      [new RegExp(`[?&]pt=${num},\\s*${num}`, 'i'), 2, 1], // il segnaposto
      [new RegExp(`[?&]ll=${num},\\s*${num}`, 'i'), 2, 1], // il centro della vista
    ] : [
      [new RegExp(`[?&#]mapCenter=${num},\\s*${num}`, 'i'), 2, 1], // Esri Wayback
      [new RegExp(`!3d${num}!4d${num}`), 1, 2], // Google: il luogo segnato
      [new RegExp(`[?&](?:q|query|ll|sll|center|destination|daddr)=${num},\\s*${num}`, 'i'), 1, 2],
      [new RegExp(`@${num},${num}`), 1, 2], // Google: centro della vista
      [new RegExp(`mlat=${num}&mlon=${num}`, 'i'), 1, 2], // OpenStreetMap: segnaposto
      [new RegExp(`#map=\\d+(?:\\.\\d+)?/${num}/${num}`), 1, 2], // OpenStreetMap: vista
      [new RegExp(`[?&]cp=${num}~${num}`, 'i'), 1, 2], // Bing
      [new RegExp(`^geo:${num},${num}`, 'i'), 1, 2],
      [new RegExp(`[?&#]lat=${num}&(?:lng|lon)=${num}`, 'i'), 1, 2], // Copernicus Browser, Wikimapia
      [new RegExp(`[?&#]view=${num},${num}`, 'i'), 1, 2], // Zoom Earth
    ];
    for (const [re, li, lo] of patterns) {
      const m = text.match(re);
      if (m) {
        const lat = parseFloat(m[li]), lon = parseFloat(m[lo]);
        if (inRange(lat, lon)) return { ok: true, lat, lon, format: 'link' };
      }
    }
    if (/(^|\.)goo\.gl$|^g\.co$/.test(host)) return { ok: false, error: 'link abbreviato: aprilo nel browser e copia l\'indirizzo completo' };
    return { ok: false, error: 'nessuna coordinata riconosciuta nel link (per Google Maps usa il link della barra degli indirizzi o di un luogo segnato)' };
  }

  // ---------------- Funzioni pubbliche ----------------

  /**
   * Un punto (latitudine e longitudine) da un testo qualsiasi.
   * @return {{ok:true, lat:number, lon:number, format:string, note:string}|{ok:false, error:string}}
   */
  function parsePoint(text) {
    if (!String(text).trim()) return { ok: false, error: 'vuoto' };
    const url = parseUrl(text);
    if (url) return url.ok ? { ...url, note: '' } : url;
    const s = normalize(text);
    const grid = parseMgrs(s) || parseUtm(s);
    if (grid) return grid.ok ? { ...grid, note: grid.format === 'MGRS' ? 'centro del quadrato MGRS' : grid.note } : grid;
    const t = tokens(expand(decimalCommas(s, true)));
    if (t.error) return { ok: false, error: t.error };
    if (t.length !== 2) {
      return { ok: false, error: t.length === 1 ? 'serve anche la seconda coordinata (latitudine e longitudine)' : 'formato non riconosciuto' };
    }
    const r = assignPair(t[0], t[1]);
    return r.ok ? { ...r, format: 'coordinate' } : r;
  }

  /**
   * Il valore di un singolo campo (latitudine o longitudine). Se il testo
   * è un punto intero (coppia, UTM, MGRS, link) lo restituisce come punto.
   * @param {'lat'|'lon'} axis
   * @return {{ok:true, value:number}|{ok:true, point:{lat:number, lon:number}, note:string}|{ok:false, error:string}}
   */
  function parseAxis(text, axis) {
    const raw = String(text).trim();
    if (!raw) return { ok: false, error: 'vuoto' };
    if (/^-?\d+(\.\d+)?$/.test(raw)) {
      const v = parseFloat(raw);
      return Math.abs(v) <= (axis === 'lat' ? 90 : 180) ? { ok: true, value: v } : { ok: false, error: rangeMsg(axis) };
    }
    const s = normalize(raw);
    const whole = /^(https?:|geo:)/i.test(raw) || parseMgrs(s) || parseUtm(s);
    if (whole) {
      const p = parsePoint(raw);
      return p.ok ? { ok: true, point: { lat: p.lat, lon: p.lon }, note: p.note } : p;
    }
    const t = tokens(expand(decimalCommas(s, false)));
    if (t.error) return { ok: false, error: t.error };
    if (t.length === 2) {
      const r = assignPair(t[0], t[1]);
      return r.ok ? { ok: true, point: { lat: r.lat, lon: r.lon }, note: r.note } : r;
    }
    if (t.length !== 1) return { ok: false, error: 'formato non riconosciuto' };
    const c = t[0];
    if (c.axis && c.axis !== axis) {
      return { ok: false, error: axis === 'lat' ? 'è una longitudine (E/W): va in un campo Lon' : 'è una latitudine (N/S): va in un campo Lat' };
    }
    return Math.abs(c.value) <= (axis === 'lat' ? 90 : 180) ? { ok: true, value: c.value } : { ok: false, error: rangeMsg(axis) };
  }

  function rangeMsg(axis) {
    return axis === 'lat' ? 'latitudine fuori range (-90…90)' : 'longitudine fuori range (-180…180)';
  }

  /** "37.40767° N, 14.91289° E" */
  function format(lat, lon) {
    return `${Math.abs(lat).toFixed(5)}° ${lat < 0 ? 'S' : 'N'}, ${Math.abs(lon).toFixed(5)}° ${lon < 0 ? 'W' : 'E'}`;
  }

  /**
   * Rettangolo di base di lato larghezza × altezza (metri) centrato nel
   * punto: [minLon, minLat, maxLon, maxLat].
   */
  function boxAround(lat, lon, widthM, heightM) {
    const mLat = 111320;
    const mLon = 111320 * Math.cos(lat * Math.PI / 180) || 1e-6;
    const dLat = heightM / 2 / mLat;
    const dLon = widthM / 2 / mLon;
    return [lon - dLon, Math.max(-90, lat - dLat), lon + dLon, Math.min(90, lat + dLat)];
  }

  /** Larghezza e altezza in metri di un rettangolo [minLon, minLat, maxLon, maxLat]. */
  function boxSize(b) {
    const lat = (b[1] + b[3]) / 2;
    return { width: (b[2] - b[0]) * 111320 * Math.cos(lat * Math.PI / 180), height: (b[3] - b[1]) * 111320 };
  }

  return { parsePoint, parseAxis, format, display, toUtm, toMgrs, toDms, boxAround, boxSize, utmToLatLon };
})();

if (typeof module !== 'undefined') module.exports = OrbitalCoords;
