#!/usr/bin/env bash
# Avvia il servizio di analisi OrbitalEye (FastAPI/uvicorn).
# Uso: ./run.sh   (crea il venv al primo avvio se non esiste)
set -e
cd "$(dirname "$0")"

if [ ! -d venv ]; then
    python3 -m venv venv
    # Versioni esatte e verificate con l'impronta (vedi requirements.lock); su
    # un Python più vecchio quelle non ci sono, e si prendono le compatibili.
    if ./venv/bin/python -c 'import sys; sys.exit(sys.version_info < (3, 12))'; then
        deps=(--require-hashes -r requirements.lock)
    else
        echo "Python precedente alla 3.12: installo da requirements.txt, senza versioni esatte."
        deps=(-r requirements.txt)
    fi
    # Un venv a metà non si ripara da solo al prossimo avvio.
    ./venv/bin/pip install "${deps[@]}" || { rm -rf venv; exit 1; }
fi

if [ ! -f .env ]; then
    echo "ATTENZIONE: .env non trovato, copio da .env.example (da configurare)."
    cp .env.example .env
fi

exec ./venv/bin/uvicorn app.main:app --host "${HOST:-127.0.0.1}" --port "${PORT:-8077}"
