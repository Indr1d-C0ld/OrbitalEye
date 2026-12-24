<?php

/**
 * Animazioni nel tempo di un'area, in MP4 e GIF: dalle riprese dello studio
 * oppure dall'archivio pubblico, un'immagine all'anno da Landsat (dal 1984) o
 * al mese da Sentinel-2 (dal 2016), senza consumare la quota Copernicus (vedi
 * python-service/app/core/archive.py e animation.py).
 */
final class Animation
{
    public const SOURCES = [
        'captures' => 'Riprese dello studio',
        'landsat' => 'Archivio Landsat, dal 1984 (30 m)',
        'sentinel2' => 'Archivio Sentinel-2, dal 2016 (10 m)',
    ];
    public const SIZES = [720, 1080, 1600];
    public const MAX_FRAMES = 60;
    /** Lato dell'area: sotto, l'archivio darebbe quattro pixel ingranditi; sopra, troppi fogli da leggere. */
    private const ARCHIVE_SIDE_M = ['landsat' => [3000, 150000], 'sentinel2' => [1000, 60000]];
    /** Pixel dell'archivio per pixel dell'animazione: ingrandire di più non aggiunge niente. */
    private const ARCHIVE_PX_M = ['landsat' => 30, 'sentinel2' => 10];
    private const FILES = ['mp4' => 'video/mp4', 'gif' => 'image/gif', 'cover' => 'image/jpeg'];

    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM animations WHERE study_id = :s ORDER BY id DESC');
        $stmt->execute([':s' => $studyId]);
        return array_map([self::class, 'decode'], $stmt->fetchAll());
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM animations WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? self::decode($row) : null;
    }

    private static function decode(array $row): array
    {
        return ['id' => (int) $row['id'], 'study_id' => (int) $row['study_id'], 'title' => $row['title'], 'source' => $row['source'],
            'info' => json_decode($row['info_json'], true), 'paths' => json_decode($row['paths_json'], true), 'created_at' => $row['created_at']];
    }

    /** Riprese che si possono animare: hanno le coordinate. Nell'ordine della data reale. */
    public static function usable(int $studyId): array
    {
        $out = [];
        foreach (Capture::forStudy($studyId) as $c) {
            $geo = Capture::resolveGeoRef($c);
            if (!$geo) {
                continue;
            }
            $info = ImageryAttribution::forCapture($c);
            $out[] = ['capture' => $c, 'geo' => $geo, 'date' => $info['date'] ?: ($c['capture_date'] ?: null), 'info' => $info, 'label' => $c['label'] ?: 'Ripresa #' . $c['id']];
        }
        usort($out, fn($a, $b) => [$a['date'] ?? '9999', (int) $a['capture']['id']] <=> [$b['date'] ?? '9999', (int) $b['capture']['id']]);
        return $out;
    }

    /** Lavoro "animation". */
    public static function run(array $p, ?callable $progress = null): array
    {
        $progress = $progress ?? fn() => null;
        $study = Study::find((int) ($p['study_id'] ?? 0));
        if (!$study) {
            throw new InvalidArgumentException('Studio non trovato');
        }
        $source = (string) ($p['source'] ?? 'captures');
        if (!isset(self::SOURCES[$source])) {
            throw new InvalidArgumentException('Fonte dell\'animazione non valida.');
        }
        $side = in_array((int) ($p['side'] ?? 0), self::SIZES, true) ? (int) $p['side'] : 1080;
        $margin = max(0, min(50000, (float) ($p['margin_m'] ?? 0)));
        [$areaName, $bbox] = StudyArea::pick($study, (string) ($p['area'] ?? 'study'), $margin);
        $temporary = [];
        try {
            $work = $source === 'captures'
                ? self::fromCaptures((int) $study['id'], $p, $bbox, $side)
                : self::fromArchive($source, $p, $bbox, $side, $progress, $temporary);
            $progress(75, 'Composizione dell\'animazione…');
            $times = array_map(fn($f) => $f['date'] ? strtotime($f['date'] . ' UTC') : null, $work['frames']);
            $known = array_filter($times, fn($t) => $t !== null) ?: [0];
            [$t0, $t1] = [min($known), max($known)];
            $frames = [];
            foreach ($work['frames'] as $i => $f) {
                $strip = self::strip($work['width'], $f['text'], $f['credit']);
                if ($strip !== null) {
                    $path = 'processed/' . bin2hex(random_bytes(8)) . '.png';
                    file_put_contents(Config::storageRoot() . '/' . $path, $strip);
                    $temporary[] = $path;
                }
                $frames[] = ['path' => $f['path'], 'affine' => $f['affine'], 'strip' => $strip === null ? null : $path,
                    // Senza data non si sa a che punto è: la barra del tempo non si disegna.
                    'at' => $times[$i] === null ? null : ($t1 > $t0 ? round(($times[$i] - $t0) / ($t1 - $t0), 4) : 1)];
            }
            $r = (new PythonServiceClient())->post('/sources/animation', [
                'bbox' => $work['bbox'], 'width' => $work['width'], 'height' => $work['height'], 'frames' => $frames,
                'seconds' => max(0.2, min(5, (float) ($p['seconds'] ?? 1.2))), 'fade' => ($p['fade'] ?? true) !== false,
                // Le immagini dell'archivio sono già sovrapposte al pixel.
                'steady' => $source === 'captures' && ($p['steady'] ?? true) !== false,
            ], 900);
        } finally {
            foreach ($temporary as $path) {
                @unlink(Config::storageRoot() . '/' . $path);
            }
        }
        $progress(95, 'Salvataggio…');
        $title = is_string($p['title'] ?? null) ? trim($p['title']) : '';
        $dates = array_values(array_filter(array_column($work['frames'], 'date')));
        $info = [
            'bbox' => $work['bbox'], 'width' => $r['width'], 'height' => $r['height'], 'frames' => count($frames), 'from' => $dates ? min($dates) : null, 'to' => $dates ? max($dates) : null,
            'bytes' => $r['bytes'], 'credits' => array_values(array_unique(array_column($work['frames'], 'credit'))), 'is_esri' => $work['is_esri'],
            'missing' => $work['missing'], 'errors' => $work['errors'], 'area_name' => $areaName,
            'steadied' => $r['steadied'] ? count(array_filter($r['steadied'])) : null,
        ];
        $db = Database::get();
        try {
            $db->prepare('INSERT INTO animations (study_id, title, source, info_json, paths_json) VALUES (:s, :t, :so, :i, :p)')
                ->execute([':s' => (int) $study['id'], ':t' => mb_substr($title !== '' ? $title : $work['title'], 0, 120), ':so' => $source, ':i' => json_encode($info), ':p' => json_encode($r['paths'])]);
        } catch (Throwable $e) {
            Comparison::deleteResultFiles(json_encode($r['paths']));
            throw Study::find((int) $study['id']) ? $e : new RuntimeException('Lo studio è stato eliminato durante la composizione.', 0, $e);
        }
        $id = (int) $db->lastInsertId();
        Study::touch((int) $study['id']);
        return ['animation_id' => $id];
    }

    private static function fromCaptures(int $studyId, array $p, array $bbox, int $side): array
    {
        $wanted = array_map('intval', (array) ($p['capture_ids'] ?? []));
        $chosen = array_values(array_filter(self::usable($studyId), fn($u) => in_array((int) $u['capture']['id'], $wanted, true)));
        if (count($chosen) < 2) {
            throw new InvalidArgumentException('Scegli almeno due riprese con le coordinate.');
        }
        if (count($chosen) > self::MAX_FRAMES) {
            throw new InvalidArgumentException('Al massimo ' . self::MAX_FRAMES . ' riprese per animazione.');
        }
        $frames = $outside = [];
        $finest = INF;
        foreach ($chosen as $u) {
            // Una ripresa di un altro posto darebbe un fotogramma vuoto.
            $inside = false;
            foreach ([[0.5, 0.5], [0, 0], [1, 0], [1, 1], [0, 1]] as [$x, $y]) {
                [$fx, $fy] = Capture::lonLatToFrac($u['geo'], $bbox[0] + $x * ($bbox[2] - $bbox[0]), $bbox[1] + $y * ($bbox[3] - $bbox[1]));
                [$lon, $lat] = Capture::fracToLonLat($u['geo'], $x, $y);
                $inside = $inside || ($fx > 0 && $fx < 1 && $fy > 0 && $fy < 1) || ($lon > $bbox[0] && $lon < $bbox[2] && $lat > $bbox[1] && $lat < $bbox[3]);
            }
            if (!$inside) {
                $outside[] = '"' . $u['label'] . '"';
                continue;
            }
            $finest = min($finest, Capture::effectiveResolution($u['capture']) ?? INF);
            $frames[] = ['path' => $u['capture']['relative_path'], 'affine' => Capture::affine($u['geo']), 'date' => $u['date'],
                'text' => $u['date'] ? format_date_it($u['date']) : 'data non nota', 'credit' => ImageryAttribution::publicationCredit($u['info'])];
        }
        if ($outside) {
            // Tutte insieme: dirne una per volta costringe a un tentativo ciascuna.
            throw new InvalidArgumentException((count($outside) === 1 ? "La ripresa $outside[0] non copre l'area scelta: toglila"
                : count($outside) . ' riprese non coprono l\'area scelta (' . implode(', ', $outside) . '): toglile') . ', o scegli un\'altra area.');
        }
        [$w, $h] = self::size($bbox, $side, is_finite($finest) ? $finest / 1.5 : null);
        $dated = array_values(array_filter(array_column($frames, 'date')));
        return ['frames' => $frames, 'bbox' => $bbox, 'width' => $w, 'height' => $h, 'is_esri' => (bool) array_filter($chosen, fn($u) => $u['info']['is_esri']),
            'missing' => [], 'errors' => [], 'title' => $dated ? 'Dal ' . format_date_it(min($dated)) . ' al ' . format_date_it(max($dated)) : 'Riprese senza data'];
    }

    private static function fromArchive(string $source, array $p, array $bbox, int $side, callable $progress, array &$temporary): array
    {
        [$min, $max] = self::ARCHIVE_SIDE_M[$source];
        $bbox = StudyArea::grow($bbox, max(0, ($min - min(ImageGrid::ground($bbox))) / 2));
        if (max(ImageGrid::ground($bbox)) > $max) {
            throw new InvalidArgumentException('Area troppo grande per questo archivio: al massimo ' . $max / 1000 . ' km per lato.');
        }
        if (!iso_date($p['from'] ?? null) || !iso_date($p['to'] ?? null) || $p['from'] > $p['to']) {
            throw new InvalidArgumentException('Indica il periodo da coprire.');
        }
        $every = ($p['every'] ?? '') === 'month' ? 'month' : 'year';
        $months = array_values(array_unique(array_filter(array_map('intval', (array) ($p['months'] ?? [])), fn($m) => $m >= 1 && $m <= 12)));
        [$w, $h] = self::size($bbox, $side, self::ARCHIVE_PX_M[$source] / 2);
        $progress(5, 'Ricerca delle immagini più pulite nell\'archivio: ' . ($every === 'year' ? 'una all\'anno' : 'una al mese') . '. Può richiedere qualche minuto…');
        $r = (new PythonServiceClient())->post('/sources/archive', [
            'bbox' => $bbox, 'source' => $source, 'every' => $every, 'date_from' => $p['from'], 'date_to' => $p['to'], 'months' => $months, 'width' => $w, 'height' => $h, 'time_budget_s' => 600,
        ], 840);
        array_push($temporary, ...array_column($r['frames'], 'path'));
        if (count($r['frames']) < 2) {
            throw new RuntimeException('L\'archivio ha meno di due immagini pulite nel periodo' . ($r['errors'] ? ' (' . implode(' ', $r['errors']) . ')' : '') . ': allarga le date o i mesi.');
        }
        $affine = [$bbox[0], $bbox[2] - $bbox[0], 0.0, $bbox[3], 0.0, $bbox[1] - $bbox[3]];
        $frames = array_map(fn($f) => ['path' => $f['path'], 'affine' => $affine, 'date' => $f['date'],
            'text' => empty($f['merged']) || count($f['merged']) < 2 ? format_date_it($f['date']) : $f['label'] . ' (' . count($f['merged']) . ' passaggi uniti)', 'credit' => $r['credit']], $r['frames']);
        return ['frames' => $frames, 'bbox' => $bbox, 'width' => $w, 'height' => $h, 'is_esri' => false, 'missing' => $r['missing'], 'errors' => $r['errors'],
            'title' => ($source === 'landsat' ? 'Landsat' : 'Sentinel-2') . ' dal ' . $r['frames'][0]['label'] . ' al ' . $r['frames'][count($r['frames']) - 1]['label']];
    }

    /** Lati pari, in proporzione al terreno, senza pixel più fini di quanto le immagini mostrino. */
    private static function size(array $bbox, int $side, ?float $finest): array
    {
        [$gw, $gh] = ImageGrid::ground($bbox);
        // Mai sotto i 480: la data deve restare leggibile.
        $side = $finest ? max(480, min($side, (int) round(max($gw, $gh) / $finest))) : $side;
        $k = $side / max($gw, $gh);
        return [max(64, (int) round($gw * $k / 2) * 2), max(64, (int) round($gh * $k / 2) * 2)];
    }

    /** Striscia trasparente con la data a sinistra e la fonte a destra, in PNG. Null senza il carattere. */
    public static function strip(int $width, string $text, string $credit): ?string
    {
        $font = ImageryAttribution::font();
        if (!$font) {
            return null;
        }
        // GD misura il carattere in punti a 96 dpi: px = pt × 96/72.
        $measure = function (string $t, float $px) use ($font): int {
            $b = imagettfbbox($px * 0.75, 0, $font, $t);
            return abs($b[2] - $b[0]);
        };
        $pad = max(8, (int) round($width * 0.014));
        $big = max(15.0, min(40.0, $width * 0.032));
        while ($big > 11 && $measure($text, $big) > $width - 2 * $pad) {
            $big--;
        }
        $small = max(9.0, $big * 0.42);
        // Se la fonte non sta accanto alla data, va sotto, su una riga sua.
        $below = $measure($text, $big) + $measure($credit, $small) + 3 * $pad > $width;
        while ($small > 7 && $measure($credit, $small) > $width - 2 * $pad) {
            $small -= 0.5;
        }
        $height = (int) round($big + ($below ? $small * 1.5 : 0) + 2.2 * $pad);
        $img = imagecreatetruecolor($width, $height);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 6, 10, 16, 42));
        imagealphablending($img, true);
        $y = (int) round($pad * 0.9 + $big * 0.88);
        imagettftext($img, $big * 0.75, 0, $pad, $y, imagecolorallocate($img, 255, 255, 255), $font, $text);
        imagettftext($img, $small * 0.75, 0, $below ? $pad : $width - $pad - $measure($credit, $small), $below ? (int) round($y + $small * 1.6) : $y,
            imagecolorallocate($img, 190, 210, 215), $font, $credit);
        ob_start();
        imagepng($img);
        return (string) ob_get_clean();
    }

    public static function rename(int $id, string $title): void
    {
        $title = mb_substr(trim($title), 0, 120);
        if ($title === '') {
            throw new InvalidArgumentException('Titolo mancante.');
        }
        Database::get()->prepare('UPDATE animations SET title = :t WHERE id = :id')->execute([':t' => $title, ':id' => $id]);
    }

    public static function delete(int $id): void
    {
        if ($a = self::find($id)) {
            Database::get()->prepare('DELETE FROM animations WHERE id = :id')->execute([':id' => $id]);
            Comparison::deleteResultFiles(json_encode($a['paths']));
        }
    }

    /**
     * Invia un file dell'animazione, anche a pezzi: senza le richieste parziali
     * (Range) Safari non riproduce i video, e gli altri non saltano avanti.
     */
    public static function send(array $animation, string $kind, bool $download): never
    {
        $path = isset(self::FILES[$kind], $animation['paths'][$kind]) ? realpath(Config::storageRoot() . '/' . $animation['paths'][$kind]) : false;
        if (!$path) {
            respond_json(['error' => 'File non trovato'], 404);
        }
        $size = filesize($path);
        [$from, $to] = self::range($_SERVER['HTTP_RANGE'] ?? '', $size) ?? [0, $size - 1];
        if ($from > $to) {
            http_response_code(416);
            header("Content-Range: bytes */$size");
            exit;
        }
        session_write_close(); // un video lungo non deve bloccare le altre pagine
        if (!empty($_SERVER['HTTP_RANGE'])) {
            http_response_code(206);
            header("Content-Range: bytes $from-$to/$size");
        }
        header('Content-Type: ' . self::FILES[$kind]);
        header('Accept-Ranges: bytes');
        header('Cache-Control: private, max-age=86400');
        header('Content-Length: ' . ($to - $from + 1));
        if ($download) {
            header('Content-Disposition: attachment; filename="' . ExportBuilder::slug($animation['title'], 'animazione') . '.' . ($kind === 'cover' ? 'jpg' : $kind) . '"');
        }
        while (ob_get_level()) {
            ob_end_clean();
        }
        $f = fopen($path, 'rb');
        fseek($f, $from);
        for ($left = $to - $from + 1; $left > 0 && !feof($f) && !connection_aborted(); $left -= strlen($part)) {
            $part = fread($f, min(262144, $left));
            if ($part === false || $part === '') {
                break;
            }
            echo $part;
            flush();
        }
        exit;
    }

    /** @return array{0:int,1:int}|null primo e ultimo byte; null se va mandato tutto; primo > ultimo se la richiesta è fuori dal file */
    public static function range(string $header, int $size): ?array
    {
        if (!preg_match('/^bytes=(\d*)-(\d*)$/', trim($header), $m) || ($m[1] === '' && $m[2] === '')) {
            return null;
        }
        if ($m[1] === '') {
            return [max(0, $size - (int) $m[2]), (int) $m[2] ? $size - 1 : -1];
        }
        return [(int) $m[1], $m[2] === '' ? $size - 1 : min($size - 1, (int) $m[2])];
    }
}
