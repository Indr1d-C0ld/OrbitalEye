"""Fonti incrociate: passaggi dei satelliti, aerei, punti di calore, navi dal
radar, archivio storico e animazioni (senza rete: i servizi sono sostituiti)."""
import csv
import json
import math
import shutil
import tempfile
import time
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest import mock

import cv2
import numpy as np
import requests
from fastapi import HTTPException
from rasterio.io import MemoryFile
from rasterio.transform import from_bounds

from . import _env  # noqa: F401
from app.core import aircraft, animation, archive, hotspots, open_sources, orbits, radar_damage, ships
from app.routers import sources

UTC = timezone.utc
# Elementi pubblici del 23 e 24 dicembre 2026 (CelesTrak).
ELEMENTS = """OBJECT_NAME,OBJECT_ID,EPOCH,MEAN_MOTION,ECCENTRICITY,INCLINATION,RA_OF_ASC_NODE,ARG_OF_PERICENTER,MEAN_ANOMALY,EPHEMERIS_TYPE,CLASSIFICATION_TYPE,NORAD_CAT_ID,ELEMENT_SET_NO,REV_AT_EPOCH,BSTAR,MEAN_MOTION_DOT,MEAN_MOTION_DDOT
LANDSAT 8,2013-008A,2026-12-23T21:31:10.096032,14.57113095,.00011824,98.2102,65.5565,95.0561,265.0772,0,U,39084,999,72552,.41486166E-4,.142E-5,0
WORLDVIEW-3 (WV-3),2014-048A,2026-12-23T21:38:07.434816,14.84963621,.00013413,97.8581,70.0107,78.9907,281.1459,0,U,40115,999,67006,.36231474E-4,.255E-5,0
SENTINEL-2A,2015-028A,2026-12-23T22:26:04.092576,14.30818984,.0001195,98.5637,69.9972,88.1920,271.9400,0,U,40697,999,60086,-.39975008E-4,-.148E-5,0
SENTINEL-1C,2024-235A,2026-12-24T00:09:55.143936,14.59199674,.00012411,98.1823,2.5976,90.3091,269.8251,0,U,62261,999,10909,.1743865E-5,-.38E-6,0"""
ROME = (12.5, 41.9)


class Response:
    def __init__(self, status=200, body=b"", headers=None):
        self.status_code, self.body, self.headers = status, body, headers or {}
        self.text = body.decode()

    def __enter__(self):
        return self

    def __exit__(self, *_):
        pass

    def iter_content(self, _):
        yield self.body


class SourceCacheTest(unittest.TestCase):
    def setUp(self):
        self.dir = Path(tempfile.mkdtemp(prefix="orbitaleye-src-"))
        self.addCleanup(shutil.rmtree, self.dir, True)
        p = mock.patch.object(open_sources, "CACHE", self.dir)
        p.start()
        self.addCleanup(p.stop)

    def get(self, answers, **kw):
        with mock.patch.object(open_sources.requests, "get", side_effect=answers) as g:
            try:
                return open_sources.fetch("prova", "https://esempio.test/a/CHIAVE", kw.pop("max_age", 60), what="Fonte", **kw), g.call_count
            except open_sources.SourceError as e:
                return e, g.call_count

    def test_si_legge_una_volta_sola(self):
        (path, age), n = self.get([Response(body=b"uno")])
        self.assertEqual((path.read_bytes(), age, n), (b"uno", 0.0, 1))
        (path, _), n = self.get([Response(body=b"due")])
        self.assertEqual((path.read_bytes(), n), (b"uno", 0))
        (path, _), n = self.get([Response(body=b"due")], max_age=-1)
        self.assertEqual((path.read_bytes(), n), (b"due", 1))

    def test_dopo_un_rifiuto_non_si_insiste(self):
        e, n = self.get([Response(403)])
        self.assertIsInstance(e, open_sources.SourceBlocked)
        self.assertIn("403", str(e))
        e, n = self.get([Response(body=b"ora va")])
        self.assertEqual(n, 0)  # in pausa: il servizio non viene chiamato
        self.assertIn("Si riprova fra", str(e))
        states = list(self.dir.glob("*.pause"))
        self.assertEqual(len(states), 2)  # questa pagina, e tutto il servizio
        for state in states:
            self.assertGreater(json.loads(state.read_text())["until"] - time.time(), 7000)
        # Un'altra pagina dello stesso servizio aspetta anche lei; un altro servizio no.
        with mock.patch.object(open_sources.requests, "get", return_value=Response(body=b"x")) as g:
            with self.assertRaises(open_sources.SourceBlocked):
                open_sources.fetch("altra", "https://esempio.test/b", 60, what="Fonte")
            open_sources.fetch("altrove", "https://altro.test/b", 60, what="Fonte")
            self.assertEqual(g.call_count, 1)
        for state in states:
            state.write_text(json.dumps({"until": time.time() - 1}))
        (path, _), n = self.get([Response(body=b"ora va")])
        self.assertEqual((path.read_bytes(), n), (b"ora va", 1))
        self.assertFalse(list(self.dir.glob("*.pause")))

    def test_pause(self):
        self.assertEqual(open_sources._pause(503, None), 900)
        self.assertEqual(open_sources._pause(404, None), 7200)
        self.assertEqual(open_sources._pause(429, "3600"), 3600)
        self.assertEqual(open_sources._pause(429, "domani"), 900)

    def test_copia_vecchia_se_il_servizio_non_risponde(self):
        self.get([Response(body=b"ieri")])
        (path, age), _ = self.get([requests.ConnectionError("https://esempio.test/a/CHIAVE")], max_age=-1, stale_s=3600)
        self.assertEqual(path.read_bytes(), b"ieri")
        e, _ = self.get([requests.ConnectionError("https://esempio.test/a/CHIAVE")], max_age=-1)
        self.assertNotIn("CHIAVE", str(e))
        self.assertFalse(list(self.dir.glob("*.tmp")))


    def test_risposta_buona_solo_in_apparenza(self):
        """Una pagina d'errore con il codice 200 non prende il posto della copia di prima."""
        family = next(f for f in orbits.FAMILIES if f["key"] == "s1")
        good = Response(body=ELEMENTS.encode())
        for bad in (b"<html>manutenzione</html>", b"No GP data found", ELEMENTS.splitlines()[0].encode()):
            shutil.rmtree(self.dir, True)
            with mock.patch.object(open_sources.requests, "get", side_effect=[good, Response(body=bad)]) as g, mock.patch.object(orbits, "MAX_AGE_S", -1):
                self.assertEqual(len(orbits._family_rows(family)), 1)
                self.assertEqual(len(orbits._family_rows(family)), 1)  # vale ancora la copia
                self.assertEqual(g.call_count, 2)
            shutil.rmtree(self.dir, True)
            with mock.patch.object(open_sources.requests, "get", return_value=Response(body=bad)):
                with self.assertRaisesRegex(open_sources.SourceError, "senza orbite"):
                    orbits._family_rows(family)
        with mock.patch.object(open_sources.requests, "get", return_value=Response(body=b"[]")):
            with self.assertRaisesRegex(open_sources.SourceError, "non valida"):
                aircraft.nearby([12.2, 41.7, 12.6, 41.95])
            with self.assertRaisesRegex(open_sources.SourceError, "non valida"):
                hotspots.recent([12, 41, 13, 42])


class OrbitTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.rows = {int(r["NORAD_CAT_ID"]): r for r in csv.DictReader(ELEMENTS.splitlines())}

    def run_passes(self, norad, start, days, place=ROME):
        family = next(f for f in orbits.FAMILIES if norad in f.get("ids", []))
        return orbits.satellite_passes(self.rows[norad], family, *place, start, start + timedelta(days=days))

    def test_passaggi_veri_su_roma(self):
        """Ore di ripresa registrate nel catalogo pubblico per il 22 dicembre 2026."""
        day = datetime(2026, 12, 20, tzinfo=UTC)
        s1 = self.run_passes(62261, day, 3)
        self.assertEqual([p["time"][:16] for p in s1], ["2026-12-21T05:19", "2026-12-22T17:05"])
        self.assertEqual([p["ascending"] for p in s1], [False, True])
        real = datetime(2026, 12, 21, 5, 19, 25, tzinfo=UTC)
        got = datetime.fromisoformat(s1[0]["time"].replace("Z", "+00:00"))
        self.assertLess(abs((got - real).total_seconds()), 20)
        self.assertEqual({p["certainty"] for p in s1}, {"likely"})
        s2 = self.run_passes(40697, day, 4)
        self.assertEqual([p["time"][:10] for p in s2], ["2026-12-22"])
        self.assertEqual(s2[0]["certainty"], "planned")

    def test_agile_solo_di_giorno_e_entro_l_inclinazione(self):
        got = self.run_passes(40115, datetime(2026, 12, 24, tzinfo=UTC), 9)
        self.assertTrue(got)
        for p in got:
            self.assertLessEqual(p["tilt"], 41)
            self.assertGreaterEqual(p["sun"], orbits.MIN_SUN_DEG)
            self.assertGreaterEqual(p["incidence"], p["tilt"])
            self.assertEqual(p["certainty"], "possible")

    def test_calcolo_veloce_vicino_a_quello_esatto(self):
        sat = orbits._satellite(self.rows[40697])
        t0 = datetime(2026, 12, 24, tzinfo=UTC)
        target = np.array([1.0, 0.0, 0.0])
        for h in (0, 50, 120, 239):
            t = t0 + timedelta(hours=h)
            exact = orbits.position(sat, t)
            fast = orbits._coarse(sat, np.array([sum(orbits._jd(t))]), target)[0]
            self.assertAlmostEqual(math.degrees(math.acos(fast)), math.degrees(math.acos(exact[0] / np.linalg.norm(exact))), delta=1.0)

    def test_sole(self):
        # Solstizio d'inverno, mezzogiorno solare a Greenwich, equatore: 90 - 23,4.
        self.assertAlmostEqual(orbits.sun_elevation(0, 0, datetime(2026, 12, 21, 11, 58, tzinfo=UTC)), 66.56, delta=0.1)
        self.assertLess(orbits.sun_elevation(12.5, 41.9, datetime(2026, 12, 21, 23, 0, tzinfo=UTC)), -60)

    def test_elementi_vecchi_scartati_e_fonte_guasta_dichiarata(self):
        rows = list(self.rows.values())

        def family_rows(family):
            if family["key"] == "s1":
                raise open_sources.SourceBlocked("Orbite: il servizio ha risposto 403.")
            return [r for r in rows if int(r["NORAD_CAT_ID"]) in family.get("ids", [])]
        with mock.patch.object(orbits, "_family_rows", family_rows):
            r = orbits.passes(*ROME, datetime(2026, 12, 24, tzinfo=UTC), 2, ["free"])
            self.assertEqual(r["satellites"], 2)
            self.assertIn("403", r["errors"][0])
            self.assertEqual(orbits.passes(*ROME, datetime(2027, 3, 1, tzinfo=UTC), 2, ["free"])["satellites"], 0)


class AircraftTest(unittest.TestCase):
    BOX = [12.2, 41.7, 12.6, 41.95]

    def test_al_servizio_non_arriva_l_area(self):
        lon, lat, nm = aircraft.query_circle(self.BOX)
        self.assertEqual((lon % 0.5, lat % 0.5), (0, 0))
        self.assertGreaterEqual(nm, 50)
        for x in (self.BOX[0], self.BOX[2]):
            for y in (self.BOX[1], self.BOX[3]):
                self.assertLess(aircraft.distance_km(lon, lat, x, y), nm * 1.852)
        with self.assertRaises(open_sources.SourceError):
            aircraft.query_circle([0, 0, 12, 8])

    def test_lettura(self):
        data = {"ac": [
            {"hex": "33FF01", "flight": "IAM1441 ", "r": "MM62", "t": "C30J", "alt_baro": "ground", "gs": 0, "dbFlags": 1, "lat": 41.8, "lon": 12.3},
            {"hex": "4ca85c", "alt_baro": 10000, "gs": 100, "track": 90.4, "lat": 41.9, "lon": 12.5, "seen_pos": 3.2},
            {"hex": "~abc12", "lat": 41.8, "lon": 12.3}, {"hex": "300002", "t": "GND", "lat": 41.8, "lon": 12.3}, {"hex": "300003", "category": "C2", "lat": 41.8, "lon": 12.3}, {"hex": "300000", "lat": 45.0, "lon": 9.0}, {"hex": "300001"},
            {"hex": "300002", "lat": "x", "lon": None}]}
        got = aircraft.parse(data, self.BOX)
        self.assertEqual([a["hex"] for a in got], ["33ff01", "4ca85c"])
        self.assertTrue(got[0]["military"] and got[0]["on_ground"])
        self.assertEqual((got[0]["callsign"], got[0]["altitude_m"]), ("IAM1441", None))
        self.assertEqual((got[1]["altitude_m"], got[1]["speed_kmh"], got[1]["track"], got[1]["military"]), (3048, 185, 90, False))


HEAD = "latitude,longitude,bright_ti4,scan,track,acq_date,acq_time,satellite,confidence,version,bright_ti5,frp,daynight\n"


class HotspotTest(unittest.TestCase):
    def test_regione(self):
        self.assertEqual(hotspots.regions([12, 41, 13, 42]), ["Europe"])
        self.assertEqual(hotspots.regions([36, 50, 37, 51]), ["Russia_Asia"])
        self.assertEqual(sorted(hotspots.regions([112, -13, 112.5, -9])), ["Australia_NewZealand", "SouthEast_Asia"])
        self.assertEqual(hotspots.regions([-170, -20, -169, -19]), [])

    def test_righe(self):
        text = HEAD + "38.79,15.21,330,0.4,0.6,2026-12-17,0013,1,n,2.0NRT,280,25.44,N\n" + \
            "38.79,15.21,330,0.4,0.6,2026-12-17,113,1,high,2.0NRT,280,1,D\nrotta,,,\n10,10,330,0.4,0.4,2026-12-17,1200,1,low,2.0NRT,280,1,D\n"
        got = hotspots._rows(text.splitlines(), [15, 38, 16, 39], "N20")
        self.assertEqual([h["time"] for h in got], ["2026-12-17T00:13:00Z", "2026-12-17T01:13:00Z"])
        self.assertEqual((got[0]["frp_mw"], got[0]["confidence"], got[0]["night"], got[0]["pixel_m"]), (25.4, "nominal", True, [400, 600]))
        with self.assertRaises(open_sources.SourceError):
            hotspots._rows(["<html>"], [0, 0, 1, 1], "N20")
        # Una colonna che cambia nome non deve diventare "nessun incendio"; l'ultima riga troncata si salta.
        with self.assertRaises(open_sources.SourceError):
            hotspots._rows(text.replace("frp", "power").splitlines(), [15, 38, 16, 39], "N20")
        self.assertEqual(len(hotspots._rows((text + "38.79,15.21,330,0.4,0.6,2026-12-17").splitlines(), [15, 38, 16, 39], "N20")), 2)

    def test_copia_vecchia_dichiarata(self):
        path = Path(tempfile.mkdtemp(prefix="orbitaleye-src-")) / "a.csv"
        self.addCleanup(shutil.rmtree, path.parent, True)
        path.write_text(HEAD)
        with mock.patch.object(open_sources, "fetch", return_value=(path, 3 * 3600.0)):
            self.assertIn("3 ore fa", hotspots.recent([12, 41, 13, 42])["errors"][0])
        with mock.patch.object(open_sources, "fetch", return_value=(path, 60.0)):
            self.assertEqual(hotspots.recent([12, 41, 13, 42])["errors"], [])

    def test_la_chiave_non_finisce_nei_messaggi(self):
        with mock.patch.object(hotspots.requests, "get", side_effect=requests.ConnectionError("…/CHIAVE123/…")):
            with self.assertRaises(open_sources.SourceError) as e:
                hotspots.history([15, 38, 16, 39], "2026-12-01", "2026-12-03", "CHIAVE123")
        self.assertNotIn("CHIAVE123", str(e.exception))

    def test_storico_a_blocchi_di_cinque_giorni(self):
        asked = []

        def get(url, **_):
            asked.append(url)
            body = HEAD + ("38.5,15.5,330,0.4,0.6,2026-11-02,0013,1,n,2.0NRT,280,5,N\n" if "NOAA20_NRT" in url and "/2026-11-01" in url else "")
            return Response(body=body.encode())
        with mock.patch.object(hotspots.requests, "get", get):
            r = hotspots.history([15, 38, 16, 39], "2026-11-01", "2026-11-07", "K")
        self.assertEqual(len(r["hotspots"]), 1)
        self.assertTrue(any(u.endswith("/5/2026-11-01") for u in asked) and any(u.endswith("/2/2026-11-06") for u in asked))
        with self.assertRaises(open_sources.SourceError):
            hotspots.history([15, 38, 16, 39], "2026-01-01", "2026-11-07", "K")

    def ask(self, reply, start="2026-10-01", end="2026-10-05"):
        with mock.patch.object(hotspots.requests, "get", side_effect=reply) as g:
            r = hotspots.history([15, 38, 16, 39], start, end, "K")
        return r, [c.args[0].split("/csv/K/")[1] for c in g.call_args_list]

    def test_storico_a_cavallo_fra_dati_rielaborati_e_recenti(self):
        rows = {"SP": "".join(f"38.5,15.5,330,0.4,0.6,2026-10-0{d},0013,1,n,2.0,280,5,N\n" for d in (1, 2, 3)),
                "NRT": "".join(f"38.501,15.5,330,0.4,0.6,2026-10-0{d},0013,1,n,2.0NRT,280,5,N\n" for d in (3, 4, 5))}
        spans = "data_id,min_date,max_date\n" + "".join(f"VIIRS_{s}_SP,2012-01-20,2026-10-03\nVIIRS_{s}_NRT,2026-10-03,2026-12-24\n" for s in ("NOAA20", "NOAA21", "SNPP"))

        def reply(url, **_):
            if "data_availability" in url:
                return Response(body=spans.encode())
            return Response(body=(HEAD + (rows[url.split("NOAA20_")[1].split("/")[0]] if "NOAA20_" in url else "")).encode())
        r, _ = self.ask(reply)
        self.assertEqual([(h["time"][8:10], h["lat"]) for h in r["hotspots"]], [("01", 38.5), ("02", 38.5), ("03", 38.5), ("04", 38.501), ("05", 38.501)])
        # Lontano dal confine si chiede solo la fonte che ha quei giorni.
        _, asked = self.ask(reply, "2026-09-01", "2026-09-05")
        self.assertEqual(sorted(a for a in asked if "VIIRS" in a), [f"VIIRS_{s}_SP/15,38,16,39/5/2026-09-01" for s in ("NOAA20", "NOAA21", "SNPP")])

    def test_storico_nessun_incendio_non_e_un_guasto(self):
        def reply(url, **_):
            return Response(body=HEAD.encode()) if "_SP" in url else Response(400, b"Invalid date")
        r, _ = self.ask(reply)
        self.assertEqual(r["hotspots"], [])
        self.assertIn("400", r["errors"][0])
        with mock.patch.object(hotspots, "BUDGET_S", -1), self.assertRaisesRegex(open_sources.SourceError, "0 parti su 3"):
            self.ask(reply)


def sea_scene(seed, targets, h=400, w=400):
    """Mare con rumore radar (gamma, 4,4 viste) e navi come rettangoli ruotati."""
    rng = np.random.default_rng(seed)
    vv = rng.gamma(4.4, 0.01 / 4.4, (h, w)).astype(np.float32)
    vh = rng.gamma(4.4, 0.0015 / 4.4, (h, w)).astype(np.float32)
    for x, y, length, width, angle in targets:
        box = cv2.boxPoints(((x, y), (length / 10, width / 10), angle)).round().astype(np.int32)
        m = cv2.fillPoly(np.zeros((h, w), np.uint8), [box], 1) > 0
        vv[m], vh[m] = 1.0, 0.1
    return np.stack([vv, vh])


class ShipTest(unittest.TestCase):
    SHIPS = [(100, 100, 200, 30, 0), (250, 120, 150, 30, 45), (300, 300, 60, 20, 90)]

    def test_trova_le_navi_e_non_le_onde(self):
        sea = np.ones((400, 400), bool)
        self.assertEqual(ships.detect(sea_scene(1, []), sea, 10, 10), [])
        got = sorted(ships.detect(sea_scene(2, self.SHIPS), sea, 10, 10), key=lambda s: s["x"])
        self.assertEqual(len(got), 3)
        for s, (x, y, length, _, _) in zip(got, self.SHIPS):
            self.assertLess(math.hypot(s["x"] - x, s["y"] - y), 1.5)
            self.assertAlmostEqual(s["length_m"], length, delta=45)
        # Angolo sullo schermo 0 = est-ovest: asse a 90 gradi dal nord.
        self.assertAlmostEqual(got[0]["axis_deg"], 90, delta=5)
        self.assertAlmostEqual(got[1]["axis_deg"], 135, delta=8)

    def test_mare_calmo_con_la_vh_a_zero(self):
        """Come arriva da Copernicus: tolto il rumore, gran parte della VH del mare è
        zero. Senza NOISE le increspature sembrano navi."""
        def scene(seed, targets):
            power = sea_scene(seed, targets)
            power[1] = np.maximum(power[1] - 0.002, 1e-6)
            return power
        sea = np.ones((400, 400), bool)
        self.assertGreater((scene(6, [])[1] <= 1e-6).mean(), 0.5)
        self.assertEqual([len(ships.detect(scene(s, []), sea, 10, 10)) for s in (6, 7, 9)], [0, 0, 0])
        self.assertEqual(len(ships.detect(scene(7, self.SHIPS), sea, 10, 10)), 3)

    def test_i_punti_scuri_arrivano_alla_ricerca(self):
        dn = np.full((2, 300, 300), 32000, np.uint16)
        dn[1, ::3, ::3] = 1   # misura sotto il rumore
        dn[:, :, :30] = 0     # fuori dal passaggio
        with MemoryFile() as m:
            with m.open(driver="GTiff", width=300, height=300, count=2, dtype="uint16", crs="EPSG:4326", transform=from_bounds(14, 36, 14.03, 36.03, 300, 300)) as f:
                f.write(dn)
            body = m.read()
        self.assertAlmostEqual(np.isnan(radar_damage.decode(body, dark=True)[0]).mean(), 0.1)
        self.assertGreater(np.isnan(radar_damage.decode(body)[0]).mean(), 0.19)
        asked = {}

        def run(bbox, plan, px, py, fetch):
            asked["power"] = fetch(bbox, "2026-01-01T05:00:00Z", 300, 300)
            raise ships.ShipError("basta così")
        req = sources.ShipsRequest(bbox=[14, 36, 14.03, 36.03], width=300, height=300, px_m=10, py_m=10)
        with mock.patch.object(sources, "_ship_plan", return_value={}), mock.patch.object(ships, "run", run), \
                mock.patch.object(radar_damage, "fetch_sentinel1_db", return_value=body), self.assertRaises(HTTPException):
            sources.ships_find(req)
        self.assertAlmostEqual(np.isnan(asked["power"][0]).mean(), 0.1)

    def test_la_terra_e_i_moli_non_contano(self):
        power = sea_scene(3, [(200, 200, 200, 30, 0)])
        sea = np.ones((400, 400), bool)
        sea[:, 205:] = False  # la costa taglia l'eco: è un molo, o una nave ormeggiata
        self.assertEqual(ships.detect(power, sea, 10, 10), [])

    def test_vicine_non_si_nascondono(self):
        got = ships.detect(sea_scene(4, [(100, 100, 200, 40, 0), (100, 120, 200, 40, 0), (100, 140, 60, 20, 0)]), np.ones((400, 400), bool), 10, 10)
        self.assertEqual(len(got), 3)

    def scan(self, images, water=None, bbox=(14.0, 36.0, 14.0445, 36.036)):
        plan = {"width": 400, "height": 400, "pass": {"datetime": "0"}, "earlier": [{"datetime": str(i)} for i in range(1, len(images))]}
        return ships.run(list(bbox), plan, 10, 10, lambda b, d, w, h: images[int(d)], water or (lambda b, w, h: np.ones((h, w), np.float32)))

    def test_punti_fissi(self):
        buoy = (300, 300, 60, 20, 90)
        r = self.scan([sea_scene(5, [(100, 100, 200, 30, 0), buoy]), sea_scene(6, [buoy]), sea_scene(7, [buoy]), RuntimeError("perso")])
        self.assertEqual((r["stats"]["moving"], r["stats"]["fixed"], r["stats"]["compared"]), (1, 1, 2))
        s = r["ships"][0]
        self.assertFalse(s["fixed"] or s["near_shore"])
        self.assertAlmostEqual(s["lon"], 14.0 + 0.0445 * 100.5 / 400, places=3)
        self.assertAlmostEqual(s["lat"], 36.036 - 0.036 * 100.5 / 400, places=3)
        img = ships.preview(r["power"], r["sea"])
        self.assertEqual(img.shape, (400, 400, 4))

    def test_boa_fuori_dai_passaggi_di_confronto(self):
        """Un'altra orbita può coprire solo metà dell'area: conta dove si vedeva."""
        buoy = (300, 300, 60, 20, 90)
        halves = [sea_scene(k, [buoy]) for k in (6, 7, 8)]
        halves[1][:, :, 200:] = halves[2][:, :, 200:] = np.nan
        r = self.scan([sea_scene(5, [(100, 100, 200, 30, 0), buoy]), *halves])
        self.assertEqual([(s["fixed"], s["seen_before"], s["looks"]) for s in r["ships"]], [(False, 0, 3), (True, 1, 1)])
        self.assertEqual(r["stats"]["unchecked"], 0)
        halves[0][:, :, 200:] = np.nan
        self.assertEqual(self.scan([sea_scene(5, [buoy]), *halves])["stats"]["unchecked"], 1)

    def test_un_passaggio_inutile_non_fa_pagare_gli_altri(self):
        paid = []
        plan = {"width": 400, "height": 400, "pass": {"datetime": "ora"}, "earlier": [{"datetime": "1"}, {"datetime": "2"}]}
        for bad in (np.full((2, 400, 400), np.nan, np.float32), RuntimeError("quota")):
            with self.assertRaises(ships.ShipError):
                ships.run([14.0, 36.0, 14.0445, 36.036], plan, 10, 10, lambda b, d, w, h: paid.append(d) or bad, lambda b, w, h: np.ones((h, w), np.float32))
        self.assertEqual(paid, ["ora", "ora"])

    def test_errori_chiari(self):
        with self.assertRaisesRegex(ships.ShipError, "abbastanza mare"):
            self.scan([sea_scene(8, [])], lambda b, w, h: np.zeros((h, w), np.float32))
        with self.assertRaisesRegex(ships.ShipError, "non scaricato"):
            self.scan([RuntimeError("quota")])
        empty = np.full((2, 400, 400), np.nan, np.float32)
        with self.assertRaisesRegex(ships.ShipError, "piccola parte"):
            self.scan([empty])

    def test_piano(self):
        def search(_b, _f, _t):
            return {"passes": [{"datetime": f"2026-12-{d}T05:19:25Z"} for d in ("22", "21", "16", "15", "10")]}
        p = ships.plan([0, 0, 1, 1], 512, 512, "2026-12-22T05:19:25Z", search)
        self.assertEqual(p["pass"]["datetime"][8:10], "22")
        # Il 21 è a un giorno esatto: una nave alla fonda sembrerebbe un punto fisso.
        self.assertEqual([e["datetime"][8:10] for e in p["earlier"]], ["16", "15", "10"])
        self.assertAlmostEqual(p["units"], 5.3, delta=0.1)
        with self.assertRaises(ships.ShipError):
            ships.plan([0, 0, 1, 1], 512, 512, "2026-12-20T05:19:25Z", search)
        with self.assertRaises(ships.ShipError):
            ships.plan([0, 0, 1, 1], 512, 512, None, lambda *_: {"passes": []})


def item(when, platform="landsat-5", cloud=5):
    return {"id": when, "properties": {"datetime": when + "T10:00:00Z", "platform": platform, "eo:cloud_cover": cloud}, "assets": {}}


class ArchiveTest(unittest.TestCase):
    def test_periodi(self):
        self.assertEqual(archive.periods("year", "2020-03-10", "2022-05-01"),
                         [["2020-03-10", "2020-12-31", "2020"], ["2021-01-01", "2021-12-31", "2021"], ["2022-01-01", "2022-05-01", "2022"]])
        self.assertEqual(archive.periods("year", "2020-01-01", "2021-12-31", [7, 6]), [["2020-06-01", "2020-07-31", "2020"], ["2021-06-01", "2021-07-31", "2021"]])
        self.assertEqual([p[2] for p in archive.periods("month", "2024-01-15", "2024-03-02")], ["2024-01", "2024-02", "2024-03"])
        self.assertEqual(archive.periods("month", "2024-02-01", "2024-02-28")[0][:2], ["2024-02-01", "2024-02-28"])
        # L'inverno comincia a dicembre dell'anno prima.
        self.assertEqual(archive.periods("year", "2020-01-01", "2021-12-31", [12, 1, 2]),
                         [["2020-01-01", "2020-02-29", "2019-20"], ["2020-12-01", "2021-02-28", "2020-21"], ["2021-12-01", "2021-12-31", "2021-22"]])
        self.assertEqual(archive.periods("year", "2020-01-01", "2020-12-31", list(range(1, 13))), [["2020-01-01", "2020-12-31", "2020"]])

    def test_solo_i_mesi_scelti(self):
        clear = np.zeros((4, 4), bool)
        items = [item("2020-07-10", cloud=1), item("2020-06-20", cloud=5), item("2020-09-02", cloud=9)]
        with mock.patch.object(archive, "_search", lambda *_: items), mock.patch.object(archive, "_look", lambda *_: (clear, clear)):
            self.assertEqual(archive.best_pass("landsat", [0, 0, 1, 1], "2020-06-01", "2020-09-30", [6, 9])["date"], "2020-06-20")

    def test_archivio_illeggibile_non_e_nuvoloso(self):
        items = [item("2020-07-10"), item("2020-06-20")]
        look = mock.Mock(side_effect=archive.rasterio.errors.RasterioIOError("503"))
        with mock.patch.object(archive, "_search", lambda *_: items), mock.patch.object(archive, "_look", look):
            with self.assertRaisesRegex(archive.ArchiveError, "non riuscita per 2 passaggi"):
                archive.best_pass("landsat", [0, 0, 1, 1], "2020-01-01", "2020-12-31")
            with self.assertRaisesRegex(archive.ArchiveError, "lettura non riuscita"):
                archive.frames("landsat", [0, 0, 1, 1], "year", "2020-01-01", "2020-12-31", 4, 4)
        with mock.patch.object(archive, "_search", lambda *_: []):
            self.assertIsNone(archive.best_pass("landsat", [0, 0, 1, 1], "2020-01-01", "2020-12-31"))

    def test_nuvole_tolte_dai_passaggi_uniti(self):
        """La nuvola del primo passaggio la copre il secondo, dove era sereno."""
        data = {"uno": 30000, "due": 10000}
        quality = {k: np.full((60, 60), 64, np.uint32) for k in data}
        quality["uno"][:10, :10] = 8

        def read(href, _c, _b, _w, _h, _r, dtype):
            name, band = href.split("/")
            return quality[name].astype(dtype) if band == "qa_pixel" else np.where(quality[name] == 8, 60000, data["uno"]).astype(dtype)
        group = {"merged": ["a", "b"], "items": [{"properties": {}, "assets": {b: {"href": f"{n}/{b}"} for b in ("red", "green", "blue", "qa_pixel")}} for n in data]}
        with mock.patch.object(archive, "_read", read):
            got = archive._image("landsat", group, [0, 0, 1, 1], 60, 60)
        np.testing.assert_allclose(got, 30000 * 2.75e-5 - 0.2, atol=1e-4)

    def test_passaggi_con_le_strisce_a_parte(self):
        items = [item("2005-06-01", "landsat-7", 1), item("2005-06-09", cloud=30), item("2005-06-09", cloud=10), item("2002-06-01", "landsat-7"), item("1980-01-01", "landsat-3")]
        self.assertEqual([(g["date"], len(g["items"]), g["cloud"]) for g in archive._passes(items, "landsat", [0, 0, 1, 1])], [("2002-06-01", 1, 5.0), ("2005-06-09", 2, 20.0)])
        self.assertEqual([g["date"] for g in archive._passes(items, "landsat", [0, 0, 1, 1], striped=True)], ["2005-06-01"])

    def test_unione_delle_strisce(self):
        a, b, none = np.zeros((10, 10), bool), np.zeros((10, 10), bool), np.zeros((10, 10), bool)
        a[::4] = True
        b[1::4] = True
        looks = {"2005-06-01": (a, none), "2005-07-03": (a, none), "2005-08-04": (b, none)}
        items = [item(d, "landsat-7", i) for i, d in enumerate(looks)]
        with mock.patch.object(archive, "_search", lambda *_: items), mock.patch.object(archive, "_look", lambda _s, g, _b: looks[g["date"]]):
            g = archive.best_pass("landsat", [0, 0, 1, 1], "2005-01-01", "2005-12-31")
        self.assertEqual(g["merged"], ["2005-06-01", "2005-08-04"])  # il secondo ha le stesse strisce del primo
        self.assertEqual(g["bad"], 0.0)
        # Con i vuoti non coperti da nessun passaggio, meglio saltare l'anno che mostrare le righe nere.
        with mock.patch.object(archive, "_search", lambda *_: items[:2]), mock.patch.object(archive, "_look", lambda _s, g, _b: looks[g["date"]]):
            self.assertIsNone(archive.best_pass("landsat", [0, 0, 1, 1], "2005-01-01", "2005-12-31", max_bad=0.5))

    def test_passaggi_che_sfiorano_l_area(self):
        def footprint(x0, x1):
            return {"type": "Polygon", "coordinates": [[[x0, -1], [x1, -1], [x1, 2], [x0, 2], [x0, -1]]]}
        box = [0, 0, 1, 1]
        self.assertAlmostEqual(archive._coverage([{"geometry": footprint(0.9, 3)}], box), 0.1, delta=0.03)
        self.assertEqual(archive._coverage([{"geometry": footprint(-1, 0.55)}, {"geometry": footprint(0.5, 3)}], box), 1.0)
        self.assertEqual(archive._coverage([{"geometry": footprint(0.9, 3)}, {}], box), 1.0)  # senza impronta si guarda dentro
        items = [{**item("2005-06-01", cloud=0), "geometry": footprint(0.9, 3)}, {**item("2005-06-09"), "geometry": footprint(-1, 3)}]
        self.assertEqual([g["date"] for g in archive._passes(items, "landsat", box)], ["2005-06-09"])

    def test_solo_scene_ben_posizionate(self):
        sent = []

        class Reply:
            status_code = 200

            @staticmethod
            def json():
                return {"features": []}
        with mock.patch.object(archive.requests, "post", lambda _u, json, **_: sent.append(json["query"]) or Reply):
            archive._search(archive.SOURCES["landsat"], [0, 0, 1, 1], "1993-01-01", "1993-12-31")
            archive._search(archive.SOURCES["sentinel2"], [0, 0, 1, 1], "2020-01-01", "2020-12-31")
        self.assertEqual(sent[0]["landsat:collection_category"], {"eq": "T1"})
        self.assertEqual(list(sent[1]), ["eo:cloud_cover"])

    def test_riempimento_con_la_stessa_luce(self):
        first = np.tile(np.linspace(0.1, 0.2, 100, dtype=np.float32), (100, 1))
        second = first + 0.05
        gap = first.copy()
        gap[::7] = np.nan
        np.testing.assert_allclose(archive._fill(gap, second), first, atol=1e-3)

    def test_riflettanza(self):
        self.assertAlmostEqual(float(archive._reflectance("landsat", {}, np.float32(10000))), 0.075, places=4)
        old, new = ({"properties": {"s2:processing_baseline": v}} for v in ("03.01", "05.10"))
        self.assertAlmostEqual(float(archive._reflectance("sentinel2", old, np.float32(2000))), 0.2, places=5)
        self.assertAlmostEqual(float(archive._reflectance("sentinel2", new, np.float32(2000))), 0.1, places=5)

    def test_qualita(self):
        empty, cloud = archive._classes("landsat", np.array([0, 1, 8, 16, 2, 21824], np.uint32))
        self.assertEqual((empty.tolist(), cloud.tolist()), ([True, True, False, False, False, False], [False, False, True, True, True, False]))

    def test_fotogrammi(self):
        def pick(_s, _b, start, *_):
            return None if start.startswith("1986") else {"date": start, "platform": "landsat-5", "bad": 0.0}
        level = iter([0.1, 0.3])

        def image(*_):
            return np.full((3, 4, 4), next(level), np.float32)
        r = archive.frames("landsat", [0, 0, 1, 1], "year", "1970-01-01", "1986-12-31", 4, 4, pick=pick, image=image)
        self.assertEqual(([f["label"] for f in r["frames"]], r["missing"]), (["1984", "1985"], ["1986"]))
        # Una sola scala: ciò che riflette di più resta più chiaro.
        self.assertLess(r["frames"][0]["image"][0, 0, 0], r["frames"][1]["image"][0, 0, 0])
        with self.assertRaisesRegex(archive.ArchiveError, "Troppe"):
            archive.frames("sentinel2", [0, 0, 1, 1], "month", "2016-01-01", "2026-01-01", 4, 4)
        with self.assertRaisesRegex(archive.ArchiveError, "dal 2016"):
            archive.frames("sentinel2", [0, 0, 1, 1], "year", "2010-01-01", "2012-01-01", 4, 4)
        with self.assertRaisesRegex(archive.ArchiveError, "ha risposto 500"):
            archive.frames("landsat", [0, 0, 1, 1], "year", "1990-01-01", "1991-01-01", 4, 4, pick=mock.Mock(side_effect=archive.ArchiveError("ha risposto 500")))


def ground(h=300, w=300, seed=0):
    rng = np.random.default_rng(seed)
    img = cv2.resize(rng.integers(0, 255, (h // 10, w // 10, 3), np.uint8), (w, h), interpolation=cv2.INTER_CUBIC)
    return cv2.GaussianBlur(img, (0, 0), 2)


class AnimationTest(unittest.TestCase):
    BOX = [10.0, 45.0, 10.01, 45.007]

    def affine(self, box):
        return [box[0], box[2] - box[0], 0, box[3], 0, -(box[3] - box[1])]

    def test_griglia_comune(self):
        img = ground()
        same, mask = animation.to_grid(img, self.affine(self.BOX), self.BOX, 300, 300)
        self.assertTrue(mask.all())
        np.testing.assert_allclose(same, img, atol=2)
        # Una ripresa che copre solo la metà ovest: a destra non ci sono dati.
        half = [10.0, 45.0, 10.005, 45.007]
        out, mask = animation.to_grid(img[:, :150], self.affine(half), self.BOX, 300, 300)
        self.assertTrue(mask[:, :148].all() and not mask[:, 152:].any())
        np.testing.assert_allclose(out[:, 5:145], img[:, 5:145], atol=2)

    def test_ripresa_ruotata(self):
        """Un punto cade dove dicono le coordinate, qualunque sia l'orientamento."""
        img = np.zeros((200, 200, 3), np.uint8)
        cv2.circle(img, (150, 50), 4, (255, 255, 255), -1)
        # x dell'immagine verso sud, y verso ovest: ruotata di 90 gradi.
        affine = [10.01, 0, -0.01, 45.007, -0.007, 0]
        out, _ = animation.to_grid(img, affine, self.BOX, 400, 400)
        y, x = np.unravel_index(int(out[:, :, 0].argmax()), out.shape[:2])
        self.assertLess(math.hypot(x - 300, y - 300), 8)

    def test_scarto_corretto(self):
        ref = ground(seed=3)
        moved = np.roll(ref, 3, axis=1)
        frames, masks = [moved.copy(), ref], [np.ones(ref.shape[:2], bool)] * 2
        self.assertEqual(animation.steady(frames, masks, 1), [True, True])
        before = float(np.abs(moved[20:-20, 20:-20].astype(int) - ref[20:-20, 20:-20]).mean())
        after = float(np.abs(frames[0][20:-20, 20:-20].astype(int) - ref[20:-20, 20:-20]).mean())
        self.assertLess(after, before / 4)
        other = [ground(seed=9), ref]
        self.assertEqual(animation.steady(other, [np.ones(ref.shape[:2], bool)] * 2, 1), [False, True])

    def test_composizione(self):
        img = np.full((40, 60, 3), 100, np.uint8)
        mask = np.ones((40, 60), bool)
        mask[:, 30:] = False
        strip = np.zeros((10, 60, 4), np.uint8)
        strip[:, :, 3] = 255
        out = animation.compose([img, img], [mask, mask], [strip, None], [0.0, 1.0])
        self.assertEqual(out[0][5, 5].tolist(), [100, 100, 100])
        self.assertEqual(out[0][5, 45].tolist(), list(animation.EMPTY))
        self.assertEqual(out[0][33, 5].tolist(), [0, 0, 0])
        self.assertEqual(out[0][39, 0].tolist(), list(animation.BAR))
        self.assertEqual(out[1][39, 59].tolist(), list(animation.BAR))

    def test_file(self):
        frames = [np.full((120, 160, 3), v, np.uint8) for v in (40, 120, 200)]
        folder = Path(tempfile.mkdtemp(prefix="orbitaleye-anim-"))
        self.addCleanup(shutil.rmtree, folder, True)
        animation.gif(frames, 0.5, folder / "a.gif")
        self.assertEqual((folder / "a.gif").read_bytes()[:6], b"GIF89a")
        with mock.patch.object(animation.shutil, "which", return_value=None):
            if hasattr(cv2, "imwriteanimation"):
                animation.gif(frames, 0.5, folder / "b.gif")
                self.assertGreater((folder / "b.gif").stat().st_size, 100)
        if shutil.which("ffmpeg"):
            animation.video(frames, 0.4, folder / "a.mp4")
            cap = cv2.VideoCapture(str(folder / "a.mp4"))
            n = int(cap.get(cv2.CAP_PROP_FRAME_COUNT))
            self.assertAlmostEqual(n, 40, delta=1)  # 10 + 10 + 20: l'ultima resta il doppio

    def test_ffmpeg_bloccato_si_chiude(self):
        folder = Path(tempfile.mkdtemp(prefix="orbitaleye-anim-"))
        self.addCleanup(shutil.rmtree, folder, True)
        fake = folder / "ffmpeg"
        frames = [np.zeros((400, 400, 3), np.uint8)] * 3
        for script, limit, message in (("sleep 60", 0.5, "in tempo"), ("head -c 200000 /dev/zero | tr '\\0' x >&2; exit 3", 20, "non è riuscito")):
            fake.write_text(f"#!/bin/sh\n{'exec ' if 'sleep' in script else ''}{script}\n")
            fake.chmod(0o755)
            begin = time.monotonic()
            with mock.patch.object(animation.shutil, "which", return_value=str(fake)), mock.patch.object(animation, "FFMPEG_S", limit):
                with self.assertRaisesRegex(animation.AnimationError, message):
                    animation.video(frames, 0.4, folder / "a.mp4")
            self.assertLess(time.monotonic() - begin, 15)

    def test_lati_pari(self):
        w, h = animation.output_size(self.BOX, 787, 779, 901)
        self.assertEqual((w % 2, h % 2), (0, 0))


if __name__ == "__main__":
    unittest.main()
