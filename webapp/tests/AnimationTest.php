<?php
// Animazioni: scelta delle riprese, misure, file, richieste a pezzi.
// Usa cs_stub (CrossSourcesTest), sr_study, cu_capture e cu_png.

/** Composizione finta: scrive tre file veri. */
function an_reply(array &$sent): callable
{
    return function (string $path, array $p) use (&$sent): array {
        $sent[] = [$path, $p];
        if ($path === '/sources/archive') {
            $frames = [];
            foreach ([['2001-07-01', []], ['2004-07-15', ['2004-07-15', '2004-07-31']]] as [$date, $merged]) {
                $file = 'processed/' . bin2hex(random_bytes(6)) . '.png';
                file_put_contents(Config::storageRoot() . '/' . $file, cu_png(8, 8));
                $frames[] = ['date' => $date, 'platform' => 'landsat-7', 'label' => substr($date, 0, 4), 'bad' => 0.0, 'merged' => $merged, 'path' => $file];
            }
            return ['frames' => $frames, 'missing' => ['2002', '2003'], 'errors' => [], 'credit' => 'Landsat: USGS'];
        }
        foreach ($p['frames'] as $f) {
            foreach (array_filter([$f['path'], $f['strip']]) as $file) {
                assert_true(is_file(Config::storageRoot() . '/' . $file), "manca $file");
            }
        }
        $dir = 'results/' . bin2hex(random_bytes(6));
        mkdir(Config::storageRoot() . '/' . $dir, 0775, true);
        $paths = [];
        foreach (['gif' => 'animazione.gif', 'mp4' => 'animazione.mp4', 'cover' => 'copertina.jpg'] as $k => $name) {
            file_put_contents(Config::storageRoot() . "/$dir/$name", $k);
            $paths[$k] = "$dir/$name";
        }
        return ['paths' => $paths, 'width' => $p['width'], 'height' => $p['height'], 'steadied' => $p['steady'] ? [true, false] : [], 'bytes' => ['gif' => 3, 'mp4' => 3, 'cover' => 5]];
    };
}

test('animazione dalle riprese: ordine per data, area comune, scritte su ogni immagine', function () {
    $study = sr_study([14.0, 37.0, 14.004, 37.003]);
    $s = (int) $study['id'];
    $late = cu_capture($s);
    $early = cu_capture($s, [], 'upload', 2);
    Database::get()->exec("UPDATE captures SET capture_date = '2020-05-01' WHERE id = $early");
    $sent = [];
    $id = cs_stub(an_reply($sent), fn() => Animation::run(['study_id' => $s, 'source' => 'captures', 'capture_ids' => [$late, $early], 'area' => 'study', 'seconds' => 99]))['animation_id'];
    [, $p] = $sent[0];
    assert_same([Capture::find($early)['relative_path'], Capture::find($late)['relative_path']], array_column($p['frames'], 'path'));
    assert_same([0.0, 1.0], array_map('floatval', array_column($p['frames'], 'at')));
    assert_same([5.0, 0, 0, true], [(float) $p['seconds'], $p['width'] % 2, $p['height'] % 2, $p['steady']]);
    foreach ($p['frames'] as $f) {
        assert_true(!is_file(Config::storageRoot() . '/' . $f['strip']), 'le scritte sono file temporanei');
    }
    $a = Animation::find($id);
    assert_same(['Dal 01/05/2020 al 01/03/2026', 2, '2020-05-01', '2026-03-01', 1], [$a['title'], $a['info']['frames'], $a['info']['from'], $a['info']['to'], $a['info']['steadied']]);
    assert_same([$a['paths']], array_map(fn($j) => json_decode($j, true), ResultFiles::all($s)), 'fra i file dello studio');
    // Senza data una ripresa viene per ultima e non falsa la barra del tempo.
    $undated = cu_capture($s, [], 'upload', 3);
    Database::get()->exec("UPDATE captures SET capture_date = NULL WHERE id = $undated");
    $sent = [];
    $b = Animation::find(cs_stub(an_reply($sent), fn() => Animation::run(['study_id' => $s, 'source' => 'captures', 'capture_ids' => [$undated, $late, $early], 'area' => 'study']))['animation_id']);
    assert_same([0.0, 1.0, null], array_map(fn($v) => $v === null ? null : (float) $v, array_column($sent[0][1]['frames'], 'at')));
    assert_same('Dal 01/05/2020 al 01/03/2026', $b['title']);
    Animation::rename($id, '  Porto  ');
    assert_same('Porto', Animation::find($id)['title']);
    assert_throws(InvalidArgumentException::class, fn() => Animation::rename($id, ' '), 'Titolo');
    $dir = dirname(Config::storageRoot() . '/' . $a['paths']['gif']);
    Study::delete($s);
    assert_true(!is_dir($dir), 'con lo studio se ne vanno i file');
});

test('animazione: riprese di un altro posto o troppo poche si rifiutano', function () {
    $s = (int) sr_study([14.0, 37.0, 14.004, 37.003])['id'];
    $here = cu_capture($s);
    $away = cu_capture($s, ['bbox' => [20.0, 50.0, 20.004, 50.003]]);
    $run = fn(array $ids) => Animation::run(['study_id' => $s, 'source' => 'captures', 'capture_ids' => $ids, 'area' => 'study']);
    assert_throws(InvalidArgumentException::class, fn() => $run([$here, $away]), 'non copre');
    $far = cu_capture($s, ['bbox' => [21.0, 50.0, 21.004, 50.003]], 'upload', 2);
    assert_throws(InvalidArgumentException::class, fn() => $run([$here, $away, $far]), '2 riprese non coprono');
    assert_throws(InvalidArgumentException::class, fn() => $run([$here]), 'almeno due');
    assert_throws(InvalidArgumentException::class, fn() => Animation::run(['study_id' => $s, 'source' => 'altro']), 'Fonte');
});

test('animazione dall\'archivio: area minima, immagini temporanee tolte, anni mancanti detti', function () {
    $study = sr_study();
    $sent = [];
    $run = function (array $p) use (&$sent, $study): array {
        return cs_stub(an_reply($sent), fn() => Animation::run($p + ['study_id' => $study['id'], 'source' => 'landsat', 'area' => 'study', 'from' => '2001-01-01', 'to' => '2004-12-31']));
    };
    $a = Animation::find($run(['months' => [6, 7, 7, 13]])['animation_id']);
    [[$path, $p], [, $q]] = $sent;
    assert_same(['/sources/archive', [6, 7], 'year'], [$path, $p['months'], $p['every']]);
    assert_true(min(ImageGrid::ground($p['bbox'])) >= 2990, 'tre chilometri almeno');
    assert_same([$p['width'], $p['height'], false], [$q['width'], $q['height'], $q['steady']]);
    assert_same(['Landsat dal 2001 al 2004', ['2002', '2003'], ['Landsat: USGS']], [$a['title'], $a['info']['missing'], $a['info']['credits']]);
    foreach ($q['frames'] as $f) {
        assert_true(!is_file(Config::storageRoot() . '/' . $f['path']));
    }
    assert_throws(InvalidArgumentException::class, fn() => $run(['from' => '2004-02-31']), 'periodo');
    assert_throws(InvalidArgumentException::class, fn() => $run(['from' => '2005-01-01']), 'periodo');
});

test('scritte: la striscia è larga quanto l\'immagine, anche con testi lunghi', function () {
    if (!ImageryAttribution::font()) {
        return;
    }
    foreach ([64, 480, 1600] as $w) {
        $im = imagecreatefromstring(Animation::strip($w, '01/05/2020 (3 passaggi uniti)', str_repeat('Copernicus Sentinel ', 6)));
        assert_same($w, imagesx($im));
        assert_true(imagesy($im) < 200);
    }
});

test('file a pezzi: gli intervalli chiesti dai lettori video', function () {
    assert_same(null, Animation::range('', 1000));
    assert_same(null, Animation::range('bytes=0-1,5-9', 1000), 'più intervalli: tutto il file');
    assert_same([0, 1], Animation::range('bytes=0-1', 1000));
    assert_same([500, 999], Animation::range('bytes=500-', 1000));
    assert_same([500, 999], Animation::range('bytes=500-5000', 1000));
    assert_same([900, 999], Animation::range('bytes=-100', 1000));
    [$from, $to] = Animation::range('bytes=1000-', 1000);
    assert_true($from > $to, 'oltre la fine');
    [$from, $to] = Animation::range('bytes=-0', 1000);
    assert_true($from > $to);
});
