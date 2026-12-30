<?php

final class Study
{
    public static function all(?string $search = null): array
    {
        $pdo = Database::get();
        if ($search) {
            $stmt = $pdo->prepare(
                "SELECT * FROM studies WHERE title LIKE :s OR area_name LIKE :s OR notes LIKE :s ORDER BY updated_at DESC"
            );
            $stmt->execute([':s' => '%' . $search . '%']);
        } else {
            $stmt = $pdo->query('SELECT * FROM studies ORDER BY updated_at DESC');
        }
        return $stmt->fetchAll();
    }

    public static function find(int $id): ?array
    {
        $stmt = Database::get()->prepare('SELECT * FROM studies WHERE id = :id');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /**
     * Area [ovest, sud, est, nord] in gradi, controllata: un'area invertita o
     * fuori scala falserebbe in silenzio misure, ombre ed export.
     *
     * @return float[]
     * @throws InvalidArgumentException messaggio pronto per l'utente
     */
    public static function validBbox(mixed $bbox): array
    {
        if (!is_array($bbox) || count($bbox) !== 4 || array_filter($bbox, fn($v) => !is_numeric($v) || !is_finite((float) $v))) {
            throw new InvalidArgumentException('Coordinate non valide: servono quattro numeri decimali (es. 16.0123).');
        }
        [$minLon, $minLat, $maxLon, $maxLat] = $bbox = array_map('floatval', array_values($bbox));
        if ($minLon >= $maxLon || $minLat >= $maxLat) {
            throw new InvalidArgumentException('Area non valida: "Min Lon" deve essere minore di "Max Lon" e "Min Lat" minore di "Max Lat" (hai forse invertito due valori?).');
        }
        if ($minLon < -180 || $maxLon > 180 || $minLat < -90 || $maxLat > 90) {
            throw new InvalidArgumentException('Area fuori range: longitudine tra -180 e 180, latitudine tra -90 e 90.');
        }
        return $bbox;
    }

    public static function create(string $title, ?string $areaName, ?array $bbox, ?string $notes): int
    {
        $stmt = Database::get()->prepare(
            'INSERT INTO studies (title, area_name, bbox_json, notes) VALUES (:t, :a, :b, :n)'
        );
        $stmt->execute([
            ':t' => $title,
            ':a' => $areaName,
            ':b' => $bbox ? json_encode($bbox) : null,
            ':n' => $notes,
        ]);
        return (int) Database::get()->lastInsertId();
    }

    /**
     * Cambia solo i campi indicati: un'app che corregge le note non deve
     * rimandare, e magari riscrivere, tutto il resto. @return bool falso se non c'è
     */
    public static function update(int $id, array $fields): bool
    {
        if (!self::find($id)) {
            return false;
        }
        $set = [];
        $values = [':id' => $id];
        foreach (['title', 'area_name', 'notes'] as $column) {
            if (array_key_exists($column, $fields)) {
                $set[] = "$column = :$column";
                $values[":$column"] = $fields[$column];
            }
        }
        if ($set) {
            Database::get()->prepare('UPDATE studies SET ' . implode(', ', $set) . ", updated_at = datetime('now') WHERE id = :id")->execute($values);
        }
        return true;
    }

    public static function touch(int $id): void
    {
        $stmt = Database::get()->prepare("UPDATE studies SET updated_at = datetime('now') WHERE id = :id");
        $stmt->execute([':id' => $id]);
    }

    /**
     * Elimina lo studio e tutto ciò che vi appartiene.
     *
     * Le righe figlie (captures, comparisons, annotations, ...) se ne vanno
     * da sole per via dei vincoli ON DELETE CASCADE dello schema — ma quel
     * meccanismo vive dentro SQLite e non può eseguire codice PHP: i file su
     * disco (riprese in raw/processed e output dei confronti in results/)
     * restavano quindi orfani per sempre, invisibili all'applicazione.
     * Qui le righe si leggono PRIMA della DELETE, finché dicono quali siano i
     * file; i file si tolgono dopo, quando nessuna verifica li può più cercare.
     */
    public static function delete(int $id): void
    {
        $pdo = Database::get();

        $results = ResultFiles::all($id);

        // Tutte le riprese dello studio spariscono insieme: si passano i
        // rispettivi id come "da ignorare" così un file condiviso fra due
        // riprese dello STESSO studio viene comunque rimosso, mentre resta
        // protetto se a referenziarlo è una ripresa di un altro studio.
        $captures = $pdo->prepare('SELECT id, study_id, label, relative_path, meta_json FROM captures WHERE study_id = :id');
        $captures->execute([':id' => $id]);
        $rows = $captures->fetchAll();
        $allIds = array_map(fn($r) => (int) $r['id'], $rows);
        Database::atomic(function () use ($pdo, $rows, $id) {
            foreach ($rows as $row) {
                Custody::recordDeletion($row);
            }
            ReportIssues::recordDeletion('r.study_id', $id);
            $pdo->prepare('DELETE FROM studies WHERE id = :id')->execute([':id' => $id]);
        });
        foreach ($results as $paths) {
            Comparison::deleteResultFiles($paths);
        }
        foreach ($rows as $row) {
            CaptureStore::deleteOwnedFiles($row, $allIds);
        }
    }

    public static function counts(int $id): array
    {
        $pdo = Database::get();
        $captures = $pdo->prepare('SELECT COUNT(*) c FROM captures WHERE study_id = :id');
        $captures->execute([':id' => $id]);
        $comparisons = $pdo->prepare('SELECT COUNT(*) c FROM comparisons WHERE study_id = :id');
        $comparisons->execute([':id' => $id]);
        $annotations = $pdo->prepare('SELECT COUNT(*) c FROM annotations WHERE study_id = :id');
        $annotations->execute([':id' => $id]);
        return [
            'captures' => (int) $captures->fetch()['c'],
            'comparisons' => (int) $comparisons->fetch()['c'],
            'annotations' => (int) $annotations->fetch()['c'],
        ];
    }
}
