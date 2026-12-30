<?php
// Oggetti seguiti di ripresa in ripresa. Usa vo_bbox, vo_obj e vo_save (VerifiedObjectsTest).

/** Riprese dello stesso posto in date diverse, con gli oggetti indicati. @param array<string, array> $dates data => oggetti */
function oh_study(array $dates, array $bboxes = []): int
{
    $s = Study::create('Oggetti ' . bin2hex(random_bytes(3)), null, null, null);
    foreach ($dates as $date => $objects) {
        $id = CaptureStore::create($s, "Ripresa $date", 'upload', $date, 'raw/inesistente.jpg', 1000, 1000, ['bbox' => $bboxes[$date] ?? vo_bbox()]);
        if ($objects !== null) {
            vo_save(Capture::find($id), $objects);
        }
    }
    return $s;
}
$oh_seen = fn(array $t) => implode('', array_map(fn($s) => $s === null ? '-' : ($s ? '1' : '0'), $t['seen']));

test('oggetti nel tempo: chi resta, chi passa, chi manca una volta sola', function () use ($oh_seen) {
    $still = vo_obj('plane', 100, 100, 40, 35);
    $s = oh_study([
        '2026-04-01' => [$still, vo_obj('plane', 200, 200, 15, 10)],
        '2026-01-01' => [$still],                                   // l'ordine è quello delle date
        '2026-02-01' => [vo_obj('plane', 101, 100.5, 41, 34)],      // lo stesso, misurato appena diverso
        '2026-03-01' => [],                                         // nuvole, o perso dal rilevatore
        '2026-05-01' => null,                                       // senza rilevamento: non conta
    ]);
    $h = ObjectHistory::forStudy($s);
    assert_same(['2026-01-01', '2026-02-01', '2026-03-01', '2026-04-01'], array_column($h['captures'], 'date'));
    assert_same(['1101', '0001'], array_map($oh_seen, $h['tracks']));
    assert_same([3, 4, '2026-01-01', '2026-04-01'], [$h['tracks'][0]['count'], $h['tracks'][0]['looks'], $h['tracks'][0]['first'], $h['tracks'][0]['last']]);
    assert_same(['present' => 2, 'arrived' => 2, 'stayed' => 0, 'left' => 0], $h['flow'][3]);
    assert_same(['present' => 0, 'arrived' => 0, 'stayed' => 0, 'left' => 1], $h['flow'][2]);
    assert_same(null, $h['flow'][0]['arrived']);
    assert_true(str_contains(ObjectHistory::csv($h), '2026-03-01 Ripresa 2026-03-01'));
});

test('oggetti nel tempo: fuori dalla ripresa non vuol dire andato via', function () use ($oh_seen) {
    [$x0, $y0, $x1, $y1] = vo_bbox();
    $s = oh_study(['2026-01-01' => [vo_obj('ship', 250, 150, 80, 12)], '2026-02-01' => [], '2026-03-01' => []], ['2026-02-01' => [$x0, $y0, ($x0 + $x1) / 2, $y1]]);
    $h = ObjectHistory::forStudy($s, 'ships');
    assert_same(['1-0'], array_map($oh_seen, $h['tracks']));
    assert_same([0, 0], [$h['flow'][1]['left'], $h['flow'][2]['left']]);
    assert_same([], ObjectHistory::forStudy($s, 'aircraft')['tracks'], 'solo il gruppo scelto');
});

test('oggetti nel tempo: posto uguale ma misure diverse è un altro oggetto', function () use ($oh_seen) {
    $s = oh_study(['2026-01-01' => [vo_obj('plane', 100, 100, 15, 10)], '2026-02-01' => [vo_obj('plane', 100, 100, 60, 55)], '2026-03-01' => [vo_obj('plane', 100, 100, 15, 10)]]);
    $seen = array_map($oh_seen, ObjectHistory::forStudy($s)['tracks']);
    sort($seen);
    assert_same(['010', '101'], $seen);
});

test('oggetti nel tempo: valgono le verifiche e le zone', function () {
    $s = oh_study(['2026-01-01' => [vo_obj('plane', 100, 100, 40, 35), vo_obj('plane', 250, 250, 40, 35)], '2026-02-01' => [vo_obj('plane', 100, 100, 40, 35)]]);
    $c = Capture::forStudy($s);
    $first = array_values(array_filter($c, fn($x) => $x['capture_date'] === '2026-01-01'))[0];
    $geo = Capture::resolveGeoRef($first);
    $corner = fn(float $x, float $y) => Geo::fracToLonLat($geo, $x, $y);
    $zone = [$corner(0, 0), $corner(0.5, 0), $corner(0.5, 0.5), $corner(0, 0.5)];
    assert_same(1, count(ObjectHistory::forStudy($s, 'aircraft', $zone)['tracks']));
    assert_same(2, count(ObjectHistory::forStudy($s)['tracks']));
    assert_throws(InvalidArgumentException::class, fn() => ObjectHistory::forStudy($s, 'alberi'), 'Gruppo');
});

test('oggetti nel tempo: dove il confronto non decide, non si decide', function () use ($oh_seen) {
    // Aggiunto a mano: che il rilevatore non lo trovi un mese dopo non vuol dire che sia partito.
    $s = oh_study(['2026-01-01' => [], '2026-02-01' => []]);
    [$a, $b] = [Capture::forStudy($s)[0], Capture::forStudy($s)[1]];
    [$a, $b] = $a['capture_date'] === '2026-01-01' ? [$a, $b] : [$b, $a];
    DetectionReview::save((int) $a['id'], ['verdict' => 'confirmed', 'source' => 'manual', 'class' => 'plane', 'polygon' => vo_obj('plane', 100, 100, 40, 35)['polygon']]);
    $h = ObjectHistory::forStudy($s);
    assert_same(['1-'], array_map($oh_seen, $h['tracks']));
    assert_same(0, $h['flow'][1]['left']);
    // Verificata per intero anche la seconda ripresa, invece, si sa.
    DetectionReview::setComplete((int) $b['id'], true);
    assert_same(['10'], array_map($oh_seen, ObjectHistory::forStudy($s)['tracks']));

    // Un falso già scartato nell'altra ripresa non è un arrivo.
    $s = oh_study(['2026-01-01' => [vo_obj('plane', 100, 100, 40, 35)], '2026-02-01' => [vo_obj('plane', 100, 100, 40, 35)]]);
    foreach (Capture::forStudy($s) as $c) {
        if ($c['capture_date'] === '2026-01-01') {
            DetectionReview::save((int) $c['id'], ['verdict' => 'rejected', 'polygon' => vo_obj('plane', 100, 100, 40, 35)['polygon']]);
        }
    }
    $h = ObjectHistory::forStudy($s);
    assert_same(['-1'], array_map($oh_seen, $h['tracks']));
    assert_same(0, $h['flow'][1]['arrived']);
});
