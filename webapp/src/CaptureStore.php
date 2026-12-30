<?php

/**
 * Creare ed eliminare una ripresa, con tutto ciò che si porta dietro: impronte
 * dei file (Custody), confronti, file su disco. Leggerla è compito di Capture.
 */
final class CaptureStore
{
    public static function create(
        int $studyId,
        ?string $label,
        string $source,
        ?string $captureDate,
        string $relativePath,
        ?int $width,
        ?int $height,
        ?array $meta = null
    ): int {
        $stmt = Database::get()->prepare(
            'INSERT INTO captures (study_id, label, source, capture_date, relative_path, width, height, meta_json)
             VALUES (:sid, :label, :source, :date, :path, :w, :h, :meta)'
        );
        $stmt->execute([
            ':sid' => $studyId,
            ':label' => $label,
            ':source' => $source,
            ':date' => $captureDate,
            ':path' => $relativePath,
            ':w' => $width,
            ':h' => $height,
            ':meta' => CaptureMeta::encode($meta),
        ]);
        $id = (int) Database::get()->lastInsertId();
        // Impronte SHA-256 dei file (vedi Custody). Se il registro non si può
        // scrivere la ripresa resta valida: la riprende Custody::backfill, che
        // la segna come registrata dopo.
        try {
            Custody::recordCreation($id);
        } catch (Throwable $e) {
            error_log("OrbitalEye: impronta della ripresa $id non registrata: " . $e->getMessage());
        }
        return $id;
    }

    /**
     * Tutti i file su disco che appartengono a una ripresa: l'immagine
     * principale, le bande scaricate con lei (Rosso+NIR e onde corte) e gli
     * originali della fonte conservati a parte (vedi Custody::filesOf).
     * Ciò che non compare qui non viene mai eliminato.
     *
     * @param array $capture Riga della tabella captures.
     * @return string[] Percorsi relativi allo storage root.
     */
    public static function ownedFiles(array $capture): array
    {
        return array_values(Custody::filesOf($capture));
    }

    /**
     * Elimina dal disco i file di una ripresa, saltando quelli ancora
     * referenziati da un'altra riga (lo stesso file processed/ può essere
     * stato salvato come più riprese: vedi api/save_enhanced_capture.php).
     * Senza questo controllo, eliminarne una lasciava le altre a puntare a
     * un file inesistente.
     *
     * @param int[] $ignoreCaptureIds Righe da non considerare come
     *   "referenti" perché sono esse stesse in corso di eliminazione.
     */
    public static function deleteOwnedFiles(array $capture, array $ignoreCaptureIds = []): void
    {
        $root = Config::storageRoot();
        $ignore = array_map('intval', $ignoreCaptureIds);
        $ignore[] = (int) $capture['id'];
        $placeholders = implode(',', array_fill(0, count($ignore), '?'));

        foreach (self::ownedFiles($capture) as $relative) {
            $stmt = Database::get()->prepare(
                "SELECT COUNT(*) FROM captures
                 WHERE relative_path = ? AND id NOT IN ($placeholders)"
            );
            $stmt->execute(array_merge([$relative], $ignore));
            if ((int) $stmt->fetchColumn() > 0) {
                continue; // ancora in uso da un'altra ripresa
            }
            $full = $root . '/' . $relative;
            if (is_file($full)) {
                @unlink($full);
            }
        }
    }

    /** Restituisce i confronti (id, result_paths_json) che verranno
     * eliminati in cascata insieme a questa ripresa (FK ON DELETE CASCADE su
     * capture_a_id/capture_b_id), inclusi quelli salvati in libreria. */
    public static function linkedComparisons(int $id): array
    {
        $stmt = Database::get()->prepare(
            'SELECT id, title, is_saved_to_library, result_paths_json FROM comparisons
             WHERE capture_a_id = :id OR capture_b_id = :id'
        );
        $stmt->execute([':id' => $id]);
        return $stmt->fetchAll();
    }

    public static function delete(int $id): void
    {
        $capture = Capture::find($id);
        if (!$capture) {
            return;
        }

        // I confronti che usano questa ripresa verranno eliminati in cascata
        // dal DB (FK ON DELETE CASCADE): i loro file si leggono adesso, finché le
        // righe dicono quali sono, o resterebbero orfani in storage/results/.
        $results = array_column(self::linkedComparisons($id), 'result_paths_json');

        // Prima il database, tutto o niente, poi i file: al contrario una
        // verifica in corso li troverebbe mancanti, e lo scriverebbe nel
        // registro; e se il database rifiuta (disco pieno, occupato) ripresa e
        // confronti resterebbero, ma senza immagini.
        Database::atomic(function () use ($capture, $id) {
            self::keepInDerived($capture);
            Custody::recordDeletion($capture);
            Database::get()->prepare('DELETE FROM captures WHERE id = :id')->execute([':id' => $id]);
        });
        foreach ($results as $paths) {
            Comparison::deleteResultFiles($paths);
        }
        self::deleteOwnedFiles($capture);
    }

    /** Conserva nelle riprese derivate ciò che serve della sorgente che sta per
     * essere eliminata (vedi Capture::source). */
    private static function keepInDerived(array $capture): void
    {
        $kept = [
            'label' => $capture['label'], 'source' => $capture['source'], 'capture_date' => $capture['capture_date'],
            'width' => $capture['width'], 'height' => $capture['height'],
            'meta' => CaptureMeta::of($capture)->without('nir_relative_path', 'swir_relative_path', 'original'), // file eliminati con lei
        ];
        // json_insert: chi ha già la sua (una copia di una copia) la tiene.
        Database::get()->prepare(
            "UPDATE captures SET meta_json = json_insert(meta_json, '$.deleted_source', json(:k))
             WHERE id != :id AND CASE WHEN json_valid(meta_json) THEN CAST(json_extract(meta_json, '$.source_capture_id') AS INTEGER) = :id END"
        )->execute([':k' => json_encode($kept, JSON_INVALID_UTF8_SUBSTITUTE), ':id' => (int) $capture['id']]);
    }
}
