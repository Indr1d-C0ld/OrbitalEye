<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();
Security::requireExportAllowed();

/**
 * GeoTIFF (EPSG:4326) per QGIS e simili:
 *  ?capture_id=ID          l'immagine di una ripresa
 *  ?cmp=ID&view=aligned_b  un risultato di un confronto, nella griglia di A
 */
$fail = function (string $message, int $status = 400): never {
    http_response_code($status);
    header('Content-Type: text/plain; charset=utf-8');
    exit($message);
};

const GEOTIFF_VIEWS = [
    'aligned_b' => 'B riallineata',
    'overlay' => 'differenze sovrapposte',
    'heatmap' => 'mappa di calore',
    'mask' => 'maschera delle differenze',
] + IndexChange::VIEWS;

$path = null;
$description = null;
$suffix = '';
if (!empty($_GET['cmp'])) {
    $comparison = Comparison::find((int) $_GET['cmp']);
    $view = (string) ($_GET['view'] ?? 'aligned_b');
    if (!$comparison || !isset(GEOTIFF_VIEWS[$view])) {
        $fail('Confronto o vista non validi', 404);
    }
    $paths = json_decode($comparison['result_paths_json'] ?? '', true) ?: [];
    if (empty($paths[$view])) {
        $fail('Questo confronto non ha la vista richiesta', 404);
    }
    $path = $paths[$view];
    // Le immagini di un confronto sono tutte nella griglia di A.
    $capture = Capture::find((int) $comparison['capture_a_id']);
    // La B riallineata è la foto di B: data e attribuzione sono le sue.
    $credited = $view === 'aligned_b' ? Capture::find((int) $comparison['capture_b_id']) : $capture;
    $description = 'Confronto #' . $comparison['id'] . ' — ' . GEOTIFF_VIEWS[$view];
    $suffix = '_confronto' . $comparison['id'] . '_' . $view;
} else {
    $capture = Capture::find((int) ($_GET['capture_id'] ?? 0));
    $credited = $capture;
}
if (!$capture || !$credited) {
    $fail('Ripresa non trovata', 404);
}

try {
    $relative = GeoTiff::export($capture, $path, $description, $credited);
} catch (Throwable $e) {
    $fail($e->getMessage(), $e instanceof PythonServiceException ? 502 : 400);
}
$full = Config::storageRoot() . '/' . $relative;
register_shutdown_function(fn() => @unlink($full));
ignore_user_abort(true);
if (!is_file($full)) {
    $fail('File non generato', 500);
}

$study = Study::find((int) $capture['study_id']);
$name = ExportBuilder::slug($study['title'] ?? 'orbitaleye') . '_'
    . ($suffix !== '' ? ltrim($suffix, '_') : ExportBuilder::slug($capture['label'] ?: ('ripresa_' . $capture['id'])));
$fp = Custody::fingerprint($relative);
Custody::recordExport($credited, $description ? "GeoTIFF: $description" : 'GeoTIFF', $fp['sha256'] ?? null, $fp['size_bytes'] ?? null);

header('Content-Type: image/tiff; application=geotiff');
header('Content-Disposition: attachment; filename="' . $name . '.tif"');
header('Content-Length: ' . filesize($full));
header('Cache-Control: private');
readfile($full);
