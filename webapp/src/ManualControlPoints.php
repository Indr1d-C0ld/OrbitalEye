<?php

/**
 * Punti di controllo per l'allineamento manuale di una coppia di riprese
 * (fallback assistito quando il motore automatico ORB+ECC non trova
 * corrispondenze affidabili — vedi python-service/app/core/registration.py
 * register_with_points). Legati alla coppia capture_a_id/capture_b_id, non
 * al singolo confronto: restano disponibili e modificabili per qualunque
 * confronto futuro sulle stesse due immagini.
 */
final class ManualControlPoints
{
    public static function find(int $captureAId, int $captureBId): ?array
    {
        $stmt = Database::get()->prepare(
            'SELECT * FROM manual_control_points WHERE capture_a_id = :a AND capture_b_id = :b'
        );
        $stmt->execute([':a' => $captureAId, ':b' => $captureBId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Ritorna i punti come array PHP (decodificati), mai la riga grezza. */
    public static function getPoints(int $captureAId, int $captureBId): array
    {
        $row = self::find($captureAId, $captureBId);
        if (!$row) {
            return [];
        }
        $points = json_decode($row['points_json'], true);
        return is_array($points) ? $points : [];
    }

    /**
     * Punti arrivati dalla pagina, con le sole quattro coordinate.
     * @throws InvalidArgumentException
     */
    public static function clean(mixed $points): array
    {
        if (!is_array($points)) {
            throw new InvalidArgumentException('Punti mancanti');
        }
        $clean = [];
        foreach ($points as $p) {
            if (!is_array($p) || !isset($p['ax'], $p['ay'], $p['bx'], $p['by'])) {
                throw new InvalidArgumentException('Formato punto non valido');
            }
            $clean[] = array_map('floatval', array_intersect_key($p, ['ax' => 1, 'ay' => 1, 'bx' => 1, 'by' => 1]));
        }
        return $clean;
    }

    /**
     * Anteprima dell'allineamento con questi punti, senza eseguire il confronto.
     * @return array{method:string, paths:array{aligned_b:string, blend:string}}
     */
    public static function preview(array $captureA, array $captureB, array $points): array
    {
        return (new PythonServiceClient())->post('/analysis/register_manual', [
            'capture_a_path' => $captureA['relative_path'],
            'capture_b_path' => $captureB['relative_path'],
            'control_points' => $points,
        ], PythonServiceClient::IMAGE_TIMEOUT);
    }

    /** Upsert: crea o sovrascrive i punti per questa coppia di riprese. */
    public static function save(int $captureAId, int $captureBId, array $points): void
    {
        Database::get()->prepare(
            "INSERT INTO manual_control_points (capture_a_id, capture_b_id, points_json) VALUES (:a, :b, :p)
             ON CONFLICT (capture_a_id, capture_b_id) DO UPDATE SET points_json = excluded.points_json, updated_at = datetime('now')"
        )->execute([':a' => $captureAId, ':b' => $captureBId, ':p' => json_encode(array_values($points))]);
    }

    public static function delete(int $captureAId, int $captureBId): void
    {
        $stmt = Database::get()->prepare(
            'DELETE FROM manual_control_points WHERE capture_a_id = :a AND capture_b_id = :b'
        );
        $stmt->execute([':a' => $captureAId, ':b' => $captureBId]);
    }
}
