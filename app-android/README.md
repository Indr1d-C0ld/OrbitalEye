# OrbitalEye per Android

App nativa per la propria installazione di [OrbitalEye](../README.md): studi, riprese,
confronti, serie Sentinel, passaggi, aerei, navi e avvisi, con lo stesso utente del sito.
Il lavoro pesante resta sul server; dal telefono si guarda, si misura, si verifica, si
lancia e si viene avvisati.

![Plancia, ripresa con gli aerei rilevati, confronto a tendina](schermate/telefono.webp)

Kotlin e Jetpack Compose, Android 9 o successivo, circa 4 MB. Niente Firebase, niente
statistiche, niente pubblicità. L'app parla con l'indirizzo che le si dà; la sola
eccezione è lo sfondo delle mappe, che arriva da Esri come sul sito.

## Che cosa fa

**Plancia** — quanti studi, riprese e confronti ci sono, gli avvisi da leggere, i lavori
in corso, e ciò che non va: pianificazioni ferme, motore di analisi spento, file di
custodia alterati.

**Ripresa** — immagine a piena risoluzione con zoom e spostamento, oggetti rilevati con
misure e tipi compatibili, da confermare, scartare o correggere con un tocco.
Misure, riquadri, aree e linee si disegnano col dito e si salvano sul server. Un tocco
lungo dà le coordinate del punto, da copiare o aprire in un'altra app di mappe. Per
Sentinel-2 ci sono le viste spettrali, ognuna con la spiegazione dei suoi colori.

**Confronto** — due riprese scelte dall'elenco e confrontate sul server; poi tendina,
dissolvenza o lampeggio, le mappe dei cambiamenti, le zone una per una, gli oggetti
comparsi, spariti e rimasti. Se l'allineamento è incerto lo dice prima dei numeri.

![Serie Sentinel, terreno bruciato, prossimi passaggi](schermate/sentinel.webp)

**Fonti** — quando passeranno i satelliti, da mettere nel calendario; chi vola adesso
sopra l'area e il registro di chi è passato; punti di calore; navi dal radar; serie
Sentinel con la fascia attesa e le anomalie. I nominativi degli aerei si mostrano come
sono trasmessi, anche quando sono anomali.

**Nuove riprese** — area disegnata sulla mappa, o un punto in gradi, UTM, MGRS, da un link
o da un luogo; ricerca dei passaggi Copernicus con le nuvole sull'area, versioni storiche
Esri, fonti personali. Una foto della galleria o un'immagine condivisa da un'altra app
diventa una ripresa; un indirizzo `geo:` o un testo con coordinate si apre sulla mappa.

**Avvisi** — un controllo periodico (15 minuti, mezz'ora, un'ora o tre) chiede al server
solo se c'è qualcosa di nuovo. Nella tendina c'è «Letto», che segna quell'avviso anche sul
server. Sulla schermata bloccata si legge che c'è qualcosa, non che cosa né dove. Si può
essere avvisati anche quando finisce un lavoro lungo avviato dal telefono.

**Senza rete** — ciò che si è già visto resta leggibile, con una fascia che dice di quando
è la copia; «Tieni sul telefono» conserva uno studio intero.

**Telefono girato e tablet** — accanto alle immagini i comandi passano di fianco, sugli
schermi larghi le schede vanno di lato.

![Confronto col telefono girato](schermate/girato.webp)

**Restano sul sito** le regolazioni fini dei filtri, l'import di GeoTIFF e archivi di
tasselli, la scrittura dei rapporti (dall'app si leggono e si condividono), nuove serie e
mappe dei danni, le impostazioni della piattaforma.

## Installare

1. Scaricare `OrbitalEye-Android-<versione>.apk` dalle
   [release](https://github.com/Indr1d-C0ld/OrbitalEye/releases) e aprirlo, consentendo
   l'installazione da quella fonte se Android lo chiede.
2. Al primo avvio scrivere l'indirizzo della propria piattaforma
   (`https://esempio.org/orbitaleye`), poi utente e password.

Chi preferisce la [compila da sé](#compilare), con una chiave propria. Un APK senza
l'indirizzo del server, da dare ad altri, si ottiene con `./compila.sh --pubblica`.

## Che cosa serve sul server

La versione di OrbitalEye che contiene questa cartella: le [API per le app](../README.md#api-per-le-app)
e la tabella dei dispositivi si attivano da sole al primo accesso dopo l'aggiornamento.

**HTTPS** è obbligatorio: l'app rifiuta gli indirizzi in chiaro. Fa eccezione la macchina di
sviluppo vista dall'emulatore, `10.0.2.2`.

## Accesso e riservatezza

- La password va al server e non resta sul telefono. Il server rilascia una chiave casuale
  per quel dispositivo e ne conserva solo l'impronta. Vale lo stesso limite di tentativi del
  sito.
- Sul telefono la chiave è cifrata dall'Android Keystore ed è esclusa dai backup.
- Decade dopo 90 giorni senza uso, o cambiando la password. Si revoca da **Impostazioni →
  Dispositivi collegati**, sul sito o nell'app.
- **Blocca l'app** chiede l'impronta o il codice del telefono all'apertura e dopo un minuto
  in secondo piano. **Nascondi il contenuto** toglie schermate e anteprime fra le app recenti.
- La posizione si legge solo toccando «La mia posizione» sulla mappa: non si salva e non va
  al server.
- Lo sfondo delle mappe arriva da Esri, che vede l'indirizzo di rete e le zone guardate.
  Studi, riprese e avvisi passano solo dal proprio server.

## Compilare

Servono JDK 21 e Android SDK (piattaforma API 37). Chiave di firma e indirizzo del server
stanno fuori dal repository, in `~/.config/orbitaleye-android/`.

```bash
./compila.sh --chiave     # la prima volta: crea la chiave; farne una copia al sicuro
./compila.sh              # dist/OrbitalEye-Android-<versione>.apk
```

| File | Contenuto |
|---|---|
| `Geo.kt` | coordinate, MGRS, UTM, misure sul terreno, posizione sull'immagine |
| `Base.kt`, `Dati.kt` | formati, preferenze, modelli delle risposte |
| `Api.kt` | chiave cifrata, copie per l'uso senza rete, chiamate |
| `Modello.kt` | stato dell'app, navigazione, lavori in corso |
| `Tema.kt`, `Ui.kt` | colori e componenti comuni |
| `Gesti.kt`, `Visore.kt`, `Mappa.kt` | zoom e disegno, immagini a tasselli, mappa |
| `Schermat*.kt` | le schermate |
| `Sentinella.kt` | controllo periodico e notifiche |

## Prove

`./gradlew testDebugUnitTest`: coordinate e misure confrontate con valori calcolati a parte,
formati, lettura delle risposte del server. Le API hanno le loro prove in
`webapp/tests/ApiTest.php`.

## Licenze

GPL-3.0 come il resto del progetto. Orbitron e Share Tech Mono sono distribuiti con la SIL
Open Font License ([licenze/](licenze/)). Schermate: immagini NAIP (USDA, pubblico dominio) e
dati Copernicus Sentinel 2025-2026 modificati.
