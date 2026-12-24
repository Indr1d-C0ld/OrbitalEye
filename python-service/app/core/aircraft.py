"""Aerei con il transponder acceso sopra e intorno a un'area (adsb.lol).

adsb.lol raccoglie i segnali ADS-B di ricevitori volontari e li ripubblica
senza togliere i velivoli militari o quelli il cui proprietario ha chiesto di
sparire dai siti commerciali. Gratuito, senza chiave, licenza ODbL: 500
richieste al giorno per indirizzo.

Che cosa NON dice: un aereo con il transponder spento non c'è, e a terra quasi
tutti lo spengono. Dove non ci sono ricevitori vicini non si vede nulla sotto
qualche migliaio di metri. L'assenza da questo elenco non prova niente.

Riservatezza: il servizio vedrebbe quale posto interessa a chi. Perciò si
chiede sempre una zona larga almeno 50 miglia nautiche, centrata su una griglia
di mezzo grado e non sull'area, e si scarta qui ciò che è fuori.
"""
import json
import math

from . import open_sources

URL = "https://api.adsb.lol/v2/lat/{lat}/lon/{lon}/dist/{nm}"
CREDIT = "Aerei: adsb.lol (ODbL)"
# Due richieste per la stessa zona entro mezzo minuto non dicono niente di nuovo.
MAX_AGE_S = 30
GRID_DEG = 0.5
MIN_NM = 50
MAX_NM = 250
KM_PER_NM = 1.852
MILITARY = 1


def query_circle(bbox: list) -> tuple[float, float, int]:
    """Cerchio da chiedere al servizio: centro sulla griglia e raggio che copre tutta l'area."""
    lon, lat = (bbox[0] + bbox[2]) / 2, (bbox[1] + bbox[3]) / 2
    clon = round(lon / GRID_DEG) * GRID_DEG
    clat = max(-89.5, min(89.5, round(lat / GRID_DEG) * GRID_DEG))
    far = max(distance_km(clon, clat, x, y) for x in (bbox[0], bbox[2]) for y in (bbox[1], bbox[3]))
    nm = max(MIN_NM, math.ceil(far / KM_PER_NM / 10) * 10)
    if nm > MAX_NM:
        raise open_sources.SourceError("Area troppo grande per cercare gli aerei: al massimo circa 450 km dal centro.")
    return clon, clat, nm


def distance_km(lon1: float, lat1: float, lon2: float, lat2: float) -> float:
    p1, p2 = math.radians(lat1), math.radians(lat2)
    h = math.sin((p2 - p1) / 2) ** 2 + math.cos(p1) * math.cos(p2) * math.sin(math.radians(lon2 - lon1) / 2) ** 2
    return 2 * 6371.0 * math.asin(min(1.0, math.sqrt(h)))


def _number(v) -> float | None:
    return float(v) if isinstance(v, (int, float)) and math.isfinite(v) else None


def _text(v, n: int) -> str | None:
    v = str(v).strip()[:n] if v is not None else ""
    return v or None


def parse(data: dict, bbox: list) -> list:
    """I velivoli dentro il riquadro, dal formato di readsb a uno nostro."""
    out = []
    for a in data.get("ac") or []:
        lat, lon = _number(a.get("lat")), _number(a.get("lon"))
        # Un indirizzo che comincia con ~ non è di un velivolo (veicoli, bersagli TIS-B).
        code = _text(a.get("hex"), 7)
        if lat is None or lon is None or not code or code.startswith("~"):
            continue
        if not (bbox[0] <= lon <= bbox[2] and bbox[1] <= lat <= bbox[3]):
            continue
        # Negli aeroporti trasmettono anche i mezzi di servizio e i segnali fissi (categorie C).
        if a.get("t") in ("GND", "SERV", "TWR") or str(a.get("category") or "").startswith("C"):
            continue
        ground = a.get("alt_baro") == "ground"
        alt = None if ground else _number(a.get("alt_baro")) or _number(a.get("alt_geom"))
        speed, track = _number(a.get("gs")), _number(a.get("track"))
        if track is None:
            track = _number(a.get("true_heading"))
        out.append({
            "hex": code.lower(), "callsign": _text(a.get("flight"), 12), "registration": _text(a.get("r"), 16),
            "type": _text(a.get("t"), 6), "description": _text(a.get("desc"), 60), "operator": _text(a.get("ownOp"), 60),
            "military": bool(int(_number(a.get("dbFlags")) or 0) & MILITARY),
            "on_ground": ground, "altitude_m": None if alt is None else round(alt * 0.3048),
            "speed_kmh": None if speed is None else round(speed * KM_PER_NM), "track": None if track is None else round(track),
            "squawk": _text(a.get("squawk"), 4), "lat": round(lat, 5), "lon": round(lon, 5),
            "seen_s": round(_number(a.get("seen_pos")) or 0),
        })
    out.sort(key=lambda a: (not a["military"], not a["on_ground"], a["altitude_m"] or 0))
    return out


def _check(path) -> None:
    try:
        data = json.loads(path.read_bytes())
    except ValueError:
        data = None
    if not isinstance(data, dict) or not isinstance(data.get("ac"), list):
        raise open_sources.SourceError("risposta non valida")


def nearby(bbox: list) -> dict:
    """bbox: riquadro in cui cercare (area più margine), [ovest, sud, est, nord]."""
    lon, lat, nm = query_circle(bbox)
    path, age = open_sources.fetch(f"adsb-{lat:g}-{lon:g}-{nm}", URL.format(lat=f"{lat:g}", lon=f"{lon:g}", nm=nm), MAX_AGE_S,
                                   what="Aerei con transponder (adsb.lol)", timeout=(8, 25), check=_check)
    data = json.loads(path.read_bytes())
    found = parse(data, bbox)
    return {"aircraft": found, "in_zone": len(data["ac"]), "zone_km": round(nm * KM_PER_NM), "age_s": round(age), "credit": CREDIT}
