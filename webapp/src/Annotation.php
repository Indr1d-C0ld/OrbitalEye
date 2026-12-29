<?php

final class Annotation
{
    public static function forStudy(int $studyId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT * FROM annotations WHERE study_id = :id ORDER BY created_at DESC'
        );
        $stmt->execute([':id' => $studyId]);
        return $stmt->fetchAll();
    }

    public static function forTarget(int $studyId, string $targetImage): array
    {
        $stmt = Database::get()->prepare(
            'SELECT * FROM annotations WHERE study_id = :id AND target_image = :t ORDER BY created_at ASC'
        );
        $stmt->execute([':id' => $studyId, ':t' => $targetImage]);
        return $stmt->fetchAll();
    }

    /** Tutte le annotazioni legate a un confronto, su qualunque vista
     * (overlay/heatmap/maschera) sia stata usata per disegnarle. */
    public static function forComparison(int $comparisonId): array
    {
        $stmt = Database::get()->prepare(
            'SELECT * FROM annotations WHERE comparison_id = :id ORDER BY created_at ASC'
        );
        $stmt->execute([':id' => $comparisonId]);
        return $stmt->fetchAll();
    }

    public static function create(
        int $studyId,
        ?int $captureId,
        ?int $comparisonId,
        string $targetImage,
        string $shapeType,
        array $coords,
        string $color,
        ?string $label,
        ?string $notes
    ): int {
        $stmt = Database::get()->prepare(
            'INSERT INTO annotations
                (study_id, capture_id, comparison_id, target_image, shape_type, coords_json, color, label, notes)
             VALUES (:sid, :cap, :cmp, :target, :shape, :coords, :color, :label, :notes)'
        );
        $stmt->execute([
            ':sid' => $studyId,
            ':cap' => $captureId,
            ':cmp' => $comparisonId,
            ':target' => $targetImage,
            ':shape' => $shapeType,
            ':coords' => json_encode($coords),
            ':color' => $color,
            ':label' => $label,
            ':notes' => $notes,
        ]);
        return (int) Database::get()->lastInsertId();
    }

    /** @return bool false se non c'era */
    public static function delete(int $id): bool
    {
        $stmt = Database::get()->prepare('DELETE FROM annotations WHERE id = :id');
        $stmt->execute([':id' => $id]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Aggiorna un'annotazione, mantenendo lo stesso id: spostamento, testo o
     * colore, e l'annulla di uno di questi. Cambia solo ciò che si indica:
     * mandare sempre anche le coordinate faceva salvare, cambiando un colore,
     * la posizione sbagliata rimasta sullo schermo dopo un gesto interrotto.
     *
     * @param array $fields fra coords, label, notes, color
     * @return bool false se l'annotazione non esiste
     */
    public static function update(int $id, array $fields): bool
    {
        if (isset($fields['coords'])) {
            $fields['coords_json'] = json_encode($fields['coords']);
        }
        $fields = array_intersect_key($fields, ['coords_json' => 1, 'label' => 1, 'notes' => 1, 'color' => 1]);
        $db = Database::get();
        $exists = $db->prepare('SELECT 1 FROM annotations WHERE id = :id');
        $exists->execute([':id' => $id]);
        if (!$exists->fetchColumn()) {
            return false;
        }
        if ($fields) {
            // I nomi delle colonne sono solo quelli dell'elenco qui sopra.
            $db->prepare('UPDATE annotations SET ' . implode(', ', array_map(fn($k) => "$k = :$k", array_keys($fields))) . ' WHERE id = :id')
                ->execute($fields + ['id' => $id]);
        }
        return true;
    }
}
