package io.github.indr1dc0ld.orbitaleye

import android.app.Application
import android.content.Intent
import android.net.Uri
import android.os.Build
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateListOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import androidx.lifecycle.AndroidViewModel
import androidx.lifecycle.SavedStateHandle
import androidx.lifecycle.viewModelScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.Job
import kotlinx.coroutines.channels.Channel
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import org.json.JSONObject

class OrbitalEyeApp : Application() {
    override fun onCreate() { super.onCreate(); Preferenze.carica(this) }
}

/** Lo stato di qualcosa che arriva dal server. */
sealed interface Carico<out T> {
    data object Attesa : Carico<Nothing>
    data class Guasto(val messaggio: String, val codice: String) : Carico<Nothing>
    /** [salvata]: ora della copia, quando il server non risponde. */
    data class Pronto<T>(val v: T, val salvata: Long? = null) : Carico<T>
}
fun <T> Carico<T>.dati(): T? = (this as? Carico.Pronto)?.v
fun Carico<*>.salvata(): Long? = (this as? Carico.Pronto)?.salvata

/**
 * Qualcosa che si legge dal server e si tiene a schermo: prima la copia sul telefono, poi quella fresca.
 * Se il server non risponde resta la copia, con la sua data.
 */
class Risorsa<T>(private val vm: Modello, private val via: String, private val param: Map<String, String>, private val copia: Boolean, private val da: (JSONObject) -> T) {
    var stato by mutableStateOf<Carico<T>>(Carico.Attesa); private set
    var carica by mutableStateOf(false); private set
    private var lavoro: Job? = null
    private var ultima = 0L
    val dati get() = stato.dati()

    fun aggiorna(): Job {
        lavoro?.cancel()
        carica = true
        return vm.viewModelScope.launch {
            var daCopia: Long? = null
            if (copia && stato !is Carico.Pronto) {
                stato = Carico.Attesa
                vm.api.copia(via, param)?.let { r -> runCatching { withContext(Dispatchers.Default) { da(r.j) } }.getOrNull()?.let { daCopia = r.salvata; stato = Carico.Pronto(it) } }
            }
            try {
                val r = vm.api.leggi(via, param, copia)
                stato = Carico.Pronto(withContext(Dispatchers.Default) { da(r.j) }, r.salvata)
                ultima = System.currentTimeMillis()
            } catch (e: ApiErrore) {
                val prima = stato
                if (prima is Carico.Pronto && e.http != 404) { stato = prima.copy(salvata = daCopia ?: prima.salvata); if (e.codice != "auth") vm.avviso(e.message!!) }
                else stato = Carico.Guasto(e.message!!, e.codice)
            }
            carica = false
        }.also { lavoro = it }
    }
    /** All'apertura di una schermata: si richiede solo cio' che manca o ha piu' di un minuto. */
    fun serve() { if (!carica && (stato !is Carico.Pronto || stato.salvata() != null || System.currentTimeMillis() - ultima > 60_000)) aggiorna() }
    fun metti(v: T) { stato = Carico.Pronto(v, stato.salvata()) }
}

enum class Scheda(val nome: String) { PLANCIA("Plancia"), STUDI("Studi"), MAPPA("Mappa"), AVVISI("Avvisi"), ALTRO("Altro") }

/** Una schermata sopra le schede. Solo testo e numeri, cosi' si ritrova anche se Android chiude l'app. */
data class Schermata(val tipo: String, val id: Int = 0, val extra: String = "") {
    val chiave get() = "$tipo:$id:$extra"
    companion object { fun da(s: String): Schermata? = s.split(":", limit = 3).takeIf { it.size == 3 }?.let { Schermata(it[0], it[1].toIntOrNull() ?: 0, it[2]) } }
}

class Messaggio(val testo: String, val azione: String? = null, val esegui: (() -> Unit)? = null)

/** La schermata del risultato di un lavoro. */
fun arrivoDi(l: Lavoro): Pair<String, Int>? {
    val r = l.risultato ?: return null
    return when (l.tipo) {
        "fetch", "detail", "import_tiles", "import_geotiff" -> r.intN("capture_id")?.let { "ripresa" to it }
        "compare" -> r.intN("comparison_id")?.let { "confronto" to it }
        "detect" -> l.param.intN("capture_id")?.let { "ripresa" to it }
        "ships" -> r.intN("scan_id")?.let { "navi" to it }
        "animation" -> r.intN("animation_id")?.let { "animazione" to it }
        "series" -> (r.intN("series_id") ?: r.intN("id"))?.let { "serie" to it }
        else -> l.studioId?.let { "studio" to it }
    }
}

class Modello(app: Application, private val salvato: SavedStateHandle) : AndroidViewModel(app) {
    private val ctx get() = getApplication<Application>()
    val api = Api(app)
    var collegato by mutableStateOf(api.collegato); private set
    val messaggi = Channel<Messaggio>(Channel.BUFFERED)
    fun avviso(testo: String, azione: String? = null, esegui: (() -> Unit)? = null) { messaggi.trySend(Messaggio(testo, azione, esegui)) }

    /* ---------- navigazione ---------- */

    var scheda by mutableStateOf(salvato.get<String>("scheda")?.let { n -> Scheda.entries.firstOrNull { it.name == n } } ?: Scheda.PLANCIA); private set
    val pila = mutableStateListOf<Schermata>().apply { salvato.get<String>("pila")?.split('\n')?.mapNotNull { Schermata.da(it) }?.filter { it.tipo != "importa" }?.let { addAll(it) } }
    private fun ricorda() { salvato["scheda"] = scheda.name; salvato["pila"] = pila.joinToString("\n") { it.chiave } }

    fun vai(s: Scheda) { scheda = s; pila.clear(); ricorda() }
    fun apri(tipo: String, id: Int = 0, extra: String = "") { val s = Schermata(tipo, id, extra); if (pila.lastOrNull() != s) pila += s; ricorda() }
    fun indietro(): Boolean = when {
        pila.isNotEmpty() -> { pila.removeAt(pila.lastIndex); ricorda(); true }
        scheda != Scheda.PLANCIA -> { vai(Scheda.PLANCIA); true }
        else -> false
    }
    /** Toglie dalla pila cio' che non esiste piu'. */
    fun chiudi(tipo: String, id: Int) { pila.removeAll { it.tipo == tipo && it.id == id }; ricorda() }

    val mappa = Preferenze.mappa(app)?.let { VistaMappa(it.first, it.second, it.third) } ?: VistaMappa()
    /** Un punto arrivato da fuori (link, coordinate condivise) o scelto sulla mappa. */
    var punto by mutableStateOf<Punto?>(null)
    /** L'immagine condivisa con l'app, da mettere in uno studio. */
    var daImportare by mutableStateOf<Uri?>(null)

    fun intento(i: Intent) {
        when (i.action) {
            Intent.ACTION_SEND -> {
                @Suppress("DEPRECATION")
                val u = if (Build.VERSION.SDK_INT >= 33) i.getParcelableExtra(Intent.EXTRA_STREAM, Uri::class.java) else i.getParcelableExtra(Intent.EXTRA_STREAM)
                if (u != null && i.type?.startsWith("image/") == true) { daImportare = u; apri("importa"); return }
                luogo(i.getStringExtra(Intent.EXTRA_TEXT))
            }
            Intent.ACTION_VIEW -> luogo(i.dataString)
            else -> when (i.getStringExtra("vai")) {
                "avvisi" -> vai(Scheda.AVVISI)
                "studio" -> { vai(Scheda.AVVISI); apri("studio", i.getIntExtra("id", 0)) }
                "ripresa" -> { vai(Scheda.AVVISI); apri("ripresa", i.getIntExtra("id", 0)) }
                "confronto" -> { vai(Scheda.STUDI); apri("confronto", i.getIntExtra("id", 0)) }
                "pubblicazioni" -> { vai(Scheda.ALTRO); apri("pubblicazioni") }
                "lavori" -> { vai(Scheda.ALTRO); apri("lavori") }
                "mappa" -> vai(Scheda.MAPPA)
            }
        }
    }
    private fun luogo(testo: String?) {
        val p = testo?.let { Geo.leggi(it) }
        if (p == null) { if (!testo.isNullOrBlank()) avviso("Nel testo ricevuto non ci sono coordinate riconoscibili."); return }
        vai(Scheda.MAPPA); punto = p; mappa.vai(p, 15.0)
    }

    /* ---------- letture ---------- */

    private val risorse = object : LinkedHashMap<String, Risorsa<*>>(32, .75f, true) { override fun removeEldestEntry(e: Map.Entry<String, Risorsa<*>>) = size > 60 }
    @Suppress("UNCHECKED_CAST")
    private fun <T> risorsa(via: String, param: Map<String, String> = emptyMap(), copia: Boolean = true, da: (JSONObject) -> T): Risorsa<T> =
        risorse.getOrPut("$via?$param") { Risorsa(this, via, param, copia, da) } as Risorsa<T>

    var panoramica = Risorsa(this, "overview", emptyMap(), true, Panoramica::da); private set
    var studi = Risorsa(this, "studies", emptyMap(), true) { o -> o.arr("studies").oggetti().map(VoceStudio::da) }; private set
    var avvisi = Risorsa(this, "alerts", mapOf("limit" to "100"), true) { o -> o.arr("alerts").oggetti().map(Avviso::da) }; private set
    fun studio(id: Int) = risorsa("studies", mapOf("id" to "$id"), da = Studio::da)
    fun ripresa(id: Int) = risorsa("captures", mapOf("id" to "$id"), da = RipresaAperta::da)
    fun confronto(id: Int) = risorsa("comparisons", mapOf("id" to "$id"), da = ConfrontoAperto::da)
    fun biblioteca(q: String) = risorsa("comparisons", mapOf("q" to q)) { o -> o.arr("comparisons").oggetti().map(VoceConfronto::da) }
    fun cronologia(id: Int) = risorsa("timeline", mapOf("study_id" to "$id")) { o -> o.arr("events").oggetti().map(Evento::da) }
    fun serie(id: Int) = risorsa("series", mapOf("id" to "$id"), da = SerieAperta::da)
    fun navi(id: Int) = risorsa("ships", mapOf("id" to "$id"), da = RicercaNavi::da)
    fun pubblicazioni() = risorsa("publications") { o -> o.arr("publications").oggetti().map(Pubblicazione::da) }
    fun sorveglianze() = risorsa("schedule_download", da = Sorveglianze::da)
    fun registroAerei(id: Int) = risorsa("aircraft", mapOf("study_id" to "$id"), da = RegistroAerei::da)
    fun calore(id: Int) = risorsa("hotspots", mapOf("study_id" to "$id"), da = Calore::da)

    /** Una scrittura: l'esito passa a [poi], un errore diventa un messaggio (o va a [errore]). */
    fun fai(via: String, dati: JSONObject, metodo: String = "POST", paziente: Boolean = false, errore: ((ApiErrore) -> Unit)? = null, poi: (JSONObject) -> Unit = {}): Job = viewModelScope.launch {
        try { poi(api.scrivi(via, dati, metodo, paziente)) } catch (e: ApiErrore) { if (errore != null) errore(e) else avviso(e.message!!) }
    }

    /* ---------- accesso ---------- */

    var accesso by mutableStateOf<String?>(null)   // null = fermo, "" = in corso, altro = errore

    init { api.allUscita = { viewModelScope.launch { sconnesso("Il server non riconosce più questo telefono: rientra.") } } }

    fun accedi(server: String, utente: String, password: String) {
        val s = normalizzaServer(server) ?: run { accesso = "Scrivi un indirizzo valido, per esempio https://esempio.org/orbitaleye"; return }
        if (s.startsWith("http://") && s.substringAfter("://").substringBefore('/').substringBefore(':') !in setOf("10.0.2.2", "127.0.0.1", "localhost")) {
            accesso = "Serve un indirizzo https: senza, la password viaggerebbe in chiaro."; return
        }
        accesso = ""
        viewModelScope.launch {
            try { api.accedi(s, utente.trim(), password); accesso = null; daCapo(); collegato = true; Sentinella.programma(ctx); risveglio() }
            catch (e: ApiErrore) { accesso = e.message }
            catch (_: Exception) { accesso = "Il telefono non riesce a conservare il gettone (Keystore)." }
        }
    }

    private fun daCapo() {
        risorse.clear(); lavori.clear(); pila.clear(); scheda = Scheda.PLANCIA; ricorda()
        panoramica = Risorsa(this, "overview", emptyMap(), true, Panoramica::da)
        studi = Risorsa(this, "studies", emptyMap(), true) { o -> o.arr("studies").oggetti().map(VoceStudio::da) }
        avvisi = Risorsa(this, "alerts", mapOf("limit" to "100"), true) { o -> o.arr("alerts").oggetti().map(Avviso::da) }
    }

    private fun sconnesso(motivo: String?) { if (!collegato) return; collegato = false; Sentinella.ferma(ctx); accesso = motivo }

    /** Esce: scollega il telefono dal server e toglie tutto cio' che l'app ha messo da parte. */
    fun esci() = viewModelScope.launch {
        val saputo = api.esci()
        withContext(Dispatchers.IO) { Archivio.svuota(ctx, true) }
        Preferenze.dimentica(ctx); daCapo()
        sconnesso(if (saputo) null else "Uscito, ma il server non è stato raggiunto: revoca questo telefono da Impostazioni → Dispositivi collegati.")
    }

    /* ---------- lavori ---------- */

    val lavori = mutableStateListOf<Lavoro>()
    private var segue: Job? = null
    val attivi get() = lavori.filter { it.attivo }
    var inVista = false; private set

    /** L'app torna davanti: si aggiorna cio' che cambia da solo. */
    fun risveglio() { inVista = true; if (collegato) { panoramica.aggiorna(); if (scheda == Scheda.AVVISI) avvisi.serve(); segui() } }
    fun sospesa() {
        inVista = false; segue?.cancel(); segue = null
        Preferenze.mappa(ctx, mappa.x, mappa.y, mappa.z)
        if (collegato && attivi.isNotEmpty() && Preferenze.si(ctx, "avvisi_lavori", true)) Sentinella.segui(ctx, attivi.map { it.id })
        viewModelScope.launch(Dispatchers.IO) { Archivio.sfoltisci(ctx) }
    }

    fun avvia(tipo: String, param: JSONObject, detto: String? = null, errore: ((ApiErrore) -> Unit)? = null, poi: (Lavoro) -> Unit = {}) =
        fai("jobs", j("type" to tipo, "params" to param), errore = errore) { o ->
            val l = Lavoro.da(o.obj("job"))
            lavori.removeAll { it.id == l.id }; lavori.add(0, l)
            avviso(if (o.bool("existing")) "Lo stesso lavoro è già in corso." else detto ?: "${l.nome}: avviato.")
            poi(l); segui()
        }

    fun annulla(l: Lavoro) = fai("jobs", j("action" to "cancel", "id" to l.id)) { segui() }

    /** Tiene aggiornati i lavori finche' ce n'e' uno in corso e l'app e' davanti. */
    fun segui() {
        if (segue?.isActive == true || !inVista) return
        segue = viewModelScope.launch {
            var giri = 0
            while (true) {
                try {
                    val nuovi = api.leggi("jobs", mapOf("recent" to "30"), copia = false).j.arr("jobs").oggetti().map(Lavoro::da)
                    val prima = lavori.associateBy { it.id }
                    lavori.clear(); lavori.addAll(nuovi)
                    nuovi.filter { !it.attivo && prima[it.id]?.attivo == true }.forEach(::finito)
                } catch (e: ApiErrore) { if (e.codice == "auth") return@launch }
                if (attivi.isEmpty()) return@launch
                giri++; delay(if (giri < 30) 2000L else 5000L)
            }
        }
    }

    private fun finito(l: Lavoro) {
        panoramica.aggiorna(); studi.serve(); l.studioId?.let { studio(it).aggiorna() }
        val rip = l.param.int("capture_id")
        if (l.tipo == "detect" && rip > 0) ripresa(rip).aggiorna()
        if (l.stato == "error") { if (l.fallito) avviso("${l.nome}: ${l.errore ?: "non riuscito"}"); return }
        val meta = arrivo(l)
        avviso("${l.nome}: fatto.", meta?.let { "Apri" }, meta?.let { m -> { apri(m.first, m.second) } })
    }

    fun arrivo(l: Lavoro) = arrivoDi(l)

    /* ---------- avvisi ---------- */

    fun letto(a: Avviso) {
        if (a.letto) return
        avvisi.dati?.let { v -> avvisi.metti(v.map { if (it.id == a.id) it.copy(letto = true) else it }) }
        fai("alerts", j("action" to "mark_read", "id" to a.id)) { panoramica.aggiorna() }
    }
    fun tuttiLetti() {
        val ultimo = avvisi.dati?.maxOfOrNull { it.id } ?: return
        fai("alerts", j("action" to "mark_all_read", "up_to_id" to ultimo)) { avvisi.aggiorna(); panoramica.aggiorna(); Sentinella.togliNotifiche(ctx) }
    }
    fun apri(a: Avviso) { letto(a); if (a.ripresa != null) apri("ripresa", a.ripresa) else apri("studio", a.studioId) }

    /* ---------- scritture ---------- */

    fun elimina(tipo: String, id: Int, studioId: Int?, poi: () -> Unit = {}) = fai("delete", j("type" to tipo, "id" to id)) {
        studioId?.let { studio(it).aggiorna() }; studi.aggiorna(); panoramica.aggiorna(); poi()
    }

    fun annota(r: RipresaAperta, tipo: String, punti: Forma, colore: String, nome: String?, note: String?, errore: () -> Unit) =
        fai("annotations", j("study_id" to r.r.studioId, "capture_id" to r.r.id, "target_image" to "capture${r.r.id}_analyze", "shape_type" to tipo, "coords" to Annotazione.coordinate(tipo, punti),
            "color" to colore, "label" to nome, "notes" to note), errore = { avviso(it.message!!); errore() }) { ripresa(r.r.id).aggiorna() }

    fun verifica(r: RipresaAperta, o: Oggetto, esito: String, classe: String, tipo: String?) =
        fai("detection_reviews", j("action" to "save", "capture_id" to r.r.id, "verdict" to esito, "class" to classe, "type_name" to tipo, "polygon" to org.json.JSONArray(o.forma.map { org.json.JSONArray(listOf(it.first, it.second)) }), "source" to "detection")) { ripresa(r.r.id).aggiorna() }
    fun togliVerifica(r: RipresaAperta, v: Verifica) = fai("detection_reviews", j("action" to "delete", "id" to v.id)) { ripresa(r.r.id).aggiorna() }

    /* ---------- studi tenuti sul telefono ---------- */

    var tenuti by mutableStateOf(Preferenze.tenuti(app)); private set
    var scaricando by mutableIntStateOf(0); private set        // id dello studio
    var scaricato by mutableFloatStateOf(0f); private set
    private var scarico: Job? = null

    private fun filesDi(s: Studio) = s.riprese.flatMap { listOf(it.miniatura, it.url) } + s.confronti.mapNotNull { it.copertina }

    /** Porta sul telefono uno studio intero: dati, riprese e confronti salvati, per leggerlo senza rete. */
    fun tieni(id: Int) {
        if (scaricando != 0) return
        scaricando = id; scaricato = 0f
        scarico = viewModelScope.launch {
            try {
                val s = Studio.da(api.leggi("studies", mapOf("id" to "$id")).j)
                val salvati = s.confronti.filter { it.salvato }.ifEmpty { s.confronti.take(3) }
                val passi = s.riprese.size * 2 + salvati.size + 2; var fatti = 0
                fun passo() { fatti++; scaricato = (fatti.toFloat() / passi).coerceAtMost(1f) }
                api.leggi("timeline", mapOf("study_id" to "$id")); passo()
                for (r in s.riprese) { api.leggi("captures", mapOf("id" to "${r.id}")); passo(); api.immagine(r.miniatura, true); api.immagine(r.url, true); passo() }
                for (k in salvati) {
                    val c = ConfrontoAperto.da(api.leggi("comparisons", mapOf("id" to "${k.id}")).j)
                    listOf("overlay", "aligned_b", "enhanced_a", "heatmap").mapNotNull { c.immagini[it] }.forEach { api.immagine(it, true) }; passo()
                }
                s.confronti.mapNotNull { it.copertina }.forEach { api.immagine(it, true) }; passo()
                tenuti = tenuti + id; Preferenze.tenuti(ctx, tenuti)
                avviso("«${s.titolo}» è sul telefono.")
            } catch (e: ApiErrore) { avviso("Copia non completata: ${e.message}") }
            scaricando = 0
        }
    }
    fun fermaScarico() { scarico?.cancel(); scaricando = 0 }
    fun nonTenere(id: Int) {
        tenuti = tenuti - id; Preferenze.tenuti(ctx, tenuti)
        viewModelScope.launch(Dispatchers.IO) { api.copia("studies", mapOf("id" to "$id"))?.let { r -> runCatching { filesDi(Studio.da(r.j)) }.getOrNull()?.forEach { Archivio.tieni(ctx, it, false) } } }
    }

    /* ---------- blocco ---------- */

    var bloccato by mutableStateOf(Preferenze.blocco)
}

class Sorveglianze(val pianificazioni: List<Pianificazione>, val serie: List<VoceSerie>, val fonti: List<FonteSorvegliata>, val fermeDal: String?) {
    companion object {
        fun da(j: JSONObject) = Sorveglianze(j.arr("schedules").oggetti().map(Pianificazione::da), j.arr("series").oggetti().map(VoceSerie::da),
            j.arr("sources").oggetti().map { FonteSorvegliata(it.int("study_id"), it.str("study_title"), it.str("kind"), it.str("name"), it.str("area_name"), it.strN("last_ok_at"), it.strN("last_error")) }, j.strN("stalled_since"))
    }
}
data class FonteSorvegliata(val studioId: Int, val studio: String, val tipo: String, val nome: String, val area: String, val ultima: String?, val errore: String?)

class RegistroAerei(val righe: List<Aereo>, val totale: Int, val sorveglianza: Sorveglianza?) {
    companion object { fun da(j: JSONObject) = RegistroAerei(j.arr("rows").oggetti().map(Aereo::da), j.int("total"), Sorveglianza.da(j.optJSONObject("watch"))) }
}
class Calore(val luoghi: List<LuogoCaldo>, val totale: Int, val sorveglianza: Sorveglianza?) {
    companion object { fun da(j: JSONObject) = Calore(j.arr("places").oggetti().map(LuogoCaldo::da), j.int("total"), Sorveglianza.da(j.optJSONObject("watch"))) }
}
