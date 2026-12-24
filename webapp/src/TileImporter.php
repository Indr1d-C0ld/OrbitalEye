<?php

/**
 * Import di un archivio di tasselli (MBTiles o ZIP con z/x/y, come quelli di
 * MapTilesDownloader) come ripresa georiferita dello studio.
 *
 * L'archivio può pesare molto più del limite di caricamento di PHP: il browser
 * lo invia a pezzi (api/import_tiles.php), qui ricomposti in storage/imports/,
 * cartella che media.php non serve. Il servizio di analisi ne ricava
 * l'immagine (vedi import_archive in tiles_client.py), poi il file si elimina.
 */
final class TileImporter
{
    private const MAX_BYTES = 2147483648;
    private const STALE_SECONDS = 86400;
    private const FETCH_TIMEOUT = 600;

    private static function dir(): string
    {
        $dir = Config::storageRoot() . '/imports';
        if (!is_dir($dir)) {
            mkdir($dir, 0770, true);
        }
        return $dir;
    }

    /** File di un caricamento in corso. @throws InvalidArgumentException */
    public static function uploadPath(string $uploadId): string
    {
        if (!preg_match('/^[0-9a-f]{32}$/', $uploadId)) {
            throw new InvalidArgumentException('Caricamento non valido.');
        }
        return self::dir() . '/' . $uploadId . '.upload';
    }

    /**
     * Aggiunge un pezzo. Il primo (offset 0, senza id) crea il caricamento e
     * ne controlla il formato, per non attendere gigabyte prima di rifiutarlo.
     *
     * @param string $kind 'tiles' (archivio di tasselli) o 'geotiff' (vedi GeoTiff).
     * @return array{upload_id:string, size:int}
     * @throws InvalidArgumentException Messaggio già pronto per l'utente.
     */
    public static function appendChunk(?string $uploadId, int $offset, string $chunkPath, string $kind = 'tiles'): array
    {
        $bytes = file_get_contents($chunkPath);
        if ($bytes === false || $bytes === '') {
            throw new InvalidArgumentException('Pezzo del file vuoto o illeggibile.');
        }
        if ($offset === 0) {
            self::purgeStale();
            $magic = $kind === 'geotiff'
                ? ["II*\0", "MM\0*", "II+\0", "MM\0+"]
                : ["SQLite format 3\0", "PK\x03\x04"];
            if (!array_filter($magic, fn($m) => str_starts_with($bytes, $m))) {
                throw new InvalidArgumentException($kind === 'geotiff'
                    ? 'Il file non è un TIFF.'
                    : 'Formato non riconosciuto: servono un file MBTiles o uno ZIP con cartelle z/x/y.');
            }
            $uploadId = bin2hex(random_bytes(16));
        }
        $path = self::uploadPath((string) $uploadId);
        $size = is_file($path) ? filesize($path) : 0;
        if ($offset !== $size) {
            throw new InvalidArgumentException('Caricamento fuori sequenza: riprova.');
        }
        if ($size + strlen($bytes) > self::MAX_BYTES) {
            @unlink($path);
            throw new InvalidArgumentException('File troppo grande (massimo 2 GB).');
        }
        if (@file_put_contents($path, $bytes, FILE_APPEND | LOCK_EX) !== strlen($bytes)) {
            // Disco pieno: via il pezzo scritto a metà, o il file resterebbe
            // tronco e verrebbe archiviato come originale.
            if (is_file($path) && ($h = @fopen($path, 'r+'))) {
                ftruncate($h, $size);
                fclose($h);
                clearstatcache(true, $path);
            }
            throw new InvalidArgumentException('Il server non riesce a scrivere il file: controlla lo spazio su disco.');
        }
        chmod($path, 0660);
        return ['upload_id' => (string) $uploadId, 'size' => $size + strlen($bytes)];
    }

    /** Il file è arrivato tutto? $size è la dimensione dichiarata dal browser. */
    public static function assertComplete(string $path, $size): void
    {
        clearstatcache(true, $path);
        if (!is_file($path)) {
            throw new RuntimeException('File caricato non trovato: ripeti il caricamento.');
        }
        if ($size !== null && (int) $size !== filesize($path)) {
            throw new RuntimeException('Il file è arrivato incompleto: ripeti il caricamento.');
        }
    }

    /** Elimina i caricamenti abbandonati (scheda chiusa a metà). */
    public static function purgeStale(): void
    {
        foreach (glob(self::dir() . '/*.upload') ?: [] as $file) {
            if (filemtime($file) < time() - self::STALE_SECONDS) {
                @unlink($file);
            }
        }
    }

    /**
     * Lavoro in background 'import_tiles' (vedi Job).
     *
     * @param array $p study_id, upload_id, filename; facoltativi zoom, label,
     *   capture_date, attribution.
     * @return array{capture_id:int, relative_path:string, width:int, height:int}
     */
    public static function run(array $p, ?callable $progress = null): array
    {
        $progress = $progress ?? fn() => null;
        $path = self::uploadPath((string) ($p['upload_id'] ?? ''));
        try {
            $studyId = (int) ($p['study_id'] ?? 0);
            if (!$studyId || !Study::find($studyId)) {
                throw new RuntimeException('Studio non trovato');
            }
            self::assertComplete($path, $p['size'] ?? null);
            $captureDate = TileSources::captureDate($p['capture_date'] ?? null);
            $zoom = isset($p['zoom']) && $p['zoom'] !== '' ? (int) $p['zoom'] : null;

            $progress(15, 'Lettura dei tasselli e composizione dell\'immagine…');
            $client = new PythonServiceClient();
            $result = $client->post('/fetch/tiles/import', array_filter([
                'relative_path' => 'imports/' . basename($path),
                'zoom' => $zoom,
            ], fn($v) => $v !== null), self::FETCH_TIMEOUT);

            $progress(90, 'Salvataggio della ripresa…');
            $filename = mb_substr(basename((string) ($p['filename'] ?? 'archivio')), 0, 120);
            $attribution = trim(mb_substr(trim((string) ($p['attribution'] ?? '')) ?: (string) ($result['attribution'] ?? ''), 0, 200));
            $label = trim(mb_substr(trim((string) ($p['label'] ?? '')), 0, 200))
                ?: ImageryAttribution::tileCaptureLabel($filename, $captureDate, (int) $result['zoom']);
            $captureId = Capture::create(
                $studyId,
                $label,
                'tiles',
                $captureDate,
                $result['relative_path'],
                (int) $result['width'],
                (int) $result['height'],
                array_filter([
                    'bbox' => $result['bbox'],
                    'attribution' => $attribution !== '' ? $attribution : null,
                    'source' => 'tile-archive',
                    'tile_archive' => [
                        'filename' => $filename,
                        'format' => $result['format'],
                        'zoom' => (int) $result['zoom'],
                        'zooms' => $result['zooms'],
                        'tiles' => (int) $result['tiles'],
                        'missing' => (int) $result['missing'],
                    ],
                    'fetched_at' => date('c'),
                ], fn($v) => $v !== null)
            );
            Study::touch($studyId);
            return [
                'capture_id' => $captureId,
                'relative_path' => $result['relative_path'],
                'width' => (int) $result['width'],
                'height' => (int) $result['height'],
            ];
        } finally {
            @unlink($path);
        }
    }
}
