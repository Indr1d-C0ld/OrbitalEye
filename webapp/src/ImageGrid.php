<?php

/**
 * Dimensioni in pixel di una ripresa, proporzionate all'area A TERRA.
 *
 * Un grado di longitudine è cos(latitudine) volte uno di latitudine. Chiedere
 * 1024×1024 pixel per un'area quadrata in gradi, come si faceva prima, dava
 * immagini stirate in orizzontale: di 1,25 volte in Sicilia, di 1,76 a Mosca.
 * E un'area rettangolare veniva allargata da Esri fino a diventare quadrata.
 * Con le dimensioni calcolate qui ogni fonte restituisce esattamente l'area
 * chiesta, con pixel quadrati in metri.
 */
final class ImageGrid
{
    /** Lato massimo accettato da tutte le fonti (limite di Sentinel Hub). */
    public const MAX_SIDE = 2500;
    public const DEFAULT_SIDE = 1024;
    private const M_PER_DEG = 111320.0;

    /**
     * Dimensioni con $shortSide pixel sul lato a terra più corto: lo stesso
     * dettaglio che le riprese avevano sull'asse più fitto, ora su entrambi.
     *
     * @return array{0:int,1:int} larghezza, altezza
     */
    public static function size(array $bbox, int $shortSide = self::DEFAULT_SIDE, int $maxSide = self::MAX_SIDE): array
    {
        [$w, $h] = self::ground($bbox);
        return self::scaled($w, $h, $shortSide / min($w, $h), $maxSide);
    }

    /** @return array{0:int,1:int} dimensioni alla risoluzione $mpp (metri per pixel) */
    public static function sizeForResolution(array $bbox, float $mpp, int $maxSide = self::MAX_SIDE): array
    {
        [$w, $h] = self::ground($bbox);
        return self::scaled($w, $h, 1 / max(0.01, $mpp), $maxSide);
    }

    /** @return array{0:float,1:float} estensione a terra in metri (est-ovest, nord-sud) */
    public static function ground(array $bbox): array
    {
        [$minLon, $minLat, $maxLon, $maxLat] = array_map('floatval', $bbox);
        $k = ImageRotateCrop::lonScale(($minLat + $maxLat) / 2);
        return [
            max(0.01, ($maxLon - $minLon) * self::M_PER_DEG * $k),
            max(0.01, ($maxLat - $minLat) * self::M_PER_DEG),
        ];
    }

    private static function scaled(float $w, float $h, float $pxPerM, int $maxSide): array
    {
        $pxPerM = min($pxPerM, $maxSide / max($w, $h));
        return [max(64, (int) round($w * $pxPerM)), max(64, (int) round($h * $pxPerM))];
    }
}
