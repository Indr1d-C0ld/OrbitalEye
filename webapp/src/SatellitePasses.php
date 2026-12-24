<?php

/**
 * Passaggi dei satelliti da osservazione su un'area (calcolo in
 * python-service/app/core/orbits.py, dalle orbite pubbliche di CelesTrak): quando
 * arriverà la prossima ripresa gratuita e quando i commerciali potrebbero
 * guardare lì. L'area non esce mai dal server: si scaricano solo le orbite.
 */
final class SatellitePasses
{
    public const GROUPS = [
        'free' => 'Dati gratuiti (Sentinel-1, Sentinel-2, Landsat)',
        'optical' => 'Commerciali ottici',
        'radar' => 'Commerciali radar',
    ];
    public const CERTAINTY = [
        'planned' => ['ripresa prevista', 'Sentinel-2 e Landsat riprendono tutto ciò che sorvolano sulla terraferma'],
        'edge' => ['al bordo', 'L\'area è al margine della striscia: potrebbe restarne fuori'],
        'likely' => ['probabile', 'Sentinel-1 riprende quasi sempre, ma non tutti i passaggi sono programmati'],
        'possible' => ['possibile', 'Il satellite può puntare l\'area, ma riprende solo se qualcuno l\'ha chiesto'],
    ];
    public const MAX_DAYS = 10;

    /** @param array{area?:string, days?:mixed, start_day?:mixed, groups?:mixed} $p */
    public static function compute(array $study, array $p): array
    {
        [$name, $bbox] = StudyArea::pick($study, (string) ($p['area'] ?? 'study'));
        $groups = array_values(array_intersect(array_keys(self::GROUPS), (array) ($p['groups'] ?? ['free'])));
        if (!$groups) {
            throw new InvalidArgumentException('Scegli almeno un gruppo di satelliti.');
        }
        $r = (new PythonServiceClient())->post('/sources/passes', [
            'lon' => ($bbox[0] + $bbox[2]) / 2, 'lat' => max(-85, min(85, ($bbox[1] + $bbox[3]) / 2)),
            'start_day' => max(-7, min(7, (float) ($p['start_day'] ?? 0))), 'days' => max(1, min(self::MAX_DAYS, (float) ($p['days'] ?? 7))), 'groups' => $groups,
        ], 180);
        return $r + ['area_name' => $name];
    }

    /**
     * Passaggi a dati gratuiti come calendario (RFC 5545), da aprire con
     * l'agenda del telefono o del computer.
     */
    public static function ics(array $study, array $passes): string
    {
        $esc = fn(string $s) => strtr($s, ['\\' => '\\\\', ';' => '\;', ',' => '\,', "\r" => '', "\n" => '\n']);
        $utc = fn(int $t) => gmdate('Ymd\THis\Z', $t);
        $lines = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//OrbitalEye//Passaggi//IT', 'CALSCALE:GREGORIAN', 'X-WR-CALNAME:' . $esc('Passaggi — ' . $study['title'])];
        $seen = [];
        foreach ($passes as $p) {
            $t = strtotime($p['time']);
            // L'orario cambia di qualche secondo con le orbite nuove: nell'identificativo
            // c'è il giorno, così reimportando il calendario l'evento si aggiorna.
            $uid = "{$study['id']}-{$p['norad']}-" . gmdate('Ymd', $t) . ($p['ascending'] ? 'a' : 'd');
            $seen[$uid] = ($seen[$uid] ?? 0) + 1;
            $uid .= $seen[$uid] > 1 ? $seen[$uid] : '';
            array_push($lines, 'BEGIN:VEVENT', "UID:orbitaleye-$uid@orbitaleye.local", 'DTSTAMP:' . $utc(time()),
                'DTSTART:' . $utc($t), 'DTEND:' . $utc($t + 60), 'SUMMARY:' . $esc($p['name'] . ' su ' . $study['title']),
                'DESCRIPTION:' . $esc($p['satellite'] . ', ' . self::CERTAINTY[$p['certainty']][0] . ', immagini da ' . str_replace('.', ',', (string) $p['gsd']) . ' m. Di solito i dati arrivano in archivio entro un giorno.'),
                'TRANSP:TRANSPARENT', 'END:VEVENT');
        }
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", array_map([self::class, 'fold'], $lines)) . "\r\n";
    }

    /** Righe di al più 75 byte, senza spezzare un carattere: lo chiede il formato. */
    private static function fold(string $line): string
    {
        $out = '';
        while (strlen($line) > 73) {
            $part = mb_strcut($line, 0, 73, 'UTF-8');
            $out .= $part . "\r\n ";
            $line = substr($line, strlen($part));
        }
        return $out . $line;
    }
}
