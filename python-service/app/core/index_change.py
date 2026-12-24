"""Che cosa è cambiato fra due passaggi Sentinel-2, in ettari e non in colore.

Il confronto per immagini dice dove le due riprese differiscono; gli indici
dicono di che cosa si tratta: terreno bruciato, vegetazione persa o cresciuta,
acqua comparsa o ritirata. Si calcolano sulle bande scaricate con la ripresa
(Rosso+NIR e onde corte), quindi solo fra due riprese Sentinel-2 che le hanno.
"""
import cv2
import numpy as np

from . import spectral

# Classi di gravità del bruciato dalla differenza dell'NBR (prima - dopo):
# soglie di Key e Benson (2006), le stesse di EFFIS e UN-SPIDER. Sono una prima
# valutazione: quella definitiva si tara sul terreno.
BURN_CLASSES = [
    ("regrowth", "Ricrescita", -9.0, -0.10, (110, 190, 60)),
    ("unburned", "Non bruciato", -0.10, 0.10, None),
    ("low", "Gravità bassa", 0.10, 0.27, (90, 230, 250)),
    ("moderate_low", "Gravità medio-bassa", 0.27, 0.44, (40, 165, 250)),
    ("moderate_high", "Gravità medio-alta", 0.44, 0.66, (40, 80, 235)),
    ("high", "Gravità alta", 0.66, 9.0, (110, 20, 130)),
]
VEGETATION_STEP = 0.2
VEGETATION_MIN = 0.2
# Acqua: oltre 0 è acqua, ma attorno a 0 basta un'ombra. Si conta comparsa o
# ritirata solo se l'indice attraversa lo zero con un margine da entrambe le parti.
WATER_MARGIN = 0.05
OVERLAY = 0.72
# Neve: riflette molto nel visibile e quasi niente a 1,6 µm (NDSI > 0,4, come nei
# prodotti MODIS e Sentinel-2). La luminosità esclude l'acqua, che ha lo stesso rapporto.
SNOW_NDSI = 0.4
SNOW_GREEN = 0.15


def _ndvi(nir_red: np.ndarray) -> np.ndarray:
    return spectral._index(nir_red[:, :, 1], nir_red[:, :, 2])


def _ndwi(nir_red: np.ndarray, true_color: np.ndarray, nir_gain: float) -> np.ndarray:
    return spectral._index(true_color[:, :, 1].astype(np.float32) / spectral.TRUE_COLOR_GAIN,
                           nir_red[:, :, 1].astype(np.float32) / nir_gain)


def _wet(ndwi: np.ndarray, scene: dict, threshold: float) -> np.ndarray:
    """Acqua: NDWI oltre la soglia e, dove ci sono le onde corte, quasi nera a 1,6 µm."""
    wet = ndwi > threshold
    if scene.get("swir") is not None:
        wet &= scene["swir"][:, :, 1] < spectral.WATER_SWIR_MAX * 255
    return wet


def _snow(scene: dict) -> np.ndarray:
    green = scene["tc"][:, :, 1].astype(np.float32) / spectral.TRUE_COLOR_GAIN
    if scene.get("swir") is not None:
        return (spectral._index(green, scene["swir"][:, :, 1]) > SNOW_NDSI) & (green > SNOW_GREEN * 255)
    # Ripresa senza onde corte: solo il bianco pieno, che nel vero colore satura.
    return scene["tc"].min(axis=2) >= 240


def _base(true_color: np.ndarray) -> np.ndarray:
    gray = cv2.cvtColor(true_color, cv2.COLOR_BGR2GRAY)
    return cv2.cvtColor((gray * 0.75).astype(np.uint8), cv2.COLOR_GRAY2BGR)


def _paint(img: np.ndarray, where: np.ndarray, bgr: tuple) -> None:
    img[where] = (img[where] * (1 - OVERLAY) + np.array(bgr) * OVERLAY).astype(np.uint8)


def _exclude(img: np.ndarray, valid: np.ndarray) -> None:
    """Zone non confrontate (nuvole, neve, senza dati): grigio uniforme."""
    img[~valid] = (70, 70, 70)


def analyse(a: dict, b: dict, valid: np.ndarray, cell_m2: float | None) -> dict:
    """a, b: riprese sulla stessa griglia, {'tc', 'nir', 'swir', 'nir_gain'}
    (nir e swir possono mancare); a è la più vecchia. valid: maschera 0/255.

    Restituisce le mappe da salvare e i numeri, per gli indici calcolabili."""
    ok = valid > 0
    maps, stats = {}, {}
    # Dove c'era o c'è neve non si vede il terreno: il disgelo sembrerebbe un
    # incendio, e una nevicata vegetazione persa.
    snow = ok & (_snow(a) | _snow(b))
    if snow.any():
        stats["snow"] = {"share": round(int(snow.sum()) / int(ok.sum()), 4)}
        ok &= ~snow
    total = int(ok.sum())
    if not total:
        return {"maps": maps, "stats": stats}

    def size(mask: np.ndarray) -> dict:
        n = int(mask.sum())
        out = {"share": round(n / total, 4)}
        if cell_m2:
            out["area_m2"] = round(n * cell_m2)
        return out

    water_a = water_b = None
    if a.get("nir") is not None and b.get("nir") is not None:
        ndwi_a = _ndwi(a["nir"], a["tc"], a["nir_gain"])
        ndwi_b = _ndwi(b["nir"], b["tc"], b["nir_gain"])
        water_a, water_b = ndwi_a > 0, ndwi_b > 0
        wet_a, wet_b = _wet(ndwi_a, a, 0), _wet(ndwi_b, b, 0)
        appeared = ok & (ndwi_a < -WATER_MARGIN) & _wet(ndwi_b, b, WATER_MARGIN)
        receded = ok & _wet(ndwi_a, a, WATER_MARGIN) & (ndwi_b < -WATER_MARGIN)
        img = _base(b["tc"])
        _paint(img, ok & wet_a & wet_b, (150, 90, 40))
        _paint(img, appeared, (255, 200, 0))
        _paint(img, receded, (40, 120, 220))
        _exclude(img, ok)
        maps["water_change"] = img
        stats["water"] = {"before": size(ok & wet_a), "after": size(ok & wet_b),
                          "appeared": size(appeared), "receded": size(receded)}

        ndvi_a, ndvi_b = _ndvi(a["nir"]), _ndvi(b["nir"])
        delta = ndvi_b - ndvi_a
        dry = ok & ~water_a & ~water_b
        # Solo dove c'era, o c'è, vegetazione: fra due suoli nudi l'indice
        # oscilla senza che sia cambiato nulla di verde.
        lost = dry & (delta < -VEGETATION_STEP) & (ndvi_a > VEGETATION_MIN)
        grown = dry & (delta > VEGETATION_STEP) & (ndvi_b > VEGETATION_MIN)
        img = _base(b["tc"])
        _paint(img, lost, (60, 60, 230))
        _paint(img, grown, (80, 200, 70))
        _exclude(img, ok)
        maps["vegetation_change"] = img
        stats["vegetation"] = {"lost": size(lost), "grown": size(grown), "step": VEGETATION_STEP,
                               "mean_before": round(float(ndvi_a[ok].mean()), 3), "mean_after": round(float(ndvi_b[ok].mean()), 3)}

    if a.get("swir") is not None and b.get("swir") is not None:
        dnbr = spectral.nbr(a["swir"]) - spectral.nbr(b["swir"])
        # L'acqua ha riflettanze quasi nulle: il rapporto lì è solo rumore.
        dark = np.minimum(*(s["swir"][:, :, 0].astype(np.int32) + s["swir"][:, :, 2] for s in (a, b))) < spectral.DARK_LEVELS
        land = ok & ~dark if water_a is None else ok & ~dark & ~water_a & ~water_b
        img = _base(b["tc"])
        classes = []
        for key, label, low, high, color in BURN_CLASSES:
            inside = land & (dnbr >= low) & (dnbr < high)
            if color:
                _paint(img, inside, color)
            classes.append({"key": key, "label": label, "color": color and "#%02x%02x%02x" % color[::-1], **size(inside)})
        _exclude(img, ok)
        maps["burn_change"] = img
        stats["burn"] = {"classes": classes, "burned": size(land & (dnbr >= 0.27))}
    return {"maps": maps, "stats": stats}
