"""Client per l'operazione "export" del servizio pubblico Esri World Imagery
(ArcGIS REST API), usato come seconda fonte di fetch automatico oltre a
Sentinel Hub/Copernicus.

A differenza dello scraping delle tile XYZ grezze (vietato dai termini
d'uso di praticamente tutti i provider di basemap, Esri incluso), questo
client chiama l'operazione REST "export" del MapServer — il punto di
integrazione che Esri stessa documenta per la generazione programmatica di
immagini da parte di applicazioni esterne:
https://developers.arcgis.com/rest/services-reference/enterprise/export-map.htm

Non richiede credenziali per un uso leggero/occasionale sul servizio
pubblico. Per un uso sostenuto o applicazioni con traffico significativo,
Esri richiede un account ArcGIS Developer (livello gratuito disponibile su
developers.arcgis.com) e il rispetto dei relativi termini d'uso.
"""
import json
import math
import time

import cv2
import numpy as np
import requests

from ..config import settings

EXPORT_URL = "https://server.arcgisonline.com/ArcGIS/rest/services/World_Imagery/MapServer/export"

_CREDENTIALS_FILE = settings.storage_root / "config" / "esri_credentials.json"


class EsriError(RuntimeError):
    pass


def _get_api_key() -> str:
    """Come per Sentinel Hub: una API key (opzionale, il servizio pubblico
    funziona anche senza per uso leggero) impostata dalla pagina
    Impostazioni ha precedenza su quella statica nel .env."""
    if _CREDENTIALS_FILE.exists():
        try:
            data = json.loads(_CREDENTIALS_FILE.read_text())
            return data.get("api_key") or settings.esri_api_key
        except (json.JSONDecodeError, OSError):
            pass
    return settings.esri_api_key


def fit_bbox_to_size(bbox: list, width: int, height: int) -> list:
    """Area coperta da un'immagine width×height con pixel quadrati A TERRA che
    contiene la bbox richiesta: se le proporzioni non coincidono si allarga il
    lato più corto, centrando.

    Il webapp chiede dimensioni già proporzionate all'area in metri (vedi
    ImageGrid.php), quindi qui resta solo l'arrotondamento a pixel interi. Fino
    alla versione precedente le proporzioni si confrontavano in GRADI, e un
    grado di longitudine è più corto di uno di latitudine: ogni immagine usciva
    stirata in orizzontale, di 1,25 volte in Sicilia e di 1,76 a Mosca.

    È anche ciò che farebbe ArcGIS da solo: farlo prima permette di salvare con
    certezza l'area realmente coperta.
    """
    min_lon, min_lat, max_lon, max_lat = bbox
    d_lon = max_lon - min_lon
    d_lat = max_lat - min_lat
    if d_lon <= 0 or d_lat <= 0 or width <= 0 or height <= 0:
        return bbox
    k = lon_scale(bbox)
    ground = d_lon * k / d_lat
    image = width / height
    if abs(ground - image) < 1e-9:
        return bbox
    if ground > image:
        extra = (d_lon * k / image - d_lat) / 2
        return [min_lon, min_lat - extra, max_lon, max_lat + extra]
    extra = (d_lat * image / k - d_lon) / 2
    return [min_lon - extra, min_lat, max_lon + extra, max_lat]


def lon_scale(bbox: list) -> float:
    """Lunghezza di un grado di longitudine rispetto a uno di latitudine, al
    centro dell'area (come ImageRotateCrop::lonScale nel webapp)."""
    return max(1e-6, math.cos(math.radians((bbox[1] + bbox[3]) / 2)))


def _metric_sr(bbox: list) -> str:
    """Proiezione cilindrica equidistante centrata sull'area: longitudine e
    latitudine restano lineari nei pixel, come in tutte le riprese, ma il pixel
    è quadrato in metri. La calcola il server di Esri, così l'immagine salvata
    è quella ricevuta, senza un secondo ricampionamento."""
    lon = (bbox[0] + bbox[2]) / 2
    lat = (bbox[1] + bbox[3]) / 2
    return json.dumps({"wkt": (
        'PROJCS["OrbitalEye",GEOGCS["GCS_WGS_1984",DATUM["D_WGS_1984",SPHEROID["WGS_1984",6378137.0,298.257223563]],'
        'PRIMEM["Greenwich",0.0],UNIT["Degree",0.0174532925199433]],PROJECTION["Equidistant_Cylindrical"],'
        'PARAMETER["False_Easting",0.0],PARAMETER["False_Northing",0.0],'
        f'PARAMETER["Central_Meridian",{lon:.8f}],PARAMETER["Standard_Parallel_1",{lat:.8f}],UNIT["Meter",1.0]]')})


def fetch_world_imagery(bbox: list, width: int = 1024, height: int = 1024) -> tuple[bytes, list, tuple[int, int]]:
    """bbox: [min_lon, min_lat, max_lon, max_lat] in EPSG:4326.
    Ritorna (byte JPEG del composito World Imagery corrente per l'area, bbox
    EFFETTIVAMENTE coperta dall'immagine — vedi fit_bbox_to_size —,
    (larghezza, altezza) REALI dell'immagine restituita). Il chiamante deve
    salvare queste ultime due, non i valori richiesti, come riferimento
    geografico e dimensionale della ripresa.

    Il servizio non permette di scegliere una data storica specifica: la
    copertura è il mosaico "più recente disponibile" mantenuto da Esri, che
    varia da regione a regione.
    """
    adjusted_bbox = fit_bbox_to_size([float(v) for v in bbox], width, height)
    d_lon = adjusted_bbox[2] - adjusted_bbox[0]
    d_lat = adjusted_bbox[3] - adjusted_bbox[1]
    params_base = {
        "bbox": ",".join(str(v) for v in adjusted_bbox),
        "bboxSR": 4326,
        "format": "jpg",
        "transparent": "false",
        "f": "image",
    }
    api_key = _get_api_key()
    if api_key:
        params_base["token"] = api_key

    # Esri rifiuta a volte le richieste troppo "complesse" (limite non
    # documentato): si riprova a risoluzione ridotta, sempre dello STESSO
    # fattore sui due lati. Se rifiuta la proiezione su misura si ripiega sulla
    # griglia in gradi, portata qui a pixel quadrati.
    # Tetto al tempo totale: il chiamante PHP ha un proprio timeout, e un
    # file scritto dopo che il PHP ha già rinunciato resterebbe orfano.
    deadline = time.monotonic() + 150
    last_status, last_body = None, None
    for factor, metric in ((1.0, True), (0.7, True), (1.0, False), (0.5, False)):
        cur_w, cur_h = int(round(width * factor)), int(round(height * factor))
        if min(cur_w, cur_h) < 64 or time.monotonic() > deadline:
            break
        if metric:
            request = {"imageSR": _metric_sr(adjusted_bbox), "size": f"{cur_w},{cur_h}"}
        else:
            # Abbastanza pixel su entrambi gli assi da non perdere dettaglio.
            density = max(cur_w / d_lon, cur_h / d_lat)
            request = {"imageSR": 4326, "size": f"{round(d_lon * density)},{round(d_lat * density)}"}
        try:
            resp = requests.get(EXPORT_URL, params={**params_base, **request}, timeout=(10, 40))
        except requests.RequestException as e:
            # Solo il tipo: il testo dell'eccezione contiene l'indirizzo, con la chiave.
            last_status, last_body = "errore di rete", type(e).__name__
            continue
        if resp.status_code == 200 and resp.headers.get("content-type", "").startswith("image"):
            # Dimensioni lette dall'immagine stessa, non da ciò che si è
            # chiesto: sono quelle che la scala (metri/pixel) deve usare.
            # Registrare quelle richieste dopo un tentativo ridotto dava
            # distanze dimezzate e aree ridotte a un quarto.
            decoded = cv2.imdecode(np.frombuffer(resp.content, np.uint8), cv2.IMREAD_COLOR)
            if decoded is None:
                last_status, last_body = resp.status_code, "immagine non decodificabile"
                continue
            content = resp.content
            if not metric:
                decoded = cv2.resize(decoded, (cur_w, cur_h), interpolation=cv2.INTER_AREA)
                content = cv2.imencode(".jpg", decoded, [cv2.IMWRITE_JPEG_QUALITY, 95])[1].tobytes()
            real_h, real_w = decoded.shape[:2]
            return content, adjusted_bbox, (int(real_w), int(real_h))
        last_status, last_body = resp.status_code, resp.text[:300]
        if api_key:
            last_body = last_body.replace(api_key, "***")

    raise EsriError(f"Richiesta a Esri World Imagery fallita anche a risoluzione ridotta: {last_status} {last_body}")
