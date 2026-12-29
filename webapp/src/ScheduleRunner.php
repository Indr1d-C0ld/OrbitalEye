<?php

/**
 * Controllo di una pianificazione (vedi cli/run_scheduled_downloads.php).
 *
 * Per ogni pianificazione dovuta si controlla prima se la fonte ha
 * davvero qualcosa di nuovo, e solo allora si scarica:
 *  - Sentinel-2: un passaggio successivo all'ultimo scaricato, con nuvole
 *    sull'area entro la soglia (vedi ImageryCatalog);
 *  - Sentinel-1: un passaggio successivo della stessa orbita relativa
 *    (stessa geometria di vista, confrontabile);
 *  - Esri: la data delle immagini dell'area (metadati ufficiali) diversa da
 *    quella dell'ultima ripresa, letta uguale in due giri distinti (vedi
 *    ScheduledDownload::confirmChange).
 * Se non c'è nulla di nuovo l'esito è 'no_new' e non si scarica niente.
 * Una ripresa nuova viene confrontata con la precedente (riusando
 * /analysis/compare, la stessa pipeline SSIM+maschera del confronto
 * manuale) per riportare la variazione nell'alert. Solo per Esri senza
 * metadati leggibili resta il vecchio criterio: sotto la soglia di
 * duplicato la ripresa viene scartata.
 */
final class ScheduleRunner
{
    /** @param Closure $logger fn(string $riga): void */
    public function __construct(private Closure $logger)
    {
    }

    private function log(string $message): void
    {
        ($this->logger)(AppSettings::redact($message));
    }

    /** "08/10/2026 10:00 UTC" per una data/ora ISO, "08/10/2026" per una data. */
    private static function it(?string $iso): string
    {
        if (!$iso) {
            return 'data non nota';
        }
        return strlen($iso) > 10 ? ImageryCatalog::label($iso) : date('d/m/Y', strtotime($iso));
    }

    /**
     * Esegue tutte le pianificazioni dovute. Un errore imprevisto in una non
     * ferma le altre: prima un'eccezione interrompeva tutto il giro.
     */
    public function runDue(): void
    {
        $due = ScheduledDownload::due();
        if (!$due) {
            $this->log('Nessuna pianificazione dovuta.');
        }
        foreach ($due as $row) {
            $sched = ScheduledDownload::claim((int) $row['id']);
            if (!$sched) {
                $this->log("Pianificazione #{$row['id']}: già in corso o appena eseguita, la salto.");
                continue;
            }
            try {
                $this->run($sched);
            } catch (Throwable $e) {
                $this->log('  ERRORE imprevisto: ' . $e::class . ': ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine());
                ScheduledDownload::recordRun((int) $sched['id'], 'error', null, 'errore interno: ' . $e->getMessage());
            } finally {
                ScheduledDownload::release((int) $sched['id']);
            }
        }
    }

    /**
     * Prima ripresa di una pianificazione appena creata dalla pagina, che la
     * deve aver creata già in carico a sé (vedi ScheduledDownload::create).
     *
     * @return int la ripresa
     * @throws CaptureFetchException
     */
    public static function baseline(int $id): int
    {
        $sched = ScheduledDownload::find($id);
        $params = (json_decode($sched['params_json'], true) ?: []) + ['study_id' => (int) $sched['study_id'], 'source' => $sched['source']];
        if ($sched['source'] !== 'esri') {
            $params['date_to'] = date('Y-m-d');
            $params['date_from'] = date('Y-m-d', strtotime('-' . $params['date_window_days'] . ' days'));
        }
        try {
            $captureId = CaptureFetcher::fetchAndSave($params)['capture_id'];
            self::keep($id, (int) $sched['study_id'], $captureId, 'Prima ripresa pianificata scaricata.', notify: false);
            return $captureId;
        } catch (CaptureFetchException $e) {
            ScheduledDownload::recordRun($id, 'error', null, $e->getMessage());
            throw $e;
        } finally {
            ScheduledDownload::release($id);
        }
    }

    private function run(array $sched): void
    {
        $id = (int) $sched['id'];
        $studyId = (int) $sched['study_id'];
        $source = $sched['source'];
        $params = json_decode($sched['params_json'], true) ?: [];
        $params['study_id'] = $studyId;
        $params['source'] = $source;

        $failures = (int) ($sched['fail_count'] ?? 0);

        $prevCaptureId = !empty($sched['last_capture_id']) ? (int) $sched['last_capture_id'] : null;
        $prevCapture = $prevCaptureId ? Capture::find($prevCaptureId) : null;
        // La ripresa se c'è ancora, altrimenti ciò che se ne ricorda la pianificazione.
        $prevMeta = ScheduledDownload::seenIn($prevCapture) + (json_decode($sched['last_seen_json'] ?? '', true) ?: []);

        $this->log("Pianificazione #$id (studio #$studyId, fonte $source): controllo...");

        // ---- C'è qualcosa di nuovo? ----
        $newInfo = null;       // descrizione della novità, per l'alert
        $knownPass = null;     // passaggio già letto dal catalogo
        $knownImagery = null;  // data Esri già letta e confermata
        $knownChange = false;  // novità certa (nuovo passaggio / nuova data Esri): la ripresa si tiene
        if ($source === 'sentinelhub' || $source === 'sentinel1') {
            $isS1 = $source === 'sentinel1';
            $prevPass = $prevMeta[$isS1 ? 's1_pass' : 's2_pass'] ?? null;
            // Limite anche per le pianificazioni create prima dei passaggi (la
            // finestra del vecchio mosaico non aveva un massimo, e oltre 400
            // giorni la ricerca verrebbe rifiutata a ogni giro).
            $window = max(1, min(365, (int) ($params['date_window_days'] ?? 30)));
            $from = date('Y-m-d', strtotime("-$window days"));
            // Da dopo l'ultima ripresa: il suo passaggio o, per una ripresa del
            // vecchio mosaico (senza passaggio), la fine del suo intervallo.
            $after = $prevPass['datetime'] ?? (!empty($prevMeta['capture_date']) ? substr($prevMeta['capture_date'], 0, 10) . 'T23:59:59Z' : null);
            if ($after !== null) {
                $from = max($from, substr($after, 0, 10));
            }
            try {
                $bbox = Study::validBbox($params['bbox'] ?? null);
                $found = $isS1 ? ImageryCatalog::sentinel1($bbox, $from, date('Y-m-d')) : ImageryCatalog::sentinel2($bbox, $from, date('Y-m-d'));
            } catch (Throwable $e) {
                $this->log('  ERRORE nella ricerca dei passaggi: ' . $e->getMessage());
                ScheduledDownload::recordRun($id, 'error', null, 'ricerca passaggi: ' . $e->getMessage());
                return;
            }
            $pass = $isS1
                ? ImageryCatalog::bestSentinel1($found['passes'], isset($prevPass['relative_orbit']) ? (int) $prevPass['relative_orbit']
                    : (isset($params['relative_orbit']) ? (int) $params['relative_orbit'] : null), $after)
                : ImageryCatalog::bestSentinel2($found['passes'], max(0, min(100, (int) ($params['max_cloud_coverage'] ?? 20))) / 100, $after);
            if (!$pass) {
                $this->log(sprintf('  Nessun passaggio nuovo utilizzabile (%d trovati dal %s).', count($found['passes']), $from));
                ScheduledDownload::recordRun($id, 'no_new', null);
                return;
            }
            $params['pass_datetime'] = $pass['datetime'];
            $knownPass = $pass;
            $knownChange = true;
            $newInfo = 'Nuovo passaggio ' . ($isS1 ? 'Sentinel-1' : 'Sentinel-2') . ' del ' . self::it($pass['datetime'])
                . (!$isS1 && isset($pass['aoi_cloud']) ? ' (nuvole sull\'area ' . round($pass['aoi_cloud'] * 100) . '%)' : '')
                . ($prevPass ? ', il precedente era del ' . self::it($prevPass['datetime']) : '');
        } elseif ($source === 'esri' && !empty($prevMeta['esri_imagery']['acquisitions']) && !empty($prevMeta['bbox'])) {
            // Stessa area e stessa scala usate al download della ripresa
            // precedente (vedi CaptureFetcher), così il livello di metadati
            // interrogato è lo stesso e il confronto delle date è affidabile.
            try {
                $mpp = Capture::resolveMpp([
                    'meta_json' => json_encode(['bbox' => $prevMeta['bbox']]),
                    'width' => $prevMeta['width'] ?? null, 'height' => $prevMeta['height'] ?? null,
                ]);
                $area = $prevMeta['fetch_aabb'] ?? $prevMeta['bbox'];
                $current = EsriImageryMetadata::query($area, (float) ($mpp['mpp_x'] ?? 0));
                $signature = EsriImageryMetadata::signature($current);
                if ($signature === EsriImageryMetadata::signature($prevMeta['esri_imagery'])) {
                    $this->log('  Immagini Esri invariate (immagine del ' . self::it($current['dominant_date']) . '): nessuno scaricamento.');
                    ScheduledDownload::recordRun($id, 'no_new', null);
                    return;
                }
                if (!ScheduledDownload::confirmChange($sched, $signature)) {
                    $this->log('  Possibile aggiornamento Esri (immagine del ' . self::it($current['dominant_date']) . '): lo confermo al prossimo giro.');
                    ScheduledDownload::recordRun($id, 'pending', null);
                    return;
                }
                $knownChange = true;
                $knownImagery = ['imagery' => $current, 'bbox' => $area, 'mpp' => (float) ($mpp['mpp_x'] ?? 0)];
                $newInfo = 'Esri ha aggiornato le immagini dell\'area: ora immagine del ' . self::it($current['dominant_date'])
                    . ', prima del ' . self::it($prevMeta['esri_imagery']['dominant_date'] ?? null);
            } catch (Throwable $e) {
                // Di solito è un guasto di pochi minuti: si riprova al giro dopo.
                // Se dura si scarica comunque e si confronta per pixel.
                if ($failures + 1 < ScheduledDownload::ALERT_AFTER_FAILURES) {
                    $this->log('  Metadati Esri non leggibili (' . $e->getMessage() . '): riprovo al prossimo giro.');
                    ScheduledDownload::recordRun($id, 'error', null, 'metadati Esri: ' . $e->getMessage());
                    return;
                }
                $this->log('  Metadati Esri non leggibili (' . $e->getMessage() . '): confronto per pixel.');
            }
        }

        // ---- Scaricamento ----
        try {
            $result = CaptureFetcher::fetchAndSave($params, $knownPass, null, $knownImagery);
        } catch (CaptureFetchException $e) {
            $this->log('  ERRORE: ' . $e->getMessage());
            ScheduledDownload::recordRun($id, 'error', null, $e->getMessage());
            return;
        }
        $newCaptureId = $result['capture_id'];

        if (!$prevCapture && !$prevMeta) {
            $this->log('  Prima ripresa della pianificazione: nessun confronto da fare, diventa la base.');
            self::keep($id, $studyId, $newCaptureId, 'Prima ripresa pianificata scaricata.');
            return;
        }
        if (!$prevCapture) {
            // La ripresa precedente non esiste più (es. eliminata a mano
            // dall'utente nel frattempo): non c'è più nulla con cui confrontare,
            // si riparte da questa come nuova base.
            $this->log('  Ripresa precedente non più esistente: questa diventa la nuova base.');
            self::keep($id, $studyId, $newCaptureId, ($newInfo ? $newInfo . '. ' : '') . 'Nuova ripresa pianificata scaricata (la precedente non è più disponibile per il confronto).');
            return;
        }
        // Una novità certa si registra subito, con il suo alert: il confronto e
        // il rilevamento durano minuti, e se il processo si interrompeva a metà
        // la ripresa restava senza alert e il giro dopo la riscaricava.
        // L'avviso su Telegram aspetta che il testo sia completo.
        $alertId = $knownChange ? self::keep($id, $studyId, $newCaptureId, $newInfo . '.', hold: true) : null;
        try {
            $this->compareWithPrevious($sched, $prevCapture, $newCaptureId, $result['relative_path'], $alertId, $newInfo);
        } finally {
            if ($alertId !== null) {
                Alert::release($alertId);
            }
        }
    }

    /**
     * Confronta la ripresa nuova con la precedente. Con $alertId (novità certa,
     * già registrata) ne completa il testo; senza, decide se la ripresa è nuova
     * davvero o un duplicato da scartare.
     */
    private function compareWithPrevious(array $sched, array $prevCapture, int $newCaptureId, string $newPath, ?int $alertId, ?string $newInfo): void
    {
        $id = (int) $sched['id'];
        $studyId = (int) $sched['study_id'];
        // ---- Confronto con la precedente ----
        try {
            // Stessa scelta del confronto dalla pagina: sotto 1,5 m/pixel lo
            // SSIM segna come cambiata quasi tutta l'area fra due immagini
            // diverse, e la percentuale dell'alert non direbbe nulla.
            $prevMpp = Capture::resolveMpp($prevCapture);
            $newCapture = Capture::find($newCaptureId);
            $context = $newCapture ? ComparisonRunner::pairContext($prevCapture, $newCapture) : [];
            $cmp = (new PythonServiceClient())->post('/analysis/compare', $context + [
                'capture_a_path' => $prevCapture['relative_path'],
                'capture_b_path' => $newPath,
                'align' => true,
                'diff_method' => ComparisonRunner::resolveDiffMethod('auto', $prevMpp,
                    max($context['res_a_m'] ?? 0.0, $context['res_b_m'] ?? 0.0) ?: null),
                'mpp_x' => $prevMpp['mpp_x'] ?? null,
                'mpp_y' => $prevMpp['mpp_y'] ?? null,
                'analysis_scale_m' => ComparisonRunner::ROBUST_SCALE_M,
                // Allineamento dalle coordinate, come dalla pagina (vedi
                // ComparisonRunner::geoControlPoints).
                'geo_points' => $newCapture ? (ComparisonRunner::geoControlPoints($prevCapture, $newCapture) ?? []) : [],
            ], ComparisonRunner::TIMEOUT);
            $changedRatio = (float) ($cmp['stats']['changed_ratio'] ?? 1.0);
            $indexLine = IndexChange::alertLine($cmp['stats']['indices'] ?? null);
            // /analysis/compare scrive sempre una cartella results/<id>/ con sei
            // immagini. Qui serve solo il numero changed_ratio: nessuna riga
            // comparisons viene creata, quindi quei file non sarebbero
            // referenziati da nulla e nessuno li eliminerebbe mai — si
            // accumulavano a ogni singola esecuzione del cron.
            Comparison::deleteResultFiles(json_encode($cmp['paths'] ?? []));
        } catch (Throwable $e) {
            // Non sappiamo se sia un duplicato: per prudenza la teniamo (un falso
            // "nuovo" da verificare a mano è preferibile a scartare per errore
            // una ripresa che potrebbe davvero mostrare un cambiamento).
            $this->log('  ERRORE nel confronto con la ripresa precedente: ' . $e->getMessage());
            $failed = 'Confronto automatico con la precedente non riuscito: verificala a mano.';
            if ($alertId !== null) {
                Alert::append($alertId, ' ' . $failed);
                ScheduledDownload::recordRun($id, 'new', $newCaptureId, 'confronto fallito: ' . $e->getMessage());
            } else {
                self::keep($id, $studyId, $newCaptureId, 'Nuova ripresa scaricata. ' . $failed, 'confronto fallito: ' . $e->getMessage());
            }
            return;
        }

        if ($alertId !== null) {
            // Nuovo passaggio o nuova immagine Esri: è un dato nuovo in ogni
            // caso, si tiene anche se la variazione è minima.
            $this->log(sprintf('  %s. Variazione rilevata %.4f%%: tenuta, genero alert.', $newInfo, $changedRatio * 100));
            Alert::append($alertId, sprintf(' Variazione rilevata rispetto alla ripresa precedente: %.2f%%.', $changedRatio * 100)
                // Data nuova, immagine uguale: può essere cambiata solo la scheda della fonte.
                . ($sched['source'] === 'esri' && $changedRatio < (float) $sched['duplicate_threshold'] ? ' L\'immagine però è quasi identica: può essere cambiata solo la data dichiarata da Esri.' : '')
                . ($indexLine ? ' ' . $indexLine : ''));
            $this->addObjects($alertId, $prevCapture, $newCaptureId, $cmp);
            return;
        }

        $threshold = (float) $sched['duplicate_threshold'];
        if ($changedRatio < $threshold) {
            $this->log(sprintf('  Duplicato (variazione %.4f%% < soglia %.4f%%): scarto.', $changedRatio * 100, $threshold * 100));
            Capture::delete($newCaptureId);
            ScheduledDownload::recordRun($id, 'duplicate', (int) $prevCapture['id']);
        } else {
            $this->log(sprintf('  Ripresa diversa (variazione %.4f%% >= soglia %.4f%%): tenuta, genero alert.', $changedRatio * 100, $threshold * 100));
            $alertId = self::keep($id, $studyId, $newCaptureId, sprintf('Nuova ripresa diversa dalla precedente (variazione rilevata: %.2f%%).', $changedRatio * 100));
            $this->addObjects($alertId, $prevCapture, $newCaptureId, $cmp);
        }
    }

    /**
     * Tiene la ripresa come nuova base e genera l'alert, insieme: con la base
     * già aggiornata e l'alert non ancora scritto, un riavvio del server in
     * quel momento faceva perdere la novità per sempre.
     */
    private static function keep(int $id, int $studyId, int $captureId, string $message, ?string $error = null, bool $notify = true, bool $hold = false): int
    {
        $db = Database::get();
        $db->exec('BEGIN IMMEDIATE');
        try {
            ScheduledDownload::recordRun($id, 'new', $captureId, $error);
            $alertId = Alert::create($studyId, $captureId, $id, $message, $notify, $hold);
            $db->exec('COMMIT');
            return $alertId;
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->exec('ROLLBACK');
            }
            throw $e;
        }
    }

    /**
     * Aggiunge all'alert gli oggetti comparsi e spariti (vedi ObjectChange).
     * Dopo averlo registrato: il rilevamento può durare minuti o non riuscire.
     */
    private function addObjects(int $alertId, array $prevCapture, int $newCaptureId, array $cmp): void
    {
        try {
            $new = Capture::find($newCaptureId);
            $line = $new ? ObjectChange::alertLine($prevCapture, $new, $cmp['registration'] ?? []) : null;
            if ($line) {
                $this->log('  ' . $line);
                Alert::append($alertId, ' ' . $line);
            }
        } catch (Throwable $e) {
            $this->log('  Confronto per oggetti non riuscito: ' . $e->getMessage());
        }
    }
}
