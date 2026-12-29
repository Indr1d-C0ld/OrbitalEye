package io.github.indr1dc0ld.orbitaleye

import android.app.KeyguardManager
import android.text.format.DateUtils
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.LazyListScope
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.text.selection.SelectionContainer
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.*
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.material3.pulltorefresh.PullToRefreshBox
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext

/** Un elenco che si aggiorna tirando giu', con la fascia se quello che si legge e' la copia sul telefono. */
@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun <T> Elenco(r: Risorsa<T>, margini: PaddingValues = PaddingValues(12.dp), contenuto: LazyListScope.(T) -> Unit) {
    LaunchedEffect(r) { r.serve() }
    PullToRefreshBox(r.carica && r.dati != null, { r.aggiorna() }, Modifier.fillMaxSize()) {
        Column(Modifier.fillMaxSize()) {
            FasciaCopia(r.stato.salvata())
            Esito(r.stato, { r.aggiorna() }) { v ->
                LazyColumn(Modifier.fillMaxSize(), contentPadding = margini, verticalArrangement = Arrangement.spacedBy(10.dp)) { contenuto(v) }
            }
        }
    }
}

/* ------------------------------------------------------------------ plancia */

@Composable
fun SchermataPlancia(vm: Modello) {
    Column(Modifier.fillMaxSize()) {
        Testata("OrbitalEye", azioni = {
            Icona(Icons.Outlined.Search, "Cerca nella biblioteca dei confronti") { vm.apri("biblioteca") }
            Icona(Icons.Outlined.Settings, "Impostazioni") { vm.apri("impostazioni") }
        })
        LaunchedEffect(Unit) { vm.studi.serve() }
        Elenco(vm.panoramica) { p ->
            item {
                Row(Modifier.fillMaxWidth(), Arrangement.spacedBy(10.dp)) {
                    Numero(p.studi, "studi", Modifier.weight(1f)) { vm.vai(Scheda.STUDI) }
                    Numero(p.riprese, "riprese", Modifier.weight(1f)) { vm.vai(Scheda.STUDI) }
                    Numero(p.confronti, "confronti", Modifier.weight(1f)) { vm.apri("biblioteca") }
                }
            }
            val guai = buildList {
                if (!p.motore) add(Triple("Il motore di analisi non risponde", "Riprese e studi si leggono; scaricamenti, confronti e rilevamenti no.", null))
                if (p.custodia > 0) add(Triple("Registro di custodia: ${quanti(p.custodia, "problema", "problemi")}", "Un file non corrisponde più alla sua impronta. Controlla dal sito, in Impostazioni.", null))
                if (p.fermeDal != null) add(Triple("Le pianificazioni sono ferme", "Nessun controllo automatico dal ${quando(p.fermeDal)}: sul server il cron non parte.", "sorveglianze"))
                if (p.erroriPianificazioni > 0) add(Triple(quanti(p.erroriPianificazioni, "pianificazione in errore", "pianificazioni in errore"), "Tocca per vedere quali.", "sorveglianze"))
            }
            items(guai) { (titolo, testo, dove) ->
                Pannello(bordo = Tinta.ambra.copy(alpha = .6f), onClick = dove?.let { { vm.apri(it) } }) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Icon(Icons.Outlined.WarningAmber, null, tint = Tinta.ambra); Spacer(Modifier.width(12.dp))
                        Column { Text(titolo, color = Tinta.ambra); Text(testo, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
                    }
                }
            }
            if (p.daRivedere > 0) item {
                Pannello(bordo = Tinta.magenta.copy(alpha = .6f), onClick = { vm.apri("pubblicazioni") }) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Icon(Icons.Outlined.RateReview, null, tint = Tinta.magenta); Spacer(Modifier.width(12.dp))
                        Text(quanti(p.daRivedere, "pubblicazione da rivedere", "pubblicazioni da rivedere"), Modifier.weight(1f)); Icon(Icons.Outlined.ChevronRight, null, tint = Tinta.tenue)
                    }
                }
            }
            val lavori = vm.lavori.ifEmpty { p.lavori }.filter { it.attivo }
            if (lavori.isNotEmpty()) { item { Titoletto("In corso") }; items(lavori, { "l${it.id}" }) { RigaLavoro(vm, it) } }
            val avvisi = p.avvisi.filter { !it.letto }.take(5)
            if (avvisi.isNotEmpty()) {
                item { Titoletto("Da vedere") { TextButton({ vm.vai(Scheda.AVVISI) }) { Text("Tutti") } } }
                items(avvisi, { "a${it.id}" }) { RigaAvviso(vm, it) }
            }
            item { Titoletto("Studi recenti") { TextButton({ vm.apri("nuovo") }) { Text("Nuovo studio") } } }
            val studi = vm.studi.dati.orEmpty().take(6)
            if (studi.isEmpty()) item { Vuoto("Nessuno studio", "Uno studio raccoglie riprese, confronti e sorveglianze della stessa area.", Icons.Outlined.FolderOpen, "Crea il primo") { vm.apri("nuovo") } }
            items(studi, { "s${it.id}" }) { RigaStudio(vm, it) }
        }
    }
}

@Composable
private fun Numero(n: Int, nome: String, modifier: Modifier, onClick: () -> Unit) = Pannello(modifier, interno = 10.dp, onClick = onClick) {
    Text(numero(n), style = MaterialTheme.typography.headlineMedium, color = Tinta.ciano, maxLines = 1)
    Text(nome, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 1)
}

/* ------------------------------------------------------------------ avvisi */

@Composable
fun SchermataAvvisi(vm: Modello) {
    var solo by rememberSaveable { mutableStateOf(false) }
    val daLeggere = vm.avvisi.dati?.count { !it.letto } ?: 0
    Column(Modifier.fillMaxSize()) {
        Testata("Avvisi", sotto = if (daLeggere > 0) quanti(daLeggere, "da leggere", "da leggere") else null, azioni = {
            Icona(Icons.Outlined.DoneAll, "Segna tutti come letti", attiva = daLeggere > 0) { vm.tuttiLetti() }
        })
        FilaScorrevole(Modifier.padding(vertical = 8.dp), 12.dp) {
            Gettone("Tutti", !solo) { solo = false }
            Gettone("Da leggere", solo) { solo = true }
        }
        Elenco(vm.avvisi, PaddingValues(12.dp, 0.dp, 12.dp, 12.dp)) { tutti ->
            val v = if (solo) tutti.filter { !it.letto } else tutti
            if (v.isEmpty()) item { Vuoto(if (solo) "Tutto letto" else "Nessun avviso", "Gli avvisi arrivano dalle sorveglianze: cambiamenti fra due passaggi, anomalie nelle serie Sentinel, aerei, punti di calore.", Icons.Outlined.NotificationsNone) }
            items(v, { it.id }) { RigaAvviso(vm, it) }
        }
    }
}

@Composable
fun RigaAvviso(vm: Modello, a: Avviso) = Pannello(interno = 0.dp, bordo = if (a.letto) Tinta.filo else Tinta.cianoTenue, onClick = { vm.apri(a) }) {
    Row(Modifier.height(IntrinsicSize.Min)) {
        if (a.miniatura != null) Miniatura(vm, a.miniatura, null, Modifier.width(84.dp).fillMaxHeight().heightIn(min = 84.dp), grande = 256)
        Column(Modifier.weight(1f).padding(12.dp)) {
            Text(a.testo, color = if (a.letto) Tinta.tenue else Tinta.testo, maxLines = 5, overflow = TextOverflow.Ellipsis)
            Text(a.studio + " · " + quando(a.ora), Modifier.padding(top = 4.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
        }
        if (!a.letto) Box(Modifier.fillMaxHeight().width(3.dp).background(Tinta.magenta))
    }
}

/* ------------------------------------------------------------------ lavori */

@Composable
fun SchermataLavori(vm: Modello) {
    LaunchedEffect(Unit) { vm.segui() }
    Column(Modifier.fillMaxSize()) {
        Testata("Lavori", { vm.indietro() }, "Continuano sul server anche con l'app chiusa")
        LazyColumn(Modifier.fillMaxSize(), contentPadding = marginiSopra(), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            if (vm.lavori.isEmpty()) item { Vuoto("Nessun lavoro recente", "Scaricamenti, confronti, rilevamenti e serie compaiono qui.", Icons.Outlined.Memory) }
            items(vm.lavori, { it.id }) { RigaLavoro(vm, it) }
        }
    }
}

@Composable
fun RigaLavoro(vm: Modello, l: Lavoro) {
    val meta = if (l.stato == "done") vm.arrivo(l) else null
    val studio = l.studioId?.let { id -> vm.studi.dati?.firstOrNull { it.id == id }?.titolo }
    Pannello(bordo = if (l.fallito) Tinta.pericolo.copy(alpha = .5f) else Tinta.filo, onClick = meta?.let { { vm.apri(it.first, it.second) } }) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Column(Modifier.weight(1f)) {
                Text(l.nome)
                Text(listOfNotNull(studio, quando(l.finito ?: l.creato)).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
            }
            when {
                l.attivo -> Icona(Icons.Outlined.StopCircle, "Annulla questo lavoro", colore = Tinta.ambra) { vm.annulla(l) }
                l.annullato -> Text("annullato", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                l.fallito -> Icon(Icons.Outlined.ErrorOutline, "non riuscito", tint = Tinta.pericolo)
                meta != null -> Icon(Icons.Outlined.ChevronRight, "apri il risultato", tint = Tinta.ciano)
                else -> Icon(Icons.Outlined.Check, "fatto", tint = Tinta.verde)
            }
        }
        if (l.attivo) {
            LinearProgressIndicator({ l.avanzamento / 100f }, Modifier.fillMaxWidth().padding(top = 8.dp), color = Tinta.ciano, trackColor = Tinta.filo, drawStopIndicator = {})
            Text(l.messaggio, Modifier.padding(top = 6.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
        }
        l.errore?.takeIf { !l.annullato }?.let { Text(it, Modifier.padding(top = 6.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.pericolo) }
    }
}

/* ------------------------------------------------------------------ altro */

@Composable
fun SchermataAltro(vm: Modello) {
    val p = vm.panoramica.dati
    Column(Modifier.fillMaxSize()) {
        Testata("Altro")
        LazyColumn(Modifier.fillMaxSize(), contentPadding = PaddingValues(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            item { Voce(Icons.Outlined.RateReview, "Pubblicazioni", "La coda di revisione prima del canale", p?.daRivedere ?: 0) { vm.apri("pubblicazioni") } }
            item { Voce(Icons.Outlined.PhotoLibrary, "Biblioteca", "I confronti salvati di tutti gli studi") { vm.apri("biblioteca") } }
            item { Voce(Icons.Outlined.Schedule, "Sorveglianze", "Riprese pianificate, serie, aerei e punti di calore", p?.erroriPianificazioni ?: 0) { vm.apri("sorveglianze") } }
            item { Voce(Icons.Outlined.Memory, "Lavori", "Quello che il server sta facendo o ha appena fatto", vm.attivi.size) { vm.apri("lavori") } }
            item { Voce(Icons.Outlined.Settings, "Impostazioni", "Notifiche, coordinate, mappa, blocco, spazio") { vm.apri("impostazioni") } }
        }
    }
}

@Composable
fun Voce(icona: ImageVector, titolo: String, sotto: String?, quanti: Int = 0, onClick: () -> Unit) = Pannello(onClick = onClick) {
    Row(verticalAlignment = Alignment.CenterVertically) {
        Icon(icona, null, tint = Tinta.ciano); Spacer(Modifier.width(14.dp))
        Column(Modifier.weight(1f)) { Text(titolo, style = MaterialTheme.typography.titleMedium); if (sotto != null) Text(sotto, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
        if (quanti > 0) Badge(containerColor = Tinta.magenta, contentColor = Tinta.vuoto) { Text("$quanti") }
        Icon(Icons.Outlined.ChevronRight, null, tint = Tinta.tenue)
    }
}

/* ------------------------------------------------------------------ biblioteca */

@Composable
fun SchermataBiblioteca(vm: Modello) {
    var testo by rememberSaveable { mutableStateOf("") }; var cerca by rememberSaveable { mutableStateOf("") }
    Column(Modifier.fillMaxSize()) {
        Testata("Biblioteca", { vm.indietro() }, "Confronti salvati")
        Campo(testo, { testo = it; if (it.isEmpty()) cerca = "" }, "Cerca per titolo, studio o luogo", Modifier.padding(horizontal = 12.dp, vertical = 8.dp), tastiera = KeyboardOptions(imeAction = ImeAction.Search),
            azioni = KeyboardActions(onSearch = { cerca = testo.trim() }), coda = { Icona(Icons.Outlined.Search, "Cerca") { cerca = testo.trim() } })
        Elenco(vm.biblioteca(cerca), marginiSopra()) { v ->
            if (v.isEmpty()) item { Vuoto(if (cerca.isEmpty()) "Nessun confronto salvato" else "Nessun risultato", if (cerca.isEmpty()) "Apri un confronto e toccane il segnalibro: entra qui e non si perde." else "", Icons.Outlined.PhotoLibrary) }
            items(v, { it.id }) { RigaConfronto(vm, it, vm.studi.dati?.firstOrNull { s -> s.id == it.studioId }?.titolo) }
        }
    }
}

@Composable
fun RigaConfronto(vm: Modello, c: VoceConfronto, studio: String? = null) = Pannello(interno = 0.dp, onClick = { vm.apri("confronto", c.id) }) {
    Row(Modifier.height(IntrinsicSize.Min)) {
        Miniatura(vm, c.copertina, null, Modifier.width(96.dp).fillMaxHeight().heightIn(min = 96.dp), grande = 256)
        Column(Modifier.weight(1f).padding(12.dp)) {
            Text(c.nome, maxLines = 2, overflow = TextOverflow.Ellipsis)
            if (c.titolo != null) Text("${data(c.a?.data)} → ${data(c.b?.data)}", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
            Text(listOfNotNull(c.area?.let { Geo.superficie(it) } ?: c.quota?.let { percento(it) + " cambiato" }, quanti(c.regioni, "zona", "zone")).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.ambra)
            // Due confronti delle stesse riprese si distinguono solo da metodo e ora.
            Text(listOfNotNull(c.metodo?.substringBefore(":")?.substringBefore(" ("), c.creato?.let(::quando)).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
            c.oggetti?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 2, overflow = TextOverflow.Ellipsis) }
            if (studio != null) Text(studio, style = MaterialTheme.typography.bodySmall, color = Tinta.spento, maxLines = 1, overflow = TextOverflow.Ellipsis)
        }
        if (c.salvato) Icon(Icons.Outlined.Bookmark, "salvato", Modifier.padding(8.dp).size(18.dp), tint = Tinta.ciano)
    }
}

/* ------------------------------------------------------------------ pubblicazioni */

@Composable
fun SchermataPubblicazioni(vm: Modello) {
    val r = vm.pubblicazioni(); val domanda = remember { mutableStateOf<Domanda?>(null) }
    var inCorso by remember { mutableIntStateOf(0) }
    Chiedi(domanda)
    fun decidi(p: Pubblicazione, azione: String, testo: String, ripeti: Boolean = false) {
        inCorso = p.id
        vm.fai("publications", j("action" to azione, "id" to p.id, "caption" to testo).apply { if (ripeti) put("resend", true) }, paziente = true, errore = { e ->
            inCorso = 0; r.aggiorna()
            if (e.corpo?.bool("uncertain") == true) domanda.value = Domanda("Esito sconosciuto", "Telegram non ha confermato un invio precedente: potrebbe essere già sul canale. Controlla lì, e ripeti l'invio solo se manca.", "Non c'è: invia") { decidi(p, "approve", testo, true) }
            else vm.avviso(e.message!!)
        }) { o -> inCorso = 0; r.aggiorna(); vm.panoramica.aggiorna(); vm.avviso(if (azione == "approve") "Pubblicata sul canale." + (o.arr("warnings").stringhe().joinToString(" ").let { if (it.isEmpty()) "" else " $it" }) else "Scartata.") }
    }
    Column(Modifier.fillMaxSize()) {
        Testata("Pubblicazioni", { vm.indietro() })
        Elenco(r, marginiSopra()) { v ->
            if (v.isEmpty()) item { Vuoto("Nessuna pubblicazione", "Quando mandi qualcosa in revisione dal sito, qui decidi se farla uscire.", Icons.Outlined.RateReview) }
            items(v, { it.id }) { p ->
                val aperta = p.stato !in setOf("published", "rejected")
                var testo by rememberSaveable(p.id) { mutableStateOf(p.didascalia) }
                Pannello(bordo = if (aperta) Tinta.magenta.copy(alpha = .5f) else Tinta.filo) {
                    Row(verticalAlignment = Alignment.CenterVertically) {
                        Text(p.riassunto.ifEmpty { p.studio ?: "Pubblicazione ${p.id}" }, Modifier.weight(1f), style = MaterialTheme.typography.titleMedium)
                        val (nome, colore) = when (p.stato) { "published" -> "pubblicata" to Tinta.verde; "rejected" -> "scartata" to Tinta.spento; "sending" -> "in invio" to Tinta.ambra; else -> "da rivedere" to Tinta.magenta }
                        Targa(nome, colore = colore)
                    }
                    Text(listOfNotNull(p.studio, quando(p.decisa ?: p.creata)).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                    if (p.immagini.isNotEmpty()) FilaScorrevole(Modifier.padding(vertical = 10.dp)) {
                        p.immagini.forEach { Miniatura(vm, it, "Immagine della pubblicazione", Modifier.height(if (aperta) 220.dp else 90.dp).widthIn(min = 90.dp, max = 320.dp), ContentScale.Fit, 1024) }
                    }
                    if (aperta) {
                        Campo(testo, { testo = it }, "Didascalia", righe = 4, aiuto = "${testo.length} di 1024 caratteri", errore = testo.length > 1024)
                        p.errore?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.pericolo) }
                        Row(Modifier.padding(top = 10.dp), Arrangement.spacedBy(10.dp)) {
                            Tasto("Scarta", Modifier.weight(1f), attivo = inCorso == 0, colore = Tinta.pericolo) { domanda.value = Domanda("Scartare?", "I file preparati per il canale si eliminano. Lo studio non cambia.", "Scarta") { decidi(p, "reject", testo) } }
                            Tasto(if (inCorso == p.id) "Invio…" else "Pubblica", Modifier.weight(1f), pieno = true, attivo = inCorso == 0 && testo.length <= 1024) {
                                domanda.value = Domanda("Pubblicare sul canale?", "Il messaggio diventa pubblico così com'è, con questa didascalia.", "Pubblica", false) { decidi(p, "approve", testo, p.incerta) }
                            }
                        }
                    } else if (p.didascalia.isNotEmpty()) Text(p.didascalia, Modifier.padding(top = 6.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 4, overflow = TextOverflow.Ellipsis)
                }
            }
        }
    }
}

/* ------------------------------------------------------------------ sorveglianze */

@Composable
fun SchermataSorveglianze(vm: Modello) {
    val r = vm.sorveglianze(); val domanda = remember { mutableStateOf<Domanda?>(null) }
    Chiedi(domanda)
    Column(Modifier.fillMaxSize()) {
        Testata("Sorveglianze", { vm.indietro() })
        Elenco(r, marginiSopra()) { v ->
            if (v.fermeDal != null) item { Pannello(bordo = Tinta.ambra) { Text("Nessun controllo automatico dal ${quando(v.fermeDal)}: sul server il cron non parte.", color = Tinta.ambra) } }
            item { Titoletto("Riprese pianificate") }
            if (v.pianificazioni.isEmpty()) item { Text("Nessuna. Si crea da «Nuova ripresa» in uno studio.", color = Tinta.tenue) }
            items(v.pianificazioni, { "p${it.id}" }) { RigaPianificazione(vm, it, domanda) { r.aggiorna() } }
            item { Titoletto("Serie Sentinel") }
            if (v.serie.isEmpty()) item { Text("Nessuna serie sorvegliata.", color = Tinta.tenue) }
            items(v.serie, { "s${it.id}" }) { s -> RigaSerie(vm, s) }
            item { Titoletto("Aerei e punti di calore") }
            if (v.fonti.isEmpty()) item { Text("Nessuna fonte sorvegliata.", color = Tinta.tenue) }
            items(v.fonti, { "f${it.studioId}${it.tipo}" }) { f ->
                Pannello(onClick = { vm.apri(if (f.tipo == "aircraft") "aerei" else "calore", f.studioId) }) {
                    Text(f.nome); Text("${f.studio} · ${f.area}", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                    Text(if (f.ultima == null) "Mai letta" else "Ultima lettura: ${quando(f.ultima)}", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                    f.errore?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.pericolo) }
                }
            }
        }
    }
}

@Composable
fun RigaPianificazione(vm: Modello, p: Pianificazione, domanda: MutableState<Domanda?>, cambiata: () -> Unit) = Pannello(bordo = if (p.errore != null) Tinta.pericolo.copy(alpha = .5f) else Tinta.filo) {
    Row(verticalAlignment = Alignment.CenterVertically) {
        Column(Modifier.weight(1f)) {
            Text(p.fonte + " · " + if (p.giorni == 1) "ogni giorno" else "ogni ${p.giorni} giorni")
            Text(listOfNotNull(p.studio, if (p.ultima == null) "mai eseguita" else "ultimo controllo ${quando(p.ultima)}").joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
        }
        Switch(p.attiva, { v -> vm.fai("schedule_download", j("action" to "toggle", "id" to p.id, "active" to v)) { cambiata() } }, colors = SwitchDefaults.colors(checkedTrackColor = Tinta.cianoTenue, checkedThumbColor = Tinta.vuoto))
        Icona(Icons.Outlined.DeleteOutline, "Elimina la pianificazione", colore = Tinta.tenue) {
            domanda.value = Domanda("Eliminare la pianificazione?", "Le riprese già scaricate restano nello studio.", "Elimina") { vm.fai("schedule_download", j("action" to "delete", "id" to p.id)) { cambiata() } }
        }
    }
    p.esito?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
    p.errore?.let { Text((if (p.fallite > 1) "Fallita ${p.fallite} volte: " else "") + it, style = MaterialTheme.typography.bodySmall, color = Tinta.pericolo) }
}

@Composable
fun RigaSerie(vm: Modello, s: VoceSerie) = Pannello(onClick = { vm.apri("serie", s.id) }) {
    Row(verticalAlignment = Alignment.CenterVertically) { Text(s.nome, Modifier.weight(1f)); if (s.sorvegliata) Targa("sorvegliata", colore = Tinta.verde) }
    Text(listOfNotNull(s.studio, s.sensoriTesto).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
    s.errore?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.pericolo) }
}

/* ------------------------------------------------------------------ impostazioni */

@Composable
fun SchermataImpostazioni(vm: Modello) {
    val ctx = LocalContext.current; val domanda = remember { mutableStateOf<Domanda?>(null) }
    Chiedi(domanda)
    var avvisi by remember { mutableStateOf(Preferenze.si(ctx, "avvisi", true)) }; var lavori by remember { mutableStateOf(Preferenze.si(ctx, "avvisi_lavori", true)) }; var minuti by remember { mutableIntStateOf(Preferenze.minuti(ctx)) }
    var giro by remember { mutableIntStateOf(0) }
    val peso by produceState(-1L, giro, vm.scaricando) { value = withContext(Dispatchers.IO) { Archivio.peso(ctx) } }
    Column(Modifier.fillMaxSize()) {
        Testata("Impostazioni", { vm.indietro() })
        LazyColumn(Modifier.fillMaxSize(), contentPadding = marginiSopra(), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            item {
                Pannello {
                    Titoletto("Notifiche")
                    Interruttore("Nuovi avvisi", "L'app chiede al server se ci sono avvisi nuovi, senza passare da Google.", avvisi) { avvisi = it; Preferenze.metti(ctx, "avvisi", it); Sentinella.programma(ctx) }
                    if (avvisi) FilaScorrevole { listOf(15 to "ogni 15 min", 30 to "30 min", 60 to "ogni ora", 180 to "3 ore", 360 to "6 ore").forEach { (m, n) -> Gettone(n, minuti == m) { minuti = m; Preferenze.minuti(ctx, m); Sentinella.programma(ctx) } } }
                    Interruttore("Lavori finiti", "Avvisa quando finisce un lavoro avviato da qui, anche con l'app chiusa.", lavori) { lavori = it; Preferenze.metti(ctx, "avvisi_lavori", it) }
                    if (Sentinella.muta(ctx)) Text("Android sta bloccando le notifiche di OrbitalEye: si riattivano dalle impostazioni del telefono.", style = MaterialTheme.typography.bodySmall, color = Tinta.ambra)
                }
            }
            item {
                Pannello {
                    Titoletto("Coordinate")
                    val p = Punto(33.3014, -104.5230)
                    listOf("dd" to "Gradi decimali", "dms" to "Gradi, primi, secondi", "utm" to "UTM", "mgrs" to "MGRS").forEach { (k, n) -> Scelta(n, Geo.testo(p, k), Preferenze.coordinate == k) { Preferenze.coordinate(ctx, k) } }
                }
            }
            item {
                Pannello {
                    Titoletto("Mappa di fondo")
                    Scelta("Satellite", "Mosaico Esri World Imagery", Preferenze.sfondo == "satellite") { Preferenze.sfondo(ctx, "satellite") }
                    Scelta("Strade", "Esri World Street Map", Preferenze.sfondo == "strade") { Preferenze.sfondo(ctx, "strade") }
                    Text("La mappa arriva da Esri, che vede il tuo indirizzo e le zone che guardi. Studi, riprese e avvisi passano solo dal tuo server.", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                }
            }
            item {
                Pannello {
                    Titoletto("Riservatezza")
                    val protetto = remember { ctx.getSystemService(KeyguardManager::class.java).isDeviceSecure }
                    Interruttore("Blocca l'app", if (protetto) "Chiede l'impronta o il codice del telefono all'apertura e dopo un minuto in secondo piano." else "Serve prima un blocco schermo sul telefono.", Preferenze.blocco && protetto, protetto) { Preferenze.blocco(ctx, it) }
                    Interruttore("Nascondi il contenuto", "Niente schermate, e niente anteprima fra le app recenti.", Preferenze.nascondi) { Preferenze.nascondi(ctx, it) }
                }
            }
            item {
                Pannello {
                    Titoletto("Spazio sul telefono")
                    Text((if (peso < 0) "…" else mega(peso)) + if (vm.tenuti.isEmpty()) "" else " · ${quanti(vm.tenuti.size, "studio tenuto", "studi tenuti")} per l'uso senza rete")
                    Text("Le copie servono a leggere senza rete. Quelle non richieste si tolgono da sole quando sono troppe.", Modifier.padding(vertical = 6.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                    Tasto("Svuota le copie", icona = Icons.Outlined.CleaningServices) { Thread { Archivio.svuota(ctx, false); giro++ }.start() }
                }
            }
            item {
                Pannello {
                    Titoletto("Collegamento")
                    SelectionContainer { Dato("Server", Preferenze.server(ctx)) }
                    Dato("Utente", Preferenze.utente(ctx)); Dato("Motore", if (vm.panoramica.dati?.motore == true) "attivo" else "non risponde"); Dato("App", "${BuildConfig.VERSION_NAME}, API ${Api.API}")
                    vm.panoramica.dati?.let { p -> Dato("Fonti", listOfNotNull("Copernicus".takeIf { p.copernicus }, "NASA FIRMS".takeIf { p.firms }, "Telegram".takeIf { p.telegram }).joinToString(", ").ifEmpty { "solo quelle libere" }) }
                    Spacer(Modifier.height(10.dp))
                    Tasto("Esci e scollega", icona = Icons.AutoMirrored.Outlined.Logout, colore = Tinta.pericolo) {
                        domanda.value = Domanda("Uscire?", "Il telefono si scollega dal server e le copie degli studi si cancellano da qui. Sul server non cambia niente.", "Esci") { vm.esci() }
                    }
                }
            }
        }
    }
}
