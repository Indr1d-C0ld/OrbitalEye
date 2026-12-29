<?php

/**
 * Scaricamento automatico ricorrente per una data area/fonte di uno studio
 * (vedi schema.sql, cli/run_scheduled_downloads.php eseguito da cron, e
 * Alert.php per le notifiche generate quando arriva una ripresa diversa
 * dalla precedente).
 */
final class ScheduledDownload
{
    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT * FROM scheduled_downloads WHERE study_id = :id ORDER BY created_at DESC'
        );
        $stmt->execute([':id' => $studyId]);
        return $stmt->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM scheduled_downloads WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Tutte le pianificazioni di tutti gli studi, col titolo dello studio già
     * risolto (join) — usata dal riepilogo globale schedules.php, per non
     * dover più aprire studio per studio (sezione scaricamento) per vedere
     * lo stato di ognuna. Attive prima, poi le più recentemente eseguite:
     * le pianificazioni sospese/in errore da controllare finiscono in cima.
     */
    public static function allWithStudy(): array
    {
        $stmt = Database::get()->query(
            'SELECT sd.*, s.title AS study_title
             FROM scheduled_downloads sd
             JOIN studies s ON s.id = sd.study_id
             ORDER BY sd.is_active DESC, sd.last_run_at DESC, sd.created_at DESC'
        );
        return $stmt->fetchAll();
    }

    /** Pianificazioni attive il cui ultimo esito registrato è un errore —
     * usata per il badge di avviso nel menu, così un fallimento silenzioso
     * (es. rete Esri irraggiungibile) non passa inosservato senza dover
     * controllare studio per studio. */
    public static function errorCount(): int
    {
        $stmt = Database::get()->query(
            "SELECT COUNT(*) FROM scheduled_downloads WHERE is_active = 1 AND last_result = 'error'"
        );
        return (int) $stmt->fetchColumn();
    }

    /** Errori di fila dopo i quali si genera un alert. */
    public const ALERT_AFTER_FAILURES = 3;

    /**
     * Pianificazioni da eseguire adesso: mai eseguite, con l'intervallo
     * trascorso, o con un nuovo tentativo in programma (retry_at) dopo un
     * errore o per confermare un aggiornamento. Tutto in SQLite, lo stesso
     * motore che scrive le date.
     *
     * Tolleranza di 30 minuti: last_run_at viene scritto a FINE esecuzione,
     * qualche secondo dopo l'orario del cron. Senza margine, il giro del
     * giorno dopo alla stessa ora trovava la pianificazione "dovuta fra pochi
     * secondi" e la saltava, rimandandola al giro successivo: una
     * pianificazione giornaliera girava in realtà ogni 30 ore (verificato sul
     * log di produzione). Il margine è ben sotto l'intervallo fra due giri
     * del cron (6 ore), quindi non può mai causare esecuzioni doppie.
     */
    public static function due(): array
    {
        return Database::get()->query('SELECT * FROM scheduled_downloads WHERE ' . self::DUE . ' ORDER BY id ASC')->fetchAll();
    }

    private const DUE = "is_active = 1
               AND (last_run_at IS NULL
                    OR datetime(last_run_at, '+' || interval_days || ' days', '-30 minutes') <= datetime('now')
                    OR datetime(retry_at, '-30 minutes') <= datetime('now'))";

    /** Oltre, chi l'aveva presa in carico si è interrotto senza lasciarla. */
    private const CLAIM_MINUTES = 60;

    /**
     * Prende in carico una pianificazione ancora dovuta. Chi la crea dalla
     * pagina scarica subito la prima ripresa: se il cron partiva in quel
     * momento la trovava mai eseguita, e la scaricava anche lui.
     *
     * @return array|null la riga aggiornata, null se nel frattempo ci ha pensato un altro
     */
    public static function claim(int $id): ?array
    {
        $stmt = Database::get()->prepare("UPDATE scheduled_downloads SET claimed_at = datetime('now')
            WHERE id = :id AND " . self::DUE . " AND (claimed_at IS NULL OR claimed_at < datetime('now', '-" . self::CLAIM_MINUTES . " minutes'))");
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() === 1 ? self::find($id) : null;
    }

    public static function release(int $id): void
    {
        Database::get()->prepare('UPDATE scheduled_downloads SET claimed_at = NULL WHERE id = :id')->execute([':id' => $id]);
    }

    /**
     * Che cosa si è visto con questa ripresa: il passaggio, le date delle
     * immagini Esri, l'area. Resta nella pianificazione: legato alla sola
     * ripresa si perdeva eliminandola (per esempio perché nuvolosa), e al giro
     * dopo si riscaricava lo stesso passaggio, spendendo altra quota.
     */
    public static function seenIn(?array $capture): array
    {
        if (!$capture) {
            return [];
        }
        $meta = json_decode($capture['meta_json'] ?? '', true) ?: [];
        return array_filter(array_intersect_key($meta, ['s2_pass' => 1, 's1_pass' => 1, 'esri_imagery' => 1, 'bbox' => 1, 'fetch_aabb' => 1])
            + ['capture_date' => $capture['capture_date'], 'width' => $capture['width'], 'height' => $capture['height']], fn($v) => $v !== null);
    }

    /** @param bool $claimed già in carico a chi la crea (vedi claim) */
    public static function create(int $studyId, string $source, array $params, int $intervalDays, float $duplicateThreshold, bool $claimed = false): int
    {
        $stmt = Database::get()->prepare(
            'INSERT INTO scheduled_downloads (study_id, source, params_json, interval_days, duplicate_threshold, claimed_at)
             VALUES (:sid, :source, :params, :interval, :threshold, ' . ($claimed ? "datetime('now')" : 'NULL') . ')'
        );
        $stmt->execute([
            ':sid' => $studyId,
            ':source' => $source,
            ':params' => json_encode($params),
            ':interval' => max(1, $intervalDays),
            ':threshold' => $duplicateThreshold,
        ]);
        return (int) Database::get()->lastInsertId();
    }

    public static function setActive(int $id, bool $active): void
    {
        $stmt = Database::get()->prepare('UPDATE scheduled_downloads SET is_active = :a WHERE id = :id');
        $stmt->execute([':a' => $active ? 1 : 0, ':id' => $id]);
    }

    public static function delete(int $id): void
    {
        $stmt = Database::get()->prepare('DELETE FROM scheduled_downloads WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    /**
     * Registra l'esito di un'esecuzione (chiamato dal cron dopo ogni
     * tentativo). $captureId nullo (tipico di un esito 'error': fetch
     * fallito, nessuna ripresa nuova) NON cancella il riferimento
     * all'ultima ripresa nota (COALESCE) — altrimenti un singolo errore di
     * rete transitorio farebbe perdere la base di confronto, e la
     * successiva esecuzione riuscita verrebbe trattata come "prima
     * ripresa" (nessun confronto, alert automatico anche se identica alla
     * precedente davvero nota). Insieme alla ripresa si annota che cosa vi si
     * è visto (vedi seenIn), che resta anche se poi la si elimina.
     */
    public static function recordRun(int $id, string $result, ?int $captureId, ?string $error = null): void
    {
        $before = self::find($id);
        if (!$before) {
            return;
        }
        $error = $error === null ? null : AppSettings::redact($error);
        $failures = $result === 'error' ? (int) $before['fail_count'] + 1 : 0;
        // 'pending' (aggiornamento da confermare): si ricontrolla al giro dopo.
        $retryHours = match ($result) {
            'error' => self::retryHours($failures, (int) $before['interval_days']),
            'pending' => 1,
            default => null,
        };
        $stmt = Database::get()->prepare(
            "UPDATE scheduled_downloads
             SET last_run_at = datetime('now'), last_result = :result,
                 last_capture_id = COALESCE(:cap, last_capture_id), last_error = :err,
                 last_seen_json = COALESCE(:seen, last_seen_json),
                 fail_count = :fails,
                 retry_at = CASE WHEN :hours IS NULL THEN NULL ELSE datetime('now', '+' || :hours || ' hours') END,
                 last_ok_at = CASE WHEN :result = 'error' THEN last_ok_at ELSE datetime('now') END,
                 pending_change = CASE WHEN :result IN ('pending', 'error') THEN pending_change ELSE NULL END
             WHERE id = :id"
        );
        $stmt->execute([
            ':result' => $result,
            ':cap' => $captureId,
            ':seen' => $captureId !== null && ($seen = self::seenIn(Capture::find($captureId))) ? json_encode($seen) : null,
            ':err' => $error,
            ':fails' => $failures,
            ':hours' => $retryHours,
            ':id' => $id,
        ]);

        // Un controllo che fallisce in silenzio sembra "niente di nuovo".
        if ($failures === self::ALERT_AFTER_FAILURES) {
            Alert::create((int) $before['study_id'], null, $id, 'Controllo automatico ' . self::sourceName($before['source'])
                . " non riuscito per $failures volte di fila: $error. Finché non torna a funzionare quest'area non è sorvegliata.");
        } elseif ($result !== 'error' && (int) $before['fail_count'] >= self::ALERT_AFTER_FAILURES) {
            Alert::create((int) $before['study_id'], null, $id, 'Controllo automatico ' . self::sourceName($before['source'])
                . ' di nuovo riuscito, dopo ' . (int) $before['fail_count'] . ' tentativi falliti.');
        }
    }

    /**
     * Ore prima di riprovare dopo $failures errori di fila: 1, 2, 4… fino a un
     * giorno. Prima un solo errore di rete rimandava il controllo di un intero
     * intervallo, anche di settimane. In pratica decide il giro del cron.
     */
    public static function retryHours(int $failures, int $intervalDays): int
    {
        return (int) min(24, $intervalDays * 24, 2 ** min(5, max(0, $failures - 1)));
    }

    public static function sourceName(string $source): string
    {
        return ['sentinelhub' => 'Sentinel-2', 'sentinel1' => 'Sentinel-1', 'esri' => 'Esri'][$source] ?? $source;
    }

    /**
     * Un aggiornamento delle immagini Esri vale solo se lo si legge uguale in
     * due controlli distinti: il servizio a volte risponde con dati incompleti,
     * e la data di un'altra immagine diventava un falso "immagini aggiornate".
     * Il mosaico cambia a distanza di mesi: qualche ora in più non toglie nulla.
     *
     * @return bool true se confermato, false se è la prima volta che si vede
     */
    public static function confirmChange(array $schedule, string $signature): bool
    {
        if ($signature !== '' && ($schedule['pending_change'] ?? null) === $signature) {
            return true;
        }
        Database::get()->prepare('UPDATE scheduled_downloads SET pending_change = :p WHERE id = :id')
            ->execute([':p' => $signature, ':id' => (int) $schedule['id']]);
        return false;
    }

    private const HEARTBEAT = '_cron_last_run';

    public static function heartbeat(): void
    {
        AppSettings::set(self::HEARTBEAT, gmdate('Y-m-d H:i:s'));
    }

    /**
     * Ultimo giro del cron (UTC), se ci sono pianificazioni o serie sorvegliate e non passa
     * da più di 26 ore: senza cron la sorveglianza è ferma e niente lo diceva.
     */
    public static function stalledSince(): ?string
    {
        $row = Database::get()->query('SELECT COUNT(*) AS n, MAX(last) AS last, SUM(source) AS sources FROM (
            SELECT COALESCE(last_run_at, created_at) AS last, 0 AS source FROM scheduled_downloads WHERE is_active = 1
            UNION ALL SELECT created_at, 0 FROM area_series WHERE watch = 1
            UNION ALL SELECT created_at, 1 FROM source_watches)')->fetch();
        if (!(int) $row['n']) {
            return null;
        }
        $last = max((string) AppSettings::get(self::HEARTBEAT), (string) $row['last']);
        if ((int) $row['sources'] === (int) $row['n']) {
            // Solo fonti incrociate: basta il giro ogni quarto d'ora.
            $last = max($last, SourceWatch::lastRun());
        }
        return $last < gmdate('Y-m-d H:i:s', time() - 26 * 3600) ? $last : null;
    }
}
