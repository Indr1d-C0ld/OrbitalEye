<?php

final class Capture
{
    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT * FROM captures WHERE study_id = :id ORDER BY capture_date ASC, created_at ASC'
        );
        $stmt->execute([':id' => $studyId]);
        return $stmt->fetchAll();
    }

    /** Nome leggibile della fonte di una ripresa (miniature, elenchi). */
    public static function sourceLabel(array $capture): string
    {
        $meta = json_decode($capture['meta_json'] ?? '', true);
        if (!empty($meta['wayback'])) {
            return 'Esri Wayback';
        }
        if (!empty($meta['tile_source']['name'])) {
            return (string) $meta['tile_source']['name'];
        }
        return [
            'esri' => 'Esri',
            'sentinelhub' => 'Sentinel-2',
            'sentinel1' => 'Sentinel-1 SAR',
            'tiles' => 'archivio di tasselli',
            'upload' => 'caricata',
            'processed' => 'elaborata',
        ][$capture['source'] ?? ''] ?? (string) ($capture['source'] ?? '');
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM captures WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function create(
        int $studyId,
        ?string $label,
        string $source,
        ?string $captureDate,
        string $relativePath,
        ?int $width,
        ?int $height,
        ?array $meta = null
    ): int {
        $stmt = Database::get()->prepare(
            'INSERT INTO captures (study_id, label, source, capture_date, relative_path, width, height, meta_json)
             VALUES (:sid, :label, :source, :date, :path, :w, :h, :meta)'
        );
        $stmt->execute([
            ':sid' => $studyId,
            ':label' => $label,
            ':source' => $source,
            ':date' => $captureDate,
            ':path' => $relativePath,
            ':w' => $width,
            ':h' => $height,
            ':meta' => $meta ? json_encode($meta) : null,
        ]);
        $id = (int) Database::get()->lastInsertId();
        // Impronte SHA-256 dei file (vedi Custody). Se il registro non si può
        // scrivere la ripresa resta valida: la riprende Custody::backfill, che
        // la segna come registrata dopo.
        try {
            Custody::recordCreation($id);
        } catch (Throwable $e) {
            error_log("OrbitalEye: impronta della ripresa $id non registrata: " . $e->getMessage());
        }
        return $id;
    }

    private static function haversineMeters(float $lat1, float $lon1, float $lat2, float $lon2): float
    {
        $earthR = 6371000.0;
        $toRad = fn (float $d): float => $d * M_PI / 180;
        $dLat = $toRad($lat2 - $lat1);
        $dLon = $toRad($lon2 - $lon1);
        $a = sin($dLat / 2) ** 2 + cos($toRad($lat1)) * cos($toRad($lat2)) * sin($dLon / 2) ** 2;
        return 2 * $earthR * atan2(sqrt($a), sqrt(1 - $a));
    }

    /**
     * Risolve la scala reale (metri/pixel, per asse) di una ripresa, per
     * poterla ereditare in una ripresa DERIVATA (salvata/migliorata/
     * ritagliata da questa) che mantiene la stessa densità di pixel — nessun
     * ridimensionamento in nessuno di questi passaggi, quindi mpp_x/mpp_y
     * restano validi identici. Bug corretto qui: prima le riprese derivate
     * (upload_capture.php/enhance_capture.php) non ereditavano alcuna
     * informazione di scala, e la vista di analisi ricadeva sulla bbox
     * GENERICA dello studio — corretta solo per la ripresa scaricata
     * originale, sbagliata (spesso di molto, soprattutto per un ritaglio
     * molto più piccolo dell'area intera) per qualunque derivata.
     *
     * Ordine di risoluzione:
     * 1) mpp_x/mpp_y già risolti nel meta (la ripresa è a sua volta una
     *    derivata che li aveva già ereditati).
     * 2) bbox propria nel meta (ripresa scaricata direttamente da Esri/
     *    Sentinel Hub con area nota).
     * Non ricade MAI sulla bbox generica dello studio qui: non c'è garanzia
     * che corrisponda ancora all'area/alle dimensioni pixel effettive di
     * una ripresa derivata (quella logica, quando ha senso, resta solo nel
     * fallback finale usato dalla vista di analisi per riprese originali
     * che non hanno mai avuto una propria bbox).
     */
    public static function resolveMpp(array $capture): ?array
    {
        $meta = json_decode($capture['meta_json'] ?? '', true);
        if (!is_array($meta)) {
            return null;
        }
        if (isset($meta['mpp_x'], $meta['mpp_y'])) {
            return ['mpp_x' => (float) $meta['mpp_x'], 'mpp_y' => (float) $meta['mpp_y']];
        }
        if (!empty($meta['bbox']) && is_array($meta['bbox']) && count($meta['bbox']) === 4
            && !empty($capture['width']) && !empty($capture['height'])
        ) {
            [$minLon, $minLat, $maxLon, $maxLat] = array_map('floatval', $meta['bbox']);
            $centerLat = ($minLat + $maxLat) / 2;
            $centerLon = ($minLon + $maxLon) / 2;
            $widthM = self::haversineMeters($centerLat, $minLon, $centerLat, $maxLon);
            $heightM = self::haversineMeters($minLat, $centerLon, $maxLat, $centerLon);
            return ['mpp_x' => $widthM / (int) $capture['width'], 'mpp_y' => $heightM / (int) $capture['height']];
        }
        return null;
    }

    /**
     * Rapporto fra larghezza e altezza a terra di un pixel (mpp_x / mpp_y) se
     * l'immagine è deformata, null se i pixel sono già quadrati o la scala non
     * è nota.
     *
     * Le riprese scaricate prima di ImageGrid hanno pixel quadrati in gradi, non
     * in metri: il file resta com'è (è il documento originale, e misure,
     * annotazioni e rilevamenti vi si riferiscono), e le proporzioni si
     * correggono quando lo si mostra (displayStyle) o lo si pubblica
     * (PublicationComposer::metric).
     */
    public static function pixelAspect(array $capture): ?float
    {
        $mpp = self::resolveMpp($capture);
        if (!$mpp || $mpp['mpp_x'] <= 0 || $mpp['mpp_y'] <= 0) {
            return null;
        }
        // Ruotata nello spazio dei gradi (vecchio modello, vedi
        // ImageRotateCrop): la deformazione è obliqua, uno stiramento lungo gli
        // assi dell'immagine non la corregge.
        $geo = self::resolveGeoRef($capture);
        if ($geo && abs($geo['rotation']) >= 0.01 && $geo['rotation_model'] !== ImageRotateCrop::ROTATION_MODEL) {
            return null;
        }
        $r = $mpp['mpp_x'] / $mpp['mpp_y'];
        return abs($r - 1) < 0.01 ? null : $r;
    }

    /** Larghezza/altezza con cui mostrare l'immagine (o una vista nella sua
     * griglia, come i risultati di un confronto); null se va bene com'è. */
    public static function displayRatio(array $capture): ?float
    {
        $r = self::pixelAspect($capture);
        if (!$r || empty($capture['width']) || empty($capture['height'])) {
            return null;
        }
        return round((int) $capture['width'] * $r / (int) $capture['height'], 5);
    }

    /** displayRatio come stile CSS di un <img>, vuoto se non serve. */
    public static function displayStyle(?array $capture): string
    {
        $r = $capture ? self::displayRatio($capture) : null;
        return $r ? sprintf('aspect-ratio:%.5F;object-fit:fill;', $r) : '';
    }

    /** Ripresa Sentinel-2, o una sua copia o ritaglio. */
    public static function isSentinel2(array $capture): bool
    {
        foreach (self::chain($capture) as [$c]) {
            if (($c['source'] ?? '') === 'sentinelhub') {
                return true;
            }
        }
        return false;
    }

    /**
     * La ripresa da cui questa deriva, null se è un'originale. Se è stata
     * eliminata si usa ciò che ne è stato conservato (vedi delete): provenienza,
     * data, risoluzione e scala di una copia non devono sparire con l'originale.
     */
    public static function source(array $capture): ?array
    {
        $meta = json_decode($capture['meta_json'] ?? '', true) ?: [];
        if (empty($meta['source_capture_id'])) {
            return null;
        }
        $id = (int) $meta['source_capture_id'];
        $kept = $meta['deleted_source'] ?? null;
        return self::find($id) ?? (is_array($kept) ? [
            'id' => $id,
            'study_id' => $capture['study_id'] ?? null,
            'label' => $kept['label'] ?? null,
            'source' => $kept['source'] ?? '',
            'capture_date' => $kept['capture_date'] ?? null,
            'relative_path' => null,
            'width' => $kept['width'] ?? null,
            'height' => $kept['height'] ?? null,
            'meta_json' => json_encode($kept['meta'] ?? []),
        ] : null);
    }

    /** La ripresa e le sue sorgenti, dalla più vicina: [ripresa, metadati decodificati]. */
    public static function chain(array $capture): array
    {
        $out = [];
        for ($c = $capture; $c && !isset($out[(int) ($c['id'] ?? 0)]); $c = self::source($c)) {
            $out[(int) ($c['id'] ?? 0)] = [$c, json_decode($c['meta_json'] ?? '', true) ?: []];
        }
        return array_values($out);
    }

    /**
     * Metadati Esri letti dal servizio, con la data e l'etichetta che ne
     * vengono. Fra la lettura della ripresa e la risposta del servizio passano
     * secondi: si scrive solo il campo suo, e l'etichetta solo se è ancora
     * quella letta allora. Riscrivere tutto cancellava le modifiche altrui.
     * @return bool false se la ripresa non c'è più
     */
    public static function saveEsriImagery(array $capture, array $imagery, ?string $newLabel): bool
    {
        $stmt = Database::get()->prepare(
            "UPDATE captures SET meta_json = json_remove(json_set(CASE WHEN json_valid(meta_json) THEN meta_json ELSE '{}' END, '$.esri_imagery', json(:m)), '$.esri_imagery_error'),
                capture_date = :d, label = CASE WHEN label IS :old THEN :new ELSE label END WHERE id = :id"
        );
        $stmt->execute([':m' => json_encode($imagery, JSON_INVALID_UTF8_SUBSTITUTE), ':d' => $imagery['dominant_date'], ':old' => $capture['label'], ':new' => $newLabel, ':id' => $capture['id']]);
        return $stmt->rowCount() === 1;
    }

    /** Conserva nelle riprese derivate ciò che serve della sorgente che sta per
     * essere eliminata (vedi source). */
    private static function keepInDerived(array $capture): void
    {
        $meta = json_decode($capture['meta_json'] ?? '', true) ?: [];
        unset($meta['nir_relative_path'], $meta['swir_relative_path'], $meta['original']); // file eliminati con lei
        $kept = [
            'label' => $capture['label'], 'source' => $capture['source'], 'capture_date' => $capture['capture_date'],
            'width' => $capture['width'], 'height' => $capture['height'], 'meta' => $meta,
        ];
        // json_insert: chi ha già la sua (una copia di una copia) la tiene.
        Database::get()->prepare(
            "UPDATE captures SET meta_json = json_insert(meta_json, '$.deleted_source', json(:k))
             WHERE id != :id AND CASE WHEN json_valid(meta_json) THEN CAST(json_extract(meta_json, '$.source_capture_id') AS INTEGER) = :id END"
        )->execute([':k' => json_encode($kept, JSON_INVALID_UTF8_SUBSTITUTE), ':id' => (int) $capture['id']]);
    }

    /** Risoluzione del sensore in metri (dai metadati della fonte), null se non nota. */
    public static function sensorResolution(array $capture): ?float
    {
        foreach (self::chain($capture) as [$c, $meta]) {
            $res = (float) ($meta['esri_imagery']['acquisitions'][0]['resolution_m'] ?? 0);
            if ($res > 0) {
                return $res;
            }
            if (in_array($c['source'] ?? '', ['sentinelhub', 'sentinel1'], true)) {
                return 10.0;
            }
        }
        return null;
    }

    /**
     * Dettaglio reale della ripresa, in metri: il maggiore fra il pixel e il
     * sensore. Un'area Esri senza immagini ad alta risoluzione scaricata a 0,5
     * m/pixel è un ingrandimento di foto a 15 m, e come tale va trattata.
     *
     * @param array|null $mpp scala già risolta (es. Detection::resolveMpp)
     */
    public static function effectiveResolution(array $capture, ?array $mpp = null): ?float
    {
        $mpp = $mpp ?? self::resolveMpp($capture);
        $pixel = $mpp ? ($mpp['mpp_x'] + $mpp['mpp_y']) / 2 : null;
        $sensor = self::sensorResolution($capture);
        return $pixel === null ? $sensor : max($pixel, $sensor ?? 0.0);
    }

    /**
     * File con le nuvole di una ripresa Sentinel-2 (la coppia Rosso+NIR, vedi
     * python-service/app/core/clouds.py): il proprio o, per una copia a
     * immagine intera, quello della sorgente. Null se non c'è.
     */
    public static function cloudPath(array $capture): ?string
    {
        return self::bands($capture)['nir'] ?? null;
    }

    /**
     * Bande scaricate insieme a una ripresa Sentinel-2, sue o della sorgente
     * se è una copia a immagine intera (un ritaglio non le ha: hanno un'altra
     * griglia). Null se non ce ne sono.
     *
     * @return array{green:?string, nir:?string, nir_gain:?float, swir:?string}|null
     *   green: il vero colore da cui vengono, prima di eventuali filtri
     */
    public static function bands(array $capture): ?array
    {
        foreach (self::chain($capture) as [$c, $meta]) {
            if (!empty($meta['crop']) || (int) $c['width'] !== (int) $capture['width'] || (int) $c['height'] !== (int) $capture['height']) {
                return null;
            }
            if (!empty($meta['nir_relative_path']) || !empty($meta['swir_relative_path'])) {
                return [
                    'green' => $c['relative_path'],
                    'nir' => isset($meta['nir_relative_path']) ? (string) $meta['nir_relative_path'] : null,
                    'nir_gain' => isset($meta['nir_gain']) ? (float) $meta['nir_gain'] : null,
                    'swir' => isset($meta['swir_relative_path']) ? (string) $meta['swir_relative_path'] : null,
                ];
            }
        }
        return null;
    }

    /**
     * Riferimento geografico di una ripresa: ['bbox' => [minLon,minLat,
     * maxLon,maxLat], 'rotation' => gradi, 'rotation_model' => ...], oppure
     * null se non è noto.
     *
     * Per una ripresa derivata creata prima che il riferimento venisse
     * copiato nei suoi metadati si risale la catena source_capture_id fino a
     * una ripresa che lo possiede. Non si ricade MAI sulla bbox dello studio:
     * per una copia migliorata o un ritaglio quella bbox non descrive l'area
     * dei pixel, e gli export KML/GeoJSON finivano spostati anche di
     * chilometri (vedi api/export_geo.php).
     */
    public static function resolveGeoRef(array $capture): ?array
    {
        $seen = [];
        while ($capture && !isset($seen[(int) $capture['id']])) {
            $seen[(int) $capture['id']] = true;
            $meta = json_decode($capture['meta_json'] ?? '', true);
            if (!is_array($meta)) {
                return null;
            }
            if (!empty($meta['bbox']) && is_array($meta['bbox']) && count($meta['bbox']) === 4) {
                return [
                    'bbox' => array_map('floatval', $meta['bbox']),
                    'rotation' => (float) ($meta['rotation'] ?? 0),
                    'rotation_model' => $meta['rotation_model'] ?? null,
                ];
            }
            if (empty($meta['source_capture_id'])) {
                return null;
            }
            // Solo le derivate "a immagine intera" condividono la griglia della
            // sorgente: si riconoscono dalle dimensioni identiche. Un vecchio
            // ritaglio (dimensioni diverse, nessuna bbox propria) non è
            // georeferenziabile e viene lasciato tale, invece di ereditare per
            // errore l'area dell'intera sorgente.
            $source = self::source($capture);
            if (!$source || (int) $source['width'] !== (int) $capture['width']
                || (int) $source['height'] !== (int) $capture['height']) {
                return null;
            }
            $capture = $source;
        }
        return null;
    }

    /**
     * Metadati geografici da assegnare a una ripresa derivata da $source:
     * la stessa area (copie a immagine intera) o, se $crop è indicato, l'area
     * esatta del ritaglio.
     *
     * @param array|null $crop Ritaglio in frazioni dell'immagine sorgente:
     *   ['x' => ..., 'y' => ..., 'w' => ..., 'h' => ...], origine in alto a sinistra.
     */
    public static function geoMetaForDerived(array $source, ?array $crop = null): array
    {
        $geo = self::resolveGeoRef($source);
        if (!$geo) {
            return [];
        }
        $meta = [];
        if ($geo['rotation'] && abs($geo['rotation']) >= 0.01) {
            $meta['rotation'] = $geo['rotation'];
            if ($geo['rotation_model']) {
                $meta['rotation_model'] = $geo['rotation_model'];
            }
        }
        if (!$crop) {
            $meta['bbox'] = $geo['bbox'];
            return $meta;
        }
        // Rettangolo "di base" del ritaglio: centrato nel centro del
        // ritaglio, con la stessa rotazione della sorgente e lati pari a
        // quelli del ritaglio (nel sistema ruotato della sorgente).
        [$fx, $fy, $fw, $fh] = [$crop['x'], $crop['y'], $crop['w'], $crop['h']];
        [$cLon, $cLat] = self::fracToLonLat($geo, $fx + $fw / 2, $fy + $fh / 2);
        [$minLon, $minLat, $maxLon, $maxLat] = $geo['bbox'];
        $halfLon = ($maxLon - $minLon) * $fw / 2;
        $halfLat = ($maxLat - $minLat) * $fh / 2;
        $meta['bbox'] = [$cLon - $halfLon, $cLat - $halfLat, $cLon + $halfLon, $cLat + $halfLat];
        $meta['crop'] = ['x' => $fx, 'y' => $fy, 'w' => $fw, 'h' => $fh];
        return $meta;
    }

    /**
     * Converte un punto dell'immagine (frazioni 0..1, origine in alto a
     * sinistra) in [lon, lat], dato il riferimento di resolveGeoRef().
     *
     * Ripresa non ruotata: interpolazione lineare sulla bbox (le immagini
     * sono equirettangolari). Ripresa ruotata: il punto viene riportato nel
     * sistema del rettangolo di base e ruotato attorno al suo centro, nello
     * stesso spazio in cui è stata ruotata l'immagine — metrico per le
     * riprese attuali (vedi ImageRotateCrop), dei gradi per quelle più
     * vecchie. In entrambi i casi il risultato è esatto, non approssimato.
     */
    public static function fracToLonLat(array $geo, float $fx, float $fy): array
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $geo['bbox'];
        $rotation = (float) ($geo['rotation'] ?? 0);
        if (abs($rotation) < 0.01) {
            return [$minLon + $fx * ($maxLon - $minLon), $maxLat - $fy * ($maxLat - $minLat)];
        }
        $cLon = ($minLon + $maxLon) / 2;
        $cLat = ($minLat + $maxLat) / 2;
        $k = ($geo['rotation_model'] ?? null) === ImageRotateCrop::ROTATION_MODEL
            ? ImageRotateCrop::lonScale($cLat)
            : 1.0;
        // Coordinate "schermo" (x verso est, y verso sud) nel sistema del
        // rettangolo di base, in unità di latitudine.
        $ex = ($fx - 0.5) * ($maxLon - $minLon) * $k;
        $ey = ($fy - 0.5) * ($maxLat - $minLat);
        $t = deg2rad($rotation); // positivo = orario, come sulla mappa
        $x = $ex * cos($t) - $ey * sin($t);
        $y = $ex * sin($t) + $ey * cos($t);
        return [$cLon + $x / $k, $cLat - $y];
    }

    /**
     * Inverso di fracToLonLat(): il punto [lon, lat] in frazioni
     * dell'immagine (0..1 dentro l'immagine, fuori se il punto cade fuori).
     * Usato per allineare due riprese dalle coordinate (ComparisonRunner).
     */
    public static function lonLatToFrac(array $geo, float $lon, float $lat): array
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $geo['bbox'];
        $rotation = (float) ($geo['rotation'] ?? 0);
        if (abs($rotation) < 0.01) {
            return [($lon - $minLon) / ($maxLon - $minLon), ($maxLat - $lat) / ($maxLat - $minLat)];
        }
        $cLon = ($minLon + $maxLon) / 2;
        $cLat = ($minLat + $maxLat) / 2;
        $k = ($geo['rotation_model'] ?? null) === ImageRotateCrop::ROTATION_MODEL
            ? ImageRotateCrop::lonScale($cLat)
            : 1.0;
        $x = ($lon - $cLon) * $k;
        $y = $cLat - $lat;
        $t = deg2rad($rotation);
        $ex = $x * cos($t) + $y * sin($t);
        $ey = -$x * sin($t) + $y * cos($t);
        return [$ex / (($maxLon - $minLon) * $k) + 0.5, $ey / ($maxLat - $minLat) + 0.5];
    }

    /**
     * Da frazioni dell'immagine a gradi come sei coefficienti: lon = a + b·fx +
     * c·fy, lat = d + e·fx + f·fy. È la stessa trasformazione di fracToLonLat
     * (lineare in entrambi i modelli di rotazione), nella forma che serve al
     * browser (geo-bar.js) e ai GeoTIFF.
     *
     * @return float[]|null [a, b, c, d, e, f]
     */
    public static function affine(?array $geo): ?array
    {
        if (!$geo) {
            return null;
        }
        [$lon0, $lat0] = self::fracToLonLat($geo, 0.0, 0.0);
        [$lonX, $latX] = self::fracToLonLat($geo, 1.0, 0.0);
        [$lonY, $latY] = self::fracToLonLat($geo, 0.0, 1.0);
        return [$lon0, $lonX - $lon0, $lonY - $lon0, $lat0, $latX - $lat0, $latY - $lat0];
    }

    /**
     * Tutti i file su disco che appartengono a una ripresa: l'immagine
     * principale, le bande scaricate con lei (Rosso+NIR e onde corte) e gli
     * originali della fonte conservati a parte (vedi Custody::filesOf).
     * Ciò che non compare qui non viene mai eliminato.
     *
     * @param array $capture Riga della tabella captures.
     * @return string[] Percorsi relativi allo storage root.
     */
    public static function ownedFiles(array $capture): array
    {
        return array_values(Custody::filesOf($capture));
    }

    /**
     * Elimina dal disco i file di una ripresa, saltando quelli ancora
     * referenziati da un'altra riga (lo stesso file processed/ può essere
     * stato salvato come più riprese: vedi api/save_enhanced_capture.php).
     * Senza questo controllo, eliminarne una lasciava le altre a puntare a
     * un file inesistente.
     *
     * @param int[] $ignoreCaptureIds Righe da non considerare come
     *   "referenti" perché sono esse stesse in corso di eliminazione.
     */
    public static function deleteOwnedFiles(array $capture, array $ignoreCaptureIds = []): void
    {
        $root = Config::storageRoot();
        $ignore = array_map('intval', $ignoreCaptureIds);
        $ignore[] = (int) $capture['id'];
        $placeholders = implode(',', array_fill(0, count($ignore), '?'));

        foreach (self::ownedFiles($capture) as $relative) {
            $stmt = Database::get()->prepare(
                "SELECT COUNT(*) FROM captures
                 WHERE relative_path = ? AND id NOT IN ($placeholders)"
            );
            $stmt->execute(array_merge([$relative], $ignore));
            if ((int) $stmt->fetchColumn() > 0) {
                continue; // ancora in uso da un'altra ripresa
            }
            $full = $root . '/' . $relative;
            if (is_file($full)) {
                @unlink($full);
            }
        }
    }

    /** Restituisce i confronti (id, result_paths_json) che verranno
     * eliminati in cascata insieme a questa ripresa (FK ON DELETE CASCADE su
     * capture_a_id/capture_b_id), inclusi quelli salvati in libreria. */
    public static function linkedComparisons(int $id): array
    {
        $stmt = Database::get()->prepare(
            'SELECT id, title, is_saved_to_library, result_paths_json FROM comparisons
             WHERE capture_a_id = :id OR capture_b_id = :id'
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetchAll();
    }

    public static function delete(int $id): void
    {
        $capture = self::find($id);
        if (!$capture) {
            return;
        }

        // I confronti che usano questa ripresa verranno eliminati in cascata
        // dal DB (FK ON DELETE CASCADE): i loro file si leggono adesso, finché le
        // righe dicono quali sono, o resterebbero orfani in storage/results/.
        $results = array_column(self::linkedComparisons($id), 'result_paths_json');

        // Prima il database, tutto o niente, poi i file: al contrario una
        // verifica in corso li troverebbe mancanti, e lo scriverebbe nel
        // registro; e se il database rifiuta (disco pieno, occupato) ripresa e
        // confronti resterebbero, ma senza immagini.
        Database::atomic(function () use ($capture, $id) {
            self::keepInDerived($capture);
            Custody::recordDeletion($capture);
            Database::get()->prepare('DELETE FROM captures WHERE id = :id')->execute([':id' => $id]);
        });
        foreach ($results as $paths) {
            Comparison::deleteResultFiles($paths);
        }
        self::deleteOwnedFiles($capture);
    }
}
