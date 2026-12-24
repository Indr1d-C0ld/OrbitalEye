<?php

/**
 * Anomalie in una serie temporale (vedi AreaSeries): valori fuori da ciò che ci
 * si aspettava in quel momento, confermati dal passaggio successivo.
 *
 * Che cosa ci si aspetta: un valore vicino agli ultimi, o sulla loro tendenza,
 * o a quello della stessa stagione negli anni prima. È anomalo solo ciò che sta
 * fuori da tutti e tre: così la maturazione del grano di giugno, uguale a quella
 * dell'anno prima, non è una notizia, e un bosco che brucia sì.
 *
 * Un solo valore fuori posto è di norma una nuvola sfuggita alla maschera:
 * serve il passaggio dopo, dalla stessa parte. Allo stesso modo, un solo valore
 * rientrato non chiude un'anomalia già confermata. Se il nuovo livello dura, dopo
 * qualche passaggio diventa la nuova normalità.
 */
final class SeriesAnomaly
{
    /**
     * Grandezze delle serie. min: scarto sotto il quale non si segnala nulla;
     * noise: rumore minimo attribuito a una misura (una serie piatta per caso
     * non deve rendere anomalo ogni soffio).
     */
    public const METRICS = [
        'ndvi' => ['sensor' => 's2', 'name' => 'NDVI', 'what' => 'vigore della vegetazione', 'unit' => '', 'min' => 0.10, 'noise' => 0.02,
            'up' => 'vegetazione in aumento', 'down' => 'vegetazione in calo (taglio, raccolto, incendio, sbancamento)'],
        'nbr' => ['sensor' => 's2', 'name' => 'NBR', 'what' => 'terreno bruciato', 'unit' => '', 'min' => 0.12, 'noise' => 0.025,
            'up' => 'ricrescita', 'down' => 'possibile incendio, taglio o suolo messo a nudo'],
        'ndmi' => ['sensor' => 's2', 'name' => 'NDMI', 'what' => 'umidità della vegetazione', 'unit' => '', 'min' => 0.09, 'noise' => 0.02,
            'up' => 'più acqua nella vegetazione o nel suolo', 'down' => 'vegetazione più secca'],
        'water' => ['sensor' => 's2', 'name' => 'Acqua', 'what' => 'parte dell\'area coperta d\'acqua', 'unit' => '%', 'min' => 0.04, 'noise' => 0.008,
            'up' => 'acqua comparsa (allagamento, invaso più pieno)', 'down' => 'acqua ritirata'],
        'vv' => ['sensor' => 's1', 'name' => 'Radar VV', 'what' => 'eco del radar: superfici ed edifici', 'unit' => 'dB', 'min' => 1.0, 'noise' => 0.2,
            'up' => 'più strutture, mezzi o superficie più ruvida', 'down' => 'meno strutture, o superficie liscia o allagata'],
        'vh' => ['sensor' => 's1', 'name' => 'Radar VH', 'what' => 'eco del radar: vegetazione e volumi', 'unit' => 'dB', 'min' => 1.0, 'noise' => 0.2,
            'up' => 'più vegetazione o volumi complessi', 'down' => 'vegetazione o volumi in meno'],
    ];

    /** Sensibilità: [volte il rumore, moltiplicatore dello scarto minimo]. */
    public const SENSITIVITY = ['low' => [5.0, 1.5], 'normal' => [4.0, 1.0], 'high' => [3.0, 0.7]];

    private const RECENT_DAYS = 100;
    private const RECENT_MAX = 10;
    private const RECENT_MIN = 4;
    private const SEASON_DAYS = 20;
    private const SEASON_MIN = 3;
    /** Passaggi di fila fuori dall'atteso dopo i quali il nuovo livello è la norma. */
    private const NEW_NORMAL = 6;

    /**
     * @param array<int,array{date:string, value:float}> $points in ordine di data, senza passaggi nuvolosi
     * @return array<int,array{date:string, value:float, low:?float, high:?float, sign:int}>
     *   low e high: valori attesi, null se non ci sono abbastanza passaggi per
     *   dirlo; sign: -1 sotto, 1 sopra, 0 dentro
     */
    public static function evaluate(string $metric, array $points, string $sensitivity = 'normal'): array
    {
        $m = self::METRICS[$metric];
        [$k, $scale] = self::SENSITIVITY[$sensitivity] ?? self::SENSITIVITY['normal'];
        $min = $m['min'] * $scale;

        $base = [];    // punti normali: [giorno, giorno dell'anno, valore]
        $history = []; // punti normali e cambiamenti confermati: la memoria delle stagioni
        $recentFrom = 0;
        $run = [];     // passaggi anomali di fila, dalla stessa parte
        $runSign = 0;
        $back = 0;     // passaggi rientrati di fila, dopo un'anomalia confermata
        $out = [];
        foreach ($points as $p) {
            $time = strtotime($p['date'] . ' UTC');
            $day = intdiv($time, 86400);
            $doy = (int) gmdate('z', $time);
            $value = (float) $p['value'];
            $centers = self::expected($base, $recentFrom, $history, $day, $doy, $m['noise'], $k, $min);
            $sign = 0;
            $low = $high = null;
            if ($centers) {
                [$floor, $ceiling] = ['' => [-1, 1], '%' => [0, 1], 'dB' => [-INF, INF]][$m['unit']];
                $low = max($floor, min(array_map(fn($c) => $c[0] - $c[1], $centers)));
                $high = min($ceiling, max(array_map(fn($c) => $c[0] + $c[1], $centers)));
                $sign = $value < $low ? -1 : ($value > $high ? 1 : 0);
            }
            $out[] = ['date' => $p['date'], 'value' => $value, 'low' => $low, 'high' => $high, 'sign' => $sign];

            $back = $sign === 0 ? $back + 1 : 0;
            if ($sign !== $runSign && !($sign === 0 && $back === 1 && count($run) >= 2)) {
                // Un valore isolato fuori posto (nuvola sfuggita) non entra nella norma.
                $run = [];
                $runSign = $sign;
            }
            if ($sign === 0) {
                $base[] = $history[] = [$day, $doy, $value];
            } else {
                $run[] = [$day, $doy, $value];
                // Dal secondo passaggio il cambiamento è vero: l'anno dopo, nella
                // stessa stagione, non sarà più una sorpresa (raccolti, invasi).
                if (count($run) === 2) {
                    $history[] = $run[0];
                }
                if (count($run) >= 2) {
                    $history[] = [$day, $doy, $value];
                }
                if (count($run) >= self::NEW_NORMAL) {
                    $recentFrom = count($base);
                    $base = array_merge($base, $run);
                    $run = [];
                    $runSign = 0;
                }
            }
        }
        return $out;
    }

    /** Valori attesi: [centro, tolleranza] per tendenza, ultimo livello e stagione. */
    private static function expected(array $base, int $recentFrom, array $history, int $day, int $doy, float $noise, float $k, float $min): array
    {
        $recent = [];
        for ($i = count($base) - 1; $i >= $recentFrom && count($recent) < self::RECENT_MAX; $i--) {
            if ($day - $base[$i][0] > self::RECENT_DAYS) {
                break;
            }
            array_unshift($recent, $base[$i]);
        }
        $centers = [];
        if (count($recent) >= self::RECENT_MIN) {
            $values = array_column($recent, 2);
            $slope = self::slope($recent);
            $offset = self::median(array_map(fn($q) => $q[2] - $slope * $q[0], $recent));
            $residuals = array_map(fn($q) => abs($q[2] - $slope * $q[0] - $offset), $recent);
            $tolerance = max($min, $k * max($noise, 1.4826 * self::median($residuals)));
            // Oltre un mese dall'ultimo passaggio la tendenza non si prolunga più.
            $ahead = min($day, end($recent)[0] + 30);
            $centers[] = [$slope * $ahead + $offset, $tolerance];
            $centers[] = [self::median(array_slice($values, -3)), $tolerance];
        }
        // Ogni anno per conto suo: mescolati, l'anno dell'incendio e quello prima
        // darebbero una media mai esistita e una tolleranza enorme.
        $seasons = [];
        foreach ($history as [$d, $y, $v]) {
            $gap = abs($y - $doy);
            if ($day - $d >= 300 && min($gap, 365 - $gap) <= self::SEASON_DAYS) {
                $seasons[(int) round(($day - $d) / 365.25)][] = $v;
            }
        }
        foreach ($seasons as $values) {
            if (count($values) >= self::SEASON_MIN) {
                $centers[] = [self::median($values), max($min, $k * $noise)];
            }
        }
        // La sola stagione non basta: dopo mesi di vuoto non si sa a che livello si era.
        return count($recent) >= self::RECENT_MIN ? $centers : [];
    }

    /** Pendenza robusta (Theil-Sen): mediana delle pendenze fra tutte le coppie. */
    private static function slope(array $points): float
    {
        $slopes = [];
        $n = count($points);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                if ($points[$j][0] !== $points[$i][0]) {
                    $slopes[] = ($points[$j][2] - $points[$i][2]) / ($points[$j][0] - $points[$i][0]);
                }
            }
        }
        return $slopes ? self::median($slopes) : 0.0;
    }

    private static function median(array $values): float
    {
        sort($values);
        $n = count($values);
        return $n % 2 ? $values[intdiv($n, 2)] : ($values[$n / 2 - 1] + $values[$n / 2]) / 2;
    }

    /**
     * Anomalie confermate: almeno due passaggi di fila fuori dall'atteso, dalla
     * stessa parte.
     *
     * @return array<int,array{metric:string, sign:int, from:string, confirmed:string, to:string, open:bool, value:float, expected:float}>
     *   value ed expected: il punto più lontano dall'atteso e il limite che ha superato
     */
    public static function events(string $metric, array $evaluated): array
    {
        $events = [];
        $n = count($evaluated);
        for ($i = 0; $i < $n; $i++) {
            $sign = $evaluated[$i]['sign'];
            if ($sign === 0) {
                continue;
            }
            $at = fn(int $k) => $evaluated[$k]['sign'] ?? null;
            $j = $i;
            while ($at($j + 1) === $sign || ($j > $i && $at($j + 1) === 0 && $at($j + 2) === $sign)) {
                $j += $at($j + 1) === $sign ? 1 : 2;
            }
            if ($j > $i) {
                $worst = null;
                for ($q = $i; $q <= $j; $q++) {
                    $e = $evaluated[$q];
                    if ($e['sign'] === 0) {
                        continue;
                    }
                    $limit = $sign < 0 ? $e['low'] : $e['high'];
                    if ($worst === null || abs($e['value'] - $limit) > abs($worst[0] - $worst[1])) {
                        $worst = [$e['value'], $limit];
                    }
                }
                $events[] = ['metric' => $metric, 'sign' => $sign, 'from' => $evaluated[$i]['date'], 'confirmed' => $evaluated[$i + 1]['date'],
                    'to' => $evaluated[$j]['date'], 'open' => $j === $n - 1, 'value' => $worst[0], 'expected' => $worst[1]];
            }
            $i = $j;
        }
        return $events;
    }

    /** Valore con la sua unità: "0,31", "12%", "−9,4 dB". */
    public static function format(string $metric, float $value, int $more = 0): string
    {
        $unit = self::METRICS[$metric]['unit'];
        $text = match ($unit) {
            '%' => number_format($value * 100, (abs($value) < 0.1 ? 1 : 0) + $more, ',', '') . '%',
            'dB' => number_format($value, 1 + $more, ',', '') . ' dB',
            default => number_format($value, 2 + $more, ',', ''),
        };
        return str_replace('-', '−', $text);
    }

    /**
     * Una anomalia in una frase, per alert ed elenchi. $wet: nell'area c'è acqua,
     * che muove anche gli indici della vegetazione.
     */
    public static function sentence(array $event, bool $wet = false): string
    {
        $m = self::METRICS[$event['metric']];
        [$value, $limit] = [self::format($event['metric'], $event['value']), self::format($event['metric'], $event['expected'])];
        if ($value === $limit) { // "salita al 4%, attesa al massimo 4%" non dice niente
            [$value, $limit] = [self::format($event['metric'], $event['value'], 1), self::format($event['metric'], $event['expected'], 1)];
        }
        $end = $event['metric'] === 'water' ? 'a' : 'o';
        return $m['name'] . ' ' . ($event['sign'] < 0 ? 'sces' : 'salit') . "$end a $value, attes$end " . ($event['sign'] < 0 ? 'almeno ' : 'al massimo ') . $limit
            . ' (dal ' . format_date_it($event['from']) . ', confermato il ' . format_date_it($event['confirmed']) . '): '
            . $m[$event['sign'] < 0 ? 'down' : 'up'] . ($wet ? '; nell\'area c\'è acqua, può dipendere dal suo livello' : '');
    }
}
