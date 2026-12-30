"""Ambiente dei test: storage temporaneo (la configurazione del servizio crea
le sue cartelle all'importazione) e nessuna credenziale reale."""
import atexit
import json
import os
import shutil
import tempfile

STORAGE = tempfile.mkdtemp(prefix="orbitaleye-pytest-")
atexit.register(shutil.rmtree, STORAGE, ignore_errors=True)
os.environ["STORAGE_ROOT"] = STORAGE
os.environ["SENTINELHUB_CLIENT_ID"] = ""
os.environ["SENTINELHUB_CLIENT_SECRET"] = ""

# Ogni risposta delle operazioni, in tutte le prove, si confronta con il modello
# che l'operazione dichiara (vedi app/contract.py e test_answers.py).
from app import contract  # noqa: E402


def travel(reply):
    """La risposta come la riceve il webapp: dopo il passaggio in JSON."""
    from fastapi.encoders import jsonable_encoder
    return json.dumps(jsonable_encoder(reply), allow_nan=False)


def _as_declared(model, reply):
    model.model_validate_json(travel(reply))


contract.on_reply = _as_declared
