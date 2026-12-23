<?php

/**
 * Creazione dell'unico account e protezione dalle installazioni "rimaste senza
 * database".
 *
 * Finché non c'è un account, setup.php è aperto a chiunque raggiunga
 * l'indirizzo. Il codice di installazione, scritto in un file fuori dalla
 * cartella pubblica, dimostra che chi registra l'account ha accesso al server.
 */
final class FirstRun
{
    public static function codeFile(): string
    {
        return dirname(Config::get()['db_path']) . '/setup-code.txt';
    }

    /** Codice da copiare dal server, creato alla prima apertura di setup.php. */
    public static function code(): string
    {
        $file = self::codeFile();
        // 'x': fra due richieste insieme il file lo crea una sola.
        $handle = @fopen($file, 'x');
        if ($handle) {
            chmod($file, 0640);
            fwrite($handle, implode('-', str_split(strtoupper(bin2hex(random_bytes(8))), 4)) . "\n");
            fclose($handle);
        }
        return trim((string) @file_get_contents($file));
    }

    public static function codeValid(string $sent): bool
    {
        $code = self::code();
        $clean = fn(string $s): string => strtoupper((string) preg_replace('/[^0-9a-z]/i', '', $s));
        return $code !== '' && hash_equals($clean($code), $clean($sent));
    }

    /**
     * Crea l'account solo se non ne esiste nessuno. Controllo e scrittura nella
     * stessa transazione: due richieste insieme non ne creano due.
     */
    public static function createAccount(string $username, string $password): bool
    {
        $hash = password_hash($password, PASSWORD_DEFAULT);
        $db = Database::get();
        $db->exec('BEGIN IMMEDIATE');
        try {
            $stmt = $db->prepare('INSERT INTO users (username, password_hash) SELECT :u, :p WHERE NOT EXISTS (SELECT 1 FROM users)');
            $stmt->execute([':u' => $username, ':p' => $hash]);
            $created = $stmt->rowCount() === 1;
            $db->exec('COMMIT');
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->exec('ROLLBACK');
            }
            throw $e;
        }
        if ($created) {
            @unlink(self::codeFile());
        }
        return $created;
    }

    /**
     * Il database non c'è (o è un file vuoto), ma lo storage contiene riprese: è un'installazione
     * già in uso che ha perso il database (disco non montato, percorso
     * sbagliato, file spostato). Crearne uno vuoto nasconderebbe il guasto e
     * riaprirebbe la registrazione.
     */
    public static function databaseLost(string $dbPath, string $storageRoot): bool
    {
        if (@filesize($dbPath) > 0) {
            return false;
        }
        foreach (['raw', 'results'] as $dir) {
            foreach (@scandir("$storageRoot/$dir") ?: [] as $name) {
                if ($name[0] !== '.') {
                    return true;
                }
            }
        }
        return false;
    }
}
