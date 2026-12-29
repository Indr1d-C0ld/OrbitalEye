<?php

/**
 * Le risorse di OrbitalEye come le riceve un'app: solo ciò che serve, con nomi
 * stabili, istanti in ISO 8601 UTC e niente percorsi del server. Le pagine PHP
 * leggono direttamente il database; un client che non è una pagina ha bisogno di
 * questi dati in JSON.
 *
 * Contratto della versione API_VERSION: si possono aggiungere campi, non
 * toglierne né cambiarne il significato senza alzarla.
 */
final class ApiView
{
    public const API_VERSION = 1;

    /** "AAAA-MM-GG HH:MM:SS" di SQLite (UTC) in ISO 8601. */
    public static function utc(?string $value): ?string
    {
        return $value ? str_replace(' ', 'T', substr($value, 0, 19)) . 'Z' : null;
    }

    private static function json(?string $value): array
    {
        $v = json_decode($value ?? '', true);
        return is_array($v) ? $v : [];
    }

    private static function bbox(?string $json): ?array
    {
        $b = self::json($json);
        return count($b) === 4 ? array_map('floatval', array_values($b)) : null;
    }

    // ---------- Studi ----------

    /** @return array<int,array> tutti gli studi con conteggi, alert da leggere e copertina, in una sola interrogazione */
    public static function studies(): array
    {
        $rows = Database::get()->query(
            'SELECT s.*,
                (SELECT COUNT(*) FROM captures c WHERE c.study_id = s.id) AS captures,
                (SELECT COUNT(*) FROM comparisons k WHERE k.study_id = s.id) AS comparisons,
                (SELECT COUNT(*) FROM alerts a WHERE a.study_id = s.id AND a.is_read = 0) AS unread,
                (SELECT c.relative_path FROM captures c WHERE c.study_id = s.id ORDER BY c.capture_date IS NULL, c.capture_date DESC, c.id DESC LIMIT 1) AS cover,
                (SELECT MAX(c.capture_date) FROM captures c WHERE c.study_id = s.id) AS last_date,
                ((SELECT COUNT(*) FROM scheduled_downloads d WHERE d.study_id = s.id AND d.is_active = 1)
                 + (SELECT COUNT(*) FROM area_series w WHERE w.study_id = s.id AND w.watch = 1)
                 + (SELECT COUNT(*) FROM source_watches o WHERE o.study_id = s.id)) AS watches
             FROM studies s ORDER BY s.updated_at DESC, s.id DESC'
        )->fetchAll();
        return array_map([self::class, 'studyRow'], $rows);
    }

    private static function studyRow(array $s): array
    {
        return self::studyCore($s) + [
            'captures' => (int) $s['captures'],
            'comparisons' => (int) $s['comparisons'],
            'unread_alerts' => (int) $s['unread'],
            'watches' => (int) $s['watches'],
            'last_date' => $s['last_date'],
            'cover' => $s['cover'] ? thumb_url($s['cover']) : null,
        ];
    }

    private static function studyCore(array $s): array
    {
        return [
            'id' => (int) $s['id'],
            'title' => $s['title'],
            'area_name' => $s['area_name'],
            'bbox' => self::bbox($s['bbox_json']),
            'notes' => $s['notes'],
            'created_at' => self::utc($s['created_at']),
            'updated_at' => self::utc($s['updated_at']),
        ];
    }

    /** Uno studio con tutto ciò che contiene. */
    public static function study(array $s): array
    {
        $id = (int) $s['id'];
        $captures = Capture::forStudy($id);
        $detections = Detection::forStudy($id);
        $areas = [];
        foreach (StudyArea::choices($s) as $key => $a) {
            $areas[] = ['key' => $key, 'name' => $a['name'], 'ring' => $a['ring'], 'km2' => round($a['km2'], 3)];
        }
        $byId = array_column($captures, null, 'id');
        return self::studyCore($s) + [
            'captures' => array_map(fn($c) => self::capture($c, $detections[(int) $c['id']] ?? null), $captures),
            'comparisons' => array_map(fn($k) => self::comparisonRow($k, $byId), Comparison::forStudy($id)),
            'zones' => array_map(fn($z) => ['id' => $z['id'], 'name' => $z['name'], 'polygon' => $z['polygon']], StudyZone::forStudy($id)),
            'areas' => $areas,
            'schedules' => array_map([self::class, 'schedule'], ScheduledDownload::forStudy($id)),
            'series' => array_map([self::class, 'series'], AreaSeries::forStudy($id)),
            'damage_maps' => array_map([self::class, 'damageRow'], DamageMap::forStudy($id)),
            'ship_scans' => array_map([self::class, 'shipRow'], ShipScan::forStudy($id)),
            'animations' => array_map([self::class, 'animation'], Animation::forStudy($id)),
            'reports' => array_map([self::class, 'report'], IntelReport::forStudy($id)),
            'watch' => [
                'aircraft' => SourceWatch::publicState($id, 'aircraft'),
                'hotspots' => SourceWatch::publicState($id, 'hotspots'),
            ],
        ];
    }

    // ---------- Riprese ----------

    /** Una ripresa con provenienza, scala e trasformazione geografica: basta a misurare e a leggere coordinate senza rete. */
    public static function capture(array $c, ?array $detection = null): array
    {
        $info = ImageryAttribution::forCapture($c);
        $geo = Capture::resolveGeoRef($c);
        $mpp = Detection::resolveMpp($c);
        $meta = self::json($c['meta_json']);
        $pass = null;
        foreach (Capture::chain($c) as [, $m]) {
            $pass ??= $m['s2_pass'] ?? $m['s1_pass'] ?? null;
        }
        $affine = Capture::affine($geo);
        return [
            'id' => (int) $c['id'],
            'study_id' => (int) $c['study_id'],
            'label' => $c['label'] ?: 'Ripresa #' . $c['id'],
            'source' => $c['source'],
            'source_label' => Capture::sourceLabel($c),
            // Data dell'immagine, non dello scaricamento.
            'date' => $info['date'] ?: ($c['capture_date'] ?: null),
            'date_label' => $info['date_label'],
            'detail' => $info['detail'],
            'credit' => $info['credit'],
            'is_esri' => $info['is_esri'],
            'width' => (int) $c['width'],
            'height' => (int) $c['height'],
            // Larghezza/altezza con cui mostrarla: le riprese più vecchie hanno pixel non quadrati a terra.
            'ratio' => Capture::displayRatio($c) ?? ((int) $c['width'] && (int) $c['height'] ? round((int) $c['width'] / (int) $c['height'], 5) : 1.0),
            'mpp' => $mpp ? [round($mpp['mpp_x'], 6), round($mpp['mpp_y'], 6)] : null,
            'resolution_m' => ($r = Detection::resolution($c)) !== null ? round($r, 3) : null,
            // [a, b, c, d, e, f]: lon = a + b·x + c·y, lat = d + e·x + f·y, con x e y in frazioni dell'immagine.
            'affine' => $affine,
            'pass' => $pass ? ['datetime' => $pass['datetime'] ?? null, 'platform' => $pass['platform'] ?? null, 'orbit' => $pass['relative_orbit'] ?? null, 'cloud' => $pass['aoi_cloud'] ?? null] : null,
            'derived_from' => !empty($meta['source_capture_id']) ? (int) $meta['source_capture_id'] : null,
            'counts' => $detection ? (object) $detection['counts'] : null,
            'url' => storage_url($c['relative_path']),
            'thumb' => thumb_url($c['relative_path']),
            'created_at' => self::utc($c['created_at']),
        ];
    }

    /** Una ripresa aperta: in più oggetti rilevati, verifiche, annotazioni e custodia. */
    public static function captureDetail(array $c): array
    {
        $id = (int) $c['id'];
        $det = Detection::forClient(Detection::forCapture($id));
        $resolution = Detection::resolution($c);
        $bands = Capture::bands($c);
        return self::capture($c, $det) + [
            'can_detect' => Detection::resolveMpp($c) !== null && $resolution !== null && $resolution <= Detection::MAX_MPP,
            'detection' => $det ? [
                'model' => $det['model'], 'confidence' => (float) $det['confidence'], 'created_at' => self::utc($det['created_at']),
                'objects' => $det['result']['objects'] ?? [],
            ] : null,
            'reviews' => DetectionReview::forCapture($id),
            'review_complete' => DetectionReview::isComplete($id),
            'annotations' => self::annotations((int) $c['study_id'], 'capture_id', $id),
            // Le viste di api/spectral_view.php che questa ripresa permette.
            'has_nir' => !empty($bands['nir']),
            'has_swir' => !empty($bands['swir']),
        ];
    }

    private static function annotations(int $studyId, string $column, int $id): array
    {
        $rows = array_filter(Annotation::forStudy($studyId), fn($a) => (int) ($a[$column] ?? 0) === $id);
        return array_values(array_map(fn($a) => [
            'id' => (int) $a['id'], 'shape_type' => $a['shape_type'], 'coords' => json_decode($a['coords_json'], true),
            'color' => $a['color'], 'label' => $a['label'], 'notes' => $a['notes'], 'target_image' => $a['target_image'],
        ], $rows));
    }

    // ---------- Confronti ----------

    /** @param array<int,array> $captures riprese già lette, per id */
    public static function comparisonRow(array $k, array $captures = []): array
    {
        $stats = self::json($k['stats_json']);
        $objects = self::json($k['objects_json'] ?? null);
        $paths = self::json($k['result_paths_json']);
        $side = function (int $id) use ($captures): ?array {
            $c = $captures[$id] ?? Capture::find($id);
            return $c ? ['id' => $id, 'label' => $c['label'] ?: "Ripresa #$id", 'date' => ImageryAttribution::forCapture($c)['date'] ?: ($c['capture_date'] ?: null)] : null;
        };
        return [
            'id' => (int) $k['id'],
            'study_id' => (int) $k['study_id'],
            'title' => $k['title'],
            'saved' => (bool) $k['is_saved_to_library'],
            'a' => $side((int) $k['capture_a_id']),
            'b' => $side((int) $k['capture_b_id']),
            'changed_ratio' => $stats['changed_ratio'] ?? null,
            'changed_area_m2' => $stats['changed_area_m2'] ?? null,
            'regions' => (int) ($stats['num_regions'] ?? 0),
            'method' => ComparisonRunner::DIFF_METHODS[self::json($k['params_json'])['diff_method'] ?? ''] ?? null,
            'objects_summary' => !empty($objects['available']) ? ObjectChange::summary($objects) : null,
            'cover' => !empty($paths['overlay']) ? thumb_url($paths['overlay']) : null,
            'created_at' => self::utc($k['created_at']),
        ];
    }

    public static function comparisonDetail(array $k): array
    {
        $k = ObjectChange::refresh($k);
        $a = Capture::find((int) $k['capture_a_id']);
        $b = Capture::find((int) $k['capture_b_id']);
        $params = self::json($k['params_json']);
        $registration = self::json($k['registration_json']);
        $objects = self::json($k['objects_json'] ?? null);
        return self::comparisonRow($k) + [
            'capture_a' => $a ? self::capture($a) : null,
            'capture_b' => $b ? self::capture($b) : null,
            // La griglia è quella di A: B è già stata portata sopra ("aligned_b").
            'images' => (object) array_map(fn($p) => storage_url($p), self::json($k['result_paths_json'])),
            'stats' => (object) self::json($k['stats_json']),
            'region_list' => array_slice(self::json($k['regions_json']), 0, 300),
            'alignment' => $registration ? array_intersect_key($registration, ['method' => 1, 'confidence' => 1]) + ['doubtful' => Comparison::alignmentDoubtful($registration)] : null,
            'zone' => $params['zone_name'] ?? null,
            'clouds_unknown' => $params['clouds_unknown'] ?? [],
            'objects' => $objects ?: null,
            'annotations' => self::annotations((int) $k['study_id'], 'comparison_id', (int) $k['id']),
        ];
    }

    // ---------- Sorveglianza ----------

    public static function schedule(array $d): array
    {
        $p = self::json($d['params_json'] ?? null);
        return [
            'id' => (int) $d['id'],
            'study_id' => (int) $d['study_id'],
            'study_title' => $d['study_title'] ?? null,
            'source' => $d['source'],
            'source_label' => ScheduledDownload::sourceName($d['source']),
            'interval_days' => (int) $d['interval_days'],
            'active' => (bool) $d['is_active'],
            'bbox' => $p['bbox'] ?? null,
            'last_run_at' => self::utc($d['last_run_at']),
            'last_ok_at' => self::utc($d['last_ok_at'] ?? null),
            'last_result' => $d['last_result'],
            'last_error' => $d['last_error'],
            'fail_count' => (int) ($d['fail_count'] ?? 0),
        ];
    }

    public static function series(array $s): array
    {
        return [
            'id' => (int) $s['id'],
            'study_id' => (int) $s['study_id'],
            'study_title' => $s['study_title'] ?? null,
            'name' => $s['name'],
            'sensors' => $s['sensors'],
            'date_from' => $s['date_from'],
            'watch' => (bool) $s['watch'],
            'sensitivity' => $s['sensitivity'],
            'last_error' => $s['last_error'],
            'updated_at' => self::utc($s['updated_at']),
        ];
    }

    private static function damageRow(array $m): array
    {
        $t = DamageMap::atThreshold($m);
        return ['id' => (int) $m['id'], 'title' => $m['title'], 'event_date' => $m['event_date'],
            'area_m2' => $t['area_m2'] ?? null, 'share' => $t['share'] ?? null, 'control_share' => $t['control_share'] ?? null, 'created_at' => self::utc($m['created_at'])];
    }

    private static function shipRow(array $s): array
    {
        return ['id' => (int) $s['id'], 'area_name' => $s['area_name'], 'pass_at' => $s['pass_at'], 'summary' => ShipScan::summary($s)];
    }

    private static function animation(array $a): array
    {
        $info = $a['info'] ?? self::json($a['info_json'] ?? null);
        return ['id' => (int) $a['id'], 'title' => $a['title'], 'source' => $a['source'], 'frames' => $info['frames'] ?? null,
            'width' => $info['width'] ?? null, 'height' => $info['height'] ?? null, 'bytes' => $info['bytes']['mp4'] ?? null, 'created_at' => self::utc($a['created_at'])];
    }

    private static function report(array $r): array
    {
        return ['id' => (int) $r['id'], 'title' => $r['title'], 'updated_at' => self::utc($r['updated_at'])];
    }

    public static function alert(array $a): array
    {
        return [
            'id' => (int) $a['id'],
            'study_id' => (int) $a['study_id'],
            'study_title' => $a['study_name'],
            'capture_id' => $a['capture_id'] !== null ? (int) $a['capture_id'] : null,
            'message' => $a['message'],
            'read' => (bool) $a['is_read'],
            'thumb' => $a['capture_relative_path'] ? thumb_url($a['capture_relative_path']) : null,
            'created_at' => self::utc($a['created_at']),
        ];
    }

    public static function publication(array $p): array
    {
        return [
            'id' => (int) $p['id'],
            'kind' => $p['kind'],
            'study_id' => $p['study_id'] !== null ? (int) $p['study_id'] : null,
            'study_title' => $p['study_title'] ?? null,
            'summary' => $p['summary'],
            'caption' => $p['caption'],
            'status' => $p['status'],
            'error' => $p['error'],
            'uncertain' => (bool) $p['uncertain'],
            'images' => array_values(array_map(fn($m) => storage_url($m['path']), array_filter($p['media'] ?? [], fn($m) => is_array($m) && !empty($m['path'])))),
            'created_at' => self::utc($p['created_at']),
            'decided_at' => self::utc($p['decided_at']),
        ];
    }

    /** Lo stato della piattaforma in una sola richiesta: la prima schermata e il controllo periodico delle notifiche. */
    public static function overview(): array
    {
        $db = Database::get();
        $count = fn(string $sql) => (int) $db->query($sql)->fetchColumn();
        $stalled = ScheduledDownload::stalledSince();
        return [
            'counts' => [
                'studies' => $count('SELECT COUNT(*) FROM studies'),
                'captures' => $count('SELECT COUNT(*) FROM captures'),
                'comparisons' => $count('SELECT COUNT(*) FROM comparisons'),
                'annotations' => $count('SELECT COUNT(*) FROM annotations'),
            ],
            'unread_alerts' => Alert::unreadCount(),
            'last_alert_id' => $count('SELECT COALESCE(MAX(id), 0) FROM alerts'),
            'alerts' => array_map([self::class, 'alert'], Alert::recent(15)),
            'pending_publications' => Publication::pendingCount(),
            'schedule_errors' => ScheduledDownload::errorCount(),
            'schedules_stalled_since' => $stalled ? self::utc($stalled) : null,
            'custody_problems' => Custody::problems(),
            'engine_online' => (new PythonServiceClient())->health(),
            'jobs' => self::activeJobs(),
            'sources' => self::sources(),
        ];
    }

    /** Che cosa è configurato, senza chiavi né indirizzi: un'app non propone ciò che non può funzionare. */
    private static function sources(): array
    {
        $set = fn(string $key) => trim((string) AppSettings::get($key)) !== '';
        return [
            'copernicus' => $set('sentinelhub_client_id') && $set('sentinelhub_client_secret'),
            'firms' => $set('firms_map_key'),
            'telegram' => $set('telegram_bot_token') && $set('telegram_chat_id'),
            'tiles' => array_values(TileSources::forClient()),
        ];
    }

    /** Lavori in corso in tutti gli studi. */
    private static function activeJobs(): array
    {
        $out = [];
        foreach (Database::get()->query("SELECT DISTINCT study_id FROM jobs WHERE status IN ('queued', 'running') AND study_id IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN) as $studyId) {
            foreach (Job::activeForStudy((int) $studyId) as $j) {
                $out[] = self::job($j) + ['study_id' => (int) $studyId];
            }
        }
        return $out;
    }

    /** Un lavoro in background come lo vedono pagine e app (vedi api/jobs.php). */
    public static function job(array $j): array
    {
        return [
            'id' => (int) $j['id'],
            'type' => $j['type'],
            'status' => $j['status'],
            'progress' => (int) $j['progress'],
            'message' => $j['message'],
            'error' => $j['error'],
            'result' => $j['status'] === 'done' ? $j['result'] : null,
            // Per riconoscere il lavoro riaprendo la pagina (es. quale ripresa si
            // stava scaricando), senza esporre altro.
            'label' => $j['params']['label'] ?? null,
            'study_id' => $j['study_id'] !== null ? (int) $j['study_id'] : null,
            'params' => array_intersect_key($j['params'], ['capture_id' => 1, 'capture_a_id' => 1, 'capture_b_id' => 1, 'source' => 1, 'pass_datetime' => 1]),
            'created_at' => self::utc($j['created_at']),
            'finished_at' => self::utc($j['finished_at']),
        ];
    }
}
