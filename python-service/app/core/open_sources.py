"""Lettura delle fonti pubbliche senza chiave (orbite, punti di calore, aerei).

Sono servizi gratuiti con regole d'uso precise, e chi le ignora viene bloccato
per indirizzo IP: su un server di casa vuol dire per tutti i programmi che ci
girano. Perciò ogni file letto resta in cache per il tempo indicato dal
servizio, e dopo un errore non si riprova finché non è passata una pausa. Se il
servizio rifiuta, la pausa vale per tutte le sue pagine e non solo per quella.
"""
import fcntl
import hashlib
import json
import os
import re
import time
from contextlib import contextmanager
from pathlib import Path
from urllib.parse import urlsplit

import requests

from ..config import settings

USER_AGENT = "OrbitalEye (self-hosted imagery analysis)"
CACHE = settings.storage_root / "config" / "sources"
# Un file che nessuno rilegge da tanto si toglie: i file dei punti di calore
# dell'Africa pesano 20 MB l'uno.
KEEP_S = 14 * 86400
MAX_BYTES = 80 * 1024 * 1024


class SourceError(RuntimeError):
    """Fonte non leggibile, con il motivo da mostrare a chi l'ha chiesta."""


class SourceBlocked(SourceError):
    """La fonte ha rifiutato la richiesta, o è in pausa dopo un errore."""


def _file(name: str) -> Path:
    safe = re.sub(r"[^A-Za-z0-9_-]+", "_", name)[:60]
    return CACHE / f"{safe}-{hashlib.sha256(name.encode()).hexdigest()[:10]}"


@contextmanager
def _locked(path: Path):
    """Un solo lettore per fonte: due richieste insieme non diventano due download."""
    path.parent.mkdir(parents=True, exist_ok=True)
    with open(path.with_suffix(".lock"), "w") as f:
        fcntl.flock(f, fcntl.LOCK_EX)
        yield


def _purge() -> None:
    for p in CACHE.glob("*"):
        try:
            if time.time() - p.stat().st_mtime > KEEP_S:
                p.unlink()
        except OSError:
            pass


def _pause(status: int, retry_after: str | None) -> float:
    """Secondi da aspettare dopo un errore. Dopo un rifiuto (4xx) insistere
    peggiora le cose; dopo un guasto (5xx) basta un quarto d'ora."""
    try:
        asked = min(86400.0, float(retry_after or 0))
    except ValueError:
        asked = 0.0
    return max(asked, 900.0 if status >= 500 or status == 429 else 7200.0)


def fetch(name: str, url: str, max_age_s: float, *, what: str, params: dict | None = None,
          timeout: tuple = (10, 60), stale_s: float = 0.0, secret: str = "", check=None) -> tuple[Path, float]:
    """Il file di una fonte, dalla cache se ha meno di max_age_s secondi.

    name: nome della fonte in cache (non contiene segreti). stale_s: se la
    fonte non risponde va bene anche una copia più vecchia, fino a questa età.
    secret: testo da non lasciare nei messaggi d'errore (una chiave nell'URL).
    check: riceve il file appena letto e solleva SourceError se non è quello
    atteso. Una pagina d'errore mandata come se fosse buona non deve prendere
    il posto della copia di prima.
    @return file ed età in secondi
    """
    path = _file(name)
    with _locked(path):
        age = time.time() - path.stat().st_mtime if path.exists() else float("inf")
        if age <= max_age_s:
            return path, age
        state = path.with_suffix(".pause")
        try:
            return _download(path, state, url, what, params, timeout, secret, check), 0.0
        except SourceError:
            if age <= stale_s:
                return path, age
            raise


def _download(path: Path, state: Path, url: str, what: str, params, timeout, secret: str, check) -> Path:
    everywhere = _file(f"host-{urlsplit(url).hostname}").with_suffix(".pause")
    for pause in (state, everywhere):
        try:
            paused = json.loads(pause.read_text())
        except (ValueError, OSError):
            continue
        left = paused.get("until", 0) - time.time()
        if left > 0:
            raise SourceBlocked(f"{what}: {paused.get('error', 'errore')}. Si riprova fra {max(1, round(left / 60))} minuti, "
                                "per rispettare le regole del servizio.")
    clean = (lambda s: s.replace(secret, "***")) if secret else (lambda s: s)
    error, wait, refused = None, 900.0, False
    tmp = path.with_suffix(f".{os.getpid()}.tmp")
    try:
        with requests.get(url, params=params, headers={"User-Agent": USER_AGENT}, timeout=timeout, stream=True) as r:
            if r.status_code != 200:
                error = f"il servizio ha risposto {r.status_code}"
                wait = _pause(r.status_code, r.headers.get("Retry-After"))
                refused = r.status_code in (403, 429)
            else:
                size = 0
                with open(tmp, "wb") as out:
                    for chunk in r.iter_content(1 << 18):
                        size += len(chunk)
                        if size > MAX_BYTES:
                            raise SourceError(f"{what}: risposta troppo grande.")
                        out.write(chunk)
                try:
                    if check:
                        check(tmp)
                    os.replace(tmp, path)
                except SourceError as e:
                    error = str(e)
    except requests.RequestException as e:
        error = clean(f"servizio non raggiungibile ({type(e).__name__})")
        wait = 60.0
    finally:
        tmp.unlink(missing_ok=True)
    if error:
        for pause in (state, everywhere) if refused else (state,):
            pause.write_text(json.dumps({"until": time.time() + wait, "error": error}))
        raise SourceBlocked(f"{what}: {error}.")
    for pause in (state, everywhere):
        pause.unlink(missing_ok=True)
    _purge()
    return path
