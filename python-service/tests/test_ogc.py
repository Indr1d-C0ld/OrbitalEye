"""Servizi WMS e WMTS (rete solo su localhost: il servizio finto disegna
un'immagine che dice, pixel per pixel, a che coordinate si trova)."""
import http.server
import math
import re
import threading
import unittest
from unittest import mock
from urllib.parse import parse_qs, urlsplit

import cv2
import numpy as np

from . import _env  # noqa: F401
from app.config import settings
from app.core import ogc
from app.core import tiles_client as tc

AREA = [14.90, 37.40, 14.92, 37.41]
HALF = 20037508.342789244


def lat_of(y):
    return math.degrees(math.atan(math.sinh(y / HALF * math.pi)))


def coordinate_image(lons, lats) -> bytes:
    """Verde e rosso crescono con longitudine e latitudine dentro l'area di prova."""
    gx = np.clip((np.asarray(lons) - 14.88) / 0.06 * 255, 0, 255)
    gy = np.clip((np.asarray(lats) - 37.38) / 0.05 * 255, 0, 255)
    img = np.zeros((len(gy), len(gx), 3), np.uint8)
    img[:, :, 1] = gx.round()[None, :]
    img[:, :, 2] = gy.round()[:, None]
    return cv2.imencode(".png", img)[1].tobytes()


WMS_130 = """<?xml version="1.0"?><WMS_Capabilities version="1.3.0" xmlns="http://www.opengis.net/wms" xmlns:xlink="http://www.w3.org/1999/xlink">
<Service><Title>Ortofoto  di prova</Title><Fees>nessuno</Fees><AccessConstraints>CC BY 4.0</AccessConstraints>{limits}</Service>
<Capability><Request><GetMap><Format>image/jpeg</Format><Format>image/png</Format></GetMap></Request>
<Layer><Title>Radice</Title>{crs}
 <Layer><Title>Gruppo</Title><Attribution><Title>Regione Prova</Title></Attribution>
  <Layer><Name>orto 2024</Name><Title>Ortofoto 2024</Title><Abstract>20 cm</Abstract></Layer>
  <Layer><Name>storico</Name><Title>Storico</Title><Dimension name="time" units="ISO8601" default="2024-05-01">2020-01-01,2021-01-01,2022-01-01,2023-01-01,2024-01-01,2024-04-01,2024-05-01</Dimension></Layer>
 </Layer></Layer></Capability></WMS_Capabilities>"""
WMS_111 = """<?xml version="1.0"?><!DOCTYPE WMT_MS_Capabilities SYSTEM "http://schemas.opengis.net/wms/1.1.1/capabilities_1_1_1.dtd" [<!ELEMENT VendorSpecificCapabilities EMPTY>]>
<WMT_MS_Capabilities version="1.1.1"><Service><Title>Vecchio</Title></Service><Capability><Request><GetMap><Format>image/jpeg</Format></GetMap></Request>
<Layer><Title>R</Title><SRS>EPSG:4326 EPSG:32633</SRS><Layer><Name>a</Name><Title>A</Title></Layer><Layer><Title>B</Title><Layer><Name>b</Name></Layer></Layer></Layer></Capability></WMT_MS_Capabilities>"""


def wmts(matrices, resource="", crs="urn:ogc:def:crs:EPSG::3857", limits="", dimension="", href=""):
    return f"""<?xml version="1.0"?><Capabilities xmlns="http://www.opengis.net/wmts/1.0" xmlns:ows="http://www.opengis.net/ows/1.1" xmlns:xlink="http://www.w3.org/1999/xlink">
<ows:ServiceIdentification><ows:Title>Tasselli</ows:Title><ows:AccessConstraints>uso interno</ows:AccessConstraints></ows:ServiceIdentification>
<ows:OperationsMetadata><ows:Operation name="GetTile"><ows:DCP><ows:HTTP><ows:Get xlink:href="{href}"/></ows:HTTP></ows:DCP></ows:Operation></ows:OperationsMetadata>
<Contents><Layer><ows:Title>Foto</ows:Title><ows:Identifier>foto</ows:Identifier><Style isDefault="true"><ows:Identifier>normale</ows:Identifier></Style>
<Format>image/png</Format><Format>image/jpeg</Format>{dimension}<TileMatrixSetLink><TileMatrixSet>PM</TileMatrixSet>{limits}</TileMatrixSetLink>{resource}</Layer>
<TileMatrixSet><ows:Identifier>PM</ows:Identifier><ows:SupportedCRS>{crs}</ows:SupportedCRS>{matrices}</TileMatrixSet></Contents></Capabilities>"""


def matrices(prefix="", px=256, last=19, corner=f"-{HALF} {HALF}"):
    return "".join(
        f"<TileMatrix><ows:Identifier>{prefix}{z}</ows:Identifier><ScaleDenominator>{559082264.0287178 / 2 ** z * 256 / px}</ScaleDenominator>"
        f"<TopLeftCorner>{corner}</TopLeftCorner><TileWidth>{px}</TileWidth><TileHeight>{px}</TileHeight><MatrixWidth>{2 ** z}</MatrixWidth><MatrixHeight>{2 ** z}</MatrixHeight></TileMatrix>"
        for z in range(last + 1))


class Server:
    def __init__(self, handler):
        self.requests = []
        outer = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_GET(self):
                parts = urlsplit(self.path)
                query = {k.upper(): v[0] for k, v in parse_qs(parts.query, keep_blank_values=True).items()}
                outer.requests.append((parts.path, query))
                status, body = handler(parts.path, query)
                body = body.encode() if isinstance(body, str) else body
                self.send_response(status)
                self.send_header("Content-Length", str(len(body)))
                self.end_headers()
                self.wfile.write(body)

            def log_message(self, *args):
                pass

        self.http = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Handler)
        self.url = f"http://127.0.0.1:{self.http.server_address[1]}"
        threading.Thread(target=self.http.serve_forever, args=(0.02,), daemon=True).start()

    def close(self):
        self.http.shutdown()
        self.http.server_close()


def get_map(query) -> bytes:
    a, b, c, d = (float(v) for v in query["BBOX"].split(","))
    w, h = int(query["WIDTH"]), int(query["HEIGHT"])
    crs = query.get("CRS") or query.get("SRS")
    cols, rows = (np.arange(w) + 0.5) / w, (np.arange(h) + 0.5) / h
    if crs == "EPSG:3857":
        return coordinate_image((a + cols * (c - a)) / HALF * 180, [lat_of(d - r * (d - b)) for r in rows])
    if crs == "EPSG:4326" and query["VERSION"] == "1.3.0":
        a, b, c, d = b, a, d, c
    return coordinate_image(a + cols * (c - a), d - rows * (d - b))


class OgcTest(unittest.TestCase):
    def serve(self, handler):
        server = Server(handler)
        self.addCleanup(server.close)
        patcher = mock.patch.object(settings, "tiles_allow_private_hosts", True)
        patcher.start()
        self.addCleanup(patcher.stop)
        return server

    def wms(self, capabilities, on_map=get_map):
        def handler(_path, q):
            if q.get("REQUEST") == "GetCapabilities":
                return (200, capabilities) if q.get("SERVICE") == "WMS" else (400, "no")
            body = on_map(q)
            return body if isinstance(body, tuple) else (200, body)
        return self.serve(handler)

    def assert_georeferenced(self, result):
        img = cv2.imdecode(np.frombuffer(result["bytes"], np.uint8), cv2.IMREAD_UNCHANGED)
        w, s, e, n = result["bbox"]
        h, width = img.shape[:2]
        for fx, fy in ((0.02, 0.03), (0.5, 0.5), (0.97, 0.96)):
            lon, lat = w + fx * (e - w), n - fy * (n - s)
            px = img[int(fy * h), int(fx * width)]
            self.assertAlmostEqual(px[1], (lon - 14.88) / 0.06 * 255, delta=2.5)
            self.assertAlmostEqual(px[2], (lat - 37.38) / 0.05 * 255, delta=2.5)

    def test_wms_in_ogni_sistema_di_coordinate(self):
        for name, crs, placeholder in (
                ("mercatore", "<CRS>EPSG:32633</CRS><CRS>EPSG:3857</CRS><CRS>EPSG:4326</CRS>", "{bbox}"),
                ("crs84", "<CRS>CRS:84</CRS><CRS>EPSG:4326</CRS>", "{bbox4326}"),
                ("assi invertiti", "<CRS>EPSG:4326</CRS>", "{bbox4326yx}")):
            with self.subTest(name):
                server = self.wms(WMS_130.format(crs=crs, limits=""))
                found = ogc.read_service(server.url + "/wms?map=/a b.map&key=K1&SERVICE=WMS&REQUEST=GetCapabilities".replace(" ", "%20"))
                self.assertEqual((found["kind"], found["title"], found["constraints"]), ("wms", "Ortofoto di prova", "CC BY 4.0"))
                layer = found["layers"][0]
                self.assertEqual((layer["title"], layer["attribution"], layer["tile_px"]), ("Gruppo / Ortofoto 2024", "Regione Prova", 1024))
                self.assertIn(placeholder, layer["template"])
                r = tc.fetch_tiles(layer["template"], AREA, zoom=17, tile_px=layer["tile_px"])
                self.assertEqual((r["zoom"], r["missing"]), (17, 0))
                self.assert_georeferenced(r)
                sent = [q for _, q in server.requests if q.get("REQUEST") == "GetMap"]
                self.assertEqual({(q["LAYERS"], q["MAP"], q["KEY"], q["FORMAT"], q["TRANSPARENT"]) for q in sent},
                                 {("orto 2024", "/a b.map", "K1", "image/png", "TRUE")})
                # Zoom 17 con tasselli da 1024: la griglia è quella del livello 15.
                self.assertEqual(len(sent), r["tiles"])
                self.assertLessEqual(r["tiles"], 9)

    def test_wms_1_1_1_e_limite_di_dimensione(self):
        server = self.wms(WMS_111)
        found = ogc.read_service(server.url)
        self.assertEqual([(la["name"], la["title"]) for la in found["layers"]], [("a", "R / A"), ("b", "B / b")])
        self.assertIn("SRS=EPSG:4326", found["layers"][0]["template"])
        self.assertNotIn("TRANSPARENT", found["layers"][0]["template"])
        self.assert_georeferenced(tc.fetch_tiles(found["layers"][0]["template"], AREA, zoom=16, tile_px=1024))
        nameless = self.wms(WMS_111.replace("Vecchio", "WMS"))
        self.assertEqual(ogc.read_service(nameless.url)["title"], "127.0.0.1")
        small = self.wms(WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits="<MaxWidth>800</MaxWidth><MaxHeight>2000</MaxHeight>"))
        self.assertEqual(ogc.read_service(small.url)["layers"][0]["tile_px"], 512)

    def test_wms_con_data(self):
        server = self.wms(WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits=""))
        layer = ogc.read_service(server.url)["layers"][1]
        self.assertEqual(layer["time"], {"default": "2024-05-01", "values": "2020-01-01, 2021-01-01, …, 2024-01-01, 2024-04-01, 2024-05-01"})
        with self.assertRaisesRegex(tc.TilesError, "indica la data"):
            tc.fetch_tiles(layer["template"], AREA, tile_px=1024)
        tc.fetch_tiles(layer["template"], AREA, zoom=15, tile_px=1024, time_value="2022-01-01")
        self.assertEqual({q["TIME"] for _, q in server.requests if q.get("REQUEST") == "GetMap"}, {"2022-01-01"})

    def test_errore_del_wms_spiegato_senza_indirizzi(self):
        xml = '<?xml version="1.0"?><ServiceExceptionReport><ServiceException>Layer non definito, vedi http://x.example/?key=SEGRETO qui</ServiceException></ServiceExceptionReport>'
        server = self.wms(WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits=""), on_map=lambda q: (200, xml.encode()))
        template = ogc.read_service(server.url)["layers"][0]["template"]
        with self.assertRaisesRegex(tc.TilesError, "Layer non definito") as caught:
            tc.fetch_tiles(template, AREA, zoom=16, tile_px=1024)
        self.assertNotIn("SEGRETO", str(caught.exception))
        report = "<ServiceExceptionReport><ServiceException>{}</ServiceException></ServiceExceptionReport>"
        source = "https://h/percorso-lungo-con-chiave/wms?LAYERS=orto&apikey=ALTROSEGRETO&BBOX={bbox}"
        for text in ("richiesta /wms?apikey=ALTROSEGRETO&LAYERS=orto", "chiave ALTROSEGRETO scaduta", "percorso-lungo-con-chiave non valido"):
            message = ogc.service_exception(report.format(text.replace("&", "&amp;")).encode(), source)
            self.assertNotRegex(message, "ALTROSEGRETO|percorso-lungo")
        # Di un documento qualunque non si riporta il contenuto.
        self.assertEqual(ogc.service_exception(b"<config><wifi>abc</wifi></config>"), "risposta non leggibile")

    def test_errore_fuori_copertura_e_solo_un_buco(self):
        xml = b"<ServiceExceptionReport><ServiceException>fuori copertura</ServiceException></ServiceExceptionReport>"

        def on_map(q):  # manca solo il riquadro dell'angolo a nord-ovest
            west, _south, _east, north = (float(v) for v in q["BBOX"].split(","))
            return xml if west <= AREA[0] / 180 * HALF and lat_of(north) >= AREA[3] else get_map(q)

        server = self.wms(WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits=""), on_map=on_map)
        template = ogc.read_service(server.url)["layers"][0]["template"]
        r = tc.fetch_tiles(template, AREA, zoom=18, tile_px=1024)
        self.assertEqual((r["missing"], r["zoom"], r["ext"]), (1, 18, "png"))

    def test_area_senza_immagini(self):
        empty = cv2.imencode(".png", np.zeros((1024, 1024, 4), np.uint8))[1].tobytes()
        server = self.wms(WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits=""), on_map=lambda q: empty)
        template = ogc.read_service(server.url)["layers"][0]["template"]
        for zoom in (14, 18):  # pochi tasselli, molti tasselli
            with self.assertRaisesRegex(tc.TilesError, "non ha immagini"):
                tc.fetch_tiles(template, AREA, zoom=zoom, tile_px=1024)

    def test_immagine_di_un_solo_colore_rifiutata(self):
        black = cv2.imencode(".png", np.zeros((1024, 1024, 3), np.uint8))[1].tobytes()
        server = self.wms(WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits=""), on_map=lambda q: black)
        template = ogc.read_service(server.url)["layers"][1]["template"]
        with self.assertRaisesRegex(tc.TilesError, "un solo colore.*in questa data"):
            tc.fetch_tiles(template, AREA, zoom=14, tile_px=1024, time_value="2024-07-10")
        # Linee nere su fondo trasparente: un solo colore, ma è un disegno.
        lines = np.zeros((1024, 1024, 4), np.uint8)
        lines[::64, :, 3] = lines[:, ::64, 3] = 255
        overlay = cv2.imencode(".png", lines)[1].tobytes()
        server = self.wms(WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits=""), on_map=lambda q: overlay)
        template = ogc.read_service(server.url)["layers"][0]["template"]
        self.assertEqual(tc.fetch_tiles(template, AREA, zoom=15, tile_px=1024)["ext"], "png")

    def test_wmts_a_parametri_e_a_percorso(self):
        def handler(path, q):
            if q.get("REQUEST") == "GetCapabilities":
                return (200, document) if q.get("SERVICE") == "WMTS" else (404, "")
            z, y, x = (int(str(v).split(":")[-1]) for v in ((q["TILEMATRIX"], q["TILEROW"], q["TILECOL"]) if "TILEROW" in q
                       else path.strip("/").split(".")[0].split("/")[-3:]))
            top, bottom = tc._tile_lat(y, z), tc._tile_lat(y + 1, z)
            my = [lat_of(HALF - (y + (r + 0.5) / 256) * 2 * HALF / 2 ** z) for r in range(256)]
            self.assertTrue(bottom <= my[-1] <= my[0] <= top)
            return 200, coordinate_image([tc._tile_lon(x, z) + (c + 0.5) / 256 * 360 / 2 ** z for c in range(256)], my)

        document = wmts(matrices("EPSG:3857:"), limits="<TileMatrixSetLimits><TileMatrixLimits><TileMatrix>EPSG:3857:17</TileMatrix></TileMatrixLimits></TileMatrixSetLimits>")
        server = self.serve(handler)
        found = ogc.read_service(server.url + "/wmts?apikey=K")
        layer = found["layers"][0]
        self.assertEqual((found["kind"], found["constraints"], layer["title"], layer["max_zoom"], layer["tile_px"]), ("wmts", "uso interno", "Foto", 17, 256))
        self.assertIn("FORMAT=image/jpeg", layer["template"])
        r = tc.fetch_tiles(layer["template"], AREA, zoom=16, max_zoom=17)
        self.assert_georeferenced(r)
        q = server.requests[-1][1]
        self.assertEqual((q["APIKEY"], q["STYLE"], q["TILEMATRIXSET"], q["TILEMATRIX"]), ("K", "normale", "PM", "EPSG:3857:16"))

        document = wmts(matrices(), resource=f'<ResourceURL format="image/png" resourceType="tile" template="{server.url}/t/foto/{{Style}}/{{Time}}/{{TileMatrixSet}}/{{TileMatrix}}/{{TileRow}}/{{TileCol}}.png"/>',
                        dimension='<Dimension><ows:Identifier>Time</ows:Identifier><Default>2026-01-01</Default><Value>2000-02-24/2026-01-01/P1D</Value></Dimension>')
        layer = ogc.read_service(server.url + "/wmts")["layers"][0]
        self.assertEqual(layer["template"], server.url + "/t/foto/normale/{time}/PM/{z}/{y}/{x}.png")
        self.assertEqual(layer["time"]["values"], "2000-02-24/2026-01-01/P1D")
        self.assert_georeferenced(tc.fetch_tiles(layer["template"], AREA, zoom=16, time_value="2025-06-01"))
        self.assertIn("/2025-06-01/", server.requests[-1][0])

    def test_wmts_da_file_e_tasselli_doppi(self):
        document = {}
        server = self.serve(lambda path, q: (200, document["xml"]))
        document["xml"] = wmts(matrices(px=512, last=18), href=f"{server.url}/kvp?token=T")
        layer = ogc.read_service(server.url + "/1.0.0/WMTSCapabilities.xml")["layers"][0]
        self.assertTrue(layer["template"].startswith(server.url + "/kvp?token=T&SERVICE=WMTS"))
        self.assertEqual((layer["tile_px"], layer["max_zoom"]), (512, 19))

    def test_griglie_diverse_rifiutate(self):
        for name, xml in {
            "altro sistema": wmts(matrices(), crs="urn:ogc:def:crs:EPSG::2056"),
            "altra origine": wmts(matrices(corner="420000 350000")),
            "altra scala": wmts(matrices().replace("<MatrixWidth>", "<MatrixWidth>3")),
            "nomi non numerici": wmts(re.sub(r"(<ows:Identifier>)\d+<", r"\1livello<", matrices())),
        }.items():
            with self.subTest(name):
                server = self.serve(lambda path, q, xml=xml: (200, xml))
                with self.assertRaisesRegex(tc.TilesError, "Nessun livello utilizzabile"):
                    ogc.read_service(server.url + "/wmts")
        # Una matrice anomala non toglie quelle prima di lei.
        server = self.serve(lambda path, q: (200, wmts(matrices("L").replace(">L15<", ">quindici<"))))
        self.assertEqual(ogc.read_service(server.url + "/wmts")["layers"][0]["max_zoom"], 14)

    def test_wmts_con_zoom_a_due_cifre(self):
        padded = re.sub(r"(<ows:Identifier>)(\d)<", r"\g<1>0\2<", matrices())
        server = self.serve(lambda path, q: (200, wmts(padded)))
        layer = ogc.read_service(server.url + "/wmts")["layers"][0]
        self.assertIn("TILEMATRIX={0z}", layer["template"])
        self.assertEqual(layer["max_zoom"], 19)
        tc.validate_template(layer["template"])
        self.assertIn("TILEMATRIX=07&", tc.expand_template(layer["template"], 7, 1, 1))
        self.assertIn("TILEMATRIX=12&", tc.expand_template(layer["template"], 12, 1, 1))

    def test_date_che_non_sono_giorni_restano_fisse(self):
        dimension = "<Dimension><ows:Identifier>Time</ows:Identifier><Default>{0}</Default><Value>{0}</Value></Dimension>"
        server = self.serve(lambda path, q: (200, wmts(matrices(), dimension=dimension.format("current"))))
        layer = ogc.read_service(server.url + "/wmts")["layers"][0]
        self.assertIsNone(layer["time"])
        self.assertIn("TIME=current", layer["template"])
        server = self.wms(re.sub(r'default="2024-05-01">[^<]+', 'default="2024">2020,2022,2024', WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits="")))
        layer = ogc.read_service(server.url)["layers"][1]
        self.assertIsNone(layer["time"])
        self.assertIn("TIME=2024", layer["template"])

    def test_la_chiave_va_solo_al_suo_host(self):
        resource = '<ResourceURL format="image/png" resourceType="tile" template="{}/{{TileMatrix}}/{{TileRow}}/{{TileCol}}.png"/>'
        document = {}
        server = self.serve(lambda path, q: (200, document["xml"]))
        for host, expected in ((server.url, True), ("https://cdn.altro.example", False)):
            document["xml"] = wmts(matrices(), resource=resource.format(host))
            template = ogc.read_service(server.url + "/wmts?apikey=CHIAVE")["layers"][0]["template"]
            self.assertEqual("CHIAVE" in template, expected, template)

    def test_risposte_che_non_sono_un_servizio(self):
        for status, body, expected in ((200, "<html><body>ciao</body></html>", "non c'è un servizio"), (200, "ciao", "non c'è un servizio"),
                                       (403, "", "HTTP 403"), (500, "", "HTTP 500")):
            server = self.serve(lambda path, q, s=status, b=body: (s, b))
            with self.assertRaisesRegex(tc.TilesError, expected):
                ogc.read_service(server.url + "/?key=SEGRETO")
        bomb = '<?xml version="1.0"?><!DOCTYPE a [<!ENTITY b "bbbb">]><WMS_Capabilities version="1.3.0"><Service><Title>&b;</Title></Service></WMS_Capabilities>'
        server = self.serve(lambda path, q: (200, bomb))
        with self.assertRaisesRegex(tc.TilesError, "non ammesse"):
            ogc.read_service(server.url)
        # Definizioni nascoste dopo un commento lungo, e livelli annidati senza fine.
        server = self.serve(lambda path, q: (200, bomb.replace("<!DOCTYPE", "<!--" + "x" * 300_000 + "--><!DOCTYPE")))
        with self.assertRaisesRegex(tc.TilesError, "non ammesse"):
            ogc.read_service(server.url)
        deep = WMS_130.format(crs="<CRS>EPSG:3857</CRS>", limits="").replace("<Layer><Title>Gruppo", "<Layer>" * 3000 + "</Layer>" * 3000 + "<Layer><Title>Gruppo")
        self.assertEqual(len(ogc.read_service(self.wms(deep).url)["layers"]), 2)
        # Una risposta vuota alla prima domanda non impedisce la seconda.
        server = self.serve(lambda path, q: (200, wmts(matrices()) if q.get("SERVICE") == "WMTS" else ""))
        self.assertEqual(ogc.read_service(server.url)["kind"], "wmts")
        for bad in ("ftp://h/x", "https://h/a b", "https://h/{z}", "http://h\\@k/x", ""):
            with self.assertRaises(tc.TilesError):
                ogc.read_service(bad)

    def test_indirizzi_locali_rifiutati(self):
        with self.assertRaisesRegex(tc.TilesError, "locale o riservato"):
            ogc.read_service("http://127.0.0.1:9/wms")
        # L'host controllato è quello a cui ci si collega, anche se l'indirizzo
        # si può leggere in due modi.
        reached = Server(lambda path, q: (200, "<a>riservato</a>"))
        self.addCleanup(reached.close)
        tricky = reached.url + "\\@8.8.8.8/x?bbox={bbox}"
        with self.assertRaises(tc.TilesError):
            tc.validate_template(tricky)
        for url in (tricky.replace("{bbox}", "1"), reached.url.replace("127.0.0.1", "0x7f.1") + "/", reached.url.replace("127.0.0.1", "2130706433") + "/"):
            with self.assertRaisesRegex(tc.TilesError, "locale o riservato|non raggiungibile"):
                tc._Downloader("")._get(url)
        self.assertEqual(reached.requests, [])


if __name__ == "__main__":
    unittest.main()
