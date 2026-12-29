"""Allineamento: dalle coordinate (register_geo) e dalle immagini."""
import unittest
from unittest import mock

import cv2
import numpy as np

from . import _env  # noqa: F401
from app.core import registration
from app.core.registration import b_pixels, frac_homography, register_auto, register_geo, register_images, register_with_points


def textured(h=400, w=400, seed=1):
    rng = np.random.default_rng(seed)
    base = rng.integers(0, 255, (h // 8, w // 8, 3), dtype=np.uint8)
    import cv2
    img = cv2.resize(base, (w, h), interpolation=cv2.INTER_CUBIC)
    for i in range(0, w, 40):  # strutture riconoscibili
        cv2.rectangle(img, (i, i // 2), (i + 15, i // 2 + 25), (255, 255, 255), -1)
    return img


def terrain(h, w, seed=5):
    """Terreno con trama fine e dettagli sparsi, tutti diversi: qualcosa a cui
    agganciarsi in ogni punto, come in una ripresa vera."""
    rng = np.random.default_rng(seed)
    img = np.zeros((h, w, 3), np.float32)
    for step, amp in ((120, 45), (30, 25), (6, 25), (2, 12)):
        layer = rng.normal(0, amp, (h // step + 2, w // step + 2, 3)).astype(np.float32)
        img += cv2.resize(layer, (w, h), interpolation=cv2.INTER_CUBIC)
    img = np.clip(img + 115, 0, 255).astype(np.uint8)
    for _ in range(h * w // 4000):
        x, y, a, b = (int(v) for v in (rng.integers(0, w), rng.integers(0, h), rng.integers(6, 30), rng.integers(6, 30)))
        cv2.rectangle(img, (x, y), (x + a, y + b), tuple(int(c) for c in rng.integers(0, 255, 3)), -1)
    return img


def grid(w, h, to_b):
    """Punti (ax, ay, bx, by) come li manda il webapp, contati dal bordo."""
    return [(x * w, y * h, *to_b(x * w, y * h)) for y in (0.1, 0.3, 0.5, 0.7, 0.9) for x in (0.1, 0.3, 0.5, 0.7, 0.9)]


def worst_error(result, w, h, to_a, size_b):
    """Scarto massimo, in pixel di A, su nove punti di B dentro ad A."""
    f = np.array(frac_homography(result, w, h))
    out = 0.0
    for fy in (0.15, 0.5, 0.7):
        for fx in (0.15, 0.5, 0.7):
            p = f @ (fx, fy, 1)
            x, y = to_a(fx * size_b[0], fy * size_b[1])
            out = max(out, float(np.hypot(p[0] / p[2] * w - x, p[1] / p[2] * h - y)))
    return out


class RefineTest(unittest.TestCase):
    """La rifinitura è una sola per tutti i metodi e non peggiora mai."""

    def test_inquadratura_spostata_senza_coordinate(self):
        # I bordi vuoti di B entravano nella correlazione e trascinavano via di
        # parecchi pixel un allineamento già esatto.
        big = terrain(1100, 1200)
        a, b = big[100:900, 100:1000], big[250:1050, 300:1200]
        r = register_images(a, b)
        self.assertIn(r.method, ("orb", "orb+ecc"))
        self.assertLess(worst_error(r, 900, 800, lambda x, y: (x + 200, y + 150), (900, 800)), 1.0)
        self.assertFalse(r.doubtful)

    def test_correzione_misurata_agli_angoli(self):
        # Contenuto ruotato di 3 gradi attorno all'angolo: lì lo spostamento è
        # zero, all'angolo opposto è 47 pixel, ben oltre il tetto di 18.
        big = terrain(1000, 1000)
        turn = cv2.getRotationMatrix2D((0, 0), 3, 1)
        a, b = big[:640, :640], cv2.warpAffine(big, turn, (640, 640))
        r = register_geo(a, b, grid(640, 640, lambda x, y: (x, y)))
        self.assertEqual(r.method, "geo")

    def test_lavora_su_immagini_ridotte(self):
        a = terrain(600, 700)
        b = cv2.warpAffine(a, np.float32([[1, 0, 5], [0, 1, -4]]), (700, 600), borderMode=cv2.BORDER_REFLECT)
        sides = []
        real = cv2.findTransformECC

        def spy(x, y, *args):
            sides.append(max(x.shape))
            return real(x, y, *args)

        with mock.patch.object(registration, "ECC_MAX_SIDE", 350), mock.patch.object(cv2, "findTransformECC", spy):
            r = register_geo(a, b, grid(700, 600, lambda x, y: (x, y)))
        self.assertEqual((r.method, max(sides)), ("geo+ecc", 350))
        self.assertLess(worst_error(r, 700, 600, lambda x, y: (x - 5, y + 4), (700, 600)), 0.7)

    def test_punti_dell_analista(self):
        # Clic imprecisi di 3 pixel: la rifinitura li corregge.
        a = terrain(600, 700)
        b = cv2.warpAffine(a, np.float32([[1, 0, 20], [0, 1, 10]]), (700, 600))
        points = [(x, y, x + 23, y + 8) for x, y in ((60, 60), (600, 60), (600, 500), (60, 500))]
        r = register_with_points(a, b, points)
        self.assertEqual(r.method, "manual-homography")
        self.assertLess(worst_error(r, 700, 600, lambda x, y: (x - 20, y - 10), (700, 600)), 0.7)
        # Fra immagini che non si somigliano i punti restano quelli indicati.
        r = register_with_points(a, terrain(600, 700, seed=99), points)
        self.assertLess(worst_error(r, 700, 600, lambda x, y: (x - 23, y - 8), (700, 600)), 0.01)


class SingleWarpTest(unittest.TestCase):
    """B si ricampiona una volta sola, dalla sua piena risoluzione."""

    def setUp(self):
        self.big = terrain(1200, 1600)
        self.a = self.big[400:700, 600:1000]

    def test_b_molto_piu_larga_resta_nitida(self):
        points = grid(400, 300, lambda x, y: (x + 600, y + 400))
        for name, r in (("coordinate", register_geo(self.a, self.big, points)),
                        ("punti", register_with_points(self.a, self.big, points)),
                        ("tre punti", register_with_points(self.a, self.big, [points[0], points[4], points[22]]))):
            with self.subTest(name):
                self.assertLess(np.abs(r.aligned[10:-10, 10:-10].astype(int) - self.a[10:-10, 10:-10]).mean(), 1.0)

    def test_b_piu_fitta_si_media(self):
        # Quattro pixel di B per uno di A: senza media l'interpolazione ne
        # guarderebbe uno su quattro.
        small = cv2.resize(self.big, (400, 300), interpolation=cv2.INTER_AREA)
        r = register_geo(small, self.big, grid(400, 300, lambda x, y: (x * 4, y * 4)))
        self.assertLess(np.abs(r.aligned.astype(int) - small).mean(), 1.0)

    def test_maschere_e_bande_seguono_b(self):
        points = grid(400, 300, lambda x, y: (x + 600, y + 400))
        r = register_geo(self.a, self.big, points)
        # Le bande possono avere un'altra griglia: qui la metà dei pixel.
        band = np.zeros((600, 800, 3), np.uint8)
        band[250:300, 350:400] = (10, 20, 30)  # in B: 700-800, 500-600; in A: 100-200, 100-200
        out = r.warp_like(band)
        self.assertEqual(out.shape, (300, 400, 3))
        ys, xs = np.nonzero(out[:, :, 0])
        self.assertEqual((xs.min(), xs.max(), ys.min(), ys.max()), (100, 199, 100, 199))
        self.assertEqual(out[150, 150].tolist(), [10, 20, 30])

    def test_scala_di_b(self):
        r = register_geo(self.a, self.big, grid(400, 300, lambda x, y: (x + 600, y + 400)))
        self.assertAlmostEqual(b_pixels(r, self.a.shape, self.big.shape), 1.0, places=2)
        self.assertAlmostEqual(b_pixels(None, (300, 400), (1200, 1600)), 0.25, places=6)


class PlausibleTest(unittest.TestCase):
    """Dalle sole immagini può uscire un'omografia qualunque."""

    def register(self, homography, inliers, a, b):
        with mock.patch.object(registration, "_orb_homography", return_value=(np.array(homography, float), inliers)):
            return register_images(a, b)

    def test_deformazione_impossibile_scartata(self):
        a, b = terrain(400, 500), terrain(400, 500, seed=8)
        for name, h in (("prospettiva", [[1, 0, 0], [0, 1, 0], [0.0012, 0, 1]]), ("schiacciata", [[1, 0, 0], [0, 0.4, 100], [0, 0, 1]]),
                        ("specchiata", [[-1, 0, 499], [0, 1, 0], [0, 0, 1]])):
            with self.subTest(name):
                r = self.register(h, 15, a, b)
                self.assertEqual((r.method, r.success), ("none", False))

    def test_luoghi_diversi_non_dichiarati_allineati(self):
        r = self.register(np.eye(3), 15, terrain(400, 500), terrain(400, 500, seed=8))
        self.assertEqual(r.method, "none")

    def test_somiglianza_scarsa_dichiarata_dubbia(self):
        a = terrain(400, 500)
        mixed = cv2.addWeighted(a, 0.18, terrain(400, 500, seed=8), 0.82, 0)
        r = self.register(np.eye(3), 90, a, mixed)
        self.assertTrue(r.success and r.doubtful)
        self.assertLessEqual(r.confidence, 0.3)
        self.assertFalse(self.register(np.eye(3), 90, a, a.copy()).doubtful)

    def test_prospettiva_vera_con_tanti_abbinamenti(self):
        a = terrain(400, 500)
        h = np.array([[1, 0, 0], [0, 1, 0], [0.0006, 0, 1]])
        b = cv2.warpPerspective(a, np.linalg.inv(h), (500, 400))
        self.assertTrue(self.register(h, 40, a, b).doubtful)
        self.assertFalse(self.register(h, 400, a, b).doubtful)

    def test_nel_dubbio_valgono_le_coordinate(self):
        a = terrain(400, 500)
        mixed = cv2.addWeighted(cv2.warpAffine(a, np.float32([[1, 0, 60], [0, 1, 40]]), (500, 400)), 0.18, terrain(400, 500, seed=8), 0.82, 0)
        with mock.patch.object(registration, "_orb_homography", return_value=(np.array([[1, 0, -60], [0, 1, -40], [0, 0, 1.0]]), 30)):
            self.assertTrue(register_images(a, mixed).doubtful)
            r = register_auto(a, mixed, grid(500, 400, lambda x, y: (x, y)))
        self.assertTrue(r.method.startswith("geo"))


class RegisterGeoTest(unittest.TestCase):
    def test_spostamento_noto_recuperato_dalle_coordinate(self):
        a = textured()
        # B è A spostata di 30 px a destra e 10 in basso: il punto (x, y) di A
        # è in (x+30, y+10) di B.
        import cv2
        m = np.float32([[1, 0, 30], [0, 1, 10]])
        b = cv2.warpAffine(a, m, (400, 400))
        pts = [(x, y, x + 30, y + 10) for x in (40, 200, 360) for y in (40, 200, 360)]
        r = register_geo(a, b, pts, refine=False)
        self.assertEqual(r.method, "geo")
        diff = np.abs(r.aligned[60:340, 60:340].astype(int) - a[60:340, 60:340].astype(int)).mean()
        self.assertLess(diff, 3.0)

    def test_rifinitura_corregge_un_piccolo_scarto(self):
        a = textured()
        import cv2
        b = cv2.warpAffine(a, np.float32([[1, 0, 33], [0, 1, 12]]), (400, 400))
        # Coordinate imprecise di 3 px e 2 px (georeferenza delle fonti).
        pts = [(x, y, x + 30, y + 10) for x in (40, 200, 360) for y in (40, 200, 360)]
        r = register_geo(a, b, pts, refine=True)
        self.assertEqual(r.method, "geo+ecc")
        diff = np.abs(r.aligned[60:340, 60:340].astype(int) - a[60:340, 60:340].astype(int)).mean()
        self.assertLess(diff, 5.0)

    def test_aree_disgiunte_rifiutate(self):
        a = textured()
        pts = [(x, y, x + 2000, y) for x in (40, 200, 360) for y in (40, 200, 360)]
        with self.assertRaises(ValueError):
            register_geo(a, textured(seed=2), pts)


    def test_punti_in_fila_rifiutati(self):
        a = textured()
        pts = [(x, 200, x, 200) for x in (40, 120, 200, 280, 360)]
        with self.assertRaises(ValueError):
            register_geo(a, a.copy(), pts)

    def test_rifinitura_con_sovrapposizione_parziale(self):
        # B copre solo i due terzi di A: la correlazione si misura dove B ha
        # dati, altrimenti i bordi neri farebbero scartare la rifinitura.
        import cv2
        a = textured()
        b = cv2.warpAffine(a, np.float32([[1, 0, -127], [0, 1, 4]]), (400, 400))
        pts = [(x, y, x - 130, y) for x in (160, 260, 360) for y in (40, 200, 360)]
        r = register_geo(a, b, pts, refine=True)
        self.assertEqual(r.method, "geo+ecc")

    def test_rifinitura_inutile_non_gonfia_la_confidenza(self):
        # Coordinate esatte, B rumorosa: la rifinitura non migliora nulla e
        # non deve risultare accettata né alzare la correlazione dichiarata
        # (findTransformECC la misura su immagini sfocate, più alta).
        a = textured()
        rng = np.random.default_rng(7)
        b = np.clip(a.astype(int) + rng.normal(0, 60, a.shape), 0, 255).astype(np.uint8)
        pts = [(x, y, x, y) for x in (40, 200, 360) for y in (40, 200, 360)]
        plain = register_geo(a, b, pts, refine=False)
        refined = register_geo(a, b, pts, refine=True)
        self.assertEqual(refined.method, "geo")
        self.assertAlmostEqual(refined.confidence, plain.confidence, places=3)


class RegisterAutoTest(unittest.TestCase):
    def test_coordinate_sbagliate_ripiego_sulle_immagini(self):
        # Le coordinate dicono "nessuno spostamento" ma B è spostata di
        # 40 px: troppo per la rifinitura, l'allineamento dalle immagini vince.
        import cv2
        a = textured()
        b = cv2.warpAffine(a, np.float32([[1, 0, 40], [0, 1, 25]]), (400, 400))
        pts = [(x, y, x, y) for x in (40, 200, 360) for y in (40, 200, 360)]
        r = register_auto(a, b, pts)
        self.assertNotIn("geo", r.method)
        diff = np.abs(r.aligned[80:320, 80:320].astype(int) - a[80:320, 80:320].astype(int)).mean()
        self.assertLess(diff, 8.0)

    def test_coordinate_insufficienti_ripiego_sulle_immagini(self):
        a = textured()
        pts = [(x, 200, x, 200) for x in (40, 120, 200, 280, 360)]
        r = register_auto(a, a.copy(), pts)
        self.assertNotIn("geo", r.method)

    def test_coordinate_giuste_restano(self):
        import cv2
        a = textured()
        b = cv2.warpAffine(a, np.float32([[1, 0, 30], [0, 1, 10]]), (400, 400))
        pts = [(x, y, x + 30, y + 10) for x in (40, 200, 360) for y in (40, 200, 360)]
        self.assertIn("geo", register_auto(a, b, pts).method)


class FracHomographyTest(unittest.TestCase):
    def _map(self, hmat, x, y):
        v = np.array(hmat) @ np.array([x, y, 1.0])
        return v[0] / v[2], v[1] / v[2]

    def test_punto_di_b_riportato_in_a(self):
        # B = A spostata di 30 px a destra e 10 in basso: il punto (x, y) di
        # A sta in (x+30, y+10) di B, e la trasformazione B→A lo riporta.
        import cv2
        a = textured()
        b = cv2.warpAffine(a, np.float32([[1, 0, 30], [0, 1, 10]]), (400, 400))
        pts = [(x, y, x + 30, y + 10) for x in (40, 200, 360) for y in (40, 200, 360)]
        r = register_geo(a, b, pts, refine=False)
        hmat = frac_homography(r, 400, 400)
        x, y = self._map(hmat, (230 + 0.5) / 400, (110 + 0.5) / 400)
        self.assertAlmostEqual(x * 400, 200.5, delta=1.0)
        self.assertAlmostEqual(y * 400, 100.5, delta=1.0)

    def test_comprende_la_rifinitura(self):
        # Coordinate sbagliate di 3 px, corrette dalla rifinitura: la
        # trasformazione restituita è quella finale, non quella geografica.
        import cv2
        a = textured()
        b = cv2.warpAffine(a, np.float32([[1, 0, 33], [0, 1, 12]]), (400, 400))
        pts = [(x, y, x + 30, y + 10) for x in (40, 200, 360) for y in (40, 200, 360)]
        r = register_geo(a, b, pts, refine=True)
        self.assertEqual(r.method, "geo+ecc")
        x, y = self._map(frac_homography(r, 400, 400), (233 + 0.5) / 400, (112 + 0.5) / 400)
        self.assertAlmostEqual(x * 400, 200.5, delta=1.0)
        self.assertAlmostEqual(y * 400, 100.5, delta=1.0)

    def test_nessuna_trasformazione_senza_allineamento(self):
        rng = np.random.default_rng(3)
        r = register_images(rng.integers(0, 255, (300, 300, 3), dtype=np.uint8),
                            rng.integers(0, 255, (300, 300, 3), dtype=np.uint8))
        self.assertIsNone(frac_homography(r, 300, 300))


class RegisterImagesTest(unittest.TestCase):
    def test_immagini_scorrelate_non_dichiarate_allineate(self):
        rng = np.random.default_rng(3)
        a = rng.integers(0, 255, (300, 300, 3), dtype=np.uint8)
        b = rng.integers(0, 255, (300, 300, 3), dtype=np.uint8)
        r = register_images(a, b)
        self.assertEqual(r.method, "none")
        self.assertFalse(r.success)


if __name__ == "__main__":
    unittest.main()
