package io.github.indr1dc0ld.orbitaleye

import android.Manifest
import android.annotation.SuppressLint
import android.content.Context
import android.content.pm.PackageManager
import android.graphics.BitmapFactory
import android.graphics.Bitmap
import android.location.Location
import android.location.LocationManager
import android.net.Uri
import android.os.Build
import android.os.CancellationSignal
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.result.PickVisualMediaRequest
import androidx.activity.result.contract.ActivityResultContracts
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.*
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.platform.LocalDensity
import androidx.compose.ui.platform.LocalSoftwareKeyboardController
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.dp
import androidx.core.content.ContextCompat
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.launch
import kotlinx.coroutines.withContext
import java.io.File
import java.time.LocalDate

/* ------------------------------------------------------------------ elenco degli studi */

@Composable
fun SchermataStudi(vm: Modello) {
    var testo by rememberSaveable { mutableStateOf("") }
    Column(Modifier.fillMaxSize()) {
        Testata("Studi", azioni = { Icona(Icons.Outlined.Add, "Nuovo studio", colore = Tinta.ciano) { vm.apri("nuovo") } })
        Campo(testo, { testo = it }, "Filtra", Modifier.padding(horizontal = 12.dp, vertical = 6.dp), tastiera = KeyboardOptions(imeAction = ImeAction.Done),
            coda = { if (testo.isNotEmpty()) Icona(Icons.Outlined.Close, "Togli il filtro") { testo = "" } })
        Elenco(vm.studi, PaddingValues(12.dp, 4.dp, 12.dp, 12.dp)) { tutti ->
            val v = testo.trim().let { q -> if (q.isEmpty()) tutti else tutti.filter { it.titolo.contains(q, true) || it.luogo?.contains(q, true) == true || it.note?.contains(q, true) == true } }
            if (v.isEmpty()) item { Vuoto(if (tutti.isEmpty()) "Nessuno studio" else "Nessun risultato", if (tutti.isEmpty()) "Uno studio raccoglie riprese, confronti e sorveglianze della stessa area." else "", Icons.Outlined.FolderOpen, if (tutti.isEmpty()) "Crea il primo" else null) { vm.apri("nuovo") } }
            items(v, { it.id }) { RigaStudio(vm, it) }
        }
    }
}

@Composable
fun RigaStudio(vm: Modello, s: VoceStudio) = Pannello(interno = 0.dp, onClick = { vm.apri("studio", s.id) }) {
    Row(Modifier.height(IntrinsicSize.Min)) {
        Miniatura(vm, s.copertina, null, Modifier.width(96.dp).fillMaxHeight().heightIn(min = 96.dp), grande = 256)
        Column(Modifier.weight(1f).padding(12.dp)) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Text(s.titolo, Modifier.weight(1f), style = MaterialTheme.typography.titleMedium, maxLines = 2, overflow = TextOverflow.Ellipsis)
                if (s.avvisi > 0) Badge(containerColor = Tinta.magenta, contentColor = Tinta.vuoto) { Text("${s.avvisi}") }
                if (s.id in vm.tenuti) Icon(Icons.Outlined.DownloadDone, "sul telefono", Modifier.padding(start = 6.dp).size(18.dp), tint = Tinta.verde)
            }
            s.luogo?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 1, overflow = TextOverflow.Ellipsis) }
            Text(listOfNotNull(quanti(s.riprese, "ripresa", "riprese"), quanti(s.confronti, "confronto", "confronti"), s.sorveglianze.takeIf { it > 0 }?.let { quanti(it, "sorveglianza", "sorveglianze") }).joinToString(" · "),
                Modifier.padding(top = 4.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
            if (s.ultima != null) Text("Ultima ripresa ${data(s.ultima)}", style = MaterialTheme.typography.bodySmall, color = Tinta.ciano)
        }
    }
}

/* ------------------------------------------------------------------ nuovo studio */

/** [extra]: «ovest,sud,est,nord» se l'area viene gia' dalla mappa. */
@Composable
fun SchermataNuovoStudio(vm: Modello, extra: String) {
    var titolo by rememberSaveable { mutableStateOf("") }; var luogo by rememberSaveable { mutableStateOf("") }; var note by rememberSaveable { mutableStateOf("") }
    val area = remember { mutableStateOf(daTesto(extra)) }; var salva by remember { mutableStateOf(false) }
    val vista = remember { VistaMappa(vm.mappa.x, vm.mappa.y, vm.mappa.z).also { v -> area.value?.let { v.inquadra(it, .5) } } }
    Column(Modifier.fillMaxSize().imePadding()) {
        Testata("Nuovo studio", { vm.indietro() })
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(12.dp), Arrangement.spacedBy(10.dp)) {
            Campo(titolo, { titolo = it }, "Titolo"); Campo(luogo, { luogo = it }, "Luogo (facoltativo)"); Campo(note, { note = it }, "Note (facoltative)", righe = 2)
            Titoletto("Area")
            MappaArea(vista, area, Modifier.fillMaxWidth().height(340.dp))
        }
        Barra {
            Tasto(if (salva) "Un momento…" else "Crea lo studio", Modifier.weight(1f), pieno = true, attivo = titolo.isNotBlank() && !salva) {
                salva = true
                vm.fai("studies", j("title" to titolo.trim(), "area_name" to luogo.trim(), "notes" to note.trim()).apply { area.value?.let { put("bbox", org.json.JSONArray(it.lista())) } }, errore = { salva = false; vm.avviso(it.message!!) }) { o ->
                    vm.studi.aggiorna(); vm.panoramica.aggiorna(); vm.indietro(); vm.apri("studio", o.int("id"))
                    if (area.value != null) vm.apri("scarica", o.int("id"))
                }
            }
        }
    }
}

fun daTesto(s: String): Riquadro? = s.split(',').mapNotNull { it.toDoubleOrNull() }.takeIf { it.size == 4 }?.let { Riquadro(it[0], it[1], it[2], it[3]) }?.takeIf { it.valido }

/** La barra dei comandi in fondo a una schermata. */
@Composable
fun Barra(contenuto: @Composable RowScope.() -> Unit) = Column(Modifier.background(Tinta.pannello)) {
    HorizontalDivider(color = Tinta.filoForte)
    Row(Modifier.fillMaxWidth().navigationBarsPadding().padding(12.dp, 8.dp), Arrangement.spacedBy(10.dp), Alignment.CenterVertically, contenuto)
}

/** La mappa con cui si sceglie un'area: si trascinano gli angoli; un tocco la porta li'. */
@Composable
fun MappaArea(vista: VistaMappa, area: MutableState<Riquadro?>, modifier: Modifier = Modifier, altre: List<Riquadro> = emptyList()) {
    val ctx = LocalContext.current
    val densita = LocalDensity.current.density
    val scelta = remember(vista) { SceltaArea(vista, densita, area) }
    fun attorno(p: Punto) { val lato = area.value?.let { r -> kotlin.math.sqrt(r.kmq) * 1000 } ?: (vista.metriPixel * minOf(vista.schermo.width, vista.schermo.height) * .5); area.value = Riquadro.attorno(p, lato.coerceIn(100.0, 60_000.0)) }
    Box(modifier.border(1.dp, Tinta.filoForte)) {
        Mappa(vista, Modifier.fillMaxSize(), tocco = { attorno(vista.punto(it)) }, trascina = { scelta }) { v ->
            altre.forEach { riquadroMappa(v, it, Tinta.ambra, .04f) }
            area.value?.let { areaScelta(v, scelta, it) }
        }
        Column(Modifier.align(Alignment.TopEnd).padding(6.dp), Arrangement.spacedBy(6.dp)) {
            TastoMappa(if (Preferenze.sfondo == "strade") Icons.Outlined.SatelliteAlt else Icons.Outlined.Map, "Cambia lo sfondo") { Preferenze.sfondo(ctx, if (Preferenze.sfondo == "strade") "satellite" else "strade") }
            TastoMappa(Icons.Outlined.Add, "Ingrandisci") { vista.muovi(Offset(vista.schermo.width / 2, vista.schermo.height / 2), Offset.Zero, 2f) }
            TastoMappa(Icons.Outlined.Remove, "Riduci") { vista.muovi(Offset(vista.schermo.width / 2, vista.schermo.height / 2), Offset.Zero, .5f) }
        }
        val r = area.value
        Text(if (r == null) "Tocca il centro dell'area" else Geo.superficie(r.kmq * 1e6) + " · trascina gli angoli", Modifier.align(Alignment.TopStart).padding(6.dp).background(Tinta.vuoto.copy(alpha = .75f)).padding(6.dp, 3.dp), style = MaterialTheme.typography.bodySmall)
    }
}

@Composable
fun TastoMappa(icona: androidx.compose.ui.graphics.vector.ImageVector, descr: String, acceso: Boolean = false, onClick: () -> Unit) =
    Box(Modifier.background(Tinta.pannello.copy(alpha = .88f), MaterialTheme.shapes.small).border(1.dp, if (acceso) Tinta.ciano else Tinta.filoForte, MaterialTheme.shapes.small)) { Icona(icona, descr, Modifier.size(44.dp), colore = if (acceso) Tinta.ciano else Tinta.testo, onClick = onClick) }

/* ------------------------------------------------------------------ uno studio */

private enum class Parte(val nome: String) { RIPRESE("Riprese"), CONFRONTI("Confronti"), CRONOLOGIA("Cronologia"), FONTI("Fonti"), ALTRO("Dettagli") }

@Composable
fun SchermataStudio(vm: Modello, id: Int) {
    val r = vm.studio(id); val s = r.dati; val ctx = LocalContext.current
    var parte by rememberSaveable { mutableStateOf(Parte.RIPRESE) }
    var scelte by rememberSaveable { mutableStateOf(listOf<Int>()) }
    var confronta by remember { mutableStateOf(false) }; var modifica by remember { mutableStateOf(false) }; var menu by remember { mutableStateOf(false) }
    val domanda = remember { mutableStateOf<Domanda?>(null) }
    Chiedi(domanda)
    Column(Modifier.fillMaxSize()) {
        Testata(s?.titolo ?: "Studio", { if (scelte.isNotEmpty()) scelte = emptyList() else vm.indietro() }, s?.luogo, azioni = {
            Icona(Icons.Outlined.AddPhotoAlternate, "Nuova ripresa", attiva = s != null, colore = Tinta.ciano) { vm.apri("scarica", id) }
            Box {
                Icona(Icons.Outlined.MoreVert, "Altre azioni", attiva = s != null) { menu = true }
                DropdownMenu(menu, { menu = false }, containerColor = Tinta.pannelloAlto) {
                    val tenuto = id in vm.tenuti
                    VoceMenu(if (tenuto) "Non tenere sul telefono" else "Tieni sul telefono", Icons.Outlined.DownloadForOffline) { menu = false; if (tenuto) vm.nonTenere(id) else vm.tieni(id) }
                    VoceMenu("Modifica titolo e note", Icons.Outlined.Edit) { menu = false; modifica = true }
                    VoceMenu("Aggiungi una foto o un'immagine", Icons.Outlined.UploadFile) { menu = false; vm.daImportare = null; vm.apri("importa", id) }
                    s?.area?.let { a -> VoceMenu("Vedi sulla mappa", Icons.Outlined.Public) { menu = false; vm.vai(Scheda.MAPPA); vm.mappa.inquadra(a) } }
                    VoceMenu("Elimina lo studio", Icons.Outlined.DeleteOutline, Tinta.pericolo) {
                        menu = false
                        domanda.value = Domanda("Eliminare «${s?.titolo}»?", "Si cancellano dal server ${quanti(s?.riprese?.size ?: 0, "ripresa", "riprese")}, ${quanti(s?.confronti?.size ?: 0, "confronto", "confronti")}, serie, rapporti e annotazioni. Non si può annullare.", "Elimina") {
                            vm.elimina("study", id, null) { vm.nonTenere(id); vm.chiudi("studio", id) }
                        }
                    }
                }
            }
        })
        if (vm.scaricando == id) Column(Modifier.background(Tinta.pannelloAlto)) {
            LinearProgressIndicator({ vm.scaricato }, Modifier.fillMaxWidth(), color = Tinta.verde, trackColor = Tinta.filo, drawStopIndicator = {})
            Row(Modifier.padding(start = 12.dp), verticalAlignment = Alignment.CenterVertically) { Text("Copia sul telefono: ${(vm.scaricato * 100).toInt()}%", Modifier.weight(1f), style = MaterialTheme.typography.bodySmall); TextButton({ vm.fermaScarico() }) { Text("Ferma") } }
        }
        PrimaryScrollableTabRow(parte.ordinal, containerColor = Tinta.pannello, contentColor = Tinta.ciano, edgePadding = 4.dp, divider = { HorizontalDivider(color = Tinta.filo) }) {
            Parte.entries.forEach { p ->
                val n = when (p) { Parte.RIPRESE -> s?.riprese?.size; Parte.CONFRONTI -> s?.confronti?.size; else -> null }
                Tab(p == parte, { parte = p; scelte = emptyList() }, selectedContentColor = Tinta.ciano, unselectedContentColor = Tinta.tenue) { Text(p.nome + (n?.let { " $it" } ?: ""), Modifier.padding(horizontal = 6.dp, vertical = 14.dp), style = MaterialTheme.typography.labelLarge) }
            }
        }
        Box(Modifier.weight(1f)) {
            when (parte) {
                Parte.RIPRESE -> Elenco(r, marginiSopra(if (scelte.isNotEmpty()) 64.dp else 0.dp)) { v ->
                    if (v.riprese.isEmpty()) item { Vuoto("Nessuna ripresa", "Scaricane una da Sentinel, dall'archivio Esri o da una tua fonte.", Icons.Outlined.Satellite, "Nuova ripresa") { vm.apri("scarica", id) } }
                    else if (v.riprese.size > 1 && scelte.isEmpty()) item { Text("Tieni premuta una ripresa per sceglierne due e confrontarle.", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
                    items(v.riprese, { it.id }) { x ->
                        RigaRipresa(vm, x, x.id in scelte, { scelte = if (x.id in scelte) scelte - x.id else (scelte + x.id).takeLast(2) }) {
                            if (scelte.isEmpty()) vm.apri("ripresa", x.id) else scelte = if (x.id in scelte) scelte - x.id else (scelte + x.id).takeLast(2)
                        }
                    }
                }
                Parte.CONFRONTI -> Elenco(r, marginiSopra()) { v ->
                    if (v.confronti.isEmpty()) item { Vuoto("Nessun confronto", "Scegli due riprese della stessa area: il server le allinea e segna che cosa è cambiato.", Icons.Outlined.Compare, if (v.riprese.size > 1) "Scegli le riprese" else null) { parte = Parte.RIPRESE } }
                    items(v.confronti, { it.id }) { RigaConfronto(vm, it) }
                }
                Parte.CRONOLOGIA -> Elenco(vm.cronologia(id), marginiSopra()) { v ->
                    if (v.isEmpty()) item { Vuoto("Nessun evento", "Riprese, confronti, avvisi, anomalie e rilevamenti si mettono in fila qui, per data.", Icons.Outlined.Timeline) }
                    v.groupBy { it.data }.toSortedMap(compareByDescending { it }).forEach { (g, eventi) ->
                        item(g) { Titoletto(data(g)) }
                        items(eventi) { e -> RigaEvento(vm, e) }
                    }
                }
                Parte.FONTI -> Elenco(r, marginiSopra()) { v ->
                    val area = v.aree.isNotEmpty(); val p = vm.panoramica.dati
                    if (!area) item { Pannello(bordo = Tinta.ambra) { Text("Questo studio non ha un'area: le fonti ne hanno bisogno. Scarica una ripresa o disegna l'area dal sito.", color = Tinta.ambra) } }
                    if (area) {
                        item { Voce(Icons.Outlined.SatelliteAlt, "Passaggi dei satelliti", "Quando la zona sarà ripresa, nei prossimi 10 giorni") { vm.apri("passaggi", id) } }
                        item { Voce(Icons.Outlined.FlightTakeoff, "Aerei adesso", v.aerei?.let { "Sorvegliati · ${it.area}" } ?: "Chi ha il transponder acceso sopra l'area") { vm.apri("aerei", id) } }
                        if (p?.firms != false) item { Voce(Icons.Outlined.LocalFireDepartment, "Punti di calore", v.calore?.let { "Sorvegliati · ${it.area}" } ?: "Incendi e fiamme visti dai satelliti NASA") { vm.apri("calore", id) } }
                        if (p?.copernicus != false) item { Voce(Icons.Outlined.DirectionsBoat, "Cerca navi con il radar", "Sentinel-1: vede di notte e sotto le nuvole") { vm.apri("cercanavi", id) } }
                    }
                    if (v.serie.isNotEmpty()) { item { Titoletto("Serie Sentinel") }; items(v.serie, { "s${it.id}" }) { RigaSerie(vm, it) } }
                    if (area && p?.copernicus != false) item { NuovaSerie(vm, v) }
                    if (v.navi.isNotEmpty()) {
                        item { Titoletto("Ricerche di navi") }
                        items(v.navi, { "n${it.id}" }) { n -> Pannello(onClick = { vm.apri("navi", n.id) }) { Text(n.area + " · " + quando(n.passaggio)); Text(n.riassunto, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) } }
                    }
                    if (v.pianificazioni.isNotEmpty()) { item { Titoletto("Riprese pianificate") }; items(v.pianificazioni, { "p${it.id}" }) { RigaPianificazione(vm, it, domanda) { r.aggiorna() } } }
                }
                Parte.ALTRO -> Elenco(r, marginiSopra()) { v ->
                    item {
                        Pannello {
                            Dato("Luogo", v.luogo)
                            v.area?.let { a -> val c = Geo.testo(a.centro, Preferenze.coordinate); Dato("Centro", c) { copiaTesto(ctx, "Coordinate", c) }; Dato("Superficie", Geo.superficie(a.kmq * 1e6)) }
                            v.aree.filter { it.chiave != "study" }.forEach { Dato("Zona", "${it.nome.removePrefix("Zona: ")} · ${Geo.superficie(it.kmq * 1e6)}") }
                            if (!v.note.isNullOrEmpty()) { Filo(); Text(v.note, Modifier.padding(top = 8.dp)) } else Text("Nessuna nota.", color = Tinta.tenue)
                            Spacer(Modifier.height(10.dp))
                            Row(Modifier, Arrangement.spacedBy(10.dp)) {
                                Tasto("Modifica", icona = Icons.Outlined.Edit) { modifica = true }
                                v.area?.let { a -> Tasto("Apri in Mappe", icona = Icons.Outlined.Navigation) { apriMappe(ctx, a.centro) } }
                            }
                        }
                    }
                    if (v.rapporti.isNotEmpty()) { item { Titoletto("Rapporti") }; items(v.rapporti, { "r${it.id}" }) { x -> Voce(Icons.Outlined.Description, x.titolo, "Aggiornato ${quando(x.aggiornato)}") { vm.apri("rapporto", x.id, x.titolo) } } }
                    if (v.animazioni.isNotEmpty()) { item { Titoletto("Animazioni") }; items(v.animazioni, { "a${it.id}" }) { x -> Voce(Icons.Outlined.Movie, x.titolo, listOfNotNull(x.fotogrammi?.let { "$it fotogrammi" }, mega(x.byte), quando(x.creata)).joinToString(" · ")) { vm.apri("animazione", x.id, x.titolo) } } }
                    if (v.riprese.size > 1) item { Tasto("Anima tutte le riprese", icona = Icons.Outlined.Movie) { vm.avvia("animation", j("study_id" to id, "source" to "captures", "capture_ids" to v.riprese.map { it.id }, "side" to 1080, "seconds" to 1.2, "fade" to true, "steady" to true)) } }
                    if (v.danni.isNotEmpty()) {
                        item { Titoletto("Mappe dei danni") }
                        items(v.danni, { "d${it.id}" }) { d -> Pannello { Text(d.titolo); Text(listOfNotNull(d.evento?.let { "evento del ${data(it)}" }, d.area?.let { Geo.superficie(it) }, d.quota?.let { percento(it) + " danneggiato" }, d.controllo?.let { "controllo ${percento(it)}" }).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) } }
                    }
                }
            }
            if (scelte.isNotEmpty()) Box(Modifier.align(Alignment.BottomCenter)) {
                Barra {
                    Text(if (scelte.size == 1) "Scegline un'altra" else "2 scelte", Modifier.weight(1f), color = Tinta.tenue)
                    Tasto("Confronta", icona = Icons.Outlined.Compare, pieno = true, attivo = scelte.size == 2) { confronta = true }
                }
            }
        }
    }
    if (confronta && s != null) DialogoConfronto(vm, s, scelte, { confronta = false }) { confronta = false; scelte = emptyList() }
    if (modifica && s != null) {
        var t by remember { mutableStateOf(s.titolo) }; var l by remember { mutableStateOf(s.luogo ?: "") }; var n by remember { mutableStateOf(s.note ?: "") }
        Dialogo("Modifica lo studio", { modifica = false }, "Salva", t.isNotBlank(), onConferma = { modifica = false; vm.fai("studies", j("id" to id, "title" to t, "area_name" to l, "notes" to n), "PUT") { r.aggiorna(); vm.studi.aggiorna() } }) {
            Campo(t, { t = it }, "Titolo"); Campo(l, { l = it }, "Luogo"); Campo(n, { n = it }, "Note", righe = 4)
        }
    }
}

@Composable
fun VoceMenu(testo: String, icona: androidx.compose.ui.graphics.vector.ImageVector, colore: Color = Tinta.testo, onClick: () -> Unit) =
    DropdownMenuItem({ Text(testo, color = colore) }, onClick, leadingIcon = { Icon(icona, null, tint = colore) })

@Composable
fun RigaRipresa(vm: Modello, r: Ripresa, scelta: Boolean, onLungo: () -> Unit, onClick: () -> Unit) = Pannello(interno = 0.dp, bordo = if (scelta) Tinta.ciano else Tinta.filo, onLungo = onLungo, onClick = onClick) {
    Row(Modifier.height(IntrinsicSize.Min)) {
        Box {
            Miniatura(vm, r.miniatura, null, Modifier.width(104.dp).fillMaxHeight().heightIn(min = 104.dp), grande = 256)
            if (scelta) Icon(Icons.Outlined.CheckCircle, "scelta", Modifier.padding(6.dp).background(Tinta.vuoto, MaterialTheme.shapes.small), tint = Tinta.ciano)
        }
        Column(Modifier.weight(1f).padding(12.dp)) {
            Text(r.dataTesto.ifEmpty { data(r.data) }, style = MaterialTheme.typography.titleMedium)
            Text(r.nome, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 2, overflow = TextOverflow.Ellipsis)
            Text(listOfNotNull(r.fonteNome.ifEmpty { null }, r.risoluzione?.let { decimale(it, if (it < 1) 2 else 1) + " m/px" }, r.nuvole?.let { "nuvole ${percento(it)}" }).joinToString(" · "), style = MaterialTheme.typography.bodySmall, color = Tinta.ciano)
            r.conteggi?.let { c -> conteggi(c).ifEmpty { "nessun oggetto" }.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.ambra) } }
        }
    }
}

@Composable
private fun RigaEvento(vm: Modello, e: Evento) {
    val meta = daCollegamento(e.link)
    Pannello(interno = 12.dp, onClick = meta?.let { { vm.apri(it.first, it.second) } }) {
        Row {
            val (icona, colore) = when (e.tipo) {
                "capture" -> Icons.Outlined.Satellite to Tinta.ciano; "comparison" -> Icons.Outlined.Compare to Tinta.ambra; "alert" -> Icons.Outlined.NotificationsNone to Tinta.magenta
                "aircraft" -> Icons.Outlined.Flight to Tinta.ciano; "hotspot", "hotspots", "fire" -> Icons.Outlined.LocalFireDepartment to Tinta.ambra; "ships" -> Icons.Outlined.DirectionsBoat to Color(0xFF6FB7FF)
                "series", "anomaly" -> Icons.AutoMirrored.Outlined.ShowChart to Tinta.verde; else -> Icons.Outlined.Circle to Tinta.tenue
            }
            Icon(icona, null, Modifier.size(20.dp), tint = colore); Spacer(Modifier.width(12.dp))
            Column(Modifier.weight(1f)) {
                Text(e.titolo)
                if (e.dettaglio.isNotEmpty()) Text(e.dettaglio, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 4, overflow = TextOverflow.Ellipsis)
                e.ora?.let { Text(it + (e.fino?.let { f -> " – $f" } ?: ""), style = MaterialTheme.typography.bodySmall, color = Tinta.spento) }
            }
        }
    }
}

/** Le scelte di un confronto. A e' sempre la ripresa piu' vecchia. */
@Composable
fun DialogoConfronto(vm: Modello, s: Studio, ids: List<Int>, chiudi: () -> Unit, avviato: () -> Unit) {
    val due = remember(ids) { s.riprese.filter { it.id in ids }.sortedBy { it.data ?: "" } }
    if (due.size != 2) { chiudi(); return }
    var metodo by rememberSaveable { mutableStateOf("auto") }; var allinea by rememberSaveable { mutableStateOf(true) }; var zona by rememberSaveable { mutableIntStateOf(0) }
    val zone = s.aree.filter { it.chiave.startsWith("zone:") }
    Dialogo("Confronta", chiudi, "Avvia", onConferma = {
        vm.avvia("compare", j("study_id" to s.id, "capture_a_id" to due[0].id, "capture_b_id" to due[1].id, "align" to allinea, "align_mode" to "auto", "diff_method" to metodo).apply { if (zona > 0) put("zone_id", zona) }); avviato()
    }) {
        Column(Modifier.verticalScroll(rememberScrollState())) {
            Dato("Prima (A)", due[0].dataTesto + " · " + due[0].fonteNome); Dato("Dopo (B)", due[1].dataTesto + " · " + due[1].fonteNome)
            if (due[0].fonte != due[1].fonte) Text("Le due riprese vengono da fonti diverse: luce, ombre e colori cambiano anche dove a terra non è cambiato niente.", Modifier.padding(vertical = 6.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.ambra)
            Interruttore("Allinea le immagini", "Usa le coordinate quando ci sono, altrimenti i dettagli in comune.", allinea) { allinea = it }
            Titoletto("Sensibilità")
            Scelta("Automatica", "La sceglie il server secondo scala e fonte", metodo == "auto") { metodo = "auto" }
            Scelta("Cambiamenti netti", "Ignora luce e colore: strutture comparse o sparite", metodo == "robust") { metodo = "robust" }
            Scelta("Struttura", "Anche le modifiche piccole; più falsi allarmi", metodo == "ssim") { metodo = "ssim" }
            if (zone.isNotEmpty()) {
                Titoletto("Dove")
                Scelta("Tutta la ripresa", null, zona == 0) { zona = 0 }
                zone.forEach { z -> val n = z.chiave.removePrefix("zone:").toIntOrNull() ?: 0; Scelta(z.nome.removePrefix("Zona: "), Geo.superficie(z.kmq * 1e6), zona == n) { zona = n } }
            }
        }
    }
}

/* ------------------------------------------------------------------ nuova ripresa */

private enum class Fonte(val nome: String, val chiave: String) { ESRI("Alta definizione", "esri"), S2("Sentinel-2", "sentinelhub"), S1("Radar Sentinel-1", "sentinel1"), TASSELLI("Fonti mie", "tiles") }

@Composable
fun SchermataScarica(vm: Modello, id: Int) {
    val r = vm.studio(id); LaunchedEffect(id) { r.serve() }
    val s = r.dati; val p = vm.panoramica.dati
    val area = rememberSaveable(stateSaver = androidx.compose.runtime.saveable.Saver({ it?.lista()?.joinToString(",") ?: "" }, { daTesto(it) })) { mutableStateOf<Riquadro?>(null) }
    val vista = remember { VistaMappa(vm.mappa.x, vm.mappa.y, vm.mappa.z) }
    var pronta by rememberSaveable { mutableStateOf(false) }
    LaunchedEffect(s) {
        if (s == null) return@LaunchedEffect
        if (!pronta) { pronta = true; area.value = area.value ?: s.area ?: s.riprese.firstNotNullOfOrNull { it.affine?.let { a -> val x = a.punto(0.0, 0.0); val y = a.punto(1.0, 1.0); Riquadro(minOf(x.lon, y.lon), minOf(x.lat, y.lat), maxOf(x.lon, y.lon), maxOf(x.lat, y.lat)) } } }
        area.value?.let { vista.inquadra(it, .6) }
    }
    val fonti = Fonte.entries.filter { when (it) { Fonte.S2, Fonte.S1 -> p?.copernicus != false; Fonte.TASSELLI -> !p?.tasselli.isNullOrEmpty(); else -> true } }
    var fonte by rememberSaveable { mutableStateOf(Fonte.ESRI) }
    var lato by rememberSaveable { mutableIntStateOf(1024) }
    var passaggio by remember { mutableStateOf<PassaggioCatalogo?>(null) }; var versione by remember { mutableStateOf<Pair<Int, String>?>(null) }; var tassello by remember { mutableStateOf<FonteTasselli?>(null) }
    var quando by rememberSaveable { mutableStateOf("") }; var ogni by rememberSaveable { mutableIntStateOf(0) }
    val giro = rememberCoroutineScope()
    var elenco by remember { mutableStateOf<Carico<List<Any>>?>(null) }; var cercata by remember { mutableStateOf<Pair<Fonte, Riquadro>?>(null) }
    // Un elenco vale per la sua area e la sua fonte: cambiate quelle, le scelte fatte non valgono piu'.
    LaunchedEffect(area.value, fonte) { if (cercata != null && cercata != area.value?.let { fonte to it }) { cercata = null; elenco = null; passaggio = null; versione = null } }
    fun cerca() {
        val a = area.value ?: return
        cercata = fonte to a; elenco = Carico.Attesa; val f = fonte
        giro.launch {
            val v: Carico<List<Any>> = try {
                val bbox = org.json.JSONArray(a.lista()); val oggi = LocalDate.now(java.time.ZoneOffset.UTC)
                if (f == Fonte.ESRI) Carico.Pronto(vm.api.scrivi("imagery_catalog", j("action" to "wayback", "bbox" to bbox), paziente = true).arr("versions").oggetti().map { it.int("release") to it.str("date") })
                else Carico.Pronto(vm.api.scrivi("imagery_catalog", j("action" to if (f == Fonte.S2) "sentinel2" else "sentinel1", "bbox" to bbox, "date_from" to "${oggi.minusDays(45)}", "date_to" to "$oggi"), paziente = true)
                    .arr("passes").oggetti().map(PassaggioCatalogo::da).sortedByDescending { it.ora })
            } catch (e: ApiErrore) { Carico.Guasto(e.message!!, e.codice) }
            if (cercata == f to a) elenco = v
        }
    }
    val grande = area.value?.let { maxOf(it.kmq.let { k -> kotlin.math.sqrt(k) * 1000 }, 1.0) / lato }
    Column(Modifier.fillMaxSize().imePadding()) {
        Testata("Nuova ripresa", { vm.indietro() }, s?.titolo)
        BoxWithConstraints(Modifier.weight(1f)) {
            val largo = maxWidth >= 720.dp
            val opzioni: @Composable ColumnScope.() -> Unit = {
                FilaScorrevole { fonti.forEach { f -> Gettone(f.nome, fonte == f) { fonte = f } } }
                Text(when (fonte) {
                    Fonte.ESRI -> "Mosaico Esri: fino a 30 cm per pixel, ma la data la decide Esri. L'archivio Wayback ha le versioni passate."
                    Fonte.S2 -> "Ottico, 10 m per pixel, ogni 2-5 giorni. Usa la quota Copernicus."
                    Fonte.S1 -> "Radar, 10 m per pixel: vede di notte e attraverso le nuvole. Usa la quota Copernicus."
                    Fonte.TASSELLI -> "Mappe a tasselli aggiunte da te nelle Impostazioni del sito."
                }, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                when (fonte) {
                    Fonte.TASSELLI -> {
                        p?.tasselli.orEmpty().forEach { t -> Scelta(t.nome, t.host, tassello?.id == t.id) { tassello = t } }
                        if (tassello?.vuoleData == true) Campo(quando, { quando = it }, "Data (AAAA-MM-GG)", tastiera = KeyboardOptions(keyboardType = KeyboardType.Number))
                    }
                    else -> {
                        if (fonte == Fonte.ESRI) Scelta("La più recente", "Il mosaico di oggi", versione == null) { versione = null }
                        if (fonte == Fonte.S2) Scelta("La più recente senza troppe nuvole", "Ultimi 45 giorni, al massimo 30% di nuvole sull'area", passaggio == null) { passaggio = null }
                        if (fonte == Fonte.S1) Scelta("Il passaggio più recente", null, passaggio == null) { passaggio = null }
                        when (val e = elenco) {
                            null -> Tasto(if (fonte == Fonte.ESRI) "Cerca nell'archivio" else "Elenca i passaggi", icona = Icons.AutoMirrored.Outlined.ManageSearch, attivo = area.value != null) { cerca() }
                            is Carico.Attesa -> Attesa(testo = if (fonte == Fonte.ESRI) "Cerco le versioni con un'immagine diversa: può volerci un minuto." else "Chiedo al catalogo Copernicus…")
                            is Carico.Guasto -> Vuoto("Non riuscito", e.messaggio, azione = "Riprova") { cerca() }
                            is Carico.Pronto -> {
                                if (e.v.isEmpty()) Text("Nessun risultato per quest'area.", color = Tinta.ambra)
                                e.v.forEach { x ->
                                    if (x is PassaggioCatalogo) Scelta(quando(x.ora) + (x.satellite?.let { " · $it" } ?: ""), listOfNotNull(x.nuvole?.let { "nuvole sull'area ${percento(it)}" }, x.copertura?.takeIf { it < .995 }?.let { "copre ${percento(it)}" }, x.orbita?.let { "orbita $it" + when (x.verso) { "ascending" -> " ascendente"; "descending" -> " discendente"; else -> "" } }).joinToString(" · "), passaggio == x) { passaggio = x }
                                    else if (x is Pair<*, *>) { @Suppress("UNCHECKED_CAST") val v = x as Pair<Int, String>; Scelta("Versione del ${data(v.second)}", null, versione == v) { versione = v } }
                                }
                            }
                        }
                    }
                }
                Titoletto("Dettaglio")
                FilaScorrevole { listOf(512, 1024, 1600, 2048, 2500).forEach { n -> Gettone("$n px", lato == n) { lato = n } } }
                grande?.let { g -> Text("Circa ${decimale(g, if (g < 1) 2 else 1)} m per pixel." + when { fonte in setOf(Fonte.S1, Fonte.S2) && g < 8 -> " Il satellite ne vede 10: oltre, l'immagine è solo ingrandita."; fonte == Fonte.ESRI && g > 2 -> " Per riconoscere veicoli e aerei serve un'area più piccola."; else -> "" }, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
                if (fonte != Fonte.TASSELLI) {
                    Titoletto("Ripeti")
                    FilaScorrevole { listOf(0 to "Una volta", 1 to "Ogni giorno", 3 to "3 giorni", 7 to "7 giorni", 30 to "30 giorni").forEach { (g, n) -> Gettone(n, ogni == g) { ogni = g } } }
                    if (ogni > 0) Text("Il server controlla da solo, confronta con la ripresa precedente e avvisa se qualcosa è cambiato.", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                }
            }
            if (largo) Row(Modifier.fillMaxSize()) {
                MappaArea(vista, area, Modifier.weight(1.2f).fillMaxHeight()); Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(12.dp), Arrangement.spacedBy(8.dp), content = opzioni)
            } else Column(Modifier.fillMaxSize()) {
                MappaArea(vista, area, Modifier.fillMaxWidth().weight(.9f)); Column(Modifier.weight(1.1f).verticalScroll(rememberScrollState()).padding(12.dp), Arrangement.spacedBy(8.dp), content = opzioni)
            }
        }
        var invio by remember { mutableStateOf(false) }
        Barra {
            Tasto(if (invio) "Un momento…" else if (ogni > 0) "Scarica e sorveglia" else "Scarica", Modifier.weight(1f), Icons.Outlined.Download, true, area.value != null && !invio && (fonte != Fonte.TASSELLI || (tassello != null && (tassello?.vuoleData != true || quando.isNotBlank())))) {
                val a = area.value!!; val oggi = LocalDate.now(java.time.ZoneOffset.UTC)
                val param = j("study_id" to id, "bbox" to a.lista(), "source" to fonte.chiave, "width" to lato, "height" to lato)
                if (ogni > 0) {
                    invio = true
                    vm.fai("schedule_download", param.put("interval_days", ogni).put("run_now", true), paziente = true, errore = { invio = false; vm.avviso(it.message!!) }) { o -> invio = false; vm.avviso(o.strN("warning") ?: "Sorveglianza attiva."); r.aggiorna(); vm.indietro() }
                    return@Tasto
                }
                when (fonte) {
                    Fonte.ESRI -> versione?.let { param.put("wayback_release", it.first) }
                    Fonte.TASSELLI -> { param.put("tile_source_id", tassello!!.id); if (tassello!!.vuoleData) param.put("capture_date", quando.trim()) }
                    else -> { passaggio?.let { param.put("pass_datetime", it.ora) } ?: param.put("date_from", "${oggi.minusDays(45)}").put("date_to", "$oggi").put("max_cloud_coverage", 30) }
                }
                invio = true
                vm.avvia("fetch", param, errore = { invio = false; vm.avviso(it.message!!) }) { vm.indietro() }
            }
        }
    }
}

/* ------------------------------------------------------------------ immagine dal telefono */

/** Un'immagine qualsiasi (foto, schermata) diventa una ripresa. HEIC e immagini enormi si convertono qui. */
@Composable
fun SchermataImporta(vm: Modello) {
    val ctx = LocalContext.current; val giro = rememberCoroutineScope()
    LaunchedEffect(Unit) { vm.studi.serve() }
    val dato = vm.pila.lastOrNull()?.takeIf { it.tipo == "importa" }?.id ?: 0
    var studio by rememberSaveable { mutableIntStateOf(dato) }; var nome by rememberSaveable { mutableStateOf("") }; var giorno by rememberSaveable { mutableStateOf("") }; var credito by rememberSaveable { mutableStateOf("") }; var invio by remember { mutableStateOf(false) }
    val scegli = rememberLauncherForActivityResult(ActivityResultContracts.PickVisualMedia()) { it?.let { u -> vm.daImportare = u } }
    val uri = vm.daImportare
    val anteprima by produceState<Bitmap?>(null, uri) { value = uri?.let { withContext(Dispatchers.IO) { runCatching { ridotta(ctx, it, 900) }.getOrNull() } } }
    val dataOk = giorno.isBlank() || runCatching { LocalDate.parse(giorno.trim()) }.isSuccess
    Column(Modifier.fillMaxSize().imePadding()) {
        Testata("Aggiungi un'immagine", { vm.daImportare = null; vm.indietro() })
        Column(Modifier.weight(1f).verticalScroll(rememberScrollState()).padding(12.dp), Arrangement.spacedBy(10.dp)) {
            anteprima?.let { androidx.compose.foundation.Image(it.asImageBitmap(), "L'immagine da aggiungere", Modifier.fillMaxWidth().heightIn(max = 320.dp)) }
            Tasto(if (uri == null) "Scegli dalla galleria" else "Cambia immagine", icona = Icons.Outlined.PhotoLibrary) { scegli.launch(PickVisualMediaRequest(ActivityResultContracts.PickVisualMedia.ImageOnly)) }
            Campo(nome, { nome = it }, "Nome della ripresa"); Campo(giorno, { giorno = it }, "Data (AAAA-MM-GG, facoltativa)", errore = !dataOk); Campo(credito, { credito = it }, "Fonte o autore (facoltativo)")
            Titoletto("Studio")
            vm.studi.dati.orEmpty().forEach { Scelta(it.titolo, it.luogo, studio == it.id) { studio = it.id } }
        }
        Barra {
            Tasto(if (invio) "Invio…" else "Aggiungi", Modifier.weight(1f), pieno = true, attivo = uri != null && studio > 0 && dataOk && !invio) {
                invio = true
                giro.launch {
                    try {
                        val (f, tipo) = withContext(Dispatchers.IO) { preparata(ctx, uri!!) }
                        val o = vm.api.invia("upload_capture", mapOf("study_id" to "$studio", "label" to nome.trim(), "capture_date" to giorno.trim(), "attribution" to credito.trim()).filterValues { it.isNotEmpty() }, f, tipo, f.name)
                        f.delete(); vm.daImportare = null; vm.studio(studio).aggiorna(); vm.studi.aggiorna(); vm.indietro()
                        (o.optJSONObject("capture")?.intN("id") ?: o.intN("capture_id") ?: o.intN("id"))?.let { vm.apri("ripresa", it) }
                    } catch (e: ApiErrore) { vm.avviso(e.message!!) } catch (_: Exception) { vm.avviso("L'immagine non si legge.") }
                    invio = false
                }
            }
        }
    }
}

private fun ridotta(ctx: Context, u: Uri, lato: Int): Bitmap {
    val o = BitmapFactory.Options().apply { inJustDecodeBounds = true }
    ctx.contentResolver.openInputStream(u)!!.use { BitmapFactory.decodeStream(it, null, o) }
    var s = 1; while (maxOf(o.outWidth, o.outHeight) / (s * 2) >= lato) s *= 2
    return ctx.contentResolver.openInputStream(u)!!.use { BitmapFactory.decodeStream(it, null, BitmapFactory.Options().apply { inSampleSize = s })!! }
}

/** Il file da mandare: quello originale se il server lo accetta, altrimenti un JPEG entro i 25 megapixel. */
private fun preparata(ctx: Context, u: Uri): Pair<File, String> {
    val o = BitmapFactory.Options().apply { inJustDecodeBounds = true }
    ctx.contentResolver.openInputStream(u)!!.use { BitmapFactory.decodeStream(it, null, o) }
    if (o.outWidth <= 0) throw IllegalArgumentException("immagine")
    val cartella = File(ctx.cacheDir, "invio").apply { mkdirs() }
    val pixel = o.outWidth.toLong() * o.outHeight; val tipo = o.outMimeType ?: ""
    if (tipo in setOf("image/png", "image/jpeg", "image/webp") && pixel <= 25_000_000) {
        val f = File(cartella, "ripresa." + tipo.substringAfter('/').replace("jpeg", "jpg"))
        ctx.contentResolver.openInputStream(u)!!.use { i -> f.outputStream().use { i.copyTo(it) } }
        return f to tipo
    }
    var s = 1; while (pixel / (s.toLong() * s) > 25_000_000) s *= 2
    val b = ctx.contentResolver.openInputStream(u)!!.use { BitmapFactory.decodeStream(it, null, BitmapFactory.Options().apply { inSampleSize = s })!! }
    val f = File(cartella, "ripresa.jpg"); f.outputStream().use { b.compress(Bitmap.CompressFormat.JPEG, 94, it) }; b.recycle()
    return f to "image/jpeg"
}

/* ------------------------------------------------------------------ mappa */

@Composable
fun SchermataMappa(vm: Modello) {
    val ctx = LocalContext.current; val giro = rememberCoroutineScope(); val tastiera = LocalSoftwareKeyboardController.current
    LaunchedEffect(Unit) { vm.studi.serve() }
    val studi = vm.studi.dati.orEmpty().filter { it.area != null }
    var testo by rememberSaveable { mutableStateOf("") }; var trovati by remember { mutableStateOf<List<Luogo>>(emptyList()) }; var cerca by remember { mutableStateOf(false) }
    var io by remember { mutableStateOf<Punto?>(null) }; var scelto by rememberSaveable { mutableIntStateOf(0) }
    val permesso = rememberLauncherForActivityResult(ActivityResultContracts.RequestMultiplePermissions()) { e -> if (e.values.any { it }) posizione(ctx) { p -> if (p == null) vm.avviso("Posizione non disponibile.") else { io = p; vm.mappa.vai(p, maxOf(vm.mappa.z, 14.0)) } } }
    fun vai() {
        val q = testo.trim(); if (q.isEmpty()) return
        tastiera?.hide()
        Geo.leggi(q)?.let { vm.punto = it; vm.mappa.vai(it, maxOf(vm.mappa.z, 15.0)); trovati = emptyList(); return }
        cerca = true
        giro.launch { try { trovati = cercaLuogo(q); if (trovati.isEmpty()) vm.avviso("Nessun luogo trovato.") } catch (_: java.io.IOException) { vm.avviso("Ricerca dei luoghi non riuscita.") }; cerca = false }
    }
    Box(Modifier.fillMaxSize()) {
        Mappa(vm.mappa, Modifier.fillMaxSize(), tocco = { o ->
            // Il piu' piccolo fra quelli toccati: uno studio largo non deve coprire quelli che contiene.
            val p = vm.mappa.punto(o); val v = studi.filter { s -> val a = s.area!!; p in a || (vm.mappa.aSchermo(a.centro) - o).getDistance() < 60 }.minByOrNull { it.area!!.kmq }
            scelto = v?.id ?: 0; if (v == null) vm.punto = null
        }, lungo = { vm.punto = vm.mappa.punto(it); scelto = 0 }) { v ->
            studi.forEach { s -> val a = s.area!!; val acceso = s.id == scelto; val c = v.aSchermo(a.centro)
                riquadroMappa(v, a, if (acceso) Tinta.ciano else Tinta.ambra, if (acceso) .18f else .08f)
                if (v.aSchermo(a.est, a.nord).x - v.aSchermo(a.ovest, a.nord).x < 14 * density) puntoMappa(c, if (acceso) Tinta.ciano else Tinta.ambra) }
            io?.let { miaPosizione(v.aSchermo(it)) }
            vm.punto?.let { val o = v.aSchermo(it); puntoMappa(o, Tinta.magenta, 7f); drawLine(Tinta.magenta, o - Offset(0f, 22 * density), o + Offset(0f, 22 * density), density); drawLine(Tinta.magenta, o - Offset(22 * density, 0f), o + Offset(22 * density, 0f), density) }
        }
        Column(Modifier.align(Alignment.TopCenter).statusBarsPadding().padding(10.dp).widthIn(max = 560.dp)) {
            Campo(testo, { testo = it; if (it.isEmpty()) trovati = emptyList() }, "Coordinate, MGRS, link o luogo", dentro = true, tastiera = KeyboardOptions(imeAction = ImeAction.Search), azioni = KeyboardActions(onSearch = { vai() }),
                coda = { if (cerca) CircularProgressIndicator(Modifier.size(20.dp), strokeWidth = 2.dp) else Icona(Icons.Outlined.Search, "Vai") { vai() } })
            if (trovati.isNotEmpty()) Pannello(interno = 0.dp) {
                trovati.forEach { l -> Text(l.nome, Modifier.fillMaxWidth().clickable { vm.punto = l.p; l.area?.let { vm.mappa.inquadra(it, .9) } ?: vm.mappa.vai(l.p, 14.0); trovati = emptyList() }.padding(12.dp), maxLines = 2, overflow = TextOverflow.Ellipsis) }
                Text("Luoghi: © OpenStreetMap contributors", Modifier.padding(12.dp, 4.dp), style = MaterialTheme.typography.labelSmall, color = Tinta.spento)
            }
        }
        Column(Modifier.align(Alignment.CenterEnd).padding(8.dp), Arrangement.spacedBy(8.dp)) {
            TastoMappa(if (Preferenze.sfondo == "strade") Icons.Outlined.SatelliteAlt else Icons.Outlined.Map, "Cambia lo sfondo") { Preferenze.sfondo(ctx, if (Preferenze.sfondo == "strade") "satellite" else "strade") }
            TastoMappa(Icons.Outlined.MyLocation, "La mia posizione") { permesso.launch(arrayOf(Manifest.permission.ACCESS_FINE_LOCATION, Manifest.permission.ACCESS_COARSE_LOCATION)) }
            if (studi.isNotEmpty()) TastoMappa(Icons.Outlined.ZoomOutMap, "Tutti gli studi") { val a = studi.map { it.area!! }; vm.mappa.inquadra(Riquadro(a.minOf { it.ovest }, a.minOf { it.sud }, a.maxOf { it.est }, a.maxOf { it.nord }), .85) }
        }
        val s = studi.firstOrNull { it.id == scelto }; val p = vm.punto
        Box(Modifier.align(Alignment.BottomCenter).padding(10.dp, 26.dp).widthIn(max = 560.dp)) {
            if (s != null) RigaStudio(vm, s)
            else if (p != null) Pannello(bordo = Tinta.magenta.copy(alpha = .6f)) {
                val c = Geo.testo(p, Preferenze.coordinate)
                Dato("Punto", c) { copiaTesto(ctx, "Coordinate", c) }
                io?.let { Dato("Da qui", Geo.metri(Geo.distanza(it, p)) + ", " + Geo.rosa(Geo.azimut(it, p))) }
                studi.filter { p in it.area!! }.forEach { x -> Dato("Nello studio", x.titolo) { vm.apri("studio", x.id) } }
                FilaScorrevole(Modifier.padding(top = 8.dp)) {
                    Tasto("Nuovo studio qui", icona = Icons.Outlined.Add, pieno = true) { vm.apri("nuovo", extra = Riquadro.attorno(p, (vm.mappa.metriPixel * vm.mappa.schermo.width * .5).coerceIn(300.0, 30_000.0)).lista().joinToString(",")) }
                    Tasto("Apri in Mappe", icona = Icons.Outlined.Navigation) { apriMappe(ctx, p) }
                }
            } else if (studi.isEmpty()) Text("Tieni premuto sulla mappa per creare uno studio in quel punto.", Modifier.background(Tinta.vuoto.copy(alpha = .75f)).padding(8.dp))
        }
    }
}

class Luogo(val nome: String, val p: Punto, val area: Riquadro?)

/** Un luogo per nome, da Nominatim: solo quando l'utente preme «cerca», come chiedono le sue regole. */
suspend fun cercaLuogo(q: String): List<Luogo> = withContext(Dispatchers.IO) {
    val u = "https://nominatim.openstreetmap.org/search?format=jsonv2&limit=5&accept-language=it&q=" + java.net.URLEncoder.encode(q, "UTF-8")
    Rete.client.newCall(okhttp3.Request.Builder().url(u).header("User-Agent", Rete.agente).build()).execute().use { r ->
        if (!r.isSuccessful) throw java.io.IOException("http ${r.code}")
        try { org.json.JSONArray(r.body.string()).oggetti() } catch (_: org.json.JSONException) { throw java.io.IOException("risposta") }
    }.map { o -> val b = o.arr("boundingbox").numeri(); Luogo(o.str("display_name"), Punto(o.dbl("lat"), o.dbl("lon")), b.takeIf { it.size == 4 }?.let { Riquadro(it[2], it[0], it[3], it[1]) }?.takeIf { it.valido }) }
}

/** Una posizione sola, su richiesta: l'app non la tiene e non la manda al server. */
@SuppressLint("MissingPermission")
private fun posizione(ctx: Context, poi: (Punto?) -> Unit) {
    val lm = ctx.getSystemService(LocationManager::class.java)
    val fine = ContextCompat.checkSelfPermission(ctx, Manifest.permission.ACCESS_FINE_LOCATION) == PackageManager.PERMISSION_GRANTED
    val da = listOfNotNull(if (Build.VERSION.SDK_INT >= 31) LocationManager.FUSED_PROVIDER else null, LocationManager.GPS_PROVIDER.takeIf { fine }, LocationManager.NETWORK_PROVIDER).filter { runCatching { lm.isProviderEnabled(it) }.getOrDefault(false) }
    val vecchia = da.mapNotNull { runCatching { lm.getLastKnownLocation(it) }.getOrNull() }.maxByOrNull { it.time }
    fun fatto(l: Location?) = poi((l ?: vecchia)?.let { Punto(it.latitude, it.longitude) })
    if (da.isEmpty() || (vecchia != null && System.currentTimeMillis() - vecchia.time < 60_000)) { fatto(vecchia); return }
    if (Build.VERSION.SDK_INT >= 30) lm.getCurrentLocation(da.first(), CancellationSignal(), ctx.mainExecutor) { fatto(it) }
    else @Suppress("DEPRECATION") lm.requestSingleUpdate(da.first(), { fatto(it) }, ctx.mainLooper)
}
