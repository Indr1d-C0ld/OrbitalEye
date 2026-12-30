<?php
// Metadati delle riprese (CaptureMeta): valori rovinati, scala, file, campi ignoti.

function cm(mixed $json): CaptureMeta
{
    return CaptureMeta::of(['meta_json' => is_array($json) ? json_encode($json) : $json]);
}

test('metadati: assenti o rovinati valgono come nessun metadato', function () {
    foreach ([null, '', 'null', '[]', '{}', '"testo"', '7', '{rotto'] as $json) {
        $m = cm($json);
        assert_same([null, null, null, null, 0.0, [], []], [$m->bbox(), $m->geoRef(), $m->sourceId(), $m->scale(100, 100), $m->rotation(), $m->files(), $m->steps()], (string) $json);
    }
    assert_same(null, CaptureMeta::of([])->bbox(), 'riga senza la colonna');
    foreach ([[1, 2, 3], 'x', [], null] as $bbox) {
        assert_same(null, cm(['bbox' => $bbox])->geoRef());
    }
    assert_same([16.0, 41.0, 16.1, 41.1], cm(['bbox' => ['16', '41', '16.1', '41.1']])->bbox(), 'numeri scritti come testo');
    assert_same(['nir' => 'raw/n.png'], cm(['nir_relative_path' => 'raw/n.png', 'swir_relative_path' => '', 'original' => 'raw/x.tif'])->files());
});

test('metadati: la scala ereditata vince su quella dell\'area, e senza dimensioni non c\'è', function () {
    $box = ['bbox' => [16.0, 41.0, 16.01, 41.01]];
    $s = cm($box)->scale(1000, 1000);
    assert_near(1.11195, $s['mpp_y'], 1e-4);
    assert_near($s['mpp_y'] * cos(deg2rad(41.005)), $s['mpp_x'], 1e-5);
    assert_same(['mpp_x' => 0.5, 'mpp_y' => 0.6], cm($box + ['mpp_x' => 0.5, 'mpp_y' => '0.6'])->scale(1000, 1000));
    assert_same(null, cm($box)->scale(0, 1000));
    assert_same(null, cm($box)->scale(null, null));
});

test('metadati: un campo che CaptureMeta non conosce si segnala, ma la ripresa si salva', function () {
    $heard = null;
    set_error_handler(function (int $no, string $message) use (&$heard) { $heard = $message; return true; }, E_USER_WARNING);
    try {
        $id = CaptureStore::create(test_study(), 'x', 'upload', null, 'raw/cm.png', 10, 10, ['nir_path' => 'raw/n.png']);
    } finally {
        restore_error_handler();
    }
    assert_true(str_contains((string) $heard, 'nir_path'), (string) $heard);
    assert_same('{"nir_path":"raw\/n.png"}', Capture::find($id)['meta_json']);
    CaptureStore::delete($id);
    assert_same(null, CaptureMeta::encode(null));
    assert_same(null, CaptureMeta::encode([]));
});

test('metadati: la loro forma la conosce solo CaptureMeta', function () {
    $wrong = [];
    foreach (['src', 'cli', 'public', 'public/api', 'public/partials'] as $dir) {
        foreach (glob(__DIR__ . "/../$dir/*.php") as $file) {
            if (basename($file) !== 'CaptureMeta.php' && preg_match('/json_(de|en)code\([^;]*meta_json|meta_json\'?\s*=>\s*json_encode\(\[/', file_get_contents($file))) {
                $wrong[] = basename($file);
            }
        }
    }
    assert_same([], $wrong, 'usa CaptureMeta::of, ::from o ::encode');
});
