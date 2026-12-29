<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();
Security::requireExportAllowed();

$idsParam = trim($_GET['ids'] ?? '');
$search = trim($_GET['q'] ?? '');

if ($idsParam !== '') {
    // Ogni confronto una volta sola: ciascuno lascia le sue righe nel registro.
    $ids = array_values(array_unique(array_filter(array_map('intval', explode(',', $idsParam)))));
    $comparisons = array_filter(array_map(fn($id) => Comparison::find($id), $ids));
    // esporta solo quelli effettivamente salvati in libreria, per coerenza con il pulsante che li mostra
    $comparisons = array_filter($comparisons, fn($c) => (int) $c['is_saved_to_library'] === 1);
} else {
    // nessun ID esplicito: esporta il risultato della stessa ricerca/filtro
    // attualmente visibile in Libreria (o tutta la libreria se non filtrata)
    $comparisons = Comparison::library($search ?: null);
}

if (!$comparisons) {
    http_response_code(404);
    exit('Nessun confronto da esportare');
}

$tmpZip = tempnam(sys_get_temp_dir(), 'orbitaleye_library_');
$zip = new ZipArchive();
if ($zip->open($tmpZip, ZipArchive::OVERWRITE) !== true) {
    http_response_code(500);
    exit('Impossibile creare il pacchetto di esportazione');
}

set_time_limit(0); // una libreria grande richiede minuti
$usedFolders = [];
$index = "ORBITALEYE — Esportazione libreria\nGenerata il " . date('d/m/Y H:i') . "\n\n";

foreach ($comparisons as $c) {
    $bundle = ExportBuilder::comparisonBundle((int) $c['id'], false);
    if (!$bundle) {
        continue;
    }
    $folder = $bundle['folder_name'];
    if (isset($usedFolders[$folder])) {
        $folder .= '_' . $c['id'];
    }
    $usedFolders[$folder] = true;

    foreach ($bundle['files'] as $f) {
        ExportBuilder::addFile($zip, $f['source'], $folder . '/' . $f['zip_name']);
    }
    foreach ($bundle['texts'] as $name => $text) {
        $zip->addFromString($folder . '/' . $name, $text);
    }

    $index .= "- {$folder}/ (confronto #{$c['id']}" . ($c['title'] ? ', "' . $c['title'] . '"' : '') . ")\n";
}

$index .= "\nGli originali delle fonti (GeoTIFF importati, aree ruotate) non sono qui: si scaricano dal singolo confronto o dalla ripresa.\n";
$zip->addFromString('INDICE.txt', $index);
ExportBuilder::sendZip($zip, $tmpZip, 'orbitaleye_libreria_' . date('Ymd_His') . '.zip');
