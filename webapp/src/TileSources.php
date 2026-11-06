<?php

/**
 * Fonti a tasselli personali: modelli URL con {x} {y} {z} oppure {quad}, gli
 * stessi di MapTilesDownloader, aggiunti dall'analista in Impostazioni e usati
 * nella sezione "Fonte personale" dello studio (vedi tiles_client.py).
 *
 * Nessuna fonte è preimpostata: chi aggiunge un modello risponde dei termini
 * del servizio. Il modello può contenere una chiave, quindi resta qui: al
 * browser e ai metadati delle riprese arrivano solo nome e host.
 */
final class TileSources
{
    public const MAX_ZOOM = 23;
    private const KEY = 'tile_sources';

    /** @return array<int, array{id:string, name:string, template:string, attribution:string, max_zoom:int}> */
    public static function all(): array
    {
        $list = json_decode((string) AppSettings::get(self::KEY), true);
        return is_array($list) ? $list : [];
    }

    public static function find(string $id): ?array
    {
        foreach (self::all() as $source) {
            if ($source['id'] === $id) {
                return $source;
            }
        }
        return null;
    }

    /** Elenco per le pagine: senza il modello. */
    public static function forClient(): array
    {
        return array_map(fn(array $s) => [
            'id' => $s['id'],
            'name' => $s['name'],
            'host' => self::host($s['template']),
            'attribution' => $s['attribution'],
            'max_zoom' => $s['max_zoom'],
        ], self::all());
    }

    /**
     * Aggiunge una fonte; lo stesso modello aggiunto di nuovo la sostituisce.
     * @throws InvalidArgumentException Messaggio già pronto per l'utente.
     */
    public static function add(string $name, string $template, string $attribution, int $maxZoom): array
    {
        $template = trim($template);
        $error = self::templateError($template);
        if ($error !== null) {
            throw new InvalidArgumentException($error);
        }
        $name = trim(mb_substr(trim($name), 0, 60)) ?: self::host($template);
        $source = [
            'id' => 'tuo-' . substr(md5($template), 0, 10),
            'name' => $name,
            'template' => $template,
            // Sempre presente: è ciò che le pubblicazioni citano come fonte.
            'attribution' => trim(mb_substr(trim($attribution), 0, 200)) ?: $name,
            'max_zoom' => max(1, min(self::MAX_ZOOM, $maxZoom ?: 19)),
        ];
        $others = array_filter(self::all(), fn(array $s) => $s['id'] !== $source['id']);
        AppSettings::set(self::KEY, json_encode(array_values([...$others, $source])));
        return $source;
    }

    public static function remove(string $id): void
    {
        $others = array_filter(self::all(), fn(array $s) => $s['id'] !== $id);
        AppSettings::set(self::KEY, json_encode(array_values($others)));
    }

    /** Stesse regole di validate_template in tiles_client.py. */
    public static function templateError(string $template): ?string
    {
        if (strlen($template) > 2000 || preg_match('/\s/', $template) || !preg_match('#^https?://[^/]+#i', $template)) {
            return 'Il modello deve essere un URL http(s) senza spazi.';
        }
        preg_match_all('/\{[^{}]*\}/', $template, $m);
        $found = array_values(array_filter($m[0], fn(string $p) => !preg_match('/^\{switch:[^{}]+\}$/', $p)));
        $unknown = array_diff($found, ['{x}', '{y}', '{-y}', '{z}', '{quad}', '{q}', '{s}']);
        if ($unknown) {
            return 'Segnaposto non riconosciuto nel modello: ' . implode(', ', array_unique($unknown)) . '.';
        }
        $hasXyz = in_array('{x}', $found, true) && in_array('{z}', $found, true)
            && (in_array('{y}', $found, true) || in_array('{-y}', $found, true));
        if (!$hasXyz && !array_intersect(['{quad}', '{q}'], $found)) {
            return 'Il modello deve contenere {x} {y} {z} oppure {quad}.';
        }
        return null;
    }

    /** Il solo host del modello: si può mostrare e salvare, una chiave no. */
    public static function host(string $template): string
    {
        // Senza l'eventuale prima parte a rotazione: {s}.tiles.example -> tiles.example.
        $plain = preg_replace('#^(https?://)[^/.]*\{[^{}]*\}[^/.]*\.#i', '$1', $template);
        $plain = preg_replace('/\{[^{}]*\}/', 'x', (string) $plain);
        return (string) (parse_url((string) $plain, PHP_URL_HOST) ?: '');
    }

    /**
     * Data dell'immagine indicata dall'analista: le fonti a tasselli non la
     * dichiarano, e la data del download non è la data della foto.
     * @throws InvalidArgumentException
     */
    public static function captureDate($raw): ?string
    {
        $raw = trim((string) ($raw ?? ''));
        if ($raw === '') {
            return null;
        }
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $raw, $m) || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new InvalidArgumentException('Data dell\'immagine non valida.');
        }
        if (strtotime($raw) > time()) {
            throw new InvalidArgumentException('La data dell\'immagine è nel futuro.');
        }
        return $raw;
    }
}
