"""Passaggi dei satelliti da osservazione sopra un'area.

Le orbite pubbliche (CelesTrak) dicono dove sarà ogni satellite nei prossimi
giorni; da lì si ricava quando può vedere l'area, con quale inclinazione e con
quale sole. Serve in due direzioni: sapere quando arriverà la prossima immagine
gratuita e quali satelliti commerciali possono riprendere un posto, e quando.

Che cosa vuol dire "passaggio" dipende dal satellite:
- Sentinel-2 e Landsat riprendono sempre la stessa striscia sotto di sé: se
  l'area ci cade dentro, l'immagine ci sarà (nuvole a parte);
- Sentinel-1 guarda a destra della rotta e segue un piano di acquisizione: la
  ripresa è probabile, non certa;
- i satelliti commerciali si inclinano su richiesta: il passaggio è solo
  un'opportunità, e nessuno dice se l'abbiano usata.

Precisione: pochi chilometri e qualche secondo con elementi di oggi, decine di
chilometri dopo dieci giorni o se il satellite manovra. Il formato è quello
OMM in CSV: il vecchio TLE non può più indicare i satelliti con numero di
catalogo a sei cifre.
"""
import csv
import math
from datetime import datetime, timedelta, timezone

import numpy as np
from sgp4 import omm
from sgp4.api import Satrec, jday

from . import open_sources

URL = "https://celestrak.org/NORAD/elements/gp.php"
CREDIT = "Orbite: CelesTrak (elementi GP della U.S. Space Force)"
# CelesTrak rinnova gli elementi ogni due ore e chiede di non rileggerli prima;
# per passaggi di giorni bastano due letture al giorno.
MAX_AGE_S = 12 * 3600
STALE_S = 7 * 86400
MAX_DAYS = 10
# Elementi più vecchi di così vengono da un satellite spento o perso di vista.
MAX_ELEMENT_AGE_DAYS = 14
MIN_SUN_DEG = 10.0

A = 6378.137
F = 1 / 298.257223563
E2 = F * (2 - F)
MU = 398600.4418
J2 = 1.08262668e-3
OMEGA = 7.2921158553e-5

# Famiglie di satelliti: name = inizio del nome nel catalogo (o numeri di
# catalogo), source = insieme di CelesTrak da leggere, gsd = dettaglio in metri.
#   half_km   mezza striscia di un sensore che guarda sempre in basso
#   max_tilt  inclinazione massima (gradi dal verticale) di uno che si orienta
#   look      angolo d'incidenza minimo e massimo di un radar
FAMILIES = [
    {"key": "s2", "name": "Sentinel-2", "ids": [40697, 42063, 60989], "source": "resource", "group": "free",
     "sensor": "optical", "gsd": 10, "half_km": 145},
    {"key": "l89", "name": "Landsat 8/9", "ids": [39084, 49260], "source": "resource", "group": "free",
     "sensor": "optical", "gsd": 30, "half_km": 92.5},
    # Sentinel-1A e 1B non riprendono più: dal 2026 il servizio è di 1C e 1D.
    {"key": "s1", "name": "Sentinel-1", "ids": [62261, 66315], "source": "SENTINEL-1", "group": "free",
     "sensor": "radar", "gsd": 20, "look": (29.1, 46.0), "side": "right"},
    {"key": "wv", "name": "WorldView / GeoEye", "ids": [32060, 33331, 35946, 40115], "source": "resource", "group": "optical",
     "sensor": "optical", "gsd": 0.4, "max_tilt": 40},
    {"key": "legion", "name": "WorldView Legion", "prefix": "LEGION", "source": "LEGION", "group": "optical",
     "sensor": "optical", "gsd": 0.3, "max_tilt": 40},
    {"key": "pneo", "name": "Pléiades Neo", "prefix": "PLEIADES NEO", "source": "resource", "group": "optical",
     "sensor": "optical", "gsd": 0.3, "max_tilt": 45},
    {"key": "pleiades", "name": "Pléiades 1", "ids": [38012, 39019], "source": "resource", "group": "optical",
     "sensor": "optical", "gsd": 0.5, "max_tilt": 45},
    {"key": "spot", "name": "SPOT 6", "ids": [38755], "source": "resource", "group": "optical",
     "sensor": "optical", "gsd": 1.5, "max_tilt": 30},
    {"key": "skysat", "name": "SkySat", "prefix": "SKYSAT", "source": "SKYSAT", "group": "optical",
     "sensor": "optical", "gsd": 0.5, "max_tilt": 30},
    {"key": "kompsat", "name": "KOMPSAT-3", "ids": [38338, 40536], "source": "resource", "group": "optical",
     "sensor": "optical", "gsd": 0.6, "max_tilt": 30},
    {"key": "iceye", "name": "ICEYE", "prefix": "ICEYE", "source": "ICEYE", "group": "radar",
     "sensor": "radar", "gsd": 0.5, "look": (15, 45)},
    {"key": "capella", "name": "Capella", "prefix": "CAPELLA", "source": "CAPELLA", "group": "radar",
     "sensor": "radar", "gsd": 0.5, "look": (15, 45)},
    {"key": "umbra", "name": "Umbra", "prefix": "UMBRA", "source": "UMBRA", "group": "radar",
     "sensor": "radar", "gsd": 0.5, "look": (15, 45)},
    {"key": "csk", "name": "COSMO-SkyMed", "ids": [32376, 37216, 44873, 51444, 67304], "source": "resource", "group": "radar",
     "sensor": "radar", "gsd": 1, "look": (20, 55)},
    {"key": "tsx", "name": "TerraSAR-X", "ids": [31698, 36605], "source": "resource", "group": "radar",
     "sensor": "radar", "gsd": 1, "look": (20, 55)},
]
GROUPS = ("free", "optical", "radar")


def _check(path) -> None:
    """CelesTrak risponde "No GP data found" con il codice di una risposta buona."""
    with open(path, newline="", encoding="utf-8", errors="replace") as f:
        rows = csv.DictReader(f)
        if not {"NORAD_CAT_ID", "OBJECT_NAME", "EPOCH", "MEAN_MOTION"} <= set(rows.fieldnames or []) or next(rows, None) is None:
            raise open_sources.SourceError("risposta senza orbite")


def _family_rows(family: dict) -> list:
    source = family["source"]
    query = {"GROUP": source} if source.islower() else {"NAME": source}
    path, _ = open_sources.fetch(f"celestrak-{source}", URL, MAX_AGE_S, what="Orbite dei satelliti (CelesTrak)",
                                 params=query | {"FORMAT": "csv"}, stale_s=STALE_S, check=_check)
    with open(path, newline="", encoding="utf-8") as f:
        rows = list(csv.DictReader(f))
    if "ids" in family:
        return [r for r in rows if int(r["NORAD_CAT_ID"]) in family["ids"]]
    return [r for r in rows if r["OBJECT_NAME"].startswith(family["prefix"])]


def _satellite(row: dict) -> Satrec:
    sat = Satrec()
    omm.initialize(sat, row)
    return sat


def gmst(jd: np.ndarray) -> np.ndarray:
    """Tempo siderale di Greenwich in radianti (IAU 1982), con UT1 = UTC."""
    t = (np.asarray(jd, float) - 2451545.0) / 36525.0
    s = 67310.54841 + (876600.0 * 3600 + 8640184.812866) * t + 0.093104 * t**2 - 6.2e-6 * t**3
    return np.radians((s % 86400.0) / 240.0) % (2 * math.pi)


def _ecef(lon: float, lat: float) -> np.ndarray:
    lo, la = math.radians(lon), math.radians(lat)
    n = A / math.sqrt(1 - E2 * math.sin(la) ** 2)
    return np.array([n * math.cos(la) * math.cos(lo), n * math.cos(la) * math.sin(lo), n * (1 - E2) * math.sin(la)])


def _up(lon: float, lat: float) -> np.ndarray:
    lo, la = math.radians(lon), math.radians(lat)
    return np.array([math.cos(la) * math.cos(lo), math.cos(la) * math.sin(lo), math.sin(la)])


def _jd(t: datetime) -> tuple[float, float]:
    return jday(t.year, t.month, t.day, t.hour, t.minute, t.second + t.microsecond / 1e6)


def position(sat: Satrec, t: datetime) -> np.ndarray | None:
    """Posizione in un sistema solidale con la Terra, in km (None se il modello rifiuta)."""
    jd, fr = _jd(t)
    err, r, _ = sat.sgp4(jd, fr)
    if err:
        return None
    g = float(gmst(np.array(jd + fr)))
    c, s = math.cos(g), math.sin(g)
    return np.array([c * r[0] + s * r[1], -s * r[0] + c * r[1], r[2]])


def sun_elevation(lon: float, lat: float, t: datetime) -> float:
    """Altezza del sole sull'orizzonte in gradi (formula del Nautical Almanac, ±0,01°)."""
    n = sum(_jd(t)) - 2451545.0
    g = math.radians((357.528 + 0.9856003 * n) % 360)
    lam = math.radians((280.460 + 0.9856474 * n) % 360 + 1.915 * math.sin(g) + 0.020 * math.sin(2 * g))
    eps = math.radians(23.439 - 4e-7 * n)
    dec = math.asin(math.sin(eps) * math.sin(lam))
    ra = math.atan2(math.cos(eps) * math.sin(lam), math.cos(lam))
    h = float(gmst(np.array(n + 2451545.0))) + math.radians(lon) - ra
    la = math.radians(lat)
    return math.degrees(math.asin(math.sin(la) * math.sin(dec) + math.cos(la) * math.cos(dec) * math.cos(h)))


def _coarse(sat: Satrec, jd: np.ndarray, target: np.ndarray) -> np.ndarray:
    """Coseno dell'angolo al centro della Terra fra satellite e area, per molti
    istanti insieme: orbita ellittica con le sole derive dovute allo
    schiacciamento terrestre. Sbaglia di decine di chilometri e serve solo a
    trovare i momenti da ricalcolare con il modello esatto, cento volte più lento."""
    dt = (jd - (sat.jdsatepoch + sat.jdsatepochF)) * 86400.0
    n = sat.no_kozai / 60.0
    a = (MU / n**2) ** (1 / 3)
    e, i = sat.ecco, sat.inclo
    k = 1.5 * J2 * (A / (a * (1 - e * e))) ** 2 * n
    raan = sat.nodeo - k * math.cos(i) * dt
    argp = sat.argpo + k * (2 - 2.5 * math.sin(i) ** 2) * dt
    # ndot è già la metà della derivata del moto medio, in radianti/minuto².
    m = sat.mo + n * dt + sat.ndot / 3600.0 * dt**2
    u = argp + m + 2 * e * np.sin(m)
    x, y = np.cos(u), np.sin(u)
    px = x * np.cos(raan) - y * math.cos(i) * np.sin(raan)
    py = x * np.sin(raan) + y * math.cos(i) * np.cos(raan)
    pz = y * math.sin(i)
    g = gmst(jd)
    ex, ey = px * np.cos(g) + py * np.sin(g), -px * np.sin(g) + py * np.cos(g)
    return ex * target[0] + ey * target[1] + pz * target[2]


def _reach_deg(family: dict, height_km: float) -> float:
    """Angolo al centro della Terra entro cui il satellite può vedere l'area."""
    r = A + height_km
    if "half_km" in family:
        return math.degrees(family["half_km"] / A)
    if "look" in family:
        inc = math.radians(family["look"][1])
        return math.degrees(inc - math.asin(A / r * math.sin(inc)))
    tilt = math.radians(family["max_tilt"])
    s = min(1.0, r / A * math.sin(tilt))
    return math.degrees(math.asin(s) - tilt)


def _geometry(sat: Satrec, t: datetime, ground: np.ndarray, up: np.ndarray) -> dict | None:
    """Come si vede l'area dal satellite in un dato istante."""
    p, q = position(sat, t), position(sat, t + timedelta(seconds=1))
    if p is None or q is None:
        return None
    d = ground - p
    dist = float(np.linalg.norm(d))
    r = float(np.linalg.norm(p))
    track = q - p
    right = np.cross(track, p / r)
    return {
        "elevation": math.degrees(math.asin(float(np.dot(-d, up)) / dist)),
        "tilt": math.degrees(math.acos(max(-1.0, min(1.0, float(np.dot(d, -p)) / (dist * r))))),
        "side": "right" if float(np.dot(d, right)) > 0 else "left",
        "ascending": bool(track[2] > 0),
        "central_deg": math.degrees(math.acos(max(-1.0, min(1.0, float(np.dot(p, ground)) / (r * float(np.linalg.norm(ground))))))),
        # Azimut da cui arriva lo sguardo: da dove si vede il satellite.
        "height_km": r - A,
        "_from": -d / dist,
    }


def _azimuth(v: np.ndarray, lon: float, lat: float) -> float:
    lo, la = math.radians(lon), math.radians(lat)
    east = np.array([-math.sin(lo), math.cos(lo), 0.0])
    north = np.array([-math.sin(la) * math.cos(lo), -math.sin(la) * math.sin(lo), math.cos(la)])
    return math.degrees(math.atan2(float(np.dot(v, east)), float(np.dot(v, north)))) % 360


def _closest(sat: Satrec, t0: datetime, t1: datetime, ground: np.ndarray) -> datetime:
    """Istante di minima distanza angolare fra t0 e t1 (al secondo)."""
    unit = ground / np.linalg.norm(ground)

    def miss(t: datetime) -> float:
        p = position(sat, t)
        return math.inf if p is None else -float(np.dot(p / np.linalg.norm(p), unit))

    lo, hi = 0.0, (t1 - t0).total_seconds()
    while hi - lo > 1:
        a, b = lo + (hi - lo) / 3, hi - (hi - lo) / 3
        if miss(t0 + timedelta(seconds=a)) < miss(t0 + timedelta(seconds=b)):
            hi = b
        else:
            lo = a
    return t0 + timedelta(seconds=(lo + hi) / 2)


def satellite_passes(row: dict, family: dict, lon: float, lat: float, start: datetime, end: datetime) -> list:
    """Passaggi utili di un satellite: momento di massimo avvicinamento, geometria e luce."""
    sat = _satellite(row)
    ground, up = _ecef(lon, lat), _up(lon, lat)
    height = (MU / (sat.no_kozai / 60.0) ** 2) ** (1 / 3) - A
    reach = _reach_deg(family, height)
    step = 60.0
    seconds = np.arange(0.0, (end - start).total_seconds() + 2 * step, step) - step
    jd = sum(_jd(start)) + seconds / 86400.0
    cos = _coarse(sat, jd, ground / np.linalg.norm(ground))
    # Fra due campioni il satellite percorre quasi 4 gradi, e il calcolo
    # approssimato può sbagliare di altri 2.
    near = cos > math.cos(math.radians(min(80.0, reach + 5.0)))
    peak = near[1:-1] & (cos[1:-1] >= cos[:-2]) & (cos[1:-1] > cos[2:])
    epoch = datetime(2000, 1, 1, 12, tzinfo=timezone.utc) + timedelta(days=sat.jdsatepoch - 2451545.0 + sat.jdsatepochF)
    out = []
    for i in np.flatnonzero(peak) + 1:
        mid = start + timedelta(seconds=float(seconds[i]))
        t = _closest(sat, mid - timedelta(seconds=2 * step), mid + timedelta(seconds=2 * step), ground)
        if not start <= t <= end:
            continue
        g = _geometry(sat, t, ground, up)
        # Oltre la portata, con un poco di margine per l'errore dell'orbita.
        if g is None or g["central_deg"] > reach * 1.02 + 0.05:
            continue
        incidence = 90 - g["elevation"]
        if "look" in family and not family["look"][0] <= incidence <= family["look"][1]:
            continue
        if family.get("side") and g["side"] != family["side"]:
            continue
        sun = sun_elevation(lon, lat, t)
        if family["sensor"] == "optical" and sun < MIN_SUN_DEG:
            continue
        if "half_km" in family:
            off = g["central_deg"] * math.pi / 180 * A
            certainty = "edge" if off > family["half_km"] - 8 else "planned"
        else:
            certainty = "likely" if family["group"] == "free" else "possible"
        out.append({
            "satellite": row["OBJECT_NAME"].strip(), "norad": int(row["NORAD_CAT_ID"]), "family": family["key"],
            "name": family["name"], "group": family["group"], "sensor": family["sensor"], "gsd": family["gsd"],
            "time": t.strftime("%Y-%m-%dT%H:%M:%SZ"), "tilt": round(g["tilt"], 1), "incidence": round(incidence, 1),
            "azimuth": round(_azimuth(g["_from"], lon, lat)), "ascending": g["ascending"], "side": g["side"],
            "sun": round(sun, 1), "certainty": certainty, "element_age_days": round(abs((t - epoch).total_seconds()) / 86400, 1),
        })
    return out


def passes(lon: float, lat: float, start: datetime, days: float, groups: list) -> dict:
    """Passaggi sull'area di tutti i satelliti dei gruppi chiesti, in ordine di tempo."""
    end = start + timedelta(days=min(MAX_DAYS, days))
    out, errors, satellites = [], [], 0
    for family in FAMILIES:
        if family["group"] not in groups:
            continue
        try:
            rows = _family_rows(family)
        except open_sources.SourceError as e:
            errors.append(f"{family['name']}: {e}")
            continue
        for row in rows:
            epoch = datetime.fromisoformat(row["EPOCH"]).replace(tzinfo=timezone.utc)
            if abs((start - epoch).total_seconds()) > MAX_ELEMENT_AGE_DAYS * 86400:
                continue
            satellites += 1
            out += satellite_passes(row, family, lon, lat, start, end)
    out.sort(key=lambda p: p["time"])
    return {"passes": out, "satellites": satellites, "errors": errors, "credit": CREDIT,
            "from": start.strftime("%Y-%m-%dT%H:%M:%SZ"), "to": end.strftime("%Y-%m-%dT%H:%M:%SZ")}
