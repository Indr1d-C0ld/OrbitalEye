<?php
// Schema e migrazioni su un database nuovo (quello temporaneo dei test).

test('database nuovo: schema e tutte le migrazioni applicate', function () {
    $db = Database::get();
    $tables = $db->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
    foreach (['studies', 'captures', 'detections', 'publications', 'jobs', 'schema_migrations'] as $t) {
        assert_true(in_array($t, $tables, true), "manca la tabella $t");
    }
    $applied = $db->query('SELECT version FROM schema_migrations ORDER BY version')->fetchAll(PDO::FETCH_COLUMN);
    $files = array_map(fn($f) => basename($f, '.sql'), glob(__DIR__ . '/../migrations/[0-9][0-9][0-9]_*.sql'));
    sort($files);
    assert_same($files, $applied);
});

test('le migrazioni hanno nomi numerati univoci', function () {
    $numbers = array_map(fn($f) => substr(basename($f), 0, 3), glob(__DIR__ . '/../migrations/*.sql'));
    assert_same(count($numbers), count(array_unique($numbers)));
    foreach (glob(__DIR__ . '/../migrations/*.sql') as $f) {
        assert_true((bool) preg_match('/^\d{3}_[a-z0-9_]+\.sql$/', basename($f)), basename($f) . ': nome non valido');
    }
});

test('migrazioni confrontate per nome: una registrata ma non più presente non ne nasconde una nuova', function () {
    $db = Database::get();
    // Come se 001 non fosse ancora applicata e al suo posto ci fosse una
    // migrazione registrata e poi rinominata: stesso numero di righe e file.
    $db->exec("DELETE FROM schema_migrations WHERE version = '001_jobs'");
    $db->exec("INSERT INTO schema_migrations (version) VALUES ('000_rinominata')");
    (new ReflectionMethod(Database::class, 'migrate'))->invoke(null);
    $applied = $db->query('SELECT version FROM schema_migrations')->fetchAll(PDO::FETCH_COLUMN);
    assert_true(in_array('001_jobs', $applied, true), '001_jobs non riapplicata');
    $db->exec("DELETE FROM schema_migrations WHERE version = '000_rinominata'");
});

// Dati di prova condivisi dagli altri test.
function test_study(): int
{
    static $id = null;
    if ($id === null) {
        $id = Study::create('Studio di prova', 'Area', null, '');
    }
    return $id;
}

test('registro WAL: attivo, e chi legge non aspetta chi scrive', function () {
    $db = Database::get();
    assert_same(['wal'], $db->query('PRAGMA journal_mode')->fetchAll(PDO::FETCH_COLUMN));
    assert_same([60000], $db->query('PRAGMA busy_timeout')->fetchAll(PDO::FETCH_COLUMN), 'attesa di chi scrive');
    $other = new PDO('sqlite:' . Config::get()['db_path'], null, null, [PDO::ATTR_TIMEOUT => 0]);
    Database::atomic(function () use ($db, $other) {
        $db->exec("INSERT INTO app_settings (key, value) VALUES ('prova_wal', '1')");
        assert_same([0], $other->query("SELECT COUNT(*) FROM app_settings WHERE key = 'prova_wal'")->fetchAll(PDO::FETCH_COLUMN), 'lettura durante una scrittura');
    });
    assert_same([1], $other->query("SELECT COUNT(*) FROM app_settings WHERE key = 'prova_wal'")->fetchAll(PDO::FETCH_COLUMN));
    $db->exec("DELETE FROM app_settings WHERE key = 'prova_wal'");
});

test('registro WAL: un database occupato resta com\'era e si riprova, e si può tornare indietro', function () {
    $file = dirname(Config::get()['db_path']) . '/wal.sqlite';
    $use = new ReflectionMethod(Database::class, 'useWal');
    $open = fn() => new PDO("sqlite:$file");
    $mode = fn(PDO $db) => $db->query('PRAGMA journal_mode')->fetchAll(PDO::FETCH_COLUMN)[0];
    $busy = $open();
    $busy->exec('CREATE TABLE t (x)');
    $busy->exec('BEGIN IMMEDIATE');
    $db = $open();
    $use->invoke(null, $db, true);
    assert_same('delete', $mode($db));
    $busy->exec('COMMIT');
    $use->invoke(null, $db, true);
    assert_same('wal', $mode($db));
    assert_true(filesize($file) > 0, 'un database in WAL non è mai un file vuoto (vedi FirstRun::databaseLost)');
    unset($busy);
    $use->invoke(null, $db, false);
    assert_same('delete', $mode($db));
});

test('atomic: annulla tutto se qualcosa fallisce, e dentro un\'altra ne fa parte', function () {
    $db = Database::get();
    $count = fn() => $db->query("SELECT COUNT(*) FROM app_settings WHERE key LIKE 'prova_atomic%'")->fetchAll(PDO::FETCH_COLUMN)[0];
    assert_throws(RuntimeException::class, fn() => Database::atomic(function () use ($db) {
        Database::atomic(fn() => $db->exec("INSERT INTO app_settings (key, value) VALUES ('prova_atomic', '1')"));
        throw new RuntimeException('interrotto');
    }), 'interrotto');
    assert_same(0, $count());
    assert_true(!$db->inTransaction());
    assert_same(7, Database::atomic(fn() => 7));
});

test('ogni chiave esterna ha un indice: eliminare una riga non rilegge le altre tabelle', function () {
    $db = Database::get();
    $missing = [];
    foreach ($db->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        $led = array_column(array_filter($db->query("PRAGMA table_info($table)")->fetchAll(), fn($c) => (int) $c['pk'] === 1), 'name');
        foreach ($db->query("PRAGMA index_list($table)")->fetchAll() as $index) {
            $led[] = $db->query("PRAGMA index_info({$index['name']})")->fetchAll()[0]['name'];
        }
        foreach ($db->query("PRAGMA foreign_key_list($table)")->fetchAll() as $key) {
            if (!in_array($key['from'], $led, true)) {
                $missing[] = "$table.{$key['from']}";
            }
        }
    }
    assert_same([], $missing);
});

test('migrazione 014: di due zone uguali resta la prima', function () {
    $db = Database::get();
    $study = test_study();
    $db->exec('DROP INDEX idx_study_zones_area');
    $add = $db->prepare('INSERT INTO study_zones (study_id, name, polygon_json) VALUES (?, ?, ?)');
    foreach ([['prima', '[[16,41]]'], ['doppia', '[[16,41]]'], ['altra', '[[17,41]]']] as [$name, $polygon]) {
        $add->execute([$study, $name, $polygon]);
    }
    $db->exec(file_get_contents(__DIR__ . '/../migrations/014_indexes.sql'));
    $names = $db->query("SELECT name FROM study_zones WHERE study_id = $study AND polygon_json IN ('[[16,41]]', '[[17,41]]') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    assert_same(['prima', 'altra'], $names);
    $db->exec("DELETE FROM study_zones WHERE study_id = $study AND polygon_json IN ('[[16,41]]', '[[17,41]]')");
});
