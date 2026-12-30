"""Filtri di miglioramento: la sequenza e i nomi che accetta."""
import unittest

import numpy as np
from fastapi import HTTPException

from . import _env  # noqa: F401
from .test_answers import store
from app.config import settings
from app.core import enhance
from app.routers.analysis import CompareRequest, EnhanceRequest, compare
from app.routers.analysis import enhance as enhance_operation


class PipelineTest(unittest.TestCase):
    def setUp(self):
        rng = np.random.default_rng(1)
        self.img = rng.integers(40, 200, (64, 64, 3), np.uint8)

    def test_ogni_filtro_senza_parametri(self):
        for name in enhance.FILTER_REGISTRY:
            out = enhance.apply_pipeline(self.img, [{"filter": name, "params": {}}])
            self.assertEqual((out.shape[:2], out.dtype), ((64, 64), np.uint8), name)

    def test_in_ordine(self):
        steps = [{"filter": "gamma", "params": {"gamma": 2.0}}, {"filter": "desaturate", "params": {"amount": 1.0}}]
        want = enhance.desaturate(enhance.gamma_correction(self.img, 2.0), 1.0)
        self.assertTrue(np.array_equal(enhance.apply_pipeline(self.img, steps), want))

    def test_un_valore_inutilizzabile_non_ferma_gli_altri(self):
        steps = [{"filter": "gamma", "params": {"gamma": "tanto"}}, {"filter": "desaturate", "params": {"inventato": 1}}]
        self.assertTrue(np.array_equal(enhance.apply_pipeline(self.img, steps), enhance.desaturate(self.img)))

    def test_un_filtro_che_non_esiste_e_un_errore(self):
        """Prima si saltava: l'immagine tornava com'era, e sembrava elaborata."""
        store("raw", fx=self.img)
        before = set(settings.processed_dir.iterdir())
        steps = [{"filter": "desaturate"}, {"filter": "nitidezza"}]
        for ask in (lambda: enhance_operation(EnhanceRequest(capture_path="raw/fx.png", steps=steps)),
                    lambda: compare(CompareRequest(capture_a_path="raw/fx.png", capture_b_path="raw/fx.png", enhance_a=steps)),
                    lambda: compare(CompareRequest(capture_a_path="raw/fx.png", capture_b_path="raw/fx.png", enhance_b=steps))):
            with self.assertRaises(HTTPException) as caught:
                ask()
            self.assertEqual((caught.exception.status_code, caught.exception.detail), (400, "Filtro sconosciuto: nitidezza"))
        self.assertEqual(set(settings.processed_dir.iterdir()), before)


if __name__ == "__main__":
    unittest.main()
