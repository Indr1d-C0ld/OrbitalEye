<?php
/**
 * Entrypoint da cron per gli scaricamenti automatici pianificati (vedi
 * schema.sql: scheduled_downloads/alerts, src/ScheduledDownload.php,
 * src/Alert.php, src/CaptureFetcher.php, webapp/public/api/schedule_download.php
 * per la creazione dal browser).
 *
 * Uso: php run_scheduled_downloads.php
 * Pensato per un cron che gira ogni giorno (o più spesso: ScheduledDownload::due()
 * filtra da sola quali pianificazioni sono realmente dovute in base al proprio
 * interval_days, quindi eseguire questo script più spesso del necessario è
 * innocuo, semplicemente non troverà nulla da fare per la maggior parte delle
 * chiamate).
 *
 * Che cosa si controlla per ogni fonte: vedi src/ScheduleRunner.php. Alla fine
 * partono gli avvisi Telegram, se configurati (src/AlertNotifier.php).
 */
require __DIR__ . '/../src/bootstrap.php';

function sched_log(string $msg): void
{
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] $msg\n");
}

// Una sola esecuzione per volta. Uno scaricamento + confronto può durare
// minuti (Esri ritenta a risoluzione ridotta fino a 4 volte): se un'altra
// esecuzione partisse nel frattempo — dal cron o lanciata a mano — entrambe
// vedrebbero le stesse pianificazioni come "dovute" e scaricherebbero due
// volte, generando riprese e alert duplicati.
$lockFile = __DIR__ . '/logs/run_scheduled_downloads.lock';
@mkdir(dirname($lockFile), 0770, true);
$lockHandle = @fopen($lockFile, 'c');
if ($lockHandle === false) {
    // Diverso da "già in corso": così non parte mai nessun giro.
    sched_log("ERRORE: $lockFile non è scrivibile, il controllo non parte (vedi fix_permissions.sh).");
    exit(1);
}
if (!flock($lockHandle, LOCK_EX | LOCK_NB)) {
    sched_log('Un\'altra esecuzione è già in corso: esco senza fare nulla.');
    exit(0);
}

(new ScheduleRunner(sched_log(...)))->runDue();
// Serie temporali sorvegliate (vedi src/AreaSeries.php).
AreaSeries::runDue(sched_log(...));
// Punti di calore e registro degli aerei (vedi src/SourceWatch.php).
SourceRunner::runDue(sched_log(...));
ScheduledDownload::heartbeat();

// Avvisi su Telegram degli alert nuovi e di quelli rimasti in coda.
$notified = AlertNotifier::flush();
if (array_sum($notified)) {
    sched_log(sprintf('Avvisi Telegram: %d inviati, %d in coda, %d abbandonati.', $notified['sent'], $notified['pending'], $notified['failed']));
}

// Manutenzione dello storage: rimuove le anteprime mai salvate e i file di
// confronti interrotti (vedi StorageMaintenance). Gira insieme al cron già esistente,
// senza bisogno di una seconda voce in crontab.
$cleaned = StorageMaintenance::cleanOrphans();
if ($cleaned['processed'] || $cleaned['results']) {
    sched_log(sprintf(
        'Manutenzione storage: rimossi %d file di anteprima e %d cartelle di confronti interrotti (%s liberati).',
        $cleaned['processed'],
        $cleaned['results'],
        StorageMaintenance::formatBytes($cleaned['bytes'])
    ));
}

// Scaricati ma non registrati: in raw/ ci sono gli originali, si avvisa soltanto.
if ($loose = StorageMaintenance::unreferencedRaw()) {
    sched_log(sprintf('Manutenzione storage: %d file scaricati che nessuna ripresa usa (%s). Per vederli e toglierli: php webapp/cli/clean_raw.php',
        count($loose), StorageMaintenance::formatBytes(array_sum($loose))));
}

// Caricamenti a pezzi lasciati a metà o mai importati.
TileImporter::purgeStale();

// Catena di custodia: impronte delle riprese che non l'hanno ancora e
// controllo a rotazione di quelle non verificate da un mese (vedi Custody).
try {
    if ($recorded = Custody::backfill(500)) {
        sched_log("Custodia: impronta registrata per $recorded riprese già in archivio.");
    }
    $checked = CustodyCheck::verifyStale();
    if ($checked['altered'] || $checked['missing']) {
        sched_log(sprintf('Custodia: ATTENZIONE, %d file alterati e %d mancanti (pagina Registro).', $checked['altered'], $checked['missing']));
    }
} catch (Throwable $e) {
    sched_log('Custodia: controllo non riuscito: ' . $e->getMessage());
}

flock($lockHandle, LOCK_UN);
fclose($lockHandle);
