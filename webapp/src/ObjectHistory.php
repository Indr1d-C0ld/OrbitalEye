<?php

/**
 * Oggetti nel tempo: ogni velivolo, nave o mezzo seguito di ripresa in ripresa.
 * Il confronto fra due date dice "3 comparsi, 2 spariti"; qui si vede che quel
 * posto è occupato da otto riprese su dieci, o che un velivolo grande è passato
 * una volta sola.
 *
 * Ogni ripresa si confronta con quelle poco prima (vedi ObjectChange::compare):
 * un oggetto coperto da una nuvola o perso dal rilevatore in una data ritrova
 * il suo filo in quella dopo. "Lo stesso oggetto" vuol dire stesso posto e
 * misure compatibili: dall'alto, due esemplari uguali che si danno il cambio
 * non si distinguono.
 */
final class ObjectHistory
{
    /** Riprese precedenti con cui confrontare ciascuna; i veicoli sono tanti e si danno il cambio ogni giorno. */
    private const LOOK_BACK = ['aircraft' => 4, 'ships' => 4, 'vehicles' => 1];
    public const MAX_CAPTURES = 60;
    /** Gruppi fra cui scegliere, con le classi del rilevatore. I veicoli sono centinaia: solo se li si chiede. */
    public const GROUPS = [
        'aircraft' => ['Velivoli', ['plane', 'helicopter']],
        'ships' => ['Navi', ['ship']],
        'vehicles' => ['Veicoli', ['large vehicle', 'small vehicle']],
    ];

    /**
     * @param array|null $zone vertici [lon, lat]: solo gli oggetti lì dentro
     * @return array{captures:array, tracks:array, flow:array, skipped:int}
     *   captures: riprese con un rilevamento, in ordine di data;
     *   tracks: class, type, size_m, lonlat, seen (per ripresa: true visto, false non c'era, null non si sa: fuori dalla ripresa, o
     *     fra i casi che il confronto non conta né comparsi né spariti), count, looks, first, last;
     *   flow: per ripresa, quanti c'erano, quanti arrivati, rimasti e andati via dalla precedente.
     */
    public static function forStudy(int $studyId, string $group = 'aircraft', ?array $zone = null): array
    {
        $classes = self::GROUPS[$group][1] ?? throw new InvalidArgumentException('Gruppo di oggetti non valido');
        $detections = Detection::forStudy($studyId);
        $captures = [];
        foreach (Animation::usable($studyId) as $u) {
            $id = (int) $u['capture']['id'];
            if (!$u['date'] || !isset($detections[$id])) {
                continue;
            }
            $det = VerifiedObjects::forCapture($u['capture'], $detections[$id]);
            $objects = [];
            foreach ($det['result']['objects'] ?? [] as $o) {
                if (is_array($o) && in_array($o['class'] ?? '', $classes, true) && is_numeric($o['center'][0] ?? null) && is_numeric($o['center'][1] ?? null)) {
                    $o['n'] = count($objects); // il numero serve qui da indice: gli aggiunti a mano non ne hanno
                    $objects[] = $o;
                }
            }
            $det['result']['objects'] = $objects;
            $captures[] = $u + ['det' => $det, 'id' => $id];
        }
        $skipped = max(0, count($captures) - self::MAX_CAPTURES);
        $captures = array_slice($captures, -self::MAX_CAPTURES);
        $registrations = self::registrations($studyId);

        $tracks = [];
        $trackOf = []; // [ripresa][oggetto] => filo
        $sure = [];    // [ripresa][altra ripresa][oggetto] => nell'altra non c'era, secondo il confronto
        foreach ($captures as $k => $now) {
            $trackOf[$k] = [];
            $taken = [];
            for ($j = $k - 1; $j >= max(0, $k - self::LOOK_BACK[$group]); $j--) {
                [$reg, $swap] = $registrations[$captures[$j]['id'] . '-' . $now['id']] ?? [null, false];
                [$a, $b] = $swap ? [$now, $captures[$j]] : [$captures[$j], $now];
                $r = ObjectChange::compare($a['capture'], $b['capture'], $a['det'], $b['det'], $reg['b_to_a'] ?? null, $reg ? ObjectChange::imagesAligned($reg) : true);
                $sure[$j][$k] = $sure[$k][$j] = [];
                foreach ($r['objects'] ?? [] as $o) {
                    if ($o['status'] !== 'unchanged') {
                        $inA = $o['status'] === 'disappeared';
                        [$here, $there] = $inA !== $swap ? [$j, $k] : [$k, $j];
                        $sure[$here][$there][$inA ? $o['a_n'] : $o['b_n']] = true;
                        continue;
                    }
                    [$old, $new] = $swap ? [$o['b_n'], $o['a_n']] : [$o['a_n'], $o['b_n']];
                    $t = $trackOf[$j][$old] ?? null;
                    if ($t !== null && !isset($trackOf[$k][$new]) && !isset($taken[$t])) {
                        $trackOf[$k][$new] = $t;
                        $taken[$t] = true;
                    }
                }
            }
            foreach ($now['det']['result']['objects'] as $n => $o) {
                $t = $trackOf[$k][$n] ?? null;
                if ($t === null) {
                    $t = $trackOf[$k][$n] = count($tracks);
                    $tracks[] = ['class' => $o['class'], 'type' => null, 'size_m' => null, 'seen' => []];
                }
                $track = &$tracks[$t];
                $track['seen'][$k] = true;
                $track['lonlat'] = Capture::fracToLonLat($now['geo'], (float) $o['center'][0], (float) $o['center'][1]);
                $track['type'] = $o['type_name'] ?? $track['type'];
                $track['size_m'] = $o['size_m'] ?? $track['size_m'];
                unset($track);
            }
        }

        $objectOf = array_map('array_flip', $trackOf); // [ripresa][filo] => oggetto
        foreach ($tracks as $t => &$track) {
            $sightings = array_keys($track['seen']);
            for ($k = 0; $k < count($captures); $k++) {
                if (!isset($track['seen'][$k])) {
                    [$x, $y] = Capture::lonLatToFrac($captures[$k]['geo'], ...$track['lonlat']);
                    $track['seen'][$k] = $x >= 0 && $x <= 1 && $y >= 0 && $y <= 1 && self::wasAbsent($k, $sightings, $sure, $objectOf, $t) ? false : null;
                }
            }
            ksort($track['seen']);
            $present = array_keys($track['seen'], true, true);
            $track['count'] = count($present);
            $track['looks'] = count(array_filter($track['seen'], fn($s) => $s !== null));
            $track['first'] = $captures[min($present)]['date'];
            $track['last'] = $captures[max($present)]['date'];
        }
        unset($track);
        if ($zone) {
            $tracks = array_values(array_filter($tracks, fn($t) => StudyZone::contains($zone, ...$t['lonlat'])));
        }

        $flow = [];
        foreach ($captures as $k => $c) {
            $here = array_filter($tracks, fn($t) => $t['seen'][$k] === true);
            // Chi in una delle due date non si sa se c'era non è arrivato né andato via.
            $flow[$k] = ['present' => count($here), 'arrived' => null, 'stayed' => null, 'left' => null];
            if ($k > 0) {
                $flow[$k]['arrived'] = count(array_filter($here, fn($t) => $t['seen'][$k - 1] === false));
                $flow[$k]['stayed'] = count(array_filter($here, fn($t) => $t['seen'][$k - 1] === true));
                $flow[$k]['left'] = count(array_filter($tracks, fn($t) => $t['seen'][$k - 1] === true && $t['seen'][$k] === false));
            }
        }
        usort($tracks, fn($a, $b) => [$b['count'], $b['last'], $b['size_m'][0] ?? 0] <=> [$a['count'], $a['last'], $a['size_m'][0] ?? 0]);
        return [
            'captures' => array_map(fn($c) => ['id' => $c['id'], 'label' => $c['label'], 'date' => $c['date'], 'verified' => !empty($c['det']['verification']['complete'])], $captures),
            'tracks' => $tracks, 'flow' => $flow, 'skipped' => $skipped,
        ];
    }

    /**
     * L'oggetto in quella ripresa non c'era davvero? Lo dicono i confronti con
     * gli avvistamenti più vicini, prima e dopo. Se nessuno dei due lo conta fra
     * i comparsi o gli spariti (soglie diverse, falsi già scartati, verifiche a
     * metà: vedi ObjectChange::compare) non si sa.
     */
    private static function wasAbsent(int $k, array $sightings, array $sure, array $objectOf, int $t): bool
    {
        $before = array_filter($sightings, fn($j) => $j < $k);
        $after = array_filter($sightings, fn($j) => $j > $k);
        $compared = false;
        foreach (array_filter([$before ? max($before) : null, $after ? min($after) : null], fn($j) => $j !== null) as $j) {
            if (isset($sure[$j][$k])) {
                $compared = true;
                if (isset($sure[$j][$k][$objectOf[$j][$t]])) {
                    return true;
                }
            }
        }
        return !$compared; // troppo lontane per averle confrontate: vale il rilevamento
    }

    /**
     * Allineamenti dei confronti già fatti: più precisi delle sole coordinate.
     * @return array<string, array{0:array, 1:bool}> "prima-dopo" => registrazione, e se nel confronto l'ordine era inverso
     */
    private static function registrations(int $studyId): array
    {
        $out = [];
        foreach (array_reverse(Comparison::forStudy($studyId)) as $c) {
            $reg = json_decode($c['registration_json'] ?? '', true);
            if (!empty($reg['b_to_a'])) {
                $out[$c['capture_a_id'] . '-' . $c['capture_b_id']] = [$reg, false];
                $out[$c['capture_b_id'] . '-' . $c['capture_a_id']] ??= [$reg, true];
            }
        }
        return $out;
    }

    public static function csv(array $h): string
    {
        $size = fn(array $t, int $k) => isset($t['size_m'][$k]) ? (float) round($t['size_m'][$k], 1) : '';
        return Csv::make(array_merge(['classe', 'tipo', 'lunghezza_m', 'larghezza_m', 'lat', 'lon', 'visto', 'riprese_utili', 'prima_data', 'ultima_data'], array_map(fn($c) => $c['date'] . ' ' . $c['label'], $h['captures'])),
            array_map(fn($t) => array_merge([$t['class'], $t['type'], $size($t, 0), $size($t, 1), (float) $t['lonlat'][1], (float) $t['lonlat'][0], $t['count'], $t['looks'], $t['first'], $t['last']],
                array_map(fn($s) => $s === null ? 'non si sa' : ($s ? 'sì' : 'no'), $t['seen'])), $h['tracks']));
    }
}
