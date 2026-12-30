<?php

/**
 * Filtri di miglioramento su una ripresa: li applica il servizio di analisi,
 * qui si prepara la richiesta e si salva il risultato come nuova ripresa.
 */
final class Enhancement
{
    /** @return string percorso relativo dell'immagine elaborata, in processed/ */
    public static function apply(array $capture, array $steps): string
    {
        return (new PythonServiceClient())->post('/analysis/enhance', [
            'capture_path' => $capture['relative_path'],
            'steps' => $steps,
        ], PythonServiceClient::IMAGE_TIMEOUT)['relative_path'];
    }

    /**
     * Salva un'immagine elaborata come nuova ripresa. Filtri e indici non
     * spostano né ridimensionano i pixel: scala, area, rotazione e data sono
     * quelle della sorgente. Le dimensioni si leggono dal file prodotto: se
     * quelle della sorgente fossero errate, l'errore passerebbe alla copia.
     */
    public static function save(array $source, string $relativePath, ?array $steps, string $label): int
    {
        $size = @getimagesize(Config::storageRoot() . '/' . $relativePath);
        $width = $size[0] ?? $source['width'];
        $height = $size[1] ?? $source['height'];
        [$meta] = DerivedCapture::describe($source, null, $width, $height, null);
        return CaptureStore::create((int) $source['study_id'], $label !== '' ? $label : 'Enhanced: ' . ($source['label'] ?? $source['id']),
            'processed', $source['capture_date'], $relativePath, $width, $height, $meta + ['steps' => $steps]);
    }
}
