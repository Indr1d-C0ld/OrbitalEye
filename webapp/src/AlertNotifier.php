<?php

/**
 * Avvisi degli alert su Telegram, in una chat privata scelta apposta.
 *
 * Spento finché non si indica la chat: il canale delle condivisioni è di norma
 * pubblico, e un alert dice quali luoghi si stanno sorvegliando. Parte solo
 * testo, mai immagini. L'invio avviene dal cron; se Telegram non risponde
 * l'avviso resta in coda e si riprova al giro dopo.
 */
final class AlertNotifier
{
    /** Oltre questo numero di alert in un giro, un solo messaggio riassuntivo. */
    public const MAX_SINGLE = 5;

    /** Dopo tre giorni un avviso non consegnato è vecchio: resta solo nella pagina Alert. */
    private const GIVE_UP_DAYS = 3;

    /** Limite di Telegram per un messaggio di testo, con un margine. */
    private const TEXT_LIMIT = 3900;

    /** Sostituisce Telegram nei test: fn(string $text, array $buttons): void. */
    public static ?Closure $sender = null;

    public static function enabled(): bool
    {
        $s = AppSettings::all();
        return trim($s['telegram_alert_chat_id']) !== '' && $s['telegram_bot_token'] !== '';
    }

    /** @return array{sent:int, pending:int, failed:int} */
    public static function flush(): array
    {
        $result = ['sent' => 0, 'pending' => 0, 'failed' => 0];
        $db = Database::get();
        // Due righe del cron che coincidono manderebbero due volte gli stessi avvisi.
        $lock = @fopen(Config::storageRoot() . '/alerts.lock', 'c');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            return $result;
        }
        if (!self::enabled()) {
            // Avvisi spenti con qualcosa in coda: riaccendendoli non devono partire quelli vecchi.
            $db->exec("UPDATE alerts SET notify_state = 'skip' WHERE notify_state IN ('pending', 'hold')");
            return $result;
        }
        // Chi doveva completarne il testo si è interrotto: parte così com'è.
        $db->exec("UPDATE alerts SET notify_state = 'pending' WHERE notify_state = 'hold' AND created_at < datetime('now', '-1 hour')");
        $db->exec("UPDATE alerts SET notify_state = 'failed' WHERE notify_state = 'pending' AND created_at < datetime('now', '-" . self::GIVE_UP_DAYS . " days')");
        $result['failed'] = (int) $db->query('SELECT changes()')->fetchColumn();

        $alerts = $db->query(
            "SELECT a.*, s.title AS study_name FROM alerts a JOIN studies s ON s.id = a.study_id
             WHERE a.notify_state = 'pending' ORDER BY a.id"
        )->fetchAll();
        $batches = count($alerts) > self::MAX_SINGLE ? [$alerts] : array_map(fn($a) => [$a], $alerts);
        foreach ($batches as $i => $batch) {
            $ids = implode(',', array_map(fn($a) => (int) $a['id'], $batch));
            try {
                [$text, $buttons] = self::message($batch);
                self::send($text, $buttons);
                $db->exec("UPDATE alerts SET notify_state = 'sent', notified_at = datetime('now'), notify_error = NULL WHERE id IN ($ids)");
                $result['sent'] += count($batch);
            } catch (Throwable $e) {
                $db->prepare("UPDATE alerts SET notify_error = :e WHERE id IN ($ids)")->execute([':e' => mb_substr($e->getMessage(), 0, 300)]);
                if ($e->getCode() === 400) {
                    // Rifiutato proprio questo messaggio: gli altri possono passare.
                    $result['pending'] += count($batch);
                    continue;
                }
                // Se Telegram non risponde a uno non risponde agli altri.
                $result['pending'] += array_sum(array_map('count', array_slice($batches, $i)));
                break;
            }
        }
        return $result;
    }

    /**
     * Telegram rifiuta i pulsanti con un indirizzo che non gli piace (per
     * esempio un nome della rete locale, senza dominio) e con loro l'intero
     * messaggio: in quel caso l'indirizzo va nel testo.
     *
     * @return bool false se è partito senza pulsanti
     */
    public static function send(string $text, array $buttons = []): bool
    {
        try {
            self::deliver($text, $buttons);
            return true;
        } catch (TelegramException $e) {
            if (!$buttons || $e->getCode() !== 400) {
                throw $e;
            }
        }
        self::deliver($text . "\n\n" . implode("\n", array_map(fn($b) => "$b[0]: $b[1]", $buttons)), []);
        return false;
    }

    /** Pulsante verso la pagina degli alert, se si conosce l'indirizzo pubblico. */
    public static function listButton(): array
    {
        $base = rtrim(AppSettings::all()['public_base_url'], '/');
        return $base !== '' ? [['Apri gli alert', "$base/alerts.php"]] : [];
    }

    private static function deliver(string $text, array $buttons): void
    {
        if (self::$sender) {
            (self::$sender)($text, $buttons);
            return;
        }
        (new TelegramClient(trim(AppSettings::all()['telegram_alert_chat_id'])))->sendMessage($text, null, $buttons);
    }

    /**
     * Testo e pulsanti di un messaggio. Con il dettaglio "minimal" non compaiono
     * nomi di studio, date né variazioni: solo quanti alert ci sono.
     *
     * @return array{0:string, 1:array<int,array{0:string,1:string}>}
     */
    public static function message(array $alerts): array
    {
        $s = AppSettings::all();
        $base = rtrim($s['public_base_url'], '/');
        $n = count($alerts);
        $toList = self::listButton();
        if ($s['telegram_alert_detail'] === 'minimal') {
            return ['🔔 OrbitalEye: ' . ($n === 1 ? 'un nuovo alert' : "$n nuovi alert") . ', da leggere nella piattaforma.', $toList];
        }
        if ($n === 1) {
            $a = $alerts[0];
            $buttons = $base !== '' && !empty($a['capture_id'])
                ? [['Apri la ripresa', "$base/analyze_capture.php?id=" . (int) $a['capture_id']]] : $toList;
            return [self::clip("🔔 OrbitalEye · {$a['study_name']}\n\n{$a['message']}"), $buttons];
        }
        $lines = array_map(fn($a) => "• {$a['study_name']}: {$a['message']}", $alerts);
        return [self::clip("🔔 OrbitalEye: $n nuovi alert\n\n" . implode("\n", $lines)), $toList];
    }

    private static function clip(string $text): string
    {
        while (TelegramClient::textLength($text) > self::TEXT_LIMIT) {
            $text = mb_substr($text, 0, max(1, mb_strlen($text) - 100));
            $cut = true;
        }
        return isset($cut) ? rtrim($text) . '…' : $text;
    }
}
