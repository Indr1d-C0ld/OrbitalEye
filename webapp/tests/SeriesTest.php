<?php
// Serie temporali e anomalie (SeriesAnomaly, AreaSeries), aree (StudyArea).

/** Un passaggio ogni 5 giorni con valore $fn(giorno) e rumore ripetibile. */
function sr_points(int $days, callable $fn, float $noise = 0.015, string $start = '2023-01-01'): array
{
    mt_srand(7);
    $out = [];
    for ($d = 0; $d < $days; $d += 5) {
        $out[] = ['date' => gmdate('Y-m-d', strtotime("$start UTC") + $d * 86400), 'value' => $fn($d) + (mt_rand() / mt_getrandmax() - 0.5) * 2 * $noise];
    }
    return $out;
}

function sr_events(string $metric, array $points, string $sensitivity = 'normal'): array
{
    return SeriesAnomaly::events($metric, SeriesAnomaly::evaluate($metric, $points, $sensitivity));
}

test('serie: una stagione regolare non è un\'anomalia', function () {
    $points = sr_points(1095, fn($d) => 0.5 + 0.2 * sin(2 * M_PI * $d / 365));
    assert_same([], sr_events('ndvi', $points));
    $e = SeriesAnomaly::evaluate('ndvi', $points);
    assert_same(null, $e[0]['low'], 'i primi passaggi non hanno un atteso');
    assert_true($e[50]['low'] < $e[50]['value'] && $e[50]['value'] < $e[50]['high']);
});

test('serie: un incendio è un\'anomalia dal primo passaggio, confermata dal secondo', function () {
    $events = sr_events('nbr', sr_points(730, fn($d) => $d < 600 ? 0.5 : 0.05));
    assert_same(1, count($events));
    assert_same([-1, gmdate('Y-m-d', strtotime('2023-01-01 UTC') + 600 * 86400), gmdate('Y-m-d', strtotime('2023-01-01 UTC') + 605 * 86400)],
        [$events[0]['sign'], $events[0]['from'], $events[0]['confirmed']]);
    assert_true($events[0]['expected'] > 0.3);
    $text = SeriesAnomaly::sentence($events[0]);
    assert_true(str_contains($text, 'NBR sceso a 0,0') && str_contains($text, 'possibile incendio'), $text);
});

test('serie: un solo valore fuori posto non basta, e non sporca l\'atteso', function () {
    $points = sr_points(400, fn($d) => $d === 300 ? 0.1 : 0.6);
    assert_same([], sr_events('ndvi', $points));
    $e = SeriesAnomaly::evaluate('ndvi', $points);
    assert_same([-1, 0], [$e[60]['sign'], $e[61]['sign']]);
});

test('serie: un valore rientrato per caso non spezza un\'anomalia, e non la conferma', function () {
    $fire = fn(int $back) => sr_points(500, fn($d) => $d < 400 || $d === $back ? 0.5 : 0.05);
    $events = sr_events('nbr', $fire(415));
    assert_same(1, count($events));
    assert_same([25, 5], [(strtotime($events[0]['to']) - strtotime($events[0]['from'])) / 86400 - 5, (strtotime($events[0]['confirmed']) - strtotime($events[0]['from'])) / 86400]);
    // Fuori, dentro, fuori: nessuna conferma finché non ne arrivano due di fila.
    $blink = sr_points(400, fn($d) => in_array($d, [300, 310], true) ? 0.1 : 0.6);
    assert_same([], sr_events('ndvi', $blink));
});

test('serie: il nuovo livello diventa la norma, e il raccolto dell\'anno dopo non è una novità', function () {
    $e = SeriesAnomaly::evaluate('ndvi', sr_points(400, fn($d) => $d < 200 ? 0.6 : 0.2));
    assert_same(0, end($e)['sign']);
    assert_same(6, count(array_filter($e, fn($p) => $p['sign'] === -1)));
    // Raccolto: giù per 25 giorni a metà di ogni anno. Il primo sorprende, gli altri no.
    $harvest = sr_events('ndvi', sr_points(1095, fn($d) => ($d % 365) >= 160 && ($d % 365) < 185 ? 0.2 : 0.6));
    assert_same(['2023'], array_values(array_unique(array_map(fn($x) => substr($x['from'], 0, 4), $harvest))));
});

test('serie: un anno dopo l\'incendio l\'atteso non si gonfia, e l\'acqua non scende sotto zero', function () {
    $e = SeriesAnomaly::evaluate('nbr', sr_points(800, fn($d) => $d < 380 ? 0.45 : ($d < 420 ? -0.2 : 0.3)));
    foreach (array_slice($e, 145) as $p) {
        assert_true($p['high'] - $p['low'] < 1.0, "{$p['date']}: {$p['low']} … {$p['high']}");
    }
    $w = SeriesAnomaly::evaluate('water', sr_points(200, fn($d) => 0.001, 0.0005));
    assert_same(0, end($w)['low']);
});

test('serie: la sensibilità cambia ciò che si segnala', function () {
    $points = sr_points(400, fn($d) => $d < 300 ? 0.5 : 0.41, 0.004);
    assert_same([0, 1], [count(sr_events('ndvi', $points, 'normal')), count(sr_events('ndvi', $points, 'high'))]);
});

test('serie: valori con la loro unità', function () {
    assert_same('−9,4 dB', SeriesAnomaly::format('vv', -9.4));
    assert_same('12%', SeriesAnomaly::format('water', 0.12));
    assert_same('0,31', SeriesAnomaly::format('ndvi', 0.312));
});

function sr_study(?array $bbox = [14.0, 37.0, 14.01, 37.01]): array
{
    return Study::find(Study::create('Serie ' . bin2hex(random_bytes(3)), null, $bbox, null));
}

/** Servizio finto: un passaggio ogni 5 giorni, bruciato dal giorno $fire. */
function sr_with_stub(callable $fn, ?string $fire = null): array
{
    $sent = [];
    PythonServiceClient::$stub = function (string $path, array $p) use (&$sent, $fire): array {
        $sent[] = [$path, $p];
        if ($path === '/monitor/series/estimate') {
            return ['units' => 12.5, 'days' => 100, 'res_m' => 20, 'width' => 50, 'height' => 50];
        }
        $points = [];
        for ($t = strtotime($p['date_from'] . ' UTC'); $t <= strtotime($p['date_to'] . ' UTC'); $t += 86400) {
            if (intdiv($t, 86400) % 5) {
                continue;
            }
            $date = gmdate('Y-m-d', $t);
            $burnt = $fire && $date >= $fire;
            $points[] = ['date' => $date, 'valid' => intdiv($t, 86400) % 15 ? 1000 : 300, 'values' => $p['sensors'][0] === 's2'
                ? ['ndvi' => $burnt ? 0.2 : 0.6, 'nbr' => $burnt ? 0.0 : 0.5, 'ndmi' => $burnt ? -0.1 : 0.2, 'water' => 0.0] : ['vv' => -9.0, 'vh' => -15.0]]
                + ($p['sensors'][0] === 's1' ? ['orbit' => intdiv($t, 86400) % 10 ? 44 : 117] : []);
        }
        return ['points' => [$p['sensors'][0] => $points]];
    };
    try {
        $fn($sent);
    } finally {
        PythonServiceClient::$stub = null;
    }
    return $sent;
}

test('serie: creazione a blocchi di un anno, orbite radar separate, nuvole scartate', function () {
    $study = sr_study();
    $sent = sr_with_stub(function () use ($study, &$id) {
        $id = AreaSeries::run(['study_id' => $study['id'], 'area' => 'study', 'sensors' => ['s1', 's2', 'x'], 'years' => 2])['series_id'];
    });
    $s = AreaSeries::find($id);
    assert_same(['s2', 's1'], $s['sensors']);
    assert_same('Area dello studio', $s['name']);
    assert_true(count($sent) >= 4 && count($sent) <= 6, 'blocchi: ' . count($sent));
    foreach ($sent as [, $p]) {
        assert_true((strtotime($p['date_to']) - strtotime($p['date_from'])) / 86400 < 366);
    }
    assert_same(gmdate('Y-m-d'), $s['synced']['s1']);
    $a = AreaSeries::analyse($s);
    assert_same([44, 117], array_values(array_unique(array_filter(array_column($a['tracks'], 'orbit')))));
    assert_true($a['passes'][0]['used'] < $a['passes'][0]['read']);
    assert_same([], $a['events']);
    $csv = explode("\n", trim(AreaSeries::csv($s)));
    assert_same('data,sensore,orbita,area_leggibile,ndvi,nbr,ndmi,water,vv,vh', $csv[0]);
    assert_same(count(AreaSeries::points($id)), count($csv) - 1);
});

test('serie: l\'aggiornamento rilegge solo gli ultimi giorni e non duplica', function () {
    $study = sr_study();
    sr_with_stub(function () use ($study, &$id) {
        $id = AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 1])['series_id'];
    });
    $before = count(AreaSeries::points($id));
    $sent = sr_with_stub(fn() => AreaSeries::run(['study_id' => $study['id'], 'series_id' => $id]));
    assert_same(1, count($sent));
    assert_same(gmdate('Y-m-d', strtotime(gmdate('Y-m-d') . ' UTC') - 10 * 86400), $sent[0][1]['date_from']);
    assert_same($before, count(AreaSeries::points($id)));
    assert_throws(InvalidArgumentException::class, fn() => AreaSeries::run(['study_id' => $study['id'] + 1, 'series_id' => $id]), 'non trovata');
});

test('serie: la sorvegliata avvisa una volta sola, con tutti gli indici insieme', function () {
    $study = sr_study();
    sr_with_stub(function () use ($study, &$id) {
        $id = AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 1, 'watch' => true, 'name' => 'Bosco'])['series_id'];
    });
    $db = Database::get();
    // Venti giorni dopo, con un incendio di dodici giorni fa.
    $db->exec("UPDATE area_series SET next_run_at = NULL, synced_json = json_object('s2', date('now', '-20 days')) WHERE id = $id");
    $alerts = fn() => array_values(array_filter(array_column($db->query("SELECT message FROM alerts WHERE study_id = {$study['id']}")->fetchAll(), 'message')));
    $log = [];
    $fire = gmdate('Y-m-d', time() - 12 * 86400);
    sr_with_stub(function () use (&$log, $db, $id) {
        AreaSeries::runDue(function (string $line) use (&$log) { $log[] = $line; });
        assert_same([], array_filter(AreaSeries::due(), fn($s) => $s['id'] === $id), 'prossimo giro fra due giorni');
        $db->exec("UPDATE area_series SET next_run_at = NULL WHERE id = $id");
        AreaSeries::runDue(fn() => null);
    }, $fire);
    assert_same(1, count($alerts()), implode(' | ', $log));
    assert_true(str_contains($alerts()[0], 'Serie "Bosco"') && str_contains($alerts()[0], 'NBR sceso') && str_contains($alerts()[0], 'NDVI sceso'), $alerts()[0]);
});

test('serie: tre errori di fila diventano un alert, senza perdere i punti', function () {
    $study = sr_study();
    sr_with_stub(function () use ($study, &$id) {
        $id = AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 1, 'watch' => true])['series_id'];
    });
    $db = Database::get();
    $before = count(AreaSeries::points($id));
    PythonServiceClient::$stub = fn() => throw new PythonServiceException('quota esaurita');
    try {
        for ($i = 0; $i < 4; $i++) {
            $db->exec("UPDATE area_series SET next_run_at = NULL WHERE id = $id");
            AreaSeries::runDue(fn() => null);
        }
    } finally {
        PythonServiceClient::$stub = null;
    }
    assert_same([4, 'quota esaurita', $before], [AreaSeries::find($id)['fail_count'], AreaSeries::find($id)['last_error'], count(AreaSeries::points($id))]);
    assert_same(1, (int) $db->query("SELECT COUNT(*) FROM alerts WHERE study_id = {$study['id']}")->fetchColumn());
});

test('serie: errori di creazione, e niente serie vuote', function () {
    $study = sr_study();
    assert_throws(InvalidArgumentException::class, fn() => AreaSeries::validate($study, ['sensors' => []]), 'sensore');
    assert_throws(InvalidArgumentException::class, fn() => AreaSeries::validate($study, ['area' => 'zone:999999', 'sensors' => ['s2']]), 'Area non trovata');
    assert_throws(InvalidArgumentException::class, fn() => AreaSeries::validate(sr_study(null), ['sensors' => ['s2']]), 'Area non trovata');
    PythonServiceClient::$stub = fn() => ['points' => ['s2' => []]];
    try {
        assert_throws(RuntimeException::class, fn() => AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 1]), 'Nessun passaggio');
    } finally {
        PythonServiceClient::$stub = null;
    }
    assert_same([], AreaSeries::forStudy((int) $study['id']));
});

/** Alert di uno studio, dal più vecchio. */
function sr_alerts(array $study): array
{
    return array_column(Database::get()->query("SELECT message FROM alerts WHERE study_id = {$study['id']} ORDER BY id")->fetchAll(), 'message');
}

function sr_cron(int $id): void
{
    Database::get()->exec("UPDATE area_series SET next_run_at = NULL WHERE id = $id");
    AreaSeries::runDue(fn() => null);
}

test('serie: attivando la sorveglianza o cambiando sensibilità non si avvisa di ciò che si vede già', function () {
    $study = sr_study();
    $fire = gmdate('Y-m-d', time() - 200 * 86400);
    sr_with_stub(function () use ($study, &$id) {
        $id = AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 2])['series_id'];
        assert_true(count(AreaSeries::analyse(AreaSeries::find($id))['events']) > 0, 'la prova non ha anomalie');
        foreach (['normal', 'high', 'low', 'high'] as $sensitivity) {
            AreaSeries::setWatch($id, true, $sensitivity);
            sr_cron($id);
        }
    }, $fire);
    assert_same(['high', true], [AreaSeries::find($id)['sensitivity'], AreaSeries::find($id)['watch']]);
    assert_same([], sr_alerts($study));
    assert_same([$study['title']], array_column(array_filter(AreaSeries::watchedWithStudy(), fn($s) => $s['id'] === $id), 'study_title'));
    assert_throws(InvalidArgumentException::class, fn() => AreaSeries::setWatch($id, true, 'boh'), 'Sensibilità');
});

test('serie: un passaggio arrivato in ritardo conferma e avvisa, anche se è di prima', function () {
    $study = sr_study();
    $fire = gmdate('Y-m-d', time() - 7 * 86400);
    $hide = true;
    // Un passaggio ogni due giorni. Il giorno della creazione se ne vede uno solo
    // bruciato: gli altri entrano in catalogo dopo, con la loro data. Il conto
    // vale per tutte le richieste: la serie si chiede a pezzi, e nei giorni in
    // cui l'ultimo pezzo aveva un passaggio la prova falliva.
    $burnt = 0;
    PythonServiceClient::$stub = function (string $path, array $p) use (&$hide, &$burnt, $fire) {
        $points = [];
        for ($t = strtotime($p['date_from'] . ' UTC'); $t <= strtotime($p['date_to'] . ' UTC'); $t += 86400) {
            $date = gmdate('Y-m-d', $t);
            if (intdiv($t, 86400) % 2 || ($date >= $fire && $burnt++ && $hide)) {
                continue;
            }
            $points[] = ['date' => $date, 'valid' => 1000, 'values' => ['ndvi' => 0.6, 'nbr' => $date >= $fire ? 0.0 : 0.5, 'ndmi' => 0.2, 'water' => 0.0]];
        }
        return ['points' => ['s2' => $points]];
    };
    try {
        $id = AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 1, 'watch' => true])['series_id'];
        assert_same([], AreaSeries::analyse(AreaSeries::find($id))['events']);
        $hide = false;
        sr_cron($id);
        assert_true(AreaSeries::analyse(AreaSeries::find($id))['events'][0]['confirmed'] < gmdate('Y-m-d'));
        sr_cron($id);
    } finally {
        PythonServiceClient::$stub = null;
    }
    assert_same(1, count(sr_alerts($study)));
});

test('serie: creazione interrotta a metà, detta e ripresa senza avvisi sulla storia', function () {
    $study = sr_study();
    $calls = 0;
    sr_with_stub(function () use ($study, &$calls) {
        $all = PythonServiceClient::$stub;
        PythonServiceClient::$stub = function (...$a) use ($all, &$calls) {
            if (++$calls === 2) {
                throw new PythonServiceException('quota esaurita.');
            }
            return $all(...$a);
        };
        assert_throws(RuntimeException::class, fn() => AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 2, 'watch' => true]), 'si completa con');
        [$series] = AreaSeries::forStudy((int) $study['id']);
        assert_same(null, $series['alerted']);
        sr_cron($series['id']);
        assert_true(AreaSeries::find($series['id'])['alerted'] !== null);
    }, gmdate('Y-m-d', time() - 60 * 86400));
    assert_same([], sr_alerts($study));
});

test('serie: un aggiornamento a mano riuscito cancella l\'errore del cron', function () {
    $study = sr_study();
    sr_with_stub(function () use ($study) {
        $id = AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 1, 'watch' => true])['series_id'];
        Database::get()->exec("UPDATE area_series SET fail_count = 3, last_error = 'quota' WHERE id = $id");
        AreaSeries::run(['study_id' => $study['id'], 'series_id' => $id]);
        assert_same([0, null], [AreaSeries::find($id)['fail_count'], AreaSeries::find($id)['last_error']]);
    });
    assert_true(str_contains(sr_alerts($study)[0], 'di nuovo riuscito'));
});

test('serie: studio eliminato durante l\'aggiornamento, il giro continua', function () {
    $study = sr_study();
    sr_with_stub(function () use ($study, &$id) {
        $id = AreaSeries::run(['study_id' => $study['id'], 'sensors' => ['s2'], 'years' => 1, 'watch' => true])['series_id'];
    });
    Database::get()->exec("UPDATE area_series SET fail_count = 2, next_run_at = NULL WHERE id = $id");
    PythonServiceClient::$stub = function () use ($study) {
        Study::delete((int) $study['id']);
        throw new PythonServiceException('guasto');
    };
    try {
        $log = [];
        AreaSeries::runDue(function (string $l) use (&$log) { $log[] = $l; });
    } finally {
        PythonServiceClient::$stub = null;
    }
    assert_true(str_contains(implode($log), 'eliminata nel frattempo'), implode($log));
});

test('serie: frasi con numeri che si distinguono, e l\'acqua che spiega gli altri indici', function () {
    $e = ['metric' => 'water', 'sign' => 1, 'from' => '2025-01-08', 'confirmed' => '2025-01-13', 'value' => 0.2690, 'expected' => 0.2660];
    assert_true(str_starts_with(SeriesAnomaly::sentence($e), 'Acqua salita a 26,9%, attesa al massimo 26,6%'), SeriesAnomaly::sentence($e));
    $e = ['metric' => 'nbr', 'sign' => -1, 'value' => -0.24, 'expected' => 0.16] + $e;
    assert_true(str_contains(SeriesAnomaly::sentence($e), 'NBR sceso a −0,24, atteso almeno 0,16') && !str_contains(SeriesAnomaly::sentence($e), 'acqua'));
    assert_true(str_contains(SeriesAnomaly::sentence($e, true), 'livello'));
});

test('aree: studio, zone, ultima ripresa; il rettangolo si allarga in metri', function () {
    $study = sr_study();
    StudyZone::create((int) $study['id'], 'Bosco', [[14.0, 37.0], [14.002, 37.0], [14.0, 37.002]]);
    $areas = StudyArea::choices($study);
    assert_same(2, count($areas));
    assert_true(abs($areas['study']['km2'] - 0.989) < 0.01, (string) $areas['study']['km2']);
    assert_same('Zona: Bosco', end($areas)['name']);
    $none = sr_study(null);
    assert_same([], StudyArea::choices($none));
    cu_capture((int) $none['id']);
    assert_same(['capture'], array_keys(StudyArea::choices($none)));
    [$w, $h] = ImageGrid::ground(StudyArea::grow([14.0, 37.0, 14.01, 37.01], 500));
    [$w0, $h0] = ImageGrid::ground([14.0, 37.0, 14.01, 37.01]);
    assert_true(abs($w - $w0 - 1000) < 5 && abs($h - $h0 - 1000) < 5, "$w $h");
});
