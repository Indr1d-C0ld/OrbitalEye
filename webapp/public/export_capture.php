<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();
Security::requireExportAllowed();

$id = (int) ($_GET['id'] ?? 0);
$capture = $id ? Capture::find($id) : null;
if (!$capture) {
    http_response_code(404);
    exit('Ripresa non trovata');
}

// file=original: il file come è arrivato dalla fonte, dove è conservato a
// parte (aree ruotate, GeoTIFF importati; vedi Custody::filesOf).
$files = Custody::filesOf($capture);
$role = ($_GET['file'] ?? '') === 'original' ? 'original' : 'image';
if (!isset($files[$role])) {
    http_response_code(404);
    exit('Questa ripresa non ha un originale separato');
}
$full = Config::storageRoot() . '/' . $files[$role];
if (!is_file($full)) {
    http_response_code(404);
    exit('File non trovato su disco');
}

$study = Study::find((int) $capture['study_id']);
$ext = strtolower(pathinfo($full, PATHINFO_EXTENSION)) ?: 'jpg';
$labelPart = ExportBuilder::slug($capture['label'] ?: ('ripresa_' . $capture['id']));
$studyPart = $study ? ExportBuilder::slug($study['title']) : 'orbitaleye';
$datePart = $capture['capture_date'] ? ExportBuilder::slug($capture['capture_date']) : format_datetime_it($capture['created_at'], 'Ymd');
$filename = "{$studyPart}_{$labelPart}_{$datePart}" . ($role === 'original' ? '_originale' : '') . ".{$ext}";

$mime = [
    'png' => 'image/png',
    'jpg' => 'image/jpeg',
    'jpeg' => 'image/jpeg',
    'webp' => 'image/webp',
    'tif' => 'image/tiff',
][$ext] ?? 'application/octet-stream';

$fp = Custody::fingerprint($files[$role]);
Custody::recordExport($capture, 'file scaricato', $fp['sha256'] ?? null, $fp['size_bytes'] ?? null, $role);

header('Content-Type: ' . $mime);
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Content-Length: ' . filesize($full));
header('Cache-Control: private');
readfile($full);
