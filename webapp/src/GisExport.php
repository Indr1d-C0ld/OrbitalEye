<?php

/**
 * Livelli geografici di una ripresa o di un confronto, in KML (Google Earth) e
 * GeoJSON (QGIS): impronta delle riprese, annotazioni, misure, oggetti
 * rilevati, zone di conteggio, differenze e oggetti cambiati.
 *
 * Tutto parte dalle frazioni dell'immagine e passa per Capture::fracToLonLat:
 * le posizioni sono esatte anche per le riprese ruotate. I file contengono
 * coordinate: sono esportazioni per l'analista, non pubblicazioni.
 */
final class GisExport
{
    private const OBJECT_COLOR = '#00fff2';
    private const STATUS = [
        'appeared' => ['comparso', '#3dff8a'],
        'disappeared' => ['sparito', '#ff3d5a'],
        'unchanged' => ['rimasto', '#8a99a8'],
    ];

    /**
     * Riferimento geografico della ripresa: ['geo' => ..., 'warning' => ...],
     * null se non se ne conosce nessuno.
     */
    public static function geoRef(array $capture): ?array
    {
        if ($geo = Capture::resolveGeoRef($capture)) {
            return ['geo' => $geo, 'warning' => null];
        }
        // Unico ripiego ammesso: una ripresa originale caricata a mano, per la
        // quale l'area dello studio è l'unica indicazione disponibile. Mai per
        // una derivata (ritaglio o copia): lì l'area dello studio è sicuramente
        // sbagliata.
        $meta = json_decode($capture['meta_json'] ?? '', true);
        $study = Study::find((int) $capture['study_id']);
        $bbox = json_decode($study['bbox_json'] ?? '', true);
        if ((is_array($meta) && !empty($meta['source_capture_id'])) || !is_array($bbox) || count($bbox) !== 4) {
            return null;
        }
        return [
            'geo' => ['bbox' => array_map('floatval', $bbox), 'rotation' => 0.0, 'rotation_model' => null],
            'warning' => 'Ripresa caricata a mano, senza coordinate proprie: posizioni ricavate dall\'area dello studio, approssimate.',
        ];
    }

    /** @return array{title:string, warning:?string, layers:array}|null null senza coordinate */
    public static function forCapture(array $capture): ?array
    {
        $ref = self::geoRef($capture);
        if (!$ref) {
            return null;
        }
        $id = (int) $capture['id'];
        return [
            'title' => $capture['label'] ?: ('Ripresa #' . $id),
            'warning' => $ref['warning'],
            'layers' => self::layers([
                'footprint' => ['Impronta', [self::footprint($capture, $ref['geo'])]],
                ...self::annotationLayers(Annotation::forTarget((int) $capture['study_id'], 'capture' . $id . '_analyze'), $ref['geo']),
                'objects' => ['Oggetti rilevati', self::objects($capture, $ref['geo'])],
                'zones' => ['Zone di conteggio', self::zones((int) $capture['study_id'])],
            ]),
        ];
    }

    /** Livelli di un confronto: posizioni nella griglia della ripresa A. */
    public static function forComparison(array $comparison): ?array
    {
        $a = Capture::find((int) $comparison['capture_a_id']);
        $b = Capture::find((int) $comparison['capture_b_id']);
        $ref = $a ? self::geoRef($a) : null;
        if (!$ref || !$b) {
            return null;
        }
        $geo = $ref['geo'];
        $refB = Capture::resolveGeoRef($b);

        $regions = [];
        foreach (json_decode($comparison['regions_json'] ?? '', true) ?: [] as $i => $r) {
            $w = max(1, (int) $a['width']);
            $h = max(1, (int) $a['height']);
            $regions[] = self::feature('Polygon', self::rect($geo, $r['x'] / $w, $r['y'] / $h, $r['w'] / $w, $r['h'] / $h),
                'Differenza #' . ($i + 1), null, '#ffb020', ['n' => $i + 1, 'area_m2' => $r['area_m2'] ?? null, 'area_px' => $r['area'] ?? null]);
        }

        $total = (int) (json_decode($comparison['stats_json'] ?? '', true)['num_regions'] ?? 0);

        $changes = [];
        $objects = json_decode($comparison['objects_json'] ?? '', true) ?: [];
        foreach ($objects['objects'] ?? [] as $o) {
            [$word, $color] = self::STATUS[$o['status']] ?? [$o['status'], self::OBJECT_COLOR];
            $changes[] = self::object($geo, $o, ucfirst((string) $o['label']) . ' ' . $word, $color, [
                'status' => $o['status'],
                'type' => ObjectChange::typeText($o),
                'distance_m' => $o['distance_m'] ?? null,
            ]);
        }
        return [
            'title' => $comparison['title'] ?: ('Confronto #' . $comparison['id']),
            'warning' => $ref['warning'],
            'layers' => self::layers([
                'footprint' => ['Impronte delle riprese', array_filter([
                    self::footprint($a, $geo, 'A — '), $refB ? self::footprint($b, $refB, 'B — ') : null])],
                // Nel confronto restano le regioni più estese, non tutte.
                'changes' => [$regions && $total > count($regions)
                    ? 'Differenze: le ' . count($regions) . ' più estese di ' . $total : 'Differenze', $regions],
                'object_changes' => ['Oggetti cambiati', $changes],
                ...self::annotationLayers(Annotation::forComparison((int) $comparison['id']), $geo),
                'zones' => ['Zone di conteggio', self::zones((int) $comparison['study_id'])],
            ]),
        ];
    }

    /** Zone oltre la soglia di una mappa dei danni (vedi DamageMap). */
    public static function forDamage(array $map, ?float $threshold = null): ?array
    {
        $found = DamageMap::atThreshold($map, $threshold);
        if (!$found) {
            return null;
        }
        $threshold = $found['threshold'];
        $spots = [];
        foreach ($found['spots'] as $i => $s) {
            $spots[] = self::feature($s['polygon'] ? 'Polygon' : 'Point', $s['polygon'] ?: [$s['center']], 'Zona ' . ($i + 1), null, '#ff7a1a',
                ['area_m2' => $s['area_m2'], 't_max' => $s['t_max']]);
        }
        return [
            'title' => $map['title'],
            'warning' => 'Cambiamento dell\'eco radar dopo il ' . format_date_it($map['event_date']) . ' (metodo PWTT, T > ' . str_replace('.', ',', (string) $threshold)
                . '): stima automatica, non verificata.' . (isset($found['control_share'])
                    ? ' Superficie oltre la soglia negli ultimi passaggi prima dell\'evento: ' . str_replace('.', ',', (string) round($found['control_share'] * 100, 1))
                        . '%; dopo: ' . str_replace('.', ',', (string) round($found['share'] * 100, 1)) . '%.' : '')
                . ' Contiene dati Copernicus Sentinel modificati.',
            'layers' => self::layers([
                'area' => ['Area analizzata', [self::feature('Polygon', StudyArea::ring($map['bbox']), 'Area analizzata', null, '#8a99a8')]],
                'damage' => ['Zone cambiate', $spots],
            ]),
        ];
    }

    /** Navi di un passaggio radar (vedi ShipScan). */
    /** Manda il file al browser. */
    public static function send(array $export, string $format, string $name): never
    {
        header('Content-Type: ' . ($format === 'geojson' ? 'application/geo+json' : 'application/vnd.google-earth.kml+xml'));
        header('Content-Disposition: attachment; filename="' . $name . '.' . $format . '"');
        echo $format === 'geojson' ? self::geoJson($export) : self::kml($export);
        exit;
    }

    public static function forShips(array $scan): array
    {
        $when = gmdate('d/m/Y H:i', strtotime($scan['pass_at'])) . ' UTC';
        $layer = fn(bool $fixed, string $color) => array_map(fn($s) => self::feature('Point', [[$s['lon'], $s['lat']]], ($fixed ? 'Punto fisso' : 'Nave') . ' ~' . $s['length_m'] . ' m', null, $color,
            ['length_m' => $s['length_m'], 'width_m' => $s['width_m'], 'axis_deg' => $s['axis_deg'], 'contrast_db' => $s['contrast_db'], 'near_shore' => $s['near_shore'] ?: null, 'seen_at' => $scan['pass_at']]),
            array_values(array_filter($scan['ships'], fn($s) => $s['fixed'] === $fixed)));
        return [
            'title' => 'Navi dal radar, ' . $when,
            'warning' => 'Echi radar forti sull\'acqua il ' . $when . ': rilevamento automatico, non verificato. Le misure hanno un errore di 20-30 m. Contiene dati Copernicus Sentinel modificati; costa: ESA WorldCover 2021.',
            'layers' => self::layers([
                'area' => ['Area cercata', [self::feature('Polygon', StudyArea::ring($scan['bbox']), 'Area cercata', null, '#8a99a8')]],
                'ships' => ['Navi', $layer(false, '#00e5ff')],
                'fixed' => ['Già presenti nei passaggi prima (boe, piattaforme, navi ferme)', $layer(true, '#9aa4b2')],
            ]),
        ];
    }

    /** Punti di calore (vedi Hotspots). */
    public static function forHotspots(array $study, array $points): array
    {
        return [
            'title' => 'Punti di calore — ' . $study['title'],
            'warning' => 'Fonte NASA FIRMS (VIIRS): ogni punto è il centro di un pixel di circa 375 m in cui qualcosa era molto più caldo dei dintorni, non la posizione esatta né la causa.',
            'layers' => self::layers(['hotspots' => ['Punti di calore', array_map(fn($h) => self::feature('Point', [[(float) $h['lon'], (float) $h['lat']]],
                gmdate('d/m/Y H:i', strtotime($h['time'])) . ' UTC', null, '#ff5a1f',
                ['time' => $h['time'], 'satellite' => $h['satellite'], 'frp_mw' => (float) $h['frp_mw'], 'confidence' => $h['confidence'], 'night' => (bool) $h['night']]), $points)]]),
        ];
    }

    /** Toglie i livelli vuoti. */
    private static function layers(array $layers): array
    {
        $out = [];
        foreach ($layers as $key => [$name, $features]) {
            $features = array_values(array_filter($features));
            if ($features) {
                $out[$key] = ['name' => $name, 'features' => $features];
            }
        }
        return $out;
    }

    private static function feature(string $type, array $points, string $name, ?string $description, ?string $color, array $props = []): array
    {
        return ['type' => $type, 'points' => $points, 'name' => $name, 'description' => trim((string) $description),
            'color' => preg_match('/^#[0-9a-f]{6}$/i', (string) $color) ? $color : self::OBJECT_COLOR,
            'props' => array_filter($props, fn($v) => $v !== null && $v !== '')];
    }

    private static function rect(array $geo, float $x, float $y, float $w, float $h): array
    {
        return array_map(fn($p) => Capture::fracToLonLat($geo, $p[0], $p[1]), [[$x, $y], [$x + $w, $y], [$x + $w, $y + $h], [$x, $y + $h]]);
    }

    private static function footprint(array $capture, array $geo, string $prefix = ''): array
    {
        $info = ImageryAttribution::forCapture($capture);
        $mpp = Capture::resolveMpp($capture);
        return self::feature('Polygon', self::rect($geo, 0, 0, 1, 1), $prefix . ($capture['label'] ?: ('Ripresa #' . $capture['id'])), null, '#5aa9ff', [
            'capture_id' => (int) $capture['id'],
            'date' => $info['date'] ?? $capture['capture_date'],
            'credit' => $info['credit'],
            'pixel_size_m' => $mpp ? round(($mpp['mpp_x'] + $mpp['mpp_y']) / 2, 3) : null,
        ]);
    }

    /** Annotazioni e misure, in due livelli. */
    private static function annotationLayers(array $rows, array $geo): array
    {
        $shapes = $measures = [];
        foreach ($rows as $r) {
            $c = json_decode($r['coords_json'] ?? '', true);
            if (!is_array($c)) {
                continue;
            }
            $isMeasure = $r['shape_type'] === 'measure';
            if ($isMeasure) {
                $points = [[$c['x1'] ?? 0, $c['y1'] ?? 0], [$c['x2'] ?? 0, $c['y2'] ?? 0]];
            } elseif ($r['shape_type'] === 'polygon' || $r['shape_type'] === 'polyline') {
                $points = $c['points'] ?? [];
            } elseif (isset($c['w'], $c['h'])) {
                [$x, $y, $w, $h] = [$c['x'] ?? 0, $c['y'] ?? 0, $c['w'], $c['h']];
                $points = [[$x, $y], [$x + $w, $y], [$x + $w, $y + $h], [$x, $y + $h]];
            } else {
                continue;
            }
            $points = array_map(fn($p) => Capture::fracToLonLat($geo, (float) ($p[0] ?? 0), (float) ($p[1] ?? 0)), $points);
            $closed = !$isMeasure && $r['shape_type'] !== 'polyline';
            if (count($points) < ($closed ? 3 : 2)) {
                continue;
            }
            $feature = self::feature($closed ? 'Polygon' : 'LineString', $points,
                $r['label'] ?: (($isMeasure ? 'Misura' : 'Annotazione') . ' #' . $r['id']), $r['notes'], $r['color'],
                $closed ? ['area_m2' => round(self::areaM2($points), 1)] : ['length_m' => round(self::lengthM($points), 2)]);
            if ($isMeasure) {
                $measures[] = $feature;
            } else {
                $shapes[] = $feature;
            }
        }
        return ['annotations' => ['Annotazioni', $shapes], 'measures' => ['Misure', $measures]];
    }

    /** Oggetti del rilevamento, corretti con le verifiche dell'analista. */
    private static function objects(array $capture, array $geo): array
    {
        $det = VerifiedObjects::forCapture($capture);
        $out = [];
        foreach ($det['result']['objects'] ?? [] as $i => $o) {
            $out[] = self::object($geo, $o, ucfirst((string) ($o['label'] ?? $o['class'])) . ' #' . ($o['n'] ?? $i + 1), self::OBJECT_COLOR, [
                'type' => $o['type_name'] ?? null,
                'added_by_analyst' => !empty($o['added']) ? true : null,
            ]);
        }
        return $out;
    }

    private static function object(array $geo, array $o, string $name, string $color, array $props): ?array
    {
        $polygon = array_values(array_filter($o['polygon'] ?? [], fn($p) => is_array($p) && count($p) === 2));
        $shape = count($polygon) >= 3 ? $polygon : (is_array($o['center'] ?? null) ? [$o['center']] : null);
        if (!$shape) {
            return null;
        }
        $points = array_map(fn($p) => Capture::fracToLonLat($geo, (float) $p[0], (float) $p[1]), $shape);
        return self::feature(count($points) > 1 ? 'Polygon' : 'Point', $points, $name, null, $color, $props + [
            'class' => $o['class'] ?? null,
            'verified' => (bool) ($o['verified'] ?? false),
            // La confidenza di un oggetto aggiunto a mano non esiste.
            'confidence' => empty($o['added']) ? ($o['confidence'] ?? null) : null,
            'length_m' => $o['size_m'][0] ?? null,
            'width_m' => $o['size_m'][1] ?? null,
        ]);
    }

    private static function zones(int $studyId): array
    {
        return array_map(fn($z) => $z['polygon']
            ? self::feature('Polygon', $z['polygon'], $z['name'], null, '#c084fc', ['area_m2' => round(self::areaM2($z['polygon']), 1)])
            : null, StudyZone::forStudy($studyId));
    }

    /** Punti in metri attorno al primo (errore trascurabile a scala di una ripresa). */
    private static function local(array $points): array
    {
        [$lon0, $lat0] = $points[0];
        $k = cos(deg2rad($lat0));
        return array_map(fn($p) => [($p[0] - $lon0) * 111320 * $k, ($p[1] - $lat0) * 111320], $points);
    }

    private static function lengthM(array $points): float
    {
        $sum = 0.0;
        $m = self::local($points);
        for ($i = 1; $i < count($m); $i++) {
            $sum += hypot($m[$i][0] - $m[$i - 1][0], $m[$i][1] - $m[$i - 1][1]);
        }
        return $sum;
    }

    /** Area con segno: positiva se i vertici girano in senso antiorario. */
    private static function signedArea(array $points): float
    {
        $sum = 0.0;
        $m = self::local($points);
        foreach ($m as $i => $p) {
            $q = $m[($i + 1) % count($m)];
            $sum += $p[0] * $q[1] - $q[0] * $p[1];
        }
        return $sum / 2;
    }

    public static function distanceM(array $p, array $q): float
    {
        $dx = ($q[0] - $p[0]) * 111320 * cos(deg2rad(($p[1] + $q[1]) / 2));
        $dy = ($q[1] - $p[1]) * 111320;
        return hypot($dx, $dy);
    }

    public static function areaM2(array $points): float
    {
        return abs(self::signedArea($points));
    }

    /** Anello chiuso, in senso antiorario come chiede la RFC 7946. */
    private static function ring(array $points): array
    {
        if (self::signedArea($points) < 0) {
            $points = array_reverse($points);
        }
        $points[] = $points[0];
        return $points;
    }

    /** Coordinate come testo: 8 decimali, circa un millimetro. */
    private static function coordinate(array $p): array
    {
        return [round($p[0], 8), round($p[1], 8)];
    }

    public static function geoJson(array $export): string
    {
        $features = [];
        foreach ($export['layers'] as $key => $layer) {
            foreach ($layer['features'] as $f) {
                $points = array_map([self::class, 'coordinate'], $f['type'] === 'Polygon' ? self::ring($f['points']) : $f['points']);
                $features[] = [
                    'type' => 'Feature',
                    'geometry' => ['type' => $f['type'], 'coordinates' => match ($f['type']) {
                        'Polygon' => [$points],
                        'Point' => $points[0],
                        default => $points,
                    }],
                    'properties' => array_filter([
                        'layer' => $key,
                        'name' => $f['name'],
                        'description' => $f['description'],
                        'stroke' => $f['color'],
                    ], fn($v) => $v !== '') + $f['props'],
                ];
            }
        }
        $doc = ['type' => 'FeatureCollection', 'name' => $export['title'], 'features' => $features];
        if ($export['warning']) {
            $doc['properties'] = ['avviso' => $export['warning']];
        }
        // Senza questo, 41.9 può diventare 41.899999999999999.
        $precision = ini_set('serialize_precision', '-1');
        $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if ($precision !== false) {
            ini_set('serialize_precision', $precision);
        }
        return (string) $json;
    }

    public static function kml(array $export): string
    {
        // I caratteri di controllo non sono ammessi in XML nemmeno come entità.
        $esc = fn($s) => htmlspecialchars((string) preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f]/', '', (string) $s),
            ENT_XML1 | ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        // #rrggbb -> aabbggrr
        $color = fn(string $hex, string $alpha) => $alpha . substr($hex, 5, 2) . substr($hex, 3, 2) . substr($hex, 1, 2);
        $styles = [];
        $folders = '';
        foreach ($export['layers'] as $key => $layer) {
            $folders .= '<Folder id="' . $esc($key) . '"><name>' . $esc($layer['name']) . ' (' . count($layer['features']) . ")</name>\n";
            foreach ($layer['features'] as $f) {
                $style = 'c' . strtolower(substr($f['color'], 1));
                $styles[$style] ??= "<Style id=\"$style\"><IconStyle><color>{$color($f['color'], 'ff')}</color><scale>0.6</scale></IconStyle>"
                    . "<LineStyle><color>{$color($f['color'], 'ff')}</color><width>2</width></LineStyle>"
                    . "<PolyStyle><color>{$color($f['color'], '33')}</color></PolyStyle></Style>\n";
                $coords = implode(' ', array_map(function ($p) {
                    [$lon, $lat] = self::coordinate($p);
                    return sprintf('%.8F,%.8F,0', $lon, $lat);
                }, $f['type'] === 'Polygon' ? self::ring($f['points']) : $f['points']));
                $geometry = match ($f['type']) {
                    'Polygon' => "<Polygon><outerBoundaryIs><LinearRing><coordinates>$coords</coordinates></LinearRing></outerBoundaryIs></Polygon>",
                    'Point' => "<Point><coordinates>$coords</coordinates></Point>",
                    default => "<LineString><coordinates>$coords</coordinates></LineString>",
                };
                $data = '';
                foreach ($f['props'] as $k => $v) {
                    $data .= '<Data name="' . $esc($k) . '"><value>' . $esc(is_bool($v) ? ($v ? 'sì' : 'no') : $v) . '</value></Data>';
                }
                $folders .= '<Placemark><name>' . $esc($f['name']) . '</name>'
                    . ($f['description'] !== '' ? '<description>' . $esc($f['description']) . '</description>' : '')
                    . "<styleUrl>#$style</styleUrl>" . ($data !== '' ? "<ExtendedData>$data</ExtendedData>" : '') . $geometry . "</Placemark>\n";
            }
            $folders .= "</Folder>\n";
        }
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . '<kml xmlns="http://www.opengis.net/kml/2.2"><Document><name>' . $esc($export['title']) . ' — OrbitalEye</name>'
            . ($export['warning'] ? '<description>Attenzione: ' . $esc($export['warning']) . '</description>' : '')
            . "\n" . implode('', $styles) . $folders . '</Document></kml>';
    }
}
