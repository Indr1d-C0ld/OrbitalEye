/**
 * Un confronto a parole: i riquadri dei numeri, le avvertenze su quanto
 * fidarsene, la provenienza delle due riprese e la didascalia da condividere.
 * Solo calcoli e testo: nessun elemento della pagina.
 *
 * `result`: { stats, params, registration, objects, regions, urls } come li
 * salva ComparisonRunner.php.
 *
 * In node (test): module.exports = ComparisonSummary.
 */
const ComparisonSummary = (() => {
  const { esc, comma, date } = OrbitalText;

  /** Aree in m² o km², più leggibili dei pixel. */
  const area = (m2) => (m2 >= 1e6 ? (m2 / 1e6).toFixed(2) + ' km²' : Math.round(m2).toLocaleString('it-IT') + ' m²');

  /** Bruciato, vegetazione e acqua (IndexChange.php): in ettari, o in percentuale senza la scala. */
  function indexSize(o) {
    if (o.area_m2 == null) return comma((o.share * 100).toFixed(1)) + '%';
    if (o.area_m2 < 10000) return Math.round(o.area_m2).toLocaleString('it-IT') + ' m²';
    return (o.area_m2 / 10000).toLocaleString('it-IT', { maximumFractionDigits: o.area_m2 >= 1e6 ? 0 : 1 }) + ' ha';
  }

  // ---------- Riquadri ----------
  const tile = (value, label, { tip = '', style = '' } = {}) => `<div class="stat-tile"${tip ? ` title="${esc(tip)}"` : ''}><div class="value"${style ? ` style="${style}"` : ''}>${esc(value)}</div><div class="label">${esc(label)}</div></div>`;
  const small = 'font-size:16px;';

  // Come sono state allineate le due riprese (vedi ComparisonRunner).
  const ALIGNMENTS = {
    'geo': ['dalle coordinate', 'Allineate dalle coordinate geografiche delle due riprese.'],
    'geo+ecc': ['coordinate + immagini', 'Allineate dalle coordinate geografiche, poi rifinite confrontando le immagini.'],
    'orb+ecc': ['dalle immagini', 'Allineate cercando punti in comune nelle due immagini, con rifinitura.'],
    'orb': ['dalle immagini', 'Allineate cercando punti in comune nelle due immagini.'],
    'ecc-affine': ['dalle immagini (correlazione)', 'Allineate massimizzando la correlazione fra le due immagini: verifica a vista.'],
    'manual-affine': ['punti manuali', 'Allineate con i punti di controllo indicati a mano.'],
    'manual-homography': ['punti manuali', 'Allineate con i punti di controllo indicati a mano.'],
    'none': ['non riuscito', 'Nessun allineamento affidabile trovato: le differenze possono dipendere dal disallineamento. Prova i punti di controllo.'],
    'skipped': ['disattivato', 'Allineamento disattivato: le riprese sono confrontate così come sono.'],
  };
  function alignmentTile(reg) {
    if (!reg || !reg.method) return '';
    let [label, tip] = ALIGNMENTS[reg.method] || [reg.method, ''];
    // Come Comparison::alignmentDoubtful.
    const doubtful = reg.doubtful || (/^orb/.test(reg.method) && !(reg.confidence >= 0.35));
    if (doubtful) {
      label += ', incerto';
      tip += ' Le due immagini si somigliano poco: controlla con la tendina che strade ed edifici coincidano, o indica i punti di controllo.';
    }
    const warn = doubtful || reg.method === 'none' || reg.method === 'ecc-affine';
    return tile(label, 'Allineamento', { tip, style: small + (warn ? ' color:var(--amber);' : '') });
  }

  // Metodo effettivo (vedi ComparisonRunner::DIFF_METHODS).
  const METHODS = {
    robust: ['robusto', 'Colori uniformati e confronto di colore e luminosità a celle di qualche metro: non risente della trama del terreno né di piccoli scarti fra le fonti, ma non vede oggetti più piccoli della scala.'],
    ssim: ['SSIM', 'Struttura locale pixel per pixel.'],
    absdiff: ['differenza assoluta', 'Differenza diretta dei pixel.'],
  };
  function methodTile(p) {
    if (!p || !p.diff_method) return '';
    const [label, tip] = METHODS[p.diff_method] || [p.diff_method, ''];
    const scale = p.diff_method === 'robust' && p.analysis_scale_m ? ' · ' + comma(p.analysis_scale_m) + ' m' : '';
    return tile(label + scale, 'Confronto', { tip, style: small });
  }

  const cloudTile = (s) => (s.cloud_excluded_ratio == null ? '' : tile(comma((s.cloud_excluded_ratio * 100).toFixed(1)) + '%', 'Escluso per nuvole', {
    tip: 'Area coperta da nuvole, veli o ombre in una delle due riprese: non confrontata, e non contata nella percentuale.',
  }));

  /** Oggetti comparsi, spariti e rimasti (ObjectChange.php). */
  const STATUS = {
    appeared: { label: 'comparso', sign: '+', color: '#3dff8a' },
    disappeared: { label: 'sparito', sign: '−', color: '#ff3d5a' },
    unchanged: { label: 'rimasto', sign: '=', color: '#9aa4b2' },
  };
  function objectsTile(objects) {
    if (!objects) return '';
    if (!objects.available) return tile('non disponibile', 'Oggetti', { tip: objects.reason || '', style: small + ' color:var(--text-muted);' });
    const count = (status) => (objects.objects || []).filter((o) => o.status === status).length;
    const counts = Object.entries(STATUS).map(([status, { sign, color }]) => `<span style="color:${color};">${sign}${count(status)}</span>`).join(' ');
    return `<div class="stat-tile" title="${esc(objects.summary || '')}"><div class="value" style="${small}">${counts}</div><div class="label">Oggetti</div></div>`;
  }

  function indexTiles(ix) {
    if (!ix) return '';
    const size = indexSize;
    const tiles = [];
    const add = (value, label, tip) => tiles.push(tile(value, label, { tip, style: small }));
    if (ix.burn) {
      const detail = ix.burn.classes.filter((c) => c.key !== 'unburned' && c.key !== 'regrowth').map((c) => c.label + ' ' + size(c)).join(', ');
      add(size(ix.burn.burned), 'Bruciato', 'Superficie con dNBR di almeno 0,27 (gravità medio-bassa o più). ' + detail + '.');
    }
    if (ix.vegetation) add('−' + size(ix.vegetation.lost) + ' / +' + size(ix.vegetation.grown), 'Vegetazione', 'Superficie dove l\'NDVI è sceso o salito di almeno 0,2.');
    if (ix.water) add('+' + size(ix.water.appeared) + ' / −' + size(ix.water.receded), 'Acqua', 'Superficie d\'acqua comparsa e ritirata (NDWI).');
    if (ix.snow && ix.snow.share >= 0.005) add(size(ix.snow), 'Neve esclusa', 'Parte dell\'area con neve in una delle due riprese: sotto non si vede, e il disgelo sembrerebbe un incendio.');
    if (ix.reversed) add('B → A', 'Verso di bruciato, vegetazione, acqua', 'La ripresa B è più vecchia della A: queste superfici dicono che cosa è cambiato da B ad A, in ordine di tempo.');
    return tiles.join('');
  }

  /** Tutti i riquadri. Senza la scala reale della ripresa le aree restano in pixel. @return {string} HTML */
  function tiles({ stats: s, registration, params, objects }) {
    return tile((s.changed_ratio * 100).toFixed(2) + '%', 'Superficie variata')
      + tile(s.num_regions, 'Regioni rilevate')
      + (s.largest_region_area_m2 != null ? tile(area(s.largest_region_area_m2), 'Regione più estesa') : tile(s.largest_region_area, 'Area regione max (px²)'))
      + (s.changed_area_m2 != null ? tile(area(s.changed_area_m2), 'Area variata reale') : tile(s.changed_pixels, 'Pixel variati'))
      + alignmentTile(registration) + methodTile(params) + cloudTile(s) + objectsTile(objects) + indexTiles(s.indices);
  }

  // ---------- Avvertenze ----------
  /**
   * Quanto ci si può fidare della percentuale: lo SSIM sotto il metro e le
   * variazioni su gran parte dell'area vanno dette prima che il numero venga
   * letto o pubblicato come cambiamento reale. ⚠ avvertenza, ℹ informazione.
   */
  function notes({ params, stats }) {
    const p = params || {}, s = stats || {};
    const out = [];
    const mpp = p.mpp_x && p.mpp_y ? Math.max(p.mpp_x, p.mpp_y) : null;
    if ((p.diff_method === 'ssim' || p.diff_method === 'absdiff') && mpp && mpp < 1.5) {
      out.push('⚠ Confronto pixel per pixel su riprese ad alta risoluzione (' + comma(mpp.toFixed(2))
        + ' m/pixel): fra epoche o sensori diversi la trama del terreno e scarti di 1–2 m bastano a far risultare '
        + 'cambiata quasi tutta l\'area. Usa il metodo Automatico o Robusto.');
    }
    const unknownClouds = p.clouds_unknown || [];
    if (unknownClouds.length) {
      out.push('⚠ Nuvole non note per ' + (unknownClouds.length === 2 ? 'le due riprese Sentinel-2' : 'la ripresa Sentinel-2 ' + unknownClouds[0])
        + ' (ritaglio, o scaricata prima che venissero salvate): nuvole e ombre possono risultare come cambiamenti. '
        + 'Riscaricala per escluderle.');
    }
    // Dettaglio reale molto diverso: il servizio porta entrambe a quello più
    // grossolano, e ciò che si vede solo nella più nitida non viene confrontato.
    const [resA, resB] = [p.res_a_m, p.res_b_m];
    if (resA && resB && Math.max(resA, resB) / Math.min(resA, resB) > 2) {
      const m = (v) => comma(Math.round(v * 100) / 100) + ' m';
      out.push('⚠ Dettaglio reale molto diverso (A ' + m(resA) + ', B ' + m(resB) + '): il confronto avviene al dettaglio '
        + 'della più grossolana, quindi ciò che è più piccolo non viene visto.');
    }
    if (p.zone_name) out.push('ℹ Limitato alla zona "' + p.zone_name + '": percentuali, superfici e oggetti valgono solo lì dentro.');
    if (s.changed_ratio > 0.35) {
      out.push('⚠ Risulta variata una quota molto ampia dell\'area (' + Math.round(s.changed_ratio * 100) + '%): oltre ai cambiamenti reali '
        + 'possono contare stagione e vegetazione, ombre e angolo di vista. Verifica con il visore A/B prima di '
        + 'trarre conclusioni o pubblicare.');
    }
    if (p.diff_method === 'robust' && !out.length && s.changed_ratio > 0) {
      out.push('ℹ Confronto a celle di ' + comma(p.analysis_scale_m || 2) + ' m: oggetti più piccoli '
        + '(veicoli) possono sfuggire; ombre, inclinazione degli edifici e vegetazione possono comparire come variazioni.');
    }
    return out;
  }

  /**
   * Differenze che vengono dalle riprese e non dal terreno: la stessa
   * acquisizione scaricata due volte (tipico con Esri, il cui mosaico cambia di
   * rado), o due passaggi radar visti da direzioni diverse. '' se non è il caso.
   *
   * @param {object} a provenienza della ripresa A (ImageryAttribution.php)
   */
  function sameScene(a, b) {
    if (!a || !b) return '';
    // Stessa acquisizione, non solo stessa data: due passaggi radar dello
    // stesso giorno, o una Sentinel e una Esri, sono foto diverse.
    if (a.acquisition && a.acquisition === b.acquisition) {
      return '⚠ Le due riprese provengono dalla stessa acquisizione (' + date(a.date) + '): le differenze rilevate sono dovute a risoluzione, '
        + 'ritaglio o elaborazione, non a cambiamenti reali sul terreno.';
    }
    if (a.view_geometry && b.view_geometry && a.view_geometry !== b.view_geometry) {
      return '⚠ Riprese radar da orbite diverse (' + a.view_geometry + ' / ' + b.view_geometry
        + '): il satellite vede le strutture da direzioni diverse, quindi gran parte delle differenze è dovuta '
        + 'alla geometria di vista e non a cambiamenti sul terreno. Confronta passaggi della stessa orbita.';
    }
    return '';
  }

  /** Che cosa sono gli oggetti elencati, e con quale cautela leggerli. */
  function objectsHint(objects) {
    if (!objects.available) return 'Confronto per oggetti non disponibile: ' + (objects.reason || '');
    return (objects.verified ? 'Oggetti verificati da te su entrambe le riprese' : 'Rilevamento automatico su entrambe le riprese, corretto con le tue verifiche')
      + ', confidenza ≥ ' + Math.round(objects.confidence * 100) + '%, abbinati per posizione, categoria e dimensioni. '
      + '"Rimasto" vuol dire stesso posto e misure compatibili: può essere un altro esemplare. '
      + 'Un oggetto spostato risulta sparito da un posto e comparso in un altro'
      + (objects.verified ? '.' : '; verifica a vista prima di trarre conclusioni.')
      + ((objects.objects || []).some((o) => (o.compatible || []).length) ? ' I tipi compatibili vengono dalle sole misure, che tipi molto diversi possono avere quasi uguali.' : '')
      + ((objects.notes || []).length ? ' ' + objects.notes.join(' ') : '');
  }

  // ---------- Provenienza e didascalia ----------
  /**
   * Date reali e fonti delle due immagini, nel formato di
   * ImageryAttribution::forCaptures().
   *
   * @return {{isEsri: boolean, lines: string}} righe per la didascalia
   */
  function provenance(a, b) {
    const known = [['Prima', a], ['Dopo', b]].filter(([, info]) => info);
    const sentences = known.map(([, info]) => info.credit_sentence).filter(Boolean);
    const dates = known.map(([name, info]) => name + ': ' + (info.date_label || 'data non nota')).join('; ');
    return {
      isEsri: known.some(([, info]) => info.is_esri),
      lines: known.length ? [dates + '.', ...new Set(sentences)].join('\n') : '',
    };
  }

  /** Didascalia di partenza, modificabile prima dell'invio: dati già a schermo, MAI coordinate. */
  function caption({ stats: s, params, objects }, { lines }) {
    return `Confronto satellitare — variazione rilevata: ${(s.changed_ratio * 100).toFixed(2)}%${(params || {}).zone_name ? ' della zona scelta' : ''} (${s.num_regions} regioni) — OrbitalEye`
      + (objects && objects.available && objects.summary ? '\nOggetti (rilevamento automatico) — ' + objects.summary + '.' : '')
      + (lines ? '\n' + lines : '');
  }

  // ---------- Legenda delle mappe degli indici ----------
  /** Colori delle mappe: gli stessi di index_change.py. @return {[string, string][]} colore e scritta, vuoto per le altre viste */
  function legend(view, indices) {
    const ix = indices || {};
    let keys = [];
    if (view === 'burn_change' && ix.burn) {
      keys = ix.burn.classes.filter((c) => c.color).map((c) => [c.color, c.label, c]);
    } else if (view === 'vegetation_change' && ix.vegetation) {
      keys = [['#e63c3c', 'Persa', ix.vegetation.lost], ['#46c850', 'Cresciuta', ix.vegetation.grown]];
    } else if (view === 'water_change' && ix.water) {
      keys = [['#00c8ff', 'Comparsa', ix.water.appeared], ['#dc7828', 'Ritirata', ix.water.receded], ['#285a96', 'In entrambe le riprese']];
    }
    if (keys.length) keys.push(['#464646', 'Escluso (nuvole, neve, senza dati)']);
    return keys.map(([color, label, size]) => [color, label + (size ? ' ' + indexSize(size) : '')]);
  }

  return { STATUS, area, tiles, notes, sameScene, objectsHint, provenance, caption, legend };
})();

if (typeof module !== 'undefined') module.exports = ComparisonSummary;
