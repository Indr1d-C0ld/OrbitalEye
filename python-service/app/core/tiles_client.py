"""Fonti a tasselli personali e archivi di tasselli importati.

Le funzioni di MapTilesDownloader (https://github.com/AliFlux/MapTilesDownloader,
MIT) riscritte qui invece di eseguirne il server, che ascolta su tutte le
interfacce senza autenticazione, scrive in percorsi scelti dalla richiesta e
disattiva la verifica TLS: stessi segnaposto nel modello URL ({x} {y} {z}
{quad}), con in più {-y} per i server TMS, {s} e {switch:a,b,c} per la
rotazione degli host; {bbox}, {bbox4326} e {bbox4326yx} per i servizi WMS e
{time} per i livelli con una data (vedi ogc.py). Il risultato è una ripresa, nella stessa griglia lon/lat
di Esri e Wayback, non una cartella di tasselli.

Gli archivi prodotti dallo script originale (o da Sestante) si possono
comunque importare: MBTiles, anche nel formato "repo", o ZIP con z/x/y.

Nessuna fonte è preimpostata e chi aggiunge un modello risponde dei termini del
servizio. Per questo le richieste si presentano per quello che sono (nessun
User-Agent o Referer di comodo) e il modello non compare mai nei messaggi
d'errore: può contenere una chiave.
"""
import hashlib
import ipaddress
import math
import re
import socket
import sqlite3
import time
import zipfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from urllib.parse import quote, urljoin, urlsplit

import cv2
import numpy as np
import requests

from ..config import settings
from .utils import MAX_IMAGE_PIXELS
from .wayback_client import USER_AGENT, _lat_to_y, _lon_to_x, resample_mercator

MAX_ZOOM = 23
# Tetti di una ripresa: i pixel sono quelli che l'analisi può elaborare.
MAX_SIDE = 8000
# Un lavoro resta nell'ordine di un client GIS che esporta una mappa, non di
# uno scarico massivo: oltre si sceglie un'area più piccola o uno zoom minore.
MAX_TILES = 600
MAX_TILE_BYTES = 8 * 1024 * 1024
MAX_WORKERS = 4
# Tempo per tutti i tasselli di una ripresa: il webapp ne aspetta 600, e
# continuare dopo scaricherebbe per nessuno.
FETCH_BUDGET_S = 500
# Un lato più corto non è un tassello ma il segnaposto (di solito 1×1) con cui
# alcune fonti dicono "qui non c'è niente".
MIN_TILE_SIDE = 64
# Un MBTiles può definire "tiles" come vista (molti programmi lo fanno), e una
# vista scritta male, o apposta, non finisce mai.
OPEN_BUDGET_S = 60
READ_BUDGET_S = 420
# Tetti dell'import: l'archivio può essere molto più grande di una ripresa e si
# riduce mentre lo si legge, senza tenerlo tutto in memoria a piena scala.
MAX_IMPORT_TILES = 20000
MAX_MOSAIC_PIXELS = 64_000_000

_SWITCH_RE = re.compile(r"\{switch:([^{}]+)\}")
_PLACEHOLDER_RE = re.compile(r"\{[^{}]*\}")
# {0z}: zoom a due cifre (00, 01, …), come lo scrivono alcuni WMTS.
_KNOWN_PLACEHOLDERS = {"{x}", "{y}", "{-y}", "{z}", "{0z}", "{quad}", "{q}", "{s}", "{time}"}
# Riquadro del tassello per un WMS: metri Web Mercator, gradi lon/lat, gradi lat/lon.
_BBOX_PLACEHOLDERS = {"{bbox}", "{bbox4326}", "{bbox4326yx}"}
_HALF_WORLD = 20037508.342789244
_ZIP_TILE_RE = re.compile(r"(?:^|/)(\d{1,2})/(\d{1,8})/(\d{1,8})\.(?:png|jpe?g|webp)$", re.IGNORECASE)
_SQLITE_MAGIC = b"SQLite format 3\x00"
_ZIP_MAGIC = b"PK\x03\x04"


class TilesError(RuntimeError):
    pass


def quad_key(z: int, x: int, y: int) -> str:
    digits = []
    for i in range(z, 0, -1):
        mask = 1 << (i - 1)
        digits.append(str((1 if x & mask else 0) + (2 if y & mask else 0)))
    return "".join(digits)


def _tile_bbox(z: int, x: int, y: int) -> dict[str, str]:
    side = 2 * _HALF_WORLD / 2 ** z
    west, east = _tile_lon(x, z), _tile_lon(x + 1, z)
    south, north = _tile_lat(y + 1, z), _tile_lat(y, z)
    left, top = x * side - _HALF_WORLD, _HALF_WORLD - y * side
    return {
        "{bbox}": ",".join(f"{v:.6f}" for v in (left, top - side, left + side, top)),
        "{bbox4326}": ",".join(f"{v:.10f}" for v in (west, south, east, north)),
        "{bbox4326yx}": ",".join(f"{v:.10f}" for v in (south, west, north, east)),
    }


def expand_template(template: str, z: int, x: int, y: int, time: str | None = None) -> str:
    def switch(match: re.Match) -> str:
        options = [o.strip() for o in match.group(1).split(",")]
        return options[(x + y) % len(options)]

    url = _SWITCH_RE.sub(switch, template)
    for key, value in (
        ("{x}", x), ("{y}", y), ("{-y}", 2 ** z - 1 - y), ("{z}", z), ("{0z}", f"{z:02d}"),
        ("{quad}", quad_key(z, x, y)), ("{q}", quad_key(z, x, y)), ("{s}", "abc"[(x + y) % 3]), ("{time}", time or ""),
        *_tile_bbox(z, x, y).items(),
    ):
        url = url.replace(key, str(value))
    return url


def validate_template(template: str) -> None:
    if len(template) > 2000 or re.search(r"[\s\\]", template) or not re.match(r"^https?://[^/]+", template, re.IGNORECASE):
        raise TilesError("Il modello deve essere un URL http(s) senza spazi.")
    found = {p for p in _PLACEHOLDER_RE.findall(template) if not _SWITCH_RE.fullmatch(p)}
    unknown = found - _KNOWN_PLACEHOLDERS - _BBOX_PLACEHOLDERS
    if unknown:
        raise TilesError(f"Segnaposto non riconosciuto nel modello: {', '.join(sorted(unknown))}.")
    has_xyz = "{x}" in found and found & {"{z}", "{0z}"} and ("{y}" in found or "{-y}" in found)
    if not has_xyz and not found & {"{quad}", "{q}", *_BBOX_PLACEHOLDERS}:
        raise TilesError("Il modello deve contenere {x} {y} {z}, {quad} oppure {bbox}.")


def _tile_range(bbox: list, z: int) -> tuple[int, int, int, int]:
    last = 2 ** z - 1
    return (
        int(_lon_to_x(bbox[0], z)), min(last, int(_lon_to_x(bbox[2], z))),
        int(_lat_to_y(bbox[3], z)), min(last, int(_lat_to_y(bbox[1], z))),
    )


def _native_size(bbox: list, z: int, tile_px: int = 256) -> tuple[float, float]:
    """Pixel dell'area alla scala dei tasselli, quadrati sul terreno: in
    larghezza quelli dei tasselli che la coprono, in altezza lo stesso passo
    in metri."""
    lat = math.radians((bbox[1] + bbox[3]) / 2)
    width = (bbox[2] - bbox[0]) / 360.0 * tile_px * 2 ** z
    return width, width * (bbox[3] - bbox[1]) / (bbox[2] - bbox[0]) / math.cos(lat)


def _output_size(bbox: list, z: int, tile_px: int = 256) -> tuple[int, int]:
    width, height = _native_size(bbox, z, tile_px)
    scale = min(1.0, math.sqrt(MAX_IMAGE_PIXELS / (width * height)), MAX_SIDE / max(width, height))
    return max(64, round(width * scale)), max(64, round(height * scale))


def _fits(bbox: list, z: int, shift: int = 0) -> bool:
    x0, x1, y0, y1 = _tile_range(bbox, max(0, z - shift))
    width, height = _native_size(bbox, z)
    return (x1 - x0 + 1) * (y1 - y0 + 1) <= MAX_TILES and width * height <= MAX_IMAGE_PIXELS and max(width, height) <= MAX_SIDE


def best_zoom(bbox: list, max_zoom: int, shift: int = 0) -> int:
    """Il livello più dettagliato che sta nei tetti di una ripresa."""
    for z in range(min(max_zoom, MAX_ZOOM), 0, -1):
        if _fits(bbox, z, shift):
            return z
    return 1


class _Downloader:
    def __init__(self, template: str, time_value: str | None = None, tile_px: int = 256):
        self.template = template
        self.time_value = time_value
        # Un tassello grande è una mappa composta al momento: serve più tempo.
        self.timeout = (5, 60 if tile_px > 256 else 20)
        self.session = requests.Session()
        self.session.headers["User-Agent"] = USER_AGENT
        self.allowed_hosts: set[str] = set()
        self.deadline = time.monotonic() + FETCH_BUDGET_S

    def _in_time(self) -> None:
        if time.monotonic() > self.deadline:
            raise TilesError("La fonte è troppo lenta per quest'area: riprova più tardi, o con un'area o uno zoom più piccoli.")

    def _check_host(self, url: str) -> None:
        """Il modello è scritto da un utente ma lo scarica il server: senza
        questo controllo potrebbe interrogare la rete locale. Non copre un DNS
        che cambia risposta fra il controllo e la richiesta. Un proprio server
        di tasselli in LAN si abilita con TILES_ALLOW_PRIVATE_HOSTS."""
        parts = urlsplit(url)
        host = parts.hostname
        if parts.scheme not in ("http", "https") or not host:
            raise TilesError("La fonte ha indicato un indirizzo non valido.")
        if settings.tiles_allow_private_hosts or host in self.allowed_hosts:
            return
        try:
            infos = socket.getaddrinfo(host, parts.port or 443, type=socket.SOCK_STREAM)
        except OSError:
            raise TilesError(f"Host della fonte non raggiungibile: {host}.")
        for info in infos:
            ip = ipaddress.ip_address(info[4][0])
            ip = getattr(ip, "ipv4_mapped", None) or ip
            if not ip.is_global:
                raise TilesError(
                    f"{host} è un indirizzo locale o riservato: per un proprio server di tasselli "
                    "in rete locale imposta TILES_ALLOW_PRIVATE_HOSTS=true nel .env del servizio."
                )
        self.allowed_hosts.add(host)

    def _get(self, url: str) -> requests.Response:
        for _ in range(4):
            # Si controlla l'indirizzo com'è dopo la preparazione di requests: i
            # due modi di leggere un URL ambiguo (http://a\\@b/) possono non
            # concordare su quale sia l'host.
            try:
                url = requests.Request("GET", url).prepare().url
            except (requests.RequestException, ValueError):
                raise TilesError("La fonte ha indicato un indirizzo non valido.")
            self._check_host(url)
            r = self.session.get(url, timeout=self.timeout, allow_redirects=False, stream=True)
            if not r.is_redirect:
                return r
            url = urljoin(url, r.headers.get("location", ""))
            r.close()
        raise TilesError("La fonte reindirizza troppe volte.")

    def _body(self, r: requests.Response, limit: int = MAX_TILE_BYTES) -> bytes | None:
        """Contenuto della risposta, anche vuoto; None se supera il limite."""
        chunks = []
        size = 0
        for chunk in r.iter_content(65536):
            self._in_time()
            size += len(chunk)
            if size > limit:
                r.close()
                return None
            chunks.append(chunk)
        return b"".join(chunks)

    def document(self, url: str, limit: int) -> tuple[int, bytes]:
        """Un documento della fonte (elenco dei livelli): stato HTTP e contenuto."""
        self.timeout = (5, 45)
        r = self._get(url)
        if r.status_code != 200:
            r.close()
            return r.status_code, b""
        data = self._body(r, limit)
        if data is None:
            raise TilesError("L'elenco dei livelli è troppo grande.")
        return 200, data

    def _image(self, data: bytes | None, strict: bool) -> bytes | None:
        """Un WMS segnala gli errori con un documento XML e HTTP 200. Alcuni lo
        fanno anche per un riquadro fuori dalla loro copertura: conta come
        mancante, tranne quando la domanda è se la fonte funziona (strict)."""
        if data and any(p in self.template for p in _BBOX_PLACEHOLDERS):
            from .ogc import service_exception
            message = service_exception(data, self.template)
            if message and strict:
                raise TilesError(f"Il servizio WMS ha risposto con un errore: {message}")
            if message:
                return None
        return data if data and not _is_placeholder(data) else None

    def tile(self, z: int, x: int, y: int, strict: bool = False) -> bytes | None:
        """Byte del tassello, None se la fonte non lo ha."""
        url = expand_template(self.template, z, x, y, self.time_value)
        last = None
        for attempt in range(3):
            self._in_time()
            try:
                r = self._get(url)
                if r.status_code == 200:
                    return self._image(self._body(r), strict)
                status = r.status_code
                r.close()
            except requests.RequestException as e:
                # Solo il tipo: il testo dell'eccezione riporta l'URL, chiave compresa.
                last = type(e).__name__
                time.sleep(0.5 * (attempt + 1))
                continue
            if status in (204, 400, 404, 410):
                return None
            if status in (401, 403):
                raise TilesError(
                    f"La fonte ha rifiutato la richiesta (HTTP {status}): controlla il modello, "
                    "l'eventuale chiave e i termini del servizio."
                )
            last = f"HTTP {status}"
            time.sleep(1.0 * (attempt + 1))
        raise TilesError(f"Tassello {z}/{x}/{y} non scaricabile: {last}.")


def _decode(data: bytes) -> np.ndarray | None:
    """Tassello come BGRA a 8 bit: la trasparenza segna le zone senza dati."""
    img = cv2.imdecode(np.frombuffer(data, np.uint8), cv2.IMREAD_UNCHANGED)
    if img is None:
        return None
    if img.dtype == np.uint16:
        img = (img / 256).astype(np.uint8)
    if img.ndim == 2:
        return cv2.cvtColor(img, cv2.COLOR_GRAY2BGRA)
    if img.shape[2] == 3:
        return cv2.cvtColor(img, cv2.COLOR_BGR2BGRA)
    if img.shape[2] == 4:
        return img
    return None


def _is_placeholder(data: bytes) -> bool:
    if len(data) > 2048:  # non si decodifica due volte un tassello vero
        return False
    tile = _decode(data)
    return tile is not None and min(tile.shape[:2]) < MIN_TILE_SIDE


def _to_mercator_rows(data: bytes | None, z: int, y: int) -> bytes | None:
    """Tassello di un WMS chiesto in gradi: le sue righe sono equidistanti in
    latitudine, quelle della griglia no."""
    tile = _decode(data) if data else None
    if tile is None:
        return data
    rows, cols = tile.shape[:2]
    north, south = _tile_lat(y, z), _tile_lat(y + 1, z)
    lats = np.array([_tile_lat(y + (r + 0.5) / rows, z) for r in range(rows)])
    source = ((north - lats) / (north - south) * rows - 0.5).astype(np.float32)
    grid_x, grid_y = np.meshgrid(np.arange(cols, dtype=np.float32), source)
    out = cv2.remap(tile, grid_x, grid_y, cv2.INTER_LINEAR, borderMode=cv2.BORDER_REPLICATE)
    return cv2.imencode(".png", out, [cv2.IMWRITE_PNG_COMPRESSION, 1])[1].tobytes()


class _Mosaic:
    """Mosaico dei tasselli di un livello, costruito uno alla volta."""

    def __init__(self, x0: int, x1: int, y0: int, y1: int):
        self.x0, self.y0 = x0, y0
        self.cols, self.rows = x1 - x0 + 1, y1 - y0 + 1
        self.img = None
        self.px = 0
        self.native_px = 0
        self.added = 0

    def add(self, x: int, y: int, data: bytes | None) -> None:
        tile = _decode(data) if data else None
        if tile is None or min(tile.shape[:2]) < MIN_TILE_SIDE or not (0 <= x - self.x0 < self.cols and 0 <= y - self.y0 < self.rows):
            return
        if self.img is None:
            self.native_px = tile.shape[1]
            self.px = max(1, min(self.native_px, int(math.sqrt(MAX_MOSAIC_PIXELS / (self.cols * self.rows)))))
            self.img = np.zeros((self.rows * self.px, self.cols * self.px, 4), np.uint8)
        if tile.shape[:2] != (self.px, self.px):
            tile = cv2.resize(tile, (self.px, self.px), interpolation=cv2.INTER_AREA)
        oy, ox = (y - self.y0) * self.px, (x - self.x0) * self.px
        self.img[oy:oy + self.px, ox:ox + self.px] = tile
        self.added += 1

    def render(self, bbox: list, z: int) -> tuple[bytes, str, int, int]:
        """Ripresa sulla griglia lon/lat: (byte, estensione, larghezza, altezza).
        JPEG se non ci sono buchi; PNG con trasparenza se ci sono, così le zone
        senza dati restano fuori dal confronto."""
        width, height = _output_size(bbox, z, self.native_px)
        out = resample_mercator(self.img, bbox, width, height, z, self.x0, self.y0, self.px)
        alpha = out[:, :, 3]
        if alpha.min() >= 128:
            ok, buf = cv2.imencode(".jpg", out[:, :, :3], [cv2.IMWRITE_JPEG_QUALITY, 92])
            ext = "jpg"
        else:
            out[:, :, 3] = np.where(alpha >= 128, 255, 0).astype(np.uint8)
            ok, buf = cv2.imencode(".png", out)
            ext = "png"
        if not ok:
            raise TilesError("Codifica dell'immagine non riuscita.")
        return buf.tobytes(), ext, width, height


def fetch_tiles(template: str, bbox: list, zoom: int | None = None, max_zoom: int = 19,
                tile_px: int = 256, time_value: str | None = None) -> dict:
    """Ripresa dell'area da una fonte a tasselli.

    Senza `zoom` si usa il livello più dettagliato che sta nei tetti, entro
    `max_zoom`. Se la fonte a quel livello non ha immagini si scende, come per
    Wayback, controllando prima il solo tassello centrale.

    Lo zoom è sempre quello dei tasselli da 256 pixel, cioè una risoluzione:
    una fonte con tasselli più grandi (`tile_px`: 512 o 1024, come i WMS) si
    interroga su una griglia più rada.
    """
    validate_template(template)
    if tile_px not in (256, 512, 1024):
        raise TilesError("Lato dei tasselli non valido: 256, 512 o 1024.")
    if "{time}" in template and not time_value:
        raise TilesError("Questa fonte ha immagini di date diverse: indica la data dell'immagine.")
    shift = int(math.log2(tile_px // 256))
    bbox = [float(v) for v in bbox]
    if zoom is not None and not 1 <= zoom <= MAX_ZOOM:
        raise TilesError(f"Zoom non valido: da 1 a {MAX_ZOOM}.")
    if zoom is not None and not _fits(bbox, zoom, shift):
        raise TilesError(
            f"L'area è troppo grande per lo zoom {zoom}: per quest'area il massimo è "
            f"{best_zoom(bbox, MAX_ZOOM, shift)}. Scegli uno zoom minore o riduci l'area."
        )
    requested = zoom if zoom is not None else best_zoom(bbox, max_zoom, shift)
    z = max(0, requested - shift)
    client = _Downloader(template, time_value, tile_px)
    cx, cy = (bbox[0] + bbox[2]) / 2, (bbox[1] + bbox[3]) / 2

    seen: dict = {}  # il tassello centrale non si chiede due volte: un WMS lo disegna ogni volta
    for _ in range(8):
        centre = (z, int(_lon_to_x(cx, z)), int(_lat_to_y(cy, z)))
        seen[centre] = client.tile(*centre, strict=True)
        if seen[centre] is not None or z <= 1:
            break
        z -= 1

    for attempt in range(4):
        x0, x1, y0, y1 = _tile_range(bbox, z)
        coords = [(x, y) for y in range(y0, y1 + 1) for x in range(x0, x1 + 1)]
        with ThreadPoolExecutor(max_workers=MAX_WORKERS if tile_px == 256 else 2) as pool:
            tiles = list(pool.map(lambda c: seen[(z, *c)] if (z, *c) in seen else client.tile(z, c[0], c[1]), coords))
        present = [t for t in tiles if t]
        # Tutti i tasselli identici: è l'immagine "dati non disponibili" che
        # molte fonti restituiscono con HTTP 200 oltre il loro zoom massimo.
        same = len(present) >= 4 and len({hashlib.md5(t).digest() for t in present}) == 1
        missing = 1 - len(present) / len(tiles)
        if present and not same and missing <= 0.1:
            break
        if attempt == 3 or z <= 1:
            if not present:
                raise TilesError("La fonte non ha restituito immagini per l'area: controlla il modello e lo zoom massimo.")
            if same:
                raise TilesError("La fonte restituisce lo stesso tassello per tutta l'area: non ha immagini qui, o è mare aperto.")
            if missing > 0.5:
                raise TilesError("La fonte copre solo in parte l'area richiesta.")
            break
        z -= 1

    mosaic = _Mosaic(x0, x1, y0, y1)
    degrees = "{bbox4326" in template
    for (x, y), data in zip(coords, tiles):
        mosaic.add(x, y, _to_mercator_rows(data, z, y) if degrees else data)
    if mosaic.added == 0:
        raise TilesError("La fonte non restituisce immagini leggibili: controlla il modello.")
    if mosaic.img[:, :, 3].max() < 128:
        raise TilesError("La fonte non ha immagini per quest'area" + (" in questa data." if "{time}" in template else "."))
    # Tutta nera o tutta bianca: è il modo in cui molti servizi dicono "nessun
    # dato", con HTTP 200. Anche il mare aperto ha qualche livello di grigio.
    # Un disegno di un solo colore su fondo trasparente (catasto, aree allagate)
    # è invece un livello legittimo.
    opaque = mosaic.img[:, :, 3] >= 128
    visible = mosaic.img[opaque][:, :3]
    if opaque.mean() > 0.99 and int((visible.max(axis=0).astype(int) - visible.min(axis=0)).max()) <= 2:
        raise TilesError("La fonte restituisce un'immagine di un solo colore: non ha dati qui"
                         + (" in questa data." if "{time}" in template else ", o a questo zoom."))
    data, ext, width, height = mosaic.render(bbox, z)
    return {
        "bytes": data, "ext": ext, "bbox": bbox, "width": width, "height": height,
        "zoom": z + shift, "requested_zoom": requested, "tiles": mosaic.added, "missing": len(coords) - mosaic.added,
    }


def _tile_lon(x: int, z: int) -> float:
    return x / 2 ** z * 360.0 - 180.0


def _tile_lat(y: int, z: int) -> float:
    return math.degrees(math.atan(math.sinh(math.pi * (1 - 2 * y / 2 ** z))))


class _MbtilesReader:
    format = "mbtiles"

    def __init__(self, path: Path):
        # Sola lettura e schema non fidato: il file arriva da un caricamento.
        self.conn = sqlite3.connect(f"file:{quote(str(path))}?mode=ro&immutable=1", uri=True)
        self._limit(OPEN_BUDGET_S)
        try:
            self.conn.execute("PRAGMA trusted_schema=OFF")
            self.zooms = {int(z): int(n) for z, n in self.conn.execute(
                "SELECT zoom_level, COUNT(*) FROM tiles GROUP BY zoom_level")}
            columns = {row[1] for row in self.conn.execute("PRAGMA table_info(tiles)")}
            try:
                meta = dict(self.conn.execute("SELECT name, value FROM metadata").fetchall())
            except sqlite3.DatabaseError:
                meta = {}
        except sqlite3.DatabaseError as e:
            self.close()
            raise self._error(e)
        if str(meta.get("format", "")).lower() == "pbf":
            self.close()
            raise TilesError("L'archivio contiene tasselli vettoriali (pbf): servono immagini.")
        # Il formato "repo" di MapTilesDownloader tiene i byte in un'altra colonna.
        self.data = "COALESCE(tile_data, tile_cropped_data)" if "tile_cropped_data" in columns else "tile_data"
        self.xyz = str(meta.get("scheme", "tms")).lower() == "xyz"
        # MapTilesDownloader ci scrive il proprio nome: non è la fonte delle immagini.
        attribution = str(meta.get("attribution") or "")
        self.attribution = "" if "Map Tiles Downloader" in attribution else attribution[:200]

    def _limit(self, seconds: float) -> None:
        deadline = time.monotonic() + seconds
        self.conn.set_progress_handler(lambda: time.monotonic() > deadline, 100_000)

    @staticmethod
    def _error(e: sqlite3.DatabaseError) -> TilesError:
        if getattr(e, "sqlite_errorcode", None) == sqlite3.SQLITE_INTERRUPT:
            return TilesError("L'archivio MBTiles richiede troppo tempo per essere letto.")
        return TilesError("Il file non è un archivio MBTiles valido.")

    def _y(self, z: int, row: int) -> int:
        return row if self.xyz else 2 ** z - 1 - row

    def extent(self, z: int) -> tuple[int, int, int, int]:
        self._limit(OPEN_BUDGET_S)
        try:
            x0, x1, r0, r1 = self.conn.execute(
                "SELECT MIN(tile_column), MAX(tile_column), MIN(tile_row), MAX(tile_row) FROM tiles WHERE zoom_level = ?", (z,)
            ).fetchone()
        except sqlite3.DatabaseError as e:
            raise self._error(e)
        y0, y1 = sorted((self._y(z, int(r0)), self._y(z, int(r1))))
        return int(x0), int(x1), y0, y1

    def tiles(self, z: int):
        self._limit(READ_BUDGET_S)
        try:
            for x, row, data in self.conn.execute(
                    f"SELECT tile_column, tile_row, {self.data} FROM tiles WHERE zoom_level = ?", (z,)):
                yield int(x), self._y(z, int(row)), data
        except sqlite3.DatabaseError as e:
            raise self._error(e)

    def close(self) -> None:
        self.conn.close()


class _ZipReader:
    format = "zip"
    attribution = ""

    def __init__(self, path: Path):
        try:
            self.zf = zipfile.ZipFile(path)
        except zipfile.BadZipFile:
            raise TilesError("Il file non è uno ZIP valido.")
        # Si leggono solo le voci con la forma .../z/x/y.ext: i nomi non
        # diventano mai percorsi su disco, quindi nessun rischio "zip slip".
        self.entries: dict[int, list] = {}
        for info in self.zf.infolist():
            match = _ZIP_TILE_RE.search(info.filename)
            if match and info.file_size <= MAX_TILE_BYTES:
                z, x, y = (int(g) for g in match.groups())
                self.entries.setdefault(z, []).append((x, y, info))
        self.zooms = {z: len(rows) for z, rows in self.entries.items()}

    def extent(self, z: int) -> tuple[int, int, int, int]:
        rows = self.entries[z]
        xs, ys = [r[0] for r in rows], [r[1] for r in rows]
        return min(xs), max(xs), min(ys), max(ys)

    def tiles(self, z: int):
        for x, y, info in self.entries[z]:
            try:
                yield x, y, self.zf.read(info)
            except (RuntimeError, zipfile.BadZipFile, NotImplementedError, OSError):
                continue  # voce cifrata o danneggiata: resta un buco

    def close(self) -> None:
        self.zf.close()


def _open_archive(path: Path):
    with open(path, "rb") as f:
        head = f.read(16)
    if head == _SQLITE_MAGIC:
        return _MbtilesReader(path)
    if head[:4] == _ZIP_MAGIC:
        return _ZipReader(path)
    raise TilesError("Formato non riconosciuto: servono un file MBTiles o uno ZIP con cartelle z/x/y.")


def import_archive(path: Path, zoom: int | None = None) -> dict:
    """Ripresa da un archivio di tasselli: tutta l'estensione del livello
    indicato o, senza, del più dettagliato che sta nei tetti dell'import."""
    reader = _open_archive(path)
    try:
        available = sorted(reader.zooms)
        if not available:
            raise TilesError("L'archivio non contiene tasselli.")
        listed = ", ".join(str(z) for z in available)
        if zoom is None:
            usable = [z for z in available if reader.zooms[z] <= MAX_IMPORT_TILES]
            if not usable:
                raise TilesError(f"L'archivio ha troppi tasselli per livello (massimo {MAX_IMPORT_TILES}).")
            z = usable[-1]
        else:
            z = zoom
            if z not in reader.zooms:
                raise TilesError(f"L'archivio non ha il livello {z}: livelli disponibili {listed}.")
            if reader.zooms[z] > MAX_IMPORT_TILES:
                raise TilesError(f"Il livello {z} ha troppi tasselli (massimo {MAX_IMPORT_TILES}): livelli disponibili {listed}.")
        x0, x1, y0, y1 = reader.extent(z)
        slots = (x1 - x0 + 1) * (y1 - y0 + 1)
        if slots > 2 * MAX_IMPORT_TILES:
            raise TilesError("I tasselli di questo livello sono troppo sparsi per formare un'immagine.")
        mosaic = _Mosaic(x0, x1, y0, y1)
        for x, y, data in reader.tiles(z):
            mosaic.add(x, y, data)
        if mosaic.added == 0:
            raise TilesError("Nessun tassello leggibile nell'archivio: servono immagini PNG, JPEG o WEBP.")
        bbox = [_tile_lon(x0, z), _tile_lat(y1 + 1, z), _tile_lon(x1 + 1, z), _tile_lat(y0, z)]
        data, ext, width, height = mosaic.render(bbox, z)
        return {
            "bytes": data, "ext": ext, "bbox": bbox, "width": width, "height": height,
            "zoom": z, "zooms": available, "tiles": mosaic.added, "missing": slots - mosaic.added,
            "format": reader.format, "attribution": reader.attribution,
        }
    finally:
        reader.close()
