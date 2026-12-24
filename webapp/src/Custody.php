<?php

/**
 * Catena di custodia: impronte SHA-256 dei file delle riprese e registro di
 * ciò che è successo (vedi migrations/009_custody.sql).
 *
 * Ogni ripresa, appena salvata, riceve l'impronta dei suoi file: l'immagine di
 * lavoro, l'originale come è arrivato dalla fonte (quando è diverso: aree
 * ruotate, GeoTIFF importati) e le bande NIR. Il registro è in sola aggiunta e
 * ogni riga contiene l'impronta della precedente.
 *
 * Che cosa dimostra: che un file è lo stesso di quando l'impronta è stata
 * presa, e che nessuna riga del registro è stata cambiata o tolta nel mezzo.
 * Che cosa non dimostra: chi ha accesso al database può riscrivere tutto il
 * registro da capo. Per questo il sigillo (numero e impronta dell'ultima riga)
 * va nei report esportati: una copia conservata altrove permette di
 * accorgersene (vedi sealMatches).
 */
final class Custody
{
    public const ROLES = [
        'image' => 'immagine di lavoro',
        'original' => 'originale della fonte',
        'nir' => 'bande rosso e infrarosso',
        'original_nir' => 'bande originali della fonte',
        'swir' => 'bande a onde corte',
        'original_swir' => 'bande a onde corte originali',
    ];

    public const EVENTS = [
        'downloaded' => 'Scaricata',
        'uploaded' => 'Caricata',
        'imported' => 'Importata',
        'derived' => 'Copia elaborata',
        'recorded' => 'Impronta registrata dopo',
        'verified' => 'Verifica superata',
        'altered' => 'File alterato',
        'missing' => 'File mancante',
        'restored' => 'File di nuovo integro',
        'metadata' => 'Metadati aggiornati',
        'exported' => 'Esportata',
        'issued' => 'Rapporto emesso',
        'deleted' => 'Eliminata',
        'checked_all' => 'Verifica generale',
    ];

    private const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /** Campi di una riga coperti dalla sua impronta, in quest'ordine. */
    private const SEALED = ['created_at', 'actor', 'event', 'study_id', 'capture_id', 'subject', 'role', 'sha256', 'size_bytes', 'detail'];

    /** Chi agisce, quando non lo dice la sessione (lavori in background, vedi Job). */
    public static ?string $actor = null;

    public static function actor(): string
    {
        return self::$actor ?? (string) ($_SESSION['username'] ?? (PHP_SAPI === 'cli' ? 'automatico' : 'sconosciuto'));
    }

    // ---------- Registro ----------

    /**
     * Aggiunge una riga al registro. Lettura della riga precedente e scrittura
     * stanno nella stessa transazione: due richieste insieme non possono
     * agganciarsi alla stessa riga.
     *
     * @param array $entry study_id, capture_id, subject, role, sha256, size_bytes, detail
     */
    public static function log(string $event, array $entry = []): int
    {
        if (!isset(self::EVENTS[$event])) {
            throw new InvalidArgumentException("Evento di custodia sconosciuto: $event");
        }
        $db = Database::get();
        $row = [
            'created_at' => gmdate('Y-m-d H:i:s'),
            'actor' => self::actor(),
            'event' => $event,
            'study_id' => isset($entry['study_id']) ? (int) $entry['study_id'] : null,
            'capture_id' => isset($entry['capture_id']) ? (int) $entry['capture_id'] : null,
            'subject' => $entry['subject'] ?? null,
            'role' => $entry['role'] ?? null,
            'sha256' => $entry['sha256'] ?? null,
            'size_bytes' => isset($entry['size_bytes']) ? (int) $entry['size_bytes'] : null,
            'detail' => $entry['detail'] ?? null,
        ];
        return self::atomic(function () use ($db, $row) {
            $row['prev_hash'] = $db->query('SELECT entry_hash FROM custody_log ORDER BY id DESC LIMIT 1')->fetchColumn() ?: self::GENESIS;
            $row['entry_hash'] = self::entryHash($row);
            $columns = array_keys($row);
            $db->prepare('INSERT INTO custody_log (' . implode(', ', $columns) . ') VALUES (:' . implode(', :', $columns) . ')')->execute($row);
            return (int) $db->lastInsertId();
        });
    }

    private static bool $inside = false;

    /** Tutto o niente: ciò che il registro racconta e il fatto stesso, insieme. */
    public static function atomic(callable $work)
    {
        $db = Database::get();
        if (self::$inside || $db->inTransaction()) {
            return $work();
        }
        $db->exec('BEGIN IMMEDIATE');
        self::$inside = true;
        try {
            $result = $work();
            $db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            try {
                $db->exec('ROLLBACK');
            } catch (Throwable $ignored) {
                // SQLite l'ha già annullata da sé (disco pieno)
            }
            throw $e;
        } finally {
            self::$inside = false;
        }
    }

    private static function entryHash(array $row): string
    {
        $sealed = [];
        foreach (self::SEALED as $k) {
            $sealed[] = $row[$k] === null ? null : (string) $row[$k];
        }
        return hash('sha256', $row['prev_hash'] . "\n" . json_encode($sealed, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    /**
     * Ricalcola tutte le impronte del registro.
     *
     * @return array{ok:bool, entries:int, broken_id:?int, seal:?array{id:int, hash:string, at:string}}
     */
    public static function verifyLog(): array
    {
        $prev = self::GENESIS;
        $n = 0;
        $last = null;
        foreach (Database::get()->query('SELECT * FROM custody_log ORDER BY id', PDO::FETCH_ASSOC) as $row) {
            $n++;
            if ($row['prev_hash'] !== $prev || !hash_equals(self::entryHash($row), $row['entry_hash'])) {
                return ['ok' => false, 'entries' => $n, 'broken_id' => (int) $row['id'], 'seal' => null];
            }
            $prev = $row['entry_hash'];
            $last = $row;
        }
        return ['ok' => true, 'entries' => $n, 'broken_id' => null,
            'seal' => $last ? ['id' => (int) $last['id'], 'hash' => $last['entry_hash'], 'at' => $last['created_at']] : null];
    }

    /** Sigillo: numero, impronta e ora (UTC) dell'ultima riga del registro. */
    public static function seal(): ?array
    {
        $r = Database::get()->query('SELECT id, entry_hash, created_at FROM custody_log ORDER BY id DESC LIMIT 1')->fetch();
        return $r ? ['id' => (int) $r['id'], 'hash' => $r['entry_hash'], 'at' => $r['created_at']] : null;
    }

    /** Il registro di oggi contiene ancora la riga di un sigillo conservato altrove? */
    public static function sealMatches(int $id, string $hash): bool
    {
        $stmt = Database::get()->prepare('SELECT entry_hash FROM custody_log WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $found = $stmt->fetchColumn();
        return is_string($found) && hash_equals($found, strtolower(trim($hash)));
    }

    /**
     * Righe del registro, dalla più recente.
     *
     * @param array $filter study_id, capture_id, event, q (testo in soggetto, dettaglio, impronta, utente)
     */
    public static function entries(array $filter = [], int $limit = 200, int $offset = 0): array
    {
        [$where, $args] = self::where($filter);
        $stmt = Database::get()->prepare("SELECT l.*, s.title AS study_title, c.id AS capture_exists FROM custody_log l
            LEFT JOIN studies s ON s.id = l.study_id LEFT JOIN captures c ON c.id = l.capture_id
            $where ORDER BY l.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset));
        $stmt->execute($args);
        return $stmt->fetchAll();
    }

    public static function countEntries(array $filter = []): int
    {
        [$where, $args] = self::where($filter);
        $stmt = Database::get()->prepare("SELECT COUNT(*) FROM custody_log l $where");
        $stmt->execute($args);
        return (int) $stmt->fetchColumn();
    }

    private static function where(array $filter): array
    {
        $sql = $args = [];
        foreach (['study_id', 'capture_id'] as $k) {
            if (!empty($filter[$k])) {
                $sql[] = "l.$k = :$k";
                $args[":$k"] = (int) $filter[$k];
            }
        }
        if (!empty($filter['event']) && isset(self::EVENTS[$filter['event']])) {
            $sql[] = 'l.event = :event';
            $args[':event'] = $filter['event'];
        }
        $q = trim((string) ($filter['q'] ?? ''));
        if ($q !== '') {
            $sql[] = "(l.subject LIKE :q ESCAPE '\\' OR l.detail LIKE :q ESCAPE '\\' OR l.sha256 LIKE :q ESCAPE '\\' OR l.actor LIKE :q ESCAPE '\\')";
            $args[':q'] = '%' . addcslashes($q, '%_\\') . '%';
        }
        return [$sql ? 'WHERE ' . implode(' AND ', $sql) : '', $args];
    }

    // ---------- Impronte dei file ----------

    /** File di una ripresa con il loro ruolo: ruolo => percorso relativo. */
    public static function filesOf(array $capture): array
    {
        $meta = json_decode($capture['meta_json'] ?? '', true) ?: [];
        return array_filter([
            'image' => $capture['relative_path'] ?? null,
            'original' => $meta['original']['relative_path'] ?? null,
            'nir' => $meta['nir_relative_path'] ?? null,
            'original_nir' => $meta['original']['nir_relative_path'] ?? null,
            'swir' => $meta['swir_relative_path'] ?? null,
            'original_swir' => $meta['original']['swir_relative_path'] ?? null,
        ], fn($p) => is_string($p) && $p !== '');
    }

    /** Impronta e dimensione di un file dello storage; null se non c'è. */
    public static function fingerprint(string $relativePath): ?array
    {
        $full = Config::storageRoot() . '/' . $relativePath;
        if (!is_file($full) || ($sha = @hash_file('sha256', $full)) === false) {
            return null;
        }
        clearstatcache(true, $full);
        return ['sha256' => $sha, 'size_bytes' => (int) filesize($full)];
    }

    /** Impronte di una ripresa appena salvata (vedi Capture::create). */
    public static function recordCreation(int $captureId): void
    {
        $capture = Capture::find($captureId);
        if (!$capture) {
            return;
        }
        $meta = json_decode($capture['meta_json'] ?? '', true) ?: [];
        if (!empty($meta['source_capture_id'])) {
            $event = 'derived';
        } elseif (($capture['source'] ?? '') === 'upload') {
            $event = !empty($meta['geotiff']) ? 'imported' : 'uploaded';
        } else {
            $event = !empty($meta['tile_archive']) || !empty($meta['geotiff']) ? 'imported' : 'downloaded';
        }
        self::record($capture, 'creation', $event);
    }

    /**
     * Impronte mancanti: riprese archiviate prima della catena di custodia. La
     * data è quella di oggi, dichiarata come tale: prima di allora non c'è
     * niente che garantisca il file.
     *
     * @param int $minAge secondi: una ripresa appena creata sta ancora
     *   prendendo le sue impronte, e risulterebbe registrata dopo
     * @return int riprese registrate
     */
    public static function backfill(int $limit = 0, int $minAge = 600): int
    {
        $ids = Database::get()->query('SELECT c.id FROM captures c WHERE ' . self::INCOMPLETE
            . " AND c.created_at <= datetime('now', '-" . max(0, $minAge) . " seconds') ORDER BY c.id"
            . ($limit > 0 ? " LIMIT $limit" : ''))->fetchAll(PDO::FETCH_COLUMN);
        return count(array_filter($ids, fn($id) => self::recordMissing((int) $id)));
    }

    /** Impronte che mancano a una sola ripresa. */
    public static function recordMissing(int $captureId): bool
    {
        $capture = Capture::find($captureId);
        return $capture && self::record($capture, 'later', 'recorded');
    }

    /** Condizione SQL: alla ripresa c manca l'impronta di almeno un file (vedi filesOf). */
    private const INCOMPLETE = "(SELECT COUNT(*) FROM custody_files f WHERE f.capture_id = c.id) < 1 + CASE WHEN json_valid(c.meta_json) THEN
        (json_extract(c.meta_json, '$.original.relative_path') IS NOT NULL) + (json_extract(c.meta_json, '$.nir_relative_path') IS NOT NULL)
        + (json_extract(c.meta_json, '$.original.nir_relative_path') IS NOT NULL) + (json_extract(c.meta_json, '$.swir_relative_path') IS NOT NULL)
        + (json_extract(c.meta_json, '$.original.swir_relative_path') IS NOT NULL) ELSE 0 END";

    /** Riprese a cui manca un'impronta (il file esista o no). */
    public static function unrecorded(): int
    {
        return (int) Database::get()->query('SELECT COUNT(*) FROM captures c WHERE ' . self::INCOMPLETE)->fetchColumn();
    }

    private static function record(array $capture, string $basis, string $event): bool
    {
        // Prima le letture, che su un file grande durano secondi, poi impronte e
        // righe del registro in una volta sola: mai le une senza le altre.
        $known = array_column(self::files((int) $capture['id']), 'role');
        $found = [];
        foreach (array_diff_key(self::filesOf($capture), array_flip($known)) as $role => $path) {
            if ($fp = self::fingerprint($path)) { // senza file non si inventa un'impronta
                $found[$role] = ['relative_path' => $path] + $fp;
            }
        }
        if (!$found) {
            return false;
        }
        return self::atomic(function () use ($capture, $basis, $event, $found) {
            $insert = Database::get()->prepare('INSERT OR IGNORE INTO custody_files (capture_id, role, relative_path, sha256, size_bytes, basis)
                VALUES (:c, :r, :p, :h, :s, :b)');
            $any = false;
            foreach ($found as $role => $f) {
                $insert->execute([':c' => $capture['id'], ':r' => $role, ':p' => $f['relative_path'], ':h' => $f['sha256'], ':s' => $f['size_bytes'], ':b' => $basis]);
                if ($insert->rowCount() !== 1) {
                    continue; // l'ha registrata intanto qualcun altro
                }
                self::log($event, self::about($capture) + ['role' => $role, 'detail' => self::originText($capture, $event),
                    'sha256' => $f['sha256'], 'size_bytes' => $f['size_bytes']]);
                $any = true;
            }
            return $any;
        });
    }

    /**
     * Impronte di acquisizione secondo il registro: ruolo => SHA-256. Sono
     * queste a fare fede: la riga di custody_files si potrebbe ritoccare
     * insieme al file, quella del registro è coperta dalle successive.
     */
    private static function loggedHashes(int $captureId): array
    {
        $stmt = Database::get()->prepare("SELECT role, sha256 FROM custody_log WHERE capture_id = :c AND role IS NOT NULL
            AND event IN ('downloaded', 'uploaded', 'imported', 'derived', 'recorded') ORDER BY id DESC");
        $stmt->execute([':c' => $captureId]);
        return array_column($stmt->fetchAll(), 'sha256', 'role'); // resta la prima registrata
    }

    /** Da dove viene la ripresa, in una riga. */
    private static function originText(array $capture, string $event): ?string
    {
        $meta = json_decode($capture['meta_json'] ?? '', true) ?: [];
        if ($event === 'derived') {
            return 'dalla ripresa #' . (int) $meta['source_capture_id'];
        }
        if ($event === 'uploaded' || !empty($meta['geotiff'])) {
            $name = $meta['original_filename'] ?? $meta['geotiff']['filename'] ?? '';
            return $name !== '' ? 'file "' . mb_substr((string) $name, 0, 120) . '"' : null;
        }
        $p = ImageryAttribution::provenance($capture);
        return implode(', ', array_filter([$p['source'], $p['acquired'] ? 'immagine del ' . $p['acquired'] : null])) ?: null;
    }

    private static function about(array $capture): array
    {
        return ['study_id' => $capture['study_id'], 'capture_id' => $capture['id'],
            'subject' => $capture['label'] ?: ('Ripresa #' . $capture['id'])];
    }

    /** Impronte registrate di una ripresa, nell'ordine di ROLES. */
    public static function files(int $captureId): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM custody_files WHERE capture_id = :c');
        $stmt->execute([':c' => $captureId]);
        $rows = $stmt->fetchAll();
        $order = array_flip(array_keys(self::ROLES));
        usort($rows, fn($a, $b) => ($order[$a['role']] ?? 9) <=> ($order[$b['role']] ?? 9));
        return $rows;
    }

    /**
     * Confronta i file di una ripresa con le loro impronte.
     *
     * @param bool $quiet nel registro solo le novità (per la verifica generale,
     *   che ha una sua riga di riepilogo)
     * @return array{ok:int, altered:int, missing:int, unreadable:int, files:array}
     */
    public static function verifyCapture(int $captureId, bool $quiet = false): array
    {
        $capture = Capture::find($captureId);
        $out = ['ok' => 0, 'altered' => 0, 'missing' => 0, 'unreadable' => 0, 'files' => []];
        if (!$capture) {
            return $out;
        }
        $db = Database::get();
        $update = $db->prepare("UPDATE custody_files SET checked_at = datetime('now'), check_result = :r WHERE id = :id");
        $logged = self::loggedHashes($captureId);
        $inUse = self::filesOf($capture);
        foreach (self::files($captureId) as $f) {
            $expected = $logged[$f['role']] ?? $f['sha256'];
            $path = $inUse[$f['role']] ?? $f['relative_path']; // il file che la piattaforma mostra davvero
            $fp = self::fingerprint($path);
            if ($fp === null && is_file(Config::storageRoot() . '/' . $path)) {
                error_log("OrbitalEye: custodia, $path non leggibile");
                $out['unreadable']++; // permessi o disco: non dice nulla sul contenuto
                continue;
            }
            if ($fp === null && !Capture::find($captureId)) {
                return $out; // eliminata mentre la si verificava
            }
            $tampered = !hash_equals($expected, $f['sha256']);
            $result = $fp === null ? 'missing' : (hash_equals($expected, $fp['sha256']) && !$tampered ? 'ok' : 'altered');
            $update->execute([':r' => $result, ':id' => $f['id']]);
            $out[$result]++;
            $out['files'][] = ['role' => $f['role'], 'sha256' => $expected, 'found' => $fp['sha256'] ?? null, 'result' => $result];
            $wasBad = in_array($f['check_result'], ['altered', 'missing'], true);
            $event = $result === 'ok' ? ($wasBad ? 'restored' : ($quiet ? null : 'verified')) : ($f['check_result'] === $result && $quiet ? null : $result);
            if ($event !== null) {
                self::log($event, self::about($capture) + ['role' => $f['role'], 'sha256' => $fp['sha256'] ?? $expected, 'size_bytes' => $fp['size_bytes'] ?? null,
                    'detail' => $result === 'altered' ? 'impronta attesa ' . $expected . ($tampered ? ' (riga delle impronte modificata nel database)' : '') : null]);
            }
        }
        return $out;
    }

    /**
     * Verifica generale, come lavoro in background ('verify_custody', vedi Job)
     * o dal cron.
     *
     * @param array $p study_id facoltativo (solo uno studio)
     */
    public static function verifyAll(array $p = [], ?callable $progress = null): array
    {
        $progress = $progress ?? fn() => null;
        $studyId = (int) ($p['study_id'] ?? 0);
        self::backfill();
        $stmt = Database::get()->prepare('SELECT DISTINCT f.capture_id FROM custody_files f JOIN captures c ON c.id = f.capture_id
            WHERE :s = 0 OR c.study_id = :s ORDER BY f.capture_id');
        $stmt->execute([':s' => $studyId]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $tot = ['captures' => count($ids), 'ok' => 0, 'altered' => 0, 'missing' => 0, 'unreadable' => 0];
        foreach ($ids as $i => $id) {
            $progress((int) (100 * $i / max(1, count($ids))), 'Verifica della ripresa ' . ($i + 1) . ' di ' . count($ids) . '…');
            $r = self::verifyCapture((int) $id, true);
            foreach (['ok', 'altered', 'missing', 'unreadable'] as $k) {
                $tot[$k] += $r[$k];
            }
        }
        $progress(99, 'Verifica dei rapporti emessi…');
        $issues = IntelReport::verifyIssues($studyId);
        foreach ($issues as $k => $n) {
            $tot[$k] += $n;
        }
        $tot['reports'] = array_sum($issues);
        self::log('checked_all', ['study_id' => $studyId ?: null, 'detail' => sprintf('%d riprese' . ($tot['reports'] ? " e {$tot['reports']} rapporti emessi" : '') . ': %d file integri, %d alterati, %d mancanti',
            $tot['captures'], $tot['ok'], $tot['altered'], $tot['missing']) . ($tot['unreadable'] ? ", {$tot['unreadable']} illeggibili" : '')]);
        return $tot;
    }

    /**
     * Controllo a rotazione, dal cron: le riprese non verificate da più di
     * $days giorni, dalle più vecchie, fino a $maxBytes letti per volta.
     * Nel registro finiscono solo le anomalie.
     */
    public static function verifyStale(int $days = 30, int $maxBytes = 1073741824): array
    {
        $rows = Database::get()->query("SELECT capture_id, SUM(size_bytes) AS bytes, MIN(COALESCE(checked_at, recorded_at)) AS seen FROM custody_files
            GROUP BY capture_id HAVING seen < datetime('now', '-" . max(0, $days) . " days') ORDER BY seen LIMIT 5000")->fetchAll();
        $tot = ['captures' => 0] + IntelReport::verifyIssues(0, $days);
        $read = 0;
        foreach ($rows as $r) {
            if ($read > 0 && $read + (int) $r['bytes'] > $maxBytes) {
                break;
            }
            $read += (int) $r['bytes'];
            $tot['captures']++;
            $v = self::verifyCapture((int) $r['capture_id'], true);
            foreach (['ok', 'altered', 'missing'] as $k) {
                $tot[$k] += $v[$k];
            }
        }
        return $tot;
    }

    /** Totali per la pagina del registro e il segnale nel menu. */
    public static function summary(): array
    {
        $r = Database::get()->query("SELECT COUNT(*) AS files, COUNT(DISTINCT capture_id) AS captures, COALESCE(SUM(size_bytes), 0) AS bytes,
            SUM(basis = 'creation') AS at_creation, SUM(check_result = 'altered') AS altered, SUM(check_result = 'missing') AS missing,
            SUM(checked_at IS NULL) AS unchecked, MAX(checked_at) AS last_check FROM custody_files")->fetch();
        $r = array_map(fn($v) => is_numeric($v) ? (int) $v : $v, $r);
        foreach (['altered', 'missing'] as $k) {
            $r[$k] += (int) Database::get()->query("SELECT COUNT(*) FROM report_issues WHERE check_result = '$k'")->fetchColumn();
        }
        return $r;
    }

    public static function problems(): int
    {
        return (int) Database::get()->query("SELECT (SELECT COUNT(*) FROM custody_files WHERE check_result IN ('altered', 'missing'))
            + (SELECT COUNT(*) FROM report_issues WHERE check_result IN ('altered', 'missing'))")->fetchColumn();
    }

    // ---------- Fatti da registrare altrove ----------

    /** Prima dell'eliminazione: le impronte vanno nel registro, che resta. */
    public static function recordDeletion(array $capture): void
    {
        $files = self::files((int) $capture['id']);
        $logged = self::loggedHashes((int) $capture['id']);
        foreach ($files as $f) {
            self::log('deleted', self::about($capture) + ['role' => $f['role'], 'sha256' => $logged[$f['role']] ?? $f['sha256'], 'size_bytes' => $f['size_bytes']]);
        }
        if (!$files) {
            self::log('deleted', self::about($capture));
        }
    }

    public static function recordExport(array $capture, string $what, ?string $sha256 = null, ?int $size = null, ?string $role = null): void
    {
        self::log('exported', self::about($capture) + ['detail' => $what, 'sha256' => $sha256, 'size_bytes' => $size, 'role' => $role]);
    }

    /**
     * Scheda di una ripresa per i report: provenienza, area, impronte.
     * Le coordinate escono solo negli export, mai nelle pubblicazioni.
     */
    public static function sheet(array $capture): array
    {
        $p = ImageryAttribution::provenance($capture);
        $info = ImageryAttribution::forCapture($capture);
        $origin = [];
        foreach (Capture::chain($capture) as [, $m]) {
            $origin += array_intersect_key($m, ['fetched_at' => 1, 's2_pass' => 1, 's1_pass' => 1, 'tile_source' => 1, 'wayback' => 1]);
        }
        $geo = Capture::resolveGeoRef($capture);
        $mpp = Capture::resolveMpp($capture);
        $corners = $geo ? array_map(function ($f) use ($geo) {
            [$lon, $lat] = Capture::fracToLonLat($geo, $f[0], $f[1]);
            return [round($lon, 7), round($lat, 7)];
        }, [[0, 0], [1, 0], [1, 1], [0, 1]]) : null;
        $meta = json_decode($capture['meta_json'] ?? '', true) ?: [];
        return [
            'id' => (int) $capture['id'],
            'label' => $capture['label'],
            'source' => $p['source'] ?: Capture::sourceLabel($capture),
            'sensor' => $p['sensor'],
            'sensor_resolution_m' => $p['resolution_m'],
            'capture_date' => $capture['capture_date'],
            'acquired' => $p['acquired'],
            'acquired_utc' => $origin['s2_pass']['datetime'] ?? $origin['s1_pass']['datetime'] ?? null,
            'orbit' => $p['orbit'],
            'cloud' => $p['cloud'],
            'fetched_at' => $origin['fetched_at'] ?? null,
            'attribution' => $info['credit'] ?? null,
            'derived_from' => isset($meta['source_capture_id']) ? (int) $meta['source_capture_id'] : null,
            'width' => (int) $capture['width'],
            'height' => (int) $capture['height'],
            'pixel_size_m' => $mpp ? round(($mpp['mpp_x'] + $mpp['mpp_y']) / 2, 3) : null,
            'corners_lon_lat' => $corners,
            'rotation' => $geo ? $geo['rotation'] : null,
            'files' => array_map(fn($f) => [
                'role' => $f['role'], 'sha256' => $f['sha256'], 'size_bytes' => (int) $f['size_bytes'],
                'recorded_at' => $f['recorded_at'] . 'Z', 'at_creation' => $f['basis'] === 'creation',
                'checked_at' => $f['checked_at'] ? $f['checked_at'] . 'Z' : null, 'check_result' => $f['check_result'],
            ], self::files((int) $capture['id'])),
        ];
    }
}
