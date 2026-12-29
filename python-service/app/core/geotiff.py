"""GeoTIFF in entrata e in uscita.

In entrata: un raster georiferito in qualunque sistema di coordinate diventa
una ripresa sulla griglia di tutte le altre (nord in alto, lon/lat, pixel
quadrati sul terreno), a 8 bit. Il file consegnato resta com'è, conservato come
originale della fonte: qui se ne ricava la copia di lavoro.

In uscita: l'immagine così com'è, pixel per pixel, con la sua georeferenza. Le
aree ruotate non si raddrizzano: la rotazione sta nella trasformazione affine
del file, che i programmi GIS leggono.

rasterio (GDAL e PROJ inclusi nel pacchetto) si importa solo quando serve: il
resto del servizio funziona anche dove non è installato.
"""
import math
import re
from pathlib import Path

import cv2
import numpy as np

from .utils import MAX_IMAGE_PIXELS

MAX_SIDE = 8000
# Un raster iperspettrale non è una fotografia: oltre questo numero di bande si
# chiede un estratto, invece di riproiettarle tutte.
MAX_BANDS = 32
MAX_SOURCE_SIDE = 200_000
# Pixel da leggere davvero (dopo ritaglio e panoramiche interne): qualche minuto.
MAX_READ_PIXELS = 4_000_000_000
# Latitudine massima utilizzabile: il bordo di Web Mercator è a 85,0511°.
MAX_LAT = 85.06
MAX_GCP_ERROR_PX = 2.0
WGS84 = "EPSG:4326"
_TIFF_MAGIC = (b"II*\x00", b"MM\x00*", b"II+\x00", b"MM\x00+")
# Campi in cui la data è quella della ripresa. TIFFTAG_DATETIME non è fra
# questi: di norma è il giorno in cui il file è stato scritto.
_DATE_TAGS = ("ACQUISITIONDATETIME", "ACQUISITION_DATETIME", "ACQUISITIONDATE", "ACQUISITION_DATE",
              "DATE_ACQUIRED", "SENSING_TIME", "DATATAKE_SENSING_START", "PRODUCT_START_TIME")


# Nomi con cui i prodotti descrivono le bande. b02–b04 e b08 sono quelle di
# Sentinel-2: nel file stanno in ordine di lunghezza d'onda, blu per primo.
_BAND_NAMES = {
    "red": ("red", "rosso", "b04", "b4"), "green": ("green", "verde", "b03", "b3"), "blue": ("blue", "blu", "b02", "b2"),
    "nir": ("nir", "nir1", "near infrared", "near-infrared", "infrarosso", "b08", "b8"),
}


# Scarto dei valori quando il file non lo dichiara: 1000 su 10000 per Sentinel-2
# L2A dalla baseline 04.00, 0,2 di riflettanza per Landsat Collection 2.
_S2_OFFSET = -1000.0
_LANDSAT_OFFSET = -0.2 / 2.75e-5


class GeoTiffError(RuntimeError):
    pass


def _rasterio():
    try:
        import rasterio
        import rasterio.vrt
        import rasterio.warp
    except ImportError as e:
        raise GeoTiffError(
            "Il supporto ai GeoTIFF non è installato sul servizio di analisi: "
            "aggiorna le dipendenze con pip install -r requirements.txt."
        ) from e
    return rasterio


def _env(rasterio):
    # Il file arriva da un caricamento: niente file accanto (.aux.xml, .ovr,
    # .tfw di altri), niente rete per le griglie di PROJ.
    return rasterio.Env(GDAL_DISABLE_READDIR_ON_OPEN="EMPTY_DIR", GDAL_PAM_ENABLED="NO",
                        PROJ_NETWORK="OFF", GDAL_CACHEMAX=256)


def _open(rasterio, path: Path, **options):
    # Solo il driver GTiff: GDAL ne ha decine, alcuni leggono altri file o la
    # rete su indicazione del contenuto.
    return rasterio.open(path, driver="GTiff", sharing=False, **options)


def _acquisition_date(src) -> str | None:
    tags = {}
    for namespace in ("IMAGERY", None):
        tags.update({k.upper(): str(v) for k, v in src.tags(ns=namespace).items()} if namespace
                    else {k.upper(): str(v) for k, v in src.tags().items()})
    for key in _DATE_TAGS:
        match = re.match(r"\s*(\d{4})[-:/]?(\d{2})[-:/]?(\d{2})(?!\d)", tags.get(key, "").replace("T", " "))
        if match and 1900 <= int(match[1]) <= 2100 and 1 <= int(match[2]) <= 12 and 1 <= int(match[3]) <= 31:
            return "-".join(match.groups())
    return None


def _text(value, limit: int = 200) -> str:
    return re.sub(r"[\x00-\x1f\x7f]+", " ", str(value or "")).strip()[:limit]


def _pick_bands(src, bands: list[int] | None, nir: int | None) -> tuple[list[int], int | None]:
    """Bande da usare come rosso, verde, blu (o una sola) e vicino infrarosso.
    Contano le scelte dell'analista, poi ciò che il file dichiara, infine
    l'ordine consueto: R, G, B, infrarosso."""
    for band in [*(bands or []), *([nir] if nir else [])]:
        if not 1 <= band <= src.count:
            raise GeoTiffError(f"Il file ha {src.count} bande: la {band} non esiste.")
    interp = [c.name for c in src.colorinterp]
    described = [(d or "").strip().lower() for d in src.descriptions]
    data = [i + 1 for i, name in enumerate(interp) if name != "alpha"]
    # "B1, B2, B3, B4" e basta è una numerazione, non Sentinel-2.
    numbered = "b1" in described and len(data) <= 4

    def named(color: str) -> int | None:
        names = [n for n in _BAND_NAMES[color] if not (numbered and re.fullmatch(r"b\d", n))]
        return next((i for i in data if described[i - 1] in names), None)

    by_name = [named(c) for c in ("red", "green", "blue")]
    if nir is None:
        nir = named("nir") or next((i for i in data if interp[i - 1] == "nir"), None)
        # Quarta banda senza altre indicazioni, accanto a R, G e B: per
        # consuetudine è l'infrarosso (ortofoto a 4 bande, NAIP, Pléiades).
        if (nir is None and not bands and len(data) == 4 and interp[data[3] - 1] == "undefined"
                and not (all(by_name) and data[3] in by_name) and (numbered or re.fullmatch(r"(?:(?:band|banda|layer)?[ _-]*\d+)?", described[data[3] - 1]))):
            nir = data[3]
    if bands:
        return list(bands), nir
    # Il nome dato alla banda conta più del colore: GDAL scrive rosso, verde e
    # blu da sé per qualunque file a tre bande.
    if all(by_name):
        return by_name, nir
    if all(c in interp for c in ("red", "green", "blue")):
        return [interp.index(c) + 1 for c in ("red", "green", "blue")], nir
    if len(data) >= 3:
        return data[:3], nir
    if not data:
        raise GeoTiffError("Il file non contiene bande con dati.")
    return data[:1], nir


def _at(transform, col: float, row: float) -> tuple[float, float]:
    return transform.a * col + transform.b * row + transform.c, transform.d * col + transform.e * row + transform.f


_NOT_CONVERTIBLE = "Il sistema di coordinate del file non si può convertire in latitudine e longitudine."


def _extent(rasterio, src, crs, transform) -> list:
    """Estensione del file in lon/lat."""
    corners = [_at(transform, c, r) for c, r in ((0, 0), (src.width, 0), (src.width, src.height), (0, src.height))]
    try:
        bounds = rasterio.warp.transform_bounds(
            crs, WGS84, min(p[0] for p in corners), min(p[1] for p in corners),
            max(p[0] for p in corners), max(p[1] for p in corners), densify_pts=21)
    except Exception as e:  # CRS locali o senza trasformazione verso WGS84
        raise GeoTiffError(_NOT_CONVERTIBLE) from e
    if not all(math.isfinite(v) for v in bounds):
        raise GeoTiffError("Le coordinate del file sono fuori dal campo del suo sistema di riferimento.")
    return list(bounds)


def _usable_area(full: list, bbox: list | None) -> list:
    """La parte del file da importare. I limiti valgono per quella: di un
    raster mondiale si può prendere un'area qualunque."""
    west, south, east, north = full
    # Arrotondamenti ai bordi del mondo; con un ritaglio, anche il mezzo pixel
    # in più dei raster mondiali centrati sul punto.
    slack = 1.0 if bbox else 1e-6
    if not (-180 - slack <= west < east <= 180 + slack and -90 - slack <= south < north <= 90 + slack):
        raise GeoTiffError("L'estensione del file non è utilizzabile: attraversa l'antimeridiano o ha coordinate fuori scala.")
    area = [max(-180.0, west), max(-90.0, south), min(180.0, east), min(90.0, north)]
    if bbox:
        area = [max(area[0], bbox[0]), max(area[1], bbox[1]), min(area[2], bbox[2]), min(area[3], bbox[3])]
        if area[0] >= area[2] or area[1] >= area[3]:
            raise GeoTiffError("Il file non copre l'area dello studio.")
    if area[1] < -MAX_LAT or area[3] > MAX_LAT:
        raise GeoTiffError("Il file arriva ai poli: importa solo l'area dello studio.")
    return area


def _ground_mpp(rasterio, crs, transform, area: list) -> float:
    """Metri per pixel sul terreno, al centro dell'area da importare."""
    try:
        x, y = rasterio.warp.transform(WGS84, crs, [(area[0] + area[2]) / 2], [(area[1] + area[3]) / 2])
        inverse = ~transform
        col, row = _at(inverse, x[0], y[0])
        points = [_at(transform, col, row), _at(transform, col + 1, row), _at(transform, col, row + 1)]
        xs, ys = rasterio.warp.transform(crs, WGS84, [p[0] for p in points], [p[1] for p in points])
    except Exception as e:
        raise GeoTiffError(_NOT_CONVERTIBLE) from e
    if not all(math.isfinite(v) for v in (*xs, *ys)):
        raise GeoTiffError("Le coordinate del file sono fuori dal campo del suo sistema di riferimento.")
    k = 111_320.0
    c = math.cos(math.radians(ys[0]))
    ax, ay = (xs[1] - xs[0]) * k * c, (ys[1] - ys[0]) * k
    bx, by = (xs[2] - xs[0]) * k * c, (ys[2] - ys[0]) * k
    mpp = math.sqrt(abs(ax * by - ay * bx))
    if not mpp > 0:
        raise GeoTiffError("La georeferenza del file non è valida.")
    return mpp


def _output_grid(bbox: list, mpp: float) -> tuple[int, int]:
    lat = math.radians((bbox[1] + bbox[3]) / 2)
    width = (bbox[2] - bbox[0]) * 111_320.0 * math.cos(lat) / mpp
    height = (bbox[3] - bbox[1]) * 111_320.0 / mpp
    scale = min(1.0, math.sqrt(MAX_IMAGE_PIXELS / (width * height)), MAX_SIDE / max(width, height))
    width, height = int(width * scale), int(height * scale)
    if min(width, height) < 32:
        raise GeoTiffError("L'area utile del file è troppo piccola o troppo stretta per farne una ripresa.")
    return width, height


def _stretch(rgb: np.ndarray, valid: np.ndarray, from_zero: bool) -> tuple[np.ndarray, list[float]]:
    """Da 16 bit o virgola mobile a 8 bit, con gli stessi estremi (percentili
    0,5 e 99,5) per tutte le bande: così i rapporti fra i colori restano quelli
    del file."""
    sample = rgb[:, valid]
    sample = sample[:, ::max(1, sample.shape[1] // 2_000_000)]
    low, high = (float(v) for v in np.percentile(sample, (0.5, 99.5)))
    if from_zero:
        low = 0.0
    if not math.isfinite(low) or not math.isfinite(high) or high <= low:
        low, high = low if math.isfinite(low) else 0.0, (low if math.isfinite(low) else 0.0) + 1.0
    out = np.empty(rgb.shape, np.uint8)
    for i, band in enumerate(rgb):
        out[i] = np.clip((np.nan_to_num(band.astype(np.float32)) - low) * (255.0 / (high - low)) + 0.5, 0, 255)
    return out, [low, high]


def read_geotiff(path: Path, bbox: list | None = None, epsg: int | None = None,
                 bands: list[int] | None = None, nir_band: int | None = None) -> dict:
    """Ripresa da un GeoTIFF.

    bbox: ritaglio lon/lat (l'area dello studio). epsg: sistema di coordinate
    da usare se il file non ne dichiara uno.

    Ritorna i byte dell'immagine (JPEG, o PNG con trasparenza se ci sono zone
    senza dati), quelli dell'eventuale coppia Rosso+NIR, e la provenienza.
    """
    with open(path, "rb") as f:
        if f.read(4) not in _TIFF_MAGIC:
            raise GeoTiffError("Il file non è un TIFF.")
    rasterio = _rasterio()
    from rasterio.enums import Resampling

    with _env(rasterio):
        try:
            src = _open(rasterio, path)
        except rasterio.errors.RasterioError as e:
            raise GeoTiffError("Il TIFF non si riesce a leggere: file incompleto o formato interno non supportato.") from e
        with src:
            if max(src.width, src.height) > MAX_SOURCE_SIDE or src.count > MAX_BANDS:
                raise GeoTiffError(f"Raster troppo grande ({src.width}×{src.height}, {src.count} bande): "
                                   "ritaglialo o estrai le bande che servono.")
            if any(np.dtype(t).kind == "c" for t in src.dtypes):
                raise GeoTiffError("Il file ha valori complessi (radar non elaborato): serve un prodotto in ampiezza.")
            gcps, gcp_crs = src.gcps
            crs, transform = src.crs, src.transform
            georeferenced = not transform.is_identity
            vrt_source = {}
            if not georeferenced and gcps:
                crs, transform = gcp_crs, rasterio.transform.from_gcps(gcps)
                if transform.is_degenerate:
                    raise GeoTiffError("La georeferenza del file non è valida.")
                errors = [math.dist(_at(~transform, g.x, g.y), (g.col, g.row)) for g in gcps]
                if max(errors) > MAX_GCP_ERROR_PX:
                    raise GeoTiffError(f"I punti di controllo del file non si riducono a una trasformazione lineare (scarto fino a "
                                       f"{max(errors):.0f} pixel): va prima ortorettificato, per esempio con gdalwarp.")
                vrt_source = {"src_crs": crs, "src_transform": transform}
            elif not georeferenced:
                raise GeoTiffError(
                    "Il file non è georiferito"
                    + (": ha solo i coefficienti RPC, va prima ortorettificato." if src.rpcs else
                       " (se ha un file .tfw a parte, incorporalo con gdal_translate). "
                       "Puoi comunque caricarlo come immagine normale."))
            if crs is None or not (crs.is_geographic or crs.is_projected):  # assente, o solo un sistema locale
                if not epsg:
                    raise GeoTiffError("Il file ha una posizione ma non dichiara il sistema di coordinate: "
                                       "indica il codice EPSG.")
                try:
                    crs = rasterio.crs.CRS.from_epsg(epsg)
                except rasterio.errors.CRSError as e:
                    raise GeoTiffError(f"Codice EPSG sconosciuto: {epsg}.") from e
                vrt_source["src_crs"] = crs

            rgb_bands, nir = _pick_bands(src, bands, nir_band)
            full = _extent(rasterio, src, crs, transform)
            # Longitudini da 0 a 360: la metà oltre 180 è l'emisfero ovest.
            if crs.is_geographic and 180 < full[2] <= 361:
                lon = (bbox[0] + bbox[2]) / 2 if bbox else None
                if full[0] >= 180 or (lon is not None and not full[0] <= lon <= full[2]):
                    transform = rasterio.Affine(transform.a, transform.b, transform.c - 360, transform.d, transform.e, transform.f)
                    vrt_source |= {"src_crs": crs, "src_transform": transform}
                    full = [full[0] - 360, full[1], full[2] - 360, full[3]]
                if bbox:  # basta che ci stia l'area chiesta
                    full = [max(-180.0, full[0]), full[1], min(180.0, full[2]), full[3]]
            area = _usable_area(full, bbox)
            mpp = _ground_mpp(rasterio, crs, transform, area)
            width, height = _output_grid(area, mpp)
            out_mpp = (area[3] - area[1]) * 111_320.0 / height
            factor = out_mpp / mpp
            palette = src.colormap(rgb_bands[0]) if src.colorinterp[rgb_bands[0] - 1].name == "palette" else None
            has_alpha = any(c.name == "alpha" for c in src.colorinterp)
            info = {
                "crs": _text(crs.to_string() if crs.to_epsg() is None else f"EPSG:{crs.to_epsg()}", 120),
                "source_width": src.width, "source_height": src.height, "bands": src.count,
                "dtype": src.dtypes[rgb_bands[0] - 1], "used_bands": rgb_bands, "nir_band": nir,
                "source_mpp": round(mpp, 4), "cropped": area != full,
                "acquisition_date": _acquisition_date(src),
                "file_date": _text(src.tags().get("TIFFTAG_DATETIME"), 19) or None,
                "attribution": _text(src.tags().get("TIFFTAG_COPYRIGHT") or src.tags().get("COPYRIGHT")),
            }
            radiometry, unsure = _radiometry(src, [*rgb_bands, nir]) if nir and not palette else (None, False)
            overviews = src.overviews(rgb_bands[0])
            white_is_zero = src.tags(ns="IMAGE_STRUCTURE").get("MINISWHITE") == "YES"

        # Riducendo molto si parte dalla panoramica interna più vicina, se c'è:
        # stesso risultato, senza rileggere tutto il file a piena scala.
        level = max((i for i, o in enumerate(overviews) if o <= factor), default=None)
        options = {} if level is None or vrt_source or palette else {"overview_level": level}
        read = width * height * (factor / (overviews[level] if options else 1)) ** 2
        if read > MAX_READ_PIXELS:
            raise GeoTiffError(f"Il file è troppo grande da ridurre in una volta ({read / 1e9:.0f} miliardi di pixel): importa solo "
                               "l'area dello studio, o aggiungi le panoramiche interne con gdaladdo.")
        if palette:
            resampling = Resampling.nearest  # gli indici di colore non si mediano
        else:
            resampling = Resampling.average if factor > 1.5 else Resampling.cubic
        destination = rasterio.transform.from_bounds(*area, width, height)
        try:
            with _open(rasterio, path, **options) as src, rasterio.vrt.WarpedVRT(
                    src, crs=WGS84, transform=destination, width=width, height=height,
                    resampling=resampling, add_alpha=not has_alpha, warp_mem_limit=256, **vrt_source) as vrt:
                alpha_band = next(i + 1 for i, c in enumerate(vrt.colorinterp) if c.name == "alpha")
                data = vrt.read([*rgb_bands, *([nir] if nir else []), alpha_band])
        except rasterio.errors.RasterioError as e:
            raise GeoTiffError("Lettura del TIFF interrotta: file incompleto o danneggiato.") from e

    valid = data[-1] > 0
    if data.dtype.kind == "f":
        # Un NaN vuol dire "nessun dato" anche quando il file non lo dichiara.
        valid &= np.isfinite(data[:len(rgb_bands)]).all(axis=0)
    if not valid.any():
        raise GeoTiffError("Nell'area richiesta il file non ha dati.")
    if radiometry:
        data = np.stack([band.astype(np.float32) * k + shift for band, (k, shift) in zip(data[:-1], radiometry)])
        info["offset_removed"] = round(-radiometry[0][1], 1)
    elif unsure and float(np.percentile(data[:-1][:, valid], 0.5)) >= 900:
        # Con lo scarto nessun valore scende sotto 1000; senza, l'ombra sì.
        info["index_note"] = ("Il file sembra Sentinel-2 dal 2022 in poi, con uno scarto di 1000 nei valori che non dichiara: "
                              "NDVI e NDWI possono risultare più bassi del vero.")
    rgb, nir_data = data[:len(rgb_bands)], data[len(rgb_bands)] if nir else None

    nir_png = None
    if palette:
        table = np.zeros((256, 3), np.uint8)
        for index, color in palette.items():
            if 0 <= index < 256:
                table[index] = color[:3]
        rgb, stretch = table[np.clip(rgb[0], 0, 255).astype(np.uint8)].transpose(2, 0, 1), None
    elif rgb.dtype == np.uint8:
        stretch = None
    else:
        rgb8, stretch = _stretch(rgb, valid, from_zero=nir is not None)
        if nir_data is not None:
            info["nir_gain"], nir_png = _red_nir(rgb[0], nir_data, valid, stretch[1])
        rgb = rgb8
    if white_is_zero and not palette and len(rgb) == 1:
        rgb = 255 - rgb  # scansioni in cui lo zero è il bianco
    if nir_data is not None and nir_png is None:
        info["nir_gain"], nir_png = _red_nir(rgb[0], nir_data, valid, 255.0)
    if stretch:
        info["stretch"] = [round(v, 6) for v in stretch]

    image = cv2.merge([rgb[2], rgb[1], rgb[0]]) if len(rgb) == 3 else cv2.cvtColor(rgb[0], cv2.COLOR_GRAY2BGR)
    if valid.all():
        ext, (ok, buf) = "jpg", cv2.imencode(".jpg", image, [cv2.IMWRITE_JPEG_QUALITY, 95])
    else:
        image[~valid] = 0
        ext, (ok, buf) = "png", cv2.imencode(".png", np.dstack([image, valid.astype(np.uint8) * 255]))
    if not ok:
        raise GeoTiffError("Codifica dell'immagine non riuscita.")
    return {"bytes": buf.tobytes(), "ext": ext, "nir_bytes": nir_png, "bbox": [float(v) for v in area],
            "width": width, "height": height, "geotiff": info}


def _radiometry(src, used: list[int]) -> tuple[list[tuple[float, float]] | None, bool]:
    """Per ogni banda usata (fattore, scarto) che porta i valori del file a
    essere proporzionali alla riflettanza: un indice è un rapporto, e un
    fattore comune sparisce, uno scarto no. None se non serve o non si sa; il
    secondo valore dice se il file sembra Sentinel-2 ma tace sullo scarto."""
    if np.dtype(src.dtypes[used[0] - 1]) == np.uint8:
        return None, False
    scales, offsets = ([float(values[i - 1]) for i in used] for values in (src.scales, src.offsets))
    if all(math.isfinite(v) for v in (*scales, *offsets)) and all(s > 0 for s in scales) and (any(offsets) or len(set(scales)) > 1):
        return [(s / scales[0], o / scales[0]) for s, o in zip(scales, offsets)], False
    if np.dtype(src.dtypes[used[0] - 1]).kind not in "ui":
        return None, False
    names = [(src.descriptions[i - 1] or "").strip().lower() for i in used]
    if any(re.fullmatch(r"sr_b\d", n) for n in names):
        return [(1.0, _LANDSAT_OFFSET)] * len(used), False
    if not any(n in ("b04", "b08", "b8") for n in names):
        return None, False
    baseline = re.match(r"\s*(\d+(?:\.\d+)?)", str(src.tags().get("PROCESSING_BASELINE", "")))
    if baseline:
        return ([(1.0, _S2_OFFSET)] * len(used) if float(baseline[1]) >= 4 else None), False
    return None, True


def _red_nir(red: np.ndarray, nir: np.ndarray, valid: np.ndarray, rgb_high: float) -> tuple[float, bytes]:
    """Coppia Rosso+NIR nel formato delle riprese Sentinel (vedi spectral.py):
    R=rosso, G=infrarosso, B=0 (nuvole non note). Un solo guadagno per le due
    bande, già senza scarto (vedi _radiometry); nir_gain
    riporta l'infrarosso alla scala del verde del vero colore."""
    from .spectral import TRUE_COLOR_GAIN

    if red.dtype == np.uint8:
        high = 255.0
    else:
        both = np.stack([red, nir])[:, valid]
        both = both[:, ::max(1, both.shape[1] // 2_000_000)]
        high = float(np.percentile(both[np.isfinite(both)], 99.9)) if np.isfinite(both).any() else 0.0
        high = high if math.isfinite(high) and high > 0 else 1.0
    scaled = [np.where(valid, np.clip(np.nan_to_num(b.astype(np.float32)) * (255.0 / high), 0, 255), 0).astype(np.uint8)
              for b in (red, nir)]
    ok, buf = cv2.imencode(".png", cv2.merge([np.zeros_like(scaled[0]), scaled[1], scaled[0]]))
    if not ok:
        raise GeoTiffError("Codifica della banda infrarossa non riuscita.")
    return TRUE_COLOR_GAIN * rgb_high / high, buf.tobytes()


def write_geotiff(image: Path, output: Path, affine: list[float], tags: dict[str, str] | None = None) -> dict:
    """GeoTIFF (EPSG:4326) dell'immagine, senza ricampionarla.

    affine: [a, b, c, d, e, f] con lon = a + b·fx + c·fy e lat = d + e·fx + f·fy,
    fx e fy frazioni dell'immagine (Capture::affine del webapp).
    """
    rasterio = _rasterio()
    if len(affine) != 6 or not all(math.isfinite(v) for v in affine):
        raise GeoTiffError("Georeferenza non valida.")
    a, b, c, d, e, f = affine
    if abs(b * f - c * e) < 1e-18:
        raise GeoTiffError("Georeferenza non valida.")
    img = cv2.imread(str(image), cv2.IMREAD_UNCHANGED)
    if img is None:
        raise GeoTiffError("Immagine non leggibile.")
    if img.dtype != np.uint8:
        img = cv2.imread(str(image), cv2.IMREAD_COLOR)
    if img.ndim == 2:
        planes, photometric = [img], "MINISBLACK"
    else:
        order = {2: [0, 1], 3: [2, 1, 0], 4: [2, 1, 0, 3]}[img.shape[2]]
        planes, photometric = [img[:, :, i] for i in order], "RGB" if len(order) >= 3 else "MINISBLACK"
    height, width = img.shape[:2]
    options = {"alpha": "NON-PREMULTIPLIED"} if len(planes) in (2, 4) else {}
    with _env(rasterio), rasterio.open(
            output, "w", driver="GTiff", width=width, height=height, count=len(planes), dtype="uint8",
            crs=WGS84, transform=rasterio.Affine(b / width, c / height, a, e / width, f / height, d),
            compress="deflate", predictor=2, tiled=True, blockxsize=512, blockysize=512,
            interleave="pixel", photometric=photometric, **options) as dst:
        for i, plane in enumerate(planes, 1):
            dst.write(plane, i)
        dst.update_tags(**{k: _text(v, 1000) for k, v in (tags or {}).items()})
    return {"width": width, "height": height, "bands": len(planes)}
