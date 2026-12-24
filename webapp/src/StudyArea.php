<?php

/**
 * Aree fra cui scegliere per una serie temporale o una mappa dei danni: quella
 * dello studio, le sue zone di conteggio e, se lo studio non ha un'area, quella
 * dell'ultima ripresa georiferita.
 */
final class StudyArea
{
    /** @return array<string,array{name:string, ring:array, km2:float}> chiave => area */
    public static function choices(array $study): array
    {
        $out = [];
        $bbox = json_decode($study['bbox_json'] ?? '', true);
        if (is_array($bbox) && count($bbox) === 4) {
            $out['study'] = self::area('Area dello studio', self::ring(array_map('floatval', $bbox)));
        } else {
            foreach (Capture::forStudy((int) $study['id']) as $c) {
                if ($geo = Capture::resolveGeoRef($c)) {
                    $corners = array_map(fn($p) => Capture::fracToLonLat($geo, $p[0], $p[1]), [[0, 0], [1, 0], [1, 1], [0, 1]]);
                    $out['capture'] = self::area('Area della ripresa "' . ($c['label'] ?: '#' . $c['id']) . '"', $corners);
                    break;
                }
            }
        }
        foreach (StudyZone::forStudy((int) $study['id']) as $z) {
            if ($z['polygon']) {
                $out['zone:' . $z['id']] = self::area('Zona: ' . $z['name'], $z['polygon']);
            }
        }
        return $out;
    }

    /**
     * L'area scelta come rettangolo, allargata di $marginM metri per lato.
     * @return array{0:string, 1:array} nome e [ovest, sud, est, nord]
     */
    public static function pick(array $study, string $area, float $marginM = 0): array
    {
        $choice = self::choices($study)[$area] ?? null;
        if (!$choice) {
            throw new InvalidArgumentException('Area non trovata: lo studio non ha un\'area o la zona è stata eliminata.');
        }
        $bbox = self::bbox($choice['ring']);
        return [$choice['name'], $marginM > 0 ? array_map(fn($v) => round($v, 7), self::grow($bbox, $marginM)) : $bbox];
    }

    private static function area(string $name, array $ring): array
    {
        return ['name' => $name, 'ring' => array_map(fn($p) => [round($p[0], 7), round($p[1], 7)], $ring), 'km2' => GisExport::areaM2($ring) / 1e6];
    }

    public static function ring(array $bbox): array
    {
        [$x0, $y0, $x1, $y1] = $bbox;
        return [[$x0, $y0], [$x1, $y0], [$x1, $y1], [$x0, $y1]];
    }

    public static function bbox(array $ring): array
    {
        $x = array_column($ring, 0);
        $y = array_column($ring, 1);
        return [min($x), min($y), max($x), max($y)];
    }

    /** Il rettangolo allargato di $meters su ogni lato. */
    public static function grow(array $bbox, float $meters): array
    {
        $dy = $meters / 111320;
        $dx = $dy / ImageRotateCrop::lonScale(($bbox[1] + $bbox[3]) / 2);
        return [max(-180, $bbox[0] - $dx), max(-90, $bbox[1] - $dy), min(180, $bbox[2] + $dx), min(90, $bbox[3] + $dy)];
    }
}
