<?php
// Le verifiche dell'analista nei conteggi, e gli oggetti rimasti, comparsi e
// spariti con le tolleranze misurate (vedi ObjectChange, VerifiedObjects).
// Usa le funzioni di DetectionQualityTest (dq_*) e ObjectChangeTest (oc_*).

/** Ripresa quadrata di 1000 px a 0,3 m/pixel: 0,01 = 3 m. */
function vo_bbox(): array
{
    $dLat = 300 / 111195;
    return [10.0, 45.0, 10.0 + $dLat / cos(deg2rad(45 + $dLat / 2)), 45.0 + $dLat];
}

function vo_capture(string $label = 'Verifiche'): array
{
    return Capture::find(CaptureStore::create(test_study(), $label, 'upload', '2025-01-01', 'raw/inesistente.jpg', 1000, 1000, ['bbox' => vo_bbox()]));
}

/** Oggetto con centro e lati in metri. */
function vo_obj(string $class, float $xM, float $yM, float $length, float $width, float $conf = 0.8): array
{
    [$x, $y, $w, $h] = [$xM / 300, $yM / 300, $width / 600, $length / 600];
    return ['class' => $class, 'label' => $class, 'confidence' => $conf, 'n' => 1, 'center' => [$x, $y],
        'polygon' => [[$x - $w, $y - $h], [$x + $w, $y - $h], [$x + $w, $y + $h], [$x - $w, $y + $h]], 'size_m' => [$length, $width]];
}

function vo_save(array $capture, array $objects, float $conf = 0.25): void
{
    Detection::save((int) $capture['id'], (int) $capture['study_id'], 'yolo11s-obb', $conf, false, 0.3, ['objects' => $objects], []);
}

const VO_ALIGNED = ['method' => 'geo+ecc', 'confidence' => 0.9, 'b_to_a' => [[1, 0, 0], [0, 1, 0], [0, 0, 1]]];

function vo_counts(array $a, array $b, array $registration = VO_ALIGNED): array
{
    $r = ObjectChange::forCaptures($a, $b, Detection::forCapture((int) $a['id']), Detection::forCapture((int) $b['id']), $registration);
    $n = ['appeared' => 0, 'disappeared' => 0, 'unchanged' => 0];
    foreach ($r['objects'] as $o) {
        $n[$o['status']]++;
    }
    return [$n['appeared'], $n['disappeared'], $n['unchanged'], $r];
}

test('oggetti: parcheggio con tutte le auto cambiate, nessuna rimasta', function () {
    // Posti di 2,5 m: prima occupati i pari, poi i dispari.
    [$a, $b] = [vo_capture(), vo_capture()];
    vo_save($a, array_map(fn($k) => vo_obj('small vehicle', 50 + 5 * $k, 100, 4.6, 1.9), range(0, 8)));
    vo_save($b, array_map(fn($k) => vo_obj('small vehicle', 52.5 + 5 * $k, 100, 4.6, 1.9), range(0, 8)));
    assert_same([9, 9, 0], array_slice(vo_counts($a, $b), 0, 3));
    // Le stesse auto, con lo scarto di un nuovo rilevamento: tutte rimaste.
    vo_save($b, array_map(fn($k) => vo_obj('small vehicle', 50.8 + 5 * $k, 99.4, 4.9, 2.1), range(0, 8)));
    assert_same([0, 0, 9], array_slice(vo_counts($a, $b), 0, 3));
});

test('oggetti: un F-16 sostituito da un Su-27 non è rimasto, lo stesso aereo sì', function () {
    [$a, $b] = [vo_capture(), vo_capture()];
    vo_save($a, [vo_obj('plane', 100, 100, 15.0, 10.0)]);
    vo_save($b, [vo_obj('plane', 100.5, 100, 21.9, 14.7)]);
    assert_same([1, 1, 0], array_slice(vo_counts($a, $b), 0, 3));
    vo_save($b, [vo_obj('plane', 101.2, 100.8, 16.4, 11.1)]);
    assert_same([0, 0, 1], array_slice(vo_counts($a, $b), 0, 3));
    // Riquadri quasi uguali ma tipi diversi confermati: sostituito.
    DetectionReview::save((int) $a['id'], ['verdict' => 'confirmed', 'class' => 'plane', 'type_name' => 'F-16 Fighting Falcon', 'polygon' => vo_obj('plane', 100, 100, 15.0, 10.0)['polygon']]);
    DetectionReview::save((int) $b['id'], ['verdict' => 'confirmed', 'class' => 'plane', 'type_name' => 'Su-27', 'polygon' => vo_obj('plane', 101.2, 100.8, 16.4, 11.1)['polygon']]);
    [$up, $down, $same, $r] = vo_counts($a, $b);
    assert_same([1, 1, 0], [$up, $down, $same]);
    assert_same('Su-27', $r['objects'][0]['type']);
});

test('oggetti: allineamento dalle sole coordinate dichiarato e meno preciso', function () {
    [$a, $b] = [vo_capture(), vo_capture()];
    vo_save($a, [vo_obj('plane', 100, 100, 15.0, 10.0)]);
    vo_save($b, [vo_obj('plane', 107, 100, 15.0, 10.0)]);
    assert_same([1, 1, 0], array_slice(vo_counts($a, $b), 0, 3));
    [, , $same, $r] = vo_counts($a, $b, ['method' => 'geo', 'confidence' => 0.2] + VO_ALIGNED);
    assert_same(1, $same);
    assert_same('coordinates', $r['positions']);
    assert_true(str_contains(implode(' ', $r['notes']), 'sole coordinate'));
    // Le coordinate combaciavano già: vale come allineamento riuscito.
    assert_same('alignment', vo_counts($a, $b, ['method' => 'geo', 'confidence' => 0.8] + VO_ALIGNED)[3]['positions']);
});

test('oggetti: incerto in una ripresa e sicuro nell\'altra, era già lì', function () {
    [$a, $b] = [vo_capture(), vo_capture()];
    vo_save($a, [vo_obj('plane', 100, 100, 15.0, 10.0, 0.3)], 0.25);
    vo_save($b, [vo_obj('plane', 100, 100, 15.0, 10.0, 0.6)], 0.5);
    assert_same([0, 0, 1], array_slice(vo_counts($a, $b), 0, 3));
});

test('verifiche: lo scartato non conta, nemmeno se il rilevatore ripete l\'errore nell\'altra ripresa', function () {
    [$a, $b] = [vo_capture(), vo_capture()];
    $hangar = vo_obj('plane', 200, 200, 30.0, 28.0);
    vo_save($a, [$hangar, vo_obj('plane', 100, 100, 15.0, 10.0)]);
    vo_save($b, [vo_obj('plane', 200.5, 200, 31.0, 28.0)]);
    DetectionReview::save((int) $a['id'], ['verdict' => 'rejected', 'polygon' => $hangar['polygon']]);
    [$up, $down, $same, $r] = vo_counts($a, $b);
    assert_same([0, 1, 0], [$up, $down, $same]);
    assert_true(str_contains(implode(' ', $r['notes']), '1 oggetto non contato'));
    // Confermato nell'altra ripresa: lì c'è davvero.
    DetectionReview::save((int) $b['id'], ['verdict' => 'confirmed', 'class' => 'plane', 'polygon' => vo_obj('plane', 200.5, 200, 31.0, 28.0)['polygon']]);
    assert_same([1, 1, 0], array_slice(vo_counts($a, $b), 0, 3));
});

test('verifiche: un oggetto aggiunto a mano è sparito solo se l\'altra ripresa è verificata per intero', function () {
    [$a, $b] = [vo_capture(), vo_capture()];
    vo_save($a, []);
    vo_save($b, []);
    DetectionReview::save((int) $a['id'], ['verdict' => 'confirmed', 'class' => 'ship', 'source' => 'manual', 'polygon' => vo_obj('ship', 150, 150, 60.0, 12.0)['polygon']]);
    [$up, $down, $same, $r] = vo_counts($a, $b);
    assert_same([0, 0, 0], [$up, $down, $same]);
    assert_true(str_contains(implode(' ', $r['notes']), 'non è verificata per intero'));
    DetectionReview::setComplete((int) $b['id'], true);
    assert_same([0, 1, 0], array_slice(vo_counts($a, $b), 0, 3));
});

test('verifiche: classe corretta, aggiunti e scartati nei conteggi; con la verifica completa i non confermati sono falsi', function () {
    $c = vo_capture();
    vo_save($c, [vo_obj('plane', 50, 50, 15, 10), vo_obj('plane', 100, 50, 15, 10), vo_obj('large vehicle', 150, 50, 14, 12), vo_obj('ship', 200, 50, 40, 9)]);
    $id = (int) $c['id'];
    DetectionReview::save($id, ['verdict' => 'rejected', 'polygon' => vo_obj('plane', 100, 50, 15, 10)['polygon']]);
    DetectionReview::save($id, ['verdict' => 'confirmed', 'class' => 'helicopter', 'polygon' => vo_obj('large vehicle', 150, 50, 14, 12)['polygon']]);
    DetectionReview::save($id, ['verdict' => 'confirmed', 'class' => 'plane', 'source' => 'manual', 'polygon' => vo_obj('plane', 250, 200, 15, 10)['polygon']]);
    $v = VerifiedObjects::forCapture($c);
    ksort($v['counts']);
    assert_same(['helicopter' => 1, 'plane' => 2, 'ship' => 1], $v['counts']);
    assert_same(['confirmed' => 1, 'rejected' => 1, 'added' => 1, 'pending' => 2, 'complete' => false], $v['verification']);
    DetectionReview::setComplete($id, true);
    $v = VerifiedObjects::forCapture($c);
    ksort($v['counts']);
    assert_same(['helicopter' => 1, 'plane' => 1], $v['counts']);
    // Il rilevamento salvato resta com'era.
    assert_same(4, count(Detection::forCapture($id)['result']['objects']));
});

test('verifiche: storico, zone, CSV e scheda pubblicata contano gli oggetti verificati', function () {
    $study = Study::create('Verifiche nello storico', 'Area', null, '');
    $c = Capture::find(CaptureStore::create($study, 'Base', 'upload', '2025-01-01', 'raw/inesistente.jpg', 1000, 1000, ['bbox' => vo_bbox()]));
    vo_save($c, [vo_obj('plane', 50, 50, 15, 10), vo_obj('plane', 100, 50, 15, 10)]);
    [$w, $s, $e, $n] = vo_bbox();
    $zones = [['id' => 1, 'name' => 'Tutto', 'polygon' => [[$w, $s], [$e, $s], [$e, $n], [$w, $n]]]];
    assert_same(2, AreaHistory::forStudy($study)[0]['counts']['plane']);
    DetectionReview::save((int) $c['id'], ['verdict' => 'rejected', 'polygon' => vo_obj('plane', 100, 50, 15, 10)['polygon']]);
    DetectionReview::save((int) $c['id'], ['verdict' => 'confirmed', 'class' => 'plane', 'type_name' => 'F-16 Fighting Falcon', 'polygon' => vo_obj('plane', 50, 50, 15, 10)['polygon']]);
    $row = AreaHistory::forStudy($study)[0];
    assert_same(1, $row['counts']['plane']);
    assert_same(['F-16 Fighting Falcon' => 1], $row['types']);
    assert_same('rilevamenti verificati', $row['verification']);
    assert_true(str_contains(AreaHistory::csv([$row]), ';1;0;0;0;0;"rilevamenti verificati";'), AreaHistory::csv([$row]));
    assert_same(1, StudyZone::count($zones, $c, VerifiedObjects::forCapture($c))[1]['counts']['plane']);
    DetectionReview::setComplete((int) $c['id'], true);
    $rows = array_column(PublicationData::forCapture($c, null, PublicationData::processing(null)), 1, 0);
    assert_same('1 aereo · verificati dall\'analista', $rows['Rilevamento']);
});

test('confronto salvato: si aggiorna quando l\'analista verifica, e solo allora', function () {
    [$a, $b] = [vo_capture(), vo_capture()];
    vo_save($a, []);
    vo_save($b, [vo_obj('plane', 50, 50, 15, 10)]);
    $stale = ['available' => true, 'confidence' => 0.25, 'counts' => [], 'objects' => [], 'summary' => 'vecchio'];
    $id = Comparison::create(test_study(), (int) $a['id'], (int) $b['id'], null, [], [], [], [], VO_ALIGNED, $stale);
    $summary = fn() => json_decode(ObjectChange::refresh(Comparison::find($id))['objects_json'], true)['summary'];
    // Salvato con le regole precedenti (senza impronta): ricalcolato.
    assert_same('aerei: 1 comparso, 0 spariti, 0 rimasti', $summary());
    $saved = Comparison::find($id)['objects_json'];
    ObjectChange::refresh(Comparison::find($id));
    assert_same($saved, Comparison::find($id)['objects_json']);
    DetectionReview::save((int) $b['id'], ['verdict' => 'rejected', 'polygon' => vo_obj('plane', 50, 50, 15, 10)['polygon']]);
    assert_same('nessun velivolo, nave o veicolo rilevato nell\'area comune', $summary());
    // Senza più il rilevamento resta l'ultimo risultato.
    Database::get()->prepare('DELETE FROM detections WHERE capture_id = ?')->execute([(int) $b['id']]);
    assert_same('nessun velivolo, nave o veicolo rilevato nell\'area comune', $summary());
    // Un confronto senza oggetti non viene toccato.
    $none = Comparison::create(test_study(), (int) $a['id'], (int) $b['id'], null, [], [], [], [], VO_ALIGNED, null);
    assert_same(null, ObjectChange::refresh(Comparison::find($none))['objects_json']);
});

test('qualità: rilanciare il rilevamento con un altro modello non fa salire la precisione', function () {
    $c = vo_capture();
    $id = (int) $c['id'];
    $true = vo_obj('plane', 50, 50, 15, 10);
    $false = [vo_obj('plane', 100, 50, 15, 10), vo_obj('plane', 150, 50, 15, 10)];
    vo_save($c, [$true, ...$false]);
    DetectionReview::save($id, ['verdict' => 'confirmed', 'class' => 'plane', 'polygon' => $true['polygon']]);
    foreach ($false as $f) {
        DetectionReview::save($id, ['verdict' => 'rejected', 'polygon' => $f['polygon']]);
    }
    $quality = fn(bool $complete) => DetectionQuality::compute([$id => DetectionReview::forCapture($id)], [$id => Detection::forCapture($id)], $complete ? [$id => true] : [])['classes']['plane'];
    assert_same(0.333, $quality(false)['precision']);
    // L'altro modello sbaglia altrove, e nessuno ha ancora giudicato quei due.
    vo_save($c, [$true, vo_obj('plane', 100, 200, 15, 10), vo_obj('plane', 150, 200, 15, 10)]);
    $q = $quality(false);
    assert_same(2, $q['unreviewed']);
    assert_same([0.333, 1.0], $q['precision_range']);
    assert_same(0.333, $quality(true)['precision']);
});

/** Aereo con la sagoma indicata, come lo salva DetectionRunner. */
function vo_plane(float $xM, float $yM, array $box, array $sil): array
{
    return vo_obj('plane', $xM, $yM, $box[0], $box[1]) + ['id_from' => 'sagoma', 'candidates' => [['name' => 'sbagliato']],
        'silhouette' => ['quality' => 'ok', 'reason' => null, 'span_m' => $sil[0], 'length_m' => $sil[1]]];
}

test('sagoma: quella a cui manca un\'ala non è attendibile, e i tipi si cercano con il riquadro', function () {
    $a = vo_capture();
    vo_save($a, [vo_plane(100, 100, [41.8, 33.3], [18.2, 39.4]), vo_plane(200, 100, [43.5, 33.6], [40.8, 30.0])]);
    [$bad, $good] = Detection::forCapture((int) $a['id'])['result']['objects'];
    assert_same(['bassa', 'riquadro'], [$bad['silhouette']['quality'], $bad['id_from']]);
    assert_true(str_contains($bad['silhouette']['reason'], 'riquadro'));
    assert_true(count($bad['candidates']) === 5 && $bad['candidates'][0]['name'] !== 'sbagliato');
    assert_same(['ok', 'sagoma'], [$good['silhouette']['quality'], $good['id_from']]);
});

test('oggetti: lo stesso C-130 con apertura e lunghezza scambiate, o con un\'ala persa, è rimasto', function () {
    [$a, $b] = [vo_capture(), vo_capture()];
    vo_save($a, [vo_plane(100, 100, [41.8, 33.3], [18.2, 39.4]), vo_plane(200, 100, [43.3, 31.1], [35.6, 24.1])]);
    vo_save($b, [vo_plane(100, 100, [43.6, 34.9], [30.0, 41.9]), vo_plane(200, 100, [43.5, 33.6], [30.0, 40.8])]);
    assert_same([0, 0, 2], array_slice(vo_counts($a, $b), 0, 3));
});

test('tipi compatibili: tutti quelli che le misure non distinguono, mai uno solo', function () {
    $c = fn(array $l) => array_map(fn($n, $v) => ['name' => $n, 'compatibility' => $v], array_keys($l), $l);
    $names = fn(?array $l) => $l === null ? null : array_column($l, 'name');
    // Aereo di linea a Roswell, dalla sagoma: in testa c'è un bombardiere.
    assert_same(['Tu-22M', 'Airbus A321'], $names(Detection::plausible($c(['Tu-22M' => 0.79, 'Airbus A321' => 0.6, 'Boeing 737-800' => 0.25]))));
    // Uno solo in vista: si mostra anche il secondo.
    assert_same(['B-1 Lancer', 'Boeing 757-200'], $names(Detection::plausible($c(['B-1 Lancer' => 0.45, 'Boeing 757-200' => 0.1, 'E-3 Sentry' => 0.05]))));
    assert_same(['Su-24'], $names(Detection::plausible($c(['Su-24' => 0.38]))));
    // Più di tre alla pari: le misure non dicono niente.
    assert_same([], Detection::plausible($c(['P-3 Orion' => 0.99, 'Embraer E190' => 0.94, 'Dash 8 Q400' => 0.92, 'Bombardier Global 6000' => 0.78, 'H-6' => 0.76])));
    assert_same(null, Detection::plausible([]));
    assert_same(null, Detection::plausible([['name' => 'senza misura'], 'guasto']));
});

test('oggetti: nel confronto e nel report il tipo confermato, i compatibili o "non determinabile"', function () {
    [$a, $b] = [vo_capture(), vo_capture()];
    $plane = fn(float $x, array $l) => vo_obj('plane', $x, 100, 44.0, 36.0) + ['candidates' => array_map(fn($n, $v) => ['name' => $n, 'compatibility' => $v], array_keys($l), $l)];
    vo_save($a, []);
    vo_save($b, [$plane(100, ['Tu-22M' => 0.79, 'Airbus A321' => 0.6]), $plane(200, ['A' => 0.9, 'B' => 0.8, 'C' => 0.7, 'D' => 0.6]), vo_obj('plane', 300, 100, 44.0, 36.0)]);
    $r = ObjectChange::forCaptures($a, $b, Detection::forCapture((int) $a['id']), Detection::forCapture((int) $b['id']), VO_ALIGNED);
    $texts = array_map([ObjectChange::class, 'typeText'], $r['objects']);
    sort($texts);
    assert_same(['Tu-22M 79%, Airbus A321 60%', 'non determinabile dalle misure', '—'], $texts);
    assert_true(!array_filter($r['objects'], fn($o) => array_key_exists('candidate', $o)));
    // Tagliato dal bordo della ripresa: le sue misure sono quelle di un pezzo.
    vo_save($b, [$plane(5, ['Tu-22M' => 0.9, 'B-1 Lancer' => 0.8])]);
    $cut = ObjectChange::forCaptures($a, $b, Detection::forCapture((int) $a['id']), Detection::forCapture((int) $b['id']), VO_ALIGNED);
    assert_same('non determinabile dalle misure', ObjectChange::typeText($cut['objects'][0]));
    assert_same('Airbus A321 (confermato)', ObjectChange::typeText(['type' => 'Airbus A321', 'compatible' => []]));
    // Confronti salvati con le regole di prima, se non si possono rifare.
    assert_same('—', ObjectChange::typeText(['type' => null, 'candidate' => 'Tu-22M']));
});
