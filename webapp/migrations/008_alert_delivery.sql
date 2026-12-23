-- Pianificazioni: errori consecutivi, prossimo tentativo, ultimo controllo
-- riuscito e aggiornamento Esri visto una volta e da confermare.
ALTER TABLE scheduled_downloads ADD COLUMN fail_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE scheduled_downloads ADD COLUMN retry_at TEXT;
ALTER TABLE scheduled_downloads ADD COLUMN last_ok_at TEXT;
ALTER TABLE scheduled_downloads ADD COLUMN pending_change TEXT;
UPDATE scheduled_downloads SET last_ok_at = last_run_at WHERE last_result IS NOT NULL AND last_result <> 'error';
-- Quelle ferme su un errore si riprovano subito, non a fine intervallo.
UPDATE scheduled_downloads SET retry_at = datetime('now') WHERE last_result = 'error';

-- Alert: stato dell'avviso su Telegram (skip, pending, sent, failed; vedi
-- AlertNotifier). Quelli già presenti restano 'skip': non partono in ritardo.
ALTER TABLE alerts ADD COLUMN notify_state TEXT NOT NULL DEFAULT 'skip';
ALTER TABLE alerts ADD COLUMN notify_error TEXT;
ALTER TABLE alerts ADD COLUMN notified_at TEXT;
