"""GeoTIFF in entrata e in uscita (nessuna rete: file costruiti qui)."""
import tempfile
import unittest
from pathlib import Path
from unittest import mock

import cv2
import numpy as np

from . import _env  # noqa: F401
from app.core import geotiff as gt
from app.core.spectral import TRUE_COLOR_GAIN, compute_ndvi

try:
    import rasterio
    from rasterio.enums import ColorInterp
    from rasterio.transform import Affine, from_origin
    from rasterio.warp import transform as warp_points
except ImportError:  # il servizio funziona anche senza
    rasterio = None

# Angolo in alto a sinistra di un'area di prova presso Roma, UTM 33N.
E0, N0 = 290_000.0, 4_640_000.0


def decode(data):
    return cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_UNCHANGED)


@unittest.skipIf(rasterio is None, "rasterio non installato")
class GeoTiffTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.dir = Path(self.tmp.name)

    def tearDown(self):
        self.tmp.cleanup()

    def make(self, data, crs="EPSG:32633", transform=None, name="in.upload", interp=None, tags=None, mask=None,
             colormap=None, overviews=None, **options):
        data = np.asarray(data)
        path = self.dir / name
        profile = {"driver": "GTiff", "width": data.shape[2], "height": data.shape[1], "count": data.shape[0],
                   "dtype": data.dtype, **options}
        if crs:
            profile["crs"] = crs
        if transform is not False:
            profile["transform"] = transform or from_origin(E0, N0, 1.0, 1.0)
        with rasterio.Env(GDAL_TIFF_INTERNAL_MASK="YES"), rasterio.open(path, "w", **profile) as dst:
            dst.write(data)
            if interp:
                dst.colorinterp = [ColorInterp[i] for i in interp]
            if colormap:
                dst.write_colormap(1, colormap)
            if mask is not None:
                dst.write_mask(mask)
            if tags:
                dst.update_tags(**tags)
            if overviews:
                dst.build_overviews(overviews, rasterio.enums.Resampling.average)
        return path

    @staticmethod
    def scene(size=400, dtype=np.uint8, bands=3, spot=(120, 260)):
        """Fondo uniforme con una macchia di 9×9 pixel attorno a (colonna, riga)."""
        data = np.zeros((bands, size, size), dtype)
        data[:] = np.array([60, 90, 120, 150][:bands], dtype)[:, None, None]
        x, y = spot
        data[:, y - 4:y + 5, x - 4:x + 5] = np.array([250, 240, 230, 220][:bands], dtype)[:, None, None]
        return data

    @staticmethod
    def spot_lonlat(result):
        """Posizione lon/lat del centro della macchia nell'immagine prodotta."""
        img = decode(result["bytes"])
        ys, xs = np.nonzero(img[:, :, 2] > 180)
        w, s, e, n = result["bbox"]
        return (w + (xs.mean() + 0.5) / result["width"] * (e - w), n - (ys.mean() + 0.5) / result["height"] * (n - s))

    def assert_near(self, lonlat, crs, x, y, meters):
        (lon,), (lat,) = warp_points(crs, "EPSG:4326", [x], [y])
        dx = (lonlat[0] - lon) * 111_320 * np.cos(np.radians(lat))
        dy = (lonlat[1] - lat) * 111_320
        self.assertLess(np.hypot(dx, dy), meters)

    def test_utm_posizione_scala_e_colori(self):
        r = gt.read_geotiff(self.make(self.scene()))
        self.assert_near(self.spot_lonlat(r), "EPSG:32633", E0 + 120.5, N0 - 260.5, 0.6)
        self.assertAlmostEqual(r["geotiff"]["source_mpp"], 1.0, delta=0.005)
        self.assertEqual(r["geotiff"]["crs"], "EPSG:32633")
        img = decode(r["bytes"])
        # Il nord della griglia UTM non è il nord geografico: restano spicchi
        # senza dati agli angoli, segnati come trasparenti.
        self.assertEqual((r["ext"], img.shape[2]), ("png", 4))
        self.assertEqual(int(img[0, 0, 3]) & int(img[-1, -1, 3]) & int(img[0, -1, 3]) & int(img[-1, 0, 3]), 0)
        self.assertGreater((img[:, :, 3] == 255).mean(), 0.9)
        center = img[img.shape[0] // 2, img.shape[1] // 2]
        self.assertEqual(list(center), [120, 90, 60, 255])
        # Pixel quadrati sul terreno.
        w, s, e, n = r["bbox"]
        mx = (e - w) * 111_320 * np.cos(np.radians((s + n) / 2)) / r["width"]
        my = (n - s) * 111_320 / r["height"]
        self.assertAlmostEqual(mx / my, 1.0, delta=0.01)

    def test_griglia_italiana_gauss_boaga(self):
        path = self.make(self.scene(), crs="EPSG:3003", transform=from_origin(1_700_000, 4_800_000, 0.5, 0.5))
        r = gt.read_geotiff(path)
        self.assert_near(self.spot_lonlat(r), "EPSG:3003", 1_700_000 + 60.25, 4_800_000 - 130.25, 0.4)
        self.assertAlmostEqual(r["geotiff"]["source_mpp"], 0.5, delta=0.005)

    def test_ritaglio_sull_area(self):
        path = self.make(self.scene())
        full = gt.read_geotiff(path)
        w, s, e, n = full["bbox"]
        area = [w + (e - w) * 0.2, s + (n - s) * 0.2, w + (e - w) * 0.5, s + (n - s) * 0.5]
        r = gt.read_geotiff(path, bbox=area)
        self.assertEqual(r["bbox"], area)
        self.assertEqual(r["ext"], "jpg")  # tutta dentro i dati: nessun buco
        self.assertTrue(r["geotiff"]["cropped"])
        self.assertAlmostEqual(r["width"] / full["width"], 0.3, delta=0.01)
        self.assert_near(self.spot_lonlat(r), "EPSG:32633", E0 + 120.5, N0 - 260.5, 0.6)
        with self.assertRaisesRegex(gt.GeoTiffError, "non copre"):
            gt.read_geotiff(path, bbox=[20, 10, 20.1, 10.1])

    def test_sedici_bit_e_infrarosso(self):
        # Riflettanze per 10000: suolo e, nella metà destra, vegetazione.
        data = np.zeros((4, 300, 300), np.uint16)
        data[:, :, :150] = np.array([1200, 1000, 800, 1500])[:, None, None]
        data[:, :, 150:] = np.array([400, 700, 300, 4000])[:, None, None]
        r = gt.read_geotiff(self.make(data, interp=["red", "green", "blue", "undefined"]))
        info = r["geotiff"]
        self.assertEqual((info["used_bands"], info["nir_band"]), ([1, 2, 3], 4))
        self.assertEqual(info["stretch"][0], 0.0)
        ndvi = compute_ndvi(decode(r["nir_bytes"])).astype(float) / 127.5 - 1
        h, w = ndvi.shape
        self.assertAlmostEqual(ndvi[h // 2, w // 4], 300 / 2700, delta=0.02)
        self.assertAlmostEqual(ndvi[h // 2, 3 * w // 4], 3600 / 4400, delta=0.02)
        # Verde del vero colore e infrarosso, tolti i guadagni, sono nella
        # stessa unità: è ciò che serve all'NDWI.
        green = decode(r["bytes"])[h // 2, 3 * w // 4, 1] / TRUE_COLOR_GAIN
        nir = decode(r["nir_bytes"])[h // 2, 3 * w // 4, 1] / info["nir_gain"]
        self.assertAlmostEqual((green - nir) / (green + nir), (700 - 4000) / 4700, delta=0.02)

    # Riflettanze di blu, verde, rosso e infrarosso: suolo e vegetazione.
    SOIL, PLANT = (0.10, 0.12, 0.16, 0.25), (0.03, 0.06, 0.04, 0.38)

    def bands_file(self, name, encode, names, tags=None, scale=None, offset=None):
        data = np.zeros((4, 200, 200), np.uint16)
        for k in range(4):
            data[k, :, :100], data[k, :, 100:] = encode(self.SOIL[k]), encode(self.PLANT[k])
        path = self.make(data, name=name, transform=from_origin(584_000.0, 4_539_000.0, 10.0, 10.0), tags=tags)
        with rasterio.open(path, "r+") as dst:
            for i, band in enumerate(names, 1):
                dst.set_band_description(i, band)
            if scale:
                dst.scales, dst.offsets = [scale] * 4, [offset] * 4
        return path

    def assert_indices(self, r):
        nir_red = decode(r["nir_bytes"])
        h, w = nir_red.shape[:2]
        ndvi = compute_ndvi(nir_red).astype(float) / 127.5 - 1
        for column, (_, green, red, nir) in ((w // 4, self.SOIL), (3 * w // 4, self.PLANT)):
            self.assertAlmostEqual(ndvi[h // 2, column], (nir - red) / (nir + red), delta=0.03)
            g = decode(r["bytes"])[h // 2, column, 1] / TRUE_COLOR_GAIN
            n = nir_red[h // 2, column, 1] / r["geotiff"]["nir_gain"]
            self.assertAlmostEqual((g - n) / (g + n), (green - nir) / (green + nir), delta=0.03)

    def test_scarto_radiometrico_tolto_dagli_indici(self):
        sentinel = lambda v: round(v * 10000) + 1000  # noqa: E731
        landsat = lambda v: round((v + 0.2) / 2.75e-5)  # noqa: E731
        s2 = ["B02", "B03", "B04", "B08"]
        for name, path, kw in (
                ("dichiarato", self.bands_file("d", sentinel, s2, scale=1e-4, offset=-0.1), {}),
                ("baseline", self.bands_file("b", sentinel, s2, tags={"PROCESSING_BASELINE": "05.10"}), {}),
                ("landsat dichiarato", self.bands_file("l", landsat, ["blue", "green", "red", "nir"], scale=2.75e-5, offset=-0.2), {}),
                ("landsat dai nomi", self.bands_file("n", landsat, ["SR_B2", "SR_B3", "SR_B4", "SR_B5"]), {"bands": [3, 2, 1], "nir_band": 4})):
            with self.subTest(name):
                r = gt.read_geotiff(path, **kw)
                self.assert_indices(r)
                self.assertGreater(r["geotiff"]["offset_removed"], 0)

    def test_senza_scarto_non_si_toglie_nulla(self):
        plain = lambda v: round(v * 10000)  # noqa: E731
        s2 = ["B02", "B03", "B04", "B08"]
        for name, path in (("vecchia baseline", self.bands_file("v", plain, s2, tags={"PROCESSING_BASELINE": "03.01"})),
                           ("nessuna indicazione", self.bands_file("z", plain, s2))):
            with self.subTest(name):
                r = gt.read_geotiff(path)
                self.assert_indices(r)
                self.assertFalse({"offset_removed", "index_note"} & set(r["geotiff"]))

    def test_scarto_sospetto_dichiarato(self):
        # Sembra Sentinel-2 recente ma non lo dice: non si corregge alla cieca.
        r = gt.read_geotiff(self.bands_file("s", lambda v: round(v * 10000) + 1000, ["B02", "B03", "B04", "B08"]))
        self.assertIn("scarto di 1000", r["geotiff"]["index_note"])
        self.assertNotIn("offset_removed", r["geotiff"])

    def test_sedici_bit_senza_infrarosso_usa_i_percentili(self):
        rng = np.random.default_rng(1)
        data = rng.integers(3000, 5000, (3, 200, 200)).astype(np.uint16)
        r = gt.read_geotiff(self.make(data))
        low, high = r["geotiff"]["stretch"]
        self.assertTrue(2990 < low < 3200 and 4800 < high < 5010, (low, high))
        self.assertIsNone(r["nir_bytes"])
        self.assertAlmostEqual(decode(r["bytes"])[60:140, 60:140, :3].mean(), 127, delta=6)

    def test_virgola_mobile_con_nan(self):
        data = np.linspace(0, 1, 200 * 200, dtype=np.float32).reshape(1, 200, 200)
        data[0, :50] = np.nan
        r = gt.read_geotiff(self.make(data, nodata=float("nan")))
        img = decode(r["bytes"])
        self.assertEqual(img[20, 100, 3], 0)
        self.assertEqual(img[150, 100, 3], 255)
        self.assertEqual(r["geotiff"]["used_bands"], [1])
        # Pochi NaN non dichiarati: bucano solo sé stessi, non rovinano il contrasto.
        data = np.random.default_rng(2).uniform(500, 2000, (3, 300, 300)).astype(np.float32)
        data[:, 100:103, 100:103] = np.nan
        r = gt.read_geotiff(self.make(data, name="pochi"))
        low, high = r["geotiff"]["stretch"]
        self.assertTrue(490 < low < 600 and 1900 < high < 2010, (low, high))
        img = decode(r["bytes"])
        h, w = img.shape[:2]  # lontano dai bordi, trasparenti perché l'UTM è ruotato
        self.assertTrue(0 < (img[h // 5:-h // 5, w // 5:-w // 5, 3] == 0).sum() < 100)
        self.assertAlmostEqual(img[150:250, 150:250, :3].mean(), 127, delta=6)

    def test_zone_senza_dati_da_nodata_alfa_e_maschera(self):
        base = self.scene()
        hole = (slice(200, 240), slice(200, 240))
        with_nodata = base.copy()
        with_nodata[(slice(None), *hole)] = 0
        alpha = np.full((1, 400, 400), 255, np.uint8)
        alpha[(0, *hole)] = 0
        for name, path in {
            "nodata": self.make(with_nodata, nodata=0, name="n"),
            "alfa": self.make(np.concatenate([base, alpha]), interp=["red", "green", "blue", "alpha"], name="a"),
            "maschera": self.make(base, mask=alpha[0], name="m"),
        }.items():
            with self.subTest(name):
                r = gt.read_geotiff(path)
                img = decode(r["bytes"])
                h, w = img.shape[:2]
                self.assertEqual(img[int(h * 0.55), int(w * 0.55), 3], 0)
                self.assertEqual(img[int(h * 0.4), int(w * 0.4), 3], 255)
                self.assertIsNone(r["geotiff"]["nir_band"])

    def test_bande_scelte_e_dichiarate(self):
        data = np.stack([np.full((100, 100), v, np.uint8) for v in (10, 20, 30, 40, 50)])
        declared = self.make(data, interp=["blue", "green", "red", "undefined", "undefined"], name="d")
        self.assertEqual(gt.read_geotiff(declared)["geotiff"]["used_bands"], [3, 2, 1])
        r = gt.read_geotiff(declared, bands=[5, 4, 1], nir_band=2)
        self.assertEqual(list(decode(r["bytes"])[50, 50][:3]), [10, 40, 50])
        self.assertEqual(decode(r["nir_bytes"])[50, 50, 1], 20)
        self.assertEqual(r["geotiff"]["nir_gain"], TRUE_COLOR_GAIN)
        with self.assertRaisesRegex(gt.GeoTiffError, "la 9 non esiste"):
            gt.read_geotiff(declared, bands=[9, 1, 1])

    def test_bande_descritte(self):
        def bands(names, count=None, interp=None):
            count = count or len(names)
            path = self.make(np.stack([np.full((80, 80), 10 * (i + 1), np.uint16) for i in range(count)]), name="b", interp=interp)
            with rasterio.open(path, "r+") as dst:
                for i, name in enumerate(names, 1):
                    dst.set_band_description(i, name)
            info = gt.read_geotiff(path)["geotiff"]
            return info["used_bands"], info["nir_band"]

        self.assertEqual(bands(["B02", "B03", "B04", "B08"]), ([3, 2, 1], 4))
        self.assertEqual(bands(["B08", "Red", "Green", "Blue"]), ([2, 3, 4], 1))
        self.assertEqual(bands(["B1", "B2", "B3", "B4"]), ([1, 2, 3], 4))
        self.assertEqual(bands(["Band 1", "Band 2", "Band 3", "Band 4"]), ([1, 2, 3], 4))
        self.assertEqual(bands(["B02", "B03", "B04", "B11"]), ([3, 2, 1], None))
        self.assertEqual(bands(["B02", "B03", "B04"], interp=["red", "green", "blue"]), ([3, 2, 1], None))

    def test_raster_mondiali_ritagliati(self):
        spot = [10.0, 35.0, 20.0, 45.0]
        west = [-110.0, 30.0, -100.0, 40.0]
        world = np.zeros((1, 1800, 3600), np.uint8)
        yy, xx = np.mgrid[0:1800, 0:3600]
        world[0] = ((xx // 10 + yy // 10) % 2) * 200 + 20  # scacchiera di un grado
        for name, crs, transform, shift in (
                ("lon/lat", "EPSG:4326", from_origin(-180, 90, 0.1, 0.1), 0),
                ("centrato sul punto", "EPSG:4326", from_origin(-180.05, 90.05, 0.1, 0.1), 0),
                ("0-360", "EPSG:4326", from_origin(0, 90, 0.1, 0.1), 180)):
            with self.subTest(name):
                path = self.make(world, crs=crs, transform=transform, name="mondo")
                for area in (spot, west):
                    r = gt.read_geotiff(path, bbox=area)
                    for got, wanted in zip(r["bbox"], area):
                        self.assertAlmostEqual(got, wanted, places=6)
                    img = decode(r["bytes"])
                    h, w = img.shape[:2]
                    for fx, fy in ((0.25, 0.25), (0.75, 0.25), (0.25, 0.75)):
                        lon, lat = area[0] + fx * 10, area[3] - fy * 10
                        column = int(((lon - transform.c) % 360) // 0.1)
                        expected = world[0, int((transform.f - lat) // 0.1), column]
                        self.assertAlmostEqual(int(img[int(fy * h), int(fx * w), 0]), int(expected), delta=6)
                with self.assertRaisesRegex(gt.GeoTiffError, "poli|fuori scala"):
                    gt.read_geotiff(path)
        edge = 20037508.342789244
        path = self.make(world[:, :1800, :1800], crs="EPSG:3857", transform=from_origin(-edge, edge, edge / 900, edge / 900), name="merc")
        self.assertEqual(gt.read_geotiff(path)["geotiff"]["crs"], "EPSG:3857")
        self.assertTrue(gt.read_geotiff(path, bbox=[-20, 20, 30, 60])["geotiff"]["cropped"])

    def test_troppi_pixel_da_leggere(self):
        with mock.patch.object(gt, "MAX_READ_PIXELS", 100_000), self.assertRaisesRegex(gt.GeoTiffError, "troppo grande da ridurre"):
            gt.read_geotiff(self.make(self.scene()))

    def test_zero_bianco(self):
        data = np.full((1, 100, 100), 30, np.uint8)
        r = gt.read_geotiff(self.make(data, photometric="MINISWHITE"))
        self.assertAlmostEqual(int(decode(r["bytes"])[50, 50, 0]), 225, delta=2)

    def test_tavolozza(self):
        data = np.zeros((1, 100, 100), np.uint8)
        data[0, :, 50:] = 7
        r = gt.read_geotiff(self.make(data, colormap={0: (200, 10, 20, 255), 7: (5, 100, 250, 255)}))
        img = decode(r["bytes"])
        self.assertEqual(list(img[50, 20][:3]), [20, 10, 200])
        self.assertEqual(list(img[50, 80][:3]), [250, 100, 5])

    def test_file_grande_si_riduce(self):
        old = gt.MAX_IMAGE_PIXELS
        gt.MAX_IMAGE_PIXELS = 40_000
        try:
            for name, overviews in {"senza": None, "con": [2, 4]}.items():
                with self.subTest(name):
                    path = self.make(self.scene(1200, spot=(400, 800)), overviews=overviews, name=name)
                    r = gt.read_geotiff(path)
                    self.assertLessEqual(r["width"] * r["height"], 40_000)
                    self.assertAlmostEqual(r["geotiff"]["source_mpp"], 1.0, delta=0.005)
                    # La macchia di 9 m resta dov'era, entro un pixel ridotto (6 m).
                    img = decode(r["bytes"]).astype(int)
                    y, x = np.unravel_index(np.argmax(img[:, :, 2]), img.shape[:2])
                    w, s, e, n = r["bbox"]
                    at = (w + (x + 0.5) / r["width"] * (e - w), n - (y + 0.5) / r["height"] * (n - s))
                    self.assert_near(at, "EPSG:32633", E0 + 400.5, N0 - 800.5, 8)
        finally:
            gt.MAX_IMAGE_PIXELS = old

    def test_sistema_di_coordinate_mancante(self):
        path = self.make(self.scene(), crs=None)
        with self.assertRaisesRegex(gt.GeoTiffError, "codice EPSG"):
            gt.read_geotiff(path)
        r = gt.read_geotiff(path, epsg=32633)
        self.assert_near(self.spot_lonlat(r), "EPSG:32633", E0 + 120.5, N0 - 260.5, 0.6)
        with self.assertRaisesRegex(gt.GeoTiffError, "sconosciuto"):
            gt.read_geotiff(path, epsg=999_999)
        local = self.make(self.scene(), crs=rasterio.crs.CRS.from_wkt('LOCAL_CS["rilievo",UNIT["metre",1]]'), name="locale")
        with self.assertRaisesRegex(gt.GeoTiffError, "codice EPSG"):
            gt.read_geotiff(local)
        r = gt.read_geotiff(local, epsg=32633)
        self.assert_near(self.spot_lonlat(r), "EPSG:32633", E0 + 120.5, N0 - 260.5, 0.6)

    def test_punti_di_controllo(self):
        path = self.dir / "gcp.upload"
        gcps = [rasterio.control.GroundControlPoint(row=r, col=c, x=E0 + c, y=N0 - r)
                for r, c in ((0, 0), (0, 400), (400, 400), (400, 0))]
        with rasterio.open(path, "w", driver="GTiff", width=400, height=400, count=3, dtype="uint8") as dst:
            dst.write(self.scene())
            dst.gcps = (gcps, rasterio.crs.CRS.from_epsg(32633))
        r = gt.read_geotiff(path)
        # Punti che nessuna trasformazione lineare può seguire: si rifiuta, non si approssima.
        bent = [rasterio.control.GroundControlPoint(row=r_, col=c, x=E0 + c + (c - 200) ** 2 / 800, y=N0 - r_)
                for r_ in (0, 200, 400) for c in (0, 200, 400)]
        path2 = self.dir / "gcp2.upload"
        with rasterio.open(path2, "w", driver="GTiff", width=400, height=400, count=3, dtype="uint8") as dst:
            dst.write(self.scene())
            dst.gcps = (bent, rasterio.crs.CRS.from_epsg(32633))
        with self.assertRaisesRegex(gt.GeoTiffError, "ortorettificato"):
            gt.read_geotiff(path2)
        self.assert_near(self.spot_lonlat(r), "EPSG:32633", E0 + 120.5, N0 - 260.5, 0.6)

    def test_date_e_attribuzione(self):
        r = gt.read_geotiff(self.make(self.scene(), tags={
            "TIFFTAG_DATETIME": "2026:03:02 10:00:00", "TIFFTAG_COPYRIGHT": "Regione\nLazio"}))
        # La data di scrittura del file non è la data della ripresa.
        self.assertIsNone(r["geotiff"]["acquisition_date"])
        self.assertEqual(r["geotiff"]["file_date"], "2026:03:02 10:00:00")
        self.assertEqual(r["geotiff"]["attribution"], "Regione Lazio")
        for raw, expected in {"2024-05-17T09:50:31Z": "2024-05-17", "20240517": "2024-05-17", "ieri": None}.items():
            got = gt.read_geotiff(self.make(self.scene(), tags={"ACQUISITION_DATE": raw}))
            self.assertEqual(got["geotiff"]["acquisition_date"], expected)

    def test_rifiuti_con_spiegazione(self):
        fake = self.dir / "x.upload"
        fake.write_text('<VRTDataset rasterXSize="1" rasterYSize="1"></VRTDataset>')
        with self.assertRaisesRegex(gt.GeoTiffError, "non è un TIFF"):
            gt.read_geotiff(fake)
        with self.assertRaisesRegex(gt.GeoTiffError, "non è georiferito"):
            gt.read_geotiff(self.make(self.scene(), crs=None, transform=False))
        with self.assertRaisesRegex(gt.GeoTiffError, "complessi"):
            gt.read_geotiff(self.make(self.scene().astype(np.complex64)))
        good = self.make(self.scene(), name="t").read_bytes()
        cut = self.dir / "cut"
        cut.write_bytes(good[:len(good) // 3])
        with self.assertRaisesRegex(gt.GeoTiffError, "incompleto"):
            gt.read_geotiff(cut)
        with self.assertRaisesRegex(gt.GeoTiffError, "antimeridiano|fuori"):
            gt.read_geotiff(self.make(self.scene(), crs="EPSG:4326", transform=from_origin(179.9, 10, 0.01, 0.01)))

    def test_export_esatto_anche_ruotato(self):
        rng = np.random.default_rng(3)
        img = rng.integers(0, 255, (60, 90, 3), np.uint8)
        source = self.dir / "a.png"
        cv2.imwrite(str(source), img)
        affine = [12.5, 0.01, 0.002, 41.9, 0.0015, -0.008]
        out = self.dir / "a.tif"
        self.assertEqual(gt.write_geotiff(source, out, affine, {"SOURCE": "prova\nx", "SHA256": "ab"}),
                         {"width": 90, "height": 60, "bands": 3})
        with rasterio.open(out) as src:
            self.assertEqual(src.crs.to_epsg(), 4326)
            np.testing.assert_array_equal(src.read(), img[:, :, ::-1].transpose(2, 0, 1))
            for fx, fy in ((0, 0), (1, 0), (0, 1), (0.3, 0.8)):
                lon, lat = src.xy(fy * 60, fx * 90, offset="ul")
                self.assertAlmostEqual(lon, 12.5 + 0.01 * fx + 0.002 * fy, places=12)
                self.assertAlmostEqual(lat, 41.9 + 0.0015 * fx - 0.008 * fy, places=12)
            self.assertEqual(src.tags()["SOURCE"], "prova x")
        self.assertEqual(sorted(p.name for p in self.dir.iterdir()), ["a.png", "a.tif"])

    def test_export_con_trasparenza_e_andata_e_ritorno(self):
        img = np.dstack([self.scene().transpose(1, 2, 0)[:, :, ::-1], np.full((400, 400), 255, np.uint8)])
        img[:50, :, 3] = 0
        source = self.dir / "b.png"
        cv2.imwrite(str(source), img)
        out = self.dir / "b.tif"
        side = 400 / 111_320
        gt.write_geotiff(source, out, [10.0, side / np.cos(np.radians(45)), 0, 45.0, 0, -side])
        r = gt.read_geotiff(out)
        back = decode(r["bytes"])
        self.assertEqual(back.shape[2], 4)
        self.assertEqual((back[10, 200, 3], back[200, 200, 3]), (0, 255))
        lon, lat = self.spot_lonlat(r)
        self.assertAlmostEqual((lon - 10) * 111_320 * np.cos(np.radians(45)), 120.5, delta=0.6)
        self.assertAlmostEqual((45 - lat) * 111_320, 260.5, delta=0.6)


if __name__ == "__main__":
    unittest.main()
