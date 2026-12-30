<?php

/**
 * Rapporti di analisi: i giudizi dell'analista, ciascuno con la probabilità e la
 * fiducia, sopra i dati dello studio (riprese, confronti, serie, danni, punti di
 * calore, aerei, navi). Il documento lo scrive ReportDocument.
 *
 * Probabilità e fiducia sono due cose diverse, e si tengono separate come chiede
 * lo standard analitico ICD 203: "probabile" dice quanto spesso ci si aspetta che
 * sia vero, la fiducia dice quanto sono solide le fonti su cui poggia.
 *
 * Finché è una bozza i dati seguono lo studio. Emettendolo se ne congela
 * un'edizione numerata: un file HTML a sé, con la sua impronta nel registro di
 * custodia, che nessuna modifica successiva tocca.
 */
final class IntelReport
{
    public const MAX_JUDGMENTS = 20;
    public const MAX_FIGURES = 20;

    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM reports WHERE study_id = :s ORDER BY updated_at DESC, id DESC');
        $stmt->execute([':s' => $studyId]);
        return array_map([self::class, 'decode'], $stmt->fetchAll());
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM reports WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? self::decode($row) : null;
    }

    private static function decode(array $row): array
    {
        return ['id' => (int) $row['id'], 'study_id' => (int) $row['study_id'], 'title' => $row['title'], 'content' => json_decode($row['content_json'], true) + self::blank(),
            'created_at' => $row['created_at'], 'updated_at' => $row['updated_at']];
    }

    private static function blank(): array
    {
        return ['tlp' => 'TLP:AMBER', 'reference' => '', 'author' => '', 'area' => '', 'from' => null, 'to' => null, 'question' => '', 'summary' => '', 'gaps' => '', 'outlook' => '',
            'judgments' => [], 'captures' => [], 'comparisons' => [], 'ratings' => [], 'sections' => array_keys(ReportVocabulary::SECTIONS), 'coordinates' => false];
    }

    /** Nuova bozza, già compilata con ciò che lo studio contiene. */
    public static function create(array $study): int
    {
        $id = (int) $study['id'];
        $usable = array_values(array_filter(Animation::usable($id), fn($u) => $u['date']));
        $content = [
            'author' => Custody::actor(), 'area' => (string) $study['area_name'],
            'captures' => array_map(fn($u) => (int) $u['capture']['id'], array_slice($usable, -2)),
            'comparisons' => array_map(fn($c) => (int) $c['id'], array_slice(array_filter(Comparison::forStudy($id), fn($c) => (int) $c['is_saved_to_library'] === 1), 0, 3)),
        ] + self::blank();
        Database::get()->prepare('INSERT INTO reports (study_id, title, content_json) VALUES (:s, :t, :c)')
            ->execute([':s' => $id, ':t' => mb_substr($study['title'], 0, 160), ':c' => json_encode($content)]);
        return (int) Database::get()->lastInsertId();
    }

    /** Salva ciò che arriva dalla pagina, un campo per volta e nei suoi limiti. */
    public static function save(int $id, array $p): array
    {
        $report = self::find($id) ?? throw new InvalidArgumentException('Rapporto non trovato');
        $text = fn(mixed $v, int $max) => mb_substr(trim(is_string($v) ? str_replace("\r\n", "\n", $v) : ''), 0, $max);
        $pick = fn(mixed $v, array $allowed, string $default) => is_string($v) && isset($allowed[$v]) ? $v : $default;
        // Solo ciò che è di questo studio: gli altri id si ignorano.
        $own = function (mixed $ids, string $table) use ($report): array {
            $stmt = Database::get()->prepare("SELECT id FROM $table WHERE study_id = :s");
            $stmt->execute([':s' => $report['study_id']]);
            $mine = array_values(array_intersect(array_unique(array_map('intval', is_array($ids) ? $ids : [])), array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN))));
            if (count($mine) > self::MAX_FIGURES) {
                throw new InvalidArgumentException('Al massimo ' . self::MAX_FIGURES . ($table === 'captures' ? ' riprese' : ' confronti') . ' in un rapporto: ne hai scelti ' . count($mine) . '. Niente è stato salvato.');
            }
            return $mine;
        };
        $title = $text($p['title'] ?? '', 160);
        if ($title === '') {
            throw new InvalidArgumentException('Il rapporto ha bisogno di un titolo.');
        }
        $judgments = [];
        foreach (array_slice(is_array($p['judgments'] ?? null) ? $p['judgments'] : [], 0, self::MAX_JUDGMENTS) as $j) {
            [$said, $basis] = [$text($j['text'] ?? '', 2000), $text($j['basis'] ?? '', 2000)];
            if ($said === '' && $basis !== '') {
                throw new InvalidArgumentException('Un giudizio ha il campo "Si basa su" ma non il testo: scrivilo o togli il giudizio. Niente è stato salvato.');
            }
            if ($said !== '') {
                $judgments[] = ['text' => $said, 'probability' => $pick($j['probability'] ?? '', ReportVocabulary::PROBABILITY, 'likely'), 'confidence' => $pick($j['confidence'] ?? '', ReportVocabulary::CONFIDENCE, 'moderate'),
                    'basis' => $basis];
            }
        }
        $ratings = [];
        foreach (is_array($p['ratings'] ?? null) ? $p['ratings'] : [] as $kind => $code) {
            if (is_string($code) && preg_match('/^[A-F][1-6]$/', $code) && isset(ReportVocabulary::ratingDefaults()[$kind])) {
                $ratings[$kind] = $code;
            }
        }
        $content = [
            'tlp' => $pick($p['tlp'] ?? '', ReportVocabulary::TLP, 'TLP:AMBER'), 'reference' => $text($p['reference'] ?? '', 80), 'author' => $text($p['author'] ?? '', 80), 'area' => $text($p['area'] ?? '', 160),
            'from' => iso_date($p['from'] ?? null), 'to' => iso_date($p['to'] ?? null),
            'judgments' => $judgments, 'captures' => $own($p['captures'] ?? [], 'captures'), 'comparisons' => $own($p['comparisons'] ?? [], 'comparisons'), 'ratings' => $ratings,
            'sections' => array_values(array_intersect(array_keys(ReportVocabulary::SECTIONS), is_array($p['sections'] ?? null) ? $p['sections'] : [])), 'coordinates' => !empty($p['coordinates']),
        ];
        if ($content['from'] && $content['to'] && $content['from'] > $content['to']) {
            throw new InvalidArgumentException('Il periodo finisce prima di cominciare.');
        }
        foreach (array_keys(ReportVocabulary::TEXTS) as $k) {
            $content[$k] = $text($p[$k] ?? '', 8000);
        }
        Database::get()->prepare("UPDATE reports SET title = :t, content_json = :c, updated_at = datetime('now') WHERE id = :id")
            ->execute([':t' => $title, ':c' => json_encode($content), ':id' => $id]);
        return self::find($id);
    }

    public static function delete(int $id): void
    {
        $files = array_column(ReportIssues::forReport($id), 'paths');
        Database::atomic(function () use ($id) {
            ReportIssues::recordDeletion('r.id', $id);
            Database::get()->prepare('DELETE FROM reports WHERE id = :id')->execute([':id' => $id]);
        });
        foreach ($files as $paths) {
            Comparison::deleteResultFiles(json_encode($paths));
        }
    }

    /** Congela un'edizione: il file, la sua impronta e la riga nel registro di custodia. */
    public static function issue(int $id): array
    {
        $report = self::find($id) ?? throw new InvalidArgumentException('Rapporto non trovato');
        if (!$report['content']['judgments'] && $report['content']['summary'] === '') {
            throw new InvalidArgumentException('Manca ancora la parte dell\'analista: scrivi almeno il riassunto o un giudizio.');
        }
        $number = (int) (ReportIssues::forReport($id)[0]['number'] ?? 0) + 1;
        $dir = 'results/' . bin2hex(random_bytes(8));
        $full = Config::storageRoot() . '/' . $dir;
        $paths = ['html' => "$dir/rapporto.html"];
        try {
            $file = @mkdir($full) ? @fopen("$full/rapporto.html", 'x') : false;
            if (!$file) {
                throw new RuntimeException('Il file del rapporto non si può scrivere: controlla lo spazio e i permessi.');
            }
            @chmod($full, 02770);
            ReportDocument::write($file, $report, $number);
            fclose($file);
            $fp = Custody::fingerprint($paths['html']) ?? throw new RuntimeException('Il file del rapporto non si può rileggere.');
            Database::atomic(function () use ($id, $number, $fp, $paths, $report) {
                $log = Custody::log('issued', ['study_id' => $report['study_id'], 'subject' => $report['title'], 'sha256' => $fp['sha256'], 'size_bytes' => $fp['size_bytes'], 'detail' => "Edizione $number, {$report['content']['tlp']}"]);
                Database::get()->prepare('INSERT INTO report_issues (report_id, number, issued_by, sha256, bytes, paths_json, log_id) VALUES (:r, :n, :u, :h, :b, :p, :l)')
                    ->execute([':r' => $id, ':n' => $number, ':u' => Custody::actor(), ':h' => $fp['sha256'], ':b' => $fp['size_bytes'], ':p' => json_encode($paths), ':l' => $log]);
            });
        } catch (Throwable $e) {
            Comparison::deleteResultFiles(json_encode($paths));
            throw $e instanceof PDOException && $e->getCode() === '23000' ? new InvalidArgumentException('Il rapporto è stato emesso o eliminato in un\'altra finestra proprio adesso: ricarica la pagina.') : $e;
        }
        return ReportIssues::forReport($id)[0];
    }
}
