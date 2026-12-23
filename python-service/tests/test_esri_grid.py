"""Le riprese Esri escono con pixel quadrati a terra e sull'area chiesta. La
rete è simulata: si controlla che cosa si chiede e che cosa si salva."""
import json
import math
import unittest
from unittest import mock

import cv2
import numpy as np

from . import _env  # noqa: F401
from app.core import esri_client


def ground_ratio(bbox):
    return (bbox[2] - bbox[0]) * math.cos(math.radians((bbox[1] + bbox[3]) / 2)) / (bbox[3] - bbox[1])


class Response:
    def __init__(self, status, size=None):
        self.status_code = status
        self.headers = {"content-type": "image/jpeg" if size else "application/json"}
        self.text = "errore"
        if size:
            img = np.full((size[1], size[0], 3), 120, np.uint8)
            self.content = cv2.imencode(".jpg", img)[1].tobytes()


class GridTest(unittest.TestCase):
    HELSINKI = [24.95, 60.31, 24.97, 60.32]

    def test_dimensioni_proporzionate_area_intatta(self):
        w, h = round(1000 * ground_ratio(self.HELSINKI)), 1000
        out = esri_client.fit_bbox_to_size(self.HELSINKI, w, h)
        for a, b in zip(out, self.HELSINKI):
            self.assertAlmostEqual(a, b, delta=0.00002)

    def test_dimensioni_non_proporzionate_si_allarga_senza_deformare(self):
        for size in ((1000, 1000), (300, 1200)):
            out = esri_client.fit_bbox_to_size(self.HELSINKI, *size)
            self.assertAlmostEqual(ground_ratio(out), size[0] / size[1], places=3)
            self.assertLessEqual(out[0], self.HELSINKI[0] + 1e-9)
            self.assertGreaterEqual(out[3], self.HELSINKI[3] - 1e-9)

    def fetch(self, answers, size=(500, 500)):
        calls = []

        def get(url, params, timeout):
            calls.append(params)
            asked = tuple(int(v) for v in params["size"].split(","))
            status = answers[len(calls) - 1]
            return Response(status, asked if status == 200 else None)

        with mock.patch.object(esri_client.requests, "get", get), \
                mock.patch.object(esri_client, "_get_api_key", lambda: None):
            return calls, esri_client.fetch_world_imagery(self.HELSINKI, *size)

    def test_errore_senza_chiave_ne_indirizzo(self):
        def broken(url, params, timeout):
            raise esri_client.requests.ConnectionError(f"Max retries exceeded with url: /export?token={params['token']}")

        def refused(url, params, timeout):
            r = Response(400)
            r.text = f"Invalid token {params['token']}"
            return r

        for get in (broken, refused):
            with mock.patch.object(esri_client.requests, "get", get), \
                    mock.patch.object(esri_client, "_get_api_key", lambda: "SEGRETA"):
                with self.assertRaises(esri_client.EsriError) as ctx:
                    esri_client.fetch_world_imagery(self.HELSINKI, 500, 500)
            self.assertNotIn("SEGRETA", str(ctx.exception))
            self.assertNotIn("export?", str(ctx.exception))

    def test_proiezione_metrica_centrata_sull_area(self):
        calls, (_, bbox, real) = self.fetch([200])
        wkt = json.loads(calls[0]["imageSR"])["wkt"]
        self.assertIn("Equidistant_Cylindrical", wkt)
        self.assertIn('"Standard_Parallel_1",60.315', wkt)
        self.assertEqual(calls[0]["bboxSR"], 4326)
        self.assertEqual(real, (500, 500))
        self.assertAlmostEqual(ground_ratio(bbox), 1.0, places=3)

    def test_ripiego_in_gradi_riportato_a_pixel_quadrati(self):
        calls, (data, _, real) = self.fetch([500, 500, 200])
        self.assertEqual(calls[2]["imageSR"], 4326)
        w, h = (int(v) for v in calls[2]["size"].split(","))
        # In gradi un quadrato a terra è largo il doppio, a 60° di latitudine.
        self.assertAlmostEqual(w / h, 1 / math.cos(math.radians(60.315)), places=2)
        self.assertGreaterEqual(min(w, h), 499, "nessun asse perde dettaglio")
        self.assertEqual(real, (500, 500))
        self.assertEqual(cv2.imdecode(np.frombuffer(data, np.uint8), 1).shape[:2], (500, 500))

    def test_tutto_fallito_errore_con_la_causa(self):
        with self.assertRaises(esri_client.EsriError) as e:
            self.fetch([500, 500, 500, 500])
        self.assertIn("500", str(e.exception))


if __name__ == "__main__":
    unittest.main()
