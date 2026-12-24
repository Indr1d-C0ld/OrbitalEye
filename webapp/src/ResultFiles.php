<?php

/**
 * File in results/ che appartengono a una riga del database: chi li possiede,
 * per toglierli con lo studio (Study::delete) e per non scambiarli per avanzi
 * di un lavoro interrotto (StorageMaintenance::cleanOrphans). Una tabella nuova
 * con file propri si aggiunge qui, e basta.
 */
final class ResultFiles
{
    private const OWNERS = [
        'SELECT result_paths_json FROM comparisons',
        'SELECT paths_json FROM damage_maps',
        'SELECT paths_json FROM ship_scans',
        'SELECT paths_json FROM animations',
        'SELECT i.paths_json FROM report_issues i JOIN reports r ON r.id = i.report_id',
    ];

    /** @return string[] percorsi in JSON (vedi Comparison::deleteResultFiles), di tutti o di uno studio */
    public static function all(?int $studyId = null): array
    {
        $out = [];
        foreach (self::OWNERS as $sql) {
            $stmt = Database::get()->prepare($sql . ($studyId ? ' WHERE study_id = :s' : ''));
            $stmt->execute($studyId ? [':s' => $studyId] : []);
            array_push($out, ...array_filter($stmt->fetchAll(PDO::FETCH_COLUMN)));
        }
        return $out;
    }
}
