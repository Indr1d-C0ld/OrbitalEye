"""Che cosa risponde ogni operazione al webapp (vedi contract.py).

Un campo con ABSENT può mancare, ma se c'è ha il suo tipo; uno con "| None" c'è
sempre, e può essere vuoto. Le prove controllano le risposte vere contro questi
modelli e, dall'altra parte, il webapp ci confronta quelle finte che usa: un
campo rinominato qui fa fallire le une o le altre. In esercizio non si
controlla niente: una risposta imprevista arriva com'è.
"""
from typing import Any

from pydantic import BaseModel, ConfigDict, Field

ABSENT: Any = Field(default=None)
Point = tuple[float, float]
Box = tuple[float, float, float, float]


class EngineAnswer(BaseModel):
    model_config = ConfigDict(extra="forbid", strict=True)


# ---------- Immagini elaborate e confronti ----------

class Enhanced(EngineAnswer):
    id: str
    relative_path: str


class Registration(EngineAnswer):
    method: str
    confidence: float | None
    doubtful: bool
    b_to_a: list[list[float]] | None


class Region(EngineAnswer):
    x: int
    y: int
    w: int
    h: int
    area: int
    cx: float
    cy: float
    area_m2: float = ABSENT


class Extent(EngineAnswer):
    share: float
    area_m2: float = ABSENT


class SnowChange(EngineAnswer):
    share: float


class WaterChange(EngineAnswer):
    before: Extent
    after: Extent
    appeared: Extent
    receded: Extent


class VegetationChange(EngineAnswer):
    lost: Extent
    grown: Extent
    step: float
    mean_before: float
    mean_after: float


class BurnClass(Extent):
    key: str
    label: str
    color: str | None


class BurnChange(EngineAnswer):
    classes: list[BurnClass]
    burned: Extent


class IndexChanges(EngineAnswer):
    snow: SnowChange = ABSENT
    water: WaterChange = ABSENT
    vegetation: VegetationChange = ABSENT
    burn: BurnChange = ABSENT


class CloudKnown(EngineAnswer):
    a: bool
    b: bool


class ComparisonStats(EngineAnswer):
    changed_pixels: int
    total_pixels: int
    changed_ratio: float
    num_regions: int
    largest_region_area: float
    changed_area_m2: float = ABSENT
    largest_region_area_m2: float = ABSENT
    threshold_used: float
    cloud_known: CloudKnown
    cloud_excluded_ratio: float = ABSENT
    indices: IndexChanges = ABSENT


class ComparisonPaths(EngineAnswer):
    enhanced_a: str
    aligned_b: str
    mask: str
    overlay: str
    heatmap: str
    edges: str
    water_change: str = ABSENT
    vegetation_change: str = ABSENT
    burn_change: str = ABSENT


class Compared(EngineAnswer):
    result_id: str
    paths: ComparisonPaths
    registration: Registration
    # La richiesta, senza i filtri: i suoi campi sono già descritti lì.
    params: dict[str, Any]
    stats: ComparisonStats
    regions: list[Region]


class ManualPaths(EngineAnswer):
    aligned_b: str
    blend: str


class RegisteredManually(EngineAnswer):
    result_id: str
    method: str
    paths: ManualPaths


class FireGroup(EngineAnswer):
    fx: float
    fy: float
    pixels: int


class Fire(EngineAnswer):
    pixels: int
    area_m2: float | None
    total_groups: int
    groups: list[FireGroup]


class SpectralView(EngineAnswer):
    relative_path: str
    fire: Fire = ABSENT


# ---------- Oggetti ----------

class Hull(EngineAnswer):
    quality: str
    reason: str | None
    # Mancano se la nave non si è potuta misurare.
    outline: list[Point] = ABSENT
    length_m: float = ABSENT
    beam_m: float | None = None
    axis_deg: float = ABSENT
    attached: bool = ABSENT


class Silhouette(EngineAnswer):
    quality: str
    reason: str | None
    axis_deg: float = ABSENT
    span_m: float = ABSENT
    length_m: float = ABSENT
    symmetry: float = ABSENT
    fill: float = ABSENT
    outline: list[Point] = ABSENT


class TypeGuess(EngineAnswer):
    type: str
    p: float


class DetectedObject(EngineAnswer):
    model_config = ConfigDict(extra="forbid", strict=True, populate_by_name=True)

    class_: str = Field(alias="class")
    label: str
    confidence: float
    cx: float
    cy: float
    w: float
    h: float
    angle: float
    polygon: list[Point]
    hull: Hull = ABSENT
    silhouette: Silhouette = ABSENT
    embedding: list[str] = ABSENT
    type_guess: list[TypeGuess] = ABSENT


class Detected(EngineAnswer):
    detections: list[DetectedObject]
    upscale: float
    tiles: int
    large_objects: int
    width: int
    height: int
    model: str
    shadow_m: Point | None = None
    embedding_model: str | None = None
    type_model: str | None = None


# ---------- Riprese scaricate o importate ----------

class StoredImage(EngineAnswer):
    id: str
    filename: str
    relative_path: str
    fetched_at: str
    bbox: Box
    width: int
    height: int


class Sentinel2Image(StoredImage):
    source: str
    nir_relative_path: str | None
    nir_gain: float | None
    swir_relative_path: str | None
    swir_gain: float | None
    date_from: str | None
    date_to: str | None
    pass_datetime: str | None


class Sentinel1Image(StoredImage):
    source: str
    pass_datetime: str


class EsriImage(StoredImage):
    source: str


class WaybackImage(StoredImage):
    source: str
    release: int
    zoom: int


class TileImage(StoredImage):
    zoom: int
    requested_zoom: int | None
    tiles: int
    missing: int


class TileArchiveImage(StoredImage):
    zoom: int
    zooms: list[int]
    tiles: int
    missing: int
    format: str
    attribution: str | None


class LayerTime(EngineAnswer):
    default: str
    values: str


class ServiceLayer(EngineAnswer):
    name: str
    title: str
    template: str
    attribution: str
    time: LayerTime | None
    tile_px: int
    max_zoom: int | None
    abstract: str


class ServiceLayers(EngineAnswer):
    kind: str
    title: str
    fees: str
    constraints: str
    layers: list[ServiceLayer]
    total: int
    skipped: int


class CopernicusUsage(EngineAnswer):
    month: str
    units: float
    requests: int
    estimated: bool
    units_limit: float
    requests_limit: float
    # Il registro com'è sul disco, mese per mese.
    months: dict[str, Any]


class Sentinel2Pass(EngineAnswer):
    datetime: str
    date: str
    platform: str
    relative_orbit: int | None
    scene_cloud: float | None
    aoi_cloud: float | None
    aoi_coverage: float | None


class Sentinel2Passes(EngineAnswer):
    passes: list[Sentinel2Pass]
    stats_error: str | None


class Sentinel1Pass(EngineAnswer):
    datetime: str
    date: str
    platform: str
    orbit_state: str | None
    relative_orbit: int | None
    polarizations: list[str] | None


class Sentinel1Passes(EngineAnswer):
    passes: list[Sentinel1Pass]
    stats_error: str | None


class GeoTiffInfo(EngineAnswer):
    crs: str
    source_width: int
    source_height: int
    bands: int
    dtype: str
    used_bands: list[int]
    nir_band: int | None
    source_mpp: float
    cropped: bool
    acquisition_date: str | None
    file_date: str | None
    attribution: str
    offset_removed: float = ABSENT
    index_note: str = ABSENT
    nir_gain: float = ABSENT
    stretch: list[float] = ABSENT


class GeoTiffImported(EngineAnswer):
    relative_path: str
    nir_relative_path: str | None
    bbox: Box
    width: int
    height: int
    geotiff: GeoTiffInfo


class GeoTiffExported(EngineAnswer):
    relative_path: str
    width: int
    height: int
    bands: int


# ---------- Sorveglianza ----------

class SeriesEstimate(EngineAnswer):
    units: float
    days: int
    res_m: float
    width: int
    height: int


class SeriesPoint(EngineAnswer):
    date: str
    orbit: int
    valid: int
    values: dict[str, float]


class RadarSeriesPoint(SeriesPoint):
    datetime: str
    orbit_state: str | None


class SeriesPoints(EngineAnswer):
    s2: list[SeriesPoint] = ABSENT
    s1: list[RadarSeriesPoint] = ABSENT


class Series(EngineAnswer):
    points: SeriesPoints


class PlannedOrbit(EngineAnswer):
    relative_orbit: int
    orbit_state: str | None
    pre: list[str]
    post: list[str]
    control: int
    usable: bool


class DamagePlan(EngineAnswer):
    event: str
    pre_from: str
    post_to: str
    orbits: list[PlannedOrbit]
    passes: int
    units: float
    post_note: str | None
    width: int
    height: int
    min_pre: int
    min_post: int


class DamagePaths(EngineAnswer):
    levels: str
    geotiff: str


class DamagePlanUsed(EngineAnswer):
    event: str
    pre_from: str
    post_to: str
    passes: int
    units: float
    width: int
    height: int


class UsedOrbit(EngineAnswer):
    relative_orbit: int
    orbit_state: str | None
    pre: int
    post: int


class DamageSpot(EngineAnswer):
    center: Point
    peak: Point
    area_m2: float
    t_max: float
    polygon: list[Point]


class DamageThreshold(EngineAnswer):
    threshold: float
    precision: float
    recall: float
    area_m2: float
    share: float
    control_share: float | None
    spots: list[DamageSpot]


class DamageStats(EngineAnswer):
    built_m2: float
    area_m2: float
    t_median: float
    t_max: float
    masked: bool
    mask_note: str | None
    orbits: list[UsedOrbit]
    post_note: str | None
    failed_passes: int
    thresholds: list[DamageThreshold]
    suggested: float


class DamageMap(EngineAnswer):
    paths: DamagePaths
    t_per_level: float
    plan: DamagePlanUsed
    stats: DamageStats


# ---------- Fonti incrociate ----------

class SatellitePass(EngineAnswer):
    satellite: str
    norad: int
    family: str
    name: str
    group: str
    sensor: str
    gsd: float
    time: str
    tilt: float
    incidence: float
    azimuth: int
    ascending: bool
    side: str
    sun: float
    certainty: str
    element_age_days: float


class SatellitePasses(EngineAnswer):
    model_config = ConfigDict(extra="forbid", strict=True, populate_by_name=True)

    passes: list[SatellitePass]
    satellites: int
    errors: list[str]
    credit: str
    from_: str = Field(alias="from")
    to: str


class Aircraft(EngineAnswer):
    hex: str
    callsign: str | None
    registration: str | None
    type: str | None
    description: str | None
    operator: str | None
    military: bool
    on_ground: bool
    altitude_m: int | None
    speed_kmh: int | None
    track: int | None
    squawk: str | None
    lat: float
    lon: float
    seen_s: int


class AircraftNow(EngineAnswer):
    aircraft: list[Aircraft]
    in_zone: int
    zone_km: int
    age_s: int
    credit: str


class Hotspot(EngineAnswer):
    lat: float
    lon: float
    time: str
    satellite: str
    frp_mw: float
    confidence: str
    night: bool
    pixel_m: tuple[int, int]


class Hotspots(EngineAnswer):
    model_config = ConfigDict(extra="forbid", strict=True, populate_by_name=True)

    hotspots: list[Hotspot]
    errors: list[str]
    credit: str
    from_: str = Field(alias="from")
    to: str


class ShipPlan(EngineAnswer):
    model_config = ConfigDict(extra="forbid", strict=True, populate_by_name=True)

    pass_: Sentinel1Pass = Field(alias="pass")
    earlier: list[Sentinel1Pass]
    choices: list[Sentinel1Pass]
    width: int
    height: int
    units: float


class ShipPlanUsed(EngineAnswer):
    model_config = ConfigDict(extra="forbid", strict=True, populate_by_name=True)

    pass_: Sentinel1Pass = Field(alias="pass")
    earlier: list[Sentinel1Pass]
    units: float
    width: int
    height: int


class Ship(EngineAnswer):
    lon: float
    lat: float
    length_m: int
    width_m: int
    axis_deg: int | None
    contrast_db: float
    pixels: int
    vv_db: float
    vh_db: float
    looks: int
    seen_before: int
    fixed: bool
    near_shore: bool


class ShipStats(EngineAnswer):
    moving: int
    fixed: int
    compared: int
    unchecked: int
    sea_km2: float
    covered: float


class ShipPaths(EngineAnswer):
    radar: str


class Ships(EngineAnswer):
    ships: list[Ship]
    stats: ShipStats
    plan: ShipPlanUsed
    paths: ShipPaths


class ArchiveFrame(EngineAnswer):
    date: str
    platform: str
    label: str
    bad: float
    merged: list[str] | None
    path: str


class ArchiveFrames(EngineAnswer):
    frames: list[ArchiveFrame]
    missing: list[str]
    errors: list[str]
    credit: str


class AnimationPaths(EngineAnswer):
    gif: str
    mp4: str = ABSENT
    cover: str


class AnimationBytes(EngineAnswer):
    gif: int
    mp4: int = ABSENT
    cover: int


class Animation(EngineAnswer):
    paths: AnimationPaths
    width: int
    height: int
    steadied: list[bool]
    bytes: AnimationBytes
