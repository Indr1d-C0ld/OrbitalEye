<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

/** Animazioni di uno studio, dalle sue riprese o dagli archivi pubblici (vedi Animation). */
$studyId = (int) ($_GET['id'] ?? 0);
$study = $studyId ? Study::find($studyId) : null;
if (!$study) {
    http_response_code(404);
    exit('Studio non trovato');
}
$areas = StudyArea::choices($study);
$usable = Animation::usable($studyId);
$animations = Animation::forStudy($studyId);
$km2 = fn(float $v) => number_format($v, $v < 10 ? 2 : 0, ',', '.') . ' km²';
$months = ['gen', 'feb', 'mar', 'apr', 'mag', 'giu', 'lug', 'ago', 'set', 'ott', 'nov', 'dic'];

$pageTitle = $study['title'] . ' — Animazioni';
$activeNav = 'dashboard';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel" data-no-collapse>
  <a class="btn btn-sm" href="study.php?id=<?= $studyId ?>">← Torna allo studio</a>
</div>

<?php if (!$areas): ?>
  <div class="alert alert-warning">Questo studio non ha un'area, né zone, né riprese georiferite: indica l'area dello studio o scarica una ripresa per usare questa pagina.</div>
<?php endif; ?>

<div class="panel">
  <h2>Nuova animazione</h2>
  <p class="hint">Un video e una GIF con la data e la fonte scritte su ogni immagine. Dalle riprese dello studio, oppure dagli archivi pubblici, dove il programma sceglie da solo l'immagine più pulita di ogni anno o di ogni mese: non consuma la quota Copernicus.</p>
  <form id="animation-form">
    <div class="sentinel-form">
      <div class="field"><label for="nf-source">Immagini</label>
        <select id="nf-source" name="source"><?php foreach (Animation::SOURCES as $key => $name): ?><option value="<?= $key ?>"<?= $key === 'captures' && count($usable) < 2 ? ' disabled' : ($key === (count($usable) < 2 ? 'landsat' : 'captures') ? ' selected' : '') ?>><?= e($name) ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="nf-area">Area</label>
        <select id="nf-area" name="area"><?php foreach ($areas as $key => $a): ?><option value="<?= e($key) ?>"><?= e($a['name'] . ' (' . $km2($a['km2']) . ')') ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="nf-margin">Allarga di</label>
        <select id="nf-margin" name="margin_m"><?php foreach ([0, 0.1, 0.5, 1, 2, 5, 10, 20] as $k): ?><option value="<?= $k * 1000 ?>"><?= $k ? ($k < 1 ? $k * 1000 . ' m' : "$k km") . ' per lato' : 'niente' ?></option><?php endforeach; ?></select>
        <div class="hint" data-for="archive">L'area si allarga comunque a 3 km per lato con Landsat e a 1 km con Sentinel-2.</div></div>
      <div class="field"><label for="nf-seconds">Ogni immagine dura</label>
        <select id="nf-seconds" name="seconds"><?php foreach (['0.4' => '0,4 secondi', '0.8' => '0,8 secondi', '1.2' => '1,2 secondi', '2' => '2 secondi', '3' => '3 secondi'] as $v => $t): ?><option value="<?= $v ?>"<?= (string) $v === '1.2' ? ' selected' : '' ?>><?= $t ?></option><?php endforeach; ?></select></div>
      <div class="field"><label for="nf-side">Lato lungo</label>
        <select id="nf-side" name="side"><?php foreach (Animation::SIZES as $s): ?><option value="<?= $s ?>"<?= $s === 1080 ? ' selected' : '' ?>>fino a <?= $s ?> pixel</option><?php endforeach; ?></select></div>
      <div class="field"><label for="nf-title">Titolo</label><input type="text" id="nf-title" name="title" maxlength="120" placeholder="facoltativo"></div>
      <div class="field" data-for="archive"><label for="nf-every">Un'immagine</label>
        <select id="nf-every" name="every"><option value="year">all'anno</option><option value="month">al mese</option></select></div>
      <div class="field" data-for="archive"><label for="nf-from">Dal – al</label>
        <div class="date-pair"><input type="date" id="nf-from" name="from" min="1984-01-01" max="<?= gmdate('Y-m-d') ?>"><input type="date" id="nf-to" name="to" aria-label="Al" min="1984-01-01" max="<?= gmdate('Y-m-d') ?>" value="<?= gmdate('Y-m-d') ?>"></div></div>
      <div class="field"><label>Opzioni</label>
        <label class="checkbox-row"><input type="checkbox" name="fade" checked> Dissolvenza nel video</label>
        <label class="checkbox-row" data-for="captures"><input type="checkbox" name="steady" checked> Ferma i piccoli spostamenti <span class="info-tip" tabindex="0" data-tip="Le coordinate di due riprese possono differire di qualche metro, e nell'animazione il terreno tremerebbe: ogni immagine viene appoggiata sull'ultima confrontando i dettagli. Se una non si riconosce, resta dov'è.">?</span></label></div>
    </div>
    <div class="field" data-for="archive" style="margin-top:12px;"><label>Mesi <span class="info-tip" tabindex="0" data-tip="Con un'immagine all'anno conviene usare sempre la stessa stagione: altrimenti a cambiare sono le ombre e la vegetazione. Con dicembre, gennaio e febbraio si parla di un inverno solo, a cavallo di due anni. Nessun mese scelto vuol dire tutti.">?</span></label>
      <div class="tag-row"><?php foreach ($months as $i => $m): ?><label class="checkbox-row month"><input type="checkbox" name="months" value="<?= $i + 1 ?>"> <?= $m ?></label><?php endforeach; ?></div></div>
    <div class="field" data-for="captures" style="margin-top:12px;"><label>Riprese <span class="hint" id="nf-count" style="margin:0; text-transform:none;"></span></label>
      <?php if (count($usable) < 2): ?><div class="hint">Servono almeno due riprese con le coordinate.</div><?php endif; ?>
      <div class="scroll-box" style="max-height:260px;">
        <?php foreach ($usable as $u): ?>
          <label class="checkbox-row" style="text-transform:none; letter-spacing:normal;"><input type="checkbox" name="captures" value="<?= (int) $u['capture']['id'] ?>" checked> <?= $u['date'] ? format_date_it($u['date']) : 'data non nota' ?> — <?= e($u['label']) ?> <span class="hint" style="margin:0;"><?= e(Capture::sourceLabel($u['capture'])) ?></span></label>
        <?php endforeach; ?>
      </div></div>
    <div class="tag-row" style="margin-top:14px; align-items:center;"><button type="submit" class="btn btn-primary"<?= $areas ? '' : ' disabled' ?>>Crea l'animazione</button><span class="hint" id="animation-status" role="status"></span></div>
  </form>
</div>

<div class="panel">
  <h2>Animazioni (<?= count($animations) ?>)</h2>
  <?php if (!$animations): ?>
    <div class="empty-state"><div class="glyph">🎞</div><div>Ancora nessuna animazione.</div></div>
  <?php else: ?>
    <div class="animation-list">
      <?php foreach ($animations as $a): $i = $a['info']; $url = "api/animations.php?id={$a['id']}&amp;file="; ?>
        <article class="animation-card" id="animation-<?= $a['id'] ?>">
          <?php if (isset($a['paths']['mp4'])): ?>
            <video controls loop muted playsinline preload="none" poster="<?= $url ?>cover" width="<?= (int) $i['width'] ?>" height="<?= (int) $i['height'] ?>"><source src="<?= $url ?>mp4" type="video/mp4"></video>
          <?php else: ?>
            <img src="<?= $url ?>gif" alt="<?= e($a['title']) ?>" loading="lazy" width="<?= (int) $i['width'] ?>" height="<?= (int) $i['height'] ?>">
          <?php endif; ?>
          <h3><?= e($a['title']) ?></h3>
          <div class="hint"><?= e(Animation::SOURCES[$a['source']] ?? $a['source']) ?> · <?= e($i['area_name']) ?> · <?= (int) $i['frames'] ?> immagini · <?= (int) $i['width'] ?>×<?= (int) $i['height'] ?></div>
          <?php if ($i['missing']): ?><div class="hint">Senza un'immagine pulita: <?= e(implode(', ', array_slice($i['missing'], 0, 15))) . (count($i['missing']) > 15 ? '…' : '') ?></div><?php endif; ?>
          <?php if ($i['errors']): ?><div class="hint text-warning"><?= e(implode(' ', $i['errors'])) ?></div><?php endif; ?>
          <div class="hint"><?= e(implode(' · ', $i['credits'])) ?></div>
          <div class="tag-row" style="margin-top:10px;">
            <?php foreach (['mp4' => 'Video', 'gif' => 'GIF'] as $kind => $name): if (isset($a['paths'][$kind])): ?>
              <a class="btn btn-sm" href="<?= $url . $kind ?>&amp;download=1">⬇ <?= $name ?> (<?= StorageMaintenance::formatBytes((int) ($i['bytes'][$kind] ?? 0)) ?>)</a>
            <?php endif; endforeach; ?>
            <button type="button" class="btn btn-sm" data-rename="<?= $a['id'] ?>" data-title="<?= e($a['title']) ?>">Rinomina</button>
            <button type="button" class="btn btn-sm btn-danger" data-remove="<?= $a['id'] ?>" data-title="<?= e($a['title']) ?>">Elimina</button>
          </div>
          <?php $esriNoticeVisible = !empty($i['is_esri']); require __DIR__ . '/partials/esri_share_notice.php'; ?>
        </article>
      <?php endforeach; ?>
    </div>
  <?php endif; ?>
</div>

<script nonce="<?= Security::nonce() ?>">window.ANIMATION = <?= js_json(['studyId' => $studyId]) ?>;</script>
<?php foreach (['assets/js/page.js', 'assets/js/animation.js'] as $src): ?>
<script nonce="<?= Security::nonce() ?>" src="<?= $src ?>?v=<?= @filemtime(__DIR__ . '/' . $src) ?: time() ?>"></script>
<?php endforeach; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
