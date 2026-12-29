<?php

/**
 * Verifiche generali della catena di custodia: tutte le riprese e tutte le
 * edizioni dei rapporti. La singola ripresa la controlla Custody::verifyCapture.
 */
final class CustodyCheck
{
    /**
     * Verifica generale, come lavoro in background ('verify_custody', vedi Job)
     * o dal cron.
     *
     * @param array $p study_id facoltativo (solo uno studio)
     */
    public static function verifyAll(array $p = [], ?callable $progress = null): array
    {
        $progress = $progress ?? fn() => null;
        $studyId = (int) ($p['study_id'] ?? 0);
        Custody::backfill();
        $stmt = Database::get()->prepare('SELECT DISTINCT f.capture_id FROM custody_files f JOIN captures c ON c.id = f.capture_id
            WHERE :s = 0 OR c.study_id = :s ORDER BY f.capture_id');
        $stmt->execute([':s' => $studyId]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $tot = ['captures' => count($ids), 'ok' => 0, 'altered' => 0, 'missing' => 0, 'unreadable' => 0];
        foreach ($ids as $i => $id) {
            $progress((int) (100 * $i / max(1, count($ids))), 'Verifica della ripresa ' . ($i + 1) . ' di ' . count($ids) . '…');
            $r = Custody::verifyCapture((int) $id, true);
            foreach (['ok', 'altered', 'missing', 'unreadable'] as $k) {
                $tot[$k] += $r[$k];
            }
        }
        $progress(99, 'Verifica dei rapporti emessi…');
        $issues = ReportIssues::verifyAll($studyId);
        foreach ($issues as $k => $n) {
            $tot[$k] += $n;
        }
        $tot['reports'] = array_sum($issues);
        Custody::log('checked_all', ['study_id' => $studyId ?: null, 'detail' => sprintf('%d riprese' . ($tot['reports'] ? " e {$tot['reports']} rapporti emessi" : '') . ': %d file integri, %d alterati, %d mancanti',
            $tot['captures'], $tot['ok'], $tot['altered'], $tot['missing']) . ($tot['unreadable'] ? ", {$tot['unreadable']} illeggibili" : '')]);
        return $tot;
    }

    /**
     * Controllo a rotazione, dal cron: le riprese non verificate da più di
     * $days giorni, dalle più vecchie, fino a $maxBytes letti per volta.
     * Nel registro finiscono solo le anomalie.
     */
    public static function verifyStale(int $days = 30, int $maxBytes = 1073741824): array
    {
        $rows = Database::get()->query("SELECT capture_id, SUM(size_bytes) AS bytes, MIN(COALESCE(checked_at, recorded_at)) AS seen FROM custody_files
            GROUP BY capture_id HAVING seen < datetime('now', '-" . max(0, $days) . " days') ORDER BY seen LIMIT 5000")->fetchAll();
        $tot = ['captures' => 0] + ReportIssues::verifyAll(0, $days);
        $read = 0;
        foreach ($rows as $r) {
            if ($read > 0 && $read + (int) $r['bytes'] > $maxBytes) {
                break;
            }
            $read += (int) $r['bytes'];
            $tot['captures']++;
            $v = Custody::verifyCapture((int) $r['capture_id'], true);
            foreach (['ok', 'altered', 'missing'] as $k) {
                $tot[$k] += $v[$k];
            }
        }
        return $tot;
    }
}
