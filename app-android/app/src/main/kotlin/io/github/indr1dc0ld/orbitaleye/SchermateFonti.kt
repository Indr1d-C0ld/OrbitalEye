package io.github.indr1dc0ld.orbitaleye

import android.net.Uri
import android.webkit.WebView
import android.widget.MediaController
import android.widget.VideoView
import androidx.compose.foundation.Canvas
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.gestures.detectTapGestures
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.*
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.rotate
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import androidx.compose.ui.viewinterop.AndroidView
import kotlinx.coroutines.delay
import kotlinx.coroutines.launch
import org.json.JSONObject
import java.io.File
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.temporal.ChronoUnit

/** Quale area dello studio: quella intera o una delle sue zone. */
@Composable
fun SceltaZona(aree: List<AreaStudio>, scelta: String, cambia: (String) -> Unit) { if (aree.size > 1) FilaScorrevole { aree.forEach { a -> Gettone(a.nome.removePrefix("Zona: "), scelta == a.chiave) { cambia(a.chiave) } } } }

/** Un calcolo o una lettura chiesta adesso: attesa, errore, risultato. */
class Richiesta<T>(private val vm: Modello, private val giro: kotlinx.coroutines.CoroutineScope) {
    var stato by mutableStateOf<Carico<T>?>(null); private set
    private var lavoro: kotlinx.coroutines.Job? = null
    val inCorso get() = stato is Carico.Attesa
    fun chiedi(via: String, dati: JSONObject, da: (JSONObject) -> T) {
        lavoro?.cancel(); stato = Carico.Attesa
        lavoro = giro.launch { stato = try { Carico.Pronto(da(vm.api.scrivi(via, dati, paziente = true))) } catch (e: ApiErrore) { Carico.Guasto(e.message!!, e.codice) } }
    }
}
@Composable
fun <T> richiesta(vm: Modello): Richiesta<T> { val g = rememberCoroutineScope(); return remember { Richiesta(vm, g) } }

/* ------------------------------------------------------------------ passaggi dei satelliti */

@Composable
fun SchermataPassaggi(vm: Modello, id: Int) {
    val ctx = LocalContext.current; val s = vm.studio(id).dati; LaunchedEffect(id) { vm.studio(id).serve() }
    var area by rememberSaveable { mutableStateOf("study") }; var gruppi by rememberSaveable { mutableStateOf(listOf("free")) }; var giorni by rememberSaveable { mutableIntStateOf(5) }
    val r = richiesta<List<PassaggioFuturo>>(vm); val giro = rememberCoroutineScope()
    fun chiedi() = r.chiedi("passes", j("study_id" to id, "area" to area, "days" to giorni, "start_day" to 0, "groups" to gruppi)) { o -> o.arr("passes").oggetti().map(PassaggioFuturo::da) }
    LaunchedEffect(area, gruppi, giorni) { if (gruppi.isNotEmpty()) chiedi() }
    var ora by remember { mutableStateOf(Instant.now()) }; LaunchedEffect(Unit) { while (true) { delay(30_000); ora = Instant.now() } }
    Column(Modifier.fillMaxSize()) {
        Testata("Passaggi", { vm.indietro() }, s?.titolo, azioni = {
            Icona(Icons.Outlined.EventAvailable, "Metti nel calendario") { giro.launch { try { condividi(ctx, vm.api.file("passes", mapOf("study_id" to "$id", "area" to area), "passaggi.ics"), "text/calendar") } catch (e: ApiErrore) { vm.avviso(e.message!!) } } }
        })
        Column(Modifier.padding(12.dp, 8.dp), Arrangement.spacedBy(6.dp)) {
            SceltaZona(s?.aree.orEmpty(), area) { area = it }
            FilaScorrevole { listOf("free" to "Dati gratuiti", "optical" to "Commerciali ottici", "radar" to "Commerciali radar").forEach { (k, n) -> Gettone(n, k in gruppi) { gruppi = if (k in gruppi) gruppi - k else gruppi + k } } }
            FilaScorrevole { listOf(2, 5, 10).forEach { g -> Gettone("$g giorni", giorni == g) { giorni = g } } }
        }
        val c = r.stato
        if (gruppi.isEmpty()) Vuoto("Scegli almeno un gruppo di satelliti") else if (c == null) Attesa() else Esito(c, { chiedi() }) { tutti ->
            val v = tutti.filter { p -> istante(p.ora)?.isAfter(ora) == true }
            LazyColumn(contentPadding = marginiSopra(), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                if (v.isEmpty()) item { Vuoto("Nessun passaggio in questo periodo") }
                v.groupBy { istante(it.ora)!!.atZone(ZoneId.systemDefault()).toLocalDate() }.forEach { (g, passaggi) ->
                    item("g$g") { Titoletto(giornoLungo(g)) }
                    items(passaggi) { p ->
                        val t = istante(p.ora)!!; val min = ChronoUnit.MINUTES.between(ora, t)
                        Pannello(interno = 12.dp) {
                            Row(verticalAlignment = Alignment.CenterVertically) {
                                Column(Modifier.width(76.dp)) { Text(oraLocale(t), style = MaterialTheme.typography.headlineSmall, color = Tinta.ciano); Text(oraUtc(t), style = MaterialTheme.typography.labelSmall, color = Tinta.tenue) }
                                Column(Modifier.weight(1f).padding(end = 8.dp)) {
                                    Text(p.nome); Text(listOfNotNull(if (p.sensore == "optical") "ottico" else p.sensore, p.gsd?.let { decimale(it, if (it < 1) 2 else 0) + " m" }, "inclinato di ${p.inclinazione.toInt()}°", p.sole?.takeIf { p.sensore != "radar" }?.let { if (it < 0) "notte" else "sole a ${it.toInt()}°" }).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                                    if (min < 24 * 60) Text("fra " + if (min < 60) "$min min" else "${min / 60} h ${min % 60} min", style = MaterialTheme.typography.bodySmall, color = Tinta.ambra)
                                }
                                val (n, col) = when (p.certezza) { "planned" -> "prevista" to Tinta.verde; "likely" -> "probabile" to Tinta.ciano; "edge" -> "al bordo" to Tinta.ambra; else -> "possibile" to Tinta.tenue }
                                Targa(n, colore = col)
                            }
                        }
                    }
                }
                item { Text("Orbite CelesTrak, calcolate sul tuo server. I satelliti commerciali riprendono solo se qualcuno lo chiede.", style = MaterialTheme.typography.bodySmall, color = Tinta.spento) }
            }
        }
    }
}

/* ------------------------------------------------------------------ aerei */

/** Una mappa sopra e un pannello sotto; di lato sugli schermi larghi. */
@Composable
private fun ConMappa(vista: VistaMappa, tocco: (Offset) -> Unit, sopra: androidx.compose.ui.graphics.drawscope.DrawScope.(VistaMappa) -> Unit, sotto: @Composable () -> Unit) = BoxWithConstraints(Modifier.fillMaxSize()) {
    if (maxWidth >= 720.dp) Row(Modifier.fillMaxSize()) { Mappa(vista, Modifier.weight(1.3f).fillMaxHeight(), tocco = tocco, sopra = sopra); Box(Modifier.weight(1f)) { sotto() } }
    else Column(Modifier.fillMaxSize()) { Mappa(vista, Modifier.fillMaxWidth().weight(1f), tocco = tocco, sopra = sopra); Box(Modifier.weight(1f)) { sotto() } }
}

@Composable
fun SchermataAerei(vm: Modello, id: Int) {
    val ctx = LocalContext.current; val studio = vm.studio(id); val s = studio.dati; LaunchedEffect(id) { studio.serve() }
    val registro = vm.registroAerei(id); var area by rememberSaveable { mutableStateOf("study") }; var margine by rememberSaveable { mutableIntStateOf(10_000) }
    var adesso by rememberSaveable { mutableStateOf(true) }; var scelto by rememberSaveable { mutableStateOf("") }; var militari by rememberSaveable { mutableStateOf(false) }
    val r = richiesta<Pair<Riquadro?, List<Aereo>>>(vm); var visti by remember { mutableStateOf<Pair<Riquadro?, List<Aereo>>?>(null) }
    val vista = remember { VistaMappa(vm.mappa.x, vm.mappa.y, vm.mappa.z) }
    fun chiedi() = r.chiedi("aircraft", j("study_id" to id, "area" to area, "margin_m" to margine)) { o -> riquadro(o, "bbox") to o.arr("aircraft").oggetti().map(Aereo::da).sortedWith(compareBy({ !it.militare }, { it.aTerra }, { it.nome })) }
    LaunchedEffect(area, margine) { chiedi() }
    // Finche' si guarda si aggiorna da se', ma non piu' spesso di quanto la fonte chieda.
    LaunchedEffect(area, margine, adesso) { while (adesso) { delay(20_000); if (vm.inVista && !r.inCorso) chiedi() } }
    LaunchedEffect(r.stato) { r.stato?.dati()?.let { n -> val primo = visti?.first != n.first; visti = n; if (primo) n.first?.let { vista.inquadra(it, .95) } } }
    LaunchedEffect(adesso) { if (!adesso) registro.serve() }
    Column(Modifier.fillMaxSize()) {
        Testata("Aerei", { vm.indietro() }, s?.titolo, azioni = { if (r.inCorso) CircularProgressIndicator(Modifier.padding(12.dp).size(20.dp), strokeWidth = 2.dp) else Icona(Icons.Outlined.Refresh, "Aggiorna") { chiedi() } })
        FilaScorrevole(Modifier.padding(vertical = 6.dp), 12.dp) {
            Gettone("Adesso", adesso) { adesso = true }; Gettone("Registro", !adesso) { adesso = false }
            if (adesso) listOf(0 to "Solo l'area", 10_000 to "+10 km", 30_000 to "+30 km", 100_000 to "+100 km").forEach { (m, n) -> Gettone(n, margine == m) { margine = m } } else Gettone("Militari", militari) { militari = !militari }
        }
        if (adesso) Column { Box(Modifier.padding(horizontal = 12.dp)) { SceltaZona(s?.aree.orEmpty(), area) { area = it } }
            val v = visti?.second.orEmpty().filter { it.lat != null }
            ConMappa(vista, { o -> scelto = v.map { it to (vista.aSchermo(it.lon!!, it.lat!!) - o).getDistance() }.filter { it.second < 70 }.minByOrNull { it.second }?.first?.hex ?: "" }, { m ->
                visti?.first?.let { riquadroMappa(m, it, Tinta.cianoTenue, .03f, 1f) }; s?.area?.let { riquadroMappa(m, it, Tinta.ambra, .06f) }
                v.forEach { a -> val o = m.aSchermo(a.lon!!, a.lat!!); val c = if (a.militare) Tinta.magenta else if (a.aTerra) Tinta.tenue else Tinta.ciano
                    if (a.hex == scelto) drawCircle(c, 18 * density, o, style = Stroke(1.6f * density))
                    freccia(o, (a.rotta ?: 0.0).toFloat(), c); if (a.hex == scelto || v.size < 12) etichetta(a.nome, o + Offset(12 * density, -8 * density), c, 11f) }
            }) {
                val errore = r.stato as? Carico.Guasto
                LazyColumn(contentPadding = marginiSopra(), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    if (errore != null) item { Text(errore.messaggio, color = Tinta.ambra) }
                    if (visti == null && errore == null) item { Attesa(testo = "Chiedo chi c'è sopra l'area…") }
                    if (visti != null && v.isEmpty()) item { Vuoto("Nessun aereo adesso", "Si vedono solo quelli con il transponder acceso.", Icons.Outlined.Flight) }
                    items(v.sortedByDescending { it.hex == scelto }, { it.hex }) { a -> RigaAereo(a, a.hex == scelto) { scelto = a.hex; vista.vai(Punto(a.lat!!, a.lon!!), maxOf(vista.z, 11.0)) } }
                    item { Sorveglia(vm, id, "aircraft", area, margine, s?.aerei, "Il server annota chi passa ogni 15 minuti e avvisa per i velivoli militari o insoliti.") { studio.aggiorna(); registro.aggiorna() } }
                    item { Text("Dati ADS-B: adsb.lol e altri ricevitori volontari", style = MaterialTheme.typography.bodySmall, color = Tinta.spento) }
                }
            }
        } else Elenco(registro, marginiSopra()) { g ->
            val v = g.righe.filter { !militari || it.militare }
            item { Sorveglia(vm, id, "aircraft", area, margine, g.sorveglianza, "Il server annota chi passa ogni 15 minuti.") { studio.aggiorna(); registro.aggiorna() } }
            if (v.isEmpty()) item { Vuoto("Registro vuoto", "Si riempie quando la sorveglianza è attiva.", Icons.Outlined.FlightTakeoff) } else item { Text(quanti(g.totale, "passaggio registrato", "passaggi registrati"), color = Tinta.tenue) }
            items(v) { a -> RigaAereo(a, false) { apriPagina(ctx, "https://globe.adsb.lol/?icao=${a.hex}") } }
        }
    }
}

private fun androidx.compose.ui.graphics.drawscope.DrawScope.freccia(o: Offset, gradi: Float, c: Color) = rotate(gradi, o) {
    val p = Path().apply { moveTo(o.x, o.y - 9 * density); lineTo(o.x + 6 * density, o.y + 7 * density); lineTo(o.x, o.y + 3 * density); lineTo(o.x - 6 * density, o.y + 7 * density); close() }
    drawPath(p, Tinta.vuoto, style = Stroke(3 * density)); drawPath(p, c)
}

@Composable
private fun RigaAereo(a: Aereo, scelto: Boolean, onClick: () -> Unit) = Pannello(interno = 12.dp, bordo = if (scelto) Tinta.ciano else Tinta.filo, onClick = onClick) {
    Row(verticalAlignment = Alignment.CenterVertically) { Text(a.nome, Modifier.weight(1f), style = MaterialTheme.typography.titleMedium); if (a.militare) Targa("militare", colore = Tinta.magenta); if (a.aTerra) Targa("a terra", Modifier.padding(start = 6.dp), Tinta.tenue) }
    Text(listOfNotNull(a.descrizione ?: a.tipo, a.operatore, a.matricola?.takeIf { it != a.nome }).joinToString(" · ").ifEmpty { "tipo ignoto" }, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
    Text(listOfNotNull(a.quotaM?.takeIf { !a.aTerra }?.let { "${numero((it / 10).toInt() * 10)} m" }, a.velocita?.let { "${it.toInt()} km/h" }, a.rotta?.let { "verso ${Geo.rosa(it)}" }, a.quando?.let { quando(it) }).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.ciano)
}

/** Accende o spegne la sorveglianza di una fonte sull'area scelta. */
@Composable
private fun Sorveglia(vm: Modello, id: Int, tipo: String, area: String, margine: Int, w: Sorveglianza?, testo: String, cambiata: () -> Unit) = Pannello(bordo = if (w != null) Tinta.verde.copy(alpha = .5f) else Tinta.filo) {
    Interruttore("Sorveglia", if (w == null) testo else "${w.area} · ultima lettura ${if (w.ultima == null) "mai" else quando(w.ultima)}", w != null) { si ->
        vm.fai("source_watch", if (si) j("study_id" to id, "kind" to tipo, "area" to area, "margin_m" to margine) else j("study_id" to id, "kind" to tipo), if (si) "POST" else "DELETE") { cambiata() }
    }
    w?.errore?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.pericolo) }
}

/* ------------------------------------------------------------------ punti di calore */

@Composable
fun SchermataCalore(vm: Modello, id: Int) {
    val ctx = LocalContext.current; val studio = vm.studio(id); val s = studio.dati; val c = vm.calore(id); LaunchedEffect(id) { studio.serve(); c.serve() }
    var area by rememberSaveable { mutableStateOf("study") }; var margine by rememberSaveable { mutableIntStateOf(5_000) }; var giorni by rememberSaveable { mutableIntStateOf(7) }; var scelto by rememberSaveable { mutableIntStateOf(-1) }
    val r = richiesta<Int>(vm); val vista = remember { VistaMappa(vm.mappa.x, vm.mappa.y, vm.mappa.z) }
    LaunchedEffect(s?.area) { s?.area?.let { vista.inquadra(it, .6) } }
    LaunchedEffect(r.stato) { r.stato?.dati()?.let { n -> c.aggiorna(); vm.avviso(if (n == 0) "Nessun punto di calore nel periodo." else quanti(n, "punto di calore", "punti di calore") + " nel periodo.") } }
    val luoghi = c.dati?.luoghi.orEmpty()
    Column(Modifier.fillMaxSize()) {
        Testata("Punti di calore", { vm.indietro() }, s?.titolo)
        ConMappa(vista, { o -> scelto = luoghi.withIndex().map { (i, l) -> i to (vista.aSchermo(l.p) - o).getDistance() }.filter { it.second < 70 }.minByOrNull { it.second }?.first ?: -1 }, { m ->
            s?.area?.let { riquadroMappa(m, it, Tinta.cianoTenue, .04f) }
            luoghi.forEachIndexed { i, l -> val o = m.aSchermo(l.p); val g = (5 + kotlin.math.sqrt(l.potenza).coerceIn(0.0, 14.0)).toFloat(); drawCircle(Tinta.ambra.copy(alpha = .3f), g * 1.7f * density, o); puntoMappa(o, if (i == scelto) Color.White else Tinta.ambra, g * .6f) }
        }) {
            LazyColumn(contentPadding = marginiSopra(), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                item { SceltaZona(s?.aree.orEmpty(), area) { area = it } }
                item { FilaScorrevole { listOf(1, 3, 7, 30, 90).forEach { g -> Gettone(if (g == 1) "oggi" else "$g giorni", giorni == g) { giorni = g } }; listOf(0 to "solo l'area", 5_000 to "+5 km", 20_000 to "+20 km").forEach { (m, n) -> Gettone(n, margine == m) { margine = m } } } }
                item { Tasto(if (r.inCorso) "Leggo…" else "Leggi da NASA FIRMS", icona = Icons.Outlined.LocalFireDepartment, attivo = !r.inCorso) { r.chiedi("hotspots", j("study_id" to id, "area" to area, "margin_m" to margine, "days" to giorni)) { it.int("found") } } }
                (r.stato as? Carico.Guasto)?.let { e -> item { Text(e.messaggio, color = Tinta.ambra) } }
                item { Sorveglia(vm, id, "hotspots", area, margine, c.dati?.sorveglianza, "Il server controlla più volte al giorno e avvisa quando compare un punto nuovo.") { c.aggiorna(); studio.aggiorna() } }
                when (val x = c.stato) {
                    is Carico.Pronto -> if (luoghi.isEmpty()) item { Vuoto("Nessun punto salvato", "I satelliti vedono fiamme e superfici roventi: incendi, ma anche torce, fornaci e vulcani.", Icons.Outlined.LocalFireDepartment) }
                    is Carico.Guasto -> item { Text(x.messaggio, color = Tinta.ambra) }
                    is Carico.Attesa -> item { Attesa() }
                }
                items(luoghi.withIndex().toList().sortedByDescending { it.index == scelto }) { (i, l) ->
                    val t = Geo.testo(l.p, Preferenze.coordinate)
                    Pannello(interno = 12.dp, bordo = if (i == scelto) Tinta.ambra else Tinta.filo, onLungo = { copiaTesto(ctx, "Coordinate", t) }, onClick = { scelto = i; vista.vai(l.p, maxOf(vista.z, 13.0)) }) {
                        Text(t); Text("${quanti(l.quanti, "rilevamento", "rilevamenti")} in ${quanti(l.giorni, "giorno", "giorni")} · ${decimale(l.potenza)} MW" + (l.ultimo?.let { " · ultimo ${quando(it)}" } ?: ""), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                        if (l.giorni >= 5) Text("Si ripete da giorni: probabilmente un impianto, non un incendio.", style = MaterialTheme.typography.bodySmall, color = Tinta.ambra)
                    }
                }
            }
        }
    }
}

/* ------------------------------------------------------------------ navi */

@Composable
fun SchermataCercaNavi(vm: Modello, id: Int) {
    val s = vm.studio(id).dati; LaunchedEffect(id) { vm.studio(id).serve() }
    var area by rememberSaveable { mutableStateOf("study") }; var margine by rememberSaveable { mutableIntStateOf(0) }; var quando by rememberSaveable { mutableStateOf<String?>(null) }
    val r = richiesta<JSONObject>(vm)
    fun chiedi() = r.chiedi("ships", j("study_id" to id, "area" to area, "margin_m" to margine).apply { quando?.let { put("when", it) } }) { it.obj("plan") }
    LaunchedEffect(area, margine, quando) { chiedi() }
    Column(Modifier.fillMaxSize()) {
        Testata("Cerca navi", { vm.indietro() }, s?.titolo)
        LazyColumn(Modifier.weight(1f), contentPadding = PaddingValues(12.dp), verticalArrangement = Arrangement.spacedBy(10.dp)) {
            item { Text("Il radar di Sentinel-1 vede gli scafi di metallo sull'acqua, di notte e sotto le nuvole. Trova bene le navi oltre i 25-30 m; vicino a riva può confonderle con moli e boe.", color = Tinta.tenue) }
            item { SceltaZona(s?.aree.orEmpty(), area) { area = it; quando = null } }
            item { FilaScorrevole { listOf(0 to "Solo l'area", 2_000 to "+2 km", 5_000 to "+5 km", 10_000 to "+10 km").forEach { (m, n) -> Gettone(n, margine == m) { margine = m; quando = null } } } }
            item {
                val c = r.stato
                if (c == null) Attesa() else Esito(c, { chiedi() }) { p ->
                    Pannello {
                        Dato("Passaggio", quando(p.obj("pass").strN("datetime"))); Dato("Costo", "circa ${decimale(p.dbl("units"))} unità Copernicus")
                        val altri = p.arr("choices").oggetti().mapNotNull { it.strN("datetime") }
                        if (altri.size > 1) { Titoletto("Quale passaggio"); FilaScorrevole { altri.forEachIndexed { i, t -> Gettone(quando(t), if (quando == null) i == 0 else quando == t) { quando = t } } } }
                    }
                }
            }
        }
        Barra { Tasto("Cerca", Modifier.weight(1f), Icons.Outlined.Radar, true, r.stato is Carico.Pronto) { vm.avvia("ships", j("study_id" to id, "area" to area, "margin_m" to margine).apply { quando?.let { put("when", it) } }) { vm.indietro() } } }
    }
}

@Composable
fun SchermataNavi(vm: Modello, id: Int) {
    val ctx = LocalContext.current; val giro = rememberCoroutineScope(); val r = vm.navi(id); LaunchedEffect(id) { r.serve() }
    var scelta by rememberSaveable { mutableIntStateOf(-1) }; val vista = remember { VistaMappa(vm.mappa.x, vm.mappa.y, vm.mappa.z) }; val n = r.dati
    LaunchedEffect(n?.bbox) { n?.bbox?.let { vista.inquadra(it, .95) } }
    Column(Modifier.fillMaxSize()) {
        Testata("Navi", { vm.indietro() }, n?.let { "${it.area} · ${quando(it.passaggio)}" }, azioni = {
            Icona(Icons.Outlined.Share, "Condividi come KML", attiva = n != null) { giro.launch { try { condividi(ctx, vm.api.file("ships", mapOf("id" to "$id", "format" to "kml"), "navi_$id.kml"), "application/vnd.google-earth.kml+xml") } catch (e: ApiErrore) { vm.avviso(e.message!!) } } }
        })
        FasciaCopia(r.stato.salvata())
        Esito(r.stato, { r.aggiorna() }) { v ->
            ConMappa(vista, { o -> scelta = v.navi.withIndex().map { (i, x) -> i to (vista.aSchermo(x.p) - o).getDistance() }.filter { it.second < 70 }.minByOrNull { it.second }?.first ?: -1 }, { m ->
                v.bbox?.let { riquadroMappa(m, it, Tinta.cianoTenue, .03f, 1f) }
                v.navi.forEachIndexed { i, x -> puntoMappa(m.aSchermo(x.p), if (i == scelta) Color.White else if (x.fissa) Tinta.spento else if (x.vicinoRiva) Tinta.ambra else Color(0xFF6FB7FF), if (i == scelta) 8f else 5f) }
            }) {
                LazyColumn(contentPadding = marginiSopra(), verticalArrangement = Arrangement.spacedBy(8.dp)) {
                    item { Text(v.riassunto); Text("Blu in acqua aperta, giallo vicino a riva (meno certe), grigio ferme da mesi: boe, piattaforme, moli.", Modifier.padding(top = 4.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
                    items(v.navi.withIndex().toList().sortedWith(compareByDescending<IndexedValue<Nave>> { it.index == scelta }.thenByDescending { it.value.lunga ?: 0.0 })) { (i, x) ->
                        val t = Geo.testo(x.p, Preferenze.coordinate)
                        Pannello(interno = 12.dp, bordo = if (i == scelta) Tinta.ciano else Tinta.filo, onLungo = { copiaTesto(ctx, "Coordinate", t) }, onClick = { scelta = i; vista.vai(x.p, maxOf(vista.z, 14.0)) }) {
                            Text(x.lunga?.let { "Circa ${decimale(it, 0)} m" + (x.larga?.let { l -> " × ${decimale(l, 0)} m" } ?: "") } ?: "Dimensione ignota"); Text(listOfNotNull(t, "fissa".takeIf { x.fissa }, "vicino a riva".takeIf { x.vicinoRiva }).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                        }
                    }
                }
            }
        }
    }
}

/* ------------------------------------------------------------------ serie Sentinel */

@Composable
fun NuovaSerie(vm: Modello, s: Studio) {
    var aperta by remember { mutableStateOf(false) }
    Tasto("Nuova serie Sentinel", icona = Icons.AutoMirrored.Outlined.ShowChart) { aperta = true }
    if (!aperta) return
    var area by remember { mutableStateOf(s.aree.first().chiave) }; var s2 by remember { mutableStateOf(true) }; var s1 by remember { mutableStateOf(false) }; var anni by remember { mutableIntStateOf(2) }; var guarda by remember { mutableStateOf(true) }
    val stima = richiesta<Double>(vm); val sensori = listOfNotNull("s2".takeIf { s2 }, "s1".takeIf { s1 })
    LaunchedEffect(area, s2, s1, anni) { if (sensori.isNotEmpty()) stima.chiedi("series", j("action" to "estimate", "study_id" to s.id, "area" to area, "sensors" to sensori, "years" to anni)) { it.dbl("units") } }
    Dialogo("Nuova serie", { aperta = false }, "Avvia", sensori.isNotEmpty() && stima.stato is Carico.Pronto, onConferma = { aperta = false; vm.avvia("series", j("study_id" to s.id, "area" to area, "sensors" to sensori, "years" to anni, "watch" to guarda, "sensitivity" to "normal")) }) {
        Text("Il valore medio dell'area a ogni passaggio, e un avviso quando esce dal suo solito.", color = Tinta.tenue)
        SceltaZona(s.aree, area) { area = it }
        Interruttore("Sentinel-2, ottico", "Vegetazione, acqua, umidità, bruciato", s2) { s2 = it }; Interruttore("Sentinel-1, radar", "Edifici e superfici, anche con le nuvole", s1) { s1 = it }
        FilaScorrevole { listOf(1, 2, 3, 5).forEach { a -> Gettone(quanti(a, "anno", "anni"), anni == a) { anni = a } } }
        Interruttore("Sorveglia", "Aggiunge i passaggi nuovi e avvisa delle anomalie", guarda) { guarda = it }
        when (val c = stima.stato) { is Carico.Pronto -> Text("Costo: circa ${decimale(c.v)} unità Copernicus, una volta sola", color = Tinta.ciano); is Carico.Guasto -> Text(c.messaggio, color = Tinta.ambra); else -> Text("Calcolo il costo…", color = Tinta.tenue) }
    }
}

@Composable
fun SchermataSerie(vm: Modello, id: Int) {
    val r = vm.serie(id)
    Column(Modifier.fillMaxSize()) {
        Testata(r.dati?.nome ?: "Serie", { vm.indietro() }, r.dati?.let { Geo.superficie(it.kmq * 1e6) })
        Elenco(r, marginiSopra()) { s ->
            item { Pannello {
                Interruttore("Sorveglia", "Aggiunge i passaggi nuovi e avvisa delle anomalie", s.sorvegliata) { v -> vm.fai("series", j("action" to "watch", "id" to id, "watch" to v, "sensitivity" to s.sensibilita)) { r.aggiorna() } }
                if (s.sorvegliata) FilaScorrevole { listOf("low" to "solo grandi anomalie", "normal" to "normale", "high" to "sensibile").forEach { (k, n) -> Gettone(n, s.sensibilita == k) { vm.fai("series", j("action" to "watch", "id" to id, "watch" to true, "sensitivity" to k)) { r.aggiorna() } } } }
            } }
            if (s.eventi.isNotEmpty()) { item { Titoletto("Anomalie") }; items(s.eventi.take(12)) { (t, aperta) -> Pannello(interno = 12.dp, bordo = if (aperta) Tinta.magenta.copy(alpha = .6f) else Tinta.filo) { Text(t); Text(if (aperta) "ancora in corso all'ultimo passaggio" else "rientrata", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) } } }
            if (s.tracce.isEmpty()) item { Vuoto("Ancora nessun valore", "La raccolta è in corso, o nessun passaggio era utilizzabile.", Icons.AutoMirrored.Outlined.ShowChart) }
            items(s.tracce, { "${it.metrica}${it.orbita}" }) { Grafico(it) }
        }
    }
}

/** I valori nel tempo, con la fascia del solito e i punti fuori posto. Un tocco legge il punto piu' vicino. */
@Composable
private fun Grafico(t: Traccia) {
    val (nome, misura, unita) = SerieAperta.METRICHE[t.metrica] ?: Triple(t.metrica, "", "")
    val k = if (unita == "%") 100.0 else 1.0; val cifre = if (unita.isEmpty()) 2 else 1
    var scelto by remember { mutableIntStateOf(-1) }
    val giorni = remember(t) { t.punti.map { runCatching { LocalDate.parse(it.data.take(10)).toEpochDay() }.getOrDefault(0L) } }
    val minimo = remember(t) { t.punti.minOfOrNull { minOf(it.valore, it.basso ?: it.valore) } ?: 0.0 }; val massimo = remember(t) { t.punti.maxOfOrNull { maxOf(it.valore, it.alto ?: it.valore) } ?: 1.0 }
    Pannello {
        Row(verticalAlignment = Alignment.Bottom) { Text(nome, style = MaterialTheme.typography.titleLarge, color = Tinta.ciano); Text("  $misura" + (t.orbita?.takeIf { it > 0 }?.let { ", orbita $it" } ?: ""), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
        val p = t.punti.getOrNull(scelto) ?: t.punti.lastOrNull()
        if (p != null) Text("${data(p.data)}: ${decimale(p.valore * k, cifre)} $unita" + (if (p.basso != null && p.alto != null) " · di solito ${decimale(p.basso * k, cifre)} – ${decimale(p.alto * k, cifre)}" else "") + when { p.segno > 0 -> " · sopra il solito"; p.segno < 0 -> " · sotto il solito"; else -> "" }, style = MaterialTheme.typography.bodySmall, color = if (p.segno != 0) Tinta.magenta else Tinta.testo)
        if (t.punti.size < 2) return@Pannello
        val a = giorni.first(); val b = giorni.last().coerceAtLeast(a + 1); val alto = (massimo - minimo).takeIf { it > 1e-9 } ?: 1.0
        Canvas(Modifier.fillMaxWidth().height(170.dp).padding(top = 8.dp).semantics { contentDescription = "Grafico di $nome dal ${data(t.punti.first().data)} al ${data(t.punti.last().data)}" }.pointerInput(t) {
            detectTapGestures { o -> val g = a + (o.x / size.width * (b - a)); scelto = giorni.indices.minBy { kotlin.math.abs(giorni[it] - g) } }
        }) {
            val sotto = 18 * density; val h = size.height - sotto - 6 * density
            fun x(i: Int) = (giorni[i] - a).toFloat() / (b - a) * size.width
            fun y(v: Double) = 6 * density + ((massimo - v) / alto).toFloat() * h
            for (q in 0..2) { val v = minimo + alto * q / 2; drawLine(Tinta.filo, Offset(0f, y(v)), Offset(size.width, y(v)), density); etichetta(decimale(v * k, cifre) + unita, Offset(2 * density, y(v) - 3 * density), Tinta.tenue, 10f) }
            val attesi = t.punti.indices.filter { t.punti[it].basso != null && t.punti[it].alto != null }
            if (attesi.size > 1) drawPath(Path().apply { attesi.forEachIndexed { n, i -> if (n == 0) moveTo(x(i), y(t.punti[i].alto!!)) else lineTo(x(i), y(t.punti[i].alto!!)) }; attesi.reversed().forEach { lineTo(x(it), y(t.punti[it].basso!!)) }; close() }, Tinta.cianoTenue.copy(alpha = .22f))
            drawPath(Path().apply { t.punti.forEachIndexed { i, q -> if (i == 0) moveTo(x(i), y(q.valore)) else lineTo(x(i), y(q.valore)) } }, Tinta.ciano, style = Stroke(1.4f * density))
            t.punti.forEachIndexed { i, q -> if (q.segno != 0) { drawCircle(Tinta.vuoto, 5 * density, Offset(x(i), y(q.valore))); drawCircle(Tinta.magenta, 3.6f * density, Offset(x(i), y(q.valore))) } }
            if (scelto in t.punti.indices) { drawLine(Tinta.testo.copy(alpha = .5f), Offset(x(scelto), 0f), Offset(x(scelto), h + 6 * density), density); drawCircle(Color.White, 4 * density, Offset(x(scelto), y(t.punti[scelto].valore))) }
            val da = LocalDate.ofEpochDay(a); val fino = LocalDate.ofEpochDay(b)
            (da.year + 1..fino.year).forEach { anno -> val q = (LocalDate.of(anno, 1, 1).toEpochDay() - a).toFloat() / (b - a) * size.width; drawLine(Tinta.filoForte, Offset(q, 0f), Offset(q, size.height - sotto), density); etichetta("$anno", Offset(q + 4 * density, size.height - 4 * density), Tinta.tenue, 11f) }
        }
    }
}

/* ------------------------------------------------------------------ animazioni e rapporti */

@Composable
fun SchermataAnimazione(vm: Modello, id: Int, titolo: String) {
    val ctx = LocalContext.current; val giro = rememberCoroutineScope()
    var giri by remember { mutableIntStateOf(0) }
    val f by produceState<Carico<File>>(Carico.Attesa, id, giri) { value = Carico.Attesa; value = try { Carico.Pronto(vm.api.file("animations", mapOf("id" to "$id", "file" to "mp4"), "animazione_$id.mp4")) } catch (e: ApiErrore) { Carico.Guasto(e.message!!, e.codice) } }
    Column(Modifier.fillMaxSize()) {
        Testata(titolo.ifEmpty { "Animazione" }, { vm.indietro() }, azioni = {
            Icona(Icons.Outlined.GifBox, "Condividi come GIF") { giro.launch { try { condividi(ctx, vm.api.file("animations", mapOf("id" to "$id", "file" to "gif"), "animazione_$id.gif"), "image/gif") } catch (e: ApiErrore) { vm.avviso(e.message!!) } } }
            Icona(Icons.Outlined.Share, "Condividi il video", attiva = f is Carico.Pronto) { f.dati()?.let { condividi(ctx, it, "video/mp4") } }
        })
        Box(Modifier.fillMaxSize().background(Color.Black), Alignment.Center) {
            Esito(f, { giri++ }) { video ->
                AndroidView({ c -> VideoView(c).apply { val m = MediaController(c); m.setAnchorView(this); setMediaController(m); setOnPreparedListener { it.isLooping = true; start() }; setVideoURI(Uri.fromFile(video)) } }, Modifier.fillMaxWidth())
            }
        }
    }
}

/** Il rapporto e' una pagina intera, immagini comprese: si legge senza rete e senza script. */
@Composable
fun SchermataRapporto(vm: Modello, id: Int, titolo: String) {
    val ctx = LocalContext.current; var giri by remember { mutableIntStateOf(0) }
    val f by produceState<Carico<File>>(Carico.Attesa, id, giri) { value = Carico.Attesa; value = try { Carico.Pronto(vm.api.file("reports", mapOf("id" to "$id"), "rapporto_$id.html")) } catch (e: ApiErrore) { Carico.Guasto(e.message!!, e.codice) } }
    Column(Modifier.fillMaxSize()) {
        Testata(titolo.ifEmpty { "Rapporto" }, { vm.indietro() }, azioni = { Icona(Icons.Outlined.Share, "Condividi il rapporto", attiva = f is Carico.Pronto) { f.dati()?.let { condividi(ctx, it, "text/html") } } })
        Esito(f, { giri++ }) { pagina ->
            AndroidView({ c -> WebView(c).apply {
                settings.apply { javaScriptEnabled = false; allowFileAccess = false; allowContentAccess = false; blockNetworkLoads = true; builtInZoomControls = true; displayZoomControls = false; useWideViewPort = true; loadWithOverviewMode = true }
                loadDataWithBaseURL(null, pagina.readText(), "text/html", "utf-8", null)
            } }, Modifier.fillMaxSize().navigationBarsPadding().clipToBounds(), onRelease = { it.destroy() })
        }
    }
}
