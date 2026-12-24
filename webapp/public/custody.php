<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

/** Registro della catena di custodia (vedi src/Custody.php). */
const CUSTODY_PAGE = 100;
$filter = [
    'study_id' => (int) ($_GET['study_id'] ?? 0),
    'capture_id' => (int) ($_GET['capture_id'] ?? 0),
    'event' => isset(Custody::EVENTS[$_GET['event'] ?? '']) ? (string) $_GET['event'] : '',
    'q' => trim(mb_substr((string) ($_GET['q'] ?? ''), 0, 100)),
];

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="orbitaleye_registro_' . date('Ymd_His') . '.csv"');
    header('Cache-Control: private');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['riga', 'ora_utc', 'utente', 'evento', 'studio', 'ripresa', 'soggetto', 'file', 'sha256', 'byte', 'dettaglio', 'impronta_precedente', 'impronta_riga'], ';', '"', '');
    // Un testo che comincia con = + - @ in un foglio di calcolo diventa una formula.
    $safe = fn($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
    $total = Custody::countEntries($filter);
    for ($offset = 0; $offset < $total; $offset += 1000) {
        foreach (Custody::entries($filter, 1000, $offset) as $r) {
            fputcsv($out, array_map($safe, [$r['id'], $r['created_at'], $r['actor'], $r['event'], $r['study_id'], $r['capture_id'], $r['subject'], $r['role'],
                $r['sha256'], $r['size_bytes'], $r['detail'], $r['prev_hash'], $r['entry_hash']]), ';', '"', '');
        }
    }
    exit;
}

$sum = Custody::summary();
$unrecorded = Custody::unrecorded();
$log = Custody::verifyLog();
$total = Custody::countEntries($filter);
$pages = max(1, (int) ceil($total / CUSTODY_PAGE));
$page = max(1, min($pages, (int) ($_GET['p'] ?? 1)));
$entries = Custody::entries($filter, CUSTODY_PAGE, ($page - 1) * CUSTODY_PAGE);
$studies = Study::all();
$link = fn(array $extra) => 'custody.php?' . http_build_query(array_filter(array_merge($filter, $extra)));

$pageTitle = 'Registro di custodia';
$activeNav = 'custody';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel">
  <div class="hint">Ogni ripresa, appena salvata, riceve l'impronta SHA-256 dei suoi file; ogni passaggio (scaricamento, copia, verifica, esportazione, eliminazione) resta in un registro in sola aggiunta, in cui ogni riga contiene l'impronta della precedente. Il registro resta anche quando la ripresa viene eliminata. Le riprese archiviate prima hanno un'impronta <strong>registrata dopo</strong>: garantisce il file da quella data in poi.</div>
</div>

<div class="stat-row">
  <div class="stat-tile"><div class="value"><?= $sum['files'] ?></div><div class="label">File con impronta (<?= $sum['captures'] ?> riprese, <?= e(StorageMaintenance::formatBytes($sum['bytes'])) ?>)</div></div>
  <div class="stat-tile"><div class="value"><?= $sum['at_creation'] ?></div><div class="label">Presa al salvataggio</div></div>
  <div class="stat-tile"><div class="value"<?= $sum['altered'] + $sum['missing'] ? ' style="color:var(--danger);"' : '' ?>><?= $sum['altered'] + $sum['missing'] ?></div><div class="label">File alterati o mancanti</div></div>
  <div class="stat-tile"><div class="value"<?= $log['ok'] ? '' : ' style="color:var(--danger);"' ?>><?= $log['ok'] ? 'Integro' : 'Spezzato' ?></div><div class="label"><?= $log['ok'] ? 'Registro, ' . $log['entries'] . ' righe' : 'Registro, dalla riga ' . (int) $log['broken_id'] ?></div></div>
</div>

<?php if (!$log['ok']): ?>
  <div class="alert alert-error">Dalla riga <?= (int) $log['broken_id'] ?> il registro non corrisponde più alle sue impronte: una riga è stata modificata o tolta direttamente nel database.</div>
<?php endif; ?>

<div class="panel">
  <h2>Verifica</h2>
  <div class="tag-row" style="align-items:center;">
    <button type="button" class="btn btn-primary" id="custody-verify-all">✓ Verifica tutto l'archivio</button>
    <span class="hint" id="custody-verify-status" style="margin:0;"><?= $sum['last_check'] ? 'Ultimo controllo: ' . e(format_datetime_it($sum['last_check'])) . '.' : 'Nessun controllo finora.' ?><?= $unrecorded ? ' ' . (int) $unrecorded . ' riprese senza impronta: la verifica la registra.' : '' ?></span>
  </div>
  <?php if ($log['seal']): ?>
    <div class="kv"><span>Sigillo del registro</span><span class="mono">riga <?= (int) $log['seal']['id'] ?> · <?= e($log['seal']['hash']) ?></span></div>
    <div class="hint">Il sigillo è scritto in ogni report esportato. Chi ha accesso al database potrebbe riscrivere il registro da capo: confrontare qui il sigillo di un report conservato altrove lo rivela.</div>
    <form id="custody-seal-form" class="tag-row" style="align-items:flex-end; margin-top:8px;">
      <div class="field" style="margin:0; width:110px;"><label for="seal-id">Riga</label><input type="number" id="seal-id" min="1" required></div>
      <div class="field" style="margin:0; flex:1; min-width:260px;"><label for="seal-hash">Impronta</label><input type="text" id="seal-hash" class="mono" maxlength="64" pattern="[0-9a-fA-F]{64}" required></div>
      <button type="submit" class="btn">Confronta</button>
      <span class="hint" id="seal-status" style="margin:0;"></span>
    </form>
  <?php endif; ?>
</div>

<div class="panel">
  <h2>Registro (<?= $total ?>)</h2>
  <form method="get" class="tag-row" style="align-items:flex-end; margin-bottom:12px;">
    <div class="field" style="margin:0;"><label for="f-study">Studio</label>
      <select id="f-study" name="study_id"><option value="">Tutti</option>
        <?php foreach ($studies as $s): ?><option value="<?= (int) $s['id'] ?>"<?= $filter['study_id'] === (int) $s['id'] ? ' selected' : '' ?>><?= e($s['title']) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field" style="margin:0;"><label for="f-event">Evento</label>
      <select id="f-event" name="event"><option value="">Tutti</option>
        <?php foreach (Custody::EVENTS as $k => $label): ?><option value="<?= e($k) ?>"<?= $filter['event'] === $k ? ' selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?>
      </select></div>
    <div class="field" style="margin:0; flex:1; min-width:180px;"><label for="f-q">Testo o impronta</label><input type="search" id="f-q" name="q" value="<?= e($filter['q']) ?>"></div>
    <?php if ($filter['capture_id']): ?><input type="hidden" name="capture_id" value="<?= $filter['capture_id'] ?>"><?php endif; ?>
    <button type="submit" class="btn">Filtra</button>
    <?php if (array_filter($filter)): ?><a class="btn" href="custody.php">Togli i filtri</a><?php endif; ?>
    <a class="btn" href="<?= e($link(['export' => 'csv'])) ?>">⬇ CSV</a>
  </form>
  <?php if (!$entries): ?>
    <div class="empty-state"><div>Nessuna riga.</div></div>
  <?php else: ?>
  <div class="table-responsive">
    <table class="custody-table">
      <thead><tr><th>Riga</th><th>Quando</th><th>Evento</th><th>Ripresa</th><th>File</th><th>SHA-256</th><th>Utente</th></tr></thead>
      <tbody>
      <?php foreach ($entries as $r): $bad = in_array($r['event'], ['altered', 'missing'], true); ?>
        <tr>
          <td><?= (int) $r['id'] ?></td>
          <td class="hint"><?= e(format_datetime_it($r['created_at'])) ?></td>
          <td<?= $bad ? ' style="color:var(--danger);"' : '' ?>><?= e(Custody::EVENTS[$r['event']] ?? $r['event']) ?><?php if ($r['detail']): ?><br><span class="hint"><?= e($r['detail']) ?></span><?php endif; ?></td>
          <td><?php if ($r['capture_exists']): ?><a href="analyze_capture.php?id=<?= (int) $r['capture_id'] ?>"><?= e($r['subject']) ?></a><?php else: ?><?= e($r['subject'] ?? '—') ?><?php endif; ?><?php if ($r['study_title']): ?><br><span class="hint"><?= e($r['study_title']) ?></span><?php endif; ?></td>
          <td class="hint"><?= e(Custody::ROLES[$r['role'] ?? ''] ?? '') ?><?= $r['size_bytes'] ? '<br>' . e(StorageMaintenance::formatBytes((int) $r['size_bytes'])) : '' ?></td>
          <td class="mono hash" title="<?= e($r['sha256'] ?? '') ?>"><?= $r['sha256'] ? e(substr($r['sha256'], 0, 16)) . '…' : '—' ?></td>
          <td class="hint"><?= e($r['actor']) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php if ($pages > 1): ?>
    <div class="tag-row" style="margin-top:12px; align-items:center;">
      <?php if ($page > 1): ?><a class="btn btn-sm" href="<?= e($link(['p' => $page - 1])) ?>">← Più recenti</a><?php endif; ?>
      <span class="hint" style="margin:0;">pagina <?= $page ?> di <?= $pages ?></span>
      <?php if ($page < $pages): ?><a class="btn btn-sm" href="<?= e($link(['p' => $page + 1])) ?>">Più vecchie →</a><?php endif; ?>
    </div>
  <?php endif; ?>
  <?php endif; ?>
</div>

<script nonce="<?= Security::nonce() ?>">
(function () {
  const btn = document.getElementById('custody-verify-all');
  const status = document.getElementById('custody-verify-status');
  btn.addEventListener('click', async () => {
    btn.disabled = true;
    try {
      const r = await runJob('verify_custody', {}, status);
      reloadWhenFree(status, `${r.ok} file integri, ${r.altered} alterati, ${r.missing} mancanti.`, 1500);
    } catch (err) {
      status.textContent = 'Verifica non riuscita: ' + err.message;
    }
    btn.disabled = false;
  });
  const form = document.getElementById('custody-seal-form');
  if (form) form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const out = document.getElementById('seal-status');
    out.textContent = '…';
    try {
      const res = await fetch('api/custody.php', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ action: 'seal', id: parseInt(document.getElementById('seal-id').value, 10), hash: document.getElementById('seal-hash').value }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'errore ' + res.status);
      out.textContent = data.matches ? '✓ Il registro contiene ancora quella riga, identica.'
        : (data.log_ok ? '✕ Quella riga non c\'è o è diversa: il registro è stato riscritto, o il sigillo è di un\'altra installazione.' : '✕ Il registro è spezzato dalla riga ' + data.broken_id + '.');
    } catch (err) {
      out.textContent = 'Errore: ' + err.message;
    }
  });
})();
</script>

<?php require __DIR__ . '/partials/footer.php'; ?>
