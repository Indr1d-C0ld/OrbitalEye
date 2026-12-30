<?php

final class Database
{
    private static ?PDO $pdo = null;
    private static bool $atomic = false;

    public static function get(): PDO
    {
        if (self::$pdo === null) {
            $config = Config::get();
            $dbPath = $config['db_path'];
            $isNew = !file_exists($dbPath);

            if (self::isLost($dbPath, Config::storageRoot())) {
                throw new RuntimeException("Il database $dbPath non esiste o è vuoto, ma lo storage contiene riprese: è un'installazione già in uso. "
                    . 'Non ne creo uno vuoto: controlla il percorso e il disco, o ripristina il database da un backup.');
            }

            @mkdir(dirname($dbPath), 0770, true);

            $pdo = new PDO('sqlite:' . $dbPath);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $pdo->exec('PRAGMA foreign_keys = ON;');
            self::useWal($pdo, ($config['db_wal'] ?? true) !== false);

            self::$pdo = $pdo;

            if ($isNew) {
                self::applySchema();
            } else {
                self::ensureSchema();
            }
            self::migrate();
        }

        return self::$pdo;
    }

    /**
     * Il database non c'è (o è un file vuoto), ma lo storage contiene riprese: è un'installazione
     * già in uso che ha perso il database (disco non montato, percorso
     * sbagliato, file spostato). Crearne uno vuoto nasconderebbe il guasto e
     * riaprirebbe la registrazione.
     */
    public static function isLost(string $dbPath, string $storageRoot): bool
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

    /**
     * Registro WAL: chi legge non aspetta chi scrive. Pagine, lavori e cron
     * scrivono insieme, e con il registro di prima una lettura poteva restare
     * ferma quasi un secondo. L'impostazione resta nel file: si cambia una
     * volta sola, e solo se nessun altro lo sta usando (altrimenti alla
     * prossima richiesta). Non può stare in una migrazione: SQLite non la
     * cambia dentro una transazione.
     *
     * In cambio, chi ha una lettura a metà non può scrivere se nel frattempo
     * ha scritto un altro: "database is locked", subito, senza attesa. Una
     * lettura di una riga sola va quindi chiusa (closeCursor, fetchAll) prima
     * di scrivere, e un controllo seguito da una scrittura va in atomic().
     */
    private static function useWal(PDO $pdo, bool $wanted): void
    {
        $mode = $pdo->query('PRAGMA journal_mode')->fetchAll(PDO::FETCH_COLUMN)[0] ?? '';
        if (($mode === 'wal') === $wanted) {
            return;
        }
        $wait = $pdo->query('PRAGMA busy_timeout')->fetchAll(PDO::FETCH_COLUMN)[0] ?? 60000;
        try {
            $pdo->exec('PRAGMA busy_timeout = 200');
            $pdo->query('PRAGMA journal_mode = ' . ($wanted ? 'WAL' : 'DELETE'))->fetchAll();
        } catch (PDOException $e) {
            // Occupato: il database funziona comunque, com'era.
        } finally {
            $pdo->exec('PRAGMA busy_timeout = ' . (int) $wait);
        }
    }

    /**
     * Tutto o niente, con il lock di scrittura preso subito: ciò che $work
     * legge resta vero finché non ha scritto. Dentro un'altra transazione ne
     * fa parte.
     */
    public static function atomic(callable $work): mixed
    {
        $db = self::get();
        if (self::$atomic || $db->inTransaction()) {
            return $work();
        }
        $db->exec('BEGIN IMMEDIATE');
        self::$atomic = true;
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
            self::$atomic = false;
        }
    }

    private static function applySchema(): void
    {
        $schema = file_get_contents(__DIR__ . '/../schema.sql');
        self::$pdo->exec($schema);
    }

    /**
     * Riallinea lo schema di un database già esistente.
     *
     * Lo schema è interamente idempotente (CREATE TABLE/INDEX IF NOT EXISTS),
     * ma rieseguirlo per intero a OGNI richiesta significa rileggere il file
     * ed eseguire una ventina di statement anche solo per mostrare una
     * pagina. Lo si fa quindi solo quando il file dello schema è cambiato
     * rispetto all'ultima volta, tenendone traccia nel database stesso.
     *
     * "IF NOT EXISTS" crea tabelle nuove ma non aggiunge colonne a tabelle
     * già esistenti: per quello ci sono le migrazioni (vedi migrate()).
     */
    private static function ensureSchema(): void
    {
        $schemaFile = __DIR__ . '/../schema.sql';
        $fingerprint = (string) @filemtime($schemaFile) . ':' . (string) @filesize($schemaFile);

        try {
            $stmt = self::$pdo->query("SELECT value FROM app_settings WHERE key = '_schema_fingerprint'");
            if ($stmt->fetchAll(PDO::FETCH_COLUMN) === [$fingerprint]) {
                return; // schema già allineato a questa versione del file
            }
        } catch (PDOException $e) {
            // app_settings non esiste ancora (database pre-esistente creato
            // prima di questa tabella): si prosegue applicando lo schema.
        }

        self::applySchema();

        $stmt = self::$pdo->prepare(
            "INSERT INTO app_settings (key, value) VALUES ('_schema_fingerprint', :v)
             ON CONFLICT(key) DO UPDATE SET value = :v"
        );
        $stmt->execute([':v' => $fingerprint]);
    }

    /**
     * Migrazioni numerate (migrations/NNN_descrizione.sql), applicate una
     * volta sola, in ordine, ciascuna in una transazione e registrata in
     * schema_migrations. È il posto per ciò che schema.sql non può fare da
     * solo — aggiungere colonne, trasformare dati — su database già in uso.
     *
     * Costo a regime: l'elenco dei file e una lettura di schema_migrations,
     * senza aprire i file.
     */
    private static function migrate(): void
    {
        $files = glob(__DIR__ . '/../migrations/[0-9][0-9][0-9]_*.sql') ?: [];
        self::$pdo->exec(
            "CREATE TABLE IF NOT EXISTS schema_migrations (
                version TEXT PRIMARY KEY,
                applied_at TEXT NOT NULL DEFAULT (datetime('now'))
            )"
        );
        $applied = self::$pdo->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
        // Confronto per nome, non per numero: un file rinominato o rimosso
        // non deve far saltare una migrazione nuova.
        $pending = array_diff(array_map(fn($f) => basename($f, '.sql'), $files), $applied);
        if (!$pending) {
            return;
        }
        sort($pending);
        $dir = __DIR__ . '/../migrations/';
        foreach ($pending as $version) {
            // BEGIN IMMEDIATE prende subito il lock di scrittura: due richieste
            // arrivate insieme dopo un aggiornamento la applicano una volta
            // sola — la seconda, ottenuto il lock, la trova già registrata.
            self::$pdo->exec('BEGIN IMMEDIATE');
            try {
                $check = self::$pdo->prepare('SELECT 1 FROM schema_migrations WHERE version = :v');
                $check->execute([':v' => $version]);
                if (!$check->fetchAll()) {
                    self::$pdo->exec((string) file_get_contents($dir . $version . '.sql'));
                    self::$pdo->prepare('INSERT INTO schema_migrations (version) VALUES (:v)')->execute([':v' => $version]);
                }
                self::$pdo->exec('COMMIT');
            } catch (Throwable $e) {
                // SQLite può aver già annullato la transazione da sé (disco
                // pieno, I/O): un ROLLBACK fallito nasconderebbe l'errore vero.
                if (self::$pdo->inTransaction()) {
                    self::$pdo->exec('ROLLBACK');
                }
                // Una migrazione fallita blocca l'applicazione invece di farla
                // funzionare a metà su uno schema inconsistente.
                throw new RuntimeException("Migrazione del database $version non riuscita: " . $e->getMessage(), 0, $e);
            }
        }
    }
}
