"""Fonti incrociate su un'area: passaggi dei satelliti, aerei con transponder,
punti di calore, navi dal radar; archivio storico e animazioni."""
import threading
import time
from datetime import date, datetime, timedelta, timezone
from typing import Annotated

import cv2
from fastapi import APIRouter, Depends, HTTPException
from pydantic import Field, field_validator

from .. import answers
from ..config import settings
from ..contract import EngineRequest, one_of, replies_with
from ..core import aircraft, animation, archive, hotspots, open_sources, orbits, radar_damage, ships
from ..core.sentinelhub_client import SentinelHubError
from ..core.utils import load_image_with_mask, new_id, safe_storage_path, save_image
from ..deps import require_service_key

# Quattro passaggi radar o sessanta fotogrammi occupano fino a un GB: uno alla volta.
_heavy = threading.Lock()

router = APIRouter(prefix="/sources", tags=["sources"], dependencies=[Depends(require_service_key)])


def _bbox(b: list) -> list:
    if not (-180 <= b[0] < b[2] <= 180 and -90 <= b[1] < b[3] <= 90):
        raise ValueError("Riquadro dell'area non valido")
    return b


def _date(v: str) -> str:
    return date.fromisoformat(v).isoformat()


class Area(EngineRequest):
    bbox: list[float] = Field(..., min_length=4, max_length=4)
    _check = field_validator("bbox")(lambda cls, b: _bbox(b))


class _Busy:
    """Un lavoro pesante per volta, con una risposta chiara invece di una coda."""

    def __enter__(self):
        if not _heavy.acquire(blocking=False):
            raise HTTPException(status_code=409, detail="Un'altra animazione o ricerca di navi è in corso: riprova quando è finita.")

    def __exit__(self, *_):
        _heavy.release()


class PassesRequest(EngineRequest):
    lon: float = Field(..., ge=-180, le=180)
    lat: float = Field(..., ge=-85, le=85)
    # Giorni da oggi: negativi per i passaggi già avvenuti.
    start_day: float = Field(0, ge=-7, le=7)
    days: float = Field(7, gt=0, le=orbits.MAX_DAYS)
    groups: list[Annotated[str, Field(**one_of(*orbits.GROUPS))]] = Field(default=["free"], min_length=1, max_length=3)

    @field_validator("groups")
    @classmethod
    def _groups(cls, v):
        if set(v) - set(orbits.GROUPS):
            raise ValueError("Gruppo di satelliti non valido")
        return v


@router.post("/passes")
@replies_with(answers.SatellitePasses)
def passes(req: PassesRequest):
    start = datetime.now(timezone.utc).replace(microsecond=0) + timedelta(days=req.start_day)
    return orbits.passes(req.lon, req.lat, start, req.days, req.groups)


@router.post("/aircraft")
@replies_with(answers.AircraftNow)
def aircraft_now(req: Area):
    try:
        return aircraft.nearby(req.bbox)
    except open_sources.SourceError as e:
        raise HTTPException(status_code=502, detail=str(e))


class HotspotsRequest(Area):
    days: int = Field(7, ge=1, le=7)
    date_from: str | None = None
    date_to: str | None = None
    key: str = Field("", max_length=80, pattern=r"^[A-Za-z0-9]*$")
    _dates = field_validator("date_from", "date_to")(lambda cls, v: None if v is None else _date(v))


@router.post("/hotspots")
@replies_with(answers.Hotspots)
def hotspots_in(req: HotspotsRequest):
    try:
        if req.date_from and req.date_to:
            if not req.key:
                raise HTTPException(status_code=400, detail="Per le date passate serve la chiave gratuita di NASA FIRMS.")
            return hotspots.history(req.bbox, req.date_from, req.date_to, req.key)
        return hotspots.recent(req.bbox, req.days)
    except open_sources.SourceError as e:
        raise HTTPException(status_code=502, detail=str(e))


class ShipsRequest(Area):
    width: int = Field(..., ge=64, le=ships.MAX_PIXELS)
    height: int = Field(..., ge=64, le=ships.MAX_PIXELS)
    px_m: float = Field(..., ge=5, le=30)
    py_m: float = Field(..., ge=5, le=30)
    when: str | None = Field(None, max_length=40)
    time_budget_s: float = Field(420, ge=30, le=1800)


def _ship_plan(req: ShipsRequest) -> dict:
    try:
        return ships.plan(req.bbox, req.width, req.height, req.when)
    except ships.ShipError as e:
        raise HTTPException(status_code=400, detail=str(e))
    except SentinelHubError as e:
        raise HTTPException(status_code=502, detail=str(e))


@router.post("/ships/plan")
@replies_with(answers.ShipPlan)
def ships_plan(req: ShipsRequest):
    """Passaggio e costo previsto: nessuna immagine scaricata."""
    return _ship_plan(req)


@router.post("/ships")
@replies_with(answers.Ships)
def ships_find(req: ShipsRequest):
    deadline = time.monotonic() + req.time_budget_s
    with _Busy():
        plan = _ship_plan(req)
        try:
            found = ships.run(req.bbox, plan, req.px_m, req.py_m,
                              lambda b, when, w, h: radar_damage._fetch(b, when, w, h, deadline, dark=True))
        except ships.ShipError as e:
            raise HTTPException(status_code=502, detail=str(e))
        result_id = new_id()
        save_image(ships.preview(found["power"], found["sea"]), settings.results_dir / result_id / "radar.png")
    return {"ships": found["ships"], "stats": found["stats"], "plan": {k: plan[k] for k in ("pass", "earlier", "units", "width", "height")},
            "paths": {"radar": f"results/{result_id}/radar.png"}}


class ArchiveRequest(Area):
    source: str = Field(..., **one_of(*archive.SOURCES))
    every: str = Field("year", pattern="^(year|month)$")
    date_from: str
    date_to: str
    months: list[int] = Field(default_factory=list, max_length=12)
    width: int = Field(..., ge=64, le=1920)
    height: int = Field(..., ge=64, le=1920)
    time_budget_s: float = Field(600, ge=30, le=1800)
    _dates = field_validator("date_from", "date_to")(lambda cls, v: _date(v))

    @field_validator("source")
    @classmethod
    def _source(cls, v):
        if v not in archive.SOURCES:
            raise ValueError("Archivio non valido")
        return v

    @field_validator("months")
    @classmethod
    def _months(cls, v):
        if any(not 1 <= m <= 12 for m in v):
            raise ValueError("Mese non valido")
        return v


@router.post("/archive")
@replies_with(answers.ArchiveFrames)
def archive_frames(req: ArchiveRequest):
    """Un'immagine per anno o per mese, salvata fra i file di lavoro."""
    with _Busy():
        try:
            got = archive.frames(req.source, req.bbox, req.every, req.date_from, req.date_to, req.width, req.height,
                                 req.months or None, deadline=time.monotonic() + req.time_budget_s)
        except archive.ArchiveError as e:
            raise HTTPException(status_code=502, detail=str(e))
        out = []
        for f in got["frames"]:
            path = settings.processed_dir / f"{new_id()}.png"
            save_image(f.pop("image"), path)
            out.append(f | {"path": f"processed/{path.name}"})
    return {"frames": out, "missing": got["missing"], "errors": got["errors"], "credit": got["credit"]}


class Frame(EngineRequest):
    path: str
    # Da frazioni dell'immagine a gradi (vedi Geo::affine nel webapp).
    affine: list[float] = Field(..., min_length=6, max_length=6)
    strip: str | None = None
    at: float | None = Field(None, ge=0, le=1)


class AnimationRequest(Area):
    width: int = Field(..., ge=64, le=animation.MAX_SIDE)
    height: int = Field(..., ge=64, le=animation.MAX_SIDE)
    frames: list[Frame] = Field(..., min_length=2, max_length=archive.MAX_FRAMES)
    seconds: float = Field(1.2, ge=0.2, le=5)
    fade: bool = True
    steady: bool = True


def _stored(path: str):
    try:
        full = safe_storage_path(path)
    except ValueError:
        raise HTTPException(status_code=400, detail="Percorso non valido")
    if not full.is_file():
        raise HTTPException(status_code=404, detail="Una delle immagini dell'animazione non c'è più.")
    return full


@router.post("/animation")
@replies_with(answers.Animation)
def make_animation(req: AnimationRequest):
    # Lati pari: li vuole il formato del video.
    w, h = req.width // 2 * 2, req.height // 2 * 2
    with _Busy():
        images, masks, strips = [], [], []
        for f in req.frames:
            img, alpha = load_image_with_mask(_stored(f.path))
            if alpha is not None:
                img = cv2.merge([*cv2.split(img[:, :, :3]), alpha])
            image, mask = animation.to_grid(img, f.affine, req.bbox, w, h)
            images.append(image)
            masks.append(mask)
            strips.append(cv2.imread(str(_stored(f.strip)), cv2.IMREAD_UNCHANGED) if f.strip else None)
        if not all(m.any() for m in masks):
            raise HTTPException(status_code=400, detail="Una delle riprese non copre l'area scelta.")
        steadied = animation.steady(images, masks, len(images) - 1) if req.steady else []
        done = animation.compose(images, masks, strips, [f.at for f in req.frames])
        del images, masks
        folder = settings.results_dir / new_id()
        folder.mkdir(parents=True, exist_ok=True)
        paths = {}
        try:
            animation.gif(done, req.seconds, folder / "animazione.gif")
            paths["gif"] = f"results/{folder.name}/animazione.gif"
            if animation.shutil.which("ffmpeg"):
                animation.video(done, req.seconds, folder / "animazione.mp4", req.fade)
                paths["mp4"] = f"results/{folder.name}/animazione.mp4"
            save_image(done[-1], folder / "copertina.jpg", 88)
        except (animation.AnimationError, OSError, IOError) as e:
            for p in folder.glob("*"):
                p.unlink()
            folder.rmdir()
            raise HTTPException(status_code=500, detail=f"Animazione non riuscita: {e}")
        paths["cover"] = f"results/{folder.name}/copertina.jpg"
    return {"paths": paths, "width": w, "height": h, "steadied": steadied,
            "bytes": {k: (settings.storage_root / p).stat().st_size for k, p in paths.items()}}
