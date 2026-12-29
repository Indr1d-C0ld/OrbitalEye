"""Fonti a tasselli personali e archivi importati (rete solo su localhost)."""
import http.server
import io
import sqlite3
import tempfile
import threading
import time
import unittest
import zipfile
from pathlib import Path
from unittest import mock

import cv2
import numpy as np

from . import _env  # noqa: F401
from app.config import settings
from app.core import tiles_client as tc
from app.core import wayback_client as wb


def tile_png(color, alpha=None) -> bytes:
    img = np.full((256, 256, 3), color, np.uint8)
    if alpha is not None:
        img = np.dstack([img, np.full((256, 256), alpha, np.uint8)])
    return cv2.imencode(".png", img)[1].tobytes()


def colored(x, y) -> bytes:
    """Tassello con un colore che dipende dalla posizione."""
    return tile_png((x % 251, y % 251, (x + y) % 251))


def decode(data):
    return cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_UNCHANGED)


class TemplateTest(unittest.TestCase):
    def test_quad_key_di_riferimento(self):
        # Esempio della documentazione Bing Maps: x=3, y=5, livello 3.
        self.assertEqual(tc.quad_key(3, 3, 5), "213")

    def test_segnaposto(self):
        self.assertEqual(tc.expand_template("https://h/{z}/{x}/{y}", 3, 1, 2), "https://h/3/1/2")
        self.assertEqual(tc.expand_template("https://h/{z}/{x}/{-y}", 3, 1, 2), "https://h/3/1/5")
        self.assertEqual(tc.expand_template("https://h/{quad}", 3, 3, 5), "https://h/213")
        self.assertEqual(tc.expand_template("https://{s}.h/{z}", 1, 1, 0), "https://b.h/1")
        self.assertEqual(tc.expand_template("https://t{switch:0,1,2}.h/{q}", 1, 1, 1), "https://t2.h/3")

    def test_modelli_validi(self):
        for ok in ("https://h/{z}/{x}/{y}.png", "https://h/{z}/{y}/{x}?key=abc", "http://h/{quad}",
                   "https://{s}.h/{z}/{x}/{-y}", "https://t{switch:0,1}.h/x={x}&y={y}&z={z}"):
            tc.validate_template(ok)

    def test_modelli_rifiutati(self):
        for bad in ("ftp://h/{z}/{x}/{y}", "https://h/{z}/{x}", "https://h/tile.png",
                    "https://h/{z}/{x}/{y}/{r}", "https://h/{z}/{x} /{y}", "file:///etc/{z}/{x}/{y}"):
            with self.assertRaises(tc.TilesError):
                tc.validate_template(bad)


class HostsTest(unittest.TestCase):
    def test_indirizzi_locali_rifiutati(self):
        client = tc._Downloader("http://x/{z}/{x}/{y}")
        for url in ("http://127.0.0.1/1", "http://localhost:8077/1", "http://192.168.1.1/1",
                    "http://169.254.169.254/latest", "http://[::1]/1", "http://[::ffff:127.0.0.1]/1"):
            with self.assertRaises(tc.TilesError, msg=url):
                client._check_host(url)

    def test_errore_senza_chiave(self):
        with mock.patch.object(settings, "tiles_allow_private_hosts", True):
            # Porta chiusa: l'eccezione di requests riporterebbe l'URL intero.
            client = tc._Downloader("http://127.0.0.1:9/{z}/{x}/{y}?key=SEGRETA")
            with mock.patch("time.sleep"):
                with self.assertRaises(tc.TilesError) as ctx:
                    client.tile(1, 0, 0)
        self.assertNotIn("SEGRETA", str(ctx.exception))


class FakeTileServer:
    """Server locale: `handler(z, x, y)` restituisce (stato, byte)."""

    def __init__(self, handler):
        self.requests = []
        outer = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_GET(self):
                parts = self.path.strip("/").split("/")
                if parts[0] == "redirect":
                    self.send_response(302)
                    self.send_header("Location", "http://169.254.169.254/latest")
                    self.end_headers()
                    return
                z, x, y = (int(p) for p in parts)
                outer.requests.append((z, x, y))
                status, body = handler(z, x, y)
                self.send_response(status)
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *args):
                pass

        self.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.template = f"http://127.0.0.1:{self.server.server_address[1]}/{{z}}/{{x}}/{{y}}"
        threading.Thread(target=self.server.serve_forever, daemon=True).start()

    def close(self):
        self.server.shutdown()
        self.server.server_close()


class FetchTest(unittest.TestCase):
    BBOX = [14.90, 37.40, 14.92, 37.41]

    def serve(self, handler):
        server = FakeTileServer(handler)
        self.addCleanup(server.close)
        patcher = mock.patch.object(settings, "tiles_allow_private_hosts", True)
        patcher.start()
        self.addCleanup(patcher.stop)
        return server

    def test_georiferimento_del_mosaico(self):
        z = 16
        server = self.serve(lambda z, x, y: (200, colored(x, y)))
        r = tc.fetch_tiles(server.template, self.BBOX, zoom=z)
        self.assertEqual((r["ext"], r["zoom"], r["missing"]), ("jpg", z, 0))
        img = decode(r["bytes"])
        self.assertEqual((img.shape[1], img.shape[0]), (r["width"], r["height"]))
        # Un punto noto dell'area deve avere il colore del proprio tassello.
        lon, lat = 14.91, 37.405
        x, y = int(wb._lon_to_x(lon, z)), int(wb._lat_to_y(lat, z))
        col = int((lon - self.BBOX[0]) / (self.BBOX[2] - self.BBOX[0]) * r["width"])
        row = int((self.BBOX[3] - lat) / (self.BBOX[3] - self.BBOX[1]) * r["height"])
        expected = decode(colored(x, y))[0, 0][:3]
        self.assertLessEqual(np.abs(img[row, col].astype(int) - expected.astype(int)).max(), 12)

    def test_pixel_quadrati_sul_terreno(self):
        server = self.serve(lambda z, x, y: (200, colored(x, y)))
        r = tc.fetch_tiles(server.template, self.BBOX, zoom=16)
        lat = np.radians(37.405)
        mpp_x = (self.BBOX[2] - self.BBOX[0]) * 111320 * np.cos(lat) / r["width"]
        mpp_y = (self.BBOX[3] - self.BBOX[1]) * 111320 / r["height"]
        self.assertAlmostEqual(mpp_x / mpp_y, 1.0, delta=0.02)

    def test_scende_se_il_livello_non_ha_immagini(self):
        server = self.serve(lambda z, x, y: (404, b"") if z > 15 else (200, colored(x, y)))
        r = tc.fetch_tiles(server.template, self.BBOX, zoom=17)
        self.assertEqual((r["zoom"], r["requested_zoom"]), (15, 17))

    def test_tassello_segnaposto_identico_non_e_una_immagine(self):
        same = tile_png((200, 200, 200))
        server = self.serve(lambda z, x, y: (200, same) if z > 15 else (200, colored(x, y)))
        r = tc.fetch_tiles(server.template, self.BBOX, zoom=17)
        self.assertEqual(r["zoom"], 15)

    def test_segnaposto_minuscolo_conta_come_mancante(self):
        # Un PNG 1×1 al primo posto riduceva a un pixel tutti gli altri.
        z = 17
        x0, _, y0, _ = tc._tile_range(self.BBOX, z)
        dot = cv2.imencode(".png", np.zeros((1, 1, 4), np.uint8))[1].tobytes()
        plain = tc.fetch_tiles(self.serve(lambda z, x, y: (200, colored(x, y))).template, self.BBOX, zoom=z)
        r = tc.fetch_tiles(self.serve(lambda z, x, y: (200, dot if (x, y) == (x0, y0) else colored(x, y))).template, self.BBOX, zoom=z)
        self.assertEqual((r["width"], r["height"], r["zoom"], r["missing"]), (plain["width"], plain["height"], z, 1))
        self.assertEqual(decode(r["bytes"])[5, 5, 3], 0)

    def test_fonte_troppo_lenta(self):
        def handler(z, x, y):
            time.sleep(0.05)
            return 200, colored(x, y)
        server = self.serve(handler)
        with mock.patch.object(tc, "FETCH_BUDGET_S", 0.2), self.assertRaisesRegex(tc.TilesError, "troppo lenta"):
            tc.fetch_tiles(server.template, self.BBOX, zoom=18)
        self.assertLess(len(server.requests), 40)

    def test_buchi_trasparenti_non_neri(self):
        def handler(z, x, y):
            return (404, b"") if (x, y) == (hole[0], hole[1]) else (200, colored(x, y))
        z = 17
        x0, x1, y0, y1 = tc._tile_range(self.BBOX, z)
        hole = (x1, y1)
        self.assertGreaterEqual((x1 - x0 + 1) * (y1 - y0 + 1), 12)  # un buco sotto il 10%
        server = self.serve(handler)
        r = tc.fetch_tiles(server.template, self.BBOX, zoom=z)
        self.assertEqual((r["ext"], r["missing"]), ("png", 1))
        img = decode(r["bytes"])
        self.assertEqual(img.shape[2], 4)
        self.assertEqual(int(img[-1, -1, 3]), 0)
        self.assertEqual(int(img[0, 0, 3]), 255)

    def test_rifiuto_della_fonte_senza_tentare_altro(self):
        server = self.serve(lambda z, x, y: (403, b""))
        with self.assertRaises(tc.TilesError) as ctx:
            tc.fetch_tiles(server.template, self.BBOX, zoom=16)
        self.assertIn("403", str(ctx.exception))
        self.assertEqual(len(server.requests), 1)

    def test_area_troppo_grande_per_lo_zoom(self):
        server = self.serve(lambda z, x, y: (200, colored(x, y)))
        with self.assertRaises(tc.TilesError) as ctx:
            tc.fetch_tiles(server.template, [10, 40, 12, 42], zoom=19)
        self.assertIn("troppo grande", str(ctx.exception))
        self.assertEqual(server.requests, [])

    def test_livello_automatico_nei_tetti(self):
        z = tc.best_zoom([10, 40, 12, 42], 19)
        self.assertTrue(tc._fits([10, 40, 12, 42], z))
        self.assertFalse(tc._fits([10, 40, 12, 42], z + 1))
        self.assertEqual(tc.best_zoom(self.BBOX, 15), 15)  # rispetta lo zoom massimo della fonte

    def test_redirect_verso_indirizzo_locale_rifiutato(self):
        server = FakeTileServer(lambda z, x, y: (200, colored(x, y)))
        self.addCleanup(server.close)
        client = tc._Downloader(server.template)
        # Il primo host è consentito a mano, il redirect va ricontrollato.
        host = "127.0.0.1"
        client.allowed_hosts.add(host)
        with self.assertRaises(tc.TilesError):
            client._get(server.template.replace("{z}/{x}/{y}", "redirect/x"))


class ArchiveTest(unittest.TestCase):
    Z = 16
    X = (35000, 35002)
    Y = (25000, 25001)

    def setUp(self):
        tmp = tempfile.TemporaryDirectory()
        self.addCleanup(tmp.cleanup)
        self.dir = Path(tmp.name)

    def grid(self):
        return [(x, y) for x in range(self.X[0], self.X[1] + 1) for y in range(self.Y[0], self.Y[1] + 1)]

    def mbtiles(self, scheme="tms", repo=False, fmt="png", attribution="Prova") -> Path:
        path = self.dir / "a.mbtiles"
        db = sqlite3.connect(path)
        db.execute("CREATE TABLE metadata (name TEXT, value TEXT)")
        db.executemany("INSERT INTO metadata VALUES (?, ?)", [("format", fmt), ("scheme", scheme), ("attribution", attribution)])
        extra = ", tile_cropped_data BLOB" if repo else ""
        db.execute(f"CREATE TABLE tiles (zoom_level INT, tile_column INT, tile_row INT, tile_data BLOB{extra})")
        for x, y in self.grid():
            row = y if scheme == "xyz" else 2 ** self.Z - 1 - y
            if repo:
                db.execute("INSERT INTO tiles VALUES (?, ?, ?, NULL, ?)", (self.Z, x, row, colored(x, y)))
            else:
                db.execute("INSERT INTO tiles VALUES (?, ?, ?, ?)", (self.Z, x, row, colored(x, y)))
        # Un livello meno dettagliato: non deve essere quello scelto.
        db.execute(f"INSERT INTO tiles (zoom_level, tile_column, tile_row, {'tile_cropped_data' if repo else 'tile_data'}) VALUES (?, ?, ?, ?)",
                   (self.Z - 1, self.X[0] // 2, 2 ** (self.Z - 1) - 1 - self.Y[0] // 2, tile_png((1, 2, 3))))
        db.commit()
        db.close()
        return path

    def check_grid(self, r):
        self.assertEqual((r["zoom"], r["tiles"], r["missing"]), (self.Z, 6, 0))
        self.assertAlmostEqual(r["bbox"][0], tc._tile_lon(self.X[0], self.Z))
        self.assertAlmostEqual(r["bbox"][2], tc._tile_lon(self.X[1] + 1, self.Z))
        self.assertAlmostEqual(r["bbox"][3], tc._tile_lat(self.Y[0], self.Z))
        self.assertAlmostEqual(r["bbox"][1], tc._tile_lat(self.Y[1] + 1, self.Z))
        img = decode(r["bytes"])
        # Angolo in alto a sinistra = tassello (X0, Y0): basta un errore sullo
        # schema TMS perché qui compaia quello della riga opposta.
        expected = decode(colored(self.X[0], self.Y[0]))[0, 0][:3]
        self.assertLessEqual(np.abs(img[5, 5].astype(int)[:3] - expected.astype(int)).max(), 12)

    def test_mbtiles_tms(self):
        r = tc.import_archive(self.mbtiles())
        self.check_grid(r)
        self.assertEqual((r["format"], r["attribution"]), ("mbtiles", "Prova"))
        self.assertEqual(r["zooms"], [self.Z - 1, self.Z])

    def test_mbtiles_xyz(self):
        self.check_grid(tc.import_archive(self.mbtiles(scheme="xyz")))

    def test_tasselli_in_una_vista(self):
        # Molti programmi tengono le immagini in una tabella a parte.
        path = self.mbtiles()
        with sqlite3.connect(path) as db:
            db.execute("ALTER TABLE tiles RENAME TO images")
            db.execute("CREATE VIEW tiles AS SELECT * FROM images")
        db.close()
        self.check_grid(tc.import_archive(path))

    def test_vista_che_non_finisce(self):
        path = self.dir / "infinita.mbtiles"
        with sqlite3.connect(path) as db:
            db.execute("CREATE TABLE metadata (name TEXT, value TEXT)")
            db.execute("CREATE VIEW tiles AS WITH RECURSIVE n(i) AS (SELECT 0 UNION ALL SELECT i + 1 FROM n) "
                       "SELECT 5 AS zoom_level, i AS tile_column, 0 AS tile_row, x'00' AS tile_data FROM n")
        db.close()
        failed = []

        def run():
            try:
                tc.import_archive(path)
            except tc.TilesError as e:
                failed.append(str(e))

        with mock.patch.object(tc, "OPEN_BUDGET_S", 0.3, create=True):
            thread = threading.Thread(target=run, daemon=True)
            thread.start()
            thread.join(10)
        self.assertEqual(len(failed), 1, "lettura mai finita")
        self.assertIn("troppo tempo", failed[0])

    def test_segnaposto_minuscolo_nell_archivio(self):
        path = self.mbtiles()
        dot = cv2.imencode(".png", np.zeros((1, 1, 4), np.uint8))[1].tobytes()
        with sqlite3.connect(path) as db:
            db.execute("UPDATE tiles SET tile_data = ? WHERE rowid = 1", (dot,))
        db.close()
        r = tc.import_archive(path)
        self.assertEqual((r["tiles"], r["missing"]), (5, 1))
        self.assertGreater(r["width"], 500)

    def test_formato_repo_di_maptilesdownloader(self):
        self.check_grid(tc.import_archive(self.mbtiles(repo=True)))

    def test_il_generatore_non_e_la_fonte_delle_immagini(self):
        r = tc.import_archive(self.mbtiles(attribution="Map Tiles Downloader via AliFlux"))
        self.assertEqual(r["attribution"], "")

    def test_livello_inesistente(self):
        with self.assertRaises(tc.TilesError) as ctx:
            tc.import_archive(self.mbtiles(), zoom=3)
        self.assertIn(str(self.Z), str(ctx.exception))

    def test_tasselli_vettoriali_rifiutati(self):
        with self.assertRaises(tc.TilesError):
            tc.import_archive(self.mbtiles(fmt="pbf"))

    def write_zip(self, prefix="1730000000/") -> Path:
        path = self.dir / "a.zip"
        with zipfile.ZipFile(path, "w") as zf:
            for x, y in self.grid():
                zf.writestr(f"{prefix}{self.Z}/{x}/{y}.png", colored(x, y))
            zf.writestr("../../evil/1/2/leggimi.txt", b"nulla")
            zf.writestr(f"{prefix}leggimi.txt", b"nulla")
        return path

    def test_zip_della_cartella_di_maptilesdownloader(self):
        r = tc.import_archive(self.write_zip())
        self.check_grid(r)
        self.assertEqual(r["format"], "zip")

    def test_zip_senza_cartella_radice(self):
        self.check_grid(tc.import_archive(self.write_zip(prefix="")))

    def test_buco_trasparente_nell_archivio(self):
        path = self.dir / "b.zip"
        with zipfile.ZipFile(path, "w") as zf:
            for x, y in self.grid()[1:]:
                zf.writestr(f"{self.Z}/{x}/{y}.png", colored(x, y))
        r = tc.import_archive(path)
        self.assertEqual((r["ext"], r["missing"]), ("png", 1))
        self.assertEqual(int(decode(r["bytes"])[5, 5, 3]), 0)

    def test_file_non_riconosciuti(self):
        for name, content in (("x.bin", b"niente di utile qui dentro"), ("y.zip", b"PK\x03\x04rotto")):
            path = self.dir / name
            path.write_bytes(content)
            with self.assertRaises(tc.TilesError):
                tc.import_archive(path)

    def test_zip_senza_tasselli(self):
        path = self.dir / "c.zip"
        buf = io.BytesIO()
        with zipfile.ZipFile(buf, "w") as zf:
            zf.writestr("leggimi.txt", b"nulla")
        path.write_bytes(buf.getvalue())
        with self.assertRaises(tc.TilesError):
            tc.import_archive(path)

    def test_area_enorme_ridotta_nei_tetti(self):
        with mock.patch.object(tc, "MAX_MOSAIC_PIXELS", 40000):
            r = tc.import_archive(self.mbtiles())
        self.assertEqual(r["tiles"], 6)
        self.assertLessEqual(r["width"] * r["height"], tc.MAX_IMAGE_PIXELS)


if __name__ == "__main__":
    unittest.main()
