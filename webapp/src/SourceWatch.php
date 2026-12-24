<?php

/**
 * Fonti sorvegliate da sole per uno studio: gli aerei con transponder sopra
 * l'area (AircraftLog, ogni quarto d'ora) e i punti di calore (Hotspots, ogni
 * sei ore). Una riga per studio e per fonte.
 *
 * Il giro lo fa cli/sample_sources.php, ogni quarto d'ora; senza quella riga
 * del cron resta quello degli scaricamenti (run_scheduled_downloads.php), ogni
 * sei ore: basta ai punti di calore, non agli aerei.
 */
final class SourceWatch
{
    /** Tipo => [nome, ore fra due letture, quanti studi insieme al massimo] */
    public const KINDS = [
        'aircraft' => ['Registro degli aerei', 0.25, 4],
        'hotspots' => ['Punti di calore', 6, 20],
    ];

    public static function find(int $studyId, string $kind): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM source_watches WHERE study_id = :s AND kind = :k');
        $stmt->execute([':s' => $studyId, ':k' => $kind]);
        $row = $stmt->fetch();
        return $row ? self::decode($row) : null;
    }

    private static function decode(array $row): array
    {
        return ['study_id' => (int) $row['study_id'], 'bbox' => json_decode($row['bbox_json'], true), 'fail_count' => (int) $row['fail_count']] + $row;
    }

    /** @param float $marginM di quanto allargare l'area, in metri */
    public static function start(array $study, string $kind, string $area, float $marginM): array
    {
        if (!isset(self::KINDS[$kind])) {
            throw new InvalidArgumentException('Fonte non valida');
        }
        [$name, $bbox] = StudyArea::pick($study, $area, $marginM);
        $db = Database::get();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $db->prepare('SELECT COUNT(*) FROM source_watches WHERE kind = :k AND study_id != :s');
            $stmt->execute([':k' => $kind, ':s' => (int) $study['id']]);
            if ((int) $stmt->fetchColumn() >= self::KINDS[$kind][2]) {
                throw new InvalidArgumentException(self::KINDS[$kind][0] . ': si possono sorvegliare al massimo ' . self::KINDS[$kind][2]
                    . ' studi insieme, per non pesare sul servizio gratuito da cui vengono i dati. Fermane uno.');
            }
            $db->prepare('INSERT INTO source_watches (study_id, kind, area_name, bbox_json, next_run_at) VALUES (:s, :k, :n, :b, datetime(\'now\'))
                ON CONFLICT (study_id, kind) DO UPDATE SET area_name = excluded.area_name, bbox_json = excluded.bbox_json, next_run_at = excluded.next_run_at,
                    last_ok_at = CASE WHEN bbox_json = excluded.bbox_json THEN last_ok_at END, fail_count = 0, last_error = NULL')
                ->execute([':s' => (int) $study['id'], ':k' => $kind, ':n' => $name, ':b' => json_encode($bbox)]);
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->exec('ROLLBACK');
            }
            throw $e;
        }
        return self::find((int) $study['id'], $kind);
    }

    public static function stop(int $studyId, string $kind): void
    {
        Database::get()->prepare('DELETE FROM source_watches WHERE study_id = :s AND kind = :k')->execute([':s' => $studyId, ':k' => $kind]);
    }

    /** Tutte le fonti sorvegliate, con il titolo dello studio (schedules.php). */
    public static function allWithStudy(): array
    {
        return array_map([self::class, 'decode'], Database::get()
            ->query('SELECT w.*, s.title AS study_title FROM source_watches w JOIN studies s ON s.id = w.study_id ORDER BY s.title, w.kind')->fetchAll());
    }

    /** Ciò che serve alla pagina; null se la fonte non è sorvegliata. */
    public static function publicState(int $studyId, string $kind): ?array
    {
        $w = self::find($studyId, $kind);
        return $w ? ['area_name' => $w['area_name'], 'bbox' => $w['bbox'], 'since' => $w['created_at'], 'last_ok_at' => $w['last_ok_at'],
            'error' => $w['last_error'], 'sampler' => $kind !== 'aircraft' || self::samplerRuns()] : null;
    }

    public static function due(): array
    {
        return array_map([self::class, 'decode'], Database::get()
            ->query("SELECT * FROM source_watches WHERE next_run_at IS NULL OR datetime(next_run_at, '-2 minutes') <= datetime('now') ORDER BY study_id, kind")->fetchAll());
    }

    /**
     * Un giro: legge ciò che è scaduto. Un errore non ferma le altre fonti. Uno
     * solo per volta: lo chiamano due righe del cron, che ogni tanto coincidono.
     */
    public static function runDue(callable $log): void
    {
        $lock = fopen(Config::storageRoot() . '/sources.lock', 'c');
        if (!$lock) {
            $log('Fonti incrociate: non si può scrivere in ' . Config::storageRoot() . ', nessuna lettura.');
            return;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        // Anche a registro spento: le righe vecchie si tolgono lo stesso.
        AircraftLog::purge();
        foreach (self::due() as $w) {
            [$name, $hours] = self::KINDS[$w['kind']];
            $title = "$name, studio #{$w['study_id']}";
            try {
                [$text, $warning] = $w['kind'] === 'aircraft' ? [AircraftLog::sample($w), null] : Hotspots::watch($w);
                self::update($w, $hours, 0, null, $warning);
                if ($warning !== null) {
                    $log("$title: lettura parziale: $warning");
                }
                if ($w['fail_count'] >= ScheduledDownload::ALERT_AFTER_FAILURES) {
                    Alert::create($w['study_id'], null, null, "$name: lettura di nuovo riuscita, dopo {$w['fail_count']} tentativi falliti.");
                }
                if ($text !== '') {
                    $log("$title: $text");
                }
            } catch (Throwable $e) {
                if (!self::find($w['study_id'], $w['kind'])) {
                    continue; // fermata, o studio eliminato, durante la lettura
                }
                $error = AppSettings::redact($e->getMessage());
                $failures = $w['fail_count'] + 1;
                // Sempre più di rado, fino a una volta al giorno.
                self::update($w, min(24, $hours * 2 ** min(7, $failures)), $failures, $error);
                $log("$title: ERRORE: $error");
                if ($failures === ScheduledDownload::ALERT_AFTER_FAILURES) {
                    Alert::create($w['study_id'], null, null, "$name: lettura non riuscita per $failures volte di fila: $error");
                }
            }
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /** @param string|null $warning lettura riuscita, ma non per intero */
    private static function update(array $w, float $hours, int $failures, ?string $error, ?string $warning = null): void
    {
        // Solo se l'area è ancora quella letta: chi l'ha cambiata nel frattempo aspetta la sua prima lettura.
        Database::get()->prepare('UPDATE source_watches SET next_run_at = :n, fail_count = :f, last_error = :e' . ($error === null ? ", last_ok_at = datetime('now')" : '')
            . ' WHERE study_id = :s AND kind = :k AND bbox_json = :b')
            ->execute([':n' => gmdate('Y-m-d H:i:s', time() + (int) ($hours * 3600)), ':f' => $failures, ':e' => $error ?? ($warning === null ? null : "Lettura parziale: $warning"), ':s' => $w['study_id'], ':k' => $w['kind'], ':b' => $w['bbox_json']]);
    }

    private const HEARTBEAT = '_sources_last_run';

    /** Segna che cli/sample_sources.php ha girato. */
    public static function heartbeat(): void
    {
        AppSettings::set(self::HEARTBEAT, gmdate('Y-m-d H:i:s'));
    }

    /** Ultimo giro di cli/sample_sources.php (UTC), '' se mai. */
    public static function lastRun(): string
    {
        return (string) AppSettings::get(self::HEARTBEAT);
    }

    /** Il giro ogni quarto d'ora c'è davvero? (serve agli aerei) */
    public static function samplerRuns(): bool
    {
        return self::lastRun() >= gmdate('Y-m-d H:i:s', time() - 3600);
    }
}
