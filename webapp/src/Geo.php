<?php

/**
 * Geometria delle riprese: dal punto dell'immagine a quello a terra e ritorno,
 * distanze e aree. Solo conti su numeri, senza database né altre classi.
 *
 * Il riferimento geografico ($geo) è quello di Capture::resolveGeoRef().
 */
final class Geo
{
    /** Valore dei metadati che identifica le riprese ruotate con questo
     * modello (rotazione in spazio metrico, pixel isotropi). Le riprese
     * ruotate prima della correzione ne sono prive: la loro immagine è
     * ruotata nello spazio dei gradi. */
    public const ROTATION_MODEL = 'metric';

    /**
     * Converte un punto dell'immagine (frazioni 0..1, origine in alto a
     * sinistra) in [lon, lat], dato il riferimento di resolveGeoRef().
     *
     * Ripresa non ruotata: interpolazione lineare sulla bbox (le immagini
     * sono equirettangolari). Ripresa ruotata: il punto viene riportato nel
     * sistema del rettangolo di base e ruotato attorno al suo centro, nello
     * stesso spazio in cui è stata ruotata l'immagine — metrico per le
     * riprese attuali (vedi ImageRotateCrop), dei gradi per quelle più
     * vecchie. In entrambi i casi il risultato è esatto, non approssimato.
     */
    public static function fracToLonLat(array $geo, float $fx, float $fy): array
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $geo['bbox'];
        $rotation = (float) ($geo['rotation'] ?? 0);
        if (abs($rotation) < 0.01) {
            return [$minLon + $fx * ($maxLon - $minLon), $maxLat - $fy * ($maxLat - $minLat)];
        }
        $cLon = ($minLon + $maxLon) / 2;
        $cLat = ($minLat + $maxLat) / 2;
        $k = ($geo['rotation_model'] ?? null) === self::ROTATION_MODEL
            ? self::lonScale($cLat)
            : 1.0;
        // Coordinate "schermo" (x verso est, y verso sud) nel sistema del
        // rettangolo di base, in unità di latitudine.
        $ex = ($fx - 0.5) * ($maxLon - $minLon) * $k;
        $ey = ($fy - 0.5) * ($maxLat - $minLat);
        $t = deg2rad($rotation); // positivo = orario, come sulla mappa
        $x = $ex * cos($t) - $ey * sin($t);
        $y = $ex * sin($t) + $ey * cos($t);
        return [$cLon + $x / $k, $cLat - $y];
    }

    /**
     * Inverso di fracToLonLat(): il punto [lon, lat] in frazioni
     * dell'immagine (0..1 dentro l'immagine, fuori se il punto cade fuori).
     * Usato per allineare due riprese dalle coordinate (ComparisonRunner).
     */
    public static function lonLatToFrac(array $geo, float $lon, float $lat): array
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $geo['bbox'];
        $rotation = (float) ($geo['rotation'] ?? 0);
        if (abs($rotation) < 0.01) {
            return [($lon - $minLon) / ($maxLon - $minLon), ($maxLat - $lat) / ($maxLat - $minLat)];
        }
        $cLon = ($minLon + $maxLon) / 2;
        $cLat = ($minLat + $maxLat) / 2;
        $k = ($geo['rotation_model'] ?? null) === self::ROTATION_MODEL
            ? self::lonScale($cLat)
            : 1.0;
        $x = ($lon - $cLon) * $k;
        $y = $cLat - $lat;
        $t = deg2rad($rotation);
        $ex = $x * cos($t) + $y * sin($t);
        $ey = -$x * sin($t) + $y * cos($t);
        return [$ex / (($maxLon - $minLon) * $k) + 0.5, $ey / ($maxLat - $minLat) + 0.5];
    }

    /**
     * Da frazioni dell'immagine a gradi come sei coefficienti: lon = a + b·fx +
     * c·fy, lat = d + e·fx + f·fy. È la stessa trasformazione di fracToLonLat
     * (lineare in entrambi i modelli di rotazione), nella forma che serve al
     * browser (geo-bar.js) e ai GeoTIFF.
     *
     * @return float[]|null [a, b, c, d, e, f]
     */
    public static function affine(?array $geo): ?array
    {
        if (!$geo) {
            return null;
        }
        [$lon0, $lat0] = self::fracToLonLat($geo, 0.0, 0.0);
        [$lonX, $latX] = self::fracToLonLat($geo, 1.0, 0.0);
        [$lonY, $latY] = self::fracToLonLat($geo, 0.0, 1.0);
        return [$lon0, $lonX - $lon0, $lonY - $lon0, $lat0, $latX - $lat0, $latY - $lat0];
    }

    /** Rapporto fra la lunghezza a terra di un grado di longitudine e di un
     * grado di latitudine alla latitudine data. */
    public static function lonScale(float $lat): float
    {
        return max(1e-6, cos(deg2rad($lat)));
    }

    // ---------- Misure a terra ----------

    public static function distanceM(array $p, array $q): float
    {
        $dx = ($q[0] - $p[0]) * 111320 * cos(deg2rad(($p[1] + $q[1]) / 2));
        $dy = ($q[1] - $p[1]) * 111320;
        return hypot($dx, $dy);
    }

    public static function lengthM(array $points): float
    {
        $sum = 0.0;
        $m = self::local($points);
        for ($i = 1; $i < count($m); $i++) {
            $sum += hypot($m[$i][0] - $m[$i - 1][0], $m[$i][1] - $m[$i - 1][1]);
        }
        return $sum;
    }

    public static function areaM2(array $points): float
    {
        return abs(self::signedArea($points));
    }

    /** Area con segno: positiva se i vertici girano in senso antiorario. */
    public static function signedArea(array $points): float
    {
        $sum = 0.0;
        $m = self::local($points);
        foreach ($m as $i => $p) {
            $q = $m[($i + 1) % count($m)];
            $sum += $p[0] * $q[1] - $q[0] * $p[1];
        }
        return $sum / 2;
    }

    /** Punti in metri attorno al primo (errore trascurabile a scala di una ripresa). */
    private static function local(array $points): array
    {
        [$lon0, $lat0] = $points[0];
        $k = cos(deg2rad($lat0));
        return array_map(fn($p) => [($p[0] - $lon0) * 111320 * $k, ($p[1] - $lat0) * 111320], $points);
    }
}
