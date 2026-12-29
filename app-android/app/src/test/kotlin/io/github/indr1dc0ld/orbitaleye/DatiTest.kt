package io.github.indr1dc0ld.orbitaleye

import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test

/** Le risposte del server, su un'area inventata: stessa forma di webapp/src/ApiView.php. */
class DatiTest {
    private val ripresa = """{"id":5,"study_id":2,"label":"Prova","source":"sentinelhub","source_label":"Sentinel-2","date":"2026-06-24","date_label":"24/06/2026","detail":"","credit":"Copernicus",
        "width":1000,"height":500,"ratio":1.5,"mpp":[3.0,4.0],"resolution_m":3.46,"affine":[16.0,0.1,0,41.1,0,-0.1],"pass":{"datetime":"2026-06-24T09:50:31Z","platform":"Sentinel-2B","cloud":0.12},
        "derived_from":null,"counts":[],"url":"media.php?path=a","thumb":"media.php?path=b"}"""

    @Test fun `una ripresa con le sue coordinate`() {
        val r = Ripresa.da(JSONObject(ripresa))
        assertEquals(1.5f, r.rapporto); assertEquals(3000.0 to 2000.0, r.terra); assertEquals("Sentinel-2B", r.satellite); assertTrue(r.conteggi!!.isEmpty())
        val c = r.affine!!.punto(.5, .5); assertEquals(41.05, c.lat, 1e-9); assertEquals(16.05, c.lon, 1e-9)
    }

    @Test fun `una ripresa senza coordinate ne' passaggio`() {
        val r = Ripresa.da(JSONObject("""{"id":1,"study_id":1,"label":"x","source":"upload","width":10,"height":10,"ratio":0,"mpp":null,"affine":null,"pass":null,"counts":null,"url":"u","thumb":"t"}"""))
        assertNull(r.terra); assertNull(r.affine); assertNull(r.passaggio); assertNull(r.conteggi); assertEquals(1f, r.rapporto)
    }

    @Test fun `annotazioni nelle quattro forme, andata e ritorno`() {
        val punti = listOf(.1 to .2, .5 to .2, .5 to .6, .1 to .6)
        mapOf("rect" to punti, "polygon" to punti.take(3), "polyline" to punti.take(3), "measure" to punti.take(2)).forEach { (tipo, p) ->
            val a = Annotazione.da(j("id" to 1, "shape_type" to tipo, "coords" to Annotazione.coordinate(tipo, p), "color" to "#ffb020", "label" to null))!!
            assertEquals(tipo, p.size, a.punti.size)
            p.zip(a.punti).forEach { (x, y) -> assertEquals(x.first, y.first, 1e-9); assertEquals(x.second, y.second, 1e-9) }
            assertNull(a.nome)
        }
        assertNull(Annotazione.da(JSONObject("""{"id":1,"shape_type":"polygon","coords":[]}""")))
    }

    private fun oggetto(x: Double, y: Double, r: Double) = Oggetto.da(j("n" to 1, "class" to "plane", "label" to "aereo", "confidence" to .8, "center" to listOf(x, y),
        "polygon" to listOf(listOf(x - r, y - r), listOf(x + r, y - r), listOf(x + r, y + r), listOf(x - r, y + r)).map { org.json.JSONArray(it) }))
    private fun verifica(id: Int, x: Double, y: Double, r: Double) = Verifica.da(j("id" to id, "verdict" to "confirmed", "class" to "plane", "center_x" to x, "center_y" to y, "radius" to r, "polygon_json" to "[[0.1,0.1],[0.2,0.1],[0.2,0.2]]"))

    @Test fun `la verifica segue l'oggetto con la regola del server`() {
        val o = oggetto(.5, .5, .02)
        assertEquals(2, verificaDi(o, listOf(verifica(1, .6, .5, .02), verifica(2, .505, .5, .02)))!!.id)
        assertNull("troppo lontana", verificaDi(o, listOf(verifica(1, .513, .5, .02))))
        assertNull("troppo grande", verificaDi(o, listOf(verifica(1, .5, .5, .06))))
        assertEquals("la forma arriva anche come testo", 3, verifica(1, .1, .1, .1).forma.size)
    }

    @Test fun `aerei dal vivo e dal registro`() {
        val vivo = Aereo.da(JSONObject("""{"hex":"abc123","callsign":"PROVA1  ","on_ground":true,"altitude_m":null,"speed_kmh":12.5,"track":90,"lat":41.0,"lon":16.0,"military":false}"""))
        assertTrue(vivo.aTerra); assertEquals("PROVA1", vivo.nome); assertEquals(90.0, vivo.rotta!!, 0.0)
        // Un nominativo anomalo e' un'informazione: si mostra com'e' trasmesso.
        assertEquals("@@@@@@@@", Aereo.da(JSONObject("""{"hex":"abc123","callsign":"@@@@@@@@","registration":"I-PROV"}""")).nome)
        val reg = Aereo.da(JSONObject("""{"hex":"abc123","callsign":"","registration":null,"ground":0,"military":1,"min_altitude_m":3000,"last_seen":"2026-12-24 08:30:38"}"""))
        assertFalse(reg.aTerra); assertTrue(reg.militare); assertEquals("ABC123", reg.nome); assertEquals(3000.0, reg.quotaM!!, 0.0)
    }

    @Test fun `la panoramica legge fonti e lavori`() {
        val p = Panoramica.da(JSONObject("""{"counts":{"studies":6},"unread_alerts":2,"engine_online":true,"schedules_stalled_since":null,"jobs":[{"id":3,"type":"compare","status":"running","progress":40,"message":"x","params":[]}],
            "sources":{"copernicus":true,"firms":false,"telegram":false,"tiles":[{"id":"t1","name":"Mia","host":"h","needs_date":true,"max_zoom":19}]}}"""))
        assertEquals(6, p.studi); assertTrue(p.copernicus); assertFalse(p.firms); assertTrue(p.tasselli.single().vuoleData); assertNull(p.fermeDal)
        assertTrue(p.lavori.single().attivo); assertEquals("Confronto", p.lavori.single().nome)
    }

    @Test fun `ogni lavoro finito porta al suo risultato`() {
        fun l(tipo: String, r: String, p: String = "{}") = Lavoro.da(JSONObject("""{"id":1,"type":"$tipo","status":"done","study_id":9,"result":$r,"params":$p}"""))
        assertEquals("ripresa" to 4, arrivoDi(l("fetch", """{"capture_id":4}"""))); assertEquals("confronto" to 8, arrivoDi(l("compare", """{"comparison_id":8}""")))
        assertEquals("ripresa" to 5, arrivoDi(l("detect", """{"detection":{}}""", """{"capture_id":5}"""))); assertEquals("navi" to 2, arrivoDi(l("ships", """{"scan_id":2}""")))
        assertEquals("serie" to 3, arrivoDi(l("series", """{"series_id":3,"new_points":0}"""))); assertEquals("studio" to 9, arrivoDi(l("damage", """{"damage_id":1}""")))
        assertNull(arrivoDi(l("fetch", "null")))
    }

    @Test fun `un punto dentro o fuori da un contorno`() {
        val l = listOf(.0 to .0, 1.0 to .0, 1.0 to .5, .5 to .5, .5 to 1.0, .0 to 1.0)
        assertTrue(dentroPoligono(l, .2 to .8)); assertTrue(dentroPoligono(l, .8 to .2)); assertFalse(dentroPoligono(l, .8 to .8))
    }
}
