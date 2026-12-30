"""Sorveglianza di un'area con i Sentinel: serie temporali e danni dal radar."""
import threading
import time
from typing import Annotated

from fastapi import APIRouter, Depends, HTTPException
from pydantic import Field, field_validator

from .. import answers
from ..config import settings
from ..contract import EngineRequest, one_of, replies_with
from ..core import radar_damage, timeseries
from ..core.sentinelhub_client import SentinelHubError
from ..core.utils import new_id
from ..deps import require_service_key

# Un anno di immagini radar occupa fino a due GB: una mappa alla volta.
_damage_lock = threading.Lock()

router = APIRouter(prefix="/monitor", tags=["monitor"], dependencies=[Depends(require_service_key)])


class SeriesRequest(EngineRequest):
    # Vertici [lon, lat] dell'area: un rettangolo o una zona dello studio.
    ring: list[list[float]] = Field(..., min_length=3, max_length=500)
    date_from: str
    date_to: str
    sensors: list[Annotated[str, Field(**one_of("s1", "s2"))]] = Field(default=["s2"], min_length=1, max_length=2)
    # Quanto aspetta chi chiama: oltre, le richieste a Copernicus sarebbero sprecate.
    time_budget_s: float = Field(360, ge=30, le=3600)

    @field_validator("ring")
    @classmethod
    def _valid_ring(cls, ring):
        for p in ring:
            if len(p) != 2 or not (-180 <= p[0] <= 180 and -90 <= p[1] <= 90):
                raise ValueError("Vertici dell'area non validi")
        x0, y0, x1, y1 = timeseries.ring_bbox(ring)
        if x1 <= x0 or y1 <= y0:
            raise ValueError("L'area non ha superficie")
        return ring

    @field_validator("sensors")
    @classmethod
    def _valid_sensors(cls, sensors):
        if set(sensors) - {"s1", "s2"}:
            raise ValueError("Sensore non valido")
        return sensors


@router.post("/series/estimate")
@replies_with(answers.SeriesEstimate)
def series_estimate(req: SeriesRequest):
    try:
        return timeseries.estimate(req.ring, req.date_from, req.date_to, req.sensors)
    except ValueError:
        raise HTTPException(status_code=400, detail="Date non valide (formato AAAA-MM-GG)")


@router.post("/series")
@replies_with(answers.Series)
def series(req: SeriesRequest):
    """Punti della serie nel periodo, per uno o entrambi i sensori."""
    out = {}
    deadline = time.monotonic() + req.time_budget_s
    try:
        if "s2" in req.sensors:
            out["s2"] = timeseries.sentinel2(req.ring, req.date_from, req.date_to, deadline=deadline)
        if "s1" in req.sensors:
            out["s1"] = timeseries.sentinel1(req.ring, req.date_from, req.date_to, deadline=deadline)
    except SentinelHubError as e:
        raise HTTPException(status_code=502, detail=str(e))
    return {"points": out}


class DamageRequest(EngineRequest):
    bbox: list[float] = Field(..., min_length=4, max_length=4)
    event: str
    width: int = Field(..., ge=16, le=1500)
    height: int = Field(..., ge=16, le=1500)
    px_m: float = Field(..., ge=2, le=50)
    py_m: float = Field(..., ge=2, le=50)
    pre_months: int = Field(radar_damage.PRE_MONTHS, ge=3, le=13)
    post_months: int = Field(radar_damage.POST_MONTHS, ge=1, le=6)
    built_mask: bool = True
    time_budget_s: float = Field(900, ge=60, le=3600)

    @field_validator("bbox")
    @classmethod
    def _valid_bbox(cls, b):
        if not (-180 <= b[0] < b[2] <= 180 and -90 <= b[1] < b[3] <= 90):
            raise ValueError("Riquadro dell'area non valido")
        return b


def _plan(req: DamageRequest) -> dict:
    try:
        return radar_damage.plan(req.bbox, req.event, req.width, req.height, req.pre_months, req.post_months)
    except radar_damage.DamageError as e:
        raise HTTPException(status_code=400, detail=str(e))
    except SentinelHubError as e:
        raise HTTPException(status_code=502, detail=str(e))


@router.post("/damage/plan")
@replies_with(answers.DamagePlan)
def damage_plan(req: DamageRequest):
    """Passaggi disponibili e costo previsto: nessuna immagine scaricata."""
    return _plan(req)


@router.post("/damage")
@replies_with(answers.DamageMap)
def damage(req: DamageRequest):
    deadline = time.monotonic() + req.time_budget_s
    if not _damage_lock.acquire(blocking=False):
        raise HTTPException(status_code=409, detail="Un'altra mappa dei danni è in calcolo: riprova quando è finita.")
    try:
        plan = _plan(req)
        result = radar_damage.run(req.bbox, plan, req.px_m, req.py_m, req.built_mask, deadline=deadline)
    except radar_damage.DamageError as e:
        raise HTTPException(status_code=400, detail=str(e))
    finally:
        _damage_lock.release()
    result_id = new_id()
    folder = settings.results_dir / result_id
    folder.mkdir(parents=True, exist_ok=True)
    radar_damage.write_levels(result["t"], result["control"], folder / "t.png")
    radar_damage.write_geotiff(result["t"], result["control"], req.bbox, folder / "t.tif")
    return {
        "paths": {"levels": f"results/{result_id}/t.png", "geotiff": f"results/{result_id}/t.tif"},
        "t_per_level": radar_damage.T_PER_LEVEL,
        "plan": {k: plan[k] for k in ("event", "pre_from", "post_to", "passes", "units", "width", "height")},
        "stats": result["stats"],
    }
