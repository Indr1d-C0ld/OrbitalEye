<?php
require __DIR__ . '/../../src/bootstrap.php';
Auth::requireLogin();

/**
 * Indici e falsi colori di una ripresa Sentinel-2, dalle bande scaricate con
 * lei (vedi Capture::bands): POST {capture_id, mode}. Per i fuochi (modalità
 * "fire") anche posizione e superficie di ogni gruppo di punti roventi.
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    respond_json(['error' => 'Metodo non consentito'], 405);
}

// Banda necessaria a ogni modalità.
const SPECTRAL_MODES = [
    'ndvi' => 'nir', 'ndwi' => 'nir', 'false_color_ir' => 'nir',
    'nbr' => 'swir', 'ndmi' => 'swir', 'swir' => 'swir', 'fire' => 'swir',
];

$body = json_body();
$captureId = (int) ($body['capture_id'] ?? 0);
$mode = $body['mode'] ?? 'ndvi';
if (!is_string($mode) || !isset(SPECTRAL_MODES[$mode])) {
    respond_json(['error' => 'Modalità non valida'], 400);
}

$capture = $captureId ? Capture::find($captureId) : null;
if (!$capture) {
    respond_json(['error' => 'Ripresa non trovata'], 404);
}

$bands = Capture::bands($capture);
if (empty($bands[SPECTRAL_MODES[$mode]])) {
    respond_json([
        'error' => SPECTRAL_MODES[$mode] === 'swir'
            ? 'Questa ripresa è stata scaricata senza le bande a onde corte: scarica di nuovo lo stesso passaggio per avere bruciato, umidità e fuochi.'
            : 'Questa ripresa non ha la banda NIR disponibile: solo le riprese Sentinel Hub scaricate '
                . 'da ora in poi la includono automaticamente. Ri-scarica la stessa area/periodo per abilitare NDVI, NDWI e falso colore infrarosso.',
    ], 400);
}

$mpp = Capture::resolveMpp($capture);
try {
    $result = (new PythonServiceClient())->post('/analysis/spectral_view', [
        'true_color_path' => $bands['green'],
        'nir_red_path' => $bands['nir'],
        'swir_path' => $bands['swir'],
        'mode' => $mode,
        // Guadagno della banda NIR salvata: assente sulle riprese scaricate
        // prima che passasse a 1.0 (il servizio usa allora il valore storico).
        'nir_gain' => $bands['nir_gain'],
        'mpp' => $mpp ? sqrt($mpp['mpp_x'] * $mpp['mpp_y']) : null,
    ], ComparisonRunner::TIMEOUT);
} catch (PythonServiceException $e) {
    respond_json(['error' => $e->getMessage()], 502);
}

$fire = $result['fire'] ?? null;
if ($fire) {
    $geo = Capture::resolveGeoRef($capture);
    foreach ($fire['groups'] as $i => $g) {
        [$lon, $lat] = $geo ? Capture::fracToLonLat($geo, (float) $g['fx'], (float) $g['fy']) : [null, null];
        $fire['groups'][$i] += [
            'lon' => $lon === null ? null : round($lon, 6),
            'lat' => $lat === null ? null : round($lat, 6),
            'area_m2' => $mpp ? round($g['pixels'] * $mpp['mpp_x'] * $mpp['mpp_y']) : null,
        ];
    }
}
respond_json([
    'relative_path' => $result['relative_path'],
    'url' => storage_url($result['relative_path']),
    'fire' => $fire,
    // I valori del file di partenza possono non essere riflettanze pulite (vedi core/geotiff.py).
    'note' => SPECTRAL_MODES[$mode] === 'nir' ? array_find(array_map(fn($c) => $c[1]['geotiff']['index_note'] ?? null, Capture::chain($capture)), fn($n) => $n !== null) : null,
]);
