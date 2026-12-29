package io.github.indr1dc0ld.orbitaleye

import java.net.URLDecoder
import java.util.Locale
import kotlin.math.PI
import kotlin.math.abs
import kotlin.math.asin
import kotlin.math.atan
import kotlin.math.atan2
import kotlin.math.cos
import kotlin.math.exp
import kotlin.math.floor
import kotlin.math.hypot
import kotlin.math.ln
import kotlin.math.min
import kotlin.math.pow
import kotlin.math.roundToInt
import kotlin.math.roundToLong
import kotlin.math.sin
import kotlin.math.sqrt
import kotlin.math.tan

/*
 * Coordinate e misure, senza niente di Android: si provano sul computer (GeoTest).
 * Le formule UTM/MGRS sono quelle di webapp/public/assets/js/coords.js, con gli stessi casi di prova:
 * un punto letto sul telefono e sul sito deve avere le stesse cifre.
 */

data class Punto(val lat: Double, val lon: Double) {
    val valido get() = lat.isFinite() && lon.isFinite() && lat in -90.0..90.0 && lon in -180.0..180.0
}

/** Un'area [ovest, sud, est, nord], in gradi. */
data class Riquadro(val ovest: Double, val sud: Double, val est: Double, val nord: Double) {
    val centro get() = Punto((sud + nord) / 2, (ovest + est) / 2)
    val valido get() = ovest < est && sud < nord && ovest >= -180 && est <= 180 && sud >= -90 && nord <= 90
    val larghezzaM get() = (est - ovest) * Geo.M_PER_GRADO * cos(Math.toRadians((sud + nord) / 2))
    val altezzaM get() = (nord - sud) * Geo.M_PER_GRADO
    val kmq get() = larghezzaM * altezzaM / 1e6
    operator fun contains(p: Punto) = p.lon in ovest..est && p.lat in sud..nord
    fun lista() = listOf(ovest, sud, est, nord)

    companion object {
        /** Un quadrato di [lato] metri attorno a un punto, senza uscire dal mondo. */
        fun attorno(p: Punto, lato: Double): Riquadro {
            val dLat = lato / 2 / Geo.M_PER_GRADO
            val dLon = dLat / cos(Math.toRadians(p.lat.coerceIn(-85.0, 85.0)))
            return Riquadro((p.lon - dLon).coerceAtLeast(-180.0), (p.lat - dLat).coerceAtLeast(-90.0), (p.lon + dLon).coerceAtMost(180.0), (p.lat + dLat).coerceAtMost(90.0))
        }
    }
}

/**
 * Da frazioni dell'immagine a gradi: lon = a + b·x + c·y, lat = d + e·x + f·y (ApiView::capture, «affine»).
 * Basta a leggere coordinate e misurare senza rete.
 */
class Affine(private val k: DoubleArray) {
    init { require(k.size == 6) }
    fun punto(x: Double, y: Double) = Punto(k[3] + k[4] * x + k[5] * y, k[0] + k[1] * x + k[2] * y)
    fun frazione(p: Punto): Pair<Double, Double>? {
        val det = k[1] * k[5] - k[2] * k[4]
        if (abs(det) < 1e-18) return null
        val u = p.lon - k[0]; val v = p.lat - k[3]
        return (u * k[5] - v * k[2]) / det to (v * k[1] - u * k[4]) / det
    }
}

object Geo {
    const val M_PER_GRADO = 111320.0
    private const val A = 6378137.0
    private const val F = 1 / 298.257223563
    private const val E2 = F * (2 - F)
    private const val EP2 = E2 / (1 - E2)
    private const val K0 = 0.9996
    private const val FASCE = "CDEFGHJKLMNPQRSTUVWX"
    private val COLONNE = listOf("ABCDEFGH", "JKLMNPQR", "STUVWXYZ")
    private const val RIGHE = "ABCDEFGHJKLMNPQRSTUV"

    /* ---------- distanze ---------- */

    fun distanza(a: Punto, b: Punto): Double {
        val p1 = Math.toRadians(a.lat); val p2 = Math.toRadians(b.lat)
        val h = sin((p2 - p1) / 2).pow(2) + cos(p1) * cos(p2) * sin(Math.toRadians(b.lon - a.lon) / 2).pow(2)
        return 2 * 6371008.8 * asin(min(1.0, sqrt(h)))
    }

    /** Direzione da [a] a [b], in gradi da nord in senso orario. */
    fun azimut(a: Punto, b: Punto): Double {
        val p1 = Math.toRadians(a.lat); val p2 = Math.toRadians(b.lat); val d = Math.toRadians(b.lon - a.lon)
        return (Math.toDegrees(atan2(sin(d) * cos(p2), cos(p1) * sin(p2) - sin(p1) * cos(p2) * cos(d))) + 360) % 360
    }

    /** Area in m² di un poligono in frazioni dell'immagine, date le dimensioni a terra dell'immagine. */
    fun area(punti: List<Pair<Double, Double>>, largaM: Double, altaM: Double): Double {
        var s = 0.0
        for (i in punti.indices) { val (x1, y1) = punti[i]; val (x2, y2) = punti[(i + 1) % punti.size]; s += x1 * y2 - x2 * y1 }
        return abs(s) / 2 * largaM * altaM
    }

    fun metri(m: Double): String = when {
        m < 10 -> "%.1f m".format(Locale.ITALY, m)
        m < 1000 -> "${m.roundToInt()} m"
        m < 100_000 -> "%.2f km".format(Locale.ITALY, m / 1000)
        else -> "%.0f km".format(Locale.ITALY, m / 1000)
    }

    fun superficie(m2: Double): String = when {
        m2 < 10_000 -> "%,d m²".format(Locale.ITALY, m2.roundToLong())
        m2 < 1_000_000 -> "%.2f ha".format(Locale.ITALY, m2 / 10_000)
        else -> "%.2f km²".format(Locale.ITALY, m2 / 1_000_000)
    }

    private val ROSA = listOf("N", "NNE", "NE", "ENE", "E", "ESE", "SE", "SSE", "S", "SSO", "SO", "OSO", "O", "ONO", "NO", "NNO")
    fun rosa(gradi: Double) = ROSA[((gradi % 360 + 360) % 360 / 22.5).roundToInt() % 16]

    /* ---------- Mercatore, per la mappa: il mondo e' un quadrato [0,1] ---------- */

    fun mercX(lon: Double) = (lon + 180) / 360
    fun mercY(lat: Double): Double { val p = Math.toRadians(lat.coerceIn(-85.0511, 85.0511)); return (1 - ln(tan(p) + 1 / cos(p)) / PI) / 2 }
    fun lonDi(x: Double) = x * 360 - 180
    fun latDi(y: Double) = Math.toDegrees(2 * atan(exp(PI * (1 - 2 * y))) - PI / 2)

    /* ---------- UTM e MGRS ---------- */

    data class Utm(val zona: Int, val fascia: Char, val nord: Boolean, val e: Double, val n: Double)

    fun utm(p: Punto): Utm? {
        if (!p.valido || p.lat > 84 || p.lat < -80) return null
        val z = zona(p.lat, p.lon)
        val f = Math.toRadians(p.lat)
        var dl = p.lon - ((z - 1) * 6 - 177)
        if (dl > 180) dl -= 360
        if (dl < -180) dl += 360
        val sin = sin(f); val cos = cos(f); val tan = tan(f)
        val n = A / sqrt(1 - E2 * sin * sin)
        val t = tan * tan; val c = EP2 * cos * cos; val a = cos * Math.toRadians(dl)
        val est = K0 * n * (a + (1 - t + c) * a.pow(3) / 6 + (5 - 18 * t + t * t + 72 * c - 58 * EP2) * a.pow(5) / 120) + 500000
        val nord = nordA(p.lat) + K0 * n * tan * (a * a / 2 + (5 - t + 9 * c + 4 * c * c) * a.pow(4) / 24 +
            (61 - 58 * t + t * t + 600 * c - 330 * EP2) * a.pow(6) / 720)
        return Utm(z, FASCE[min(19, floor((p.lat + 80) / 8).toInt())], p.lat >= 0, est, nord)
    }

    private fun zona(lat: Double, lon: Double): Int {
        val l = (lon + 540) % 360 - 180
        if (lat >= 56 && lat < 64 && l >= 3 && l < 12) return 32
        if (lat >= 72 && l >= 0 && l < 42) return if (l < 9) 31 else if (l < 21) 33 else if (l < 33) 35 else 37
        return min(60, floor((l + 180) / 6).toInt() + 1)
    }

    /** Nord UTM sul meridiano centrale, contato come nell'emisfero della latitudine. */
    private fun nordA(lat: Double): Double {
        val p = Math.toRadians(lat)
        val m = A * ((1 - E2 / 4 - 3 * E2 * E2 / 64 - 5 * E2.pow(3) / 256) * p -
            (3 * E2 / 8 + 3 * E2 * E2 / 32 + 45 * E2.pow(3) / 1024) * sin(2 * p) +
            (15 * E2 * E2 / 256 + 45 * E2.pow(3) / 1024) * sin(4 * p) - (35 * E2.pow(3) / 3072) * sin(6 * p))
        return K0 * m + if (lat < 0) 10000000.0 else 0.0
    }

    fun daUtm(zona: Int, nord: Boolean, est: Double, n: Double): Punto {
        val x = est - 500000; val y = if (nord) n else n - 10000000
        val mu = y / K0 / (A * (1 - E2 / 4 - 3 * E2 * E2 / 64 - 5 * E2.pow(3) / 256))
        val e1 = (1 - sqrt(1 - E2)) / (1 + sqrt(1 - E2))
        val p1 = mu + (3 * e1 / 2 - 27 * e1.pow(3) / 32) * sin(2 * mu) + (21 * e1 * e1 / 16 - 55 * e1.pow(4) / 32) * sin(4 * mu) +
            (151 * e1.pow(3) / 96) * sin(6 * mu) + (1097 * e1.pow(4) / 512) * sin(8 * mu)
        val sin = sin(p1); val cos = cos(p1); val tan = tan(p1)
        val n1 = A / sqrt(1 - E2 * sin * sin); val t1 = tan * tan; val c1 = EP2 * cos * cos
        val r1 = A * (1 - E2) / (1 - E2 * sin * sin).pow(1.5); val d = x / (n1 * K0)
        val lat = p1 - (n1 * tan / r1) * (d * d / 2 - (5 + 3 * t1 + 10 * c1 - 4 * c1 * c1 - 9 * EP2) * d.pow(4) / 24 +
            (61 + 90 * t1 + 298 * c1 + 45 * t1 * t1 - 252 * EP2 - 3 * c1 * c1) * d.pow(6) / 720)
        val lon = (d - (1 + 2 * t1 + c1) * d.pow(3) / 6 + (5 - 2 * c1 + 28 * t1 - 3 * c1 * c1 + 8 * EP2 + 24 * t1 * t1) * d.pow(5) / 120) / cos
        return Punto(Math.toDegrees(lat), (zona - 1) * 6 - 177 + Math.toDegrees(lon))
    }

    fun mgrs(p: Punto): String? {
        val u = utm(p) ?: return null
        val serie = (u.zona - 1) % 6 + 1
        val col = COLONNE[(serie - 1) % 3][floor(u.e / 100000).toInt() - 1]
        val riga = RIGHE[(floor(u.n / 100000).toInt() + if (serie % 2 == 0) 5 else 0) % 20]
        fun cinque(v: Double) = floor(v % 100000).toInt().toString().padStart(5, '0')
        return "${u.zona}${u.fascia} $col$riga ${cinque(u.e)} ${cinque(u.n)}"
    }

    private fun nellaFascia(lat: Double, f: Char): Boolean {
        val i = FASCE.indexOf(f)
        if (i < 0) return false
        val sud = -80.0 + 8 * i
        return lat >= sud - 0.1 && lat <= (if (f == 'X') 84.0 else sud + 8) + 0.1
    }

    private fun daMgrs(s: String): Punto? {
        val m = Regex("^(\\d{1,2})([C-HJ-NP-X])([A-HJ-NP-Z])([A-HJ-NP-V])(\\d*)$").matchEntire(s.replace(Regex("\\s+"), "")) ?: return null
        val zona = m.groupValues[1].toInt(); val fascia = m.groupValues[2][0]; val cifre = m.groupValues[5]
        if (zona !in 1..60 || cifre.length % 2 != 0 || cifre.length > 10) return null
        val serie = (zona - 1) % 6 + 1
        val col = COLONNE[(serie - 1) % 3].indexOf(m.groupValues[3][0])
        if (col < 0) return null
        val riga = ((RIGHE.indexOf(m.groupValues[4][0]) - if (serie % 2 == 0) 5 else 0) % 20 + 20) % 20
        val prec = cifre.length / 2; val passo = 10.0.pow(5 - prec)
        val e = (col + 1) * 100000 + (if (prec > 0) cifre.take(prec).toInt() * passo else 0.0) + passo / 2
        val n0 = riga * 100000 + (if (prec > 0) cifre.drop(prec).toInt() * passo else 0.0) + passo / 2
        // Il nord si ripete ogni 2000 km: vale quello piu' vicino al centro della fascia.
        val sud = -80.0 + 8 * FASCE.indexOf(fascia)
        val alto = if (sud == 72.0) 84.0 else if (sud == -8.0) -1e-9 else sud + 8
        val medio = (nordA(sud) + nordA(alto)) / 2
        val p = daUtm(zona, FASCE.indexOf(fascia) >= FASCE.indexOf('N'), e, n0 + ((medio - n0) / 2000000).roundToLong() * 2000000)
        val fuori = abs(p.lon - ((zona - 1) * 6 - 177))
        return if (nellaFascia(p.lat, fascia) && fuori <= (if (fascia == 'V' || fascia == 'X') 9 else 5)) Punto(p.lat, (p.lon + 540) % 360 - 180) else null
    }

    /* ---------- scrittura ---------- */

    fun dms(p: Punto): String {
        fun una(v: Double, pos: Char, neg: Char): String {
            val decimi = (abs(v) * 36000).roundToLong()   // arrotondato prima di dividere: mai 60 secondi
            return "%d°%02d'%04.1f\"%c".format(Locale.US, decimi / 36000, decimi / 600 % 60, (decimi % 600) / 10.0, if (v < 0) neg else pos)
        }
        return una(p.lat, 'N', 'S') + " " + una(p.lon, 'E', 'W')
    }

    fun gradi(p: Punto): String = "%.6f, %.6f".format(Locale.US, p.lat, p.lon)

    /** Un punto nel formato scelto: «dd», «dms», «utm», «mgrs». */
    fun testo(p: Punto, formato: String): String = when (formato) {
        "dms" -> dms(p)
        "mgrs" -> mgrs(p) ?: gradi(p)
        "utm" -> utm(p)?.let { "${it.zona}${it.fascia} ${it.e.roundToLong()} ${it.n.roundToLong()}" } ?: gradi(p)
        else -> gradi(p)
    }

    /* ---------- lettura ---------- */

    private val NUM = "[-+]?\\d{1,3}(?:[.,]\\d+)?"

    /** Un punto scritto o incollato: gradi decimali, gradi-primi-secondi, UTM, MGRS, geo: e link delle mappe. Null se non si capisce. */
    fun leggi(testo: String): Punto? {
        val s = testo.trim()
        if (s.isEmpty()) return null
        Regex("(?:https?://|geo:)\\S+", RegexOption.IGNORE_CASE).find(s)?.let { return daLink(it.value) }
        val u = s.uppercase().replace('′', '\'').replace('’', '\'').replace('″', '"').replace('”', '"').replace("''", "\"").replace('º', '°').replace('−', '-')
        Regex("^(\\d{1,2})\\s*([C-HJ-NP-X])\\s+(\\d{5,7}(?:\\.\\d+)?)\\s*M?E?[\\s,;]+(\\d{5,8}(?:\\.\\d+)?)\\s*M?N?$").matchEntire(u)?.let { m ->
            val zona = m.groupValues[1].toInt(); val l = m.groupValues[2][0]
            if (zona !in 1..60) return null
            // «S» e' la fascia 32-40° nord; se non torna, l'emisfero sud. «N» lo stesso.
            for (nord in listOf(FASCE.indexOf(l) >= FASCE.indexOf('N'), l == 'N')) {
                val p = daUtm(zona, nord, m.groupValues[3].toDouble(), m.groupValues[4].toDouble())
                if (p.valido && (if (l == 'N') p.lat >= 0 else if (l == 'S' && !nord) p.lat < 0 else nellaFascia(p.lat, l))) return p
            }
            return null
        }
        daMgrs(u)?.let { return it }
        return sessagesimali(u) ?: decimali(u)
    }

    private fun sessagesimali(s: String): Punto? {
        if ('°' !in s && Regex("\\d+\\s+\\d+").find(s) == null) return null
        val uno = "([NSEWO])?\\s*(\\d{1,3})[°\\s]\\s*(\\d{1,2}(?:[.,]\\d+)?)(?:['\\s]\\s*(\\d{1,2}(?:[.,]\\d+)?)?\"?)?\\s*([NSEWO])?"
        val m = Regex("^$uno\\s*[,;]?\\s*$uno$").matchEntire(s) ?: return null
        fun valore(i: Int): Pair<Double, Char>? {
            val g = m.groupValues
            val segno = (g[i].ifEmpty { g[i + 4] }).ifEmpty { return null }[0]
            val primi = g[i + 2].replace(',', '.').toDouble(); val secondi = g[i + 3].ifEmpty { "0" }.replace(',', '.').toDouble()
            if (primi >= 60 || secondi >= 60) return null
            val v = g[i + 1].toDouble() + primi / 60 + secondi / 3600
            return (if (segno in "SWO") -v else v) to segno
        }
        return ordina(valore(1) ?: return null, valore(6) ?: return null)
    }

    private fun ordina(a: Pair<Double, Char>, b: Pair<Double, Char>): Punto? {
        val latPrima = a.second in "NS"
        if (latPrima == (b.second in "NS")) return null
        return Punto(if (latPrima) a.first else b.first, if (latPrima) b.first else a.first).takeIf { it.valido }
    }

    private fun decimali(s0: String): Punto? {
        val s = s0.replace(Regex("LAT(ITUD(INE|E))?[:=]?|LON(G|GITUD(INE|E))?[:=]?"), " ").replace("°", " ").trim()
        fun v(n: String, l: String) = n.replace(',', '.').toDouble() * (if (l[0] in "SWO") -1 else 1) to l[0]
        val n = "(\\d{1,3}(?:[.,]\\d+)?)"; val l = "([NSEWO])"
        Regex("^$l\\s*$n\\s*[,;]?\\s*$l\\s*$n$").matchEntire(s)?.groupValues?.let { g -> return ordina(v(g[2], g[1]), v(g[4], g[3])) }
        Regex("^$n\\s*$l\\s*[,;]?\\s*$n\\s*$l$").matchEntire(s)?.groupValues?.let { g -> return ordina(v(g[1], g[2]), v(g[3], g[4])) }
        // «37,4077, 14,9129»: con la virgola decimale i due numeri li separa altro, o la virgola di mezzo.
        val m = Regex("^($NUM)(?:\\s*[;,]\\s*|\\s+)($NUM)$").matchEntire(s) ?: Regex("^([-+]?\\d{1,3},\\d+),\\s*([-+]?\\d{1,3},\\d+)$").matchEntire(s) ?: return null
        return Punto(m.groupValues[1].replace(',', '.').toDouble(), m.groupValues[2].replace(',', '.').toDouble()).takeIf { it.valido }
    }

    private fun daLink(link: String): Punto? {
        val s = try { URLDecoder.decode(link, "UTF-8") } catch (_: Exception) { link }
        val n = "(-?\\d{1,3}(?:\\.\\d+)?)"
        val modelli = listOf("!3d$n!4d$n", "[?&]mlat=$n&mlon=$n", "[?&](?:q|query|ll|destination|center|cp)=(?:loc:)?$n[,~ ]\\s*$n", "/@$n,$n", "#map=\\d+(?:\\.\\d+)?/$n/$n", "^geo:$n,$n")
        for (x in modelli) Regex(x, RegexOption.IGNORE_CASE).find(s)?.let { m ->
            val p = Punto(m.groupValues[1].toDouble(), m.groupValues[2].toDouble())
            // geo:0,0?q=lat,lon e' il segnaposto: vale il parametro, gia' provato prima.
            if (p.valido) return p
        }
        return null
    }

    /** Lo zoom con cui un riquadro sta in [larga]×[alta] pixel, con tasselli da [lato] pixel. */
    fun zoomPer(r: Riquadro, larga: Double, alta: Double, lato: Double): Double {
        val dx = (mercX(r.est) - mercX(r.ovest)).coerceAtLeast(1e-9); val dy = (mercY(r.sud) - mercY(r.nord)).coerceAtLeast(1e-9)
        return min(ln(larga / lato / dx), ln(alta / lato / dy)) / ln(2.0)
    }

    fun ipotenusa(x: Double, y: Double) = hypot(x, y)
}
