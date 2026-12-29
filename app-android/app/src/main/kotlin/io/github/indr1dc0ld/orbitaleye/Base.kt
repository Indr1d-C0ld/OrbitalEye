package io.github.indr1dc0ld.orbitaleye

import android.content.Context
import androidx.compose.runtime.getValue
import androidx.compose.runtime.mutableStateOf
import androidx.compose.runtime.setValue
import org.json.JSONArray
import org.json.JSONObject
import java.net.URI
import java.text.NumberFormat
import java.time.Instant
import java.time.LocalDate
import java.time.ZoneId
import java.time.ZoneOffset
import java.time.format.DateTimeFormatter
import java.util.Locale

/* ------------------------------------------------------------------ JSON */

fun JSONObject.str(k: String, d: String = ""): String = if (has(k) && !isNull(k)) optString(k, d) else d
fun JSONObject.strN(k: String): String? = if (has(k) && !isNull(k)) optString(k).ifEmpty { null } else null
fun JSONObject.int(k: String, d: Int = 0): Int = if (has(k) && !isNull(k)) optInt(k, d) else d
fun JSONObject.intN(k: String): Int? = if (has(k) && !isNull(k)) optInt(k) else null
fun JSONObject.dbl(k: String, d: Double = 0.0): Double = if (has(k) && !isNull(k)) optDouble(k, d) else d
fun JSONObject.dblN(k: String): Double? = if (has(k) && !isNull(k)) optDouble(k).takeIf { it.isFinite() } else null
fun JSONObject.long(k: String, d: Long = 0): Long = if (has(k) && !isNull(k)) optLong(k, d) else d
fun JSONObject.bool(k: String): Boolean = optBoolean(k, false)
fun JSONObject.obj(k: String): JSONObject = optJSONObject(k) ?: JSONObject()
fun JSONObject.arr(k: String): JSONArray = optJSONArray(k) ?: JSONArray()
fun JSONArray.oggetti(): List<JSONObject> = (0 until length()).mapNotNull { optJSONObject(it) }
fun JSONArray.stringhe(): List<String> = (0 until length()).map { optString(it) }
fun JSONArray.numeri(): List<Double> = (0 until length()).map { optDouble(it) }

/** [[x, y], …] */
fun JSONArray.coppie(): List<Pair<Double, Double>> = (0 until length()).mapNotNull { i -> optJSONArray(i)?.takeIf { it.length() >= 2 }?.let { it.optDouble(0) to it.optDouble(1) } }

/** PHP scrive [] per una mappa vuota: qui vale {}. */
fun JSONObject.mappa(k: String): Map<String, String> = optJSONObject(k)?.let { o -> o.keys().asSequence().associateWith { o.optString(it) } } ?: emptyMap()

fun j(vararg c: Pair<String, Any?>) = JSONObject().apply {
    c.forEach { (k, v) -> put(k, when (v) { null -> JSONObject.NULL; is Collection<*> -> JSONArray(v); else -> v }) }
}

/* ------------------------------------------------------------------ formati */

private val IT = Locale.ITALY
private fun fmt(p: String) = DateTimeFormatter.ofPattern(p, IT)

/** Gli istanti del server: ISO 8601 con la Z, o «AAAA-MM-GG HH:MM:SS» di SQLite; sempre UTC. */
fun istante(s: String?): Instant? {
    if (s == null || s.length < 16) return null
    return try { Instant.parse(s.trim().replace(' ', 'T').removeSuffix("Z") + "Z") } catch (_: Exception) { null }
}

/** «14:40» oggi, «ieri 14:40», «21 dic 14:40», «21/12/2025». */
fun quando(i: Instant?, ora: Instant = Instant.now(), zona: ZoneId = ZoneId.systemDefault()): String {
    val t = (i ?: return "n/d").atZone(zona)
    val g = t.toLocalDate(); val oggi = ora.atZone(zona).toLocalDate()
    return when {
        g == oggi -> t.format(fmt("HH:mm"))
        g == oggi.minusDays(1) -> "ieri " + t.format(fmt("HH:mm"))
        g.year == oggi.year -> t.format(fmt("d MMM HH:mm"))
        else -> t.format(fmt("d/MM/yyyy"))
    }
}
fun quando(s: String?) = quando(istante(s))
fun oraUtc(i: Instant): String = i.atZone(ZoneOffset.UTC).format(fmt("HH:mm")) + " UTC"
fun oraLocale(i: Instant): String = i.atZone(ZoneId.systemDefault()).format(fmt("HH:mm"))
fun giornoLungo(d: LocalDate): String = d.format(fmt("EEEE d MMMM")).replaceFirstChar { it.uppercase() }

/** «24/06/2018» da «2018-06-24» o da un istante; altro testo resta com'e'. */
fun data(iso: String?): String = when {
    iso.isNullOrEmpty() -> "data ignota"
    else -> try { LocalDate.parse(iso.take(10)).format(fmt("dd/MM/yyyy")) } catch (_: Exception) { iso }
}

fun numero(n: Number): String = NumberFormat.getIntegerInstance(IT).format(n)
fun decimale(d: Double, cifre: Int = 1): String = "%.${cifre}f".format(IT, d)
fun percento(d: Double?): String = if (d == null) "n/d" else decimale(d * 100, if (d < .1) 1 else 0) + "%"
fun mega(b: Long): String = if (b < 1048576) "${b / 1024} kB" else "%.1f MB".format(IT, b / 1048576.0)
fun quanti(n: Int, uno: String, tanti: String): String = if (n == 1) "1 $uno" else "${numero(n)} $tanti"

/** Le classi del rilevatore, al singolare e al plurale (Detection::HISTORY_CLASSES, DetectionReview::CLASSES). */
val CLASSI = linkedMapOf("plane" to ("aereo" to "aerei"), "helicopter" to ("elicottero" to "elicotteri"), "ship" to ("nave" to "navi"),
    "large vehicle" to ("veicolo grande" to "veicoli grandi"), "small vehicle" to ("veicolo piccolo" to "veicoli piccoli"), "other" to ("altro" to "altri"))
fun conteggi(m: Map<String, String>): String = m.entries.mapNotNull { (k, v) -> v.toIntOrNull()?.takeIf { it > 0 }?.let { n -> CLASSI[k]?.let { quanti(n, it.first, it.second) } ?: "$n $k" } }.joinToString(", ")

/* ------------------------------------------------------------------ indirizzo del server */

/**
 * Dall'indirizzo scritto dall'utente alla cartella della piattaforma: aggiunge https://, toglie la
 * pagina («…/orbitaleye/login.php») e la barra finale. Null se non e' un indirizzo.
 */
fun normalizzaServer(s: String): String? {
    var u = s.trim()
    if (u.isEmpty()) return null
    if (!u.contains("://")) u = "https://$u"
    u = u.substringBefore('#').substringBefore('?').trimEnd('/')
    if (u.substringAfterLast('/').endsWith(".php")) u = u.substringBeforeLast('/').trimEnd('/')
    val uri = try { URI(u) } catch (_: Exception) { return null }
    if (uri.scheme !in setOf("http", "https") || uri.host.isNullOrEmpty() || uri.userInfo != null) return null
    return u
}

/** Il numero di un collegamento della piattaforma: «analyze_capture.php?id=5» -> ripresa 5. */
fun daCollegamento(link: String): Pair<String, Int>? {
    fun n(k: String) = Regex("[?&]$k=(\\d+)").find(link)?.groupValues?.get(1)?.toIntOrNull()
    return when {
        link.startsWith("analyze_capture.php") -> n("id")?.let { "ripresa" to it }
        n("comparison") != null -> "confronto" to n("comparison")!!
        n("scan") != null -> "navi" to n("scan")!!
        link.startsWith("sentinel.php") -> n("series")?.let { "serie" to it }
        link.startsWith("sources.php") -> n("id")?.let { (if (link.endsWith("#aerei")) "aerei" else "calore") to it }
        else -> null
    }
}

/* ------------------------------------------------------------------ preferenze */

object Preferenze {
    private fun p(ctx: Context) = ctx.getSharedPreferences("preferenze", Context.MODE_PRIVATE)

    /** Formato delle coordinate: dd, dms, utm, mgrs. */
    var coordinate by mutableStateOf("dd")
    /** Sfondo della mappa: satellite o strade. */
    var sfondo by mutableStateOf("satellite")
    var blocco by mutableStateOf(false)
    var nascondi by mutableStateOf(false)

    fun carica(ctx: Context) {
        val pr = p(ctx)
        coordinate = pr.getString("coordinate", null) ?: "dd"
        sfondo = pr.getString("sfondo", null) ?: "satellite"
        blocco = pr.getBoolean("blocco", false)
        nascondi = pr.getBoolean("nascondi", false)
    }
    fun coordinate(ctx: Context, v: String) { coordinate = v; p(ctx).edit().putString("coordinate", v).apply() }
    fun sfondo(ctx: Context, v: String) { sfondo = v; p(ctx).edit().putString("sfondo", v).apply() }
    fun blocco(ctx: Context, v: Boolean) { blocco = v; p(ctx).edit().putBoolean("blocco", v).apply() }
    fun nascondi(ctx: Context, v: Boolean) { nascondi = v; p(ctx).edit().putBoolean("nascondi", v).apply() }

    fun server(ctx: Context): String = p(ctx).getString("server", null) ?: normalizzaServer(BuildConfig.SERVER) ?: ""
    fun server(ctx: Context, s: String) { p(ctx).edit().putString("server", s).apply() }
    fun utente(ctx: Context): String = p(ctx).getString("utente", "")!!
    fun utente(ctx: Context, s: String) { p(ctx).edit().putString("utente", s).apply() }

    /** Interruttori: avvisi, avvisi_lavori, chiesto. */
    fun si(ctx: Context, nome: String, predefinito: Boolean): Boolean = p(ctx).getBoolean(nome, predefinito)
    fun metti(ctx: Context, nome: String, v: Boolean) { p(ctx).edit().putBoolean(nome, v).apply() }
    fun minuti(ctx: Context): Int = p(ctx).getInt("minuti", 30)
    fun minuti(ctx: Context, m: Int) { p(ctx).edit().putInt("minuti", m).apply() }
    /** Ultimo centro della mappa, per riaprirla dov'era. */
    fun mappa(ctx: Context): Triple<Double, Double, Double>? = p(ctx).getString("mappa", null)?.split(' ')?.mapNotNull { it.toDoubleOrNull() }?.takeIf { it.size == 3 }?.let { Triple(it[0], it[1], it[2]) }
    fun mappa(ctx: Context, x: Double, y: Double, z: Double) { p(ctx).edit().putString("mappa", "$x $y $z").apply() }

    /** All'uscita: via cio' che racconta che cosa si guarda. Restano server e aspetto. */
    fun dimentica(ctx: Context) { p(ctx).edit().remove("mappa").remove("tenuti").apply() }

    /** Gli studi tenuti sul telefono: le loro copie non si buttano per far posto. */
    fun tenuti(ctx: Context): Set<Int> = p(ctx).getString("tenuti", "")!!.split(',').mapNotNull { it.toIntOrNull() }.toSet()
    fun tenuti(ctx: Context, v: Set<Int>) { p(ctx).edit().putString("tenuti", v.joinToString(",")).apply() }
}
