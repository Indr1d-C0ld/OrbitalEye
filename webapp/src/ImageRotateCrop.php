<?php

/**
 * Ritaglio di un'area di interesse RUOTATA a partire da un'immagine più
 * ampia scaricata "dritta" (nord in alto, come restituita da Sentinel Hub /
 * Esri: sono sempre proiezioni equirettangolari della bbox richiesta, pixel
 * linearmente proporzionali a lon/lat — stessa assunzione già usata altrove
 * nella piattaforma per il calcolo della scala, vedi Capture/meta_json bbox).
 *
 * Il flusso (vedi api/fetch_capture.php) è: 1) l'utente disegna un
 * rettangolo "di base" e lo ruota visivamente sulla mappa; 2) il server
 * calcola il bounding box (non ruotato) che racchiude quel rettangolo
 * ruotato e scarica QUELLO (più ampio, a risoluzione pixel aumentata di
 * conseguenza per mantenere lo stesso metri/pixel); 3) questa funzione
 * ruota l'intera immagine scaricata in modo da rendere il rettangolo
 * originale di nuovo dritto, e ne ritaglia esattamente le dimensioni.
 *
 * Convenzione rotazione: gradi, positivo = orario come visto sulla mappa
 * (stessa di CSS/canvas rotate() già usata per l'overlay in analyze.js).
 *
 * Spazio in cui avviene la rotazione: METRICO. L'immagine scaricata ha già
 * pixel quadrati in metri (vedi ImageGrid); se una fonte la restituisce in un
 * altro rapporto viene prima ricampionata. Un grado di longitudine è cos(latitudine)
 * volte un grado di latitudine (a 37° è il 20% più corto). La mappa invece
 * ruota il rettangolo in proiezione conforme, cioè con le proporzioni reali
 * del terreno. Ruotare nello spazio dei gradi, come si faceva prima,
 * equivaleva sul terreno a una rotazione più un taglio obliquo: l'area
 * salvata non coincideva con il poligono mostrato sulla mappa (centinaia di
 * metri di scarto agli angoli per un chilometro di lato, a 45° di latitudine
 * e di rotazione) e il contenuto usciva deformato in diagonale. Il risultato
 * è esattamente l'area vista sulla mappa, con pixel isotropi (stessa scala
 * sui due assi).
 */
final class ImageRotateCrop
{
    /** Valore dei metadati che identifica le riprese ruotate con questo
     * modello (rotazione in spazio metrico, pixel isotropi). Le riprese
     * ruotate prima della correzione ne sono prive: la loro immagine è
     * ruotata nello spazio dei gradi. */
    public const ROTATION_MODEL = 'metric';

    /** Rapporto fra la lunghezza a terra di un grado di longitudine e di un
     * grado di latitudine alla latitudine data. */
    public static function lonScale(float $lat): float
    {
        return max(1e-6, cos(deg2rad($lat)));
    }

    /**
     * Calcola il bounding box (non ruotato) che racchiude per intero il
     * rettangolo $rect ruotato di $rotationDeg attorno al proprio centro.
     * Simmetrico rispetto al segno dell'angolo (racchiudere un rettangolo
     * ruotato di +θ o -θ dà lo stesso bbox): il verso esatto della
     * rotazione conta solo più avanti, nel ritaglio vero e proprio.
     *
     * Approssimazione "piatta" (lon/lat trattate come piano cartesiano,
     * nessuna conversione in metri): stessa semplificazione già accettata
     * altrove in questo progetto per aree di interesse di dimensioni
     * ragionevoli (poche decine di km); un piccolo margine di sicurezza
     * (3%) assorbe l'errore di questa approssimazione e gli arrotondamenti
     * pixel del ritaglio finale.
     */
    public static function enclosingBbox(array $rect, float $rotationDeg): array
    {
        [$minLon, $minLat, $maxLon, $maxLat] = $rect;
        $cLon = ($minLon + $maxLon) / 2;
        $cLat = ($minLat + $maxLat) / 2;
        $halfLon = ($maxLon - $minLon) / 2;
        $halfLat = ($maxLat - $minLat) / 2;

        $rad = deg2rad($rotationDeg);
        $cos = abs(cos($rad));
        $sin = abs(sin($rad));
        $margin = 1.03; // +3% di sicurezza (arrotondamenti del ritaglio)

        // Rotazione in spazio metrico (vedi intestazione della classe): la
        // longitudine va prima portata alla stessa scala della latitudine.
        $k = self::lonScale($cLat);
        $halfX = $halfLon * $k;
        $encHalfX = ($halfX * $cos + $halfLat * $sin) * $margin;
        $encHalfLat = ($halfX * $sin + $halfLat * $cos) * $margin;
        $encHalfLon = $encHalfX / $k;

        return [$cLon - $encHalfLon, $cLat - $encHalfLat, $cLon + $encHalfLon, $cLat + $encHalfLat];
    }

    /**
     * Dimensioni in pixel da chiedere per l'area allargata $fetchBbox, con la
     * densità (pixel per metro) che dà $baseWidthPx × $baseHeightPx sul
     * rettangolo originale, e pixel quadrati a terra (vedi ImageGrid).
     *
     * Limitate a $maxPx per lato riducendo entrambe dello stesso fattore: con
     * angoli o proporzioni estreme la risoluzione finale può quindi risultare
     * inferiore al nominale — limite noto, accettato per evitare richieste
     * enormi ai provider. La ripresa salvata resta comunque proporzionata a
     * $rect (vedi rotateAndCrop).
     */
    public static function scaledFetchSize(array $rect, array $fetchBbox, int $baseWidthPx, int $baseHeightPx, int $maxPx = ImageGrid::MAX_SIDE): array
    {
        [$rectW, $rectH] = ImageGrid::ground($rect);
        $pxPerM = max($baseWidthPx / $rectW, $baseHeightPx / $rectH);
        return ImageGrid::sizeForResolution($fetchBbox, 1 / $pxPerM, $maxPx);
    }

    /**
     * Ruota l'immagine scaricata (che copre $fetchedBbox) in modo da
     * raddrizzare il rettangolo $rect ruotato di $rotationDeg, e ne
     * ritaglia esattamente le dimensioni. Geometria verificata con test
     * pixel dedicato (marker sintetico) per più angoli — vedi CHANGELOG.
     *
     * @param string $imageBytes Bytes dell'immagine scaricata (formato $format)
     * @param string $format     'png' o 'jpg'/'jpeg'
     * @param array  $fetchedBbox Bbox effettivamente coperta dall'immagine [minLon,minLat,maxLon,maxLat]
     * @param array  $rect        Rettangolo di base originale (non ruotato) [minLon,minLat,maxLon,maxLat]
     * @param float  $rotationDeg Rotazione richiesta dall'utente (gradi, positivo = orario)
     * @param int    $maxOutputPx Lato massimo del file salvato (vedi sotto)
     * @return string Bytes dell'immagine ritagliata, stesso formato in ingresso
     */
    public static function rotateAndCrop(string $imageBytes, string $format, array $fetchedBbox, array $rect, float $rotationDeg, int $maxOutputPx = 2048): string
    {
        $src = @imagecreatefromstring($imageBytes);
        if ($src === false) {
            throw new RuntimeException('Impossibile decodificare l\'immagine scaricata per il ritaglio ruotato.');
        }

        $isPng = str_starts_with(strtolower($format), 'png');

        $cLon = ($rect[0] + $rect[2]) / 2;
        $cLat = ($rect[1] + $rect[3]) / 2;
        $k = self::lonScale($cLat);

        // 1) Ricampionamento a pixel quadrati IN METRI (vedi intestazione):
        //    in "unità di latitudine" un pixel copre dx = Δlon·k/larghezza in
        //    orizzontale e dy = Δlat/altezza in verticale. Si adotta il più
        //    piccolo dei due come passo comune, così nessun asse perde
        //    risoluzione.
        $fw0 = imagesx($src);
        $fh0 = imagesy($src);
        $unitX = ($fetchedBbox[2] - $fetchedBbox[0]) * $k / $fw0;
        $unitY = ($fetchedBbox[3] - $fetchedBbox[1]) / $fh0;
        $unit = min($unitX, $unitY);
        $fw = max(1, (int) round($fw0 * $unitX / $unit));
        $fh = max(1, (int) round($fh0 * $unitY / $unit));
        if ($fw !== $fw0 || $fh !== $fh0) {
            $iso = imagecreatetruecolor($fw, $fh);
            if ($isPng) {
                imagealphablending($iso, false);
                imagesavealpha($iso, true);
            }
            imagecopyresampled($iso, $src, 0, 0, 0, 0, $fw, $fh, $fw0, $fh0);
            imagedestroy($src);
            $src = $iso;
        }
        $pxPerLonX = $fw / ($fetchedBbox[2] - $fetchedBbox[0]);
        $pxPerLatY = $fh / ($fetchedBbox[3] - $fetchedBbox[1]);

        $cxPx = ($cLon - $fetchedBbox[0]) * $pxPerLonX;
        $cyPx = ($fetchedBbox[3] - $cLat) * $pxPerLatY; // Y invertita: riga 0 = lat massima
        $halfWpx = ($rect[2] - $rect[0]) / 2 * $pxPerLonX;
        $halfHpx = ($rect[3] - $rect[1]) / 2 * $pxPerLatY;

        if ($isPng) {
            imagesavealpha($src, true);
            $bg = imagecolorallocatealpha($src, 0, 0, 0, 127);
        } else {
            // Il JPEG non supporta la trasparenza: un riempimento neutro va
            // bene perché, se il bbox allargato è stato calcolato
            // correttamente (vedi enclosingBbox, con il suo margine di
            // sicurezza), quest'area di riempimento resta sempre fuori dal
            // ritaglio finale.
            $bg = imagecolorallocate($src, 0, 0, 0);
        }

        // GD ruota in senso ANTIORARIO per angoli positivi (documentato);
        // la nostra convenzione (positivo = orario, come CSS/canvas) è
        // quindi già quella giusta da passare direttamente a imagerotate
        // per raddrizzare un rettangolo inclinato di +rotationDeg in senso
        // orario — verificato numericamente con test pixel dedicato.
        $rotated = imagerotate($src, $rotationDeg, $bg);
        if ($rotated === false) {
            throw new RuntimeException('Rotazione immagine fallita.');
        }
        if ($isPng) imagesavealpha($rotated, true);
        $nw = imagesx($rotated);
        $nh = imagesy($rotated);

        // Dove finisce il centro del rettangolo dopo la rotazione: stessa
        // trasformazione di imagerotate ma applicata a un singolo punto,
        // nel verso inverso (-rotationDeg) perché stiamo tracciando dove
        // VA un punto fisso della scena, non ruotando l'immagine stessa.
        $rad = deg2rad(-$rotationDeg);
        $dx = $cxPx - $fw / 2;
        $dy = $cyPx - $fh / 2;
        $dxRot = $dx * cos($rad) - $dy * sin($rad);
        $dyRot = $dx * sin($rad) + $dy * cos($rad);
        $newCx = $nw / 2 + $dxRot;
        $newCy = $nh / 2 + $dyRot;

        $cropW = max(1, (int) round($halfWpx * 2));
        $cropH = max(1, (int) round($halfHpx * 2));
        $srcX = (int) round($newCx - $halfWpx);
        $srcY = (int) round($newCy - $halfHpx);

        $cropped = imagecreatetruecolor($cropW, $cropH);
        if ($isPng) {
            imagealphablending($cropped, false);
            imagesavealpha($cropped, true);
        }
        imagecopy($cropped, $rotated, 0, 0, $srcX, $srcY, $cropW, $cropH);

        // NON ricampionare mai a una dimensione fissa indipendente dalla
        // vera forma di $rect: un rettangolo non quadrato (frequentissimo,
        // ancora di più con la rotazione, che spesso richiede un fetch più
        // ampio su un solo asse) ha $cropW/$cropH proporzionati al proprio
        // vero rapporto d'aspetto — forzarli a una dimensione fissa (es.
        // 1024×1024 di default) schiaccerebbe/stirerebbe visibilmente il
        // contenuto (bug reale, corretto qui: la ripresa finale appariva
        // "completamente distorta" su aree ruotate non quadrate). Se il
        // ritaglio naturale eccede $maxOutputPx, lo si riduce mantenendo
        // ESATTAMENTE lo stesso rapporto d'aspetto.
        $scaleDown = min(1.0, $maxOutputPx / max($cropW, $cropH));
        if ($scaleDown < 1.0) {
            $outW = max(1, (int) round($cropW * $scaleDown));
            $outH = max(1, (int) round($cropH * $scaleDown));
            $out = imagecreatetruecolor($outW, $outH);
            if ($isPng) {
                imagealphablending($out, false);
                imagesavealpha($out, true);
            }
            imagecopyresampled($out, $cropped, 0, 0, 0, 0, $outW, $outH, $cropW, $cropH);
            imagedestroy($cropped);
        } else {
            $out = $cropped; // già entro il limite: nessun ricampionamento, massima fedeltà
        }

        ob_start();
        if ($isPng) {
            imagepng($out);
        } else {
            imagejpeg($out, null, 92);
        }
        $bytes = ob_get_clean();

        imagedestroy($src);
        imagedestroy($rotated);
        imagedestroy($out);

        return $bytes;
    }
}
