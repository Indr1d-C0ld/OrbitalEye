// Georeferenza nel browser (public/assets/js/geo-bar.js) e coordinate in uscita
// (coords.js). Uso: node --test webapp/tests/*.test.js
const test = require('node:test');
const assert = require('node:assert');
const G = require('../public/assets/js/geo-bar.js');
const C = require('../public/assets/js/coords.js');

const near = (actual, expected, tol, msg = '') => assert.ok(Math.abs(actual - expected) <= tol, `${msg}: ${actual} invece di ${expected}`);
// 0,02° × 0,01° con il nord in alto; e la stessa area ruotata.
const north = [14.90, 0.02, 0, 37.41, 0, -0.01];
function rotated(deg) {
  const k = Math.cos(37.405 * Math.PI / 180), t = deg * Math.PI / 180;
  const at = (fx, fy) => {
    const ex = (fx - 0.5) * 0.02 * k, ey = (fy - 0.5) * 0.01;
    return [14.91 + (ex * Math.cos(t) - ey * Math.sin(t)) / k, 37.405 - (ex * Math.sin(t) + ey * Math.cos(t))];
  };
  const [o, x, y] = [at(0, 0), at(1, 0), at(0, 1)];
  return [o[0], x[0] - o[0], y[0] - o[0], o[1], x[1] - o[1], y[1] - o[1]];
}

test('da frazioni a gradi e ritorno, anche ruotata', () => {
  for (const g of [north, rotated(30), rotated(-137)]) {
    for (const [fx, fy] of [[0, 0], [0.25, 0.8], [1, 1], [1.4, -0.3]]) {
      const [x, y] = G.toFrac(g, ...G.toLonLat(g, fx, fy));
      near(x, fx, 1e-9, 'x');
      near(y, fy, 1e-9, 'y');
    }
  }
});

test('B sopra A: lo stesso punto a terra cade nello stesso punto dello schermo', () => {
  const pairs = [[north, [14.905, 0.02, 0, 37.408, 0, -0.01]], [north, rotated(30)], [rotated(12), rotated(-60)], [rotated(45), [14.89, 0.05, 0, 37.42, 0, -0.03]]];
  for (const [a, b] of pairs) {
    const [m11, m12, m21, m22, tx, ty] = G.onto(a, b);
    for (const [bx, by] of [[0, 0], [1, 0], [0.3, 0.9]]) {
      const [ax, ay] = G.toFrac(a, ...G.toLonLat(b, bx, by));
      near(m11 * bx + m12 * by + tx, ax, 1e-9, 'x');
      near(m21 * bx + m22 * by + ty, ay, 1e-9, 'y');
    }
  }
});

test('sovrapposizione delle aree', () => {
  assert.strictEqual(G.overlap(north, north), 1);
  assert.strictEqual(G.overlap(north, [14.91, 0.02, 0, 37.41, 0, -0.01]), 0.5);
  assert.strictEqual(G.overlap(north, [20, 0.02, 0, 37.41, 0, -0.01]), 0);
});

test('punto dentro o fuori, con distanza e direzione dal bordo', () => {
  const c = G.locate(north, 14.91, 37.405);
  assert.ok(c.inside);
  near(c.fx, 0.5, 1e-9);
  const out = G.locate(north, 14.93, 37.405); // 0,01° a est del bordo ≈ 883 m
  assert.ok(!out.inside);
  assert.match(out.text, /88\d m a est/);
  assert.match(G.locate(north, 14.91, 38.41).text, /111 km a nord del/);
  assert.match(G.locate(north, 14.89, 37.39).text, /sud-ovest/);
});

test('UTM e MGRS in uscita: punti noti e ritorno', () => {
  // Valori di PROJ (EPSG:32618): 323486,7 4306483,0.
  assert.match(C.toMgrs(38.8895, -77.0352), /^18S UJ 23486 06483$/);
  const u = C.toUtm(0, 3);
  assert.strictEqual(u.zone, 31);
  near(u.easting, 500000, 1e-6);
  near(u.northing, 0, 1e-6);
  for (const [lat, lon] of [[37.4077, 14.9129], [-33.8688, 151.2093], [60.39, 5.32], [78.22, 15.65], [-0.0001, -179.99], [64.1, -21.9], [83.9, 40], [-79.9, 10], [8, 179.99]]) {
    const v = C.toUtm(lat, lon);
    const back = C.utmToLatLon(v.zone, v.north, v.easting, v.northing);
    near(back.lat, lat, 2e-7, `${lat},${lon} lat`);
    near((back.lon - lon + 540) % 360 - 180, 0, 5e-7, `${lat},${lon} lon`);
    const p = C.parsePoint(C.toMgrs(lat, lon));
    assert.ok(p.ok, `${C.toMgrs(lat, lon)}: ${p.error}`);
    near(p.lat, lat, 1.5e-5, 'MGRS lat');
    const back2 = C.parsePoint(C.display(lat, lon, 'utm'));
    assert.ok(back2.ok, `${C.display(lat, lon, 'utm')}: ${back2.error}`);
  }
  // Bergen (32V) e Longyearbyen (33X): zone allargate.
  assert.match(C.toMgrs(60.39, 5.32), /^32V/);
  assert.match(C.toMgrs(78.22, 15.65), /^33X/);
  assert.strictEqual(C.toUtm(85, 0), null);
  assert.strictEqual(C.display(-85, 0, 'mgrs'), 'fuori dalla griglia MGRS');
});

test('gradi, primi, secondi: mai 60 secondi, e si rileggono', () => {
  assert.strictEqual(C.toDms(37.407667, 14.912889), `37°24'27.6"N 14°54'46.4"E`);
  assert.strictEqual(C.toDms(36.9999999, -0.00001), `37°00'00.0"N 0°00'00.0"W`);
  for (const [lat, lon] of [[-33.8688, 151.2093], [0.5, -79.9822]]) {
    const p = C.parsePoint(C.toDms(lat, lon));
    assert.ok(p.ok);
    near(p.lat, lat, 2e-5);
    near(p.lon, lon, 2e-5);
  }
});
