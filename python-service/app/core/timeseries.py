"""Serie temporali di un'area da Sentinel-2 e Sentinel-1, senza scaricare immagini.

La Statistical API di Copernicus calcola le medie sull'area dal lato del
servizio e restituisce un numero per passaggio: anni di storia costano quanto
poche immagini. L'area può essere un rettangolo o un poligono (una zona dello
studio).

Ottico, un punto per giorno con dati, sui soli pixel senza nuvole né neve:
  ndvi  vegetazione                (B08-B04)/(B08+B04)
  ndwi  acqua                      (B03-B08)/(B03+B08)
  ndmi  umidità di piante e suolo  (B8A-B11)/(B8A+B11)
  nbr   bruciato                   (B8A-B12)/(B8A+B12)
  water quota di pixel d'acqua     (ndwi > 0 e B11 < 0,15: vedi spectral.WATER_SWIR_MAX)
Radar, un punto per passaggio, separato per orbita relativa perché da orbite
diverse la stessa area restituisce valori diversi: vv e vh medi, in decibel.

`valid` è il numero di pixel letti. La quota di area visibile la calcola chi
legge la serie, rispetto al massimo mai visto: di un poligono il servizio conta
anche i pixel fuori dal bordo, e il solo rapporto con il totale ingannerebbe.
"""
import json
import logging
import math
from datetime import datetime

from . import quota, spectral
from .sentinelhub_client import (
    PASS_WINDOW,
    SentinelHubError,
    _api_url,
    _check_range,
    _post,
    search_sentinel1,
)

logger = logging.getLogger(__name__)

S2_METRICS = ("ndvi", "ndwi", "ndmi", "nbr", "water")
S1_METRICS = ("vv", "vh")
# Sotto i -35 dB Sentinel-1 non misura più niente: uno specchio d'acqua calma non
# deve dare un'anomalia solo perché la media, tolto il rumore, è quasi zero.
S1_FLOOR = 10 ** (-35 / 10)
# Per una media bastano sedicimila punti (errore sotto un centesimo della
# variabilità dell'area), sempre gli stessi a ogni passaggio. Di più cambia solo
# il costo: con questo tetto tre anni di Sentinel-2 stanno in una cinquantina di
# unità, qualunque sia l'area.
MAX_PIXELS = 128 * 128
MIN_RES_M = 20.0
# Gli indici ottici viaggiano come interi a 16 bit, da 0 (−1) a 20000 (+1): i
# risultati a 32 bit, quelli predefiniti, il servizio li fa pagare il doppio.
# Il radar resta a 32 bit: nelle città pochi punti molto brillanti pesano sulla
# media, e a 16 bit si taglierebbero.
S2_SCALE = 10000

_EVALSCRIPT_S2_INDICES = """
//VERSION=3
function setup() {
  return {
    input: [{ bands: ["B03", "B04", "B08", "B8A", "B11", "B12", "SCL", "dataMask"] }],
    output: [
      { id: "ndvi", bands: 1, sampleType: "UINT16" }, { id: "ndwi", bands: 1, sampleType: "UINT16" },
      { id: "ndmi", bands: 1, sampleType: "UINT16" }, { id: "nbr", bands: 1, sampleType: "UINT16" },
      { id: "water", bands: 1, sampleType: "UINT16" }, { id: "dataMask", bands: 1, sampleType: "UINT16" }
    ],
    mosaicking: "TILE"
  };
}
var WIN = __WINDOW_MS__;
// Nei giorni con due passaggi (orbite adiacenti) si tiene l'ultimo: vedi
// _EVALSCRIPT_S2_CLOUD in sentinelhub_client.py.
function preProcessScenes(collections) {
  var tiles = collections.scenes.tiles;
  if (!tiles.length) return collections;
  var ts = tiles.map(function (t) { return Date.parse(t.date); });
  var ref = Math.max.apply(null, ts);
  collections.scenes.tiles = tiles.filter(function (t, i) { return Math.abs(ts[i] - ref) <= WIN; });
  return collections;
}
// Non "index": è il nome di una funzione del servizio, che rifiuterebbe lo script.
function normDiff(a, b) {
  return a + b > 0 ? Math.max(-1, Math.min(1, (a - b) / (a + b))) : 0;
}
function code(v) { return Math.round((v + 1) * __SCALE__); }
// Fuori: senza dati o difettosi (0, 1), ombra di nuvola (3), nuvole (8, 9),
// cirri (10) e neve (11), che copre ciò che si vuole misurare: il disgelo
// sembrerebbe un incendio.
var BAD = [0, 1, 3, 8, 9, 10, 11];
function evaluatePixel(samples) {
  for (var i = 0; i < samples.length; i++) {
    var s = samples[i];
    if (!s.dataMask) continue;
    var ndwi = normDiff(s.B03, s.B08);
    return {
      ndvi: [code(normDiff(s.B08, s.B04))], ndwi: [code(ndwi)], ndmi: [code(normDiff(s.B8A, s.B11))],
      nbr: [code(normDiff(s.B8A, s.B12))], water: [ndwi > 0 && s.B11 < __WATER_SWIR__ ? 1 : 0],
      dataMask: [BAD.indexOf(s.SCL) >= 0 ? 0 : 1]
    };
  }
  return { ndvi: [0], ndwi: [0], ndmi: [0], nbr: [0], water: [0], dataMask: [0] };
}
""".replace("__SCALE__", str(S2_SCALE)).replace("__WATER_SWIR__", str(spectral.WATER_SWIR_MAX))

_EVALSCRIPT_S1_MEAN = """
//VERSION=3
function setup() {
  return {
    input: [{ bands: ["VV", "VH", "dataMask"] }],
    output: [{ id: "vv", bands: 1 }, { id: "vh", bands: 1 }, { id: "dataMask", bands: 1 }],
    mosaicking: "TILE"
  };
}
var WIN = __WINDOW_MS__, PASSES = __PASSES__;
// Solo i passaggi di questa orbita. Un tassello di cui non si legge la data
// resta: la direzione dell'orbita è già filtrata nella richiesta.
function preProcessScenes(collections) {
  collections.scenes.tiles = collections.scenes.tiles.filter(function (t) {
    var d = Date.parse(t.date);
    return isNaN(d) || PASSES.some(function (p) { return Math.abs(d - p) <= WIN; });
  });
  return collections;
}
function evaluatePixel(samples) {
  for (var i = 0; i < samples.length; i++) {
    var s = samples[i];
    // Una polarizzazione a zero è acqua calma sotto il rumore: conta nella media.
    if (s.dataMask && (s.VV > 0 || s.VH > 0)) return { vv: [Math.max(0, s.VV)], vh: [Math.max(0, s.VH)], dataMask: [1] };
  }
  return { vv: [0], vh: [0], dataMask: [0] };
}
"""


def ring_bbox(ring: list) -> list:
    xs, ys = [p[0] for p in ring], [p[1] for p in ring]
    return [min(xs), min(ys), max(xs), max(ys)]


def _bounds(ring: list) -> dict:
    """Il poligono come "bounds" della richiesta; un rettangolo resta un bbox."""
    crs = {"crs": "http://www.opengis.net/def/crs/EPSG/0/4326"}
    box = ring_bbox(ring)
    corners = {(box[0], box[1]), (box[2], box[1]), (box[2], box[3]), (box[0], box[3])}
    points = [tuple(p) for p in ring]
    if set(points) == corners and len(points) in (4, 5):
        return {"bbox": box, "properties": crs}
    closed = points if points[0] == points[-1] else points + [points[0]]
    return {"geometry": {"type": "Polygon", "coordinates": [[list(p) for p in closed]]}, "properties": crs}


def grid(ring: list) -> dict:
    """Passo della griglia in gradi, e quanti pixel ne vengono."""
    box = ring_bbox(ring)
    lat = (box[1] + box[3]) / 2
    kx = 111_320 * max(0.05, math.cos(math.radians(lat)))
    width_m, height_m = (box[2] - box[0]) * kx, (box[3] - box[1]) * 111_320
    res = max(MIN_RES_M, math.sqrt(width_m * height_m / MAX_PIXELS))
    return {"resx": res / kx, "resy": res / 111_320, "res_m": res,
            "width": max(1, round(width_m / res)), "height": max(1, round(height_m / res))}


# Giorni che il servizio non è riuscito a calcolare: si richiedono uno per uno,
# fino a questo numero. Se ne restano pochi (un prodotto difettoso in archivio)
# si va avanti senza; altrimenti è un errore, o il buco resterebbe per sempre.
RETRY_DAYS = 12
MAX_MISSING = 0.1


def _statistics(ring: list, data: dict, evalscript: str, date_from: str, date_to: str, units: float, deadline: float | None = None) -> list:
    def ask(first: str, last: str, cost: float) -> list:
        body = _ask(ring, data, evalscript, first, last, cost, deadline)
        if str(body.get("status") or "OK").upper() == "FAILED":
            raise SentinelHubError("Copernicus non è riuscito a calcolare le medie: riprova più tardi.")
        return body.get("data") or []

    entries = ask(date_from, date_to, units)
    # La risposta è "riuscita" anche se dentro alcuni giorni non lo sono.
    failed = [e for e in entries if e.get("error")]
    if not failed:
        return entries
    good = [e for e in entries if not e.get("error")]
    missing = failed[RETRY_DAYS:]
    for e in failed[:RETRY_DAYS]:
        day = e["interval"]["from"][:10]
        again = ask(day, day, units / max(1, len(entries)))
        if any(x.get("error") for x in again):
            missing.append(e)
        else:
            good += again
    if len(missing) > max(1, MAX_MISSING * len(entries)):
        raise SentinelHubError(f"Copernicus non ha calcolato {len(missing)} giorni su {len(entries)}: riprova più tardi.")
    for e in missing:
        logger.warning("Giorno %s non calcolato da Copernicus: %s", e["interval"]["from"][:10], e["error"])
    return sorted(good, key=lambda e: e["interval"]["from"])


def _ask(ring: list, data: dict, evalscript: str, date_from: str, date_to: str, units: float, deadline: float | None) -> dict:
    g = grid(ring)
    payload = {
        "input": {"bounds": _bounds(ring), "data": [data]},
        "aggregation": {
            "timeRange": {"from": f"{date_from}T00:00:00Z", "to": f"{date_to}T23:59:59Z"},
            "aggregationInterval": {"of": "P1D", "lastIntervalBehavior": "SHORTEN"},
            "evalscript": evalscript.replace("__WINDOW_MS__", str(int(PASS_WINDOW.total_seconds() * 1000))),
            "resx": g["resx"], "resy": g["resy"],
        },
    }
    try:
        body = _post(_api_url("/api/v1/statistics"), payload, (10, 150), "Statistical API", units, max_wait=60.0, attempts=6, deadline=deadline).json()
    except ValueError as e:
        raise SentinelHubError("Risposta della Statistical API non valida") from e
    return body if isinstance(body, dict) else {}


def _values(entry: dict, metrics: tuple) -> dict | None:
    """Medie di un giorno, o None se non c'è nemmeno un pixel valido."""
    out, valid = {}, 0
    for m in metrics:
        try:
            st = entry["outputs"][m]["bands"]["B0"]["stats"]
            mean = float(st["mean"])
        except (KeyError, TypeError, ValueError):
            return None
        valid = int(st.get("sampleCount") or 0) - int(st.get("noDataCount") or 0)
        if valid <= 0 or not math.isfinite(mean):
            return None
        out[m] = mean
    return {"values": out, "valid": valid}


def s2_units(ring: list, days: int) -> float:
    """Costo previsto: un passaggio ogni 3 giorni circa, 7 bande, uscita a 16 bit."""
    g = grid(ring)
    return quota.units(g["width"], g["height"], 7, samples=max(1.0, days / 3))


def s1_units(ring: list, passes: float) -> float:
    """Due bande, ortorettifica (2) e uscita a 32 bit (altri 2). Si paga il
    minimo anche per i giorni dell'altra orbita con la stessa direzione, che lo
    script scarta: circa uno per ogni passaggio buono."""
    g = grid(ring)
    passes = max(1.0, passes)
    return quota.units(g["width"], g["height"], 2, samples=passes, factor=4) + quota.MIN_UNITS * passes


def _days(date_from: str, date_to: str) -> int:
    _check_range(date_from, date_to)
    return (datetime.strptime(date_to, "%Y-%m-%d") - datetime.strptime(date_from, "%Y-%m-%d")).days + 1


def sentinel2(ring: list, date_from: str, date_to: str, deadline: float | None = None) -> list:
    days = _days(date_from, date_to)
    points = []
    for entry in _statistics(ring, {"type": "sentinel-2-l2a"}, _EVALSCRIPT_S2_INDICES, date_from, date_to, s2_units(ring, days), deadline):
        v = _values(entry, S2_METRICS)
        if v:
            points.append({"date": entry["interval"]["from"][:10], "orbit": 0, "valid": v["valid"],
                           "values": {k: round(x if k == "water" else x / S2_SCALE - 1, 5) for k, x in v["values"].items()}})
    return points


def sentinel1(ring: list, date_from: str, date_to: str, search=search_sentinel1, deadline: float | None = None) -> list:
    """Una richiesta per orbita relativa: due orbite nello stesso giorno (una
    ascendente al tramonto, una discendente all'alba) finirebbero nella stessa
    media giornaliera."""
    _days(date_from, date_to)
    passes = search(ring_bbox(ring), date_from, date_to)["passes"]
    points = []
    for orbit in sorted({p["relative_orbit"] for p in passes if p.get("relative_orbit") is not None}):
        mine = [p for p in passes if p.get("relative_orbit") == orbit]
        when = {p["date"]: p["datetime"] for p in mine}
        ms = [int(datetime.fromisoformat(p["datetime"].replace("Z", "+00:00")).timestamp() * 1000) for p in mine]
        data_filter = {"acquisitionMode": "IW", "polarization": "DV", "resolution": "HIGH"}
        state = str(mine[0].get("orbit_state") or "").upper()
        if state in ("ASCENDING", "DESCENDING"):
            data_filter["orbitDirection"] = state
        data = {
            "type": "sentinel-1-grd",
            "dataFilter": data_filter,
            "processing": {"backCoeff": "GAMMA0_ELLIPSOID", "orthorectify": True, "demInstance": "COPERNICUS"},
        }
        script = _EVALSCRIPT_S1_MEAN.replace("__PASSES__", json.dumps(sorted(ms)))
        first = min(p["date"] for p in mine)
        last = max(p["date"] for p in mine)
        for entry in _statistics(ring, data, script, first, last, s1_units(ring, len(mine)), deadline):
            day = entry["interval"]["from"][:10]
            v = _values(entry, S1_METRICS)
            # Un giorno senza un passaggio di questa orbita può comparire solo
            # se il filtro sulle date non ha funzionato: non è un suo valore.
            if not v or day not in when or max(v["values"].values()) <= 0:
                continue
            points.append({"date": day, "datetime": when[day], "orbit": orbit, "orbit_state": mine[0].get("orbit_state"),
                           "valid": v["valid"],
                           "values": {k: round(10 * math.log10(max(x, S1_FLOOR)), 4) for k, x in v["values"].items()}})
    return points


def estimate(ring: list, date_from: str, date_to: str, sensors: list) -> dict:
    """Costo previsto di una serie, prima di chiederla."""
    days = max(1, (datetime.strptime(date_to, "%Y-%m-%d") - datetime.strptime(date_from, "%Y-%m-%d")).days + 1)
    g = grid(ring)
    total = 0.0
    if "s2" in sensors:
        total += s2_units(ring, days)
    if "s1" in sensors:
        # Da una a quattro orbite, ciascuna ogni 6 o 12 giorni secondo il posto e gli
        # anni: si conta un passaggio ogni due giorni, vicino al caso più caro.
        total += s1_units(ring, days / 2)
    return {"units": round(total, 1), "days": days, "res_m": round(g["res_m"], 1), "width": g["width"], "height": g["height"]}


__all__ = ["sentinel1", "sentinel2", "estimate", "S1_METRICS", "S2_METRICS"]
