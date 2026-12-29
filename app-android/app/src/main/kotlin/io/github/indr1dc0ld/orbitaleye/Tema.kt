package io.github.indr1dc0ld.orbitaleye

import androidx.compose.foundation.background
import androidx.compose.foundation.shape.RoundedCornerShape
import androidx.compose.material3.LocalContentColor
import androidx.compose.material3.MaterialTheme
import androidx.compose.material3.Shapes
import androidx.compose.material3.Typography
import androidx.compose.material3.darkColorScheme
import androidx.compose.runtime.Composable
import androidx.compose.runtime.CompositionLocalProvider
import androidx.compose.ui.Modifier
import androidx.compose.ui.draw.drawWithCache
import androidx.compose.ui.geometry.Offset
import androidx.compose.ui.geometry.Size
import androidx.compose.ui.graphics.Color
import androidx.compose.ui.text.TextStyle
import androidx.compose.ui.text.font.Font
import androidx.compose.ui.text.font.FontFamily
import androidx.compose.ui.text.font.FontWeight
import androidx.compose.ui.unit.dp
import androidx.compose.ui.unit.em
import androidx.compose.ui.unit.sp

/*
 * I colori e i caratteri della piattaforma (webapp/public/assets/css/style.css). I testi secondari sono
 * un poco piu' chiari che sul sito: su un telefono, all'aperto, quelli originali non si leggono.
 */
object Tinta {
    val vuoto = Color(0xFF060A10)
    val pannello = Color(0xFF0B131C)
    val pannelloAlto = Color(0xFF0F1A24)
    val rilievo = Color(0xFF13202C)
    val filo = Color(0xFF1C2E3D)
    val filoForte = Color(0xFF24445A)
    val ciano = Color(0xFF00FFF2)
    val cianoTenue = Color(0xFF0AA8A0)
    val magenta = Color(0xFFFF2B6D)
    val ambra = Color(0xFFFFB020)
    val verde = Color(0xFF38FFB0)
    val testo = Color(0xFFD9F6F5)
    val tenue = Color(0xFF8FB3BB)
    val spento = Color(0xFF6A8994)
    val pericolo = Color(0xFFFF5B73)

    /** Il colore di una classe di oggetti, lo stesso in ogni schermata. */
    fun classe(c: String) = when (c) {
        "plane", "aereo" -> ciano; "helicopter", "elicottero" -> verde; "ship", "nave" -> Color(0xFF6FB7FF)
        "large vehicle" -> ambra; "small vehicle" -> Color(0xFFFFD98A); else -> Color(0xFFC9A6FF)
    }
    fun da(esadecimale: String): Color = try { Color(android.graphics.Color.parseColor(esadecimale)) } catch (_: Exception) { ciano }
}

val Orbitron = FontFamily(Font(R.font.orbitron_semibold, FontWeight.SemiBold), Font(R.font.orbitron_bold, FontWeight.Bold))
val Mono = FontFamily(Font(R.font.share_tech_mono))

@Composable
fun OrbitalEyeTema(contenuto: @Composable () -> Unit) {
    val schema = darkColorScheme(
        primary = Tinta.ciano, onPrimary = Tinta.vuoto, primaryContainer = Color(0xFF06302F), onPrimaryContainer = Tinta.ciano,
        secondary = Tinta.cianoTenue, onSecondary = Tinta.vuoto, secondaryContainer = Color(0xFF06302F), onSecondaryContainer = Tinta.ciano,
        tertiary = Tinta.ambra, onTertiary = Tinta.vuoto, background = Tinta.vuoto, onBackground = Tinta.testo, surface = Tinta.pannello, onSurface = Tinta.testo,
        surfaceVariant = Tinta.pannelloAlto, onSurfaceVariant = Tinta.tenue, surfaceTint = Tinta.pannello,
        surfaceContainerLowest = Tinta.vuoto, surfaceContainerLow = Tinta.pannello, surfaceContainer = Tinta.pannello, surfaceContainerHigh = Tinta.pannelloAlto, surfaceContainerHighest = Tinta.rilievo,
        outline = Tinta.filoForte, outlineVariant = Tinta.filo, error = Tinta.pericolo, onError = Tinta.vuoto, inverseSurface = Tinta.rilievo, inverseOnSurface = Tinta.testo, inversePrimary = Tinta.ciano, scrim = Color.Black,
    )
    fun titolo(sp: Int, riga: Int) = TextStyle(fontFamily = Orbitron, fontSize = sp.sp, lineHeight = riga.sp, fontWeight = FontWeight.SemiBold, letterSpacing = .03.em)
    fun testo(sp: Int, riga: Int, spazio: Double = 0.0) = TextStyle(fontFamily = Mono, fontSize = sp.sp, lineHeight = riga.sp, letterSpacing = spazio.em)
    val tipi = Typography(
        displayLarge = titolo(38, 44), displayMedium = titolo(32, 38), displaySmall = titolo(26, 32), headlineLarge = titolo(24, 30), headlineMedium = titolo(20, 26), headlineSmall = titolo(17, 23),
        titleLarge = titolo(16, 22), titleMedium = testo(16, 22), titleSmall = testo(15, 20), bodyLarge = testo(16, 22), bodyMedium = testo(15, 21), bodySmall = testo(13, 18),
        labelLarge = testo(14, 19, .04), labelMedium = testo(13, 17, .02), labelSmall = testo(12, 15, .02),
    )
    val r = RoundedCornerShape(3.dp)
    MaterialTheme(colorScheme = schema, typography = tipi, shapes = Shapes(r, r, r, r, RoundedCornerShape(topStart = 6.dp, topEnd = 6.dp))) {
        CompositionLocalProvider(LocalContentColor provides Tinta.testo, content = contenuto)
    }
}

/** La griglia della piattaforma: fili ciano ogni 28 dp, quasi invisibili. */
fun Modifier.griglia(): Modifier = background(Tinta.vuoto).drawWithCache {
    val passo = 28 * density; val c = Tinta.ciano.copy(alpha = .035f); val s = density.coerceAtLeast(1f)
    onDrawBehind {
        var x = 0f; while (x < size.width) { drawRect(c, Offset(x, 0f), Size(s, size.height)); x += passo }
        var y = 0f; while (y < size.height) { drawRect(c, Offset(0f, y), Size(size.width, s)); y += passo }
    }
}
