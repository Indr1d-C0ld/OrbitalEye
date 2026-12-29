package io.github.indr1dc0ld.orbitaleye

import android.graphics.Bitmap
import android.graphics.BitmapFactory
import android.graphics.BitmapRegionDecoder
import android.graphics.Paint
import android.graphics.Rect
import android.graphics.RectF
import android.os.Build
import android.util.LruCache
import androidx.compose.foundation.Canvas
import androidx.compose.foundation.layout.fillMaxSize
import androidx.compose.runtime.Composable
import androidx.compose.runtime.DisposableEffect
import androidx.compose.runtime.LaunchedEffect
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableFloatStateOf
import androidx.compose.runtime.mutableIntStateOf
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.remember
import androidx.compose.runtime.rememberUpdatedState
import androidx.compose.runtime.setValue
import androidx.compose.runtime.snapshotFlow
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Path
import androidx.compose.ui.graphics.drawscope.DrawScope
import androidx.compose.ui.graphics.drawscope.clipRect
import androidx.compose.ui.graphics.drawscope.drawIntoCanvas
import androidx.compose.ui.graphics.nativeCanvas
import androidx.compose.ui.layout.onSizeChanged
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.semantics
import kotlinx.coroutines.DelicateCoroutinesApi
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.GlobalScope
import kotlinx.coroutines.delay
import kotlinx.coroutines.flow.collectLatest
import kotlinx.coroutines.launch
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock
import kotlinx.coroutines.withContext
import java.io.File
import java.io.IOException
import kotlin.math.max
import kotlin.math.min

/**
 * Un'immagine grande (fino a 25 megapixel): una copia ridotta sempre in memoria, e i dettagli a tasselli
 * letti dal file solo dove e quando si ingrandisce. Decodificata intera ne occuperebbe 100 MB.
 */
class ImmagineGrande private constructor(private val lettore: BitmapRegionDecoder, val base: Bitmap) {
    val larga = lettore.width; val alta = lettore.height
    private val turno = Mutex()
    private val tasselli = object : LruCache<Long, Bitmap>(48 * 1024) { override fun sizeOf(key: Long, value: Bitmap) = value.byteCount / 1024 }
    /** Cambia a ogni tassello arrivato: chi disegna lo legge, cosi' si ridisegna. */
    var versione by mutableIntStateOf(0); private set

    private fun chiave(passo: Int, x: Int, y: Int) = (passo.toLong() shl 40) or (x.toLong() shl 20) or y.toLong()
    fun tassello(passo: Int, x: Int, y: Int): Bitmap? = tasselli.get(chiave(passo, x, y))

    suspend fun leggi(passo: Int, x: Int, y: Int) {
        if (tassello(passo, x, y) != null) return
        val lato = LATO * passo
        val b = withContext(Dispatchers.IO) {
            turno.withLock {
                if (lettore.isRecycled) null
                else lettore.decodeRegion(Rect(x * lato, y * lato, min(larga, (x + 1) * lato), min(alta, (y + 1) * lato)), BitmapFactory.Options().apply { inSampleSize = passo })
            }
        } ?: return
        tasselli.put(chiave(passo, x, y), b); versione++
    }

    @OptIn(DelicateCoroutinesApi::class)
    fun chiudi() { GlobalScope.launch(Dispatchers.IO) { turno.withLock { lettore.recycle() } } }

    companion object {
        const val LATO = 512
        private const val BASE = 2048

        suspend fun apri(f: File): ImmagineGrande = withContext(Dispatchers.IO) {
            @Suppress("DEPRECATION")
            val d = (if (Build.VERSION.SDK_INT >= 31) BitmapRegionDecoder.newInstance(f.path) else BitmapRegionDecoder.newInstance(f.path, false))
            var s = 1; while (max(d.width, d.height) / s > BASE) s *= 2
            val b = BitmapFactory.decodeFile(f.path, BitmapFactory.Options().apply { inSampleSize = s }) ?: run { d.recycle(); throw IOException("immagine") }
            ImmagineGrande(d, b)
        }
    }
}

/**
 * Dove si sta guardando. L'immagine e' larga [rapporto] volte la sua altezza *a terra*: le riprese piu'
 * vecchie hanno pixel non quadrati. I punti sono frazioni dell'immagine, come quelli del server.
 */
class Vista(rapportoIniziale: Float) {
    var rapporto by mutableFloatStateOf(rapportoIniziale)
    var schermo by mutableStateOf(Size.Zero); private set
    var scala by mutableFloatStateOf(1f); private set
    private var sposta by mutableStateOf(Offset.Zero)
    var massima = 40f

    /** Margini coperti da comandi sopra l'immagine: «tutta» la fa stare nello spazio libero. */
    var sotto by mutableFloatStateOf(0f)

    private val adatta: Size get() {
        val h = schermo.height - sotto
        return if (schermo.width <= 0 || h <= 0) Size(1f, 1f) else if (schermo.width / h > rapporto) Size(h * rapporto, h) else Size(schermo.width, schermo.width / rapporto)
    }
    val misura: Size get() = adatta.let { Size(it.width * scala, it.height * scala) }
    val origine: Offset get() = sposta

    fun misurata(s: Size) {
        if (s == schermo) return
        val c = if (schermo.width > 0) frazione(Offset(schermo.width / 2, (schermo.height - sotto) / 2)) else null
        schermo = s
        if (c == null || scala == 1f) tutta() else centra(c, scala)
    }
    fun tutta() { scala = 1f; sposta = Offset((schermo.width - adatta.width) / 2, (schermo.height - sotto - adatta.height) / 2) }

    fun aSchermo(x: Double, y: Double): Offset = misura.let { Offset(sposta.x + (x * it.width).toFloat(), sposta.y + (y * it.height).toFloat()) }
    fun aSchermo(p: Pair<Double, Double>) = aSchermo(p.first, p.second)
    fun frazione(p: Offset): Pair<Double, Double> = misura.let { ((p.x - sposta.x) / it.width).toDouble() to ((p.y - sposta.y) / it.height).toDouble() }
    fun centro(): Pair<Double, Double> = frazione(Offset(schermo.width / 2, (schermo.height - sotto) / 2))

    fun muovi(c: Offset, d: Offset, z: Float) {
        val f = frazione(c)
        scala = (scala * z).coerceIn(1f, massima)
        metti(f, c + d)
    }
    fun ingrandisci(c: Offset) = if (scala > min(massima, 6f)) tutta() else muovi(c, Offset.Zero, 2.5f)
    fun centra(f: Pair<Double, Double>, s: Float) { scala = s.coerceIn(1f, massima); metti(f, Offset(schermo.width / 2, (schermo.height - sotto) / 2)) }

    /** Inquadra un rettangolo di frazioni con un po' di terreno attorno. */
    fun inquadra(x1: Double, y1: Double, x2: Double, y2: Double) {
        val a = adatta; val w = ((x2 - x1) * a.width).coerceAtLeast(1.0); val h = ((y2 - y1) * a.height).coerceAtLeast(1.0)
        centra((x1 + x2) / 2 to (y1 + y2) / 2, min(schermo.width / w, (schermo.height - sotto) / h).toFloat() * .5f)
    }

    /** Il punto [f] dell'immagine sotto il punto [p] dello schermo, senza lasciare bordi vuoti dove l'immagine basta. */
    private fun metti(f: Pair<Double, Double>, p: Offset) {
        val m = misura; val h = schermo.height - sotto
        fun ferma(v: Float, lungo: Float, spazio: Float) = if (lungo <= spazio) (spazio - lungo) / 2 else v.coerceIn(spazio - lungo - spazio * .25f, spazio * .25f)
        sposta = Offset(ferma(p.x - (f.first * m.width).toFloat(), m.width, schermo.width), ferma(p.y - (f.second * m.height).toFloat(), m.height, h))
    }

    fun percorso(punti: Forma, chiuso: Boolean = true) = Path().apply {
        punti.forEachIndexed { i, p -> val o = aSchermo(p); if (i == 0) moveTo(o.x, o.y) else lineTo(o.x, o.y) }
        if (chiuso) close()
    }
}

/** Un'immagine nel visore. [opacita] e [taglio] (frazione dello schermo da cui comincia) servono ai confronti. */
class Strato(val immagine: ImmagineGrande, val opacita: Float = 1f, val taglio: Float = 0f)

@Composable
fun Visore(vista: Vista, strati: List<Strato>, descrizione: String, modifier: Modifier = Modifier, tocco: (Offset) -> Unit = {}, lungo: (Offset) -> Unit = {},
           trascina: () -> Trascinamento? = { null }, sopra: DrawScope.(Vista) -> Unit = {}) {
    val suTocco by rememberUpdatedState(tocco); val suLungo by rememberUpdatedState(lungo); val suTrascina by rememberUpdatedState(trascina); val adesso by rememberUpdatedState(strati)
    // Quali dettagli servono: si aspetta un attimo che il dito si fermi.
    LaunchedEffect(vista) {
        snapshotFlow { adesso.map { it.immagine } to Triple(vista.origine, vista.misura, vista.schermo) }.collectLatest { (immagini, _) ->
            delay(90)
            immagini.forEach { im -> visibili(vista, im).forEach { (p, x, y) -> try { im.leggi(p, x, y) } catch (_: Exception) { } } }
        }
    }
    val pennello = remember { Paint(Paint.FILTER_BITMAP_FLAG) }
    val sorgente = remember { Rect() }; val meta = remember { RectF() }
    Canvas(modifier.fillMaxSize().clipToBounds().onSizeChanged { vista.misurata(Size(it.width.toFloat(), it.height.toFloat())) }.semantics { contentDescription = descrizione }
        .gesti(vista, { suTocco(it) }, { vista.ingrandisci(it) }, { suLungo(it) }, { c, d, z -> vista.muovi(c, d, z) }, trascina = { suTrascina() })) {
        val o = vista.origine; val m = vista.misura
        for (s in strati) {
            if (s.opacita <= 0f || s.taglio >= 1f) continue
            val im = s.immagine; im.versione
            pennello.alpha = (s.opacita * 255).toInt().coerceIn(0, 255)
            // Oltre 4 pixel di schermo per pixel d'immagine si vedono i quadretti: e' il dato, non una sfocatura.
            pennello.isFilterBitmap = m.width / im.larga < 4f
            clipRect(left = size.width * s.taglio) {
                drawIntoCanvas { c ->
                    meta.set(o.x, o.y, o.x + m.width, o.y + m.height)
                    c.nativeCanvas.drawBitmap(im.base, null, meta, pennello)
                    // I tasselli su un'immagine semitrasparente si sommerebbero alla base: li' basta quella.
                    if (s.opacita >= 1f) for ((p, x, y) in visibili(vista, im)) {
                        val b = im.tassello(p, x, y) ?: continue
                        val lato = (ImmagineGrande.LATO * p).toFloat(); val kx = m.width / im.larga; val ky = m.height / im.alta
                        sorgente.set(0, 0, b.width, b.height)
                        meta.set(o.x + x * lato * kx, o.y + y * lato * ky, o.x + min(im.larga.toFloat(), (x + 1) * lato) * kx, o.y + min(im.alta.toFloat(), (y + 1) * lato) * ky)
                        c.nativeCanvas.drawBitmap(b, sorgente, meta, pennello)
                    }
                }
            }
        }
        sopra(vista)
    }
}

/** I tasselli (passo, x, y) che servono a questa vista; nessuno se la copia ridotta basta. */
private fun visibili(v: Vista, im: ImmagineGrande): List<Triple<Int, Int, Int>> {
    val m = v.misura; val o = v.origine; val s = v.schermo
    if (s.width <= 0 || m.width <= 0) return emptyList()
    val perPixel = im.larga / m.width   // pixel dell'immagine per pixel di schermo
    var passo = 1; while (passo * 2 <= perPixel) passo *= 2
    if (passo >= im.larga / im.base.width) return emptyList()
    val lato = ImmagineGrande.LATO * passo
    val kx = im.larga / m.width; val ky = im.alta / m.height
    fun da(pos: Float, k: Float): Int = max(0, (-pos * k / lato).toInt())
    val x2 = min((im.larga - 1) / lato, ((s.width - o.x) * kx / lato).toInt()); val y2 = min((im.alta - 1) / lato, ((s.height - o.y) * ky / lato).toInt())
    return (da(o.y, ky)..y2).flatMap { y -> (da(o.x, kx)..x2).map { x -> Triple(passo, x, y) } }.take(60)
}

/** Apre le immagini di [rel] e le chiude quando non servono piu'. Una che manca lascia null al suo posto. */
@Composable
fun immaginiGrandi(vm: Modello, rel: List<String?>, tentativo: Int = 0, errore: (String?) -> Unit = {}): List<ImmagineGrande?> {
    var aperte by remember(rel, tentativo) { mutableStateOf<List<ImmagineGrande?>>(rel.map { null }) }
    LaunchedEffect(rel, tentativo) {
        errore(null)
        rel.forEachIndexed { i, r ->
            if (r == null) return@forEachIndexed
            try { val im = ImmagineGrande.apri(vm.api.immagine(r)); aperte = aperte.toMutableList().also { it[i] = im } }
            catch (e: ApiErrore) { errore(e.message) }
            catch (_: IOException) { errore("L'immagine non si apre.") }
        }
    }
    DisposableEffect(rel, tentativo) { onDispose { aperte.forEach { it?.chiudi() } } }
    return aperte
}
