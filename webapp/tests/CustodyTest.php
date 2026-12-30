<?php
// Catena di custodia: impronte, registro concatenato, originali conservati,
// report.

function cu_png(int $w = 40, int $h = 30, int $seed = 1): string
{
    $im = imagecreatetruecolor($w, $h);
    mt_srand($seed);
    for ($i = 0; $i < 60; $i++) {
        imagefilledrectangle($im, mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, $w), mt_rand(0, $h), mt_rand(0, 0xFFFFFF));
    }
    ob_start();
    imagepng($im);
    return ob_get_clean();
}

/** Ripresa con un file vero nello storage. */
function cu_capture(int $study, array $meta = [], string $source = 'esri', int $seed = 1): int
{
    $path = 'raw/' . bin2hex(random_bytes(6)) . '.png';
    file_put_contents(Config::storageRoot() . '/' . $path, cu_png(40, 30, $seed));
    return CaptureStore::create($study, 'Ripresa di prova', $source, '2026-03-01', $path, 40, 30, $meta + ['bbox' => [14.0, 37.0, 14.004, 37.003]]);
}

function cu_study(): int
{
    return Study::create('Custodia ' . bin2hex(random_bytes(3)), null, null, null);
}

test('custodia: ogni ripresa nuova ha l\'impronta del suo file e una riga nel registro', function () {
    $id = cu_capture(cu_study());
    $c = Capture::find($id);
    $files = Custody::files($id);
    assert_same(1, count($files));
    assert_same(hash_file('sha256', Config::storageRoot() . '/' . $c['relative_path']), $files[0]['sha256']);
    assert_same('creation', $files[0]['basis']);
    $log = Custody::entries(['capture_id' => $id]);
    assert_same(['downloaded'], array_column($log, 'event'));
    assert_same($files[0]['sha256'], $log[0]['sha256']);
});

test('custodia: caricata, importata e copia elaborata hanno il loro evento', function () {
    $s = cu_study();
    $event = fn(int $id) => Custody::entries(['capture_id' => $id])[0]['event'];
    $up = cu_capture($s, ['original_filename' => 'foto.png'], 'upload');
    assert_same('uploaded', $event($up));
    assert_same('file "foto.png"', Custody::entries(['capture_id' => $up])[0]['detail']);
    assert_same('imported', $event(cu_capture($s, ['tile_archive' => ['filename' => 'x.mbtiles']], 'tiles')));
    assert_same('derived', $event(cu_capture($s, ['source_capture_id' => $up], 'processed')));
});

test('custodia: file alterato, mancante e di nuovo integro', function () {
    $id = cu_capture(cu_study());
    $path = Config::storageRoot() . '/' . Capture::find($id)['relative_path'];
    $good = file_get_contents($path);
    $r = Custody::verifyCapture($id);
    assert_same([1, 0, 0], [$r['ok'], $r['altered'], $r['missing']]);

    file_put_contents($path, $good . "\0");
    $before = Custody::problems();
    $r = Custody::verifyCapture($id);
    assert_same('altered', $r['files'][0]['result']);
    assert_same($before + 1, Custody::problems());

    unlink($path);
    assert_same('missing', Custody::verifyCapture($id)['files'][0]['result']);

    file_put_contents($path, $good);
    assert_same('ok', Custody::verifyCapture($id)['files'][0]['result']);
    assert_same(['restored', 'missing', 'altered', 'verified', 'downloaded'], array_column(Custody::entries(['capture_id' => $id]), 'event'));
});

test('custodia: la verifica generale scrive solo le novità e un riepilogo', function () {
    $s = cu_study();
    $a = cu_capture($s);
    $b = cu_capture($s, [], 'esri', 2);
    unlink(Config::storageRoot() . '/' . Capture::find($b)['relative_path']);
    $r = CustodyCheck::verifyAll(['study_id' => $s]);
    assert_same(['captures' => 2, 'ok' => 1, 'altered' => 0, 'missing' => 1, 'unreadable' => 0, 'reports' => 0], $r);
    CustodyCheck::verifyAll(['study_id' => $s]);
    $events = array_count_values(array_column(Custody::entries(['study_id' => $s]), 'event'));
    assert_same(1, $events['missing'], 'la stessa anomalia non si ripete');
    assert_same(2, $events['checked_all']);
    assert_true(!isset($events['verified']));
});

test('custodia: riprese già in archivio registrate dopo, e dichiarate tali', function () {
    $id = cu_capture(cu_study());
    Database::get()->exec("DELETE FROM custody_files WHERE capture_id = $id");
    Custody::backfill(0, 0);
    assert_same('later', Custody::files($id)[0]['basis']);
    assert_same('recorded', Custody::entries(['capture_id' => $id])[0]['event']);
    // Un file che non c'è non riceve un'impronta inventata.
    $ghost = CaptureStore::create(cu_study(), 'x', 'esri', null, 'raw/non-esiste.png', 1, 1, []);
    Custody::backfill(0, 0);
    assert_same([], Custody::files($ghost));
});

test('custodia: ritoccare la riga delle impronte insieme al file non inganna la verifica', function () {
    $id = cu_capture(cu_study());
    $path = Config::storageRoot() . '/' . Capture::find($id)['relative_path'];
    $true = Custody::files($id)[0]['sha256'];
    file_put_contents($path, cu_png(40, 30, 99));
    Database::get()->prepare('UPDATE custody_files SET sha256 = :h WHERE capture_id = :c')->execute([':h' => hash_file('sha256', $path), ':c' => $id]);
    $r = Custody::verifyCapture($id);
    assert_same(['altered', $true], [$r['files'][0]['result'], $r['files'][0]['sha256']]);
    assert_true(str_contains(Custody::entries(['capture_id' => $id])[0]['detail'], 'riga delle impronte modificata'));
    // Lo stesso puntando la ripresa a un altro file.
    $id = cu_capture(cu_study());
    file_put_contents(Config::storageRoot() . '/raw/altra.png', cu_png(40, 30, 98));
    Database::get()->prepare("UPDATE captures SET relative_path = 'raw/altra.png' WHERE id = :c")->execute([':c' => $id]);
    assert_same('altered', Custody::verifyCapture($id)['files'][0]['result']);
});

test('custodia: impronte e righe del registro nascono insieme, e ciò che manca si completa', function () {
    $s = cu_study();
    file_put_contents(Config::storageRoot() . '/raw/fonte_x.png', cu_png(50, 50, 5));
    $id = cu_capture($s, ['original' => ['relative_path' => 'raw/fonte_x.png']]);
    $db = Database::get();
    // Registro non scrivibile a metà: non resta un'impronta senza la sua riga.
    $db->exec("DELETE FROM custody_files WHERE capture_id = $id");
    $db->exec("CREATE TRIGGER prova_guasto BEFORE INSERT ON custody_log WHEN NEW.role = 'original' BEGIN SELECT RAISE(ABORT, 'disco pieno'); END");
    try {
        assert_throws(PDOException::class, fn() => Custody::recordMissing($id), 'disco pieno');
    } finally {
        $db->exec('DROP TRIGGER prova_guasto');
    }
    assert_same([], Custody::files($id));
    // Una ripresa con un'impronta sola conta come incompleta e si completa.
    $n = Custody::unrecorded();
    Custody::recordMissing($id);
    assert_same($n - 1, Custody::unrecorded());
    $db->exec("DELETE FROM custody_files WHERE capture_id = $id AND role = 'original'");
    assert_same($n, Custody::unrecorded());
    assert_true(Custody::recordMissing($id));
    assert_same(['image', 'original'], array_column(Custody::files($id), 'role'));
    assert_same(false, Custody::recordMissing($id), 'niente di nuovo, nessuna riga doppia');
});

test('custodia: una ripresa appena creata non viene presa per vecchia', function () {
    $id = cu_capture(cu_study());
    Database::get()->exec("DELETE FROM custody_files WHERE capture_id = $id");
    Custody::backfill();
    assert_same([], Custody::files($id));
    Database::get()->exec("UPDATE captures SET created_at = datetime('now', '-1 hour') WHERE id = $id");
    Custody::backfill();
    assert_same('later', Custody::files($id)[0]['basis']);
});

test('caricamento a pezzi: un file arrivato incompleto non diventa un originale', function () {
    $chunk = tempnam(Config::storageRoot(), 'pezzo');
    file_put_contents($chunk, "II*\0" . str_repeat('x', 96));
    $up = TileImporter::appendChunk(null, 0, $chunk, 'geotiff');
    unlink($chunk);
    assert_same(100, $up['size']);
    $path = TileImporter::uploadPath($up['upload_id']);
    TileImporter::assertComplete($path, 100);
    assert_throws(RuntimeException::class, fn() => TileImporter::assertComplete($path, 250), 'incompleto');
    assert_throws(RuntimeException::class, fn() => GeoTiff::run(['study_id' => cu_study(), 'upload_id' => $up['upload_id'], 'size' => 250]), 'incompleto');
    unlink($path);
});

test('custodia: il registro resta dopo l\'eliminazione di ripresa e studio', function () {
    $s = cu_study();
    $a = cu_capture($s);
    $b = cu_capture($s, [], 'esri', 2);
    $sha = Custody::files($a)[0]['sha256'];
    $shaB = Custody::files($b)[0]['sha256'];
    CaptureStore::delete($a);
    $log = Custody::entries(['capture_id' => $a]);
    assert_same(['deleted', 'downloaded'], array_column($log, 'event'));
    assert_same($sha, $log[0]['sha256']);
    assert_same([], Custody::files($a));
    Study::delete($s);
    assert_same($shaB, Custody::entries(['capture_id' => $b])[0]['sha256']);
    assert_same('deleted', Custody::entries(['capture_id' => $b])[0]['event']);
});

test('custodia: modificare o togliere una riga del registro si vede', function () {
    cu_capture(cu_study());
    cu_capture(cu_study());
    $v = Custody::verifyLog();
    assert_true($v['ok'], 'registro integro');
    $seal = Custody::seal();
    assert_same($seal, $v['seal']);
    assert_true(Custody::sealMatches($seal['id'], strtoupper($seal['hash'])));

    $db = Database::get();
    $db->exec('BEGIN');
    $db->exec("UPDATE custody_log SET actor = 'altro' WHERE id = {$seal['id']} - 1");
    assert_same($seal['id'] - 1, Custody::verifyLog()['broken_id']);
    $db->exec('ROLLBACK');

    $db->exec('BEGIN');
    $db->exec("DELETE FROM custody_log WHERE id = {$seal['id']} - 1");
    assert_same($seal['id'], Custody::verifyLog()['broken_id']);
    $db->exec('ROLLBACK');

    // Coda tolta: la catena da sola non se ne accorge, il sigillo sì.
    $db->exec('BEGIN');
    $db->exec("DELETE FROM custody_log WHERE id = {$seal['id']}");
    assert_true(Custody::verifyLog()['ok']);
    assert_true(!Custody::sealMatches($seal['id'], $seal['hash']));
    $db->exec('ROLLBACK');
    assert_true(Custody::verifyLog()['ok']);
});

test('custodia: ricerca nel registro, con i caratteri speciali presi alla lettera', function () {
    $s = cu_study();
    $id = cu_capture($s, ['original_filename' => '100%_vero.png'], 'upload');
    assert_same(1, Custody::countEntries(['study_id' => $s, 'q' => '100%_vero']));
    assert_same(0, Custody::countEntries(['study_id' => $s, 'q' => '100__vero']));
    assert_same(1, Custody::countEntries(['q' => Custody::files($id)[0]['sha256'], 'capture_id' => $id]));
});

test('custodia: di un\'area ruotata resta il file della fonte, e sparisce con la ripresa', function () {
    $s = cu_study();
    $root = Config::storageRoot();
    PythonServiceClient::$stub = function (string $path, array $p) use ($root): array {
        assert_same('/fetch/tiles', $path);
        file_put_contents("$root/raw/fonte.png", cu_png(400, 400, 7));
        return ['relative_path' => 'raw/fonte.png', 'width' => 400, 'height' => 400, 'zoom' => 17, 'requested_zoom' => 17, 'tiles' => 4, 'missing' => 0];
    };
    try {
        $src = TileSources::add('Prova', 'https://esempio.test/{z}/{x}/{y}.png', 'Prova', 19);
        $r = CaptureFetcher::fetchAndSave(['study_id' => $s, 'source' => 'tiles', 'tile_source_id' => $src['id'], 'bbox' => [14.0, 37.0, 14.01, 37.008], 'rotation' => 30]);
        TileSources::remove($src['id']);
    } finally {
        PythonServiceClient::$stub = null;
    }
    $c = Capture::find($r['capture_id']);
    $meta = json_decode($c['meta_json'], true);
    assert_same('raw/fonte.png', $meta['original']['relative_path']);
    assert_same(400, $meta['original']['width']);
    assert_true($c['relative_path'] !== 'raw/fonte.png');
    assert_same(['image', 'original'], array_column(Custody::files((int) $c['id']), 'role'));
    assert_true(is_file("$root/raw/fonte.png"), 'originale conservato');
    // Le dimensioni della ripresa sono quelle del ritaglio, non della fonte.
    $size = getimagesize("$root/{$c['relative_path']}");
    assert_same([$size[0], $size[1]], [(int) $c['width'], (int) $c['height']]);
    CaptureStore::delete((int) $c['id']);
    assert_true(!is_file("$root/raw/fonte.png") && !is_file("$root/{$c['relative_path']}"), 'file rimossi');
});

test('custodia: un lavoro in background porta il nome di chi lo ha chiesto', function () {
    $s = cu_study();
    cu_capture($s);
    $_SESSION['username'] = 'analista-prova';
    Database::get()->prepare('INSERT INTO jobs (type, study_id, params_json, message) VALUES (?, ?, ?, ?)')
        ->execute(['verify_custody', $s, json_encode(['study_id' => $s, '_actor' => 'chi-lo-ha-chiesto']), '']);
    $job = (int) Database::get()->lastInsertId();
    unset($_SESSION['username']);
    Job::execute($job);
    $j = Job::find($job);
    assert_same('done', $j['status'], (string) $j['error']);
    assert_same('chi-lo-ha-chiesto', Custody::entries(['study_id' => $s, 'event' => 'checked_all'])[0]['actor']);
    assert_same('automatico', Custody::actor());
});

test('report: area, passaggio, satellite, download, attribuzione, impronte e sigillo', function () {
    $s = cu_study();
    $pass = ['datetime' => '2026-03-01T09:51:22Z', 'platform' => 'Sentinel-2B', 'relative_orbit' => 79, 'orbit_state' => 'descending', 'aoi_cloud' => 0.03];
    $a = cu_capture($s, ['s2_pass' => $pass, 'fetched_at' => '2026-03-02T10:00:00+01:00'], 'sentinelhub');
    $b = cu_capture($s, ['bbox' => [14.0, 37.0, 14.004, 37.003], 'rotation' => 90.0, 'rotation_model' => 'metric'], 'esri', 2);
    Database::get()->prepare("INSERT INTO comparisons (study_id, capture_a_id, capture_b_id, params_json, stats_json, regions_json, result_paths_json, registration_json)
        VALUES (?, ?, ?, '{}', '{}', '[]', '{}', '{}')")->execute([$s, $a, $b]);
    $bundle = ExportBuilder::comparisonBundle((int) Database::get()->lastInsertId());
    $json = json_decode($bundle['texts']['report.json'], true);
    $ca = $json['capture_a'];
    assert_same('2026-03-01T09:51:22Z', $ca['acquired_utc']);
    assert_same('2026-03-02T10:00:00+01:00', $ca['fetched_at']);
    assert_true(str_contains($ca['sensor'], 'Sentinel-2B'));
    assert_same([14.0, 37.003], array_map('floatval', $ca['corners_lon_lat'][0]));
    assert_same(Custody::files($a)[0]['sha256'], $ca['files'][0]['sha256']);
    assert_true($ca['files'][0]['at_creation']);
    // Ruotata di 90° in senso orario: l'angolo in alto a sinistra guarda a nord-est.
    [$lon, $lat] = $json['capture_b']['corners_lon_lat'][0];
    assert_true($lon > 14.002 && $lat > 37.0015, "angolo ruotato: $lon $lat");
    $seal = Custody::seal();
    assert_same($seal['hash'], $json['custody_seal']['sha256']);
    assert_same('exported', Custody::entries(['capture_id' => $b])[0]['event']);

    $html = $bundle['texts']['report.html'];
    foreach (['Sentinel-2B', '09:51:22 UTC', '02/03/2026', Custody::files($a)[0]['sha256'], $seal['hash'], '37.003000, 14.000000'] as $needle) {
        assert_true(str_contains($html, $needle), "report senza $needle");
    }
    // SHA256SUMS.txt corrisponde a ciò che finisce nel pacchetto.
    $sums = [];
    foreach (explode("\n", trim($bundle['texts']['SHA256SUMS.txt'])) as $line) {
        [$h, $name] = explode('  ', $line, 2);
        $sums[$name] = $h;
    }
    foreach ($bundle['files'] as $f) {
        assert_same(hash_file('sha256', $f['source']), $sums[$f['zip_name']]);
    }
    assert_same(hash('sha256', $html), $sums['report.html']);
    foreach (['report.html', 'report.json', 'livelli.kml', 'livelli.geojson'] as $name) {
        assert_same(hash('sha256', $bundle['texts'][$name]), $sums[$name]);
    }
    assert_same(count($bundle['files']) + 4, count($sums));
});
