<?php

/**
 * Indici e falsi colori di una ripresa Sentinel-2, dalle bande scaricate con
 * lei (vedi Capture::bands).
 */
final class SpectralView
{
    /** Banda necessaria a ogni modalità. */
    public const MODES = [
        'ndvi' => 'nir', 'ndwi' => 'nir', 'false_color_ir' => 'nir',
        'nbr' => 'swir', 'ndmi' => 'swir', 'swir' => 'swir', 'fire' => 'swir',
    ];

    /**
     * @return array{relative_path:string, fire:?array, note:?string} fire (solo
     *   per la modalità "fire"): posizione e superficie dei gruppi di punti roventi
     * @throws InvalidArgumentException se la ripresa non ha la banda che serve
     */
    public static function compute(array $capture, string $mode): array
    {
        $band = self::MODES[$mode] ?? throw new InvalidArgumentException('Modalità non valida');
        $bands = Capture::bands($capture);
        if (empty($bands[$band])) {
            throw new InvalidArgumentException($band === 'swir'
                ? 'Questa ripresa è stata scaricata senza le bande a onde corte: scarica di nuovo lo stesso passaggio per avere bruciato, umidità e fuochi.'
                : 'Questa ripresa non ha la banda NIR disponibile: solo le riprese Sentinel Hub scaricate '
                    . 'da ora in poi la includono automaticamente. Ri-scarica la stessa area/periodo per abilitare NDVI, NDWI e falso colore infrarosso.');
        }
        $mpp = Capture::resolveMpp($capture);
        $result = (new PythonServiceClient())->post('/analysis/spectral_view', [
            'true_color_path' => $bands['green'],
            'nir_red_path' => $bands['nir'],
            'swir_path' => $bands['swir'],
            'mode' => $mode,
            // Guadagno della banda NIR salvata: assente sulle riprese scaricate
            // prima che passasse a 1.0 (il servizio usa allora il valore storico).
            'nir_gain' => $bands['nir_gain'],
            'mpp' => $mpp ? sqrt($mpp['mpp_x'] * $mpp['mpp_y']) : null,
        ], PythonServiceClient::IMAGE_TIMEOUT);

        $fire = $result['fire'] ?? null;
        if ($fire) {
            $geo = Capture::resolveGeoRef($capture);
            foreach ($fire['groups'] as $i => $g) {
                [$lon, $lat] = $geo ? Geo::fracToLonLat($geo, (float) $g['fx'], (float) $g['fy']) : [null, null];
                $fire['groups'][$i] += [
                    'lon' => $lon === null ? null : round($lon, 6),
                    'lat' => $lat === null ? null : round($lat, 6),
                    'area_m2' => $mpp ? round($g['pixels'] * $mpp['mpp_x'] * $mpp['mpp_y']) : null,
                ];
            }
        }
        return [
            'relative_path' => $result['relative_path'],
            'fire' => $fire,
            // I valori del file di partenza possono non essere riflettanze pulite (vedi core/geotiff.py).
            'note' => $band === 'nir' ? array_find(array_map(fn($c) => $c[1]->geotiff()['index_note'] ?? null, Capture::chain($capture)), fn($n) => $n !== null) : null,
        ];
    }
}
