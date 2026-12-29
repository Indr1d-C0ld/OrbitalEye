package io.github.indr1dc0ld.orbitaleye

import org.junit.Assert.assertEquals
import org.junit.Assert.assertNotNull
import org.junit.Assert.assertNull
import org.junit.Assert.assertTrue
import org.junit.Test

/** Gli stessi punti di webapp/tests/coords.test.js: telefono e sito devono leggere le stesse coordinate. */
class GeoTest {
    private fun punto(t: String, lat: Double, lon: Double, tol: Double = 1e-5) {
        val p = Geo.leggi(t)
        assertNotNull("non letto: $t", p)
        assertEquals("$t lat", lat, p!!.lat, tol); assertEquals("$t lon", lon, p.lon, tol)
    }

    @Test fun gradiDecimali() {
        listOf("41.0077, 16.0129", "41,0077, 16,0129", "41,0077 16,0129", "41.0077 16.0129", "41.0077;16.0129", "41,0077,16,0129", "N41.0077 E16.0129",
            "41.0077N 16.0129E", "16.0129E 41.0077N", "lat: 41.0077 lon: 16.0129").forEach { punto(it, 41.0077, 16.0129) }
        punto("-33.8688, 151.2093", -33.8688, 151.2093)
        punto("33.8688S 151.2093E", -33.8688, 151.2093)
        punto("40.4461 N, 79.9822 O", 40.4461, -79.9822)
    }

    @Test fun gradiPrimiSecondi() {
        listOf("41°00'27.6\"N 16°00'46.4\"E", "N 41° 00′ 27.6″, E 16° 00′ 46.4″", "41 00 27.6 N 16 00 46.4 E", "41º00'27.6''N, 16º00'46.4''E").forEach { punto(it, 41.007667, 16.012889) }
        punto("41°00.46'N 16°00.7733'E", 41.007667, 16.012889)
        punto("40°26'46\"N 79°58'56\"W", 40.446111, -79.982222)
        assertNull("primi oltre 60", Geo.leggi("41°75'N 16°00'E"))
    }

    @Test fun utmMgrs() {
        punto("18SUJ2348306479", 38.8895, -77.0352, 2e-4)
        punto("18S UJ 23483 06479", 38.8895, -77.0352, 2e-4)
        punto("31U DQ 48251 11932", 48.8583, 2.2945, 2e-4)
        punto("31U 448252 5411933", 48.8583, 2.2945, 2e-4)
        punto("33T 585000 4540000", 41.0068, 16.0108, 1e-3)
        punto("56S 334369 6250948", -33.8688, 151.2093, 1e-3)
        assertNull(Geo.leggi("61S 495000 4140000"))
    }

    @Test fun link() {
        punto("https://www.google.com/maps/place/X/@41.0011,16.0223,15z/data=!3m1!4b1!4m6!3m5!1s0x0:0x0!8m2!3d41.0077!4d16.0129", 41.0077, 16.0129)
        punto("Guarda qui: https://www.google.com/maps/@41.0011,16.0223,15z", 41.0011, 16.0223)
        punto("https://maps.google.com/?q=41.0077,16.0129", 41.0077, 16.0129)
        punto("https://www.openstreetmap.org/?mlat=41.0077&mlon=16.0129#map=15/41.00/16.01", 41.0077, 16.0129)
        punto("https://www.openstreetmap.org/#map=15/41.0077/16.0129", 41.0077, 16.0129)
        punto("geo:41.0077,16.0129", 41.0077, 16.0129)
        punto("geo:0,0?q=41.0077,16.0129(Qui)", 41.0077, 16.0129)
        assertNull(Geo.leggi("https://example.com/nulla")); assertNull(Geo.leggi("Roma")); assertNull(Geo.leggi(""))
    }

    @Test fun andataERitorno() {
        for (lat in listOf(-79.5, -45.2, -0.3, 0.2, 41.0, 60.5, 78.2, 83.5)) for (lon in listOf(-179.9, -77.03, 0.5, 5.5, 16.0, 151.2)) {
            val p = Punto(lat, lon); val m = Geo.leggi(Geo.mgrs(p)!!)
            assertNotNull("$p ${Geo.mgrs(p)}", m)
            assertTrue("$p -> ${Geo.mgrs(p)} -> $m", Geo.distanza(p, m!!) < 1.5)
            assertTrue(Geo.distanza(p, Geo.leggi(Geo.dms(p))!!) < 4)
        }
        assertEquals("90°00'00.0\"N 0°00'00.0\"E", Geo.dms(Punto(89.9999999, 0.0)))
        assertNull(Geo.mgrs(Punto(85.0, 0.0)))
    }

    @Test fun affineDellImmagine() {
        // Un rettangolo e uno ruotato: tornare indietro da' la stessa frazione.
        for (k in listOf(doubleArrayOf(16.0, .01, 0.0, 41.01, 0.0, -.01), doubleArrayOf(16.0, .008, .003, 41.01, -.002, -.007))) {
            val a = Affine(k); val (x, y) = a.frazione(a.punto(.25, .7))!!
            assertEquals(.25, x, 1e-9); assertEquals(.7, y, 1e-9)
        }
        assertEquals(Punto(41.01, 16.0), Affine(doubleArrayOf(16.0, .01, 0.0, 41.01, 0.0, -.01)).punto(0.0, 0.0))
    }

    @Test fun misure() {
        assertEquals(111195.0, Geo.distanza(Punto(0.0, 0.0), Punto(1.0, 0.0)), 5.0)
        assertEquals(90.0, Geo.azimut(Punto(0.0, 0.0), Punto(0.0, 1.0)), 1e-6); assertEquals("E", Geo.rosa(90.0)); assertEquals("N", Geo.rosa(355.0))
        assertEquals(5000.0, Geo.area(listOf(0.0 to 0.0, 1.0 to 0.0, 1.0 to .5, 0.0 to .5), 100.0, 100.0), 1e-6)
        assertEquals("9,5 m", Geo.metri(9.5)); assertEquals("1,50 km", Geo.metri(1500.0)); assertEquals("2,11 ha", Geo.superficie(21126.2))
    }

    @Test fun mercatoreERiquadri() {
        for (l in listOf(-80.0, -10.0, 0.0, 45.0, 84.0)) assertEquals(l, Geo.latDi(Geo.mercY(l)), 1e-9)
        val r = Riquadro.attorno(Punto(41.0, 16.0), 2000.0)
        assertEquals(2000.0, r.larghezzaM, 2.0); assertEquals(2000.0, r.altezzaM, 2.0); assertTrue(r.valido && Punto(41.0, 16.0) in r)
        assertTrue(Riquadro.attorno(Punto(89.9999, 179.9999), 5000.0).valido)
    }
}
