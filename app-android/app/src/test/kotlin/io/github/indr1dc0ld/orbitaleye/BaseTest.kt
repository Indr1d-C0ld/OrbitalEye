package io.github.indr1dc0ld.orbitaleye

import org.json.JSONObject
import org.junit.Assert.*
import org.junit.Test
import java.time.Instant
import java.time.ZoneOffset

class BaseTest {
    @Test fun `indirizzo del server`() {
        assertEquals("https://esempio.org/orbitaleye", normalizzaServer(" esempio.org/orbitaleye/ "))
        assertEquals("https://esempio.org/orbitaleye", normalizzaServer("https://esempio.org/orbitaleye/login.php?x=1#a"))
        assertEquals("http://10.0.2.2:8990/orbitaleye", normalizzaServer("http://10.0.2.2:8990/orbitaleye"))
        assertEquals("https://esempio.org", normalizzaServer("https://esempio.org"))
        listOf("", "  ", "ftp://esempio.org", "javascript:alert(1)", "https://u:p@esempio.org/x", "https://").forEach { assertNull(it, normalizzaServer(it)) }
    }

    @Test fun `istanti del server sono UTC in tutte e due le scritture`() {
        val i = Instant.parse("2026-12-24T08:30:38Z")
        assertEquals(i, istante("2026-12-24T08:30:38Z")); assertEquals(i, istante("2026-12-24 08:30:38"))
        assertNull(istante(null)); assertNull(istante("2026-12-24")); assertNull(istante("non una data qualsiasi"))
    }

    @Test fun `quando si legge come una persona lo direbbe`() {
        val ora = Instant.parse("2026-12-29T12:00:00Z")
        fun q(s: String) = quando(Instant.parse(s), ora, ZoneOffset.UTC)
        assertEquals("08:05", q("2026-12-29T08:05:00Z")); assertEquals("ieri 23:59", q("2026-12-28T23:59:00Z"))
        assertEquals("21 dic 14:40", q("2026-12-21T14:40:00Z")); assertEquals("21/12/2025", q("2025-12-21T14:40:00Z"))
        assertEquals("24/06/2018", data("2018-06-24")); assertEquals("data ignota", data(null)); assertEquals("estate 2018", data("estate 2018"))
    }

    @Test fun `numeri e conteggi in italiano`() {
        assertEquals("12.345", numero(12345)); assertEquals("0,5", decimale(.5)); assertEquals("3,4%", percento(.034)); assertEquals("42%", percento(.42)); assertEquals("n/d", percento(null))
        assertEquals("1 ripresa", quanti(1, "ripresa", "riprese")); assertEquals("1.200 riprese", quanti(1200, "ripresa", "riprese"))
        assertEquals("3 aerei, 1 veicolo piccolo", conteggi(linkedMapOf("plane" to "3", "ship" to "0", "small vehicle" to "1")))
    }

    @Test fun `i campi mancanti o nulli non diventano la parola null`() {
        val o = JSONObject("""{"a":null,"b":"","c":"x","n":null,"m":[],"p":{"k":2}}""")
        assertNull(o.strN("a")); assertNull(o.strN("b")); assertEquals("x", o.strN("c")); assertEquals("", o.str("a")); assertNull(o.intN("n")); assertNull(o.dblN("z"))
        assertTrue(o.mappa("m").isEmpty()); assertEquals("2", o.mappa("p")["k"])
        assertTrue(j("x" to null).isNull("x")); assertEquals(2, j("x" to listOf(1, 2)).arr("x").length())
    }

    @Test fun `collegamenti della cronologia`() {
        assertEquals("ripresa" to 5, daCollegamento("analyze_capture.php?id=5"))
        assertEquals("confronto" to 7, daCollegamento("study.php?id=1&comparison=7"))
        assertEquals("aerei" to 4, daCollegamento("sources.php?id=4#aerei")); assertNull(daCollegamento("study.php?id=1"))
    }

    @Test fun `una schermata si ritrova dopo la chiusura`() {
        val s = Schermata("nuovo", 0, "16.0,41.0,16.1,41.1"); assertEquals(s, Schermata.da(s.chiave))
        assertEquals(Schermata("rapporto", 3, "Titolo: con due punti"), Schermata.da("rapporto:3:Titolo: con due punti")); assertNull(Schermata.da("rotta"))
        assertEquals(Riquadro(16.0, 41.0, 16.1, 41.1), daTesto("16.0,41.0,16.1,41.1")); assertNull(daTesto("16.1,41.0,16.0,41.1")); assertNull(daTesto(""))
    }
}
