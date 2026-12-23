<?php

/**
 * Rilevamenti automatici di oggetti su una ripresa (vedi schema.sql,
 * api/detect.php, python-service/app/core/detect.py). Per ripresa si tiene
 * solo l'ultima esecuzione: rieseguire con un'altra soglia la sostituisce.
 */
final class Detection
{
    /** Oltre questo numero di tipi alla pari le misure non dicono niente (vedi plausible). */
    private const MAX_PLAUSIBLE = 3;

    /** Lati della sagoma rispetto al riquadro: BOX_MIN_RATIO e BOX_MAX_RATIO in silhouette.py. */
    private const SILHOUETTE_MIN_RATIO = 0.75;
    private const SILHOUETTE_MAX_RATIO = 1.3;

    /** Risoluzione oltre la quale il modello non ha senso (addestrato fra
     * ~0,1 e ~1 m/pixel): a 10 m/pixel un aereo è qualche pixel. */
    public const MAX_MPP = 2.0;

    /** Classi che contano nello storico, nell'ordine di visualizzazione. */
    public const HISTORY_CLASSES = [
        'plane' => 'aerei',
        'helicopter' => 'elicotteri',
        'ship' => 'navi',
        'large vehicle' => 'veicoli grandi',
        'small vehicle' => 'veicoli piccoli',
    ];

    /**
     * Metri/pixel di una ripresa: i suoi (o ereditati) e, solo per una ripresa
     * SCARICATA prima che l'area venisse salvata nei metadati, quelli dell'area
     * dello studio. Mai per un'immagine caricata a mano: di quella non si sa
     * quale area copra, e la scala inventata finiva nelle misure e nel
     * rilevamento come "scala da coordinate geografiche". Usata dal rilevamento,
     * dallo storico e dalla vista di analisi, perché decidano allo stesso modo.
     *
     * @return array{mpp_x:float, mpp_y:float}|null
     */
    public static function resolveMpp(array $capture): ?array
    {
        $mpp = Capture::resolveMpp($capture);
        $meta = json_decode($capture['meta_json'] ?? '', true) ?: [];
        if (!$mpp && empty($meta['source_capture_id']) && in_array($capture['source'] ?? '', ['esri', 'sentinelhub', 'sentinel1'], true)) {
            $study = Study::find((int) $capture['study_id']);
            $bbox = $study && $study['bbox_json'] ? json_decode($study['bbox_json'], true) : null;
            if (is_array($bbox) && count($bbox) === 4) {
                $mpp = Capture::resolveMpp(['meta_json' => json_encode(['bbox' => $bbox]), 'width' => $capture['width'], 'height' => $capture['height']]);
            }
        }
        return $mpp;
    }

    /**
     * Risoluzione su cui decidere se il rilevamento ha senso, in metri: quella
     * reale (Capture::effectiveResolution), non i soli metri per pixel. Null se
     * non nota.
     */
    public static function resolution(array $capture): ?float
    {
        return Capture::effectiveResolution($capture, self::resolveMpp($capture));
    }

    /** @param array|null $embeddings vettori della libreria visiva per numero d'oggetto (vedi VisualLibrary) */
    public static function save(int $captureId, int $studyId, string $model, float $confidence, bool $smallObjects, ?float $mpp, array $result, array $counts, ?array $embeddings = null): int
    {
        $db = Database::get();
        $db->beginTransaction();
        try {
            $db->prepare('DELETE FROM detections WHERE capture_id = :c')->execute([':c' => $captureId]);
            $stmt = $db->prepare(
                'INSERT INTO detections (capture_id, study_id, model, confidence, small_objects, mpp, result_json, counts_json, embeddings_json)
                 VALUES (:c, :s, :m, :conf, :small, :mpp, :r, :counts, :emb)'
            );
            $stmt->execute([
                ':c' => $captureId, ':s' => $studyId, ':m' => $model, ':conf' => $confidence,
                ':small' => $smallObjects ? 1 : 0, ':mpp' => $mpp,
                ':r' => json_encode($result), ':counts' => json_encode($counts),
                ':emb' => $embeddings ? json_encode($embeddings) : null,
            ]);
            $id = (int) $db->lastInsertId();
            $db->commit();
            return $id;
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }

    public static function forCapture(int $captureId): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM detections WHERE capture_id = :c ORDER BY id DESC LIMIT 1');
        $stmt->execute([':c' => $captureId]);
        $row = $stmt->fetch();
        return $row ? self::decode($row) : null;
    }

    /** @return array<int,array> ultima esecuzione per ripresa, indicizzata per capture_id */
    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM detections WHERE study_id = :s ORDER BY id');
        $stmt->execute([':s' => $studyId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $out[(int) $row['capture_id']] = self::decode($row);
        }
        return $out;
    }

    /**
     * Rilevamento come lo riceve la pagina: senza i vettori (qualche KB per
     * oggetto, servono solo al server) e, per aerei ed elicotteri, con i
     * tipi più simili della libreria visiva (VisualLibrary::annotate).
     */
    public static function forClient(?array $det): ?array
    {
        if (!$det) {
            return null;
        }
        $det = VisualLibrary::annotate($det);
        unset($det['embeddings'], $det['visual_cache']);
        return $det;
    }

    /** Suggerimenti della libreria visiva calcolati, con la versione della libreria (vedi VisualLibrary::annotate). */
    public static function storeVisual(int $id, array $cache): void
    {
        Database::get()->prepare('UPDATE detections SET visual_json = :v WHERE id = :id')
            ->execute([':v' => json_encode($cache), ':id' => $id]);
    }

    private static function decode(array $row): array
    {
        $row['result'] = json_decode($row['result_json'], true) ?: [];
        $row['counts'] = json_decode($row['counts_json'], true) ?: [];
        $row['embeddings'] = json_decode($row['embeddings_json'] ?? 'null', true) ?: [];
        $row['visual_cache'] = json_decode($row['visual_json'] ?? 'null', true) ?: null;
        unset($row['result_json'], $row['counts_json'], $row['embeddings_json'], $row['visual_json']);
        foreach ($row['result']['objects'] ?? [] as $i => $o) {
            $row['result']['objects'][$i] = self::checkSilhouette($o, isset($row['mpp']) ? (float) $row['mpp'] : null);
        }
        return $row;
    }

    /**
     * Rilevamenti salvati prima che silhouette.py confrontasse la sagoma con il
     * riquadro (fits_box, stesse soglie): una sagoma a cui manca un pezzo non è
     * attendibile, e i tipi compatibili si cercano con i lati del riquadro.
     */
    private static function checkSilhouette(array $o, ?float $mpp): array
    {
        $sil = $o['silhouette'] ?? null;
        if (($sil['quality'] ?? '') !== 'ok' || empty($o['size_m'][0]) || empty($o['size_m'][1])) {
            return $o;
        }
        $m = [(float) ($sil['span_m'] ?? 0), (float) ($sil['length_m'] ?? 0)];
        $box = [(float) $o['size_m'][0], (float) $o['size_m'][1]];
        sort($m);
        sort($box);
        if (min($m[0] / $box[0], $m[1] / $box[1]) >= self::SILHOUETTE_MIN_RATIO && max($m[0] / $box[0], $m[1] / $box[1]) <= self::SILHOUETTE_MAX_RATIO) {
            return $o;
        }
        $o['silhouette']['quality'] = 'bassa';
        $o['silhouette']['reason'] = 'misure in disaccordo con il riquadro (parte dell\'aereo confusa con il piazzale)';
        if (($o['id_from'] ?? '') === 'sagoma') {
            $o['id_from'] = 'riquadro';
            $o['candidates'] = self::candidates(AircraftCatalog::match($box[1], $box[0], $mpp, 'box', 'ala_fissa', 5));
        }
        return $o;
    }

    /** Tipi compatibili come li mostrano le pagine. */
    public static function candidates(array $matches): array
    {
        $keys = array_flip(['name', 'maker', 'category', 'compatibility', 'note', 'wiki_url', 'span_m', 'length_m', 'rotor_m']);
        return array_map(fn($c) => array_intersect_key($c, $keys), array_slice($matches, 0, 5));
    }

    /**
     * I tipi che le misure non distinguono dal primo della lista: quelli con
     * almeno metà della sua compatibilità, e comunque il secondo. Il primo da
     * solo inganna: un A321 e un Tu-22M hanno quasi le stesse misure, e in testa
     * può finire quello sbagliato. Lista vuota se sono più di tre: succede quasi
     * sempre con i lati del riquadro, che comprendono margine e ombra.
     *
     * @param array $candidates tipi compatibili di un oggetto, dal migliore
     * @return array<int,array{name:string,compatibility:float}>|null null senza tipi compatibili
     */
    public static function plausible(array $candidates): ?array
    {
        $list = array_values(array_filter($candidates, fn($c) => is_array($c) && isset($c['name'], $c['compatibility'])));
        if (!$list) {
            return null;
        }
        $peers = array_filter($list, fn($c) => $c['compatibility'] >= $list[0]['compatibility'] / 2);
        if (count($peers) > self::MAX_PLAUSIBLE) {
            return [];
        }
        return array_map(fn($c) => ['name' => (string) $c['name'], 'compatibility' => (float) $c['compatibility']],
            array_slice($list, 0, max(2, count($peers))));
    }
}
