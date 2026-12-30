<?php
// Rapporti: limiti dei campi, contenuto del documento, edizioni emesse.
// Usa sr_study, cu_capture, cs_plane, cs_fire e cs_scan.

function rp_study(): array
{
    $study = sr_study([14.0, 37.0, 14.004, 37.003]);
    $s = (int) $study['id'];
    cu_capture($s);
    AircraftLog::record($s, [cs_plane()], strtotime('2026-12-20 10:00 UTC'));
    Hotspots::store($s, [cs_fire('2026-12-20T01:00:00Z')]);
    cs_scan($study);
    return $study;
}

test('rapporto: si salva solo ciò che è valido e dello studio', function () {
    $study = rp_study();
    $foreign = cu_capture(cu_study());
    $id = IntelReport::create($study);
    $own = IntelReport::find($id)['content']['captures'];
    assert_same(1, count($own));
    $r = IntelReport::save($id, ['title' => ' Attività nel porto ', 'tlp' => 'TLP:VIOLA', 'from' => '2026-02-30', 'to' => '2026-12-31', 'captures' => [$own[0], $foreign, '1; DROP'], 'sections' => ['ships', 'altro'],
        'judgments' => [['text' => 'Due navi in più.', 'probability' => 'likely', 'confidence' => 'high', 'basis' => 'Radar'], ['text' => '  '], ['text' => 'x', 'probability' => ['a'], 'confidence' => 'boh'], 'niente'],
        'ratings' => ['firms' => 'B3', 'adsb' => 'Z9', 'altro' => 'A1'], 'summary' => str_repeat('à', 9000)]);
    $c = $r['content'];
    assert_same(['Attività nel porto', 'TLP:AMBER', null, '2026-12-31', $own, ['ships'], ['firms' => 'B3'], false], [$r['title'], $c['tlp'], $c['from'], $c['to'], $c['captures'], $c['sections'], $c['ratings'], $c['coordinates']]);
    assert_same([['likely', 'high'], ['likely', 'moderate']], array_map(fn($j) => [$j['probability'], $j['confidence']], $c['judgments']));
    assert_same(8000, mb_strlen($c['summary']));
    // Niente si scarta in silenzio.
    assert_throws(InvalidArgumentException::class, fn() => IntelReport::save($id, ['title' => 'x', 'judgments' => [['text' => ' ', 'basis' => 'Radar']]]), 'Si basa su');
    $many = array_map(fn($i) => cu_capture((int) $study['id'], [], 'upload', $i), range(2, 22));
    assert_throws(InvalidArgumentException::class, fn() => IntelReport::save($id, ['title' => 'x', 'captures' => $many]), 'Al massimo 20');
    assert_same('Attività nel porto', IntelReport::find($id)['title']);
    assert_throws(InvalidArgumentException::class, fn() => IntelReport::save($id, ['title' => '']), 'titolo');
    assert_throws(InvalidArgumentException::class, fn() => IntelReport::save($id, ['title' => 'x', 'from' => '2026-03-01', 'to' => '2026-02-01']), 'periodo');
});

test('rapporto: documento a sé, senza coordinate né codice estraneo', function () {
    $study = rp_study();
    $id = IntelReport::create($study);
    $base = ['title' => 'Porto <script>alert(1)</script>', 'captures' => IntelReport::find($id)['content']['captures'], 'sections' => array_keys(ReportVocabulary::SECTIONS), 'tlp' => 'TLP:RED',
        'judgments' => [['text' => 'È "attivo" & cresce', 'probability' => 'very_likely', 'confidence' => 'low', 'basis' => '']]];
    IntelReport::save($id, $base);
    $html = ReportDocument::render(IntelReport::find($id));
    assert_true(!str_contains($html, '<script'));
    preg_match_all('/<img[^>]*src="([^"]{0,30})/', $html, $images);
    assert_same(['data:image/jpeg;base64,'], array_values(array_unique(array_map(fn($src) => substr($src, 0, 23), $images[1]))));
    foreach (['Molto probabile (80-95%)', 'Fiducia bassa', 'class="draft"', 'TLP:RED', 'LOCKHEED C-130J', '10-50 MW', 'Contiene dati Copernicus Sentinel', 'ODbL', 'NASA FIRMS', Custody::files($base['captures'][0])[0]['sha256']] as $text) {
        assert_true(str_contains($html, $text), "manca: $text");
    }
    assert_true(!preg_match('/\b37[.,]0\d|\b14[.,]0\d/', $html), 'coordinate non richieste');
    // Né ciò che le farebbe ritrovare in un archivio pubblico.
    foreach (['12,5 MW', 'NOAA-20', '33fd01', 'MM62303', 'IAM1234', '01:00', '05:10', '10:00'] as $trace) {
        assert_true(!str_contains($html, $trace), "riporta al posto: $trace");
    }
    IntelReport::save($id, ['coordinates' => true] + $base);
    $html = ReportDocument::render(IntelReport::find($id));
    assert_true(str_contains($html, '37.00500, 14.00500') || str_contains($html, '37.0050, 14.0050'));
    assert_true(str_contains($html, '12,5 MW') && str_contains($html, 'MM62303 / 33fd01') && str_contains($html, '05:10 UTC'));
    // Solo le fonti scelte, e solo il periodo scelto.
    IntelReport::save($id, ['sections' => ['timeline'], 'from' => '2026-12-01'] + $base);
    $html = ReportDocument::render(IntelReport::find($id));
    assert_true(!str_contains($html, 'C30J') && !str_contains($html, 'Punti di calore: '), 'fonti lasciate fuori');
    assert_true(str_contains($html, 'Nessun evento nel periodo.'));
    // Ciò che manca si dice, distinguendo chi non ha visto niente da chi non è stato consultato.
    IntelReport::save($id, ['from' => '2026-12-22'] + $base);
    $html = ReportDocument::render(IntelReport::find($id));
    assert_true(str_contains($html, 'Senza risultati nel periodo: punti di calore, aerei con transponder, navi dal radar.') && str_contains($html, 'consultate senza risultati: serie Sentinel.'));
});

test('rapporto: l\'edizione emessa non cambia più e lascia l\'impronta nel registro', function () {
    $study = rp_study();
    $id = IntelReport::create($study);
    assert_throws(InvalidArgumentException::class, fn() => IntelReport::issue($id), 'Manca ancora');
    IntelReport::save($id, ['title' => 'Prima', 'summary' => 'Sintesi', 'tlp' => 'TLP:GREEN']);
    $one = IntelReport::issue($id);
    IntelReport::save($id, ['title' => 'Seconda', 'summary' => 'Altra sintesi']);
    $two = IntelReport::issue($id);
    assert_same([1, 2], [$one['number'], $two['number']]);
    $file = Config::storageRoot() . '/' . $one['paths']['html'];
    assert_same($one['sha256'], hash_file('sha256', $file));
    assert_true(str_contains(file_get_contents($file), 'Prima') && !str_contains(file_get_contents($file), 'class="draft"'));
    $log = Custody::entries(['study_id' => (int) $study['id'], 'event' => 'issued']);
    assert_same([$two['sha256'], $one['sha256']], array_column($log, 'sha256'));
    assert_true(in_array(json_encode($one['paths']), ResultFiles::all((int) $study['id']), true));
    IntelReport::delete($id);
    assert_true(!is_file($file) && IntelReport::find($id) === null);
    assert_same(2, count(Custody::entries(['study_id' => (int) $study['id'], 'event' => 'issued'])), 'il registro resta');
});

test('rapporto: le etichette nate dal nome di un file non portano fuori la posizione', function () {
    foreach (['T33SVB_20260301T095031' => '…_20260301T095031', 'drone 37.50213, 15.08719 mattina' => 'drone …, … mattina', 'N 37°30\'12" E 15°05\'14"' => 'N … …',
        '33S VB 12345 67890' => '…', 'Sentinel-2 del 01/03/2026, 09:50 UTC (orbita 36, discendente)' => 'Sentinel-2 del 01/03/2026'] as $in => $out) {
        assert_same($out, ReportDocument::withoutPlace($in));
    }
    // Il resto non si tocca.
    foreach (['Porto, banchina 12', 'Ripresa del 01/03/2026', 'Aumento del 3,5% in 2 mesi', '0,304 m/pixel', 'B737-800 e C-130J', 'Edizione 2 delle 14:30'] as $same) {
        assert_same($same, ReportDocument::withoutPlace($same));
    }
});

test('rapporto: tante immagini non riempiono la memoria', function () {
    $study = sr_study([14.0, 37.0, 14.004, 37.003]);
    $ids = array_map(fn($i) => cu_capture((int) $study['id'], [], 'upload', $i), range(1, 20));
    $noise = imagecreatetruecolor(1600, 1200);
    mt_srand(1);
    for ($i = 0; $i < 60000; $i++) {
        imagefilledrectangle($noise, $x = mt_rand(0, 1600), $y = mt_rand(0, 1200), $x + 9, $y + 9, mt_rand(0, 0xffffff));
    }
    foreach ($ids as $id) {
        imagepng($noise, Config::storageRoot() . '/' . Capture::find($id)['relative_path']);
    }
    unset($noise);
    $r = IntelReport::create($study);
    IntelReport::save($r, ['title' => 'Tante', 'summary' => 's', 'captures' => $ids, 'sections' => []]);
    $report = IntelReport::find($r);
    gc_collect_cycles();
    memory_reset_peak_usage();
    $base = memory_get_usage();
    $file = fopen(Config::storageRoot() . '/tante.html', 'w+');
    ReportDocument::write($file, $report);
    $size = ftell($file);
    $peak = memory_get_peak_usage() - $base;
    assert_true($size > 6e6, "documento di $size byte");
    assert_true($peak < 40e6, "picco di $peak byte per un documento di $size");
    unlink(Config::storageRoot() . '/tante.html');
});

test('rapporto: un\'edizione ritoccata si scopre, anche con la riga del database', function () {
    $study = rp_study();
    $s = (int) $study['id'];
    $id = IntelReport::create($study);
    IntelReport::save($id, ['title' => 'Integro', 'summary' => 'Sintesi']);
    $issue = IntelReport::issue($id);
    $file = Config::storageRoot() . '/' . $issue['paths']['html'];
    $check = fn() => ReportIssues::verify(ReportIssues::find((int) $issue['id']));
    assert_same('ok', $check());
    $true = file_get_contents($file);
    file_put_contents($file, str_replace('Sintesi', 'Altro', $true));
    Database::get()->prepare('UPDATE report_issues SET sha256 = :h WHERE id = :i')->execute([':h' => hash_file('sha256', $file), ':i' => $issue['id']]);
    assert_same(['altered', 'altered'], [$check(), $check()]);
    assert_same(1, count(Custody::entries(['study_id' => $s, 'event' => 'altered'])), 'si annota una volta sola');
    assert_true(Custody::problems() >= 1);
    assert_same(1, CustodyCheck::verifyAll(['study_id' => $s])['altered']);
    file_put_contents($file, $true);
    Database::get()->prepare('UPDATE report_issues SET sha256 = :h WHERE id = :i')->execute([':h' => $issue['sha256'], ':i' => $issue['id']]);
    assert_same('ok', $check());
    assert_same(1, count(Custody::entries(['study_id' => $s, 'event' => 'restored'])));
    // Eliminarlo, da solo o con lo studio, resta nel registro.
    IntelReport::issue($id);
    Study::delete($s);
    $gone = array_filter(Custody::entries(['study_id' => $s, 'event' => 'deleted']), fn($e) => str_starts_with((string) $e['detail'], 'Rapporto, edizione'));
    assert_same(2, count($gone));
    assert_true(in_array($issue['sha256'], array_column($gone, 'sha256'), true));
});

test('rapporto: le colonne non spezzano le parole, e una fonte ha il suo nome', function () {
    $study = rp_study();
    $long = 'S2A_MSIL2A_20240503T173911_N0510_R098_T13SEA';
    $id = IntelReport::create($study);
    $cap = cu_capture((int) $study['id'], ['attribution' => 'USDA NAIP'], 'upload', 3);
    Database::get()->prepare('UPDATE captures SET label = :l WHERE id = :id')->execute([':l' => $long, ':id' => $cap]);
    IntelReport::save($id, ['title' => 'x', 'captures' => [$cap], 'sections' => array_keys(ReportVocabulary::SECTIONS), 'coordinates' => true]);
    $html = ReportDocument::render(IntelReport::find($id));
    assert_true(str_contains($html, "<td class=\"long\">$long</td>"), 'solo ciò che non entra va a capo ovunque');
    assert_true(str_contains($html, '<td>Altre fonti con attribuzione: USDA NAIP</td>'));
});
