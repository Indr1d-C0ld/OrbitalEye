<?php

/** CSV per i fogli di calcolo italiani: ";" fra le colonne, virgola decimale, UTF-8 con BOM. */
final class Csv
{
    public static function make(array $head, array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, $head, ';', '"', '');
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'cell'], $row), ';', '"', '');
        }
        rewind($out);
        return stream_get_contents($out);
    }

    /** Un testo che comincia come una formula verrebbe eseguito dal foglio di calcolo. */
    private static function cell(mixed $v): string
    {
        if (is_float($v)) {
            return str_replace('.', ',', rtrim(rtrim(sprintf('%.6F', $v), '0'), '.'));
        }
        $v = (string) $v;
        return $v !== '' && !is_numeric($v) && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : $v;
    }

    public static function send(string $csv, string $filename): never
    {
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        echo $csv;
        exit;
    }
}
