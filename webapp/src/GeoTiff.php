<?php

/**
 * GeoTIFF: import come ripresa dello studio ed export di una ripresa o dei
 * risultati di un confronto (vedi core/geotiff.py nel servizio di analisi).
 *
 * All'import il file consegnato si conserva com'è, come originale della fonte
 * nella catena di custodia: la ripresa su cui si lavora ne è una copia a 8 bit
 * sulla griglia comune.
 */
final class GeoTiff
{
    private const IMPORT_TIMEOUT = 900;

    /**
     * Lavoro in background 'import_geotiff' (vedi Job).
     *
     * @param array $p study_id, upload_id, filename; facoltativi label,
     *   capture_date, attribution, crop (solo l'area dello studio), epsg,
     *   bands ("3,2,1"), nir_band. Se l'import non riesce il file caricato
     *   resta (un giorno, vedi TileImporter::purgeStale): spesso manca solo il
     *   codice EPSG, e non serve rimandare gigabyte.
     * @return array{capture_id:int, relative_path:string, width:int, height:int}
     */
    public static function run(array $p, ?callable $progress = null): array
    {
        $progress = $progress ?? fn() => null;
        $upload = TileImporter::uploadPath((string) ($p['upload_id'] ?? ''));
        $created = [];
        try {
            $study = Study::find((int) ($p['study_id'] ?? 0));
            if (!$study) {
                throw new RuntimeException('Studio non trovato');
            }
            TileImporter::assertComplete($upload, $p['size'] ?? null);
            $captureDate = TileSources::captureDate($p['capture_date'] ?? null);
            $request = ['relative_path' => 'imports/' . basename($upload)] + self::options($p);
            if (!empty($p['crop'])) {
                $bbox = json_decode($study['bbox_json'] ?? '', true);
                if (!is_array($bbox) || count($bbox) !== 4) {
                    throw new RuntimeException('Lo studio non ha un\'area: importa il file intero.');
                }
                $request['bbox'] = array_map('floatval', $bbox);
            }

            $progress(15, 'Lettura del GeoTIFF e conversione delle coordinate…');
            $result = self::engine('/geo/import', $request, self::IMPORT_TIMEOUT);
            $created = array_filter([$result['relative_path'], $result['nir_relative_path'] ?? null]);

            $progress(85, 'Salvataggio dell\'originale e della ripresa…');
            $info = $result['geotiff'];
            $filename = mb_substr(basename((string) ($p['filename'] ?? 'raster.tif')), 0, 120);
            $captureDate ??= self::validDate($info['acquisition_date'] ?? null);
            $attribution = trim(mb_substr(trim((string) ($p['attribution'] ?? '')) ?: (string) ($info['attribution'] ?? ''), 0, 200));
            $label = trim(mb_substr(trim((string) ($p['label'] ?? '')), 0, 200))
                ?: pathinfo($filename, PATHINFO_FILENAME) . ' — ' . ($captureDate ? 'immagine del ' . format_date_it($captureDate) : 'data immagine non nota');

            // Accanto alla copia di lavoro, con lo stesso nome.
            $original = preg_replace('/\.\w+$/', '_fonte.tif', $result['relative_path']);
            if (!rename($upload, Config::storageRoot() . '/' . $original)) {
                throw new RuntimeException('Il file originale non si riesce ad archiviare.');
            }
            $created[] = $original;

            $captureId = CaptureStore::create((int) $study['id'], $label, 'upload', $captureDate, $result['relative_path'],
                (int) $result['width'], (int) $result['height'], array_filter([
                    'bbox' => $result['bbox'],
                    'attribution' => $attribution !== '' ? $attribution : null,
                    'geotiff' => ['filename' => $filename] + array_filter($info, fn($v) => $v !== null && $v !== ''),
                    'nir_relative_path' => $result['nir_relative_path'] ?? null,
                    'nir_gain' => !empty($result['nir_relative_path']) ? ($info['nir_gain'] ?? null) : null,
                    'original' => [
                        'relative_path' => $original,
                        'width' => (int) $info['source_width'],
                        'height' => (int) $info['source_height'],
                    ],
                    'fetched_at' => date('c'),
                ], fn($v) => $v !== null));
            $created = [];
            Study::touch((int) $study['id']);
            return [
                'capture_id' => $captureId,
                'relative_path' => $result['relative_path'],
                'width' => (int) $result['width'],
                'height' => (int) $result['height'],
            ];
        } finally {
            foreach ($created as $file) { // import interrotto a metà
                @unlink(Config::storageRoot() . '/' . $file);
            }
        }
    }

    /**
     * Un rifiuto motivato del motore ("indica il codice EPSG") è un messaggio
     * per l'analista: arriva senza il preambolo tecnico.
     */
    private static function engine(string $path, array $payload, int $timeout): array
    {
        try {
            return (new PythonServiceClient())->post($path, $payload, $timeout);
        } catch (PythonServiceException $e) {
            throw new PythonServiceException(preg_replace('/^Servizio di analisi ha risposto 400: /', '', $e->getMessage()), 0, $e);
        }
    }

    /** Opzioni avanzate del modulo, validate. @throws InvalidArgumentException */
    private static function options(array $p): array
    {
        $out = [];
        $epsg = preg_replace('/^EPSG:/i', '', trim((string) ($p['epsg'] ?? '')));
        if ($epsg !== '') {
            if (!preg_match('/^\d{4,6}$/', $epsg)) {
                throw new InvalidArgumentException('Codice EPSG non valido: per esempio 32632 o 3003.');
            }
            $out['epsg'] = (int) $epsg;
        }
        $bands = preg_replace('/\s+/', '', (string) ($p['bands'] ?? ''));
        if ($bands !== '') {
            if (!preg_match('/^[1-9]\d?(,[1-9]\d?,[1-9]\d?)?$/', $bands)) {
                throw new InvalidArgumentException('Bande non valide: indica rosso, verde e blu separati da virgole (per esempio 3,2,1) o una banda sola.');
            }
            $out['bands'] = array_map('intval', explode(',', $bands));
        }
        $nir = trim((string) ($p['nir_band'] ?? ''));
        if ($nir !== '') {
            if (!preg_match('/^[1-9]\d?$/', $nir)) {
                throw new InvalidArgumentException('Banda infrarossa non valida.');
            }
            $out['nir_band'] = (int) $nir;
        }
        return $out;
    }

    /** Una data scritta nel file vale solo se è plausibile. */
    private static function validDate(?string $raw): ?string
    {
        try {
            return TileSources::captureDate($raw);
        } catch (InvalidArgumentException $e) {
            return null;
        }
    }

    /**
     * GeoTIFF di un'immagine nella griglia di una ripresa. Il file è
     * temporaneo, in processed/: lo elimina chi lo chiede dopo averlo inviato.
     *
     * @param array $capture Ripresa che dà la georeferenza.
     * @param string|null $relativePath Immagine; null = quella della ripresa.
     * @param array|null $credited Ripresa di cui citare data e fonte, se non è
     *   la stessa (la B di un confronto, che sta nella griglia di A).
     * @return string Percorso relativo allo storage.
     * @throws RuntimeException se la ripresa non ha coordinate proprie.
     */
    public static function export(array $capture, ?string $relativePath = null, ?string $description = null, ?array $credited = null): string
    {
        // Solo la georeferenza vera: l'area dello studio, che per KML e GeoJSON
        // è un ripiego dichiarato, in un raster passerebbe per esatta.
        $affine = Geo::affine(Capture::resolveGeoRef($capture));
        if (!$affine) {
            throw new RuntimeException('Questa ripresa non ha coordinate proprie: non se ne può fare un GeoTIFF.');
        }
        $relativePath ??= $capture['relative_path'];
        $credited ??= $capture;
        $info = ImageryAttribution::forCapture($credited);
        $fp = Custody::fingerprint($relativePath);
        $result = self::engine('/geo/export', [
            'relative_path' => $relativePath,
            'affine' => $affine,
            'tags' => (object) array_filter([
                'TIFFTAG_SOFTWARE' => 'OrbitalEye',
                'TIFFTAG_IMAGEDESCRIPTION' => $description ?? ($capture['label'] ?: ('Ripresa #' . $capture['id'])),
                'TIFFTAG_COPYRIGHT' => preg_replace('/^Fonte:\s*/', '', (string) $info['credit']),
                'ACQUISITION_DATE' => $info['date'] ?? $credited['capture_date'],
                'SOURCE_SHA256' => $fp['sha256'] ?? null,
            ], fn($v) => (string) ($v ?? '') !== ''),
        ], 180);
        return $result['relative_path'];
    }
}
