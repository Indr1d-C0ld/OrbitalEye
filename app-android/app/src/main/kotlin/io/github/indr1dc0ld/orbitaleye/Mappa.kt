package io.github.indr1dc0ld.orbitaleye

import android.content.Context
import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.Paint
import android.graphics.RectF
import android.util.LruCache
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.Box
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.foundation.layout.padding
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Text
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Rect
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.Stroke
import androidx.compose.ui.graphics.drawscope.drawIntoCanvas
import androidx.compose.ui.graphics.nativeCanvas
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.unit.dp
import kotlinx.coroutines.CoroutineScope
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Semaphore
import kotlinx.coroutines.sync.withPermit
import okhttp3.Request
import kotlin.math.floor
import kotlin.math.ln
import kotlin.math.pow

/** Dove guarda la mappa: centro in Mercatore [0,1], zoom dei tasselli con la virgola. */
class VistaMappa(x: Double = .5, y: Double = .36, z: Double = 2.0) {
    var x by mutableDoubleStateOf(x); private set
    var y by mutableDoubleStateOf(y); private set
    var z by mutableDoubleStateOf(z); private set
    var schermo by mutableStateOf(Size.Zero)
    var lato = 256.0            // pixel di un tassello a zoom intero, secondo la densita'
    private var daInquadrare: Pair<Riquadro, Double>? = null

    private val mondo get() = lato * 2.0.pow(z)
    fun aSchermo(lon: Double, lat: Double) = Offset(((Geo.mercX(lon) - x) * mondo + schermo.width / 2).toFloat(), ((Geo.mercY(lat) - y) * mondo + schermo.height / 2).toFloat())
    fun aSchermo(p: Punto) = aSchermo(p.lon, p.lat)
    fun punto(o: Offset) = Punto(Geo.latDi((y + (o.y - schermo.height / 2) / mondo).coerceIn(0.0, 1.0)), Geo.lonDi((x + (o.x - schermo.width / 2) / mondo).coerceIn(0.0, 1.0)))
    val centro get() = punto(Offset(schermo.width / 2, schermo.height / 2))
    /** Metri per pixel di schermo al centro. */
    val metriPixel get() = 40075016.686 * kotlin.math.cos(Math.toRadians(centro.lat)) / mondo

    private fun zoom(v: Double): Double { val minimo = if (schermo.height > 0) (ln(schermo.height / lato) / ln(2.0)).coerceIn(0.0, 3.0) else 1.0; return v.coerceIn(minimo, 19.5) }
    fun muovi(c: Offset, d: Offset, k: Float) {
        val px = x + (c.x - schermo.width / 2) / mondo; val py = y + (c.y - schermo.height / 2) / mondo
        z = zoom(z + ln(k.toDouble()) / ln(2.0))
        metti(px - (c.x + d.x - schermo.width / 2) / mondo, py - (c.y + d.y - schermo.height / 2) / mondo)
    }
    private fun metti(nx: Double, ny: Double) {
        val mezzo = schermo.height / 2 / mondo
        x = nx.coerceIn(0.0, 1.0); y = if (mezzo * 2 >= 1) .5 else ny.coerceIn(mezzo, 1 - mezzo)
    }
    fun vai(p: Punto, zoom: Double = z) { z = this.zoom(zoom); metti(Geo.mercX(p.lon), Geo.mercY(p.lat)) }
    fun inquadra(r: Riquadro, spazio: Double = .75) {
        if (schermo.width <= 0) { daInquadrare = r to spazio; return }
        vai(Punto(Geo.latDi((Geo.mercY(r.nord) + Geo.mercY(r.sud)) / 2), r.centro.lon), Geo.zoomPer(r, schermo.width * spazio, schermo.height * spazio, lato).coerceAtMost(18.0))
    }
    fun misurata(s: Size) { schermo = s; daInquadrare?.let { daInquadrare = null; inquadra(it.first, it.second) } ?: metti(x, y) }
}

/** Gli sfondi, gli stessi del sito: arrivano da Esri, che vede quali zone si guardano ma non chi le studia. */
private enum class Sfondo(val servizio: String, val massimo: Int, val credito: String) {
    SATELLITE("World_Imagery", 19, "Sfondo: Esri, Maxar, Earthstar Geographics, GIS User Community"),
    STRADE("World_Street_Map", 19, "Sfondo: Esri, HERE, Garmin, © OpenStreetMap contributors");
    fun url(z: Int, x: Int, y: Int) = "https://server.arcgisonline.com/ArcGIS/rest/services/$servizio/MapServer/tile/$z/$y/$x"
}

private object Tasselli {
    private val memoria = object : LruCache<String, Bitmap>(40 * 1024) { override fun sizeOf(key: String, value: Bitmap) = value.byteCount / 1024 }
    private val inCorso = HashSet<String>()
    private val mancanti = HashMap<String, Long>()
    private val posti = Semaphore(6)
    var versione by mutableIntStateOf(0)

    fun prendi(u: String): Bitmap? = memoria.get(u)

    fun chiedi(ctx: Context, u: String, giro: CoroutineScope) {
        synchronized(inCorso) { if (u in inCorso || (mancanti[u] ?: 0) > System.currentTimeMillis()) return; inCorso += u }
        giro.launch(Dispatchers.IO) {
            var b: Bitmap? = null
            try {
                posti.withPermit {
                    Rete.tasselli(ctx).newCall(Request.Builder().url(u).header("User-Agent", Rete.agente).build()).execute().use { r ->
                        if (r.isSuccessful) b = r.body.bytes().let { BitmapFactory.decodeByteArray(it, 0, it.size, BitmapFactory.Options().apply { inPreferredConfig = Bitmap.Config.RGB_565 }) }
                    }
                }
            } catch (_: java.io.IOException) { } finally {
                synchronized(inCorso) { inCorso -= u; if (b == null) mancanti[u] = System.currentTimeMillis() + 20_000 }
            }
            b?.let { memoria.put(u, it); versione++ }
        }
    }
}

@Composable
fun Mappa(vista: VistaMappa, modifier: Modifier = Modifier, tocco: (Offset) -> Unit = {}, lungo: (Offset) -> Unit = {}, trascina: () -> Trascinamento? = { null },
          credito: Boolean = true, sopra: DrawScope.(VistaMappa) -> Unit = {}) {
    val ctx = LocalContext.current; val giro = rememberCoroutineScope()
    val sfondo = if (Preferenze.sfondo == "strade") Sfondo.STRADE else Sfondo.SATELLITE
    val suTocco by rememberUpdatedState(tocco); val suLungo by rememberUpdatedState(lungo); val suTrascina by rememberUpdatedState(trascina)
    val densita = LocalContext.current.resources.displayMetrics.density
    // Un tassello da 256 pixel largo 256 dp sarebbe sgranato: a densita' alta se ne usano di piu' fitti.
    remember(vista) { vista.lato = 256.0 * (densita / 2).coerceIn(1f, 1.6f); vista }
    val pennello = remember { Paint(Paint.FILTER_BITMAP_FLAG) }
    val meta = remember { RectF() }; val pezzo = remember { android.graphics.Rect() }

    fun visibili(z: Int): List<Pair<Int, Int>> {
        val n = 1 shl z; val passo = vista.lato * 2.0.pow(vista.z - z)
        if (vista.schermo.width <= 0) return emptyList()
        val x0 = floor(vista.x * n - vista.schermo.width / 2 / passo).toInt(); val x1 = floor(vista.x * n + vista.schermo.width / 2 / passo).toInt()
        val y0 = floor(vista.y * n - vista.schermo.height / 2 / passo).toInt(); val y1 = floor(vista.y * n + vista.schermo.height / 2 / passo).toInt()
        return (y0.coerceAtLeast(0)..y1.coerceAtMost(n - 1)).flatMap { y -> (x0.coerceAtLeast(0)..x1.coerceAtMost(n - 1)).map { it to y } }
    }
    fun livello() = (vista.z + .35).toInt().coerceIn(0, sfondo.massimo)

    LaunchedEffect(vista, sfondo) {
        snapshotFlow { listOf(vista.x, vista.y, vista.z, vista.schermo) }.collectLatest {
            delay(60)
            val z = livello()
            visibili(z).sortedBy { (x, y) -> val n = 1 shl z; (x + .5 - vista.x * n).pow(2) + (y + .5 - vista.y * n).pow(2) }.take(80)
                .forEach { (x, y) -> sfondo.url(z, x, y).let { if (Tasselli.prendi(it) == null) Tasselli.chiedi(ctx, it, giro) } }
        }
    }
    Box(modifier.background(Color(0xFF0A141D)).clipToBounds()) {
        Canvas(Modifier.fillMaxSize().onSizeChanged { vista.misurata(Size(it.width.toFloat(), it.height.toFloat())) }.semantics { contentDescription = "Mappa" }
            .gesti(vista, { suTocco(it) }, { vista.muovi(it, Offset.Zero, 2f) }, { suLungo(it) }, { c, d, z -> vista.muovi(c, d, z) }, trascina = { suTrascina() })) {
            Tasselli.versione
            val z = livello(); val n = 1 shl z; val passo = vista.lato * 2.0.pow(vista.z - z)
            drawIntoCanvas { tela ->
                for ((x, y) in visibili(z)) {
                    val sx = ((x - vista.x * n) * passo + size.width / 2).toFloat(); val sy = ((y - vista.y * n) * passo + size.height / 2).toFloat()
                    meta.set(sx, sy, sx + passo.toFloat() + .5f, sy + passo.toFloat() + .5f)
                    val b = Tasselli.prendi(sfondo.url(z, x, y))
                    if (b != null) { tela.nativeCanvas.drawBitmap(b, null, meta, pennello); continue }
                    // Finche' non arriva, il pezzo del tassello piu' largo che si ha gia'.
                    for (k in 1..5) {
                        if (z - k < 0) break
                        val g = Tasselli.prendi(sfondo.url(z - k, x shr k, y shr k)) ?: continue
                        val q = g.width / (1 shl k); if (q < 1) break
                        val px = (x and ((1 shl k) - 1)) * q; val py = (y and ((1 shl k) - 1)) * q
                        pezzo.set(px, py, px + q, py + q); tela.nativeCanvas.drawBitmap(g, pezzo, meta, pennello); break
                    }
                }
            }
            sopra(vista)
        }
        if (credito) Text(sfondo.credito, Modifier.align(Alignment.BottomStart).background(Tinta.vuoto.copy(alpha = .6f)).padding(horizontal = 4.dp, vertical = 1.dp), style = MaterialTheme.typography.labelSmall, color = Tinta.tenue, maxLines = 1)
    }
}

/* ------------------------------------------------------------------ disegni sulla mappa */

fun DrawScope.riquadroMappa(v: VistaMappa, r: Riquadro, colore: Color, pieno: Float = .10f, spessore: Float = 1.6f) {
    val a = v.aSchermo(r.ovest, r.nord); val b = v.aSchermo(r.est, r.sud); val s = Size(b.x - a.x, b.y - a.y)
    if (b.x < 0 || b.y < 0 || a.x > size.width || a.y > size.height) return
    drawRect(colore.copy(alpha = pieno), a, s); drawRect(colore, a, s, style = Stroke(spessore * density))
}

/** Un punto che si vede su qualsiasi sfondo: bordo scuro sotto. */
fun DrawScope.puntoMappa(o: Offset, colore: Color, raggio: Float = 6f) {
    drawCircle(Tinta.vuoto, (raggio + 1.6f) * density, o); drawCircle(colore, raggio * density, o)
}
fun DrawScope.miaPosizione(o: Offset) { drawCircle(Color(0x334FA8FF), 18 * density, o); drawCircle(Color.White, 8 * density, o); drawCircle(Color(0xFF2F8CFF), 6 * density, o) }

/** L'area da scegliere: si trascina intera, o dagli angoli. */
class SceltaArea(private val vista: VistaMappa, private val densita: Float, val area: MutableState<Riquadro?>) : Trascinamento {
    private var angolo = -1; private var prima: Riquadro? = null; private var presa = Offset.Zero

    private fun rett(r: Riquadro) = Rect(vista.aSchermo(r.ovest, r.nord), vista.aSchermo(r.est, r.sud))
    fun angoli(r: Riquadro) = rett(r).let { listOf(it.topLeft, it.topRight, it.bottomRight, it.bottomLeft) }

    override fun inizio(p: Offset): Boolean {
        val r = area.value ?: return false
        prima = r; presa = p
        val vicini = angoli(r).map { (it - p).getDistance() }
        angolo = vicini.indices.minBy { vicini[it] }.takeIf { vicini[it] < 28 * densita } ?: -1
        // L'interno solo se l'area non riempie lo schermo: altrimenti non si potrebbe piu' spostare la mappa.
        val q = rett(r)
        return angolo >= 0 || (q.contains(p) && q.width < vista.schermo.width * .9f && q.height < vista.schermo.height * .9f)
    }
    override fun muovi(p: Offset) {
        val r0 = prima ?: return
        val q = rett(r0)
        val d = p - presa
        val n = when (angolo) {
            0 -> Rect(q.left + d.x, q.top + d.y, q.right, q.bottom); 1 -> Rect(q.left, q.top + d.y, q.right + d.x, q.bottom)
            2 -> Rect(q.left, q.top, q.right + d.x, q.bottom + d.y); 3 -> Rect(q.left + d.x, q.top, q.right, q.bottom + d.y)
            else -> q.translate(d)
        }
        val a = vista.punto(Offset(minOf(n.left, n.right), minOf(n.top, n.bottom))); val b = vista.punto(Offset(maxOf(n.left, n.right), maxOf(n.top, n.bottom)))
        Riquadro(a.lon, b.lat, b.lon, a.lat).takeIf { it.valido }?.let { area.value = it }
    }
    override fun fine() { prima = null }
    override fun annulla() { prima?.let { area.value = it }; prima = null }
}

fun DrawScope.areaScelta(v: VistaMappa, s: SceltaArea, r: Riquadro) {
    riquadroMappa(v, r, Tinta.ciano, .12f, 2f)
    s.angoli(r).forEach { drawCircle(Tinta.vuoto, 9 * density, it); drawCircle(Tinta.ciano, 7 * density, it) }
}
