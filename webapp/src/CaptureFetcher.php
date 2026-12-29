<?php

final class CaptureFetchException extends RuntimeException
{
    /** Codice HTTP suggerito per chi chiama via api/fetch_capture.php (ignorato dal cron). */
    public int $httpStatus;

    public function __construct(string $message, int $httpStatus = 400, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->httpStatus = $httpStatus;
    }
}

/**
 * Logica di scaricamento di una ripresa (Sentinel-2, Sentinel-1, Esri
 * attuale o storico, fonte a tasselli personale), condivisa
 * tra api/fetch_capture.php (richiesta interattiva dall'utente) e
 * cli/run_scheduled_downloads.php (eseguito da cron per gli scaricamenti
 * pianificati — vedi ScheduledDownload.php): stesso identico comportamento
 * nei due casi, un solo posto da mantenere. Vedi anche ImageRotateCrop.php
 * per la rotazione dell'area di interesse.
 */
final class CaptureFetcher
{
    /** Timeout (s) di attesa del servizio di analisi per un download: vero
     * colore e banda NIR vengono scaricati in sequenza, e il servizio ha i
     * propri tetti di tempo (vedi esri_client.py/sentinelhub_client.py)
     * tarati per restare sotto questo valore. Con i 60 s generici il PHP
     * poteva rinunciare mentre il servizio stava ancora scrivendo i file,
     * che restavano orfani. */
    private const FETCH_TIMEOUT = 180;
    /** Una fonte a tasselli può richiedere centinaia di tasselli, senza fretta
     * (vedi MAX_TILES e MAX_WORKERS in tiles_client.py). */
    private const TILES_TIMEOUT = 600;

    /** Allinea larghezza/altezza al file realmente salvato. Il file è la
     * fonte di verità: dopo un tentativo a risoluzione ridotta di Esri le
     * dimensioni registrate erano quelle richieste, non quelle reali, e la
     * scala calcolata su di esse falsava distanze e aree (la metà e un
     * quarto del vero su un'immagine 501×501 registrata come 1024×1024). */
    private static function syncRealSize(array &$result): void
    {
        $size = @getimagesize(Config::storageRoot() . '/' . $result['relative_path']);
        if ($size) {
            $result['width'] = $size[0];
            $result['height'] = $size[1];
        }
    }

    /** Rimuove i file già scritti di un download non andato a buon fine. */
    private static function discardFiles(array $relativePaths): void
    {
        foreach ($relativePaths as $rel) {
            if ($rel && strpos($rel, '..') === false) {
                @unlink(Config::storageRoot() . '/' . $rel);
            }
        }
    }

    /**
     * Registra una ripresa appena scaricata. Se il database la rifiuta (lo
     * studio eliminato nel frattempo, il disco pieno) i suoi file si tolgono:
     * nessuna riga li nominava, e restavano nell'archivio per sempre.
     *
     * @param array $result file prodotti dal servizio di analisi
     * @param mixed ...$fields argomenti di Capture::create
     */
    public static function register(array $result, int $studyId, mixed ...$fields): int
    {
        try {
            return Capture::create($studyId, ...$fields);
        } catch (Throwable $e) {
            foreach ([$result, $result['original'] ?? []] as $files) {
                self::discardFiles([$files['relative_path'] ?? null, $files['nir_relative_path'] ?? null, $files['swir_relative_path'] ?? null]);
            }
            throw Study::find($studyId) ? $e : new CaptureFetchException('Lo studio è stato eliminato durante lo scaricamento.', 404, $e);
        }
    }

    /**
     * I metadati Esri che la pianificazione ha già letto uguali due volte, se
     * riguardano la stessa area alla stessa scala. Una terza lettura, sbagliata
     * o non riuscita, diventerebbe la base dei controlli successivi e darebbe
     * lo stesso aggiornamento un'altra volta.
     *
     * @param array{imagery:array, bbox:array, mpp:float}|null $known
     */
    public static function confirmedImagery(?array $known, array $bbox, float $mpp): ?array
    {
        if (!$known || abs($known['mpp'] - $mpp) > 0.02 * max($mpp, 1e-9)) {
            return null;
        }
        // Un centesimo del lato: Esri ritocca di poco l'area ai pixel interi.
        $tolerance = 0.01 * min(abs($bbox[2] - $bbox[0]), abs($bbox[3] - $bbox[1]));
        foreach ($bbox as $i => $v) {
            if (abs($known['bbox'][$i] - $v) > $tolerance) {
                return null;
            }
        }
        return $known['imagery'];
    }

    /**
     * @param array $params Body JSON di api/fetch_capture.php: study_id,
     *   source ('sentinelhub' = Sentinel-2, 'sentinel1', 'esri'), bbox, width,
     *   height (pixel sul lato corto) o resolution_m (metri per pixel), rotation; per le fonti Copernicus pass_datetime (un passaggio
     *   preciso) oppure date_from/date_to (il migliore del periodo, con
     *   max_cloud_coverage sull'area per Sentinel-2 e relative_orbit
     *   facoltativa per Sentinel-1); per Esri wayback_release facoltativo
     *   (una versione storica dell'archivio Wayback); per 'tiles'
     *   tile_source_id (vedi TileSources) e, facoltativi, zoom e capture_date.
     * @param array|null $knownPass Passaggio già letto dal catalogo (dal cron):
     *   evita una seconda ricerca, che se fallisse per un momento lascerebbe
     *   la ripresa senza orbita/nuvole — e il cron perderebbe il filtro
     *   sull'orbita radar al giro successivo.
     * @param callable|null $progress fn(int $percent, string $message), per i lavori in background
     * @return array{capture_id:int, relative_path:string, width:int, height:int}
     * @throws CaptureFetchException Messaggio già pronto per l'utente/il log.
     */
    public static function fetchAndSave(array $params, ?array $knownPass = null, ?callable $progress = null, ?array $knownImagery = null): array
    {
        // Avanzamento per i lavori in background (vedi Job): fn(percento, messaggio).
        $progress = $progress ?? fn() => null;
        $studyId = (int) ($params['study_id'] ?? 0);
        $study = $studyId ? Study::find($studyId) : null;
        if (!$study) {
            throw new CaptureFetchException('Studio non trovato', 404);
        }

        $bbox = $params['bbox'] ?? null;
        if (!is_array($bbox) || count($bbox) !== 4 || !array_reduce($bbox, fn($ok, $v) => $ok && is_numeric($v), true)) {
            throw new CaptureFetchException('Bounding box mancante o non valida (min_lon,min_lat,max_lon,max_lat)');
        }
        [$minLon, $minLat, $maxLon, $maxLat] = array_map('floatval', $bbox);
        if ($minLon >= $maxLon || $minLat >= $maxLat) {
            throw new CaptureFetchException('Bounding box non valida: "Min Lon" deve essere minore di "Max Lon" e "Min Lat" minore di "Max Lat" (hai forse invertito due valori?).');
        }
        if ($minLon < -180 || $maxLon > 180 || $minLat < -90 || $maxLat > 90) {
            throw new CaptureFetchException('Bounding box fuori range: longitudine tra -180 e 180, latitudine tra -90 e 90.');
        }

        $source = $params['source'] ?? 'sentinelhub';
        if (!in_array($source, ['sentinelhub', 'sentinel1', 'esri', 'tiles'], true)) {
            throw new CaptureFetchException('Fonte non valida');
        }
        // Dimensioni proporzionate all'area in metri (vedi ImageGrid): alla
        // risoluzione chiesta (resolution_m, vedi DetailFetcher) oppure con
        // tanti pixel sul lato corto quanti ne indica il maggiore fra width e
        // height. Limiti coerenti con quelli delle fonti (Sentinel Hub rifiuta
        // oltre 2500px per lato; Esri ha un tetto di complessità non
        // documentato, gestito in esri_client.py): senza, un valore assurdo — o
        // negativo — arrivava tale e quale al servizio di analisi.
        $rect = [$minLon, $minLat, $maxLon, $maxLat];
        $side = max(64, min(max((int) ($params['width'] ?? 0), (int) ($params['height'] ?? 0)) ?: ImageGrid::DEFAULT_SIDE, ImageGrid::MAX_SIDE));
        [$width, $height] = !empty($params['resolution_m'])
            ? ImageGrid::sizeForResolution($rect, (float) $params['resolution_m'])
            : ImageGrid::size($rect, $side);

        // Rotazione dell'area di interesse (vedi map-picker.js + ImageRotateCrop.php):
        // $bbox resta sempre il rettangolo "di base" (non ruotato) scelto
        // dall'utente — è quello che viene salvato in meta_json e usato per il
        // calcolo della scala, invariato rispetto a prima. Se la rotazione è
        // diversa da zero, si scarica invece un'area di raccolta più ampia
        // ($fetchBbox, che racchiude il rettangolo ruotato) e la si ritaglia dopo.
        $rotation = (float) ($params['rotation'] ?? 0);
        if (!is_finite($rotation)) $rotation = 0.0;
        $rotation = max(-180.0, min(180.0, $rotation));
        $fetchBbox = $bbox;
        $fetchWidth = $width;
        $fetchHeight = $height;
        if (abs($rotation) >= 0.01) {
            $fetchBbox = ImageRotateCrop::enclosingBbox([$minLon, $minLat, $maxLon, $maxLat], $rotation);
            // Non può comunque uscire dai range validi lon/lat: un margine perso
            // ai bordi in casi estremi (area vicina a polo/antimeridiano) è accettato.
            $fetchBbox = [
                max(-180.0, $fetchBbox[0]), max(-90.0, $fetchBbox[1]),
                min(180.0, $fetchBbox[2]), min(90.0, $fetchBbox[3]),
            ];
            [$fetchWidth, $fetchHeight] = ImageRotateCrop::scaledFetchSize($rect, $fetchBbox, $width, $height);
        }

        $client = new PythonServiceClient();

        if ($source === 'sentinelhub' || $source === 'sentinel1') {
            $progress(10, 'Ricerca del passaggio nel catalogo Copernicus…');
            $pass = ($knownPass && ($knownPass['datetime'] ?? null) === ($params['pass_datetime'] ?? null))
                ? $knownPass
                : self::resolvePass($source, $params, $rect);
            $progress(35, 'Scaricamento del passaggio del ' . ImageryCatalog::label($pass['datetime']) . '…');
            $passDate = substr($pass['datetime'], 0, 10);
            $isS1 = $source === 'sentinel1';

            try {
                $result = $isS1
                    ? $client->post('/fetch/sentinel1', [
                        'bbox' => array_map('floatval', $fetchBbox),
                        'pass_datetime' => $pass['datetime'],
                        'width' => $fetchWidth,
                        'height' => $fetchHeight,
                    ], self::FETCH_TIMEOUT)
                    : $client->post('/fetch/sentinelhub', [
                        'bbox' => array_map('floatval', $fetchBbox),
                        'date_from' => $passDate,
                        'date_to' => $passDate,
                        'pass_datetime' => $pass['datetime'],
                        'width' => $fetchWidth,
                        'height' => $fetchHeight,
                    ], self::FETCH_TIMEOUT);
            } catch (PythonServiceException $e) {
                throw new CaptureFetchException($e->getMessage(), 502, $e);
            }

            if (abs($rotation) >= 0.01) {
                try {
                    // Sentinel Hub copre sempre esattamente la bbox richiesta.
                    $result = self::rotated($result, $fetchBbox, $rect, $rotation);
                    foreach (['nir_relative_path', 'swir_relative_path'] as $band) {
                        if (!empty($result[$band])) {
                            $fetched = $result[$band];
                            $result[$band] = self::applyRotationToStoredImage($fetched, $fetchBbox, $rect, $rotation)['relative_path'];
                            $result['original'][$band] = $fetched;
                        }
                    }
                } catch (Throwable $e) {
                    foreach ([$result, $result['original'] ?? []] as $files) {
                        self::discardFiles([$files['relative_path'] ?? null, $files['nir_relative_path'] ?? null, $files['swir_relative_path'] ?? null]);
                    }
                    throw new CaptureFetchException('Ripresa scaricata ma ritaglio ruotato fallito: ' . $e->getMessage(), 500, $e);
                }
            }
            self::syncRealSize($result);

            $label = $isS1
                ? 'Sentinel-1 SAR — ' . ImageryCatalog::label($pass['datetime'])
                    . (isset($pass['relative_orbit']) ? ' (orbita ' . (int) $pass['relative_orbit']
                        . (($pass['orbit_state'] ?? '') === 'ascending' ? ' ascendente' : (($pass['orbit_state'] ?? '') === 'descending' ? ' discendente' : '')) . ')' : '')
                : 'Sentinel-2 — ' . ImageryCatalog::label($pass['datetime'])
                    . (isset($pass['aoi_cloud']) ? ' (nuvole sull\'area ' . round($pass['aoi_cloud'] * 100) . '%)' : '');

            $captureId = self::register(
                $result,
                $studyId,
                $label,
                $source,
                $passDate,
                $result['relative_path'],
                $result['width'],
                $result['height'],
                array_filter([
                    'bbox' => $bbox,
                    'source' => $isS1 ? 'sentinel-1-grd' : 'sentinel-2-l2a',
                    // Il passaggio scaricato: data e ora UTC, satellite, orbita,
                    // nuvole e copertura sull'area (vedi ImageryCatalog).
                    $isS1 ? 's1_pass' : 's2_pass' => $pass,
                    'date_from' => $passDate, 'date_to' => $passDate,
                    'fetched_at' => date('c'),
                    'nir_relative_path' => $result['nir_relative_path'] ?? null,
                    // Guadagno della coppia Rosso+NIR (vedi sentinelhub_client.py):
                    // serve a NDWI/falso colore per combinarla col vero colore.
                    'nir_gain' => !empty($result['nir_relative_path']) ? ($result['nir_gain'] ?? null) : null,
                    // Onde corte (B12, B11, B8A) dello stesso passaggio: bruciato,
                    // umidità, fuochi attivi.
                    'swir_relative_path' => $result['swir_relative_path'] ?? null,
                    'original' => $result['original'] ?? null,
                    'rotation' => abs($rotation) >= 0.01 ? $rotation : null,
                    'rotation_model' => abs($rotation) >= 0.01 ? ImageRotateCrop::ROTATION_MODEL : null,
                    'fetch_aabb' => abs($rotation) >= 0.01 ? $fetchBbox : null,
                ], fn($v) => $v !== null)
            );
        } elseif ($source === 'tiles') {
            $tileSource = TileSources::find((string) ($params['tile_source_id'] ?? ''));
            if (!$tileSource) {
                throw new CaptureFetchException('Fonte personale non trovata: aggiungila in Impostazioni.', 404);
            }
            try {
                $captureDate = TileSources::captureDate($params['capture_date'] ?? null);
            } catch (InvalidArgumentException $e) {
                throw new CaptureFetchException($e->getMessage());
            }
            $byDate = TileSources::needsDate($tileSource);
            if ($byDate && !$captureDate) {
                throw new CaptureFetchException('Questa fonte ha immagini di date diverse: indica la data dell\'immagine.');
            }
            $zoom = isset($params['zoom']) && $params['zoom'] !== '' ? (int) $params['zoom'] : null;
            if ($zoom !== null) {
                $zoom = max(1, min($zoom, (int) $tileSource['max_zoom']));
            }

            $progress(10, 'Scaricamento dei tasselli da ' . $tileSource['name'] . '…');
            try {
                $result = $client->post('/fetch/tiles', array_filter([
                    'template' => $tileSource['template'],
                    'bbox' => array_map('floatval', $fetchBbox),
                    'zoom' => $zoom,
                    'max_zoom' => (int) $tileSource['max_zoom'],
                    'tile_px' => TileSources::tilePx($tileSource),
                    'time' => $byDate ? $captureDate : null,
                ], fn($v) => $v !== null), self::TILES_TIMEOUT);
            } catch (PythonServiceException $e) {
                throw new CaptureFetchException($e->getMessage(), 502, $e);
            }

            if (abs($rotation) >= 0.01) {
                try {
                    $result = self::rotated($result, $fetchBbox, $rect, $rotation);
                } catch (Throwable $e) {
                    self::discardFiles([$result['relative_path'] ?? null]);
                    throw new CaptureFetchException('Ripresa scaricata ma ritaglio ruotato fallito: ' . $e->getMessage(), 500, $e);
                }
            }
            self::syncRealSize($result);

            $captureId = self::register(
                $result,
                $studyId,
                ImageryAttribution::tileCaptureLabel($tileSource['name'], $captureDate, (int) $result['zoom']),
                'tiles',
                $captureDate,
                $result['relative_path'],
                $result['width'],
                $result['height'],
                array_filter([
                    'bbox' => $rect,
                    // Citata nelle pubblicazioni (vedi ImageryAttribution). Del
                    // modello si salva solo l'host: può contenere una chiave.
                    'attribution' => $tileSource['attribution'],
                    'source' => 'tile-source',
                    'tile_source' => [
                        'id' => $tileSource['id'],
                        'name' => $tileSource['name'],
                        'host' => TileSources::host($tileSource['template']),
                        'kind' => $tileSource['kind'] ?? 'xyz',
                        // La data è stata chiesta alla fonte, non solo dichiarata dall'analista.
                        'date_requested' => $byDate,
                        'zoom' => (int) $result['zoom'],
                        'requested_zoom' => (int) $result['requested_zoom'],
                        'tiles' => (int) $result['tiles'],
                        'missing' => (int) $result['missing'],
                    ],
                    'fetched_at' => date('c'),
                    'original' => $result['original'] ?? null,
                    'rotation' => abs($rotation) >= 0.01 ? $rotation : null,
                    'rotation_model' => abs($rotation) >= 0.01 ? ImageRotateCrop::ROTATION_MODEL : null,
                    'fetch_aabb' => abs($rotation) >= 0.01 ? $fetchBbox : null,
                ], fn($v) => $v !== null)
            );
        } else {
            // Versione storica dell'archivio Wayback (vedi EsriWayback) o
            // mosaico corrente.
            $progress(10, 'Scaricamento da Esri…');
            $wayback = null;
            if (!empty($params['wayback_release'])) {
                try {
                    $wayback = EsriWayback::release((int) $params['wayback_release']);
                } catch (Throwable $e) {
                    throw new CaptureFetchException('Archivio Wayback non raggiungibile: ' . $e->getMessage(), 502, $e);
                }
                if (!$wayback) {
                    throw new CaptureFetchException('Versione Wayback non trovata.', 404);
                }
            }
            try {
                $result = $wayback
                    ? $client->post('/fetch/wayback', [
                        'bbox' => array_map('floatval', $fetchBbox),
                        'release' => $wayback['release'],
                        'width' => $fetchWidth,
                        'height' => $fetchHeight,
                    ], self::FETCH_TIMEOUT)
                    : $client->post('/fetch/esri', [
                        'bbox' => array_map('floatval', $fetchBbox),
                        'width' => $fetchWidth,
                        'height' => $fetchHeight,
                    ], self::FETCH_TIMEOUT);
            } catch (PythonServiceException $e) {
                throw new CaptureFetchException($e->getMessage(), 502, $e);
            }

            // Bbox EFFETTIVAMENTE coperta dall'immagine scaricata: può superare
            // quella richiesta per l'arrotondamento a pixel interi (vedi
            // fit_bbox_to_size in esri_client.py) — è quella il vero riferimento
            // geografico dei pixel scaricati, necessario per un ritaglio
            // ruotato accurato.
            $actualFetchedBbox = $result['bbox'] ?? $fetchBbox;
            if (abs($rotation) >= 0.01) {
                try {
                    $result = self::rotated($result, $actualFetchedBbox, $rect, $rotation);
                } catch (Throwable $e) {
                    self::discardFiles([$result['relative_path'] ?? null]);
                    throw new CaptureFetchException('Ripresa scaricata ma ritaglio ruotato fallito: ' . $e->getMessage(), 500, $e);
                }
            }
            self::syncRealSize($result);

            // Data REALE delle immagini (non del download): metadati ufficiali
            // Esri sull'area effettivamente scaricata, alla scala della ripresa.
            $progress(75, 'Lettura della data reale delle immagini…');
            $metaBbox = (abs($rotation) >= 0.01) ? $bbox : ($result['bbox'] ?? $bbox);
            $imagery = null;
            $imageryError = null;
            try {
                $areaBbox = (abs($rotation) >= 0.01) ? $actualFetchedBbox : $metaBbox;
                $mpp = Capture::resolveMpp([
                    'meta_json' => json_encode(['bbox' => $metaBbox]),
                    'width' => $result['width'], 'height' => $result['height'],
                ]);
                $mppX = (float) ($mpp['mpp_x'] ?? 0);
                $imagery = $wayback
                    ? EsriWayback::imageryFor($wayback['release'], $areaBbox, $mppX)
                    : (self::confirmedImagery($knownImagery, $areaBbox, $mppX) ?? EsriImageryMetadata::query($areaBbox, $mppX));
            } catch (Throwable $e) {
                // Non deve far fallire il download: la data si può recuperare
                // in seguito (cli/refresh_esri_metadata.php o dalla vista di analisi).
                $imageryError = $e->getMessage();
            }

            $captureId = self::register(
                $result,
                $studyId,
                ImageryAttribution::esriCaptureLabel($imagery, $wayback['date'] ?? null),
                'esri',
                $imagery['dominant_date'] ?? null,
                $result['relative_path'],
                $result['width'],
                $result['height'],
                array_filter([
                    'bbox' => $metaBbox,
                    'esri_imagery' => $imagery,
                    'esri_imagery_error' => $imageryError,
                    'wayback' => $wayback ? [
                        'release' => $wayback['release'],
                        'release_date' => $wayback['date'],
                        'zoom' => $result['zoom'] ?? null,
                    ] : null,
                    'source' => $wayback ? 'esri-world-imagery-wayback' : 'esri-world-imagery', 'fetched_at' => date('c'),
                    'original' => $result['original'] ?? null,
                    'rotation' => abs($rotation) >= 0.01 ? $rotation : null,
                    'rotation_model' => abs($rotation) >= 0.01 ? ImageRotateCrop::ROTATION_MODEL : null,
                    'fetch_aabb' => abs($rotation) >= 0.01 ? $actualFetchedBbox : null,
                ], fn($v) => $v !== null)
            );
        }

        Study::touch($studyId);
        $progress(100, 'Ripresa salvata.');

        return [
            'capture_id' => $captureId,
            'relative_path' => $result['relative_path'],
            'width' => $result['width'],
            'height' => $result['height'],
        ];
    }

    private const PASS_DATETIME_RE = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/';

    /**
     * Il passaggio da scaricare: quello indicato (pass_datetime, scelto
     * dall'elenco "Cerca passaggi" o dal cron) oppure, dato un periodo, il
     * migliore del periodo — per Sentinel-2 il più recente con nuvole
     * sull'area entro la soglia, per Sentinel-1 il più recente (della
     * stessa orbita relativa, se indicata).
     */
    private static function resolvePass(string $source, array $params, array $rect): array
    {
        $isS1 = $source === 'sentinel1';
        $passDatetime = $params['pass_datetime'] ?? null;
        if ($passDatetime !== null && $passDatetime !== '') {
            if (!is_string($passDatetime) || !preg_match(self::PASS_DATETIME_RE, $passDatetime)) {
                throw new CaptureFetchException('Data/ora del passaggio non valida.');
            }
            if (strtotime($passDatetime) > time()) {
                throw new CaptureFetchException('Il passaggio indicato è nel futuro.');
            }
            // Dettagli del passaggio dal catalogo (satellite, orbita, nuvole).
            // Se il catalogo non risponde si scarica comunque, con la sola
            // data; se risponde e non lo conosce, il passaggio non esiste per
            // quest'area e fonte (es. un passaggio Sentinel-2 chiesto come
            // Sentinel-1): si salverebbe un'immagine vuota con una data precisa.
            try {
                $pass = ImageryCatalog::findPass($source, $rect, $passDatetime);
            } catch (Throwable $e) {
                return ['datetime' => $passDatetime, 'date' => substr($passDatetime, 0, 10)];
            }
            if (!$pass) {
                throw new CaptureFetchException('Passaggio non trovato nel catalogo ' . ($isS1 ? 'Sentinel-1' : 'Sentinel-2') . " per quest'area: ripeti la ricerca dei passaggi.", 404);
            }
            return $pass;
        }

        $dateFrom = $params['date_from'] ?? null;
        $dateTo = $params['date_to'] ?? null;
        if (!$dateFrom || !$dateTo) {
            throw new CaptureFetchException('Intervallo date mancante');
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dateFrom) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $dateTo)) {
            throw new CaptureFetchException('Formato data non valido.');
        }
        if (strtotime($dateFrom) > strtotime($dateTo)) {
            throw new CaptureFetchException('Intervallo date non valido: "Da data" (' . $dateFrom . ') deve essere precedente a "A data" (' . $dateTo . '). Controlla di non averle invertite.');
        }
        if (strtotime($dateTo) > time()) {
            throw new CaptureFetchException('Intervallo date non valido: "A data" (' . $dateTo . ') è nel futuro — Copernicus non ha ancora immagini per quella data.');
        }
        try {
            $found = $isS1 ? ImageryCatalog::sentinel1($rect, $dateFrom, $dateTo) : ImageryCatalog::sentinel2($rect, $dateFrom, $dateTo);
        } catch (RuntimeException $e) {
            throw new CaptureFetchException('Ricerca dei passaggi non riuscita: ' . $e->getMessage(), 502, $e);
        }
        $passes = $found['passes'];
        if (!$passes) {
            throw new CaptureFetchException('Nessun passaggio ' . ($isS1 ? 'Sentinel-1' : 'Sentinel-2') . " sull'area tra il $dateFrom e il $dateTo.", 404);
        }
        if ($isS1) {
            $orbit = isset($params['relative_orbit']) && $params['relative_orbit'] !== '' ? (int) $params['relative_orbit'] : null;
            $pass = ImageryCatalog::bestSentinel1($passes, $orbit);
            if (!$pass) {
                throw new CaptureFetchException("Nessun passaggio Sentinel-1 dell'orbita $orbit nel periodo.", 404);
            }
            return $pass;
        }
        $maxCloud = max(0, min(100, (int) ($params['max_cloud_coverage'] ?? 20))) / 100;
        $pass = ImageryCatalog::bestSentinel2($passes, $maxCloud);
        if (!$pass) {
            throw new CaptureFetchException(sprintf(
                "Nessuno dei %d passaggi Sentinel-2 tra il %s e il %s ha meno del %d%% di nuvole sull'area (o la copre per intero). Usa \"Cerca passaggi\" per vederli tutti, o alza la soglia.",
                count($passes), $dateFrom, $dateTo, (int) round($maxCloud * 100)
            ), 404);
        }
        return $pass;
    }

    /**
     * Il risultato dello scaricamento con l'immagine ritagliata sull'area
     * ruotata. Il file arrivato dalla fonte (tutta l'area di raccolta, che
     * racchiude il rettangolo ruotato) resta in archivio come originale: è il
     * solo che la fonte ha davvero consegnato, il ritaglio è una nostra
     * elaborazione (vedi Custody).
     */
    private static function rotated(array $result, array $fetchedBbox, array $rect, float $rotation): array
    {
        $cropped = self::applyRotationToStoredImage($result['relative_path'], $fetchedBbox, $rect, $rotation);
        $size = @getimagesize(Config::storageRoot() . '/' . $result['relative_path']);
        $result['original'] = [
            'relative_path' => $result['relative_path'],
            'bbox' => array_map('floatval', $fetchedBbox),
            'width' => $size[0] ?? null,
            'height' => $size[1] ?? null,
        ];
        return array_merge($result, $cropped);
    }

    /**
     * Applica il ritaglio ruotato (vedi ImageRotateCrop) a un file già salvato
     * dal servizio Python nello storage condiviso e scrive il risultato in un
     * file nuovo; quello di partenza non si tocca.
     */
    private static function applyRotationToStoredImage(string $relativePath, array $fetchedBboxActual, array $rect, float $rotation): array
    {
        $storageRoot = Config::storageRoot();
        $absPath = $storageRoot . '/' . $relativePath;
        $bytes = @file_get_contents($absPath);
        if ($bytes === false) {
            throw new RuntimeException("impossibile leggere \"$relativePath\" per il ritaglio ruotato");
        }
        $ext = strtolower(pathinfo($relativePath, PATHINFO_EXTENSION)) ?: 'png';
        $format = $ext === 'png' ? 'png' : 'jpg';
        // Nessuna dimensione forzata: il ritaglio finale mantiene sempre il
        // vero rapporto d'aspetto di $rect (vedi ImageRotateCrop::rotateAndCrop),
        // altrimenti risulterebbe visibilmente distorto su aree non quadrate.
        $croppedBytes = ImageRotateCrop::rotateAndCrop($bytes, $format, $fetchedBboxActual, $rect, $rotation);
        $newRelative = 'raw/' . bin2hex(random_bytes(8)) . '.' . $ext;
        if (@file_put_contents($storageRoot . '/' . $newRelative, $croppedBytes) !== strlen($croppedBytes)) {
            @unlink($storageRoot . '/' . $newRelative);
            throw new RuntimeException('scrittura del ritaglio non riuscita (disco pieno o permessi)');
        }
        $size = getimagesizefromstring($croppedBytes);
        return ['relative_path' => $newRelative, 'width' => $size[0], 'height' => $size[1]];
    }
}
