<?php

/**
 * Confronta ogni richiesta che il webapp manda al servizio di analisi con
 * python-service/contract.json, scritto dal servizio stesso (vedi
 * python-service/app/contract.py). Nei test il servizio è finto e risponderebbe
 * a qualunque cosa: un campo scritto male, o cambiato da una parte sola, si
 * vedrebbe solo in esercizio. Qui, a ogni test.
 */
final class EngineContract
{
    /** @var string[] differenze trovate nel test in corso */
    public static array $found = [];
    /** @var array<string,true> "File.php /operazione" chiamate finora */
    private static array $sent = [];
    private static ?array $contract = null;

    /** Va in PythonServiceClient::$onRequest. */
    public static function check(string $path, array $payload): void
    {
        foreach (debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS) as $frame) {
            self::$sent[basename($frame['file'] ?? '') . " $path"] = true;
        }
        $contract = self::contract();
        if (!array_key_exists($path, $contract['requests'])) {
            self::$found[] = "$path: il servizio non ha questa operazione";
            return;
        }
        // null: l'operazione non legge il corpo.
        if ($schema = $contract['requests'][$path]) {
            // Ciò che viaggia è il JSON: un array PHP vuoto diventa una lista, non un oggetto.
            array_push(self::$found, ...self::differences(json_decode(json_encode($payload)), $schema, $path));
        }
    }

    /**
     * Va in PythonServiceClient::$onAnswer. Una risposta finta che il servizio
     * non darebbe mai prova codice che in esercizio non funziona. Può essere
     * incompleta: ogni prova scrive solo i campi che le servono.
     */
    public static function checkAnswer(string $path, array $answer): void
    {
        if ($schema = self::contract()['answers'][$path] ?? null) {
            array_push(self::$found, ...self::differences(json_decode(json_encode($answer)), $schema, "risposta di $path", true));
        }
    }

    public static function contract(): array
    {
        return self::$contract ??= json_decode(file_get_contents(__DIR__ . '/../../python-service/contract.json'), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * Richieste scritte nel codice che nessun test ha mandato: di quelle non si
     * sa nulla. Per file: due file che chiamano la stessa operazione costruiscono
     * ciascuno il proprio corpo.
     */
    public static function neverSent(): array
    {
        $named = [];
        foreach (['src', 'cli', 'public', 'public/api'] as $dir) {
            foreach (glob(__DIR__ . "/../$dir/*.php") as $file) {
                preg_match_all('~[\'"](/(?:analysis|fetch|geo|monitor|sources)/[a-z0-9_/]+)[\'"]~', file_get_contents($file), $m);
                foreach ($m[1] as $path) {
                    $named[basename($file) . " $path"] = true;
                }
            }
        }
        return array_keys(array_diff_key($named, self::$sent));
    }

    /**
     * Le parti di JSON Schema che il servizio usa per richieste e risposte.
     * @param bool $partial i campi che mancano vanno bene
     * @return string[] vuoto se il valore va bene
     */
    public static function differences(mixed $v, array $s, string $at, bool $partial = false): array
    {
        if (isset($s['anyOf'])) {
            $tried = array_map(fn($one) => self::differences($v, $one, $at, $partial), $s['anyOf']);
            return in_array([], $tried, true) ? [] : $tried[0];
        }
        if ($partial && $v === [] && ($s['type'] ?? '') === 'object') {
            return [];  // in PHP un oggetto vuoto è una lista vuota
        }
        $type = match (true) {
            $v === null => 'null',
            is_bool($v) => 'boolean',
            is_string($v) => 'string',
            is_array($v) => 'array',
            is_object($v) => 'object',
            default => 'number',
        };
        $wanted = $s['type'] ?? $type;
        // Come il servizio: un intero può arrivare come 3.0, non come 3.5.
        if ($type !== ($wanted === 'integer' ? 'number' : $wanted) || ($wanted === 'integer' && floor($v) != $v)) {
            return ["$at: atteso $wanted, trovato " . json_encode($v)];
        }
        $out = [];
        if (isset($s['enum']) && !in_array($v, $s['enum'], true)) {
            $out[] = "$at: " . json_encode($v) . ' non è fra ' . implode(', ', $s['enum']);
        }
        if ($type === 'number') {
            foreach (['minimum' => fn($a, $b) => $a >= $b, 'maximum' => fn($a, $b) => $a <= $b,
                'exclusiveMinimum' => fn($a, $b) => $a > $b, 'exclusiveMaximum' => fn($a, $b) => $a < $b] as $rule => $ok) {
                if (isset($s[$rule]) && !$ok($v, $s[$rule])) {
                    $out[] = "$at: $v non rispetta $rule {$s[$rule]}";
                }
            }
        } elseif ($type === 'string') {
            if (isset($s['maxLength']) && mb_strlen($v) > $s['maxLength']) {
                $out[] = "$at: più di {$s['maxLength']} caratteri";
            }
            if (isset($s['pattern']) && !preg_match('~' . str_replace('~', '\~', $s['pattern']) . '~u', $v)) {
                $out[] = "$at: " . json_encode($v) . " non segue {$s['pattern']}";
            }
        } elseif ($type === 'array') {
            if (count($v) < ($s['minItems'] ?? 0) || count($v) > ($s['maxItems'] ?? PHP_INT_MAX)) {
                $out[] = "$at: " . count($v) . ' elementi, ne servono da ' . ($s['minItems'] ?? 0) . ' a ' . ($s['maxItems'] ?? '∞');
            }
            foreach ($v as $i => $item) {
                if ($one = $s['prefixItems'][$i] ?? $s['items'] ?? null) {
                    array_push($out, ...self::differences($item, $one, "{$at}[$i]", $partial));
                }
            }
        } elseif ($type === 'object') {
            foreach ($partial ? [] : array_diff($s['required'] ?? [], array_keys(get_object_vars($v))) as $missing) {
                $out[] = "$at.$missing: manca";
            }
            foreach ($v as $name => $item) {
                $one = $s['properties'][$name] ?? $s['additionalProperties'] ?? true;
                if ($one === false) {
                    $out[] = "$at.$name: il servizio non ha questo campo";
                } elseif (is_array($one)) {
                    array_push($out, ...self::differences($item, $one, "$at.$name", $partial));
                }
            }
            if (isset($v->filter, $v->params, $s['properties']['filter'])) {
                foreach (array_diff(array_keys((array) $v->params), self::contract()['filters'][$v->filter] ?? []) as $name) {
                    $out[] = "$at.params.$name: il filtro {$v->filter} non ha questo parametro";
                }
            }
        }
        return $out;
    }
}
