package io.github.indr1dc0ld.orbitaleye

import android.content.Context
import android.os.Build
import android.security.keystore.KeyGenParameterSpec
import android.security.keystore.KeyProperties
import android.util.Base64
import kotlinx.coroutines.Dispatchers
import kotlinx.coroutines.withContext
import okhttp3.Cache
import okhttp3.HttpUrl.Companion.toHttpUrlOrNull
import okhttp3.MediaType.Companion.toMediaType
import okhttp3.MultipartBody
import okhttp3.OkHttpClient
import okhttp3.Request
import okhttp3.RequestBody
import okhttp3.RequestBody.Companion.asRequestBody
import okhttp3.RequestBody.Companion.toRequestBody
import org.json.JSONObject
import java.io.File
import java.io.IOException
import java.security.KeyStore
import java.security.MessageDigest
import java.util.concurrent.ConcurrentHashMap
import java.util.concurrent.TimeUnit
import java.util.zip.GZIPInputStream
import java.util.zip.GZIPOutputStream
import javax.crypto.Cipher
import javax.crypto.KeyGenerator
import javax.crypto.SecretKey
import javax.crypto.spec.GCMParameterSpec
import kotlinx.coroutines.sync.Mutex
import kotlinx.coroutines.sync.withLock

/**
 * Il gettone del dispositivo, l'unico segreto che l'app conserva (la password no): cifrato da una
 * chiave AES del Keystore di Android, che non esce dal telefono. I backup dell'app sono disattivati.
 */
object Segreti {
    private const val ALIAS = "orbitaleye-segreti"
    private fun p(ctx: Context) = ctx.getSharedPreferences("segreti", Context.MODE_PRIVATE)

    fun gettone(ctx: Context): String? = p(ctx).getString("gettone", null)?.let {
        try { decifra(it) } catch (_: Exception) { null }
    }

    fun gettone(ctx: Context, v: String?) {
        p(ctx).edit().apply { if (v == null) remove("gettone") else putString("gettone", cifra(v)) }.apply()
    }

    private fun chiave(): SecretKey {
        val ks = KeyStore.getInstance("AndroidKeyStore").apply { load(null) }
        (ks.getKey(ALIAS, null) as? SecretKey)?.let { return it }
        val g = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, "AndroidKeyStore")
        g.init(KeyGenParameterSpec.Builder(ALIAS, KeyProperties.PURPOSE_ENCRYPT or KeyProperties.PURPOSE_DECRYPT)
            .setBlockModes(KeyProperties.BLOCK_MODE_GCM).setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE).setKeySize(256).build())
        return g.generateKey()
    }

    private fun cifra(testo: String): String {
        val c = Cipher.getInstance("AES/GCM/NoPadding")
        c.init(Cipher.ENCRYPT_MODE, chiave())
        return Base64.encodeToString(c.iv, Base64.NO_WRAP) + ":" + Base64.encodeToString(c.doFinal(testo.toByteArray(Charsets.UTF_8)), Base64.NO_WRAP)
    }

    private fun decifra(s: String): String {
        val (iv, dati) = s.split(":", limit = 2).map { Base64.decode(it, Base64.NO_WRAP) }
        val c = Cipher.getInstance("AES/GCM/NoPadding")
        c.init(Cipher.DECRYPT_MODE, chiave(), GCMParameterSpec(128, iv))
        return String(c.doFinal(dati), Charsets.UTF_8)
    }
}

/** Un errore dell'API. [codice]: «auth», «rete», «vecchia», «indirizzo», «http»; [corpo]: la risposta, se c'e'. */
class ApiErrore(val codice: String, val http: Int, messaggio: String, val corpo: JSONObject? = null) : Exception(messaggio)

/** Una risposta: [salvata] e' l'ora (millisecondi) della copia quando il server non risponde. */
class Risposta(val j: JSONObject, val salvata: Long? = null)

private fun impronta(s: String) = MessageDigest.getInstance("SHA-1").digest(s.toByteArray()).joinToString("") { "%02x".format(it) }

/**
 * Le copie sul telefono: risposte (compresse) e immagini, nella cartella privata dell'app. Le meno usate
 * si buttano oltre il tetto, tranne quelle degli studi «tenuti». L'uscita dall'account le toglie tutte.
 */
object Archivio {
    private const val TETTO_TESTI = 60L * 1024 * 1024
    private const val TETTO_IMMAGINI = 600L * 1024 * 1024
    private fun testi(ctx: Context) = File(ctx.filesDir, "copie").apply { mkdirs() }
    private fun immagini(ctx: Context) = File(ctx.filesDir, "immagini").apply { mkdirs() }
    private fun tenute(ctx: Context) = File(ctx.filesDir, "tenute").apply { mkdirs() }
    private fun testo(ctx: Context, chiave: String) = File(testi(ctx), impronta(chiave) + ".gz")

    fun scrivi(ctx: Context, chiave: String, testo: String) {
        try {
            val f = testo(ctx, chiave); val tmp = File(f.path + ".tmp")
            GZIPOutputStream(tmp.outputStream()).use { it.write(testo.toByteArray(Charsets.UTF_8)) }
            tmp.renameTo(f)
        } catch (_: IOException) { /* disco pieno: si resta senza copia */ }
    }

    fun leggi(ctx: Context, chiave: String): Risposta? {
        val f = testo(ctx, chiave)
        if (!f.exists()) return null
        return try { Risposta(JSONObject(GZIPInputStream(f.inputStream()).use { it.readBytes().toString(Charsets.UTF_8) }), f.lastModified()) } catch (_: Exception) { f.delete(); null }
    }

    /** L'immagine [rel] se e' gia' sul telefono. */
    fun immagine(ctx: Context, rel: String): File? {
        val n = impronta(rel)
        return File(tenute(ctx), n).takeIf { it.exists() } ?: File(immagini(ctx), n).takeIf { it.exists() }?.also { it.setLastModified(System.currentTimeMillis()) }
    }
    fun posto(ctx: Context, rel: String, tieni: Boolean) = File(if (tieni) tenute(ctx) else immagini(ctx), impronta(rel))

    /** Da ora questa immagine si conserva, o torna fra quelle che si possono buttare. */
    fun tieni(ctx: Context, rel: String, si: Boolean) {
        val n = impronta(rel); val da = File(if (si) immagini(ctx) else tenute(ctx), n)
        if (da.exists()) da.renameTo(File(if (si) tenute(ctx) else immagini(ctx), n))
    }

    private fun pesa(d: File) = d.listFiles()?.sumOf { it.length() } ?: 0L
    fun peso(ctx: Context) = pesa(testi(ctx)) + pesa(immagini(ctx)) + pesa(tenute(ctx)) + pesa(File(ctx.cacheDir, "mappa"))
    fun pesoTenute(ctx: Context) = pesa(tenute(ctx))

    fun svuota(ctx: Context, ancheTenute: Boolean) {
        testi(ctx).listFiles()?.forEach { it.delete() }
        immagini(ctx).listFiles()?.forEach { it.delete() }
        if (ancheTenute) tenute(ctx).listFiles()?.forEach { it.delete() }
        File(ctx.cacheDir, "condivise").deleteRecursively()
        try { Rete.tasselli(ctx).cache?.evictAll() } catch (_: IOException) { }
    }

    fun sfoltisci(ctx: Context) {
        for ((d, tetto) in listOf(testi(ctx) to TETTO_TESTI, immagini(ctx) to TETTO_IMMAGINI)) {
            val f = d.listFiles()?.sortedBy { it.lastModified() } ?: continue
            var tot = f.sumOf { it.length() }
            for (x in f) { if (tot <= tetto) break; tot -= x.length(); x.delete() }
        }
    }
}

object Rete {
    val client: OkHttpClient by lazy {
        OkHttpClient.Builder()
            .connectTimeout(12, TimeUnit.SECONDS).readTimeout(40, TimeUnit.SECONDS).writeTimeout(60, TimeUnit.SECONDS)
            // Il gettone va solo al server scelto: un redirect non se lo porta dietro altrove.
            .followRedirects(false).followSslRedirects(false).build()
    }
    /** Per le richieste che il server svolge mentre si aspetta: orbite, aerei, punti di calore, invio a Telegram. */
    val paziente: OkHttpClient by lazy { client.newBuilder().readTimeout(340, TimeUnit.SECONDS).build() }

    @Volatile private var mappa: OkHttpClient? = null
    /** Lo sfondo della mappa viene da Esri: un client a parte, che del server e del gettone non sa niente. */
    fun tasselli(ctx: Context): OkHttpClient = mappa ?: synchronized(this) {
        mappa ?: OkHttpClient.Builder().connectTimeout(12, TimeUnit.SECONDS).readTimeout(20, TimeUnit.SECONDS)
            .cache(Cache(File(ctx.cacheDir, "mappa"), 120L * 1024 * 1024)).build().also { mappa = it }
    }

    val agente = "OrbitalEyeApp/${BuildConfig.VERSION_NAME} (Android ${Build.VERSION.RELEASE})"
    val dispositivo: String get() {
        val m = Build.MANUFACTURER.replaceFirstChar { it.uppercase() }
        return if (Build.MODEL.startsWith(m, ignoreCase = true)) Build.MODEL else "$m ${Build.MODEL}"
    }
}

/** Il client di webapp/public/api/. */
class Api(private val ctx: Context) {
    val server: String get() = Preferenze.server(ctx)
    val collegato: Boolean get() = server.isNotEmpty() && Segreti.gettone(ctx) != null

    /** Chiamata quando il server rifiuta il gettone: l'app torna alla schermata d'accesso. */
    var allUscita: (() -> Unit)? = null

    /** [via]: «studies», «alerts»… oppure un percorso gia' completo dato dal server («media.php?path=…»). */
    fun url(via: String, param: Map<String, String> = emptyMap(), base: String = server): String {
        val b = (if (".php" in via) "$base/$via" else "$base/api/$via.php").toHttpUrlOrNull()?.newBuilder() ?: throw ApiErrore("indirizzo", 0, "Indirizzo del server non valido.")
        param.forEach { (k, v) -> if (v.isNotEmpty()) b.addQueryParameter(k, v) }
        return b.build().toString()
    }

    private fun richiesta(url: String, metodo: String, corpo: RequestBody?, gettone: String?): Request =
        Request.Builder().url(url).header("User-Agent", Rete.agente).header("X-OrbitalEye-App", "1").method(metodo, corpo).apply {
            if (gettone != null) {
                header("Authorization", "Bearer $gettone")
                header("X-OrbitalEye-Token", gettone)   // Apache con mod_php non passa Authorization a $_SERVER
            }
        }.build()

    private fun json(o: JSONObject) = o.toString().toRequestBody("application/json; charset=utf-8".toMediaType())

    private fun esegui(r: Request, client: OkHttpClient = Rete.client): JSONObject {
        val risposta = try { client.newCall(r).execute() } catch (_: IOException) { throw ApiErrore("rete", 0, "Il server non risponde: controlla la rete.") }
        risposta.use { rs ->
            val testo = try { rs.body.string() } catch (_: IOException) { throw ApiErrore("rete", 0, "Collegamento interrotto.") }
            val j = try { JSONObject(testo) } catch (_: Exception) {
                throw when {
                    rs.code == 404 -> ApiErrore("vecchia", 404, "A questo indirizzo non c'è l'API dell'app: controlla la cartella, o aggiorna OrbitalEye sul server.")
                    rs.isRedirect -> ApiErrore("indirizzo", rs.code, "Il server rimanda altrove (${rs.header("Location") ?: "?"}): scrivi l'indirizzo definitivo.")
                    else -> ApiErrore("http", rs.code, "Risposta inattesa dal server (HTTP ${rs.code}).")
                }
            }
            if (!rs.isSuccessful) throw ApiErrore(if (rs.code == 401) "auth" else "http", rs.code, j.str("error", "Errore del server (HTTP ${rs.code})."), j)
            return j
        }
    }

    private fun conGettone(url: String, metodo: String, corpo: RequestBody?, client: OkHttpClient = Rete.client): JSONObject {
        val g = Segreti.gettone(ctx) ?: throw ApiErrore("auth", 401, "Non sei collegato.")
        try { return esegui(richiesta(url, metodo, corpo, g), client) } catch (e: ApiErrore) { throw scaduto(e, g) }
    }

    private fun scaduto(e: ApiErrore, g: String): ApiErrore {
        // Solo se nel frattempo non si e' rientrati con un gettone nuovo.
        if (e.codice == "auth" && Segreti.gettone(ctx) == g) { Segreti.gettone(ctx, null); allUscita?.invoke() }
        return e
    }

    private fun chiave(via: String, param: Map<String, String>) = via + "?" + param.filter { it.value.isNotEmpty() }.toSortedMap().entries.joinToString("&") { it.key + "=" + it.value }

    /** Lettura. Con [copia] la risposta resta sul telefono e fa da ripiego quando il server non risponde. */
    suspend fun leggi(via: String, param: Map<String, String> = emptyMap(), copia: Boolean = true): Risposta = withContext(Dispatchers.IO) {
        try {
            val j = conGettone(url(via, param), "GET", null)
            if (copia) Archivio.scrivi(ctx, chiave(via, param), j.toString())
            Risposta(j)
        } catch (e: ApiErrore) {
            if (copia && (e.codice == "rete" || e.http >= 500)) Archivio.leggi(ctx, chiave(via, param)) ?: throw e else throw e
        }
    }

    /** La copia sul telefono, se c'e', senza chiedere al server. */
    suspend fun copia(via: String, param: Map<String, String> = emptyMap()): Risposta? = withContext(Dispatchers.IO) { Archivio.leggi(ctx, chiave(via, param)) }

    suspend fun scrivi(via: String, dati: JSONObject = JSONObject(), metodo: String = "POST", paziente: Boolean = false): JSONObject =
        withContext(Dispatchers.IO) { conGettone(url(via), metodo, json(dati), if (paziente) Rete.paziente else Rete.client) }

    /** Una pagina o un testo che non e' JSON (rapporto, CSV, calendario). */
    suspend fun testo(via: String, param: Map<String, String> = emptyMap()): String = withContext(Dispatchers.IO) {
        val f = File.createTempFile("testo", null, ctx.cacheDir)
        try { scarica(url(via, param), f); f.readText() } finally { f.delete() }
    }

    /** Accesso: prima si controlla che all'indirizzo ci sia OrbitalEye, poi si manda la password. */
    suspend fun accedi(server: String, utente: String, password: String) = withContext(Dispatchers.IO) {
        val info = esegui(richiesta(url("token", base = server), "GET", null, null))
        if (info.str("app") != "orbitaleye") throw ApiErrore("vecchia", 200, "A questo indirizzo non risponde OrbitalEye.")
        if (info.int("api") > API) throw ApiErrore("vecchia", 200, "Il server è più nuovo dell'app: aggiorna l'app.")
        val r = try { esegui(richiesta(url("token", base = server), "POST", json(j("username" to utente, "password" to password, "device" to Rete.dispositivo)), null)) }
            catch (e: ApiErrore) { throw if (e.codice == "auth") ApiErrore("credenziali", 401, e.message!!) else e }
        if (server != this@Api.server || r.str("username") != Preferenze.utente(ctx)) { Archivio.svuota(ctx, true); Preferenze.dimentica(ctx) }
        Preferenze.server(ctx, server)
        Preferenze.utente(ctx, r.str("username", utente))
        Segreti.gettone(ctx, r.str("token"))
    }

    /** Scollega il telefono; senza rete il gettone si toglie comunque da qui. False se il server non l'ha saputo. */
    suspend fun esci(): Boolean = withContext(Dispatchers.IO) {
        try { conGettone(url("token"), "DELETE", null); true } catch (_: ApiErrore) { false } finally { Segreti.gettone(ctx, null) }
    }

    /** Scarica [url] in [dove], intero o niente. */
    private fun scarica(url: String, dove: File, metodo: String = "GET", corpo: RequestBody? = null, client: OkHttpClient = Rete.paziente, avanza: ((Float) -> Unit)? = null) {
        val g = Segreti.gettone(ctx) ?: throw ApiErrore("auth", 401, "Non sei collegato.")
        val tmp = File.createTempFile("scarico", ".tmp", dove.parentFile!!.apply { mkdirs() })
        try {
            client.newCall(richiesta(url, metodo, corpo, g)).execute().use { rs ->
                if (!rs.isSuccessful) {
                    val errore = try { JSONObject(rs.body.string()).strN("error") } catch (_: Exception) { null }
                    throw scaduto(ApiErrore(if (rs.code == 401) "auth" else "http", rs.code, errore ?: "File non disponibile (HTTP ${rs.code})."), g)
                }
                val totale = rs.body.contentLength()
                rs.body.byteStream().use { i ->
                    tmp.outputStream().use { o ->
                        val b = ByteArray(64 * 1024); var letti = 0L
                        while (true) { val n = i.read(b); if (n < 0) break; o.write(b, 0, n); letti += n; if (totale > 0) avanza?.invoke(letti.toFloat() / totale) }
                        if (totale > 0 && letti != totale) throw IOException("troncato")
                    }
                }
            }
            if (!tmp.renameTo(dove)) throw IOException("rename")
        } catch (_: IOException) { throw ApiErrore("rete", 0, "Scaricamento interrotto.") } finally { tmp.delete() }
    }

    private val turni = ConcurrentHashMap<String, Mutex>()

    /** Un'immagine del server, dal telefono se c'e' gia': il nome dei file e' casuale e il contenuto non cambia. */
    suspend fun immagine(rel: String, tieni: Boolean = false, avanza: ((Float) -> Unit)? = null): File = withContext(Dispatchers.IO) {
        turni.getOrPut(rel) { Mutex() }.withLock {
            if (tieni) Archivio.tieni(ctx, rel, true)
            Archivio.immagine(ctx, rel) ?: Archivio.posto(ctx, rel, tieni).also { scarica(url(rel), it, avanza = avanza) }
        }
    }

    /** Un file da condividere o da aprire, nella cartella temporanea. */
    suspend fun file(via: String, param: Map<String, String>, nome: String): File = withContext(Dispatchers.IO) {
        File(ctx.cacheDir, "condivise/$nome").also { scarica(url(via, param), it) }
    }

    private fun modulo(campi: Map<String, String>, file: File?, tipo: String, nome: String): MultipartBody =
        MultipartBody.Builder().setType(MultipartBody.FORM).apply {
            campi.forEach { (k, v) -> addFormDataPart(k, v) }
            if (file != null) addFormDataPart("image", nome, file.asRequestBody(tipo.toMediaType()))
        }.build()

    /** Un modulo con un'immagine (nuova ripresa). */
    suspend fun invia(via: String, campi: Map<String, String>, file: File, tipo: String, nome: String): JSONObject =
        withContext(Dispatchers.IO) { conGettone(url(via), "POST", modulo(campi, file, tipo, nome), Rete.paziente) }

    /** L'immagine composta dal server per la condivisione (scheda, prima e dopo). */
    suspend fun composta(campi: Map<String, String>, immagine: File?, nome: String): File = withContext(Dispatchers.IO) {
        val f = File(ctx.cacheDir, "condivise/$nome"); scarica(url("publication_preview"), f, "POST", modulo(campi, immagine, "image/jpeg", "ripresa.jpg"))
        // Il server decide il formato: il nome lo deve dire, o le altre app non la riconoscono.
        val png = f.inputStream().use { it.read() } == 0x89
        File(f.path + if (png) ".png" else ".jpg").also { it.delete(); f.renameTo(it) }
    }

    companion object { const val API = 1 }
}
