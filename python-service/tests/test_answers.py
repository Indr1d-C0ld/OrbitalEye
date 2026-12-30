"""Che cosa risponde ogni operazione: una risposta vera di tutte, con la rete
sostituita, confrontata con il modello che l'operazione dichiara (_env.py lo fa
da sé a ogni chiamata, in tutte le prove). Qui si controlla anche il contrario:
che ogni campo dichiarato compaia davvero almeno una volta."""
import json
import re
import shutil
import tempfile
import unittest
from datetime import datetime, timedelta, timezone
from pathlib import Path
from unittest import mock

import cv2
import numpy as np
from pydantic import ValidationError

from . import _env
from . import test_compare, test_cross, test_geotiff, test_hull, test_monitor, test_ogc, test_silhouette, test_tiles
from app import answers, contract
from app.config import settings
from app.core import archive, open_sources, quota, radar_damage, timeseries, worldcover
from app.core import sentinelhub_client as sh
from app.core import esri_client, wayback_client
from app.routers import analysis, fetch, geo, monitor, sources

UTC = timezone.utc
BBOX = [16.0, 41.0, 16.05, 41.03]
AREA = {"bbox": BBOX}
DATES = {"date_from": "2026-12-01", "date_to": "2026-12-24"}


def png(h=64, w=64, ext=".png"):
    return cv2.imencode(ext, np.full((h, w, 3), 90, np.uint8))[1].tobytes()


def store(folder, **images):
    for name, img in images.items():
        cv2.imwrite(str(settings.storage_root / folder / f"{name}.png"), img)


def copernicus(url, payload, timeout, what, units=0.01, **_):
    """Il servizio Copernicus: catalogo con un passaggio ogni sei giorni, e immagini."""
    if "catalog" not in url:
        return mock.Mock(content=png())
    first, last = (datetime.fromisoformat(d.replace("Z", "+00:00")) for d in payload["datetime"].split("/"))
    day, feats = datetime(2022, 1, 1, 5, tzinfo=UTC), []
    while day <= last:
        if day >= first:
            feats.append({"id": "S2B_MSIL2A_X_N0512_R122_T33TXF_X", "properties": {
                "datetime": day.strftime("%Y-%m-%dT%H:%M:%SZ"), "platform": "sentinel-1c", "eo:cloud_cover": 12.5,
                "sar:instrument_mode": "IW", "sar:polarizations": ["VV", "VH"], "sat:orbit_state": "ascending", "sat:relative_orbit": 44}})
        day += timedelta(days=6)
    return mock.Mock(json=lambda: {"features": feats, "context": {}})


def clouds(url, payload, timeout, what, units=0.01, **kw):
    if "statistics" in url:
        return mock.Mock(json=lambda: {"data": []})
    return copernicus(url, payload, timeout, what, units, **kw)


def network(**kw):
    return mock.patch.object(sh, "_post", side_effect=kw.get("post", copernicus))


def radar(bbox, when, w, h, deadline=None):
    """Un passaggio radar: mare con una nave, diversa ogni volta per il rumore."""
    power = test_cross.sea_scene(int(re.sub(r"\D", "", when)[:8]) % 1000, [(w // 2, h // 2, 200, 30, 0)], h, w)
    return test_monitor.tiff(*(10 * np.log10(power)))


def source_file(text):
    path = Path(tempfile.mkdtemp(dir=settings.storage_root)) / "fonte"
    path.write_text(text)
    return mock.patch.object(open_sources, "fetch", return_value=(path, 60.0))


class Examples:
    """Per ogni operazione, le chiamate che insieme mostrano ogni suo campo."""

    def __init__(self, case):
        self.case = case

    # ---------- Immagini ----------

    def analysis_enhance(self):
        store("raw", ea=np.full((80, 80, 3), 90, np.uint8))
        yield analysis.enhance(analysis.EnhanceRequest(capture_path="raw/ea.png", steps=[{"filter": "clahe"}]))

    def analysis_compare(self):
        n = 400
        a = test_compare.scene(size=n)
        store("raw", ca=a, cb=test_compare.with_object(test_compare.noisy(a)))
        make = test_monitor.IndexChangeTest().scene
        wood, burnt = make(0.05, 0.03, 0.40, 0.40, 0.08, n), make(0.05, 0.06, 0.10, 0.10, 0.22, n)
        white = np.full((n, n, 3), 255, np.uint8)
        snow = {"tc": white, "nir": white, "swir": np.full((n, n, 3), (190, 25, 20), np.uint8)}
        # Una striscia innevata prima, metà bosco bruciata dopo.
        for name, side, columns in (("ca", snow, slice(0, 80)), ("cb", burnt, slice(n // 2, n))):
            for k in snow:
                img = wood[k].copy()
                img[:, columns] = side[k][:, columns]
                store("raw", **{f"{name}_{k}": img})
        clear = np.full((n, n, 4), (128, 90, 60, 255), np.uint8)
        store("raw", clear=clear)
        bands = {f"{k}_{side}_path": f"raw/c{side}_{k}.png" for side in "ab" for k in ("nir", "swir")}
        for scale in ({"mpp_x": 10, "mpp_y": 10}, {}):
            yield analysis.compare(analysis.CompareRequest(
                capture_a_path="raw/ca.png", capture_b_path="raw/cb.png", align=False, cloud_a_path="raw/clear.png", cloud_b_path="raw/clear.png",
                green_a_path="raw/ca_tc.png", green_b_path="raw/cb_tc.png", nir_a_gain=1, nir_b_gain=1, **bands, **scale))

    def analysis_register_manual(self):
        store("raw", ra=test_compare.scene(size=200))
        points = [{"ax": x, "ay": y, "bx": x, "by": y} for x, y in ((10, 10), (180, 20), (100, 170), (30, 150))]
        yield analysis.register_manual(analysis.RegisterManualRequest(capture_a_path="raw/ra.png", capture_b_path="raw/ra.png", control_points=points))

    def analysis_spectral_view(self):
        hot = test_monitor.swir(0.2, 0.25, 0.3, (40, 40))
        hot[20, 20] = [51, 77, 204]
        store("raw", st=np.full((40, 40, 3), 60, np.uint8), ss=hot)
        for mpp in (20, None):
            yield analysis.spectral_view(analysis.SpectralViewRequest(true_color_path="raw/st.png", swir_path="raw/ss.png", mode="fire", mpp=mpp))

    def analysis_detect(self):
        """Il modello è sostituito: dai riquadri in poi il codice è quello vero."""
        names = [n for n, _ in analysis.detectmod.CLASSES]
        sea, ship = test_hull.scene()
        plane = test_silhouette.SilhouetteTest.PLANES
        apron, planes = test_silhouette.scene(plane), [test_silhouette.detection(*p) for p in plane]
        for img, found, kind in ((sea, [ship], "ship"), (apron, planes, "plane")):
            rows = []
            for d in found:
                (cx, cy), (w, h), angle = cv2.minAreaRect(np.float32(d["polygon"]))
                rows.append([cx, cy, w, h, np.radians(angle), 0.9, names.index(kind), 0])
            store("raw", det=img)
            with mock.patch.object(analysis.detectmod, "_get_net"), \
                    mock.patch.object(analysis.detectmod, "_run_tiles", return_value=np.array(rows, np.float32)), \
                    mock.patch.object(analysis.embedmod, "available", return_value=True), \
                    mock.patch.object(analysis.embedmod, "embed_objects", return_value={0: ["AAAA"]}), \
                    mock.patch.object(analysis.typeclassmod, "classify_objects", return_value={0: [{"type": "C-130", "p": 0.8}]}):
                yield analysis.detect(analysis.DetectRequest(capture_path="raw/det.png", mpp_x=0.3, mpp_y=0.3))

    # ---------- Riprese ----------

    def fetch_sentinelhub(self):
        with network():
            yield fetch.fetch_sentinelhub(fetch.SentinelHubFetchRequest(**AREA, **DATES, width=64, height=64))

    def fetch_sentinel1(self):
        with network():
            yield fetch.fetch_s1(fetch.Sentinel1FetchRequest(**AREA, pass_datetime="2026-12-22T05:00:00Z", width=64, height=64))

    def fetch_esri(self):
        reply = mock.Mock(status_code=200, headers={"content-type": "image/jpeg"}, content=png(ext=".jpg"))
        with mock.patch.object(esri_client.requests, "get", return_value=reply):
            yield fetch.fetch_esri(fetch.EsriFetchRequest(**AREA, width=64, height=64))

    def fetch_wayback(self):
        with mock.patch.object(wayback_client, "_has_data", return_value=True), \
                mock.patch.object(wayback_client, "_fetch_tile", return_value=np.full((256, 256, 3), 90, np.uint8)):
            yield fetch.fetch_esri_wayback(fetch.WaybackFetchRequest(**AREA, release=1234, width=64, height=64))

    def fetch_tiles(self):
        server = test_tiles.FakeTileServer(lambda z, x, y: (200, test_tiles.colored(x, y)))
        self.case.addCleanup(server.close)
        with mock.patch.object(settings, "tiles_allow_private_hosts", True):
            for zoom in (15, None):
                yield fetch.fetch_tile_source(fetch.TilesFetchRequest(**AREA, template=server.template, zoom=zoom, max_zoom=15))

    def fetch_tiles_import(self):
        maker = test_tiles.ArchiveTest()
        maker.dir = settings.storage_root / "imports"
        maker.dir.mkdir(exist_ok=True)
        maker.mbtiles()
        yield fetch.import_tile_archive(fetch.TilesImportRequest(relative_path="imports/a.mbtiles"))

    def fetch_ogc_layers(self):
        text = test_ogc.WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits="")
        server = test_ogc.Server(lambda _path, q: (200, text) if q.get("SERVICE") == "WMS" else (400, "no"))
        self.case.addCleanup(server.close)
        with mock.patch.object(settings, "tiles_allow_private_hosts", True):
            yield fetch.ogc_layers(fetch.ServiceRequest(url=server.url))

    def fetch_usage(self):
        yield fetch.copernicus_usage()
        quota.add("1.5", 1)
        yield fetch.copernicus_usage()

    def fetch_catalog_sentinel2(self):
        with network(post=clouds):
            yield fetch.catalog_s2(fetch.CatalogRequest(**AREA, **DATES))

    def fetch_catalog_sentinel1(self):
        with network():
            yield fetch.catalog_s1(fetch.CatalogRequest(**AREA, **DATES))

    def geo_import(self):
        maker = test_geotiff.GeoTiffTest()
        maker.dir = settings.storage_root / "imports"
        maker.dir.mkdir(exist_ok=True)
        names = ["B02", "B03", "B04", "B08"]
        for tags in ({"PROCESSING_BASELINE": "05.10", "TIFFTAG_DATETIME": "2026:12:20 10:00:00"}, None):
            maker.bands_file("g.tif", lambda v: round(v * 10000) + 1000, names, tags=tags)
            yield geo.import_geotiff(geo.GeoTiffImportRequest(relative_path="imports/g.tif"))

    def geo_export(self):
        store("raw", ge=np.full((40, 40, 3), 60, np.uint8))
        yield geo.export_geotiff(geo.GeoTiffExportRequest(relative_path="raw/ge.png", affine=[0.05, 0, 16, 0, -0.03, 41.03]))

    # ---------- Sorveglianza ----------

    RING = [[16.0, 41.0], [16.01, 41.0], [16.01, 41.01], [16.0, 41.01]]

    def monitor_series_estimate(self):
        yield monitor.series_estimate(monitor.SeriesRequest(ring=self.RING, sensors=["s1", "s2"], **DATES))

    def monitor_series(self):
        s2 = test_monitor.day("2026-12-03", test_monitor.SeriesTest.OPT)
        s1 = test_monitor.day("2026-12-06", {"vv": 0.1, "vh": 0.01})

        def post(url, payload, *_, **__):
            optical = "sentinel-2" in json.dumps(payload["input"]["data"])
            return mock.Mock(json=lambda: {"data": [s2 if optical else s1]})
        with network(), mock.patch.object(timeseries, "_post", post):
            yield monitor.series(monitor.SeriesRequest(ring=self.RING, sensors=["s1", "s2"], **DATES))

    def damage(self):
        return monitor.DamageRequest(**AREA, event="2023-02-06", width=60, height=60, px_m=10, py_m=10, post_months=2)

    def monitor_damage_plan(self):
        with network():
            yield monitor.damage_plan(self.damage())

    def monitor_damage(self):
        rng = np.random.default_rng(4)

        def destroyed(bbox, when, w, h, deadline=None):
            level = np.full((h, w), 0.15)
            if when > "2023-02-06":
                level[20:40, 20:40] = 0.6
            return test_monitor.tiff(*(10 * np.log10(rng.gamma(5, level * k / 5)) for k in (1, 0.2)))
        with network(), mock.patch.object(radar_damage, "fetch_sentinel1_db", destroyed), \
                mock.patch.object(worldcover, "_fraction", return_value=np.ones((60, 60), np.float32)):
            yield monitor.damage(self.damage())

    # ---------- Fonti incrociate ----------

    def sources_passes(self):
        now = mock.Mock(now=lambda _tz: datetime(2026, 12, 24, tzinfo=UTC))
        with source_file(test_cross.ELEMENTS), mock.patch.object(sources, "datetime", now):
            yield sources.passes(sources.PassesRequest(lon=16, lat=41, days=5, groups=["free", "optical"]))

    def sources_aircraft(self):
        full = {"hex": "4ca85c", "flight": "ABC1", "r": "XX-ABC", "t": "C30J", "desc": "PROVA", "ownOp": "Prova", "squawk": "1000",
                "alt_baro": 10000, "gs": 100, "track": 90.4, "lat": 41.01, "lon": 16.01, "seen_pos": 3.2}
        with source_file(json.dumps({"ac": [full, {"hex": "4ca85d", "lat": 41.02, "lon": 16.02}]})):
            yield sources.aircraft_now(sources.Area(**AREA))

    def sources_hotspots(self):
        row = f"41.01,16.01,330,0.4,0.6,{datetime.now(UTC):%Y-%m-%d},0001,1,n,2.0NRT,280,25.44,N\n"
        with source_file(test_cross.HEAD + row):
            yield sources.hotspots_in(sources.HotspotsRequest(**AREA))

    def ships(self):
        return sources.ShipsRequest(bbox=[16.0, 41.0, 16.0478, 41.036], width=400, height=400, px_m=10, py_m=10)

    def sources_ships_plan(self):
        with network():
            yield sources.ships_plan(self.ships())

    def sources_ships(self):
        with network(), mock.patch.object(radar_damage, "fetch_sentinel1_db", radar), \
                mock.patch.object(worldcover, "_fraction", return_value=np.ones((400, 400), np.float32)):
            yield sources.ships_find(self.ships())

    def sources_archive(self):
        none = np.zeros((4, 4), bool)
        assets = {b: {"href": b} for b in ("red", "green", "blue", "qa_pixel")}
        items = [{**test_cross.item(day), "assets": assets} for day in ("2020-07-10", "2021-07-10")]

        def search(_source, _bbox, start, _end):
            return [i for i in items if i["id"][:4] == start[:4]]

        def read(href, _c, _b, w, h, _r, dtype):
            return np.full((h, w), 64 if href == "qa_pixel" else 10000, dtype)
        with mock.patch.object(archive, "_search", search), mock.patch.object(archive, "_look", return_value=(none, none)), \
                mock.patch.object(archive, "_read", read):
            yield sources.archive_frames(sources.ArchiveRequest(**AREA, source="landsat", date_from="2020-01-01", date_to="2022-12-31", width=64, height=64))

    def sources_animation(self):
        store("raw", fa=test_cross.ground(100, 100), fb=test_cross.ground(100, 100, 1))
        affine = [0.05, 0, 16.0, 0, -0.03, 41.03]
        yield sources.make_animation(sources.AnimationRequest(**AREA, width=100, height=100, frames=[{"path": f"raw/{n}.png", "affine": affine} for n in ("fa", "fb")]))


def declared(schema, where=""):
    """Ogni campo del modello, con il suo percorso."""
    for option in schema.get("anyOf", []):
        yield from declared(option, where)
    for name, field in schema.get("properties", {}).items():
        yield f"{where}{name}"
        yield from declared(field, f"{where}{name}.")
    if isinstance(schema.get("items"), dict):
        yield from declared(schema["items"], where)


def present(value, where=""):
    if isinstance(value, list):
        for v in value:
            yield from present(v, where)
    elif isinstance(value, dict):
        for name, v in value.items():
            yield f"{where}{name}"
            yield from present(v, f"{where}{name}.")


class AnswersTest(unittest.TestCase):
    maxDiff = None
    # Dipende dal programma installato.
    IF_AVAILABLE = set() if shutil.which("ffmpeg") else {"paths.mp4", "bytes.mp4"}

    def test_every_operation_answers_as_declared(self):
        examples = Examples(self)
        for path, schema in contract.describe()["answers"].items():
            with self.subTest(path):
                seen = set()
                for reply in getattr(examples, path.strip("/").replace("/", "_"))():
                    seen |= set(present(json.loads(_env.travel(reply))))
                self.assertEqual(set(declared(schema)) - seen - self.IF_AVAILABLE, set(), "campi dichiarati che nessuna risposta ha")

    def test_every_model_refuses_unknown_fields(self):
        loose = [name for name, model in vars(answers).items()
                 if isinstance(model, type) and issubclass(model, answers.EngineAnswer) and model.model_config.get("extra") != "forbid"]
        self.assertEqual(loose, [])

    def test_the_check_is_on(self):
        for reply in ({"id": "a"}, {"id": "a", "relative_path": 3}, {"id": "a", "relative_path": "b", "extra": 1}):
            with self.assertRaises(ValidationError):
                contract.on_reply(answers.Enhanced, reply)

    def test_nothing_is_checked_in_service(self):
        """Una risposta imprevista non deve diventare un errore per chi usa il sito."""
        operation = contract.replies_with(answers.Enhanced)(lambda: {"altro": 1})
        with mock.patch.object(contract, "on_reply", None):
            self.assertEqual(operation(), {"altro": 1})
        self.assertIs(operation.replies_with, answers.Enhanced)


if __name__ == "__main__":
    unittest.main()
