<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();
Security::requireExportAllowed();

/**
 * Livelli geografici (vedi GisExport) in KML per Google Earth o GeoJSON per
 * QGIS:
 *  ?capture_id=ID  annotazioni, misure, oggetti e zone di una ripresa
 *  ?cmp=ID         differenze, oggetti cambiati e annotazioni di un confronto
 *  &format=kml|geojson
 */
$format = strtolower((string) ($_GET['format'] ?? 'kml'));
if (!in_array($format, ['kml', 'geojson'], true)) {
    respond_json(['error' => 'Formato non valido (kml|geojson)'], 400);
}
if (!empty($_GET['cmp'])) {
    $comparison = Comparison::find((int) $_GET['cmp']);
    if (!$comparison) {
        respond_json(['error' => 'Confronto non trovato'], 404);
    }
    $capture = Capture::find((int) $comparison['capture_a_id']);
    $export = GisExport::forComparison(ObjectChange::refresh($comparison));
    $name = 'confronto_' . $comparison['id'];
} else {
    $capture = Capture::find((int) ($_GET['capture_id'] ?? 0));
    if (!$capture) {
        respond_json(['error' => 'Ripresa non trovata'], 404);
    }
    $export = GisExport::forCapture($capture);
    $name = ExportBuilder::slug($capture['label'] ?: ('ripresa_' . $capture['id']));
}
if (!$export) {
    respond_json(['error' => 'Nessun riferimento geografico noto per questa ripresa: impossibile georeferenziare.'], 400);
}

$body = $format === 'geojson' ? GisExport::geoJson($export) : GisExport::kml($export);
Custody::recordExport($capture, 'livelli geografici (' . ($format === 'kml' ? 'KML' : 'GeoJSON') . ')'
    . (!empty($comparison) ? ' del confronto #' . $comparison['id'] : ''), hash('sha256', $body), strlen($body));

header('Content-Type: ' . ($format === 'geojson' ? 'application/geo+json' : 'application/vnd.google-earth.kml+xml'));
header('Content-Disposition: attachment; filename="orbitaleye_' . $name . '.' . $format . '"');
echo $body;
