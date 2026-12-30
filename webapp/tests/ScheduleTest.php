<?php
// Pianificazioni: nuovi tentativi, conferma degli aggiornamenti, avvisi.

const ST_BBOX = [12.0, 42.0, 12.01, 42.01];

function st_schedule(array $set = [], int $interval = 7): array
{
    Database::get()->exec('DELETE FROM scheduled_downloads; DELETE FROM alerts;');
    $id = ScheduledDownload::create(test_study(), 'esri', ['bbox' => ST_BBOX, 'width' => 1024, 'height' => 1024], $interval, 0.005);
    if ($set) {
        Database::get()->prepare('UPDATE scheduled_downloads SET ' . implode(', ', array_map(fn($k) => "$k = :$k", array_keys($set))) . " WHERE id = $id")->execute($set);
    }
    return ScheduledDownload::find($id);
}

/** Riporta indietro di $hours ore gli orari della pianificazione, come se fosse passato quel tempo. */
function st_later(int $id, float $hours): void
{
    $m = '-' . (int) round($hours * 60) . ' minutes';
    Database::get()->exec("UPDATE scheduled_downloads SET last_run_at = datetime(last_run_at, '$m'), retry_at = datetime(retry_at, '$m'), last_ok_at = datetime(last_ok_at, '$m') WHERE id = $id");
}

function st_due(int $id): bool
{
    return in_array($id, array_map('intval', array_column(ScheduledDownload::due(), 'id')), true);
}

/** Ripresa Esri di base e pianificazione che la sorveglia. */
function st_esri(string $date): array
{
    $capture = CaptureStore::create(test_study(), 'Base', 'raw/st.jpg', $date, 'esri', 1024, 1024, [
        'bbox' => ST_BBOX,
        'esri_imagery' => ['dominant_date' => $date, 'acquisitions' => [['date' => $date, 'sensor' => 'WV03', 'coverage' => 1.0]]],
    ]);
    return st_schedule(['last_capture_id' => $capture, 'last_run_at' => '2026-01-01 00:00:00']);
}

/** Servizio Esri finto: la data delle immagini, o null per un guasto. */
function st_service(?string $date): void
{
    EsriImageryMetadata::$http = function (string $url) use ($date): array {
        if ($date === null) {
            throw new EsriImageryMetadataException('servizio non raggiungibile');
        }
        if (str_ends_with($url, '?f=json')) {
            return ['layers' => [['id' => 9, 'name' => 'World Imagery 30cm Resolution Metadata', 'minScale' => 0, 'maxScale' => 0]]];
        }
        return ['features' => [['attributes' => ['SRC_DATE' => str_replace('-', '', $date), 'SRC_DESC' => 'WV03', 'SRC_RES' => 0.3],
            'geometry' => ['rings' => [[[11, 41], [11, 43], [13, 43], [13, 41], [11, 41]]]]]]];
    };
}

function st_run(): array
{
    $log = [];
    (new ScheduleRunner(function (string $m) use (&$log) { $log[] = $m; }))->runDue();
    return $log;
}

test('pianificazioni: dopo un errore si riprova presto, non dopo l\'intervallo intero', function () {
    $s = st_schedule();
    $id = (int) $s['id'];
    assert_true(st_due($id), 'mai eseguita');
    ScheduledDownload::recordRun($id, 'error', null, 'rete');
    assert_true(!st_due($id), 'subito dopo');
    st_later($id, 6);
    assert_true(st_due($id), 'al giro del cron dopo');
    ScheduledDownload::recordRun($id, 'no_new', null);
    st_later($id, 24);
    assert_true(!st_due($id), 'riuscita: vale l\'intervallo di 7 giorni');
    st_later($id, 24 * 6);
    assert_true(st_due($id));
    assert_same([1, 2, 4, 8, 16, 24, 24], array_map(fn($n) => ScheduledDownload::retryHours($n, 7), range(1, 7)));
});

test('pianificazioni: tre errori di fila generano un alert, uno solo, e poi il ritorno alla normalità', function () {
    $id = (int) st_schedule()['id'];
    $messages = fn() => array_column(array_reverse(Alert::recent(50)), 'message');
    foreach (range(1, 5) as $i) {
        ScheduledDownload::recordRun($id, 'error', null, 'rete assente');
        assert_same($i < 3 ? 0 : 1, count($messages()));
    }
    assert_true(str_contains($messages()[0], '3 volte di fila') && str_contains($messages()[0], 'rete assente'));
    ScheduledDownload::recordRun($id, 'no_new', null);
    assert_same(2, count($messages()));
    assert_true(str_contains($messages()[1], 'di nuovo riuscito, dopo 5 tentativi'));
    $s = ScheduledDownload::find($id);
    assert_same([0, null], [(int) $s['fail_count'], $s['retry_at']]);
});

test('Esri: un aggiornamento letto una volta sola non fa scaricare né genera alert', function () {
    $id = (int) st_esri('2024-01-27')['id'];
    st_service('2020-05-01'); // risposta sbagliata, di un'altra immagine
    st_run();
    $s = ScheduledDownload::find($id);
    assert_same(['pending', 0], [$s['last_result'], count(Alert::recent(10))]);
    st_later($id, 6);
    st_service('2024-01-27'); // il giro dopo il servizio risponde bene
    assert_true(st_due($id), 'la conferma non è in programma');
    st_run();
    $s = ScheduledDownload::find($id);
    assert_same(['no_new', null, 0], [$s['last_result'], $s['pending_change'], count(Alert::recent(10))]);
});

test('Esri: la stessa novità in due giri è confermata e si scarica', function () {
    $id = (int) st_esri('2024-01-27')['id'];
    st_service('2026-11-03');
    st_run();
    st_later($id, 6);
    st_run();
    // Nei test il servizio di analisi non c'è: arrivare allo scaricamento dà errore.
    $s = ScheduledDownload::find($id);
    assert_same('error', $s['last_result']);
    assert_true(!str_contains((string) $s['last_error'], 'metadati'), (string) $s['last_error']);
    // Un errore di rete non fa ricominciare la conferma da capo.
    assert_true($s['pending_change'] !== null);
});

test('Esri: metadati illeggibili, si riprova due volte prima di scaricare alla cieca', function () {
    $id = (int) st_esri('2024-01-27')['id'];
    st_service(null);
    $errors = [];
    foreach (range(1, 3) as $i) {
        st_run();
        $errors[] = str_starts_with((string) ScheduledDownload::find($id)['last_error'], 'metadati Esri');
        st_later($id, 24);
    }
    assert_same([true, true, false], $errors);
    EsriImageryMetadata::$http = null;
});

test('pianificazioni: un guasto imprevisto in una non ferma le altre', function () {
    st_schedule();
    $db = Database::get();
    $db->exec("UPDATE scheduled_downloads SET source = 'sentinelhub', params_json = '{}'");
    $second = ScheduledDownload::create(test_study(), 'sentinelhub', [], 1, 0.005);
    st_run();
    assert_same(['error', 'error'], $db->query('SELECT last_result FROM scheduled_downloads ORDER BY id')->fetchAll(PDO::FETCH_COLUMN));
    ScheduledDownload::delete($second);
});

test('pianificazioni: cron fermo da più di un giorno segnalato, ma non senza pianificazioni', function () {
    $id = (int) st_schedule()['id'];
    AppSettings::set('_cron_last_run', '2026-01-01 00:00:00');
    assert_same(null, ScheduledDownload::stalledSince(), 'appena creata');
    Database::get()->exec("UPDATE scheduled_downloads SET created_at = '2026-01-01 00:00:00', last_run_at = '2026-01-02 00:00:00'");
    assert_same('2026-01-02 00:00:00', ScheduledDownload::stalledSince());
    ScheduledDownload::heartbeat();
    assert_same(null, ScheduledDownload::stalledSince());
    AppSettings::set('_cron_last_run', '2026-01-01 00:00:00');
    ScheduledDownload::setActive($id, false);
    assert_same(null, ScheduledDownload::stalledSince());
    // Con le sole fonti incrociate basta il loro giro.
    SourceWatch::start(sr_study(), 'hotspots', 'study', 0);
    Database::get()->exec("UPDATE source_watches SET created_at = '2026-01-01 00:00:00'");
    assert_same('2026-01-01 00:00:00', ScheduledDownload::stalledSince());
    SourceWatch::heartbeat();
    assert_same(null, ScheduledDownload::stalledSince());
    Database::get()->exec('DELETE FROM source_watches');
});

/**
 * Servizio di analisi finto: scarica un'immagine vuota e dice che il 4% è
 * cambiato. $onDetect riceve la chiamata al rilevamento.
 */
function st_engine(?Closure $onDetect = null): void
{
    PythonServiceClient::$stub = function (string $path, array $p) use ($onDetect): array {
        if ($path === '/fetch/esri') {
            $file = 'raw/st-' . bin2hex(random_bytes(4)) . '.jpg';
            imagejpeg(imagecreatetruecolor($p['width'], $p['height']), Config::storageRoot() . "/$file");
            return ['relative_path' => $file, 'width' => $p['width'], 'height' => $p['height'], 'bbox' => $p['bbox']];
        }
        if ($path === '/analysis/compare') {
            return ['stats' => ['changed_ratio' => 0.04], 'paths' => [], 'registration' => []];
        }
        if ($path === '/analysis/detect' && $onDetect) {
            $onDetect();
        }
        throw new PythonServiceException("non previsto nel test: $path");
    };
}

test('Esri: la data confermata diventa la base, anche se la lettura dopo è sbagliata', function () {
    $id = (int) st_esri('2024-01-27')['id'];
    st_engine();
    st_service('2026-11-03');
    st_run();
    st_later($id, 6);
    // Terza lettura, durante lo scaricamento: il servizio torna alla data vecchia.
    $good = EsriImageryMetadata::$http;
    $queries = 0;
    EsriImageryMetadata::$http = function (string $url) use ($good, &$queries): array {
        if (!str_ends_with($url, '?f=json') && ++$queries > 1) {
            st_service('2024-01-27');
            return (EsriImageryMetadata::$http)($url);
        }
        return $good($url);
    };
    st_run();
    $s = ScheduledDownload::find($id);
    $meta = json_decode(Capture::find((int) $s['last_capture_id'])['meta_json'], true);
    assert_same(['new', '2026-11-03', 1], [$s['last_result'], $meta['esri_imagery']['dominant_date'], count(Alert::recent(10))]);
    st_service('2026-11-03');
    foreach ([1, 2, 3] as $i) {
        st_later($id, 24 * 7);
        st_run();
    }
    assert_same(['no_new', 1], [ScheduledDownload::find($id)['last_result'], count(Alert::recent(10))]);
    PythonServiceClient::$stub = null;
    EsriImageryMetadata::$http = null;
});

test('Esri: i metadati confermati valgono solo per la stessa area e la stessa scala', function () {
    $known = ['imagery' => ['x'], 'bbox' => ST_BBOX, 'mpp' => 0.8];
    assert_same(['x'], CaptureFetcher::confirmedImagery($known, [12.00001, 42.0, 12.01001, 42.01], 0.805));
    assert_same(null, CaptureFetcher::confirmedImagery($known, [12.001, 42.0, 12.011, 42.01], 0.8));
    assert_same(null, CaptureFetcher::confirmedImagery($known, ST_BBOX, 1.1));
    assert_same(null, CaptureFetcher::confirmedImagery(null, ST_BBOX, 0.8));
});

test('alert: già registrato quando parte il rilevamento, che può durare minuti o fallire', function () {
    $id = (int) st_esri('2024-01-27')['id'];
    $seen = null;
    st_engine(function () use (&$seen) { $seen = count(Alert::recent(10)); });
    st_service('2026-11-03');
    st_run();
    st_later($id, 6);
    st_run();
    assert_same([1, 1], [$seen, count(Alert::recent(10))]);
    assert_true(str_contains(Alert::recent(1)[0]['message'], '4.00%'), Alert::recent(1)[0]['message']);
    PythonServiceClient::$stub = null;
    EsriImageryMetadata::$http = null;
});

test('errori: chiavi, coordinate e parametri degli indirizzi non finiscono in alert e registro', function () {
    AppSettings::set('esri_api_key', 'AAPK/segreta+1');
    $id = (int) st_schedule()['id'];
    $error = 'Max retries exceeded with url: /export?bbox=12.0,42.0&token=AAPK%2Fsegreta%2B1 (Caused by AAPK/segreta+1)';
    foreach ([1, 2, 3] as $i) {
        ScheduledDownload::recordRun($id, 'error', null, $error);
    }
    $all = Alert::recent(1)[0]['message'] . ScheduledDownload::find($id)['last_error'];
    assert_true(!str_contains($all, 'segreta') && !str_contains($all, '42.0') && str_contains($all, '/export?…'), $all);
    assert_same('Riprovare? Sì, a=b', AppSettings::redact('Riprovare? Sì, a=b'));
    AppSettings::set('esri_api_key', '');
});

test('aggiornamento: una pianificazione già ferma su un errore si riprova subito', function () {
    $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $db->exec((string) file_get_contents(__DIR__ . '/../schema.sql'));
    $db->exec("PRAGMA foreign_keys = OFF; INSERT INTO scheduled_downloads (study_id, source, params_json, interval_days, last_run_at, last_result)
        VALUES (1, 'esri', '{}', 30, datetime('now', '-1 day'), 'error'), (1, 'esri', '{}', 30, datetime('now', '-1 day'), 'no_new')");
    $db->exec((string) file_get_contents(__DIR__ . '/../migrations/008_alert_delivery.sql'));
    assert_same([1, 0], array_map('intval', $db->query('SELECT retry_at IS NOT NULL FROM scheduled_downloads ORDER BY id')->fetchAll(PDO::FETCH_COLUMN)));
});

// ---------- Avvisi su Telegram ----------

function st_alerts(int $n, string $message = 'Nuovo passaggio Sentinel-2.'): void
{
    for ($i = 0; $i < $n; $i++) {
        Alert::create(test_study(), null, null, $message);
    }
}

function st_telegram(string $chat, string $detail = 'full', string $base = ''): void
{
    Database::get()->exec('DELETE FROM alerts');
    AppSettings::setMany(['telegram_bot_token' => 'x', 'telegram_chat_id' => '-100canale', 'telegram_alert_chat_id' => $chat, 'telegram_alert_detail' => $detail, 'public_base_url' => $base]);
}

function st_states(): array
{
    return array_count_values(Database::get()->query('SELECT notify_state FROM alerts')->fetchAll(PDO::FETCH_COLUMN));
}

test('avvisi: spenti finché non si indica una chat, anche con il canale configurato', function () {
    $sent = [];
    AlertNotifier::$sender = function (string $t, array $b) use (&$sent) { $sent[] = $t; };
    st_telegram('');
    st_alerts(2);
    AlertNotifier::flush();
    assert_same([[], ['skip' => 2]], [$sent, st_states()]);
    // Accendendoli non partono quelli vecchi.
    AppSettings::set('telegram_alert_chat_id', '123');
    AlertNotifier::flush();
    assert_same([], $sent);
});

test('avvisi: uno per alert, riassunto quando sono tanti, una volta sola', function () {
    $sent = [];
    AlertNotifier::$sender = function (string $t, array $b) use (&$sent) { $sent[] = [$t, $b]; };
    st_telegram('123', 'full', 'https://esempio.test/orbitaleye');
    st_alerts(2);
    assert_same(['sent' => 2, 'pending' => 0, 'failed' => 0], AlertNotifier::flush());
    assert_same(2, count($sent));
    assert_true(str_contains($sent[0][0], 'Studio di prova') && str_contains($sent[0][0], 'Sentinel-2'));
    assert_same([['Apri gli alert', 'https://esempio.test/orbitaleye/alerts.php']], $sent[0][1]);
    AlertNotifier::flush();
    assert_same(2, count($sent));
    st_alerts(12, str_repeat('parola ', 120));
    AlertNotifier::flush();
    assert_same(3, count($sent));
    assert_true(str_contains($sent[2][0], '12 nuovi alert') && TelegramClient::textLength($sent[2][0]) <= 4096);
});

test('avvisi: dettaglio minimo, senza nomi né contenuto', function () {
    $sent = [];
    AlertNotifier::$sender = function (string $t, array $b) use (&$sent) { $sent[] = $t; };
    st_telegram('123', 'minimal');
    st_alerts(1, 'Variazione a Sigonella');
    AlertNotifier::flush();
    assert_same(['🔔 OrbitalEye: un nuovo alert, da leggere nella piattaforma.'], $sent);
});

test('avvisi: pulsante rifiutato, l\'indirizzo va nel testo; messaggio rifiutato, gli altri passano', function () {
    $sent = [];
    AlertNotifier::$sender = function (string $t, array $b) use (&$sent) {
        if ($b || str_contains($t, 'rotto')) {
            throw new TelegramException('Telegram ha rifiutato la richiesta: Bad Request', 400);
        }
        $sent[] = $t;
    };
    st_telegram('123', 'full', 'http://balthasar/orbitaleye');
    st_alerts(1);
    st_alerts(1, 'rotto');
    st_alerts(1, 'terzo');
    assert_same(['sent' => 2, 'pending' => 1, 'failed' => 0], AlertNotifier::flush());
    assert_true(str_contains($sent[0], 'http://balthasar/orbitaleye/alerts.php') && str_contains($sent[1], 'terzo'));
    assert_same(['sent' => 2, 'pending' => 1], st_states());
});

test('avvisi: se Telegram non risponde restano in coda, e dopo tre giorni si lascia perdere', function () {
    $down = true;
    $sent = 0;
    AlertNotifier::$sender = function (string $t, array $b) use (&$down, &$sent) {
        if ($down) {
            throw new TelegramException('Errore di connessione a Telegram');
        }
        $sent++;
    };
    st_telegram('123');
    st_alerts(3);
    assert_same(['sent' => 0, 'pending' => 3, 'failed' => 0], AlertNotifier::flush());
    assert_same(['pending' => 3], st_states());
    $down = false;
    Database::get()->exec("UPDATE alerts SET created_at = datetime('now', '-4 days') WHERE id = (SELECT MIN(id) FROM alerts)");
    assert_same(['sent' => 2, 'pending' => 0, 'failed' => 1], AlertNotifier::flush());
    assert_same(2, $sent);
    AlertNotifier::$sender = null;
    st_telegram('');
    AppSettings::setMany(['telegram_bot_token' => '', 'telegram_chat_id' => '']);
});
