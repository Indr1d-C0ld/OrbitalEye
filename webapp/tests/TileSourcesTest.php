<?php
// Fonti a tasselli personali: modelli, chiavi fuori dai metadati, provenienza.

test('modelli di fonte accettati', function () {
    foreach ([
        'https://h.example/{z}/{x}/{y}.png',
        'https://h.example/{z}/{y}/{x}?key=abc',
        'http://h.example/{quad}',
        'https://{s}.h.example/{z}/{x}/{-y}',
        'https://t{switch:0,1,2}.h.example/x={x}&y={y}&z={z}',
        'https://h/wmts/{0z}/{x}/{y}.png',
    ] as $ok) {
        assert_same(null, TileSources::templateError($ok), $ok);
    }
});

test('modelli di fonte rifiutati', function () {
    foreach ([
        'ftp://h/{z}/{x}/{y}',
        'http://h\\@k/{z}/{x}/{y}',
        'https://h/{z}/{x}',
        'https://h/tile.png',
        'https://h/{z}/{x}/{y}/{r}',
        'https://h/{z}/{x} /{y}',
        'file:///etc/{z}/{x}/{y}',
    ] as $bad) {
        assert_true(TileSources::templateError($bad) !== null, $bad);
    }
});

test('aggiunta, sostituzione e rimozione di una fonte', function () {
    $a = TileSources::add('Una', 'https://a.example/{z}/{x}/{y}.png', '', 99);
    assert_same('Una', $a['attribution']);        // mai vuota: è ciò che le pubblicazioni citano
    assert_same(TileSources::MAX_ZOOM, $a['max_zoom']);
    TileSources::add('Una bis', 'https://a.example/{z}/{x}/{y}.png', 'Attr', 18);
    assert_same(1, count(TileSources::all()));
    assert_same('Una bis', TileSources::find($a['id'])['name']);
    TileSources::remove($a['id']);
    assert_same(null, TileSources::find($a['id']));
});

test('un modello non valido non viene salvato', function () {
    $before = count(TileSources::all());
    assert_throws(InvalidArgumentException::class, fn() => TileSources::add('X', 'https://h/{z}', '', 19));
    assert_same($before, count(TileSources::all()));
});

test('al browser solo il nome e l\'host, mai il modello con la chiave', function () {
    $s = TileSources::add('Con chiave', 'https://{s}.tiles.example:8443/{z}/{x}/{y}?token=SEGRETO', 'A', 19);
    assert_same('tiles.example', TileSources::host($s['template']));
    assert_true(strpos(json_encode(TileSources::forClient()), 'SEGRETO') === false);
    TileSources::remove($s['id']);
});

test('data dell\'immagine: vuota, valida, sbagliata, futura', function () {
    assert_same(null, TileSources::captureDate(''));
    assert_same(null, TileSources::captureDate(null));
    assert_same('2024-02-29', TileSources::captureDate('2024-02-29'));
    assert_throws(InvalidArgumentException::class, fn() => TileSources::captureDate('2023-02-29'));
    assert_throws(InvalidArgumentException::class, fn() => TileSources::captureDate(date('Y-m-d', time() + 172800)));
});

test('ripresa da fonte a tasselli: attribuzione citata, data non inventata', function () {
    $capture = ['id' => 1, 'source' => 'tiles', 'capture_date' => null, 'meta_json' => json_encode([
        'attribution' => 'Regione X, ortofoto',
        'tile_source' => ['name' => 'Ortofoto', 'host' => 'h.example', 'zoom' => 18],
    ])];
    $info = ImageryAttribution::forCapture($capture);
    assert_same('custom', $info['kind']);
    assert_same(null, $info['date']);
    assert_same(false, $info['is_esri']);
    assert_true(strpos($info['credit'], 'Regione X') !== false);
    assert_same('Ortofoto', Capture::sourceLabel($capture));
    assert_same(null, $info['acquisition_key']);   // due scarichi non sono "la stessa foto" per la sola fonte
    assert_true(strpos(ImageryAttribution::tileCaptureLabel('Ortofoto', null, 18), 'non nota') !== false);
    assert_true(strpos(ImageryAttribution::tileCaptureLabel('Ortofoto', '2024-05-01', 18), '01/05/2024') !== false);
});

test('import: il primo pezzo deve essere un archivio riconosciuto', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'chunk');
    file_put_contents($tmp, 'non è un archivio');
    assert_throws(InvalidArgumentException::class, fn() => TileImporter::appendChunk(null, 0, $tmp), 'Formato');
    @unlink($tmp);
});

test('import: pezzi in sequenza, fuori sequenza rifiutati', function () {
    $tmp = tempnam(sys_get_temp_dir(), 'chunk');
    file_put_contents($tmp, "PK\x03\x04" . str_repeat('x', 100));
    $first = TileImporter::appendChunk(null, 0, $tmp);
    assert_same(104, $first['size']);
    assert_throws(InvalidArgumentException::class, fn() => TileImporter::appendChunk($first['upload_id'], 50, $tmp), 'sequenza');
    file_put_contents($tmp, 'yyyy');
    assert_same(108, TileImporter::appendChunk($first['upload_id'], 104, $tmp)['size']);
    assert_throws(InvalidArgumentException::class, fn() => TileImporter::appendChunk('../../etc/passwd', 104, $tmp));
    @unlink($tmp);
    @unlink(Config::storageRoot() . '/imports/' . $first['upload_id'] . '.upload');
});

/** Risposta del servizio di analisi per un WMS con due livelli, uno per data. */
function ts_service(): array
{
    return ['kind' => 'wms', 'title' => 'Geoportale', 'fees' => '', 'constraints' => 'CC BY', 'total' => 2, 'skipped' => 0, 'layers' => [
        ['name' => 'orto', 'title' => 'Ortofoto 2024', 'template' => 'https://g.example/wms?key=SEGRETO&LAYERS=orto&BBOX={bbox}', 'attribution' => 'Regione', 'time' => null, 'tile_px' => 1024, 'max_zoom' => null, 'abstract' => ''],
        ['name' => 'giorno', 'title' => 'Giornaliero', 'template' => 'https://g.example/wms?LAYERS=giorno&TIME={time}&BBOX={bbox}', 'attribution' => '', 'time' => ['default' => '2026-01-01', 'values' => '2020-01-01/2026-01-01/P1D'], 'tile_px' => 512, 'max_zoom' => 9, 'abstract' => ''],
    ]];
}

test('WMS: un livello diventa una fonte, senza che il modello passi dalla pagina', function () {
    PythonServiceClient::$stub = function (string $path, array $p): array {
        assert_same(['/fetch/ogc/layers', 'https://g.example/wms?key=SEGRETO'], [$path, $p['url']]);
        return ts_service();
    };
    try {
        $seen = TileSources::serviceLayers(' https://g.example/wms?key=SEGRETO ');
        assert_same(2, count($seen['layers']));
        assert_true(!str_contains(json_encode($seen), 'SEGRETO'), 'nessun modello nell\'elenco per la pagina');
        $a = TileSources::addLayer('https://g.example/wms?key=SEGRETO', 'orto', '', '', 20);
        assert_same(['Ortofoto 2024', 'Regione', 20, 1024, 'wms'], [$a['name'], $a['attribution'], $a['max_zoom'], $a['tile_px'], $a['kind']]);
        $b = TileSources::addLayer('https://g.example/wms?key=SEGRETO', 'giorno', 'Mio', '', 20);
        // Il limite del servizio vale più di quello scritto dall'analista.
        assert_same(['Mio', 'Geoportale', 9, true], [$b['name'], $b['attribution'], $b['max_zoom'], TileSources::needsDate($b)]);
        assert_throws(InvalidArgumentException::class, fn() => TileSources::addLayer('https://g.example/wms?key=SEGRETO', 'altro', '', '', null), 'non ha più');
    } finally {
        PythonServiceClient::$stub = null;
    }
    $client = array_column(TileSources::forClient(), null, 'id');
    assert_same([false, true, '2020-01-01/2026-01-01/P1D'], [$client[$a['id']]['needs_date'], $client[$b['id']]['needs_date'], $client[$b['id']]['dates']]);
    assert_true(!str_contains(json_encode($client), 'SEGRETO'));
    TileSources::remove($a['id']);
    TileSources::remove($b['id']);
});

test('WMS per data: la data è obbligatoria e arriva alla fonte', function () {
    $s = cu_study();
    $src = TileSources::add('Giornaliero', 'https://g.example/wms?TIME={time}&BBOX={bbox}', 'NASA', 9, ['tile_px' => 1024, 'kind' => 'wms']);
    $fetch = ['study_id' => $s, 'source' => 'tiles', 'tile_source_id' => $src['id'], 'bbox' => [14.0, 37.0, 14.01, 37.008]];
    assert_throws(CaptureFetchException::class, fn() => CaptureFetcher::fetchAndSave($fetch), 'indica la data');
    $sent = null;
    PythonServiceClient::$stub = function (string $path, array $p) use (&$sent): array {
        $sent = $p;
        file_put_contents(Config::storageRoot() . '/raw/wms1.png', cu_png(100, 100, 8));
        return ['relative_path' => 'raw/wms1.png', 'width' => 100, 'height' => 100, 'zoom' => 9, 'requested_zoom' => 9, 'tiles' => 1, 'missing' => 0];
    };
    try {
        $r = CaptureFetcher::fetchAndSave($fetch + ['capture_date' => '2025-07-10']);
    } finally {
        PythonServiceClient::$stub = null;
    }
    assert_same(['2025-07-10', 1024], [$sent['time'], $sent['tile_px']]);
    $meta = json_decode(Capture::find($r['capture_id'])['meta_json'], true);
    assert_same(['wms', true, 'g.example'], [$meta['tile_source']['kind'], $meta['tile_source']['date_requested'], $meta['tile_source']['host']]);
    TileSources::remove($src['id']);
});
