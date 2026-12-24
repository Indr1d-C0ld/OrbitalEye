"""Dove sono edifici e acqua, dalla mappa mondiale ESA WorldCover 2021 (10 m).

Gli edifici servono alla stima dei danni dal radar (vedi radar_damage.py):
campi, boschi e acqua cambiano di continuo per conto loro, e senza sapere dove
ci sono edifici la mappa si riempie di falsi danni. L'acqua serve alla ricerca
delle navi (vedi ships.py): a terra il radar vede punti brillanti ovunque.

La mappa è pubblica (CC BY 4.0) e divisa in GeoTIFF di 3×3 gradi ottimizzati
per la lettura a pezzi: si legge solo il riquadro dell'area, non il file. Il
server che la ospita vede quindi quale riquadro è stato chiesto.
"""
import logging
import math

import numpy as np
import rasterio
from rasterio.windows import from_bounds

logger = logging.getLogger(__name__)

URL = ("https://esa-worldcover.s3.eu-central-1.amazonaws.com/v200/2021/map/"
       "ESA_WorldCover_10m_2021_v200_{tile}_Map.tif")
CREDIT = "© ESA WorldCover project 2021 / Contains modified Copernicus Sentinel data (2021) processed by ESA WorldCover consortium"
BUILT = 50
WATER = 80
TILE_DEG = 3

_ENV = {
    "GDAL_DISABLE_READDIR_ON_OPEN": "EMPTY_DIR",
    "CPL_VSIL_CURL_ALLOWED_EXTENSIONS": ".tif",
    "GDAL_HTTP_CONNECTTIMEOUT": 10,
    "GDAL_HTTP_TIMEOUT": 40,
    "GDAL_HTTP_MAX_RETRY": 2,
    "GDAL_HTTP_RETRY_DELAY": 1,
    # GDAL ricorda anche gli errori: un 503 di un momento resterebbe tale fino al
    # riavvio del servizio.
    "CPL_VSIL_CURL_NON_CACHED": "/vsicurl/https://esa-worldcover.s3.eu-central-1.amazonaws.com",
}


class WorldCoverError(RuntimeError):
    pass


def tile_name(lon: float, lat: float) -> str:
    """Foglio che contiene il punto, dal suo angolo sud-ovest: N36E036."""
    y = math.floor(lat / TILE_DEG) * TILE_DEG
    x = math.floor(lon / TILE_DEG) * TILE_DEG
    return f"{'S' if y < 0 else 'N'}{abs(y):02d}{'W' if x < 0 else 'E'}{abs(x):03d}"


def _tiles(bbox: list) -> list:
    """Fogli toccati dall'area, con la parte di area che cade in ciascuno."""
    out = []
    y = math.floor(bbox[1] / TILE_DEG) * TILE_DEG
    while y < bbox[3]:
        x = math.floor(bbox[0] / TILE_DEG) * TILE_DEG
        while x < bbox[2]:
            part = [max(bbox[0], x), max(bbox[1], y), min(bbox[2], x + TILE_DEG), min(bbox[3], y + TILE_DEG)]
            if part[0] < part[2] and part[1] < part[3]:
                out.append((tile_name(x + 1, y + 1), part))
            x += TILE_DEG
        y += TILE_DEG
    return out


def built_fraction(bbox: list, width: int, height: int, url: str = URL) -> np.ndarray:
    """Quota di edificato (0..1) di ogni pixel di una griglia in gradi. Dove la
    mappa non c'è (mare aperto) vale 0. WorldCoverError se non è leggibile."""
    return _fraction(bbox, width, height, url, lambda c: c == BUILT, 0.0, True)


def water_fraction(bbox: list, width: int, height: int, url: str = URL) -> np.ndarray:
    """Quota d'acqua (0..1), mare compreso: dove la mappa non ha un foglio, o il
    foglio non ha un valore, è mare aperto."""
    return _fraction(bbox, width, height, url, lambda c: (c == WATER) | (c == 0), 1.0, False)


def _fraction(bbox: list, width: int, height: int, url: str, belongs, missing: float, need: bool) -> np.ndarray:
    """Quota dei pixel per cui `belongs` è vero; `missing` dove il foglio non
    esiste. `need`: almeno un foglio deve esserci."""
    out = np.full((height, width), missing, np.float32)
    px = (bbox[2] - bbox[0]) / width
    py = (bbox[3] - bbox[1]) / height
    read = 0
    for name, part in _tiles(bbox):
        x0, x1 = round((part[0] - bbox[0]) / px), round((part[2] - bbox[0]) / px)
        y0, y1 = round((bbox[3] - part[3]) / py), round((bbox[3] - part[1]) / py)
        if x1 <= x0 or y1 <= y0:
            continue
        try:
            with rasterio.Env(**_ENV), rasterio.open(url.format(tile=name)) as src:
                window = from_bounds(*part, transform=src.transform)
                # Prima la classe a piena risoluzione, poi la media: ricampionare
                # le classi (50, 10, 80…) come numeri non vorrebbe dire nulla.
                full = src.read(1, window=window, boundless=True, fill_value=0)
        except rasterio.errors.RasterioIOError as e:
            # I fogli di solo mare non esistono (404).
            if "404" in str(e) or "does not exist" in str(e) or "No such file" in str(e):
                continue
            raise WorldCoverError(f"Mappa dell'edificato non leggibile: {e}") from e
        read += 1
        out[y0:y1, x0:x1] = _average(belongs(full).astype(np.float32), x1 - x0, y1 - y0)
    if need and not read:
        raise WorldCoverError("La mappa dell'edificato non copre quest'area.")
    return out


def _average(a: np.ndarray, width: int, height: int) -> np.ndarray:
    import cv2

    smaller = a.shape[0] >= height and a.shape[1] >= width
    return cv2.resize(a, (width, height), interpolation=cv2.INTER_AREA if smaller else cv2.INTER_LINEAR)
