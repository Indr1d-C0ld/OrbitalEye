"""Esecuzione locale degli evalscript (vedi evalscript.js)."""
import json
import shutil
import subprocess
import tempfile
from pathlib import Path

import numpy as np

NODE = shutil.which("node")


def run(script: str, tiles: list, width: int, height: int) -> tuple[dict, dict]:
    """tiles: [(data ISO, {banda: matrice}), …], dal più recente. Restituisce le
    uscite {id: matrice (bande, righe, colonne)} e le informazioni su setup()."""
    bands = sorted({b for _, t in tiles for b in t})
    with tempfile.TemporaryDirectory(prefix="orbitaleye-evalscript-") as tmp:
        d = Path(tmp)
        (d / "req.json").write_text(json.dumps({
            "script": script, "width": width, "height": height, "bands": bands,
            "tiles": [{"date": date} for date, _ in tiles]}))
        with open(d / "in.bin", "wb") as f:
            for _, t in tiles:
                for b in bands:
                    f.write(np.asarray(t[b], np.float32).reshape(height, width).tobytes())
        p = subprocess.run([NODE, str(Path(__file__).with_name("evalscript.js")), str(d / "req.json"), str(d / "in.bin"), str(d / "out.bin")],
                           capture_output=True, text=True, timeout=120)
        if p.returncode != 0:
            raise AssertionError("evalscript: " + p.stderr[-800:])
        info = json.loads(p.stdout)
        flat = np.fromfile(d / "out.bin", np.float32).reshape(-1, height, width)
    out, k = {}, 0
    for o in info["outputs"]:
        out[o["id"]] = flat[k:k + o["bands"]]
        k += o["bands"]
    return out, info
