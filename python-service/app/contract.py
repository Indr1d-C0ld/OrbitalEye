"""Il contratto con il webapp: quali campi accetta ogni operazione del motore.

Il webapp (PHP) e il motore (Python) si scambiano JSON e si provano ciascuno
per conto proprio, con l'altro finto. Un campo cambiato da una parte sola non
faceva fallire niente: il motore ignorava quelli che non conosceva e usava il
valore di serie. Ora li rifiuta (EngineRequest), e contract.json, scritto da
qui, dice al webapp che cosa può mandare: le sue prove ci confrontano ogni
corpo che costruiscono (webapp/tests/EngineContract.php).

Dopo aver cambiato una richiesta o un filtro, da python-service:

    python -m app.contract
"""
import inspect
import json
import os
import tempfile
from pathlib import Path

from pydantic import BaseModel, ConfigDict

PATH = Path(__file__).resolve().parents[1] / "contract.json"


class EngineRequest(BaseModel):
    """Una richiesta al motore: un campo sconosciuto è un errore di chi chiama."""

    model_config = ConfigDict(extra="forbid")


def one_of(*values: str) -> dict:
    """Valori ammessi di un campo di testo, da dichiarare nel contratto: a
    rifiutare gli altri, con un messaggio per l'analista, è l'operazione."""
    return {"json_schema_extra": {"enum": list(values)}}


def _plain(node, schemas: dict):
    """Lo schema senza rimandi né testi: solo ciò che serve a controllare un corpo."""
    if isinstance(node, list):
        return [_plain(n, schemas) for n in node]
    if not isinstance(node, dict):
        return node
    if "$ref" in node:
        return _plain(schemas[node["$ref"].rsplit("/", 1)[1]], schemas)
    out = {}
    for key, value in node.items():
        if key == "properties":  # qui le chiavi sono nomi di campi, anche "title"
            out[key] = {name: _plain(v, schemas) for name, v in value.items()}
        elif key not in ("title", "description"):
            out[key] = _plain(value, schemas)
    return out


def describe() -> dict:
    from .core.enhance import FILTER_REGISTRY
    from .main import app

    spec = app.openapi()
    schemas = spec.get("components", {}).get("schemas", {})
    requests = {}
    for path, methods in sorted(spec["paths"].items()):
        if "post" not in methods:
            continue
        body = methods["post"].get("requestBody")
        requests[path] = _plain(body["content"]["application/json"]["schema"], schemas) if body else None
    return {
        "requests": requests,
        "filters": {name: [p for p in inspect.signature(fn).parameters if p != "img"] for name, fn in sorted(FILTER_REGISTRY.items())},
    }


def render() -> str:
    """Un campo per riga: così la differenza fra due versioni si legge."""
    one_line = lambda v: json.dumps(v, ensure_ascii=False, sort_keys=True)  # noqa: E731

    def block(items: dict, indent: str, write=one_line) -> str:
        rows = [f"{indent} {json.dumps(k)}: {write(v)}" for k, v in sorted(items.items())]
        return "{\n" + ",\n".join(rows) + f"\n{indent}}}"

    def request(schema: dict | None) -> str:
        return one_line(None) if schema is None else block(
            schema, "  ", lambda v: block(v, "   ") if isinstance(v, dict) else one_line(v))

    spec = describe()
    return block({"filters": spec["filters"], "requests": spec["requests"]}, "",
                 lambda part: block(part, " ", request if part is spec["requests"] else one_line)) + "\n"


if __name__ == "__main__":
    # La configurazione crea le cartelle dello storage appena importata: qui non servono.
    with tempfile.TemporaryDirectory() as empty:
        os.environ["STORAGE_ROOT"] = empty
        PATH.write_text(render(), encoding="utf-8")
    print(f"scritto {PATH}")
