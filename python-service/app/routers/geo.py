"""GeoTIFF: import di un raster georiferito ed export di una ripresa."""
from fastapi import APIRouter, Depends, HTTPException
from pydantic import Field

from .. import answers
from ..config import settings
from ..contract import EngineRequest, replies_with
from ..core.geotiff import GeoTiffError, read_geotiff, write_geotiff
from ..core.utils import new_id, safe_storage_path
from ..deps import require_service_key

router = APIRouter(prefix="/geo", tags=["geo"], dependencies=[Depends(require_service_key)])


class GeoTiffImportRequest(EngineRequest):
    relative_path: str
    bbox: list[float] | None = Field(None, min_length=4, max_length=4)
    epsg: int | None = Field(None, ge=1, le=999_999)
    bands: list[int] | None = Field(None, min_length=1, max_length=3)
    nir_band: int | None = Field(None, ge=1)


@router.post("/import")
@replies_with(answers.GeoTiffImported)
def import_geotiff(req: GeoTiffImportRequest):
    if not req.relative_path.startswith("imports/"):
        raise HTTPException(status_code=400, detail="Percorso non consentito")
    if req.bands and len(req.bands) == 2:
        raise HTTPException(status_code=400, detail="Le bande da usare sono una (grigio) o tre (rosso, verde, blu).")
    try:
        path = safe_storage_path(req.relative_path)
        result = read_geotiff(path, req.bbox, req.epsg, req.bands, req.nir_band)
    except (GeoTiffError, ValueError, OSError) as e:
        raise HTTPException(status_code=400, detail=str(e))
    file_id = new_id()
    relative = f"raw/{file_id}.{result.pop('ext')}"
    (settings.storage_root / relative).write_bytes(result.pop("bytes"))
    nir_bytes = result.pop("nir_bytes")
    nir_relative = None
    if nir_bytes:
        nir_relative = f"raw/{file_id}_nir.png"
        (settings.storage_root / nir_relative).write_bytes(nir_bytes)
    return {"relative_path": relative, "nir_relative_path": nir_relative, **result}


class GeoTiffExportRequest(EngineRequest):
    relative_path: str
    affine: list[float] = Field(..., min_length=6, max_length=6)
    tags: dict[str, str] = Field(default_factory=dict, max_length=20)


@router.post("/export")
@replies_with(answers.GeoTiffExported)
def export_geotiff(req: GeoTiffExportRequest):
    """Il file va in processed/ e lo elimina chi lo ha chiesto dopo averlo
    inviato; se non succede lo raccoglie la pulizia dei file orfani."""
    path = safe_storage_path(req.relative_path)
    if not path.is_file():
        raise HTTPException(status_code=404, detail="Immagine non trovata")
    relative = f"processed/{new_id()}.tif"
    output = settings.storage_root / relative
    try:
        result = write_geotiff(path, output, req.affine, req.tags)
    except Exception as e:
        output.unlink(missing_ok=True)
        if isinstance(e, GeoTiffError):
            raise HTTPException(status_code=400, detail=str(e))
        raise
    return {"relative_path": relative, **result}
