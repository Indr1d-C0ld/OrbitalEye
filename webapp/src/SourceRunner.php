<?php

/** Il giro delle fonti sorvegliate (SourceWatch): le legge, riprova più di rado se non rispondono, avvisa. */
final class SourceRunner
{
    /**
     * Un giro: legge ciò che è scaduto. Un errore non ferma le altre fonti. Uno
     * solo per volta: lo chiamano due righe del cron, che ogni tanto coincidono.
     */
    public static function runDue(callable $log): void
    {
        $lock = fopen(Config::storageRoot() . '/sources.lock', 'c');
        if (!$lock) {
            $log('Fonti incrociate: non si può scrivere in ' . Config::storageRoot() . ', nessuna lettura.');
            return;
        }
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return;
        }
        // Anche a registro spento: le righe vecchie si tolgono lo stesso.
        AircraftLog::purge();
        foreach (SourceWatch::due() as $w) {
            [$name, $hours] = SourceWatch::KINDS[$w['kind']];
            $title = "$name, studio #{$w['study_id']}";
            try {
                [$text, $warning] = $w['kind'] === 'aircraft' ? [AircraftLog::sample($w), null] : Hotspots::watch($w);
                SourceWatch::update($w, $hours, 0, null, $warning);
                if ($warning !== null) {
                    $log("$title: lettura parziale: $warning");
                }
                if ($w['fail_count'] >= Alert::AFTER_FAILURES) {
                    Alert::create($w['study_id'], null, null, "$name: lettura di nuovo riuscita, dopo {$w['fail_count']} tentativi falliti.");
                }
                if ($text !== '') {
                    $log("$title: $text");
                }
            } catch (Throwable $e) {
                if (!SourceWatch::find($w['study_id'], $w['kind'])) {
                    continue; // fermata, o studio eliminato, durante la lettura
                }
                $error = AppSettings::redact($e->getMessage());
                $failures = $w['fail_count'] + 1;
                // Sempre più di rado, fino a una volta al giorno.
                SourceWatch::update($w, min(24, $hours * 2 ** min(7, $failures)), $failures, $error);
                $log("$title: ERRORE: $error");
                if ($failures === Alert::AFTER_FAILURES) {
                    Alert::create($w['study_id'], null, null, "$name: lettura non riuscita per $failures volte di fila: $error");
                }
            }
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
