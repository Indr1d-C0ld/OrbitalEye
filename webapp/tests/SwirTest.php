<?php
// Onde corte di Sentinel-2: file della ripresa, custodia, rotazione, confronto.

/** Scrive un PNG nello storage e ne restituisce il percorso. */
function sw_file(int $w, int $h, int $seed): string
{
    $path = 'raw/' . bin2hex(random_bytes(6)) . '.png';
    file_put_contents(Config::storageRoot() . '/' . $path, cu_png($w, $h, $seed));
    return $path;
}

/** Scarica una ripresa Sentinel-2 dal servizio finto. */
function sw_fetch(int $study, float $rotation, ?array &$served = null): int
{
    PythonServiceClient::$stub = function (string $path, array $p) use (&$served): array {
        assert_same('/fetch/sentinelhub', $path);
        $served = ['relative_path' => sw_file($p['width'], $p['height'], 1), 'nir_relative_path' => sw_file($p['width'], $p['height'], 2),
            'swir_relative_path' => sw_file($p['width'], $p['height'], 3), 'nir_gain' => 1.4, 'swir_gain' => 1.0, 'width' => $p['width'], 'height' => $p['height']];
        return $served;
    };
    try {
        $pass = ['datetime' => '2026-03-01T09:51:22Z', 'platform' => 'Sentinel-2B', 'relative_orbit' => 79, 'aoi_cloud' => 0.02];
        return CaptureFetcher::fetchAndSave(['study_id' => $study, 'source' => 'sentinelhub', 'bbox' => [14.0, 37.0, 14.01, 37.008], 'rotation' => $rotation,
            'width' => 100, 'pass_datetime' => $pass['datetime']], $pass)['capture_id'];
    } finally {
        PythonServiceClient::$stub = null;
    }
}

test('onde corte: conservate con la ripresa, con impronta, ed eliminate con lei', function () {
    $id = sw_fetch(cu_study(), 0);
    $c = Capture::find($id);
    $meta = json_decode($c['meta_json'], true);
    $file = Config::storageRoot() . '/' . $meta['swir_relative_path'];
    assert_true(is_file($file));
    $roles = array_column(Custody::files($id), 'sha256', 'role');
    assert_same(hash_file('sha256', $file), $roles['swir'] ?? null);
    assert_same(3, count($roles));
    assert_same([$c['relative_path'], $meta['nir_relative_path'], $meta['swir_relative_path']], [Capture::bands($c)['green'], Capture::bands($c)['nir'], Capture::bands($c)['swir']]);
    CaptureStore::delete($id);
    assert_true(!is_file($file));
});

test('onde corte: ruotate come le altre bande, con l\'originale conservato', function () {
    $id = sw_fetch(cu_study(), 25);
    $c = Capture::find($id);
    $meta = json_decode($c['meta_json'], true);
    $size = fn(string $p) => array_slice(getimagesize(Config::storageRoot() . '/' . $p), 0, 2);
    assert_same([(int) $c['width'], (int) $c['height']], $size($meta['swir_relative_path']));
    assert_same($size($c['relative_path']), $size($meta['nir_relative_path']));
    assert_true($meta['original']['swir_relative_path'] !== $meta['swir_relative_path']);
    assert_same(6, count(Custody::files($id)));
    $all = array_column(Custody::files($id), 'role');
    assert_true(in_array('original_swir', $all, true), implode(',', $all));
});

test('onde corte: il confronto fra due Sentinel-2 riceve le bande e l\'ordine del calendario', function () {
    $s = cu_study();
    $make = fn(string $date, string $n, string $source = 'sentinelhub') => Capture::find(CaptureStore::create($s, $n, $source, $date, "raw/$n.png", 100, 100,
        ['bbox' => [14.0, 37.0, 14.01, 37.01], 'nir_relative_path' => "raw/{$n}_nir.png", 'nir_gain' => 1.2, 'swir_relative_path' => "raw/{$n}_swir.png"]));
    $new = $make('2026-08-01', 'dopo');
    $old = $make('2026-07-01', 'prima');
    $ctx = ComparisonRunner::pairContext($new, $old);
    assert_same(['raw/dopo.png', 'raw/dopo_nir.png', 1.2, 'raw/dopo_swir.png', 'raw/prima_swir.png', true],
        [$ctx['green_a_path'], $ctx['nir_a_path'], $ctx['nir_a_gain'], $ctx['swir_a_path'], $ctx['swir_b_path'], $ctx['a_is_later']]);
    assert_same(false, ComparisonRunner::pairContext($old, $new)['a_is_later']);
    // Con un'altra fonte le bande non si confrontano.
    $esri = Capture::find(CaptureStore::create($s, 'esri', 'esri', '2026-08-01', 'raw/e.jpg', 100, 100, ['bbox' => [14.0, 37.0, 14.01, 37.01]]));
    assert_true(!isset(ComparisonRunner::pairContext($new, $esri)['swir_a_path']));
    // Una copia elaborata usa le bande della sorgente, non i propri colori ritoccati; un ritaglio no.
    $copy = Capture::find(CaptureStore::create($s, 'copia', 'processed', null, 'processed/c.png', 100, 100, ['source_capture_id' => (int) $new['id']]));
    assert_same('raw/dopo.png', Capture::bands($copy)['green']);
    $crop = Capture::find(CaptureStore::create($s, 'ritaglio', 'upload', null, 'raw/r.png', 40, 40, ['source_capture_id' => (int) $new['id'], 'crop' => ['x' => 0, 'y' => 0, 'w' => 0.4, 'h' => 0.4]]));
    assert_same(null, Capture::bands($crop));
});
