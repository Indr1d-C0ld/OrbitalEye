<?php

/** Filtri di miglioramento nella forma che il servizio di analisi accetta (vedi contract.json, "filters"). */
final class EnhancementSteps
{
    /**
     * Filtri dalle spunte del modulo di confronto, nell'ordine in cui si applicano.
     * I parametri vuoti sono un oggetto: [] diventerebbe una lista, che il
     * servizio rifiuta.
     */
    public static function fromOptions(array $opts): array
    {
        $steps = [];
        if (!empty($opts['white_balance'])) {
            $steps[] = ['filter' => 'white_balance', 'params' => new stdClass()];
        }
        if (!empty($opts['denoise'])) {
            $steps[] = ['filter' => 'denoise', 'params' => [
                'method' => $opts['denoise_method'] ?? 'gaussian',
                'strength' => (int) ($opts['denoise_strength'] ?? 3),
            ]];
        }
        if (!empty($opts['clahe'])) {
            $steps[] = ['filter' => 'clahe', 'params' => [
                'clip_limit' => (float) ($opts['clahe_clip'] ?? 2.0),
                'tile_grid_size' => (int) ($opts['clahe_grid'] ?? 8),
            ]];
        }
        if (!empty($opts['hist_eq'])) {
            $steps[] = ['filter' => 'histogram_equalization', 'params' => new stdClass()];
        }
        if (!empty($opts['gamma_enabled'])) {
            $steps[] = ['filter' => 'gamma', 'params' => ['gamma' => (float) ($opts['gamma'] ?? 1.0)]];
        }
        if (!empty($opts['sharpen'])) {
            $steps[] = ['filter' => 'sharpen', 'params' => ['amount' => (float) ($opts['sharpen_amount'] ?? 1.0)]];
        }
        if (!empty($opts['desaturate'])) {
            $steps[] = ['filter' => 'desaturate', 'params' => ['amount' => (float) ($opts['desaturate_amount'] ?? 1.0)]];
        }
        return $steps;
    }

    /**
     * Filtri arrivati già in elenco dalla pagina.
     * @throws InvalidArgumentException
     */
    public static function fromList(mixed $raw): array
    {
        $steps = [];
        foreach (is_array($raw) ? $raw : [] as $s) {
            if (!is_array($s) || !is_string($s['filter'] ?? null)) {
                throw new InvalidArgumentException('Filtro non valido');
            }
            $params = $s['params'] ?? [];
            $steps[] = ['filter' => $s['filter'], 'params' => is_array($params) && $params ? $params : new stdClass()];
        }
        if (!$steps) {
            throw new InvalidArgumentException('Nessun filtro specificato');
        }
        return $steps;
    }
}
