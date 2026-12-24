"""Indici spettrali derivati dalla banda del vicino infrarosso (NIR).

Disponibili SOLO per riprese scaricate da Sentinel Hub (Sentinel-2), e solo
per quelle scaricate dopo l'introduzione della coppia Rosso+NIR in
fetch_red_nir() e, per bruciato, umidità e incendi, della terna a onde corte in
fetch_swir() (sentinelhub_client.py): Esri World Imagery è una basemap
RGB già renderizzata e i caricamenti manuali non hanno mai dati oltre il
visibile, quindi non possono supportare NDVI o falso colore infrarosso.

La coppia Rosso+NIR è codificata come un'immagine BGR "normale" (stesso
schema dell'evalscript di fetch): canale R=Rosso*gain, G=NIR*gain, B=nuvole
(vedi clouds.py; 0 nei file più vecchi).
"""
import cv2
import numpy as np

# Guadagno del vero colore Sentinel (vedi sentinelhub_client.py) e guadagno
# con cui erano salvate le coppie Rosso+NIR prima che passasse a 1.0: le
# riprese più vecchie non hanno "nir_gain" nei metadati e usano questo.
TRUE_COLOR_GAIN = 2.5
LEGACY_NIR_GAIN = 2.5


def compute_ndvi(nir_red_img: np.ndarray) -> np.ndarray:
    """Calcola l'NDVI = (NIR - Rosso) / (NIR + Rosso) dalla coppia
    Rosso+NIR scaricata in aggiunta al vero colore. Ritorna una mappa in
    scala di grigi 0-255 (0 = NDVI -1, 128 = NDVI 0, 255 = NDVI +1): valori
    alti indicano vegetazione densa/in salute, valori bassi acqua/suolo
    nudo/superfici artificiali.
    """
    red = nir_red_img[:, :, 2].astype(np.float32)
    nir = nir_red_img[:, :, 1].astype(np.float32)
    denom = nir + red
    denom[denom < 1e-3] = 1e-3
    ndvi = (nir - red) / denom  # range teorico -1..1
    return np.clip((ndvi + 1.0) * 127.5, 0, 255).astype(np.uint8)


def _build_ndvi_lut() -> np.ndarray:
    """Palette diverging standard per NDVI: bruno/rosso (acqua o suolo nudo)
    -> giallo (vegetazione rada) -> verde (vegetazione densa), invece della
    sola scala di grigi meno leggibile a colpo d'occhio."""
    stops = [
        (0, (140, 80, 30)),     # BGR: bruno scuro — acqua/ombra/suolo nudo
        (100, (70, 130, 180)),  # BGR: ocra — suolo/vegetazione scarsissima
        (128, (60, 210, 230)),  # BGR: giallo — transizione (NDVI ~ 0)
        (190, (60, 170, 70)),   # BGR: verde — vegetazione moderata
        (255, (20, 100, 20)),   # BGR: verde scuro — vegetazione densa
    ]
    lut = np.zeros((256, 3), dtype=np.uint8)
    for (x0, c0), (x1, c1) in zip(stops, stops[1:]):
        span = max(1, x1 - x0)
        for x in range(x0, x1 + 1):
            t = (x - x0) / span
            lut[x] = [round(c0[k] + (c1[k] - c0[k]) * t) for k in range(3)]
    return lut


_NDVI_LUT = _build_ndvi_lut().reshape(256, 1, 3)


def colorize_ndvi(ndvi_gray: np.ndarray) -> np.ndarray:
    """Applica la palette diverging bruno→giallo→verde alla mappa NDVI in
    scala di grigi, per una lettura immediata senza dover interpretare i
    livelli di grigio."""
    return cv2.applyColorMap(ndvi_gray, _NDVI_LUT)


def compute_ndwi(nir_red_img: np.ndarray, true_color_img: np.ndarray, nir_gain: float = LEGACY_NIR_GAIN) -> np.ndarray:
    """Calcola l'NDWI (McFeeters, 1996) = (Verde - NIR) / (Verde + NIR).
    Il Verde non fa parte della coppia Rosso+NIR (per scaricare una sola
    immagine aggiuntiva): si riusa il canale verde della ripresa vero-colore
    già scaricata in coppia, stesso schema già seguito da false_color_ir().
    Ritorna una mappa in scala di grigi 0-255 (0 = NDWI -1, 128 = NDWI 0,
    255 = NDWI +1): valori alti indicano acqua, valori bassi vegetazione/
    suolo nudo/superfici artificiali — un secondo indice complementare
    all'NDVI, utile per individuare corpi d'acqua/allagamenti a colpo
    d'occhio invece di dedurli per esclusione dalla sola vegetazione.
    """
    # Verde e NIR vengono da due prodotti con guadagni diversi (vero colore
    # 2.5, coppia Rosso+NIR `nir_gain`): vanno riportati entrambi in
    # riflettanza prima di combinarli, altrimenti l'indice è distorto.
    nir = nir_red_img[:, :, 1].astype(np.float32) / nir_gain
    green = true_color_img[:, :, 1].astype(np.float32) / TRUE_COLOR_GAIN
    denom = green + nir
    denom[denom < 1e-3] = 1e-3
    ndwi = (green - nir) / denom  # range teorico -1..1
    return np.clip((ndwi + 1.0) * 127.5, 0, 255).astype(np.uint8)


def _build_ndwi_lut() -> np.ndarray:
    """Palette diverging per NDWI: bruno/verde (terra/vegetazione) -> blu
    (acqua), scelta apposta diversa da quella NDVI così i due indici non si
    confondono a colpo d'occhio anche se derivati dagli stessi due canali."""
    stops = [
        (0, (30, 90, 110)),      # BGR: bruno — terra/vegetazione, NDWI molto negativo
        (110, (60, 150, 90)),    # BGR: verde-bruno — vegetazione/suolo, NDWI negativo
        (128, (180, 180, 160)),  # BGR: grigio chiaro — transizione (NDWI ~ 0)
        (190, (200, 130, 40)),   # BGR: azzurro — acqua poco profonda/umida
        (255, (160, 60, 10)),    # BGR: blu scuro — acqua profonda/netta
    ]
    lut = np.zeros((256, 3), dtype=np.uint8)
    for (x0, c0), (x1, c1) in zip(stops, stops[1:]):
        span = max(1, x1 - x0)
        for x in range(x0, x1 + 1):
            t = (x - x0) / span
            lut[x] = [round(c0[k] + (c1[k] - c0[k]) * t) for k in range(3)]
    return lut


_NDWI_LUT = _build_ndwi_lut().reshape(256, 1, 3)


def colorize_ndwi(ndwi_gray: np.ndarray) -> np.ndarray:
    """Applica la palette diverging terra→blu alla mappa NDWI in scala di
    grigi, per una lettura immediata senza dover interpretare i livelli di
    grigio (stesso principio di colorize_ndvi())."""
    return cv2.applyColorMap(ndwi_gray, _NDWI_LUT)


def _index(a: np.ndarray, b: np.ndarray) -> np.ndarray:
    """(a - b) / (a + b), da -1 a 1; 0 dove entrambe le bande sono nulle."""
    a, b = a.astype(np.float32), b.astype(np.float32)
    total = a + b
    return np.where(total > 1e-3, (a - b) / np.maximum(total, 1e-3), 0.0)


def _to_gray(index: np.ndarray) -> np.ndarray:
    return np.clip((index + 1.0) * 127.5, 0, 255).astype(np.uint8)


def _lut(stops: list) -> np.ndarray:
    lut = np.zeros((256, 3), dtype=np.uint8)
    for (x0, c0), (x1, c1) in zip(stops, stops[1:]):
        for x in range(x0, x1 + 1):
            t = (x - x0) / max(1, x1 - x0)
            lut[x] = [round(c0[k] + (c1[k] - c0[k]) * t) for k in range(3)]
    return lut.reshape(256, 1, 3)


# ---------- Infrarosso a onde corte (SWIR) ----------
# File scaricato con ogni ripresa Sentinel-2 (vedi _EVALSCRIPT_SWIR in
# sentinelhub_client.py): canale R=B12, G=B11, B=B8A, in riflettanza.

def nbr(swir_img: np.ndarray) -> np.ndarray:
    """Normalized Burn Ratio, (B8A - B12) / (B8A + B12): alto sulla vegetazione
    viva, negativo su terreno bruciato di recente (carbone e suolo scoperto
    riflettono poco il vicino infrarosso e molto la banda a 2,2 µm)."""
    return _index(swir_img[:, :, 0], swir_img[:, :, 2])


def ndmi(swir_img: np.ndarray) -> np.ndarray:
    """Umidità di vegetazione e suolo, (B8A - B11) / (B8A + B11)."""
    return _index(swir_img[:, :, 0], swir_img[:, :, 1])


_NBR_LUT = _lut([  # BGR: nero/viola bruciato, rosso, giallo terreno nudo, verde vegetazione
    (0, (40, 0, 40)), (90, (40, 20, 130)), (115, (30, 80, 220)), (134, (110, 200, 240)),
    (170, (80, 180, 110)), (255, (20, 90, 10))])
_NDMI_LUT = _lut([  # BGR: bruno secco, chiaro, blu umido
    (0, (20, 50, 110)), (100, (70, 130, 190)), (128, (200, 225, 230)), (170, (200, 150, 60)), (255, (120, 40, 10))])


# Sotto questa riflettanza (somma delle due bande) c'è acqua o ombra piena: il
# rapporto fra due valori quasi nulli è rumore, e si mostra come zona muta.
DARK_LEVELS = 12
# L'acqua assorbe tutto a 1,6 µm: 0,01 di riflettanza, anche se torbida, contro lo
# 0,2-0,4 del cemento chiaro e dei tetti bianchi, che per il solo NDWI sarebbero acqua.
WATER_SWIR_MAX = 0.15
DARK_COLOR = (75, 60, 50)


def _colorize_swir(index: np.ndarray, swir_img: np.ndarray, band: int, lut: np.ndarray) -> np.ndarray:
    out = cv2.applyColorMap(_to_gray(index), lut)
    out[swir_img[:, :, 0].astype(np.int32) + swir_img[:, :, band] < DARK_LEVELS] = DARK_COLOR
    return out


def colorize_nbr(swir_img: np.ndarray) -> np.ndarray:
    return _colorize_swir(nbr(swir_img), swir_img, 2, _NBR_LUT)


def colorize_ndmi(swir_img: np.ndarray) -> np.ndarray:
    return _colorize_swir(ndmi(swir_img), swir_img, 1, _NDMI_LUT)


def swir_composite(swir_img: np.ndarray, nir_red_img: np.ndarray | None, true_color_img: np.ndarray,
                   nir_gain: float = LEGACY_NIR_GAIN) -> np.ndarray:
    """Composito R=B12, G=B8A, B=B04: il fumo diventa trasparente, le fiamme
    sono arancio e gialle, il bruciato rosso scuro, la vegetazione verde."""
    red = (nir_red_img[:, :, 2].astype(np.float32) / nir_gain if nir_red_img is not None
           else true_color_img[:, :, 2].astype(np.float32) / TRUE_COLOR_GAIN)
    out = cv2.merge([red, swir_img[:, :, 0].astype(np.float32), swir_img[:, :, 2].astype(np.float32)])
    return np.clip(out * TRUE_COLOR_GAIN, 0, 255).astype(np.uint8)


def hot_targets(swir_img: np.ndarray, native_px: float = 1.0) -> np.ndarray:
    """Pixel con fiamme o altre sorgenti roventi, con le condizioni diurne di
    Murphy et al. (HOTMAP, 2016) nella forma del codice di confronto di de
    Almeida Pereira et al. (arXiv:2101.03409), nate per Landsat 8 e qui portate
    sulle bande corrispondenti di Sentinel-2 (B7→B12, B6→B11, B5→B8A):

      certo:     B12/B11 >= 1,4 e B12/B8A >= 1,4 e B12 >= 0,15
      possibile: (B11/B8A >= 2 e B11 >= 0,5) oppure B11 o B12 saturate,
                 ma solo accanto a un pixel certo.

    Più un corpo è rovente, più emette verso le onde corte: prima cresce la
    B12, poi anche la B11, fino a saturarle. Il terreno illuminato dal sole ha
    di norma l'andamento opposto. native_px: lato di un pixel nativo da 20 m in
    pixel dell'immagine, che può essere ingrandita.
    """
    b8a, b11, b12 = (swir_img[:, :, k].astype(np.float32) / 255 for k in range(3))
    eps = 1 / 255
    certain = (b12 / np.maximum(b11, eps) >= 1.4) & (b12 / np.maximum(b8a, eps) >= 1.4) & (b12 >= 0.15)
    saturated = (swir_img[:, :, 1] == 255) | (swir_img[:, :, 2] == 255)
    possible = ((b11 / np.maximum(b8a, eps) >= 2.0) & (b11 >= 0.5)) | saturated
    k = 2 * max(1, round(native_px)) + 1
    near = cv2.dilate(certain.astype(np.uint8), np.ones((k, k), np.uint8)) > 0
    return certain | (possible & near)


def hot_groups(hot: np.ndarray, native_px: float = 1.0) -> list:
    """Gruppi di pixel caldi vicini, dal più esteso: centro in frazioni
    dell'immagine e numero di pixel."""
    k = 2 * max(1, round(native_px)) + 1
    joined = cv2.dilate(hot.astype(np.uint8), np.ones((k, k), np.uint8))
    n, labels = cv2.connectedComponents(joined, connectivity=8)
    h, w = hot.shape
    ys, xs = np.nonzero(hot)
    group = labels[ys, xs]
    count = np.bincount(group, minlength=n)
    x, y = np.bincount(group, xs, minlength=n), np.bincount(group, ys, minlength=n)
    out = [{"fx": round((float(x[i] / count[i]) + 0.5) / w, 6), "fy": round((float(y[i] / count[i]) + 0.5) / h, 6), "pixels": int(count[i])}
           for i in range(1, n)]
    return sorted(out, key=lambda g: -g["pixels"])


def paint_hot(swir_view: np.ndarray, hot: np.ndarray, native_px: float = 1.0) -> np.ndarray:
    """Composito a onde corte con un contorno chiaro attorno ai pixel caldi."""
    out = swir_view.copy()
    k = 2 * max(1, round(native_px)) + 1
    grown = cv2.dilate(hot.astype(np.uint8), np.ones((k, k), np.uint8))
    contours, _ = cv2.findContours(grown, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_NONE)
    cv2.drawContours(out, contours, -1, (255, 255, 0), max(1, round(min(hot.shape) / 700)))
    return out


def false_color_ir(nir_red_img: np.ndarray, true_color_img: np.ndarray, nir_gain: float = LEGACY_NIR_GAIN) -> np.ndarray:
    """Composito falso colore infrarosso classico (R=NIR, G=Rosso, B=Verde):
    la vegetazione viva appare in rosso/rosa acceso (la clorofilla riflette
    fortemente il NIR), suolo nudo/superfici artificiali in toni blu-grigi,
    acqua quasi nera. Molto usato per distinguere vegetazione reale da
    superfici che sembrano verdi a vero colore ma non lo sono (es. reti
    mimetiche, teli, vernici) e viceversa.

    Il canale Verde non fa parte della coppia Rosso+NIR (per scaricare una
    sola immagine aggiuntiva): si riusa il canale verde della ripresa
    vero-colore già scaricata in coppia (stessa area/risoluzione).
    """
    # Stessa luminosità del vero colore (guadagno 2.5) qualunque sia il
    # guadagno con cui è stata salvata la coppia Rosso+NIR.
    k = TRUE_COLOR_GAIN / nir_gain
    nir = np.clip(nir_red_img[:, :, 1].astype(np.float32) * k, 0, 255).astype(np.uint8)
    red = np.clip(nir_red_img[:, :, 2].astype(np.float32) * k, 0, 255).astype(np.uint8)
    green = true_color_img[:, :, 1]
    return cv2.merge([green, red, nir])  # BGR: B=Verde, G=Rosso, R=NIR
