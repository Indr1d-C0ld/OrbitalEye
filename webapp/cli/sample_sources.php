<?php
/**
 * Entrypoint da cron, ogni quarto d'ora: il registro degli aerei e i punti di
 * calore degli studi che li sorvegliano (vedi src/SourceWatch.php). Un aereo
 * attraversa un'area in pochi minuti: il cron degli scaricamenti, ogni sei
 * ore, non ne vedrebbe quasi nessuno.
 *
 * Uso: php sample_sources.php
 * Se nessuno studio sorveglia niente finisce subito, senza usare la rete.
 */
require __DIR__ . '/../src/bootstrap.php';

SourceRunner::runDue(function (string $msg): void {
    fwrite(STDERR, '[' . date('Y-m-d H:i:s') . "] $msg\n");
});
SourceWatch::heartbeat();
if (!SourceWatch::allWithStudy()) {
    exit(0);
}
// Gli alert appena creati partono subito.
AlertNotifier::flush();
