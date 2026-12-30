import logging
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime

from fastapi import APIRouter, Depends, HTTPException
from pydantic import Field

from .. import answers
from ..config import settings
from ..contract import EngineRequest, replies_with
from ..core import quota
from ..core.esri_client import EsriError, fetch_world_imagery
from ..core.sentinelhub_client import (
    RED_NIR_GAIN,
    SWIR_GAIN,
    SentinelHubError,
    fetch_red_nir,
    fetch_sentinel1,
    fetch_swir,
    fetch_true_color,
    search_sentinel1,
    search_sentinel2,
)
from ..core.ogc import read_service
from ..core.tiles_client import MAX_ZOOM, TilesError, fetch_tiles, import_archive
from ..core.wayback_client import WaybackError, fetch_wayback
from ..core.utils import new_id, safe_storage_path
from ..deps import require_service_key

logger = logging.getLogger(__name__)

router = APIRouter(prefix="/fetch", tags=["fetch"], dependencies=[Depends(require_service_key)])


class SentinelHubFetchRequest(EngineRequest):
    bbox: list[float] = Field(..., min_length=4, max_length=4)
    date_from: str
    date_to: str
    width: int = 1024
    height: int = 1024
    max_cloud_coverage: int = 20
    # Data e ora UTC di un singolo passaggio (dal catalogo): se presente si
    # scarica solo quel passaggio, e la ripresa ha una data certa.
    pass_datetime: str | None = None


@router.post("/sentinelhub")
@replies_with(answers.Sentinel2Image)
def fetch_sentinelhub(req: SentinelHubFetchRequest):
    """Vero colore, coppia Rosso+NIR e terna a onde corte dello stesso
    passaggio, chieste insieme: una dopo l'altra non starebbero nel tempo per
    cui il PHP attende la risposta. Il vero colore è il prodotto principale; se
    una delle altre due non arriva la ripresa si salva lo stesso, senza gli
    indici che ne dipendono (si può sempre riscaricare)."""
    with ThreadPoolExecutor(max_workers=3) as pool:
        jobs = {name: pool.submit(
            fetch,
            bbox=req.bbox,
            date_from=req.date_from,
            date_to=req.date_to,
            width=req.width,
            height=req.height,
            max_cloud_coverage=req.max_cloud_coverage,
            pass_datetime=req.pass_datetime,
        ) for name, fetch in (("tc", fetch_true_color), ("nir", fetch_red_nir), ("swir", fetch_swir))}
    try:
        png_bytes = jobs["tc"].result()
    except SentinelHubError as e:
        raise HTTPException(status_code=502, detail=str(e))

    file_id = new_id()
    filename = f"{file_id}.png"
    path = settings.raw_dir / filename
    path.write_bytes(png_bytes)

    def extra(name: str) -> str | None:
        # Qualunque errore, non solo SentinelHubError: il file principale è già
        # scritto, e fallire adesso lo lascerebbe orfano.
        try:
            data = jobs[name].result()
            (settings.raw_dir / f"{file_id}_{name}.png").write_bytes(data)
            return f"raw/{file_id}_{name}.png"
        except Exception as e:
            logger.warning("Bande %s non scaricate: %s", name, e)
            return None

    nir_relative_path = extra("nir")
    swir_relative_path = extra("swir")

    return {
        "id": file_id,
        "filename": filename,
        "relative_path": f"raw/{filename}",
        "nir_relative_path": nir_relative_path,
        "nir_gain": RED_NIR_GAIN if nir_relative_path else None,
        "swir_relative_path": swir_relative_path,
        "swir_gain": SWIR_GAIN if swir_relative_path else None,
        "source": "sentinel-2-l2a",
        "bbox": req.bbox,
        "date_from": req.date_from,
        "date_to": req.date_to,
        "pass_datetime": req.pass_datetime,
        "fetched_at": datetime.utcnow().isoformat() + "Z",
        "width": req.width,
        "height": req.height,
    }


class EsriFetchRequest(EngineRequest):
    bbox: list[float] = Field(..., min_length=4, max_length=4)
    width: int = 1024
    height: int = 1024


@router.post("/esri")
@replies_with(answers.EsriImage)
def fetch_esri(req: EsriFetchRequest):
    try:
        jpg_bytes, adjusted_bbox, (real_w, real_h) = fetch_world_imagery(bbox=req.bbox, width=req.width, height=req.height)
    except EsriError as e:
        raise HTTPException(status_code=502, detail=str(e))

    file_id = new_id()
    filename = f"{file_id}.jpg"
    path = settings.raw_dir / filename
    path.write_bytes(jpg_bytes)

    return {
        "id": file_id,
        "filename": filename,
        "relative_path": f"raw/{filename}",
        "source": "esri-world-imagery",
        # bbox effettivamente coperta dall'immagine (può differire da quella
        # richiesta per l'arrotondamento a pixel interi, o se le dimensioni
        # chieste non sono proporzionate — vedi fit_bbox_to_size): è questa che va
        # salvata come riferimento geografico della ripresa.
        "bbox": adjusted_bbox,
        "fetched_at": datetime.utcnow().isoformat() + "Z",
        # Dimensioni REALI dell'immagine: dopo un tentativo a risoluzione
        # ridotta non coincidono con quelle richieste, e sono queste che la
        # scala (metri/pixel) deve usare.
        "width": real_w,
        "height": real_h,
    }


class Sentinel1FetchRequest(EngineRequest):
    bbox: list[float] = Field(..., min_length=4, max_length=4)
    pass_datetime: str
    width: int = 1024
    height: int = 1024


@router.post("/sentinel1")
@replies_with(answers.Sentinel1Image)
def fetch_s1(req: Sentinel1FetchRequest):
    try:
        png_bytes = fetch_sentinel1(req.bbox, req.pass_datetime, req.width, req.height)
    except SentinelHubError as e:
        raise HTTPException(status_code=502, detail=str(e))
    file_id = new_id()
    filename = f"{file_id}.png"
    (settings.raw_dir / filename).write_bytes(png_bytes)
    return {
        "id": file_id,
        "filename": filename,
        "relative_path": f"raw/{filename}",
        "source": "sentinel-1-grd",
        "bbox": req.bbox,
        "pass_datetime": req.pass_datetime,
        "fetched_at": datetime.utcnow().isoformat() + "Z",
        "width": req.width,
        "height": req.height,
    }


class WaybackFetchRequest(EngineRequest):
    bbox: list[float] = Field(..., min_length=4, max_length=4)
    release: int = Field(..., ge=1)
    width: int = Field(1024, ge=64, le=2500)
    height: int = Field(1024, ge=64, le=2500)


@router.post("/wayback")
@replies_with(answers.WaybackImage)
def fetch_esri_wayback(req: WaybackFetchRequest):
    try:
        jpg_bytes, bbox, (w, h), zoom = fetch_wayback(req.release, req.bbox, req.width, req.height)
    except WaybackError as e:
        raise HTTPException(status_code=502, detail=str(e))
    file_id = new_id()
    filename = f"{file_id}.jpg"
    (settings.raw_dir / filename).write_bytes(jpg_bytes)
    return {
        "id": file_id,
        "filename": filename,
        "relative_path": f"raw/{filename}",
        "source": "esri-wayback",
        "release": req.release,
        "zoom": zoom,
        # Come per Esri corrente: bbox adattata al rapporto d'aspetto, quella
        # effettivamente coperta dall'immagine.
        "bbox": bbox,
        "fetched_at": datetime.utcnow().isoformat() + "Z",
        "width": w,
        "height": h,
    }


class TilesFetchRequest(EngineRequest):
    template: str = Field(..., max_length=2000)
    bbox: list[float] = Field(..., min_length=4, max_length=4)
    # Senza zoom: il più dettagliato che sta nei tetti, entro max_zoom.
    zoom: int | None = Field(None, ge=1, le=MAX_ZOOM)
    max_zoom: int = Field(19, ge=1, le=MAX_ZOOM)
    tile_px: int = 256
    # Data per i livelli che ne hanno una ({time} nel modello).
    time: str | None = Field(None, pattern=r"^\d{4}-\d{2}-\d{2}$")


def _store_tile_image(result: dict) -> dict:
    """Salva l'immagine di una fonte a tasselli; il modello URL, che può
    contenere una chiave, non torna mai indietro."""
    file_id = new_id()
    filename = f"{file_id}.{result.pop('ext')}"
    (settings.raw_dir / filename).write_bytes(result.pop("bytes"))
    return {"id": file_id, "filename": filename, "relative_path": f"raw/{filename}",
            "fetched_at": datetime.utcnow().isoformat() + "Z", **result}


@router.post("/tiles")
@replies_with(answers.TileImage)
def fetch_tile_source(req: TilesFetchRequest):
    try:
        result = fetch_tiles(req.template, req.bbox, req.zoom, req.max_zoom, req.tile_px, req.time)
    except TilesError as e:
        raise HTTPException(status_code=502, detail=str(e))
    return _store_tile_image(result)


class ServiceRequest(EngineRequest):
    url: str = Field(..., max_length=2000)


@router.post("/ogc/layers")
@replies_with(answers.ServiceLayers)
def ogc_layers(req: ServiceRequest):
    """Livelli di un servizio WMS o WMTS. I modelli possono contenere la
    chiave dell'indirizzo: il webapp li tiene per sé."""
    try:
        return read_service(req.url)
    except TilesError as e:
        raise HTTPException(status_code=400, detail=str(e))


class TilesImportRequest(EngineRequest):
    relative_path: str
    zoom: int | None = Field(None, ge=0, le=MAX_ZOOM)


@router.post("/tiles/import")
@replies_with(answers.TileArchiveImage)
def import_tile_archive(req: TilesImportRequest):
    if not req.relative_path.startswith("imports/"):
        raise HTTPException(status_code=400, detail="Percorso non consentito")
    try:
        path = safe_storage_path(req.relative_path)
        result = import_archive(path, req.zoom)
    except (TilesError, ValueError, OSError) as e:
        raise HTTPException(status_code=400, detail=str(e))
    return _store_tile_image(result)


@router.post("/usage")
@replies_with(answers.CopernicusUsage)
def copernicus_usage():
    """Quota Copernicus usata da OrbitalEye nel mese (vedi quota.py)."""
    return quota.usage()


class CatalogRequest(EngineRequest):
    bbox: list[float] = Field(..., min_length=4, max_length=4)
    date_from: str
    date_to: str


@router.post("/catalog/sentinel2")
@replies_with(answers.Sentinel2Passes)
def catalog_s2(req: CatalogRequest):
    try:
        return search_sentinel2(req.bbox, req.date_from, req.date_to)
    except SentinelHubError as e:
        raise HTTPException(status_code=502, detail=str(e))


@router.post("/catalog/sentinel1")
@replies_with(answers.Sentinel1Passes)
def catalog_s1(req: CatalogRequest):
    try:
        return search_sentinel1(req.bbox, req.date_from, req.date_to)
    except SentinelHubError as e:
        raise HTTPException(status_code=502, detail=str(e))
