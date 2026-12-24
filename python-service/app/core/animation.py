"""Animazioni nel tempo: le riprese di un'area, una dopo l'altra, in MP4 e GIF.

Le riprese hanno aree, rotazioni e risoluzioni diverse: prima si riportano
tutte sullo stesso riquadro con il nord in alto, usando le loro coordinate, poi
(se chiesto) si corregge a vista il piccolo scarto che resta fra fonti diverse,
con lo stesso allineamento dei confronti. Senza, l'immagine balla e l'occhio
vede il tremolio invece dei cambiamenti.

Il video lo scrive ffmpeg. Se non c'è, resta la GIF scritta da OpenCV: più
pesante e con meno colori.
"""
import logging
import shutil
import subprocess
import tempfile
import threading
from pathlib import Path

import cv2
import numpy as np

from .registration import ECC_MIN_CORRELATION, register_geo

logger = logging.getLogger(__name__)

FPS = 25
MAX_SIDE = 1920
GIF_SIDE = 900
GIF_COLORS = 256
FADE_S = 0.4
# Oltre, ffmpeg è bloccato. Sono due file, e il webapp aspetta 900 secondi.
FFMPEG_S = 400
EMPTY = (24, 20, 18)
BAR_PX = 4
BAR = (235, 180, 60)


class AnimationError(RuntimeError):
    pass


def output_size(bbox: list, ground_w: float, ground_h: float, max_side: int) -> tuple[int, int]:
    """Lati pari (li vuole H.264), in proporzione al terreno."""
    k = max_side / max(ground_w, ground_h)
    return max(64, round(ground_w * k / 2) * 2), max(64, round(ground_h * k / 2) * 2)


def to_grid(img: np.ndarray, affine: list, bbox: list, width: int, height: int) -> tuple[np.ndarray, np.ndarray]:
    """L'immagine sul riquadro comune, e dove ha dati. affine: da frazioni
    dell'immagine a gradi (lon = a + b·fx + c·fy, lat = d + e·fx + f·fy)."""
    if img.ndim == 2:
        img = cv2.cvtColor(img, cv2.COLOR_GRAY2BGR)
    alpha = img[:, :, 3] if img.shape[2] == 4 else np.full(img.shape[:2], 255, np.uint8)
    img = img[:, :, :3]
    a, b, c, d, e, f = affine
    sx, sy = width / (bbox[2] - bbox[0]), height / (bbox[3] - bbox[1])
    # Da frazioni della ripresa a pixel del riquadro.
    m = np.array([[b * sx, c * sx, (a - bbox[0]) * sx], [-e * sy, -f * sy, (bbox[3] - d) * sy]])
    h0, w0 = img.shape[:2]
    # Rimpicciolire molto con la sola interpolazione fa comparire trame finte.
    shrink = min(1.0, 1.4 * max(np.hypot(m[0, 0], m[1, 0]) / w0, np.hypot(m[0, 1], m[1, 1]) / h0))
    if shrink < 0.75:
        size = (max(1, round(w0 * shrink)), max(1, round(h0 * shrink)))
        img, alpha = cv2.resize(img, size, interpolation=cv2.INTER_AREA), cv2.resize(alpha, size, interpolation=cv2.INTER_AREA)
        h0, w0 = img.shape[:2]
    px = m.copy()
    px[:, 0] /= w0
    px[:, 1] /= h0
    # Il centro del pixel 0 è a mezzo pixel dal bordo, di qua e di là.
    px[:, 2] += 0.5 * (px[:, 0] + px[:, 1]) - 0.5
    out = cv2.warpAffine(img, px, (width, height), flags=cv2.INTER_CUBIC, borderMode=cv2.BORDER_REPLICATE)
    inside = cv2.warpAffine(alpha, px, (width, height), flags=cv2.INTER_LINEAR, borderMode=cv2.BORDER_CONSTANT, borderValue=0)
    return out, inside > 127


def steady(frames: list, masks: list, reference: int) -> list:
    """Corregge lo scarto residuo rispetto a un fotogramma di riferimento. Dove
    le immagini si somigliano troppo poco resta la posizione delle coordinate.
    @return per fotogramma, se è stato corretto"""
    ref = frames[reference]
    h, w = ref.shape[:2]
    points = [(x * w, y * h, x * w, y * h) for y in (0.1, 0.3, 0.5, 0.7, 0.9) for x in (0.1, 0.3, 0.5, 0.7, 0.9)]
    done = []
    for i, frame in enumerate(frames):
        if i == reference:
            done.append(True)
            continue
        try:
            r = register_geo(ref, frame, points)
        except (ValueError, cv2.error):
            done.append(False)
            continue
        good = bool(r.success) and r.confidence >= ECC_MIN_CORRELATION and r.method != "geo"
        if good:
            masks[i] = r.warp_like(masks[i].astype(np.uint8) * 255) > 127
            frames[i] = r.aligned
        done.append(good)
    return done


def _overlay(img: np.ndarray, strip: np.ndarray | None) -> None:
    """La striscia (BGRA, con trasparenza) sul fondo dell'immagine."""
    if strip is None:
        return
    h = min(strip.shape[0], img.shape[0])
    if strip.shape[1] != img.shape[1]:
        strip = cv2.resize(strip, (img.shape[1], strip.shape[0]), interpolation=cv2.INTER_AREA)
    s = strip[-h:].astype(np.float32)
    k = s[:, :, 3:4] / 255
    img[-h:] = (img[-h:] * (1 - k) + s[:, :, :3] * k).round().astype(np.uint8)


def compose(frames: list, masks: list, strips: list, positions: list) -> list:
    """Fotogrammi finiti: sfondo dove mancano i dati, striscia e avanzamento
    nel tempo (positions: 0 = prima data, 1 = ultima, None = data non nota)."""
    out = []
    for img, mask, strip, at in zip(frames, masks, strips, positions):
        done = np.where(mask[:, :, None], img, np.uint8(EMPTY))
        _overlay(done, strip)
        if at is not None:
            done[-BAR_PX:, :max(1, round(done.shape[1] * at))] = BAR
        out.append(done)
    return out


def _ffmpeg(args: list, frames, size: tuple, fps: float) -> None:
    exe = shutil.which("ffmpeg")
    cmd = [exe, "-hide_banner", "-loglevel", "error", "-y", "-f", "rawvideo", "-pix_fmt", "bgr24", "-s", f"{size[0]}x{size[1]}",
           "-r", f"{fps:g}", "-i", "-", "-map_metadata", "-1", *args]
    # Gli errori in un file: in un tubo che nessuno legge ffmpeg si fermerebbe.
    # Se si blocca, il timer lo chiude e la scrittura qui sotto finisce.
    with tempfile.TemporaryFile() as log, subprocess.Popen(cmd, stdin=subprocess.PIPE, stderr=log) as p:
        timer = threading.Timer(FFMPEG_S, p.kill)
        timer.start()
        try:
            for f in frames:
                p.stdin.write(f.tobytes())
            p.stdin.close()
            code = p.wait()
        except BrokenPipeError:
            code = p.wait()
        finally:
            timer.cancel()
            if p.poll() is None:
                p.kill()  # errore nei fotogrammi: ffmpeg aspetterebbe gli altri per sempre
        if code != 0:
            log.seek(0)
            logger.error("ffmpeg (%s): %s", code, log.read()[-500:].decode("utf-8", "replace"))
            raise AnimationError("ffmpeg non ha finito in tempo." if code == -9 else "ffmpeg non è riuscito a scrivere il video.")


def video(frames: list, seconds: float, path: Path, fade: bool = True) -> None:
    """MP4 H.264, leggibile ovunque: ogni immagine resta ferma, poi sfuma nella successiva."""
    h, w = frames[0].shape[:2]
    hold = max(1, round(seconds * FPS))
    blend = min(round(FADE_S * FPS), hold // 2) if fade else 0

    def stream():
        for i, f in enumerate(frames):
            last = i == len(frames) - 1
            # L'ultima resta il doppio: chi guarda deve poterla osservare prima che ricominci.
            for _ in range(hold * 2 if last else hold - blend):
                yield f
            for k in range(0 if last else blend):
                yield cv2.addWeighted(f, 1 - (k + 1) / (blend + 1), frames[i + 1], (k + 1) / (blend + 1), 0)

    # Colori convertiti e dichiarati come BT.709: senza, ogni lettore tira a indovinare.
    _ffmpeg(["-vf", "scale=out_color_matrix=bt709:out_range=tv,setparams=range=tv:colorspace=bt709:color_primaries=bt709:color_trc=bt709", "-c:v", "libx264", "-pix_fmt", "yuv420p", "-crf", "20", "-preset", "medium", "-movflags", "+faststart", str(path)], stream(), (w, h), FPS)


def gif(frames: list, seconds: float, path: Path) -> None:
    h, w = frames[0].shape[:2]
    k = min(1.0, GIF_SIDE / max(w, h))
    small = [cv2.resize(f, (round(w * k), round(h * k)), interpolation=cv2.INTER_AREA) if k < 1 else f for f in frames]
    if shutil.which("ffmpeg"):
        # L'ultima due volte: la GIF ricomincia da capo senza una pausa.
        _ffmpeg(["-filter_complex", f"[0:v]split[a][b];[a]palettegen=max_colors={GIF_COLORS}:stats_mode=full[p];[b][p]paletteuse=dither=sierra2_4a:diff_mode=rectangle",
                 "-loop", "0", str(path)], small + small[-1:], (small[0].shape[1], small[0].shape[0]), 1 / seconds)
        return
    if not hasattr(cv2, "imwriteanimation"):
        raise AnimationError("Per le animazioni serve ffmpeg (pacchetto \"ffmpeg\" della distribuzione).")
    anim = cv2.Animation()
    anim.frames = small
    anim.durations = [round(seconds * 1000)] * (len(small) - 1) + [round(seconds * 2000)]
    if not cv2.imwriteanimation(str(path), anim):
        raise AnimationError("GIF non scritta.")
