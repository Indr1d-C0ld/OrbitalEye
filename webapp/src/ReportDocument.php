<?php

/**
 * Il documento di un rapporto (vedi IntelReport): una pagina HTML a sé, con
 * immagini e stile dentro, che si legge senza la piattaforma e si stampa in A4.
 *
 * Le coordinate non ci sono, salvo richiesta: chi riceve il rapporto non deve
 * per forza sapere dov'è il posto, e il file gira senza controllo. Con loro
 * resta fuori ciò che le farebbe ritrovare in un archivio pubblico: l'ora e il
 * satellite di un punto di calore, le marche di un aereo, l'ora di un passaggio.
 */
final class ReportDocument
{
    private const IMAGE_WIDTH = 1100;
    private const MAX_ROWS = 60;

    /** Segnaposto di un'immagine nel testo: scritte una per volta, trenta immagini non riempiono la memoria. */
    private const MARK = "\x00";
    /** @var array<array{0:string, 1:?float}> file e proporzioni delle immagini, nell'ordine */
    private static array $images = [];

    /**
     * Scrive il documento.
     * @param resource $to
     * @param int|null $number edizione, null per l'anteprima della bozza
     */
    public static function write($to, array $report, ?int $number = null): void
    {
        self::$images = [];
        $n = 0;
        foreach (explode(self::MARK, self::html($report, $number)) as $i => $part) {
            if ($i > 0) {
                [$path, $ratio] = self::$images[$n++];
                $data = self::image($path, $ratio);
                self::put($to, $data === null ? '<div class="small">Immagine non disponibile</div>' : '<img alt="" src="data:image/jpeg;base64,' . base64_encode($data) . '">');
            }
            self::put($to, $part);
        }
    }

    private static function put($to, string $text): void
    {
        if (fwrite($to, $text) !== strlen($text)) {
            throw new RuntimeException('Il file del rapporto non si può scrivere: controlla lo spazio su disco.');
        }
    }

    public static function render(array $report, ?int $number = null): string
    {
        $f = fopen('php://temp', 'w+');
        self::write($f, $report, $number);
        return stream_get_contents($f, -1, 0);
    }

    private static function html(array $report, ?int $number): string
    {
        $c = $report['content'];
        $study = Study::find($report['study_id']) ?? throw new RuntimeException('Studio non trovato');
        $e = self::escape(...);
        $has = fn(string $s) => in_array($s, $c['sections'], true);
        $exact = $c['coordinates'];
        $clean = fn(?string $t) => $exact ? (string) $t : self::withoutPlace((string) $t);
        $captures = array_values(array_filter(array_map(fn($id) => Capture::find($id), $c['captures'])));
        $comparisons = array_values(array_filter(array_map(fn($id) => ($x = Comparison::find($id)) ? ObjectChange::refresh($x) : null, $c['comparisons'])));
        // Tutto ciò che i confronti usano va dichiarato fra le fonti.
        $used = array_column($captures, null, 'id');
        foreach ($comparisons as $x) {
            foreach (['capture_a_id', 'capture_b_id'] as $k) {
                if (!isset($used[$x[$k]]) && ($cap = Capture::find((int) $x[$k]))) {
                    $used[$x[$k]] = $cap;
                }
            }
        }
        [$from, $to] = [$c['from'], $c['to']];
        $period = $from || $to ? trim(($from ? 'dal ' . format_date_it($from) : '') . ($to ? ' al ' . format_date_it($to) : '')) : null;

        $kinds = [];
        $parts = [];
        $figures = 0;
        foreach (ReportVocabulary::TEXTS as $key => $name) {
            if (in_array($key, ['question', 'summary'], true) && $c[$key] !== '') {
                $parts[] = "<section><h2>$name</h2>" . self::paragraphs($c[$key]) . '</section>';
            }
        }
        if ($c['judgments']) {
            $html = '<section><h2>Giudizi</h2><ol class="judgments">';
            foreach ($c['judgments'] as $j) {
                [$p, $range] = ReportVocabulary::PROBABILITY[$j['probability']] ?? ReportVocabulary::PROBABILITY['likely'];
                [$f] = ReportVocabulary::CONFIDENCE[$j['confidence']] ?? ReportVocabulary::CONFIDENCE['moderate'];
                $html .= '<li>' . self::paragraphs($j['text']) . '<div class="tags"><span class="tag">' . ucfirst($p) . ($range !== '—' ? " ($range)" : '') . "</span><span class=\"tag\">Fiducia $f</span></div>"
                    . ($j['basis'] !== '' ? '<div class="basis"><strong>Si basa su:</strong> ' . nl2br($e($j['basis'])) . '</div>' : '') . '</li>';
            }
            $parts[] = $html . '</ol></section>';
        }
        foreach (['gaps', 'outlook'] as $key) {
            if ($c[$key] !== '') {
                $parts[] = '<section><h2>' . ReportVocabulary::TEXTS[$key] . '</h2>' . self::paragraphs($c[$key]) . '</section>';
            }
        }

        if ($comparisons || $captures) {
            $html = '<section><h2>Immagini</h2>';
            foreach ($comparisons as $x) {
                $html .= self::comparison($x, $used, $figures, $exact);
            }
            foreach ($captures as $cap) {
                $html .= self::figure(Config::storageRoot() . '/' . $cap['relative_path'], Capture::displayRatio($cap),
                    'Figura ' . ++$figures . '. ' . $clean($cap['label'] ?: 'Ripresa #' . $cap['id']) . self::when($cap, $exact), ImageryAttribution::forCapture($cap)['credit']);
            }
            $parts[] = $html . '</section>';
        }

        $id = $report['study_id'];
        if ($has('timeline')) {
            // Le fonti lasciate fuori dal rapporto non ci rientrano da qui.
            $only = array_values(array_filter(['capture', 'change', 'series' => 'series', 'damage' => 'damage', 'hotspots' => 'hotspot', 'aircraft' => 'aircraft', 'ships' => 'ship'], fn($k) => is_int($k) || $has($k), ARRAY_FILTER_USE_KEY));
            $events = StudyTimeline::forStudy($id, $from, $to, $only);
            $parts[] = self::section('Cronologia', self::table(['Data', 'Fonte', 'Che cosa', 'Dettaglio'], array_map(fn($v) => [
                format_date_it($v['date']) . ($v['time'] && $exact ? ' ' . $v['time'] . ' UTC' : '') . (($v['until'] ?? null) && $v['until'] !== $v['date'] ? ' – ' . format_date_it($v['until']) : ''),
                StudyTimeline::KINDS[$v['kind']][0], $clean($v['title']), $clean($v['detail'])], $events), 'dated'), 'Nessun evento nel periodo.');
        }
        if ($has('objects')) {
            $html = '';
            foreach (['aircraft', 'ships'] as $group) {
                $h = ObjectHistory::forStudy($id, $group);
                $rows = [];
                foreach ($h['captures'] as $k => $x) {
                    if ($h['tracks'] && (!$from || $x['date'] >= $from) && (!$to || $x['date'] <= $to)) {
                        $rows[] = [format_date_it($x['date']), ...array_map(fn($v) => $v === null ? '—' : (string) $v, array_values($h['flow'][$k])), $x['verified'] ? 'verificati dall\'analista' : 'rilevamento automatico'];
                    }
                }
                $html .= count($rows) > 1 ? '<h3>' . self::escape(ObjectHistory::GROUPS[$group][0]) . '</h3>' . self::table(['Ripresa del', 'Presenti', 'Arrivati', 'Rimasti', 'Andati via', ''], $rows, 'dated') : '';
            }
            $parts[] = self::section('Arrivi e partenze', $html);
        }
        // Una fonte senza dati si dice in una riga, non in un capitolo: ma si dice.
        $silent = ['period' => [], 'study' => []];
        if ($has('series')) {
            $rows = [];
            foreach (StudyTimeline::forStudy($id, $from, $to, ['series']) as $v) {
                $rows[] = [format_date_it($v['date']) . ' – ' . format_date_it($v['until']), $clean($v['title']), $clean($v['detail'])];
                $kinds['sentinel'] = true;
            }
            $parts[] = self::section('Anomalie nelle serie Sentinel', self::table(['Periodo', 'Area', 'Valore'], $rows, 'dated'));
            if (!$rows) {
                $silent[AreaSeries::forStudy($id) ? 'period' : 'study'][] = 'serie Sentinel';
            }
        }
        if ($has('damage')) {
            $rows = [];
            foreach (StudyTimeline::forStudy($id, $from, $to, ['damage']) as $v) {
                $rows[] = [format_date_it($v['date']), $clean($v['title']), $clean($v['detail'])];
                $kinds['sentinel'] = true;
            }
            $parts[] = $rows ? self::section('Danni dal radar', self::table(['Evento', 'Mappa', 'Superficie cambiata'], $rows, 'dated')) : '';
        }
        if ($has('hotspots')) {
            $points = Hotspots::stored($id, $from, $to);
            if ($points) {
                $kinds['firms'] = true;
            } else {
                $silent[Hotspots::days($id) || SourceWatch::find($id, 'hotspots') ? 'period' : 'study'][] = 'punti di calore';
            }
            $parts[] = self::section('Punti di calore', $exact
                ? self::table(['Ora (UTC)', 'Satellite', 'Potenza', 'Confidenza', 'Lat, lon'], array_map(fn($h) => [gmdate('d/m/Y H:i', strtotime($h['time'])), $h['satellite'],
                    self::number((float) $h['frp_mw'], 1) . ' MW', Hotspots::CONFIDENCE[$h['confidence']] ?? $h['confidence'], sprintf('%.4F, %.4F', $h['lat'], $h['lon'])], array_reverse($points)), 'dated')
                : self::table(['Giorno (UTC)', 'Rilevamenti', 'Di notte', 'Potenza massima'], array_map(fn($d) => [format_date_it($d['date']), (string) $d['count'], (string) $d['night'], self::roughPower($d['frp_mw'])],
                    Hotspots::days($id, $from, $to)), 'dated'));
        }
        if ($has('aircraft')) {
            // Prima i militari di tutto il periodo: la tabella ha un limite, e sono quelli che si cercano.
            $rows = AircraftLog::rows($id, $from, $to, false, self::MAX_ROWS, true);
            if ($rows) {
                $kinds['adsb'] = true;
            } else {
                $silent[AircraftLog::days($id) || SourceWatch::find($id, 'aircraft') ? 'period' : 'study'][] = 'aerei con transponder';
            }
            $parts[] = self::section('Aerei con transponder', self::table($exact ? ['Data (UTC)', 'Dalle – alle', 'Velivolo', 'Marche / ICAO24', 'Nominativo', 'Note'] : ['Data (UTC)', 'Velivolo', 'Note'], array_map(fn($a) => array_merge(
                [format_date_it($a['date'])], $exact ? [substr($a['first_seen'], 11, 5) . ' – ' . substr($a['last_seen'], 11, 5)] : [], [$a['description'] ?: ($a['type'] ?: '—')],
                $exact ? [($a['registration'] ?: '—') . ' / ' . $a['hex'], $a['callsign'] ?: '—'] : [],
                [implode(', ', array_filter([$a['military'] ? 'militare' : '', $a['ground'] ? 'visto a terra' : '']))]), $rows), 'dated', AircraftLog::count($id, $from, $to)));
        }
        if ($has('ships')) {
            $html = '';
            $scans = ShipScan::forStudy($id);
            foreach ($scans as $s) {
                $day = substr($s['pass_at'], 0, 10);
                if (($from && $day < $from) || ($to && $day > $to)) {
                    continue;
                }
                $kinds['sentinel'] = true;
                $moving = array_values(array_filter($s['ships'], fn($x) => !$x['fixed']));
                $head = ['#', 'Lunghezza', 'Asse', 'Note'];
                $html .= '<h3>' . gmdate($exact ? 'd/m/Y H:i \U\T\C' : 'd/m/Y', strtotime($s['pass_at'])) . ' — ' . $e(ShipScan::summary($s)) . '</h3>'
                    . self::table($c['coordinates'] ? [...$head, 'Lat, lon'] : $head, array_map(fn($x, $i) => array_merge([(string) ($i + 1), '~' . $x['length_m'] . ' m', $x['axis_deg'] === null ? '—' : $x['axis_deg'] . '°',
                        $x['near_shore'] ? 'vicino alla riva: può essere un\'altra struttura' : ''], $c['coordinates'] ? [sprintf('%.5F, %.5F', $x['lat'], $x['lon'])] : []), $moving, array_keys($moving)));
            }
            $parts[] = self::section('Navi dal radar', $html);
            if ($html === '') {
                $silent[$scans ? 'period' : 'study'][] = 'navi dal radar';
            }
        }
        if (array_filter($silent)) {
            $parts[] = self::section('Altre fonti', implode('', array_filter([
                $silent['period'] ? '<p>Senza risultati nel periodo: ' . implode(', ', $silent['period']) . '.</p>' : '',
                $silent['study'] ? '<p>Senza dati in questo studio, perché non consultate o consultate senza risultati: ' . implode(', ', $silent['study']) . '.</p>' : ''])));
        }

        $others = [];
        foreach ($used as $cap) {
            $kinds[self::kind($cap)] = true;
            if (self::kind($cap) === 'custom') {
                $others[] = $clean(ImageryAttribution::provenance($cap)['source']);
            }
        }
        if ($has('captures') && $used) {
            $rows = [];
            foreach ($used as $cap) {
                $s = Custody::sheet($cap);
                $rows[] = [$clean($s['label'] ?: '#' . $s['id']), $exact ? ($s['acquired'] ?: 'data non nota') : (($day = ImageryAttribution::forCapture($cap)['date']) ? format_date_it($day) : 'data non nota'), trim($s['source'] . ($s['sensor'] ? ', ' . $s['sensor'] : '')),
                    $s['sensor_resolution_m'] ? self::number((float) $s['sensor_resolution_m'], 2) . ' m' : '—', implode("\n", array_map(fn($f) => $f['sha256'], array_filter($s['files'], fn($f) => $f['role'] === 'image')))];
            }
            $seal = Custody::seal();
            $parts[] = self::section('Riprese usate', self::table(['Ripresa', 'Acquisita', 'Fonte', 'Dettaglio', 'SHA-256 dell\'immagine di lavoro'], $rows, 'files')
                . ($seal ? '<p class="small">Sigillo del registro di custodia: riga ' . $seal['id'] . ', <span class="mono">' . $seal['hash'] . '</span>.</p>' : ''));
        }
        if ($kinds) {
            $rows = [];
            foreach (ReportVocabulary::ratingDefaults() as $kind => [$name, $default]) {
                if (isset($kinds[$kind])) {
                    $code = $c['ratings'][$kind] ?? $default;
                    // "Altre fonti" da solo non dice a chi si sta dando il voto.
                    $name .= $kind === 'custom' && $others ? ': ' . implode(', ', array_unique($others)) : '';
                    $rows[] = [$name, $code, ucfirst(ReportVocabulary::RELIABILITY[$code[0]]) . '; informazione ' . ReportVocabulary::CREDIBILITY[$code[1]] . '.'];
                }
            }
            $parts[] = self::section('Affidabilità delle fonti', self::table(['Fonte', 'Codice', 'Significato'], $rows));
        }
        if ($has('limits')) {
            $parts[] = self::section('Metodi e limiti', self::limits($kinds, (bool) $comparisons));
        }
        if ($c['coordinates'] && ($bbox = json_decode($study['bbox_json'] ?? '', true))) {
            $parts[] = self::section('Area', '<p class="mono">' . $e(sprintf('Sud-ovest %.5F, %.5F — nord-est %.5F, %.5F (lat, lon, WGS 84)', $bbox[1], $bbox[0], $bbox[3], $bbox[2])) . '</p>');
        }
        $credits = array_values(array_unique(array_filter(array_merge(array_map(fn($x) => ImageryAttribution::forCapture($x)['credit'], array_values($used)),
            isset($kinds['firms']) ? ['Punti di calore: NASA FIRMS'] : [], isset($kinds['adsb']) ? ['Aerei: adsb.lol e chi lo alimenta, ODbL'] : [], isset($kinds['sentinel']) ? ['Contiene dati Copernicus Sentinel modificati'] : []))));

        $tlp = $c['tlp'];
        $rows = array_filter(['Area' => $c['area'], 'Periodo' => $period, 'Autore' => $c['author'], 'Riferimento' => $c['reference'],
            'Edizione' => $number ? "$number, emessa il " . date('d/m/Y \a\l\l\e H:i') : 'BOZZA del ' . date('d/m/Y \a\l\l\e H:i')]);
        $meta = implode('', array_map(fn($k, $v) => "<div><dt>$k</dt><dd>" . $e($v) . '</dd></div>', array_keys($rows), $rows));
        $color = ['TLP:CLEAR' => '#000', 'TLP:GREEN' => '#0a6b00', 'TLP:AMBER' => '#8a5a00', 'TLP:AMBER+STRICT' => '#8a5a00', 'TLP:RED' => '#b00020'][$tlp] ?? '#000';
        return '<!DOCTYPE html>' . "\n" . '<html lang="it"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">'
            . '<title>' . $e($report['title']) . '</title><style>' . self::CSS . '</style></head><body' . ($number ? '' : ' class="draft"') . '>'
            . '<div class="tlp" style="color:' . $color . '">' . $e($tlp) . ' <span>— ' . $e(ReportVocabulary::TLP[$tlp]) . '</span></div>'
            . '<header><h1>' . $e($report['title']) . '</h1><dl>' . $meta . '</dl></header><main>' . implode("\n", array_filter($parts)) . '</main>'
            . '<footer>' . ($credits ? '<p>' . $e(implode(' · ', $credits)) . '</p>' : '') . '<p>Preparato con OrbitalEye. ' . $e($tlp) . '</p></footer></body></html>';
    }

    private static function kind(array $capture): string
    {
        $kind = ImageryAttribution::forCapture($capture)['kind'];
        return $kind === 'unknown' ? 'upload' : $kind;
    }

    private static function escape(mixed $v): string
    {
        return htmlspecialchars(str_replace(self::MARK, '', (string) $v), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * Le etichette nate da un file portano il suo nome, e a volte dentro c'è la
     * posizione: due numeri con tre o più decimali, gradi e primi, una maglia
     * MGRS o il tassello di Sentinel-2. L'ora del passaggio dice l'orbita, la
     * potenza al decimo di megawatt un solo punto di calore.
     */
    public static function withoutPlace(string $text): string
    {
        $decimal = '/(?<![\d.,])[-−+]?\d{1,3}[.,]\d{3,}(?:\s*°)?(?:\s?[NSEOW](?![a-zà-ù]))?/ui';
        if (preg_match_all($decimal, $text) >= 2) {
            $text = preg_replace($decimal, '…', $text);
        }
        $text = preg_replace_callback('/(\d+(?:,\d+)?) MW\b/u', fn($m) => self::roughPower((float) str_replace(',', '.', $m[1])), $text);
        return preg_replace(['/\d{1,3}\s*°\s*\d{1,2}(?:[.,]\d+)?\s*[\'′’](?:\s*\d{1,2}(?:[.,]\d+)?\s*(?:["″”]|\'\'))?\s*[NSEOW]?/ui', '/(?<![A-Z0-9])T?\d{2}[C-HJ-NP-X](?:[A-HJ-NP-Z]{2}(?:\s?\d{2,5}\s?\d{2,5})?|\s[A-HJ-NP-Z]{2}\s?\d{2,5}\s?\d{2,5})(?![A-Z0-9])/u',
            '/\s*\(orbita [^)]*\)/u', '/,?\s*(?:alle\s+|ore\s+)?\d{1,2}:\d{2}(?::\d{2})?\s*(?:UTC|Z)\b/u'], ['…', '…', '', ''], $text) ?? $text;
    }

    /** Potenza a grandi linee: il valore al decimo si ritrova negli elenchi pubblici. */
    private static function roughPower(float $mw): string
    {
        return $mw < 10 ? 'meno di 10 MW' : ($mw < 50 ? '10-50 MW' : ($mw < 200 ? '50-200 MW' : 'oltre 200 MW'));
    }

    private static function number(float $v, int $decimals): string
    {
        return rtrim(rtrim(number_format($v, $decimals, ',', '.'), '0'), ',');
    }

    private static function paragraphs(string $text): string
    {
        return implode('', array_map(fn($p) => '<p>' . nl2br(self::escape(trim($p))) . '</p>', array_filter(preg_split('/\n\s*\n/', $text), fn($p) => trim($p) !== '')));
    }

    private static function when(array $capture, bool $exact): string
    {
        $label = ImageryAttribution::forCapture($capture)['date_label'];
        $label = $exact ? $label : self::withoutPlace($label);
        return $label !== '' ? ', ' . $label : '';
    }

    /** Senza contenuto dice perché, invece di sparire: anche "non c'è niente" è un'informazione. */
    private static function section(string $title, string $html, string $empty = ''): string
    {
        return $html === '' && $empty === '' ? '' : "<section><h2>$title</h2>" . ($html !== '' ? $html : '<p class="small">' . self::escape($empty) . '</p>') . '</section>';
    }

    /** @param int|null $total righe in tutto, se $rows è già tagliato */
    private static function table(array $head, array $rows, string $class = '', ?int $total = null): string
    {
        if (!$rows) {
            return '';
        }
        $cut = ($total ?? count($rows)) - self::MAX_ROWS;
        $html = '<table' . ($class ? " class=\"$class\"" : '') . '><thead><tr>' . implode('', array_map(fn($h) => "<th>$h</th>", $head)) . '</tr></thead><tbody>';
        foreach (array_slice($rows, 0, self::MAX_ROWS) as $r) {
            $html .= '<tr>' . implode('', array_map(fn($v) => (preg_match('/\S{25}/u', $v) ? '<td class="long">' : '<td>') . nl2br(self::escape($v)) . '</td>', $r)) . '</tr>';
        }
        return $html . '</tbody></table>' . ($cut > 0 ? '<p class="small">' . ($cut === 1 ? 'Un\'altra riga non riportata.' : "Altre $cut righe non riportate.") . '</p>' : '');
    }

    /** Prima, dopo e differenze, affiancate. */
    private static function comparison(array $x, array $used, int &$figures, bool $exact): string
    {
        $paths = json_decode($x['result_paths_json'], true) ?: [];
        [$a, $b] = [$used[$x['capture_a_id']] ?? null, $used[$x['capture_b_id']] ?? null];
        $ratio = $a ? Capture::displayRatio($a) : null;
        $stats = json_decode($x['stats_json'] ?? '', true) ?: [];
        $objects = json_decode($x['objects_json'] ?? '', true) ?: [];
        $zone = json_decode($x['params_json'] ?? '', true)['zone_name'] ?? null;
        $root = Config::storageRoot() . '/';
        $images = '';
        foreach (['enhanced_a' => ['Prima', $a], 'aligned_b' => ['Dopo', $b], 'overlay' => ['Differenze', null]] as $key => [$name, $cap]) {
            $images .= isset($paths[$key]) ? self::figure($root . $paths[$key], $ratio, 'Figura ' . ++$figures . '. ' . $name . ($cap ? self::when($cap, $exact) : ''), $cap ? ImageryAttribution::forCapture($cap)['credit'] : '') : '';
        }
        $line = implode(' ', array_filter([
            isset($stats['changed_ratio']) ? 'Superficie cambiata: ' . self::number($stats['changed_ratio'] * 100, 1) . '%' . ($zone ? " della zona $zone" : ' dell\'area comune') . (isset($stats['changed_area_m2']) ? ' (' . self::number($stats['changed_area_m2'] / 1e4, 2) . ' ha)' : '') . '.' : '',
            !empty($objects['available']) ? 'Oggetti: ' . ($objects['summary'] ?? '') . (empty($objects['verified']) ? ' (rilevamento automatico, non tutto verificato).' : ' (verificati dall\'analista).') : '',
        ]));
        $dates = array_filter(array_map(fn($c) => $c ? ImageryAttribution::forCapture($c)['date'] : null, [$a, $b]));
        $title = $x['title'] ?: (count($dates) === 2 ? 'Dal ' . format_date_it($dates[0]) . ' al ' . format_date_it($dates[1]) : 'Confronto');
        return '<h3>' . self::escape($exact ? $title : self::withoutPlace($title)) . '</h3><p>' . self::escape($line) . '</p><div class="figures">' . $images . '</div>';
    }

    private static function figure(string $path, ?float $ratio, string $caption, string $credit): string
    {
        self::$images[] = [$path, $ratio];
        return '<figure>' . self::MARK . '<figcaption>' . self::escape($caption) . ($credit !== '' ? ' <span>' . self::escape($credit) . '</span>' : '') . '</figcaption></figure>';
    }

    /** JPEG ridotto, con le proporzioni del terreno. */
    private static function image(string $path, ?float $ratio): ?string
    {
        $info = is_file($path) ? @getimagesize($path) : false;
        if (!$info || $info[0] * $info[1] > 60_000_000) {
            return null;
        }
        $needed = $info[0] * $info[1] * 5 + 48_000_000;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < memory_get_usage() + $needed) {
            @ini_set('memory_limit', (string) (memory_get_usage() + $needed));
        }
        $source = @imagecreatefromstring((string) file_get_contents($path));
        if (!$source) {
            return null;
        }
        $w = min(self::IMAGE_WIDTH, $info[0]);
        $h = max(1, (int) round($w / ($ratio ?: $info[0] / $info[1])));
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, imagecolorallocate($out, 235, 238, 240)); // dove la ripresa non ha dati
        imagecopyresampled($out, $source, 0, 0, 0, 0, $w, $h, $info[0], $info[1]);
        ob_start();
        imagejpeg($out, null, 85);
        return (string) ob_get_clean();
    }

    private static function limits(array $kinds, bool $compared): string
    {
        $out = ['Le probabilità seguono le espressioni dello standard ICD 203 e dicono quanto è atteso che un giudizio sia vero; la fiducia dice quanto sono solide le fonti su cui poggia. Sono due giudizi distinti.'];
        if ($compared) {
            $out[] = 'Le differenze fra due riprese comprendono ombre, stagione e angolo di vista. Gli oggetti sono trovati da un rilevatore automatico, corretto dove l\'analista li ha verificati; "rimasto" vuol dire stesso posto e stesse misure, non per forza lo stesso esemplare.';
        }
        if (isset($kinds['esri'])) {
            $out[] = 'Le immagini Esri sono mosaici: la data indicata è quella dichiarata per la parte prevalente dell\'area.';
        }
        if (isset($kinds['sentinel'])) {
            $out[] = 'I dati Sentinel hanno pixel di 10 metri: mostrano superfici che cambiano, non oggetti piccoli. Un cambiamento dell\'eco radar non dice la propria causa. Le navi dal radar hanno misure con un errore di 20-30 metri; barche piccole e scafi in legno o vetroresina sfuggono.';
        }
        if (isset($kinds['firms'])) {
            $out[] = 'Un punto di calore è il centro di un pixel di circa 375 metri più caldo dei dintorni: non la posizione esatta, né la prova di un incendio. Sotto le nuvole non se ne vedono.';
        }
        if (isset($kinds['adsb'])) {
            $out[] = 'Degli aerei si vedono solo quelli con il transponder acceso e un ricevitore volontario abbastanza vicino. L\'assenza dal registro non prova l\'assenza dal cielo.';
        }
        return '<ul>' . implode('', array_map(fn($t) => '<li>' . self::escape($t) . '</li>', $out)) . '</ul>';
    }

    private const CSS = <<<'CSS'
*{box-sizing:border-box}body{margin:0 auto;padding:28px 24px 48px;max-width:900px;background:#fff;color:#1b2327;font:15px/1.55 -apple-system,"Segoe UI",Roboto,"DejaVu Sans",Arial,sans-serif}
.tlp{text-align:center;font-weight:700;letter-spacing:.04em;margin-bottom:22px}.tlp span{font-weight:400;font-size:12px;letter-spacing:0}
header{border-bottom:2px solid #1b2327;padding-bottom:16px;margin-bottom:8px}h1{font-size:27px;line-height:1.2;margin:0 0 14px}h2{font-size:18px;margin:30px 0 8px;break-after:avoid}h3{font-size:15px;margin:20px 0 6px;break-after:avoid}
dl{display:flex;flex-wrap:wrap;gap:8px 28px;margin:0}dt{font-size:11px;color:#5a676d;text-transform:uppercase;letter-spacing:.05em}dd{margin:0;overflow-wrap:anywhere}
p{margin:0 0 10px;overflow-wrap:anywhere}.judgments{padding-left:22px;margin:0}.judgments li{margin-bottom:16px;padding-left:4px;break-inside:avoid}.judgments p{margin:0 0 6px}
.tags{display:flex;flex-wrap:wrap;gap:6px;margin-bottom:6px}.tag{border:1px solid #9aa7ad;border-radius:3px;padding:1px 8px;font-size:12.5px;font-weight:600}.basis{font-size:13.5px;color:#3d4a50;overflow-wrap:anywhere}
.figures{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,250px),1fr));gap:12px}figure{margin:0 0 14px;break-inside:avoid}figure img{display:block;width:100%;height:auto;border:1px solid #c9d1d5}
figcaption{font-size:12.5px;color:#3d4a50;padding-top:4px}figcaption span{color:#6b787e}
table{width:100%;border-collapse:collapse;font-size:13px}th,td{text-align:left;vertical-align:top;padding:5px 8px 5px 0;border-bottom:1px solid #dbe1e4}td.long{overflow-wrap:anywhere}th{font-size:11.5px;color:#5a676d}tr{break-inside:avoid}
table.dated td:first-child{white-space:nowrap}table.files td:last-child{font:10.5px/1.5 ui-monospace,Menlo,Consolas,"DejaVu Sans Mono",monospace;width:34%}.mono{font:12px/1.5 ui-monospace,Menlo,Consolas,"DejaVu Sans Mono",monospace;overflow-wrap:anywhere}
.small{font-size:12.5px;color:#5a676d}ul{padding-left:20px}li{margin-bottom:6px}footer{margin-top:34px;border-top:1px solid #9aa7ad;padding-top:12px;font-size:11.5px;color:#5a676d}
.draft header::before{content:"BOZZA";display:block;color:#b00020;font-weight:700;letter-spacing:.2em;margin-bottom:6px}
@media(max-width:640px){body{padding:18px 14px 32px}h1{font-size:22px}table{display:block;overflow-x:auto}th,td{min-width:84px}}
@page{size:A4;margin:16mm 14mm}@media print{body{padding:0;max-width:none;font-size:10.5pt}}
CSS;
}
