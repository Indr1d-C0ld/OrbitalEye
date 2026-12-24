<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

$schedules = ScheduledDownload::allWithStudy();
$series = AreaSeries::watchedWithStudy();
$sources = SourceWatch::allWithStudy();

$pageTitle = 'Pianificazioni';
$activeNav = 'schedules';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';

$sourceLabel = ['sentinelhub' => 'Sentinel-2', 'sentinel1' => 'Sentinel-1 SAR', 'esri' => 'Esri World Imagery'];
$resultLabel = ['new' => '✓ nuova ripresa', 'duplicate' => '= scartata (duplicato)', 'no_new' => '= niente di nuovo', 'pending' => '… aggiornamento da confermare', 'error' => '✕ errore'];
$stalled = ScheduledDownload::stalledSince();
?>

<?php if ($stalled): ?>
  <div class="alert alert-error">Il controllo automatico non gira dal <?= format_datetime_it($stalled) ?>: nessuna di queste aree è sorvegliata. Controlla il cron di <code class="k">webapp/cli/run_scheduled_downloads.php</code>.</div>
<?php endif; ?>

<div class="panel">
  <div class="hint">Riepilogo di tutti gli scaricamenti automatici pianificati, di tutti gli studi — stesso controllo (sospendi/riattiva/elimina) disponibile qui che nella sezione scaricamento di ogni singolo studio, ma senza doverli aprire uno per uno per vedere se è tutto a posto.</div>
</div>

<?php if ($series): ?>
  <div class="panel">
    <h2>Serie temporali sorvegliate</h2>
    <div class="table-responsive">
    <table>
      <thead><tr><th></th><th>Studio</th><th>Serie</th><th>Sensori</th><th>Ultima lettura</th><th>Esito</th></tr></thead>
      <tbody>
        <?php foreach ($series as $s): ?>
          <tr>
            <td><span class="status-dot <?= $s['fail_count'] ? 'bad' : 'ok' ?>"></span></td>
            <td><a href="study.php?id=<?= $s['study_id'] ?>"><?= e($s['study_title']) ?></a></td>
            <td><a href="sentinel.php?id=<?= $s['study_id'] ?>&amp;series=<?= $s['id'] ?>"><?= e($s['name']) ?></a></td>
            <td><?= e(implode(', ', array_map(fn($k) => AreaSeries::SENSORS[$k] ?? $k, $s['sensors']))) ?></td>
            <td class="hint"><?= $s['updated_at'] ? format_datetime_it($s['updated_at']) : 'mai' ?></td>
            <td><?php if ($s['last_error']): ?>✕ errore <span class="info-tip" tabindex="0" data-tip="<?= e($s['last_error']) ?>">?</span><br><span class="hint"><?= $s['fail_count'] ?> di fila; riprova da sola</span><?php else: ?>✓ ogni <?= AreaSeries::WATCH_DAYS ?> giorni<?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
<?php endif; ?>

<?php if ($sources): ?>
  <div class="panel">
    <h2>Fonti incrociate sorvegliate</h2>
    <?php if (!SourceWatch::samplerRuns() && in_array('aircraft', array_column($sources, 'kind'), true)): ?>
      <div class="alert alert-warning">Il registro degli aerei vuole un controllo ogni quarto d'ora, che non risulta attivo: senza, si legge solo ogni sei ore e quasi tutti i passaggi sfuggono. Va aggiunta al cron la riga di <code class="k">webapp/cli/sample_sources.php</code> (vedi README).</div>
    <?php endif; ?>
    <div class="table-responsive">
    <table>
      <thead><tr><th></th><th>Studio</th><th>Fonte</th><th>Area</th><th>Ultima lettura</th><th>Esito</th></tr></thead>
      <tbody>
        <?php foreach ($sources as $s): [$name, $hours] = SourceWatch::KINDS[$s['kind']]; ?>
          <tr>
            <td><span class="status-dot <?= $s['fail_count'] ? 'bad' : 'ok' ?>"></span></td>
            <td><a href="study.php?id=<?= $s['study_id'] ?>"><?= e($s['study_title']) ?></a></td>
            <td><a href="sources.php?id=<?= $s['study_id'] ?>#<?= $s['kind'] === 'aircraft' ? 'aerei' : 'calore' ?>"><?= e($name) ?></a></td>
            <td><?= e($s['area_name']) ?></td>
            <td class="hint"><?= $s['last_ok_at'] ? format_datetime_it($s['last_ok_at']) : 'mai' ?></td>
            <td><?php if ($s['last_error']): ?>✕ errore <span class="info-tip" tabindex="0" data-tip="<?= e($s['last_error']) ?>">?</span><br><span class="hint"><?= $s['fail_count'] ?> di fila; riprova da sola</span><?php else: ?>✓ ogni <?= $hours < 1 ? round($hours * 60) . ' minuti' : $hours . ' ore' ?><?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
<?php endif; ?>

<?php if (empty($schedules)): ?>
  <div class="panel">
    <div class="empty-state">
      <div class="glyph">⏱</div>
      <div>Nessuna pianificazione attiva.</div>
      <div class="hint">Attiva uno scaricamento automatico pianificato dalla pagina di uno studio (sezione Copernicus o Esri) per iniziare.</div>
    </div>
  </div>
<?php else: ?>
  <div class="panel">
    <div class="table-responsive">
    <table>
      <thead>
        <tr><th></th><th>Studio</th><th>Fonte</th><th>Cadenza</th><th>Soglia duplicati</th><th>Ultimo controllo</th><th>Esito</th><th></th></tr>
      </thead>
      <tbody>
        <?php foreach ($schedules as $s): ?>
          <tr data-schedule-id="<?= (int)$s['id'] ?>">
            <td><span class="status-dot <?= $s['is_active'] ? ($s['last_result'] === 'error' ? 'bad' : 'ok') : '' ?>" title="<?= $s['is_active'] ? 'Attiva' : 'Sospesa' ?>"></span></td>
            <td><a href="study.php?id=<?= (int)$s['study_id'] ?>"><?= e($s['study_title']) ?></a></td>
            <td><?= e($sourceLabel[$s['source']] ?? $s['source']) ?></td>
            <td>ogni <?= (int)$s['interval_days'] ?> giorni</td>
            <td><?php if ($s['source'] === 'esri'): ?><?= e(number_format((float)$s['duplicate_threshold'] * 100, 2)) ?>%<?php else: ?><span class="hint" title="Ogni passaggio nuovo si tiene">—</span><?php endif; ?></td>
            <td class="hint"><?= $s['last_run_at'] ? format_datetime_it($s['last_run_at']) : 'mai eseguita' ?></td>
            <td>
              <?= e($resultLabel[$s['last_result']] ?? 'in attesa del primo controllo') ?>
              <?php if ($s['last_result'] === 'error' && $s['last_error']): ?>
                <span class="info-tip" tabindex="0" data-tip="<?= e($s['last_error']) ?>">?</span>
                <?php if ($s['is_active']): ?><br><span class="hint"><?= (int)$s['fail_count'] > 1 ? (int)$s['fail_count'] . ' errori di fila, ' : '' ?><?= $s['last_ok_at'] ? 'ultimo riuscito ' . format_datetime_it($s['last_ok_at']) : 'mai riuscito' ?>; riprova da solo</span><?php endif; ?>
              <?php endif; ?>
              <?php if (!$s['is_active']): ?><br><span class="hint">sospesa</span><?php endif; ?>
            </td>
            <td style="white-space:nowrap;">
              <button type="button" class="btn btn-sm sched-toggle-btn" data-id="<?= (int)$s['id'] ?>"><?= $s['is_active'] ? 'Sospendi' : 'Riattiva' ?></button>
              <button type="button" class="btn btn-sm btn-danger sched-delete-btn" data-id="<?= (int)$s['id'] ?>">Elimina</button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  </div>
<?php endif; ?>

<script nonce="<?= Security::nonce() ?>">
// Stessa API già usata nella sezione scaricamento di ogni studio
// (assets/js/study.js) — qui il riepilogo è globale, quindi dopo ogni
// azione si ricarica semplicemente la pagina (stesso schema di alerts.php),
// niente re-render parziale: sono azioni rare, non serve altro.
document.querySelectorAll('.sched-toggle-btn').forEach((btn) => {
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
      await fetch('api/schedule_download.php', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'toggle', id: parseInt(btn.dataset.id, 10) }),
      });
      window.location.reload();
    } catch (err) { btn.disabled = false; }
  });
});
document.querySelectorAll('.sched-delete-btn').forEach((btn) => {
  btn.addEventListener('click', async () => {
    if (!confirm('Eliminare questa pianificazione? Le riprese già scaricate restano, solo il controllo automatico si ferma.')) return;
    btn.disabled = true;
    try {
      await fetch('api/schedule_download.php', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'delete', id: parseInt(btn.dataset.id, 10) }),
      });
      window.location.reload();
    } catch (err) { btn.disabled = false; }
  });
});
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
