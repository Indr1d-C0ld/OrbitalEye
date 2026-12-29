package io.github.indr1dc0ld.orbitaleye

import android.Manifest
import android.app.KeyguardManager
import android.content.Intent
import android.content.pm.PackageManager
import android.hardware.biometrics.BiometricManager
import android.hardware.biometrics.BiometricPrompt
import android.os.Build
import android.os.Bundle
import android.os.CancellationSignal
import android.os.SystemClock
import android.view.WindowManager
import androidx.activity.ComponentActivity
import androidx.activity.SystemBarStyle
import androidx.activity.compose.BackHandler
import androidx.activity.compose.rememberLauncherForActivityResult
import androidx.activity.compose.setContent
import androidx.activity.enableEdgeToEdge
import androidx.activity.result.contract.ActivityResultContracts
import androidx.activity.viewModels
import androidx.compose.foundation.background
import androidx.compose.foundation.layout.*
import androidx.compose.foundation.rememberScrollState
import androidx.compose.foundation.text.KeyboardActions
import androidx.compose.foundation.text.KeyboardOptions
import androidx.compose.foundation.verticalScroll
import androidx.compose.material.icons.Icons
import androidx.compose.material.icons.outlined.*
import androidx.compose.material3.*
import androidx.compose.runtime.*
import androidx.compose.runtime.saveable.rememberSaveable
import androidx.compose.runtime.saveable.rememberSaveableStateHolder
import androidx.compose.ui.Alignment
import androidx.compose.ui.Modifier
import androidx.compose.ui.autofill.ContentType
import androidx.compose.ui.graphics.vector.ImageVector
import androidx.compose.ui.platform.LocalContext
import androidx.compose.ui.semantics.contentType
import androidx.compose.ui.semantics.semantics
import androidx.compose.ui.text.input.ImeAction
import androidx.compose.ui.text.input.KeyboardCapitalization
import androidx.compose.ui.text.input.KeyboardType
import androidx.compose.ui.text.input.PasswordVisualTransformation
import androidx.compose.ui.text.input.VisualTransformation
import androidx.compose.ui.unit.dp
import androidx.core.content.ContextCompat

class MainActivity : ComponentActivity() {
    private val vm: Modello by viewModels()
    private var uscita = 0L
    private val sblocca = registerForActivityResult(ActivityResultContracts.StartActivityForResult()) { if (it.resultCode == RESULT_OK) vm.bloccato = false }

    override fun onCreate(savedInstanceState: Bundle?) {
        super.onCreate(savedInstanceState)
        // Sempre icone chiare: il tema e' scuro anche quando il telefono non lo e'.
        enableEdgeToEdge(SystemBarStyle.dark(android.graphics.Color.TRANSPARENT), SystemBarStyle.dark(android.graphics.Color.TRANSPARENT))
        if (savedInstanceState == null) intent?.let { vm.intento(it) }
        setContent {
            // Con «nascondi», niente schermate e niente anteprima fra le app recenti.
            val nascondi = Preferenze.nascondi || (Preferenze.blocco && vm.collegato)
            LaunchedEffect(nascondi) { if (nascondi) window.addFlags(WindowManager.LayoutParams.FLAG_SECURE) else window.clearFlags(WindowManager.LayoutParams.FLAG_SECURE) }
            OrbitalEyeTema {
                Surface(Modifier.fillMaxSize(), color = Tinta.vuoto) {
                    when {
                        !vm.collegato -> Accesso(vm)
                        vm.bloccato -> Bloccata { chiediSblocco() }
                        else -> Impalcatura(vm)
                    }
                }
            }
        }
    }

    override fun onNewIntent(intent: Intent) { super.onNewIntent(intent); setIntent(intent); vm.intento(intent) }
    override fun onStart() {
        super.onStart()
        inPrimoPiano = true
        if (Preferenze.blocco && vm.collegato && uscita > 0 && SystemClock.elapsedRealtime() - uscita > 60_000) vm.bloccato = true
        vm.risveglio()
    }
    override fun onStop() { inPrimoPiano = false; uscita = SystemClock.elapsedRealtime(); vm.sospesa(); super.onStop() }

    private fun chiediSblocco() {
        val km = getSystemService(KeyguardManager::class.java)
        if (!km.isDeviceSecure) { vm.bloccato = false; vm.avviso("Il telefono non ha un blocco schermo: il blocco dell'app non protegge nulla."); return }
        if (Build.VERSION.SDK_INT >= 30) {
            BiometricPrompt.Builder(this).setTitle("OrbitalEye").setSubtitle("Sblocca per vedere gli studi")
                .setAllowedAuthenticators(BiometricManager.Authenticators.BIOMETRIC_WEAK or BiometricManager.Authenticators.DEVICE_CREDENTIAL).build()
                .authenticate(CancellationSignal(), mainExecutor, object : BiometricPrompt.AuthenticationCallback() {
                    override fun onAuthenticationSucceeded(r: BiometricPrompt.AuthenticationResult?) { vm.bloccato = false }
                })
        } else @Suppress("DEPRECATION") km.createConfirmDeviceCredentialIntent("OrbitalEye", "Sblocca per vedere gli studi")?.let { sblocca.launch(it) }
    }

    companion object { @Volatile var inPrimoPiano = false }
}

private val Scheda.icona: ImageVector get() = when (this) {
    Scheda.PLANCIA -> Icons.Outlined.Radar; Scheda.STUDI -> Icons.Outlined.FolderOpen; Scheda.MAPPA -> Icons.Outlined.Public
    Scheda.AVVISI -> Icons.Outlined.NotificationsNone; Scheda.ALTRO -> Icons.Outlined.MoreHoriz
}

/** Barra delle schede, messaggi, striscia dei lavori e contenuto. Oltre gli 840 dp le schede vanno di lato. */
@Composable
private fun Impalcatura(vm: Modello) {
    val messaggi = remember { SnackbarHostState() }
    LaunchedEffect(Unit) {
        for (a in vm.messaggi) {
            messaggi.currentSnackbarData?.dismiss()
            if (messaggi.showSnackbar(a.testo, a.azione, duration = if (a.azione == null) SnackbarDuration.Short else SnackbarDuration.Long) == SnackbarResult.ActionPerformed) a.esegui?.invoke()
        }
    }
    LaunchedEffect(Unit) { vm.panoramica.serve() }
    ChiediNotifiche()
    BackHandler(vm.pila.isNotEmpty() || vm.scheda != Scheda.PLANCIA) { vm.indietro() }
    val stati = rememberSaveableStateHolder()
    val nonLetti = vm.panoramica.dati?.nonLetti ?: 0
    BoxWithConstraints(Modifier.fillMaxSize().griglia()) {
        val cima = vm.pila.lastOrNull()
        // Col telefono girato l'altezza e' poca: davanti a un'immagine le schede si tolgono.
        val largo = maxWidth >= 840.dp && !(maxHeight < 480.dp && cima?.tipo in setOf("ripresa", "confronto", "scarica")); val barra = cima == null || largo
        Row(Modifier.fillMaxSize()) {
            if (largo) NavigationRail(containerColor = Tinta.pannello) {
                Spacer(Modifier.weight(1f))
                Scheda.entries.forEach { s ->
                    NavigationRailItem(vm.scheda == s && cima == null, { vm.vai(s) }, { IconaScheda(s, nonLetti) }, label = { Text(s.nome) },
                        colors = NavigationRailItemDefaults.colors(selectedIconColor = Tinta.ciano, selectedTextColor = Tinta.ciano, indicatorColor = Tinta.rilievo, unselectedIconColor = Tinta.tenue, unselectedTextColor = Tinta.tenue))
                }
                Spacer(Modifier.weight(1f))
            }
            // Il ritaglio della fotocamera a sinistra lo ha gia' scansato la barra laterale.
            Column(Modifier.weight(1f).then(if (largo) Modifier.consumeWindowInsets(WindowInsets.safeDrawing.only(WindowInsetsSides.Start)) else Modifier)
                .windowInsetsPadding(WindowInsets.safeDrawing.only(WindowInsetsSides.Horizontal))) {
                Box(Modifier.weight(1f).fillMaxWidth()) {
                    val chiave = cima?.chiave ?: vm.scheda.name
                    key(chiave) { stati.SaveableStateProvider(chiave) { Contenuto(vm, cima) } }
                    SnackbarHost(messaggi, Modifier.align(Alignment.BottomCenter).then(if (barra && !largo) Modifier else Modifier.navigationBarsPadding())) {
                        Snackbar(it, containerColor = Tinta.rilievo, contentColor = Tinta.testo, actionColor = Tinta.ciano)
                    }
                }
                if (cima?.tipo !in setOf("ripresa", "confronto", "lavori")) StrisciaLavori(vm, !barra || largo)
                if (barra && !largo) {
                    HorizontalDivider(color = Tinta.filoForte)
                    NavigationBar(containerColor = Tinta.pannello) {
                        Scheda.entries.forEach { s ->
                            NavigationBarItem(vm.scheda == s, { vm.vai(s) }, { IconaScheda(s, nonLetti) }, label = { Text(s.nome, maxLines = 1, style = MaterialTheme.typography.labelSmall) },
                                colors = NavigationBarItemDefaults.colors(selectedIconColor = Tinta.ciano, selectedTextColor = Tinta.ciano, indicatorColor = Tinta.rilievo, unselectedIconColor = Tinta.tenue, unselectedTextColor = Tinta.tenue))
                        }
                    }
                }
            }
        }
    }
}

/** Un lavoro in corso si vede da ogni schermata, col suo avanzamento. */
@Composable
private fun StrisciaLavori(vm: Modello, inFondo: Boolean) {
    val attivi = vm.attivi; val l = attivi.firstOrNull() ?: return
    Column(Modifier.fillMaxWidth().background(Tinta.pannelloAlto).then(if (inFondo) Modifier.navigationBarsPadding() else Modifier)) {
        LinearProgressIndicator({ l.avanzamento / 100f }, Modifier.fillMaxWidth().height(2.dp), color = Tinta.ciano, trackColor = Tinta.filo, drawStopIndicator = {})
        Row(Modifier.fillMaxWidth().padding(start = 16.dp, end = 4.dp), verticalAlignment = Alignment.CenterVertically) {
            Text((if (attivi.size > 1) "${attivi.size} lavori · " else "") + l.nome + " · " + l.messaggio, Modifier.weight(1f), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue, maxLines = 2)
            TextButton({ vm.apri("lavori") }) { Text("Vedi") }
        }
    }
}

/** Il permesso delle notifiche si chiede una volta sola, la prima volta che si entra. */
@Composable
private fun ChiediNotifiche() {
    if (Build.VERSION.SDK_INT < 33) return
    val ctx = LocalContext.current
    val chiedi = rememberLauncherForActivityResult(ActivityResultContracts.RequestPermission()) { }
    LaunchedEffect(Unit) {
        if (Preferenze.si(ctx, "chiesto", false)) return@LaunchedEffect
        Preferenze.metti(ctx, "chiesto", true)
        if (ContextCompat.checkSelfPermission(ctx, Manifest.permission.POST_NOTIFICATIONS) != PackageManager.PERMISSION_GRANTED) chiedi.launch(Manifest.permission.POST_NOTIFICATIONS)
    }
}

@Composable
private fun IconaScheda(s: Scheda, nonLetti: Int) {
    BadgedBox({ if (s == Scheda.AVVISI && nonLetti > 0) Badge(containerColor = Tinta.magenta, contentColor = Tinta.vuoto) { Text(if (nonLetti > 99) "99+" else "$nonLetti") } }) { Icon(s.icona, null) }
}

@Composable
private fun Contenuto(vm: Modello, s: Schermata?) {
    val pieno = s?.tipo in setOf("ripresa", "confronto", "scarica", "navi", "aerei", "calore") || (s == null && vm.scheda == Scheda.MAPPA)
    Box(Modifier.fillMaxSize(), Alignment.TopCenter) {
        Box((if (pieno) Modifier else Modifier.widthIn(max = 900.dp)).fillMaxSize()) {
            when (s?.tipo) {
                null -> when (vm.scheda) {
                    Scheda.PLANCIA -> SchermataPlancia(vm)
                    Scheda.STUDI -> SchermataStudi(vm)
                    Scheda.MAPPA -> SchermataMappa(vm)
                    Scheda.AVVISI -> SchermataAvvisi(vm)
                    Scheda.ALTRO -> SchermataAltro(vm)
                }
                "studio" -> SchermataStudio(vm, s.id)
                "ripresa" -> SchermataRipresa(vm, s.id)
                "confronto" -> SchermataConfronto(vm, s.id)
                "scarica" -> SchermataScarica(vm, s.id)
                "nuovo" -> SchermataNuovoStudio(vm, s.extra)
                "importa" -> SchermataImporta(vm)
                "passaggi" -> SchermataPassaggi(vm, s.id)
                "aerei" -> SchermataAerei(vm, s.id)
                "calore" -> SchermataCalore(vm, s.id)
                "cercanavi" -> SchermataCercaNavi(vm, s.id)
                "navi" -> SchermataNavi(vm, s.id)
                "serie" -> SchermataSerie(vm, s.id)
                "animazione" -> SchermataAnimazione(vm, s.id, s.extra)
                "rapporto" -> SchermataRapporto(vm, s.id, s.extra)
                "pubblicazioni" -> SchermataPubblicazioni(vm)
                "biblioteca" -> SchermataBiblioteca(vm)
                "sorveglianze" -> SchermataSorveglianze(vm)
                "lavori" -> SchermataLavori(vm)
                "impostazioni" -> SchermataImpostazioni(vm)
                else -> Vuoto("Schermata sconosciuta")
            }
        }
    }
}

@Composable
private fun Bloccata(sblocca: () -> Unit) {
    LaunchedEffect(Unit) { sblocca() }
    Column(Modifier.fillMaxSize().griglia().padding(32.dp), Arrangement.Center, Alignment.CenterHorizontally) {
        Icon(Icons.Outlined.Lock, null, Modifier.size(48.dp), tint = Tinta.ciano)
        Text("OrbitalEye è bloccata", Modifier.padding(vertical = 20.dp), style = MaterialTheme.typography.headlineSmall)
        Tasto("Sblocca", icona = Icons.Outlined.Fingerprint, pieno = true, onClick = sblocca)
    }
}

/** L'accesso: indirizzo della piattaforma, utente e password. La password va al server e non resta sul telefono. */
@Composable
private fun Accesso(vm: Modello) {
    val ctx = LocalContext.current
    var server by rememberSaveable { mutableStateOf(Preferenze.server(ctx)) }
    var utente by rememberSaveable { mutableStateOf(Preferenze.utente(ctx)) }
    var password by remember { mutableStateOf("") }
    var mostra by remember { mutableStateOf(false) }
    val inCorso = vm.accesso == ""
    val pronto = server.isNotBlank() && utente.isNotBlank() && password.isNotEmpty() && !inCorso
    val entra = { if (pronto) vm.accedi(server, utente, password) }
    Box(Modifier.fillMaxSize().griglia().safeDrawingPadding().imePadding().verticalScroll(rememberScrollState()), Alignment.Center) {
        Pannello(Modifier.padding(20.dp).widthIn(max = 460.dp), interno = 20.dp, bordo = Tinta.filoForte) {
            Row(verticalAlignment = Alignment.CenterVertically) {
                Icon(Icons.Outlined.Radar, null, Modifier.size(34.dp), tint = Tinta.ciano); Spacer(Modifier.width(12.dp))
                Text("OrbitalEye", style = MaterialTheme.typography.headlineLarge)
            }
            Text("Entra con l'utente della tua piattaforma.", Modifier.padding(top = 8.dp, bottom = 16.dp), color = Tinta.tenue)
            Campo(server, { server = it }, "Indirizzo", aiuto = "Per esempio https://esempio.org/orbitaleye", tastiera = KeyboardOptions(KeyboardCapitalization.None, autoCorrectEnabled = false, keyboardType = KeyboardType.Uri, imeAction = ImeAction.Next))
            Spacer(Modifier.height(8.dp))
            Campo(utente, { utente = it }, "Utente", Modifier.semantics { contentType = ContentType.Username }, tastiera = KeyboardOptions(KeyboardCapitalization.None, autoCorrectEnabled = false, keyboardType = KeyboardType.Text, imeAction = ImeAction.Next))
            Spacer(Modifier.height(8.dp))
            Campo(password, { password = it }, "Password", Modifier.semantics { contentType = ContentType.Password }, tastiera = KeyboardOptions(KeyboardCapitalization.None, autoCorrectEnabled = false, keyboardType = KeyboardType.Password, imeAction = ImeAction.Go),
                azioni = KeyboardActions(onGo = { entra() }), trasforma = if (mostra) VisualTransformation.None else PasswordVisualTransformation(),
                coda = { Icona(if (mostra) Icons.Outlined.VisibilityOff else Icons.Outlined.Visibility, if (mostra) "Nascondi la password" else "Mostra la password") { mostra = !mostra } })
            vm.accesso?.takeIf { it.isNotEmpty() }?.let { Text(it, Modifier.padding(top = 12.dp), color = Tinta.pericolo) }
            Spacer(Modifier.height(18.dp))
            Tasto(if (inCorso) "Un momento…" else "Entra", Modifier.fillMaxWidth(), pieno = true, attivo = pronto) { entra() }
            Text("La password non resta sul telefono: il server rilascia una chiave per questo dispositivo, che puoi revocare da Impostazioni → Dispositivi collegati.",
                Modifier.padding(top = 14.dp), style = MaterialTheme.typography.bodySmall, color = Tinta.tenue)
        }
    }
}
