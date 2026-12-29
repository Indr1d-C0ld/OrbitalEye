<?php

/**
 * Freno ai tentativi di accesso, registrato nel database.
 *
 * Prima il conteggio stava nella sessione: chi non rimandava il cookie
 * ripartiva da zero a ogni richiesta, senza limiti e senza lasciare traccia.
 *
 * Due soglie. Per rete: dopo 8 errori un'attesa di 5 minuti, che raddoppia
 * ogni altri 8, fino a un'ora. Per tutte le reti insieme: oltre 40 errori in
 * un'ora si fermano solo quelle da cui non è mai entrato nessuno nell'ultimo
 * mese, così un attacco distribuito non chiude fuori l'operatore. Lo stesso vale
 * per un browser già usato, che si conta a parte (vedi KnownBrowser).
 */
final class LoginGuard
{
    public const FREE_ATTEMPTS = 8;
    public const FIRST_WAIT = 300;
    public const MAX_WAIT = 3600;
    public const GLOBAL_LIMIT = 40;
    private const KEEP_SECONDS = 30 * 86400;
    private const BROWSER = 'browser:';

    /** A chi si attribuisce il tentativo: il browser già noto, altrimenti la rete. */
    public static function source(): string
    {
        $browser = KnownBrowser::current();
        return $browser !== null ? self::BROWSER . $browser : Security::clientNetwork();
    }

    /** Secondi da aspettare prima del prossimo tentativo da questa rete, 0 se si può provare. */
    public static function wait(string $network, ?int $now = null): int
    {
        $now ??= time();
        $db = Database::get();
        // Errori delle ultime 24 ore dopo l'ultimo accesso riuscito da questa rete.
        $stmt = $db->prepare(
            'SELECT COUNT(*) AS n, MAX(created_at) AS last FROM login_attempts
             WHERE network = :n AND ok = 0 AND created_at > :day
               AND id > COALESCE((SELECT MAX(id) FROM login_attempts WHERE network = :n AND ok = 1), 0)'
        );
        $stmt->execute([':n' => $network, ':day' => $now - 86400]);
        $own = $stmt->fetch();
        $wait = 0;
        $rounds = intdiv((int) $own['n'], self::FREE_ATTEMPTS);
        if ($rounds > 0) {
            $wait = (int) $own['last'] + (int) min(self::MAX_WAIT, self::FIRST_WAIT * 2 ** min(10, $rounds - 1)) - $now;
        }

        if (str_starts_with($network, self::BROWSER)) {
            return max(0, $wait); // il limite globale non lo riguarda
        }
        $known = $db->prepare('SELECT 1 FROM login_attempts WHERE network = :n AND ok = 1 LIMIT 1');
        $known->execute([':n' => $network]);
        if (!$known->fetchColumn()) {
            // Il 40° errore più recente: quando esce dall'ultima ora si può riprovare.
            $stmt = $db->prepare('SELECT created_at FROM login_attempts WHERE ok = 0 AND created_at > :h ORDER BY id DESC LIMIT 1 OFFSET ' . (self::GLOBAL_LIMIT - 1));
            $stmt->execute([':h' => $now - 3600]);
            $oldest = $stmt->fetchColumn();
            if ($oldest !== false) {
                $wait = max($wait, (int) $oldest + 3600 - $now);
            }
        }
        return max(0, $wait);
    }

    /**
     * Prenota un tentativo: si registra come fallito PRIMA di controllare la
     * password, così anche cento richieste insieme contano per cento.
     *
     * @return int|null id del tentativo, null se bisogna aspettare
     */
    public static function begin(string $network, ?int $now = null): ?int
    {
        $now ??= time();
        $db = Database::get();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $db->prepare('DELETE FROM login_attempts WHERE created_at < :old')->execute([':old' => $now - self::KEEP_SECONDS]);
            $id = null;
            if (self::wait($network, $now) === 0) {
                $db->prepare('INSERT INTO login_attempts (network, ok, created_at) VALUES (:n, 0, :t)')->execute([':n' => $network, ':t' => $now]);
                $id = (int) $db->lastInsertId();
            }
            $db->exec('COMMIT');
            return $id;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    /** Entrato. I tentativi di un browser noto tornano sotto la sua rete, che da qui in poi si conosce. */
    public static function succeeded(int $attemptId, ?string $network = null): void
    {
        $db = Database::get();
        $db->prepare('UPDATE login_attempts SET ok = 1 WHERE id = :id')->execute([':id' => $attemptId]);
        if ($network !== null) {
            $db->prepare("UPDATE login_attempts SET network = :n WHERE network = (SELECT network FROM login_attempts WHERE id = :id) AND network LIKE 'browser:%'")
                ->execute([':n' => $network, ':id' => $attemptId]);
        }
    }

    /** Ultimi accessi riusciti ed errori delle ultime 24 ore, per la pagina Impostazioni. */
    public static function summary(int $limit = 5): array
    {
        $db = Database::get();
        $stmt = $db->prepare('SELECT network, created_at FROM login_attempts WHERE ok = 1 ORDER BY id DESC LIMIT ' . max(1, $limit));
        $stmt->execute();
        $failed = $db->prepare('SELECT COUNT(*) AS n, COUNT(DISTINCT network) AS networks FROM login_attempts WHERE ok = 0 AND created_at > :t');
        $failed->execute([':t' => time() - 86400]);
        $f = $failed->fetch();
        return ['logins' => $stmt->fetchAll(), 'failed' => (int) $f['n'], 'networks' => (int) $f['networks']];
    }
}
