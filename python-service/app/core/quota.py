"""Quanto si è consumato della quota Copernicus.

Il piano gratuito di Copernicus Data Space dà ogni mese 10.000 unità di
elaborazione e 10.000 richieste, e al minuto 300 delle une e delle altre
(https://documentation.dataspace.copernicus.eu/Quotas.html). Una ripresa ne
usa poche, ma una serie temporale o una mappa dei danni ne usano decine o
centinaia: chi le chiede deve sapere prima quanto costano e quanto è già andato.

Il conto è quello di OrbitalEye: ciò che si usa altrove con lo stesso account
non si vede da qui. Per ogni richiesta vale il costo dichiarato dal servizio
nella risposta; se manca, la stima con le regole pubblicate
(https://documentation.dataspace.copernicus.eu/APIs/SentinelHub/Overview/ProcessingUnit.html).
"""
import fcntl
import json
import logging
import math
import os
import threading
from contextlib import contextmanager
from datetime import datetime, timezone

from ..config import settings

logger = logging.getLogger(__name__)

MONTHLY_UNITS = 10_000
MONTHLY_REQUESTS = 10_000
KEEP_MONTHS = 13

_FILE = settings.storage_root / "config" / "copernicus_usage.json"
_lock = threading.Lock()


MIN_UNITS = 0.005  # il minimo per richiesta, e per giorno nelle serie


def units(width: int, height: int, bands: int, samples: float = 1, factor: float = 1.0) -> float:
    """Unità di elaborazione di una richiesta: 512×512 pixel, 3 bande e un
    campione per pixel ne fanno una. `factor`: 2 per il radar ortorettificato,
    2,5 se anche corretto per il terreno, altri 2 con il filtro anti-speckle,
    altri 2 se il risultato è a 32 bit."""
    return max(MIN_UNITS, max(0.01, width * height / (512 * 512)) * bands / 3 * samples * factor)


@contextmanager
def _locked():
    """Un solo scrittore: fra i thread, e fra più processi del servizio."""
    with _lock:
        _FILE.parent.mkdir(parents=True, exist_ok=True)
        with open(_FILE.with_suffix(".lock"), "w") as f:
            fcntl.flock(f, fcntl.LOCK_EX)
            yield


def _read() -> dict:
    """OSError se il file c'è ma non si legge: chi scrive non deve azzerarlo."""
    try:
        data = json.loads(_FILE.read_text())
        if isinstance(data, dict):
            return data
    except FileNotFoundError:
        return {}
    except ValueError:
        pass
    # Rovinato: si ricomincia, ma quello che c'era resta da parte.
    os.replace(_FILE, _FILE.with_suffix(".rovinato.json"))
    logger.warning("Consumo Copernicus illeggibile: messo da parte, il conto riparte da zero.")
    return {}


def _number(value) -> float:
    return float(value) if isinstance(value, (int, float)) and math.isfinite(value) and value >= 0 else 0.0


def add(spent, fallback: float) -> None:
    """Registra una richiesta riuscita. Il contatore non deve mai far fallire
    ciò che si sta scaricando: un file non scrivibile si segnala e basta."""
    try:
        value, estimated = float(spent), False
        if not 0 <= value < 1e6:
            raise ValueError
    except (TypeError, ValueError):
        value, estimated = fallback, True
    month = datetime.now(timezone.utc).strftime("%Y-%m")
    try:
        with _locked():
            data = _read()
            row = data.get(month) if isinstance(data.get(month), dict) else {}
            data[month] = {
                "units": round(_number(row.get("units")) + value, 4),
                "requests": int(_number(row.get("requests"))) + 1,
                "estimated": bool(row.get("estimated")) or estimated,
            }
            data = {k: data[k] for k in sorted(data)[-KEEP_MONTHS:]}
            tmp = _FILE.with_suffix(".tmp")
            tmp.write_text(json.dumps(data))
            os.replace(tmp, _FILE)
    except OSError as e:
        logger.warning("Consumo Copernicus non registrato: %s", e)


def usage() -> dict:
    month = datetime.now(timezone.utc).strftime("%Y-%m")
    try:
        with _locked():
            data = _read()
    except OSError:
        data = {}
    row = data.get(month) if isinstance(data.get(month), dict) else {}
    return {
        "month": month,
        "units": _number(row.get("units")), "requests": int(_number(row.get("requests"))), "estimated": bool(row.get("estimated")),
        "units_limit": MONTHLY_UNITS,
        "requests_limit": MONTHLY_REQUESTS,
        "months": data,
    }
