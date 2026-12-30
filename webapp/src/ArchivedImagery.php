<?php

/**
 * Data e sensore delle riprese Esri già in archivio. EsriImageryMetadata legge i
 * metadati di un mosaico; qui si sceglie quale mosaico interrogare.
 */
final class ArchivedImagery
{
    /**
     * Acquisizioni che compongono una ripresa GIÀ in archivio (o una copia o un
     * ritaglio): non quelle del mosaico di oggi, ma della versione da cui
     * l'immagine viene — la versione Wayback scelta, o il mosaico in vigore il
     * giorno del download.
     *
     * Prima il ritaglio di una ripresa storica interrogava il servizio corrente:
     * un'immagine del febbraio 2024 risultava del marzo 2026.
     */
    public static function forCapture(array $capture): array
    {
        $geo = Capture::resolveGeoRef($capture);
        $mpp = Capture::resolveMpp($capture);
        if (!$geo || !$mpp) {
            throw new EsriImageryMetadataException('Area o scala della ripresa non note.');
        }
        $area = $geo['bbox'];
        if (abs($geo['rotation']) >= 0.01) {
            $area = CaptureMeta::of($capture)->fetchedArea() ?? ImageRotateCrop::enclosingBbox($geo['bbox'], $geo['rotation']);
        }
        $release = 0;
        $fetchedAt = null;
        foreach (Capture::chain($capture) as [$c, $meta]) {
            $release = $release ?: (int) ($meta->wayback()['release'] ?? 0);
            $fetchedAt = $fetchedAt ?? $meta->fetchedOn();
        }
        if ($release) {
            return EsriWayback::imageryFor($release, $area, $mpp['mpp_x']);
        }
        return $fetchedAt ? self::queryAsOf($area, $mpp['mpp_x'], $fetchedAt) : EsriImageryMetadata::query($area, $mpp['mpp_x']);
    }

    /**
     * Come EsriImageryMetadata::query(), ma per il mosaico com'era il giorno $isoDate (il download
     * di una ripresa già archiviata). Si interrogano le due istantanee
     * Wayback che racchiudono quella data (o l'ultima istantanea e il
     * servizio corrente, se il download è più recente dell'ultima): se
     * concordano la data è certa; se no, l'area è stata aggiornata proprio a
     * cavallo del download e non si può sapere quale delle due versioni sia
     * stata scaricata — il risultato lo dichiara (certain = false) e riporta
     * l'alternativa.
     */
    public static function queryAsOf(array $bbox, float $mpp, string $isoDate): array
    {
        $around = self::waybackAround($isoDate);
        if (!$around['before']) {
            // Download anteriore a ogni istantanea: resta solo il servizio corrente.
            return EsriImageryMetadata::query($bbox, $mpp) + ['certain' => false, 'as_of' => $isoDate];
        }
        $before = EsriImageryMetadata::query($bbox, $mpp, $around['before']['url']);
        $after = EsriImageryMetadata::query($bbox, $mpp, $around['after']['url'] ?? null);

        $result = $before;
        $result['as_of'] = $isoDate;
        $result['bracket'] = [$around['before']['date'], $around['after']['date'] ?? 'corrente'];
        $result['certain'] = EsriImageryMetadata::signature($before) === EsriImageryMetadata::signature($after);
        if (!$result['certain']) {
            $result['alternative'] = [
                'dominant_date' => $after['dominant_date'],
                'date_min' => $after['date_min'],
                'date_max' => $after['date_max'],
            ];
        }
        return $result;
    }

    /**
     * Servizi di metadati delle due versioni storiche del mosaico (archivio
     * Wayback, una istantanea circa al mese) che racchiudono una data: il
     * mosaico in vigore quel giorno è compreso fra le due. Serve a datare
     * riprese scaricate in passato, perché i metadati del servizio corrente
     * descrivono il mosaico di oggi, che nel frattempo può essere cambiato.
     *
     * @return array{before:?array{url:string,date:string}, after:?array{url:string,date:string}}
     */
    public static function waybackAround(string $isoDate): array
    {
        $before = null;
        $after = null;
        // releases() va dalla più recente: la prima anteriore o uguale è
        // "before", l'ultima vista prima di lei è "after".
        foreach (EsriWayback::releases() as $r) {
            if ($r['metadata_url'] === '') {
                continue;
            }
            $entry = ['date' => $r['date'], 'url' => $r['metadata_url']];
            if ($r['date'] <= $isoDate) {
                $before = $entry;
                break;
            }
            $after = $entry;
        }
        return ['before' => $before, 'after' => $after];
    }
}
