<?php
// Accesso delle app con un gettone per dispositivo, e letture in JSON (ApiToken, ApiView).

function api_user(string $password = 'prova-lunga-1'): array
{
    $db = Database::get();
    $db->exec('DELETE FROM api_tokens');
    $db->exec("DELETE FROM users WHERE username = 'app-prova'");
    $db->prepare('INSERT INTO users (username, password_hash) VALUES (:u, :p)')
        ->execute([':u' => 'app-prova', ':p' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4])]);
    $stmt = $db->prepare('SELECT * FROM users WHERE id = :id');
    $stmt->execute([':id' => (int) $db->lastInsertId()]);
    return $stmt->fetch();
}

/** Simula una richiesta con queste intestazioni, e rimette tutto com'era. */
function api_request(array $server, callable $fn): mixed
{
    $before = $_SERVER;
    $_SERVER = $server + $_SERVER;
    try {
        return $fn();
    } finally {
        $_SERVER = $before;
    }
}

test('gettone: entra, e nel database resta solo la sua impronta', function () {
    $user = api_user();
    $token = ApiToken::issue($user, "Pixel\n di  prova", '10.0.0.1', 1000);
    assert_true(str_starts_with($token, 'oe1_') && strlen($token) >= 40, 'gettone corto');
    $row = Database::get()->query('SELECT * FROM api_tokens')->fetch();
    assert_same(hash('sha256', $token), $row['token_hash']);
    assert_true(!str_contains(json_encode($row), $token), 'il gettone è leggibile nel database');
    $device = ApiToken::authenticate($token, '10.0.0.1', 1001);
    assert_same('app-prova', $device['username']);
    assert_same('Pixel di prova', $device['device']);
    foreach (['', 'oe1_', $token . 'x', substr($token, 4), 'oe1_' . str_repeat('a', 43), str_repeat('oe1_', 100)] as $wrong) {
        assert_same(null, ApiToken::authenticate($wrong, '10.0.0.1', 1001), "accettato: $wrong");
    }
});

test('gettone: decade cambiando la password, revocandolo o non usandolo', function () {
    $user = api_user();
    $day = 86400;
    $a = ApiToken::issue($user, 'A', '10.0.0.1', 1000);
    // L'uso lo tiene vivo; il silenzio lo spegne, e la riga sparisce.
    assert_true(ApiToken::authenticate($a, '10.0.0.1', 1000 + 80 * $day) !== null);
    assert_true(ApiToken::authenticate($a, '10.0.0.1', 1000 + 160 * $day) !== null);
    assert_same(null, ApiToken::authenticate($a, '10.0.0.1', 1001 + 250 * $day));
    assert_same([], ApiToken::devices((int) $user['id']));

    $b = ApiToken::issue($user, 'B', '10.0.0.1', 1000);
    ApiToken::revoke(ApiToken::authenticate($b, '10.0.0.1', 1001)['id']);
    assert_same(null, ApiToken::authenticate($b, '10.0.0.1', 1002));

    $c = ApiToken::issue($user, 'C', '10.0.0.1', 1000);
    Auth::changePassword((int) $user['id'], 'altra-password-2');
    assert_same(null, ApiToken::authenticate($c, '10.0.0.1', 1001));
});

test('gettone: oltre il massimo esce il dispositivo fermo da più tempo', function () {
    $user = api_user();
    $first = ApiToken::issue($user, 'primo', '10.0.0.1', 1000);
    $second = ApiToken::issue($user, 'secondo', '10.0.0.1', 1001);
    for ($i = 2; $i < ApiToken::MAX_DEVICES; $i++) {
        ApiToken::issue($user, "n. $i", '10.0.0.1', 2000 + $i);
    }
    assert_true(ApiToken::authenticate($first, '10.0.0.1', 9000) !== null);
    ApiToken::issue($user, 'ultimo', '10.0.0.1', 9001);
    assert_same(ApiToken::MAX_DEVICES, count(ApiToken::devices((int) $user['id'])));
    assert_true(ApiToken::authenticate($first, '10.0.0.1', 9002) !== null, 'uscito quello usato da poco');
    assert_same(null, ApiToken::authenticate($second, '10.0.0.1', 9002));
});

test('gettone: apre i dati, mai le pagine', function () {
    foreach (['/orbitaleye/api/jobs.php', '/api/studies.php', '/orbitaleye/media.php', '/orbitaleye/export_capture.php'] as $ok) {
        assert_true(ApiToken::allowedScript($ok), $ok);
    }
    foreach (['/orbitaleye/settings.php', '/orbitaleye/index.php', '/orbitaleye/login.php', '/orbitaleye/setup.php', '/orbitaleye/study.php',
        '/orbitaleye/api/../settings.php', '/orbitaleye/media.php/settings.php', "/orbitaleye/media.php\n", ''] as $no) {
        assert_true(!ApiToken::allowedScript($no), $no);
    }
    $sent = fn(string $script) => api_request(['SCRIPT_NAME' => $script, 'HTTP_X_ORBITALEYE_TOKEN' => 'oe1_x'], fn() => ApiToken::fromRequest());
    assert_same('oe1_x', $sent('/orbitaleye/api/jobs.php'));
    assert_same(null, $sent('/orbitaleye/settings.php'));
    assert_same('oe1_y', api_request(['SCRIPT_NAME' => '/api/jobs.php', 'HTTP_AUTHORIZATION' => 'Bearer oe1_y'], fn() => ApiToken::fromRequest()));
    assert_same(null, api_request(['SCRIPT_NAME' => '/api/jobs.php', 'HTTP_AUTHORIZATION' => 'Basic eA=='], fn() => ApiToken::fromRequest()));
});

test('gettone inventato: non si ripiega sulla sessione del browser, che salterebbe il CSRF', function () {
    $user = api_user();
    $before = $_SESSION ?? [];
    $_SESSION = ['user_id' => $user['id'], 'username' => $user['username'], 'oe_auth' => Credentials::fingerprint($user)];
    try {
        assert_true(Auth::check(), 'la sessione di partenza non vale');
        $entered = api_request(['SCRIPT_NAME' => '/api/jobs.php', 'HTTP_X_ORBITALEYE_TOKEN' => 'oe1_inventato'], fn() => Auth::useToken() && Auth::check());
        assert_same(false, $entered);
        $token = ApiToken::issue($user, 'Telefono', '10.0.0.1');
        $entered = api_request(['SCRIPT_NAME' => '/api/jobs.php', 'HTTP_X_ORBITALEYE_TOKEN' => $token, 'REMOTE_ADDR' => '10.0.0.1'], fn() => Auth::useToken() && Auth::check());
        assert_same(true, $entered);
        assert_same('app-prova (app, Telefono)', $_SESSION['username']);
    } finally {
        api_request(['SCRIPT_NAME' => '/index.php'], fn() => Auth::useToken()); // di nuovo una richiesta senza gettone
        $_SESSION = $before;
    }
});

test('area di uno studio: controllata allo stesso modo da pagina e API', function () {
    assert_same([16.0, 41.0, 16.1, 41.1], Study::validBbox(['a' => '16', 'b' => '41', 'c' => '16.1', 'd' => '41.1']));
    foreach ([null, 'x', [], [16, 41, 16.1], [16, 41, 16.1, 'x'], [16.1, 41, 16, 41.1], [16, 41, 16, 41.1], [16, 41, 181, 42], [16, -91, 17, 42], [16, 41, 17, NAN], [16, 41, INF, 42]] as $bad) {
        assert_throws(InvalidArgumentException::class, fn() => Study::validBbox($bad));
    }
});

test('letture per le app: studio e ripresa senza percorsi del server, date in UTC', function () {
    $id = Study::create('Studio per app', 'Area di prova', [16.0, 41.0, 16.1, 41.1], 'nota');
    Database::get()->prepare("INSERT INTO captures (study_id, source, label, relative_path, width, height, meta_json, capture_date, created_at)
        VALUES (:s, 'esri', 'Ripresa', 'raw/nome con spazio.jpg', 1000, 800, :m, '2026-01-02', '2026-01-03 04:05:06')")
        ->execute([':s' => $id, ':m' => json_encode(['bbox' => [16.0, 41.0, 16.1, 41.1]])]);
    $view = ApiView::study(Study::find($id));
    assert_same([16.0, 41.0, 16.1, 41.1], $view['bbox']);
    assert_same(1, count($view['captures']));
    $c = $view['captures'][0];
    assert_same('2026-01-03T04:05:06Z', $c['created_at']);
    assert_same('media.php?path=raw%2Fnome+con+spazio.jpg', $c['url']);
    // lon = a + b·fx + c·fy: agli angoli l'app ritrova l'area.
    [$a, $b, $cc, $d, $e, $f] = $c['affine'];
    assert_near(16.0, $a, 1e-9);
    assert_near(16.1, $a + $b + $cc, 1e-9);
    assert_near(41.1, $d, 1e-9);
    assert_near(41.0, $d + $e + $f, 1e-9);
    assert_true(!str_contains(json_encode($view), Config::get()['storage_root']), 'percorso del server nella risposta');
    $row = array_values(array_filter(ApiView::studies(), fn($s) => $s['id'] === $id))[0];
    assert_same([1, 0], [$row['captures'], $row['comparisons']]);
    Study::delete($id);
});

test('API: gli avvisi hanno la stessa forma nella plancia e nel loro elenco', function () {
    $id = Study::create('Studio con avvisi', '', null, null);
    Alert::create($id, null, null, "Cambiato l'8% dell'area.", false);
    $one = ApiView::alert(Alert::recent(1)[0]);
    assert_same([$id, 'Studio con avvisi', "Cambiato l'8% dell'area.", false, null], [$one['study_id'], $one['study_title'], $one['message'], $one['read'], $one['thumb']]);
    assert_true((bool) preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $one['created_at']), $one['created_at']);
    $overview = array_values(array_filter(ApiView::overview()['alerts'], fn($a) => $a['id'] === $one['id']))[0] ?? null;
    assert_same($one, $overview);
    assert_true(str_contains(file_get_contents(__DIR__ . '/../public/api/alerts.php'), 'array_map(ApiView::alert(...)'), 'api/alerts.php risponde con le righe grezze');
    Study::delete($id);
});

test('API: lo stato dice quali fonti sono configurate, mai le chiavi', function () {
    $before = [AppSettings::get('sentinelhub_client_id'), AppSettings::get('sentinelhub_client_secret'), AppSettings::get('firms_map_key'), AppSettings::get('tile_sources')];
    AppSettings::setMany(['sentinelhub_client_id' => 'cliente-1', 'sentinelhub_client_secret' => 'segreto-2', 'firms_map_key' => '',
        'tile_sources' => json_encode([['id' => 't1', 'name' => 'Ortofoto', 'template' => 'https://tasselli.example/{z}/{x}/{y}.jpg?key=chiave-3', 'attribution' => 'Ente', 'max_zoom' => 19]])]);
    try {
        $view = ApiView::overview();
        assert_same([true, false], [$view['sources']['copernicus'], $view['sources']['firms']]);
        assert_same(['t1', 'Ortofoto', false], [$view['sources']['tiles'][0]['id'], $view['sources']['tiles'][0]['name'], $view['sources']['tiles'][0]['needs_date']]);
        $json = json_text($view);
        foreach (['cliente-1', 'segreto-2', 'chiave-3'] as $secret) {
            assert_true(!str_contains($json, $secret), "esposto: $secret");
        }
    } finally {
        AppSettings::setMany(array_combine(['sentinelhub_client_id', 'sentinelhub_client_secret', 'firms_map_key', 'tile_sources'], array_map('strval', $before)));
    }
});

test('API: di uno studio si cambia solo ciò che si indica', function () {
    $id = Study::create('Prima', 'Luogo', [16.0, 41.0, 16.1, 41.1], 'nota');
    assert_same(true, Study::update($id, ['notes' => 'nuova', 'bbox_json' => 'x', 'id' => 9]));
    $s = Study::find($id);
    assert_same(['Prima', 'Luogo', 'nuova', '[16,41,16.1,41.1]'], [$s['title'], $s['area_name'], $s['notes'], $s['bbox_json']]);
    Study::update($id, ['title' => 'Dopo', 'area_name' => null]);
    $s = Study::find($id);
    assert_same(['Dopo', null, 'nuova'], [$s['title'], $s['area_name'], $s['notes']]);
    Study::delete($id);
    assert_same(false, Study::update($id, ['title' => 'x']));
});
