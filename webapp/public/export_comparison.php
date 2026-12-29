<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();
Security::requireExportAllowed();

set_time_limit(0); // impronte e ZIP di file da centinaia di MB
$id = (int) ($_GET['id'] ?? 0);
$bundle = $id ? ExportBuilder::comparisonBundle($id) : null;
if (!$bundle) {
    http_response_code(404);
    exit('Confronto non trovato');
}

$tmpZip = tempnam(sys_get_temp_dir(), 'orbitaleye_export_');
$zip = new ZipArchive();
if ($zip->open($tmpZip, ZipArchive::OVERWRITE) !== true) {
    http_response_code(500);
    exit('Impossibile creare il pacchetto di esportazione');
}

foreach ($bundle['files'] as $f) {
    ExportBuilder::addFile($zip, $f['source'], $f['zip_name']);
}
foreach ($bundle['texts'] as $name => $text) {
    $zip->addFromString($name, $text);
}
ExportBuilder::sendZip($zip, $tmpZip, 'orbitaleye_' . $bundle['folder_name'] . '_' . date('Ymd_His') . '.zip');
