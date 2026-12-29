package io.github.indr1dc0ld.orbitaleye

import androidx.compose.foundation.background
import androidx.compose.foundation.clickable
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.lazy.LazyColumn
import androidx.compose.foundation.lazy.items
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.PathEffect
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.delay
import kotlin.math.abs

/** Come si guardano le due riprese. */
private enum class Occhio(val nome: String) { TENDA("Tenda"), DISSOLVI("Dissolvenza"), LAMPEGGIA("Lampeggia"), CAMBIAMENTI("Cambiamenti"), CALORE("Intensità") }
private val ALTRE = linkedMapOf("vegetation_change" to "Vegetazione", "burn_change" to "Bruciato", "water_change" to "Acqua", "edges" to "Contorni")
private val STATI = linkedMapOf("appeared" to ("Comparsi" to Tinta.verde), "disappeared" to ("Spariti" to Tinta.magenta), "unchanged" to ("Rimasti" to Tinta.tenue))
private val STATO = mapOf("appeared" to "Comparso", "disappeared" to "Sparito", "unchanged" to "Rimasto")

@OptIn(ExperimentalMaterial3Api::class)
@Composable
fun SchermataConfronto(vm: Modello, id: Int) {
    val ctx = LocalContext.current
    val risorsa = vm.confronto(id); LaunchedEffect(id) { risorsa.serve() }
    val k = risorsa.dati
    val vista = remember(id) { Vista(k?.a?.rapporto ?: 1f) }
    LaunchedEffect(k?.a?.rapporto) { k?.a?.let { if (vista.rapporto != it.rapporto) { vista.rapporto = it.rapporto; vista.tutta() } } }
    var occhio by rememberSaveable { mutableStateOf(Occhio.TENDA) }; var altra by rememberSaveable { mutableStateOf<String?>(null) }
    var taglio by rememberSaveable { mutableFloatStateOf(.5f) }; var opacita by rememberSaveable { mutableFloatStateOf(.5f) }; var acceso by remember { mutableStateOf(false) }
    var zone by rememberSaveable { mutableStateOf(true) }; var stati by rememberSaveable { mutableStateOf(listOf("appeared", "disappeared")) }
    var regione by rememberSaveable { mutableIntStateOf(-1) }; var oggetto by rememberSaveable { mutableIntStateOf(0) }
    var foglio by remember { mutableStateOf(false) }; var menu by remember { mutableStateOf(false) }; var titolo by remember { mutableStateOf(false) }; var manda by remember { mutableStateOf(false) }
    val domanda = remember { mutableStateOf<Domanda?>(null) }; Chiedi(domanda)
    var tentativo by remember { mutableIntStateOf(0) }; var errore by remember { mutableStateOf<String?>(null) }
    LaunchedEffect(occhio) { while (occhio == Occhio.LAMPEGGIA) { acceso = !acceso; delay(700) } }

    val sopra = altra ?: when (occhio) { Occhio.CAMBIAMENTI -> "overlay"; Occhio.CALORE -> "heatmap"; else -> null }
    // Le due riprese restano aperte; la terza immagine si apre solo quando la si guarda.
    val base = immaginiGrandi(vm, listOf(k?.immagini?.get("enhanced_a"), k?.immagini?.get("aligned_b")), tentativo) { errore = it }
    val terza = immaginiGrandi(vm, listOf(sopra?.let { k?.immagini?.get(it) }), tentativo) { errore = it }.first()
    val (ia, ib) = base
    val lw = (ia?.larga ?: k?.a?.larga ?: 1).coerceAtLeast(1).toDouble(); val lh = (ia?.alta ?: k?.a?.alta ?: 1).coerceAtLeast(1).toDouble()
    fun regioneVista(i: Int) = k?.regioni?.getOrNull(i)?.let { vista.inquadra(it.x / lw, it.y / lh, (it.x + it.w) / lw, (it.y + it.h) / lh) }
    fun vai(i: Int) { val n = k?.regioni?.size ?: return; if (n == 0) return; regione = ((i % n) + n) % n; oggetto = 0; zone = true; regioneVista(regione) }
    val oggetti = k?.oggetti.orEmpty().filter { it.stato in stati }

    val tenda = remember(occhio, altra) {
        if (occhio != Occhio.TENDA || altra != null) null else object : Trascinamento {
            var prima = 0f
            // Solo vicino alla linea: altrove il dito sposta l'immagine come sempre.
            override fun inizio(p: Offset): Boolean { prima = taglio; return vista.schermo.width > 0 && abs(p.x - taglio * vista.schermo.width) < 32 * ctx.resources.displayMetrics.density }
            override fun muovi(p: Offset) { taglio = (p.x / vista.schermo.width).coerceIn(.02f, .98f) }
            override fun fine() {}
            override fun annulla() { taglio = prima }
        }
    }

    Column(Modifier.fillMaxSize()) {
        Testata(k?.v?.titolo ?: "Confronto", { vm.indietro() }, k?.let { "${data(it.v.a?.data)} → ${data(it.v.b?.data)}" }, azioni = {
            if (k != null) Icona(if (k.v.salvato) Icons.Outlined.BookmarkAdded else Icons.Outlined.BookmarkAdd, if (k.v.salvato) "Togli dalla biblioteca" else "Salva nella biblioteca", colore = if (k.v.salvato) Tinta.ciano else Tinta.testo) {
                if (k.v.salvato) vm.fai("save_comparison", j("comparison_id" to id, "saved" to false)) { risorsa.aggiorna() } else titolo = true
            }
            Icona(Icons.Outlined.Info, "Dati, zone e oggetti", attiva = k != null) { foglio = true }
            Box {
                Icona(Icons.Outlined.MoreVert, "Altre azioni", attiva = k != null) { menu = true }
                DropdownMenu(menu, { menu = false }, containerColor = Tinta.pannelloAlto) {
                    VoceMenu("Condividi", Icons.Outlined.Share) { menu = false; manda = true }
                    k?.a?.let { x -> VoceMenu("Apri la ripresa di prima", Icons.Outlined.Satellite) { menu = false; vm.apri("ripresa", x.id) } }
                    k?.b?.let { x -> VoceMenu("Apri la ripresa di dopo", Icons.Outlined.Satellite) { menu = false; vm.apri("ripresa", x.id) } }
                    k?.let { x -> VoceMenu("Vai allo studio", Icons.Outlined.FolderOpen) { menu = false; vm.apri("studio", x.v.studioId) } }
                    VoceMenu("Elimina il confronto", Icons.Outlined.DeleteOutline, Tinta.pericolo) { menu = false; domanda.value = Domanda("Eliminare il confronto?", "Le due riprese restano nello studio.", "Elimina") { vm.elimina("comparison", id, k?.v?.studioId) { vm.chiudi("confronto", id) } } }
                }
            }
        })
        FasciaCopia(risorsa.stato.salvata())
        Banco({
            when {
                k == null -> Esito(risorsa.stato, { risorsa.aggiorna() }) { }
                errore != null -> Vuoto("Immagine non disponibile", errore!!, Icons.Outlined.CloudOff, "Riprova") { tentativo++ }
                ia == null || (sopra != null && terza == null) -> Attesa(testo = "Scarico le immagini…")
                else -> {
                    val strati = when {
                        sopra != null -> listOf(Strato(terza!!))
                        ib == null -> listOf(Strato(ia))
                        occhio == Occhio.TENDA -> listOf(Strato(ia), Strato(ib, taglio = taglio))
                        occhio == Occhio.DISSOLVI -> listOf(Strato(ia), Strato(ib, opacita))
                        else -> listOf(Strato(if (acceso) ib else ia))
                    }
                    Visore(vista, strati, "Confronto fra ${data(k.v.a?.data)} e ${data(k.v.b?.data)}", tocco = { o ->
                        val p = vista.frazione(o)
                        val x = oggetti.map { it to (vista.aSchermo(it.x, it.y) - o).getDistance() }.filter { (q, d) -> d < maxOf(56f, raggio(q.forma).toFloat() * vista.misura.width) }.minByOrNull { it.second }?.first
                        oggetto = x?.n ?: 0
                        // Fra le zone sotto il dito vince la piu' piccola: quelle grandi contengono le altre.
                        regione = if (x != null || !zone) -1 else k.regioni.withIndex().filter { (_, r) -> val m = 24 / vista.misura.width; p.first in r.x / lw - m..(r.x + r.w) / lw + m && p.second in r.y / lh - m..(r.y + r.h) / lh + m }.minByOrNull { it.value.w * it.value.h }?.index ?: -1
                    }, trascina = { tenda }) { v ->
                        if (zone) k.regioni.forEachIndexed { i, r ->
                            val a = v.aSchermo(r.x / lw, r.y / lh); val b = v.aSchermo((r.x + r.w) / lw, (r.y + r.h) / lh)
                            if (b.x < 0 || b.y < 0 || a.x > size.width || a.y > size.height) return@forEachIndexed
                            val scelta = i == regione
                            if (!scelta && b.x - a.x < 5 * density) return@forEachIndexed
                            if (scelta) drawRect(Tinta.vuoto, a, Size(b.x - a.x, b.y - a.y), style = Stroke(5 * density))
                            drawRect(if (scelta) Tinta.ambra else Tinta.ambra.copy(alpha = .6f), a, Size(b.x - a.x, b.y - a.y), style = Stroke((if (scelta) 2.4f else 1f) * density))
                        }
                        oggetti.forEach { x ->
                            val c = v.aSchermo(x.x, x.y); val lato = raggio(x.forma).toFloat() * v.misura.width; val colore = STATI[x.stato]?.second ?: Tinta.ciano
                            if (c.x < -lato || c.y < -lato || c.x > size.width + lato || c.y > size.height + lato) return@forEach
                            if (lato < 3 * density && x.n != oggetto) { drawCircle(colore, 2.5f * density, c); return@forEach }
                            val f = v.percorso(x.forma); if (x.n == oggetto) drawPath(f, colore.copy(alpha = .25f))
                            drawPath(f, Tinta.vuoto.copy(alpha = .7f), style = Stroke(3.4f * density))
                            drawPath(f, colore, style = Stroke((if (x.n == oggetto) 2.6f else 1.6f) * density, pathEffect = if (x.stato == "disappeared") PathEffect.dashPathEffect(floatArrayOf(10f, 7f)) else null))
                        }
                        k.annotazioni.forEach { annotazioneDisegnata(v, it, false) }
                        if (occhio == Occhio.TENDA && altra == null && ib != null) {
                            val x = size.width * taglio; val y = size.height / 2
                            drawLine(Tinta.vuoto, Offset(x, 0f), Offset(x, size.height), 4 * density); drawLine(Tinta.ciano, Offset(x, 0f), Offset(x, size.height), 1.6f * density)
                            drawCircle(Tinta.vuoto, 19 * density, Offset(x, y)); drawCircle(Tinta.ciano, 18 * density, Offset(x, y), style = Stroke(1.6f * density)); etichetta("‹ ›", Offset(x, y + 6 * density), Tinta.ciano, 17f, true)
                            etichetta("PRIMA", Offset(x - 60 * density, 22 * density), Color.White, 12f); etichetta("DOPO", Offset(x + 14 * density, 22 * density), Color.White, 12f)
                        } else if (occhio == Occhio.LAMPEGGIA && altra == null) etichetta(if (acceso) "DOPO · ${data(k.v.b?.data)}" else "PRIMA · ${data(k.v.a?.data)}", Offset(12 * density, 24 * density), Color.White, 14f)
                        k.a?.terra?.let { barraScala(v, it.first) }
                    }
                    if (ib == null && sopra == null) Text("Scarico la seconda ripresa…", Modifier.align(Alignment.BottomCenter).background(Tinta.vuoto).padding(8.dp))
                }
            }
            Column(Modifier.align(Alignment.TopEnd).padding(8.dp), Arrangement.spacedBy(8.dp)) {
                TastoMappa(Icons.Outlined.SelectAll, if (zone) "Nascondi le zone cambiate" else "Mostra le zone cambiate", zone) { zone = !zone; regione = -1 }
                TastoMappa(Icons.Outlined.FitScreen, "Tutta l'immagine") { vista.tutta() }
            }
        }) {
            HorizontalDivider(color = Tinta.filoForte)
            if (k != null) {
                val r = k.regioni.getOrNull(regione); val o = k.oggetti.firstOrNull { it.n == oggetto }
                if (occhio == Occhio.DISSOLVI && altra == null) Row(Modifier.padding(horizontal = 16.dp), verticalAlignment = Alignment.CenterVertically) {
                    Text("Prima", style = MaterialTheme.typography.bodySmall); Slider(opacita, { opacita = it }, Modifier.weight(1f).padding(horizontal = 12.dp)); Text("Dopo", style = MaterialTheme.typography.bodySmall)
                }
                Row(Modifier.fillMaxWidth().padding(start = 16.dp, end = 4.dp), verticalAlignment = Alignment.CenterVertically) {
                    Column(Modifier.weight(1f).padding(vertical = 8.dp)) {
                        val punto = (o?.let { it.x to it.y } ?: r?.let { (it.x + it.w / 2) / lw to (it.y + it.h / 2) / lh })?.let { p -> k.a?.affine?.punto(p.first, p.second) }
                        if (o != null) Text("${STATO[o.stato] ?: o.stato}: ${o.tipo ?: o.nome}" + (o.misure?.let { " · ${decimale(it.first, 0)}×${decimale(it.second, 0)} m" } ?: ""), color = STATI[o.stato]?.second ?: Tinta.testo)
                        else if (r != null) Text("Zona ${regione + 1} di ${k.regioni.size}" + (r.area?.let { " · " + Geo.superficie(it) } ?: ""), color = Tinta.ambra)
                        else Text((k.v.area?.let { Geo.superficie(it) + " cambiati · " } ?: "") + percento(k.v.quota) + " · " + quanti(k.v.regioni, "zona", "zone"))
                        if (punto != null) Geo.testo(punto, Preferenze.coordinate).let { c -> Text(c, Modifier.heightIn(min = 32.dp).clickable(onClickLabel = "Copia") { copiaTesto(ctx, "Coordinate", c) }.padding(vertical = 6.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.ciano) }
                        else k.v.oggetti?.let { Text(it, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 2) }
                    }
                    if (k.regioni.isNotEmpty()) { Icona(Icons.Outlined.ChevronLeft, "Zona precedente") { vai(regione - 1) }; Icona(Icons.Outlined.ChevronRight, "Zona successiva") { vai(regione + 1) } }
                }
                avvertenze(k).firstOrNull()?.let { Text(it, Modifier.padding(horizontal = 16.dp).padding(bottom = 6.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.ambra) }
            }
            FilaScorrevole(Modifier.navigationBarsPadding().padding(vertical = 8.dp), 12.dp) {
                Occhio.entries.forEach { o -> Gettone(o.nome, altra == null && occhio == o, attivo = k != null) { occhio = o; altra = null } }
                ALTRE.filter { k?.immagini?.containsKey(it.key) == true }.forEach { (c, n) -> Gettone(n, altra == c) { altra = if (altra == c) null else c } }
            }
        }
    }

    if (titolo && k != null) {
        var t by remember { mutableStateOf(k.v.titolo ?: "") }
        Dialogo("Salva nella biblioteca", { titolo = false }, "Salva", onConferma = { titolo = false; vm.fai("save_comparison", j("comparison_id" to id, "saved" to true, "title" to t.trim())) { risorsa.aggiorna(); vm.avviso("Salvato nella biblioteca.") } }) { Campo(t, { t = it }, "Titolo (facoltativo)") }
    }
    if (manda && k != null) DialogoCondividi(vm, { manda = false }, mapOf("kind" to "comparison", "ref_id" to "$id", "study_id" to "${k.v.studioId}", "view" to (sopra ?: "overlay")), null)
    if (foglio && k != null) ModalBottomSheet({ foglio = false }, containerColor = Tinta.pannello, contentColor = Tinta.testo) {
        LazyColumn(contentPadding = PaddingValues(16.dp, 0.dp, 16.dp, 32.dp), verticalArrangement = Arrangement.spacedBy(4.dp)) {
            item {
                Dato("Prima", k.a?.let { "${it.dataTesto} · ${it.fonteNome}" }); Dato("Dopo", k.b?.let { "${it.dataTesto} · ${it.fonteNome}" })
                Dato("Cambiato", listOfNotNull(percento(k.v.quota), k.v.area?.let { Geo.superficie(it) }).joinToString(" · ")); Dato("Zona", k.zona)
                Dato("Allineamento", when (k.allineamento) { "geo" -> "con le coordinate"; "geo+ecc", "geo_refined" -> "con le coordinate, rifinito"; null, "none" -> "nessuno"; else -> "dai dettagli in comune" } + (k.fiducia?.let { ", fiducia ${percento(it)}" } ?: ""))
                Dato("Metodo", k.metodo)
                avvertenze(k).forEach { Text(it, Modifier.padding(vertical = 4.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.ambra) }
            }
            if (k.oggetti.isNotEmpty()) {
                val per = k.oggetti.groupBy { it.stato }
                item { Titoletto("Oggetti") }
                item { FilaScorrevole { STATI.filter { it.key in per }.forEach { (s, n) -> Gettone("${n.first} ${per[s]!!.size}", s in stati) { stati = if (s in stati) stati - s else stati + s } } } }
                items(oggetti.take(200), { "o${it.n}" }) { x ->
                    Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).clickable { foglio = false; oggetto = x.n; regione = -1; val g = raggio(x.forma); vista.inquadra(x.x - g * 4, x.y - g * 4, x.x + g * 4, x.y + g * 4) }, verticalAlignment = Alignment.CenterVertically) {
                        Box(Modifier.size(10.dp).background(STATI[x.stato]?.second ?: Tinta.ciano)); Spacer(Modifier.width(12.dp)); Text(x.tipo ?: x.nome, Modifier.weight(1f)); Text(x.misure?.let { "${decimale(it.first, 0)}×${decimale(it.second, 0)} m" } ?: "", style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
                    }
                    Filo()
                }
            }
            if (k.regioni.isNotEmpty()) {
                item { Titoletto("Zone cambiate") }
                items(k.regioni.withIndex().toList().take(200), { "r${it.index}" }) { (i, r) ->
                    Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).clickable { foglio = false; vai(i) }, verticalAlignment = Alignment.CenterVertically) { Text("Zona ${i + 1}", Modifier.weight(1f)); Text(r.area?.let { Geo.superficie(it) } ?: "${numero(r.pixel)} px", color = Tinta.tenue) }
                    Filo()
                }
            }
        }
    }
}

/** Quando il risultato va letto con prudenza. */
private fun avvertenze(k: ConfrontoAperto): List<String> = buildList {
    if (k.allineamento == null || k.allineamento == "none") add("Le immagini non sono state allineate: una parte dei cambiamenti può essere solo spostamento.")
    else if (k.dubbio) add("Allineamento incerto: guarda con la tenda se edifici e strade coincidono prima di fidarti delle zone.")
    if (k.nuvoleIgnote.isNotEmpty()) add("Nuvole non riconosciute su ${k.nuvoleIgnote.joinToString(" e ")}: possono comparire come cambiamenti.")
    if (k.a != null && k.b != null && k.a.fonte != k.b.fonte) add("Fonti diverse: luce e colori cambiano anche dove a terra non è cambiato niente.")
}
