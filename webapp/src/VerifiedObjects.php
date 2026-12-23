<?php

/**
 * Gli oggetti di una ripresa come li conosce l'analista: il rilevamento
 * automatico (Detection) corretto con le sue verifiche (DetectionReview).
 *
 * È l'unico punto in cui le verifiche entrano nei conteggi: storico
 * dell'area, zone, confronto per oggetti, alert e riquadro dei dati della
 * scheda pubblicata partono tutti da qui. Prima contavano il rilevamento
 * grezzo, e un falso scartato dall'analista continuava a comparire ovunque.
 *
 * - scartato: tolto (resta in 'rejected', con la posizione);
 * - confermato: classe e tipo indicati dall'analista;
 * - confermato ma non trovato dal rilevatore (aggiunto a mano, o non più
 *   trovato da un'esecuzione successiva): aggiunto;
 * - non giudicato: resta, da verificare; sulle riprese con la "verifica
 *   completa" invece è un falso, perché lì ogni oggetto vero è confermato.
 */
final class VerifiedObjects
{
    /**
     * Rilevamento con gli oggetti corretti. In più, rispetto a quello grezzo:
     * per oggetto 'verified', 'added' (non trovato dal rilevatore) e
     * 'type_name'; 'rejected' (posizioni scartate); 'counts' rifatti;
     * 'verification' (vedi sotto).
     *
     * @param array|null $groundM lati della ripresa in metri [larghezza, altezza], per le misure degli oggetti aggiunti
     */
    public static function apply(array $det, array $reviews, bool $complete, ?array $groundM = null): array
    {
        $objects = array_values(array_filter($det['result']['objects'] ?? [], 'is_array'));
        $matched = DetectionReview::match($objects, $reviews);
        $out = $rejected = [];
        $info = ['confirmed' => 0, 'rejected' => 0, 'added' => 0, 'pending' => 0, 'complete' => $complete];
        foreach ($objects as $i => $o) {
            $r = isset($matched[$i]) ? $reviews[$matched[$i]] : null;
            if (!$r && !$complete) {
                $info['pending']++;
                $out[] = $o + ['verified' => false, 'added' => false, 'type_name' => null];
                continue;
            }
            if (!$r || $r['verdict'] === 'rejected') {
                $info['rejected']++;
                $rejected[] = ['center' => $o['center'] ?? null, 'size_m' => $o['size_m'] ?? null];
                continue;
            }
            $info['confirmed']++;
            $out[] = array_merge($o, self::identity($r), ['verified' => true, 'added' => false]);
        }
        $used = array_flip($matched);
        foreach ($reviews as $j => $r) {
            if (isset($used[$j])) {
                continue;
            }
            $o = ['center' => [(float) $r['center_x'], (float) $r['center_y']], 'polygon' => $r['polygon'] ?? [],
                // Il riquadro disegnato a mano è dritto, non orientato come
                // l'oggetto: le sue misure non dicono quelle dell'oggetto.
                'size_m' => ($r['source'] ?? '') === 'manual' ? null : self::polygonSize($r['polygon'] ?? [], $groundM)];
            if ($r['verdict'] === 'rejected') {
                $rejected[] = ['center' => $o['center'], 'size_m' => $o['size_m']];
                continue;
            }
            $info['added']++;
            $out[] = $o + self::identity($r) + ['n' => null, 'confidence' => 1.0, 'verified' => true, 'added' => true];
        }

        $counts = [];
        foreach ($out as $o) {
            $counts[$o['class'] ?? ''] = ($counts[$o['class'] ?? ''] ?? 0) + 1;
        }
        $det['result']['objects'] = $out;
        $det['counts'] = $counts;
        $det['rejected'] = $rejected;
        $det['verification'] = $info;
        return $det;
    }

    /** Ultimo rilevamento della ripresa, corretto con le verifiche; null se non ce n'è uno. */
    public static function forCapture(array $capture, ?array $det = null): ?array
    {
        $id = (int) $capture['id'];
        $det ??= Detection::forCapture($id);
        if (!$det) {
            return null;
        }
        $mpp = Detection::resolveMpp($capture);
        return self::apply($det, DetectionReview::forCapture($id), DetectionReview::isComplete($id),
            $mpp ? [$mpp['mpp_x'] * (int) $capture['width'], $mpp['mpp_y'] * (int) $capture['height']] : null);
    }

    /** Tipi confermati nelle verifiche: tipo => quanti. */
    public static function types(array $reviews): array
    {
        return array_count_values(array_filter(array_map(
            fn($r) => $r['verdict'] === 'confirmed' ? ($r['type_name'] ?? null) : null, $reviews), fn($t) => is_string($t) && $t !== ''));
    }

    /**
     * Stato della verifica in parole, per tabelle ed elenchi: null se
     * nessun oggetto è stato giudicato.
     */
    public static function statusText(array $verification): ?string
    {
        if ($verification['complete']) {
            return 'verificati';
        }
        $done = $verification['confirmed'] + $verification['rejected'] + $verification['added'];
        if (!$done) {
            return null;
        }
        return $verification['pending'] ? 'verificati in parte, ' . $verification['pending'] . ' da verificare' : 'rilevamenti verificati';
    }

    /** Classe e tipo indicati dall'analista. */
    private static function identity(array $review): array
    {
        $class = (string) $review['class'];
        return ['class' => $class, 'label' => DetectionReview::CLASSES[$class] ?? $class, 'type_name' => $review['type_name'] ?? null];
    }

    /** Lati (metri, il maggiore prima) di un riquadro orientato in frazioni della ripresa. */
    private static function polygonSize(array $polygon, ?array $groundM): ?array
    {
        if (count($polygon) !== 4 || !$groundM) {
            return null;
        }
        $side = fn($p, $q) => hypot(($q[0] - $p[0]) * $groundM[0], ($q[1] - $p[1]) * $groundM[1]);
        $a = $side($polygon[0], $polygon[1]);
        $b = $side($polygon[1], $polygon[2]);
        return [round(max($a, $b), 1), round(min($a, $b), 1)];
    }
}
