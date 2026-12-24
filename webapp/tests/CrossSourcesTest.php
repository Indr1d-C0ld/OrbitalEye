<?php
// Fonti incrociate: sorveglianze, registro degli aerei, punti di calore, navi,
// passaggi, cronologia. Usa sr_study (SeriesTest), cu_png e cu_capture (CustodyTest).

/** Servizio di analisi finto per la durata di $fn. */
function cs_stub(callable $reply, callable $fn): mixed
{
    PythonServiceClient::$stub = $reply;
    try {
        return $fn();
    } finally {
        PythonServiceClient::$stub = null;
    }
}

function cs_plane(array $p = []): array
{
    return $p + ['hex' => '33fd01', 'callsign' => 'IAM1234', 'registration' => 'MM62303', 'type' => 'C30J', 'description' => 'LOCKHEED C-130J', 'operator' => null,
        'military' => true, 'on_ground' => false, 'altitude_m' => 1500, 'speed_kmh' => 400, 'track' => 90, 'squawk' => null, 'lat' => 37.005, 'lon' => 14.005, 'seen_s' => 1];
}

function cs_fire(string $time, float $lat = 37.005, float $lon = 14.005, float $frp = 12.5, string $confidence = 'nominal'): array
{
    return ['time' => $time, 'satellite' => 'NOAA-20', 'lat' => $lat, 'lon' => $lon, 'frp_mw' => $frp, 'confidence' => $confidence, 'night' => true, 'pixel_m' => [400, 380]];
}

function cs_scan(array $study, string $when = '2026-12-20T05:10:00Z'): int
{
    return cs_stub(function (string $path, array $p) use ($when): array {
        $dir = 'results/' . bin2hex(random_bytes(6));
        mkdir(Config::storageRoot() . '/' . $dir, 0775, true);
        file_put_contents(Config::storageRoot() . "/$dir/radar.png", cu_png(8, 8));
        $ship = ['lat' => 37.01, 'lon' => 14.01, 'length_m' => 180, 'width_m' => 30, 'axis_deg' => 45, 'contrast_db' => 14.2, 'fixed' => false, 'near_shore' => false];
        return ['ships' => [$ship, ['fixed' => true, 'length_m' => 40, 'axis_deg' => null, 'near_shore' => true] + $ship],
            'stats' => ['moving' => 1, 'fixed' => 1, 'compared' => 3, 'sea_km2' => 8.1, 'covered' => 1.0],
            'plan' => ['pass' => ['datetime' => $when], 'earlier' => [], 'units' => 4.0, 'width' => $p['width'], 'height' => $p['height']], 'paths' => ['radar' => "$dir/radar.png"]];
    }, fn() => ShipScan::run(['study_id' => $study['id'], 'area' => 'study'])['scan_id']);
}

test('aerei: una riga per velivolo e per giorno, che le letture successive completano', function () {
    $s = (int) sr_study()['id'];
    $day = strtotime('2026-12-20 10:00:00 UTC');
    assert_same(1, AircraftLog::record($s, [cs_plane(['callsign' => null, 'altitude_m' => null])], $day));
    assert_same(0, AircraftLog::record($s, [cs_plane(['registration' => null, 'altitude_m' => 900])], $day + 900));
    assert_same(0, AircraftLog::record($s, [cs_plane(['on_ground' => true, 'altitude_m' => null, 'callsign' => null])], $day + 1800));
    assert_same(2, AircraftLog::record($s, [cs_plane(), cs_plane(['hex' => '4ca123', 'military' => false, 'type' => 'B738'])], $day + 86400));
    $rows = AircraftLog::rows($s, '2026-12-20', '2026-12-20');
    assert_same(1, count($rows));
    assert_same(['IAM1234', 'MM62303', 3, 900, 1, '2026-12-20 10:00:00', '2026-12-20 10:30:00'],
        [$rows[0]['callsign'], $rows[0]['registration'], (int) $rows[0]['samples'], (int) $rows[0]['min_altitude_m'], (int) $rows[0]['ground'], $rows[0]['first_seen'], $rows[0]['last_seen']]);
    assert_same([['2026-12-21', 2, 1, ['C30J' => 1]], ['2026-12-20', 1, 1, ['C30J' => 1]]], array_map(fn($d) => [$d['date'], $d['total'], $d['military'], $d['types']], AircraftLog::days($s)));
    assert_same([['33fd01', 2]], array_map(fn($r) => [$r['hex'], (int) $r['days']], AircraftLog::regulars($s, '2026-12-01')));
    assert_same(2, count(AircraftLog::rows($s, null, null, true)), 'solo militari');
    AircraftLog::clear($s);
    assert_same([], AircraftLog::rows($s));
});

test('calore: avvisa solo per le sorgenti nuove, e mai alla prima lettura', function () {
    $study = sr_study();
    $s = (int) $study['id'];
    SourceWatch::start($study, 'hotspots', 'study', 5000);
    $now = gmdate('Y-m-d\TH:i:00\Z', time() - 7200);
    $alerts = fn() => array_column(Database::get()->query("SELECT message FROM alerts WHERE study_id = $s ORDER BY id")->fetchAll(), 'message');
    $run = function (array $points) use ($s): void {
        Database::get()->exec("UPDATE source_watches SET next_run_at = '2020-01-01' WHERE study_id = $s");
        cs_stub(fn() => ['hotspots' => $points, 'errors' => []], fn() => SourceWatch::runDue(fn() => null));
    };
    $run([cs_fire($now)]);
    assert_same([], $alerts(), 'la raffineria che c\'è sempre');
    $run([cs_fire(gmdate('Y-m-d\TH:i:00\Z'), 37.0052, 14.0061)]);
    assert_same([], $alerts(), 'la stessa sorgente, mezzo pixel più in là');
    $run([cs_fire($now, 37.04, 14.04, 3.0, 'low')]);
    assert_same([], $alerts(), 'confidenza bassa');
    // Ciò che era incerto e adesso è certo è una novità: un incendio comincia così.
    $run([cs_fire($now), cs_fire($now, 37.04, 14.0405, 88.0)]);
    assert_same(1, count($alerts()));
    assert_true(str_contains($alerts()[0], 'un rilevamento') && str_contains($alerts()[0], '88 MW'), $alerts()[0]);
    $run([cs_fire($now), cs_fire($now, 37.04, 14.0405, 88.0)]);
    assert_same(1, count($alerts()), 'già segnalata');
    // Una lettura a cui manca un sensore si dice, e non toglie ciò che c'era.
    $before = count(Hotspots::stored($s));
    Database::get()->exec("UPDATE source_watches SET next_run_at = '2020-01-01', last_ok_at = datetime('now', '-4 days') WHERE study_id = $s");
    $sent = $lines = [];
    cs_stub(function (string $path, array $p) use (&$sent, $now) { $sent = $p; return ['hotspots' => [cs_fire($now)], 'errors' => ['Suomi NPP: non raggiungibile.']]; },
        function () use (&$lines) { SourceWatch::runDue(function (string $l) use (&$lines) { $lines[] = $l; }); });
    assert_same([5, $before], [$sent['days'], count(Hotspots::stored($s))], 'dopo quattro giorni di fermo se ne leggono cinque');
    assert_true(str_contains($lines[0], 'lettura parziale') && SourceWatch::find($s, 'hotspots')['last_error'] === 'Lettura parziale: Suomi NPP: non raggiungibile.', implode(' ', $lines));
    // Spenta durante la lettura: né punti né alert.
    Database::get()->exec("UPDATE source_watches SET next_run_at = '2020-01-01' WHERE study_id = $s");
    cs_stub(function () use ($s, $now) { SourceWatch::stop($s, 'hotspots'); return ['hotspots' => [cs_fire($now, 37.02, 13.95, 300.0)], 'errors' => []]; }, fn() => SourceWatch::runDue(fn() => null));
    assert_same([1, $before], [count($alerts()), count(Hotspots::stored($s))]);
});

test('calore: i passaggi rielaborati dalla NASA sostituiscono i primi, solo nel riquadro letto', function () {
    $s = (int) sr_study()['id'];
    Hotspots::store($s, [cs_fire('2026-10-01T01:00:00Z'), cs_fire('2026-10-01T01:00:00Z', 38.5), cs_fire('2026-10-02T01:00:00Z')]);
    Hotspots::store($s, [cs_fire('2026-10-01T01:00:00Z', 37.0052, 14.0049)], [13.9, 36.9, 14.1, 37.1]);
    assert_same(['37.0052', '38.5', '37.005'], array_map(fn($h) => (string) $h['lat'], Hotspots::stored($s)));
});

test('calore: punti vicini sono un luogo solo', function () {
    // Tre punti in fila a 800 m l'uno dall'altro sono un solo fronte; il quarto è lontano.
    $got = Hotspots::places([cs_fire('2026-12-10T01:00:00Z', 40, 15, 1.0), cs_fire('2026-12-11T01:00:00Z', 40.0072, 15, 1.0, 'high'), cs_fire('2026-12-11T13:00:00Z', 40.0144, 15, 9.0, 'low'), cs_fire('2026-12-12T01:00:00Z', 40.1, 15, 1.0)]);
    assert_same([[3, 2, 9.0, 'high', '2026-12-10T01:00:00Z'], [1, 1, 1.0, 'nominal', '2026-12-12T01:00:00Z']], array_map(fn($p) => [$p['count'], $p['days'], $p['frp_mw'], $p['confidence'], $p['first']], $got));
    assert_same([], Hotspots::places([]));
    // Vicini ma in due caselle dove la longitudine si conta in modo diverso.
    assert_same(1, count(Hotspots::places([cs_fire('a', 60.4995, 150.0), cs_fire('b', 60.5005, 150.0)])));
    // Come la definizione, a ogni latitudine: due punti a meno di un chilometro stanno insieme.
    mt_srand(5);
    foreach ([-72, -33, 0, 45, 64] as $lat) {
        $points = array_map(fn($i) => cs_fire("$i", $lat + mt_rand(0, 9000) / 111320, 15 + mt_rand(0, 9000) / 111320 / cos(deg2rad($lat))), range(0, 79));
        $parent = range(0, 79);
        $root = function (int $i) use (&$parent, &$root): int { return $parent[$i] === $i ? $i : $root($parent[$i]); };
        foreach ($points as $i => $a) {
            foreach (array_slice($points, 0, $i) as $j => $b) {
                if (GisExport::distanceM([$a['lon'], $a['lat']], [$b['lon'], $b['lat']]) <= 1000) {
                    $parent[$root($i)] = $root($j);
                }
            }
        }
        $want = array_values(array_count_values(array_map($root, range(0, 79))));
        $got = array_column(Hotspots::places($points), 'count');
        sort($want);
        sort($got);
        assert_same($want, $got, "latitudine $lat");
    }
    // Lo stesso dal lato opposto: l'ordine dei punti non conta.
    assert_same(1, count(Hotspots::places([cs_fire('a', 60.0, 15.0), cs_fire('b', 60.0, 15.03), cs_fire('c', 60.0, 15.015)])));
});

test('calore: per il passato serve la chiave, che non compare negli errori', function () {
    $study = sr_study();
    assert_throws(InvalidArgumentException::class, fn() => Hotspots::read($study, ['from' => '2024-01-01', 'to' => '2024-01-05']), 'chiave gratuita');
    AppSettings::set('firms_map_key', 'abcdef0123456789abcdef0123456789');
    $sent = null;
    cs_stub(function (string $path, array $p) use (&$sent) { $sent = $p; return ['hotspots' => [cs_fire('2024-01-02T01:00:00Z')], 'errors' => []]; },
        fn() => Hotspots::read($study, ['from' => '2024-01-01', 'to' => '2024-01-05', 'margin_m' => 1000]));
    assert_same(['2024-01-01', '2024-01-05', 'abcdef0123456789abcdef0123456789'], [$sent['date_from'], $sent['date_to'], $sent['key']]);
    assert_same(1, count(Hotspots::stored((int) $study['id'], '2024-01-02', '2024-01-02')), 'il giorno finale è compreso');
    assert_true(!str_contains(AppSettings::redact('errore con abcdef0123456789abcdef0123456789'), 'abcdef0123'), 'chiave nascosta');
    AppSettings::set('firms_map_key', '');
});

test('sorveglianze: massimo di studi, errori sempre più radi, avviso dopo alcuni e quando torna', function () {
    Database::get()->exec('DELETE FROM source_watches');
    $studies = array_map(fn() => sr_study(), range(1, SourceWatch::KINDS['aircraft'][2] + 1));
    $last = array_pop($studies);
    foreach ($studies as $x) {
        SourceWatch::start($x, 'aircraft', 'study', 0);
    }
    assert_throws(InvalidArgumentException::class, fn() => SourceWatch::start($last, 'aircraft', 'study', 0), 'al massimo');
    SourceWatch::start($studies[0], 'aircraft', 'study', 1000); // cambiare area si può sempre
    foreach (array_slice($studies, 1) as $x) {
        SourceWatch::stop((int) $x['id'], 'aircraft');
    }
    $s = (int) $studies[0]['id'];
    $fail = fn() => throw new PythonServiceException('servizio giù');
    $waits = [];
    for ($i = 0; $i < ScheduledDownload::ALERT_AFTER_FAILURES + 1; $i++) {
        Database::get()->exec("UPDATE source_watches SET next_run_at = '2020-01-01'");
        cs_stub($fail, fn() => SourceWatch::runDue(fn() => null));
        $waits[] = strtotime(SourceWatch::find($s, 'aircraft')['next_run_at'] . ' UTC') - time();
    }
    assert_true($waits[0] > 900 && $waits[1] > $waits[0] * 1.5 && max($waits) <= 86400, implode(',', $waits));
    $n = fn() => (int) Database::get()->query("SELECT COUNT(*) FROM alerts WHERE study_id = $s")->fetchColumn();
    assert_same(1, $n(), 'un avviso solo');
    Database::get()->exec("UPDATE source_watches SET next_run_at = '2020-01-01'");
    cs_stub(fn() => ['aircraft' => [cs_plane()]], fn() => SourceWatch::runDue(fn() => null));
    assert_same([2, 0, null], [$n(), SourceWatch::find($s, 'aircraft')['fail_count'], SourceWatch::find($s, 'aircraft')['last_error']]);
    assert_same(1, count(AircraftLog::rows($s)));
    assert_same([], SourceWatch::due(), 'la prossima è fra un quarto d\'ora');
    Study::delete($s);
    assert_same([], SourceWatch::allWithStudy(), 'con lo studio se ne vanno anche le sorveglianze');
});

test('navi: area allargata al minimo, tetto ai lati, file tolti con la ricerca', function () {
    $study = sr_study();
    $sent = null;
    cs_stub(function (string $path, array $p) use (&$sent) { $sent = [$path, $p]; return []; }, fn() => ShipScan::plan($study, ['area' => 'study']));
    [$path, $p] = $sent;
    assert_same('/sources/ships/plan', $path);
    [$w, $h] = ImageGrid::ground($p['bbox']);
    assert_true(min($w, $h) >= ShipScan::MIN_SIDE_M - 1, "$w × $h");
    assert_true(abs($p['px_m'] - 10) < 0.2 && abs($p['py_m'] - 10) < 0.2);
    assert_throws(InvalidArgumentException::class, fn() => ShipScan::plan(sr_study([14.0, 37.0, 14.5, 37.4]), ['area' => 'study']), 'troppo grande');
    assert_throws(InvalidArgumentException::class, fn() => ShipScan::plan($study, ['area' => 'study', 'when' => 'ieri']), 'Passaggio non valido');

    $scan = ShipScan::find(cs_scan($study));
    assert_same('una nave, un punto fisso', ShipScan::summary($scan));
    $file = Config::storageRoot() . '/' . $scan['paths']['radar'];
    assert_same([$scan['paths']], array_map(fn($j) => json_decode($j, true), ResultFiles::all((int) $study['id'])), 'fra i file dello studio');
    $export = GisExport::forShips($scan);
    assert_same(['Nave ~180 m', 'Punto fisso ~40 m'], array_values(array_filter(array_merge(...array_map(fn($l) => array_column($l['features'], 'name'), array_values($export['layers']))), fn($n) => str_contains($n, '~'))));
    assert_true(str_contains(ShipScan::csv($scan), '14,01'), 'virgola decimale');
    ShipScan::delete($scan['id']);
    assert_true(!is_file($file) && !is_dir(dirname($file)));
});

test('passaggi: calendario valido, con righe entro 75 byte', function () {
    $study = ['id' => 7, 'title' => 'Porto; darsena, "è lunga" ' . str_repeat('à', 60)];
    $pass = ['norad' => 39084, 'name' => 'Landsat 8/9', 'satellite' => 'LANDSAT 8', 'time' => '2026-12-25T09:41:07Z', 'certainty' => 'planned', 'gsd' => 30, 'ascending' => false];
    $ics = SatellitePasses::ics($study, [$pass]);
    // Con orbite più fresche l'ora cambia di qualche secondo: è lo stesso evento, non un secondo.
    $uids = fn(string $x) => preg_match_all('/^UID:(.*)\r$/m', $x, $m) ? $m[1] : [];
    assert_same($uids($ics), $uids(SatellitePasses::ics($study, [['time' => '2026-12-25T09:41:12Z'] + $pass])));
    $two = $uids(SatellitePasses::ics($study, [$pass, ['time' => '2026-12-25T11:19:00Z'] + $pass, ['time' => '2026-12-25T21:00:00Z', 'ascending' => true] + $pass]));
    assert_same(3, count(array_unique($two)));
    assert_true(str_contains($ics, "DTSTART:20261225T094107Z\r\n"));
    assert_true(str_contains(str_replace("\r\n ", '', $ics), 'Porto\; darsena\, "è lunga"'), 'segni speciali protetti');
    foreach (explode("\r\n", $ics) as $line) {
        assert_true(strlen($line) <= 75 && mb_check_encoding($line, 'UTF-8'), $line);
    }
});

test('tabelle CSV: un testo che comincia come una formula non si esegue', function () {
    $csv = Csv::make(['a', 'b', 'c'], [['=HYPERLINK("x")', -3.5, '-7'], ["@cmd", 1000000.25, null]]);
    assert_same("\xEF\xBB\xBFa;b;c\n\"'=HYPERLINK(\"\"x\"\")\";-3,5;-7\n'@cmd;1000000,25;\n", $csv);
});

test('cronologia: tutte le fonti per data dei fatti, con filtri', function () {
    $study = sr_study();
    $s = (int) $study['id'];
    cu_capture($s); // 01/03/2026
    AircraftLog::record($s, [cs_plane()], strtotime('2026-12-20 10:00 UTC'));
    Hotspots::store($s, [cs_fire('2026-12-20T01:00:00Z'), cs_fire('2026-12-20T12:00:00Z', 37.006)]);
    cs_scan($study);
    $events = StudyTimeline::forStudy($s);
    assert_same(['ship', 'hotspot', 'aircraft', 'capture'], array_column($events, 'kind'));
    assert_same(['2026-12-20', '05:10', 'Una nave, un punto fisso'], [$events[0]['date'], $events[0]['time'], $events[0]['title']]);
    assert_true(str_contains($events[1]['detail'], '12,5 MW') && str_contains($events[2]['detail'], 'C30J'));
    assert_same(['aircraft'], array_column(StudyTimeline::forStudy($s, null, null, ['aircraft']), 'kind'));
    assert_same(['capture'], array_column(StudyTimeline::forStudy($s, null, '2026-11-30'), 'kind'));
    assert_same(3, count(StudyTimeline::forStudy($s, '2026-12-20', '2026-12-20')));
    assert_same(5, substr_count(StudyTimeline::csv($events), "\n"));
});
