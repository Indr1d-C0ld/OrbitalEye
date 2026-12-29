"""Falsi cambiamenti: soglia automatica, risoluzioni diverse, zone senza dati e
nuvole. Ogni caso confronta una scena con sé stessa, quindi deve dare quasi
zero, e verifica che un oggetto comparso davvero resti visibile."""
import unittest
from unittest import mock

import numpy as np

from . import _env  # noqa: F401
import cv2
from fastapi import HTTPException

from app.config import settings
from app.core import clouds
from app.core.diff import MIN_AUTO_THRESHOLD, apply_threshold, clean_mask, compute_diff, effective_threshold
from app.core.sentinelhub_client import _EVALSCRIPT_RED_NIR
from app.routers import analysis
from app.routers.analysis import CompareRequest, ControlPoint, SpectralViewRequest, compare, spectral_view
from .test_registration import grid, terrain


def scene(seed=1, size=400):
    """Terreno con trama a più scale, come una ripresa vera."""
    rng = np.random.default_rng(seed)
    img = np.zeros((size, size, 3), np.float32)
    for cells, amp in ((8, 40), (40, 25), (133, 18), (size, 10)):
        layer = rng.normal(0, amp, (cells, cells, 3)).astype(np.float32)
        img += cv2.resize(layer, (size, size), interpolation=cv2.INTER_CUBIC)
    return np.clip(img + 120, 0, 255).astype(np.uint8)


def with_object(img):
    out = img.copy()
    cv2.rectangle(out, (200, 200), (239, 239), (250, 250, 250), -1)
    return out


def noisy(img, sigma=4.0, seed=3):
    rng = np.random.default_rng(seed)
    return np.clip(img.astype(np.float32) + rng.normal(0, sigma, img.shape), 0, 255).astype(np.uint8)


def ratio(a, b, method="ssim", otsu=False, valid=None, **kw):
    dm = compute_diff(a, b, method, mpp_x=1.0, mpp_y=1.0, valid_mask=valid, **kw)
    m = clean_mask(apply_threshold(dm, 30, otsu, valid, method), 3, 1, 2, 40)
    return np.count_nonzero(m) / m.size, m


class AutoThresholdTest(unittest.TestCase):
    def test_nessun_cambiamento_non_diventa_cambiamento(self):
        a = scene()
        for method in MIN_AUTO_THRESHOLD:
            self.assertLess(ratio(a, noisy(a), method, otsu=True)[0], 0.01, method)

    def test_un_cambiamento_vero_resta(self):
        a = scene()
        for method in MIN_AUTO_THRESHOLD:
            _, m = ratio(a, with_object(noisy(a)), method, otsu=True)
            self.assertGreater(np.count_nonzero(m[200:240, 200:240]) / 1600, 0.6, method)

    def test_soglia_manuale_rispettata(self):
        # Il minimo riguarda solo la scelta automatica.
        dm = np.full((20, 20), 10, np.uint8)
        self.assertEqual(effective_threshold(dm, 5, False, None, "ssim"), 5)
        self.assertEqual(np.count_nonzero(apply_threshold(dm, 5, False, None, "ssim")), 400)


class ResolutionTest(unittest.TestCase):
    def test_stessa_scena_a_meta_risoluzione(self):
        a = scene()
        low = cv2.resize(cv2.resize(a, (200, 200), interpolation=cv2.INTER_AREA), (400, 400), interpolation=cv2.INTER_LINEAR)
        self.assertGreater(ratio(a, low)[0], 0.1)  # senza sapere le risoluzioni
        self.assertLess(ratio(a, low, res_a_m=1.0, res_b_m=2.0)[0], 0.01)
        self.assertLess(ratio(low, a, res_a_m=2.0, res_b_m=1.0)[0], 0.01)

    def test_oggetto_visibile_anche_con_risoluzioni_diverse(self):
        a = scene()
        low = cv2.resize(cv2.resize(with_object(a), (200, 200), interpolation=cv2.INTER_AREA), (400, 400))
        _, m = ratio(a, low, res_a_m=1.0, res_b_m=2.0)
        self.assertGreater(np.count_nonzero(m[200:240, 200:240]) / 1600, 0.5)

    def test_risoluzioni_uguali_o_ignote_non_toccano_nulla(self):
        a, b = scene(), with_object(scene())
        base = compute_diff(a, b, "ssim", mpp_x=1.0, mpp_y=1.0)
        for kw in ({"res_a_m": 1.0, "res_b_m": 1.1}, {"res_a_m": None, "res_b_m": 2.0}):
            self.assertTrue(np.array_equal(base, compute_diff(a, b, "ssim", mpp_x=1.0, mpp_y=1.0, **kw)))


class NodataTest(unittest.TestCase):
    def test_nessuna_cornice_attorno_a_un_vuoto(self):
        a = scene()
        b = a.copy()
        valid = np.full(a.shape[:2], 255, np.uint8)
        b[100:200, 100:200] = 0
        valid[100:200, 100:200] = 0
        for method in ("ssim", "absdiff", "robust"):
            self.assertEqual(ratio(a, b, method, valid=valid)[0], 0.0, method)


def store(**images):
    for name, img in images.items():
        cv2.imwrite(str(settings.raw_dir / f"{name}.png"), img)


def geo(w, h, to_b):
    return [ControlPoint(ax=ax, ay=ay, bx=bx, by=by) for ax, ay, bx, by in grid(w, h, to_b)]


class SameSceneTest(unittest.TestCase):
    """Il confronto intero di una scena con sé stessa, inquadrata in altro modo."""

    def changed(self, **kw):
        r = compare(CompareRequest(capture_a_path="raw/sa.png", capture_b_path="raw/sb.png", mpp_x=2, mpp_y=2, **kw))
        return r["stats"]["changed_ratio"], r

    def test_inquadratura_spostata_senza_coordinate(self):
        big = terrain(1100, 1200)
        store(sa=big[100:900, 100:1000], sb=big[250:1050, 300:1200])
        ratio_, r = self.changed()
        self.assertLess(ratio_, 0.01)
        self.assertFalse(r["registration"]["doubtful"])

    def test_b_molto_piu_larga(self):
        big = terrain(1200, 1600)
        store(sa=big[400:700, 600:1000], sb=big)
        self.assertLess(self.changed(geo_points=geo(400, 300, lambda x, y: (x + 600, y + 400)))[0], 0.01)

    def test_sedici_bit_con_la_stessa_scala(self):
        # Dati a 12 bit; in B un solo riflesso supera 4095.
        a = np.minimum(terrain(300, 300).astype(np.uint16) * 16, 4000)
        b = a.copy()
        b[150, 150] = 4200
        store(sa=a, sb=b)
        for method in ("ssim", "absdiff"):
            self.assertLess(self.changed(align=False, diff_method=method)[0], 0.01, method)


class CompareSlotsTest(unittest.TestCase):
    def setUp(self):
        store(sa=scene(size=120), sb=scene(size=120))
        self.req = CompareRequest(capture_a_path="raw/sa.png", capture_b_path="raw/sb.png", align=False)

    def test_troppi_confronti_insieme(self):
        taken = [analysis._compare_slots.acquire(blocking=False) for _ in range(analysis.MAX_COMPARES)]
        try:
            self.assertTrue(all(taken))
            with mock.patch.object(analysis, "COMPARE_WAIT_S", 0.05), self.assertRaises(HTTPException) as ctx:
                compare(self.req)
            self.assertEqual(ctx.exception.status_code, 503)
        finally:
            for _ in filter(None, taken):
                analysis._compare_slots.release()

    def test_il_posto_si_libera_anche_dopo_un_errore(self):
        bad = self.req.model_copy(update={"capture_a_path": "raw/assente.png"})
        with mock.patch.object(analysis, "COMPARE_WAIT_S", 0.05):
            for _ in range(analysis.MAX_COMPARES + 1):
                with self.assertRaises(HTTPException) as ctx:
                    compare(bad)
                self.assertEqual(ctx.exception.status_code, 404)
            self.assertIn("stats", compare(self.req))


class SpectralNodataTest(unittest.TestCase):
    def test_zone_senza_dati_trasparenti(self):
        nir = np.zeros((80, 80, 4), np.uint8)
        nir[20:] = (128, 97, 10, 255)
        tc = np.zeros((80, 80, 4), np.uint8)
        tc[:, 20:] = (20, 40, 20, 255)
        store(vn=nir, vt=tc, vs=nir, pn=nir[:, :, :3], pt=tc[:, :, :3])
        for mode in ("ndvi", "ndwi", "false_color_ir", "nbr"):
            r = spectral_view(SpectralViewRequest(true_color_path="raw/vt.png", nir_red_path="raw/vn.png", swir_path="raw/vs.png", mode=mode))
            out = cv2.imread(str(settings.storage_root / r["relative_path"]), cv2.IMREAD_UNCHANGED)
            self.assertEqual([int(out[y, x, 3]) for y, x in ((10, 50), (50, 10), (50, 50))], [0, 0, 255], mode)
        # Senza trasparenza nei file la vista resta com'era.
        r = spectral_view(SpectralViewRequest(true_color_path="raw/pt.png", nir_red_path="raw/pn.png", mode="ndvi"))
        self.assertEqual(cv2.imread(str(settings.storage_root / r["relative_path"]), cv2.IMREAD_UNCHANGED).shape[2], 3)


class CloudTest(unittest.TestCase):
    """Il confronto intero, dai file, come lo chiama il webapp."""

    @classmethod
    def setUpClass(cls):
        cls.a = scene(size=400)
        cls.b = noisy(cls.a, 2.0)
        soft = np.zeros((400, 400), np.float32)
        cv2.circle(soft, (120, 120), 60, 1, -1)
        soft = cv2.GaussianBlur(soft, (0, 0), 6)[..., None]
        cls.b = (cls.b * (1 - soft) + 240 * soft).astype(np.uint8)
        cls.b = with_object(cls.b)
        nir = np.zeros((400, 400, 4), np.uint8)
        nir[..., 0], nir[..., 1], nir[..., 2], nir[..., 3] = 128, 90, 60, 255
        cv2.circle(nir, (120, 120), 62, (255, 90, 60, 255), -1)
        old = nir.copy()
        old[..., 0] = 0
        full = nir.copy()
        full[..., 0] = 255
        for name, img in (("a", cls.a), ("b", cls.b), ("b_nir", nir), ("old_nir", old), ("full_nir", full)):
            cv2.imwrite(str(settings.raw_dir / f"{name}.png"), img)

    def run_compare(self, **kw):
        return compare(CompareRequest(capture_a_path="raw/a.png", capture_b_path="raw/b.png", mpp_x=10, mpp_y=10,
                                      align=False, **kw))

    def test_la_nuvola_e_esclusa_e_dichiarata(self):
        plain = self.run_compare()
        masked = self.run_compare(cloud_b_path="raw/b_nir.png")
        self.assertGreater(plain["stats"]["changed_ratio"], 0.05)
        # Resta il solo oggetto comparso: 40×40 px.
        self.assertEqual(len(masked["regions"]), 1)
        self.assertAlmostEqual(masked["regions"][0]["cx"], 219.5, delta=3)
        self.assertGreater(masked["stats"]["cloud_excluded_ratio"], 0.07)
        self.assertNotIn("cloud_excluded_ratio", plain["stats"])
        self.assertEqual(masked["stats"]["threshold_used"], 30)

    def test_limitato_a_una_zona(self):
        # La nuvola è a 120,120; l'oggetto comparso a 219,219.
        around = [[0.45, 0.45], [0.65, 0.45], [0.65, 0.65], [0.45, 0.65]]
        r = self.run_compare(zone=around)
        self.assertEqual(len(r["regions"]), 1)
        self.assertAlmostEqual(r["stats"]["total_pixels"], 80 * 80, delta=200)
        self.assertGreater(r["stats"]["changed_ratio"], self.run_compare()["stats"]["changed_ratio"])
        # Zona senza nuvole: niente da dichiarare, anche se altrove ce ne sono.
        self.assertEqual(self.run_compare(zone=around, cloud_b_path="raw/b_nir.png")["stats"]["cloud_excluded_ratio"], 0)
        with self.assertRaises(HTTPException) as ctx:
            self.run_compare(zone=[[2, 2], [3, 2], [3, 3]])
        self.assertEqual(ctx.exception.status_code, 400)

    def test_file_vecchi_o_mancanti_non_fermano_il_confronto(self):
        for path in ("raw/old_nir.png", "raw/assente.png", "../fuori.png"):
            self.assertNotIn("cloud_excluded_ratio", self.run_compare(cloud_b_path=path)["stats"])

    def test_area_tutta_coperta(self):
        # Prima il risultato era "0% cambiato".
        with self.assertRaises(HTTPException) as ctx:
            self.run_compare(cloud_a_path="raw/full_nir.png")
        self.assertEqual(ctx.exception.status_code, 400)
        self.assertIn("nuvole", ctx.exception.detail)

    def test_margine_attorno_alla_nuvola(self):
        clear = clouds.clear_mask(settings.raw_dir / "b_nir.png", 10.0)
        self.assertEqual(clear[120, 120 + 66], 0)   # 62 px di nuvola + 6 di margine
        self.assertEqual(clear[120, 120 + 72], 255)

    def test_margine_con_la_scala_di_b(self):
        # A a 2 m per pixel, B a 10: il margine di 60 m sono 6 pixel di B, non 30.
        cv2.imwrite(str(settings.raw_dir / "fine.png"), cv2.resize(self.a, (2000, 2000), interpolation=cv2.INTER_CUBIC))
        seen = []
        real = clouds.clear_mask

        def spy(path, mpp=None):
            seen.append(mpp)
            return real(path, mpp)

        for kw in ({"geo_points": geo(2000, 2000, lambda x, y: (x / 5, y / 5))}, {"align": False}):
            with mock.patch.object(clouds, "clear_mask", spy):
                compare(CompareRequest(capture_a_path="raw/fine.png", capture_b_path="raw/b.png", mpp_x=2, mpp_y=2,
                                       cloud_b_path="raw/b_nir.png", diff_method="robust", **kw))
            self.assertAlmostEqual(seen.pop(), 10.0, delta=0.1)

    def test_evalscript_chiede_le_stesse_classi_del_catalogo(self):
        self.assertIn('"SCL"', _EVALSCRIPT_RED_NIR)
        self.assertIn("[3, 8, 9, 10]", _EVALSCRIPT_RED_NIR)


if __name__ == "__main__":
    unittest.main()
