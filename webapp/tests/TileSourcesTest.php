<?php
// Fonti a tasselli personali: modelli, chiavi fuori dai metadati, provenienza.

test('modelli di fonte accettati', function () {
    foreach ([
        'https://h.example/{z}/{x}/{y}.png',
        'https://h.example/{z}/{y}/{x}?key=abc',
        'http://h.example/{quad}',
        'https://{s}.h.example/{z}/{x}/{-y}',
        'https://t{switch:0,1,2}.h.example/x={x}&y={y}&z={z}',
    ] as $ok) {
        assert_same(null, TileSources::templateError($ok), $ok);
    }
});

test('modelli di fonte rifiutati', function () {
    foreach ([
        'ftp://h/{z}/{x}/{y}',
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
