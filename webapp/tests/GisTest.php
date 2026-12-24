<?php
// GeoTIFF (GeoTiff) e livelli geografici (GisExport). Il servizio di analisi è
// simulato: la lettura vera dei raster è in python-service/tests/test_geotiff.py.

function gis_upload(string $bytes = "II*\0finto"): string
{
    $tmp = tempnam(sys_get_temp_dir(), 'gis');
    file_put_contents($tmp, $bytes);
    $id = TileImporter::appendChunk(null, 0, $tmp, 'geotiff')['upload_id'];
    unlink($tmp);
    return $id;
}

function gis_import(array $params, array $info = [], ?array &$sent = null): array
{
    $root = Config::storageRoot();
    PythonServiceClient::$stub = function (string $path, array $p) use ($root, $info, &$sent): array {
        assert_same('/geo/import', $path);
        $sent = $p;
        assert_true(is_file("$root/{$p['relative_path']}"), 'il motore trova il file caricato');
        file_put_contents("$root/raw/geo1.png", cu_png(50, 40, 3));
        file_put_contents("$root/raw/geo1_nir.png", cu_png(50, 40, 4));
        return ['relative_path' => 'raw/geo1.png', 'nir_relative_path' => 'raw/geo1_nir.png', 'width' => 50, 'height' => 40,
            'bbox' => [12.0, 41.0, 12.001, 41.0006],
            'geotiff' => $info + ['crs' => 'EPSG:32633', 'source_width' => 500, 'source_height' => 400, 'bands' => 4, 'dtype' => 'uint16',
                'used_bands' => [1, 2, 3], 'nir_band' => 4, 'nir_gain' => 1.8, 'source_mpp' => 0.2, 'cropped' => false,
                'acquisition_date' => '2024-05-17', 'file_date' => null, 'attribution' => 'Regione Lazio']];
    };
    try {
        return GeoTiff::run($params);
    } finally {
        PythonServiceClient::$stub = null;
    }
}

/** Ripresa senza coordinate proprie. */
function gis_plain(int $study, array $meta = []): array
{
    $id = cu_capture($study, $meta, 'upload', 9);
    Database::get()->prepare("UPDATE captures SET meta_json = json_remove(meta_json, '$.bbox') WHERE id = ?")->execute([$id]);
    return Capture::find($id);
}

/** Controllo minimo di un XML senza estensioni: marcatori annidati bene, nessuna & o carattere di controllo sciolti. */
function gis_well_formed(string $xml): bool
{
    $stack = [];
    preg_match_all('#<(/?)([A-Za-z]+)[^<>]*?(/?)>#', $xml, $tags, PREG_SET_ORDER);
    foreach ($tags as [, $close, $name, $self]) {
        if ($close) {
            if (array_pop($stack) !== $name) {
                return false;
            }
        } elseif (!$self) {
            $stack[] = $name;
        }
    }
    $text = preg_replace('#<\??/?[A-Za-z][^<>]*>#', '', $xml);
    return !$stack && !str_contains($text, '<') && !preg_match('/&(?!amp;|lt;|gt;|quot;|apos;|#0?39;)/', $text) && !preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', $xml);
}

test('GeoTIFF: la ripresa ha posizione, data e fonte del file; l\'originale resta con la sua impronta', function () {
    $s = cu_study();
    $r = gis_import(['study_id' => $s, 'upload_id' => gis_upload(), 'filename' => '../orto.tif', 'epsg' => 'EPSG:32633', 'bands' => ' 3, 2,1', 'nir_band' => '4'], [], $sent);
    assert_same(32633, $sent['epsg']);
    assert_same([3, 2, 1], $sent['bands']);
    assert_same(4, $sent['nir_band']);
    assert_true(!isset($sent['bbox']));
    $c = Capture::find($r['capture_id']);
    $meta = json_decode($c['meta_json'], true);
    assert_same(['upload', '2024-05-17', 'orto — immagine del 17/05/2024'], [$c['source'], $c['capture_date'], $c['label']]);
    assert_same('orto.tif', $meta['geotiff']['filename']);
    assert_same('Regione Lazio', $meta['attribution']);
    assert_near(1.8, $meta['nir_gain'], 1e-9);
    assert_same('raw/geo1_fonte.tif', $meta['original']['relative_path']);
    assert_same("II*\0finto", file_get_contents(Config::storageRoot() . '/raw/geo1_fonte.tif'));
    $files = array_column(Custody::files((int) $c['id']), 'sha256', 'role');
    assert_same(hash('sha256', "II*\0finto"), $files['original']);
    assert_true(isset($files['image'], $files['nir']));
    assert_same('imported', Custody::entries(['capture_id' => (int) $c['id']])[0]['event']);
    // Tutto sparisce con la ripresa.
    Capture::delete((int) $c['id']);
    assert_true(!is_file(Config::storageRoot() . '/raw/geo1_fonte.tif') && !is_file(Config::storageRoot() . '/raw/geo1.png'));
});

test('GeoTIFF: date non credibili ignorate, ritaglio sull\'area dello studio, dati dell\'analista per primi', function () {
    $s = cu_study();
    assert_throws(RuntimeException::class, fn() => gis_import(['study_id' => $s, 'upload_id' => gis_upload(), 'crop' => '1']), 'non ha un\'area');
    Database::get()->prepare('UPDATE studies SET bbox_json = ? WHERE id = ?')->execute(['[12.0,41.0,12.5,41.5]', $s]);
    $r = gis_import(['study_id' => $s, 'upload_id' => gis_upload(), 'crop' => '1', 'filename' => 'a.tif'], ['acquisition_date' => '2024-13-45'], $sent);
    assert_same([12.0, 41.0, 12.5, 41.5], $sent['bbox']);
    assert_same(null, Capture::find($r['capture_id'])['capture_date']);
    $r = gis_import(['study_id' => $s, 'upload_id' => gis_upload(), 'capture_date' => '2020-01-02', 'label' => 'Mia', 'attribution' => 'Io'], []);
    $c = Capture::find($r['capture_id']);
    assert_same(['2020-01-02', 'Mia', 'Io'], [$c['capture_date'], $c['label'], json_decode($c['meta_json'], true)['attribution']]);
});

test('GeoTIFF: un import non riuscito non lascia riprese e conserva il file per riprovare', function () {
    $s = cu_study();
    $id = gis_upload();
    foreach ([['epsg' => 'roma'], ['bands' => '1,2'], ['bands' => '1;2;3'], ['nir_band' => '0']] as $bad) {
        assert_throws(InvalidArgumentException::class, fn() => GeoTiff::run(['study_id' => $s, 'upload_id' => $id] + $bad), 'non valid');
    }
    PythonServiceClient::$stub = fn() => throw new PythonServiceException('indica il codice EPSG');
    try {
        assert_throws(PythonServiceException::class, fn() => GeoTiff::run(['study_id' => $s, 'upload_id' => $id]), 'EPSG');
    } finally {
        PythonServiceClient::$stub = null;
    }
    assert_same([], Capture::forStudy($s));
    $r = gis_import(['study_id' => $s, 'upload_id' => $id]);
    assert_true($r['capture_id'] > 0);
    assert_throws(RuntimeException::class, fn() => GeoTiff::run(['study_id' => $s, 'upload_id' => $id]), 'ripeti il caricamento');
    $tmp = tempnam(sys_get_temp_dir(), 'gis');
    file_put_contents($tmp, "PK\x03\x04zip");
    assert_throws(InvalidArgumentException::class, fn() => TileImporter::appendChunk(null, 0, $tmp, 'geotiff'), 'TIFF');
    unlink($tmp);
});

test('GeoTIFF: in uscita vanno georeferenza esatta e provenienza, mai l\'area dello studio', function () {
    $s = cu_study();
    $id = cu_capture($s, ['bbox' => [10.0, 45.0, 10.01, 45.008], 'rotation' => 30, 'rotation_model' => 'metric', 'attribution' => 'Prova']);
    $c = Capture::find($id);
    $sent = null;
    PythonServiceClient::$stub = function (string $path, array $p) use (&$sent): array {
        assert_same('/geo/export', $path);
        $sent = $p;
        return ['relative_path' => 'processed/x.tif'];
    };
    try {
        assert_same('processed/x.tif', GeoTiff::export($c));
        $tags = (array) $sent['tags'];
        assert_same($c['relative_path'], $sent['relative_path']);
        [$lon, $lat] = Capture::fracToLonLat(Capture::resolveGeoRef($c), 0.3, 0.8);
        [$a, $b, $cc, $d, $e, $f] = $sent['affine'];
        assert_near($lon, $a + $b * 0.3 + $cc * 0.8, 1e-12);
        assert_near($lat, $d + $e * 0.3 + $f * 0.8, 1e-12);
        assert_same(hash_file('sha256', Config::storageRoot() . '/' . $c['relative_path']), $tags['SOURCE_SHA256']);
        assert_same('OrbitalEye', $tags['TIFFTAG_SOFTWARE']);
        Database::get()->prepare('UPDATE studies SET bbox_json = ? WHERE id = ?')->execute(['[12.0,41.0,12.5,41.5]', $s]);
        $plain = gis_plain($s);
        assert_throws(RuntimeException::class, fn() => GeoTiff::export($plain), 'coordinate proprie');
    } finally {
        PythonServiceClient::$stub = null;
    }
});

test('livelli GIS di una ripresa: posizioni, misure sul terreno e oggetti verificati', function () {
    $s = cu_study();
    // 0,01° × 0,008° a 45° N: circa 787 × 891 m.
    $id = cu_capture($s, ['bbox' => [10.0, 45.0, 10.01, 45.008]]);
    $c = Capture::find($id);
    $t = "capture{$id}_analyze";
    Annotation::create($s, $id, null, $t, 'rect', ['x' => 0.1, 'y' => 0.2, 'w' => 0.5, 'h' => 0.25], '#ff0000', 'Hangar <A>', "nota & \x07altro");
    Annotation::create($s, $id, null, $t, 'measure', ['x1' => 0, 'y1' => 0, 'x2' => 0, 'y2' => 1], '#00ff00', null, null);
    Annotation::create($s, $id, null, $t, 'polyline', ['points' => [[0, 0], [1, 1]]], 'storto', 'Strada', null);
    Annotation::create($s, $id, null, $t, 'polygon', ['points' => [[0, 0], [1, 1]]], '#ffffff', 'due punti', null);
    StudyZone::create($s, 'Piazzale', [[10.001, 45.001], [10.002, 45.001], [10.002, 45.002]]);
    $e = GisExport::forCapture($c);
    assert_same(['footprint', 'annotations', 'measures', 'zones'], array_keys($e['layers']));
    assert_same(null, $e['warning']);
    $doc = json_decode(GisExport::geoJson($e), true);
    assert_same('FeatureCollection', $doc['type']);
    $by = [];
    foreach ($doc['features'] as $f) {
        $by[$f['properties']['name']] = $f;
    }
    assert_true(!isset($by['due punti']), 'un poligono di due punti non esiste');
    $ring = $by['Hangar <A>']['geometry']['coordinates'][0];
    assert_same($ring[0], end($ring));
    assert_same(5, count($ring));
    $lons = array_column($ring, 0);
    $lats = array_column($ring, 1);
    assert_near(10.001, min($lons), 1e-8);
    assert_near(10.006, max($lons), 1e-8);
    assert_near(45.0064, max($lats), 1e-8);
    assert_near(45.0044, min($lats), 1e-8);
    // Antiorario, come chiede la RFC 7946.
    $sum = 0;
    for ($i = 0; $i < 4; $i++) {
        $sum += $ring[$i][0] * $ring[$i + 1][1] - $ring[$i + 1][0] * $ring[$i][1];
    }
    assert_true($sum > 0, 'anello antiorario');
    assert_near(787 * 0.5 * 890.6 * 0.25, $by['Hangar <A>']['properties']['area_m2'], 200);
    assert_near(890.6, $by['Misura #' . (int) Database::get()->query("SELECT id FROM annotations WHERE shape_type='measure' ORDER BY id DESC LIMIT 1")->fetchColumn()]['properties']['length_m'], 0.5);
    assert_same('LineString', $by['Strada']['geometry']['type']);
    assert_same('#00fff2', $by['Strada']['properties']['stroke']);
    assert_same('zones', $by['Piazzale']['properties']['layer']);

    $kml = GisExport::kml($e);
    assert_true(gis_well_formed($kml), 'KML ben formato');
    assert_same(4, substr_count($kml, '<Folder id='));
    assert_true(str_contains($kml, '<name>Hangar &lt;A&gt;</name>') && str_contains($kml, '<description>nota &amp; altro</description>'));
    preg_match_all('/<styleUrl>#(\w+)</', $kml, $used);
    preg_match_all('/<Style id="(\w+)"/', $kml, $defined);
    assert_same([], array_diff($used[1], $defined[1]), 'stili usati e non definiti');
    assert_same(count($defined[1]), count(array_unique($defined[1])));
});

test('livelli GIS: oggetti con tipo e verifica, posizioni esatte su una ripresa ruotata', function () {
    $c = vo_capture();
    $geo = ['rotation' => 40, 'rotation_model' => 'metric'] + json_decode($c['meta_json'], true);
    Database::get()->prepare('UPDATE captures SET meta_json = ? WHERE id = ?')->execute([json_encode($geo), $c['id']]);
    $c = Capture::find((int) $c['id']);
    vo_save($c, [vo_obj('plane', 100, 100, 30, 28)]);
    $e = GisExport::forCapture($c);
    $f = json_decode(GisExport::geoJson($e), true)['features'];
    $objects = array_values(array_filter($f, fn($x) => $x['properties']['layer'] === 'objects'));
    assert_same(1, count($objects));
    $p = $objects[0]['properties'];
    assert_same(['plane', false], [$p['class'], $p['verified']]);
    $o = VerifiedObjects::forCapture($c)['result']['objects'][0];
    [$lon, $lat] = Capture::fracToLonLat(Capture::resolveGeoRef($c), $o['polygon'][0][0], $o['polygon'][0][1]);
    $hit = array_filter($objects[0]['geometry']['coordinates'][0], fn($q) => abs($q[0] - $lon) < 2e-8 && abs($q[1] - $lat) < 2e-8);
    assert_true((bool) $hit, 'vertice dell\'oggetto nella posizione ruotata');
});

test('livelli GIS di un confronto: differenze in pixel di A, oggetti cambiati, avviso senza coordinate', function () {
    $s = cu_study();
    $a = Capture::find(cu_capture($s, ['bbox' => [10.0, 45.0, 10.01, 45.008]]));
    $b = Capture::find(cu_capture($s, ['bbox' => [10.0, 45.0, 10.01, 45.008]], 'esri', 2));
    $cmp = ['id' => 5, 'title' => null, 'study_id' => $s, 'capture_a_id' => $a['id'], 'capture_b_id' => $b['id'],
        'regions_json' => json_encode([['x' => (int) $a['width'] / 2, 'y' => 0, 'w' => (int) $a['width'] / 2, 'h' => (int) $a['height'], 'area' => 9, 'area_m2' => 12.5]]),
        'objects_json' => json_encode(['objects' => [
            ['status' => 'appeared', 'class' => 'plane', 'label' => 'aereo', 'center' => [0.5, 0.5], 'polygon' => [[0.4, 0.4], [0.6, 0.4], [0.6, 0.6], [0.4, 0.6]], 'size_m' => [30, 28], 'type' => 'F-16', 'verified' => true, 'confidence' => 0.9],
            ['status' => 'unchanged', 'class' => 'ship', 'label' => 'nave', 'center' => [0.25, 0.5], 'polygon' => [], 'size_m' => null, 'type' => null, 'verified' => false, 'confidence' => 0.5]]])];
    $doc = json_decode(GisExport::geoJson(GisExport::forComparison($cmp)), true);
    $layers = array_count_values(array_map(fn($f) => $f['properties']['layer'], $doc['features']));
    assert_same(['footprint' => 2, 'changes' => 1, 'object_changes' => 2], $layers);
    $change = $doc['features'][2];
    assert_near(10.005, min(array_column($change['geometry']['coordinates'][0], 0)), 1e-8);
    assert_near(12.5, $change['properties']['area_m2'], 1e-9);
    assert_same('Aereo comparso', $doc['features'][3]['properties']['name']);
    assert_same('F-16 (confermato)', $doc['features'][3]['properties']['type']);
    assert_same('Point', $doc['features'][4]['geometry']['type']);
    assert_near(10.0025, $doc['features'][4]['geometry']['coordinates'][0], 1e-8);

    // Ripresa caricata a mano: area dello studio con avviso; mai per una copia.
    $plain = gis_plain($s);
    assert_same(null, GisExport::forCapture($plain));
    Database::get()->prepare('UPDATE studies SET bbox_json = ? WHERE id = ?')->execute(['[12.0,41.0,12.5,41.5]', $s]);
    $e = GisExport::forCapture($plain);
    assert_true(str_contains($e['warning'], 'approssimate'));
    assert_same($e['warning'], json_decode(GisExport::geoJson($e), true)['properties']['avviso']);
    $copy = gis_plain($s, ['source_capture_id' => (int) $plain['id'], 'crop' => ['x' => 0]]);
    assert_same(null, GisExport::forCapture($copy));
});
