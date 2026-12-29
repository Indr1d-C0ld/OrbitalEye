package io.github.indr1dc0ld.orbitaleye

import android.content.ActivityNotFoundException
import android.content.ClipData
import android.content.ClipboardManager
import android.content.Context
import android.content.Intent
import android.graphics.BitmapFactory
import android.net.Uri
import android.util.LruCache
import android.widget.Toast
import androidx.compose.foundation.BorderStroke
import androidx.compose.foundation.ExperimentalFoundationApi
import androidx.compose.foundation.Image
import androidx.compose.foundation.background
import androidx.compose.foundation.border
import androidx.compose.foundation.clickable
import androidx.compose.foundation.combinedClickable
import androidx.compose.foundation.horizontalScroll
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.automirrored.outlined.ArrowBack
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.foundation.verticalScroll
import androidx.compose.ui.draw.clipToBounds
import androidx.compose.runtime.*
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.clip
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.graphics.ImageBitmap
import androidx.compose.ui.graphics.asImageBitmap
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.layout.ContentScale
import androidx.compose.ui.semantics.Role
import androidx.compose.ui.semantics.contentDescription
import androidx.compose.ui.semantics.heading
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.semantics.stateDescription
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.text.style.TextAlign
import androidx.compose.ui.text.style.TextOverflow
import androidx.compose.ui.unit.Dp
import androidx.compose.ui.unit.dp
import androidx.core.content.FileProvider
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import java.io.File

/* ------------------------------------------------------------------ mattoni */

/** La testata di una schermata: titolo, eventuale freccia indietro, azioni a destra. */
@Composable
fun Testata(titolo: String, indietro: (() -> Unit)? = null, sotto: String? = null, azioni: @Composable RowScope.() -> Unit = {}) {
    Column(Modifier.fillMaxWidth().background(Tinta.pannello).windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Top + WindowInsetsSides.Horizontal))) {
        Row(Modifier.fillMaxWidth().heightIn(min = 56.dp).padding(start = if (indietro == null) 16.dp else 4.dp, end = 4.dp), verticalAlignment = Alignment.CenterVertically) {
            if (indietro != null) Icona(Icons.AutoMirrored.Outlined.ArrowBack, "Indietro", onClick = indietro)
            Column(Modifier.weight(1f).padding(vertical = 6.dp)) {
                Text(titolo, Modifier.semantics { heading() }, style = MaterialTheme.typography.titleLarge, maxLines = 1, overflow = TextOverflow.Ellipsis)
                if (!sotto.isNullOrEmpty()) Text(sotto, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 1, overflow = TextOverflow.Ellipsis)
            }
            azioni()
        }
        HorizontalDivider(color = Tinta.filoForte)
    }
}

@Composable
fun Icona(i: ImageVector, descr: String, modifier: Modifier = Modifier, attiva: Boolean = true, colore: Color = Color.Unspecified, onClick: () -> Unit) {
    IconButton(onClick, modifier, enabled = attiva) {
        Icon(i, descr, tint = if (!attiva) Tinta.spento.copy(alpha = .45f) else if (colore == Color.Unspecified) LocalContentColor.current else colore)
    }
}

@OptIn(ExperimentalFoundationApi::class)
@Composable
fun Pannello(modifier: Modifier = Modifier, interno: Dp = 14.dp, bordo: Color = Tinta.filo, onLungo: (() -> Unit)? = null, onClick: (() -> Unit)? = null, contenuto: @Composable ColumnScope.() -> Unit) {
    val forma = RoundedCornerShape(3.dp)
    Column(modifier.fillMaxWidth().clip(forma).background(Tinta.pannello).border(1.dp, bordo, forma)
        .then(if (onClick != null) Modifier.combinedClickable(onLongClick = onLungo, onClick = onClick) else Modifier).padding(interno), content = contenuto)
}

/** Un'etichetta: fonte, stato, conteggio. */
@Composable
fun Targa(testo: String, modifier: Modifier = Modifier, colore: Color = Tinta.ciano, pieno: Boolean = false) {
    val forma = RoundedCornerShape(2.dp)
    Text(testo, modifier.clip(forma).background(if (pieno) colore else colore.copy(alpha = .10f)).border(1.dp, colore.copy(alpha = .6f), forma).padding(horizontal = 6.dp, vertical = 2.dp),
        style = MaterialTheme.typography.labelSmall, maxLines = 1, overflow = TextOverflow.Ellipsis, color = if (pieno) Tinta.vuoto else colore)
}

@Composable
fun Tasto(testo: String, modifier: Modifier = Modifier, icona: ImageVector? = null, pieno: Boolean = false, attivo: Boolean = true, colore: Color = Tinta.ciano, onClick: () -> Unit) {
    val interno: @Composable RowScope.() -> Unit = {
        if (icona != null) { Icon(icona, null, Modifier.size(18.dp)); Spacer(Modifier.width(8.dp)) }
        Text(testo, maxLines = 1, overflow = TextOverflow.Ellipsis)
    }
    val spazi = PaddingValues(horizontal = 14.dp, vertical = 8.dp); val m = modifier.heightIn(min = 48.dp)
    if (pieno) Button(onClick, m, attivo, contentPadding = spazi, shape = MaterialTheme.shapes.small,
        colors = ButtonDefaults.buttonColors(containerColor = colore, contentColor = Tinta.vuoto, disabledContainerColor = Tinta.rilievo, disabledContentColor = Tinta.spento), content = interno)
    else OutlinedButton(onClick, m, attivo, contentPadding = spazi, shape = MaterialTheme.shapes.small, border = BorderStroke(1.dp, if (attivo) colore.copy(alpha = .55f) else Tinta.filo),
        colors = ButtonDefaults.outlinedButtonColors(contentColor = colore, disabledContentColor = Tinta.spento), content = interno)
}

/** Un filtro a gettone; il «selezionato» si legge anche senza colore. */
@Composable
fun Gettone(testo: String, acceso: Boolean, modifier: Modifier = Modifier, icona: ImageVector? = null, attivo: Boolean = true, onClick: () -> Unit) {
    FilterChip(acceso, onClick, { Text(testo, maxLines = 1) }, modifier.heightIn(min = 40.dp), enabled = attivo,
        leadingIcon = (if (acceso) Icons.Outlined.Check else icona)?.let { { Icon(it, null, Modifier.size(16.dp)) } }, shape = MaterialTheme.shapes.small,
        colors = FilterChipDefaults.filterChipColors(containerColor = Tinta.pannello, labelColor = Tinta.testo, iconColor = Tinta.tenue, selectedContainerColor = Color(0xFF06302F), selectedLabelColor = Tinta.ciano, selectedLeadingIconColor = Tinta.ciano),
        border = FilterChipDefaults.filterChipBorder(attivo, acceso, borderColor = Tinta.filoForte, selectedBorderColor = Tinta.ciano, selectedBorderWidth = 1.dp))
}

@Composable
fun FilaScorrevole(modifier: Modifier = Modifier, margine: Dp = 0.dp, contenuto: @Composable RowScope.() -> Unit) =
    if (LocalDiFianco.current) FlowRow(modifier.fillMaxWidth().padding(horizontal = margine), Arrangement.spacedBy(8.dp)) { contenuto() }
    else Row(modifier.fillMaxWidth().horizontalScroll(rememberScrollState()).padding(horizontal = margine), Arrangement.spacedBy(8.dp), Alignment.CenterVertically, contenuto)

@Composable
fun Campo(valore: String, onCambia: (String) -> Unit, nome: String, modifier: Modifier = Modifier, righe: Int = 1, aiuto: String? = null, errore: Boolean = false,
          tastiera: KeyboardOptions = KeyboardOptions.Default, azioni: KeyboardActions = KeyboardActions.Default, trasforma: VisualTransformation = VisualTransformation.None, dentro: Boolean = false, coda: (@Composable () -> Unit)? = null) {
    // [dentro]: sopra la mappa l'etichetta sul bordo non si legge, resta solo dentro il campo.
    OutlinedTextField(valore, onCambia, modifier.fillMaxWidth().then(if (dentro) Modifier.semantics { contentDescription = nome } else Modifier), label = if (dentro) null else { { Text(nome) } }, placeholder = if (dentro) { { Text(nome, color = Tinta.tenue) } } else null, singleLine = righe == 1, minLines = righe, maxLines = if (righe == 1) 1 else maxOf(righe, 8),
        supportingText = aiuto?.let { { Text(it) } }, isError = errore, keyboardOptions = tastiera, keyboardActions = azioni, trailingIcon = coda, visualTransformation = trasforma, shape = MaterialTheme.shapes.small,
        colors = OutlinedTextFieldDefaults.colors(focusedContainerColor = Tinta.pannelloAlto, unfocusedContainerColor = Tinta.pannelloAlto, errorContainerColor = Tinta.pannelloAlto,
            unfocusedBorderColor = Tinta.filoForte, focusedBorderColor = Tinta.ciano, unfocusedLabelColor = Tinta.tenue))
}

/** Un interruttore con titolo e spiegazione: si tocca tutta la riga. */
@Composable
fun Interruttore(titolo: String, sotto: String?, acceso: Boolean, attivo: Boolean = true, onCambia: (Boolean) -> Unit) {
    Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).clickable(enabled = attivo, role = Role.Switch) { onCambia(!acceso) }.padding(vertical = 8.dp).semantics { stateDescription = if (acceso) "acceso" else "spento" }, verticalAlignment = Alignment.CenterVertically) {
        Column(Modifier.weight(1f).padding(end = 12.dp)) {
            Text(titolo, style = MaterialTheme.typography.bodyLarge)
            if (sotto != null) Text(sotto, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
        }
        Switch(acceso, null, enabled = attivo, colors = SwitchDefaults.colors(checkedTrackColor = Tinta.cianoTenue, checkedThumbColor = Tinta.vuoto, uncheckedTrackColor = Tinta.pannelloAlto, uncheckedThumbColor = Tinta.tenue, uncheckedBorderColor = Tinta.filoForte))
    }
}

/** Una scelta fra tante, una per riga. */
@Composable
fun Scelta(titolo: String, sotto: String?, scelta: Boolean, attiva: Boolean = true, onClick: () -> Unit) {
    Row(Modifier.fillMaxWidth().heightIn(min = 48.dp).clickable(enabled = attiva, role = Role.RadioButton, onClick = onClick).padding(vertical = 8.dp), verticalAlignment = Alignment.CenterVertically) {
        Icon(if (scelta) Icons.Outlined.RadioButtonChecked else Icons.Outlined.RadioButtonUnchecked, if (scelta) "scelto" else null, Modifier.size(20.dp), tint = if (scelta) Tinta.ciano else Tinta.tenue)
        Spacer(Modifier.width(12.dp))
        Column(Modifier.weight(1f)) {
            Text(titolo, style = MaterialTheme.typography.bodyLarge, color = if (attiva) Tinta.testo else Tinta.spento)
            if (sotto != null) Text(sotto, style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
        }
    }
}

@Composable
fun Titoletto(testo: String, modifier: Modifier = Modifier, coda: (@Composable RowScope.() -> Unit)? = null) {
    Row(modifier.fillMaxWidth().heightIn(min = 36.dp).padding(top = 6.dp, bottom = 4.dp), verticalAlignment = Alignment.CenterVertically) {
        Text(testo, Modifier.weight(1f).semantics { heading() }, style = MaterialTheme.typography.titleLarge, fontWeight = FontWeight.SemiBold, color = Tinta.ciano, maxLines = 1, overflow = TextOverflow.Ellipsis)
        coda?.invoke(this)
    }
}

/** Una coppia «nome: valore» nelle schede di dettaglio. */
@Composable
fun Dato(nome: String, valore: String?, onClick: (() -> Unit)? = null) {
    if (valore.isNullOrEmpty()) return
    Row(Modifier.fillMaxWidth().then(if (onClick != null) Modifier.heightIn(min = 44.dp).clickable(onClick = onClick) else Modifier).padding(vertical = 3.dp), verticalAlignment = Alignment.CenterVertically) {
        Text(nome, Modifier.width(112.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
        Text(valore, Modifier.weight(1f), style = MaterialTheme.typography.bodyMedium, color = if (onClick != null) Tinta.ciano else Tinta.testo)
    }
}

@Composable
fun Filo() = HorizontalDivider(color = Tinta.filo)

/* ------------------------------------------------------------------ stati */

@Composable
fun Attesa(modifier: Modifier = Modifier, testo: String? = null) = Column(modifier.fillMaxWidth().padding(48.dp), horizontalAlignment = Alignment.CenterHorizontally) {
    CircularProgressIndicator(Modifier.size(32.dp).semantics { contentDescription = "In attesa" }, color = Tinta.ciano, strokeWidth = 2.dp)
    if (testo != null) Text(testo, Modifier.padding(top = 14.dp), color = Tinta.tenue, textAlign = TextAlign.Center)
}

@Composable
fun Vuoto(titolo: String, testo: String = "", icona: ImageVector? = null, azione: String? = null, onClick: () -> Unit = {}) {
    Column(Modifier.fillMaxWidth().padding(horizontal = 32.dp, vertical = 40.dp), horizontalAlignment = Alignment.CenterHorizontally) {
        if (icona != null) { Icon(icona, null, Modifier.size(40.dp), tint = Tinta.cianoTenue); Spacer(Modifier.height(12.dp)) }
        Text(titolo, style = MaterialTheme.typography.titleMedium, textAlign = TextAlign.Center)
        if (testo.isNotEmpty()) { Spacer(Modifier.height(6.dp)); Text(testo, style = MaterialTheme.typography.bodyMedium, color = Tinta.tenue, textAlign = TextAlign.Center) }
        if (azione != null) { Spacer(Modifier.height(16.dp)); Tasto(azione, onClick = onClick) }
    }
}

/** La fascia «copia sul telefono»: si legge quello che c'era, e si vede di quando e'. */
@Composable
fun FasciaCopia(salvata: Long?) {
    if (salvata == null) return
    Row(Modifier.fillMaxWidth().background(Color(0xFF2A2008)).padding(horizontal = 16.dp, vertical = 6.dp), verticalAlignment = Alignment.CenterVertically) {
        Icon(Icons.Outlined.CloudOff, null, Modifier.size(16.dp), tint = Tinta.ambra)
        Spacer(Modifier.width(8.dp))
        Text("Server non raggiunto. Copia sul telefono: " + quando(java.time.Instant.ofEpochMilli(salvata)), style = MaterialTheme.typography.bodySmall, color = Tinta.ambra)
    }
}

/** Il contenuto di un [Carico]: attesa, errore con «Riprova», o i dati (con la fascia se sono la copia). */
@Composable
fun <T> Esito(c: Carico<T>, riprova: () -> Unit, contenuto: @Composable (T) -> Unit) {
    when (c) {
        is Carico.Attesa -> Attesa()
        is Carico.Guasto -> Vuoto(if (c.codice == "rete") "Nessun collegamento" else "Non riuscito", c.messaggio, Icons.Outlined.CloudOff, "Riprova", riprova)
        is Carico.Pronto -> contenuto(c.v)
    }
}

/** I margini di un elenco nelle schermate senza la barra delle schede: in fondo c'e' la barra dei gesti. */
@Composable
fun marginiSopra(extra: Dp = 0.dp): PaddingValues = PaddingValues(12.dp, 12.dp, 12.dp, 12.dp + extra + WindowInsets.navigationBars.asPaddingValues().calculateBottomPadding())

@Composable
fun Dialogo(titolo: String, chiudi: () -> Unit, conferma: String?, attivo: Boolean = true, colore: Color = Tinta.ciano, onConferma: () -> Unit = {}, annulla: String = "Annulla", contenuto: @Composable ColumnScope.() -> Unit) {
    AlertDialog(chiudi, containerColor = Tinta.pannelloAlto, titleContentColor = Tinta.testo, textContentColor = Tinta.testo, shape = MaterialTheme.shapes.medium,
        title = { Text(titolo, style = MaterialTheme.typography.titleLarge) }, text = { Column(content = contenuto) },
        confirmButton = { if (conferma != null) TextButton(onConferma, enabled = attivo) { Text(conferma, color = if (attivo) colore else Tinta.spento) } },
        dismissButton = { TextButton(chiudi) { Text(annulla, color = Tinta.tenue) } })
}

/** Una domanda prima di qualcosa che non si annulla. */
class Domanda(val titolo: String, val testo: String, val conferma: String, val pericolosa: Boolean = true, val fai: () -> Unit)

@Composable
fun Chiedi(stato: MutableState<Domanda?>) {
    val d = stato.value ?: return
    Dialogo(d.titolo, { stato.value = null }, d.conferma, colore = if (d.pericolosa) Tinta.pericolo else Tinta.ciano, onConferma = { stato.value = null; d.fai() }) { Text(d.testo) }
}

/* ------------------------------------------------------------------ immagini piccole */

/** Le miniature gia' decodificate: 24 MB bastano a uno scorrimento avanti e indietro. */
private val miniature = object : LruCache<String, ImageBitmap>(24 * 1024) { override fun sizeOf(key: String, value: ImageBitmap) = value.width * value.height / 256 }

/** Vero nel pannello stretto accanto all'immagine: li' le file di tasti vanno a capo invece di scorrere. */
val LocalDiFianco = compositionLocalOf { false }

/** L'immagine e i suoi comandi: sotto, o di fianco quando il telefono e' girato e l'altezza non basta per tutti e due. */
@Composable
fun ColumnScope.Banco(immagine: @Composable BoxScope.() -> Unit, comandi: @Composable ColumnScope.() -> Unit) = BoxWithConstraints(Modifier.weight(1f).fillMaxWidth()) {
    if (maxHeight < 420.dp && maxWidth > 560.dp) Row(Modifier.fillMaxSize()) {
        Box(Modifier.weight(1f).fillMaxHeight().clipToBounds().background(Color.Black), content = immagine)
        CompositionLocalProvider(LocalDiFianco provides true) {
            Column(Modifier.width(300.dp).fillMaxHeight().background(Tinta.pannello).verticalScroll(rememberScrollState()), content = comandi)
        }
    } else Column(Modifier.fillMaxSize()) {
        Box(Modifier.weight(1f).fillMaxWidth().clipToBounds().background(Color.Black), content = immagine)
        Column(Modifier.fillMaxWidth().background(Tinta.pannello), content = comandi)
    }
}

/** Un'immagine del server in un riquadro; [grande]: lato lungo massimo in pixel della copia decodificata. */
@Composable
fun Miniatura(vm: Modello, rel: String?, descr: String?, modifier: Modifier = Modifier, scala: ContentScale = ContentScale.Crop, grande: Int = 640) {
    val b by produceState(rel?.let { miniature.get(it) }, rel) {
        if (rel == null) { value = null; return@produceState }
        if (value != null) return@produceState
        value = try {
            val f = vm.api.immagine(rel)
            withContext(Dispatchers.IO) {
                val o = BitmapFactory.Options().apply { inJustDecodeBounds = true }
                BitmapFactory.decodeFile(f.path, o)
                var s = 1; while (maxOf(o.outWidth, o.outHeight) / (s * 2) >= grande) s *= 2
                BitmapFactory.decodeFile(f.path, BitmapFactory.Options().apply { inSampleSize = s })?.asImageBitmap()
            }?.also { miniature.put(rel, it) }
        } catch (_: ApiErrore) { null }
    }
    Box(modifier.background(Tinta.pannelloAlto), Alignment.Center) {
        val i = b
        if (i != null) Image(i, descr, if (scala == ContentScale.Crop) Modifier.matchParentSize() else Modifier.fillMaxSize(), contentScale = scala) else Icon(if (rel == null) Icons.Outlined.HideImage else Icons.Outlined.Satellite, null, tint = Tinta.filoForte)
    }
}

/* ------------------------------------------------------------------ fuori dall'app */

fun copiaTesto(ctx: Context, etichetta: String, testo: String) {
    ctx.getSystemService(ClipboardManager::class.java).setPrimaryClip(ClipData.newPlainText(etichetta, testo))
    if (android.os.Build.VERSION.SDK_INT < 33) Toast.makeText(ctx, "Copiato", Toast.LENGTH_SHORT).show()   // dalla 13 lo dice Android
}

private fun avvia(ctx: Context, i: Intent, altrimenti: String) {
    try { ctx.startActivity(i) } catch (_: ActivityNotFoundException) { Toast.makeText(ctx, altrimenti, Toast.LENGTH_LONG).show() }
}

/** Il punto in un'altra app di mappe: gli serve solo la posizione. */
fun apriMappe(ctx: Context, p: Punto) { val c = Geo.gradi(p).replace(" ", ""); avvia(ctx, Intent(Intent.ACTION_VIEW, Uri.parse("geo:$c?q=$c")), "Nessuna app di mappe installata.") }
fun apriPagina(ctx: Context, url: String) = avvia(ctx, Intent(Intent.ACTION_VIEW, Uri.parse(url)), "Nessun browser installato.")

fun condividi(ctx: Context, f: File, tipo: String, testo: String? = null) {
    val u = FileProvider.getUriForFile(ctx, ctx.packageName + ".file", f)
    avvia(ctx, Intent.createChooser(Intent(Intent.ACTION_SEND).setType(tipo).putExtra(Intent.EXTRA_STREAM, u).apply { if (testo != null) putExtra(Intent.EXTRA_TEXT, testo); clipData = ClipData.newRawUri(null, u) }
        .addFlags(Intent.FLAG_GRANT_READ_URI_PERMISSION), null), "Nessuna app per condividere.")
}
fun condividiTesto(ctx: Context, testo: String) = avvia(ctx, Intent.createChooser(Intent(Intent.ACTION_SEND).setType("text/plain").putExtra(Intent.EXTRA_TEXT, testo), null), "Nessuna app per condividere.")
