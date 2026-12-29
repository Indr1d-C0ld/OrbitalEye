<?php

/**
 * Edizioni emesse dei rapporti: elenco, verifica del file congelato e traccia
 * nel registro quando si eliminano. A emetterle è IntelReport::issue.
 */
final class ReportIssues
{
    /** Edizioni emesse, dalla più recente. */
    public static function forReport(int $reportId): array
    {
        $stmt = Database::get()->prepare('SELECT * FROM report_issues WHERE report_id = :r ORDER BY number DESC');
        $stmt->execute([':r' => $reportId]);
        return array_map(fn($r) => ['id' => (int) $r['id'], 'number' => (int) $r['number'], 'issued_by' => $r['issued_by'], 'sha256' => $r['sha256'], 'bytes' => (int) $r['bytes'],
            'paths' => json_decode($r['paths_json'], true), 'created_at' => $r['created_at']], $stmt->fetchAll());
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT i.*, r.title, r.study_id FROM report_issues i JOIN reports r ON r.id = i.report_id WHERE i.id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ? ['number' => (int) $row['number'], 'paths' => json_decode($row['paths_json'], true)] + $row : null;
    }

    /**
     * Il file di un'edizione è ancora quello emesso? L'impronta che fa fede è
     * quella del registro di custodia, non quella accanto al file.
     * @param array $issue riga di find()
     * @return string 'ok', 'altered' o 'missing'
     */
    public static function verify(array $issue): string
    {
        $db = Database::get();
        $stmt = $db->prepare("SELECT sha256 FROM custody_log WHERE id = :id AND event = 'issued'");
        $stmt->execute([':id' => $issue['log_id']]);
        $logged = (string) ($stmt->fetchAll(PDO::FETCH_COLUMN)[0] ?? '');
        $fp = Custody::fingerprint($issue['paths']['html']);
        $result = $fp === null ? 'missing' : (hash_equals($logged, $fp['sha256']) && hash_equals($logged, $issue['sha256']) ? 'ok' : 'altered');
        $db->prepare("UPDATE report_issues SET checked_at = datetime('now'), check_result = :r WHERE id = :id")->execute([':r' => $result, ':id' => $issue['id']]);
        // Nel registro solo le novità: un file guasto non va annotato a ogni giro.
        $event = $result === 'ok' ? (in_array($issue['check_result'], ['altered', 'missing'], true) ? 'restored' : null) : ($issue['check_result'] === $result ? null : $result);
        if ($event !== null) {
            Custody::log($event, ['study_id' => $issue['study_id'], 'subject' => $issue['title'], 'sha256' => $fp['sha256'] ?? $logged, 'size_bytes' => $fp['size_bytes'] ?? null,
                'detail' => "Rapporto, edizione {$issue['number']}" . ($result === 'altered' ? ', impronta attesa ' . $logged : '')]);
        }
        return $result;
    }

    /** Verifica delle edizioni non controllate da $days giorni (0 = tutte). @return array{ok:int, altered:int, missing:int} */
    public static function verifyAll(int $studyId = 0, int $days = 0): array
    {
        $tot = ['ok' => 0, 'altered' => 0, 'missing' => 0];
        $stmt = Database::get()->prepare("SELECT i.id FROM report_issues i JOIN reports r ON r.id = i.report_id WHERE (:s = 0 OR r.study_id = :s)
            AND COALESCE(i.checked_at, i.created_at) <= datetime('now', '-" . max(0, $days) . " days') ORDER BY i.checked_at LIMIT " . ($days ? 100 : 100000));
        $stmt->execute([':s' => $studyId]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $id) {
            if ($issue = self::find((int) $id)) {
                $tot[self::verify($issue)]++;
            }
        }
        return $tot;
    }

    /**
     * Prima di eliminare un rapporto ('r.id') o uno studio ('r.study_id'): nel
     * registro resta che le edizioni emesse sono state tolte, quando e da chi.
     */
    public static function recordDeletion(string $column, int $id): void
    {
        $stmt = Database::get()->prepare('SELECT i.number, i.sha256, i.bytes, r.title, r.study_id FROM report_issues i JOIN reports r ON r.id = i.report_id
            WHERE ' . ($column === 'r.study_id' ? 'r.study_id' : 'r.id') . ' = :id ORDER BY i.id');
        $stmt->execute([':id' => $id]);
        foreach ($stmt->fetchAll() as $r) {
            Custody::log('deleted', ['study_id' => $r['study_id'], 'subject' => $r['title'], 'sha256' => $r['sha256'], 'size_bytes' => $r['bytes'], 'detail' => "Rapporto, edizione {$r['number']}"]);
        }
    }
}
