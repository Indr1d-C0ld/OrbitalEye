<?php

/**
 * Notifiche "nuova ripresa diversa dalla precedente rilevata" generate dallo
 * scaricamento automatico (vedi ScheduledDownload.php + cli/run_scheduled_downloads.php).
 * Badge in barra laterale (vedi partials/nav.php), pagina dedicata
 * (alerts.php) e, se si indica una chat, avviso su Telegram (AlertNotifier).
 * Nessun invio email, per scelta esplicita.
 */
final class Alert
{
    /** Errori di fila dopo i quali un lavoro automatico (scaricamenti, serie, fonti) avvisa. */
    public const AFTER_FAILURES = 3;

    public static function create(int $studyId, ?int $captureId, ?int $scheduleId, string $message, bool $notify = true, bool $hold = false): int
    {
        // $notify = false per ciò che l'analista ha appena fatto con le sue mani;
        // $hold = true se il testo va ancora completato (vedi release).
        $stmt = Database::get()->prepare(
            'INSERT INTO alerts (study_id, capture_id, schedule_id, message, notify_state) VALUES (:sid, :cap, :sched, :msg, :state)'
        );
        $stmt->execute([':sid' => $studyId, ':cap' => $captureId, ':sched' => $scheduleId, ':msg' => $message,
            ':state' => $notify && AlertNotifier::enabled() ? ($hold ? 'hold' : 'pending') : 'skip']);
        return (int) Database::get()->lastInsertId();
    }

    /** Completa un alert già registrato (vedi ScheduleRunner::keep). */
    public static function append(int $id, string $text): void
    {
        Database::get()->prepare('UPDATE alerts SET message = message || :t WHERE id = :id')->execute([':t' => $text, ':id' => $id]);
    }

    /**
     * Il testo è completo: l'avviso può partire. Prima un altro giro del cron
     * poteva spedirlo a metà, senza la variazione né gli oggetti comparsi.
     */
    public static function release(int $id): void
    {
        Database::get()->prepare("UPDATE alerts SET notify_state = 'pending' WHERE id = :id AND notify_state = 'hold'")->execute([':id' => $id]);
    }

    public static function unreadCount(): int
    {
        return (int) Database::get()->query('SELECT COUNT(*) AS c FROM alerts WHERE is_read = 0')->fetch()['c'];
    }

    /** Più recenti prima, solo quelli dopo $sinceId, con qualche informazione della ripresa/studio già unita
     * (evita N query separate per popolare la pagina/lista alert). */
    public static function recent(int $limit = 100, int $sinceId = 0): array
    {
        $stmt = Database::get()->prepare(
            'SELECT a.*, s.title AS study_name, c.relative_path AS capture_relative_path
             FROM alerts a
             JOIN studies s ON s.id = a.study_id
             LEFT JOIN captures c ON c.id = a.capture_id
             WHERE a.id > :since
             ORDER BY a.created_at DESC, a.id DESC
             LIMIT :lim'
        );
        $stmt->bindValue(':lim', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':since', $sinceId, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    public static function markRead(int $id): void
    {
        $stmt = Database::get()->prepare('UPDATE alerts SET is_read = 1 WHERE id = :id');
        $stmt->execute([':id' => $id]);
    }

    /** Tutti quelli fino a $upToId, il più recente mostrato: uno arrivato nel frattempo non l'ha visto nessuno. */
    public static function markAllRead(int $upToId): void
    {
        Database::get()->prepare('UPDATE alerts SET is_read = 1 WHERE is_read = 0 AND id <= :id')->execute([':id' => $upToId]);
    }
}
