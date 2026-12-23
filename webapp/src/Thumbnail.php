<?php

/**
 * Miniature JPEG delle immagini dello storage, per le griglie di riprese e
 * confronti. Prima la pagina di uno studio scaricava ogni originale per
 * mostrarlo largo 200 pixel.
 *
 * Si creano alla prima richiesta in storage/thumbs/ e si buttano dopo 30
 * giorni (StorageMaintenance): si rifanno da sole. Il nome dipende da
 * percorso, data e dimensione dell'originale, quindi una ripresa cambiata ha
 * una miniatura nuova.
 */
final class Thumbnail
{
    public const WIDTH = 480;

    /** Oltre questi pixel decodificare in PHP occuperebbe troppa memoria: si serve l'originale. */
    private const MAX_PIXELS = 24_000_000;

    /** @return string|null percorso della miniatura, null se conviene l'originale */
    public static function for(string $full): ?string
    {
        $info = function_exists('imagecreatetruecolor') ? @getimagesize($full) : false;
        if (!$info || $info[0] <= self::WIDTH || $info[0] * $info[1] > self::MAX_PIXELS) {
            return null;
        }
        $dir = Config::storageRoot() . '/thumbs';
        $path = $dir . '/' . sha1($full . '|' . filemtime($full) . '|' . filesize($full) . '|' . self::WIDTH) . '.jpg';
        if (is_file($path)) {
            return $path;
        }
        if (!is_dir($dir)) {
            // chmod a parte: mkdir toglie i permessi di umask, e il cron, che
            // gira con un altro utente, non potrebbe più ripulire la cartella.
            if (@mkdir($dir)) {
                @chmod($dir, 02770);
            } elseif (!is_dir($dir)) {
                return null;
            }
        }
        // Quattro byte a pixel, più la copia ridotta e un margine.
        $needed = $info[0] * $info[1] * 5 + 32_000_000;
        $limit = ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit > 0 && $limit < memory_get_usage() + $needed) {
            @ini_set('memory_limit', (string) (memory_get_usage() + $needed));
        }
        $source = match ($info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($full),
            IMAGETYPE_PNG => @imagecreatefrompng($full),
            IMAGETYPE_WEBP => @imagecreatefromwebp($full),
            default => false,
        };
        if (!$source) {
            return null;
        }
        $height = max(1, (int) round($info[1] * self::WIDTH / $info[0]));
        $small = imagecreatetruecolor(self::WIDTH, $height);
        imagecopyresampled($small, $source, 0, 0, 0, 0, self::WIDTH, $height, $info[0], $info[1]);
        // File temporaneo e rinomina: due richieste insieme non ne leggono uno a metà.
        $tmp = $path . '.' . bin2hex(random_bytes(4));
        $ok = imagejpeg($small, $tmp, 82) && rename($tmp, $path);
        if (!$ok) {
            @unlink($tmp);
        }
        return $ok ? $path : null;
    }
}
