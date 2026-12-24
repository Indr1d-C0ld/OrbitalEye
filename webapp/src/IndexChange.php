<?php

/**
 * Che cosa è cambiato fra due riprese Sentinel-2: terreno bruciato, vegetazione
 * e acqua, in ettari. Le misure le fa il servizio di analisi (vedi
 * python-service/app/core/index_change.py) e stanno in stats.indices di un
 * confronto; qui diventano testo per report, pubblicazioni e alert.
 */
final class IndexChange
{
    /** Mappe del confronto: chiave in result_paths => descrizione. */
    public const VIEWS = [
        'burn_change' => 'terreno bruciato (dNBR)',
        'vegetation_change' => 'vegetazione persa e cresciuta',
        'water_change' => 'acqua comparsa e ritirata',
    ];

    /** Gli indici seguono il calendario anche quando la ripresa A è la più recente. */
    public const REVERSED = 'dalla ripresa B alla A, perché la B è la più vecchia';

    /** Un alert riporta solo variazioni di almeno un ettaro e di tre millesimi dell'area. */
    private const ALERT_MIN_M2 = 10000;
    private const ALERT_MIN_SHARE = 0.003;

    public static function area(array $size): string
    {
        $pct = str_replace('.', ',', (string) round(($size['share'] ?? 0) * 100, 1)) . '%';
        if (!isset($size['area_m2'])) {
            return $pct . ' dell\'area';
        }
        $m2 = (float) $size['area_m2'];
        return ($m2 >= 10000 ? number_format($m2 / 10000, $m2 >= 1e6 ? 0 : 1, ',', '.') . ' ha' : number_format($m2, 0, ',', '.') . ' m²') . " ($pct)";
    }

    /** @return array<int,array{0:string,1:string}> [voce, valore] per i report */
    public static function rows(?array $indices): array
    {
        $rows = [];
        if (!empty($indices['reversed'])) {
            $rows[] = ['Verso', self::REVERSED];
        }
        if (($indices['snow']['share'] ?? 0) >= 0.005) {
            $rows[] = ['Neve, esclusa dalle misure', self::area(['share' => $indices['snow']['share']])];
        }
        if (isset($indices['burn'])) {
            $rows[] = ['Bruciato (gravità almeno medio-bassa)', self::area($indices['burn']['burned'])];
            foreach ($indices['burn']['classes'] as $c) {
                if ($c['key'] !== 'unburned' && $c['key'] !== 'regrowth') {
                    $rows[] = ['— ' . $c['label'], self::area($c)];
                }
            }
        }
        if (isset($indices['vegetation'])) {
            $rows[] = ['Vegetazione persa', self::area($indices['vegetation']['lost'])];
            $rows[] = ['Vegetazione cresciuta', self::area($indices['vegetation']['grown'])];
        }
        if (isset($indices['water'])) {
            $rows[] = ['Acqua comparsa', self::area($indices['water']['appeared'])];
            $rows[] = ['Acqua ritirata', self::area($indices['water']['receded'])];
        }
        return $rows;
    }

    /** Riga per un alert, null se non c'è niente di rilevante. */
    public static function alertLine(?array $indices): ?string
    {
        $parts = [];
        foreach ([
            'possibile bruciato' => $indices['burn']['burned'] ?? null,
            'vegetazione persa' => $indices['vegetation']['lost'] ?? null,
            'acqua comparsa' => $indices['water']['appeared'] ?? null,
            'acqua ritirata' => $indices['water']['receded'] ?? null,
        ] as $name => $size) {
            if ($size && ($size['area_m2'] ?? 0) >= self::ALERT_MIN_M2 && $size['share'] >= self::ALERT_MIN_SHARE) {
                $parts[] = $name . ' ' . self::area($size);
            }
        }
        return $parts ? 'Dalle bande: ' . implode(', ', $parts) . '.' : null;
    }
}
