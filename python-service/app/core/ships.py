"""Navi viste dal radar Sentinel-1, di giorno, di notte e sotto le nuvole.

Una nave d'acciaio rimanda al radar un'eco molte volte più forte del mare che
la circonda, e questo basta a trovarla anche quando non trasmette la propria
posizione (AIS). Il metodo è il classico confronto con il fondo (CFAR): per
ogni punto si misura l'eco media del mare attorno, lasciando fuori una zona di
guardia grande quanto una nave, e si segnala ciò che la supera di molto in
tutte e due le polarizzazioni.

Che cosa non vede: barche sotto i 20-25 metri, scafi in legno o vetroresina,
navi ormeggiate alla banchina (l'eco si confonde con quella del porto: la
fascia di mare accanto alla costa si esclude). Con mare molto mosso perde le
navi piccole.

Boe, piattaforme e pale eoliche sembrano navi: si riconoscono perché sono
ancora lì nei passaggi precedenti. Anche una nave alla fonda per settimane
finisce fra i punti fissi, e il risultato lo dice.
"""
import logging
import math
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone

import cv2
import numpy as np

from . import worldcover
from .sentinelhub_client import _parse_dt, s1_db_units, search_sentinel1

logger = logging.getLogger(__name__)

PIXEL_M = 10.0
# Limite di una richiesta a Copernicus: 2500 pixel per lato.
MAX_PIXELS = 2500
# Mare escluso accanto alla costa, e quota d'acqua perché un pixel sia mare.
SHORE_M = 40.0
WATER_MIN = 0.95
# Finestra del fondo e zona di guardia al centro.
BACKGROUND_M = 600.0
GUARD_M = 250.0
# Eco rispetto al fondo: picco in una polarizzazione, conferma nell'altra, bordo
# dello scafo. Con le 4,4 viste dei dati IW un punto di mare qualsiasi supera
# otto volte la media meno di una volta su dieci miliardi; il margine serve per
# le onde, che hanno punte ben più forti del caso ideale.
PEAK = 9.0
CONFIRM = 3.0
EDGE = 3.5
# Il bordo dello scafo sta sopra questa parte del picco: più sotto sono i lobi
# laterali, le strisce a croce che una nave molto brillante lascia attorno a sé.
LOBE = 0.06
MIN_PX = 3
# Rumore dello strumento, da sommare all'eco e al fondo. Copernicus lo toglie, e
# sul mare calmo la VH resta attorno a zero: senza, il rapporto con un fondo quasi
# nullo farebbe sembrare una nave qualunque increspatura. Provato su quattro
# passaggi veri contro gli stessi elaborati da altri (Planetary Computer).
NOISE = 10 ** (-26 / 10)
# Oltre questa misura non è una nave: secche, scogli emersi, costa non in mappa.
MAX_LENGTH_M = 480.0
# Un punto si allarga di circa una cella di risoluzione (20 m).
BLUR_M = 20.0
# Due echi entro questa distanza, in passaggi diversi, sono lo stesso oggetto fisso.
FIXED_M = 60.0
# Più vicino di così alla riva l'eco può essere di un molo o di una scogliera.
NEAR_SHORE_M = 200.0
EARLIER = 3
LOOKBACK_DAYS = 45


class ShipError(RuntimeError):
    pass


def plan(bbox: list, width: int, height: int, when: str | None = None, search=search_sentinel1) -> dict:
    """Passaggio da analizzare (l'ultimo, o quello indicato), quelli precedenti
    con cui riconoscere i punti fissi, e il costo. Nessuna immagine scaricata."""
    end = _parse_dt(when) if when else datetime.now(timezone.utc)
    start = end - timedelta(days=LOOKBACK_DAYS)
    found = search(bbox, start.strftime("%Y-%m-%d"), end.strftime("%Y-%m-%d"))["passes"]
    found = sorted((p for p in found if _parse_dt(p["datetime"]) <= end + timedelta(minutes=3)), key=lambda p: p["datetime"], reverse=True)
    if not found:
        raise ShipError("Nessun passaggio Sentinel-1 sull'area negli ultimi 45 giorni.")
    if when and abs((_parse_dt(found[0]["datetime"]) - end).total_seconds()) > 180:
        raise ShipError("Il passaggio indicato non è più nel catalogo.")
    # Un giorno almeno di distanza: una nave ferma da poche ore non è un punto fisso.
    first = _parse_dt(found[0]["datetime"])
    earlier = [p for p in found[1:] if first - _parse_dt(p["datetime"]) > timedelta(days=1)][:EARLIER]
    return {
        "pass": found[0], "earlier": earlier, "choices": found[:20], "width": width, "height": height,
        "units": round((1 + len(earlier)) * s1_db_units(width, height), 1),
    }


def _mean(a: np.ndarray, weight: np.ndarray, px: tuple) -> tuple[np.ndarray, np.ndarray]:
    return (cv2.boxFilter(a, cv2.CV_64F, px, normalize=False, borderType=cv2.BORDER_CONSTANT),
            cv2.boxFilter(weight, cv2.CV_64F, px, normalize=False, borderType=cv2.BORDER_CONSTANT))


def background(power: np.ndarray, sea: np.ndarray, px_m: float, py_m: float) -> np.ndarray:
    """Eco media del mare attorno a ogni punto, esclusa la zona di guardia. NaN
    dove di mare ce n'è troppo poco per dirlo."""
    odd = lambda m, p: max(3, int(round(m / p)) | 1)  # noqa: E731
    outer = (odd(BACKGROUND_M, px_m), odd(BACKGROUND_M, py_m))
    guard = (odd(GUARD_M, px_m), odd(GUARD_M, py_m))
    w = sea.astype(np.float64)
    v = np.where(sea, power, 0).astype(np.float64)
    s1, n1 = _mean(v, w, outer)
    s0, n0 = _mean(v, w, guard)
    n = n1 - n0
    enough = n > 0.1 * (outer[0] * outer[1] - guard[0] * guard[1])
    return np.where(enough, (s1 - s0) / np.maximum(n, 1), np.nan)


def _hits(vv: np.ndarray, vh: np.ndarray) -> np.ndarray:
    top, low = np.maximum(vv, vh), np.minimum(vv, vh)
    return (top >= PEAK) & (low >= CONFIRM)


def detect(power: np.ndarray, sea: np.ndarray, px_m: float, py_m: float) -> list:
    """Navi in un passaggio. power: VV e VH in potenza (2, righe, colonne), NaN
    dove mancano; sea: dove cercare. Posizioni in pixel."""
    valid = np.isfinite(power).all(0)
    sea = sea & valid
    if not sea.any():
        return []
    p = np.where(valid, power, 0)
    echo = p + NOISE
    clutter = sea.copy()
    ratio = None
    # Due giri: al secondo le navi trovate non pesano più sul fondo delle vicine.
    for _ in range(2):
        with np.errstate(divide="ignore", invalid="ignore"):
            ratio = np.stack([np.nan_to_num(echo[k] / background(echo[k], clutter, px_m, py_m), nan=0.0, posinf=0.0) for k in (0, 1)])
        hit = _hits(ratio[0], ratio[1]) & sea
        near = cv2.dilate(hit.astype(np.uint8), np.ones((5, 5), np.uint8)) > 0
        clutter = sea & ~near
    both = np.where(sea, (ratio[0] + ratio[1]) / 2, 0)
    n, labels = cv2.connectedComponents((both >= EDGE).astype(np.uint8), connectivity=8)
    out = []
    order = np.argsort(labels, axis=None, kind="stable")
    bounds = np.searchsorted(labels.ravel()[order], np.arange(n + 1))
    land = cv2.dilate((~sea).astype(np.uint8), np.ones((3, 3), np.uint8)) > 0
    for i in range(1, n):
        cells = order[bounds[i]:bounds[i + 1]]
        if len(cells) < MIN_PX or not hit.ravel()[cells].any():
            continue
        y, x = np.unravel_index(cells, sea.shape)
        value = both[y, x]
        body = value >= LOBE * value.max()
        # Un'eco che comincia a terra (o fuori dai dati) non è una nave in mare.
        if land[y[body], x[body]].any() or body.sum() < MIN_PX:
            continue
        pts = np.column_stack([x[body] * px_m, y[body] * py_m]).astype(np.float32)
        (_, _), (a, b), angle = cv2.minAreaRect(pts)
        a, b = a + px_m, b + px_m  # dai centri dei pixel ai loro bordi
        if a < b:
            a, b, angle = b, a, angle + 90
        length = math.sqrt(max(a * a - BLUR_M**2, 15.0**2))
        if length > MAX_LENGTH_M:
            continue
        weight = value[body]
        peak = int(np.argmax(value))
        out.append({
            "x": float((x[body] * weight).sum() / weight.sum()), "y": float((y[body] * weight).sum() / weight.sum()),
            "length_m": round(length), "width_m": round(math.sqrt(max(b * b - BLUR_M**2, 10.0**2))),
            # L'asse dello scafo rispetto al nord; prua e poppa non si distinguono.
            "axis_deg": round((90 + angle) % 180) if length >= 60 and a > 1.6 * b else None,
            "contrast_db": round(10 * math.log10(float(value.max())), 1), "pixels": int(body.sum()),
            "vv_db": round(10 * math.log10(max(float(p[0][y[peak], x[peak]]), 1e-6)), 1),
            "vh_db": round(10 * math.log10(max(float(p[1][y[peak], x[peak]]), 1e-6)), 1),
        })
    return out


def mark_fixed(ships: list, earlier: list, px_m: float, py_m: float) -> None:
    """fixed: nella maggior parte dei passaggi precedenti c'era già qualcosa
    nello stesso punto. looks: in quanti quel punto si vedeva (un'altra orbita
    può coprire solo una parte dell'area).

    earlier: per ogni passaggio, le navi trovate e dove aveva dati."""
    for s in ships:
        old = [found for found, valid in earlier if valid[round(s["y"]), round(s["x"])]]
        s["looks"] = len(old)
        s["seen_before"] = sum(any(math.hypot((s["x"] - o["x"]) * px_m, (s["y"] - o["y"]) * py_m) <= FIXED_M for o in found) for found in old)
        s["fixed"] = s["seen_before"] * 2 > len(old)


def run(bbox: list, the_plan: dict, px_m: float, py_m: float, fetch, water=worldcover.water_fraction) -> dict:
    """Scarica i passaggi del piano e cerca le navi. fetch(bbox, quando, w, h):
    potenza VV e VH, o un'eccezione come valore (vedi radar_damage._fetch, con
    dark: il mare calmo è una misura, non un dato mancante)."""
    w, h = the_plan["width"], the_plan["height"]
    try:
        fraction = water(bbox, w, h)
    except worldcover.WorldCoverError as e:
        raise ShipError(f"Serve la mappa di terra e acqua, che ora non si legge: {e}") from e
    wet = (fraction >= WATER_MIN).astype(np.uint8)
    shore = max(1, round(SHORE_M / min(px_m, py_m)))
    kernel = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (2 * shore + 1, 2 * shore + 1))
    sea = cv2.erode(wet, kernel, borderType=cv2.BORDER_CONSTANT, borderValue=1) > 0
    if sea.sum() * px_m * py_m < 0.25e6:
        raise ShipError("Nell'area non c'è abbastanza mare (o acqua interna) per cercare navi: allargala, o scegline un'altra.")
    # Prima il passaggio da analizzare: se non serve, gli altri non si pagano.
    power = fetch(bbox, the_plan["pass"]["datetime"], w, h)
    if isinstance(power, Exception):
        raise ShipError(f"Passaggio radar non scaricato: {power}")
    if power.shape != (2, h, w):
        raise ShipError("Il servizio ha restituito un'immagine di dimensioni diverse da quelle chieste.")
    covered = np.isfinite(power).all(0)
    if (sea & covered).sum() < 0.2 * sea.sum():
        raise ShipError("Il passaggio copre solo una piccola parte dell'acqua dell'area: scegline un altro.")
    ships = detect(power, sea, px_m, py_m)
    with ThreadPoolExecutor(max_workers=EARLIER) as pool:
        images = list(pool.map(lambda p: fetch(bbox, p["datetime"], w, h), the_plan["earlier"]))
    old = [(detect(i, sea, px_m, py_m), np.isfinite(i).all(0)) for i in images if not isinstance(i, Exception) and i.shape == (2, h, w)]
    mark_fixed(ships, old, px_m, py_m)
    away = cv2.distanceTransform(cv2.copyMakeBorder(wet, 1, 1, 1, 1, cv2.BORDER_REPLICATE), cv2.DIST_L2, 5)[1:-1, 1:-1] * min(px_m, py_m)
    for s in ships:
        s["near_shore"] = bool(away[round(s["y"]), round(s["x"])] < NEAR_SHORE_M)
        s["lon"] = round(bbox[0] + (s["x"] + 0.5) / w * (bbox[2] - bbox[0]), 6)
        s["lat"] = round(bbox[3] - (s["y"] + 0.5) / h * (bbox[3] - bbox[1]), 6)
        del s["x"], s["y"]
    ships.sort(key=lambda s: (s["fixed"], -s["length_m"]))
    return {
        "ships": ships, "power": power, "sea": sea,
        "stats": {
            "moving": sum(not s["fixed"] for s in ships), "fixed": sum(s["fixed"] for s in ships), "compared": len(old),
            "unchecked": sum(not s["looks"] for s in ships),
            "sea_km2": round(float((sea & covered).sum()) * px_m * py_m / 1e6, 2), "covered": round(float((sea & covered).sum() / sea.sum()), 3),
        },
    }


def preview(power: np.ndarray, sea: np.ndarray) -> np.ndarray:
    """Immagine radar in grigi da mettere sotto le navi: VV da -25 a +5 dB,
    trasparente dove mancano i dati."""
    with np.errstate(divide="ignore", invalid="ignore"):
        db = 10 * np.log10(power[0])
    grey = np.nan_to_num(np.clip((db + 25) / 30, 0, 1) * 255).astype(np.uint8)
    alpha = np.where(np.isfinite(power[0]), 255, 0).astype(np.uint8)
    # La terra un poco più scura: si capisce dove non si è cercato.
    grey = np.where(sea, grey, (grey * 0.55).astype(np.uint8))
    return cv2.merge([grey, grey, grey, alpha])
