<?php
// Lavori, pianificazioni, eliminazioni, invii: che cosa succede quando qualcosa si interrompe.

/** Un processo che per Job è davvero il lavoro $id: stesso nome dello script, stesso argomento. */
function rl_process(int $id): array
{
    $script = Config::storageRoot() . '/run_job.php';
    file_put_contents($script, '<?php sleep(60);');
    $p = proc_open([PHP_BINARY, $script, (string) $id], [], $pipes);
    $pid = proc_get_status($p)['pid'];
    // Fra la nascita del processo e il suo avvio la riga di comando è ancora
    // quella di chi l'ha creato: Job lo prenderebbe per un altro.
    for ($i = 0; $i < 200 && !str_contains((string) @file_get_contents("/proc/$pid/cmdline"), 'run_job.php'); $i++) {
        usleep(5000);
    }
    Database::get()->exec("UPDATE jobs SET pid = $pid, started_at = datetime('now', '-90 minutes') WHERE id = $id");
    return [$p, $pid];
}

function rl_running($process): bool
{
    for ($i = 0; $i < 20 && proc_get_status($process)['running']; $i++) {
        usleep(50000);
    }
    return proc_get_status($process)['running'];
}

test('lavori: uno lungo che avanza resta in corso, uno fermo si interrompe davvero', function () {
    $id = test_insert_job('series', ['n' => 1], 'running');
    [$process] = rl_process($id);
    try {
        // Partito da un'ora e mezza, ultimo passo da cinque minuti.
        Database::get()->exec("UPDATE jobs SET progress_at = datetime('now', '-5 minutes') WHERE id = $id");
        assert_same('running', Job::find($id)['status']);
        Database::get()->exec("UPDATE jobs SET progress_at = datetime('now', '-25 minutes') WHERE id = $id");
        $job = Job::find($id);
        assert_same('error', $job['status']);
        assert_true(str_contains($job['error'], 'fermo da oltre 20 minuti'), $job['error']);
        assert_same(false, rl_running($process), 'il processo continua, e può ancora salvare');
    } finally {
        proc_terminate($process, 9);
    }
    // Una mappa dei danni è una sola chiamata di mezz'ora: in silenzio più a lungo.
    $id = test_insert_job('damage', [], 'running');
    [$process] = rl_process($id);
    Database::get()->exec("UPDATE jobs SET progress_at = datetime('now', '-29 minutes') WHERE id = $id");
    $status = Job::find($id)['status'];
    proc_terminate($process, 9);
    assert_same('running', $status);
});

test('lavori: chiesto due volte ne parte uno solo, finito quello se ne può fare un altro', function () {
    $s = test_study();
    [$a, $existing] = Job::register('fetch', $s, ['source' => 'esri', 'bbox' => [1, 2, 3, 4], 'study_id' => $s]);
    assert_same(false, $existing);
    // Stessi parametri in un altro ordine, e numeri scritti in un altro modo.
    assert_same([$a, true], Job::register('fetch', $s, ['study_id' => (string) $s, 'bbox' => [1.0, 2, '3', 4], 'source' => 'esri']));
    [$b, $existing] = Job::register('fetch', $s, ['source' => 'esri', 'bbox' => [1, 2, 3, 5], 'study_id' => $s]);
    assert_same(false, $existing);
    assert_same(false, Job::register('compare', $s, ['source' => 'esri', 'bbox' => [1, 2, 3, 4], 'study_id' => $s])[1]);
    // Uno mai partito non tiene il posto.
    Database::get()->exec("UPDATE jobs SET created_at = datetime('now', '-10 minutes') WHERE id = $a");
    [$c, $existing] = Job::register('fetch', $s, ['source' => 'esri', 'bbox' => [1, 2, 3, 4], 'study_id' => $s]);
    assert_same([false, true], [$existing, $c !== $a]);
    Database::get()->exec('DELETE FROM jobs');
});

test('lavori: annullarne uno ne ferma il processo; uno finito non si annulla', function () {
    $id = test_insert_job('fetch', [], 'running');
    [$process] = rl_process($id);
    Database::get()->exec("UPDATE jobs SET progress_at = datetime('now') WHERE id = $id");
    assert_same(true, Job::cancel($id));
    $alive = rl_running($process);
    proc_terminate($process, 9);
    assert_same([false, 'error', 'Annullato.'], [$alive, Job::find($id)['status'], Job::find($id)['error']]);
    assert_same(false, Job::cancel($id));
    $queued = test_insert_job('fetch', []);
    assert_same(true, Job::cancel($queued));
    Job::execute($queued); // il processo che arrivasse adesso non lo prende
    assert_same('error', Job::find($queued)['status']);
    // Eseguito dentro una richiesta: nessun processo da fermare.
    assert_same(false, Job::cancel(test_insert_job('fetch', [], 'running')));
    Database::get()->exec('DELETE FROM jobs');
});

test('lavori: ne girano tre insieme, gli altri aspettano in ordine d\'arrivo', function () {
    $take = new ReflectionMethod(Job::class, 'take');
    $running = $waiting = [];
    try {
        foreach ([1, 2, 3] as $n) {
            $id = test_insert_job('fetch', ['n' => $n], 'running');
            $running[$id] = rl_process($id)[0];
            Database::get()->exec("UPDATE jobs SET progress_at = datetime('now') WHERE id = $id");
        }
        foreach ([4, 5] as $n) {
            $id = test_insert_job('fetch', ['n' => $n]);
            $waiting[$id] = rl_process($id)[0];
            // Uno che aspetta da dieci minuti con il suo processo non è "mai partito".
            Database::get()->exec("UPDATE jobs SET created_at = datetime('now', '-10 minutes') WHERE id = $id");
        }
        [$first, $second] = array_keys($waiting);
        assert_same([false, 'queued'], [$take->invoke(null, $first, 1, 3), Job::find($first)['status']]);
        Database::get()->exec("UPDATE jobs SET status = 'done' WHERE id = " . array_key_first($running));
        assert_same(false, $take->invoke(null, $second, 1, 3), 'tocca a chi aspetta da prima');
        assert_same(true, $take->invoke(null, $first, 1, 3));
        assert_same(false, $take->invoke(null, $second, 1, 3), 'di nuovo tre in corso');
        // Chi non può avviare un processo esegue dentro la richiesta, senza aspettare.
        assert_same(true, $take->invoke(null, $second, null, null));
    } finally {
        foreach ($running + $waiting as $p) {
            proc_terminate($p, 9);
        }
        Database::get()->exec('DELETE FROM jobs');
    }
});

test('lavori: chi aspetta libera il posto di un processo sparito, e smette se lo si annulla', function () {
    $wait = new ReflectionMethod(Job::class, 'waitTurn');
    foreach ([1, 2, 3] as $n) {
        $dead = test_insert_job('fetch', ['n' => $n], 'running');
        Database::get()->exec("UPDATE jobs SET pid = 4194000, started_at = datetime('now') WHERE id = $dead");
    }
    $id = test_insert_job('fetch', ['n' => 4]);
    // Il processo dei test non è run_job.php: si aggiunge ciò che lo rende riconoscibile.
    [$process, $pid] = rl_process($id);
    assert_same(true, $wait->invoke(null, $id, $pid));
    proc_terminate($process, 9);
    $dead = Job::find($dead);
    assert_same(['error', true], [$dead['status'], str_contains($dead['error'], 'interrotto')]);
    $id = test_insert_job('fetch', ['n' => 5]);
    Job::cancel($id);
    assert_same([false, 'Annullato.'], [$wait->invoke(null, $id, $pid), Job::find($id)['error']]);
    Database::get()->exec('DELETE FROM jobs');
});

test('lavori: oltre trenta non finiti se ne rifiuta un altro, ma non uno già in coda', function () {
    $s = test_study();
    for ($n = 1; $n <= Job::MAX_ACTIVE; $n++) {
        [$last] = Job::register('fetch', $s, ['n' => $n]);
    }
    assert_throws(JobQueueFull::class, fn() => Job::register('compare', $s, ['n' => 0]), 'aspetta');
    assert_same([$last, true], Job::register('fetch', $s, ['n' => Job::MAX_ACTIVE]));
    Job::cancel($last);
    assert_same(false, Job::register('compare', $s, ['n' => 0])[1]);
    Database::get()->exec('DELETE FROM jobs');
});

/** Catalogo e scaricamento Sentinel-2 finti: i passaggi dati, e quante volte si scarica ciascuno. */
function rl_sentinel(array $passes, array &$fetched, ?Closure $onCompare = null): void
{
    PythonServiceClient::$stub = function (string $path, array $p, ?int $timeout) use ($passes, &$fetched, $onCompare): array {
        if (isset($p['date_from']) && !isset($p['pass_datetime'])) {
            return ['passes' => array_map(fn($d) => ['datetime' => $d, 'date' => substr($d, 0, 10), 'aoi_cloud' => 0.0, 'aoi_coverage' => 1.0], $passes)];
        }
        if ($path === '/fetch/sentinelhub') {
            $fetched[] = $p['pass_datetime'];
            $file = 'raw/rl-' . bin2hex(random_bytes(4)) . '.jpg';
            imagejpeg(imagecreatetruecolor($p['width'], $p['height']), Config::storageRoot() . "/$file");
            return ['relative_path' => $file, 'width' => $p['width'], 'height' => $p['height']];
        }
        if ($path === '/analysis/compare') {
            if ($onCompare) {
                $onCompare($timeout);
            }
            return ['stats' => ['changed_ratio' => 0.04], 'paths' => [], 'registration' => []];
        }
        throw new PythonServiceException("non previsto nel test: $path");
    };
}

function rl_day(int $daysAgo): string
{
    return gmdate('Y-m-d', time() - $daysAgo * 86400) . 'T10:00:00Z';
}

function rl_schedule(): int
{
    $id = (int) st_schedule()['id'];
    Database::get()->exec("UPDATE scheduled_downloads SET source = 'sentinelhub', params_json = '" . json_encode(['bbox' => [16.0, 41.0, 16.01, 41.01], 'width' => 256, 'height' => 256, 'date_window_days' => 30, 'max_cloud_coverage' => 100]) . "' WHERE id = $id");
    return $id;
}

test('pianificazioni: eliminando la ripresa non si riscarica lo stesso passaggio', function () {
    $id = rl_schedule();
    $fetched = [];
    try {
        rl_sentinel([rl_day(6)], $fetched);
        st_run();
        assert_same([rl_day(6)], $fetched);
        CaptureStore::delete((int) ScheduledDownload::find($id)['last_capture_id']);
        assert_same(null, ScheduledDownload::find($id)['last_capture_id']);
        st_later($id, 24 * 7);
        st_run();
        assert_same([rl_day(6)], $fetched, 'riscaricato');
        assert_same('no_new', ScheduledDownload::find($id)['last_result']);
        // Il passaggio dopo si scarica, e l'alert non dice "prima ripresa".
        rl_sentinel([rl_day(1), rl_day(6)], $fetched);
        st_later($id, 24 * 7);
        st_run();
        assert_same([rl_day(6), rl_day(1)], $fetched);
        assert_true(str_contains(Alert::recent(1)[0]['message'], 'non è più disponibile'), Alert::recent(1)[0]['message']);
    } finally {
        PythonServiceClient::$stub = null;
    }
});

test('Esri: eliminando la ripresa, le stesse immagini non si riscaricano', function () {
    $id = (int) st_esri('2024-01-27')['id'];
    $db = Database::get();
    ScheduledDownload::recordRun($id, 'new', (int) ScheduledDownload::find($id)['last_capture_id']);
    CaptureStore::delete((int) ScheduledDownload::find($id)['last_capture_id']);
    st_later($id, 24 * 8);
    st_service('2024-01-27');
    st_engine();
    try {
        $before = (int) $db->query('SELECT COUNT(*) FROM captures')->fetchColumn();
        st_run();
        assert_same(['no_new', $before], [ScheduledDownload::find($id)['last_result'], (int) $db->query('SELECT COUNT(*) FROM captures')->fetchColumn()]);
    } finally {
        PythonServiceClient::$stub = null;
        EsriImageryMetadata::$http = null;
    }
});

test('pianificazioni: interrotte durante il confronto non perdono l\'alert né riscaricano', function () {
    $id = rl_schedule();
    $fetched = [];
    try {
        rl_sentinel([rl_day(9)], $fetched);
        st_run();
        $db = Database::get();
        $during = null;
        rl_sentinel([rl_day(2), rl_day(9)], $fetched, function (?int $timeout) use (&$during, $id, $db) {
            // Che cosa resterebbe se il processo morisse adesso.
            $s = ScheduledDownload::find($id);
            $during = [$s['last_result'], json_decode($s['last_seen_json'], true)['s2_pass']['datetime'], count(Alert::recent(10)), $timeout];
            throw new Error('memoria esaurita');
        });
        st_later($id, 24 * 7);
        st_run();
        assert_same(['new', rl_day(2), 2, PythonServiceClient::IMAGE_TIMEOUT], $during);
        assert_true(str_contains(Alert::recent(1)[0]['message'], 'verificala a mano'), Alert::recent(1)[0]['message']);
        st_later($id, 24 * 7);
        st_run();
        assert_same([rl_day(9), rl_day(2)], $fetched);
    } finally {
        PythonServiceClient::$stub = null;
    }
});

test('pianificazioni: il cron non esegue quella che la pagina sta creando', function () {
    Database::get()->exec('DELETE FROM scheduled_downloads; DELETE FROM alerts;');
    $id = ScheduledDownload::create(test_study(), 'sentinelhub', ['bbox' => [16.0, 41.0, 16.01, 41.01], 'width' => 256, 'height' => 256, 'date_window_days' => 30, 'max_cloud_coverage' => 100], 7, 0.005, true);
    $fetched = [];
    try {
        rl_sentinel([rl_day(3)], $fetched);
        $log = implode(' ', st_run());
        assert_same([], $fetched);
        assert_true(str_contains($log, 'già in corso'), $log);
        $capture = ScheduleRunner::baseline($id);
        $s = ScheduledDownload::find($id);
        assert_same(['new', $capture, null], [$s['last_result'], (int) $s['last_capture_id'], $s['claimed_at']]);
        st_run();
        assert_same(1, count($fetched), 'scaricata anche dal cron');
        // Chi l'aveva presa si è interrotto: dopo un'ora si può riprendere.
        Database::get()->exec("UPDATE scheduled_downloads SET last_run_at = NULL, claimed_at = datetime('now', '-61 minutes')");
        assert_true(ScheduledDownload::claim($id) !== null);
        assert_same(null, ScheduledDownload::claim($id));
    } finally {
        PythonServiceClient::$stub = null;
    }
});

test('aggiornamento: le pianificazioni già attive ricordano l\'ultimo passaggio', function () {
    $sql = (string) file_get_contents(__DIR__ . '/../migrations/013_reliability.sql');
    preg_match('/UPDATE scheduled_downloads SET last_seen_json = \(.*?\n\);/s', $sql, $m);
    $id = rl_schedule();
    $capture = CaptureStore::create(test_study(), 'Vecchia', 'sentinelhub', '2026-12-20', 'raw/x.png', 100, 80, ['bbox' => [16, 41, 17, 42], 's2_pass' => ['datetime' => '2026-12-20T10:00:00Z']]);
    $db = Database::get();
    $db->exec("UPDATE scheduled_downloads SET last_capture_id = $capture, last_seen_json = NULL WHERE id = $id");
    $db->exec($m[0]);
    $seen = json_decode(ScheduledDownload::find($id)['last_seen_json'], true);
    assert_same(['2026-12-20T10:00:00Z', [16, 41, 17, 42]], [$seen['s2_pass']['datetime'], $seen['bbox']]);
    CaptureStore::delete($capture);
});

test('avvisi: uno ancora da completare aspetta, ma non per sempre', function () {
    $db = Database::get();
    $db->exec('DELETE FROM alerts');
    AppSettings::set('telegram_bot_token', '1:x');
    AppSettings::set('telegram_alert_chat_id', '5');
    $sent = [];
    AlertNotifier::$sender = function (string $text) use (&$sent) { $sent[] = $text; };
    try {
        $id = Alert::create(test_study(), null, null, 'Nuovo passaggio.', hold: true);
        AlertNotifier::flush();
        assert_same([], $sent);
        Alert::append($id, ' Variazione 4%.');
        Alert::release($id);
        AlertNotifier::flush();
        assert_same(1, count($sent));
        assert_true(str_contains($sent[0], 'Variazione 4%'), $sent[0]);
        Alert::create(test_study(), null, null, 'Interrotto.', hold: true);
        $db->exec("UPDATE alerts SET created_at = datetime('now', '-61 minutes')");
        AlertNotifier::flush();
        assert_same(2, count($sent));
    } finally {
        AlertNotifier::$sender = null;
        AppSettings::set('telegram_bot_token', '');
        AppSettings::set('telegram_alert_chat_id', '');
    }
});

test('alert: "tutti letti" non tocca quelli arrivati dopo la lista', function () {
    Database::get()->exec('DELETE FROM alerts');
    $seen = Alert::create(test_study(), null, null, 'visto');
    $later = Alert::create(test_study(), null, null, 'arrivato dopo');
    Alert::markAllRead($seen);
    assert_same([$later], array_map('intval', Database::get()->query('SELECT id FROM alerts WHERE is_read = 0')->fetchAll(PDO::FETCH_COLUMN)));
    assert_same([$later], array_map('intval', array_column(Alert::recent(10, $seen), 'id')));
});

test('eliminazione: se il database rifiuta, ripresa e confronto tengono i loro file', function () {
    $db = Database::get();
    $root = Config::storageRoot();
    $a = CaptureStore::create(test_study(), 'A', 'upload', null, 'raw/del-a.jpg', 10, 10, []);
    $b = CaptureStore::create(test_study(), 'B', 'upload', null, 'raw/del-b.jpg', 10, 10, []);
    @mkdir("$root/results/delprova", 0777, true);
    file_put_contents("$root/raw/del-a.jpg", 'x');
    file_put_contents("$root/results/delprova/overlay.jpg", 'x');
    $db->exec("INSERT INTO comparisons (study_id, capture_a_id, capture_b_id, result_paths_json) VALUES (" . test_study() . ", $a, $b, '{\"overlay\":\"results/delprova/overlay.jpg\"}')");
    $cmp = (int) $db->lastInsertId();
    $db->exec("CREATE TRIGGER no_del BEFORE DELETE ON comparisons BEGIN SELECT RAISE(ABORT, 'disco pieno'); END");
    try {
        assert_throws(PDOException::class, fn() => CaptureStore::delete($a), 'disco pieno');
        assert_throws(PDOException::class, fn() => Comparison::delete($cmp), 'disco pieno');
    } finally {
        $db->exec('DROP TRIGGER no_del');
    }
    assert_same([true, true], [is_file("$root/results/delprova/overlay.jpg"), Capture::find($a) !== null]);
    CaptureStore::delete($a);
    assert_same([false, false], [is_file("$root/results/delprova/overlay.jpg"), is_file("$root/raw/del-a.jpg")]);
    CaptureStore::delete($b);
});

test('scaricamento: studio eliminato nel frattempo, i file non restano orfani', function () {
    $study = Study::create('Da eliminare', null, null, null);
    $root = Config::storageRoot();
    $file = null;
    PythonServiceClient::$stub = function (string $path, array $p) use ($study, $root, &$file): array {
        if ($path === '/fetch/esri') {
            $file = "$root/raw/orfano.jpg";
            imagejpeg(imagecreatetruecolor($p['width'], $p['height']), $file);
            Study::delete($study);
            return ['relative_path' => 'raw/orfano.jpg', 'width' => $p['width'], 'height' => $p['height'], 'bbox' => $p['bbox']];
        }
        throw new PythonServiceException($path);
    };
    st_service(null);
    try {
        assert_throws(CaptureFetchException::class, fn() => CaptureFetcher::fetchAndSave(['study_id' => $study, 'source' => 'esri', 'bbox' => ST_BBOX, 'width' => 256, 'height' => 256]), 'eliminato');
        assert_same(false, is_file($file));
    } finally {
        PythonServiceClient::$stub = null;
        EsriImageryMetadata::$http = null;
    }
});

test('manutenzione: elenca solo i file di raw/ che nessuna tabella nomina, senza toccarli', function () {
    $root = Config::storageRoot();
    $old = time() - 30 * 86400;
    foreach (['usato.jpg', 'banda.png', 'originale.tif', 'perso.png', 'recente.png'] as $name) {
        file_put_contents("$root/raw/$name", 'x');
        touch("$root/raw/$name", $name === 'recente.png' ? time() : $old);
    }
    $id = CaptureStore::create(test_study(), 'Con bande', 'sentinelhub', null, 'raw/usato.jpg', 10, 10, ['nir_relative_path' => 'raw/banda.png', 'original' => ['relative_path' => 'raw/originale.tif']]);
    $loose = array_keys(StorageMaintenance::unreferencedRaw());
    assert_true(in_array('raw/perso.png', $loose, true), 'non trovato');
    assert_same([], array_values(array_intersect($loose, ['raw/usato.jpg', 'raw/banda.png', 'raw/originale.tif', 'raw/recente.png'])));
    assert_true(is_file("$root/raw/perso.png"));
    CaptureStore::delete($id);
    @unlink("$root/raw/perso.png");
    @unlink("$root/raw/recente.png");
});

test('import di tasselli: se il servizio è spento il file caricato resta', function () {
    $id = str_repeat('ab', 16);
    $path = TileImporter::uploadPath($id);
    file_put_contents($path, 'PK..');
    $params = ['study_id' => test_study(), 'upload_id' => $id, 'filename' => 'a.zip', 'size' => 4];
    try {
        PythonServiceClient::$stub = fn() => throw new PythonServiceException('servizio spento');
        assert_throws(PythonServiceException::class, fn() => TileImporter::run($params), 'spento');
        assert_true(is_file($path), 'il file caricato è sparito');
        PythonServiceClient::$stub = fn() => ['relative_path' => 'raw/t.jpg', 'width' => 10, 'height' => 10, 'bbox' => [16, 41, 17, 42], 'format' => 'zip', 'zoom' => 12, 'zooms' => [12], 'tiles' => 4, 'missing' => 0];
        $done = TileImporter::run($params);
        assert_same(false, is_file($path));
        CaptureStore::delete($done['capture_id']);
    } finally {
        PythonServiceClient::$stub = null;
        @unlink($path);
    }
});

test('annotazioni: si cambia solo ciò che si indica, e una che non c\'è si segnala', function () {
    $id = Annotation::create(test_study(), null, null, 'x', 'rect', ['x' => 0.2], '#00fff2', 'M1', 'nota');
    $row = fn() => Database::get()->query("SELECT coords_json, color, label, notes FROM annotations WHERE id = $id")->fetch(PDO::FETCH_NUM);
    assert_same(true, Annotation::update($id, ['color' => '#ff0000']));
    assert_same(['{"x":0.2}', '#ff0000', 'M1', 'nota'], $row());
    Annotation::update($id, ['coords' => ['x' => 0.5], 'label' => null, 'id' => 7, 'study_id' => 9]);
    assert_same(['{"x":0.5}', '#ff0000', null, 'nota'], $row());
    assert_same(true, Annotation::update($id, []));
    assert_same([true, false, false], [Annotation::delete($id), Annotation::delete($id), Annotation::update($id, ['color' => '#ff0000'])]);
});

test('risposte JSON: un testo rovinato non svuota tutto, un numero impossibile è un errore', function () {
    assert_same("Citt\u{FFFD}", json_decode(json_text(['a' => "Citt\xE0"]), true)['a']);
    assert_throws(JsonException::class, fn() => json_text(['a' => NAN]));
});

/** Un server che accetta la connessione e la chiude senza rispondere, o che risponde $reply. */
function rl_telegram(?string $reply): TelegramException
{
    $server = proc_open([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; $c = stream_socket_accept($s, 10); fread($c, 8192); $r = $argv[1] ?? ""; if ($r !== "") { fwrite($c, "HTTP/1.1 200 OK\r\nContent-Length: " . strlen($r) . "\r\nConnection: close\r\n\r\n" . $r); } fclose($c);', (string) $reply], [1 => ['pipe', 'w']], $pipes);
    $address = trim((string) fgets($pipes[1]));
    $before = Config::get();
    Config::set(['telegram_api_base' => "http://$address"] + $before);
    AppSettings::set('telegram_bot_token', '1:segreto');
    try {
        (new TelegramClient('5'))->sendMessage('ciao');
    } catch (TelegramException $e) {
        return $e;
    } finally {
        Config::set($before);
        AppSettings::set('telegram_bot_token', '');
        proc_terminate($server);
    }
    throw new AssertionFailed('nessun errore');
}

test('Telegram: senza risposta l\'esito è incerto, con un rifiuto o senza connessione no', function () {
    $e = rl_telegram(null);
    assert_same(true, $e->uncertain);
    assert_true(str_contains($e->getMessage(), 'controlla prima di ripetere') && !str_contains($e->getMessage(), 'segreto'), $e->getMessage());
    assert_same(true, rl_telegram('<html>502 Bad Gateway</html>')->uncertain);
    assert_same(true, rl_telegram('{"ok":false,"error_code":500,"description":"Internal Server Error"}')->uncertain);
    assert_same(false, rl_telegram('{"ok":false,"error_code":400,"description":"Bad Request"}')->uncertain);
    // Porta chiusa: non è partito nulla.
    $before = Config::get();
    Config::set(['telegram_api_base' => 'http://127.0.0.1:9'] + $before);
    AppSettings::set('telegram_bot_token', '1:x');
    try {
        (new TelegramClient('5'))->sendMessage('ciao');
        assert_true(false, 'nessun errore');
    } catch (TelegramException $e) {
        assert_same(false, $e->uncertain);
    } finally {
        Config::set($before);
        AppSettings::set('telegram_bot_token', '');
    }
});

test('pubblicazioni: dopo un esito incerto resta in attesa, segnata', function () {
    $db = Database::get();
    $db->exec("INSERT INTO publications (kind, format, caption, media_json, status) VALUES ('capture', 'none', 'x', '[]', 'pending')");
    $id = (int) $db->lastInsertId();
    assert_true(Publication::claim($id));
    Publication::markUncertain($id);
    $view = ApiView::publication(Publication::find($id));
    assert_same(['pending', true], [$view['status'], $view['uncertain']]);
    Publication::claim($id);
    Publication::markPublished($id, 'x');
    assert_same(false, ApiView::publication(Publication::find($id))['uncertain']);
    $db->exec("DELETE FROM publications WHERE id = $id");
});
