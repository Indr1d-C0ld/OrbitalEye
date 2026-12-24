"""Servizi WMS e WMTS: dall'elenco dei livelli (GetCapabilities) a un modello
di fonte personale, quello di tiles_client.py.

Un livello WMTS in Web Mercator è già una fonte a tasselli: basta scriverne il
modello. Un livello WMS si interroga con riquadri sulla stessa griglia, più
grandi di un tassello normale perché ogni richiesta costa al server una
composizione. Così limiti, controlli sugli indirizzi, buchi e georeferenza sono
gli stessi per tutte le fonti.

I modelli possono contenere una chiave: non compaiono mai nei messaggi d'errore.
"""
import math
import re
import xml.etree.ElementTree as ET
from urllib.parse import parse_qsl, quote, urlencode, urlsplit, urlunsplit

import requests

from .tiles_client import MAX_ZOOM, TilesError, _Downloader

MAX_CAPABILITIES_BYTES = 40 * 1024 * 1024
MAX_LAYERS = 2000
MAX_DEPTH = 50  # livelli dentro livelli: oltre non è un elenco vero
WMS_TILE_PX = 1024
_MERCATOR = ("EPSG:3857", "EPSG:900913", "EPSG:102100", "EPSG:3785")
_SCALE_0 = 559082264.0287178  # denominatore di scala del livello 0 in Web Mercator, tasselli da 256
_ORIGIN = 20037508.342789244
# Parametri del protocollo: gli altri (chiavi, map= di MapServer) si conservano.
_OGC_PARAMS = {"service", "request", "version", "layers", "layer", "styles", "style", "format", "transparent", "crs", "srs",
               "bbox", "width", "height", "tilematrixset", "tilematrix", "tilerow", "tilecol", "time", "exceptions",
               "bgcolor", "tiled", "dpi", "map_resolution", "format_options"}


def _split(url: str) -> tuple[str, list]:
    """Indirizzo del servizio senza i parametri del protocollo, e quelli da conservare."""
    parts = urlsplit(url)
    keep = [(k, v) for k, v in parse_qsl(parts.query, keep_blank_values=True) if k.lower() not in _OGC_PARAMS]
    return urlunsplit((parts.scheme, parts.netloc, parts.path, "", "")), keep


def _with_params(base: str, keep: list, params: dict) -> str:
    """URL con i parametri; i segnaposto restano leggibili."""
    query = "&".join([*([urlencode(keep)] if keep else []),
                      *(f"{k}={quote(str(v), safe='{},:/')}" for k, v in params.items())])
    return f"{base}?{query}"


def _name(element) -> str:
    return element.tag.rsplit("}", 1)[-1] if isinstance(element.tag, str) else ""


def _children(element, *names) -> list:
    return [c for c in element if _name(c) in names] if element is not None else []


def _child(element, *path):
    for name in path:
        element = next(iter(_children(element, name)), None)
        if element is None:
            return None
    return element


def _text(element, *path, limit: int = 300) -> str:
    found = _child(element, *path) if path else element
    text = "".join(found.itertext()) if found is not None else ""
    return re.sub(r"\s+", " ", text).strip()[:limit]


def _href(element) -> str:
    if element is None:
        return ""
    return next((v.strip() for k, v in element.attrib.items() if k.rsplit("}", 1)[-1] == "href"), "")


def _parse(data: bytes):
    # expat non carica entità esterne e limita quelle interne; un elenco di
    # livelli non ha comunque motivo di definirne.
    if b"<!ENTITY" in data.replace(b"\x00", b""):
        raise TilesError("L'elenco dei livelli contiene definizioni non ammesse.")
    try:
        return ET.fromstring(data)
    except ET.ParseError:
        return None


def _time(values: str, default: str) -> tuple[dict | None, str]:
    """Date dichiarate da un livello, ridotte a ciò che serve per orientarsi, e
    valore da mettere nel modello. Solo le date vere si chiedono all'analista:
    "current" o un anno da solo restano fissi, com'è il predefinito."""
    items = [v.strip() for v in values.split(",") if v.strip()]
    if not any(re.match(r"\d{4}-\d{2}-\d{2}", v) for v in [default.strip(), *items]):
        return None, default.strip() or (items[-1].split("/")[1] if "/" in items[-1] else items[-1] if items else "")
    return {"default": default[:40], "values": ", ".join(items if len(items) <= 6 else [*items[:2], "…", *items[-3:]])[:200]}, "{time}"


# ---------- WMS ----------

def _wms_layers(root, base: str, keep: list) -> tuple[list, int]:
    version = root.get("version") or "1.3.0"
    modern = version.startswith("1.3")
    capability = _child(root, "Capability")
    formats = [_text(f).lower() for f in _children(_child(capability, "Request", "GetMap"), "Format")]
    # PNG con trasparenza: dove il servizio non ha immagini lo si vede.
    image_format = next((f for f in ("image/png", "image/png24", "image/png32", "image/jpeg", "image/webp") if f in formats), "image/png")
    tile_px = WMS_TILE_PX
    for tag in ("MaxWidth", "MaxHeight"):
        limit = _text(root, "Service", tag)
        if limit.isdigit() and int(limit) >= 256:
            tile_px = min(tile_px, 2 ** int(math.log2(int(limit))))

    out, skipped = [], 0

    def walk(layer, group: list, crs: set, time, attribution: str, depth: int = 0):
        nonlocal skipped
        if depth > MAX_DEPTH:
            return
        crs = crs | {c.upper() for e in _children(layer, "CRS", "SRS") for c in _text(e, limit=100_000).split()}
        for d in [*_children(layer, "Dimension"), *_children(layer, "Extent")]:
            if (d.get("name") or "").lower() == "time" and (_text(d) or d.get("default")):
                time = _time(_text(d, limit=100_000), d.get("default") or "")
        attribution = _text(layer, "Attribution", "Title", limit=200) or attribution
        title = _text(layer, "Title", limit=160)
        name = _text(layer, "Name", limit=400)
        if name:
            chosen = next((c for c in _MERCATOR if c in crs), None)
            if chosen:
                box = "{bbox}"
            elif modern and "CRS:84" in crs:
                chosen, box = "CRS:84", "{bbox4326}"
            elif "EPSG:4326" in crs:
                # La 1.3.0 segue l'ordine degli assi del registro EPSG: prima la latitudine.
                chosen, box = "EPSG:4326", "{bbox4326yx}" if modern else "{bbox4326}"
            if not chosen:
                skipped += 1
            else:
                params = {"SERVICE": "WMS", "VERSION": "1.3.0" if modern else "1.1.1", "REQUEST": "GetMap",
                          "LAYERS": name, "STYLES": "", "CRS" if modern else "SRS": chosen, "BBOX": box,
                          "WIDTH": tile_px, "HEIGHT": tile_px, "FORMAT": image_format}
                if image_format != "image/jpeg":
                    params["TRANSPARENT"] = "TRUE"
                if time and time[1]:
                    params["TIME"] = time[1]
                out.append({"name": name, "title": " / ".join([*group[-1:], title or name]), "template": _with_params(base, keep, params),
                            "attribution": attribution, "time": time[0] if time else None, "tile_px": tile_px, "max_zoom": None,
                            "abstract": _text(layer, "Abstract")})
        for child in _children(layer, "Layer"):
            walk(child, [*group, title] if title else group, crs, time, attribution, depth + 1)

    for layer in _children(capability, "Layer"):
        walk(layer, [], set(), None, "")
    return out, skipped


# ---------- WMTS ----------

def _matrix_sets(contents) -> dict:
    """Griglie equivalenti a quella dei tasselli web: nome -> (prefisso
    dell'identificatore, segnaposto dello zoom, zoom massimo, lato del tassello)."""
    sets = {}
    for ms in _children(contents, "TileMatrixSet"):
        crs = _text(ms, "SupportedCRS").upper()
        if not re.search(r"(?:^|[:/])(3857|900913|102100|3785)$", crs):
            continue
        grid, zooms, padded = None, [], False
        for matrix in _children(ms, "TileMatrix"):
            identifier = _text(matrix, "Identifier")
            try:
                width = int(_text(matrix, "MatrixWidth"))
                px = int(_text(matrix, "TileWidth"))
                scale = float(_text(matrix, "ScaleDenominator"))
                corner = [float(v) for v in _text(matrix, "TopLeftCorner").split()]
            except ValueError:
                continue
            exact = math.log2(_SCALE_0 * 256 / px / scale) if scale > 0 and px > 0 else -1
            z = round(exact)
            found = re.fullmatch(r"(.*?)(\d+)", identifier)
            # Il 10% sul denominatore di scala copre chi lo calcola a 96 dpi:
            # che la griglia sia quella lo dicono origine e numero di tasselli.
            if (z < 0 or abs(exact - z) > 0.14 or width != 2 ** z or len(corner) != 2
                    or abs(corner[0] + _ORIGIN) > 1 or abs(corner[1] - _ORIGIN) > 1
                    or px not in (256, 512, 1024) or not found or found[2] not in (str(z), f"{z:02d}")
                    or grid not in (None, (found[1], px))):
                continue
            if z < 10:
                if zooms and min(zooms) < 10 and padded != (len(found[2]) == 2):
                    continue
                padded = len(found[2]) == 2
            grid = (found[1], px)
            zooms.append(z)
        if not zooms:
            continue
        # I livelli continui a partire dal primo: con un buco in mezzo, oltre
        # non si potrebbe scendere di zoom.
        last = min(zooms)
        while last + 1 in zooms:
            last += 1
        sets[_text(ms, "Identifier")] = (grid[0], "{0z}" if padded else "{z}", last, grid[1])
    return sets


def _host(url: str) -> str:
    return (urlsplit(url).hostname or "").lower()


def _wmts_layers(root, base: str | None, keep: list, source: str) -> tuple[list, int]:
    """source: l'indirizzo scritto dall'analista. I suoi parametri, che possono
    essere una chiave, vanno solo a quello stesso host."""
    contents = _child(root, "Contents")
    if base is None:  # elenco preso da un file: l'indirizzo dei tasselli è dentro
        for op in _children(_child(root, "OperationsMetadata"), "Operation"):
            if op.get("name") == "GetTile":
                href = _href(_child(op, "DCP", "HTTP", "Get"))
                if href:
                    base, extra = _split(href)
                    keep = [*extra, *(kv for kv in keep if kv not in extra and _host(href) == _host(source))]
    sets = _matrix_sets(contents)
    out, skipped = [], 0
    for layer in _children(contents, "Layer"):
        name = _text(layer, "Identifier", limit=400)
        link = next(((_text(e, "TileMatrixSet"), e) for e in _children(layer, "TileMatrixSetLink") if _text(e, "TileMatrixSet") in sets), None)
        if not name or not link:
            skipped += 1
            continue
        prefix, zoom, max_zoom, tile_px = sets[link[0]]
        limits = [_text(m, "TileMatrix") for m in _children(_child(link[1], "TileMatrixSetLimits"), "TileMatrixLimits")]
        limited = [int(m[len(prefix):]) for m in limits if m.startswith(prefix) and m[len(prefix):].isdigit()]
        if limited:
            max_zoom = min(max_zoom, max(limited))
        styles = _children(layer, "Style")
        style = _text(next((s for s in styles if s.get("isDefault") == "true"), styles[0] if styles else None), "Identifier") or "default"
        time, values = None, {"TileMatrixSet": link[0], "Style": style, "style": style}
        for d in _children(layer, "Dimension"):
            identifier = _text(d, "Identifier")
            if identifier.lower() == "time":
                time, values[identifier] = _time(",".join(_text(v, limit=100_000) for v in _children(d, "Value")), _text(d, "Default"))
            else:
                values[identifier] = _text(d, "Default")
        formats = [_text(f).lower() for f in _children(layer, "Format")]
        order = ("image/jpeg", "image/jpg", "image/png", "image/webp")
        resources = [r for r in _children(layer, "ResourceURL") if r.get("resourceType", "tile") == "tile"]
        resource = min(resources, key=lambda r: order.index(f) if (f := r.get("format", "").lower()) in order else 9, default=None)
        if resource is not None:
            template = resource.get("template", "")
            values |= {"TileMatrix": prefix + zoom, "TileRow": "{y}", "TileCol": "{x}"}
            for key, value in values.items():
                template = re.sub(r"\{" + re.escape(key) + r"\}", lambda _m, v=value: quote(v, safe="{}:/"), template, flags=re.IGNORECASE)
            if keep and _host(template) == _host(source):
                template += ("&" if "?" in template else "?") + urlencode(keep)
        elif base:
            params = {"SERVICE": "WMTS", "REQUEST": "GetTile", "VERSION": "1.0.0", "LAYER": name, "STYLE": style,
                      "FORMAT": next((f for f in order if f in formats), "image/png"), "TILEMATRIXSET": link[0],
                      "TILEMATRIX": prefix + zoom, "TILEROW": "{y}", "TILECOL": "{x}"}
            for key, value in values.items():
                if key not in ("TileMatrixSet", "Style", "style"):
                    params[key.upper()] = value
            template = _with_params(base, keep, params)
        else:
            skipped += 1
            continue
        out.append({"name": name, "title": _text(layer, "Title", limit=160) or name, "template": template, "attribution": "",
                    "time": time, "tile_px": tile_px, "max_zoom": min(MAX_ZOOM, max_zoom + int(math.log2(tile_px // 256))),
                    "abstract": _text(layer, "Abstract")})
    return out, skipped


def read_service(url: str) -> dict:
    """Livelli utilizzabili di un servizio WMS o WMTS.

    url: l'indirizzo del servizio, con o senza i parametri di GetCapabilities,
    o quello di un file WMTSCapabilities.xml.
    """
    url = url.strip()
    if len(url) > 2000 or re.search(r"[\s{}\\]", url) or not re.match(r"^https?://[^/]+", url, re.IGNORECASE):
        raise TilesError("L'indirizzo del servizio deve essere un URL http(s) senza spazi.")
    base, keep = _split(url)
    declared = {k.lower(): v for k, v in parse_qsl(urlsplit(url).query)}.get("service", "").upper()
    static = base.lower().endswith(".xml")
    if static:
        attempts = [(url, None)]
    else:
        order = ["WMTS", "WMS"] if declared == "WMTS" or (not declared and "wmts" in base.lower()) else ["WMS", "WMTS"]
        attempts = [(_with_params(base, keep, {"SERVICE": s, "REQUEST": "GetCapabilities"}), base) for s in order]
    client = _Downloader("")
    problem = None
    for address, endpoint in attempts:
        try:
            status, data = client.document(address, MAX_CAPABILITIES_BYTES)
        except requests.RequestException as e:
            problem = f"Il servizio non risponde: {type(e).__name__}."
            continue
        if status in (401, 403):
            problem = f"Il servizio ha rifiutato la richiesta (HTTP {status}): serve una chiave, o non è pubblico."
            continue
        if status != 200:
            problem = f"Il servizio ha risposto HTTP {status}."
            continue
        root = _parse(data)
        kind = {"WMS_Capabilities": "wms", "WMT_MS_Capabilities": "wms", "Capabilities": "wmts"}.get(_name(root) if root is not None else "")
        if not kind or (kind == "wmts" and _child(root, "Contents") is None):
            problem = problem or "A questo indirizzo non c'è un servizio WMS o WMTS."
            continue
        layers, skipped = _wms_layers(root, base, keep) if kind == "wms" else _wmts_layers(root, endpoint, keep, url)
        if not layers:
            problem = ("Nessun livello utilizzabile: il servizio usa solo altri sistemi di coordinate "
                       "(servono Web Mercator" + (" o latitudine e longitudine)." if kind == "wms" else ")."))
            continue
        service = _child(root, "Service") if kind == "wms" else _child(root, "ServiceIdentification")
        title = _text(service, "Title", limit=160)
        if re.fullmatch(r"(ogc[ :]*)?(wms|wmts)?( service)?", title, re.IGNORECASE):
            title = urlsplit(base).hostname or title  # "WMS" non dice di chi è: sarà l'attribuzione
        return {
            "kind": kind, "title": title,
            # Condizioni dichiarate dal gestore: chi aggiunge il livello le deve vedere.
            "fees": _text(service, "Fees", limit=600), "constraints": _text(service, "AccessConstraints", limit=1200),
            "layers": layers[:MAX_LAYERS], "total": len(layers), "skipped": skipped,
        }
    raise TilesError(problem or "A questo indirizzo non c'è un servizio WMS o WMTS.")


def _secrets(template: str) -> list[str]:
    """Pezzi del modello che possono essere una chiave: parametri fuori dal
    protocollo e tratti lunghi del percorso."""
    parts = urlsplit(template)
    values = [v for k, v in parse_qsl(parts.query) if k.lower() not in _OGC_PARAMS and len(v) >= 4 and "{" not in v]
    return sorted([*values, *(s for s in parts.path.split("/") if len(s) >= 16), *filter(None, (parts.username, parts.password))],
                  key=len, reverse=True)


def service_exception(data: bytes, template: str = "") -> str | None:
    """Messaggio di un errore OGC restituito al posto dell'immagine (spesso
    con HTTP 200), senza gli indirizzi e le chiavi che potrebbe ripetere. Di un
    documento che non è un errore OGC non si riporta nulla."""
    if not data[:200].lstrip(b"\xef\xbb\xbf \r\n\t").startswith(b"<"):
        return None
    root = _parse(data[:200_000])
    if root is None or _name(root) not in ("ServiceExceptionReport", "ExceptionReport", "ServiceException"):
        return "risposta non leggibile"
    text = re.sub(r"\s+", " ", " ".join(root.itertext())).strip()
    text = re.sub(r"https?://\S+|\S*[?&][\w.:-]+=\S*", "…", text)
    for secret in _secrets(template):
        text = text.replace(secret, "…")
    return text[:300] or "errore senza spiegazione"
