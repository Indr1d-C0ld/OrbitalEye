<?php

/**
 * Quota gratuita di Copernicus usata nel mese (vedi python-service/app/core/quota.py):
 * la conta il servizio di analisi, richiesta per richiesta. Non comprende ciò che
 * lo stesso account consuma altrove.
 */
final class CopernicusQuota
{
    /** @return array{units:float, units_limit:int, requests:int, requests_limit:int, estimated:bool}|null null se il servizio non risponde */
    public static function usage(): ?array
    {
        try {
            return (new PythonServiceClient())->post('/fetch/usage', [], 3);
        } catch (PythonServiceException $e) {
            return null;
        }
    }

    public static function text(array $u): string
    {
        $n = fn($v) => number_format($v, 0, ',', '.');
        return $n(ceil($u['units'])) . ' unità su ' . $n($u['units_limit']) . ' e ' . $n($u['requests']) . ' richieste su ' . $n($u['requests_limit'])
            . ' usate questo mese da OrbitalEye' . ($u['estimated'] ? ' (in parte stimate)' : '');
    }
}
