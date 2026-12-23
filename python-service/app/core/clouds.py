"""Nuvole di una ripresa Sentinel-2, per escluderle dal confronto.

La Scene Classification (SCL) del passaggio viaggia nel canale blu, prima
inutilizzato, della coppia Rosso+NIR scaricata con ogni ripresa (vedi
_EVALSCRIPT_RED_NIR in sentinelhub_client.py): nessun file e nessuna richiesta
in più. Il canale vale:
  0    non nota: file scaricati prima di questa versione, o senza dati;
  128  sereno;
  255  nuvola, ombra di nuvola o cirro.
Valori lontani fra loro perché reggano il ricampionamento delle aree ruotate.
"""
from pathlib import Path

import cv2
import numpy as np

from .utils import load_image

CLOUD_MIN = 192
# Margine attorno alle nuvole: la SCL è a 20 m e i bordi sfumati restano fuori.
MARGIN_M = 60.0
MAX_MARGIN_PX = 40


def clear_mask(path: Path, mpp: float | None = None) -> np.ndarray | None:
    """Maschera 255 = sereno, 0 = nuvola (con margine), alla dimensione del
    file. None se il file non porta l'informazione."""
    blue = load_image(path)[:, :, 0]
    if int(blue.max()) < 64:
        return None
    cloud = np.where(blue >= CLOUD_MIN, 255, 0).astype(np.uint8)
    r = min(MAX_MARGIN_PX, round(MARGIN_M / mpp)) if mpp and mpp > 0 else 6
    if r > 0 and cloud.any():
        cloud = cv2.dilate(cloud, cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (2 * r + 1, 2 * r + 1)))
    return cv2.bitwise_not(cloud)
