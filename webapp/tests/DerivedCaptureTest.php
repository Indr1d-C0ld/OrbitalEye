<?php
// Copie e ritagli: area, scala, data e provenienza dell'immagine che
// contengono davvero. Il servizio Esri è simulato.

/** Servizio di metadati finto: per ogni versione, le acquisizioni (data => quota di ovest). */
function fake_esri(array $byService, array &$calls): Closure
{
    return function (string $url) use ($byService, &$calls): array {
        $calls[] = $url;
        foreach ($byService as $prefix => $answer) {
            if (!str_starts_with($url, $prefix)) {
                continue;
            }
            if (str_ends_with($url, '?f=json')) {
                return ['copyrightText' => 'Source: Esri', 'layers' => [
                    ['id' => 1, 'name' => '30cm Resolution Metadata', 'minScale' => 4000, 'maxScale' => 0],
                    ['id' => 2, 'name' => '15m Resolution Metadata', 'minScale' => 0, 'maxScale' => 4000],
                ]];
            }
            $layer = str_contains($url, '/1/query') ? 1 : 2;
            $a = $answer[$layer] ?? [];
            if ($a === 'error') {
                return ['error' => ['message' => 'Layer not found']];
            }
            return ['features' => array_map(fn($d) => [
                'attributes' => ['SRC_DATE' => $d, 'SRC_DESC' => 'WV03', 'SRC_RES' => $layer === 1 ? 0.31 : 15],
                'geometry' => ['rings' => [[[-180, -90], [-180, 90], [180, 90], [180, -90], [-180, -90]]]],
            ], $a)];
        }
        throw new EsriImageryMetadataException("indirizzo inatteso: $url");
    };
}

function dc_source(array $meta = [], ?string $date = '2024-02-07', string $source = 'esri'): array
{
    $id = CaptureStore::create(Study::create('Derivate', null, null, null), 'Sorgente', $source, $date, 'raw/nessuna.jpg', 1000, 1000,
        $meta + ['bbox' => [14.0, 37.0, 14.01, 37.01]]);
    return Capture::find($id);
}

function dc_mosaic(): array
{
    $acq = fn($d, $c) => ['date' => $d, 'sensor' => 'WV03', 'sensor_name' => 'WorldView-3', 'resolution_m' => 0.31, 'provider' => 'Vantor', 'product' => 'Vivid', 'coverage' => $c];
    return ['acquisitions' => [$acq('2024-02-07', 0.7), $acq('2022-05-01', 0.3)], 'dominant_date' => '2024-02-07', 'date_min' => '2022-05-01', 'date_max' => '2024-02-07', 'attribution' => 'Source: Esri'];
}

test('ritaglio: un rettangolo fuori dal bordo è un errore, non una copia intera', function () {
    $p = fn($x, $y, $w, $h) => ['crop_x' => (string) $x, 'crop_y' => (string) $y, 'crop_w' => (string) $w, 'crop_h' => (string) $h];
    assert_same(null, DerivedCapture::crop(['label' => 'copia']));
    assert_same(['x' => 0.1, 'y' => 0.2, 'w' => 0.3, 'h' => 0.4], DerivedCapture::crop($p(0.1, 0.2, 0.3, 0.4)));
    assert_true(DerivedCapture::crop($p(0.5, 0.5, 0.5003, 0.5)) !== null, 'arrotondamento del browser');
    foreach ([$p(0.8, 0.1, 0.4, 0.2), $p(-0.2, 0, 0.5, 0.5), $p(0, 0, 0, 0.5), $p('nan', 0, 0.5, 0.5), ['crop_x' => '0.1']] as $bad) {
        assert_throws(InvalidArgumentException::class, fn() => DerivedCapture::crop($bad), 'ritaglio');
    }
});

test('ritaglio di una versione storica: data di quella versione, non del mosaico di oggi', function () {
    AppSettings::set('_esri_wayback_catalog', '');
    $calls = [];
    EsriImageryMetadata::$http = fake_esri([
        'https://wb/2024' => [1 => ['20240207']],
        EsriImageryMetadata::SERVICE => [1 => ['20260309']],
    ], $calls);
    $key = (new ReflectionClassConstant(EsriWayback::class, 'CATALOG_CACHE_KEY'))->getValue();
    AppSettings::set($key, json_encode(['fetched_at' => time(), 'releases' => [
        ['release' => 111, 'date' => '2024-03-07', 'metadata_url' => 'https://wb/2024'],
    ]]));
    try {
        $src = dc_source(['wayback' => ['release' => 111], 'fetched_at' => '2026-10-14T10:00:00+02:00', 'esri_imagery' => dc_mosaic()]);
        $crop = ['x' => 0.1, 'y' => 0.1, 'w' => 0.2, 'h' => 0.2];
        [$meta, $date] = DerivedCapture::describe($src, $crop, 200, 200, null);
        assert_same('2024-02-07', $date);
        assert_same('2024-02-07', $meta['esri_imagery']['dominant_date']);
        assert_true(!array_filter($calls, fn($u) => str_starts_with($u, EsriImageryMetadata::SERVICE)), 'interrogato il servizio corrente');
        assert_near(14.001, $meta['bbox'][0], 1e-9);
        // Una data scritta a mano non si sovrascrive.
        assert_same('2023-01-01', DerivedCapture::describe($src, $crop, 200, 200, '2023-01-01')[1]);
        // Ritaglio di un ritaglio salvato: si risale comunque alla versione.
        $child = Capture::find(CaptureStore::create((int) $src['study_id'], 'r', 'upload', $date, 'raw/r.png', 200, 200, $meta));
        assert_same('2024-02-07', ArchivedImagery::forCapture($child)['dominant_date'], 'anche per refresh_esri_metadata.php');
    } finally {
        EsriImageryMetadata::$http = null;
    }
});

test('ritaglio di una ripresa con una sola acquisizione: nessuna richiesta a Esri', function () {
    EsriImageryMetadata::$http = function () { throw new RuntimeException('rete non attesa'); };
    try {
        $one = dc_mosaic();
        $one['acquisitions'] = [['coverage' => 1.0] + $one['acquisitions'][0]];
        [$meta, $date] = DerivedCapture::describe(dc_source(['esri_imagery' => $one]), ['x' => 0, 'y' => 0, 'w' => 0.5, 'h' => 0.5], 500, 500, null);
        assert_same('2024-02-07', $date);
        assert_true(!isset($meta['esri_imagery']));
    } finally {
        EsriImageryMetadata::$http = null;
    }
});

test('metadati Esri: un livello in errore non si sostituisce con uno più grossolano', function () {
    $calls = [];
    $svc = 'https://svc/MapServer';
    try {
        EsriImageryMetadata::$http = fake_esri([$svc => [1 => 'error', 2 => ['20100101']]], $calls);
        assert_throws(EsriImageryMetadataException::class, fn() => EsriImageryMetadata::query([14.0, 37.0, 14.001, 37.001], 0.3, $svc), 'Layer not found');
        // Livello senza immagini native, ma leggibile: lì sì che si risale.
        $svc2 = 'https://svc2/MapServer';
        EsriImageryMetadata::$http = fake_esri([$svc2 => [1 => [], 2 => ['20100101']]], $calls);
        assert_same('2010-01-01', EsriImageryMetadata::query([14.0, 37.0, 14.001, 37.001], 0.3, $svc2)['dominant_date']);
    } finally {
        EsriImageryMetadata::$http = null;
    }
});

test('eliminata la sorgente, la copia conserva provenienza, data, risoluzione e scala', function () {
    $src = dc_source(['esri_imagery' => dc_mosaic(), 'fetched_at' => '2026-10-14T10:00:00+02:00', 'nir_relative_path' => 'raw/n.png']);
    [$meta, $date] = DerivedCapture::describe($src, null, 1000, 1000, null);
    $copy = CaptureStore::create((int) $src['study_id'], 'copia', 'upload', $date, 'raw/copia.png', 1000, 1000, $meta);
    // Una copia vecchia, senza area propria, che la prende dalla sorgente.
    $old = CaptureStore::create((int) $src['study_id'], 'vecchia copia', 'processed', null, 'processed/v.png', 1000, 1000, ['source_capture_id' => (int) $src['id'], 'steps' => [['type' => 'clahe']]]);
    $before = ImageryAttribution::forCapture(Capture::find($copy));
    CaptureStore::delete((int) $src['id']);
    foreach ([$copy, $old] as $id) {
        $c = Capture::find($id);
        assert_same($before['strip'], ImageryAttribution::forCapture($c)['strip'], 'attribuzione persa con la sorgente');
        assert_true(ImageryAttribution::forCapture($c)['is_esri']);
        assert_same(0.31, Capture::sensorResolution($c));
        assert_same([14.0, 37.0, 14.01, 37.01], Capture::resolveGeoRef($c)['bbox']);
        assert_same(null, Capture::cloudPath($c), 'il file delle nuvole è stato eliminato');
    }
    // Anche a due passaggi di distanza.
    $grand = CaptureStore::create((int) $src['study_id'], 'copia della copia', 'upload', null, 'raw/cc.png', 1000, 1000, ['source_capture_id' => $copy]);
    CaptureStore::delete($copy);
    assert_same($before['strip'], ImageryAttribution::forCapture(Capture::find($grand))['strip']);
});

test('immagine caricata a mano: nessuna scala inventata dall\'area dello studio', function () {
    $study = Study::create('Scala', null, [14.0, 37.0, 14.1, 37.1], null);
    $up = Capture::find(CaptureStore::create($study, 'foto', 'upload', null, 'raw/f.jpg', 1000, 1000, []));
    assert_same(null, Detection::resolveMpp($up));
    assert_same(null, Detection::resolution($up));
    // Una ripresa scaricata prima che l'area fosse nei metadati la usa ancora.
    $old = Capture::find(CaptureStore::create($study, 'vecchia', 'esri', null, 'raw/o.jpg', 1000, 1000, []));
    assert_true(Detection::resolveMpp($old) !== null);
});

test('metadati Esri: si scrive solo il campo suo, senza cancellare le modifiche fatte nel frattempo', function () {
    $study = test_study();
    $id = CaptureStore::create($study, 'Esri World Imagery — scaricata il 01/02/2026', 'esri', '2026-02-01', 'raw/esri-campo.png', 100, 100,
        ['mpp_x' => 0.123456789012345, 'esri_imagery_error' => 'servizio fermo']);
    $read = Capture::find($id);
    // Mentre il servizio risponde, un altro processo aggiunge un campo e l'analista cambia l'etichetta.
    Database::get()->prepare("UPDATE captures SET label = 'Molo nord', meta_json = json_set(meta_json, '$.altro', 'tenuto') WHERE id = :id")->execute([':id' => $id]);
    assert_true(Capture::saveEsriImagery($read, ['dominant_date' => '2025-06-03', 'layer' => 'Città'], 'Esri World Imagery — immagine del 03/06/2025'));
    $now = Capture::find($id);
    assert_same('Molo nord', $now['label']);
    assert_same('2025-06-03', $now['capture_date']);
    assert_same(['mpp_x' => 0.123456789012345, 'altro' => 'tenuto', 'esri_imagery' => ['dominant_date' => '2025-06-03', 'layer' => 'Città']], json_decode($now['meta_json'], true));
    // Senza modifiche nel frattempo l'etichetta segue la data.
    Capture::saveEsriImagery($now, ['dominant_date' => '2025-06-03'], 'nuova');
    assert_same('nuova', Capture::find($id)['label']);
    CaptureStore::delete($id);
    assert_true(!Capture::saveEsriImagery($now, ['dominant_date' => '2025-06-03'], 'nuova'), 'ripresa eliminata nel frattempo');
});

test('eliminare l\'originale non tocca gli altri metadati delle copie, né quelle di altre riprese', function () {
    $study = test_study();
    $make = fn(string $name, ?array $meta) => CaptureStore::create($study, $name, 'processed', '2026-02-01', "processed/$name.png", 10, 10, $meta);
    $source = $make('originale', ['mpp_x' => 0.5, 'original' => 'raw/x.tif']);
    $copy = $make('copia', ['source_capture_id' => $source, 'steps' => ['clahe']]);
    $text = $make('copia-testo', ['source_capture_id' => (string) $source, 'deleted_source' => ['label' => 'la prima']]);
    $other = $make('altra', ['source_capture_id' => $source + 100000]);
    $none = $make('senza', null);
    CaptureStore::delete($source);
    $meta = fn(int $id) => json_decode((string) Capture::find($id)['meta_json'], true);
    assert_same(['clahe'], $meta($copy)['steps']);
    assert_same(['label' => 'originale', 'source' => 'processed', 'capture_date' => '2026-02-01', 'width' => 10, 'height' => 10, 'meta' => ['mpp_x' => 0.5]], $meta($copy)['deleted_source']);
    assert_same(['label' => 'la prima'], $meta($text)['deleted_source']);
    assert_same(['source_capture_id' => $source + 100000], $meta($other));
    assert_same(null, $meta($none));
    foreach ([$copy, $text, $other, $none] as $id) {
        CaptureStore::delete($id);
    }
});
