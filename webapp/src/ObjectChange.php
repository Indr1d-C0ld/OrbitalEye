<?php

/**
 * Confronto per oggetti fra due riprese: quali velivoli, navi e veicoli
 * trovati dal rilevamento automatico (vedi Detection, DetectionRunner) sono
 * comparsi, spariti o rimasti fra la ripresa A e la ripresa B.
 *
 * Il confronto pixel per pixel risponde a "dove è cambiata l'immagine";
 * questo risponde alla domanda che conta su una base: "3 aerei comparsi, 2
 * spariti". Non risente di ombre, colori o trama del terreno: dipende solo
 * da cosa il rilevatore riconosce in ciascuna ripresa.
 *
 * Gli oggetti si confrontano nel sistema della ripresa A, in metri: quelli
 * di B vi sono riportati con la stessa trasformazione con cui il confronto
 * ha allineato le immagini (b_to_a, vedi frac_homography in
 * registration.py), che corregge anche lo scarto fra le georeferenze di
 * fonti diverse (spesso 5-15 m, quanto un'auto). Senza allineamento si
 * ripiega sulle coordinate geografiche (Capture::fracToLonLat). Le due
 * riprese possono avere aree, rotazioni e risoluzioni diverse.
 *
 * "Rimasto" vuol dire stesso posto e misure compatibili (vedi radius e
 * sameSize): può essere un altro esemplare dello stesso tipo, che dall'alto
 * non si distingue. Un velivolo spostato di qualche metro risulta sparito da
 * un posto e comparso in un altro, e uno di dimensioni diverse nella stessa
 * piazzola risulta sostituito (sparito + comparso).
 *
 * Le verifiche dell'analista (VerifiedObjects) contano più del rilevatore:
 * gli scartati non entrano, nemmeno quando il rilevatore ripete lo stesso
 * errore nell'altra ripresa, e classe e tipo sono quelli confermati.
 */
final class ObjectChange
{
    /** Classi confrontate (oggetti che si spostano), con la categoria di abbinamento. */
    public const CLASSES = [
        'plane' => 'plane',
        'helicopter' => 'helicopter',
        'ship' => 'ship',
        // Il rilevatore distingue veicoli grandi e piccoli in modo instabile
        // fra due immagini dello stesso mezzo: si abbinano fra loro.
        'large vehicle' => 'vehicle',
        'small vehicle' => 'vehicle',
    ];

    /**
     * Tolleranze, in metri e frazioni. Misurate rilevando due volte le stesse
     * riprese (rumore, risoluzione al 70%, spostamento di mezzo pixel e
     * oltre) e su riprese di anni diversi della stessa base, dopo
     * l'allineamento: i centri degli stessi oggetti distano al più 3 m a 1,2
     * m/pixel e 1,9 m a 0,2 m/pixel, le lunghezze differiscono al più del 10%.
     * Prima erano 10 m e il 60%: in un parcheggio con tutte le auto cambiate
     * ciascuna si abbinava a quella del posto accanto, e un F-16 passava per
     * il Su-27 arrivato al suo posto.
     */
    private const ALIGNED_ERROR_M = 1.0;
    /** Con le sole coordinate: scarto di georeferenza fra fonti diverse. */
    private const COORDINATES_ERROR_M = 10.0;
    private const POSITION_PIXELS = 2.0;
    private const POSITION_LENGTH_FRACTION = 0.05;
    /** Rapporto massimo fra le misure: sagoma e scafo misurati sull'oggetto, riquadro con margine e ombra. */
    private const MEASURED_LENGTH_RATIO = 1.2;
    private const MEASURED_WIDTH_RATIO = 1.3;
    private const BOX_LENGTH_RATIO = 1.3;
    private const BOX_WIDTH_RATIO = 1.4;

    /** Correlazione minima perché un allineamento dalle sole coordinate valga come riuscito (ECC_MIN_CORRELATION in registration.py). */
    private const MIN_GEO_CONFIDENCE = 0.5;

    /** Un riquadro a meno di questa distanza (frazione) dal bordo dell'immagine può essere tagliato. */
    private const BORDER = 0.002;

    /** Versione delle regole: cambiandola, i confronti salvati si ricalcolano (vedi refresh). */
    private const RULES = 5;

    /** Margine (frazione) entro il bordo dell'altra ripresa perché un oggetto conti come "nell'area comune". */
    private const EDGE_MARGIN = 0.01;

    /**
     * @param array $captureA, $captureB righe di captures
     * @param array $detA, $detB rilevamenti delle due riprese, corretti con le
     *        verifiche (VerifiedObjects::forCapture) o grezzi
     * @param array|null $bToA omografia 3×3 fra frazioni di B e di A
     *        (registration.b_to_a del confronto), null se le immagini non
     *        sono state allineate
     * @param bool $refined false se la trasformazione viene dalle sole
     *        coordinate (vedi imagesAligned): posizioni meno precise
     * @param array|null $zone vertici in frazioni di A: si contano solo gli
     *        oggetti che vi stanno dentro (in almeno una delle due riprese)
     * @param bool $doubtful $bToA viene da un allineamento incerto delle immagini
     * @return array{available:bool, reason?:string, confidence?:float, counts?:array, objects?:array, notes?:array, positions?:string}
     */
    public static function compare(array $captureA, array $captureB, array $detA, array $detB, ?array $bToA = null, bool $refined = true, ?array $zone = null, bool $doubtful = false): array
    {
        $geoA = Capture::resolveGeoRef($captureA);
        $geoB = Capture::resolveGeoRef($captureB);
        $aToB = $bToA ? self::invert3($bToA) : null;
        if (!$aToB) {
            $bToA = null;
        }
        if (!$geoA || (!$bToA && !$geoB)) {
            return ['available' => false, 'reason' => 'Servono riprese georiferite: senza coordinate non si può sapere dove si trovano gli oggetti dell\'una nell\'altra.'];
        }
        $aligned = $bToA && $refined;
        // Da frazioni di B a frazioni di A, e viceversa: con l'allineamento
        // delle immagini se c'è, altrimenti con le coordinate.
        $bToAFn = $bToA
            ? fn(float $x, float $y): array => self::apply3($bToA, $x, $y)
            : fn(float $x, float $y): array => Capture::lonLatToFrac($geoA, ...Capture::fracToLonLat($geoB, $x, $y));
        $aToBFn = $aToB
            ? fn(float $x, float $y): array => self::apply3($aToB, $x, $y)
            : fn(float $x, float $y): array => Capture::lonLatToFrac($geoB, ...Capture::fracToLonLat($geoA, $x, $y));
        $identity = fn(float $x, float $y): array => [$x, $y];

        // Stessa soglia di confidenza per le due riprese: con soglie diverse
        // gli oggetti incerti risulterebbero comparsi o spariti solo perché
        // tenuti da una parte e scartati dall'altra. Quelli sotto la soglia
        // restano come riscontro: un aereo a 0,30 in A e a 0,55 in B c'era già.
        $confidence = max((float) $detA['confidence'], (float) $detB['confidence']);
        $notes = [];
        if ((bool) ($detA['small_objects'] ?? false) !== (bool) ($detB['small_objects'] ?? false)) {
            $notes[] = 'Rilevamenti eseguiti con impostazioni diverse ("oggetti piccoli" solo su una delle due riprese): gli oggetti piccoli possono risultare comparsi o spariti per questo.';
        }
        if ($bToA && $doubtful) {
            $notes[] = 'Le due immagini si somigliano troppo poco perché l\'allineamento sia sicuro: se è sbagliato, oggetti rimasti al loro posto risultano spariti e ricomparsi. Controlla a vista che strade ed edifici coincidano.';
        } elseif (!$aligned) {
            $notes[] = 'Posizioni dalle sole coordinate (immagini non allineate fra loro): fra fonti diverse possono differire di una decina di metri. Oggetti vicini fra loro, come le auto di un parcheggio, possono risultare rimasti al posto di un altro, o comparsi e spariti senza essersi mossi.';
        }
        // Dettaglio reale peggiore fra le due: decide quanto sono precise posizioni e misure.
        $mpp = max(Detection::resolution($captureA) ?? 0.0, Detection::resolution($captureB) ?? 0.0);

        // Tutto nel sistema di A: A così com'è, B riportata su A.
        $objsA = self::prepare($detA, $identity, $aToBFn, $geoA, $confidence);
        $objsB = self::prepare($detB, $bToAFn, $identity, $geoA, $confidence);

        // Abbinamento: coppie compatibili dalla più vicina, ciascun oggetto
        // usato una volta sola.
        $pairs = [];
        foreach ($objsA as $i => $a) {
            if (!$a['common']) {
                continue;
            }
            foreach ($objsB as $j => $b) {
                if (!$b['common'] || $a['group'] !== $b['group']
                    || ($a['weak'] && $b['weak'] && !$a['verified'] && !$b['verified'])) {
                    continue;
                }
                $dist = GisExport::distanceM($a['lonlat'], $b['lonlat']);
                if ($dist <= self::radius($a, $b, $mpp, $aligned) && self::sameObject($a, $b, $mpp)) {
                    $pairs[] = [$dist, $i, $j];
                }
            }
        }
        usort($pairs, fn($p, $q) => $p[0] <=> $q[0]);
        $matchedA = $matchedB = [];
        $objects = [];
        foreach ($pairs as [$dist, $i, $j]) {
            if (isset($matchedA[$i]) || isset($matchedB[$j])) {
                continue;
            }
            $matchedA[$i] = $matchedB[$j] = true;
            $objects[] = self::entry('unchanged', $objsA[$i], $objsB[$j], round($dist, 1));
        }
        $inside = fn(?array $p) => !$zone || ($p && StudyZone::contains($zone, $p[0], $p[1]));
        $knownFalse = $unsure = 0;
        foreach ([['disappeared', $objsA, $matchedA, $detB, $bToAFn], ['appeared', $objsB, $matchedB, $detA, $identity]] as [$status, $objs, $matched, $other, $toA]) {
            $falseHere = self::rejected($other, $toA, $geoA);
            foreach ($objs as $k => $o) {
                if (!$o['common'] || isset($matched[$k])) {
                    continue;
                }
                if (!$o['verified'] && self::isKnownFalse($o, $falseHere, $mpp, $aligned)) {
                    // Il rilevatore ripete nell'altra ripresa un errore che
                    // l'analista ha già scartato: non è comparso né sparito.
                    $knownFalse += $o['weak'] || !$inside($o['center']) ? 0 : 1;
                    continue;
                }
                if ($o['weak']) {
                    // Il rilevatore da solo non l'avrebbe trovato: se manca
                    // dall'altra parte può essergli sfuggito anche lì. Conta
                    // solo se l'altra ripresa è verificata per intero.
                    if (!$o['verified']) {
                        continue;
                    }
                    if (empty($other['verification']['complete'])) {
                        $unsure += $inside($o['center']) ? 1 : 0;
                        continue;
                    }
                }
                $objects[] = $status === 'appeared' ? self::entry($status, null, $o, null) : self::entry($status, $o, null, null);
            }
        }
        if ($knownFalse) {
            $notes[] = $knownFalse . ($knownFalse === 1 ? ' oggetto non contato: è' : ' oggetti non contati: sono') . ' dove nell\'altra ripresa hai già scartato un falso.';
        }
        if ($unsure) {
            $notes[] = $unsure . ($unsure === 1 ? ' oggetto confermato da te ma non trovato' : ' oggetti confermati da te ma non trovati')
                . ' dal rilevatore non ha' . ($unsure === 1 ? '' : 'nno') . ' riscontro nell\'altra ripresa, che non è verificata per intero: non contat' . ($unsure === 1 ? 'o' : 'i') . '.';
        }

        // Dopo l'abbinamento, non prima: chi sta a cavallo del confine e nell'altra
        // ripresa cade un metro più in là non è comparso né sparito.
        if ($zone) {
            $objects = array_values(array_filter($objects, fn($o) => $inside($o['center']) || $inside($o['_other'])));
        }
        foreach ($objects as &$o) {
            unset($o['_other']);
        }
        unset($o);

        // Prima i cambiamenti, poi per classe e da sinistra in alto.
        $order = ['appeared' => 0, 'disappeared' => 1, 'unchanged' => 2];
        usort($objects, fn($p, $q) => [$order[$p['status']], array_search($p['class'], array_keys(self::CLASSES), true), $p['center'][1], $p['center'][0]]
            <=> [$order[$q['status']], array_search($q['class'], array_keys(self::CLASSES), true), $q['center'][1], $q['center'][0]]);
        foreach ($objects as $k => &$o) {
            $o['n'] = $k + 1;
        }
        unset($o);

        $counts = [];
        foreach ($objects as $o) {
            $counts[$o['class']] ??= ['appeared' => 0, 'disappeared' => 0, 'unchanged' => 0];
            $counts[$o['class']][$o['status']]++;
        }
        $outside = count(array_filter(array_merge($objsA, $objsB), fn($o) => !$o['common'] && (!$o['weak'] || $o['verified']) && $inside($o['center'])));
        if ($outside) {
            $notes[] = $outside . ' oggett' . ($outside === 1 ? 'o' : 'i') . ' fuori dall\'area ripresa in entrambe le date, non confrontat' . ($outside === 1 ? 'o' : 'i') . '.';
        }

        $result = [
            'available' => true,
            'confidence' => $confidence,
            'counts' => $counts,
            'objects' => $objects,
            'notes' => $notes,
            'positions' => $aligned ? 'alignment' : 'coordinates',
            // Entrambe le riprese verificate per intero dall'analista.
            'verified' => !empty($detA['verification']['complete']) && !empty($detB['verification']['complete']),
        ];
        $result['summary'] = self::summary($result);
        return $result;
    }

    /**
     * L'allineamento di un confronto poggia sulle immagini, e non solo sulle
     * coordinate salvate? Con il metodo "geo" la rifinitura sulle immagini non
     * ha migliorato nulla: o erano già a posto (correlazione alta), o non si
     * somigliano abbastanza per dirlo. Un allineamento incerto non conta.
     */
    public static function imagesAligned(array $registration): bool
    {
        return !empty($registration['b_to_a']) && !Comparison::alignmentDoubtful($registration)
            && (($registration['method'] ?? '') !== 'geo' || (float) ($registration['confidence'] ?? 0) >= self::MIN_GEO_CONFIDENCE);
    }

    /** Confronto fra due riprese con gli oggetti verificati e l'impronta per refresh. */
    public static function forCaptures(array $captureA, array $captureB, array $detA, array $detB, array $registration, ?array $zone = null): array
    {
        // Incerto dalle immagini: se le coordinate ci sono, valgono quelle.
        $doubtful = Comparison::alignmentDoubtful($registration);
        $bToA = $doubtful && Capture::resolveGeoRef($captureA) && Capture::resolveGeoRef($captureB) ? null : ($registration['b_to_a'] ?? null);
        $r = self::compare($captureA, $captureB, VerifiedObjects::forCapture($captureA, $detA), VerifiedObjects::forCapture($captureB, $detB),
            $bToA, self::imagesAligned($registration), $zone, $doubtful);
        return $r + ['stamp' => self::stamp((int) $captureA['id'], (int) $captureB['id'])];
    }

    /**
     * Confronto salvato con gli oggetti aggiornati: li ricalcola (e li salva)
     * se da allora l'analista ha verificato qualcosa, se il rilevamento di una
     * delle riprese è stato rifatto o se sono cambiate le regole. Così ciò che
     * si legge, si esporta e si pubblica corrisponde sempre alle verifiche.
     * Se una ripresa o un rilevamento non c'è più, resta com'era.
     */
    public static function refresh(array $comparison): array
    {
        $old = json_decode($comparison['objects_json'] ?? '', true);
        if (!is_array($old) || empty($old['available'])) {
            return $comparison;
        }
        [$idA, $idB] = [(int) $comparison['capture_a_id'], (int) $comparison['capture_b_id']];
        if (($old['stamp'] ?? null) === self::stamp($idA, $idB)) {
            return $comparison;
        }
        [$a, $b, $detA, $detB] = [Capture::find($idA), Capture::find($idB), Detection::forCapture($idA), Detection::forCapture($idB)];
        if (!$a || !$b || !$detA || !$detB) {
            return $comparison;
        }
        try {
            $new = self::forCaptures($a, $b, $detA, $detB, json_decode($comparison['registration_json'] ?? '', true) ?: [],
                json_decode($comparison['params_json'] ?? '', true)['zone'] ?? null);
        } catch (Throwable $e) {
            // Un dato salvato in forma inattesa non deve rendere illeggibile lo studio.
            error_log('OrbitalEye: oggetti del confronto ' . $comparison['id'] . ' non aggiornati: ' . $e->getMessage());
            return $comparison;
        }
        if (empty($new['available'])) {
            return $comparison;
        }
        $comparison['objects_json'] = json_encode($new);
        Database::get()->prepare('UPDATE comparisons SET objects_json = :o WHERE id = :id')
            ->execute([':o' => $comparison['objects_json'], ':id' => (int) $comparison['id']]);
        return $comparison;
    }

    /** Impronta di ciò da cui dipende il risultato: regole, rilevamenti e verifiche delle due riprese. */
    private static function stamp(int $idA, int $idB): string
    {
        $db = Database::get();
        $parts = [self::RULES];
        foreach ([$idA, $idB] as $id) {
            foreach ([
                'SELECT id, created_at FROM detections WHERE capture_id = ? ORDER BY id DESC LIMIT 1',
                'SELECT id, verdict, class, type_name, center_x, center_y FROM detection_reviews WHERE capture_id = ? ORDER BY id',
                'SELECT complete FROM capture_reviews WHERE capture_id = ?',
            ] as $sql) {
                $stmt = $db->prepare($sql);
                $stmt->execute([$id]);
                $parts[] = $stmt->fetchAll(PDO::FETCH_NUM);
            }
        }
        return sha1(json_encode($parts));
    }

    /**
     * Riga per gli alert dei download pianificati (cli/run_scheduled_downloads.php):
     * gli oggetti comparsi, spariti e rimasti fra la ripresa precedente e la
     * nuova, eseguendo i rilevamenti che mancano. Null se il confronto non si
     * può fare (risoluzione oltre Detection::MAX_MPP, niente coordinate).
     * Le eccezioni del rilevamento (rilevatore assente o occupato) passano al
     * chiamante, che le registra senza perdere l'alert.
     *
     * @param array $registration registration del confronto fra le due
     */
    public static function alertLine(array $previous, array $new, array $registration): ?string
    {
        foreach ([$previous, $new] as $c) {
            if (!Detection::resolveMpp($c) || Detection::resolution($c) > Detection::MAX_MPP) {
                return null;
            }
        }
        $dets = [];
        foreach ([$previous, $new] as $c) {
            $det = Detection::forCapture((int) $c['id']) ?? DetectionRunner::run(['capture_id' => (int) $c['id']]);
            if (!$det) {
                return null;
            }
            $dets[] = $det;
        }
        $r = self::forCaptures($previous, $new, $dets[0], $dets[1], $registration);
        if (empty($r['available'])) {
            return null;
        }
        return 'Oggetti (rilevamento automatico, da verificare): ' . $r['summary'] . '.';
    }

    /** Riassunto per didascalie e report: "aerei: 3 comparsi, 2 spariti, 5 rimasti". */
    public static function summary(array $result): string
    {
        if (empty($result['available'])) {
            return '';
        }
        $parts = [];
        foreach (self::CLASSES as $class => $_) {
            $c = $result['counts'][$class] ?? null;
            if (!$c) {
                continue;
            }
            $parts[] = (Detection::HISTORY_CLASSES[$class] ?? $class) . ': '
                . $c['appeared'] . ' compars' . ($c['appeared'] === 1 ? 'o' : 'i') . ', '
                . $c['disappeared'] . ' sparit' . ($c['disappeared'] === 1 ? 'o' : 'i') . ', '
                . $c['unchanged'] . ' rimast' . ($c['unchanged'] === 1 ? 'o' : 'i');
        }
        return $parts ? implode('; ', $parts) : 'nessun velivolo, nave o veicolo rilevato nell\'area comune';
    }

    /**
     * Oggetti confrontabili di un rilevamento, nel sistema di A: centro e
     * poligono in frazioni di A, posizione geografica (dal sistema di A, per
     * le distanze in metri) e se cadono anche nell'altra ripresa.
     *
     * @param callable $toA frazioni della ripresa del rilevamento → frazioni di A
     * @param callable $toOther frazioni di A → frazioni dell'altra ripresa
     */
    private static function prepare(array $det, callable $toA, callable $toOther, array $geoA, float $confidence): array
    {
        $out = [];
        foreach ($det['result']['objects'] ?? [] as $o) {
            if (!is_array($o) || !isset(self::CLASSES[$o['class'] ?? '']) || !self::isPoint($o['center'] ?? null)) {
                continue;
            }
            [$cx, $cy] = $toA((float) $o['center'][0], (float) $o['center'][1]);
            [$ox, $oy] = $toOther($cx, $cy);
            $polygon = [];
            foreach (is_array($o['polygon'] ?? null) ? $o['polygon'] : [] as $p) {
                if (self::isPoint($p)) {
                    [$px, $py] = $toA((float) $p[0], (float) $p[1]);
                    $polygon[] = [round($px, 6), round($py, 6)];
                }
            }
            $out[] = [
                'class' => $o['class'],
                'label' => $o['label'] ?? $o['class'],
                'group' => self::CLASSES[$o['class']],
                'confidence' => (float) ($o['confidence'] ?? 0),
                // Sotto la soglia comune, o aggiunto dall'analista: vale come
                // riscontro ma da solo non fa un cambiamento.
                'weak' => !empty($o['added']) || (float) ($o['confidence'] ?? 0) < $confidence,
                'verified' => !empty($o['verified']),
                'type' => $o['type_name'] ?? null,
                'size_m' => $o['size_m'] ?? null,
                'measured' => self::measured($o),
                // Un oggetto tagliato dal bordo della ripresa è misurato a metà: nessun tipo.
                'compatible' => self::atImageBorder($o) && !empty($o['candidates']) ? []
                    : Detection::plausible(is_array($o['candidates'] ?? null) ? $o['candidates'] : []),
                'n' => $o['n'] ?? null,
                'lonlat' => Capture::fracToLonLat($geoA, $cx, $cy),
                'common' => $ox >= -self::EDGE_MARGIN && $ox <= 1 + self::EDGE_MARGIN && $oy >= -self::EDGE_MARGIN && $oy <= 1 + self::EDGE_MARGIN,
                'center' => [round($cx, 6), round($cy, 6)],
                'polygon' => $polygon,
            ];
        }
        return $out;
    }

    /** Il riquadro arriva al bordo della sua ripresa? (in frazioni, prima di riportarlo su A) */
    private static function atImageBorder(array $o): bool
    {
        foreach (is_array($o['polygon'] ?? null) ? $o['polygon'] : [] as $p) {
            if (self::isPoint($p) && (min($p[0], $p[1]) < self::BORDER || max($p[0], $p[1]) > 1 - self::BORDER)) {
                return true;
            }
        }
        return false;
    }

    private static function isPoint($p): bool
    {
        return is_array($p) && count($p) >= 2 && is_numeric($p[0] ?? null) && is_numeric($p[1] ?? null);
    }

    /** Falsi scartati di una ripresa, nel sistema di A: posizione e misure. */
    private static function rejected(array $det, callable $toA, array $geoA): array
    {
        $out = [];
        foreach ($det['rejected'] ?? [] as $r) {
            if (self::isPoint($r['center'] ?? null)) {
                [$x, $y] = $toA((float) $r['center'][0], (float) $r['center'][1]);
                $out[] = ['lonlat' => Capture::fracToLonLat($geoA, $x, $y), 'size_m' => $r['size_m'] ?? null, 'measured' => null, 'type' => null];
            }
        }
        return $out;
    }

    private static function isKnownFalse(array $o, array $rejected, float $mpp, bool $aligned): bool
    {
        foreach ($rejected as $r) {
            // Senza misure non si può dire che sia la stessa cosa.
            if ($o['size_m'] && $r['size_m'] && GisExport::distanceM($o['lonlat'], $r['lonlat']) <= self::radius($o, $r, $mpp, $aligned) && self::sameObject($o, $r, $mpp)) {
                return true;
            }
        }
        return false;
    }

    /** Distanza massima fra i centri dello stesso oggetto nelle due riprese, in metri. */
    private static function radius(array $a, array $b, float $mpp, bool $aligned): float
    {
        $r = self::ALIGNED_ERROR_M + self::POSITION_PIXELS * $mpp
            + self::POSITION_LENGTH_FRACTION * max($a['size_m'][0] ?? 0, $b['size_m'][0] ?? 0);
        return $aligned ? $r : max(self::COORDINATES_ERROR_M, $r);
    }

    /** Misure prese sull'oggetto e non sul riquadro: apertura e lunghezza dalla sagoma, lunghezza e larghezza dello scafo. */
    private static function measured(array $o): ?array
    {
        foreach ([['silhouette', 'span_m', 'length_m'], ['hull', 'length_m', 'beam_m']] as [$k, $m, $n]) {
            if (($o[$k]['quality'] ?? '') === 'ok' && !empty($o[$k][$m]) && !empty($o[$k][$n])) {
                // Prima il lato lungo: la sagoma a volte scambia apertura e
                // lunghezza (sullo stesso C-130: 41 × 30 e 30 × 42).
                $sides = [(float) $o[$k][$m], (float) $o[$k][$n]];
                rsort($sides);
                return $sides;
            }
        }
        return null;
    }

    /**
     * Due oggetti nello stesso posto possono essere lo stesso? Decide il tipo
     * se l'analista lo ha indicato per entrambi, altrimenti le misure: quelle
     * dell'oggetto se ci sono in tutte e due le riprese, se no i lati del
     * riquadro. Il margine cresce quando i pixel sono grandi rispetto
     * all'oggetto. Senza misure basta la posizione.
     */
    private static function sameObject(array $a, array $b, float $mpp): bool
    {
        if ($a['type'] && $b['type']) {
            return TypeClassifier::sameType($a['type'], $b['type']) || TypeClassifier::sameType($b['type'], $a['type']);
        }
        [$sa, $sb, $limits] = $a['measured'] && $b['measured']
            ? [$a['measured'], $b['measured'], [self::MEASURED_LENGTH_RATIO, self::MEASURED_WIDTH_RATIO]]
            : [$a['size_m'], $b['size_m'], [self::BOX_LENGTH_RATIO, self::BOX_WIDTH_RATIO]];
        foreach ($limits as $k => $limit) {
            $x = (float) ($sa[$k] ?? 0);
            $y = (float) ($sb[$k] ?? 0);
            if ($x > 0 && $y > 0 && max($x, $y) / min($x, $y) > $limit + 2 * $mpp / min($x, $y)) {
                return false;
            }
        }
        return true;
    }

    /** @return float[] punto trasformato da un'omografia 3×3 */
    private static function apply3(array $m, float $x, float $y): array
    {
        $w = $m[2][0] * $x + $m[2][1] * $y + $m[2][2];
        if (abs($w) < 1e-12) {
            return [NAN, NAN];
        }
        return [($m[0][0] * $x + $m[0][1] * $y + $m[0][2]) / $w, ($m[1][0] * $x + $m[1][1] * $y + $m[1][2]) / $w];
    }

    /** Inversa di una matrice 3×3, null se non valida o singolare. */
    private static function invert3(array $m): ?array
    {
        for ($i = 0; $i < 3; $i++) {
            for ($j = 0; $j < 3; $j++) {
                if (!isset($m[$i][$j]) || !is_numeric($m[$i][$j])) {
                    return null;
                }
            }
        }
        [[$a, $b, $c], [$d, $e, $f], [$g, $h, $i]] = $m;
        $det = $a * ($e * $i - $f * $h) - $b * ($d * $i - $f * $g) + $c * ($d * $h - $e * $g);
        if (abs($det) < 1e-12) {
            return null;
        }
        return [
            [($e * $i - $f * $h) / $det, ($c * $h - $b * $i) / $det, ($b * $f - $c * $e) / $det],
            [($f * $g - $d * $i) / $det, ($a * $i - $c * $g) / $det, ($c * $d - $a * $f) / $det],
            [($d * $h - $e * $g) / $det, ($b * $g - $a * $h) / $det, ($a * $e - $b * $d) / $det],
        ];
    }

    private static function entry(string $status, ?array $a, ?array $b, ?float $distance): array
    {
        $main = $b ?? $a;
        return [
            'status' => $status,
            'class' => $main['class'],
            'label' => $main['label'],
            // Posizione nel sistema di A: nella ripresa B per ciò che c'è
            // in B, nella A per ciò che è sparito.
            'center' => $main['center'],
            // Il contorno solo per ciò che è cambiato: i rimasti (centinaia di
            // veicoli in un parcheggio) appesantirebbero ogni pagina dello
            // studio, che incorpora tutti i confronti; per loro basta il centro.
            'polygon' => $status === 'unchanged' ? [] : $main['polygon'],
            'size_m' => $main['size_m'],
            // Tipo confermato dall'analista.
            'type' => $main['type'],
            'verified' => $main['verified'],
            // Tipi che le misure non distinguono fra loro: [] se sono troppi, null se non ce ne sono.
            'compatible' => $main['compatible'],
            'confidence' => $main['confidence'],
            'a_n' => $a['n'] ?? null,
            'b_n' => $b['n'] ?? null,
            'distance_m' => $distance,
            // Solo per il filtro sulla zona (vedi compare): poi si toglie.
            '_other' => $b ? ($a['center'] ?? null) : null,
        ];
    }

    /** Tipo di un oggetto del confronto, come lo scrive il report: confermato, compatibili per misure o non determinabile. */
    public static function typeText(array $o): string
    {
        if (!empty($o['type'])) {
            return $o['type'] . ' (confermato)';
        }
        if (!isset($o['compatible'])) {
            return '—';
        }
        return implode(', ', array_map(fn($c) => $c['name'] . ' ' . round($c['compatibility'] * 100) . '%', $o['compatible']))
            ?: 'non determinabile dalle misure';
    }
}
