<?php
// Contratto con il servizio di analisi (EngineContract): il controllo stesso, e
// le richieste che nessun'altra prova manda. Che ogni corpo sia accettato lo
// verifica run.php a ogni richiesta; qui si prova il resto. Usa cs_stub
// (CrossSourcesTest), cu_study e cu_png (CustodyTest), sr_study (SeriesTest).

test('contratto: campo sconosciuto, mancante, di tipo sbagliato o fuori dai limiti', function () {
    $schema = EngineContract::contract()['requests'];
    $wrong = fn(string $path, array $body) => EngineContract::differences(json_decode(json_encode($body)), $schema[$path], 'x');
    $esri = ['bbox' => [16.0, 41.0, 16.1, 41.1], 'width' => 512, 'height' => 512];
    assert_same([], $wrong('/fetch/esri', $esri));
    assert_same(['x.larghezza: il servizio non ha questo campo'], $wrong('/fetch/esri', $esri + ['larghezza' => 3]));
    assert_same(['x.bbox: manca'], $wrong('/fetch/esri', ['width' => 512]));
    assert_same(['x.bbox: 2 elementi, ne servono da 4 a 4'], $wrong('/fetch/esri', ['bbox' => [1, 2]]));
    assert_same(['x.width: atteso integer, trovato "512"'], $wrong('/fetch/esri', ['width' => '512'] + $esri));
    assert_same(1, count($wrong('/fetch/wayback', $esri + ['release' => 0])));
    assert_same([], $wrong('/fetch/tiles', ['template' => 'https://x/{z}', 'bbox' => $esri['bbox'], 'zoom' => null]), 'null dove si può');
    assert_same(1, count($wrong('/fetch/tiles', ['template' => 'https://x/{z}', 'bbox' => $esri['bbox'], 'time' => '3 marzo'])));
    $compare = ['capture_a_path' => 'a', 'capture_b_path' => 'b'];
    assert_same(['x.diff_method: "auto" non è fra ssim, absdiff, robust'], $wrong('/analysis/compare', $compare + ['diff_method' => 'auto']));
    // Un filtro senza parametri scritto [] diventa una lista, che il servizio rifiuta.
    assert_same(['x.enhance_a[0].params: atteso object, trovato []'], $wrong('/analysis/compare', $compare + ['enhance_a' => [['filter' => 'clahe', 'params' => []]]]));
    assert_same(['x.enhance_a[0].params.grid: il filtro clahe non ha questo parametro'], $wrong('/analysis/compare', $compare + ['enhance_a' => [['filter' => 'clahe', 'params' => ['grid' => 8]]]]));
});

test('contratto: una risposta finta può essere incompleta, non inventata', function () {
    $schema = EngineContract::contract()['answers'];
    assert_same(array_keys(EngineContract::contract()['requests']), array_keys($schema));
    $wrong = fn(string $path, array $answer) => EngineContract::differences(json_decode(json_encode($answer)), $schema[$path], 'x', true);
    assert_same([], $wrong('/analysis/enhance', ['relative_path' => 'processed/a.png']));
    assert_same(['x.percorso: il servizio non ha questo campo'], $wrong('/analysis/enhance', ['percorso' => 'processed/a.png']));
    assert_same(['x.passes[0].aoi_cloud: atteso number, trovato "3%"'], $wrong('/fetch/catalog/sentinel2', ['passes' => [['aoi_cloud' => '3%']]]));
    assert_same([], $wrong('/fetch/catalog/sentinel2', ['passes' => [['aoi_cloud' => null]]]));
    assert_same([], $wrong('/analysis/compare', ['stats' => [], 'regions' => []]), 'un oggetto vuoto in PHP');
    assert_same(1, count($wrong('/analysis/compare', ['stats' => ['indices' => ['water' => ['appeared' => 0.2]]]])));
    $found = EngineContract::$found;
    try {
        cs_stub(fn() => ['percorso' => 'x'], fn() => (new PythonServiceClient())->post('/fetch/usage', []));
        assert_same(['risposta di /fetch/usage.percorso: il servizio non ha questo campo'], EngineContract::$found);
    } finally {
        EngineContract::$found = $found;
    }
});

/** Due riprese georiferite dello stesso studio, con file veri. */
function ec_pair(array $meta = []): array
{
    $s = cu_study();
    return [$s, ...array_map(fn(int $seed) => Capture::find(cu_capture($s, $meta, 'esri', $seed)), [1, 2])];
}

test('confronto dalla pagina: tutti i filtri e i punti a mano, e il resoconto salvato con il metodo chiesto', function () {
    [$s, $a, $b] = ec_pair();
    ManualControlPoints::save((int) $a['id'], (int) $b['id'], ManualControlPoints::clean([
        ['ax' => 1, 'ay' => 2, 'bx' => '3', 'by' => 4, 'nota' => 'del browser'], ['ax' => 30, 'ay' => 2, 'bx' => 31, 'by' => 4], ['ax' => 1, 'ay' => 25, 'bx' => 3, 'by' => 26],
    ]));
    $sent = null;
    $result = cs_stub(function (string $path, array $p) use (&$sent): array {
        $sent = $p;
        return ['stats' => ['changed_ratio' => 0.1], 'regions' => [], 'paths' => ['overlay' => 'results/x/overlay.png'], 'registration' => ['method' => 'manual']];
    }, fn() => ComparisonRunner::run(['study_id' => $s, 'capture_a_id' => $a['id'], 'capture_b_id' => $b['id'], 'align' => true, 'align_mode' => 'manual', 'diff_method' => 'auto',
        'enhance' => array_fill_keys(['white_balance', 'denoise', 'clahe', 'hist_eq', 'gamma_enabled', 'sharpen', 'desaturate'], true)]));
    assert_same(7, count($sent['enhance_a']));
    assert_same(['ax' => 1, 'ay' => 2, 'bx' => 3, 'by' => 4], $sent['control_points'][0]);
    assert_true(!isset($sent['diff_method_requested']), 'serve al resoconto, non al servizio');
    assert_same('auto', $result['params']['diff_method_requested']);
    assert_same('auto', json_decode(Comparison::find($result['comparison_id'])['params_json'], true)['diff_method_requested']);
});

test('punti di controllo: anteprima, e un punto incompleto è un errore', function () {
    [, $a, $b] = ec_pair();
    $points = ManualControlPoints::clean(array_fill(0, 3, ['ax' => 1, 'ay' => 2, 'bx' => 3, 'by' => 4]));
    assert_same('blend.jpg', cs_stub(fn() => ['method' => 'manual', 'paths' => ['aligned_b' => 'b.jpg', 'blend' => 'blend.jpg']],
        fn() => ManualControlPoints::preview($a, $b, $points))['paths']['blend']);
    assert_throws(InvalidArgumentException::class, fn() => ManualControlPoints::clean([['ax' => 1, 'ay' => 2]]), 'punto');
    assert_throws(InvalidArgumentException::class, fn() => ManualControlPoints::clean(null), 'mancanti');
});

test('filtri: anteprima e copia salvata, che eredita area, rotazione, scala e data', function () {
    $s = cu_study();
    $source = Capture::find(cu_capture($s, ['rotation' => 12.5, 'rotation_model' => Geo::ROTATION_MODEL]));
    $steps = EnhancementSteps::fromList([['filter' => 'white_balance', 'params' => []], ['filter' => 'gamma', 'params' => ['gamma' => 1.4], 'altro' => 1]]);
    assert_same('[{"filter":"white_balance","params":{}},{"filter":"gamma","params":{"gamma":1.4}}]', json_encode($steps));
    $path = cs_stub(function (): array {
        file_put_contents(Config::storageRoot() . '/processed/ec.png', cu_png(80, 60));
        return ['id' => 'ec', 'relative_path' => 'processed/ec.png'];
    }, fn() => Enhancement::apply($source, $steps));
    $copy = Capture::find(Enhancement::save($source, $path, $steps, ''));
    $meta = json_decode($copy['meta_json'], true);
    assert_same(['Enhanced: Ripresa di prova', 'processed', '2026-03-01', 80, 60], [$copy['label'], $copy['source'], $copy['capture_date'], (int) $copy['width'], (int) $copy['height']]);
    assert_same([(int) $source['id'], 12.5, 'gamma'], [$meta['source_capture_id'], $meta['rotation'], $meta['steps'][1]['filter']]);
    assert_same(Capture::resolveGeoRef($source), Capture::resolveGeoRef($copy));
    assert_same(Capture::resolveMpp($source), Capture::resolveMpp($copy));
    assert_throws(InvalidArgumentException::class, fn() => EnhancementSteps::fromList([]), 'Nessun filtro');
    assert_throws(InvalidArgumentException::class, fn() => EnhancementSteps::fromList(['clahe']), 'non valido');
});

test('indici: la richiesta porta la banda giusta, e i fuochi hanno coordinate e superficie', function () {
    $s = cu_study();
    $c = Capture::find(CaptureStore::create($s, 'S2', 'sentinelhub', '2026-08-01', 'raw/ec.png', 100, 100,
        ['bbox' => [14.0, 37.0, 14.01, 37.01], 'nir_relative_path' => 'raw/ec_nir.png', 'nir_gain' => 1.2, 'swir_relative_path' => 'raw/ec_swir.png']));
    foreach (array_keys(SpectralView::MODES) as $mode) {
        $view = cs_stub(fn(string $path, array $p) => ['relative_path' => 'processed/v.png']
            + ($p['mode'] === 'fire' ? ['fire' => ['pixels' => 4, 'area_m2' => 400, 'total_groups' => 1, 'groups' => [['fx' => 0.5, 'fy' => 0.5, 'pixels' => 4]]]] : []),
            fn() => SpectralView::compute($c, $mode));
        assert_same('processed/v.png', $view['relative_path']);
    }
    assert_same([14.005, 37.005], [$view['fire']['groups'][0]['lon'], $view['fire']['groups'][0]['lat']]);
    assert_true($view['fire']['groups'][0]['area_m2'] > 0);
    $esri = Capture::find(cu_capture($s));
    assert_throws(InvalidArgumentException::class, fn() => SpectralView::compute($esri, 'fire'), 'onde corte');
    assert_throws(InvalidArgumentException::class, fn() => SpectralView::compute($esri, 'ndvi'), 'NIR');
});

/** Fonti di immagini finte: catalogo, radar, versione storica di Esri. */
function ec_source(array &$paths): callable
{
    return function (string $path, array $p) use (&$paths): array {
        $paths[] = $path;
        if ($path === '/fetch/catalog/sentinel1') {
            return ['passes' => [['datetime' => '2026-12-01T05:10:00Z', 'date' => '2026-12-01', 'relative_orbit' => 124, 'orbit_state' => 'ascending']]];
        }
        $file = 'raw/ec-' . bin2hex(random_bytes(4)) . '.png';
        file_put_contents(Config::storageRoot() . "/$file", cu_png($p['width'], $p['height']));
        return ['relative_path' => $file, 'width' => $p['width'], 'height' => $p['height'], 'bbox' => $p['bbox']];
    };
}

test('radar e versione storica di Esri: scaricate con ciò che le identifica', function () {
    $s = cu_study();
    $area = ['study_id' => $s, 'bbox' => ['16.0', '41.0', '16.01', '41.01'], 'width' => 128];
    $paths = [];
    $id = cs_stub(ec_source($paths), fn() => CaptureFetcher::fetchAndSave($area + ['source' => 'sentinel1', 'date_from' => '2026-11-25', 'date_to' => '2026-12-05']))['capture_id'];
    assert_same(['/fetch/catalog/sentinel1', '/fetch/sentinel1'], $paths);
    assert_same(124, json_decode(Capture::find($id)['meta_json'], true)['s1_pass']['relative_orbit']);

    $key = (new ReflectionClassConstant(EsriWayback::class, 'CATALOG_CACHE_KEY'))->getValue();
    AppSettings::set($key, json_encode(['fetched_at' => time(), 'releases' => [['release' => 111, 'date' => '2024-03-07', 'metadata_url' => null]]]));
    EsriImageryMetadata::$http = fn() => throw new EsriImageryMetadataException('spento');
    try {
        $id = cs_stub(ec_source($paths), fn() => CaptureFetcher::fetchAndSave($area + ['source' => 'esri', 'wayback_release' => 111]))['capture_id'];
        assert_same('/fetch/wayback', end($paths));
        assert_same(111, json_decode(Capture::find($id)['meta_json'], true)['wayback']['release']);
    } finally {
        EsriImageryMetadata::$http = null;
        AppSettings::set($key, '');
    }
});

test('passaggi, costo di una serie e di una mappa dei danni: richieste accettate', function () {
    $study = sr_study();
    $sent = [];
    $got = cs_stub(function (string $path, array $p) use (&$sent): array {
        $sent[$path] = $p;
        return ['/sources/passes' => ['passes' => []], '/monitor/series/estimate' => ['units' => 1.5], '/monitor/damage/plan' => ['units' => 1.5, 'passes' => 7]][$path];
    }, fn() => [
        SatellitePasses::compute($study, ['days' => '99', 'start_day' => '-2', 'groups' => ['free', 'radar', 'inventato']]),
        AreaSeries::estimate(AreaSeries::validate($study, ['sensors' => ['s2', 's1'], 'years' => 3])),
        DamageMap::plan($study, ['event' => '2023-02-06']),
    ]);
    assert_same(['/sources/passes', '/monitor/series/estimate', '/monitor/damage/plan'], array_keys($sent));
    assert_same([['free', 'radar'], 10], [$sent['/sources/passes']['groups'], (int) $sent['/sources/passes']['days']]);
    assert_same([1.5, 7], [$got[1]['units'], $got[2]['passes']]);
});
