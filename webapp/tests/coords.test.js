// Riconoscimento delle coordinate (public/assets/js/coords.js).
// Uso: node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const C = require('../public/assets/js/coords.js');

const near = (actual, expected, tol, msg) => assert.ok(Math.abs(actual - expected) <= tol, `${msg}: ${actual} invece di ${expected}`);

function point(text, lat, lon, tol = 1e-4) {
  const r = C.parsePoint(text);
  assert.ok(r.ok, `${text}: ${r.error}`);
  near(r.lat, lat, tol, `${text} lat`);
  near(r.lon, lon, tol, `${text} lon`);
  return r;
}

test('gradi decimali, virgola decimale, emisferi e segni', () => {
  for (const t of ['37.4077, 14.9129', '37,4077, 14,9129', '37,4077 14,9129', '37.4077 14.9129', '37.4077;14.9129',
    '37,4077,14,9129', 'N37.4077 E14.9129', '37.4077N 14.9129E', '14.9129E 37.4077N', 'lat: 37.4077 lon: 14.9129']) {
    point(t, 37.4077, 14.9129);
  }
  point('-33.8688, 151.2093', -33.8688, 151.2093);
  point('33.8688S 151.2093E', -33.8688, 151.2093);
  point('40.4461 N, 79.9822 O', 40.4461, -79.9822);
});

test('gradi, primi, secondi e gradi con primi decimali', () => {
  for (const t of [`37°24'27.6"N 14°54'46.4"E`, 'N 37° 24′ 27.6″, E 14° 54′ 46.4″', '37 24 27.6 N 14 54 46.4 E', `37º24'27.6''N, 14º54'46.4''E`]) {
    point(t, 37.407667, 14.912889);
  }
  point(`37°24.46'N 14°54.7733'E`, 37.407667, 14.912889);
  point(`40°26'46"N 79°58'56"W`, 40.446111, -79.982222);
  assert.ok(!C.parsePoint(`37°75'N 14°54'E`).ok, 'primi oltre 60');
});

test('UTM e MGRS (punti di riferimento noti)', () => {
  // Washington Monument: 38.8895 N, 77.0352 W.
  const m = point('18SUJ2348306479', 38.8895, -77.0352, 2e-4);
  assert.strictEqual(m.format, 'MGRS');
  point('18S UJ 23483 06479', 38.8895, -77.0352, 2e-4);
  // Torre Eiffel: 48.8583 N, 2.2945 E, in MGRS e in UTM.
  point('31U DQ 48251 11932', 48.8583, 2.2945, 2e-4);
  point('31U 448252 5411933', 48.8583, 2.2945, 2e-4);
  // "S" come fascia 32–40° nord, non come emisfero sud.
  const s = point('33S 495000 4140000', 37.4068, 14.9435, 1e-3);
  assert.strictEqual(s.format, 'UTM');
  // Emisfero sud con la sola lettera S: Sydney.
  point('56S 334369 6250948', -33.8688, 151.2093, 1e-3);
  assert.ok(!C.parsePoint('61S 495000 4140000').ok, 'zona inesistente');
});

test('link delle mappe', () => {
  point('https://www.google.com/maps/place/X/@37.4011,14.9223,15z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d37.4077!4d14.9129', 37.4077, 14.9129);
  point('https://www.google.com/maps/@37.4011,14.9223,15z', 37.4011, 14.9223);
  point('https://maps.google.com/?q=37.4077,14.9129', 37.4077, 14.9129);
  point('https://www.openstreetmap.org/?mlat=37.4077&mlon=14.9129#map=15/37.40/14.91', 37.4077, 14.9129);
  point('https://www.openstreetmap.org/#map=15/37.4077/14.9129', 37.4077, 14.9129);
  point('geo:37.4077,14.9129', 37.4077, 14.9129);
  assert.ok(!C.parsePoint('https://example.com/nulla').ok);
});

test('ordine lon, lat quando i valori lo dicono; errori chiari', () => {
  const r = point('151.2093, -33.8688', -33.8688, 151.2093);
  assert.ok(r.note.includes('longitudine'));
  assert.match(C.parsePoint('37.4077').error, /seconda coordinata/);
  assert.match(C.parsePoint('95, 200').error, /fuori range/);
  assert.match(C.parsePoint('37.4N 14.9N').error, /due latitudini/);
});

test('campi singoli: valore, coppia come angolo, asse sbagliato', () => {
  assert.deepStrictEqual(C.parseAxis('14.9129', 'lon'), { ok: true, value: 14.9129 });
  near(C.parseAxis(`37°24'27.6"N`, 'lat').value, 37.407667, 1e-5, 'DMS');
  near(C.parseAxis('14,9129', 'lon').value, 14.9129, 1e-9, 'virgola');
  near(C.parseAxis('W 79.98', 'lon').value, -79.98, 1e-9, 'ovest');
  assert.match(C.parseAxis(`14°54'46"E`, 'lat').error, /longitudine/);
  assert.match(C.parseAxis('91', 'lat').error, /fuori range/);
  const p = C.parseAxis('37.4, 14.9', 'lat');
  assert.deepStrictEqual(p.point, { lat: 37.4, lon: 14.9 });
  assert.ok(C.parseAxis('33S VB 12345 67890', 'lon').point, 'MGRS in un campo');
});

test('MGRS dell\'emisfero sud vicino al salto dei 2000 km', () => {
  // Prima si accettava un quadrato vicino al polo: longitudini come -117232.
  point('33HVA9000003600', -36.11212, 14.88889, 1e-3);
  point('7KAA8090396155', -17.19722, -143.99982, 1e-3);
  point('32HQF7261984802', -35.34287, 11.99967, 1e-3);
  point('13FCA0124662757', -53.54640, -107.99999, 1e-3);
  point('23DNA6023618389', -71.92656, -43.26016, 1e-3);
  point('21FVC0025957679', -51.8228, -58.4472, 1e-3);
});

test('UTM: S come fascia o come emisfero', () => {
  // Mount Pleasant, Falkland: il testo è ambiguo, e lo si dice.
  const s = point('21S 400260 4257680', 38.46186, -58.14322, 1e-3);
  assert.match(s.note, /51\.82280° S.*21 SUD/);
  point('21 SUD 400260 4257680', -51.8228, -58.4472, 1e-3);
  point('UTM 21F 400260 4257680', -51.8228, -58.4472, 1e-3);
  assert.strictEqual(C.parsePoint('33S 495000 4140000').note, '', 'Sicilia: l\'altra lettura è mare aperto');
  // Gradi con l'emisfero, non una zona UTM.
  point('45 N 7 40', 45, 7 + 40 / 60);
  point('01 S 36 49', -1, 36 + 49 / 60);
});

test('gradi e primi con trattini o attaccati (NOTAM, carte)', () => {
  for (const t of ['37-24-28N 014-54-46E', '372428N 0145446E', '372428N0145446E']) point(t, 37.407778, 14.912778);
  point('37-24N, 014-54E', 37.4, 14.9);
  point('3724N 01455E', 37.4, 14.916667);
  near(C.parseAxis('37-24N', 'lat').value, 37.4, 1e-9, 'un campo');
  point('41 54 12 30', 41.9, 12.5);
  point('37.4 e 14.9', 37.4, 14.9);
  // Un trattino senza emisferi resta un segno.
  point('37.4077 -14.9129', 37.4077, -14.9129);
  point('-33.8688,151.2093', -33.8688, 151.2093);
});

test('link con la longitudine prima, e altri servizi', () => {
  point('https://yandex.com/maps/?ll=37.617700%2C55.755863&z=12', 55.755863, 37.6177);
  point('https://yandex.ru/maps/213/moscow/?ll=37.60,55.70&pt=37.6177,55.755863&z=12', 55.755863, 37.6177);
  point('https://livingatlas.arcgis.com/wayback/#active=1&mapCenter=14.9129%2C37.4077%2C15', 37.4077, 14.9129);
  point('https://browser.dataspace.copernicus.eu/?zoom=14&lat=37.4077&lng=14.9129&themeId=X', 37.4077, 14.9129);
  point('https://zoom.earth/#view=37.4077,14.9129,14z', 37.4077, 14.9129);
  point('http://wikimapia.org/#lang=en&lat=37.4077&lon=14.9129&z=14&m=w', 37.4077, 14.9129);
  point('https://maps.google.com/?ll=37.4077,14.9129', 37.4077, 14.9129);
  assert.match(C.parsePoint('https://maps.app.goo.gl/abcd').error, /abbreviato/);
});

test('area centrata in un punto', () => {
  const b = C.boxAround(37.4077, 14.9129, 1000, 2000);
  near((b[0] + b[2]) / 2, 14.9129, 1e-9, 'centro lon');
  near((b[1] + b[3]) / 2, 37.4077, 1e-9, 'centro lat');
  const size = C.boxSize(b);
  near(size.width, 1000, 2, 'larghezza');
  near(size.height, 2000, 1, 'altezza');
});
