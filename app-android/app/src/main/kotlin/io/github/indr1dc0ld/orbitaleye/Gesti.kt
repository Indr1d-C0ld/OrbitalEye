package io.github.indr1dc0ld.orbitaleye

import androidx.compose.foundation.gestures.awaitEachGesture
import androidx.compose.foundation.gestures.awaitFirstDown
import androidx.compose.foundation.gestures.calculateCentroid
import androidx.compose.foundation.gestures.calculatePan
import androidx.compose.foundation.gestures.calculateZoom
import androidx.compose.ui.Modifier
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.input.pointer.PointerEventTimeoutCancellationException
import androidx.compose.ui.input.pointer.pointerInput
import androidx.compose.ui.input.pointer.positionChanged

/**
 * Chi disegna o sposta qualcosa con un dito. [inizio] dice se il dito e' suo (altrimenti sposta la vista);
 * [annulla] arriva quando si appoggia un secondo dito o il sistema si prende il gesto: si torna com'era,
 * perche' chi voleva ingrandire non voleva disegnare.
 */
interface Trascinamento {
    fun inizio(p: Offset): Boolean
    fun muovi(p: Offset)
    fun fine()
    fun annulla()
}

/** I gesti di mappa e visore: un dito sposta, due ingrandiscono, doppio tocco, tocco, pressione lunga. */
fun Modifier.gesti(chiave: Any?, tocco: (Offset) -> Unit, doppio: (Offset) -> Unit, lungo: (Offset) -> Unit, muovi: (centro: Offset, sposta: Offset, zoom: Float) -> Unit,
                   fine: () -> Unit = {}, trascina: () -> Trascinamento? = { null }): Modifier = pointerInput(chiave) {
    val soglia = viewConfiguration.touchSlop
    awaitEachGesture {
        val giu = awaitFirstDown(requireUnconsumed = false)
        val t = trascina()?.takeIf { it.inizio(giu.position) }
        var mosso = false; var tanti = false; var suo = t != null; var tenuto = false; var alzato = giu.position
        val scade = giu.uptimeMillis + viewConfiguration.longPressTimeoutMillis
        var adesso = giu.uptimeMillis
        try {
            while (true) {
                val e = if (!mosso && !tanti && !tenuto) {
                    try { withTimeout((scade - adesso).coerceAtLeast(1)) { awaitPointerEvent() } } catch (_: PointerEventTimeoutCancellationException) {
                        tenuto = true
                        if (suo) continue   // tenere fermo il dito mentre si disegna non e' una pressione lunga
                        lungo(giu.position); null
                    }
                } else awaitPointerEvent()
                if (e == null) continue
                adesso = e.changes.maxOf { it.uptimeMillis }
                val premuti = e.changes.count { it.pressed }
                if (premuti == 0) {
                    alzato = e.changes.first().position
                    // Un gesto veloce puo' finire oltre l'ultimo movimento ricevuto: conta dove il dito si alza.
                    if (suo && (alzato - giu.position).getDistance() > soglia) { mosso = true; t?.muovi(alzato) }
                    break
                }
                if (premuti > 1) {
                    if (suo) { suo = false; t?.annulla() }
                    tanti = true
                }
                if (suo && premuti == 1) {
                    val c = e.changes.first { it.pressed }
                    if (!mosso && (c.position - giu.position).getDistance() > soglia) mosso = true
                    if (mosso && c.positionChanged()) { t?.muovi(c.position); c.consume() }
                } else {
                    val sposta = e.calculatePan(); val zoom = if (premuti > 1) e.calculateZoom() else 1f
                    if (!mosso && (tanti || (e.changes.first { it.pressed }.position - giu.position).getDistance() > soglia)) mosso = true
                    if (mosso && !(tenuto && !tanti)) {
                        val c = e.calculateCentroid(useCurrent = false)
                        if (c != Offset.Unspecified && (zoom != 1f || sposta != Offset.Zero)) muovi(c, sposta, zoom)
                        e.changes.forEach { if (it.positionChanged()) it.consume() }
                    }
                }
            }
        } catch (e: kotlin.coroutines.cancellation.CancellationException) { if (suo) t?.annulla(); throw e }
        if (suo && mosso) { t?.fine(); return@awaitEachGesture }
        if (suo) t?.annulla()
        if (mosso || tanti) { fine(); return@awaitEachGesture }
        val su = alzato
        if (tenuto) return@awaitEachGesture
        // Tocco singolo o doppio: si aspetta il secondo per poco.
        val secondo = try { withTimeout(viewConfiguration.doubleTapTimeoutMillis) { awaitFirstDown(requireUnconsumed = false) } } catch (_: PointerEventTimeoutCancellationException) { null }
        if (secondo == null) { tocco(su); return@awaitEachGesture }
        // Il secondo tocco puo' diventare un trascinamento verticale: ingrandisce con un dito solo.
        var ultimo = secondo.position; var scorso = false
        while (true) {
            val e = awaitPointerEvent()
            val c = e.changes.firstOrNull { it.id == secondo.id } ?: break
            if (!c.pressed) { if (!scorso) doppio(secondo.position) else fine(); break }
            if (scorso || (c.position - secondo.position).getDistance() > soglia) {
                scorso = true
                muovi(secondo.position, Offset.Zero, Math.pow(2.0, ((c.position.y - ultimo.y) / (120 * density)).toDouble()).toFloat())
                c.consume()
            }
            ultimo = c.position
        }
    }
}
