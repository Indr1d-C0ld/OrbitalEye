<?php
// Geometria delle riprese: coordinate ↔ pixel, scala, ritagli, punti per
// l'allineamento geografico.

test('fracToLonLat e lonLatToFrac sono l\'una l\'inversa dell\'altra (anche ruotate)', function () {
    foreach ([0, 20, -73.5, 180] as $rot) {
        foreach (['metric', null] as $model) {
            $g = ['bbox' => [14.90, 37.40, 14.92, 37.41], 'rotation' => $rot, 'rotation_model' => $model];
            foreach ([[0, 0], [0.3, 0.7], [1, 1], [1.2, -0.1]] as [$fx, $fy]) {
                [$lon, $lat] = Geo::fracToLonLat($g, $fx, $fy);
                [$x, $y] = Geo::lonLatToFrac($g, $lon, $lat);
                assert_near($fx, $x, 1e-9, "rot $rot x");
                assert_near($fy, $y, 1e-9, "rot $rot y");
            }
        }
    }
});

test('resolveMpp ricava metri/pixel dalla bbox per asse', function () {
    // 0,01° di latitudine ≈ 1112 m; di longitudine a 45° ≈ 786 m.
    $mpp = Capture::resolveMpp(['meta_json' => json_encode(['bbox' => [10.0, 44.995, 10.01, 45.005]]), 'width' => 1000, 'height' => 1000]);
    assert_near(0.786, $mpp['mpp_x'], 0.005);
    assert_near(1.112, $mpp['mpp_y'], 0.005);
});

test('punti per l\'allineamento geografico: B spostata di metà area', function () {
    $a = ['id' => 1, 'width' => 1000, 'height' => 1000, 'meta_json' => json_encode(['bbox' => [10.0, 45.0, 10.01, 45.01]])];
    $b = ['id' => 2, 'width' => 500, 'height' => 500, 'meta_json' => json_encode(['bbox' => [10.005, 45.0, 10.015, 45.01]])];
    $pts = ComparisonRunner::geoControlPoints($a, $b);
    assert_true($pts !== null && count($pts) >= 4, 'servono almeno 4 punti');
    foreach ($pts as $p) {
        // Stesso punto: x di B = (x di A − metà larghezza) in pixel di B.
        assert_near(($p['ax'] / 1000 - 0.5) * 500, $p['bx'], 1e-6);
        assert_near($p['ay'] / 1000 * 500, $p['by'], 1e-6);
    }
});

test('nessun allineamento geografico per riprese senza coordinate o disgiunte', function () {
    $a = ['id' => 1, 'width' => 100, 'height' => 100, 'meta_json' => json_encode(['bbox' => [10.0, 45.0, 10.01, 45.01]])];
    $noGeo = ['id' => 2, 'width' => 100, 'height' => 100, 'meta_json' => '{}'];
    $far = ['id' => 3, 'width' => 100, 'height' => 100, 'meta_json' => json_encode(['bbox' => [11.0, 45.0, 11.01, 45.01]])];
    assert_same(null, ComparisonRunner::geoControlPoints($a, $noGeo));
    assert_same(null, ComparisonRunner::geoControlPoints($a, $far));
});

test('nessun allineamento geografico se i punti in comune sono tutti su una riga', function () {
    $a = ['id' => 1, 'width' => 100, 'height' => 100, 'meta_json' => json_encode(['bbox' => [10.0, 45.0, 10.01, 45.01]])];
    // B copre solo una striscia orizzontale al centro di A (la riga a metà altezza).
    $strip = ['id' => 2, 'width' => 100, 'height' => 10, 'meta_json' => json_encode(['bbox' => [9.99, 45.0045, 10.02, 45.0055]])];
    assert_same(null, ComparisonRunner::geoControlPoints($a, $strip));
});

test('dimensioni proporzionate al terreno: pixel quadrati in metri', function () {
    // Quadrato in gradi a 45°: ≈ 787 × 1113 m.
    [$w, $h] = ImageGrid::size([10.0, 44.995, 10.01, 45.005]);
    assert_same(1024, $w, 'il lato corto ha i pixel di sempre');
    assert_near(1024 / cos(deg2rad(45)), $h, 1);
    // Alla scala nativa: 0,5 m per pixel su entrambi gli assi.
    $bbox = [10.0, 45.0, 10.01, 45.01];
    [$w, $h] = ImageGrid::sizeForResolution($bbox, 0.5);
    $mpp = Capture::resolveMpp(['meta_json' => json_encode(['bbox' => $bbox]), 'width' => $w, 'height' => $h]);
    assert_near(0.5, $mpp['mpp_x'], 0.003);
    assert_near(0.5, $mpp['mpp_y'], 0.003);
    // Col limite si riducono entrambi i lati.
    [$w, $h] = ImageGrid::sizeForResolution([10.0, 45.0, 10.04, 45.01], 0.5);
    assert_same(2500, $w, 'limite di 2500 pixel per lato');
    assert_near(4 * cos(deg2rad(45.005)), $w / $h, 0.01, 'proporzioni a terra conservate anche col limite');
});

test('area ruotata: la densità richiesta è quella del rettangolo, uguale sui due assi', function () {
    $rect = [24.95, 60.31, 24.97, 60.32];
    [$bw, $bh] = ImageGrid::size($rect, 800);
    $fetch = ImageRotateCrop::enclosingBbox($rect, 30);
    [$w, $h] = ImageRotateCrop::scaledFetchSize($rect, $fetch, $bw, $bh);
    [$rm, ] = ImageGrid::ground($rect);
    [$fw, $fh] = ImageGrid::ground($fetch);
    assert_near($bw / $rm, $w / $fw, 0.005);
    assert_near($w / $fw, $h / $fh, 0.005);
});

test('ripresa stirata: proporzioni corrette solo nel mostrarla', function () {
    $c = fn(array $meta, int $w = 1024, int $h = 1024) => ['id' => 1, 'width' => $w, 'height' => $h, 'meta_json' => json_encode($meta)];
    // Vecchia ripresa quadrata in gradi, a 37°: 1024×1024.
    $old = $c(['bbox' => [14.0, 36.995, 14.01, 37.005]]);
    assert_near(cos(deg2rad(37)), Capture::pixelAspect($old), 0.001);
    assert_near(cos(deg2rad(37)), Capture::displayRatio($old), 0.001);
    assert_true(str_contains(Capture::displayStyle($old), 'aspect-ratio:0.79'));
    // Stessa area con le dimensioni di ImageGrid: niente da correggere.
    [$w, $h] = ImageGrid::size([14.0, 36.995, 14.01, 37.005]);
    assert_same(null, Capture::pixelAspect($c(['bbox' => [14.0, 36.995, 14.01, 37.005]], $w, $h)));
    // Ruotata nello spazio dei gradi: uno stiramento lungo gli assi non basta.
    assert_same('', Capture::displayStyle($c(['bbox' => [14.0, 36.995, 14.01, 37.005], 'rotation' => 30])));
    // Senza scala nota non si tocca.
    assert_same('', Capture::displayStyle($c([])));
    assert_same('', Capture::displayStyle(null));
});

test('risoluzione reale: conta il sensore, non i soli metri per pixel', function () {
    $study = Study::create('Risoluzione', null, null, null);
    $bbox = [10.0, 45.0, 10.002, 45.002];
    $esri15 = ['bbox' => $bbox, 'esri_imagery' => ['acquisitions' => [['resolution_m' => 15.0]]]];
    $id = CaptureStore::create($study, 'Esri 15 m', 'esri', null, 'raw/x.jpg', 400, 566, $esri15);
    $c = Capture::find($id);
    assert_near(0.39, Capture::resolveMpp($c)['mpp_x'], 0.01, 'pixel fitti');
    assert_same(15.0, Capture::effectiveResolution($c));
    assert_same(15.0, Detection::resolution($c), 'niente rilevamento su un ingrandimento');
    assert_same('ssim', ComparisonRunner::resolveDiffMethod('auto', Capture::resolveMpp($c), 15.0));
    assert_same('robust', ComparisonRunner::resolveDiffMethod('auto', Capture::resolveMpp($c), 0.5));
    // La copia salvata eredita la risoluzione della sorgente.
    $copy = Capture::find(CaptureStore::create($study, 'Copia', 'upload', null, 'raw/y.png', 400, 566, ['source_capture_id' => $id, 'bbox' => $bbox]));
    assert_same(15.0, Capture::effectiveResolution($copy));
    // Sensore più fine del pixel: conta il pixel.
    $far = Capture::find(CaptureStore::create($study, 'Larga', 'esri', null, 'raw/z.jpg', 100, 141, ['bbox' => [10.0, 45.0, 10.02, 45.02], 'esri_imagery' => ['acquisitions' => [['resolution_m' => 0.5]]]]));
    assert_near(15.7, Capture::effectiveResolution($far), 0.2);
});

test('confronto: risoluzioni e nuvole delle due riprese arrivano al servizio di analisi', function () {
    $study = Study::create('Nuvole', null, null, null);
    $meta = ['bbox' => [10.0, 45.0, 10.1, 45.1], 'nir_relative_path' => 'raw/a_nir.png'];
    $a = Capture::find($aId = CaptureStore::create($study, 'S2', 'sentinelhub', '2026-06-01', 'raw/a.png', 1024, 1448, $meta));
    $copy = Capture::find(CaptureStore::create($study, 'S2 migliorata', 'processed', null, 'processed/a.png', 1024, 1448, ['source_capture_id' => $aId, 'bbox' => $meta['bbox']]));
    $crop = Capture::find(CaptureStore::create($study, 'S2 ritaglio', 'upload', null, 'raw/c.png', 300, 300, ['source_capture_id' => $aId, 'crop' => ['x' => 0, 'y' => 0, 'w' => 0.3, 'h' => 0.2]]));
    $ctx = ComparisonRunner::pairContext($a, $copy);
    assert_same(10.0, $ctx['res_a_m']);
    assert_same(['raw/a_nir.png', 'raw/a_nir.png'], [$ctx['cloud_a_path'], $ctx['cloud_b_path']], 'la copia a immagine intera usa le nuvole della sorgente');
    assert_same(null, ComparisonRunner::pairContext($a, $crop)['cloud_b_path'], 'il ritaglio ha un\'altra griglia');
    assert_same(null, ComparisonRunner::pairContext($a, $copy, false)['cloud_a_path'], 'esclusione disattivata');
    assert_true(Capture::isSentinel2($crop));
});

test('geoMetaForDerived: il ritaglio di una ripresa ruotata ne conserva la rotazione', function () {
    $src = ['id' => 1, 'width' => 1000, 'height' => 1000, 'meta_json' => json_encode(['bbox' => [10.0, 45.0, 10.02, 45.02], 'rotation' => 30, 'rotation_model' => 'metric'])];
    $m = Capture::geoMetaForDerived($src, ['x' => 0.25, 'y' => 0.25, 'w' => 0.5, 'h' => 0.5]);
    assert_same(30.0, (float) $m['rotation']);
    assert_near(0.01, $m['bbox'][2] - $m['bbox'][0], 1e-9, 'larghezza in gradi');
    // Il centro del ritaglio è il centro della sorgente.
    assert_near(10.01, ($m['bbox'][0] + $m['bbox'][2]) / 2, 1e-9);
});

test('affine: gli stessi punti di fracToLonLat, in tutti i modelli di rotazione', function () {
    foreach ([[0, null], [33, 'metric'], [-120, 'metric'], [25, null]] as [$rot, $model]) {
        $g = ['bbox' => [14.90, 37.40, 14.92, 37.41], 'rotation' => $rot, 'rotation_model' => $model];
        [$a, $b, $c, $d, $e, $f] = Geo::affine($g);
        foreach ([[0.2, 0.9], [1, 1], [0.5, 0.5]] as [$x, $y]) {
            [$lon, $lat] = Geo::fracToLonLat($g, $x, $y);
            assert_near($lon, $a + $b * $x + $c * $y, 1e-10, "rot $rot lon");
            assert_near($lat, $d + $e * $x + $f * $y, 1e-10, "rot $rot lat");
        }
    }
    assert_same(null, Geo::affine(null));
});
