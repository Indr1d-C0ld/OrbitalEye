"""Quarant'anni di immagini di un posto: Landsat dal 1984 e Sentinel-2 dal 2016.

Per le animazioni nel tempo servono molte immagini piccole, una per anno o per
mese. Scaricarle da Copernicus consumerebbe la quota del mese; l'archivio
pubblico di Microsoft Planetary Computer tiene le stesse immagini in file
divisi a pezzi, da cui si legge solo il riquadro dell'area, senza chiave né
quota. Al servizio arriva il riquadro chiesto.

Per ogni periodo si prende il passaggio con l'area più libera da nuvole,
guardando la mappa di qualità sull'area e non la nuvolosità dichiarata per
tutta la scena (185 km per Landsat, 110 per Sentinel-2). I periodi senza un
passaggio pulito restano fuori: meglio un anno in meno che una nuvola.
"""
import logging
import threading
import time
from calendar import monthrange
from concurrent.futures import ThreadPoolExecutor
from datetime import date
from urllib.parse import urlsplit

import cv2
import numpy as np
import rasterio
import requests
from rasterio.enums import Resampling
from rasterio.features import geometry_mask
from rasterio.transform import from_bounds
from rasterio.vrt import WarpedVRT

from .open_sources import USER_AGENT

logger = logging.getLogger(__name__)

STAC = "https://planetarycomputer.microsoft.com/api/stac/v1/search"
TOKEN = "https://planetarycomputer.microsoft.com/api/sas/v1/token/{collection}"
MAX_FRAMES = 60
# Candidati da guardare da vicino per ogni periodo, dal meno nuvoloso.
CANDIDATES = 4
WORKERS = 6
# Parte dell'area coperta da nuvole o senza dati oltre la quale il periodo si salta.
MAX_BAD = 0.15
# Riflettanza che diventa bianco, fra questi limiti: la decide il posto (un
# deserto riflette il triplo di un bosco), ed è la stessa per tutte le immagini.
WHITE = (0.14, 0.60)
GAMMA = 1 / 1.6

SOURCES = {
    "landsat": {
        "name": "Landsat", "collection": "landsat-c2-l2", "since": 1984, "gsd": 30,
        "bands": ("red", "green", "blue"), "quality": "qa_pixel", "cloud_property": "eo:cloud_cover",
        # Le scene di seconda categoria (T2) possono essere fuori posto di chilometri:
        # in un'animazione il paesaggio salterebbe.
        "query": {"landsat:collection_category": {"eq": "T1"}},
        "credit": "Landsat, U.S. Geological Survey",
    },
    "sentinel2": {
        "name": "Sentinel-2", "collection": "sentinel-2-l2a", "since": 2016, "gsd": 10,
        "bands": ("B04", "B03", "B02"), "quality": "SCL", "cloud_property": "eo:cloud_cover",
        "credit": "Contains modified Copernicus Sentinel data",
    },
}
L7_BROKEN = "2003-05-31"
# Passaggi con le strisce da unire, quante nuvole può avere ciascuno e quanto può
# restare scoperto alla fine: i vuoti rimasti si vedono come righe nere, e danno
# nell'occhio molto più di una nuvola della stessa superficie.
STRIPED = 8
STRIPED_CLOUD = 0.06
STRIPED_BAD = 0.03

_ENV = {
    "GDAL_DISABLE_READDIR_ON_OPEN": "EMPTY_DIR", "CPL_VSIL_CURL_ALLOWED_EXTENSIONS": ".tif,.TIF",
    "GDAL_HTTP_CONNECTTIMEOUT": 10, "GDAL_HTTP_TIMEOUT": 40, "GDAL_HTTP_MAX_RETRY": 3, "GDAL_HTTP_RETRY_DELAY": 1,
    "GDAL_HTTP_MULTIRANGE": "YES", "GDAL_HTTP_MERGE_CONSECUTIVE_RANGES": "YES",
}

_tokens: dict = {}
_token_lock = threading.Lock()


class ArchiveError(RuntimeError):
    pass


def _token(collection: str) -> str:
    with _token_lock:
        got = _tokens.get(collection)
        if got and got[1] > time.time():
            return got[0]
        try:
            r = requests.get(TOKEN.format(collection=collection), headers={"User-Agent": USER_AGENT}, timeout=(10, 30))
            r.raise_for_status()
            token = r.json()["token"]
        except (requests.RequestException, ValueError, KeyError) as e:
            raise ArchiveError(f"Planetary Computer non raggiungibile ({type(e).__name__}).") from e
        # I permessi di lettura valgono poco meno di un'ora.
        _tokens[collection] = (token, time.time() + 1800)
        return token


def _search(source: dict, bbox: list, start: str, end: str) -> list:
    body = {
        "collections": [source["collection"]], "bbox": bbox, "datetime": f"{start}T00:00:00Z/{end}T23:59:59Z", "limit": 250,
        "query": {source["cloud_property"]: {"lt": 70}, **source.get("query", {})}, "sortby": [{"field": source["cloud_property"], "direction": "asc"}],
        "fields": {"include": ["id", "geometry", "properties.datetime", "properties.platform", "properties.proj:code", "properties.proj:epsg",
                               "properties.s2:processing_baseline", f"properties.{source['cloud_property']}"]
                   + [f"assets.{a}.href" for a in (*source["bands"], source["quality"])]},
    }
    for attempt in range(3):
        try:
            r = requests.post(STAC, json=body, headers={"User-Agent": USER_AGENT}, timeout=(10, 45))
            if r.status_code == 200:
                return r.json().get("features") or []
            if r.status_code not in (429, 500, 502, 503, 504):
                raise ArchiveError(f"Planetary Computer ha risposto {r.status_code}.")
        except (requests.RequestException, ValueError) as e:
            if attempt == 2:
                raise ArchiveError(f"Planetary Computer non raggiungibile ({type(e).__name__}).") from e
        time.sleep(2 * (attempt + 1))
    raise ArchiveError("Planetary Computer è sovraccarico: riprova fra qualche minuto.")


def periods(every: str, date_from: str, date_to: str, months: list | None = None) -> list:
    """Periodi [inizio, fine, etichetta] fra due date: uno per anno (in certi
    mesi soltanto, se indicati: la stessa stagione rende confrontabili i colori)
    o uno per mese. L'inverno sta a cavallo di due anni: "2019-20"."""
    a, b = date.fromisoformat(date_from), date.fromisoformat(date_to)
    months = sorted(set(months or range(1, 13)))
    if every == "month":
        spans = [(m, m) for m in months]
    else:
        # La stagione comincia dopo il buco più lungo fra i mesi scelti: con
        # dicembre, gennaio e febbraio comincia a dicembre. A pari buco, dal primo.
        k = max(range(len(months)), key=lambda i: ((months[i] - months[i - 1] - 1) % 12, -i)) if len(months) < 12 else 0
        spans = [(months[k], months[k - 1])]
    out = []
    for year in range(a.year, b.year + 2):
        for m0, m1 in spans:
            across = m0 > m1
            start, end = max(a, date(year - across, m0, 1)), min(b, date(year, m1, monthrange(year, m1)[1]))
            if start <= end:
                out.append([start.isoformat(), end.isoformat(), f"{year}-{m0:02d}" if every == "month" else f"{year - 1}-{year % 100:02d}" if across else f"{year}"])
    return out


def _is_striped(when: str, platform: str) -> bool:
    return platform == "landsat-7" and when[:10] >= L7_BROKEN


def _coverage(items: list, bbox: list, size: int = 40) -> float:
    """Parte dell'area dentro le impronte delle scene, dal catalogo: molti
    passaggi delle orbite vicine sfiorano appena il riquadro."""
    shapes = [f["geometry"] for f in items if f.get("geometry")]
    if len(shapes) < len(items):
        return 1.0
    return float(geometry_mask(shapes, (size, size), from_bounds(*bbox, size, size), invert=True).mean())


def _passes(features: list, source_key: str, bbox: list, striped: bool = False) -> list:
    """Le scene di uno stesso passaggio insieme: un'area a cavallo di due fogli
    va ricomposta. Dal passaggio meno nuvoloso, senza quelli che lasciano fuori
    troppa area. striped: solo quelle con le strisce."""
    groups: dict = {}
    for f in features:
        p = f.get("properties") or {}
        when, platform = str(p.get("datetime") or ""), str(p.get("platform") or "")
        if len(when) < 10 or _is_striped(when, platform) != striped or platform in ("landsat-1", "landsat-2", "landsat-3"):
            continue
        groups.setdefault((when[:10], platform), []).append(f)
    cloud = SOURCES[source_key]["cloud_property"]
    out = [{"date": d, "platform": pl, "items": fs, "cloud": sum(float(f["properties"].get(cloud) or 0) for f in fs) / len(fs)}
           for (d, pl), fs in groups.items() if _coverage(fs, bbox) >= 1 - MAX_BAD]
    out.sort(key=lambda g: g["cloud"])
    return out


def _read(href: str, collection: str, bbox: list, width: int, height: int, resampling, dtype) -> np.ndarray:
    # GDAL ricorda anche gli errori: senza, un 503 di un momento varrebbe finché dura il permesso.
    fresh = f"/vsicurl/https://{urlsplit(href).hostname}"
    with rasterio.Env(**_ENV, CPL_VSIL_CURL_NON_CACHED=fresh), rasterio.open(f"{href}?{_token(collection)}") as src, \
            WarpedVRT(src, crs="EPSG:4326", transform=from_bounds(*bbox, width, height), width=width, height=height,
                      resampling=resampling, src_nodata=0, nodata=0) as vrt:
        return vrt.read(1).astype(dtype)


def _classes(source_key: str, quality: np.ndarray) -> tuple[np.ndarray, np.ndarray]:
    """Pixel senza dati, e pixel di nuvola o d'ombra."""
    if source_key == "landsat":
        # Bit di QA_PIXEL: 0 senza dati, 1 nuvola dilatata, 3 nuvola, 4 ombra.
        empty = (quality == 0) | (quality & 1 != 0)
        return empty, ~empty & (quality & 0b11010 != 0)
    return np.isin(quality, (0, 1)), np.isin(quality, (3, 8, 9, 10))


def _look(source_key: str, group: dict, bbox: list, size: int = 96) -> tuple[np.ndarray, np.ndarray]:
    """Dove l'area non ha dati e dove è coperta da nuvole in questo passaggio,
    da una lettura piccola della mappa di qualità."""
    source = SOURCES[source_key]
    empty, cloud = np.ones((size, size), bool), np.zeros((size, size), bool)
    for f in group["items"]:
        q = _read(f["assets"][source["quality"]]["href"], source["collection"], bbox, size, size, Resampling.nearest, np.uint32)
        e, c = _classes(source_key, q)
        cloud |= empty & c
        empty &= e
    return empty, cloud


def _reflectance(source_key: str, item: dict, dn: np.ndarray) -> np.ndarray:
    if source_key == "landsat":
        return dn * 2.75e-5 - 0.2
    # Dal gennaio 2022 i valori Sentinel-2 hanno uno scarto di 1000.
    baseline = str(item["properties"].get("s2:processing_baseline") or "0")
    offset = 1000.0 if float(baseline or 0) >= 4.0 else 0.0
    return (dn - offset) / 10000.0


def _fill(first: np.ndarray, second: np.ndarray, window: int = 41) -> np.ndarray:
    """I vuoti del primo passaggio riempiti dal secondo, dopo averlo portato alla
    stessa luce: fra due date il mare e i campi cambiano tono, e senza la
    correzione le strisce si vedrebbero ancora. Lo scarto è quello medio attorno."""
    both = np.isfinite(first) & np.isfinite(second)
    if not both.any():
        return np.where(np.isfinite(first), first, second)
    diff = cv2.boxFilter(np.where(both, first - second, 0).astype(np.float32), -1, (window, window), normalize=False, borderType=cv2.BORDER_CONSTANT)
    n = cv2.boxFilter(both.astype(np.float32), -1, (window, window), normalize=False, borderType=cv2.BORDER_CONSTANT)
    shift = np.where(n > 20, diff / np.maximum(n, 1), 0)
    return np.where(np.isfinite(first), first, second + shift)


def _image(source_key: str, group: dict, bbox: list, width: int, height: int) -> np.ndarray:
    """Riflettanza al suolo nei tre colori (3, righe, colonne), NaN dove mancano i dati."""
    source = SOURCES[source_key]
    out = np.full((3, height, width), np.nan, np.float32)
    for f in group["items"]:
        cloud = False
        if group.get("merged"):
            # Le nuvole di un passaggio le copre un altro: se restassero, "il primo che c'è" sarebbe la nuvola.
            q = _read(f["assets"][source["quality"]]["href"], source["collection"], bbox, width, height, Resampling.nearest, np.uint32)
            cloud = _classes(source_key, q)[1]
        for k, band in enumerate(source["bands"]):
            dn = _read(f["assets"][band]["href"], source["collection"], bbox, width, height, Resampling.cubic, np.float32)
            v = np.where((dn > 0) & ~np.asarray(cloud), _reflectance(source_key, f, dn), np.nan)
            out[k] = _fill(out[k], v) if group.get("merged") else np.where(np.isfinite(out[k]), out[k], v)
    return out


def _render(images: list) -> list:
    """BGRA a 8 bit, con una sola scala per tutte le date: una resa scelta
    immagine per immagine farebbe sparire i cambiamenti veri."""
    tops = [float(np.nanpercentile(i, 98)) for i in images if np.isfinite(i).any()]
    white = min(WHITE[1], max(WHITE[0], float(np.median(tops)) * 1.1)) if tops else WHITE[1]
    out = []
    for i in images:
        r, g, b = np.round(np.clip(np.nan_to_num(i) / white, 0, 1) ** GAMMA * 255).astype(np.uint8)
        out.append(np.dstack([b, g, r, np.where(np.isfinite(i).all(0), 255, 0).astype(np.uint8)]))
    return out


def _looked(source_key: str, groups: list, bbox: list, failed: list):
    """failed: le date che non si sono potute leggere."""
    for g in groups:
        try:
            yield g, *_look(source_key, g, bbox)
        except (rasterio.errors.RasterioError, KeyError) as e:
            logger.warning("Mappa di qualità di %s non letta: %s", g["date"], type(e).__name__)
            failed.append(g["date"])


def best_pass(source_key: str, bbox: list, start: str, end: str, months: list | None = None, max_bad: float = MAX_BAD) -> dict | None:
    """Il passaggio più pulito sull'area nel periodo (solo in quei mesi, se
    indicati), None se non ce n'è. ArchiveError se non si è potuto guardare."""
    features = _search(SOURCES[source_key], bbox, start, end)
    if months:
        features = [f for f in features if int(str((f.get("properties") or {}).get("datetime") or "0000-00")[5:7]) in months]
    best, failed = None, []
    for g, empty, cloud in _looked(source_key, _passes(features, source_key, bbox)[:CANDIDATES], bbox, failed):
        g["bad"] = float((empty | cloud).mean())
        if best is None or g["bad"] < best["bad"]:
            best = g
        if g["bad"] < 0.01:
            break
    if best and best["bad"] <= max_bad:
        return best
    merged = _merged(source_key, features, bbox, failed)
    if merged is None and failed:
        raise ArchiveError("Planetary Computer: lettura non riuscita per " + ("un passaggio." if len(failed) == 1 else f"{len(failed)} passaggi."))
    return merged


def _merged(source_key: str, features: list, bbox: list, failed: list) -> dict | None:
    """Più passaggi di Landsat 7 con le strisce, uniti in un'immagine sola."""
    left, used = None, []
    for g, empty, cloud in _looked(source_key, _passes(features, source_key, bbox, striped=True)[:2 * STRIPED], bbox, failed):
        if cloud.mean() > STRIPED_CLOUD:
            continue
        rest = empty | cloud if left is None else left & (empty | cloud)
        if left is not None and rest.mean() > left.mean() - 0.005:
            continue  # stesse strisce: non aggiunge niente
        left = rest
        used.append(g)
        if len(used) == STRIPED or left.mean() < 0.01:
            break
    if not used or left.mean() > STRIPED_BAD:
        return None
    return {"date": used[0]["date"], "platform": "landsat-7", "items": [f for g in used for f in g["items"]],
            "bad": float(left.mean()), "merged": [g["date"] for g in used]}


def frames(source_key: str, bbox: list, every: str, date_from: str, date_to: str, width: int, height: int,
           months: list | None = None, deadline: float | None = None, pick=best_pass, image=_image) -> dict:
    """Un'immagine per periodo. @return {'frames': [{date, platform, label, bad, image}], 'missing': [etichette]}"""
    source = SOURCES[source_key]
    first = f"{source['since']}-01-01"
    spans = periods(every, max(date_from, first), min(date_to, date.today().isoformat()), months)
    if not spans:
        raise ArchiveError(f"{source['name']} ha immagini dal {source['since']}: scegli un periodo successivo.")
    if len(spans) > MAX_FRAMES:
        raise ArchiveError(f"Troppe immagini ({len(spans)}, massimo {MAX_FRAMES}): accorcia il periodo o scegline una all'anno.")
    errors: list = []

    def one(span):
        if deadline is not None and time.monotonic() > deadline:
            errors.append("tempo esaurito")
            return None
        try:
            g = pick(source_key, bbox, span[0], span[1], months)
            if g is None:
                return None
            return {"date": g["date"], "platform": g["platform"], "label": span[2], "bad": round(g["bad"], 3), "merged": g.get("merged"),
                    "image": image(source_key, g, bbox, width, height)}
        except (ArchiveError, rasterio.errors.RasterioError, KeyError, ValueError) as e:
            # Il messaggio di GDAL può contenere l'indirizzo firmato: solo il tipo.
            errors.append(str(e) if isinstance(e, ArchiveError) else f"lettura non riuscita ({type(e).__name__})")
            return None

    with ThreadPoolExecutor(max_workers=WORKERS) as pool:
        got = list(pool.map(one, spans))
    found = [f for f in got if f]
    if not found:
        raise ArchiveError(f"Nessuna immagine {source['name']} pulita nel periodo." + (f" Errori: {errors[0]}" if errors else ""))
    for f, img in zip(found, _render([f["image"] for f in found])):
        f["image"] = img
    return {"frames": found, "missing": [s[2] for s, f in zip(spans, got) if not f], "errors": sorted(set(errors)), "credit": source["credit"]}
