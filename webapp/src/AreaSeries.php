<?php

/**
 * Serie temporali Sentinel di un'area: a ogni passaggio la media di vegetazione,
 * bruciato, umidità e acqua (Sentinel-2) o dell'eco radar (Sentinel-1), calcolata
 * da Copernicus senza scaricare immagini. Anni di storia costano quanto poche
 * riprese (vedi python-service/app/core/timeseries.py).
 *
 * Una serie sorvegliata si aggiorna da sola con il cron
 * (cli/run_scheduled_downloads.php) e crea un alert quando un valore esce da ciò
 * che ci si aspettava, confermato dal passaggio successivo (vedi SeriesAnomaly).
 */
final class AreaSeries
{
    public const SENSORS = ['s2' => 'Sentinel-2 (ottico)', 's1' => 'Sentinel-1 (radar)'];
    public const MAX_NAME = 80;
    public const MAX_YEARS = 5;
    public const MAX_PER_STUDY = 20;
    /** Giorni fra due aggiornamenti di una serie sorvegliata: meno di un passaggio Sentinel-2. */
    public const WATCH_DAYS = 2;
    /** Un anno per richiesta: oltre, la risposta può superare i tempi del servizio. */
    private const CHUNK_DAYS = 365;
    /** Gli ultimi giorni si rileggono sempre: un passaggio può arrivare in catalogo in ritardo o a pezzi. */
    private const REREAD_DAYS = 10;
    private const TIMEOUT = 420;
    /** Parte d'acqua oltre la quale gli altri indici ne risentono. */
    private const WET = 0.05;
    /**
     * Parte dell'area che deve essere leggibile, rispetto al meglio della serie:
     * con le nuvole la media è quella di un pezzo dell'area; con un taglio di
     * fascia del radar è quella di un altro posto.
     */
    private const MIN_CLEAR = ['s2' => 0.6, 's1' => 0.9];

    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM area_series WHERE study_id = :s ORDER BY id');
        $stmt->execute([':s' => $studyId]);
        return array_map([self::class, 'decode'], $stmt->fetchAll());
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM area_series WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? self::decode($row) : null;
    }

    private static function decode(array $row): array
    {
        return [
            'id' => (int) $row['id'], 'study_id' => (int) $row['study_id'], 'name' => $row['name'],
            'ring' => json_decode($row['ring_json'], true) ?: [],
            'sensors' => explode(',', $row['sensors']),
            'date_from' => $row['date_from'],
            'synced' => json_decode($row['synced_json'], true) ?: [],
            'watch' => (bool) $row['watch'], 'sensitivity' => $row['sensitivity'],
            'alerted' => $row['alerted_json'] === null ? null : (json_decode($row['alerted_json'], true) ?: []),
            'next_run_at' => $row['next_run_at'], 'fail_count' => (int) $row['fail_count'], 'last_error' => $row['last_error'],
            'updated_at' => $row['updated_at'], 'created_at' => $row['created_at'],
        ];
    }

    /**
     * @param array{area?:string, name?:string, sensors?:array, years?:int, watch?:bool, sensitivity?:string} $p
     * @return array valori controllati, pronti per create ed estimate
     */
    public static function validate(array $study, array $p): array
    {
        $area = StudyArea::choices($study)[(string) ($p['area'] ?? 'study')] ?? null;
        if (!$area) {
            throw new InvalidArgumentException('Area non trovata: lo studio non ha un\'area o la zona è stata eliminata.');
        }
        $sensors = array_values(array_intersect(array_keys(self::SENSORS), (array) ($p['sensors'] ?? [])));
        if (!$sensors) {
            throw new InvalidArgumentException('Scegli almeno un sensore.');
        }
        $years = max(1, min(self::MAX_YEARS, (int) ($p['years'] ?? 2)));
        $name = is_string($p['name'] ?? null) ? trim($p['name']) : '';
        return [
            'name' => mb_substr($name !== '' ? $name : $area['name'], 0, self::MAX_NAME),
            'ring' => $area['ring'],
            'sensors' => $sensors,
            'date_from' => gmdate('Y-m-d', strtotime("-$years years")),
            'watch' => !empty($p['watch']),
            'sensitivity' => isset(SeriesAnomaly::SENSITIVITY[$p['sensitivity'] ?? '']) ? $p['sensitivity'] : 'normal',
        ];
    }

    /** Costo previsto in unità Copernicus. */
    public static function estimate(array $valid): array
    {
        return (new PythonServiceClient())->post('/monitor/series/estimate', [
            'ring' => $valid['ring'], 'sensors' => $valid['sensors'],
            'date_from' => $valid['date_from'], 'date_to' => gmdate('Y-m-d'),
        ]);
    }

    /** Lavoro "series": crea la serie, o aggiorna quella indicata, e ne legge i valori. */
    public static function run(array $p, ?callable $progress = null): array
    {
        if (!empty($p['series_id'])) {
            $series = self::find((int) $p['series_id']);
            if (!$series || (isset($p['study_id']) && (int) $p['study_id'] !== $series['study_id'])) {
                throw new InvalidArgumentException('Serie non trovata');
            }
            $points = self::update($series['id'], $progress);
            if ($series['alerted'] === null) {
                self::remember($series['id']);
            }
            self::succeeded($series);
            return ['series_id' => $series['id'], 'new_points' => $points];
        }
        $study = Study::find((int) ($p['study_id'] ?? 0));
        if (!$study) {
            throw new InvalidArgumentException('Studio non trovato');
        }
        if (count(self::forStudy((int) $study['id'])) >= self::MAX_PER_STUDY) {
            throw new InvalidArgumentException('Questo studio ha già ' . self::MAX_PER_STUDY . ' serie: eliminane una.');
        }
        $id = self::create((int) $study['id'], self::validate($study, $p));
        try {
            $points = self::update($id, $progress);
        } catch (Throwable $e) {
            // Senza neanche un punto la serie appena chiesta non serve a niente;
            // con una parte sì, ma va detto, o la si chiederebbe da capo.
            if (!self::points($id)) {
                self::delete($id);
                throw $e;
            }
            throw new RuntimeException(rtrim($e->getMessage(), '. ') . '. La parte già letta è salvata: la serie è in elenco e si completa con ↻ Aggiorna.', 0, $e);
        }
        if (!$points) {
            self::delete($id);
            throw new RuntimeException('Nessun passaggio leggibile sull\'area nel periodo: serie non creata.');
        }
        // Le anomalie della storia già passata si vedono nel grafico, non diventano alert.
        self::remember($id);
        Study::touch((int) $study['id']);
        return ['series_id' => $id, 'new_points' => $points];
    }

    public static function create(int $studyId, array $valid): int
    {
        Database::get()->prepare('INSERT INTO area_series (study_id, name, ring_json, sensors, date_from, watch, sensitivity, next_run_at)
            VALUES (:s, :n, :r, :sen, :d, :w, :sens, :nr)')->execute([
            ':s' => $studyId, ':n' => $valid['name'], ':r' => json_encode($valid['ring']), ':sen' => implode(',', $valid['sensors']),
            ':d' => $valid['date_from'], ':w' => $valid['watch'] ? 1 : 0, ':sens' => $valid['sensitivity'],
            ':nr' => self::nextRun(self::WATCH_DAYS * 24),
        ]);
        return (int) Database::get()->lastInsertId();
    }

    public static function delete(int $id): void
    {
        Database::get()->prepare('DELETE FROM area_series WHERE id = :id')->execute([':id' => $id]);
    }

    public static function setWatch(int $id, bool $watch, string $sensitivity): void
    {
        if (!isset(SeriesAnomaly::SENSITIVITY[$sensitivity])) {
            throw new InvalidArgumentException('Sensibilità non valida');
        }
        $db = Database::get();
        $before = self::find($id);
        if ($watch) {
            $db->prepare('UPDATE area_series SET watch = 1, next_run_at = :now WHERE id = :id AND watch = 0')->execute([':now' => self::nextRun(0), ':id' => $id]);
        } else {
            $db->prepare('UPDATE area_series SET watch = 0 WHERE id = :id')->execute([':id' => $id]);
        }
        $db->prepare('UPDATE area_series SET sensitivity = :s WHERE id = :id')->execute([':s' => $sensitivity, ':id' => $id]);
        // Ciò che la pagina mostra già, anche con la nuova sensibilità, non è una novità.
        if ($before && $before['alerted'] !== null && ($watch && !$before['watch'] || $sensitivity !== $before['sensitivity'])) {
            self::remember($id);
        }
    }

    /** Segna come già viste tutte le anomalie presenti adesso. */
    private static function remember(int $id): void
    {
        self::transaction(function () use ($id) {
            if ($series = self::find($id)) {
                self::saveAlerted($series, self::analyse($series)['events']);
            }
        });
    }

    private static function saveAlerted(array $series, array $events): void
    {
        $keys = array_map(fn($e) => "{$e['metric']}:{$e['orbit']}:{$e['sign']}:{$e['from']}:{$e['to']}", $events);
        Database::get()->prepare('UPDATE area_series SET alerted_json = :a WHERE id = :id')
            ->execute([':a' => json_encode(array_slice(array_values(array_unique(array_merge($series['alerted'] ?? [], $keys))), -1000)), ':id' => $series['id']]);
    }

    /**
     * Stessa grandezza, stesso verso, periodi che si toccano: è la stessa
     * anomalia, anche se nel frattempo si è allungata o un passaggio arrivato in
     * ritardo ne ha spostato l'inizio.
     */
    private static function isKnown(array $event, array $alerted): bool
    {
        foreach ($alerted as $key) {
            [$metric, $orbit, $sign, $from, $to] = explode(':', $key) + ['', '', '', '', ''];
            if ($metric === $event['metric'] && (int) $orbit === $event['orbit'] && (int) $sign === $event['sign']
                && $event['from'] <= $to && $event['to'] >= $from) {
                return true;
            }
        }
        return false;
    }

    /** Dopo un aggiornamento riuscito l'errore di prima non vale più. */
    private static function succeeded(array $series): void
    {
        Database::get()->prepare('UPDATE area_series SET fail_count = 0, last_error = NULL WHERE id = :id')->execute([':id' => $series['id']]);
        if ($series['watch'] && $series['fail_count'] >= ScheduledDownload::ALERT_AFTER_FAILURES) {
            Alert::create($series['study_id'], null, null, "Serie \"{$series['name']}\": aggiornamento di nuovo riuscito, dopo {$series['fail_count']} tentativi falliti.");
        }
    }

    private static function transaction(callable $do): mixed
    {
        $db = Database::get();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $result = $do();
            $db->exec('COMMIT');
            return $result;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    private static function nextRun(float $hours): string
    {
        return gmdate('Y-m-d H:i:s', time() + (int) ($hours * 3600));
    }

    /**
     * Legge i passaggi mancanti, un anno per volta: se si interrompe, la volta
     * dopo riprende da dove era arrivata. @return int punti nuovi o aggiornati
     */
    public static function update(int $id, ?callable $progress = null): int
    {
        $progress = $progress ?? fn() => null;
        $series = self::find($id);
        if (!$series) {
            throw new InvalidArgumentException('Serie non trovata');
        }
        $today = gmdate('Y-m-d');
        $day = fn(string $date, int $add) => gmdate('Y-m-d', strtotime("$date UTC") + $add * 86400);
        $steps = [];
        foreach ($series['sensors'] as $sensor) {
            $synced = $series['synced'][$sensor] ?? null;
            $from = $synced ? max($series['date_from'], $day($synced, -self::REREAD_DAYS)) : $series['date_from'];
            for (; $from <= $today; $from = $day($to, 1)) {
                $to = min($today, $day($from, self::CHUNK_DAYS - 1));
                $steps[] = [$sensor, $from, $to];
            }
        }
        $count = 0;
        $db = Database::get();
        foreach ($steps as $i => [$sensor, $from, $to]) {
            $progress((int) (5 + 90 * $i / count($steps)), self::SENSORS[$sensor] . ': dal ' . format_date_it($from) . ' al ' . format_date_it($to) . '…');
            $result = (new PythonServiceClient())->post('/monitor/series', [
                'ring' => $series['ring'], 'sensors' => [$sensor], 'date_from' => $from, 'date_to' => $to,
                'time_budget_s' => self::TIMEOUT - 60,
            ], self::TIMEOUT);
            $points = $result['points'][$sensor] ?? [];
            self::transaction(function () use ($db, &$series, $id, $points, $sensor, $to) {
                if (!self::find($id)) {
                    throw new RuntimeException('La serie è stata eliminata durante la lettura.');
                }
                $insert = $db->prepare('INSERT INTO area_series_points (series_id, sensor, orbit, date, valid, values_json) VALUES (:s, :sen, :o, :d, :v, :j)
                    ON CONFLICT (series_id, sensor, orbit, date) DO UPDATE SET valid = excluded.valid, values_json = excluded.values_json');
                foreach ($points as $p) {
                    $insert->execute([':s' => $id, ':sen' => $sensor, ':o' => (int) ($p['orbit'] ?? 0), ':d' => $p['date'], ':v' => (int) $p['valid'], ':j' => json_encode($p['values'])]);
                }
                $series['synced'][$sensor] = $to;
                $db->prepare("UPDATE area_series SET synced_json = :j, updated_at = datetime('now') WHERE id = :id")
                    ->execute([':j' => json_encode($series['synced']), ':id' => $id]);
            });
            $count += count($points);
        }
        return $count;
    }

    /** @return array<int,array{sensor:string, orbit:int, date:string, valid:int, values:array}> */
    public static function points(int $id): array
    {
        $stmt = Database::get()->prepare('SELECT sensor, orbit, date, valid, values_json FROM area_series_points WHERE series_id = :s ORDER BY date, sensor, orbit');
        $stmt->execute([':s' => $id]);
        return array_map(fn($r) => ['sensor' => $r['sensor'], 'orbit' => (int) $r['orbit'], 'date' => $r['date'], 'valid' => (int) $r['valid'],
            'values' => json_decode($r['values_json'], true) ?: []], $stmt->fetchAll());
    }

    /**
     * Tutto ciò che serve a grafici, elenco delle anomalie e alert: per ogni
     * grandezza (e orbita, per il radar) i valori sereni con l'atteso.
     *
     * @return array{tracks:array, events:array, passes:array}
     */
    public static function analyse(array $series): array
    {
        $groups = [];
        foreach (self::points($series['id']) as $p) {
            $groups[$p['sensor'] . ':' . $p['orbit']][] = $p;
        }
        $tracks = $events = $passes = [];
        ksort($groups, SORT_NATURAL);
        foreach ($groups as $points) {
            $sensor = $points[0]['sensor'];
            $most = max(1, max(array_column($points, 'valid')));
            $clear = array_values(array_filter($points, fn($p) => $p['valid'] >= self::MIN_CLEAR[$sensor] * $most));
            $passes[] = ['sensor' => $sensor, 'orbit' => $points[0]['orbit'], 'read' => count($points), 'used' => count($clear)];
            foreach (SeriesAnomaly::METRICS as $metric => $m) {
                if ($m['sensor'] !== $sensor) {
                    continue;
                }
                $values = [];
                foreach ($clear as $p) {
                    if (is_numeric($p['values'][$metric] ?? null)) {
                        $values[] = ['date' => $p['date'], 'value' => (float) $p['values'][$metric]];
                    }
                }
                $evaluated = SeriesAnomaly::evaluate($metric, $values, $series['sensitivity']);
                $tracks[] = ['metric' => $metric, 'orbit' => $points[0]['orbit'], 'points' => $evaluated];
                foreach (SeriesAnomaly::events($metric, $evaluated) as $e) {
                    $events[] = $e + ['orbit' => $points[0]['orbit'], 'text' => SeriesAnomaly::sentence($e, $metric !== 'water' && self::hasWater($clear, $e))];
                }
            }
        }
        usort($events, fn($a, $b) => [$b['confirmed'], $a['metric']] <=> [$a['confirmed'], $b['metric']]);
        return ['tracks' => $tracks, 'events' => $events, 'passes' => $passes];
    }

    /**
     * Sull'acqua NDVI, NBR e NDMI sono bassi per conto loro: se nell'area ce n'è, il
     * livello che sale o scende li muove tutti, e non è un incendio.
     */
    private static function hasWater(array $points, array $event): bool
    {
        $from = gmdate('Y-m-d', strtotime($event['from'] . ' UTC') - 60 * 86400);
        foreach ($points as $p) {
            if ($p['date'] >= $from && $p['date'] <= $event['to'] && ($p['values']['water'] ?? 0) >= self::WET) {
                return true;
            }
        }
        return false;
    }

    /** Tutte le serie sorvegliate, con il titolo dello studio (schedules.php). */
    public static function watchedWithStudy(): array
    {
        return array_map(fn($r) => self::decode($r) + ['study_title' => $r['study_title']], Database::get()
            ->query('SELECT a.*, s.title AS study_title FROM area_series a JOIN studies s ON s.id = a.study_id WHERE a.watch = 1 ORDER BY s.title, a.id')->fetchAll());
    }

    /** Serie sorvegliate da aggiornare adesso. */
    public static function due(): array
    {
        return array_map([self::class, 'decode'], Database::get()
            ->query("SELECT * FROM area_series WHERE watch = 1 AND (next_run_at IS NULL OR datetime(next_run_at, '-30 minutes') <= datetime('now')) ORDER BY id")->fetchAll());
    }

    /** Giro del cron: aggiorna le serie sorvegliate e crea gli alert. */
    public static function runDue(callable $log): void
    {
        foreach (self::due() as $series) {
            try {
                $count = self::update($series['id']);
                $alerts = self::alertNew($series);
                Database::get()->prepare('UPDATE area_series SET next_run_at = :n WHERE id = :id')
                    ->execute([':n' => self::nextRun(self::WATCH_DAYS * 24), ':id' => $series['id']]);
                self::succeeded($series);
                $log("Serie #{$series['id']} ({$series['name']}): $count passaggi letti" . ($alerts ? ", $alerts anomalie nuove" : '') . '.');
            } catch (Throwable $e) {
                if (!self::find($series['id'])) { // eliminata, o eliminato lo studio, durante la lettura
                    $log("Serie #{$series['id']} ({$series['name']}): eliminata nel frattempo.");
                    continue;
                }
                $error = AppSettings::redact($e->getMessage());
                $failures = $series['fail_count'] + 1;
                Database::get()->prepare('UPDATE area_series SET fail_count = :f, last_error = :e, next_run_at = :n WHERE id = :id')
                    ->execute([':f' => $failures, ':e' => $error, ':n' => self::nextRun(ScheduledDownload::retryHours($failures, self::WATCH_DAYS)), ':id' => $series['id']]);
                $log("Serie #{$series['id']} ({$series['name']}): ERRORE: $error");
                if ($failures === ScheduledDownload::ALERT_AFTER_FAILURES) {
                    Alert::create($series['study_id'], null, null, "Serie \"{$series['name']}\": aggiornamento non riuscito per $failures volte di fila: $error. Finché non torna a funzionare quest'area non è sorvegliata.");
                }
            }
        }
    }

    /**
     * Un alert per le anomalie confermate dall'ultima volta, tutte insieme: un
     * incendio muove tre indici, ed è una notizia sola. @return int anomalie nuove
     */
    public static function alertNew(array $series): int
    {
        return self::transaction(function () use ($series) {
            // Riletta: durante l'aggiornamento può essere stata sospesa o cambiata.
            $series = self::find($series['id']);
            if (!$series || !$series['watch']) {
                return 0;
            }
            $events = self::analyse($series)['events'];
            // Prima lettura completa (la creazione si era interrotta): è storia, non una novità.
            $new = $series['alerted'] === null ? [] : array_values(array_filter($events, fn($e) => !self::isKnown($e, $series['alerted'])));
            if ($new || $series['alerted'] === null) {
                self::saveAlerted($series, $events);
            }
            if ($new) {
                $lines = array_map(fn($e) => $e['text'] . ($e['orbit'] ? " (orbita {$e['orbit']})" : ''), $new);
                Alert::create($series['study_id'], null, null, "Serie \"{$series['name']}\", valori fuori dall'atteso. " . implode('. ', $lines) . '.');
            }
            return count($new);
        });
    }

    /** I valori in CSV, compresi i passaggi scartati per nuvole. */
    public static function csv(array $series): string
    {
        $most = [];
        $points = self::points($series['id']);
        foreach ($points as $p) {
            $key = $p['sensor'] . $p['orbit'];
            $most[$key] = max($most[$key] ?? 1, $p['valid']);
        }
        $metrics = array_keys(array_filter(SeriesAnomaly::METRICS, fn($m) => in_array($m['sensor'], $series['sensors'], true)));
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['data', 'sensore', 'orbita', 'area_leggibile', ...$metrics], ',', '"', '');
        foreach ($points as $p) {
            fputcsv($out, [$p['date'], $p['sensor'], $p['orbit'] ?: '', round($p['valid'] / $most[$p['sensor'] . $p['orbit']], 3),
                ...array_map(fn($m) => $p['values'][$m] ?? '', $metrics)], ',', '"', '');
        }
        rewind($out);
        return (string) stream_get_contents($out);
    }
}
