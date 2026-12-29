<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

/** Rapporti di analisi di uno studio: elenco (?study_id=) e modifica di uno (?id=). Vedi IntelReport. */
$report = !empty($_GET['id']) ? IntelReport::find((int) $_GET['id']) : null;
$studyId = $report ? $report['study_id'] : (int) ($_GET['study_id'] ?? 0);
$study = $studyId ? Study::find($studyId) : null;
if (!$study || (!empty($_GET['id']) && !$report)) {
    http_response_code(404);
    exit($study ? 'Rapporto non trovato' : 'Studio non trovato');
}
$options = function (array $list, ?string $selected, callable $text): string {
    $out = '';
    foreach ($list as $k => $v) {
        $out .= '<option value="' . e((string) $k) . '"' . ((string) $k === $selected ? ' selected' : '') . '>' . e($text((string) $k, $v)) . '</option>';
    }
    return $out;
};

$pageTitle = $report ? $report['title'] . ' — Rapporto' : $study['title'] . ' — Rapporti';
$activeNav = 'dashboard';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel" data-no-collapse>
  <a class="btn btn-sm" href="<?= $report ? 'report.php?study_id=' . $studyId : 'study.php?id=' . $studyId ?>">← <?= $report ? 'Tutti i rapporti dello studio' : 'Torna allo studio' ?></a>
</div>

<?php if (!$report): $reports = IntelReport::forStudy($studyId); ?>
<div class="panel">
  <h2>Rapporti</h2>
  <p class="hint">I tuoi giudizi, ciascuno con probabilità e fiducia, sopra i dati dello studio: riprese con le loro impronte, confronti, serie, danni, punti di calore, aerei, navi. Finché è una bozza, il rapporto segue lo studio; quando lo emetti se ne congela un'edizione, con l'impronta nel registro di custodia.</p>
  <div class="tag-row" style="align-items:center;"><button type="button" class="btn btn-primary" id="report-create">Nuovo rapporto</button><span class="hint" id="report-status" role="status"></span></div>
  <?php if ($reports): ?>
    <div class="table-responsive" style="margin-top:16px;"><table>
      <thead><tr><th>Titolo</th><th>Diffusione</th><th>Modificato</th><th>Edizioni</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($reports as $r): $issues = ReportIssues::forReport($r['id']); ?>
          <tr><td><a href="report.php?id=<?= $r['id'] ?>"><?= e($r['title']) ?></a></td><td><?= e($r['content']['tlp']) ?></td><td class="hint"><?= format_datetime_it($r['updated_at']) ?></td>
            <td><?php if ($issues): ?><a href="api/reports.php?issue=<?= $issues[0]['id'] ?>" target="_blank" rel="noopener">n. <?= $issues[0]['number'] ?></a><?= count($issues) > 1 ? ' <span class="hint">e altre ' . (count($issues) - 1) . '</span>' : '' ?><?php else: ?><span class="hint">solo bozza</span><?php endif; ?></td>
            <td><button type="button" class="btn btn-sm btn-danger" data-remove="<?= $r['id'] ?>" data-title="<?= e($r['title']) ?>">Elimina</button></td></tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</div>
<?php else:
    $c = $report['content'];
    $captures = Capture::forStudy($studyId);
    $comparisons = Comparison::forStudy($studyId);
    $issues = ReportIssues::forReport($report['id']);
    $codes = [];
    foreach (array_keys(IntelReport::RELIABILITY) as $a) {
        foreach (array_keys(IntelReport::CREDIBILITY) as $b) {
            $codes[$a . $b] = $a . $b;
        }
    }
?>
<form id="report-form">
<div class="panel report-sticky" data-no-collapse>
  <div class="report-bar">
    <button type="submit" class="btn btn-primary btn-sm">Salva</button>
    <a class="btn btn-sm" id="report-preview" href="api/reports.php?id=<?= $report['id'] ?>" target="_blank" rel="noopener">👁 Anteprima</a>
    <button type="button" class="btn btn-sm" id="report-issue">Emetti l'edizione <?= ($issues[0]['number'] ?? 0) + 1 ?></button>
    <span class="hint" id="report-status" role="status"></span>
  </div>
</div>

<div class="panel">
  <h2>Intestazione</h2>
  <div class="field"><label for="rf-title">Titolo</label><input type="text" id="rf-title" name="title" maxlength="160" required value="<?= e($report['title']) ?>"></div>
  <div class="sentinel-form">
    <div class="field"><label for="rf-tlp">Diffusione <span class="info-tip" tabindex="0" data-tip="Traffic Light Protocol 2.0: dice a chi si può far leggere il documento. Compare in cima e in fondo.">?</span></label>
      <select id="rf-tlp" name="tlp"><?= $options(IntelReport::TLP, $c['tlp'], fn($k, $v) => "$k — $v") ?></select></div>
    <div class="field"><label for="rf-area">Area, come va scritta</label><input type="text" id="rf-area" name="area" maxlength="160" value="<?= e($c['area']) ?>"></div>
    <div class="field"><label for="rf-from">Periodo, dal – al</label><div class="date-pair"><input type="date" id="rf-from" name="from" value="<?= e($c['from']) ?>"><input type="date" name="to" aria-label="Al" value="<?= e($c['to']) ?>"></div></div>
    <div class="field"><label for="rf-author">Autore</label><input type="text" id="rf-author" name="author" maxlength="80" value="<?= e($c['author']) ?>"></div>
    <div class="field"><label for="rf-reference">Riferimento</label><input type="text" id="rf-reference" name="reference" maxlength="80" value="<?= e($c['reference']) ?>" placeholder="facoltativo"></div>
  </div>
</div>

<div class="panel">
  <h2>Analisi</h2>
  <div class="field"><label for="rf-question">Domanda</label><textarea id="rf-question" name="question" rows="2" maxlength="8000" placeholder="A che cosa risponde il rapporto"><?= e($c['question']) ?></textarea></div>
  <div class="field"><label for="rf-summary">In breve</label><textarea id="rf-summary" name="summary" rows="4" maxlength="8000" placeholder="La risposta, in poche righe"><?= e($c['summary']) ?></textarea></div>

  <h3>Giudizi <span class="info-tip" tabindex="0" data-tip="Uno per volta. La probabilità dice quanto ti aspetti che sia vero, nelle fasce dello standard ICD 203; la fiducia dice quanto sono solide le fonti su cui poggia. 'Osservato direttamente' è per ciò che si vede nell'immagine e non va interpretato.">?</span></h3>
  <div id="judgments"></div>
  <button type="button" class="btn btn-sm" id="judgment-add">+ Aggiungi un giudizio</button>
  <template id="judgment-template">
    <div class="judgment">
      <div class="field"><label>Giudizio <span class="judgment-n"></span></label><textarea data-k="text" rows="2" maxlength="2000"></textarea></div>
      <div class="sentinel-form">
        <div class="field"><label>Probabilità</label><select data-k="probability"><?= $options(IntelReport::PROBABILITY, 'likely', fn($k, $v) => $v[0] . ($v[1] !== '—' ? " ($v[1])" : '')) ?></select></div>
        <div class="field"><label>Fiducia</label><select data-k="confidence"><?= $options(IntelReport::CONFIDENCE, 'moderate', fn($k, $v) => "$v[0]: $v[1]") ?></select></div>
      </div>
      <div class="field"><label>Si basa su</label><textarea data-k="basis" rows="2" maxlength="2000" placeholder="Quali immagini o fonti lo sostengono, e che cosa lo contraddirebbe"></textarea></div>
      <button type="button" class="btn btn-sm btn-danger" data-drop>Togli</button>
    </div>
  </template>

  <div class="field" style="margin-top:18px;"><label for="rf-gaps">Che cosa non sappiamo</label><textarea id="rf-gaps" name="gaps" rows="3" maxlength="8000" placeholder="Buchi nelle fonti, ipotesi alternative non escluse"><?= e($c['gaps']) ?></textarea></div>
  <div class="field"><label for="rf-outlook">Che cosa tenere d'occhio</label><textarea id="rf-outlook" name="outlook" rows="3" maxlength="8000"><?= e($c['outlook']) ?></textarea></div>
</div>

<div class="panel">
  <h2>Dati dello studio</h2>
  <div class="grid grid-2">
    <div class="field"><label>Confronti con le immagini</label>
      <?php if (!$comparisons): ?><div class="hint">Nessun confronto nello studio.</div><?php endif; ?>
      <div class="scroll-box" style="max-height:220px;"><?php foreach ($comparisons as $x): ?><label class="checkbox-row"><input type="checkbox" name="comparisons" value="<?= (int) $x['id'] ?>"<?= in_array((int) $x['id'], $c['comparisons'], true) ? ' checked' : '' ?>> <?= e($x['title'] ?: 'Confronto #' . $x['id']) ?></label><?php endforeach; ?></div></div>
    <div class="field"><label>Riprese da mostrare</label>
      <div class="scroll-box" style="max-height:220px;"><?php foreach ($captures as $x): ?><label class="checkbox-row"><input type="checkbox" name="captures" value="<?= (int) $x['id'] ?>"<?= in_array((int) $x['id'], $c['captures'], true) ? ' checked' : '' ?>> <?= e($x['label'] ?: 'Ripresa #' . $x['id']) ?><?= $x['capture_date'] ? ' <span class="hint" style="margin:0;">' . format_date_it($x['capture_date']) . '</span>' : '' ?></label><?php endforeach; ?></div></div>
    <div class="field"><label>Capitoli automatici</label>
      <?php foreach (IntelReport::SECTIONS as $k => $name): ?><label class="checkbox-row"><input type="checkbox" name="sections" value="<?= $k ?>"<?= in_array($k, $c['sections'], true) ? ' checked' : '' ?>> <?= e($name) ?></label><?php endforeach; ?></div>
    <div>
      <div class="field"><label>Affidabilità delle fonti <span class="info-tip" tabindex="0" data-tip="Codice Admiralty: la lettera giudica la fonte (A completamente affidabile … E inaffidabile, F non giudicabile), la cifra l'informazione (1 confermata da altre fonti … 5 improbabile, 6 non giudicabile). Nel rapporto compaiono solo le fonti usate.">?</span></label>
        <?php foreach (IntelReport::ratingDefaults() as $k => [$name, $default]): ?><div class="rating-row"><span><?= e($name) ?></span><select data-rating="<?= $k ?>" aria-label="<?= e($name) ?>"><?= $options($codes, $c['ratings'][$k] ?? $default, fn($k, $v) => $v) ?></select></div><?php endforeach; ?></div>
      <div class="field"><label>Coordinate</label><label class="checkbox-row"><input type="checkbox" name="coordinates"<?= $c['coordinates'] ? ' checked' : '' ?>> Scrivi le coordinate nel rapporto</label>
        <div class="hint">Di norma no: chi lo riceve non deve per forza sapere dov'è il posto. Restano fuori anche gli orari, le marche degli aerei e la potenza esatta dei punti di calore, con cui si ritroverebbe negli archivi pubblici, e le posizioni nei nomi delle riprese. Ciò che scrivi tu, invece, compare com'è.</div></div>
    </div>
  </div>
</div>
</form>

<div class="panel">
  <h2>Edizioni emesse</h2>
  <?php if (!$issues): ?><div class="hint">Nessuna. Emettendo il rapporto se ne conserva una copia che non cambia più, e la sua impronta SHA-256 va nel <a href="custody.php?study_id=<?= $studyId ?>">registro di custodia</a>.</div><?php else: ?>
    <div class="table-responsive"><table>
      <thead><tr><th>Edizione</th><th>Emessa</th><th>Da</th><th>SHA-256</th><th></th></tr></thead>
      <tbody><?php foreach ($issues as $i): ?><tr><td><a href="api/reports.php?issue=<?= $i['id'] ?>" target="_blank" rel="noopener">n. <?= $i['number'] ?></a></td><td class="hint"><?= format_datetime_it($i['created_at']) ?></td><td><?= e($i['issued_by'] ?? '—') ?></td>
        <td class="mono" style="overflow-wrap:anywhere;"><?= e($i['sha256']) ?></td><td><a class="btn btn-sm" href="api/reports.php?issue=<?= $i['id'] ?>&amp;download=1">⬇ HTML</a></td></tr><?php endforeach; ?></tbody>
    </table></div>
    <p class="hint">Per averlo in PDF: apri l'edizione e stampala su file dal browser.</p>
  <?php endif; ?>
</div>
<?php endif; ?>

<script nonce="<?= Security::nonce() ?>">window.REPORT = <?= js_json(['studyId' => $studyId, 'id' => $report['id'] ?? null, 'judgments' => $report['content']['judgments'] ?? [], 'max' => IntelReport::MAX_JUDGMENTS]) ?>;</script>
<?php foreach (['assets/js/page.js', 'assets/js/report.js'] as $src): ?>
<script nonce="<?= Security::nonce() ?>" src="<?= $src ?>?v=<?= @filemtime(__DIR__ . '/' . $src) ?: time() ?>"></script>
<?php endforeach; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
