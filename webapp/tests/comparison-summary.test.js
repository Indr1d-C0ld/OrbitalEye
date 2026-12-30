// Un confronto a parole (comparison-summary.js): node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
global.OrbitalText = require('../public/assets/js/text.js');
const S = require('../public/assets/js/comparison-summary.js');

const STATS = { changed_ratio: 0.1234, num_regions: 5, changed_pixels: 900, largest_region_area: 300 };
const result = (o = {}) => ({ stats: { ...STATS, ...o.stats }, params: o.params, registration: o.registration, objects: o.objects });
/** Riquadri come [valore, etichetta, spiegazione]. */
const tiles = (r) => [...S.tiles(r).matchAll(/<div class="stat-tile"(?: title="([^"]*)")?><div class="value"[^>]*>(.*?)<\/div><div class="label">([^<]*)/g)].map((m) => [m[2].replace(/<[^>]+>/g, ''), m[3], m[1]]);
const value = (r, label) => (tiles(r).find((t) => t[1] === label) || [])[0];

test('riquadri: con la scala vera superfici in metri, senza in pixel', () => {
  assert.deepStrictEqual(tiles(result()).map((t) => t.slice(0, 2)), [['12.34%', 'Superficie variata'], ['5', 'Regioni rilevate'], ['300', 'Area regione max (px²)'], ['900', 'Pixel variati']]);
  const metric = result({ stats: { changed_area_m2: 2500000, largest_region_area_m2: 850.4 } });
  assert.deepStrictEqual([value(metric, 'Area variata reale'), value(metric, 'Regione più estesa')], ['2.50 km²', '850 m²']);
});

test('riquadri: allineamento incerto detto, anche se il servizio non lo segnala', () => {
  const align = (registration) => value(result({ registration }), 'Allineamento');
  assert.strictEqual(align({ method: 'geo' }), 'dalle coordinate');
  assert.strictEqual(align({ method: 'orb+ecc', confidence: 0.6 }), 'dalle immagini');
  assert.strictEqual(align({ method: 'orb+ecc', confidence: 0.2 }), 'dalle immagini, incerto');
  assert.strictEqual(align({ method: 'orb' }), 'dalle immagini, incerto');
  assert.strictEqual(align({ method: 'geo+ecc', doubtful: true }), 'coordinate + immagini, incerto');
  assert.strictEqual(align({ method: 'nuovo' }), 'nuovo');
  assert.strictEqual(align(null), undefined);
});

test('riquadri: oggetti contati per esito, indici in ettari', () => {
  const objects = { available: true, summary: 'aerei: 2 comparsi', objects: [{ status: 'appeared' }, { status: 'appeared' }, { status: 'unchanged' }] };
  assert.strictEqual(value(result({ objects }), 'Oggetti'), '+2 −0 =1');
  assert.strictEqual(value(result({ objects: { available: false, reason: 'riprese a 10 m' } }), 'Oggetti'), 'non disponibile');
  const indices = { vegetation: { lost: { area_m2: 52000 }, grown: { area_m2: 900 } }, water: { appeared: { share: 0.0123 }, receded: { area_m2: 3400000 } }, snow: { share: 0.001 } };
  const r = result({ stats: { indices } });
  assert.strictEqual(value(r, 'Vegetazione'), '−5,2 ha / +900 m²');
  assert.strictEqual(value(r, 'Acqua'), '+1,2% / −340 ha');
  assert.strictEqual(value(r, 'Neve esclusa'), undefined); // sotto lo 0,5% non conta
});

test('riquadri: le scritte dei servizi non possono scrivere HTML', () => {
  const html = S.tiles(result({ registration: { method: '<b>x</b>' }, objects: { available: false, reason: '"><img src=x>' } }));
  assert.ok(!/<b>|<img/.test(html), html);
});

test('avvertenze: solo quelle che servono, e l\'informazione sulla scala solo se non c\'è altro', () => {
  const kinds = (o) => S.notes(result(o)).map((n) => n.slice(0, 22));
  assert.deepStrictEqual(kinds({ params: { diff_method: 'ssim', mpp_x: 10, mpp_y: 10 } }), []);
  assert.deepStrictEqual(kinds({ params: { diff_method: 'ssim', mpp_x: 0.5, mpp_y: 0.6 } }), ['⚠ Confronto pixel per ']);
  assert.deepStrictEqual(kinds({ params: { diff_method: 'robust', analysis_scale_m: 2.5 } }), ['ℹ Confronto a celle di']);
  assert.deepStrictEqual(kinds({ params: { diff_method: 'robust', res_a_m: 0.3, res_b_m: 1 }, stats: { changed_ratio: 0.5 } }), ['⚠ Dettaglio reale molt', '⚠ Risulta variata una ']);
  assert.match(S.notes(result({ params: { clouds_unknown: ['A'] } }))[0], /per la ripresa Sentinel-2 A /);
  assert.match(S.notes(result({ params: { zone_name: 'Molo' } }))[0], /^ℹ Limitato alla zona "Molo"/);
  assert.deepStrictEqual(S.notes({ stats: null, params: null }), []);
});

test('stessa scena: per acquisizione, non per data; radar da orbite diverse', () => {
  const day = { date: '2026-06-01' };
  assert.match(S.sameScene({ ...day, acquisition: 'k1' }, { ...day, acquisition: 'k1' }), /stessa acquisizione \(01\/06\/2026\)/);
  assert.strictEqual(S.sameScene({ ...day, acquisition: 'k1' }, { ...day, acquisition: 'k2' }), '');
  assert.strictEqual(S.sameScene({ ...day, acquisition: null }, { ...day, acquisition: null }), '');
  assert.match(S.sameScene({ view_geometry: 'asc 44' }, { view_geometry: 'desc 22' }), /orbite diverse \(asc 44 \/ desc 22\)/);
  assert.strictEqual(S.sameScene({ view_geometry: 'asc 44' }, { view_geometry: null }), '');
  assert.strictEqual(S.sameScene(undefined, { acquisition: 'k1' }), '');
});

test('didascalia: date vere e fonti una volta sola, avviso Esri se una delle due lo è', () => {
  const a = { date_label: '1 giugno 2024', credit_sentence: 'Fonte: USDA NAIP.' }, b = { date_label: '', credit_sentence: 'Fonte: USDA NAIP.', is_esri: true };
  const source = S.provenance(a, b);
  assert.deepStrictEqual(source, { isEsri: true, lines: 'Prima: 1 giugno 2024; Dopo: data non nota.\nFonte: USDA NAIP.' });
  assert.strictEqual(S.caption(result({ params: { zone_name: 'Molo' }, objects: { available: true, summary: 'navi: 1 comparsa' } }), source),
    'Confronto satellitare — variazione rilevata: 12.34% della zona scelta (5 regioni) — OrbitalEye\nOggetti (rilevamento automatico) — navi: 1 comparsa.\n' + source.lines);
  assert.deepStrictEqual(S.provenance(undefined, undefined), { isEsri: false, lines: '' });
});

test('legenda: solo per le mappe degli indici, con le superfici e ciò che è escluso', () => {
  const indices = { water: { appeared: { area_m2: 20000 }, receded: { area_m2: 0 } } };
  assert.deepStrictEqual(S.legend('water_change', indices).map((k) => k[1]), ['Comparsa 2 ha', 'Ritirata 0 m²', 'In entrambe le riprese', 'Escluso (nuvole, neve, senza dati)']);
  assert.deepStrictEqual(S.legend('overlay', indices), []);
  assert.deepStrictEqual(S.legend('burn_change', undefined), []);
});
