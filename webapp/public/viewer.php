<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

/**
 * Visore A/B a tutta pagina (assets/js/ab-viewer.js):
 *  ?a=ID&b=ID   due riprese dello stesso studio, allineate dalle coordinate
 *  ?cmp=ID      le due riprese di un confronto, con l'allineamento del confronto
 */
$comparison = !empty($_GET['cmp']) ? Comparison::find((int) $_GET['cmp']) : null;
if (!empty($_GET['cmp']) && !$comparison) {
    http_response_code(404);
    exit('Confronto non trovato');
}
$idA = $comparison ? (int) $comparison['capture_a_id'] : (int) ($_GET['a'] ?? 0);
$idB = $comparison ? (int) $comparison['capture_b_id'] : (int) ($_GET['b'] ?? 0);
$captureA = $idA ? Capture::find($idA) : null;
$captureB = $idB ? Capture::find($idB) : null;
if (!$captureA || !$captureB || (int) $captureA['study_id'] !== (int) $captureB['study_id']) {
    http_response_code(404);
    exit('Servono due riprese dello stesso studio');
}
$study = Study::find((int) $captureA['study_id']);

$captures = [];
foreach (Capture::forStudy((int) $study['id']) as $c) {
    $info = ImageryAttribution::forCapture($c);
    $date = $info['date'] ?? $c['capture_date'];
    $mpp = Capture::resolveMpp($c);
    $captures[] = [
        'id' => (int) $c['id'],
        'label' => trim(($date ? format_date_it($date) . ' — ' : '') . ($c['label'] ?: ('Ripresa #' . $c['id']))),
        'url' => storage_url($c['relative_path']),
        'ratio' => Capture::displayRatio($c) ?? ((int) $c['width'] && (int) $c['height'] ? (int) $c['width'] / (int) $c['height'] : 1),
        'width' => (int) $c['width'],
        'affine' => Capture::affine(Capture::resolveGeoRef($c)),
        'mpp' => $mpp ? ($mpp['mpp_x'] + $mpp['mpp_y']) / 2 : null,
        'acquisition' => $info['acquisition_key'],
        'geometry' => $info['view_geometry'],
        'credit' => $info['credit'],
    ];
}
$paths = $comparison ? (json_decode($comparison['result_paths_json'] ?? '', true) ?: []) : [];

$pageTitle = 'Visore A/B — ' . $study['title'];
$activeNav = 'dashboard';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel" data-no-collapse>
  <div class="hint" style="margin-bottom:10px;"><a href="study.php?id=<?= (int) $study['id'] ?>">← Torna a «<?= e($study['title']) ?>»</a></div>
  <div class="viewer-pick">
    <label><span class="badge badge-cyan">A · PRIMA</span>
      <select id="viewer-a"><?php foreach ($captures as $c): ?><option value="<?= $c['id'] ?>"<?= $c['id'] === $idA ? ' selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach; ?></select></label>
    <button type="button" class="btn btn-sm" id="viewer-swap" title="Scambia le due riprese">⇄</button>
    <label><span class="badge badge-amber">B · DOPO</span>
      <select id="viewer-b"><?php foreach ($captures as $c): ?><option value="<?= $c['id'] ?>"<?= $c['id'] === $idB ? ' selected' : '' ?>><?= e($c['label']) ?></option><?php endforeach; ?></select></label>
  </div>
  <div class="alert alert-info" id="viewer-align" style="margin:12px 0;"></div>
  <div id="viewer-stage"></div>
  <?php $geoBarId = 'viewer-geo-bar'; require __DIR__ . '/partials/geo_bar.php'; ?>
  <div class="viewer-nudge">
    <span class="hint" style="margin:0;">Allineamento fine di B</span>
    <?php foreach (['left' => ['←', 'a sinistra'], 'up' => ['↑', 'in alto'], 'down' => ['↓', 'in basso'], 'right' => ['→', 'a destra']] as $k => [$arrow, $text]): ?>
      <button type="button" class="btn btn-sm" data-nudge="<?= $k ?>" title="Sposta B di un pixel <?= $text ?> (con Maiusc, dieci)"><?= $arrow ?></button>
    <?php endforeach; ?>
    <button type="button" class="btn btn-sm" id="viewer-nudge-reset">Azzera</button>
    <span class="hint" id="viewer-nudge-status" style="margin:0;"></span>
  </div>
  <div class="hint" id="viewer-credit"></div>
</div>

<script nonce="<?= Security::nonce() ?>">
window.ORBITALEYE_VIEWER = <?= js_json([
    'captures' => $captures,
    'comparison' => $comparison && !empty($paths['aligned_b']) ? [
        'id' => (int) $comparison['id'], 'a' => $idA, 'b' => $idB,
        'urlA' => storage_url($paths['enhanced_a'] ?? $captureA['relative_path']),
        'urlB' => storage_url($paths['aligned_b']),
    ] : null,
]) ?>;
</script>
<?php foreach (['coords', 'geo-bar', 'ab-viewer', 'viewer'] as $js): ?>
<script nonce="<?= Security::nonce() ?>" src="assets/js/<?= $js ?>.js?v=<?= @filemtime(__DIR__ . "/assets/js/$js.js") ?: time() ?>"></script>
<?php endforeach; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
