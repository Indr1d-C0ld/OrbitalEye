"""Allineamento geometrico tra due riprese della stessa area.

Le immagini satellitari scaricate in momenti diversi raramente coincidono
pixel per pixel (leggero disallineamento del crop, angolo di ripresa,
risoluzione). Prima di calcolare qualunque differenza bisogna riallineare
la seconda immagine (B) sulla prima (A), altrimenti il "rumore da
disallineamento" genera falsi positivi massicci lungo tutti i bordi.

Strategia a due stadi:
  1. Allineamento grossolano via feature matching (ORB + RANSAC/homografia).
     Robusto a rotazioni, scala e traslazioni moderate.
  2. Rifinitura via ECC (Enhanced Correlation Coefficient) sub-pixel, che
     converge bene quando le immagini sono già quasi sovrapposte. È la stessa
     per ogni metodo (vedi `_refine`) e si tiene solo se migliora davvero.

Ogni metodo produce una sola omografia, da un pixel di B originale a un pixel
di A: B si ricampiona una volta, dalla sua piena risoluzione.

Se il feature matching fallisce (poche feature, area troppo uniforme come
mare/deserto, oppure fonti visivamente molto diverse tra loro come Esri
World Imagery vs Sentinel Hub), si degrada a un allineamento via ECC diretto
con moto affine (rotazione + scala + shear, non solo traslazione/rotazione)
o, in ultima istanza, nessun allineamento (identità) con un flag di warning.

Per rendere il matching più robusto tra fonti con bilanciamento colore e
contrasto molto diversi, sia ORB che ECC lavorano su versioni delle immagini
normalizzate con CLAHE (vedi `_clahe_normalize`) invece che sui grigi grezzi.
"""
from dataclasses import dataclass, field
from typing import Callable

import cv2
import numpy as np

from .utils import to_gray


@dataclass
class RegistrationResult:
    aligned: np.ndarray
    method: str
    success: bool
    valid_mask: np.ndarray  # 255 dove img_b_aligned copre dati reali, 0 nei bordi extrapolati dal warp
    # Omografia 3×3 da un pixel di B (originale) a un pixel di A, rifinitura compresa.
    warp_matrix: list = field(default_factory=list)
    shape_b: tuple = ()  # righe e colonne di B originale
    matched_features: int = 0
    confidence: float = 0.0
    # Applica a un'immagine a un canale (es. la maschera dei dati validi di
    # B) la STESSA trasformazione geometrica usata per allineare B su A, così
    # le zone senza dati di B finiscono esattamente dove finisce B.
    warp_like: Callable[[np.ndarray], np.ndarray] | None = None
    # Trovato dalle sole immagini, che però restano poco simili anche dopo:
    # può essere giusto, ma va guardato (vedi DOUBTFUL_CC).
    doubtful: bool = False


def _erode_valid_mask(mask: np.ndarray, margin: int = 4) -> np.ndarray:
    """Restringe la maschera di validità di qualche pixel: i pixel appena
    dentro il bordo warpato sono spesso interpolati/sfocati e non affidabili
    per il change detection, e senza questa erosione generano una cornice di
    falsi positivi lungo tutto il perimetro (il rumore da disallineamento
    residuo più insidioso da individuare)."""
    if margin <= 0:
        return mask
    kernel = cv2.getStructuringElement(cv2.MORPH_ELLIPSE, (margin * 2 + 1, margin * 2 + 1))
    return cv2.erode(mask, kernel, iterations=1)


def _clahe_normalize(gray: np.ndarray) -> np.ndarray:
    """Normalizza il contrasto locale prima del feature matching / ECC.

    Fonti diverse (es. Esri World Imagery vs Sentinel Hub) hanno bilanciamento
    colore, contrasto e curve di tono molto differenti anche sulla stessa
    identica area: senza questa normalizzazione ORB trova pochissime feature
    in comune tra le due fonti, l'omografia fallisce (o resta con pochi
    inlier) e si degrada al fallback ECC diretto che, con un moto solo
    euclideo, non recupera differenze di scala/inclinazione tra le due
    riprese — il risultato è l'allineamento "storto" percepito con coppie
    cross-fonte."""
    clahe = cv2.createCLAHE(clipLimit=2.5, tileGridSize=(8, 8))
    return clahe.apply(gray)


def _orb_homography(gray_a: np.ndarray, gray_b: np.ndarray, max_features: int = 4000):
    norm_a = _clahe_normalize(gray_a)
    norm_b = _clahe_normalize(gray_b)
    orb = cv2.ORB_create(nfeatures=max_features)
    kp_a, des_a = orb.detectAndCompute(norm_a, None)
    kp_b, des_b = orb.detectAndCompute(norm_b, None)

    if des_a is None or des_b is None or len(kp_a) < 8 or len(kp_b) < 8:
        return None, 0

    matcher = cv2.BFMatcher(cv2.NORM_HAMMING, crossCheck=False)
    matches = matcher.knnMatch(des_a, des_b, k=2)

    good = []
    for m_n in matches:
        if len(m_n) != 2:
            continue
        m, n = m_n
        if m.distance < 0.75 * n.distance:
            good.append(m)

    if len(good) < 10:
        return None, len(good)

    pts_a = np.float32([kp_a[m.queryIdx].pt for m in good]).reshape(-1, 1, 2)
    pts_b = np.float32([kp_b[m.trainIdx].pt for m in good]).reshape(-1, 1, 2)

    homography, mask = cv2.findHomography(pts_b, pts_a, cv2.RANSAC, 5.0)
    inliers = int(mask.sum()) if mask is not None else 0
    return homography, inliers


# Lato massimo delle immagini su cui lavora ECC: a piena risoluzione prendeva
# da solo il 90% del tempo di un confronto da 25 megapixel, per lo stesso
# spostamento a meno di mezzo pixel.
ECC_MAX_SIDE = 2000


def _scaling(size_from: tuple, size_to: tuple) -> np.ndarray:
    """Da un pixel di un'immagine a quello della stessa immagine con altre
    dimensioni (larghezza, altezza). Il pixel 0 ha il centro in 0,5."""
    sx, sy = size_to[0] / size_from[0], size_to[1] / size_from[1]
    return np.array([[sx, 0, (sx - 1) / 2], [0, sy, (sy - 1) / 2], [0, 0, 1]], np.float64)


def _ecc_refine(gray_a: np.ndarray, gray_b_warped: np.ndarray, warp_mode=cv2.MOTION_EUCLIDEAN,
                mask: np.ndarray | None = None):
    """Rifinisce l'allineamento massimizzando la correlazione (ECC) tra le due
    immagini, lavorando su versioni CLAHE-normalizzate: l'ECC confronta
    direttamente le intensità dei pixel, quindi differenze di bilanciamento
    colore/contrasto tra fonti diverse fanno fallire la convergenza molto più
    spesso che con il matching a feature locali (ORB). Con mask, la
    correlazione si calcola solo dove B ha dati reali (i bordi neri del warp
    la falserebbero). Ritorna la matrice 3×3 da un pixel di A a quello di B."""
    h, w = gray_a.shape[:2]
    k = min(1.0, ECC_MAX_SIDE / max(h, w))
    small = (max(1, round(w * k)), max(1, round(h * k)))
    if small != (w, h):
        gray_a, gray_b_warped = (cv2.resize(g, small, interpolation=cv2.INTER_AREA) for g in (gray_a, gray_b_warped))
        if mask is not None:
            mask = np.where(cv2.resize(mask, small, interpolation=cv2.INTER_AREA) == 255, 255, 0).astype(np.uint8)
    criteria = (cv2.TERM_CRITERIA_EPS | cv2.TERM_CRITERIA_COUNT, 200, 1e-6)
    try:
        cc, found = cv2.findTransformECC(
            _clahe_normalize(gray_a), _clahe_normalize(gray_b_warped), np.eye(2, 3, dtype=np.float32), warp_mode, criteria, mask, 5
        )
    except cv2.error:
        return np.eye(3), False, 0.0
    shrink = _scaling((w, h), small)
    return np.linalg.inv(shrink) @ np.vstack([found, [0, 0, 1]]) @ shrink, True, float(cc)


# Correlazione ECC minima perché l'allineamento di ripiego sia considerato
# riuscito. ECC "converge" quasi sempre, anche fra immagini senza alcuna
# relazione: su due texture scorrelate trovava una deformazione del 10% con
# correlazione 0.17 e la dichiarava riuscita, per poi calcolare il
# cambiamento su un allineamento privo di senso. Coppie davvero sovrapponibili
# stanno ben oltre 0.9.
ECC_MIN_CORRELATION = 0.5

# Quota minima dell'immagine che deve restare coperta da dati reali dopo il
# warp: sotto questa soglia la trasformazione è degenerata (punti allineati,
# omografia che collassa l'immagine) e il confronto non avrebbe senso.
MIN_VALID_COVERAGE = 0.2


def _apply(matrix: np.ndarray, x, y) -> tuple:
    px, py, d = (matrix[i, 0] * x + matrix[i, 1] * y + matrix[i, 2] for i in range(3))
    return px / d, py / d


def _jacobian(matrix: np.ndarray, x: float, y: float) -> np.ndarray:
    """Deformazione locale dell'omografia in un punto."""
    u, v = _apply(matrix, x, y)
    d = matrix[2, 0] * x + matrix[2, 1] * y + matrix[2, 2]
    return (matrix[:2, :2] - np.outer((u, v), matrix[2, :2])) / d


def _warp(img: np.ndarray, matrix: np.ndarray, w: int, h: int) -> np.ndarray:
    """L'immagine sulla griglia di A, in un solo ricampionamento. Se è più
    fitta di A prima si riduce mediando: l'interpolazione salterebbe pixel."""
    size = img.shape[1], img.shape[0]
    try:
        j = _jacobian(np.linalg.inv(matrix), (w - 1) / 2, (h - 1) / 2)  # pixel dell'immagine per pixel di A
        dense = np.hypot(j[:, 0], j[:, 1])
    except np.linalg.LinAlgError:
        dense = np.ones(2)
    small = tuple(max(1, round(n / f)) if np.isfinite(f) and f > 1.05 else n for n, f in zip(size, dense))
    if small != size:
        img = cv2.resize(img, small, interpolation=cv2.INTER_AREA)
        matrix = matrix @ _scaling(small, size)
    return cv2.warpPerspective(img, matrix, (w, h), flags=cv2.INTER_LINEAR, borderMode=cv2.BORDER_CONSTANT, borderValue=0)


def _warp_like(ch: np.ndarray, matrix: np.ndarray, shape_b: tuple, w: int, h: int) -> np.ndarray:
    """Una maschera o le bande di B, anche con altre dimensioni, dove finisce B."""
    size = ch.shape[1], ch.shape[0]
    return cv2.warpPerspective(ch, matrix @ _scaling(size, (shape_b[1], shape_b[0])), (w, h), flags=cv2.INTER_NEAREST,
                               borderMode=cv2.BORDER_CONSTANT, borderValue=0)


def _place(img_b: np.ndarray, matrix: np.ndarray, w: int, h: int) -> tuple[np.ndarray, np.ndarray]:
    """B sulla griglia di A e la maschera di dove ha dati."""
    full = np.full(img_b.shape[:2], 255, np.uint8)
    return _warp(img_b, matrix, w, h), _warp_like(full, matrix, img_b.shape, w, h)


def _coverage(valid_mask: np.ndarray) -> float:
    return float(np.count_nonzero(valid_mask)) / float(valid_mask.size or 1)


def _masked_cc(gray_a: np.ndarray, gray_b: np.ndarray, mask: np.ndarray) -> float:
    """Correlazione (ECC) fra le due immagini dove B ha dati reali."""
    try:
        return float(cv2.computeECC(_clahe_normalize(gray_a), _clahe_normalize(gray_b), mask))
    except cv2.error:
        return 0.0


# Spostamento massimo (frazione della diagonale) che la rifinitura ECC può
# aggiungere, misurato sui quattro angoli: chi la chiama ha già allineato a
# meno di pochi pixel, e una correzione più grande vuol dire che ECC ha
# agganciato altro. Per i punti dell'analista basta la metà.
REFINE_MAX_SHIFT = 0.02
MANUAL_MAX_SHIFT = 0.01
# Di quanto deve crescere la correlazione perché la rifinitura valga: il solo
# ricampionamento, che sfoca il rumore, la alza già di quasi altrettanto.
REFINE_MIN_GAIN = 0.01


def _corner_shift(matrix: np.ndarray, w: int, h: int) -> float:
    """Quanto si sposta, al massimo, un angolo dell'immagine (frazione della diagonale)."""
    x, y = np.array([0, w - 1, w - 1, 0], float), np.array([0, 0, h - 1, h - 1], float)
    u, v = _apply(matrix, x, y)
    return float(np.hypot(u - x, v - y).max() / np.hypot(w, h))


def _refine(gray_a: np.ndarray, img_b: np.ndarray, matrix: np.ndarray, max_shift: float = REFINE_MAX_SHIFT,
            min_cc: float = 0.0, enabled: bool = True) -> tuple:
    """B sulla griglia di A con la rifinitura ECC, uguale per tutti i metodi:
    si guarda solo dove B ha dati, e si tiene solo se resta entro max_shift, fa
    crescere la correlazione e la porta ad almeno min_cc.
    Ritorna (matrice, B allineata, maschera, correlazione, rifinita)."""
    h, w = gray_a.shape[:2]
    aligned, valid = _place(img_b, matrix, w, h)
    if _coverage(valid) < MIN_VALID_COVERAGE:
        return matrix, aligned, valid, 0.0, False
    cc = _masked_cc(gray_a, to_gray(aligned), valid)
    if enabled:
        m, ok, _ = _ecc_refine(gray_a, to_gray(aligned), mask=valid)
        if ok and _corner_shift(m, w, h) <= max_shift:
            better = np.linalg.inv(m) @ matrix
            aligned2, valid2 = _place(img_b, better, w, h)
            # La correlazione restituita da findTransformECC è misurata sulle
            # immagini sfocate (gaussFiltSize), sistematicamente più alta: il
            # confronto si rifà con la stessa misura.
            cc2 = _masked_cc(gray_a, to_gray(aligned2), valid2)
            if cc2 > cc + REFINE_MIN_GAIN and cc2 >= min_cc:
                return better, aligned2, valid2, cc2, True
    return matrix, aligned, valid, cc, False


def _result(img_b: np.ndarray, matrix: np.ndarray, aligned: np.ndarray, valid_mask: np.ndarray, method: str,
            matched: int, confidence: float, **more) -> RegistrationResult:
    h, w = aligned.shape[:2]
    shape_b = img_b.shape[:2]
    return RegistrationResult(
        aligned=aligned, method=method, success=True, valid_mask=_erode_valid_mask(valid_mask),
        warp_matrix=(matrix / matrix[2, 2]).tolist(), shape_b=shape_b, matched_features=matched,
        confidence=confidence, warp_like=lambda ch: _warp_like(ch, matrix, shape_b, w, h), **more)


# Un'omografia fra due riprese dall'alto è quasi una similitudine: pixel poco
# stirati (le riprese più vecchie arrivano a 1,8) e la stessa scala su tutta
# l'immagine. Da pochi abbinamenti sbagliati ne esce invece una qualunque.
# Tarati su 300 coppie di ortofoto di anni diversi: in quelle allineate la
# scala varia al massimo di 1,13 volte; dei 10 errori oltre i 50 pixel, 9
# stanno sopra 1,15 o sotto 0,3 di correlazione. Quelli di 20-50 pixel si
# riconoscono solo in parte: resta la confidenza bassa.
MAX_STRETCH = 2.2
MAX_SCALE_SPREAD = 1.6
DOUBTFUL_SPREAD = 1.15
# Correlazione dopo l'allineamento dalle immagini: sotto la prima è come fra
# due posti diversi, sotto la seconda l'allineamento è dubbio.
MIN_FEATURE_CC = 0.1
DOUBTFUL_CC = 0.3
# Con tanti abbinamenti d'accordo la prospettiva è vera (riprese oblique).
TRUSTED_INLIERS = 100


def _shape_of(matrix: np.ndarray, shape_b: tuple, w: int, h: int) -> tuple[float, float]:
    """Quanto l'omografia stira i pixel e quanto varia la scala da un punto
    all'altro dell'area comune (1 = per niente); infinito se la specchia."""
    try:
        inverse = np.linalg.inv(matrix)
    except np.linalg.LinAlgError:
        return np.inf, np.inf
    stretch, scales = 1.0, []
    for y in np.linspace(0, h - 1, 5):
        for x in np.linspace(0, w - 1, 5):
            bx, by = _apply(inverse, x, y)
            if not (0 <= bx < shape_b[1] and 0 <= by < shape_b[0]):
                continue
            j = _jacobian(inverse, x, y)
            if not np.linalg.det(j) > 0:
                return np.inf, np.inf
            big, small = np.linalg.svd(j, compute_uv=False)
            stretch = max(stretch, big / small)
            scales.append(np.sqrt(big * small))
    return (float(stretch), float(max(scales) / min(scales))) if scales else (np.inf, np.inf)


def register_images(img_a: np.ndarray, img_b: np.ndarray) -> RegistrationResult:
    """Allinea img_b su img_a. Ritorna img_b riallineata alla shape di img_a
    insieme a una maschera di validità che marca i bordi privi di dati reali
    (introdotti dal warp) da escludere dal change detection.
    """
    h, w = img_a.shape[:2]
    gray_a = to_gray(img_a)
    # Le corrispondenze si cercano su B portata alle dimensioni di A; il
    # risultato si riporta a B originale, da cui si ricampiona.
    stretch = _scaling((img_b.shape[1], img_b.shape[0]), (w, h))
    stretched = img_b
    if img_b.shape[:2] != (h, w):
        stretched = cv2.resize(img_b, (w, h), interpolation=cv2.INTER_AREA)
    gray_b = to_gray(stretched)

    homography, inliers = _orb_homography(gray_a, gray_b)
    if homography is not None and inliers >= 10:
        stretched_by, spread = _shape_of(homography @ stretch, img_b.shape, w, h)
        trusted = inliers >= TRUSTED_INLIERS and np.isfinite(spread)
        if trusted or (stretched_by <= MAX_STRETCH and spread <= MAX_SCALE_SPREAD):
            matrix, aligned, valid_mask, cc, refined = _refine(gray_a, img_b, homography @ stretch)
            if cc >= MIN_FEATURE_CC:
                doubtful = cc < DOUBTFUL_CC or (spread > DOUBTFUL_SPREAD and not trusted)
                confidence = min(1.0, inliers / 200.0)
                return _result(img_b, matrix, aligned, valid_mask, "orb+ecc" if refined else "orb", inliers,
                               round(min(confidence, cc, DOUBTFUL_CC), 3) if doubtful else confidence, doubtful=doubtful)

    # Fallback: nessuna omografia ORB affidabile (tipico quando le due fonti
    # hanno stile visivo molto diverso, es. Esri World Imagery vs Sentinel
    # Hub, e il feature matching non trova abbastanza corrispondenze). Si usa
    # un moto affine (rotazione + scala + shear + traslazione, 6 gradi di
    # libertà) invece che euclideo (solo rotazione + traslazione): l'euclideo
    # da solo non può correggere differenze di scala/inclinazione tra
    # riprese della stessa area provenienti da fonti diverse, ed è la causa
    # più probabile dell'allineamento "storto" osservato in questi casi.
    m, ecc_ok, cc = _ecc_refine(gray_a, gray_b, warp_mode=cv2.MOTION_AFFINE)
    if ecc_ok and cc >= ECC_MIN_CORRELATION and abs(np.linalg.det(m)) > 1e-9:
        matrix = np.linalg.inv(m) @ stretch
        aligned, valid_mask = _place(img_b, matrix, w, h)
        if _coverage(valid_mask) >= MIN_VALID_COVERAGE:
            # La correlazione raggiunta è una misura reale della bontà
            # dell'allineamento (prima era un 0.4 fisso).
            return _result(img_b, matrix, aligned, valid_mask, "ecc-affine", inliers, round(max(0.0, min(1.0, cc)), 3))

    return RegistrationResult(
        warp_like=lambda ch: _warp_like(ch, stretch, img_b.shape, w, h),
        aligned=stretched,
        method="none",
        success=False,
        valid_mask=np.full((h, w), 255, dtype=np.uint8),
        warp_matrix=stretch.tolist(),
        shape_b=img_b.shape[:2],
        matched_features=inliers,
        confidence=0.0,
    )


def register_with_points(
    img_a: np.ndarray, img_b: np.ndarray, points: list[tuple[float, float, float, float]]
) -> RegistrationResult:
    """Allinea img_b su img_a usando punti di controllo indicati manualmente
    dall'analista, invece del feature matching automatico.

    Fallback assistito per i casi in cui il motore automatico (ORB+ECC, vedi
    `register_images`) non trova corrispondenze affidabili — tipicamente tra
    fonti con stile visivo molto diverso (es. Esri World Imagery vs Sentinel
    Hub) o in aree con poca texture. Qui è l'analista a indicare direttamente
    coppie di punti che rappresentano lo stesso luogo reale nelle due
    immagini. I punti restano il riferimento: la rifinitura corregge solo
    l'imprecisione del clic (MANUAL_MAX_SHIFT), e solo se dopo le due immagini
    si somigliano davvero (ECC_MIN_CORRELATION). Fra fonti che non si
    somigliano, il caso per cui i punti si indicano, non cambia nulla.

    points: lista di (ax, ay, bx, by) in pixel dell'immagine ORIGINALE (piena
    risoluzione, non ridimensionata) di A e B rispettivamente. Servono almeno
    3 punti: con esattamente 3 si stima un moto affine (rotazione + scala +
    shear), con 4 o più un'omografia (proiettiva, con RANSAC se >4 per
    tollerare qualche punto impreciso).
    """
    if len(points) < 3:
        raise ValueError("Servono almeno 3 punti di controllo per l'allineamento manuale.")

    h, w = img_a.shape[:2]
    # I punti contano dal bordo dell'immagine, le matrici dal centro del primo pixel.
    pts_a = np.float32([[p[0], p[1]] for p in points]) - 0.5
    pts_b = np.float32([[p[2], p[3]] for p in points]) - 0.5

    # Punti coincidenti o allineati lungo una retta non determinano una
    # trasformazione: getAffineTransform restituisce una matrice nulla (tutta
    # l'immagine B diventa il colore di un solo pixel) e findHomography senza
    # RANSAC una trasformazione che collassa l'immagine — in entrambi i casi
    # prima si dichiarava "successo, confidenza 1.0" e il confronto riportava
    # cambiamenti enormi anche fra due immagini identiche.
    for label, pts, diag in (("A", pts_a, float(np.hypot(w, h))), ("B", pts_b, float(np.hypot(*img_b.shape[:2])))):
        centered = pts - pts.mean(axis=0)
        singular = np.linalg.svd(centered, compute_uv=False)
        # Il secondo valore singolare, diviso per √n, è lo scarto quadratico
        # medio dei punti dalla retta che meglio li approssima: sotto lo 0,5%
        # della diagonale dell'immagine (≈7 px su 1024²) sono di fatto
        # allineati e la trasformazione non è determinata.
        if len(singular) < 2 or singular[1] / np.sqrt(len(points)) < 0.005 * diag:
            raise ValueError(
                f"I punti di controllo su {label} sono troppo vicini tra loro o allineati "
                "lungo una linea: sceglili ben distribuiti sull'immagine (per esempio "
                "vicino ai quattro angoli)."
            )

    if len(points) == 3:
        matrix = np.vstack([cv2.getAffineTransform(pts_b, pts_a), [0, 0, 1]])
        method = "manual-affine"
    else:
        ransac_method = cv2.RANSAC if len(points) > 4 else 0
        matrix, _inlier_mask = cv2.findHomography(pts_b, pts_a, ransac_method, 5.0)
        if matrix is None:
            raise ValueError(
                "Impossibile calcolare una trasformazione valida da questi punti "
                "(probabilmente troppo vicini o allineati tra loro: sceglili più "
                "distribuiti sull'immagine)."
            )
        method = "manual-homography"

    matrix, aligned, valid_mask, _cc, _refined = _refine(
        to_gray(img_a), img_b, matrix, MANUAL_MAX_SHIFT, min_cc=ECC_MIN_CORRELATION)
    if _coverage(valid_mask) < MIN_VALID_COVERAGE:
        raise ValueError(
            "La trasformazione ricavata da questi punti fa uscire quasi tutta la ripresa B "
            "dall'area di A: controlla che ogni coppia indichi davvero lo stesso punto nelle due immagini."
        )
    return _result(img_b, matrix, aligned, valid_mask, method, len(points), 1.0)


def register_auto(
    img_a: np.ndarray, img_b: np.ndarray, points: list[tuple[float, float, float, float]], refine: bool = True
) -> RegistrationResult:
    """Allineamento automatico: dalle coordinate (register_geo) se possibile,
    con le immagini (register_images) come riserva.

    Le coordinate salvate non sono sempre giuste — riprese Esri scaricate
    prima della correzione dell'aspect ratio hanno bbox sbagliate anche di
    un fattore 2 —: se dopo l'allineamento geografico le immagini restano
    poco correlate si prova anche quello dalle immagini e si tiene il
    migliore, misurato allo stesso modo (correlazione dove B ha dati). Se
    le coordinate non bastano (sovrapposizione minima, punti in fila) si
    usano direttamente le immagini, invece di fallire.
    """
    try:
        geo = register_geo(img_a, img_b, points, refine)
    except ValueError:
        return register_images(img_a, img_b)
    if geo.confidence >= ECC_MIN_CORRELATION:
        return geo
    feat = register_images(img_a, img_b)
    if not feat.success or feat.doubtful:  # nel dubbio valgono le coordinate
        return geo
    feat_cc = _masked_cc(to_gray(img_a), to_gray(feat.aligned), feat.valid_mask)
    if feat_cc > geo.confidence + 0.05:
        # Stessa misura per entrambi i metodi anche nel risultato salvato.
        feat.confidence = round(max(0.0, min(1.0, feat_cc)), 3)
        return feat
    return geo


def register_geo(
    img_a: np.ndarray, img_b: np.ndarray, points: list[tuple[float, float, float, float]], refine: bool = True
) -> RegistrationResult:
    """Allinea img_b su img_a a partire dalle coordinate geografiche delle
    due riprese: i punti (ax, ay, bx, by) sono calcolati dal webapp
    proiettando una griglia di punti di A, tramite lon/lat, sull'immagine B
    (pixel originali di entrambe).

    È il metodo più robusto fra fonti diverse (Sentinel ed Esri, epoche
    lontane, sensori diversi), dove il feature matching trova poco o
    aggancia dettagli sbagliati: la geometria viene dalle coordinate, non
    dalle immagini. Con refine, una rifinitura ECC corregge poi i piccoli
    scarti di georeferenza fra le fonti — accettata solo se migliora davvero
    la correlazione e resta entro REFINE_MAX_SHIFT.
    """
    if len(points) < 4:
        raise ValueError("Servono almeno 4 punti per l'allineamento geografico.")
    h, w = img_a.shape[:2]
    # I punti contano dal bordo dell'immagine, le matrici dal centro del primo pixel.
    pts_a = np.float32([[p[0], p[1]] for p in points]) - 0.5
    pts_b = np.float32([[p[2], p[3]] for p in points]) - 0.5
    # Punti quasi allineati (B che si sovrappone ad A solo in una striscia):
    # l'omografia sarebbe indeterminata nella direzione mancante.
    if cv2.contourArea(cv2.convexHull(pts_a)) < 0.01 * w * h:
        raise ValueError("Le due riprese si sovrappongono troppo poco per un allineamento dalle coordinate.")
    # Punti esatti (non misure): minimi quadrati, nessun RANSAC.
    homography, _ = cv2.findHomography(pts_b, pts_a, 0)
    if homography is None:
        raise ValueError("Impossibile ricavare la trasformazione dalle coordinate delle riprese.")

    matrix, aligned, valid_mask, cc, refined = _refine(to_gray(img_a), img_b, homography, enabled=refine)
    if _coverage(valid_mask) < MIN_VALID_COVERAGE:
        raise ValueError("Le due riprese coprono aree quasi del tutto diverse: non c'è abbastanza superficie in comune da confrontare.")
    # Confidenza: la correlazione fra le immagini dove si sovrappongono
    # (le coordinate da sole non dicono quanto siano giuste).
    return _result(img_b, matrix, aligned, valid_mask, "geo+ecc" if refined else "geo", len(points),
                   round(max(0.0, min(1.0, cc)), 3))


def b_pixels(result: RegistrationResult | None, shape_a: tuple, shape_b: tuple) -> float:
    """Quanti pixel di A è lungo un pixel di B, al centro di A: serve a sapere
    i metri per pixel di B. Senza allineamento B è stirata su tutta A."""
    h, w = shape_a[:2]
    matrix = np.array(result.warp_matrix) if result is not None and result.warp_matrix else _scaling((shape_b[1], shape_b[0]), (w, h))
    inverse = _jacobian(np.linalg.inv(matrix), (w - 1) / 2, (h - 1) / 2)
    return float(1 / np.sqrt(abs(np.linalg.det(inverse))))


def frac_homography(result: RegistrationResult, w: int, h: int) -> list | None:
    """La trasformazione B→A dell'allineamento come omografia 3×3 fra
    coordinate frazionarie (0-1) delle due immagini: un punto di B in
    frazioni va nel punto di A, e quindi di aligned_b, che mostra lo stesso
    contenuto.

    È la matrice dell'allineamento, rifinitura compresa, con le unità
    cambiate. Serve a confrontare gli oggetti rilevati con lo stesso
    allineamento delle immagini, non con le sole coordinate salvate, che fra
    fonti diverse possono differire di 5-15 m.

    None se l'allineamento non è riuscito o è disattivato.
    """
    if result is None or not result.success or not result.warp_matrix or result.method in ("none", "skipped"):
        return None
    rows, cols = result.shape_b
    to_pixels = np.array([[cols, 0, -0.5], [0, rows, -0.5], [0, 0, 1]], np.float64)
    to_fractions = np.array([[1 / w, 0, 0.5 / w], [0, 1 / h, 0.5 / h], [0, 0, 1]], np.float64)
    out = to_fractions @ np.array(result.warp_matrix) @ to_pixels
    return (out / out[2, 2]).tolist()
