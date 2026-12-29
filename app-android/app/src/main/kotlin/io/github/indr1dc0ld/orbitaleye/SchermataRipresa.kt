package io.github.indr1dc0ld.orbitaleye

import android.graphics.Bitmap
import android.graphics.Paint
import android.graphics.Typeface
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.*
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.StrokeCap
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.drawIntoCanvas
import androidx.compose.ui.graphics.nativeCanvas
import androidx.compose.ui.graphics.toArgb
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.launch
import java.io.File
import kotlin.math.floor
import kotlin.math.hypot
import kotlin.math.log10
import kotlin.math.pow

/** Che cosa fa il dito sull'immagine. */
private enum class Modo { GUARDA, MISURA, RETTANGOLO, LINEA, AREA }

private val COLORI = listOf("#00fff2", "#ffb020", "#ff2b6d", "#38ffb0", "#6fb7ff", "#ffffff")
private val SPETTRI = linkedMapOf("ndvi" to "Vegetazione (NDVI)", "ndwi" to "Acqua (NDWI)", "false_color_ir" to "Falso colore infrarosso", "nbr" to "Bruciato (NBR)", "ndmi" to "Umidità (NDMI)", "swir" to "Onde corte", "fire" to "Fuochi")
private val COLORI_SPETTRI = mapOf(
    "ndvi" to "Verde: vegetazione densa. Giallo e bruno: rada, suolo nudo, edifici. Sull'acqua l'indice non vale.",
    "ndwi" to "Blu: acqua. Bruno e grigio: terra e vegetazione.",
    "false_color_ir" to "Rosso acceso: vegetazione viva. Utile per scoprire superfici verdi che non lo sono.",
    "nbr" to "Verde: sano. Giallo e arancio: rado o secco. Rosso-bruno: bruciato o suolo nudo; per distinguerli serve un confronto prima e dopo.",
    "ndmi" to "Blu: vegetazione ricca d'acqua. Bruno: secca o suolo nudo.",
    "swir" to "Il fumo quasi sparisce. Arancio: fuochi. Rosso-bruno: bruciato di recente. Verde: vegetazione. Nero: acqua.",
    "fire" to "In ciano i punti roventi al passaggio: incendi, torce di gas, altiforni. I tetti metallici possono ingannare.")

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SchermataRipresa(vm: Modello, id: Int) {
    val ctx = LocalContext.current; val giro = rememberCoroutineScope()
    val risorsa = vm.ripresa(id); LaunchedEffect(id) { risorsa.serve() }
    val a = risorsa.dati; val r = a?.r
    val vista = remember(id) { Vista(r?.rapporto ?: 1f) }
    LaunchedEffect(r?.rapporto) { r?.let { if (vista.rapporto != it.rapporto) { vista.rapporto = it.rapporto; vista.tutta() } } }
    var modo by rememberSaveable { mutableStateOf(Modo.GUARDA) }
    var forma by remember { mutableStateOf<Forma>(emptyList()) }
    var oggetti by rememberSaveable { mutableStateOf(true) }; var note by rememberSaveable { mutableStateOf(true) }; var solo by rememberSaveable { mutableStateOf<String?>(null) }
    var scelto by rememberSaveable { mutableIntStateOf(0) }; var nota by rememberSaveable { mutableIntStateOf(0) }; var segno by remember { mutableStateOf<Pair<Double, Double>?>(null) }
    var foglio by remember { mutableStateOf(false) }; var menu by remember { mutableStateOf(false) }; var salva by remember { mutableStateOf(false) }; var rileva by remember { mutableStateOf(false) }; var spettro by remember { mutableStateOf(false) }; var manda by remember { mutableStateOf(false) }
    var altra by rememberSaveable { mutableStateOf<Pair<String, String>?>(null) }   // (nome, url) della vista spettrale mostrata
    var leggenda by rememberSaveable { mutableStateOf("") }
    val domanda = remember { mutableStateOf<Domanda?>(null) }; Chiedi(domanda)
    var tentativo by remember { mutableIntStateOf(0) }; var errore by remember { mutableStateOf<String?>(null) }
    val url = altra?.second ?: r?.url
    val immagini = immaginiGrandi(vm, listOf(url), tentativo) { errore = it }
    val rapportoPixel = r?.let { it.larga.toDouble() / it.alta.coerceAtLeast(1) } ?: 1.0

    val visti = a?.oggetti.orEmpty().filter { solo == null || it.classe == solo }
    val verifiche = remember(a) { a?.let { x -> x.oggetti.orEmpty().associate { it.n to verificaDi(it, x.verifiche) } }.orEmpty() }
    fun verifica(o: Oggetto): Verifica? = verifiche[o.n]
    val oggetto = visti.firstOrNull { it.n == scelto }
    val annotazione = a?.annotazioni?.firstOrNull { it.id == nota }
    fun vicino(o: Offset, px: Float): Oggetto? = if (!oggetti) null else visti.map { it to (vista.aSchermo(it.cx, it.cy) - o).getDistance() }.filter { (x, d) -> d < maxOf(px, raggio(x.forma).toFloat() * vista.misura.width) }.minByOrNull { it.second }?.first

    val disegno = remember(modo) {
        if (modo != Modo.MISURA && modo != Modo.RETTANGOLO) null else object : Trascinamento {
            var prima: Forma = emptyList(); var da = 0.0 to 0.0
            override fun inizio(p: Offset): Boolean { prima = forma; da = dentro(vista.frazione(p)); return true }
            override fun muovi(p: Offset) { val b = dentro(vista.frazione(p)); forma = if (modo == Modo.MISURA) listOf(da, b) else listOf(da, b.first to da.second, b, da.first to b.second) }
            override fun fine() {}
            override fun annulla() { forma = prima }
        }
    }
    fun cambia(m: Modo) { modo = if (modo == m) Modo.GUARDA else m; forma = emptyList(); scelto = 0; nota = 0; segno = null }

    Column(Modifier.fillMaxSize()) {
        Testata(r?.dataTesto?.ifEmpty { data(r.data) } ?: "Ripresa", { if (modo != Modo.GUARDA) cambia(modo) else vm.indietro() }, r?.nome, azioni = {
            Icona(Icons.Outlined.Info, "Dati e oggetti", attiva = a != null) { foglio = true }
            Box {
                Icona(Icons.Outlined.MoreVert, "Altre azioni", attiva = a != null) { menu = true }
                DropdownMenu(menu, { menu = false }, containerColor = Tinta.pannelloAlto) {
                    VoceMenu("Condividi", Icons.Outlined.Share) { menu = false; manda = true }
                    r?.let { x -> VoceMenu("Vai allo studio", Icons.Outlined.FolderOpen) { menu = false; vm.apri("studio", x.studioId) } }
                    r?.affine?.let { f -> VoceMenu("Vedi sulla mappa", Icons.Outlined.Public) { menu = false; val p = f.punto(.5, .5); vm.punto = p; vm.vai(Scheda.MAPPA); vm.mappa.vai(p, 15.0) } }
                    VoceMenu("Elimina la ripresa", Icons.Outlined.DeleteOutline, Tinta.pericolo) {
                        menu = false; domanda.value = Domanda("Eliminare la ripresa?", "Si cancella dal server con i suoi confronti, gli oggetti rilevati e le annotazioni. Non si può annullare.", "Elimina") { vm.elimina("capture", id, r?.studioId) { vm.chiudi("ripresa", id) } }
                    }
                }
            }
        })
        FasciaCopia(risorsa.stato.salvata())
        Banco({
            val im = immagini.firstOrNull()
            when {
                a == null -> Esito(risorsa.stato, { risorsa.aggiorna() }) { }
                errore != null -> Vuoto("Immagine non disponibile", errore!!, Icons.Outlined.CloudOff, "Riprova") { tentativo++ }
                im == null -> Attesa(testo = "Scarico l'immagine…")
                else -> Visore(vista, listOf(Strato(im)), "Ripresa ${r?.nome}", tocco = { o ->
                    when (modo) {
                        Modo.LINEA, Modo.AREA -> forma = forma + dentro(vista.frazione(o))
                        Modo.GUARDA -> {
                            val x = vicino(o, 60f); scelto = x?.n ?: 0; segno = null
                            nota = if (x == null && note) a.annotazioni.filter { n -> n.punti.any { (vista.aSchermo(it) - o).getDistance() < 60 } || dentroPoligono(n.punti, vista.frazione(o)) && n.tipo in setOf("rect", "polygon") }.minByOrNull { raggio(it.punti) }?.id ?: 0 else 0
                        }
                        else -> {}
                    }
                }, lungo = { if (modo == Modo.GUARDA) { segno = dentro(vista.frazione(it)); scelto = 0; nota = 0 } }, trascina = { disegno }) { v ->
                    if (oggetti) visti.forEach { o -> oggettoDisegnato(v, o, o.n == scelto, verifica(o)?.esito) }
                    if (oggetti && solo == null) a.verifiche.filter { it.origine == "manual" }.forEach { x -> drawPath(v.percorso(x.forma), Tinta.verde, style = Stroke(1.6f * density, pathEffect = PathEffect.dashPathEffect(floatArrayOf(8f, 6f)))) }
                    if (note) a.annotazioni.forEach { annotazioneDisegnata(v, it, it.id == nota) }
                    if (forma.isNotEmpty()) formaDisegnata(v, forma, modo in setOf(Modo.RETTANGOLO, Modo.AREA), Tinta.magenta)
                    segno?.let { mirino(v.aSchermo(it), Tinta.magenta) }
                    r?.terra?.let { barraScala(v, it.first) }
                }
            }
            altra?.let { Targa(it.first + "  ✕", Modifier.align(Alignment.TopStart).padding(8.dp).clickable { altra = null }.background(Tinta.vuoto), Tinta.ambra) }
            Column(Modifier.align(Alignment.TopEnd).padding(8.dp), Arrangement.spacedBy(8.dp)) {
                TastoMappa(if (oggetti) Icons.Outlined.Visibility else Icons.Outlined.VisibilityOff, if (oggetti) "Nascondi gli oggetti" else "Mostra gli oggetti", oggetti) { oggetti = !oggetti }
                TastoMappa(Icons.Outlined.FitScreen, "Tutta l'immagine") { vista.tutta() }
                if (a != null && (a.nir || a.swir)) TastoMappa(Icons.Outlined.Gradient, "Viste spettrali", altra != null) { spettro = true }
            }
        }) {
            HorizontalDivider(color = Tinta.filoForte)
            Column(Modifier.heightIn(max = 300.dp).verticalScroll(rememberScrollState()).padding(horizontal = 12.dp)) {
                val f = r?.affine; val terra = r?.terra
                when {
                    r == null -> {}
                    altra != null && modo == Modo.GUARDA && oggetto == null && annotazione == null && segno == null -> Text(leggenda, Modifier.padding(vertical = 10.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                    modo == Modo.MISURA -> {
                        val t = if (forma.size == 2) misura(forma, terra, f) else null
                        Istruzione(t ?: if (terra == null) "Trascina da un punto all'altro. La ripresa non ha una scala: la misura è in pixel." else "Trascina da un punto all'altro.", t != null)
                        // Sempre presenti: comparendo a meta' del gesto sposterebbero l'immagine sotto il dito.
                        AzioniForma({ forma = emptyList() }, forma.size == 2, forma.isNotEmpty()) { salva = true }
                    }
                    modo != Modo.GUARDA -> {
                        val minimo = if (modo == Modo.AREA) 3 else 2
                        val m = if (modo == Modo.LINEA) lunghezza(forma, terra) else if (terra != null && forma.size > 2) Geo.superficie(Geo.area(forma, terra.first, terra.second)) else null
                        Istruzione(when { modo == Modo.RETTANGOLO && forma.isEmpty() -> "Trascina da un angolo all'altro."; modo == Modo.RETTANGOLO -> m ?: ""; forma.size < minimo -> "Tocca i punti ${if (modo == Modo.AREA) "del contorno" else "della linea"}: ${forma.size} su almeno $minimo."; else -> (m ?: "") + " · ${forma.size} punti" }, forma.size >= minimo)
                        AzioniForma({ forma = if (modo == Modo.RETTANGOLO) emptyList() else forma.dropLast(1) }, forma.size >= minimo, forma.isNotEmpty()) { salva = true }
                    }
                    oggetto != null -> DettaglioOggetto(vm, a, oggetto, verifica(oggetto)) { scelto = 0 }
                    annotazione != null -> Column(Modifier.padding(vertical = 10.dp)) {
                        Text(annotazione.nome ?: "Annotazione", style = MaterialTheme.typography.titleMedium, color = Tinta.da(annotazione.colore))
                        when (annotazione.tipo) { "measure" -> misura(annotazione.punti, terra, f)?.let { Text(it) }; "polyline" -> lunghezza(annotazione.punti, terra)?.let { Text(it) }; else -> terra?.let { Text(Geo.superficie(Geo.area(annotazione.punti, it.first, it.second))) } }
                        annotazione.note?.let { Text(it, color = Tinta.tenue) }
                        Row(Modifier.padding(top = 8.dp), Arrangement.spacedBy(8.dp)) { Tasto("Elimina", icona = Icons.Outlined.DeleteOutline, colore = Tinta.pericolo) { domanda.value = Domanda("Eliminare l'annotazione?", annotazione.nome ?: "", "Elimina") { nota = 0; vm.elimina("annotation", annotazione.id, null) { risorsa.aggiorna() } } } }
                    }
                    segno != null -> Column(Modifier.padding(vertical = 10.dp)) {
                        val p = f?.punto(segno!!.first, segno!!.second)
                        if (p == null) Text("Questa ripresa non ha coordinate.", color = Tinta.tenue) else {
                            val c = Geo.testo(p, Preferenze.coordinate); Dato("Punto", c) { copiaTesto(ctx, "Coordinate", c) }
                            FilaScorrevole(Modifier.padding(top = 6.dp)) { Tasto("Apri in Mappe", icona = Icons.Outlined.Navigation) { apriMappe(ctx, p) }; Tasto("Condividi", icona = Icons.Outlined.Share) { condividiTesto(ctx, "$c\nhttps://www.google.com/maps?q=" + Geo.gradi(p).replace(" ", "")) } }
                        }
                    }
                }
            }
            val lavoro = vm.attivi.firstOrNull { it.tipo == "detect" && it.param.int("capture_id") == id }
            if (lavoro != null) Column(Modifier.padding(horizontal = 12.dp, vertical = 6.dp)) {
                LinearProgressIndicator({ lavoro.avanzamento / 100f }, Modifier.fillMaxWidth(), color = Tinta.ciano, trackColor = Tinta.filo, drawStopIndicator = {})
                Row(verticalAlignment = Alignment.CenterVertically) { Text(lavoro.messaggio, Modifier.weight(1f), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue); TextButton({ vm.annulla(lavoro) }) { Text("Annulla") } }
            }
            FilaScorrevole(Modifier.navigationBarsPadding().padding(vertical = 8.dp), 12.dp) {
                if (a?.rilevabile == true && lavoro == null) Gettone(if (a.oggetti == null) "Rileva oggetti" else "Rileva di nuovo", false, icona = Icons.Outlined.CenterFocusStrong) { rileva = true }
                Gettone("Misura", modo == Modo.MISURA, icona = Icons.Outlined.Straighten, attivo = a != null) { cambia(Modo.MISURA) }
                Gettone("Riquadro", modo == Modo.RETTANGOLO, icona = Icons.Outlined.CropSquare, attivo = a != null) { cambia(Modo.RETTANGOLO) }
                Gettone("Area", modo == Modo.AREA, icona = Icons.Outlined.Polyline, attivo = a != null) { cambia(Modo.AREA) }
                Gettone("Linea", modo == Modo.LINEA, icona = Icons.Outlined.Timeline, attivo = a != null) { cambia(Modo.LINEA) }
            }
        }
    }

    if (rileva && r != null) DialogoRileva(r, { rileva = false }) { fid, piccoli, modello -> rileva = false; vm.avvia("detect", j("capture_id" to id, "study_id" to r.studioId, "confidence" to fid, "small_objects" to piccoli, "model" to modello)) }
    if (salva && a != null) {
        var nome by remember { mutableStateOf("") }; var testo by remember { mutableStateOf("") }; var colore by remember { mutableStateOf(COLORI[0]) }; var invio by remember { mutableStateOf(false) }
        Dialogo("Salva l'annotazione", { salva = false }, "Salva", !invio, onConferma = {
            invio = true; val tipo = when (modo) { Modo.MISURA -> "measure"; Modo.RETTANGOLO -> "rect"; Modo.LINEA -> "polyline"; else -> "polygon" }
            vm.annota(a, tipo, forma, colore, nome.trim().ifEmpty { null }, testo.trim().ifEmpty { null }) { invio = false }.invokeOnCompletion { if (invio) { salva = false; forma = emptyList(); modo = Modo.GUARDA } }
        }) {
            Campo(nome, { nome = it }, "Nome"); Campo(testo, { testo = it }, "Note", righe = 2)
            Row(Modifier.padding(top = 10.dp), Arrangement.spacedBy(8.dp)) { COLORI.forEach { c -> Box(Modifier.size(40.dp).clip(MaterialTheme.shapes.small).background(Tinta.da(c)).border(if (c == colore) 3.dp else 0.dp, if (c == colore) Tinta.testo else Color.Transparent, MaterialTheme.shapes.small).clickable(onClickLabel = "Colore $c") { colore = c }) } }
        }
    }
    if (spettro && a != null) Dialogo("Viste spettrali", { spettro = false }, null, annulla = "Chiudi") {
        var attesa by remember { mutableStateOf<String?>(null) }
        Scelta("Colori naturali", null, altra == null) { altra = null; spettro = false }
        SPETTRI.filter { (k, _) -> if (k in setOf("ndvi", "ndwi", "false_color_ir")) a.nir else a.swir }.forEach { (k, n) ->
            Scelta(n, if (attesa == k) "Un momento…" else null, altra?.first == n, attesa == null) {
                attesa = k; vm.fai("spectral_view", j("capture_id" to id, "mode" to k), paziente = true, errore = { attesa = null; vm.avviso(it.message!!) }) { o -> attesa = null; altra = n to o.str("url"); spettro = false
                    val fuochi = o.optJSONObject("fire")?.let { x -> x.int("total_groups").let { q -> if (q == 0) "Nessun punto rovente." else quanti(q, "gruppo", "gruppi") + " di punti roventi" + (x.dblN("area_m2")?.let { ", " + Geo.superficie(it) } ?: "") + "." } }
                    leggenda = listOfNotNull(fuochi, COLORI_SPETTRI[k], o.strN("note")?.let { "Attenzione: $it" }).joinToString(" ") }
            }
        }
    }
    if (manda && r != null) DialogoCondividi(vm, { manda = false }, mapOf("kind" to "capture", "ref_id" to "$id", "study_id" to "${r.studioId}")) {
        val f = vm.api.immagine(r.url)
        // Il server vuole un'immagine entro 10 MB: si manda la copia ridotta, che per una scheda basta.
        File(ctx.cacheDir, "invio").apply { mkdirs() }.resolve("ripresa.jpg").also { d -> kotlinx.coroutines.withContext(kotlinx.coroutines.Dispatchers.IO) {
            val o = android.graphics.BitmapFactory.Options().apply { inJustDecodeBounds = true }; android.graphics.BitmapFactory.decodeFile(f.path, o)
            var s = 1; while (maxOf(o.outWidth, o.outHeight) / s > 4096) s *= 2
            val b = android.graphics.BitmapFactory.decodeFile(f.path, android.graphics.BitmapFactory.Options().apply { inSampleSize = s }) ?: throw ApiErrore("immagine", 0, "L'immagine non si apre.")
            d.outputStream().use { b.compress(Bitmap.CompressFormat.JPEG, 90, it) }; b.recycle()
        } }
    }
    if (foglio && a != null) ModalBottomSheet({ foglio = false }, containerColor = Tinta.pannello, contentColor = Tinta.testo) {
        FoglioRipresa(vm, a, solo, { solo = it }, { o -> foglio = false; oggetti = true; solo = solo?.takeIf { it == o.classe }; scelto = o.n; nota = 0; modo = Modo.GUARDA; val g = raggio(o.forma); vista.inquadra(o.cx - g * 4, o.cy - g * 4 * rapportoPixel, o.cx + g * 4, o.cy + g * 4 * rapportoPixel) }) { n -> foglio = false; note = true; nota = n.id; scelto = 0; modo = Modo.GUARDA; vista.inquadra(n.punti.minOf { it.first }, n.punti.minOf { it.second }, n.punti.maxOf { it.first }, n.punti.maxOf { it.second }) }
    }
}

private fun dentro(p: Pair<Double, Double>) = p.first.coerceIn(0.0, 1.0) to p.second.coerceIn(0.0, 1.0)
private fun misura(f: Forma, terra: Pair<Double, Double>?, a: Affine?): String? {
    if (f.size < 2 || terra == null) return null
    val m = hypot((f[1].first - f[0].first) * terra.first, (f[1].second - f[0].second) * terra.second)
    val az = a?.let { Geo.azimut(it.punto(f[0].first, f[0].second), it.punto(f[1].first, f[1].second)) }
    return Geo.metri(m) + (az?.let { " · ${it.toInt()}° ${Geo.rosa(it)}" } ?: "")
}
private fun lunghezza(f: Forma, terra: Pair<Double, Double>?): String? = if (terra == null || f.size < 2) null else Geo.metri(f.zipWithNext { p, q -> hypot((q.first - p.first) * terra.first, (q.second - p.second) * terra.second) }.sum())

@Composable
private fun Istruzione(testo: String, forte: Boolean) = Text(testo, Modifier.heightIn(min = 46.dp).wrapContentHeight().padding(vertical = 10.dp), style = if (forte) MaterialTheme.typography.titleMedium else MaterialTheme.typography.bodyMedium, color = if (forte) Tinta.testo else Tinta.tenue)
@Composable
private fun AzioniForma(togli: () -> Unit, pronta: Boolean, iniziata: Boolean, salva: () -> Unit) = Row(Modifier.padding(bottom = 8.dp), Arrangement.spacedBy(8.dp)) { Tasto("Annulla", icona = Icons.AutoMirrored.Outlined.Undo, attivo = iniziata, onClick = togli); Tasto("Salva", icona = Icons.Outlined.Save, pieno = true, attivo = pronta, onClick = salva) }

/** L'oggetto scelto: che cosa vede il rilevatore, con quali misure, e la verifica dell'analista. */
@Composable
private fun DettaglioOggetto(vm: Modello, a: RipresaAperta, o: Oggetto, v: Verifica?, chiudi: () -> Unit) {
    val ctx = LocalContext.current; var correggi by remember(o.n) { mutableStateOf(false) }
    Column(Modifier.padding(vertical = 8.dp)) {
        Row(verticalAlignment = Alignment.CenterVertically) {
            Text("${o.n}. ${v?.tipo ?: v?.classe?.let { CLASSI[it]?.first } ?: o.nome}", Modifier.weight(1f), style = MaterialTheme.typography.titleMedium, color = Tinta.classe(o.classe))
            if (v != null) Targa(if (v.esito == "confirmed") "confermato" else "scartato", colore = if (v.esito == "confirmed") Tinta.verde else Tinta.pericolo) else Targa("${percento(o.fiducia)}", colore = Tinta.tenue)
            Icona(Icons.Outlined.Close, "Chiudi", onClick = chiudi)
        }
        val m = if (o.aperturaM != null && o.lunghezzaM != null) "apertura ${decimale(o.aperturaM)} m, lunghezza ${decimale(o.lunghezzaM)} m" else o.misure?.let { "${decimale(it.first)} × ${decimale(it.second)} m" }
        Dato("Misure", m)
        a.r.affine?.let { f -> val c = Geo.testo(f.punto(o.cx, o.cy), Preferenze.coordinate); Dato("Posizione", c) { copiaTesto(ctx, "Coordinate", c) } }
        if (o.tipi.isNotEmpty()) Dato(if (o.tipoAffidabile) "Tipo" else "Tipo (incerto)", o.tipi.take(3).joinToString(", ") { "${it.first} ${percento(it.second)}" })
        else o.motivo?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
        if (o.candidati.isNotEmpty()) Dato("Compatibili", o.candidati.take(4).joinToString(", ") { it.nome })
        FilaScorrevole(Modifier.padding(top = 6.dp)) {
            if (v == null) {
                Tasto("Conferma", icona = Icons.Outlined.Check, colore = Tinta.verde) { vm.verifica(a, o, "confirmed", if (o.classe in CLASSI) o.classe else "other", null) }
                Tasto("Scarta", icona = Icons.Outlined.Close, colore = Tinta.pericolo) { vm.verifica(a, o, "rejected", "other", null) }
            } else Tasto("Togli verifica", icona = Icons.AutoMirrored.Outlined.Undo) { vm.togliVerifica(a, v) }
            Tasto("Correggi", icona = Icons.Outlined.Edit) { correggi = true }
            o.candidati.firstOrNull { it.wiki != null }?.let { k -> Tasto(k.nome, icona = Icons.AutoMirrored.Outlined.OpenInNew) { apriPagina(ctx, k.wiki!!) } }
        }
    }
    if (correggi) {
        var classe by remember { mutableStateOf(v?.classe ?: o.classe.takeIf { it in CLASSI } ?: "other") }; var tipo by remember { mutableStateOf(v?.tipo) }
        val tipi = (o.tipi.map { it.first } + o.candidati.map { it.nome }).distinct()
        Dialogo("Che cos'è?", { correggi = false }, "Salva", onConferma = { correggi = false; vm.verifica(a, o, "confirmed", classe, tipo?.takeIf { classe == o.classe }) }) {
            Column(Modifier.verticalScroll(rememberScrollState())) {
                CLASSI.forEach { (k, n) -> Scelta(n.first, null, classe == k) { classe = k; tipo = null } }
                if (classe == o.classe && tipi.isNotEmpty()) { Titoletto("Tipo"); Scelta("Non indicato", null, tipo == null) { tipo = null }; tipi.forEach { t -> Scelta(t, null, tipo == t) { tipo = t } } }
            }
        }
    }
}

@Composable
private fun DialogoRileva(r: Ripresa, chiudi: () -> Unit, avvia: (Double, Boolean, String) -> Unit) {
    var fid by rememberSaveable { mutableDoubleStateOf(.25) }; var piccoli by rememberSaveable { mutableStateOf(true) }; var modello by rememberSaveable { mutableStateOf("s") }
    Dialogo("Rileva oggetti", chiudi, "Avvia", onConferma = { avvia(fid, piccoli, modello) }) {
        Text("Cerca aerei, elicotteri, navi e veicoli." + (r.risoluzione?.takeIf { it > 1.5 }?.let { " A ${decimale(it)} m per pixel si vedono solo gli oggetti grandi." } ?: ""), color = Tinta.tenue)
        Titoletto("Quanto deve essere sicuro")
        FilaScorrevole { listOf(.15 to "Poco", .25 to "Normale", .4 to "Molto").forEach { (v, n) -> Gettone(n, fid == v) { fid = v } } }
        Interruttore("Anche oggetti piccoli", "Analizza l'immagine ingrandita, a riquadri. Più lento.", piccoli) { piccoli = it }
        Interruttore("Modello più preciso", "Quattro volte più lento.", modello == "m") { modello = if (it) "m" else "s" }
    }
}

/** Dati della ripresa, oggetti per classe, annotazioni. */
@Composable
private fun FoglioRipresa(vm: Modello, a: RipresaAperta, solo: String?, filtra: (String?) -> Unit, vaiOggetto: (Oggetto) -> Unit, vaiNota: (Annotazione) -> Unit) {
    val r = a.r; val ctx = LocalContext.current
    LazyColumn(contentPadding = PaddingValues(16.dp, 0.dp, 16.dp, 32.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
        item {
            Dato("Data", r.dataTesto); Dato("Fonte", r.fonteNome); Dato("Dettaglio", r.dettaglio); Dato("Satellite", r.satellite)
            Dato("Passaggio", r.passaggio?.let { p -> istante(p)?.let { data(p) + " " + oraUtc(it) + " (" + oraLocale(it) + " qui)" } })
            Dato("Nuvole", r.nuvole?.let { percento(it) }); Dato("Immagine", "${r.larga} × ${r.alta} px"); Dato("Risoluzione", r.risoluzione?.let { decimale(it, 2) + " m per pixel" })
            Dato("Superficie", r.terra?.let { Geo.superficie(it.first * it.second) })
            r.affine?.let { f -> val c = Geo.testo(f.punto(.5, .5), Preferenze.coordinate); Dato("Centro", c) { copiaTesto(ctx, "Coordinate", c) } } ?: Dato("Coordinate", "nessuna: la ripresa non è georiferita")
            Dato("Credito", r.credito)
        }
        val o = a.oggetti
        if (o != null) {
            item { Titoletto("Oggetti: ${o.size}"); Text("Modello ${a.modello ?: "n/d"}, ${quando(a.rilevata)} · ${quanti(a.verifiche.size, "verifica", "verifiche")}", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue) }
            val classi = o.groupBy { it.classe }
            if (classi.size > 1) item { FilaScorrevole { Gettone("Tutti", solo == null) { filtra(null) }; classi.forEach { (k, v) -> Gettone("${CLASSI[k]?.second ?: k} ${v.size}", solo == k) { filtra(if (solo == k) null else k) } } } }
            items(o.filter { solo == null || it.classe == solo }, { "o${it.n}" }) { x ->
                Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).clickable { vaiOggetto(x) }, verticalAlignment = Alignment.CenterVertically) {
                    Text("${x.n}", Modifier.width(40.dp), color = Tinta.tenue); Text(x.tipi.firstOrNull()?.takeIf { x.tipoAffidabile }?.first ?: x.nome, Modifier.weight(1f), color = Tinta.classe(x.classe))
                    Text(x.misure?.let { "${decimale(it.first, 0)}×${decimale(it.second, 0)} m  " } ?: "", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue); Text(percento(x.fiducia), style = MaterialTheme.typography.bodySmall)
                }
                Filo()
            }
            item { Interruttore("Verifica completa", "Tutti gli oggetti di questa ripresa sono stati controllati: serve a misurare la qualità del rilevatore.", a.completa) { v -> vm.fai("detection_reviews", j("action" to "complete", "capture_id" to r.id, "complete" to v)) { vm.ripresa(r.id).aggiorna() } } }
        }
        if (a.annotazioni.isNotEmpty()) {
            item { Titoletto("Annotazioni: ${a.annotazioni.size}") }
            items(a.annotazioni, { "n${it.id}" }) { n -> Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).clickable { vaiNota(n) }, verticalAlignment = Alignment.CenterVertically) { Box(Modifier.size(12.dp).background(Tinta.da(n.colore))); Spacer(Modifier.width(12.dp)); Text(n.nome ?: "Senza nome", Modifier.weight(1f)) } }
        }
    }
}

/** Come esce l'immagine dal telefono: nuda, con la striscia dei crediti, o come scheda. La compone il server, com'e' sul sito. */
@Composable
fun DialogoCondividi(vm: Modello, chiudi: () -> Unit, campi: Map<String, String>, immagine: (suspend () -> File)?) {
    val ctx = LocalContext.current; val giro = rememberCoroutineScope()
    var formato by rememberSaveable { mutableStateOf("card") }; var firma by rememberSaveable { mutableStateOf(true) }; var invio by remember { mutableStateOf(false) }
    Dialogo("Condividi", chiudi, if (invio) "Un momento…" else "Condividi", !invio, onConferma = {
        invio = true
        giro.launch {
            try {
                val f = vm.api.composta(campi + mapOf("format" to formato, "signature" to if (firma) "1" else "0"), immagine?.invoke(), "orbitaleye_${campi["kind"]}_${campi["ref_id"]}")
                condividi(ctx, f, if (f.extension == "png") "image/png" else "image/jpeg"); chiudi()
            } catch (e: ApiErrore) { vm.avviso(e.message!!) }
            invio = false
        }
    }) {
        Scelta("Scheda", "Titolo, data, crediti, scala e nord", formato == "card") { formato = "card" }
        if (campi["kind"] == "comparison") Scelta("Prima e dopo", "Le due riprese affiancate", formato == "pair") { formato = "pair" }
        Scelta("Striscia", "L'immagine con i crediti sotto", formato == "strip") { formato = "strip" }
        Scelta("Solo l'immagine", "I crediti vanno scritti a mano", formato == "none") { formato = "none" }
        Interruttore("Firma OrbitalEye", null, firma) { firma = it }
    }
}

/* ------------------------------------------------------------------ disegni sul visore */

private val scritta = Paint(Paint.ANTI_ALIAS_FLAG).apply { typeface = Typeface.create("sans-serif-medium", Typeface.NORMAL) }

/** Un testo leggibile su qualsiasi immagine: un bordo scuro sotto. */
fun DrawScope.etichetta(t: String, o: Offset, c: Color, sp: Float = 12f, centro: Boolean = false) = drawIntoCanvas { k ->
    scritta.textSize = sp * density; scritta.textAlign = if (centro) Paint.Align.CENTER else Paint.Align.LEFT
    scritta.style = Paint.Style.STROKE; scritta.strokeWidth = 3 * density; scritta.color = 0xCC060A10.toInt(); k.nativeCanvas.drawText(t, o.x, o.y, scritta)
    scritta.style = Paint.Style.FILL; scritta.color = c.toArgb(); k.nativeCanvas.drawText(t, o.x, o.y, scritta)
}

private fun DrawScope.fuori(o: Offset, m: Float = 60f) = o.x < -m || o.y < -m || o.x > size.width + m || o.y > size.height + m

fun DrawScope.oggettoDisegnato(v: Vista, o: Oggetto, scelto: Boolean, esito: String?) {
    val c = v.aSchermo(o.cx, o.cy); val lato = raggio(o.forma).toFloat() * v.misura.width
    if (fuori(c, lato + 20)) return
    val colore = if (esito == "rejected") Tinta.spento else Tinta.classe(o.classe)
    if (lato < 3 * density && !scelto) { drawCircle(colore, 2.5f * density, c); return }   // da lontano un contorno sarebbe una macchia
    val contorno = v.percorso(if (o.sagoma.size > 3 && lato > 14 * density) o.sagoma else o.forma)
    if (scelto) drawPath(contorno, colore.copy(alpha = .22f))
    drawPath(contorno, Tinta.vuoto.copy(alpha = .7f), style = Stroke((if (scelto) 5f else 3.4f) * density))
    drawPath(contorno, colore, style = Stroke((if (scelto) 2.6f else 1.6f) * density, pathEffect = if (esito == "rejected") PathEffect.dashPathEffect(floatArrayOf(9f, 7f)) else null))
    if (scelto || lato > 16 * density) etichetta("${o.n}", c + Offset(lato * .7f, -lato * .7f), colore)
    if (esito == "confirmed") drawCircle(Tinta.verde, 3 * density, c)
}

fun DrawScope.formaDisegnata(v: Vista, f: Forma, chiusa: Boolean, colore: Color, spessore: Float = 2f) {
    val p = v.percorso(f, chiusa && f.size > 2)
    if (chiusa && f.size > 2) drawPath(p, colore.copy(alpha = .12f))
    drawPath(p, Tinta.vuoto.copy(alpha = .7f), style = Stroke((spessore + 2) * density)); drawPath(p, colore, style = Stroke(spessore * density))
    f.forEach { val o = v.aSchermo(it); drawCircle(Tinta.vuoto, 5 * density, o); drawCircle(colore, 3.5f * density, o) }
}

fun DrawScope.annotazioneDisegnata(v: Vista, a: Annotazione, scelta: Boolean) {
    val c = Tinta.da(a.colore)
    if (a.tipo == "rect" || a.tipo == "polygon") {
        val p = v.percorso(a.punti)
        if (scelta) drawPath(p, c.copy(alpha = .16f))
        drawPath(p, Tinta.vuoto.copy(alpha = .7f), style = Stroke(4 * density)); drawPath(p, c, style = Stroke((if (scelta) 3f else 2f) * density))
    } else formaDisegnata(v, a.punti, false, c, if (scelta) 3f else 2f)
    val su = a.punti.minBy { it.second }
    a.nome?.let { etichetta(it, v.aSchermo(su) + Offset(0f, -8 * density), c) }
}

fun DrawScope.mirino(o: Offset, c: Color) {
    val l = 18 * density
    for ((spessore, k) in listOf(4f to Tinta.vuoto, 1.6f to c)) { drawCircle(k, 9 * density, o, style = Stroke(spessore * density)); drawLine(k, o - Offset(l, 0f), o - Offset(4 * density, 0f), spessore * density); drawLine(k, o + Offset(4 * density, 0f), o + Offset(l, 0f), spessore * density); drawLine(k, o - Offset(0f, l), o - Offset(0f, 4 * density), spessore * density); drawLine(k, o + Offset(0f, 4 * density), o + Offset(0f, l), spessore * density) }
}

/** La barra di scala: la misura tonda piu' lunga che sta in un terzo dello schermo. */
fun DrawScope.barraScala(v: Vista, largaM: Double) {
    if (largaM <= 0) return
    val perPx = largaM / v.misura.width; val massimo = size.width / 3 * perPx
    val base = 10.0.pow(floor(log10(massimo))); val m = listOf(5.0, 2.0, 1.0).map { it * base }.first { it <= massimo }
    val l = (m / perPx).toFloat(); val x = 12 * density; val y = size.height - v.sotto - 14 * density
    for ((spessore, c) in listOf(5f to Tinta.vuoto.copy(alpha = .8f), 2f to Color.White)) { drawLine(c, Offset(x, y), Offset(x + l, y), spessore * density, StrokeCap.Square); drawLine(c, Offset(x, y - 5 * density), Offset(x, y), spessore * density); drawLine(c, Offset(x + l, y - 5 * density), Offset(x + l, y), spessore * density) }
    etichetta(Geo.metri(m), Offset(x + 4 * density, y - 8 * density), Color.White)
}
