<?php

/**
 * Lavori in background con avanzamento (vedi migrations/001_jobs.sql).
 *
 * Scaricamenti, confronti e rilevamenti duravano fino a qualche minuto
 * dentro una sola richiesta: la pagina restava ferma senza dire a che punto
 * fosse, e cambiando pagina non si sapeva più se il lavoro fosse finito.
 * Ora la richiesta registra il lavoro e avvia un processo PHP separato
 * (cli/run_job.php) che lo esegue e aggiorna avanzamento e messaggio; la
 * pagina li legge (api/jobs.php) e, se la si riapre, ritrova i lavori in
 * corso dello studio.
 *
 * Nessun demone né coda esterna: un processo per lavoro, avviato dal
 * webserver. Ne lavorano MAX_RUNNING insieme (max_jobs in config.php): gli
 * altri processi aspettano il loro turno, in ordine d'arrivo. Se l'avvio in
 * background non è possibile (exec disabilitato) il lavoro viene eseguito
 * dentro la richiesta, come prima, senza aspettare.
 */
final class Job
{
    /** Lavori eseguiti insieme: oltre, il server si divide fra troppi e finiscono tutti più tardi. */
    private const MAX_RUNNING = 3;
    /** Lavori non finiti, in corso o in coda, oltre i quali non se ne accettano altri. */
    public const MAX_ACTIVE = 30;
    /** Ogni quanto chi è in coda guarda se tocca a lui, in microsecondi. */
    private const TURN_CHECK_US = 1000000;

    /** Tipi di lavoro: nome => funzione che lo esegue, fn(array $params, callable $progress): mixed. */
    private static function handlers(): array
    {
        return [
            'fetch' => fn(array $p, callable $progress) => CaptureFetcher::fetchAndSave($p, null, $progress),
            'compare' => fn(array $p, callable $progress) => ComparisonRunner::run($p, $progress),
            'detect' => fn(array $p, callable $progress) => ['detection' => DetectionView::forClient(DetectionRunner::run($p, $progress))],
            'detail' => fn(array $p, callable $progress) => DetailFetcher::run($p, $progress),
            'import_tiles' => fn(array $p, callable $progress) => TileImporter::run($p, $progress),
            'import_geotiff' => fn(array $p, callable $progress) => GeoTiff::run($p, $progress),
            'series' => fn(array $p, callable $progress) => AreaSeries::run($p, $progress),
            'damage' => fn(array $p, callable $progress) => DamageMap::run($p, $progress),
            'ships' => fn(array $p, callable $progress) => ShipScan::run($p, $progress),
            'animation' => fn(array $p, callable $progress) => Animation::run($p, $progress),
            'verify_custody' => fn(array $p, callable $progress) => CustodyCheck::verifyAll($p, $progress),
        ];
    }

    public static function types(): array
    {
        return array_keys(self::handlers());
    }

    /** Registra il lavoro e lo avvia; se lo stesso è già in corso rende quello. @return int id */
    public static function start(string $type, ?int $studyId, array $params): int
    {
        [$id, $existing] = self::register($type, $studyId, $params);
        if (!$existing && !self::spawn($id)) {
            @set_time_limit(0);
            self::execute($id);
        }
        return $id;
    }

    /**
     * Mette il lavoro in coda, a meno che non ce ne sia già uno uguale non
     * ancora finito: un doppio clic, una pagina ricaricata o un telefono che
     * ripete la richiesta su una rete incerta facevano partire due volte lo
     * stesso lavoro, con due riprese identiche e la quota spesa due volte.
     *
     * @return array{0:int, 1:bool} id, ed era già in corso?
     * @throws JobQueueFull se ce ne sono già MAX_ACTIVE
     */
    public static function register(string $type, ?int $studyId, array $params): array
    {
        if (!isset(self::handlers()[$type])) {
            throw new InvalidArgumentException('Tipo di lavoro non valido');
        }
        // Prima chi è fermo si dichiara fermo, o terrebbe il posto a quello nuovo.
        self::checkActive();

        return Database::atomic(function () use ($type, $studyId, $params): array {
            $db = Database::get();
            $active = $db->query("SELECT * FROM jobs WHERE status IN ('queued', 'running')")->fetchAll();
            $same = self::identity($params);
            foreach ($active as $row) {
                if ($row['type'] === $type && ($row['study_id'] === null ? null : (int) $row['study_id']) === $studyId
                    && self::identity(json_decode($row['params_json'], true) ?: []) === $same) {
                    return [(int) $row['id'], true];
                }
            }
            if (count($active) >= self::MAX_ACTIVE) {
                throw new JobQueueFull('Ci sono già ' . count($active) . ' lavori in corso o in coda: aspetta che ne finisca qualcuno, o annullane.');
            }
            // Il processo del lavoro non ha una sessione: chi lo ha chiesto va nel
            // registro di custodia (vedi Custody::actor).
            $params['_actor'] = Custody::actor();
            $db->prepare('INSERT INTO jobs (type, study_id, params_json, message) VALUES (:t, :s, :p, :m)')
                ->execute([':t' => $type, ':s' => $studyId, ':p' => json_encode($params), ':m' => 'In coda…']);
            return [(int) $db->lastInsertId(), false];
        });
    }

    /** Segna come interrotti i lavori non finiti che non hanno più un processo. */
    private static function checkActive(): void
    {
        array_map([self::class, 'checkAlive'], Database::get()->query("SELECT * FROM jobs WHERE status IN ('queued', 'running')")->fetchAll());
    }

    /** I parametri che distinguono un lavoro da un altro, in un ordine fisso. */
    private static function identity(array $params): string
    {
        unset($params['_actor']);
        $sort = function (array $a) use (&$sort): array {
            if (!array_is_list($a)) {
                ksort($a);
            }
            return array_map(fn($v) => is_array($v) ? $sort($v) : (is_numeric($v) ? (float) $v : $v), $a);
        };
        return (string) json_encode($sort($params));
    }

    /**
     * Annulla un lavoro in coda o in corso: ferma il suo processo e lo segna.
     * Ciò che il servizio di analisi sta già calcolando arriva in fondo, ma
     * nessuno lo salva (i file li toglie StorageMaintenance).
     *
     * @return bool false se era già finito o non si può fermare
     */
    public static function cancel(int $id): bool
    {
        $row = self::row($id);
        if (!$row || !in_array($row['status'], ['queued', 'running'], true)) {
            return false;
        }
        $stop = Database::get()->prepare("UPDATE jobs SET status = 'error', error = 'Annullato.', message = 'Annullato.', finished_at = datetime('now') WHERE id = :id AND status = :st");
        if ($row['status'] === 'queued') {
            // Il suo processo, se aspetta il turno, se ne accorge ed esce.
            $stop->execute([':id' => $id, ':st' => 'queued']);
            if ($stop->rowCount() === 1) {
                return true;
            }
            $row = self::row($id); // è partito proprio adesso
        }
        $pid = (int) ($row['pid'] ?? 0);
        if (!$pid) {
            return false; // eseguito dentro una richiesta: non c'è un processo da fermare
        }
        if (self::processAlive($pid, $id) && !self::kill($pid)) {
            return false;
        }
        $stop->execute([':id' => $id, ':st' => 'running']);
        return $stop->rowCount() === 1;
    }

    /** Ferma il processo di un lavoro: con setsid guida un gruppo tutto suo, e si ferma quello. */
    private static function kill(int $pid): bool
    {
        if (!function_exists('posix_kill')) {
            return false;
        }
        return @posix_kill(-$pid, 15) || @posix_kill($pid, 15);
    }

    /**
     * Avvia cli/run_job.php staccato dalla richiesta. Con setsid il processo
     * ha una sessione propria: non riceve i segnali rivolti al gruppo del
     * processo Apache che lo ha lanciato (un riavvio "graceful" non lo
     * tocca). L'uscita d'errore va in jobs.log accanto al database, per
     * capire perché un processo non è partito. @return bool avviato
     */
    private static function spawn(int $id): bool
    {
        $php = PHP_BINDIR . '/php';
        $script = realpath(__DIR__ . '/../cli/run_job.php');
        if (!function_exists('exec') || !is_executable($php) || !$script) {
            return false;
        }
        $log = self::logFile();
        $cmd = sprintf('%s %s %d < /dev/null >> %s 2>&1 & echo $!',
            is_executable('/usr/bin/setsid') ? '/usr/bin/setsid ' . escapeshellarg($php) : escapeshellarg($php),
            escapeshellarg($script), $id, escapeshellarg($log));
        $out = [];
        @exec($cmd, $out, $code);
        // Il codice d'uscita di una riga che termina con & è sempre 0:
        // conta il PID restituito, e che il processo esista ancora un
        // istante dopo (o abbia già preso in carico il lavoro).
        $pid = (int) trim($out[0] ?? '');
        if ($code !== 0 || $pid <= 0) {
            return false;
        }
        // Il processo può essere ancora la shell che sta per avviare PHP:
        // si riprova per un secondo al massimo prima di concludere che non
        // è partito.
        for ($i = 0; $i < 10; $i++) {
            usleep(100000);
            $job = self::row($id);
            if (!$job) {
                return false;
            }
            if ($job['status'] !== 'queued' || self::processAlive($pid, $id)) {
                return true;
            }
            if (!is_dir("/proc/$pid") && !(function_exists('posix_kill') && posix_kill($pid, 0))) {
                break; // il processo non esiste più
            }
        }
        return (self::row($id)['status'] ?? 'queued') !== 'queued';
    }

    /**
     * Dove va l'uscita d'errore dei processi. Se il webserver non può scrivere
     * in jobs.log la shell non avvia nemmeno il comando: il lavoro finiva
     * dentro la richiesta, senza che niente lo dicesse. Meglio rinunciare al
     * registro che al processo.
     */
    private static function logFile(): string
    {
        $log = dirname(Config::get()['db_path']) . '/jobs.log';
        if (!file_exists($log) && @touch($log)) {
            @chmod($log, 0660);
        }
        if (is_writable($log)) {
            return $log;
        }
        error_log("OrbitalEye: $log non è scrivibile dal webserver, gli errori dei lavori in background vanno persi (vedi fix_permissions.sh)");
        return '/dev/null';
    }

    /** Quanti lavori possono girare insieme (max_jobs in config.php). */
    private static function maxRunning(): int
    {
        return max(1, (int) (Config::get()['max_jobs'] ?? self::MAX_RUNNING));
    }

    /**
     * Prende in carico un lavoro in coda, se c'è un posto libero e nessuno
     * aspetta da prima. Un'istruzione sola: un lavoro parte una volta sola, e
     * due processi insieme non prendono lo stesso posto.
     * @param int|null $max posti in tutto, null per non aspettare nessuno
     */
    private static function take(int $id, ?int $pid, ?int $max): bool
    {
        $turn = $max === null ? '' : " AND (SELECT COUNT(*) FROM jobs WHERE status = 'running') < $max
            AND NOT EXISTS (SELECT 1 FROM jobs WHERE status = 'queued' AND pid IS NOT NULL AND id < :id)";
        $stmt = Database::get()->prepare("UPDATE jobs SET status = 'running', pid = :pid, started_at = datetime('now'), progress_at = datetime('now'), message = 'Avvio…'
            WHERE id = :id AND status = 'queued'$turn");
        $stmt->execute([':pid' => $pid, ':id' => $id]);
        return $stmt->rowCount() === 1;
    }

    /**
     * Aspetta il turno del lavoro $id e lo prende in carico. Il PID si scrive
     * subito: distingue chi aspetta da chi non è mai partito (vedi checkAlive).
     * @return bool false se nel frattempo è stato annullato, o preso da un altro
     */
    private static function waitTurn(int $id, int $pid): bool
    {
        $max = self::maxRunning();
        $db = Database::get();
        $wait = $db->prepare("UPDATE jobs SET pid = :pid, message = :m WHERE id = :id AND status = 'queued'");
        $wait->execute([':pid' => $pid, ':m' => 'In coda…', ':id' => $id]);
        for ($first = true; !self::take($id, $pid, $max); $first = false) {
            if ((self::row($id)['status'] ?? '') !== 'queued') {
                return false;
            }
            if ($first) {
                $wait->execute([':pid' => $pid, ':m' => $max === 1 ? 'In coda: parte quando finisce il lavoro in corso.' : "In coda: parte appena si libera uno dei $max posti.", ':id' => $id]);
            }
            // Chi occupa un posto senza più un processo va tolto da qui: nessuno
            // potrebbe avere la pagina aperta.
            self::checkActive();
            usleep(self::TURN_CHECK_US);
        }
        return true;
    }

    /** Esegue un lavoro in coda (dal processo di cli/run_job.php). */
    public static function execute(int $id): void
    {
        $db = Database::get();
        // Il PID solo per il processo dedicato: eseguito dentro la richiesta
        // (ripiego) il processo è quello del webserver, che non va confuso
        // con un lavoro (vedi processAlive); vale allora solo MAX_SILENCE.
        if (!(PHP_SAPI === 'cli' ? self::waitTurn($id, getmypid()) : self::take($id, null, null))) {
            return;
        }
        $job = self::decode(self::row($id));
        $handler = self::handlers()[$job['type']] ?? null;
        $actorBefore = Custody::$actor;
        Custody::$actor = is_string($job['params']['_actor'] ?? null) ? $job['params']['_actor'] : $actorBefore;
        unset($job['params']['_actor']);
        $progress = function (int $percent, string $message) use ($id): void {
            Database::get()->prepare("UPDATE jobs SET progress = :p, message = :m, progress_at = datetime('now') WHERE id = :id AND status = 'running'")
                ->execute([':p' => max(0, min(100, $percent)), ':m' => $message, ':id' => $id]);
        };
        try {
            if (!$handler) {
                throw new RuntimeException('Tipo di lavoro sconosciuto');
            }
            $result = $handler($job['params'], $progress);
            // Solo se ancora "in esecuzione": un lavoro già dichiarato
            // fermo (MAX_SILENCE) o annullato resta tale per chi lo ha visto fallire.
            $db->prepare("UPDATE jobs SET status = 'done', progress = 100, message = 'Completato.', result_json = :r, finished_at = datetime('now') WHERE id = :id AND status = 'running'")
                ->execute([':r' => json_encode($result, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR), ':id' => $id]);
        } catch (Throwable $e) {
            $db->prepare("UPDATE jobs SET status = 'error', error = :e, message = 'Non riuscito.', finished_at = datetime('now') WHERE id = :id AND status = 'running'")
                ->execute([':e' => $e->getMessage(), ':id' => $id]);
        } finally {
            Custody::$actor = $actorBefore;
        }
    }

    public static function find(int $id): ?array
    {
        $row = self::row($id);
        return $row ? self::decode(self::checkAlive($row)) : null;
    }

    private static function row(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM jobs WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->fetch() ?: null;
    }

    /** Lavori non ancora finiti di uno studio (per riprenderne il segno riaprendo la pagina). */
    public static function activeForStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare("SELECT * FROM jobs WHERE study_id = :s AND status IN ('queued', 'running') ORDER BY id");
        $stmt->execute([':s' => $studyId]);
        return array_values(array_filter(array_map(
            fn($r) => self::decode(self::checkAlive($r)),
            $stmt->fetchAll()
        ), fn($j) => in_array($j['status'], ['queued', 'running'], true)));
    }

    /**
     * Pulizia: lavori conclusi da più di una settimana (il risultato vero —
     * ripresa, confronto, rilevamento — è già salvato altrove). Un giorno era
     * poco: chi riapriva l'app dopo non sapeva più com'era finito.
     */
    public static function purgeOld(): int
    {
        return Database::get()->exec("DELETE FROM jobs WHERE status IN ('done', 'error') AND finished_at < datetime('now', '-7 days')");
    }

    /** Lavori degli ultimi giorni, di tutti gli studi, dal più recente. */
    public static function recent(int $limit = 50): array
    {
        $rows = Database::get()->query('SELECT * FROM jobs ORDER BY id DESC LIMIT ' . max(1, min(200, $limit)))->fetchAll();
        return array_map(fn($r) => self::decode(self::checkAlive($r)), $rows);
    }

    /**
     * Silenzio massimo di un lavoro, in secondi dall'ultimo avanzamento: oltre,
     * è bloccato. Prima si contava la durata intera, e dopo venti minuti una
     * serie di anni o una mappa dei danni risultavano fallite mentre il loro
     * processo continuava: chi riprovava si trovava un doppione.
     */
    private const MAX_SILENCE = 1200;
    /** Qui una sola chiamata al servizio di analisi può durare di più (vedi DamageMap::TIMEOUT). */
    private const MAX_SILENCE_OF = ['animation' => 2100, 'damage' => 2100];

    /**
     * Un lavoro "in esecuzione" il cui processo non esiste più (server
     * riavviato, processo interrotto) non finirebbe mai: va segnato come
     * interrotto. Così anche un lavoro che non avanza da oltre MAX_SILENCE
     * secondi — dopo averne fermato il processo, o potrebbe ancora salvare
     * qualcosa — e uno in coda da oltre due minuti senza un processo che
     * aspetti il turno (mai partito).
     */
    private static function checkAlive(array $row): array
    {
        if (!in_array($row['status'], ['queued', 'running'], true)) {
            return $row; // finito: il suo processo non c'è più, com'è giusto
        }
        $error = null;
        if (!empty($row['pid']) && !self::processAlive((int) $row['pid'], (int) $row['id'])) {
            $error = 'Lavoro interrotto (processo terminato prima della fine): riprova.';
        } elseif ($row['status'] === 'running') {
            if (($last = $row['progress_at'] ?? $row['started_at']) && strtotime($last . ' UTC') < time() - ($max = self::MAX_SILENCE_OF[$row['type']] ?? self::MAX_SILENCE)) {
                $error = 'Lavoro interrotto: fermo da oltre ' . intdiv($max, 60) . ' minuti. Riprova.';
                if (!empty($row['pid'])) {
                    self::kill((int) $row['pid']);
                }
            }
        } elseif ($row['status'] === 'queued' && empty($row['pid']) && strtotime($row['created_at'] . ' UTC') < time() - 120) {
            $error = 'Lavoro mai partito: riprova.';
        }
        if ($error === null) {
            return $row;
        }
        $stmt = Database::get()->prepare("UPDATE jobs SET status = 'error', error = :e, message = 'Non riuscito.', finished_at = datetime('now') WHERE id = :id AND status = :st");
        $stmt->execute([':e' => $error, ':id' => $row['id'], ':st' => $row['status']]);
        // Nessuna riga cambiata: il lavoro è finito nel frattempo (il
        // processo è terminato DOPO aver scritto l'esito). Vale quello.
        return $stmt->rowCount() === 1 ? self::row((int) $row['id']) : (self::row((int) $row['id']) ?? $row);
    }

    /**
     * Il processo $pid è ancora il lavoro $id? Il solo PID non basta: dopo
     * la fine del lavoro il sistema può riassegnarlo a un altro processo, e
     * il lavoro risulterebbe in corso per sempre. Dove /proc è leggibile si
     * controlla la riga di comando.
     */
    private static function processAlive(int $pid, int $id): bool
    {
        $cmdline = @file_get_contents("/proc/$pid/cmdline");
        if ($cmdline !== false) {
            $args = explode("\0", rtrim($cmdline, "\0"));
            return in_array((string) $id, $args, true)
                && (bool) array_filter($args, fn($a) => str_ends_with($a, 'run_job.php'));
        }
        if (function_exists('posix_kill')) {
            // Segnale 0: solo verifica. EPERM vuol dire che esiste ma è di
            // un altro utente.
            return posix_kill($pid, 0) || posix_get_last_error() === 1;
        }
        return false;
    }

    private static function decode(array $row): array
    {
        $row['params'] = json_decode($row['params_json'] ?? '[]', true) ?: [];
        $row['result'] = $row['result_json'] !== null ? json_decode($row['result_json'], true) : null;
        unset($row['params_json'], $row['result_json']);
        return $row;
    }
}
