<?php
/**
 * File scaricati che nessuna ripresa usa (vedi StorageMaintenance::unreferencedRaw):
 * restano da uno scaricamento annullato o interrotto. Senza opzioni li elenca
 * e basta; con --elimina li toglie.
 *
 * Uso: php webapp/cli/clean_raw.php [--elimina]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$files = StorageMaintenance::unreferencedRaw();
$delete = in_array('--elimina', $argv, true);
foreach ($files as $path => $bytes) {
    $done = $delete ? (@unlink(Config::storageRoot() . '/' . $path) ? 'eliminato' : 'NON eliminato (permessi?)') : '';
    printf("%s  %s  %s\n", $path, StorageMaintenance::formatBytes($bytes), $done);
}
echo $files
    ? sprintf("%d file, %s.%s\n", count($files), StorageMaintenance::formatBytes(array_sum($files)), $delete ? '' : ' Per toglierli aggiungi --elimina.')
    : "Nessun file da togliere.\n";
