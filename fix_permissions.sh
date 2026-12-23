#!/bin/bash
# =============================================================================
# Script di configurazione permessi per OrbitalEye
#
# Da eseguire come l'utente che possiede il codice e fa girare il servizio
# Python (di norma il tuo utente normale, NON serve sudo: i file sono già
# di sua proprietà):
#
#   bash fix_permissions.sh [utente] [gruppo-webserver]
#
# Se omessi, [utente] è rilevato automaticamente (whoami) e [gruppo-webserver]
# è "www-data" (default su Debian/Ubuntu — su altre distro potrebbe essere
# "apache" o "http": passalo come secondo argomento in quel caso).
# =============================================================================
set -e

PROJECT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
USER="${1:-$(whoami)}"
GROUP="${2:-www-data}"

VENV_DIR="$PROJECT_DIR/python-service/venv"
STORAGE_DIR="$PROJECT_DIR/storage"
WEBAPP_DATA_DIR="$PROJECT_DIR/webapp/data"
WEBAPP_CONFIG="$PROJECT_DIR/webapp/config/config.php"
PY_ENV_FILE="$PROJECT_DIR/python-service/.env"

echo "=== Configurazione permessi per $PROJECT_DIR ==="

# 0. Se il database SQLite non esiste ancora, crealo vuoto come $USER
#    (verrà popolato dallo schema al primo accesso PHP): così resta di
#    proprietà di $USER anche dopo che il webserver ci scrive dentro, invece
#    di diventare di proprietà di www-data come accade se è Apache a
#    crearlo per primo (caso che il punto 1 tollera comunque, ma è meglio
#    evitarlo per le installazioni pulite).
#    Se però ci sono già riprese, il database non manca perché l'installazione
#    è nuova: si è perso, e va ripristinato da un backup.
mkdir -p "$WEBAPP_DATA_DIR"
if [ ! -s "$WEBAPP_DATA_DIR/orbitaleye.sqlite" ]; then
    if [ -n "$(find "$STORAGE_DIR/raw" "$STORAGE_DIR/results" -mindepth 1 ! -name '.*' -print -quit 2>/dev/null)" ]; then
        echo "ATTENZIONE: ci sono riprese in $STORAGE_DIR ma manca il database:"
        echo "ripristina $WEBAPP_DATA_DIR/orbitaleye.sqlite da un backup."
    else
        touch "$WEBAPP_DATA_DIR/orbitaleye.sqlite"
    fi
fi

# 1. Proprietario e gruppo di base per tutto il progetto.
#    NOTA: alcuni file (webapp/data/*.sqlite, storage/raw/*, storage/config/*)
#    a webapp avviata sono già di proprietà di www-data (creati a runtime da
#    Apache/PHP: database, upload, credenziali salvate da Impostazioni).
#    Cambiarne il proprietario richiederebbe root e non serve: grazie al
#    gruppo condiviso e al bit setgid sulle directory (punto 4) restano
#    comunque leggibili/scrivibili da entrambi i servizi. `|| true` evita che
#    questi errori attesi interrompano lo script prima dei passi successivi.
chown -R "$USER:$GROUP" "$PROJECT_DIR" || true

# 2. Permessi generali per il codice: directory 755, file 644 (stessa
#    tolleranza del punto 1). Esclusi database, storage, virtualenv e i due
#    file di configurazione con segreti, che ricevono permessi più stretti ai
#    punti successivi: passarli prima da 644 li lasciava leggibili da
#    chiunque sulla macchina, anche solo per un istante.
find "$PROJECT_DIR" \( -path "$STORAGE_DIR" -o -path "$WEBAPP_DATA_DIR" -o -path "$VENV_DIR" \) -prune \
    -o -type d -exec chmod 755 {} \; || true
find "$PROJECT_DIR" \( -path "$STORAGE_DIR" -o -path "$WEBAPP_DATA_DIR" -o -path "$VENV_DIR" \) -prune \
    -o -type f ! -path "$WEBAPP_CONFIG" ! -path "$PY_ENV_FILE" -exec chmod 644 {} \; || true

# 3. Script eseguibili
chmod +x "$PROJECT_DIR/python-service/run.sh"
chmod +x "$PROJECT_DIR/fix_permissions.sh"

# 4. Directory scrivibili sia da Apache/PHP (www-data) sia dal servizio Python
#    (che scarica riprese Sentinel Hub e scrive gli output di analisi): bit
#    setgid così i nuovi file create da chiunque dei due ereditano il gruppo
#    www-data, ed entrambi possono leggerli/scriverli.
#
#    Nessun accesso per "altri" (bit finale 0): il database contiene token
#    Telegram, credenziali Sentinel Hub/Esri e l'hash della password, lo
#    storage le immagini analizzate e le credenziali dei servizi. Entrambi i
#    servizi vi accedono come proprietario o tramite il gruppo condiviso;
#    prima (775/664) erano leggibili da qualunque utente della macchina.
chmod 2770 "$STORAGE_DIR" 2>/dev/null || true
for d in "$STORAGE_DIR/raw" "$STORAGE_DIR/processed" "$STORAGE_DIR/results" "$STORAGE_DIR/config" "$STORAGE_DIR/publications" "$STORAGE_DIR/imports" "$STORAGE_DIR/thumbs" "$WEBAPP_DATA_DIR"; do
    mkdir -p "$d"
    chmod 2770 "$d"
done
find "$STORAGE_DIR" -mindepth 2 -type d -exec chmod 2770 {} \; 2>/dev/null || true
find "$STORAGE_DIR" -type f -exec chmod 660 {} \; 2>/dev/null || true
find "$STORAGE_DIR/config" -type f -exec chmod 640 {} \; 2>/dev/null || true
# jobs.log lo scrive il webserver quando avvia un lavoro in background.
for f in "$WEBAPP_DATA_DIR"/*.sqlite* "$WEBAPP_DATA_DIR/jobs.log"; do
    [ -f "$f" ] && chmod 660 "$f" || true
done
# Codice per creare l'account (vedi webapp/src/FirstRun.php), finché serve.
[ -f "$WEBAPP_DATA_DIR/setup-code.txt" ] && { chmod 640 "$WEBAPP_DATA_DIR/setup-code.txt" || true; }

# 5. File con segreti (chiave condivisa PHP<->Python, credenziali): niente
#    accesso per "altri", solo owner ($USER) e gruppo ($GROUP, che deve
#    poter leggere config.php per servire la webapp).
[ -f "$WEBAPP_CONFIG" ] && { chmod 640 "$WEBAPP_CONFIG" || true; }
[ -f "$PY_ENV_FILE" ] && { chmod 640 "$PY_ENV_FILE" || true; }

# 6. Virtual environment Python: usato solo dal demone uvicorn (eseguito come
#    $USER), non deve essere toccato né letto dal webserver.
if [ -d "$VENV_DIR" ]; then
    chown -R "$USER:$USER" "$VENV_DIR"
    chmod -R 700 "$VENV_DIR"
    echo "Permessi del virtual environment Python impostati (esclusivi di $USER)."
else
    echo "Nota: $VENV_DIR non trovato — verrà creato al primo avvio di python-service/run.sh"
fi

echo "=== Permessi configurati con successo ==="
echo "Se il servizio orbitaleye-analysis è già attivo: sudo systemctl restart orbitaleye-analysis"
