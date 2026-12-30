import logging
import threading
import time

import numpy as np
from fastapi import APIRouter, Depends, HTTPException
from pydantic import Field

from .. import answers
from ..config import settings
from ..contract import EngineRequest, one_of, replies_with
from ..core import clouds as cloudsmod
from ..core import detect as detectmod
from ..core import diff as diffmod
from ..core import embed as embedmod
from ..core import enhance as enhancemod
from ..core import hull as hullmod
from ..core import silhouette as silhouettemod
from ..core import index_change as indexmod
from ..core import spectral as spectralmod
from ..core import typeclass as typeclassmod
from ..core.registration import b_pixels, frac_homography, register_auto, register_images, register_with_points
from ..core.utils import load_image, load_image_with_mask, new_id, safe_storage_path, save_image, shared_bits
from ..deps import require_service_key

logger = logging.getLogger(__name__)

# Un confronto da 25 megapixel occupa circa 3 GB: più di due insieme possono
# esaurire la memoria del server. Chi arriva dopo aspetta, ma non quanto il
# webapp (240 s), che se ne andrebbe senza una spiegazione.
MAX_COMPARES = 2
COMPARE_WAIT_S = 90
_compare_slots = threading.BoundedSemaphore(MAX_COMPARES)

router = APIRouter(prefix="/analysis", tags=["analysis"], dependencies=[Depends(require_service_key)])


class EnhanceStep(EngineRequest):
    filter: str = Field(..., **one_of(*enhancemod.FILTER_REGISTRY))
    params: dict = Field(default_factory=dict)


class EnhanceRequest(EngineRequest):
    capture_path: str
    steps: list[EnhanceStep] = Field(default_factory=list)


def _enhanced(img, steps: list[EnhanceStep]):
    try:
        return enhancemod.apply_pipeline(img, [s.model_dump() for s in steps])
    except enhancemod.UnknownFilter as e:
        raise HTTPException(status_code=400, detail=str(e))


@router.post("/enhance")
@replies_with(answers.Enhanced)
def enhance(req: EnhanceRequest):
    try:
        src = safe_storage_path(req.capture_path)
    except ValueError:
        raise HTTPException(status_code=400, detail="Percorso non valido")
    if not src.is_file():
        raise HTTPException(status_code=404, detail="Immagine non trovata")

    result_img = _enhanced(load_image(src), req.steps)

    out_id = new_id()
    out_path = settings.processed_dir / f"{out_id}.png"
    save_image(result_img, out_path)

    return {"id": out_id, "relative_path": f"processed/{out_id}.png"}


class ControlPoint(EngineRequest):
    ax: float
    ay: float
    bx: float
    by: float


DIFF_METHODS = ("ssim", "absdiff", "robust")


class CompareRequest(EngineRequest):
    capture_a_path: str
    capture_b_path: str
    # Scala reale (metri/pixel per asse) della ripresa A: se presente, le
    # aree delle regioni cambiate vengono espresse anche in m², non solo in
    # pixel/percentuale.
    mpp_x: float | None = None
    mpp_y: float | None = None
    # Risoluzione effettiva delle due riprese, in metri (la maggiore fra pixel
    # e sensore): se differiscono si portano alla stessa nitidezza.
    res_a_m: float | None = Field(None, gt=0)
    res_b_m: float | None = Field(None, gt=0)
    # Coppia Rosso+NIR di una ripresa Sentinel-2, che porta anche le nuvole
    # (vedi clouds.py): quelle zone si escludono dal confronto.
    cloud_a_path: str | None = None
    cloud_b_path: str | None = None
    # Bande delle due riprese Sentinel-2 (Rosso+NIR e onde corte): se ci sono
    # in entrambe si misura anche che cosa è cambiato (vedi index_change.py).
    nir_a_path: str | None = None
    nir_b_path: str | None = None
    swir_a_path: str | None = None
    swir_b_path: str | None = None
    nir_a_gain: float | None = Field(None, gt=0)
    nir_b_gain: float | None = Field(None, gt=0)
    # Vero colore da cui vengono le bande, se la ripresa confrontata è una sua
    # copia con altri colori: il verde serve all'indice dell'acqua.
    green_a_path: str | None = None
    green_b_path: str | None = None
    # La ripresa A è la più recente delle due: prima e dopo vanno scambiati.
    a_is_later: bool = False
    align: bool = True
    diff_method: str = Field("ssim", **one_of(*DIFF_METHODS))
    # Scala del confronto robusto, in metri (vedi diff.compute_robust_diff).
    analysis_scale_m: float = Field(diffmod.ROBUST_SCALE_M, ge=0.5, le=20)
    threshold: int = 30
    use_otsu: bool = False
    morph_kernel: int = 3
    open_iterations: int = 1
    close_iterations: int = 2
    min_blob_area: int = 40
    overlay_alpha: float = 0.35
    enhance_a: list[EnhanceStep] = Field(default_factory=list)
    enhance_b: list[EnhanceStep] = Field(default_factory=list)
    # Punti di controllo per l'allineamento manuale (vedi register_with_points
    # in core/registration.py). Se presenti (>=3), hanno sempre la precedenza
    # su "align": l'analista ha già indicato lui stesso le corrispondenze,
    # niente motore automatico di mezzo.
    control_points: list[ControlPoint] = Field(default_factory=list)
    # Punti ricavati dalle coordinate geografiche delle due riprese (vedi
    # register_geo): allineamento dalle coordinate, rifinito con ECC.
    geo_points: list[ControlPoint] = Field(default_factory=list)
    geo_refine: bool = True
    # Zona a cui limitare il risultato: vertici in frazioni della ripresa A.
    zone: list[tuple[float, float]] | None = Field(None, min_length=3, max_length=500)


def _clear_mask(relative_path: str | None, shape: tuple, mpp: float | None):
    """Maschera del sereno alle dimensioni della ripresa, o None. Un file
    mancante o illeggibile non ferma il confronto: si fa senza maschera."""
    import cv2

    if not relative_path:
        return None
    try:
        path = safe_storage_path(relative_path)
        clear = cloudsmod.clear_mask(path, mpp) if path.is_file() else None
    except ValueError:
        return None
    if clear is not None and clear.shape[:2] != shape[:2]:
        clear = cv2.resize(clear, (shape[1], shape[0]), interpolation=cv2.INTER_NEAREST)
    return clear


def _band_file(relative_path: str | None):
    """Bande di una ripresa come immagine BGR, o None se il file non c'è."""
    if not relative_path:
        return None
    try:
        path = safe_storage_path(relative_path)
        return load_image(path) if path.is_file() else None
    except ValueError:
        return None


def _index_change(req: CompareRequest, reg_result, valid_mask: np.ndarray, path_a, path_b) -> dict:
    """Bruciato, vegetazione e acqua fra due riprese Sentinel-2. Usa i file
    originali, non quelli con i filtri di miglioramento, che falserebbero gli
    indici. Un problema qui non deve far perdere il confronto già fatto."""
    import cv2

    h, w = valid_mask.shape[:2]

    def onto_a(img, is_b: bool):
        if img is None:
            return None
        if is_b and reg_result is not None and reg_result.warp_like is not None:
            return reg_result.warp_like(img)
        return cv2.resize(img, (w, h), interpolation=cv2.INTER_NEAREST) if img.shape[:2] != (h, w) else img

    try:
        bands = {k: _band_file(getattr(req, k)) for k in ("nir_a_path", "nir_b_path", "swir_a_path", "swir_b_path")}
        if all(bands[f"nir_{s}_path"] is None for s in "ab") or not (
                (bands["nir_a_path"] is not None and bands["nir_b_path"] is not None)
                or (bands["swir_a_path"] is not None and bands["swir_b_path"] is not None)):
            return {"maps": {}, "stats": {}}
        sides = {}
        for side, path in (("a", path_a), ("b", path_b)):
            is_b = side == "b"
            sides[side] = {
                "tc": onto_a(green if (green := _band_file(getattr(req, f"green_{side}_path"))) is not None else load_image(path), is_b),
                "nir": onto_a(bands[f"nir_{side}_path"], is_b),
                "swir": onto_a(bands[f"swir_{side}_path"], is_b),
                "nir_gain": getattr(req, f"nir_{side}_gain") or spectralmod.LEGACY_NIR_GAIN,
            }
        before, after = (sides["b"], sides["a"]) if req.a_is_later else (sides["a"], sides["b"])
        out = indexmod.analyse(before, after, valid_mask, req.mpp_x * req.mpp_y if req.mpp_x and req.mpp_y else None)
        if out["stats"] and req.a_is_later:
            out["stats"]["reversed"] = True  # da B ad A: chi mostra i numeri deve dirlo
        return out
    except Exception:
        logger.exception("Variazione degli indici non calcolata")
        return {"maps": {}, "stats": {}}


@router.post("/compare")
@replies_with(answers.Compared)
def compare(req: CompareRequest):
    if not _compare_slots.acquire(timeout=COMPARE_WAIT_S):
        raise HTTPException(status_code=503, detail="Ci sono già altri confronti in corso: riprova fra un minuto.")
    try:
        return _compare(req)
    finally:
        _compare_slots.release()


def _compare(req: CompareRequest) -> dict:
    try:
        path_a = safe_storage_path(req.capture_a_path)
        path_b = safe_storage_path(req.capture_b_path)
    except ValueError:
        raise HTTPException(status_code=400, detail="Percorso non valido")
    if not path_a.is_file() or not path_b.is_file():
        raise HTTPException(status_code=404, detail="Una o entrambe le immagini non sono state trovate")

    if req.diff_method not in DIFF_METHODS:
        # Prima un valore sconosciuto ricadeva in silenzio su SSIM, mentre i
        # parametri restituiti riportavano il metodo richiesto.
        raise HTTPException(status_code=400, detail="Metodo di differenza non valido (ssim|absdiff|robust)")

    # Maschere dei pixel con dati reali (trasparenza/dataMask): le zone
    # senza dati non devono essere contate come cambiamento.
    bits = shared_bits(path_a, path_b)
    img_a, nodata_a = load_image_with_mask(path_a, bits)
    img_b, nodata_b = load_image_with_mask(path_b, bits)

    if req.enhance_a:
        img_a = _enhanced(img_a, req.enhance_a)
    if req.enhance_b:
        img_b = _enhanced(img_b, req.enhance_b)

    import cv2

    reg_method = "skipped"
    reg_confidence = None
    h, w = img_a.shape[:2]
    valid_mask = np.full((h, w), 255, dtype=np.uint8)

    if req.control_points and len(req.control_points) >= 3:
        try:
            reg_result = register_with_points(
                img_a, img_b, [(p.ax, p.ay, p.bx, p.by) for p in req.control_points]
            )
        except ValueError as e:
            raise HTTPException(status_code=400, detail=str(e))
        img_b_aligned = reg_result.aligned
        reg_method = reg_result.method
        reg_confidence = reg_result.confidence
        valid_mask = reg_result.valid_mask
    elif req.align and len(req.geo_points) >= 4:
        reg_result = register_auto(img_a, img_b, [(p.ax, p.ay, p.bx, p.by) for p in req.geo_points], req.geo_refine)
        img_b_aligned = reg_result.aligned
        reg_method = reg_result.method
        reg_confidence = reg_result.confidence
        valid_mask = reg_result.valid_mask
    elif req.align:
        reg_result = register_images(img_a, img_b)
        img_b_aligned = reg_result.aligned
        reg_method = reg_result.method
        reg_confidence = reg_result.confidence
        valid_mask = reg_result.valid_mask
    else:
        img_b_aligned = cv2.resize(img_b, (w, h)) if img_b.shape[:2] != (h, w) else img_b
        reg_result = None

    if nodata_a is not None:
        valid_mask = cv2.bitwise_and(valid_mask, nodata_a)
    if nodata_b is not None:
        if reg_result is not None and reg_result.warp_like is not None:
            warped_b = reg_result.warp_like(nodata_b)
        else:
            warped_b = cv2.resize(nodata_b, (w, h), interpolation=cv2.INTER_NEAREST) if nodata_b.shape[:2] != (h, w) else nodata_b
        valid_mask = cv2.bitwise_and(valid_mask, warped_b)

    # Nuvole (solo Sentinel-2): escluse come le zone senza dati, ma contate a
    # parte, perché chi legge il risultato sappia quanto non è stato confrontato.
    mpp_mean = (req.mpp_x + req.mpp_y) / 2 if req.mpp_x and req.mpp_y else None
    clear_a = _clear_mask(req.cloud_a_path, img_a.shape, mpp_mean)
    # Il margine è in metri: per B serve la sua scala, che l'allineamento conosce.
    clear_b = _clear_mask(req.cloud_b_path, img_b.shape, mpp_mean and mpp_mean * b_pixels(reg_result, img_a.shape, img_b.shape))
    cloud_ratio = None
    excluded = None
    if clear_a is not None or clear_b is not None:
        clear = np.full((h, w), 255, dtype=np.uint8)
        if clear_a is not None:
            clear = cv2.bitwise_and(clear, clear_a)
        if clear_b is not None:
            if reg_result is not None and reg_result.warp_like is not None:
                clear_b = reg_result.warp_like(clear_b)
            elif clear_b.shape[:2] != (h, w):
                clear_b = cv2.resize(clear_b, (w, h), interpolation=cv2.INTER_NEAREST)
            clear = cv2.bitwise_and(clear, clear_b)
        excluded = cv2.bitwise_and(valid_mask, cv2.bitwise_not(clear))
        before = cv2.countNonZero(valid_mask)
        cloud_ratio = round(cv2.countNonZero(excluded) / before, 4) if before else None
        valid_mask = cv2.bitwise_and(valid_mask, clear)
    if cv2.countNonZero(valid_mask) == 0:
        # Prima usciva "0% di area cambiata", come se nulla fosse successo.
        raise HTTPException(status_code=400, detail=(
            "Le nuvole coprono tutta l'area confrontabile: scegli un passaggio più sereno o disattiva l'esclusione delle nuvole."
            if cloud_ratio else "Nessuna zona con dati in entrambe le riprese: non c'è nulla da confrontare."))

    diff_map = diffmod.compute_diff(
        img_a, img_b_aligned, method=req.diff_method,
        mpp_x=req.mpp_x, mpp_y=req.mpp_y, scale_m=req.analysis_scale_m, valid_mask=valid_mask,
        res_a_m=req.res_a_m, res_b_m=req.res_b_m,
    )
    zone_line = None
    if req.zone:
        # Solo adesso: colori e nitidezza si uniformano meglio su tutta l'area comune.
        zone_line = np.array([[np.clip(x, -10, 11) * w, np.clip(y, -10, 11) * h] for x, y in req.zone]).round().astype(np.int32)
        valid_mask = cv2.bitwise_and(valid_mask, cv2.fillPoly(np.zeros((h, w), np.uint8), [zone_line], 255))
        if cv2.countNonZero(valid_mask) == 0:
            raise HTTPException(status_code=400, detail="La zona scelta è fuori dall'area confrontabile delle due riprese, o coperta dalle nuvole.")
        if excluded is not None:
            excluded = cv2.bitwise_and(excluded, cv2.fillPoly(np.zeros((h, w), np.uint8), [zone_line], 255))
            seen = cv2.countNonZero(excluded) + cv2.countNonZero(valid_mask)
            cloud_ratio = round(cv2.countNonZero(excluded) / seen, 4)
    threshold = diffmod.effective_threshold(diff_map, req.threshold, req.use_otsu, valid_mask, req.diff_method)
    mask = diffmod.apply_threshold(diff_map, threshold=threshold, valid_mask=valid_mask)
    mask = diffmod.clean_mask(
        mask,
        morph_kernel=req.morph_kernel,
        open_iterations=req.open_iterations,
        close_iterations=req.close_iterations,
        min_blob_area=req.min_blob_area,
    )
    mask = cv2.bitwise_and(mask, valid_mask)
    regions = diffmod.find_change_regions(mask, min_area=req.min_blob_area)
    overlay = diffmod.build_overlay(img_b_aligned, mask, regions, alpha=req.overlay_alpha, excluded=excluded)
    if zone_line is not None:
        cv2.polylines(overlay, [zone_line], True, (242, 255, 0), max(2, round(max(h, w) / 700)), cv2.LINE_AA)
    # Solo per la visualizzazione: le distanze di colore del confronto
    # robusto stanno quasi tutte sotto 85 e la mappa risultava quasi nera.
    heatmap = diffmod.build_heatmap(
        np.clip(diff_map.astype(np.float32) * 3, 0, 255).astype(np.uint8) if req.diff_method == "robust" else diff_map
    )
    # Vista contorni: i bordi netti (Canny) della ripresa "dopo" aiutano a
    # distinguere il profilo di strutture nuove da semplice rumore diffuso,
    # in modo complementare alla mappa di calore delle differenze.
    edges = enhancemod.edge_detect(img_b_aligned)
    stats = diffmod.compute_stats(mask, regions, valid_mask=valid_mask, mpp_x=req.mpp_x, mpp_y=req.mpp_y)
    stats["threshold_used"] = threshold
    # Chi chiama deve poter dire "le nuvole di questa ripresa non sono note".
    stats["cloud_known"] = {"a": clear_a is not None, "b": clear_b is not None}
    if cloud_ratio is not None:
        stats["cloud_excluded_ratio"] = cloud_ratio
    indices = _index_change(req, reg_result, valid_mask, path_a, path_b)
    if indices["stats"]:
        stats["indices"] = indices["stats"]

    result_id = new_id()
    result_dir = settings.results_dir / result_id
    result_dir.mkdir(parents=True, exist_ok=True)

    # img_a qui sotto include già i filtri di enhance_a (applicati sopra,
    # prima della registrazione/diff): senza salvarla, la vista "Originale A"
    # lato webapp puntava sempre alla ripresa grezza non filtrata, mentre
    # "Originale B" mostra aligned_b (che invece riflette enhance_b) — dando
    # l'impressione che l'enhancement pre-analisi agisca solo su una delle
    # due riprese, quando in realtà veniva già applicato a entrambe per il
    # calcolo (SSIM/absdiff), solo non era mai visibile lato A.
    save_image(img_a, result_dir / "enhanced_a.jpg", quality=92)
    save_image(img_b_aligned, result_dir / "aligned_b.jpg", quality=92)
    save_image(mask, result_dir / "mask.png")
    save_image(overlay, result_dir / "overlay.jpg", quality=92)
    save_image(heatmap, result_dir / "heatmap.jpg", quality=92)
    save_image(edges, result_dir / "edges.jpg", quality=92)
    for name, img in indices["maps"].items():
        save_image(img, result_dir / f"{name}.png")

    return {
        "result_id": result_id,
        "paths": {
            "enhanced_a": f"results/{result_id}/enhanced_a.jpg",
            "aligned_b": f"results/{result_id}/aligned_b.jpg",
            "mask": f"results/{result_id}/mask.png",
            "overlay": f"results/{result_id}/overlay.jpg",
            "heatmap": f"results/{result_id}/heatmap.jpg",
            "edges": f"results/{result_id}/edges.jpg",
            **{name: f"results/{result_id}/{name}.png" for name in indices["maps"]},
        },
        "registration": {
            "method": reg_method,
            "confidence": reg_confidence,
            # Trovato dalle sole immagini e incerto: chi lo mostra lo dica.
            "doubtful": reg_result is not None and reg_result.doubtful,
            # Per riportare nel sistema di A ciò che si trova in B (oggetti
            # rilevati, vedi ObjectChange.php) con lo stesso allineamento.
            "b_to_a": frac_homography(reg_result, w, h),
        },
        "params": req.model_dump(exclude={"enhance_a", "enhance_b"}),
        "stats": stats,
        "regions": [
            {
                "x": r.x, "y": r.y, "w": r.w, "h": r.h, "area": r.area, "cx": r.cx, "cy": r.cy,
                **(
                    {"area_m2": round(r.area * req.mpp_x * req.mpp_y, 2)}
                    if req.mpp_x and req.mpp_y else {}
                ),
            }
            for r in regions[:200]
        ],
    }


class RegisterManualRequest(EngineRequest):
    capture_a_path: str
    capture_b_path: str
    control_points: list[ControlPoint]


@router.post("/register_manual")
@replies_with(answers.RegisteredManually)
def register_manual(req: RegisterManualRequest):
    """Anteprima rapida dell'allineamento manuale a punti di controllo, senza
    eseguire un confronto completo: utile per giudicare la qualità dei punti
    indicati (tramite l'immagine allineata e un blend 50/50 con A, dove un
    disallineamento residuo si vede come "fantasma"/bordi doppi) prima di
    lanciare l'analisi vera e propria."""
    try:
        path_a = safe_storage_path(req.capture_a_path)
        path_b = safe_storage_path(req.capture_b_path)
    except ValueError:
        raise HTTPException(status_code=400, detail="Percorso non valido")
    if not path_a.is_file() or not path_b.is_file():
        raise HTTPException(status_code=404, detail="Una o entrambe le immagini non sono state trovate")
    if len(req.control_points) < 3:
        raise HTTPException(status_code=400, detail="Servono almeno 3 punti di controllo")

    import cv2

    img_a = load_image(path_a)
    img_b = load_image(path_b)
    points = [(p.ax, p.ay, p.bx, p.by) for p in req.control_points]

    try:
        reg_result = register_with_points(img_a, img_b, points)
    except ValueError as e:
        raise HTTPException(status_code=400, detail=str(e))

    blend = cv2.addWeighted(img_a, 0.5, reg_result.aligned, 0.5, 0)

    out_id = new_id()
    out_dir = settings.results_dir / out_id
    out_dir.mkdir(parents=True, exist_ok=True)
    save_image(reg_result.aligned, out_dir / "aligned_b.jpg", quality=92)
    save_image(blend, out_dir / "blend.jpg", quality=92)

    return {
        "result_id": out_id,
        "method": reg_result.method,
        "paths": {
            "aligned_b": f"results/{out_id}/aligned_b.jpg",
            "blend": f"results/{out_id}/blend.jpg",
        },
    }


# Indici sulla coppia Rosso+NIR e quelli sulla terna a onde corte.
NIR_MODES = ("ndvi", "ndwi", "false_color_ir")
SWIR_MODES = ("nbr", "ndmi", "swir", "fire")


class SpectralViewRequest(EngineRequest):
    true_color_path: str
    nir_red_path: str | None = None
    mode: str = Field("ndvi", **one_of(*NIR_MODES, *SWIR_MODES))
    # Terna a onde corte (B12, B11, B8A), per nbr, ndmi, swir e fire.
    swir_path: str | None = None
    # Metri per pixel della ripresa, per misurare i punti di fuoco.
    mpp: float | None = Field(None, gt=0)
    # Guadagno con cui è stata salvata la coppia Rosso+NIR (metadati della
    # ripresa). Assente per le riprese scaricate prima che diventasse 1.0.
    nir_gain: float | None = None


@router.post("/spectral_view")
@replies_with(answers.SpectralView)
def spectral_view(req: SpectralViewRequest):
    """Indici colorati e falsi colori di una ripresa Sentinel-2, dalle bande
    scaricate insieme al vero colore (vedi fetch_red_nir e fetch_swir in
    sentinelhub_client.py). Esri World Imagery e i caricamenti manuali hanno
    solo il visibile e non possono averli."""
    if req.mode not in NIR_MODES + SWIR_MODES:
        raise HTTPException(status_code=400, detail="Modalità non valida")
    import cv2

    needed = {"tc": req.true_color_path}
    if req.mode in NIR_MODES:
        needed["nir"] = req.nir_red_path
    else:
        needed["swir"] = req.swir_path
    images = {}
    masks = []
    for name, relative in needed.items():
        try:
            path = safe_storage_path(relative or "")
        except ValueError:
            raise HTTPException(status_code=400, detail="Percorso non valido")
        if not path.is_file():
            raise HTTPException(status_code=404, detail="Immagine non trovata (bande mancanti per questa ripresa)")
        images[name], mask = load_image_with_mask(path)
        if mask is not None:
            masks.append(mask)
    true_color_img = images["tc"]
    h, w = true_color_img.shape[:2]

    def fit(img):
        return cv2.resize(img, (w, h), interpolation=cv2.INTER_AREA) if img.shape[:2] != (h, w) else img

    nir_gain = req.nir_gain if req.nir_gain and req.nir_gain > 0 else spectralmod.LEGACY_NIR_GAIN
    extra = {}
    if req.mode in NIR_MODES:
        nir_red_img = fit(images["nir"])
        if req.mode == "false_color_ir":
            out = spectralmod.false_color_ir(nir_red_img, true_color_img, nir_gain)
        elif req.mode == "ndwi":
            out = spectralmod.colorize_ndwi(spectralmod.compute_ndwi(nir_red_img, true_color_img, nir_gain))
        else:
            out = spectralmod.colorize_ndvi(spectralmod.compute_ndvi(nir_red_img))
    else:
        swir_img = fit(images["swir"])
        if req.mode == "nbr":
            out = spectralmod.colorize_nbr(swir_img)
        elif req.mode == "ndmi":
            out = spectralmod.colorize_ndmi(swir_img)
        else:
            nir_red_img = _band_file(req.nir_red_path)
            out = spectralmod.swir_composite(swir_img, None if nir_red_img is None else fit(nir_red_img), true_color_img, nir_gain)
            if req.mode == "fire":
                native = 20.0 / req.mpp if req.mpp else 1.0
                hot = spectralmod.hot_targets(swir_img, native)
                out = spectralmod.paint_hot(out, hot, native)
                groups = spectralmod.hot_groups(hot, native)
                extra["fire"] = {
                    "pixels": int(hot.sum()),
                    "area_m2": round(int(hot.sum()) * req.mpp ** 2) if req.mpp else None,
                    "total_groups": len(groups),
                    "groups": groups[:30],
                }

    if masks:
        # Dove non ci sono dati l'indice sarebbe zero, cioè un colore come un altro.
        alpha = np.full((h, w), 255, np.uint8)
        for mask in masks:
            alpha = cv2.bitwise_and(alpha, cv2.resize(mask, (w, h), interpolation=cv2.INTER_NEAREST))
        out = np.dstack([cv2.bitwise_and(out, out, mask=alpha), alpha])

    out_id = new_id()
    out_path = settings.processed_dir / f"{out_id}.png"
    save_image(out, out_path)

    return {"relative_path": f"processed/{out_id}.png", **extra}


class DetectRequest(EngineRequest):
    capture_path: str
    # Metri/pixel della ripresa, se noti: servono all'ingrandimento
    # facoltativo per gli oggetti piccoli e alla passata per gli oggetti
    # grandi (vedi detect.py).
    mpp: float | None = Field(None, gt=0)
    # Scala per asse (le riprese in gradi l'hanno diversa sui due assi): con
    # queste, per gli aerei si misura anche la sagoma (vedi silhouette.py).
    mpp_x: float | None = Field(None, gt=0)
    mpp_y: float | None = Field(None, gt=0)
    confidence: float = Field(0.25, ge=0.05, le=0.95)
    small_objects: bool = False
    # Modello: "s" (veloce) o "m" (meno frammenti e doppioni, tre volte
    # più lento; vedi detect.py).
    model: str = Field("s", pattern="^(s|m)$")
    # Tempo a disposizione dell'intera richiesta, entro il timeout di chi
    # chiama: rilevamento, poi sagome e vettori con quello che resta.
    time_budget_s: float = Field(240, ge=30, le=1800)


@router.get("/detect/status")
def detect_status():
    return {
        "available": detectmod.available(),
        "models": {k: detectmod.available(k) for k in detectmod.MODELS},
        "embedding": embedmod.available(),
        "type_classifier": typeclassmod.available(),
        "classes": [c[1] for c in detectmod.CLASSES],
    }


@router.post("/detect")
@replies_with(answers.Detected)
def detect(req: DetectRequest):
    """Oggetti (aerei, elicotteri, navi, veicoli...) con riquadri orientati,
    in pixel dell'immagine originale. Vedi core/detect.py."""
    try:
        src = safe_storage_path(req.capture_path)
    except ValueError:
        raise HTTPException(status_code=400, detail="Percorso non valido")
    if not src.is_file():
        raise HTTPException(status_code=404, detail="Immagine non trovata")
    started = time.monotonic()
    img, mask = load_image_with_mask(src)
    if mask is not None:
        img = img.copy()
        img[mask == 0] = 114  # zone senza dati: grigio neutro, come il riempimento del modello
    try:
        mpp = req.mpp or ((req.mpp_x + req.mpp_y) / 2 if req.mpp_x and req.mpp_y else None)
        result = detectmod.detect(img, mpp, req.confidence, req.model, small_objects=req.small_objects)
    except (detectmod.DetectorUnavailable, detectmod.DetectorBusy) as e:
        raise HTTPException(status_code=503, detail=str(e))
    result["width"] = int(img.shape[1])
    result["height"] = int(img.shape[0])
    result["model"] = detectmod.MODELS[req.model].stem
    if req.mpp_x and req.mpp_y:
        # Apertura e lunghezza dalla sagoma, al posto dei lati del riquadro.
        # Un errore qui non deve far perdere il rilevamento.
        # Tempo rimasto dopo il rilevamento: metà alle sagome (tutto, se i
        # vettori non si calcolano), il resto ai vettori, ciascuno entro il
        # proprio tetto (TIME_BUDGET_S).
        def remaining():
            return max(0.0, req.time_budget_s - (time.monotonic() - started))

        # Lunghezza e larghezza delle navi dallo scafo (veloce: un quarto del
        # tempo rimasto al massimo).
        try:
            hulls = hullmod.analyze(img, result["detections"], req.mpp_x, req.mpp_y,
                                    budget_s=min(hullmod.TIME_BUDGET_S, remaining() / 4))
        except Exception as e:  # noqa: BLE001
            logger.warning("Misura degli scafi non riuscita: %s", e)
            hulls = {}
        for i, info in hulls.items():
            result["detections"][i]["hull"] = info

        try:
            sil = silhouettemod.analyze(img, result["detections"], req.mpp_x, req.mpp_y,
                                        budget_s=min(silhouettemod.TIME_BUDGET_S,
                                                     remaining() / 2 if embedmod.available() else remaining()))
        except Exception as e:  # noqa: BLE001
            logger.warning("Analisi delle sagome non riuscita: %s", e)
            sil = {"objects": {}, "shadow_m": None}
        for i, info in sil["objects"].items():
            result["detections"][i]["silhouette"] = info
        result["shadow_m"] = sil["shadow_m"]
        # Vettori per la libreria visiva (vedi embed.py), se il modello c'è.
        if embedmod.available():
            try:
                vecs = embedmod.embed_objects(img, result["detections"], sil["objects"], req.mpp_x, req.mpp_y,
                                              budget_s=min(embedmod.TIME_BUDGET_S, remaining()))
            except Exception as e:  # noqa: BLE001
                logger.warning("Vettori per la libreria visiva non calcolati: %s", e)
                vecs = {}
            for i, v in vecs.items():
                result["detections"][i]["embedding"] = v
            result["embedding_model"] = embedmod.MODEL_NAME if vecs else None
            # Tipi probabili secondo il classificatore MAR20 (vedi typeclass.py).
            try:
                guesses = typeclassmod.classify_objects(result["detections"], vecs)
            except Exception as e:  # noqa: BLE001
                logger.warning("Classificatore dei tipi non eseguito: %s", e)
                guesses = {}
            for i, g in guesses.items():
                result["detections"][i]["type_guess"] = g
            result["type_model"] = typeclassmod.MODEL_NAME if guesses else None
    return result
