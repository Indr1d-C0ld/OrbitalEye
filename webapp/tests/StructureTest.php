<?php
// Dipendenze fra le classi: i cicli rimasti sono questi, e non devono crescere.

/** Classi di src/ che ciascuna nomina, commenti esclusi: file => [file => true]. */
function class_dependencies(string $dir): array
{
    $code = $home = [];
    foreach (glob("$dir/*.php") as $file) {
        $name = basename($file, '.php');
        $code[$name] = array_values(array_filter(token_get_all(file_get_contents($file)), fn($t) => is_array($t) && !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        foreach ($code[$name] as $i => $t) {
            if ($t[0] === T_CLASS && ($code[$name][$i + 1][0] ?? null) === T_STRING) {
                $home[$code[$name][$i + 1][1]] = $name; // una classe d'errore può stare nel file di un'altra
            }
        }
    }
    $uses = [];
    foreach ($code as $name => $tokens) {
        $uses[$name] = [];
        foreach ($tokens as $t) {
            if ($t[0] === T_STRING && isset($home[$t[1]]) && $home[$t[1]] !== $name) {
                $uses[$name][$home[$t[1]]] = true;
            }
        }
    }
    return $uses;
}

/** Gruppi di classi che dipendono l'una dall'altra, anche passando da altre. */
function class_cycles(array $uses): array
{
    $reach = [];
    foreach ($uses as $from => $_) {
        for ($todo = array_keys($uses[$from]); $todo;) {
            $c = array_pop($todo);
            if (!isset($reach[$from][$c])) {
                $reach[$from][$c] = true;
                array_push($todo, ...array_keys($uses[$c]));
            }
        }
    }
    $cycles = [];
    foreach ($uses as $a => $_) {
        $group = array_filter(array_keys($uses), fn($b) => isset($reach[$a][$b], $reach[$b][$a]));
        sort($group);
        if (count($group) > 1) {
            $cycles[implode(' ', $group)] = true;
        }
    }
    ksort($cycles);
    return array_keys($cycles);
}

test('struttura: fra le classi non nascono altri cicli', function () {
    // Se la prova fallisce, la classe nuova chiama qualcosa che la chiama a sua
    // volta: di solito basta spostare la parte comune in una classe a sé.
    // Se un gruppo si è rimpicciolito, aggiornare l'elenco.
    assert_same([
        'ApiToken Auth KnownBrowser LoginGuard',
        'Capture Custody EsriImageryMetadata EsriWayback ImageryAttribution',
        'Database FirstRun',
        'Detection DetectionReview VisualLibrary',
        'Hotspots ScheduledDownload SourceWatch',
        'IntelReport ReportDocument',
    ], class_cycles(class_dependencies(__DIR__ . '/../src')));
});

test('struttura: Geo, CaptureMeta ed EnhancementSteps non dipendono da nessuna classe', function () {
    $uses = class_dependencies(__DIR__ . '/../src');
    foreach (['Geo', 'CaptureMeta', 'EnhancementSteps'] as $c) {
        assert_same([], array_keys($uses[$c]), $c);
    }
});
