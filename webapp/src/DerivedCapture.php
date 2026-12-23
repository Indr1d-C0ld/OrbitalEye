<?php

/**
 * Metadati di una ripresa salvata a partire da un'altra (copia di lavoro o
 * ritaglio): scala, area e data dell'immagine che contiene DAVVERO.
 */
final class DerivedCapture
{
    /** Scarto ammesso sul bordo, in frazioni: arrotondamenti del browser. */
    private const EDGE = 0.002;

    /**
     * Rettangolo del ritaglio dalla richiesta, in frazioni della sorgente; null
     * se è una copia a immagine intera.
     *
     * Un rettangolo che esce dall'immagine è un errore, non una copia intera:
     * prima il ritaglio veniva salvato in silenzio con l'area di tutta la
     * ripresa (440 metri di scarto su una scena di 1,2 km).
     *
     * @throws InvalidArgumentException
     */
    public static function crop(array $post): ?array
    {
        $keys = ['x' => 'crop_x', 'y' => 'crop_y', 'w' => 'crop_w', 'h' => 'crop_h'];
        if (!array_filter($keys, fn($k) => isset($post[$k]))) {
            return null;
        }
        $c = [];
        foreach ($keys as $name => $k) {
            if (!isset($post[$k]) || !is_numeric($post[$k]) || !is_finite((float) $post[$k])) {
                throw new InvalidArgumentException('Rettangolo del ritaglio incompleto o non valido.');
            }
            $c[$name] = (float) $post[$k];
        }
        if ($c['w'] <= 0 || $c['h'] <= 0 || $c['x'] < -self::EDGE || $c['y'] < -self::EDGE
            || $c['x'] + $c['w'] > 1 + self::EDGE || $c['y'] + $c['h'] > 1 + self::EDGE
        ) {
            throw new InvalidArgumentException('Il ritaglio esce dal bordo della ripresa: selezionalo di nuovo.');
        }
        return $c;
    }

    /**
     * @param string|null $date data indicata dall'analista, che non si tocca mai
     * @return array{0:array, 1:?string} [metadati, data dell'immagine]
     */
    public static function describe(array $source, ?array $crop, ?int $width, ?int $height, ?string $date): array
    {
        // Senza la scala della sorgente la vista di analisi non saprebbe
        // misurare; senza area e rotazione gli export KML/GeoJSON e la stima
        // delle ombre userebbero l'area sbagliata.
        $meta = (Capture::resolveMpp($source) ?? []) + ['source_capture_id' => (int) $source['id']]
            + Capture::geoMetaForDerived($source, $crop);

        if ($crop && !self::sameAcquisition($source)) {
            // Mosaico: le acquisizioni del SOLO frammento possono differire da
            // quella prevalente dell'intera ripresa (es. un piazzale fotografato
            // in una data diversa dal resto della base).
            try {
                $meta['esri_imagery'] = EsriImageryMetadata::forCapture([
                    'id' => 0, 'source' => 'upload', 'capture_date' => null,
                    'width' => $width, 'height' => $height, 'meta_json' => json_encode($meta),
                ]);
                $date = $date ?? $meta['esri_imagery']['dominant_date'];
            } catch (Throwable $e) {
                // Resta la provenienza della sorgente, a cui si risale comunque
                // (vedi ImageryAttribution).
            }
        }
        // Una copia è un'elaborazione, non una nuova acquisizione.
        return [$meta, $date ?? ($source['capture_date'] ?: null)];
    }

    /** Vero se la sorgente non è Esri, o se tutta la sua area è una sola
     * acquisizione: allora lo è anche ogni ritaglio, senza chiederlo a Esri. */
    private static function sameAcquisition(array $source): bool
    {
        if (!ImageryAttribution::forCapture($source)['is_esri']) {
            return true;
        }
        foreach (Capture::chain($source) as [, $meta]) {
            if (!empty($meta['esri_imagery']['acquisitions'])) {
                $a = $meta['esri_imagery']['acquisitions'];
                return count($a) === 1 && ($a[0]['coverage'] ?? 0) >= 0.99;
            }
        }
        return false;
    }
}
