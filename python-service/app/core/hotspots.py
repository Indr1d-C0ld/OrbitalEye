"""Punti di calore visti dai satelliti: incendi, esplosioni, torce, altiforni.

NASA FIRMS pubblica ogni punto caldo rilevato dai sensori VIIRS (pixel di 375
m, quattro o più passaggi al giorno) entro tre ore. Senza chiave si leggono i
file degli ultimi sette giorni di una regione del mondo; con una chiave
gratuita si chiede un riquadro e una data qualsiasi dal 2012.

Che cosa dice un punto: in quel pixel di 375 m qualcosa era molto più caldo
di ciò che lo circonda. Non dice che cosa brucia, e il punto segnato è il
centro del pixel, non il luogo esatto. Le nuvole nascondono tutto.
"""
import csv
import math
import time
from concurrent.futures import ThreadPoolExecutor
from datetime import date, datetime, timedelta, timezone

import requests

from . import open_sources

BASE = "https://firms.modaps.eosdis.nasa.gov"
CREDIT = "Punti di calore: NASA FIRMS (VIIRS)"
# Regioni dei file pubblici, dalla più piccola: [ovest, sud, est, nord].
REGIONS = {
    "Alaska": (-180, 50, -139, 72), "Canada": (-150, 40, -49, 79), "Central_America": (-119.5, 7, -58.5, 33.5),
    "USA_contiguous_and_Hawaii": (-160.5, 17.5, -63.8, 50), "South_Asia": (54, 5.5, 102, 40),
    "Southern_Africa": (10, -36, 58.5, -4), "Europe": (-26, 34, 35, 82), "SouthEast_Asia": (88, -12, 163, 31),
    "Australia_NewZealand": (110, -55, 180, -10), "Northern_and_Central_Africa": (-27, -10, 52, 37.5),
    "South_America": (-112, -60, -26, 13), "Russia_Asia": (26, 9, 180, 83.5),
}
# Sensori attivi: cartella e nome dei file pubblici, nome della fonte per la richiesta con chiave.
SENSORS = {
    "N20": ("noaa-20-viirs-c2", "J1_VIIRS_C2", "VIIRS_NOAA20", "NOAA-20"),
    "N21": ("noaa-21-viirs-c2", "J2_VIIRS_C2", "VIIRS_NOAA21", "NOAA-21"),
    "SNPP": ("suomi-npp-viirs-c2", "SUOMI_VIIRS_C2", "VIIRS_SNPP", "Suomi NPP"),
}
MAX_AGE_S = 3600
STALE_S = 6 * 3600
KEY_DAYS = 5  # giorni per richiesta con chiave
MAX_HISTORY_DAYS = 60
CONFIDENCE = {"l": "low", "n": "nominal", "h": "high", "low": "low", "nominal": "nominal", "high": "high"}
COLUMNS = {"latitude", "longitude", "acq_date", "acq_time", "frp", "confidence", "scan", "track"}
# Richieste insieme, e tempo per tutto un periodo: chi chiama aspetta 300 secondi.
WORKERS = 3
BUDGET_S = 200


def regions(bbox: list) -> list:
    """File da leggere: la regione più piccola che contiene l'area, o tutte quelle che la toccano."""
    inside = [n for n, r in REGIONS.items() if r[0] <= bbox[0] and r[1] <= bbox[1] and r[2] >= bbox[2] and r[3] >= bbox[3]]
    if inside:
        return [min(inside, key=lambda n: (REGIONS[n][2] - REGIONS[n][0]) * (REGIONS[n][3] - REGIONS[n][1]))]
    return [n for n, r in REGIONS.items() if r[0] < bbox[2] and r[2] > bbox[0] and r[1] < bbox[3] and r[3] > bbox[1]]


def _rows(lines, bbox: list, sensor: str) -> list:
    out = []
    reader = csv.DictReader(lines)
    # Senza una di queste colonne ogni riga verrebbe scartata, e "nessun incendio" sarebbe falso.
    if not COLUMNS <= set(reader.fieldnames or []):
        raise open_sources.SourceError("Punti di calore (NASA FIRMS): risposta non valida.")
    for r in reader:
        try:
            lat, lon = float(r["latitude"]), float(r["longitude"])
            if not (bbox[0] <= lon <= bbox[2] and bbox[1] <= lat <= bbox[3]):
                continue
            hhmm = r["acq_time"].replace(":", "").zfill(4)
            when = datetime.strptime(f"{r['acq_date']} {hhmm}", "%Y-%m-%d %H%M")
            out.append({
                "lat": lat, "lon": lon, "time": when.strftime("%Y-%m-%dT%H:%M:00Z"), "satellite": SENSORS[sensor][3],
                "frp_mw": round(float(r["frp"]), 1), "confidence": CONFIDENCE.get(str(r["confidence"]).lower(), "nominal"),
                "night": r.get("daynight") == "N", "pixel_m": [round(float(r["scan"]) * 1000), round(float(r["track"]) * 1000)],
            })
        except (ValueError, KeyError, TypeError, AttributeError):
            continue  # riga rotta, o l'ultima troncata
    return out


def _check(path) -> None:
    with open(path, newline="", encoding="utf-8", errors="replace") as f:
        if not COLUMNS <= set(csv.DictReader(f).fieldnames or []):
            raise open_sources.SourceError("risposta non valida")


def recent(bbox: list, days: int = 7) -> dict:
    """Ultimi giorni (al più 7), dai file pubblici: nessuna chiave e al servizio
    arriva solo il nome della regione, non l'area."""
    span = "24h" if days <= 1 else "48h" if days <= 2 else "7d"
    names = regions(bbox)
    if not names:
        raise open_sources.SourceError("Nessuna mappa dei punti di calore copre quest'area (mare aperto o zone polari).")
    out, errors, read = [], [], 0
    for name in names:
        for sensor, (folder, prefix, _, label) in SENSORS.items():
            url = f"{BASE}/data/active_fire/{folder}/csv/{prefix}_{name}_{span}.csv"
            try:
                path, age = open_sources.fetch(f"firms-{sensor}-{name}-{span}", url, MAX_AGE_S, stale_s=STALE_S,
                                             what=f"Punti di calore {label} (NASA FIRMS)", timeout=(10, 120), check=_check)
                with open(path, newline="", encoding="utf-8", errors="replace") as f:
                    out += _rows(f, bbox, sensor)
                read += 1
                if age > MAX_AGE_S:
                    errors.append(f"{label}: NASA FIRMS non risponde, punti letti {round(age / 3600)} ore fa.")
            except open_sources.SourceError as e:
                errors.append(str(e))
    if not read:
        raise open_sources.SourceError(errors[0])
    today = datetime.now(timezone.utc).date()
    first = today - timedelta(days=days)
    out = [h for h in out if h["time"][:10] >= first.isoformat()]
    return _result(out, errors, first, today)


def history(bbox: list, date_from: str, date_to: str, key: str) -> dict:
    """Un periodo qualsiasi (dal 2012) con la chiave gratuita. Qui l'area arriva alla NASA."""
    start, end = date.fromisoformat(date_from), date.fromisoformat(date_to)
    today = datetime.now(timezone.utc).date()
    end = min(end, today)
    if end < start or (end - start).days >= MAX_HISTORY_DAYS:
        raise open_sources.SourceError(f"Periodo non valido: al massimo {MAX_HISTORY_DAYS} giorni.")
    # Le coordinate si allargano al centesimo di grado: basta e avanza per pixel di 375 m.
    area = ",".join(f"{v:g}" for v in (math.floor(bbox[0] * 100) / 100, math.floor(bbox[1] * 100) / 100,
                                       math.ceil(bbox[2] * 100) / 100, math.ceil(bbox[3] * 100) / 100))
    known = _availability(key)
    blocks = []
    for sensor, (_, _, source, label) in SENSORS.items():
        for k in range(0, (end - start).days + 1, KEY_DAYS):
            first = start + timedelta(days=k)
            last = min(end, first + timedelta(days=KEY_DAYS - 1))
            # I mesi recenti sono in tempo quasi reale (NRT), i precedenti
            # rielaborati (SP). A cavallo del confine servono tutt'e due.
            names = [n for n in (f"{source}_SP", f"{source}_NRT")
                     if n not in known or (known[n][0] <= last and known[n][1] >= first)]
            blocks.append((sensor, label, names, first, (last - first).days + 1))
    deadline = time.monotonic() + BUDGET_S
    out, errors, read, late = [], [], 0, 0

    def one(block):
        sensor, label, names, first, n = block
        if time.monotonic() > deadline:
            return None
        return [_area(key, name, area, n, first, label, errors) for name in names]

    with ThreadPoolExecutor(max_workers=WORKERS) as pool:
        for block, texts in zip(blocks, pool.map(one, blocks)):
            if texts is None:
                late += 1
                continue
            read += not texts or any(t is not None for t in texts)
            seen: set = set()
            for text in texts:
                points = _rows(text.splitlines(), bbox, block[0]) if text else []
                # Un passaggio già rielaborato non si riprende anche dalla prima versione.
                out += [h for h in points if h["time"] not in seen]
                seen |= {h["time"] for h in points}
    if late:
        errors.append(f"NASA FIRMS è lenta: lette {len(blocks) - late} parti su {len(blocks)} del periodo. Riprova con meno giorni.")
    if not read and errors:
        raise open_sources.SourceError(errors[0])
    return _result(out, sorted(set(errors)), start, end)


def _availability(key: str) -> dict:
    """Primo e ultimo giorno di ogni fonte. Vuoto se non si legge: allora si chiede tutto a tutte."""
    try:
        r = requests.get(f"{BASE}/api/data_availability/csv/{key}/ALL", headers={"User-Agent": open_sources.USER_AGENT}, timeout=(10, 30))
        if r.status_code != 200:
            return {}
        return {row["data_id"]: (date.fromisoformat(row["min_date"]), date.fromisoformat(row["max_date"])) for row in csv.DictReader(r.text.splitlines())}
    except (requests.RequestException, KeyError, TypeError, ValueError):
        return {}


def _area(key: str, source: str, area: str, days: int, day: date, label: str, errors: list) -> str | None:
    """Testo CSV con almeno un punto, '' se non ce ne sono, None se la richiesta è fallita."""
    url = f"{BASE}/api/area/csv/{key}/{source}/{area}/{days}/{day.isoformat()}"
    try:
        r = requests.get(url, headers={"User-Agent": open_sources.USER_AGENT}, timeout=(10, 60))
    except requests.RequestException as e:
        # Il messaggio di requests contiene l'indirizzo, e l'indirizzo la chiave.
        errors.append(f"{label}: NASA FIRMS non raggiungibile ({type(e).__name__}).")
        return None
    text = r.text
    if r.status_code != 200 or not text.startswith("latitude"):
        if "MAP_KEY" in text.upper():
            raise open_sources.SourceError("NASA FIRMS non accetta la chiave: controllala in Impostazioni.")
        errors.append(f"{label}: NASA FIRMS ha risposto {r.status_code}.")
        return None
    return text if len(text.splitlines()) > 1 else ""


def _result(points: list, errors: list, first: date, last: date) -> dict:
    unique = {(h["satellite"], h["time"], h["lat"], h["lon"]): h for h in points}
    points = sorted(unique.values(), key=lambda h: h["time"])
    return {"hotspots": points, "errors": errors, "credit": CREDIT,
            "from": first.isoformat(), "to": last.isoformat()}
