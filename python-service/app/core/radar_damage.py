"""Stima dei danni agli edifici dal radar Sentinel-1, con il metodo PWTT.

Un edificio crollato riflette il radar in modo diverso da uno in piedi. Un solo
passaggio prima e uno dopo non bastano a dirlo: il segnale radar cambia sempre
un po', per la pioggia o per il rumore. Il Pixel-Wise T-Test (O. Ballinger,
"Open Access Battle Damage Detection via Pixel-Wise T-Test on Sentinel-1
Imagery", arXiv:2405.06323) confronta invece un anno di passaggi prima
dell'evento con quelli dei due mesi dopo, e misura di quanto la media si è
spostata rispetto a quanto quel punto oscilla di solito.

Qui il metodo è riscritto da zero seguendo il codice pubblicato dall'autore
(github.com/oballinger/PWTT, versione 0.1.0):

1. ogni passaggio, in potenza, con filtro di Lee 3×3 (5 viste) e poi logaritmo;
2. per ogni orbita e polarizzazione, |media dopo - media prima| divisa per
   l'errore standard (varianze separate, Welch); servono almeno 3 passaggi prima
   e 2 dopo. Orbite diverse non si mescolano: vedono gli edifici da lati diversi;
3. le orbite si combinano pesandole con i gradi di libertà (Stouffer), e fra VV
   e VH vale la maggiore;
4. solo dove c'è edificato (vedi worldcover.py; l'autore usa Dynamic World, che
   sta su Google Earth Engine);
5. mediana 3×3, poi media con le medie circolari a 50, 100 e 150 m.

Oltre 3,3 il punto è considerato danneggiato. Sulle città di verifica
dell'autore quella soglia trova l'82% degli edifici danneggiati, e il 70% di
quelli che segnala lo è davvero (vedi THRESHOLDS). Limiti: tende a segnalare
troppo, soprattutto accanto ai danni veri (la risoluzione è di 10 m e le medie
allargano le macchie); misura un cambiamento, non la sua causa: anche un
cantiere o una demolizione spostano il segnale.

Controllo. Quanto T produca un posto dove non è successo niente cambia molto:
stagione, pioggia, numero di orbite (Antakya, a una data tranquilla: un quarto
della città oltre 3,3, il 3% oltre 4). Per questo lo stesso calcolo si ripete
sugli ultimi passaggi PRIMA dell'evento, tanti quanti quelli dopo, contro il
resto dell'anno: sono immagini già scaricate. Ciò che supera la soglia
anche lì non dipende dall'evento. La soglia proposta è la prima con cui il rumore,
così misurato, è al massimo un decimo di quanto si segnala. È una prova sola, su un
solo periodo: un controllo pulito rende più credibile la mappa, non la dimostra.
"""
import logging
import time
import warnings
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone
from functools import partial

import cv2
import numpy as np
import rasterio
from rasterio.io import MemoryFile
from rasterio.transform import from_bounds

from . import worldcover
from .sentinelhub_client import (
    S1_DB_MIN,
    S1_DB_STEP,
    SentinelHubError,
    _iso,
    fetch_sentinel1_db,
    s1_db_units,
    search_sentinel1,
)

logger = logging.getLogger(__name__)

PIXEL_M = 10.0
PRE_MONTHS = 12
POST_MONTHS = 2
MIN_PRE = 3
MIN_POST = 2
LOOKS = 5
BUILT_MIN = 0.1
RADII_M = (50, 100, 150)

# Soglie proposte, con precisione (quanti dei segnalati lo sono davvero) e
# richiamo (quanti dei danneggiati vengono trovati) sugli edifici delle città di
# verifica dell'autore (README del progetto).
THRESHOLDS = {
    2.0: {"precision": 0.392, "recall": 0.976},
    3.3: {"precision": 0.700, "recall": 0.824},
    4.0: {"precision": 0.777, "recall": 0.628},
    5.0: {"precision": 0.824, "recall": 0.319},
}
DEFAULT_THRESHOLD = 3.3
# Parte di quanto si segnala che, a giudicare dal controllo, può essere rumore.
MAX_NOISE = 0.1
# Parte dell'edificato su cui il controllo deve essere calcolabile per valere.
MIN_CONTROLLED = 0.5

# Oltre questi numeri i passaggi in più costano quota e non cambiano il
# risultato: si prendono distribuiti su tutto il periodo.
MAX_PRE_PER_ORBIT = 32
MAX_POST_PER_ORBIT = 12
# Sotto questo numero di passaggi dopo l'evento i T oscillano molto di più di
# quelli su cui sono tarate le soglie (due mesi, circa cinque passaggi).
FEW_POST = 4
MAX_ORBITS = 3
WORKERS = 4
CHUNK = 8
# Quota di passaggi che si può perdere (errori del servizio) senza rinunciare.
MAX_FAILED = 0.2

# T nella mappa per il browser: un livello ogni 0,05, 0 = fuori dall'edificato.
T_PER_LEVEL = 0.05


class DamageError(RuntimeError):
    pass


# ---------- Scelta dei passaggi ----------

def _months(day: datetime, n: int) -> datetime:
    y, m = divmod(day.year * 12 + day.month - 1 + n, 12)
    for d in (day.day, 30, 29, 28):
        try:
            return day.replace(year=y, month=m + 1, day=d)
        except ValueError:
            continue
    raise ValueError("data")


def _spread(items: list, n: int) -> list:
    """n elementi distribuiti su tutta la lista."""
    if len(items) <= n:
        return items
    return [items[round(i * (len(items) - 1) / (n - 1))] for i in range(n)]


def plan(bbox: list, event: str, width: int, height: int, pre_months: int = PRE_MONTHS,
         post_months: int = POST_MONTHS, today: datetime | None = None, search=search_sentinel1) -> dict:
    """Passaggi da usare per ogni orbita e costo previsto, senza scaricare nulla."""
    try:
        day = datetime.strptime(event, "%Y-%m-%d").replace(tzinfo=timezone.utc)
    except ValueError as e:
        raise DamageError("Data dell'evento non valida (formato AAAA-MM-GG).") from e
    if day.year < 2014:
        raise DamageError("Sentinel-1 vola dal 2014: per un evento precedente non ci sono passaggi.")
    now = today or datetime.now(timezone.utc)
    if day.date() >= now.date():
        raise DamageError("La data dell'evento deve essere passata: servono passaggi successivi.")
    fmt = "%Y-%m-%d"
    pre_from = _months(day, -pre_months)
    post_to = min(_months(day, post_months), now)
    # Il giorno dell'evento resta fuori da entrambi: non si sa se il passaggio
    # sia di prima o di dopo.
    pre = search(bbox, pre_from.strftime(fmt), (day - timedelta(days=1)).strftime(fmt))["passes"]
    post = search(bbox, (day + timedelta(days=1)).strftime(fmt), post_to.strftime(fmt))["passes"]

    orbits = []
    for number in sorted({p["relative_orbit"] for p in pre + post if p.get("relative_orbit") is not None}):
        a = sorted((p for p in pre if p.get("relative_orbit") == number), key=lambda p: p["datetime"])
        b = sorted((p for p in post if p.get("relative_orbit") == number), key=lambda p: p["datetime"])
        usable = len(a) >= MIN_PRE and len(b) >= MIN_POST
        b = _spread(b, MAX_POST_PER_ORBIT)
        # Gli ultimi prima dell'evento fanno da controllo: tanti quanti quelli
        # dopo, né più né meno, e ravvicinati allo stesso modo. Con tre contro
        # due il rumore risulterebbe molto minore del vero.
        since = _iso(day - (post_to - day))
        late = _spread([p for p in a if p["datetime"] >= since], MAX_POST_PER_ORBIT)
        late = late[-len(b):] if len(late) >= len(b) > 0 else a[max(0, len(a) - len(b)):]
        early = a[:a.index(late[0])] if late else a
        a = _spread(early, MAX_PRE_PER_ORBIT - len(late)) + late
        orbits.append({
            "relative_orbit": number,
            "orbit_state": (a + b)[0].get("orbit_state"),
            "pre": [p["datetime"] for p in a],
            "post": [p["datetime"] for p in b],
            "control": len(late),
            "usable": usable,
        })
    good = sorted((o for o in orbits if o["usable"]), key=lambda o: -min(len(o["pre"]), 4 * len(o["post"])))
    for o in good[MAX_ORBITS:]:
        o["usable"] = False
    good = good[:MAX_ORBITS]
    count = sum(len(o["pre"]) + len(o["post"]) for o in good)
    return {
        "event": event,
        "pre_from": pre_from.strftime(fmt),
        "post_to": post_to.strftime(fmt),
        "orbits": orbits,
        "passes": count,
        "units": round(count * s1_db_units(width, height), 1),
        "post_note": post_note([len(o["post"]) for o in good]),
        "width": width,
        "height": height,
        "min_pre": MIN_PRE,
        "min_post": MIN_POST,
    }


def post_note(counts: list) -> str | None:
    """Avviso quando qualche orbita ha pochi passaggi dopo l'evento."""
    few = [n for n in counts if n < FEW_POST]
    if not few:
        return None
    return (f"Pochi passaggi radar dopo l'evento (il minimo per orbita è {min(few)}, ne servirebbero almeno {FEW_POST}): il rumore è molto "
            "più alto e la soglia proposta può salire fino a trovare solo un terzo dei danni. "
            "Se si può, ripeti il calcolo quando ce ne sono di più.")


# ---------- Calcolo ----------

def decode(tiff: bytes, dark: bool = False) -> np.ndarray:
    """VV e VH in potenza (2, righe, colonne), NaN dove mancano i dati.

    I punti con una polarizzazione sotto il rumore (vedi S1_DB_MIN) restano solo
    con `dark`: servono a chi misura il mare; qui, dove si lavora sul logaritmo,
    un valore inventato vicino a zero falserebbe medie e varianze."""
    with MemoryFile(tiff) as mem, mem.open() as src:
        if src.count < 2:
            raise DamageError("Il passaggio radar non ha le due polarizzazioni attese.")
        dn = src.read([1, 2]).astype(np.float32)
    missing = (dn <= (0 if dark else 1)).any(axis=0)
    db = np.where(missing, np.nan, S1_DB_MIN + dn * S1_DB_STEP)
    return np.power(10.0, db / 10.0, dtype=np.float32)


def _box(a: np.ndarray, size: int) -> np.ndarray:
    return cv2.boxFilter(a, cv2.CV_64F, (size, size), normalize=False, borderType=cv2.BORDER_CONSTANT)


def lee(power: np.ndarray, looks: float = LOOKS, size: int = 3) -> np.ndarray:
    """Filtro di Lee: dove il segnale oscilla quanto ci si aspetta dal solo
    rumore si prende la media dei vicini, dove oscilla di più resta com'è."""
    valid = np.isfinite(power)
    x = np.where(valid, power, 0).astype(np.float64)
    n = np.maximum(_box(valid.astype(np.float64), size), 1)
    mean = _box(x, size) / n
    var = np.maximum(_box(x * x, size) / n - mean * mean, 0)
    eta2 = 1.0 / looks
    with np.errstate(divide="ignore", invalid="ignore"):
        weight = np.where(var > 0, np.maximum(0, (var - mean * mean * eta2) / (1 + eta2) / var), 0)
    return np.where(valid, (1 - weight) * mean + weight * x, np.nan).astype(np.float32)


class Moments:
    """Media e varianza pixel per pixel, un passaggio alla volta: un anno di
    immagini tenute tutte in memoria occuperebbe centinaia di MB."""

    def __init__(self, shape: tuple):
        self.n = np.zeros(shape, np.int32)
        self.mean = np.zeros(shape, np.float64)
        self.m2 = np.zeros(shape, np.float64)

    def add(self, x: np.ndarray) -> None:
        ok = np.isfinite(x)
        x = np.where(ok, x, 0)
        self.n += ok
        delta = np.where(ok, x - self.mean, 0)
        self.mean += delta / np.maximum(self.n, 1)
        self.m2 += delta * np.where(ok, x - self.mean, 0)

    def plus(self, other: "Moments") -> "Moments":
        """I due gruppi di passaggi insieme (formula di Chan)."""
        out = Moments(self.n.shape)
        out.n = self.n + other.n
        total = np.maximum(out.n, 1)
        delta = other.mean - self.mean
        out.mean = np.where(self.n == 0, other.mean, self.mean + delta * other.n / total)
        out.m2 = self.m2 + other.m2 + delta ** 2 * self.n * other.n / total
        return out

    def variance(self) -> np.ndarray:
        # Sul numero di passaggi, non su n-1: così fa il codice dell'autore
        # (ee.Reducer.stdDev), e su quello sono tarate le soglie.
        return self.m2 / np.maximum(self.n, 1)


def welch(pre: Moments, post: Moments) -> tuple[np.ndarray, np.ndarray]:
    """|t| e gradi di libertà; NaN dove i passaggi non bastano."""
    ok = (pre.n >= MIN_PRE) & (post.n >= MIN_POST)
    a = pre.variance() / np.maximum(pre.n, 1)
    b = post.variance() / np.maximum(post.n, 1)
    with np.errstate(divide="ignore", invalid="ignore"):
        t = np.abs(post.mean - pre.mean) / np.sqrt(a + b)
        df = (a + b) ** 2 / (a ** 2 / np.maximum(pre.n - 1, 1) + b ** 2 / np.maximum(post.n - 1, 1))
    ok &= np.isfinite(t) & np.isfinite(df)
    return np.where(ok, t, np.nan).astype(np.float32), np.where(ok, df, 0.0).astype(np.float32)


def combine(per_orbit: list) -> np.ndarray:
    """Orbite pesate con i gradi di libertà, poi la maggiore fra VV e VH.
    per_orbit: [(t, gradi di libertà), …], ciascuno (2, righe, colonne)."""
    num = 0.0
    den = 0.0
    for t, df in per_orbit:
        w = np.sqrt(np.max(df, axis=0))
        num = num + np.where(np.isfinite(t), t, 0) * w
        den = den + np.where(np.isfinite(t), w * w, 0)
    with np.errstate(divide="ignore", invalid="ignore"):
        z = np.where(den > 0, num / np.sqrt(den), np.nan)
    return np.max(np.where(np.isfinite(z), z, -1), axis=0)


def _disk(radius_m: float, px_m: float, py_m: float) -> np.ndarray:
    rx, ry = int(radius_m / px_m), int(radius_m / py_m)
    y, x = np.mgrid[-ry:ry + 1, -rx:rx + 1]
    k = ((x * px_m) ** 2 + (y * py_m) ** 2 <= radius_m ** 2).astype(np.float64)
    return k


def smooth(t: np.ndarray, mask: np.ndarray, px_m: float, py_m: float) -> np.ndarray:
    """Mediana 3×3 e medie circolari, contando solo i pixel dell'edificato: al
    bordo di un paese i campi attorno non devono diluire il risultato."""
    # Mediana dei soli vicini validi.
    shifts = [(dy, dx) for dy in (-1, 0, 1) for dx in (-1, 0, 1)]
    pad = np.pad(np.where(mask, t, np.nan), 1, constant_values=np.nan)
    h, w = t.shape
    with warnings.catch_warnings():
        warnings.simplefilter("ignore", RuntimeWarning)  # pixel senza alcun vicino valido
        med = np.nanmedian(np.stack([pad[1 + dy:1 + dy + h, 1 + dx:1 + dx + w] for dy, dx in shifts]), axis=0)
    base = np.where(mask, np.nan_to_num(med), 0).astype(np.float64)
    m = mask.astype(np.float64)
    total = base.copy()
    for r in RADII_M:
        k = _disk(r, px_m, py_m)
        s = cv2.filter2D(base, cv2.CV_64F, k, borderType=cv2.BORDER_CONSTANT)
        n = cv2.filter2D(m, cv2.CV_64F, k, borderType=cv2.BORDER_CONSTANT)
        total += s / np.maximum(n, 1)
    return np.where(mask, total / (1 + len(RADII_M)), np.nan).astype(np.float32)


def spots(t: np.ndarray, threshold: float, bbox: list, px_m: float, py_m: float, limit: int = 60) -> list:
    """Zone oltre la soglia, dalla più estesa: centro, area, valore massimo e
    contorno in longitudine e latitudine."""
    h, w = t.shape
    hot = (np.nan_to_num(t, nan=0.0) > threshold).astype(np.uint8)
    n, labels, st, centers = cv2.connectedComponentsWithStats(hot, connectivity=8)
    order = sorted(range(1, n), key=lambda i: -st[i, cv2.CC_STAT_AREA])

    def geo(x, y):
        return [round(bbox[0] + x / w * (bbox[2] - bbox[0]), 6), round(bbox[3] - y / h * (bbox[3] - bbox[1]), 6)]

    out = []
    for i in order[:limit]:
        x0, y0, bw, bh = (int(st[i, k]) for k in (cv2.CC_STAT_LEFT, cv2.CC_STAT_TOP, cv2.CC_STAT_WIDTH, cv2.CC_STAT_HEIGHT))
        part = labels[y0:y0 + bh, x0:x0 + bw] == i
        values = np.where(part, t[y0:y0 + bh, x0:x0 + bw], 0)
        py, px = np.unravel_index(int(np.argmax(values)), values.shape)
        # Contorno sui bordi dei pixel: ingrandito, così un pixel solo resta un quadrato.
        big = cv2.resize(part.astype(np.uint8), None, fx=4, fy=4, interpolation=cv2.INTER_NEAREST)
        contours, _ = cv2.findContours(big, cv2.RETR_EXTERNAL, cv2.CHAIN_APPROX_SIMPLE)
        c = max(contours, key=cv2.contourArea) if contours else None
        ring = cv2.approxPolyDP(c, 2.0, True)[:, 0, :] if c is not None else np.empty((0, 2))
        out.append({
            "center": geo(centers[i][0] + 0.5, centers[i][1] + 0.5),
            "peak": geo(x0 + px + 0.5, y0 + py + 0.5),
            "area_m2": round(int(st[i, cv2.CC_STAT_AREA]) * px_m * py_m),
            "t_max": round(float(values.max()), 2),
            "polygon": [geo(x0 + (x + 0.5) / 4, y0 + (y + 0.5) / 4) for x, y in ring] if len(ring) >= 3 else [],
        })
    return out


def _fetch(bbox: list, when: str, w: int, h: int, deadline: float | None = None, dark: bool = False):
    try:
        return decode(fetch_sentinel1_db(bbox, when, w, h, deadline), dark)
    except (SentinelHubError, DamageError, rasterio.errors.RasterioError) as e:
        logger.warning("Passaggio radar %s non letto: %s", when, e)
        return e


def run(bbox: list, the_plan: dict, px_m: float, py_m: float, use_mask: bool = True, fetch=None,
        built=worldcover.built_fraction, deadline: float | None = None) -> dict:
    """Scarica i passaggi del piano e calcola la mappa. Restituisce la matrice
    dei T e quella di controllo (NaN fuori dall'edificato; controllo None se i
    passaggi prima dell'evento non bastano) e le statistiche. deadline: vedi
    sentinelhub_client._post."""
    fetch = fetch or partial(_fetch, deadline=deadline)
    w, h = the_plan["width"], the_plan["height"]
    orbits = [o for o in the_plan["orbits"] if o["usable"]]
    if not orbits:
        raise DamageError(f"Non ci sono abbastanza passaggi radar della stessa orbita: ne servono almeno {MIN_PRE} prima e {MIN_POST} dopo l'evento.")

    # Prima la maschera, che costa poco: se manca l'edificato non si spende quota.
    mask_note = None
    fraction = None
    if use_mask:
        try:
            fraction = built(bbox, w, h)
        except worldcover.WorldCoverError as e:
            mask_note = f"{e} La stima copre tutta l'area: fuori dagli abitati i valori non indicano danni."
    mask = fraction > BUILT_MIN if fraction is not None else np.ones((h, w), bool)
    if not mask.any():
        raise DamageError("Nell'area non risultano edifici (mappa ESA WorldCover 2021): il metodo vale solo per l'edificato.")

    results, quiet, used, failed, last_error = [], [], [], 0, None
    with ThreadPoolExecutor(max_workers=WORKERS) as pool:
        for o in orbits:
            early, late, post = sides = [Moments((2, h, w)) for _ in range(3)]
            read = [0, 0, 0]
            # Prima quelli dopo l'evento: se qualcuno non si legge, anche il
            # controllo ne usa uno di meno.
            for k in (2, 1, 0):
                cut = max(0, len(o["pre"]) - min(o["control"], read[2]))
                moments, dates = sides[k], (o["pre"][:cut], o["pre"][cut:], o["post"])[k]
                for i in range(0, len(dates), CHUNK):
                    if deadline is not None and time.monotonic() > deadline:
                        raise DamageError("Il calcolo richiede troppo tempo: Copernicus limita le richieste al minuto. Riprova più tardi, o con un'area più piccola.")
                    for got in pool.map(lambda d: fetch(bbox, d, w, h), dates[i:i + CHUNK]):
                        if isinstance(got, Exception):
                            failed, last_error = failed + 1, got
                            continue
                        if got.shape != (2, h, w):
                            raise DamageError("Il servizio ha restituito un'immagine di dimensioni diverse da quelle chieste.")
                        with np.errstate(divide="ignore", invalid="ignore"):
                            moments.add(np.log(np.stack([lee(got[0]), lee(got[1])])))
                        read[k] += 1
                    if failed > max(1, MAX_FAILED * the_plan["passes"]):
                        raise DamageError(f"Troppi passaggi radar non scaricati ({failed}): {last_error}")
            if read[0] + read[1] < MIN_PRE or read[2] < MIN_POST:
                continue  # persi troppi passaggi: l'orbita non dice niente
            results.append(welch(early.plus(late), post))
            if read[0] >= MIN_PRE and read[1] >= MIN_POST:
                quiet.append(welch(early, late))
            used.append({"relative_orbit": o["relative_orbit"], "orbit_state": o["orbit_state"], "pre": read[0] + read[1], "post": read[2]})
    if not results:
        raise DamageError(f"Troppi passaggi radar non scaricati ({failed}): {last_error}")
    raw = combine(results)
    known = raw >= 0
    mask &= known
    if not mask.any():
        raise DamageError("I passaggi radar trovati non coprono gli edifici dell'area.")
    t = smooth(raw, mask, px_m, py_m)
    # Stesse orbite, o i due livelli non sarebbero confrontabili.
    control = None
    if len(quiet) == len(results):
        raw = combine(quiet)
        control = np.where(mask, smooth(raw, mask & (raw >= 0), px_m, py_m), np.nan).astype(np.float32)

    cell = px_m * py_m
    built_px = int(mask.sum())
    # Prima e dopo si confrontano sugli stessi pixel: dove il controllo non si
    # può calcolare non vuol dire che fosse tranquillo.
    known = None
    if control is not None:
        known = np.isfinite(control)
        if known.sum() < MIN_CONTROLLED * built_px:
            control = known = None
    by_threshold = []
    suggested = None
    for limit, quality in THRESHOLDS.items():
        hot = np.nan_to_num(t, nan=0.0) > limit
        n = int(hot.sum())
        before = None if known is None else round(float((control[known] > limit).mean()), 4)
        if suggested is None and limit >= DEFAULT_THRESHOLD and (before is None or n == 0 or before <= MAX_NOISE * float(hot[known].mean())):
            suggested = limit
        by_threshold.append({"threshold": limit, **quality, "area_m2": round(n * cell), "share": round(n / built_px, 4),
                             "control_share": before, "spots": spots(t, limit, bbox, px_m, py_m)})
    return {
        "t": t,
        "control": control,
        "stats": {
            "built_m2": round(built_px * cell),
            "area_m2": round(h * w * cell),
            "t_median": round(float(np.nanmedian(t)), 2),
            "t_max": round(float(np.nanmax(t)), 2),
            "masked": fraction is not None,
            "mask_note": mask_note,
            "orbits": used,
            "post_note": post_note([o["post"] for o in used]),
            "failed_passes": failed,
            "thresholds": by_threshold,
            # Se il rumore è troppo con ogni soglia, resta la più alta.
            "suggested": suggested or max(THRESHOLDS),
        },
    }


def to_levels(t: np.ndarray) -> np.ndarray:
    """T a 8 bit per il browser: 0 fuori dall'edificato, poi 0,05 per livello."""
    level = np.clip(np.round(np.nan_to_num(t, nan=0.0) / T_PER_LEVEL), 1, 255)
    return np.where(np.isfinite(t), level, 0).astype(np.uint8)


def write_levels(t: np.ndarray, control: np.ndarray | None, path) -> None:
    """Immagine per il browser: T nel canale rosso, controllo nel verde."""
    r = to_levels(t)
    g = to_levels(control) if control is not None else np.zeros_like(r)
    cv2.imwrite(str(path), np.dstack([np.zeros_like(r), g, r]))


def write_geotiff(t: np.ndarray, control: np.ndarray | None, bbox: list, path) -> None:
    h, w = t.shape
    bands = [(t, "T (PWTT)")] + ([(control, "T di controllo, prima dell'evento")] if control is not None else [])
    with rasterio.open(path, "w", driver="GTiff", width=w, height=h, count=len(bands), dtype="float32", crs="EPSG:4326",
                       transform=from_bounds(*bbox, w, h), nodata=float("nan"), compress="deflate", predictor=3) as dst:
        for i, (band, name) in enumerate(bands, 1):
            dst.write(band.astype(np.float32), i)
            dst.set_band_description(i, name)
