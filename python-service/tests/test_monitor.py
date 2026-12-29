"""Onde corte, variazione degli indici, serie temporali, danni dal radar e quota
(senza rete: i servizi sono sostituiti, gli evalscript eseguiti in locale)."""
import json
import math
import subprocess
import sys
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest import mock

import cv2
import numpy as np
import rasterio
from rasterio.io import MemoryFile

from . import _env
from . import _evalscript
from app.core import index_change, quota, radar_damage, spectral, timeseries, worldcover
from app.core import sentinelhub_client as sh

RING = [[16.0, 41.0], [16.05, 41.0], [16.05, 41.03], [16.0, 41.03]]


def refl(**bands):
    return {k: np.array([[v]], np.float32) for k, v in bands.items()}


def swir(b12, b11, b8a, shape=(1, 1)):
    """Terna come nel file: canali BGR = B8A, B11, B12, a 8 bit."""
    img = np.zeros((*shape, 3), np.uint8)
    img[:] = [round(255 * v) for v in (b8a, b11, b12)]
    return img


class SwirTest(unittest.TestCase):
    def test_indici(self):
        self.assertAlmostEqual(float(spectral.nbr(swir(0.1, 0.2, 0.4))[0, 0]), 0.6, delta=0.02)
        self.assertAlmostEqual(float(spectral.nbr(swir(0.3, 0.3, 0.1))[0, 0]), -0.5, delta=0.02)
        self.assertAlmostEqual(float(spectral.ndmi(swir(0.1, 0.2, 0.4))[0, 0]), 1 / 3, delta=0.02)
        self.assertEqual(float(spectral.nbr(swir(0, 0, 0))[0, 0]), 0.0)

    def test_fuoco_certo_possibile_e_falso(self):
        img = swir(0.2, 0.25, 0.3, (9, 9))
        img[4, 4] = [51, 77, 204]    # B8A 0,2 B11 0,3 B12 0,8: certo
        img[4, 5] = [51, 140, 150]   # B11/B8A 2,7 ma B12/B11 1,07: vale perché accanto
        img[0, 0] = [51, 140, 150]   # lo stesso, lontano: no
        img[8, 8] = [240, 255, 255]  # tetto o nuvola saturi, lontani: no
        hot = spectral.hot_targets(img)
        self.assertEqual({tuple(map(int, p)) for p in np.argwhere(hot)}, {(4, 4), (4, 5)})
        groups = spectral.hot_groups(hot)
        self.assertEqual(len(groups), 1)
        self.assertEqual(groups[0]["pixels"], 2)
        self.assertAlmostEqual(groups[0]["fx"], 5.0 / 9, places=5)

    def test_saturazione_accanto_al_fuoco(self):
        img = swir(0.2, 0.25, 0.3, (5, 5))
        img[2, 2] = [51, 77, 204]
        img[2, 3] = [255, 255, 255]  # nel cuore dell'incendio saturano tutte: conta solo perché accanto
        self.assertEqual(int(spectral.hot_targets(img).sum()), 2)

    def test_acqua_non_colorata(self):
        out = spectral.colorize_nbr(swir(0.004, 0.004, 0.008, (2, 2)))
        self.assertEqual(tuple(int(v) for v in out[0, 0]), spectral.DARK_COLOR)


class IndexChangeTest(unittest.TestCase):
    def scene(self, green, red, nir, b8a, b12, n=20):
        tc = np.zeros((n, n, 3), np.uint8)
        tc[:] = [20, round(green * 2.5 * 255), round(red * 2.5 * 255)]
        nr = np.zeros((n, n, 3), np.uint8)
        nr[:] = [128, round(nir * 255), round(red * 255)]
        return {"tc": tc, "nir": nr, "swir": swir(b12, 0.2, b8a, (n, n)), "nir_gain": 1.0}

    def test_bosco_bruciato(self):
        a = self.scene(0.05, 0.03, 0.40, 0.40, 0.08)
        b = self.scene(0.05, 0.03, 0.40, 0.40, 0.08)
        burnt = self.scene(0.05, 0.06, 0.10, 0.10, 0.22)
        for k in ("tc", "nir", "swir"):
            b[k][:, :10] = burnt[k][:, :10]
        out = index_change.analyse(a, b, np.full((20, 20), 255, np.uint8), 100.0)
        burn = {c["key"]: c for c in out["stats"]["burn"]["classes"]}
        self.assertEqual(burn["high"]["area_m2"], 20000)  # 200 pixel da 100 m²
        self.assertEqual(burn["unburned"]["share"], 0.5)
        self.assertEqual(out["stats"]["vegetation"]["lost"]["area_m2"], 20000)
        self.assertEqual(out["stats"]["vegetation"]["grown"]["area_m2"], 0)
        self.assertEqual(set(out["maps"]), {"water_change", "vegetation_change", "burn_change"})
        # Al contrario è ricrescita, non un incendio.
        back = index_change.analyse(b, a, np.full((20, 20), 255, np.uint8), 100.0)["stats"]
        self.assertEqual(back["burn"]["burned"]["area_m2"], 0)
        self.assertEqual(back["vegetation"]["grown"]["area_m2"], 20000)

    def test_allagamento_e_nuvole(self):
        a = self.scene(0.08, 0.06, 0.30, 0.30, 0.15)
        b = self.scene(0.08, 0.06, 0.02, 0.02, 0.01)
        b["swir"][:, :, 1] = 3  # l'acqua a 1,6 µm è quasi nera
        valid = np.full((20, 20), 255, np.uint8)
        valid[:5] = 0
        out = index_change.analyse(a, b, valid, None)
        self.assertEqual(out["stats"]["water"]["appeared"], {"share": 1.0})
        # L'acqua ha un NBR qualunque: non deve risultare bruciata.
        self.assertEqual(out["stats"]["burn"]["burned"]["share"], 0.0)
        self.assertEqual(tuple(int(v) for v in out["maps"]["burn_change"][0, 0]), (70, 70, 70))

    def test_piazzale_chiaro_non_e_acqua(self):
        """Riflettanze vere di un piazzale di cemento: NDWI positivo, ma a 1,6 µm riflette."""
        soil = self.scene(0.08, 0.10, 0.25, 0.28, 0.25)
        concrete = self.scene(0.36, 0.34, 0.30, 0.32, 0.33)
        concrete["swir"][:, :, 1] = round(0.36 * 255)
        full = np.full((20, 20), 255, np.uint8)
        for a, b in ((soil, concrete), (concrete, soil), (concrete, concrete)):
            water = index_change.analyse(a, b, full, None)["stats"]["water"]
            self.assertEqual({v["share"] for v in water.values()}, {0.0})
        # Senza onde corte non si può distinguere: resta il solo NDWI.
        water = index_change.analyse(soil, {**concrete, "swir": None}, full, None)["stats"]["water"]
        self.assertEqual(water["after"]["share"], 1.0)

    def test_campo_diventato_piazzale(self):
        """Il cemento chiaro ha l'NDWI positivo dell'acqua: la vegetazione
        persa e la severità lo saltavano, proprio dove si costruisce."""
        field = self.scene(0.06, 0.04, 0.38, 0.40, 0.09)
        concrete = self.scene(0.36, 0.34, 0.30, 0.32, 0.33)
        concrete["swir"][:, :, 1] = round(0.36 * 255)
        out = index_change.analyse(field, concrete, np.full((20, 20), 255, np.uint8), None)["stats"]
        self.assertEqual(out["vegetation"]["lost"]["share"], 1.0)
        self.assertEqual(sum(c["share"] for c in out["burn"]["classes"]), 1.0)
        # L'acqua vera resta fuori da entrambe.
        water = self.scene(0.08, 0.06, 0.02, 0.02, 0.01)
        water["swir"][:, :, 1] = 3
        out = index_change.analyse(field, water, np.full((20, 20), 255, np.uint8), None)["stats"]
        self.assertEqual((out["water"]["appeared"]["share"], out["vegetation"]["lost"]["share"]), (1.0, 0.0))

    def test_neve_non_e_un_incendio(self):
        snow = self.scene(0.8 / 2.5, 0.32, 0.75, 0.75, 0.08)
        snow["tc"][:] = 255  # satura nel vero colore
        snow["swir"][:, :, 1] = round(0.1 * 255)
        soil = self.scene(0.10, 0.14, 0.20, 0.20, 0.28)
        for a, b in ((snow, soil), (soil, snow)):
            half = {**a, **{k: a[k].copy() for k in ("tc", "nir", "swir")}}
            for k in ("tc", "nir", "swir"):
                half[k][:, 10:] = soil[k][:, 10:]
            other = {**b, **{k: b[k].copy() for k in ("tc", "nir", "swir")}}
            for k in ("tc", "nir", "swir"):
                other[k][:, 10:] = soil[k][:, 10:]
            st = index_change.analyse(half, other, np.full((20, 20), 255, np.uint8), 100.0)["stats"]
            self.assertEqual(st["snow"], {"share": 0.5})
            self.assertEqual(st["burn"]["burned"]["share"], 0.0)
            self.assertEqual((st["vegetation"]["lost"]["share"], st["vegetation"]["grown"]["share"]), (0.0, 0.0))
        self.assertEqual(index_change.analyse(snow, soil, np.full((20, 20), 255, np.uint8), None), {"maps": {}, "stats": {"snow": {"share": 1.0}}})
        # Senza onde corte resta il bianco pieno; l'acqua non è neve.
        self.assertEqual(index_change.analyse({**snow, "swir": None}, {**soil, "swir": None}, np.full((20, 20), 255, np.uint8), None)["stats"], {"snow": {"share": 1.0}})
        water = self.scene(0.08, 0.06, 0.02, 0.02, 0.01)
        water["swir"][:, :, 1] = 1
        self.assertNotIn("snow", index_change.analyse(water, water, np.full((20, 20), 255, np.uint8), None)["stats"])

    def test_senza_onde_corte(self):
        a, b = self.scene(0.05, 0.03, 0.4, 0.4, 0.1), self.scene(0.05, 0.03, 0.4, 0.4, 0.1)
        b["swir"] = None
        out = index_change.analyse(a, b, np.full((20, 20), 255, np.uint8), 100.0)
        self.assertNotIn("burn", out["stats"])
        self.assertIn("vegetation", out["stats"])


@unittest.skipUnless(_evalscript.NODE, "serve node")
class EvalscriptTest(unittest.TestCase):
    """Gli script che girano da Copernicus, eseguiti qui."""

    S2 = dict(B03=0.05, B04=0.04, B08=0.4, B8A=0.4, B11=0.2, B12=0.1, dataMask=1)

    def test_onde_corte(self):
        out, info = _evalscript.run(sh._EVALSCRIPT_SWIR, [("2026-01-01T10:00:00Z", refl(B8A=0.4, B11=0.2, B12=0.1, dataMask=1))], 1, 1)
        self.assertEqual([round(float(v), 3) for v in out["default"][:, 0, 0]], [0.1, 0.2, 0.4, 1.0])
        self.assertEqual(info["outputs"], [{"id": "default", "bands": 4, "type": "AUTO"}])

    def test_decibel_a_16_bit(self):
        out, info = _evalscript.run(sh._EVALSCRIPT_S1_DB, [("2026-01-01T10:00:00Z", refl(VV=0.1, VH=0.01, dataMask=1))], 1, 1)
        self.assertEqual(info["sampleType"], "UINT16")
        db = [sh.S1_DB_MIN + float(v) * sh.S1_DB_STEP for v in out["default"][:, 0, 0]]
        self.assertAlmostEqual(db[0], -10, places=2)
        self.assertAlmostEqual(db[1], -20, places=2)
        empty, _ = _evalscript.run(sh._EVALSCRIPT_S1_DB, [("2026-01-01T10:00:00Z", refl(VV=0, VH=0, dataMask=1))], 1, 1)
        self.assertEqual(float(empty["default"].max()), 0)

    def test_mare_calmo_non_e_un_dato_mancante(self):
        """Copernicus toglie il rumore: la VH del mare calmo arriva a zero, con dataMask 1."""
        def dn(**bands):
            return _evalscript.run(sh._EVALSCRIPT_S1_DB, [("2026-01-01T10:00:00Z", refl(**bands))], 1, 1)[0]["default"][:, 0, 0].tolist()
        self.assertEqual(dn(VV=0.1, VH=0, dataMask=1), [40000, 1])
        self.assertEqual(dn(VV=0, VH=0.01, dataMask=1), [1, 32000])
        self.assertEqual(dn(VV=0.1, VH=0.01, dataMask=0), [0, 0])
        script = timeseries._EVALSCRIPT_S1_MEAN.replace("__WINDOW_MS__", "180000").replace("__PASSES__", "[]")
        ms = int(datetime(2026, 1, 1, 10, tzinfo=timezone.utc).timestamp() * 1000)
        script = script.replace("PASSES = []", f"PASSES = [{ms}]")
        out, _ = _evalscript.run(script, [("2026-01-01T10:00:00Z", refl(VV=0.1, VH=0, dataMask=1))], 1, 1)
        self.assertEqual((round(float(out["vv"][0, 0, 0]), 4), float(out["vh"][0, 0, 0]), float(out["dataMask"][0, 0, 0])), (0.1, 0, 1))

    def series(self, tiles):
        script = timeseries._EVALSCRIPT_S2_INDICES.replace("__WINDOW_MS__", "180000")
        got = {k: float(v[0, 0, 0]) for k, v in _evalscript.run(script, tiles, 1, 1)[0].items()}
        return {k: v if k in ("water", "dataMask") else v / timeseries.S2_SCALE - 1 for k, v in got.items()}

    def test_indici_e_nuvole(self):
        clear = self.series([("2026-01-01T10:00:00Z", refl(**self.S2, SCL=4))])
        self.assertAlmostEqual(clear["ndvi"], 0.8182, places=3)
        self.assertAlmostEqual(clear["nbr"], 0.6, places=3)
        self.assertAlmostEqual(clear["ndwi"], -0.7778, places=3)  # i negativi non si perdono
        self.assertEqual((clear["water"], clear["dataMask"]), (0, 1))
        for scl in (0, 1, 3, 8, 9, 10, 11):
            self.assertEqual(self.series([("2026-01-01T10:00:00Z", refl(**self.S2, SCL=scl))])["dataMask"], 0, scl)

    def test_acqua_vera_e_piazzale_chiaro(self):
        """Medie misurate da Copernicus su un lago, una laguna torbida e un piazzale di cemento."""
        def water(b03, b08, b11):
            return self.series([("2026-01-01T10:00:00Z", refl(**{**self.S2, "B03": b03, "B08": b08, "B11": b11}, SCL=4))])["water"]
        self.assertEqual(water(0.105, 0.028, 0.012), 1)
        self.assertEqual(water(0.074, 0.026, 0.008), 1)
        self.assertEqual(water(0.328, 0.303, 0.357), 0)
        self.assertEqual(water(0.05, 0.4, 0.05), 0)  # vegetazione

    def test_due_passaggi_nello_stesso_giorno(self):
        other = {**self.S2, "B08": 0.04, "SCL": 4}
        got = self.series([("2026-01-01T10:00:00Z", refl(**self.S2, SCL=4)), ("2026-01-01T09:50:00Z", refl(**other))])
        self.assertAlmostEqual(got["ndvi"], 0.8182, places=3)
        # L'ultimo passaggio non copre il pixel: non si prende quello dell'altro.
        got = self.series([("2026-01-01T10:00:00Z", refl(**{**self.S2, "dataMask": 0}, SCL=0)), ("2026-01-01T09:50:00Z", refl(**other))])
        self.assertEqual(got["dataMask"], 0)

    def test_radar_solo_la_sua_orbita(self):
        ms = int(datetime(2026, 1, 1, 5, 0, tzinfo=timezone.utc).timestamp() * 1000)
        script = timeseries._EVALSCRIPT_S1_MEAN.replace("__WINDOW_MS__", "180000").replace("__PASSES__", json.dumps([ms]))
        mine = ("2026-01-01T05:01:00Z", refl(VV=0.1, VH=0.02, dataMask=1))
        other = ("2026-01-01T17:00:00Z", refl(VV=0.9, VH=0.5, dataMask=1))
        out, _ = _evalscript.run(script, [other, mine], 1, 1)
        self.assertAlmostEqual(float(out["vv"][0, 0, 0]), 0.1, places=4)
        out, _ = _evalscript.run(script, [other], 1, 1)
        self.assertEqual(float(out["dataMask"][0, 0, 0]), 0)


def day(date, values, valid=100, samples=120):
    return {"interval": {"from": f"{date}T00:00:00Z"}, "outputs": {k: {"bands": {"B0": {"stats": {
        "mean": v, "sampleCount": samples, "noDataCount": samples - valid}}}} for k, v in values.items()}}


class SeriesTest(unittest.TestCase):
    # Come li manda il servizio: 0,5, −0,4, 0,1 e 0,3 (vedi S2_SCALE).
    OPT = {"ndvi": 15000, "ndwi": 6000, "ndmi": 11000, "nbr": 13000, "water": 0.25}

    def answer(self, *replies):
        calls = []

        def post(url, payload, timeout, what, units=0, **kw):
            calls.append(payload)
            return mock.Mock(json=lambda: {"data": replies[min(len(calls), len(replies)) - 1]})
        return calls, mock.patch.object(timeseries, "_post", post)

    def test_ottico(self):
        calls, patch = self.answer([day("2026-01-01", self.OPT), day("2026-01-03", {**self.OPT, "ndvi": "NaN"}), day("2026-01-06", self.OPT, valid=0)])
        with patch:
            pts = timeseries.sentinel2(RING, "2026-01-01", "2026-01-31")
        self.assertEqual([(p["date"], p["valid"], p["values"]["ndvi"]) for p in pts], [("2026-01-01", 100, 0.5)])
        self.assertEqual(pts[0]["values"], {"ndvi": 0.5, "ndwi": -0.4, "ndmi": 0.1, "nbr": 0.3, "water": 0.25})
        self.assertEqual(calls[0]["input"]["bounds"]["bbox"], [16.0, 41.0, 16.05, 41.03])
        self.assertNotIn("__", calls[0]["aggregation"]["evalscript"])

    def test_poligono(self):
        calls, patch = self.answer([])
        with patch:
            timeseries.sentinel2([[16.0, 41.0], [16.05, 41.0], [16.02, 41.03]], "2026-01-01", "2026-01-31")
        ring = calls[0]["input"]["bounds"]["geometry"]["coordinates"][0]
        self.assertEqual(ring[0], ring[-1])
        self.assertEqual(len(ring), 4)

    def test_radar_per_orbita(self):
        def p(date, hour, orbit, state):
            return {"date": date, "datetime": f"{date}T{hour}:00:00Z", "relative_orbit": orbit, "orbit_state": state}
        found = [p("2026-01-01", "05", 22, "descending"), p("2026-01-01", "17", 44, "ascending"), p("2026-01-13", "05", 22, "descending")]
        calls, patch = self.answer([day("2026-01-01", {"vv": 0.1, "vh": 0.01}), day("2026-01-05", {"vv": 0.5, "vh": 0.5}), day("2026-01-13", {"vv": 0.2, "vh": 0.02})],
                                   [day("2026-01-01", {"vv": 1.0, "vh": 0.1})])
        with patch:
            pts = timeseries.sentinel1(RING, "2026-01-01", "2026-01-31", search=lambda *a: {"passes": found})
        self.assertEqual([(x["orbit"], x["date"], x["values"]["vv"]) for x in pts],
                         [(22, "2026-01-01", -10.0), (22, "2026-01-13", -6.9897), (44, "2026-01-01", 0.0)])
        self.assertEqual([c["input"]["data"][0]["dataFilter"]["orbitDirection"] for c in calls], ["DESCENDING", "ASCENDING"])
        self.assertEqual(pts[0]["datetime"], "2026-01-01T05:00:00Z")

    def test_radar_sotto_il_rumore(self):
        found = [{"date": "2026-01-01", "datetime": "2026-01-01T05:00:00Z", "relative_orbit": 22, "orbit_state": "descending"}]
        _, patch = self.answer([day("2026-01-01", {"vv": 0.01, "vh": 0.0})])
        with patch:
            pts = timeseries.sentinel1(RING, "2026-01-01", "2026-01-31", search=lambda *a: {"passes": found})
        self.assertEqual(pts[0]["values"], {"vv": -20.0, "vh": -35.0})

    def test_giorni_non_calcolati(self):
        bad = {"interval": {"from": "2026-01-03T00:00:00Z", "to": "2026-01-04T00:00:00Z"}, "error": {"type": "TIMEOUT"}}
        good = [day(f"2026-01-{d:02d}", self.OPT) for d in (1, 5, 7)]
        # Si richiede il solo giorno mancante.
        calls, patch = self.answer([good[0], bad, *good[1:]], [day("2026-01-03", self.OPT)])
        with patch:
            pts = timeseries.sentinel2(RING, "2026-01-01", "2026-01-31")
        self.assertEqual([p["date"][-2:] for p in pts], ["01", "03", "05", "07"])
        self.assertEqual(calls[1]["aggregation"]["timeRange"], {"from": "2026-01-03T00:00:00Z", "to": "2026-01-03T23:59:59Z"})
        # Uno solo che non viene mai: si va avanti senza. Troppi: è un errore.
        calls, patch = self.answer([*good, bad], [bad])
        with patch, self.assertLogs(timeseries.logger, "WARNING"):
            self.assertEqual(len(timeseries.sentinel2(RING, "2026-01-01", "2026-01-31")), 3)
        calls, patch = self.answer([*good, bad, bad], [bad])
        with patch, self.assertRaises(sh.SentinelHubError):
            timeseries.sentinel2(RING, "2026-01-01", "2026-01-31")
        with mock.patch.object(timeseries, "_post", lambda *a, **k: mock.Mock(json=lambda: {"status": "FAILED"})), self.assertRaises(sh.SentinelHubError):
            timeseries.sentinel2(RING, "2026-01-01", "2026-01-31")

    def test_griglia_e_costo(self):
        self.assertAlmostEqual(timeseries.grid([[10, 40], [10.01, 40], [10.01, 40.01], [10, 40.01]])["res_m"], 20)
        big = timeseries.grid([[10, 40], [11, 40], [11, 41], [10, 41]])
        self.assertLessEqual(big["width"] * big["height"], 1.02 * timeseries.MAX_PIXELS)
        # Il costo non cresce più con l'area: tre anni di ottico, una cinquantina di unità.
        for ring in (RING, [[10, 40], [11, 40], [11, 41], [10, 41]]):
            e = timeseries.estimate(ring, "2023-01-01", "2025-12-31", ["s2"])
            self.assertTrue(30 < e["units"] < 60, e)

    def test_costo_radar_misurato(self):
        # Costi dichiarati dal servizio il 24/12/2026 per due orbite di quest'area.
        ring = [[-118.590, 34.080], [-118.575, 34.080], [-118.575, 34.090], [-118.590, 34.090]]
        self.assertAlmostEqual(timeseries.s1_units(ring, 10), 0.4381, delta=0.01)
        self.assertAlmostEqual(timeseries.s1_units(ring, 11), 0.4824, delta=0.01)


class CatalogTest(unittest.TestCase):
    """Ricerca dei passaggi per intero, con le risposte del servizio sostituite."""
    BBOX = [16.0, 41.0, 16.05, 41.03]

    def search(self, stats):
        """Tre passaggi, due nello stesso giorno (orbite adiacenti)."""
        def product(when, orbit, cloud):
            return {"id": f"S2B_MSIL2A_X_N0512_R{orbit:03d}_T32TPN_X",
                    "properties": {"datetime": when, "platform": "sentinel-2b", "eo:cloud_cover": cloud}}

        sent = []

        def post(url, payload, timeout, what, units=0.01, **_):
            sent.append((url, payload, units))
            if "catalog" in url:
                return mock.Mock(json=lambda: {"features": [
                    product("2026-12-20T10:10:00Z", 22, 80.0), product("2026-12-18T10:20:00Z", 65, 10.0),
                    product("2026-12-18T10:00:00Z", 122, 30.0)], "context": {}})
            return stats(payload)

        with mock.patch.object(sh, "_post", side_effect=post):
            return sh.search_sentinel2(self.BBOX, "2026-12-01", "2026-12-24"), sent

    @staticmethod
    def day(date, cloud, nodata=0):
        return {"interval": {"from": f"{date}T00:00:00Z"},
                "outputs": {"cloud": {"bands": {"B0": {"stats": {"mean": cloud, "sampleCount": 100, "noDataCount": nodata}}}}}}

    def test_nuvole_sull_area(self):
        def stats(payload):
            first = payload["aggregation"]["timeRange"]["from"].startswith("2026-12-18")
            data = [self.day("2026-12-18", 0.5, 40)] if first else [self.day("2026-12-20", 0.02), self.day("2026-12-18", 0.9)]
            return mock.Mock(json=lambda: {"data": data})

        found, sent = self.search(stats)
        self.assertIsNone(found["stats_error"])
        self.assertEqual([(p["date"], p["relative_orbit"], p["aoi_cloud"], p["aoi_coverage"]) for p in found["passes"]],
                         [("2026-12-20", 22, 0.02, 1.0), ("2026-12-18", 65, 0.9, 1.0), ("2026-12-18", 122, 0.5, 0.6)])
        asked = [(p, u) for url, p, u in sent if "statistics" in url]
        self.assertEqual(len(asked), 2)
        for payload, units in asked:
            self.assertAlmostEqual(payload["aggregation"]["resy"] * 111_320, 20, delta=0.01)
            self.assertTrue(0 < units < 1)

    def test_senza_statistiche_restano_i_passaggi(self):
        def stats(_payload):
            raise sh.SentinelHubError("Statistical API non disponibile")

        found, _ = self.search(stats)
        self.assertIn("non disponibile", found["stats_error"])
        self.assertEqual([p["scene_cloud"] for p in found["passes"]], [0.8, 0.1, 0.3])
        self.assertEqual({p["aoi_cloud"] for p in found["passes"]}, {None})


class PostTest(unittest.TestCase):
    """Attese fra i tentativi quando il servizio risponde "troppe richieste"."""

    def post(self, replies, **kw):
        clock = [1000.0]
        slept, tokens = [], []

        def sleep(s):
            slept.append(round(s, 1))
            clock[0] += s

        def request(url, json, headers, timeout):
            tokens.append((headers["Authorization"], timeout[1]))
            code, after = replies[min(len(tokens), len(replies)) - 1]
            return mock.Mock(status_code=code, text="", headers={"Retry-After": after} if after else {})
        with mock.patch.object(sh.time, "sleep", sleep), mock.patch.object(sh.time, "monotonic", lambda: clock[0]), \
                mock.patch.object(sh.requests, "post", request), mock.patch.object(sh, "_get_token", lambda: f"t{len(tokens)}"), \
                mock.patch.object(sh.quota, "add", lambda *a: None):
            try:
                sh._post("http://prova", {}, (10, 70), "Prova", **kw)
                error = None
            except sh.SentinelHubError as e:
                error = str(e)
        return slept, tokens, error

    def test_attesa_in_millisecondi_e_token_nuovo(self):
        slept, tokens, error = self.post([(429, "3398"), (429, "500"), (200, None)], max_wait=60, attempts=6)
        self.assertEqual((slept, error), ([3.4, 3.0], None))
        self.assertEqual([t[0] for t in tokens], ["Bearer t0", "Bearer t1", "Bearer t2"])

    def test_non_si_aspetta_oltre_la_scadenza(self):
        slept, tokens, error = self.post([(429, "30000")], max_wait=60, attempts=6, deadline=1040.0)
        self.assertEqual(slept, [30.0])
        self.assertEqual(tokens[1][1], 10.0)  # la seconda richiesta ha solo il tempo che resta
        self.assertIn("429", error)
        self.assertIn("tempo esaurito", self.post([(200, None)], deadline=1001.0)[2])


def tiff(vv_db, vh_db):
    dn = np.stack([np.where(np.isfinite(x), np.round((np.nan_to_num(x) - sh.S1_DB_MIN) / sh.S1_DB_STEP), 0) for x in (vv_db, vh_db)]).astype(np.uint16)
    with MemoryFile() as mem:
        with mem.open(driver="GTiff", width=dn.shape[2], height=dn.shape[1], count=2, dtype="uint16") as dst:
            dst.write(dn)
        return mem.read()


def passes(orbit, dates, state="ascending"):
    return [{"date": d, "datetime": f"{d}T05:00:00Z", "relative_orbit": orbit, "orbit_state": state} for d in dates]


def spaced(year, months, n=2):
    return [f"{year}-{m:02d}-{d:02d}" for m in months for d in (3, 17)[:n]]


class DamageTest(unittest.TestCase):
    NOW = datetime(2024, 1, 1, tzinfo=timezone.utc)

    def search(self, *groups):
        everything = [p for g in groups for p in g]
        return lambda bbox, a, b: {"passes": [p for p in everything if a <= p["date"] <= b]}

    def test_piano(self):
        s = self.search(passes(14, spaced(2022, range(3, 13)) + ["2023-02-06", "2023-02-15", "2023-02-27"]),
                        passes(21, ["2022-05-01", "2022-06-01", "2023-02-10", "2023-02-20"], "descending"),
                        passes(94, spaced(2022, range(3, 13)) + ["2023-03-01"]))
        p = radar_damage.plan([36, 36, 36.1, 36.1], "2023-02-06", 100, 100, today=self.NOW, search=s)
        by = {o["relative_orbit"]: o for o in p["orbits"]}
        self.assertTrue(by[14]["usable"])
        self.assertEqual(by[14]["post"], ["2023-02-15T05:00:00Z", "2023-02-27T05:00:00Z"])  # il giorno stesso no
        self.assertFalse(by[21]["usable"])  # due soli prima
        self.assertFalse(by[94]["usable"])  # uno solo dopo
        self.assertEqual(p["passes"], 22)
        with self.assertRaises(radar_damage.DamageError):
            radar_damage.plan([36, 36, 36.1, 36.1], "2024-01-01", 100, 100, today=self.NOW, search=s)
        with self.assertRaises(radar_damage.DamageError):
            radar_damage.plan([36, 36, 36.1, 36.1], "ieri", 100, 100, today=self.NOW, search=s)

    def test_passaggi_ogni_sei_giorni(self):
        first = datetime(2022, 2, 7, tzinfo=timezone.utc)
        dates = [(first + timedelta(days=6 * i)).strftime("%Y-%m-%d") for i in range(100)]
        s = self.search(passes(14, dates))
        o = radar_damage.plan([36, 36, 36.1, 36.1], "2023-02-06", 100, 100, today=self.NOW, search=s)["orbits"][0]
        before = [d for d in dates if d < "2023-02-06"]
        self.assertEqual(len(o["pre"]), 32)
        # Il controllo copre lo stesso periodo del dopo, senza salti; si dirada solo il resto.
        self.assertEqual([d[:10] for d in o["pre"][-o["control"]:]], before[-o["control"]:])
        self.assertLessEqual(abs(o["control"] - len(o["post"])), 1)
        self.assertEqual(o["pre"][0][:10], before[0])
        # Sei mesi dopo: i passaggi scelti arrivano fino in fondo.
        o = radar_damage.plan([36, 36, 36.1, 36.1], "2023-02-06", 100, 100, post_months=6, today=self.NOW, search=s)["orbits"][0]
        self.assertEqual((len(o["post"]), o["control"]), (12, 12))
        self.assertGreater(o["post"][-1], "2023-07-28")

    BOX = [16.0, 41.0, 16.0072, 41.0054]

    def short_plan(self, orbits=((1, 4), (2, 0))):
        """Un anno di passaggi ogni 12 giorni e 30 giorni dopo l'evento: con
        questi inizi cadono due passaggi dopo, e tre nei 30 giorni prima."""
        groups = []
        for number, shift in orbits:
            first = datetime(2022, 1, 1, tzinfo=timezone.utc) + timedelta(days=shift)
            groups.append(passes(number, [(first + timedelta(days=12 * i)).strftime("%Y-%m-%d") for i in range(60)]))
        return radar_damage.plan(self.BOX, "2023-02-06", 60, 60, post_months=1, today=self.NOW, search=self.search(*groups))

    def test_controllo_con_gli_stessi_passaggi_del_dopo(self):
        plans = [self.short_plan(((1, shift),))["orbits"][0] for shift in range(12)]
        self.assertEqual({len(o["post"]) for o in plans}, {2, 3})
        for o in plans:
            self.assertEqual(o["control"], len(o["post"]))
            # Gli ultimi prima dell'evento, e nessuno perso per strada.
            self.assertLess(o["pre"][-1][:10], "2023-02-06")
            self.assertGreaterEqual(len(o["pre"]), 30)

    def noise(self, seed=4):
        """Solo il rumore del radar, indipendente a ogni passaggio."""
        rng = np.random.default_rng(seed)
        return lambda bbox, when, w, h: np.stack([rng.gamma(5, m / 5, (h, w)) for m in (0.15, 0.03)]).astype(np.float32)

    def test_poco_dopo_l_evento_il_rumore_non_diventa_danno(self):
        # Con tre passaggi di controllo contro due la soglia proposta era la
        # più bassa, e un quinto della città risultava danneggiato.
        shifts = [s for s in range(12) if len(self.short_plan(((1, s),))["orbits"][0]["post"]) == 2]
        p = self.short_plan(((1, shifts[0]), (2, shifts[1]), (3, shifts[2])))
        s = radar_damage.run(self.BOX, p, 10, 10, use_mask=False, fetch=self.noise())["stats"]
        flagged = next(t["share"] for t in s["thresholds"] if t["threshold"] == s["suggested"])
        self.assertLess(flagged, 0.02)

    def test_avviso_con_pochi_passaggi_dopo(self):
        p = self.short_plan()
        self.assertIn("Pochi passaggi", p["post_note"])
        out = radar_damage.run(self.BOX, p, 10, 10, use_mask=False, fetch=self.noise())
        self.assertIn("Pochi passaggi", out["stats"]["post_note"])
        self.assertIsNone(radar_damage.post_note([4, 5]))

    def test_passaggio_dopo_non_letto(self):
        # Anche il controllo ne usa uno di meno: resta a parità di passaggi.
        p = radar_damage.plan(self.BOX, "2023-02-06", 60, 60, today=self.NOW, search=self.search(
            passes(1, [(datetime(2022, 1, 1) + timedelta(days=12 * i)).strftime("%Y-%m-%d") for i in range(60)])))
        orbit = p["orbits"][0]
        noise, lost = self.noise(), orbit["post"][1]
        sizes = []
        real = radar_damage.welch

        def spy(pre, post):
            sizes.append((int(pre.n.max()), int(post.n.max())))
            return real(pre, post)

        with mock.patch.object(radar_damage, "welch", spy):
            radar_damage.run(self.BOX, p, 10, 10, use_mask=False,
                             fetch=lambda b, d, w, h: radar_damage.DamageError("rete") if d == lost else noise(b, d, w, h))
        n = len(orbit["post"]) - 1
        self.assertEqual(sizes, [(len(orbit["pre"]), n), (len(orbit["pre"]) - n, n)])

    def test_date_impossibili(self):
        for event in ("0001-01-01", "2013-05-05"):
            with self.assertRaises(radar_damage.DamageError):
                radar_damage.plan([36, 36, 36.1, 36.1], event, 100, 100, today=self.NOW, search=self.search())

    def test_mesi(self):
        d = datetime(2024, 3, 31, tzinfo=timezone.utc)
        self.assertEqual(radar_damage._months(d, -1).date().isoformat(), "2024-02-29")
        self.assertEqual(radar_damage._months(d, -12).date().isoformat(), "2023-03-31")
        self.assertEqual(radar_damage._months(d, 9).date().isoformat(), "2024-12-31")

    def test_momenti_come_numpy(self):
        rng = np.random.default_rng(1)
        x = rng.normal(size=(12, 2, 5, 6))
        x[3, 0, 1, 1] = np.nan
        m = radar_damage.Moments((2, 5, 6))
        for a in x:
            m.add(a)
        np.testing.assert_allclose(m.mean, np.nanmean(x, axis=0))
        np.testing.assert_allclose(m.variance(), np.nanvar(x, axis=0))
        self.assertEqual(m.n[0, 1, 1], 11)

    def test_momenti_uniti(self):
        x = np.random.default_rng(2).normal(size=(9, 1, 3, 3))
        x[1, 0, 0, 0] = x[7, 0, 0, 0] = np.nan
        x[:4, 0, 2, 2] = np.nan  # un gruppo senza dati in quel punto
        a, b = radar_damage.Moments((1, 3, 3)), radar_damage.Moments((1, 3, 3))
        for i, v in enumerate(x):
            (a if i < 4 else b).add(v)
        m = a.plus(b)
        np.testing.assert_allclose(m.mean, np.nanmean(x, axis=0))
        np.testing.assert_allclose(m.variance(), np.nanvar(x, axis=0), atol=1e-12)

    def test_welch(self):
        pre, post = radar_damage.Moments((1, 1, 2)), radar_damage.Moments((1, 1, 2))
        for v in (1.0, 2.0, 3.0, 2.0):
            pre.add(np.array([[[v, v]]]))
        for v in (5.0, 6.0, 7.0):
            post.add(np.array([[[v, np.nan]]]))
        t, df = radar_damage.welch(pre, post)
        a, b = 0.5 / 4, (2 / 3) / 3
        self.assertAlmostEqual(float(t[0, 0, 0]), 4 / math.sqrt(a + b), places=6)
        self.assertAlmostEqual(float(df[0, 0, 0]), (a + b) ** 2 / (a * a / 3 + b * b / 2), places=6)
        self.assertTrue(np.isnan(t[0, 0, 1]))

    def test_combinazione_orbite(self):
        t1 = np.array([[[3.0, np.nan]], [[1.0, np.nan]]])
        t2 = np.array([[[4.0, 2.0]], [[1.0, 5.0]]])
        d1, d2 = np.array([[[9.0, 0.0]], [[4.0, 0.0]]]), np.array([[[16.0, 16.0]], [[1.0, 1.0]]])
        z = radar_damage.combine([(t1, d1), (t2, d2)])
        self.assertAlmostEqual(float(z[0, 0]), (3 * 3 + 4 * 4) / 5)  # pesi 3 e 4
        self.assertAlmostEqual(float(z[0, 1]), 5.0)  # una sola orbita, VH

    def test_lee(self):
        flat = np.full((7, 7), 0.2, np.float32)
        flat[0, 0] = np.nan
        out = radar_damage.lee(flat)
        self.assertTrue(np.isnan(out[0, 0]))
        np.testing.assert_allclose(out[1:, 1:], 0.2, rtol=1e-5)
        point = np.full((7, 7), 0.01, np.float32)
        point[3, 3] = 10.0
        self.assertGreater(radar_damage.lee(point)[3, 3], 7)  # un riflettore forte non si spiana

    def simulate(self, damaged, seed=3):
        """Città di 60×60 pixel, 20 passaggi prima e 4 dopo per due orbite: nel
        riquadro danneggiato il segnale cala di 4 dB."""
        rng = np.random.default_rng(seed)
        base = rng.normal(-8, 3, (60, 60))
        event = "2023-02-06"
        dates = spaced(2022, range(3, 13)), ["2023-02-10", "2023-02-22", "2023-03-06", "2023-03-18"]
        s = self.search(passes(14, dates[0] + dates[1]), passes(21, dates[0] + dates[1], "descending"))
        p = radar_damage.plan([36.0, 36.0, 36.0067, 36.0054], event, 60, 60, today=self.NOW, search=s)

        def fetch(bbox, when, w, h):
            vv = base + rng.normal(0, 1.2, base.shape)
            if damaged and when[:10] > event:
                vv[20:35, 20:35] -= 4
            return radar_damage.decode(tiff(vv, vv - 7))
        return p, fetch

    def test_danno_simulato(self):
        p, fetch = self.simulate(True)
        out = radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=fetch, built=lambda *a: np.ones((60, 60), np.float32))
        t = out["t"]
        self.assertGreater(float(t[24:31, 24:31].min()), 3.3)
        self.assertLess(float(np.median(t[:12, :12])), 2.0)
        th = {x["threshold"]: x for x in out["stats"]["thresholds"]}[3.3]
        self.assertTrue(10_000 < th["area_m2"] < 60_000, th["area_m2"])  # vero: 22.500 m²
        spot = th["spots"][0]
        self.assertAlmostEqual(spot["center"][0], 36.0 + 0.0067 * 27.5 / 60, delta=0.0003)
        self.assertAlmostEqual(spot["center"][1], 36.0054 * 1 - 0.0054 * 27.5 / 60, delta=0.0003)
        self.assertGreaterEqual(len(spot["polygon"]), 4)
        lon = [q[0] for q in spot["polygon"]]
        self.assertTrue(min(lon) < spot["center"][0] < max(lon))
        # Il controllo è tranquillo, e la soglia degli autori va bene.
        self.assertLess(float(np.median(out["control"])), 2.0)
        self.assertLess(th["control_share"], 0.05)
        self.assertEqual(out["stats"]["suggested"], 3.3)

    def test_senza_evento_quasi_niente(self):
        p, fetch = self.simulate(False)
        out = radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=fetch, built=lambda *a: np.ones((60, 60), np.float32))
        self.assertLess({x["threshold"]: x for x in out["stats"]["thresholds"]}[3.3]["share"], 0.03)

        def still(*a):  # identico a sé stesso: niente oltre nessuna soglia
            return radar_damage.decode(tiff(np.full((60, 60), -8.0) + (int(a[1][8:10]) % 3) * 0.2, np.full((60, 60), -15.0) + (int(a[1][8:10]) % 2) * 0.2))
        out = radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=still, built=lambda *a: np.ones((60, 60), np.float32))
        self.assertEqual([x["area_m2"] for x in out["stats"]["thresholds"] if x["threshold"] >= 3.3], [0, 0, 0])
        self.assertEqual(out["stats"]["suggested"], 3.3)

    def test_controllo_non_calcolabile(self):
        """Passaggi persi: "non si sa" non deve diventare "zero rumore"."""
        box, ones = [36.0, 36.0, 36.0067, 36.0054], lambda *a: np.ones((60, 60), np.float32)
        p, fetch = self.simulate(True)

        def holes(columns):
            early = {d for o in p["orbits"] for d in o["pre"][:-o["control"]]}

            def f(bbox, when, w, h):
                got = fetch(bbox, when, w, h)
                if when in early:
                    got[:, :, :columns] = np.nan
                return got
            return f
        self.assertIsNone(radar_damage.run(box, p, 10, 10, fetch=holes(45), built=ones)["control"])
        out = radar_damage.run(box, p, 10, 10, fetch=holes(15), built=ones)
        self.assertIsNotNone(out["control"])
        self.assertTrue(np.isnan(out["control"][:, :10]).all())

    def test_orbita_persa_e_tempo_scaduto(self):
        box, ones = [36.0, 36.0, 36.0067, 36.0054], lambda *a: np.ones((60, 60), np.float32)
        p, fetch = self.simulate(True)
        lost = set(p["orbits"][1]["post"][1:])
        seen = []

        def f(bbox, when, w, h):
            seen.append(when)
            return sh.SentinelHubError("giù") if when in lost and seen.count(when) == 2 else fetch(bbox, when, w, h)
        with mock.patch.object(radar_damage, "WORKERS", 1):
            out = radar_damage.run(box, p, 10, 10, fetch=f, built=ones)
        self.assertEqual([o["relative_orbit"] for o in out["stats"]["orbits"]], [14])
        self.assertEqual(out["stats"]["failed_passes"], 3)
        seen.clear()
        with self.assertRaisesRegex(radar_damage.DamageError, "troppo tempo"):
            radar_damage.run(box, p, 10, 10, fetch=f, built=ones, deadline=0.0)
        self.assertEqual(seen, [])

    def test_controllo_dove_cambiava_gia_prima(self):
        """Un cantiere cominciato prima dell'evento sta anche nel controllo; una
        città che cambia tutta (neve, pioggia) alza la soglia proposta."""
        box, ones = [36.0, 36.0, 36.0067, 36.0054], lambda *a: np.ones((60, 60), np.float32)
        p, plain = self.simulate(False)
        late = sorted(d for d in p["orbits"][0]["pre"])[-4][:10]

        def everywhere(bbox, when, w, h):
            power = plain(bbox, when, w, h)
            return power * (10 ** 0.25 if when[:10] >= late else 1)
        out = radar_damage.run(box, p, 10, 10, fetch=everywhere, built=ones)
        th = {x["threshold"]: x for x in out["stats"]["thresholds"]}
        self.assertGreater(th[3.3]["control_share"], 0.5)
        self.assertGreater(out["stats"]["suggested"], 3.3)

    def test_senza_passaggi_per_il_controllo(self):
        p, fetch = self.simulate(True)
        for o in p["orbits"]:
            o["pre"] = o["pre"][-5:]  # tolti i 4 del controllo ne resta uno
        out = radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=fetch, built=lambda *a: np.ones((60, 60), np.float32))
        self.assertIsNone(out["control"])
        self.assertIsNone(out["stats"]["thresholds"][0]["control_share"])
        self.assertEqual(out["stats"]["suggested"], 3.3)
        path = f"{_env.STORAGE}/livelli.png"
        radar_damage.write_levels(out["t"], None, path)
        img = cv2.imread(path)
        self.assertEqual(int(img[:, :, 1].max()), 0)
        np.testing.assert_array_equal(img[:, :, 2], radar_damage.to_levels(out["t"]))

    def test_solo_edificato_e_maschera_mancante(self):
        p, fetch = self.simulate(True)
        built = np.zeros((60, 60), np.float32)
        built[:, :30] = 1
        out = radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=fetch, built=lambda *a: built)
        self.assertTrue(np.isnan(out["t"][:, 30:]).all())
        self.assertEqual(out["stats"]["built_m2"], 180_000)
        self.assertEqual(radar_damage.to_levels(out["t"])[0, 40], 0)
        self.assertGreater(radar_damage.to_levels(out["t"])[0, 10], 0)

        def broken(*a):
            raise worldcover.WorldCoverError("Mappa non leggibile.")
        out = radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=fetch, built=broken)
        self.assertFalse(out["stats"]["masked"])
        self.assertIn("non leggibile", out["stats"]["mask_note"])
        with self.assertRaises(radar_damage.DamageError):
            radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=fetch, built=lambda *a: built * 0)

    def test_passaggi_persi(self):
        p, fetch = self.simulate(True)
        calls = []

        def flaky(every):
            def f(*a):
                calls.append(1)
                return sh.SentinelHubError("giù") if len(calls) % every == 0 else fetch(*a)
            return f
        ones = lambda *a: np.ones((60, 60), np.float32)  # noqa: E731
        out = radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=flaky(12), built=ones)
        self.assertEqual(out["stats"]["failed_passes"], 4)
        with self.assertRaises(radar_damage.DamageError):
            radar_damage.run([36.0, 36.0, 36.0067, 36.0054], p, 10, 10, fetch=flaky(3), built=ones)

    def test_geotiff(self):
        path = f"{_env.STORAGE}/t.tif"
        t = np.array([[1.5, np.nan], [4.0, 2.0]], np.float32)
        radar_damage.write_geotiff(t, t / 2, [36.0, 36.0, 36.2, 36.1], path)
        with rasterio.open(path) as src:
            self.assertEqual(src.crs.to_epsg(), 4326)
            np.testing.assert_allclose(src.bounds, (36.0, 36.0, 36.2, 36.1))
            np.testing.assert_array_equal(src.read(1), t)
            np.testing.assert_array_equal(src.read(2), t / 2)


class WorldCoverTest(unittest.TestCase):
    def test_nome_del_foglio(self):
        self.assertEqual(worldcover.tile_name(36.16, 36.2), "N36E036")
        self.assertEqual(worldcover.tile_name(-118.5, 34.0), "N33W120")
        self.assertEqual(worldcover.tile_name(-0.1, -0.1), "S03W003")

    def test_area_a_cavallo_di_due_fogli(self):
        parts = worldcover._tiles([38.9, 36.5, 39.1, 36.6])
        self.assertEqual([n for n, _ in parts], ["N36E036", "N36E039"])
        self.assertEqual(parts[1][1], [39, 36.5, 39.1, 36.6])

    def test_quota_di_edificato(self):
        path = f"{_env.STORAGE}/N36E036.tif"
        data = np.full((300, 300), 10, np.uint8)
        data[:, 150:] = 50
        with rasterio.open(path, "w", driver="GTiff", width=300, height=300, count=1, dtype="uint8", crs="EPSG:4326",
                           transform=rasterio.transform.from_bounds(36, 36, 39, 39, 300, 300)) as dst:
            dst.write(data, 1)
        f = worldcover.built_fraction([37.0, 37.0, 38.0, 38.0], 5, 5, url=f"{_env.STORAGE}/{{tile}}.tif")
        self.assertEqual([round(float(v), 2) for v in f[2]], [0, 0, 0.5, 1, 1])
        with self.assertRaises(worldcover.WorldCoverError):
            worldcover.built_fraction([1.0, 1.0, 1.1, 1.1], 5, 5, url=f"{_env.STORAGE}/{{tile}}.tif")


class QuotaTest(unittest.TestCase):
    def setUp(self):
        quota._FILE.unlink(missing_ok=True)

    def test_unita(self):
        self.assertEqual(quota.units(512, 512, 3), 1)
        self.assertEqual(quota.units(1024, 1024, 3), 4)
        self.assertAlmostEqual(quota.units(512, 512, 2, factor=2), 4 / 3)
        self.assertEqual(quota.units(1, 1, 1), 0.005)

    def test_conteggio(self):
        quota.add("1.5", 9)
        self.assertEqual((quota.usage()["units"], quota.usage()["estimated"]), (1.5, False))
        quota.add(None, 2)
        quota.add("boh", 0.25)
        u = quota.usage()
        self.assertEqual((u["units"], u["requests"], u["estimated"]), (3.75, 3, True))

    def test_file_rovinato(self):
        quota._FILE.parent.mkdir(parents=True, exist_ok=True)
        quota._FILE.write_text("{non json")
        with self.assertLogs(quota.logger, "WARNING"):
            quota.add("1", 1)
        self.assertEqual(quota.usage()["units"], 1)
        self.assertEqual(quota._FILE.with_suffix(".rovinato.json").read_text(), "{non json")
        month = quota.usage()["month"]
        quota._FILE.write_text(json.dumps({month: {"units": None, "requests": "x"}}))
        quota.add("2", 1)
        self.assertEqual((quota.usage()["units"], quota.usage()["requests"]), (2, 1))

    def test_due_processi(self):
        code = "import sys; sys.path.insert(0, '.'); from tests import _env; from pathlib import Path; from app.core import quota; quota._FILE = Path(sys.argv[1]); [quota.add('1', 1) for _ in range(40)]"
        run = [subprocess.Popen([sys.executable, "-W", "ignore", "-c", code, str(quota._FILE)], cwd=Path(__file__).parents[1]) for _ in range(2)]
        self.assertEqual([p.wait(60) for p in run], [0, 0])
        self.assertEqual(quota.usage()["requests"], 80)


if __name__ == "__main__":
    unittest.main()
