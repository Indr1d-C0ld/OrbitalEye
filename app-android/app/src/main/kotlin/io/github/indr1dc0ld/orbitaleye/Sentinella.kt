package io.github.indr1dc0ld.orbitaleye

import android.Manifest
import android.app.NotificationChannel
import android.app.NotificationManager
import android.app.PendingIntent
import android.content.BroadcastReceiver
import android.content.Context
import android.content.Intent
import android.content.pm.PackageManager
import android.os.Build
import androidx.core.app.NotificationCompat
import androidx.core.app.NotificationManagerCompat
import androidx.core.content.ContextCompat
import androidx.work.Constraints
import androidx.work.CoroutineWorker
import androidx.work.ExistingPeriodicWorkPolicy
import androidx.work.ExistingWorkPolicy
import androidx.work.NetworkType
import androidx.work.OneTimeWorkRequestBuilder
import androidx.work.PeriodicWorkRequestBuilder
import androidx.work.WorkManager
import androidx.work.WorkerParameters
import androidx.work.workDataOf
import kotlinx.coroutines.CancellationException
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import java.util.concurrent.TimeUnit

private fun conRete() = Constraints.Builder().setRequiredNetworkType(NetworkType.CONNECTED).build()

/**
 * Il controllo in secondo piano: chiede al server gli avvisi dopo l'ultimo visto e lo stato generale.
 * Nessun servizio di notifica esterno: il telefono parla solo col server dell'utente.
 */
class Sentinella(ctx: Context, p: WorkerParameters) : CoroutineWorker(ctx, p) {
    override suspend fun doWork(): Result {
        val c = applicationContext; val api = Api(c)
        if (!api.collegato) return Result.success()
        val pref = c.getSharedPreferences("sentinella", Context.MODE_PRIVATE)
        try {
            val prima = pref.getInt("avviso", -1)
            val j = api.leggi("alerts", mapOf("since_id" to "${maxOf(prima, 0)}", "limit" to "50"), copia = false).j
            val nuovi = j.arr("alerts").oggetti().map(Avviso::da)
            // Al primo giro si prende solo il segno: niente valanga di avvisi per cose gia' viste sul sito.
            if (prima >= 0 && !MainActivity.inPrimoPiano) nuovi.filter { !it.letto }.takeIf { it.isNotEmpty() }?.let { avvisa(c, it) }
            pref.edit().putInt("avviso", maxOf(prima, nuovi.maxOfOrNull { it.id } ?: 0)).apply()
            if (j.int("unread_count") == 0) togliNotifiche(c)

            val p = Panoramica.da(api.leggi("overview").j)
            segnale(c, pref.getInt("pubblicazioni", 0), p.daRivedere, "pubblicazioni", REVISIONE, "servizio", quanti(p.daRivedere, "pubblicazione da rivedere", "pubblicazioni da rivedere"), "Aspettano il tuo sì prima di andare sul canale.")
            val guai = (if (p.fermeDal != null) 1 else 0) + p.erroriPianificazioni + p.custodia
            segnale(c, pref.getInt("guai", 0), guai, null, GUAI, "servizio", "OrbitalEye ha bisogno di te", listOfNotNull(
                p.fermeDal?.let { "Le pianificazioni sono ferme dal ${quando(it)}." }, p.erroriPianificazioni.takeIf { it > 0 }?.let { quanti(it, "pianificazione in errore", "pianificazioni in errore") + "." },
                p.custodia.takeIf { it > 0 }?.let { "Registro di custodia: ${quanti(it, "problema", "problemi")}." }).joinToString("\n"))
            pref.edit().putInt("pubblicazioni", p.daRivedere).putInt("guai", guai).apply()
        } catch (e: CancellationException) { throw e } catch (_: Exception) { /* server o rete giu': riprova il prossimo giro */ }
        return Result.success()
    }

    companion object {
        private const val GIRO = "sentinella"
        private const val RIEPILOGO = 2; private const val GRUPPO = 9; private const val REVISIONE = 3; private const val GUAI = 4
        private const val BASE_AVVISI = 1_000_000; private const val BASE_LAVORI = 5_000_000

        fun programma(ctx: Context) {
            if (!Preferenze.si(ctx, "avvisi", true)) { WorkManager.getInstance(ctx).cancelUniqueWork(GIRO); return }
            WorkManager.getInstance(ctx).enqueueUniquePeriodicWork(GIRO, ExistingPeriodicWorkPolicy.UPDATE,
                PeriodicWorkRequestBuilder<Sentinella>(Preferenze.minuti(ctx).toLong(), TimeUnit.MINUTES).setConstraints(conRete()).build())
        }
        /** L'app va in secondo piano con dei lavori in corso: qualcuno resta a guardarli. */
        fun segui(ctx: Context, ids: List<Int>) {
            WorkManager.getInstance(ctx).enqueueUniqueWork("lavori", ExistingWorkPolicy.REPLACE,
                OneTimeWorkRequestBuilder<SegueLavori>().setInputData(workDataOf("ids" to ids.toIntArray())).setInitialDelay(5, TimeUnit.SECONDS).setConstraints(conRete()).build())
        }
        fun ferma(ctx: Context) {
            WorkManager.getInstance(ctx).run { cancelUniqueWork(GIRO); cancelUniqueWork("lavori") }
            NotificationManagerCompat.from(ctx).cancelAll()
            ctx.getSharedPreferences("sentinella", Context.MODE_PRIVATE).edit().clear().apply()
        }
        fun togliNotifiche(ctx: Context) {
            val nm = ctx.getSystemService(NotificationManager::class.java)
            nm.activeNotifications.filter { it.id == RIEPILOGO || it.id == GRUPPO || it.id in BASE_AVVISI until BASE_LAVORI }.forEach { nm.cancel(it.id) }
        }
        /** Tolto l'ultimo avviso, l'intestazione del gruppo resterebbe da sola. */
        fun togliAvviso(ctx: Context, id: Int) {
            val nm = ctx.getSystemService(NotificationManager::class.java); nm.cancel(id)
            if (nm.activeNotifications.none { it.id != id && it.id in BASE_AVVISI until BASE_LAVORI }) nm.cancel(GRUPPO)
        }
        fun muta(ctx: Context) = !NotificationManagerCompat.from(ctx).areNotificationsEnabled()

        /** Fino a tre avvisi, uno per uno; di piu', un riepilogo solo. */
        fun avvisa(c: Context, nuovi: List<Avviso>) {
            if (nuovi.size > 3) {
                manda(c, RIEPILOGO, "avvisi", quanti(nuovi.size, "avviso nuovo", "avvisi nuovi"), nuovi.take(8).joinToString("\n") { it.studio + ": " + it.testo }, apri(c, RIEPILOGO) { putExtra("vai", "avvisi") }, nuovi.map { it.id })
            } else nuovi.forEach { a ->
                val id = BASE_AVVISI + a.id
                manda(c, id, "avvisi", a.studio, a.testo, apri(c, id) { if (a.ripresa != null) putExtra("vai", "ripresa").putExtra("id", a.ripresa) else putExtra("vai", "studio").putExtra("id", a.studioId) }, listOf(a.id), true)
            }
            // Senza un'intestazione nostra il gruppo lo fa Android, e toccandolo si apre l'app dall'inizio.
            if (nuovi.size <= 3 && permesso(c)) NotificationManagerCompat.from(c).notify(GRUPPO, NotificationCompat.Builder(c, "avvisi").setSmallIcon(R.drawable.ic_notifica).setColor(0xFF0AA8A0.toInt()).setContentTitle("Avvisi delle sorveglianze")
                .setGroup("avvisi").setGroupSummary(true).setGroupAlertBehavior(NotificationCompat.GROUP_ALERT_CHILDREN).setAutoCancel(true).setContentIntent(apri(c, GRUPPO) { putExtra("vai", "avvisi") }).build())
        }
        private fun permesso(c: Context) = Build.VERSION.SDK_INT < 33 || ContextCompat.checkSelfPermission(c, Manifest.permission.POST_NOTIFICATIONS) == PackageManager.PERMISSION_GRANTED
        /** Un numero che sale si dice una volta; quando torna a zero la notifica sparisce. */
        private fun segnale(c: Context, prima: Int, ora: Int, vai: String?, id: Int, canale: String, titolo: String, testo: String) {
            if (ora == 0) NotificationManagerCompat.from(c).cancel(id)
            else if (ora > prima && !MainActivity.inPrimoPiano) manda(c, id, canale, titolo, testo, apri(c, id) { if (vai != null) putExtra("vai", vai) })
        }
        fun finito(c: Context, l: Lavoro, meta: Pair<String, Int>?) = manda(c, BASE_LAVORI + l.id, "lavori", l.nome + if (l.stato == "done") ": fatto" else ": non riuscito", l.errore ?: l.messaggio.ifEmpty { "Tocca per vedere il risultato." },
            apri(c, BASE_LAVORI + l.id) { if (meta != null && meta.first in setOf("ripresa", "confronto", "studio")) putExtra("vai", meta.first).putExtra("id", meta.second) else putExtra("vai", "lavori") })

        private fun apri(c: Context, id: Int, f: Intent.() -> Unit) = PendingIntent.getActivity(c, id,
            Intent(c, MainActivity::class.java).setAction("notifica-$id").addFlags(Intent.FLAG_ACTIVITY_NEW_TASK or Intent.FLAG_ACTIVITY_SINGLE_TOP).apply(f), PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE)

        private fun canali(c: Context) = c.getSystemService(NotificationManager::class.java).createNotificationChannels(listOf(
            NotificationChannel("avvisi", "Avvisi delle sorveglianze", NotificationManager.IMPORTANCE_DEFAULT),
            NotificationChannel("lavori", "Lavori finiti", NotificationManager.IMPORTANCE_LOW),
            NotificationChannel("servizio", "Revisione e servizio", NotificationManager.IMPORTANCE_LOW)))

        private fun manda(c: Context, id: Int, canale: String, titolo: String, testo: String, tocco: PendingIntent, letti: List<Int> = emptyList(), gruppo: Boolean = false) {
            if (!permesso(c)) return
            canali(c)
            val chiuso = NotificationCompat.Builder(c, canale).setSmallIcon(R.drawable.ic_notifica).setColor(0xFF0AA8A0.toInt()).setContentTitle("OrbitalEye").setContentText("C'è qualcosa da vedere").build()
            val n = NotificationCompat.Builder(c, canale).setSmallIcon(R.drawable.ic_notifica).setColor(0xFF0AA8A0.toInt()).setContentTitle(titolo).setContentText(testo.substringBefore('\n'))
                .setStyle(NotificationCompat.BigTextStyle().bigText(testo)).setContentIntent(tocco).setAutoCancel(true)
                // Sul blocco schermo si legge che c'e' qualcosa, non che cosa ne' dove.
                .setVisibility(NotificationCompat.VISIBILITY_PRIVATE).setPublicVersion(chiuso)
            if (gruppo) n.setGroup("avvisi").setGroupAlertBehavior(NotificationCompat.GROUP_ALERT_CHILDREN)
            if (letti.isNotEmpty()) n.addAction(0, if (letti.size == 1) "Letto" else "Letti", PendingIntent.getBroadcast(c, id, Intent(c, Azioni::class.java).putExtra("letti", letti.toIntArray()).putExtra("notifica", id), PendingIntent.FLAG_UPDATE_CURRENT or PendingIntent.FLAG_IMMUTABLE))
            NotificationManagerCompat.from(c).notify(id, n.build())
        }
    }
}

/** Guarda i lavori lasciati in corso e avvisa quando finiscono. Android concede una decina di minuti: poi si riprova. */
class SegueLavori(ctx: Context, p: WorkerParameters) : CoroutineWorker(ctx, p) {
    override suspend fun doWork(): Result {
        val c = applicationContext; val api = Api(c); var restano = inputData.getIntArray("ids")?.toSet() ?: return Result.success()
        val fine = System.currentTimeMillis() + 8 * 60_000
        while (restano.isNotEmpty() && api.collegato && !MainActivity.inPrimoPiano) {
            try {
                val ora = api.leggi("jobs", mapOf("recent" to "30"), copia = false).j.arr("jobs").oggetti().map(Lavoro::da).associateBy { it.id }
                restano.filter { ora[it]?.attivo != true }.forEach { id ->
                    ora[id]?.takeIf { it.errore != "Annullato." }?.let { Sentinella.finito(c, it, arrivoDi(it)) }; restano = restano - id
                }
            } catch (e: CancellationException) { throw e } catch (e: ApiErrore) { if (e.codice == "auth") return Result.success() }
            if (System.currentTimeMillis() > fine) return Result.retry()
            if (restano.isNotEmpty()) delay(10_000)
        }
        return Result.success()
    }
}

/** «Letto» direttamente dalla notifica. */
class Azioni : BroadcastReceiver() {
    override fun onReceive(ctx: Context, i: Intent) {
        val ids = i.getIntArrayExtra("letti") ?: return; val attesa = goAsync(); val c = ctx.applicationContext
        Sentinella.togliAvviso(c, i.getIntExtra("notifica", 0))
        CoroutineScope(Dispatchers.IO).launch { try { val api = Api(c); ids.forEach { api.scrivi("alerts", j("action" to "mark_read", "id" to it)) } } catch (_: Exception) { } finally { attesa.finish() } }
    }
}
