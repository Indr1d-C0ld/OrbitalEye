<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

/** Oggetti nel tempo: presenze e assenze di ogni oggetto, ripresa per ripresa (vedi ObjectHistory). */
$studyId = (int) ($_GET['id'] ?? 0);
$study = $studyId ? Study::find($studyId) : null;
if (!$study) {
    http_response_code(404);
    exit('Studio non trovato');
}
$group = isset(ObjectHistory::GROUPS[$_GET['group'] ?? '']) ? $_GET['group'] : 'aircraft';
$zones = array_column(array_filter(StudyZone::forStudy($studyId), fn($z) => $z['polygon']), null, 'id');
$zone = $zones[(int) ($_GET['zone'] ?? 0)] ?? null;
session_write_close(); // con centinaia di oggetti il calcolo dura qualche secondo
set_time_limit(120);
$h = ObjectHistory::forStudy($studyId, $group, $zone['polygon'] ?? null);

if (($_GET['format'] ?? '') === 'csv') {
    Csv::send(ObjectHistory::csv($h), "orbitaleye_oggetti_{$studyId}_$group.csv");
}

const SHOWN = 200;
$n = count($h['captures']);
$cell = [true => ['on', 'visto'], false => ['off', 'non c\'era']];
$dates = array_map(fn($c) => format_date_it($c['date']), $h['captures']);
$self = fn(array $p) => 'objects.php?' . http_build_query(['id' => $studyId, 'group' => $group] + ($zone ? ['zone' => $zone['id']] : []) + $p);

$pageTitle = $study['title'] . ' — Oggetti nel tempo';
$activeNav = 'dashboard';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel" data-no-collapse>
  <a class="btn btn-sm" href="study.php?id=<?= $studyId ?>">← Torna allo studio</a>
</div>

<div class="panel">
  <h2>Oggetti nel tempo</h2>
  <p class="hint">Ogni riga è un oggetto seguito di ripresa in ripresa: chi c'è sempre, chi è passato una volta, chi è arrivato per restare. "Lo stesso" vuol dire stesso posto e misure compatibili: due esemplari uguali che si danno il cambio, dall'alto, non si distinguono. Contano le riprese con le coordinate e con un rilevamento, corretto dalle tue verifiche.</p>
  <form method="get" class="sentinel-toolbar">
    <input type="hidden" name="id" value="<?= $studyId ?>">
    <label class="hint" for="of-group">Oggetti</label>
    <select id="of-group" name="group"><?php foreach (ObjectHistory::GROUPS as $k => [$name]): ?><option value="<?= $k ?>"<?= $k === $group ? ' selected' : '' ?>><?= e($name) ?></option><?php endforeach; ?></select>
    <?php if ($zones): ?>
      <label class="hint" for="of-zone">Dove</label>
      <select id="of-zone" name="zone"><option value="">tutta l'area</option><?php foreach ($zones as $z): ?><option value="<?= (int) $z['id'] ?>"<?= $zone && $zone['id'] === $z['id'] ? ' selected' : '' ?>><?= e($z['name']) ?></option><?php endforeach; ?></select>
    <?php endif; ?>
    <button type="submit" class="btn btn-sm">Mostra</button>
    <?php if ($h['tracks']): ?><span class="sentinel-actions"><a class="btn btn-sm" href="<?= e($self(['format' => 'csv'])) ?>">⬇ CSV</a></span><?php endif; ?>
  </form>

  <?php if ($n < 2): ?>
    <div class="alert alert-warning" style="margin-top:14px;">Servono almeno due riprese con le coordinate, una data e un rilevamento: ce <?= $n === 1 ? 'n\'è una' : 'ne sono 0' ?>. Lancia il rilevamento dalla pagina dello studio, in "Storico dell'area".</div>
  <?php elseif (!$h['tracks']): ?>
    <div class="alert alert-info" style="margin-top:14px;">Nessun oggetto di questo tipo nelle <?= $n ?> riprese con un rilevamento.</div>
  <?php else: ?>
    <?php if ($h['skipped']): ?><p class="hint">Si usano le <?= $n ?> riprese più recenti: <?= $h['skipped'] ?> più vecchie restano fuori.</p><?php endif; ?>
    <h3 style="margin-top:18px;">Arrivi e partenze</h3>
    <div class="table-responsive"><table>
      <thead><tr><th>Ripresa</th><th>Presenti</th><th>Arrivati</th><th>Rimasti</th><th>Andati via</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($h['captures'] as $k => $c): $f = $h['flow'][$k]; ?>
          <tr><td><a href="analyze_capture.php?id=<?= $c['id'] ?>"><?= $dates[$k] ?></a> <span class="hint"><?= e($c['label']) ?></span></td>
            <td><strong><?= $f['present'] ?></strong></td><td><?= $f['arrived'] ?? '—' ?></td><td><?= $f['stayed'] ?? '—' ?></td><td><?= $f['left'] ?? '—' ?></td>
            <td class="hint"><?= $c['verified'] ? '✓ verificata' : 'rilevamento automatico' ?></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>

    <h3 style="margin-top:22px;">Presenze</h3>
    <div class="hint series-legend"><span class="item"><span class="presence on"></span>visto</span><span class="item"><span class="presence off"></span>non c'era</span><span class="item"><span class="presence out"></span>non si sa <span class="info-tip" tabindex="0" data-tip="Il posto è fuori da quella ripresa, oppure i due rilevamenti non bastano a dirlo: soglie diverse, un falso già scartato, una verifica a metà. Non conta né come arrivo né come partenza.">?</span></span></div>
    <div class="table-responsive scroll-box presence-box"><table class="presence-table">
      <thead><tr><th>Oggetto</th><th>Misure</th><th>Visto</th><?php foreach ($dates as $d): ?><th class="presence-date"><span><?= $d ?></span></th><?php endforeach; ?><th>Prima e ultima volta</th><th>Posizione</th></tr></thead>
      <tbody>
        <?php foreach (array_slice($h['tracks'], 0, SHOWN) as $t): ?>
          <tr>
            <td><?= e($t['type'] ?: DetectionReview::CLASSES[$t['class']] ?? $t['class']) ?></td>
            <td><?= $t['size_m'] ? str_replace('.', ',', round($t['size_m'][0], 1) . ' × ' . round($t['size_m'][1], 1)) . ' m' : '—' ?></td>
            <td><?= $t['count'] ?> di <?= $t['looks'] ?></td>
            <?php foreach ($t['seen'] as $k => $s): [$class, $text] = $s === null ? ['out', 'non si sa'] : $cell[$s]; ?><td class="presence-cell"><span class="presence <?= $class ?>" title="<?= $dates[$k] ?>: <?= $text ?>"><span class="sr-only"><?= $text ?></span></span></td><?php endforeach; ?>
            <td><?= format_date_it($t['first']) ?><?= $t['last'] !== $t['first'] ? ' – ' . format_date_it($t['last']) : '' ?></td>
            <td class="mono"><?= sprintf('%.5F, %.5F', $t['lonlat'][1], $t['lonlat'][0]) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php if (count($h['tracks']) > SHOWN): ?><p class="hint">I primi <?= SHOWN ?> di <?= count($h['tracks']) ?>, dai più presenti: gli altri sono nel CSV.</p><?php endif; ?>
  <?php endif; ?>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
