<?php
// Mappe dei danni dal radar (DamageMap), quota, indici fra due passaggi.

/** Mappa vera nel database, con il servizio di analisi finto. $sent: ultima richiesta. */
function dm_map(array $study, array $p = [], ?array &$sent = null): int
{
    PythonServiceClient::$stub = function (string $path, array $payload) use (&$sent): array {
        $sent = [$path, $payload];
        $dir = 'results/' . bin2hex(random_bytes(6));
        mkdir(Config::storageRoot() . '/' . $dir, 0775, true);
        file_put_contents(Config::storageRoot() . "/$dir/t.png", cu_png(8, 8));
        file_put_contents(Config::storageRoot() . "/$dir/t.tif", 'II*');
        $spot = ['center' => [14.005, 37.005], 'peak' => [14.005, 37.005], 'area_m2' => 1200, 't_max' => 6.1,
            'polygon' => [[14.004, 37.004], [14.006, 37.004], [14.006, 37.006], [14.004, 37.006]]];
        return ['paths' => ['levels' => "$dir/t.png", 'geotiff' => "$dir/t.tif"], 't_per_level' => 0.05,
            'plan' => ['event' => $payload['event'], 'pre_from' => '2022-02-06', 'post_to' => '2023-04-06', 'passes' => 40, 'units' => 80.0, 'width' => 90, 'height' => 111],
            'stats' => ['built_m2' => 500000, 'area_m2' => 990000, 't_median' => 1.2, 'masked' => true, 'mask_note' => null, 'failed_passes' => 0, 'suggested' => 4.0,
                'thresholds' => array_map(fn($t) => ['threshold' => $t, 'area_m2' => 1200, 'share' => 0.0024, 'control_share' => 0.001, 'spots' => [$spot]], [2.0, 3.3, 4.0, 5.0])]];
    };
    try {
        return DamageMap::run($p + ['study_id' => $study['id'], 'area' => 'study', 'event' => '2023-02-06'])['damage_id'];
    } finally {
        PythonServiceClient::$stub = null;
    }
}

test('danni: richiesta con pixel da 10 metri, margine e mesi nei limiti', function () {
    $id = dm_map(sr_study(), ['margin_m' => 500, 'post_months' => 99], $sent);
    [$path, $p] = $sent;
    assert_same('/monitor/damage', $path);
    assert_same([6, true], [$p['post_months'], $p['built_mask']]);
    assert_true(abs($p['px_m'] - 10) < 0.2 && abs($p['py_m'] - 10) < 0.2, "{$p['px_m']} {$p['py_m']}");
    assert_true(abs($p['width'] * $p['px_m'] - 1888) < 15, (string) ($p['width'] * $p['px_m']));
    $m = DamageMap::find($id);
    assert_same(['Danni dal 06/02/2023', 0.05, 6], [$m['title'], $m['plan']['t_per_level'], $m['plan']['post_months']]);
    assert_same(4.0, (float) DamageMap::atThreshold($m)['threshold'], 'la soglia proposta per questa mappa');
    assert_same(null, DamageMap::atThreshold($m, 7.0));
});

test('danni: date e aree sbagliate si rifiutano prima di spendere quota', function () {
    $s = sr_study();
    foreach (['', '2023-02-31', '06/02/2023'] as $bad) {
        assert_throws(InvalidArgumentException::class, fn() => DamageMap::plan($s, ['event' => $bad]), 'data dell\'evento');
    }
    assert_throws(InvalidArgumentException::class, fn() => DamageMap::plan(sr_study([14.0, 37.0, 14.5, 37.4]), ['event' => '2023-02-06']), 'troppo grande');
    assert_throws(InvalidArgumentException::class, fn() => DamageMap::plan(sr_study(null), ['event' => '2023-02-06']), 'Area non trovata');
});

test('danni: esportazione KML e GeoJSON delle zone oltre la soglia', function () {
    $m = DamageMap::find(dm_map(sr_study(), ['title' => 'Prova & <b>']));
    $export = GisExport::forDamage($m, 3.3);
    $json = json_decode(GisExport::geoJson($export), true);
    $zones = array_values(array_filter($json['features'], fn($f) => ($f['properties']['area_m2'] ?? null) === 1200));
    assert_same('Polygon', $zones[0]['geometry']['type']);
    $ring = $zones[0]['geometry']['coordinates'][0];
    assert_same($ring[0], end($ring), 'anello chiuso');
    $kml = GisExport::kml($export);
    assert_true(substr_count($kml, '<Placemark>') === 2 && str_contains($kml, 'non verificata') && !str_contains($kml, '<b>'));
    assert_same(null, GisExport::forDamage($m, 9));
    assert_true(str_contains(GisExport::forDamage($m)['warning'], 'T > 4') && str_contains(GisExport::forDamage($m)['warning'], 'prima dell\'evento: 0,1%'), GisExport::forDamage($m)['warning']);
});

test('danni: i file spariscono con la mappa e con lo studio, e la pulizia non li tocca prima', function () {
    $s = sr_study();
    $a = DamageMap::find(dm_map($s));
    $b = DamageMap::find(dm_map($s));
    $file = fn(array $m) => Config::storageRoot() . '/' . $m['paths']['levels'];
    foreach ([$a, $b] as $m) {
        touch(dirname($file($m)), time() - 86400 * 30);
        touch($file($m), time() - 86400 * 30);
    }
    StorageMaintenance::cleanOrphans();
    assert_true(is_file($file($a)) && is_file($file($b)), 'la pulizia ha tolto file in uso');
    DamageMap::delete($a['id']);
    assert_true(!is_dir(dirname($file($a))) && is_file($file($b)));
    Study::delete((int) $s['id']);
    assert_true(!is_dir(dirname($file($b))));
    assert_same(null, DamageMap::find($b['id']));
});

test('indici: righe per i report e soglia per gli alert', function () {
    $size = fn(float $m2, float $share) => ['area_m2' => $m2, 'share' => $share];
    $x = ['burn' => ['burned' => $size(125000, 0.12), 'classes' => [['key' => 'unburned', 'label' => 'Non bruciato'] + $size(1, 0.5), ['key' => 'high', 'label' => 'Gravità alta'] + $size(30000, 0.03)]],
        'vegetation' => ['lost' => $size(9000, 0.02), 'grown' => $size(0, 0)], 'water' => ['appeared' => $size(20000, 0.001), 'receded' => $size(0, 0)]];
    $rows = IndexChange::rows($x);
    assert_same(['Bruciato (gravità almeno medio-bassa)', '12,5 ha (12%)'], $rows[0]);
    assert_same('— Gravità alta', $rows[1][0]);
    assert_same(6, count($rows));
    assert_same('Dalle bande: possibile bruciato 12,5 ha (12%).', IndexChange::alertLine($x));
    assert_same(['Verso', IndexChange::REVERSED], IndexChange::rows($x + ['reversed' => true])[0]);
    assert_same(null, IndexChange::alertLine(null));
    assert_same([], IndexChange::rows(null));
});

test('quota: testo leggibile, e null se il servizio non risponde', function () {
    PythonServiceClient::$stub = fn() => ['month' => '2026-12', 'units' => 1234.2, 'requests' => 57, 'estimated' => true, 'units_limit' => 10000, 'requests_limit' => 10000, 'months' => []];
    try {
        assert_same('1.235 unità su 10.000 e 57 richieste su 10.000 usate questo mese da OrbitalEye (in parte stimate)', CopernicusQuota::text(CopernicusQuota::usage()));
        PythonServiceClient::$stub = fn() => throw new PythonServiceException('giù');
        assert_same(null, CopernicusQuota::usage());
    } finally {
        PythonServiceClient::$stub = null;
    }
});
