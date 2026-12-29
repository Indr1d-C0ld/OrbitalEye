package io.github.indr1dc0ld.orbitaleye

import org.json.JSONObject

/* Le risorse di webapp/src/ApiView.php, lette una volta sola in oggetti. */

typealias Forma = List<Pair<Double, Double>>

fun riquadro(j: JSONObject, k: String): Riquadro? = j.optJSONArray(k)?.numeri()?.takeIf { it.size == 4 }?.let { Riquadro(it[0], it[1], it[2], it[3]) }?.takeIf { it.valido }

data class Avviso(val id: Int, val studioId: Int, val studio: String, val ripresa: Int?, val testo: String, val letto: Boolean, val miniatura: String?, val ora: String?) {
    companion object {
        fun da(j: JSONObject) = Avviso(j.int("id"), j.int("study_id"), j.str("study_title"), j.intN("capture_id"), j.str("message"), j.bool("read"), j.strN("thumb"), j.strN("created_at"))
    }
}

data class Lavoro(val id: Int, val tipo: String, val stato: String, val avanzamento: Int, val messaggio: String, val errore: String?, val studioId: Int?,
                  val risultato: JSONObject?, val param: JSONObject, val creato: String?, val finito: String?) {
    val attivo get() = stato == "queued" || stato == "running"
    /** Fermato da chi lo usa: per il server e' un errore, per chi guarda no (Job::cancel). */
    val annullato get() = stato == "error" && errore == "Annullato."
    val fallito get() = stato == "error" && !annullato
    val nome get() = NOMI[tipo] ?: tipo
    companion object {
        val NOMI = mapOf("fetch" to "Scaricamento di una ripresa", "compare" to "Confronto", "detect" to "Rilevamento di oggetti", "detail" to "Scaricamento del dettaglio",
            "series" to "Serie Sentinel", "damage" to "Mappa dei danni", "ships" to "Ricerca di navi", "animation" to "Animazione", "import_tiles" to "Import di tasselli",
            "import_geotiff" to "Import di un GeoTIFF", "verify_custody" to "Verifica delle impronte")
        fun da(j: JSONObject) = Lavoro(j.int("id"), j.str("type"), j.str("status"), j.int("progress"), j.str("message"), j.strN("error"), j.intN("study_id"),
            j.optJSONObject("result"), j.obj("params"), j.strN("created_at"), j.strN("finished_at"))
    }
}

data class FonteTasselli(val id: String, val nome: String, val host: String, val vuoleData: Boolean, val zoom: Int)

data class Panoramica(val studi: Int, val riprese: Int, val confronti: Int, val annotazioni: Int, val nonLetti: Int, val ultimoAvviso: Int, val avvisi: List<Avviso>, val daRivedere: Int,
                      val erroriPianificazioni: Int, val fermeDal: String?, val custodia: Int, val motore: Boolean, val lavori: List<Lavoro>,
                      val copernicus: Boolean, val firms: Boolean, val telegram: Boolean, val tasselli: List<FonteTasselli>) {
    companion object {
        fun da(j: JSONObject): Panoramica {
            val c = j.obj("counts"); val f = j.obj("sources")
            return Panoramica(c.int("studies"), c.int("captures"), c.int("comparisons"), c.int("annotations"), j.int("unread_alerts"), j.int("last_alert_id"), j.arr("alerts").oggetti().map(Avviso::da),
                j.int("pending_publications"), j.int("schedule_errors"), j.strN("schedules_stalled_since"), j.int("custody_problems"), j.bool("engine_online"), j.arr("jobs").oggetti().map(Lavoro::da),
                f.bool("copernicus"), f.bool("firms"), f.bool("telegram"), f.arr("tiles").oggetti().map { FonteTasselli(it.str("id"), it.str("name"), it.str("host"), it.bool("needs_date"), it.int("max_zoom")) })
        }
    }
}

data class VoceStudio(val id: Int, val titolo: String, val luogo: String?, val area: Riquadro?, val note: String?, val riprese: Int, val confronti: Int, val avvisi: Int, val sorveglianze: Int,
                      val ultima: String?, val copertina: String?, val aggiornato: String?) {
    companion object {
        fun da(j: JSONObject) = VoceStudio(j.int("id"), j.str("title"), j.strN("area_name"), riquadro(j, "bbox"), j.strN("notes"), j.int("captures"), j.int("comparisons"), j.int("unread_alerts"),
            j.int("watches"), j.strN("last_date"), j.strN("cover"), j.strN("updated_at"))
    }
}

data class Ripresa(val id: Int, val studioId: Int, val nome: String, val fonte: String, val fonteNome: String, val data: String?, val dataTesto: String, val dettaglio: String, val credito: String,
                   val larga: Int, val alta: Int, val rapporto: Float, val mpp: Pair<Double, Double>?, val risoluzione: Double?, val affine: Affine?, val passaggio: String?, val satellite: String?,
                   val nuvole: Double?, val derivata: Int?, val conteggi: Map<String, String>?, val url: String, val miniatura: String) {
    /** Dimensioni a terra dell'immagine intera, in metri. */
    val terra: Pair<Double, Double>? get() = mpp?.let { it.first * larga to it.second * alta }
    companion object {
        fun da(j: JSONObject): Ripresa {
            val p = j.obj("pass")
            return Ripresa(j.int("id"), j.int("study_id"), j.str("label"), j.str("source"), j.str("source_label"), j.strN("date"), j.str("date_label").replaceFirstChar { it.uppercase() }, j.str("detail"), j.str("credit"),
                j.int("width"), j.int("height"), j.dbl("ratio", 1.0).toFloat().takeIf { it > 0 } ?: 1f, j.optJSONArray("mpp")?.numeri()?.takeIf { it.size == 2 }?.let { it[0] to it[1] }, j.dblN("resolution_m"),
                j.optJSONArray("affine")?.numeri()?.takeIf { it.size == 6 && it.all { v -> v.isFinite() } }?.let { Affine(it.toDoubleArray()) }, p.strN("datetime"), p.strN("platform"), p.dblN("cloud"),
                j.intN("derived_from"), if (j.isNull("counts")) null else j.mappa("counts"), j.str("url"), j.str("thumb"))
        }
    }
}

/** Un velivolo compatibile con le misure di un oggetto. */
data class Candidato(val nome: String, val casa: String, val categoria: String, val apertura: Double?, val lunghezza: Double?, val compat: Double, val wiki: String?)

data class Oggetto(val n: Int, val classe: String, val nome: String, val fiducia: Double, val forma: Forma, val cx: Double, val cy: Double, val misure: Pair<Double, Double>?, val sagoma: Forma,
                   val aperturaM: Double?, val lunghezzaM: Double?, val tipi: List<Pair<String, Double>>, val tipoAffidabile: Boolean, val motivo: String?, val candidati: List<Candidato>) {
    companion object {
        fun da(j: JSONObject): Oggetto {
            val s = j.obj("silhouette"); val t = j.obj("type_guess"); val c = j.arr("center").numeri()
            return Oggetto(j.int("n"), j.str("class"), j.str("label"), j.dbl("confidence"), j.arr("polygon").coppie(), c.getOrElse(0) { 0.0 }, c.getOrElse(1) { 0.0 },
                j.optJSONArray("size_m")?.numeri()?.takeIf { it.size == 2 }?.let { it[0] to it[1] }, s.arr("outline").coppie(), s.dblN("span_m"), s.dblN("length_m"),
                t.arr("types").oggetti().map { it.str("type") to it.dbl("p") }, t.bool("reliable"), t.strN("reason"),
                j.arr("candidates").oggetti().map { Candidato(it.str("name"), it.str("maker"), it.str("category"), it.dblN("span_m"), it.dblN("length_m"), it.dbl("compatibility"), it.strN("wiki_url")) })
        }
    }
}

/** La verifica dell'analista su un oggetto (DetectionReview): vale per posizione, non per numero. */
data class Verifica(val id: Int, val esito: String, val classe: String?, val tipo: String?, val x: Double, val y: Double, val raggio: Double, val forma: Forma, val origine: String) {
    companion object {
        fun da(j: JSONObject) = Verifica(j.int("id"), j.str("verdict"), j.strN("class"), j.strN("type_name"), j.dbl("center_x"), j.dbl("center_y"), j.dbl("radius"),
            (j.optJSONArray("polygon") ?: runCatching { org.json.JSONArray(j.str("polygon_json", "[]")) }.getOrDefault(org.json.JSONArray())).coppie(), j.str("source"))
    }
}

/** Come DetectionReview::circle: mezzo lato piu' lungo, in frazioni. */
fun raggio(f: Forma): Double = if (f.isEmpty()) .004 else maxOf(.004, maxOf(f.maxOf { it.first } - f.minOf { it.first }, f.maxOf { it.second } - f.minOf { it.second }) / 2)

/** La verifica di un oggetto, con la stessa regola del server (DetectionReview::sameObject): stessa posizione e grandezza simile. */
fun verificaDi(o: Oggetto, verifiche: List<Verifica>): Verifica? {
    val r = raggio(o.forma); val x = (o.forma.minOfOrNull { it.first } ?: o.cx).plus(o.forma.maxOfOrNull { it.first } ?: o.cx) / 2; val y = (o.forma.minOfOrNull { it.second } ?: o.cy).plus(o.forma.maxOfOrNull { it.second } ?: o.cy) / 2
    return verifiche.filter { maxOf(r, it.raggio) <= 2.5 * minOf(r, it.raggio) }.map { it to Math.hypot(x - it.x, y - it.y) }.filter { (v, d) -> d <= .6 * minOf(r, v.raggio) }.minByOrNull { it.second }?.first
}

fun dentroPoligono(f: Forma, p: Pair<Double, Double>): Boolean {
    var si = false; var j = f.lastIndex
    for (i in f.indices) {
        val a = f[i]; val b = f[j]
        if ((a.second > p.second) != (b.second > p.second) && p.first < (b.first - a.first) * (p.second - a.second) / (b.second - a.second) + a.first) si = !si
        j = i
    }
    return si
}

data class Annotazione(val id: Int, val tipo: String, val punti: Forma, val colore: String, val nome: String?, val note: String?) {
    companion object {
        fun da(j: JSONObject): Annotazione? {
            val c = j.obj("coords"); val tipo = j.str("shape_type", "rect")
            val p = when (tipo) {
                "measure" -> listOf(c.dbl("x1") to c.dbl("y1"), c.dbl("x2") to c.dbl("y2"))
                "polyline", "polygon" -> c.arr("points").coppie()
                else -> { val x = c.dbl("x"); val y = c.dbl("y"); val w = c.dbl("w"); val h = c.dbl("h"); listOf(x to y, x + w to y, x + w to y + h, x to y + h) }
            }
            return if (p.size < 2) null else Annotazione(j.int("id"), tipo, p, j.str("color", "#00fff2"), j.strN("label"), j.strN("notes"))
        }
        /** Le coordinate come le vuole il server, per ogni forma. */
        fun coordinate(tipo: String, p: Forma): JSONObject = when (tipo) {
            "measure" -> j("x1" to p[0].first, "y1" to p[0].second, "x2" to p[1].first, "y2" to p[1].second)
            "rect" -> { val xs = p.map { it.first }; val ys = p.map { it.second }; j("x" to xs.min(), "y" to ys.min(), "w" to xs.max() - xs.min(), "h" to ys.max() - ys.min()) }
            else -> j("points" to p.map { org.json.JSONArray(listOf(it.first, it.second)) })
        }
    }
}

class RipresaAperta(val r: Ripresa, val rilevabile: Boolean, val modello: String?, val rilevata: String?, val oggetti: List<Oggetto>?, val verifiche: List<Verifica>, val completa: Boolean,
                    val annotazioni: List<Annotazione>, val nir: Boolean, val swir: Boolean) {
    companion object {
        fun da(o: JSONObject): RipresaAperta {
            val j = o.obj("capture"); val d = j.optJSONObject("detection")
            return RipresaAperta(Ripresa.da(j), j.bool("can_detect"), d?.strN("model"), d?.strN("created_at"), d?.arr("objects")?.oggetti()?.map(Oggetto::da), j.arr("reviews").oggetti().map(Verifica::da),
                j.bool("review_complete"), j.arr("annotations").oggetti().mapNotNull(Annotazione::da), j.bool("has_nir"), j.bool("has_swir"))
        }
    }
}

data class Lato(val id: Int, val nome: String, val data: String?) {
    companion object { fun da(j: JSONObject?) = j?.let { Lato(it.int("id"), it.str("label"), it.strN("date")) } }
}

data class VoceConfronto(val id: Int, val studioId: Int, val titolo: String?, val salvato: Boolean, val a: Lato?, val b: Lato?, val quota: Double?, val area: Double?, val regioni: Int,
                         val oggetti: String?, val copertina: String?, val creato: String?, val metodo: String?) {
    val nome get() = titolo ?: "${data(a?.data)} → ${data(b?.data)}"
    companion object {
        fun da(j: JSONObject) = VoceConfronto(j.int("id"), j.int("study_id"), j.strN("title"), j.bool("saved"), Lato.da(j.optJSONObject("a")), Lato.da(j.optJSONObject("b")), j.dblN("changed_ratio"),
            j.dblN("changed_area_m2"), j.int("regions"), j.strN("objects_summary"), j.strN("cover"), j.strN("created_at"), j.strN("method"))
    }
}

/** Una zona cambiata, in pixel della griglia del confronto. */
data class Regione(val x: Double, val y: Double, val w: Double, val h: Double, val area: Double?, val pixel: Double)

data class OggettoCambiato(val n: Int, val stato: String, val nome: String, val forma: Forma, val x: Double, val y: Double, val tipo: String?, val misure: Pair<Double, Double>?)

class ConfrontoAperto(val v: VoceConfronto, val a: Ripresa?, val b: Ripresa?, val immagini: Map<String, String>, val regioni: List<Regione>, val metodo: String?, val zona: String?,
                      val allineamento: String?, val fiducia: Double?, val dubbio: Boolean, val nuvoleIgnote: List<String>, val oggetti: List<OggettoCambiato>, val annotazioni: List<Annotazione>) {
    companion object {
        fun da(o: JSONObject): ConfrontoAperto {
            val j = o.obj("comparison"); val al = j.obj("alignment")
            return ConfrontoAperto(VoceConfronto.da(j), j.optJSONObject("capture_a")?.let(Ripresa::da), j.optJSONObject("capture_b")?.let(Ripresa::da), j.mappa("images"),
                j.arr("region_list").oggetti().map { Regione(it.dbl("x"), it.dbl("y"), it.dbl("w"), it.dbl("h"), it.dblN("area_m2"), it.dbl("area")) }.sortedByDescending { it.pixel },
                j.strN("method"), j.strN("zone"), al.strN("method"), al.dblN("confidence"), al.bool("doubtful"), j.arr("clouds_unknown").stringhe(),
                j.obj("objects").arr("objects").oggetti().map { x ->
                    val c = x.arr("center").numeri()
                    OggettoCambiato(x.int("n"), x.str("status"), x.str("label"), x.arr("polygon").coppie(), c.getOrElse(0) { 0.0 }, c.getOrElse(1) { 0.0 }, x.strN("type"),
                        x.optJSONArray("size_m")?.numeri()?.takeIf { it.size == 2 }?.let { it[0] to it[1] })
                }, j.arr("annotations").oggetti().mapNotNull(Annotazione::da))
        }
    }
}

data class AreaStudio(val chiave: String, val nome: String, val anello: Forma, val kmq: Double)

data class Pianificazione(val id: Int, val studioId: Int, val studio: String?, val fonte: String, val giorni: Int, val attiva: Boolean, val ultima: String?, val esito: String?, val errore: String?, val fallite: Int) {
    companion object {
        fun da(j: JSONObject) = Pianificazione(j.int("id"), j.int("study_id"), j.strN("study_title"), j.str("source_label"), j.int("interval_days"), j.bool("active"), j.strN("last_run_at"),
            j.strN("last_result"), j.strN("last_error"), j.int("fail_count"))
    }
}

data class VoceSerie(val id: Int, val studioId: Int, val studio: String?, val nome: String, val sensori: List<String>, val sorvegliata: Boolean, val sensibilita: String, val errore: String?, val aggiornata: String?) {
    val sensoriTesto get() = sensori.joinToString(" e ") { if (it == "s1") "Sentinel-1 (radar)" else "Sentinel-2 (ottico)" }
    companion object {
        fun da(j: JSONObject) = VoceSerie(j.int("id"), j.int("study_id"), j.strN("study_title"), j.str("name"), j.arr("sensors").stringhe(), j.bool("watch"), j.str("sensitivity", "normal"), j.strN("last_error"), j.strN("updated_at"))
    }
}

data class VoceDanni(val id: Int, val titolo: String, val evento: String?, val area: Double?, val quota: Double?, val controllo: Double?)
data class VoceNavi(val id: Int, val area: String, val passaggio: String?, val riassunto: String)
data class VoceAnimazione(val id: Int, val titolo: String, val fotogrammi: Int?, val byte: Long, val creata: String?)
data class VoceRapporto(val id: Int, val titolo: String, val aggiornato: String?)
data class Sorveglianza(val area: String, val ultima: String?, val errore: String?) {
    companion object { fun da(j: JSONObject?) = j?.let { Sorveglianza(it.str("area_name"), it.strN("last_ok_at"), it.strN("error")) } }
}

class Studio(val id: Int, val titolo: String, val luogo: String?, val area: Riquadro?, val note: String?, val riprese: List<Ripresa>, val confronti: List<VoceConfronto>, val aree: List<AreaStudio>,
             val pianificazioni: List<Pianificazione>, val serie: List<VoceSerie>, val danni: List<VoceDanni>, val navi: List<VoceNavi>, val animazioni: List<VoceAnimazione>, val rapporti: List<VoceRapporto>,
             val aerei: Sorveglianza?, val calore: Sorveglianza?) {
    companion object {
        fun da(o: JSONObject): Studio {
            val j = o.obj("study"); val w = j.obj("watch")
            return Studio(j.int("id"), j.str("title"), j.strN("area_name"), riquadro(j, "bbox"), j.strN("notes"),
                j.arr("captures").oggetti().map(Ripresa::da).sortedWith(compareByDescending<Ripresa> { it.data ?: "" }.thenByDescending { it.id }),
                j.arr("comparisons").oggetti().map(VoceConfronto::da), j.arr("areas").oggetti().map { AreaStudio(it.str("key"), it.str("name"), it.arr("ring").coppie(), it.dbl("km2")) },
                j.arr("schedules").oggetti().map(Pianificazione::da), j.arr("series").oggetti().map(VoceSerie::da),
                j.arr("damage_maps").oggetti().map { VoceDanni(it.int("id"), it.str("title"), it.strN("event_date"), it.dblN("area_m2"), it.dblN("share"), it.dblN("control_share")) },
                j.arr("ship_scans").oggetti().map { VoceNavi(it.int("id"), it.str("area_name"), it.strN("pass_at"), it.str("summary")) },
                j.arr("animations").oggetti().map { VoceAnimazione(it.int("id"), it.str("title"), it.intN("frames"), it.long("bytes"), it.strN("created_at")) },
                j.arr("reports").oggetti().map { VoceRapporto(it.int("id"), it.str("title"), it.strN("updated_at")) },
                Sorveglianza.da(w.optJSONObject("aircraft")), Sorveglianza.da(w.optJSONObject("hotspots")))
        }
    }
}

data class Evento(val data: String, val ora: String?, val fino: String?, val tipo: String, val titolo: String, val dettaglio: String, val link: String) {
    companion object { fun da(j: JSONObject) = Evento(j.str("date"), j.strN("time"), j.strN("until"), j.str("kind"), j.str("title"), j.str("detail"), j.str("link")) }
}

data class Pubblicazione(val id: Int, val tipo: String, val studio: String?, val riassunto: String, val didascalia: String, val stato: String, val errore: String?, val incerta: Boolean, val immagini: List<String>, val creata: String?, val decisa: String?) {
    companion object {
        fun da(j: JSONObject) = Pubblicazione(j.int("id"), j.str("kind"), j.strN("study_title"), j.str("summary"), j.str("caption"), j.str("status"), j.strN("error"), j.bool("uncertain"), j.arr("images").stringhe(), j.strN("created_at"), j.strN("decided_at"))
    }
}

data class PuntoSerie(val data: String, val valore: Double, val basso: Double?, val alto: Double?, val segno: Int)
data class Traccia(val metrica: String, val orbita: Int?, val punti: List<PuntoSerie>)
class SerieAperta(val nome: String, val kmq: Double, val sorvegliata: Boolean, val sensibilita: String, val tracce: List<Traccia>, val eventi: List<Pair<String, Boolean>>) {
    companion object {
        /** Metrica -> nome, che cosa misura, unita' (SeriesAnomaly::METRICS). */
        val METRICHE = mapOf("ndvi" to Triple("NDVI", "vigore della vegetazione", ""), "nbr" to Triple("NBR", "terreno bruciato", ""), "ndmi" to Triple("NDMI", "umidità della vegetazione", ""),
            "water" to Triple("Acqua", "parte dell'area coperta d'acqua", "%"), "vv" to Triple("Radar VV", "superfici ed edifici", "dB"), "vh" to Triple("Radar VH", "vegetazione e volumi", "dB"))
        fun da(j: JSONObject): SerieAperta {
            val s = j.obj("series")
            return SerieAperta(s.str("name"), s.dbl("km2"), s.bool("watch"), s.str("sensitivity", "normal"), j.arr("tracks").oggetti().map { t ->
                Traccia(t.str("metric"), t.intN("orbit"), t.arr("points").oggetti().map { PuntoSerie(it.str("date"), it.dbl("value"), it.dblN("low"), it.dblN("high"), it.int("sign")) })
            }, j.arr("events").oggetti().map { it.str("text") to it.bool("open") })
        }
    }
}

data class PassaggioFuturo(val satellite: String, val nome: String, val gruppo: String, val sensore: String, val gsd: Double?, val ora: String, val inclinazione: Double, val sole: Double?, val certezza: String) {
    companion object {
        fun da(j: JSONObject) = PassaggioFuturo(j.str("satellite"), j.str("name"), j.str("group"), j.str("sensor"), j.dblN("gsd"), j.str("time"), j.dbl("tilt"), j.dblN("sun"), j.str("certainty"))
    }
}

/** Un passaggio gia' avvenuto, da scaricare (ImageryCatalog). */
data class PassaggioCatalogo(val ora: String, val nuvole: Double?, val copertura: Double?, val satellite: String?, val orbita: Int?, val verso: String?) {
    companion object {
        fun da(j: JSONObject) = PassaggioCatalogo(j.str("datetime"), j.dblN("aoi_cloud"), j.dblN("aoi_coverage"), j.strN("platform"), j.intN("relative_orbit"), j.strN("orbit_state"))
    }
}

data class Aereo(val hex: String, val volo: String?, val matricola: String?, val tipo: String?, val descrizione: String?, val operatore: String?, val militare: Boolean, val aTerra: Boolean, val quotaM: Double?,
                 val quando: String?, val lat: Double?, val lon: Double?, val rotta: Double?, val velocita: Double?) {
    val nome get() = volo ?: matricola ?: hex.uppercase()
    companion object {
        fun da(j: JSONObject) = Aereo(j.str("hex"), j.strN("callsign")?.trim()?.ifEmpty { null }, j.strN("registration"), j.strN("type"), j.strN("description"), j.strN("operator"),
            j.optBoolean("military") || j.optInt("military") == 1, j.optBoolean("on_ground") || j.optBoolean("ground") || j.optInt("ground") == 1, j.dblN("altitude_m") ?: j.dblN("min_altitude_m"),
            j.strN("last_seen") ?: j.strN("date"), j.dblN("lat"), j.dblN("lon"), j.dblN("track"), j.dblN("speed_kmh"))
    }
}

data class LuogoCaldo(val p: Punto, val quanti: Int, val giorni: Int, val potenza: Double, val primo: String?, val ultimo: String?, val fiducia: String) {
    companion object { fun da(j: JSONObject) = LuogoCaldo(Punto(j.dbl("lat"), j.dbl("lon")), j.int("count"), j.int("days"), j.dbl("frp_mw"), j.strN("first"), j.strN("last"), j.str("confidence")) }
}

data class Nave(val p: Punto, val lunga: Double?, val larga: Double?, val fissa: Boolean, val vicinoRiva: Boolean)
class RicercaNavi(val area: String, val passaggio: String?, val bbox: Riquadro?, val riassunto: String, val radar: String?, val navi: List<Nave>) {
    companion object {
        fun da(o: JSONObject): RicercaNavi {
            val j = o.obj("scan")
            return RicercaNavi(j.str("area_name"), j.strN("pass_at"), riquadro(j, "bbox"), j.str("summary"), j.strN("radar_url"),
                j.arr("ships").oggetti().map { Nave(Punto(it.dbl("lat"), it.dbl("lon")), it.dblN("length_m"), it.dblN("width_m"), it.bool("fixed"), it.bool("near_shore")) })
        }
    }
}
