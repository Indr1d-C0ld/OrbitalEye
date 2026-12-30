# ◈ OrbitalEye

**Piattaforma self-hosted per l'analisi comparativa di immagini satellitari** — allineamento automatico, rilevamento dei cambiamenti nel tempo con filtri anti-rumore, riconoscimento di velivoli, navi e veicoli con misure e identificazione del tipo, incrocio con aerei, navi, punti di calore e passaggi dei satelliti, animazioni e rapporti di analisi, con un'interfaccia ispirata alle console di analisi/intelligence.

Dal telefono si usa con la sua [app per Android](#app-per-android).

Pensata per essere installata ed eseguita su un proprio server (VPS, homelab, NAS), senza dipendere da servizi cloud di terze parti per l'elaborazione.

![License: GPL v3](https://img.shields.io/badge/License-GPLv3-blue.svg) [![CI](https://github.com/Indr1d-C0ld/OrbitalEye/actions/workflows/ci.yml/badge.svg)](https://github.com/Indr1d-C0ld/OrbitalEye/actions/workflows/ci.yml)

![Lo stesso piazzale dell'aeroporto di Roswell il 24 giugno 2018, quasi vuoto, e il 22 maggio 2020, con oltre cento aerei di linea parcheggiati](docs/img/prima-dopo.jpg)

---

## Indice

- [Cos'è OrbitalEye](#cosè-orbitaleye)
- [Schermate](#schermate)
- [App per Android](#app-per-android)
- [Caratteristiche](#caratteristiche)
- [Architettura](#architettura)
- [Fonti immagini e note legali](#fonti-immagini-e-note-legali)
- [Requisiti](#requisiti)
- [Installazione](#installazione)
- [Primo avvio](#primo-avvio)
- [Guida all'uso](#guida-alluso)
- [Configurazione avanzata](#configurazione-avanzata)
- [Sicurezza](#sicurezza)
- [Struttura del progetto](#struttura-del-progetto)
- [Librerie e servizi di terze parti](#librerie-e-servizi-di-terze-parti)
- [Stato del progetto](#stato-del-progetto)
- [Licenza](#licenza)

---

## Cos'è OrbitalEye

OrbitalEye confronta due riprese satellitari della stessa area geografica scattate in momenti diversi e ne evidenzia automaticamente le differenze: nuove costruzioni, variazioni del territorio, cambi di uso del suolo, movimenti di grandi strutture. È pensato per chi vuole condurre questo tipo di analisi in autonomia — ricercatori, giornalisti investigativi, analisti OSINT, urbanisti, ambientalisti, appassionati di osservazione della Terra — senza dover dipendere da piattaforme SaaS chiuse o inviare i propri dati a terzi.

Il confronto non è una semplice sovrapposizione: le due immagini vengono prima **riallineate automaticamente** (per correggere piccoli scostamenti di inquadratura tra le riprese), poi confrontate con algoritmi di elaborazione immagini (confronto robusto per l'alta risoluzione, SSIM o differenza assoluta), ripulite dal rumore fotografico con filtri morfologici, e infine presentate come report visivo con le aree di cambiamento evidenziate ed elencate.

## Schermate

Uno studio dimostrativo su Roswell Air Center (Nuovo Messico, USA), uno scalo civile dove si parcheggiano e si demoliscono aerei di linea. Con lo stop ai voli della primavera 2020 il piazzale si è riempito. L'immagine in apertura è una *Scheda con Prima e Dopo affiancate*, così come la compone OrbitalEye per la pubblicazione.

**Che cosa è cambiato, oggetto per oggetto.** In verde gli aerei comparsi fra il 2018 e il 2020, in rosso quelli spariti, in grigio quelli rimasti: 101 comparsi, 4 spariti, 5 rimasti.

![Confronto fra due date: riquadri verdi attorno agli aerei comparsi](docs/img/oggetti-comparsi.jpg)

**Visore A/B.** Due date sulla stessa inquadratura, con zoom e spostamento sincronizzati e la coordinata sotto il puntatore: affiancate, a tendina, in alternanza o in dissolvenza. Qui la tendina, con il 2018 a sinistra e il 2020 a destra.

![Visore A/B: due date della stessa area separate da una tendina verticale, con la barra delle coordinate](docs/img/visore.jpg)

**Vista di analisi.** Originale e copia di lavoro affiancate e sincronizzate, con annotazioni, misure, ritaglio e rilevamento automatico degli oggetti.

![Vista di analisi di una ripresa con gli aerei rilevati](docs/img/analisi.jpg)

**Misure e tipi compatibili.** Per ogni aereo ci sono la confidenza, le misure e i tipi compatibili. I tipi sono ipotesi ricavate da misure e aspetto: qui gli aerei sono di linea, eppure fra le proposte compaiono modelli militari di dimensioni simili. La scelta spetta all'analista, che conferma, scarta o corregge.

![Tabella degli oggetti rilevati con misure, tipi compatibili e pulsanti di verifica](docs/img/rilevamento.png)

**Registro di custodia.** Le impronte SHA-256 dei file, l'esito dell'ultima verifica e il registro concatenato di ciò che è successo a ogni ripresa.

![Registro di custodia: file con impronta, sigillo del registro ed elenco degli eventi](docs/img/custodia.jpg)

**Storico dell'area.** I conteggi data per data: 28 aerei nel 2016, 9 nel 2018, 106 nel 2020, 88 nel 2022, 66 nel 2024. Sono i numeri dopo la verifica, in cui 5 rilevamenti su 302 sono stati scartati perché doppi o sbagliati.

![Storico dell'area: grafico e tabella dei conteggi dal 2016 al 2024](docs/img/storico-area.png)

**Sentinel nel tempo.** Tre anni di passaggi Sentinel-2 su un crinale sopra Topanga, in California: vegetazione, terreno bruciato e umidità restano nella fascia attesa fino al 12 gennaio 2025, il primo passaggio sereno dopo l'incendio di Palisades. È l'unico evento segnalato.

![Serie temporali di NDVI, NBR, NDMI e acqua con la fascia attesa e i passaggi fuori dall'atteso](docs/img/serie-sentinel.jpg)

**Terreno bruciato, in ettari.** Lo stesso incendio nel confronto fra il passaggio del 2 e quello del 12 gennaio 2025, per classi di gravità.

![Mappa del terreno bruciato fra due passaggi Sentinel-2, dal giallo della gravità bassa al viola della gravità alta](docs/img/bruciato.jpg)

**Danni agli edifici dal radar.** Antakya (Turchia) dopo il terremoto del 6 febbraio 2023, da 101 passaggi Sentinel-1. Il controllo dice quanto lo stesso calcolo segnava già prima del terremoto: il 5,6% del costruito, contro l'81% dopo.

![Mappa dei danni di Antakya dal radar, con la superficie cambiata, il controllo e la soglia](docs/img/danni-radar.jpg)

**Fonti incrociate.** La baia di Algeciras dal radar di Sentinel-1, il 20 dicembre 2026 alle 06:18 UTC, quando era ancora buio: 39 navi e 5 punti fissi. Nella stessa pagina, la cronologia mette in fila tutte le fonti dello studio.

![Mappa delle navi trovate dal radar nella baia di Algeciras, con i punti fissi in grigio](docs/img/fonti-navi.jpg)

**Oggetti nel tempo.** Ogni riga è un aereo seguito di ripresa in ripresa, con le date in cui c'era.

![Tabella degli arrivi e delle partenze e delle presenze di ogni aereo, dal 2016 al 2024](docs/img/oggetti-nel-tempo.jpg)

**Quarant'anni in un'animazione.** Il porto di Algeciras dal 1984 a oggi, un passaggio Landsat all'anno scelto dal programma, con la data e la fonte scritte sopra. Nessuna quota Copernicus consumata.

![Animazione: il porto di Algeciras si allarga dal 1984 al 2026](docs/img/animazione.gif)

**Rapporto.** Domanda, giudizi con probabilità e fiducia separate, immagini, cronologia, affidabilità delle fonti e impronte.

![Prima pagina di un rapporto, con i giudizi e la loro probabilità](docs/img/rapporto.jpg)

*Aerei: USDA Farm Service Agency, National Agriculture Imagery Program (NAIP), di [pubblico dominio](https://www.usgs.gov/centers/eros/science/usgs-eros-archive-aerial-photography-national-agriculture-imagery-program-naip), prese dai tasselli del [Planetary Computer](https://planetarycomputer.microsoft.com/dataset/naip) con una [fonte personale](#fonti-personali-tasselli-wms-e-wmts). Non sono riprese Esri, i cui termini chiedono un permesso per la pubblicazione (vedi [Pubblicare le immagini](#pubblicare-le-immagini-termini-duso-e-attribuzione)). Sentinel: contiene dati Copernicus Sentinel modificati 2022–2026; edificato © ESA WorldCover 2021, che contiene dati Copernicus Sentinel modificati (2021) elaborati dal consorzio ESA WorldCover, CC BY 4.0.*

## App per Android

![L'app: la plancia, una ripresa con gli aerei rilevati, un confronto a tendina](app-android/schermate/telefono.webp)

Un'app nativa (Kotlin e Compose, Android 9 o successivo, circa 4 MB) porta la piattaforma sul telefono: studi, riprese e confronti con zoom, misure e verifica degli oggetti col dito, serie Sentinel, passaggi, aerei, navi, nuove riprese dalla mappa, avvisi con notifiche e copie per l'uso senza rete. Parla solo con il proprio server, senza Firebase né statistiche; l'accesso è una chiave per dispositivo, revocabile. L'APK firmato è fra le [release](https://github.com/Indr1d-C0ld/OrbitalEye/releases); descrizione, installazione e compilazione in [app-android/README.md](app-android/README.md).

## Caratteristiche

**Acquisizione riprese**
- Caricamento manuale di immagini da qualunque fonte tu sia autorizzato a usare offline
- Fetch automatico da **Copernicus** — **Sentinel-2** ottico (~10 m/pixel, con le bande rossa, infrarossa e a onde corte scaricate a parte per gli indici spettrali) e **Sentinel-1** radar SAR (vede di notte e attraverso le nuvole) — e da **Esri World Imagery** (risoluzione spesso sub-metrica; retry automatico a risoluzione ridotta contro il limite di complessità del servizio) tramite le rispettive API ufficiali
- **Ogni ripresa Copernicus è un singolo passaggio con data e ora certe**: "Cerca passaggi" elenca tutti i passaggi del periodo sull'area con satellite e orbita e, per Sentinel-2, la **nuvolosità sulla sola area di interesse** (non sull'intero tassello di 110 km, che può dire 60% con l'area sgombra o 5% con l'area coperta) e la quota di area coperta. Senza scelta, si scarica il passaggio più recente entro la soglia di nuvole
- **GeoTIFF**: ortofoto, immagini satellitari acquistate o prodotte da un GIS, fino a 2 GB, in qualunque sistema di coordinate, a 8 o 16 bit o in virgola mobile, con la banda infrarossa se c'è. La copia di lavoro è allineata alle altre riprese; il file consegnato resta com'è, conservato e scaricabile. Vedi [GeoTIFF](#geotiff)
- **Servizi WMS e WMTS**: basta l'indirizzo di un geoportale (Geoportale Nazionale, IGN, NASA GIBS, ortofoto regionali…), i livelli li elenca il servizio. Anche i livelli con immagini di date diverse, scegliendo la data
- **Fonti a tasselli personali**: qualunque servizio di mappe a tasselli, aggiunto in Impostazioni con un modello URL (`{x} {y} {z}` o `{quad}`). Riquadro, rotazione e zoom come per le altre fonti, con la stima di tasselli e metri/pixel prima di scaricare: il risultato è una ripresa georiferita, allineata alle altre. Si importano anche gli **archivi di [MapTilesDownloader](https://github.com/AliFlux/MapTilesDownloader)** (MBTiles, formato repo, cartella `z/x/y` in ZIP). Vedi [Fonti personali](#fonti-personali-tasselli-wms-e-wmts)
- **Archivio storico Esri (Wayback)**: le versioni del mosaico World Imagery pubblicate dal 2014 in cui l'immagine dell'area è davvero diversa, raggruppate per acquisizione e ciascuna con la data reale dello scatto — su una base aerea tipica una decina di immagini sub-metriche dal 2011 a oggi, già allineate pixel per pixel con le riprese Esri correnti della stessa area
- **Data reale delle immagini Esri**: il mosaico World Imagery è composto da acquisizioni di epoche diverse e aggiornato di rado, quindi la data del download non dice nulla su quando è stata scattata la foto. Per ogni ripresa vengono letti dai metadati ufficiali Esri data, sensore (WorldView-2/3, Legion…), risoluzione nativa e fornitore di ogni acquisizione che copre l'area, con la quota di area di ciascuna; la data prevalente diventa la data della ripresa. Le riprese più vecchie si datano com'erano il giorno del download grazie all'archivio storico Wayback
- Selettore d'area interattivo su mappa (Leaflet, incluso nel progetto) con mappa stradale Esri World Street Map, basemap satellitare opzionale e **ricerca luogo** per nome (Nominatim/OpenStreetMap, solo su richiesta esplicita)
- **Coordinate in qualunque formato**: gradi decimali (anche con la virgola), gradi-primi-secondi, gradi e primi decimali, N/S/E/W/O o segno, forme compatte dei NOTAM, UTM, MGRS e link dei principali servizi di mappe, convertiti nel browser senza richieste esterne; e **area da un solo punto**, che ne diventa il centro
- **Proporzioni reali**: ogni ripresa ha pixel quadrati in metri, a qualunque latitudine, e copre esattamente l'area chiesta. Quelle scaricate da versioni precedenti, stirate in orizzontale, sono mostrate, pubblicate ed esportate nelle proporzioni vere senza toccare i file
- Possibilità di **ruotare l'area** prima dello scaricamento: la rotazione avviene nelle proporzioni reali del terreno, quindi la ripresa salvata coincide esattamente con il poligono mostrato sulla mappa, a qualunque latitudine
- **Scaricamento pianificato guidato dai nuovi dati**: si scarica solo quando la fonte ha qualcosa di nuovo — un passaggio Sentinel-2 successivo all'ultimo con nuvole sull'area entro la soglia, un passaggio Sentinel-1 della stessa orbita, oppure un aggiornamento delle immagini Esri dell'area (riconosciuto dai metadati, senza scaricare) — con **alert** che riporta le date e la variazione rispetto alla ripresa precedente; pagina di gestione centralizzata di tutte le pianificazioni con badge d'errore nel menu
- **Sorveglianza che non si ferma in silenzio**: dopo un errore il controllo riprova da solo entro poche ore, un'area che non si riesce a controllare genera un alert, e l'interfaccia avvisa se il controllo automatico non gira più. Gli alert arrivano anche su una **chat Telegram privata**, se indicata

**Analisi e change detection**
- **Allineamento dalle coordinate**: se entrambe le riprese sono georiferite (scaricate da Copernicus o Esri, o derivate da queste) vengono allineate dalle coordinate geografiche — che non dipendono dal trovare dettagli in comune, utile fra fonti, sensori ed epoche diverse — e poi rifinite confrontando le immagini (ECC), solo se la rifinitura migliora davvero. Se le coordinate non bastano (sovrapposizione minima) o dopo l'allineamento le immagini restano poco correlate (coordinate salvate imprecise), si prova anche l'allineamento dalle immagini e si tiene il migliore; altrimenti allineamento dalle immagini (feature matching ORB/RANSAC + rifinitura sub-pixel ECC), o **manuale** tramite editor di punti di controllo. Il metodo usato è mostrato fra i risultati. Quando l'allineamento non è affidabile il motore lo dichiara (metodo "none") invece di forzare un risultato, e punti di controllo coincidenti o allineati vengono rifiutati con una spiegazione
- Confronto con metodo scelto automaticamente in base alla risoluzione:
  - **robusto** per le riprese sotto 1,5 m/pixel: colori delle due riprese uniformati, confronto di colore e luminosità a celle di 2 m. Non risente della trama del terreno né di scarti di qualche metro fra le fonti, e vede velivoli, edifici e cantieri. Su Sigonella, fra riprese di anni diversi, lo SSIM segnava come cambiato l'86–99% dell'area; il confronto robusto il 9–19%, concentrato su velivoli comparsi o spariti e su un cantiere;
  - **SSIM** per Sentinel. Si può anche scegliere a mano, insieme alla differenza assoluta.

  Fra i risultati, un avviso quando la percentuale non è affidabile: SSIM su riprese ad alta risoluzione, o variazione su gran parte dell'area.
- **Nuvole escluse** dal confronto fra riprese Sentinel-2: nuvole, ombre e cirri della classificazione del passaggio, con la quota di area non confrontata e un avviso se di una ripresa non sono note
- **Riprese di dettaglio diverso** portate alla stessa nitidezza prima del confronto, così la trama dell'immagine più fine non risulta "cambiata"
- Soglia di sensibilità manuale o automatica (Otsu, con un minimo misurato sotto cui due immagini uguali restano uguali), con preset rapidi (bassa/media/alta)
- Pulizia morfologica e filtro per area minima, per scartare rumore fotografico e falsi positivi
- Filtri di enhancement pre-analisi con **parametri regolabili**: bilanciamento del bianco, riduzione rumore (4 metodi + intensità), CLAHE (clip limit + tile), equalizzazione istogramma, correzione gamma, sharpening, desaturazione, contorni
- Viste multiple: overlay differenze, heatmap, contorni (edge detection), maschera binaria
- **Visore A/B sincronizzato**: due riprese qualunque di uno studio, anche senza farne il confronto, sulla stessa inquadratura e con lo stesso zoom — affiancate, a tendina, in alternanza (a mano o automatica) o in dissolvenza. Le posizioni vengono dalle coordinate; se la georeferenza di una delle due è imprecisa, B si sposta a mano e lo scarto è mostrato in metri
- **Coordinate sotto il puntatore** in gradi decimali, gradi-primi-secondi, UTM o MGRS, copiabili, e **Vai a** una coordinata in qualunque formato, nel visore e nella vista di analisi. Esatte anche sulle riprese ruotate
- Statistiche: superficie variata (%), numero di regioni e — quando la scala reale è nota — **aree in m²/km²** (totale variato, regione più estesa, area di ogni regione)
- Regioni di cambiamento rilevate automaticamente, numerate, cliccabili (zoom automatico sulla regione) e convertibili in annotazioni con un click
- **Indici spettrali** per le riprese Sentinel-2: NDVI (vegetazione), NDWI (acqua), falso colore infrarosso e, dalle onde corte, **NBR** (terreno bruciato), **NDMI** (umidità della vegetazione) e falso colore a onde corte, che attraversa il fumo. La banda infrarossa è scaricata senza saturazione, così l'NDVI della vegetazione densa non viene compresso
- **Fuochi attivi**: punti roventi al momento del passaggio (incendi, torce di gas, altiforni, lava), con superficie e coordinate
- **Che cosa è cambiato, in ettari**: nel confronto fra due passaggi Sentinel-2, terreno bruciato per classi di gravità, vegetazione persa e cresciuta, acqua comparsa e ritirata, ciascuno con la sua mappa. I numeri entrano in report, pubblicazioni e alert
- Le zone senza dati delle riprese (trasparenza / `dataMask` Sentinel) sono escluse dal calcolo del cambiamento

**Sentinel nel tempo**
- **Serie temporali** di un'area o di una zona, fino a cinque anni e senza scaricare immagini: a ogni passaggio vegetazione, bruciato, umidità e acqua da Sentinel-2, eco di edifici e vegetazione da Sentinel-1. Grafici con la fascia attesa, tabella e CSV
- **Anomalie**: un valore è segnalato quando esce sia dal suo andamento recente sia da quello della stessa stagione negli anni prima, e solo se il passaggio dopo lo conferma. Una serie può essere **sorvegliata**: si aggiorna da sola e genera un alert
- **Danni agli edifici dal radar**: dopo un terremoto, un'esplosione o un bombardamento, dove l'eco degli edifici è cambiata più di quanto oscillasse nell'anno prima. Vede di notte e attraverso le nuvole. Metodo pubblicato (PWTT), con un **controllo**: lo stesso calcolo sui passaggi prima dell'evento dice quanto di ciò che è segnato è rumore. Mappa, KML, GeoJSON e GeoTIFF
- **Costi in chiaro**: prima di ogni serie o mappa la stima delle unità Copernicus che userà, e in Impostazioni il consumo del mese. Vedi [Sentinel nel tempo](#sentinel-nel-tempo)

**Fonti incrociate**
- **Passaggi dei satelliti**: quando Sentinel-1, Sentinel-2 e Landsat riprenderanno l'area, e quando potrebbero farlo i satelliti commerciali ottici e radar, da che parte e con che angolo. Calcolati sul server dalle orbite pubbliche; si esportano nel calendario
- **Aerei con transponder**: chi vola adesso sopra l'area, militari compresi, e a richiesta un **registro** di chi passa, letto ogni quarto d'ora
- **Punti di calore** dei satelliti NASA (VIIRS): incendi, esplosioni, torce e altiforni degli ultimi giorni, o dal 2012 con una chiave gratuita, raccolti per luogo e con un alert quando ne compaiono di nuovi
- **Navi dal radar**: quelle nell'ultimo passaggio di Sentinel-1, di notte, sotto le nuvole e con l'AIS spento, con lunghezza e orientamento stimati. Il confronto con i passaggi prima separa boe, piattaforme e navi ferme
- **Cronologia**: riprese, confronti, anomalie, danni, calore, aerei e navi su un asse solo, per data di ciò che è successo
- **Oggetti nel tempo**: ogni aereo o nave seguito di ripresa in ripresa, con arrivi, partenze e permanenze
- **Animazioni** MP4 e GIF dalle riprese dello studio o dagli archivi pubblici: Landsat dal 1984, Sentinel-2 dal 2016, un'immagine all'anno o al mese. Il programma sceglie il passaggio più pulito sull'area; data e fonte sono scritte su ogni immagine
- **Zone poligonali** anche nel confronto: si può confrontare solo un piazzale o un molo di qualunque forma
- **Rapporti di analisi**: giudizi con probabilità (ICD 203) e fiducia, affidabilità delle fonti (codice dell'Ammiragliato), limiti di diffusione (TLP 2.0), che cosa non si sa. Ogni **edizione** emessa non cambia più e la sua impronta va nel registro di custodia. Le coordinate ci sono solo se le chiedi. Vedi [Fonti incrociate](#fonti-incrociate)

**Vista di analisi ripresa singola**
- Zoom/pan sincronizzato tra originale e copia di lavoro (rotellina/pulsanti, pinch-to-zoom e trascinamento su touch)
- Regolazioni in tempo reale (luminosità, contrasto, saturazione, nitidezza, gamma) nel browser via filtri CSS/SVG; filtri avanzati elaborati dal servizio Python con gli stessi parametri granulari
- **Sovrapposizione immagine** con manipolazione diretta sull'immagine: sposta (corpo), ridimensiona (angoli), inclina/skew (metà lato), ruota (maniglia in alto), opacità (guida in basso), tutte sincronizzate con gli slider; **chroma key** (trasparenza selettiva per colore, con sfumatura ai bordi)
- **Misurazioni** distanza reale sul terreno (metri/pixel per asse, consapevoli della rotazione dell'area), con etichette, persistenti; calibrazione manuale se manca la scala geografica
- **Stima altezza da ombra** (elevazione solare + lunghezza dell'ombra): con l'ora dello scatto un valore; senza, l'intervallo per i passaggi possibili dei satelliti ottici, non un numero che sembra esatto
- **Ora dello scatto dall'ombra**: con la data nota, dalla direzione dell'ombra di un oggetto verticale si ricava l'ora UTC, con il suo margine. Serve per le immagini che dichiarano solo il giorno
- **Annotazioni vettoriali**: rettangolo, polilinea, poligono (vertici trascinabili), con colore ed etichetta, persistenti
- **Barra di scala** sovrapposta "come su una cartina": adattiva allo zoom nella vista live, fissa nell'export
- **Scarica quest'area in dettaglio**: da una ripresa Esri d'insieme, l'area selezionata col ritaglio viene riscaricata alla risoluzione nativa delle immagini indicata dai metadati Esri (spesso 0,3 m), con la stessa rotazione e, per le versioni storiche, la stessa versione dell'archivio
- **Ritaglio** di un frammento → ricerca inversa (Google Lens) e/o analisi con assistenti AI (Google Gemini, Claude, ChatGPT, DeepSeek) per incolla manuale; il frammento si può salvare come nuova ripresa (con la propria area geografica esatta) o condividere
- **Livello annotazioni/misurazioni/scala incorporabile a scelta** nelle immagini salvate/condivise
- Salva come nuova ripresa (cuoce le regolazioni nei pixel), con **ereditarietà di scala, area geografica, rotazione e data** dalla sorgente (misurazioni ed export corretti anche su ritagli e riprese migliorate)
- Mini-anteprima flottante durante lo scroll (spostabile, ridimensionabile, ricordata); pannelli collassabili in tutta la piattaforma

**Identificazione**
- **Identificatore di velivoli dalle misure**: misuri apertura alare (o diametro del rotore) e lunghezza, e la piattaforma propone i tipi compatibili da una **tabella locale di 166 velivoli** militari e civili frequenti nelle basi (caccia, addestratori, bombardieri, trasporti e aerocisterne, sorveglianza, executive, linea, droni, elicotteri), con link alla scheda tecnica di ciascuno. La compatibilità tiene conto della risoluzione della ripresa; per i velivoli a geometria variabile si considera anche l'apertura ad ali a freccia, la configurazione tipica a terra; un filtro sulla **forma delle ali** (freccia, dritta, delta…) separa tipi di dimensioni simili. Tutto offline
- **Rilevamento automatico** di aerei, elicotteri, navi, veicoli e altri oggetti con un modello di intelligenza artificiale che gira sul tuo server (YOLO11s-OBB, dataset DOTA): nessuna immagine lascia la piattaforma. Riquadri orientati disegnati sulla ripresa. Per ogni aereo, apertura e lunghezza misurate sulla **sagoma**, con l'ombra tolta: contorno, separazione dallo sfondo, asse di simmetria della fusoliera, spostamento dell'ombra stimato una volta per ripresa. Su A400M, C-17 e A330 l'errore medio è del 2,5–3%, contro il +15–25% dei lati del riquadro, che non dicono nemmeno quale sia l'apertura. Con queste misure i tipi compatibili mettono in cima quello giusto, o lo affiancano ai pochi tipi di dimensioni identiche. Dove la sagoma non è attendibile (sfondo misto, aereo coperto, misure in disaccordo con il riquadro) lo dice e usa il riquadro. Con un clic diventano annotazioni con il tipo scelto. Per riprese dettagliate (fino a 2 m/pixel)
- **Libreria visiva**: ogni velivolo che identifichi diventa un riferimento. Per ogni aereo o elicottero rilevato la piattaforma propone i tipi più simili per aspetto, non per misure ("👁 simile a: A400M 92%"), e segna con ★ il candidato per misure che è anche il più simile. Separa tipi di dimensioni quasi identiche, come A400M e B-1 ad ali aperte o A330 e 787.
  - Il ritaglio di ogni aereo è orientato lungo la fusoliera e a scala fissa in metri; DINOv2 gira in locale.
  - Su Brize Norton, con 7 riferimenti presi dalla ripresa del 2021, tutti gli A400M e gli A330 della ripresa di oggi hanno come più simile il tipo giusto.
  - Propone solo tipi già identificati almeno una volta.
- **Classificatore MAR20** (facoltativo): riconosce 20 tipi militari, soprattutto statunitensi e russi (C-130, C-17, C-5, KC-135, KC-10, E-3, E-8, P-3, B-1, B-52, F-15, F-16, F-22, F/A-18, Su-24, Su-34, Su-35, Tu-22M, Tu-95, Tu-160) con le varianti che dall'alto non si distinguono (C-130J, F-15E, Super Hornet, RC-135, Su-27/30), senza bisogno di averli identificati prima ("🛩 MAR20: C-17 95%").
  - Usa gli stessi vettori DINOv2 della libreria visiva; è addestrato sul dataset pubblico MAR20 e gira in locale.
  - Sull'insieme di prova ufficiale di MAR20 il tipo giusto è primo nell'80% dei casi e fra i primi tre nel 93%; quando è sicuro almeno al 90% è giusto nel 97–99% dei casi. I caccia sono il punto debole.
  - Un aereo di un altro tipo (A400M, A330, Eurofighter…) riceve comunque uno dei 20, a volte con probabilità alta. Per questo la ★ compare solo se il tipo è molto probabile **e** le misure della sagoma sono compatibili: su 42 aerei di riprese Esri reali (Mildenhall, Brize Norton) nessuna ★ sbagliata, nessun A330 o A400M scambiato per un tipo MAR20. È un indizio, non un verdetto.
- **Due modelli di rilevamento**: "veloce" (di serie) e "accurato", con meno frammenti e doppioni ma circa tre volte più lento.
- **Verifica e qualità del rilevamento**: per ogni oggetto trovato, ✓ conferma (con il tipo del velivolo), ✗ scarta, ✎ corregge classe e tipo; gli oggetti non trovati si aggiungono da un'annotazione. La pagina **Qualità del rilevamento** misura su queste verifiche:
  - precisione e richiamo per classe, con gli oggetti non ancora giudicati contati a parte e l'intervallo che ne risulta;
  - precisione per fascia di confidenza, per scegliere la soglia;
  - quante volte il tipo vero è il primo o fra i primi tre dei compatibili, con le misure della sagoma, con quelle del riquadro e con la libreria visiva (usando solo riferimenti di altre riprese);
  - per il classificatore MAR20, quante ★ sono state date e quante erano giuste.

  Si ricalcola con il codice attuale, quindi ogni miglioramento si misura sugli stessi oggetti.
- **Le verifiche contano ovunque**: scarti, correzioni, aggiunte e tipi confermati entrano in storico dell'area, zone, confronti per oggetti, alert, report e didascalie, che dicono se i numeri sono verificati, verificati in parte o ancora del solo rilevatore. Con **verifica completa** una ripresa è dichiarata esaminata per intero: ciò che non è confermato conta come falso
- **Confronto per oggetti**: nel confronto fra due riprese, quali aerei, elicotteri, navi e veicoli sono **comparsi, spariti o rimasti** ("aerei: 5 comparsi, 9 spariti, 0 rimasti"). Usa il rilevamento automatico su entrambe le riprese, eseguito se manca. Gli oggetti sono abbinati per posizione, categoria e dimensioni, con tolleranze misurate sulle differenze fra due rilevamenti degli stessi oggetti; fra due tipi confermati decide il tipo. Le posizioni di B sono riportate su A con lo stesso allineamento delle immagini, quindi lo scarto di georeferenza fra fonti diverse non separa lo stesso oggetto. Le due riprese possono avere aree, rotazioni e risoluzioni diverse. Non risente di ombre, colori o trama del terreno. Elenco con zoom su ciascun oggetto e con il tipo confermato, oppure tutti i tipi che le misure non distinguono fra loro (al massimo tre; se sono di più il tipo è "non determinabile dalle misure"); riquadri verdi e rossi sull'immagine, riepilogo nella didascalia e nel report esportato. Anche gli **alert dei download pianificati** riportano gli oggetti comparsi, spariti e rimasti rispetto alla ripresa precedente
- **Navi**:
  - **Scafo.** Lunghezza e larghezza misurate separando lo scafo dall'acqua (con l'ombra esclusa); banchine e navi affiancate sono segnalate e lì vale la sola lunghezza. Su Norfolk e Portsmouth: una portaerei classe Ford 340,7 × 80,8 m, due Type 45 155,3 × 21,5 e 148,1 × 23,0 m.
  - **Classi compatibili.** Da una **tabella locale di 202 classi navali** di 20 marine, con lunghezza, larghezza e, dove la voce la riporta, larghezza del ponte di volo dalle schede di Wikipedia, con voce e revisione citate per ogni classe. Le misure riducono i candidati a un gruppo (a ~155 m: Arleigh Burke, Type 45, Horizon...); l'identificazione resta dell'analista, che conferma la classe con ✓.
  - **Navi grandi.** Le navi più lunghe di un tassello di rilevamento si trovano intere con una seconda passata a 1 m/pixel; una nave dentro un riquadro "porto" non viene più scartata.
- **Veicoli**: a 0,3–0,5 m/pixel un'auto è 9–15 pixel, il modello esatto non si riconosce. Per ogni veicolo la classe di lunghezza (piccolo, medio, grande, molto grande), da tarare sulle verifiche.
- **Storico dell'area**: per ogni ripresa di uno studio, nell'ordine della data reale dell'immagine, quanti aerei, elicotteri, navi e veicoli sono stati rilevati e quali tipi identificati, con grafico (velivoli, navi o veicoli), rilevamento in serie e export CSV.
  - **Zone di conteggio**: un rettangolo o un poligono disegnato su una ripresa (▦ nell'elenco delle annotazioni) diventa una zona geografica, per esempio un piazzale, una banchina o un deposito. Lo storico conta gli oggetti al suo interno in ogni ripresa dello studio, anche di altre fonti o rotazioni, e segnala le riprese che coprono la zona solo in parte o per niente.

**Catena di custodia**
- **Impronta SHA-256** di ogni file, presa quando la ripresa viene salvata; per i GeoTIFF anche del file consegnato, per Sentinel-2 anche delle bande infrarosse
- **Registro concatenato**: scaricamenti, copie derivate, verifiche, esportazioni ed eliminazioni, con utente e ora. Ogni riga contiene l'impronta della precedente: una riga cambiata o tolta si vede. Il registro resta quando la ripresa viene eliminata, si filtra e si esporta in CSV
- **Verifica** di una ripresa, di tutto l'archivio o automatica a rotazione (dal cron, ogni ripresa circa una volta al mese); file alterati o mancanti si vedono nel menu
- **Report con provenienza**: ogni esportazione riporta per ciascuna ripresa fonte, date, area, impronte e il sigillo del registro. Vedi [Catena di custodia](#catena-di-custodia)

**Organizzazione e output**
- Annotazioni e misurazioni persistenti, disegnabili direttamente sulle immagini
- Libreria degli studi salvati, con ricerca
- **Condivisione** manuale di ripresa/ritaglio/confronto/riepilogo studio su Telegram (bot) o X/Twitter (finestra di composizione), con registro di controllo — nessuna pubblicazione automatica, mai agganciata al motore di scaricamento
- **Scheda di pubblicazione**: l'immagine con una fascia che riporta titolo, data reale e sensore, barra di scala, freccia del nord e attribuzione richiesta dalla fonte — composta sul server, identica su Telegram, nella copia da incollare su X e nell'anteprima; per i confronti anche con **Prima e Dopo affiancate**
- **Firma OrbitalEye** discreta (nome e indirizzo del repository), attiva di serie e disattivabile, e **riquadro dei dati tecnici** facoltativo sotto l'immagine: fonte, sensore, acquisizione, risoluzione, centro e box dell'area in coordinate, estensione, orientamento, elaborazioni, rilevamento automatico, dati del confronto
- **Album Telegram** con l'immagine principale e le due riprese confrontate, e **file a piena risoluzione** allegato (Telegram comprime le foto)
- **Coda di revisione** facoltativa: le condivisioni vanno prima a una chat privata, dove si vedono esattamente come usciranno, e partono verso il canale solo dopo l'approvazione nella piattaforma (pagina **Pubblicazioni**, con il registro di tutto ciò che è stato pubblicato)
- **Provenienza in ogni pubblicazione**: data reale dell'immagine, sensore e attribuzione richiesta dalla fonte (Esri, Copernicus o quella dichiarata al caricamento) nella didascalia e, a scelta, in una striscia sull'immagine stessa; avviso sui termini d'uso Esri accanto ai pulsanti di condivisione; segnalazione quando si confrontano due riprese della stessa acquisizione
- **Export GIS completo**: KML e GeoJSON (per Google Earth / QGIS) con impronta delle riprese, annotazioni, misurazioni, oggetti rilevati con tipo e misure, zone di conteggio, differenze e oggetti comparsi o spariti; **GeoTIFF** della ripresa e delle immagini di un confronto. Esatto anche per riprese ruotate, ritagli e copie derivate
- Export per singola immagine, per confronto (ZIP con immagini, livelli GIS, impronte + report HTML/JSON) o per l'intera libreria
- Tooltip esplicativi su ogni parametro/filtro

**Interfaccia e fondamenta**
- **Lavori in background**: scaricamenti, confronti, rilevamenti e dettagli girano sul server in un processo separato, con barra di avanzamento e fase in corso; cambiando pagina il lavoro continua e, riaprendo lo studio, si ritrovano i lavori ancora in corso. Ne girano tre insieme (`max_jobs` in `config.php`), gli altri aspettano in coda in ordine d'arrivo e si possono annullare
- **Migrazioni del database** numerate e applicate da sole all'avvio; **test automatici** del webapp e del servizio di analisi, eseguiti a ogni push dalla CI del repository
- Responsive: utilizzabile da desktop, tablet e smartphone (menu a scomparsa, target touch dedicati)
- Tema scuro in stile console di analisi, con font monospace/display dedicati, inclusi nel progetto

## Architettura

```
orbitaleye/
├── python-service/       Motore di analisi immagini (FastAPI + OpenCV/NumPy)
│   └── app/
│       ├── core/          registrazione, diff, enhancement, rilevamento oggetti, sagoma dei velivoli,
│       │                   scafo delle navi, vettori della libreria visiva, classificatore dei tipi,
│       │                   client Copernicus/Esri/Wayback, tasselli e servizi WMS/WMTS, GeoTIFF,
│       │                   serie temporali, danni dal radar, indici e quota Copernicus,
│       │                   orbite, aerei, punti di calore, navi, archivi storici, animazioni
│       └── routers/        /fetch/*, /geo/import, /geo/export, /analysis/compare, /analysis/enhance,
│                           /analysis/detect, /monitor/*, /sources/*
│   ├── models/            modelli di rilevamento, libreria visiva e classificatore (non versionati, vedi Installazione)
│   ├── tools/             script di installazione dei modelli e di addestramento del classificatore
│   └── contract.json      campi e valori che il servizio accetta e risponde, generato dal codice
├── webapp/                 Frontend PHP (autenticazione, libreria, annotazioni, DB SQLite)
│   ├── public/               document root del webserver
│   ├── src/                   classi applicative
│   └── config/                 configurazione (config.php, non versionato)
├── app-android/            App per Android (Kotlin, Jetpack Compose)
└── storage/                 Filesystem condiviso tra i due servizi
    ├── raw/                    riprese originali (upload o fetch)
    ├── processed/               output di enhancement standalone
    ├── results/                  output dei confronti (overlay, heatmap, contorni, maschera)
    ├── publications/              immagini in attesa di revisione (coda di pubblicazione)
    └── config/                    credenziali dinamiche (Sentinel Hub/Esri), non versionate
```

Il webapp PHP e il servizio Python girano sulla stessa macchina e comunicano in due modi: il PHP invoca l'API REST del servizio Python (in locale, `127.0.0.1`) passandogli solo **percorsi relativi** alle immagini — non ne carica/scarica mai i byte via HTTP — mentre entrambi leggono/scrivono sullo stesso filesystem condiviso (`storage/`). Questo significa che il servizio Python non deve mai essere esposto pubblicamente: basta che sia raggiungibile dal webapp sulla stessa macchina.

## Fonti immagini e note legali

Le tile satellitari di **Google Maps/Earth non sono scaricabili in blocco** per analisi offline: i relativi Termini di Servizio vietano l'estrazione e l'archiviazione massiva delle tile al di fuori del visualizzatore ufficiale (lo stesso vale, in generale, per lo scraping di tile XYZ grezze da qualunque provider di basemap tramite strumenti di terze parti pensati per aggirare questi limiti). Per questo le fonti **preimpostate** di OrbitalEye sono solo quelle che espongono un **punto di integrazione ufficiale** pensato per richieste programmatiche (per aggiungerne altre sotto la propria responsabilità, vedi [Fonti personali](#fonti-personali-tasselli-wms-e-wmts)):

- **[Copernicus Data Space Ecosystem](https://dataspace.copernicus.eu)** (ESA/UE) — gratuito, richiede un client OAuth gratuito. **Sentinel-2** L2A (ottico, ~10 m/pixel, un passaggio ogni 2–5 giorni, archivio dal 2015) e **Sentinel-1** GRD (radar, ~10 m/pixel, calibrato, ortorettificato sul DEM Copernicus, filtro anti-speckle; archivio dal 2014). Si usano le API Catalog (elenco dei passaggi), Statistical (nuvole sull'area e serie temporali) e Process (scaricamento), tutte con lo stesso client. Il piano gratuito dà 10.000 unità di elaborazione e 10.000 richieste al mese; le ricerche ne consumano poche, per serie e mappe dei danni vedi [Quanto costa](#sentinel-nel-tempo).
- **[ESA WorldCover 2021](https://esa-worldcover.org)** — mappa mondiale dell'uso del suolo a 10 m, usata solo per sapere dove ci sono edifici nella mappa dei danni. Si legge la finestra che serve dall'archivio pubblico su Amazon S3 (`esa-worldcover.s3.eu-central-1.amazonaws.com`): quel servizio vede quale zona viene letta. Si può farne a meno togliendo **Solo nelle zone costruite**.
- **[CelesTrak](https://celestrak.org)** — orbite pubbliche dei satelliti (dati della U.S. Space Force), senza chiave. Una lettura ogni due ore al massimo, come chiede il gestore. I passaggi si calcolano sul server: l'area non esce.
- **[adsb.lol](https://www.adsb.lol)** — posizione dei velivoli dai ricevitori di volontari, senza chiave, licenza ODbL: chi pubblica questi dati deve citare la fonte. Fino a 500 richieste al giorno. Si chiede sempre una zona larga almeno 90 km di raggio, centrata su una griglia e non sull'area, poi si scarta qui ciò che è fuori.
- **[NASA FIRMS](https://firms.modaps.eosdis.nasa.gov)** — punti di calore VIIRS. Gli ultimi sette giorni si leggono da file per continente, senza chiave: la NASA non sa quale area interessa. Per il passato serve una chiave gratuita e parte il riquadro, arrotondato a circa un chilometro.
- **[Microsoft Planetary Computer](https://planetarycomputer.microsoft.com)** — archivi Landsat (USGS, pubblico dominio) e Sentinel-2 per le animazioni, senza chiave e senza quota. Riceve il riquadro dell'area.
- **[Esri World Imagery](https://developers.arcgis.com)** — immagine attuale tramite l'operazione REST ufficiale `/export` del MapServer pubblico, risoluzione spesso sub-metrica (varia per zona). Funziona anche senza API key per uso leggero; per un uso sostenuto è consigliato un account ArcGIS Developer gratuito.
- **[Esri World Imagery Wayback](https://livingatlas.arcgis.com/wayback/)** — versioni storiche del mosaico, dal servizio WMTS che Esri documenta per l'uso in client GIS di terze parti (es. QGIS): per una ripresa si scaricano solo i pochi tasselli che coprono l'area, come fa un client GIS quando esporta una mappa. Valgono gli stessi termini d'uso di World Imagery (vedi sotto).

Per immagini a risoluzione ancora più alta puoi sempre usare il **caricamento manuale** (PNG, JPEG, WebP o, con la posizione già dentro, [GeoTIFF](#geotiff)), con qualunque fonte tu sia legalmente autorizzato a usare offline (dataset pubblici come USGS/NAIP per gli USA, riprese aeree proprie, immagini acquistate da provider commerciali con licenza per uso offline, ecc.).

### Fonti personali: tasselli, WMS e WMTS

**Da un servizio WMS o WMTS.** In Impostazioni si scrive l'indirizzo del servizio, si preme **Leggi i livelli** e si sceglie dall'elenco, che ha una ricerca. OrbitalEye mostra le condizioni d'uso dichiarate dal gestore e ne riprende l'attribuzione.

- **Versioni**: WMS 1.1.1 e 1.3.0, WMTS 1.0.0 (a parametri o con indirizzi `ResourceURL`). Servono livelli in Web Mercator o, per i WMS, anche in gradi WGS84: gli altri sono contati e saltati. Le immagini in gradi vengono riportate sulla griglia della ripresa.
- **Provato** con Geoportale Nazionale (ortofoto 2012), IGN Francia, NASA GIBS e USGS. Le stesse immagini IGN e NASA scaricate via WMS e via WMTS coincidono entro 0,01 pixel.
- **Zoom massimo**: un WMS ingrandisce senza limiti, quindi va indicato il dettaglio vero dell'immagine. A metà latitudine 14 vale circa 7 m/pixel, 17 circa 0,8 m, 18 circa 0,4 m, 19 circa 0,2 m.
- **Date**: se il livello ha immagini di date diverse (⏱), la data è obbligatoria allo scaricamento ed è quella chiesta al servizio, non solo dichiarata.
- **Risposte senza immagini**: i messaggi d'errore del servizio sono riportati; un'immagine tutta trasparente o di un solo colore, il modo in cui molti servizi dicono "nessun dato", viene rifiutata.

**Da un modello URL.** La sezione **Fonte personale** dello studio riprende le funzioni di [MapTilesDownloader](https://github.com/AliFlux/MapTilesDownloader) (MIT), riscritte nel servizio di analisi anziché eseguite: il server originale ascolta su tutte le interfacce senza autenticazione, scrive in percorsi scelti dalla richiesta e disattiva la verifica TLS.

- **Fonti**: in Impostazioni, con nome, modello URL, attribuzione e zoom massimo. Segnaposto: `{x} {y} {z}` oppure `{quad}`, come in MapTilesDownloader, più `{-y}` per i server TMS, `{0z}` per lo zoom a due cifre e `{s}` o `{switch:0,1,2}` per la rotazione degli host. Per un WMS scritto a mano: `{bbox}` (EPSG:3857), `{bbox4326}` (longitudine, latitudine) o `{bbox4326yx}` (latitudine, longitudine), e `{time}` per la data.
- **Responsabilità**: non è preimpostata alcuna fonte e il campo accetta qualunque modello; rispettare i termini del servizio spetta a chi lo aggiunge. Google e Bing, ad esempio, non consentono lo scarico fuori dalle loro API. OrbitalEye si presenta con il proprio User-Agent e non aggira i limiti: una fonte che rifiuta le richieste resta rifiutata.
- **Limiti di una ripresa**: 600 tasselli, 25 megapixel, 8000 px per lato, 4 richieste alla volta. In automatico si usa lo zoom più dettagliato che ci sta; se a quel livello la fonte non ha immagini (404, o lo stesso tassello "dati non disponibili" per tutta l'area) si scende da soli.
- **Data**: salvo i livelli WMS e WMTS con la data, queste fonti non dichiarano quando è stata scattata la foto e possono mescolare epoche diverse. La data è solo quella che indichi tu; altrimenti la ripresa resta con data non nota. Per questa ragione servono prudenza nel leggere un confronto nel tempo e, dove possibile, una fonte datata.
- **Chiavi**: il modello può contenere una chiave. Resta nelle impostazioni, sul server: al browser, ai metadati delle riprese e ai messaggi d'errore arrivano al più nome e host.
- **Rete locale**: gli indirizzi locali e riservati sono rifiutati, anche dopo un redirect, perché il modello lo scarica il server. Per un proprio server di tasselli in LAN: `TILES_ALLOW_PRIVATE_HOSTS=true` in `python-service/.env`.
- **Archivi**: un file MBTiles (anche nel formato "repo" di MapTilesDownloader) o uno ZIP con cartelle `z/x/y`, fino a 2 GB, inviato a pezzi per non dipendere dal limite di caricamento di PHP. Diventa una ripresa con tutta l'area dell'archivio al livello più dettagliato o a quello indicato, ridotta entro i 25 megapixel; i tasselli mancanti restano trasparenti e fuori dal confronto. Il file si elimina a import concluso.

Non è prevista la pianificazione: una fonte qualunque non dice quando le sue immagini cambiano.

### Pubblicare le immagini: termini d'uso e attribuzione

- **Copernicus Sentinel**: dati liberi e aperti per qualunque uso lecito, compresa la pubblicazione; richiesta la dicitura *"Contains modified Copernicus Sentinel data [anno]"* per immagini elaborate ([Sentinel Data Legal Notice](https://sentinels.copernicus.eu/documents/247904/690755/Sentinel_Data_Legal_Notice)). OrbitalEye la inserisce automaticamente.
- **Esri World Imagery**: i [termini d'uso delle immagini statiche](https://doc.arcgis.com/en/arcgis-online/reference/static-maps.htm) consentono uso personale o interno, rapporti per clienti, materiale promozionale proprio, pubblicazioni accademiche e opere governative; per ogni altro uso — come la pubblicazione su canali pubblici — chiedono un permesso preventivo ([richiesta](https://www.esri.com/en-us/legal/copyright-inquiry)). OrbitalEye inserisce l'attribuzione richiesta e mostra questo avviso prima di ogni pubblicazione, ma la valutazione resta a chi pubblica.
- **Immagini caricate a mano**: il campo "Fonte / attribuzione" del caricamento viene riportato nelle didascalie e sull'immagine.
- **Fonti a tasselli personali e archivi importati**: come sopra, con l'attribuzione indicata per la fonte o per l'archivio. La licenza va verificata da chi pubblica.

Il selettore mappa integrato usa tile **Esri World Street Map** per la navigazione (i tile OSM anonimi vengono spesso limitati per uso non banale) e, opzionalmente, tile **Esri World Imagery** come basemap satellitare per il solo riconoscimento visivo dell'area — in entrambi i casi solo visualizzazione interattiva, senza alcun download/archiviazione delle tile. La **ricerca luogo** interroga [Nominatim](https://nominatim.org/) (OpenStreetMap) solo quando l'analista preme Invio o la lente, mai mentre digita, nel rispetto della sua policy d'uso. La libreria Leaflet è inclusa nel progetto e servita localmente: aprire una mappa non comunica nulla a CDN di terze parti.

## Requisiti

- Linux con Apache2 (mod_php) + **PHP 8.1+** (estensioni: `pdo_sqlite`, `curl`, `fileinfo`, `session`, `gd`, `zip`)
- **Limiti di caricamento di PHP**: quelli di serie (2 MB a file, 8 MB a richiesta) rifiutano quasi ogni ripresa. Servono almeno `upload_max_filesize = 16M` e `post_max_size = 70M` in `php.ini`; i GeoTIFF e gli archivi grandi arrivano a pezzi e non ne risentono
- **Python 3.10+**; dalla 3.12 le librerie si installano nelle versioni esatte provate, verificate con l'impronta (`python-service/requirements.lock`)
- **Memoria**: un confronto fra due riprese da 25 megapixel usa fino a 3 GB. Il motore ne fa al massimo due insieme, gli altri aspettano
- **ffmpeg**, solo per le animazioni in MP4: senza, si ha la GIF
- Un client OAuth Copernicus Data Space Ecosystem (gratuito) se si vuole il fetch automatico da Sentinel-2 — non necessario per Esri (uso leggero) né per il solo caricamento manuale

## Installazione

```bash
git clone https://github.com/Indr1d-C0ld/OrbitalEye.git
cd OrbitalEye
```

### 1. Permessi

```bash
bash fix_permissions.sh
```

Non serve sudo: imposta proprietario/gruppo su tutto il progetto (auto-rileva il tuo utente; passa `bash fix_permissions.sh utente gruppo` per specificarli esplicitamente), rende scrivibili da webserver e servizio Python le cartelle condivise (`storage/*`, `webapp/data/`) senza lasciarle leggibili ad altri utenti della macchina (il database contiene token e credenziali), restringe i file con segreti e isola il virtualenv Python.

### 2. Servizio Python (motore di analisi)

```bash
cd python-service
./run.sh   # primo avvio: crea il venv, installa le dipendenze, copia .env.example in .env
```

Ferma il processo (Ctrl+C) e apri `.env`: imposta almeno

- `SERVICE_API_KEY`: una stringa lunga e casuale (es. `openssl rand -hex 32`)
- `STORAGE_ROOT`: percorso assoluto della cartella `storage/` del progetto — deve combaciare con `storage_root` in `webapp/config/config.php`

Le credenziali Sentinel Hub/Esri possono restare vuote qui: si impostano più comodamente dalla pagina **Impostazioni** del webapp una volta online.

**Rilevamento automatico (facoltativo).** Il modello (37 MB) non è nel repository: per installarlo

```bash
bash python-service/tools/fetch_detector_model.sh
```

Lo script scarica YOLO11s-OBB dalle release ufficiali Ultralytics e lo converte in ONNX, eseguito poi con OpenCV senza dipendenze aggiuntive. La conversione usa PyTorch in un ambiente temporaneo (~300 MB scaricati, ~1,5 GB su disco) che lo script cancella alla fine. Senza il modello tutto il resto funziona; il pannello di rilevamento risponde che il modello non è installato.

Facoltativi anche:
- **Modello "accurato"** (YOLO11m-OBB, ~80 MB): meno frammenti e doppioni, tempo circa triplo. Si installa con `VARIANT=m bash python-service/tools/fetch_detector_model.sh`. Se il download di PyTorch si interrompe a metà, scarica il file `.whl` con `curl -C -` e passalo con `TORCH_WHEEL=percorso.whl`.
- **Libreria visiva** (DINOv2-small di Meta, Apache-2.0, 88 MB, da Hugging Face): si installa con `bash python-service/tools/fetch_embedding_model.sh`.
- **Classificatore MAR20** (richiede la libreria visiva): il dataset [MAR20](https://gcheng-nwpu.github.io/) (1,2 GB, licenza CC BY-NC 4.0, solo uso non commerciale e di ricerca) si scarica a mano dalla pagina degli autori e si estrae fuori dal sito web; poi `python-service/venv/bin/python python-service/tools/train_type_classifier.py /percorso/MAR20` calcola i vettori (un'ora o due di CPU) e crea `python-service/models/mar20-types.npz` (37 KB). Né il dataset né il risultato vanno pubblicati.

Riavvia il servizio di analisi dopo l'installazione.

Per tenerlo sempre attivo è incluso un unit systemd già pronto (adatta `User=` e i percorsi al tuo ambiente prima di installarlo — vedi il commento nel file):

```bash
sudo cp python-service/orbitaleye-analysis.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now orbitaleye-analysis
sudo systemctl status orbitaleye-analysis   # deve essere "active (running)"
```

### 3. Webapp PHP

```bash
cp webapp/config/config.example.php webapp/config/config.php
```

Modifica `config.php`:
- `python_service_key` deve combaciare con `SERVICE_API_KEY` del `.env` Python
- `storage_root` deve combaciare con `STORAGE_ROOT`

Voci facoltative, spiegate nel file di esempio:

| Voce | A che serve |
| --- | --- |
| `https_url` | Indirizzo HTTPS del sito: chi arriva in chiaro da un altro computer viene mandato lì. Consigliata se il sito si apre anche con l'indirizzo IP |
| `hsts_max_age` | Dice al browser di usare solo HTTPS (HSTS). Vale per **tutto il dominio e per ogni porta**: non attivarla se sullo stesso nome c'è un altro servizio in HTTP |
| `max_jobs` | Lavori in background eseguiti insieme (3) |
| `db_wal` | `false` se il database sta su un disco di rete |

### 4. Webserver

Il **document root** del virtual host Apache deve puntare a `webapp/public` (non alla cartella del progetto intera). Due modi comuni per farlo:

**A. Vhost dedicato** (dominio o sottodominio proprio):

```apache
<VirtualHost *:443>
    ServerName orbitaleye.tuo-dominio.tld
    DocumentRoot /percorso/a/OrbitalEye/webapp/public
    <Directory /percorso/a/OrbitalEye/webapp/public>
        AllowOverride All
        Require all granted
    </Directory>
</VirtualHost>
```

**B. Sottopercorso di un vhost esistente** (es. `https://tuo-dominio.tld/orbitaleye/`), tramite `Alias`:

```apache
    Alias /orbitaleye /percorso/a/OrbitalEye/webapp/public
    <Directory /percorso/a/OrbitalEye/webapp/public>
        Options -Indexes
        AllowOverride All
        Require all granted
    </Directory>
```

In entrambi i casi, i file `.htaccess` già presenti fanno da rete di sicurezza aggiuntiva: con l'opzione B, in particolare, ogni richiesta sotto `/orbitaleye/` viene rimappata direttamente su `webapp/public`, quindi il resto dell'albero del progetto (`python-service/`, `storage/`, `webapp/src`, `webapp/config`, `webapp/data`) non è raggiungibile da nessun URL.

Uno script `deploy_apache.sh` è incluso come riferimento per inserire automaticamente il blocco `Alias` in un vhost Debian/Ubuntu standard (`000-default.conf`/`000-default-le-ssl.conf`): backuppa i file prima di modificarli e verifica la sintassi prima di ricaricare Apache. Leggilo e adattalo al tuo ambiente prima di eseguirlo — ogni installazione è diversa.

## Primo avvio

Apri il sito: verrai reindirizzato a `setup.php` per creare l'account operatore (username + password, uno solo — OrbitalEye è pensato per uso mono-utente/personale). La pagina chiede il **codice di installazione**, che dimostra che sei tu ad avere accesso al server: si legge con

```bash
sudo cat webapp/data/setup-code.txt
```

Il file nasce alla prima apertura della pagina e sparisce una volta creato l'account. Da lì:

1. **Impostazioni** → inserisci le credenziali Sentinel Hub/Esri (opzionali) e i parametri di analisi predefiniti.
2. **Nuovo Studio** → crea uno studio per un'area di interesse, disegnandola sulla mappa integrata, scrivendone le coordinate o indicandone solo il centro.
3. Nella pagina dello studio: carica manualmente due riprese, oppure scaricale da Copernicus (scegli due passaggi dall'elenco) o da Esri (immagine attuale e versioni storiche), selezionale come **A (prima)** e **B (dopo)**, regola soglia/filtri (o usa un preset di sensibilità) ed esegui il confronto.
4. Esplora i risultati: overlay, heatmap, contorni, maschera, slider prima/dopo. Clicca una regione rilevata (nella lista o direttamente sull'immagine) per ingrandirla, o trasformala in un'annotazione con un click.
5. Salva i confronti interessanti in **Libreria** ed esportali (ZIP con immagini + report) quando serve condividerli o archiviarli.

## Guida all'uso

### Pipeline di analisi (sintesi)

1. **Allineamento** (dalle coordinate geografiche se disponibili, altrimenti ORB + RANSAC; rifinito con ECC sub-pixel, che resta solo se la somiglianza misurata migliora) — corregge piccoli disallineamenti tra le due riprese prima di confrontarle; se viene dai soli dettagli delle immagini con poca fiducia, il confronto è segnato come **incerto**; i bordi privi di dati reali generati dal riallineamento vengono esclusi dal calcolo per evitare falsi positivi lungo il perimetro.
2. **Enhancement opzionale** — bilanciamento del bianco, riduzione rumore, CLAHE, equalizzazione istogramma, gamma, sharpening, desaturazione, contorni (tutti con parametri regolabili), applicato a entrambe le riprese in modo coerente prima del confronto.
3. **Differenza**:
   - robusta, per l'alta risoluzione: colori uniformati in L\*a\*b\*, distanza di colore fra celle di 2 m;
   - SSIM: si concentra sui cambi strutturali, adatta a Sentinel;
   - differenza assoluta: più veloce, più sensibile a variazioni di luce e colore non legate a cambiamenti reali.

   In automatico la scelta dipende dal dettaglio reale delle riprese. Se è diverso, la più nitida viene prima portata al dettaglio dell'altra; le nuvole di Sentinel-2 e le zone senza dati restano fuori.
4. **Soglia** — manuale o Otsu automatica.
5. **Pulizia** — apertura/chiusura morfologica + filtro per area minima del blob, per scartare rumore fotografico e micro-disallineamenti residui.
6. **Report grafico** — overlay in falso colore con bounding box numerate e cliccabili, heatmap, contorni, maschera binaria, visore A/B.
7. **Statistiche** — superficie variata (%), numero di regioni e, quando la scala reale della ripresa è nota, aree in m²/km² (totale e per regione).

### Indicare l'area

Nel nuovo studio e nelle sezioni Copernicus ed Esri l'area si indica in tre modi, che restano sincronizzati: disegnandola sulla mappa, scrivendo i quattro campi **Min/Max Lon/Lat**, oppure indicando solo il **centro**.

- **Formati accettati**, sia nei quattro campi sia nel centro:
  - gradi decimali, anche con la virgola: `37.4077` · `37,4077`;
  - gradi, primi e secondi: `37°24'27.6"N` · `37 24 27.6 N` · `N 37° 24′ 27″`;
  - gradi e primi decimali: `37°24.46'N`;
  - emisfero con N/S/E/W (O = ovest), prima o dopo il numero, oppure il segno;
  - **UTM** (`33S 495000 4140000`) e **MGRS** (`33SVB1234567890`, di cui si prende il centro del quadrato);
  - forme compatte di NOTAM e carte: `372428N0145446E` · `37-24-28N 014-54-46E`;
  - link di Google Maps e Google Earth, OpenStreetMap, Bing, Apple Maps, Yandex, Copernicus Browser, Zoom Earth, Wikimapia, Esri Wayback e `geo:`. Un link abbreviato va prima aperto nel browser.
- **UTM e lettera S:** è la fascia 32–40° nord oppure l'emisfero sud. Dove il punto può essere entrambi la piattaforma lo dice; `21 SUD 400260 4257680` toglie il dubbio.
- **Conversione:** tutto avviene nel browser, senza richieste esterne. Ogni campo viene riscritto in gradi decimali e sotto compare cosa è stato riconosciuto.
- **Errori:** sono spiegati, per esempio una longitudine scritta in un campo Lat, e il campo si colora di rosso.
- **Coppia in un solo campo:** riempie l'angolo di quel campo, sud-ovest per Min e nord-est per Max.
- **Ordine delle coppie:** latitudine, longitudine. L'ordine si inverte da solo solo se il primo valore supera 90 o se lo dicono le lettere N/S/E/W; per una coppia ambigua conviene guardare il riscontro sotto i campi.
- **Centro dell'area:** il punto scritto diventa il centro e l'area si ricalcola attorno.
  - Mantiene le dimensioni di quella attuale; cambiando **Lato** diventa un quadrato di quel lato.
  - Senza un'area, il lato predefinito è 1 km per Esri, 5 km per Copernicus e 2 km per un nuovo studio.
  - I campi Min/Max restano modificabili e sono loro a decidere cosa si scarica.
  - Disegnando un'area, il centro mostra quello della nuova.

### Scegliere le immagini da confrontare

- **Sentinel-2** (sezione Copernicus): imposta il periodo e premi **Cerca passaggi**. Ogni riga è un passaggio con data e ora UTC, satellite, nuvole e copertura *sulla tua area*; scegli due passaggi sgombri e scaricali. A ~10 m per pixel servono aree di qualche chilometro.
- **Sentinel-1** (radar): utile quando le nuvole coprono l'area per settimane o per osservare di notte. Piste e piazzali appaiono scuri, edifici e oggetti metallici — velivoli compresi — punti chiari. Per confrontare due riprese radar scegli passaggi **della stessa orbita** (stessa geometria di vista): da orbite diverse le strutture sono viste da lati opposti e quasi tutto risulterebbe "cambiato". La piattaforma lo segnala.
- **Esri, versioni storiche**: **🕰 Versioni storiche** elenca le immagini diverse disponibili nell'archivio Wayback per l'area, con data reale, sensore e risoluzione; le versioni dell'archivio che contengono la stessa acquisizione sono raggruppate ("+N"). Le immagini storiche e quella attuale della stessa area sono già allineate pixel per pixel. Il confronto automatico tra immagini sub-metriche di anni e sensori diversi è sensibile a ombre, colori e vegetazione: usa soglie più alte e un'area minima più grande, o guarda le due immagini nel visore A/B.
- Se due riprese sono **la stessa acquisizione** (stesso passaggio, o la stessa immagine Esri scaricata due volte o in due versioni dell'archivio), il confronto lo dice: le differenze misurate vengono solo da risoluzione, ritaglio o elaborazione.

### Confrontare a occhio: il visore A/B

Si apre da uno studio, con due riprese selezionate (**⧉ Visore A/B**), oppure dai risultati di un confronto.

- **Affiancate**: due riquadri che si muovono insieme. **Tendina**: il cursore si trascina o si sposta con le frecce. **Alternanza**: A e B si scambiano allo stesso posto, da sole (barra spaziatrice) o a mano (X): è il modo più rapido per vedere che cosa è comparso. **Dissolvenza**: B in trasparenza su A.
- **Allineamento**: dalle coordinate delle due riprese, che possono avere aree, rotazioni e risoluzioni diverse. Aperto da un confronto, il visore usa l'allineamento calcolato lì. Se resta uno scarto, le frecce di **Allineamento fine di B** lo correggono e mostrano i metri.
- **Coordinate**: sotto le immagini, il punto sotto il puntatore nel formato scelto. **C** lo copia; il tasto destro ci mette anche un segnaposto. **Vai a** accetta gli stessi formati di [Indicare l'area](#indicare-larea), link di mappe compresi.

### GeoTIFF

In **Carica manualmente → Importa un GeoTIFF**. Il file si invia a pezzi, fino a 2 GB.

- **Sistema di coordinate**: qualunque codice EPSG, UTM e Gauss-Boaga compresi. Se il file ha una posizione ma non dice in quale sistema, lo si indica, senza doverlo inviare di nuovo. Un file senza posizione viene rifiutato: si carica come immagine.
- **Bande**: si usano quelle che il file dichiara come rosso, verde e blu, altrimenti le prime tre; la quarta come infrarosso, per NDVI, NDWI e falso colore. Si possono scegliere a mano.
- **16 bit e virgola mobile**: portati a 8 bit con un unico intervallo per tutte le bande visibili, che conserva i colori; l'intervallo resta nei metadati.
- **Dettaglio**: la copia di lavoro sta nei 25 megapixel. **Solo l'area dello studio** ritaglia prima di ridurre, così un file molto esteso conserva la sua risoluzione.
- **Originale**: resta intero, con la sua impronta SHA-256, e si scarica dalla vista di analisi.
- **In uscita**: **GeoTIFF** nella vista di analisi e nel menu GIS di un confronto. I pixel non vengono ricampionati; per un'area ruotata la rotazione sta nella georeferenza, che QGIS e gli altri programmi leggono.

### Sentinel nel tempo

Dallo studio, **🛰 Sentinel nel tempo**. Servono le credenziali Copernicus.

**Serie temporali.** Si scelgono l'area dello studio o una zona, il periodo e i sensori. Ogni punto è la media dell'area a un passaggio; i passaggi con troppe nuvole restano fuori, e così i pixel innevati, che somiglierebbero a terreno bruciato.

- **Area**: rende al meglio su una zona omogenea (un bosco, un invaso, un deposito, un campo). Su una città intera i cambiamenti si annullano nella media.
- **Che cosa ci si aspetta**: la fascia grigia unisce l'andamento degli ultimi passaggi e i valori della stessa stagione negli anni prima. Servono almeno quattro passaggi sereni negli ultimi cento giorni; altrimenti non si giudica.
- **Sorveglianza**: con **Sorvegliata** la serie si aggiorna ogni due giorni con il cron e avvisa delle anomalie nuove. La sensibilità bassa segnala meno.
- **Come leggere un'anomalia**: dice che il valore è insolito, non perché. Se nell'area c'è acqua lo segnala, perché il suo livello sposta anche gli altri indici. Provato su dati veri: l'incendio di Palisades è l'unico evento in tre anni; un bosco tranquillo della Foresta Nera non dà nessun allarme in tre anni; un campo di grano segnala crescita, raccolto e cambio di coltura; la riva di un lago artificiale, il livello che sale e scende.
- **Acqua**: è la parte dell'area con NDWI positivo e quasi nera a 1,6 µm. La seconda condizione serve sui piazzali di cemento chiaro e sui tetti bianchi, che per il solo NDWI sembrano acqua: su un aeroporto se ne contava in media il 12%, ora quasi niente. L'acqua vera, anche torbida, resta riconosciuta. Le ombre nette, di nuvole o di edifici col sole basso, possono ancora contare per qualche punto percentuale.
- **Radar**: ogni orbita è una serie a sé, perché cambia il lato da cui il satellite guarda.

**Danni agli edifici.** Si indica la data dell'evento e si preme **Cerca i passaggi**: compaiono le orbite utilizzabili e il costo, poi si calcola la mappa. Servono almeno due passaggi dopo l'evento sulla stessa orbita, di norma due o tre settimane. Se ne calcola una alla volta, e un'area con un lato sotto i 640 m viene allargata fino a lì.

- **Soglia**: più è alta, meno edifici danneggiati si trovano ma più sono sicuri. Sugli edifici controllati a mano dagli autori del metodo, con 3,3 sono veri 70 danni segnalati su 100 e se ne trovano 82 su 100; con 4 sono 78 e 63.
- **Controllo**: quanto rumore c'è dipende dal posto e dalla stagione. Ad Antakya la soglia 3,3 segnava un terzo del costruito già prima del terremoto. OrbitalEye ripete il calcolo sugli ultimi passaggi prima dell'evento e propone la prima soglia con cui il rumore è al massimo un decimo di ciò che segna; **Mostra il controllo** lo disegna sulla mappa.
- **Limiti**: misura un cambiamento, non la causa. Anche demolizioni e cantieri lasciano questo segno. La risoluzione è di 10 m: indica isolati, non singole case.

**Bruciato, vegetazione, acqua.** Nel confronto fra due riprese Sentinel-2 compaiono le viste **🔥 Bruciato**, **🌿 Vegetazione** e **💧 Acqua**, con le superfici e la legenda. Nuvole e neve, in una qualsiasi delle due riprese, restano fuori dal conto. L'acqua si riconosce anche dalle onde corte; se una ripresa non le ha, un piazzale chiaro può sembrare acqua. Le classi di gravità sono quelle di Key e Benson usate anche da EFFIS: una prima valutazione, da tarare sul terreno. Le riprese scaricate prima di questa versione non hanno le onde corte: per il bruciato vanno scaricate di nuovo.

**Quanto costa.** Il piano gratuito dà 10.000 unità al mese. Indicativamente:

| Operazione | Unità Copernicus |
|---|---|
| Serie Sentinel-2 di tre anni, zona di 1 km² | 9 |
| Serie Sentinel-2 di tre anni, area grande | 54 |
| Serie Sentinel-1 di tre anni, zona di 1 km² | da 3 a 18 |
| Serie Sentinel-1 di tre anni, area grande | da 16 a 95 |
| Mappa dei danni, 7 × 8 km e tre orbite | 290 |

Il radar varia con il numero di orbite che coprono il posto. Le stime sono state confrontate con i costi dichiarati dal servizio. Il consumo del mese è in **Impostazioni**. Conta solo ciò che chiede OrbitalEye, non altri programmi con lo stesso account.

### Fonti incrociate

Dallo studio, **⌖ Fonti incrociate**. Due fonti indipendenti che dicono la stessa cosa valgono più di una; questa pagina le mette sulla stessa mappa e sulla stessa cronologia.

**Passaggi dei satelliti.** Per i dati gratuiti l'orario dice quando arriverà la prossima ripresa: *probabile* se il satellite guarda di sicuro lì, *possibile* se dipende dal piano di ripresa. I commerciali riprendono su ordinazione: un passaggio dice che *potrebbero* guardare, non che lo faranno. **Calendario** scarica un file `.ics`.

**Aerei.** L'elenco mostra chi trasmette in quel momento. Con **Annota chi passa** il cron lo legge ogni quarto d'ora e tiene un registro con primo e ultimo avvistamento, conservato per un anno. **L'assenza non prova niente**: chi spegne il transponder non compare, e dove non ci sono ricevitori non compare nessuno.

**Punti di calore.** Ogni punto è il centro di un pixel di circa 375 m: la posizione è indicativa. Una torcia o un altoforno brillano sempre nello stesso luogo; un punto nuovo dove non ce n'erano è quello che interessa. Con **Avvisa se ne compaiono** arriva un alert solo per i luoghi nuovi, cioè dove negli ultimi 30 giorni non ce n'erano.

**Navi dal radar.** Usa la quota Copernicus, con il costo indicato prima: da circa 1 unità per una rada a circa 60 per un golfo di 14 × 15 km, passaggi di confronto compresi.

- **Che cosa vede**: navi di metallo da circa 30 m in su. Barche piccole e scafi in legno o vetroresina sfuggono.
- **Quanto sbaglia**: 20–30 m sulla lunghezza; l'asse dice com'è orientata la nave, non da che parte va. Vicino alla riva, segnalata a parte, dighe, banchine e gru possono sembrare navi. Se dove sta una nave i passaggi prima non arrivano, la pagina dice che non si è potuto controllare se è un punto fisso.
- **Chi non trasmette**: OrbitalEye non riceve l'AIS. Il pulsante apre un servizio esterno sulla posizione e sul giorno, per vedere quali di quelle navi trasmettevano.

**Animazioni.** Dalle riprese dello studio o dagli archivi. Per un confronto onesto fra gli anni conviene scegliere sempre gli stessi mesi: la vegetazione cambia più fra gennaio e luglio che fra un anno e l'altro. I colori hanno una scala sola per tutte le date. Dicembre, gennaio e febbraio insieme sono un inverno solo, a cavallo di due anni. Un anno senza un passaggio pulito resta fuori ed è elencato: per esempio il 2012, in cui c'era solo Landsat 7 con il sensore guasto.

**Rapporti.** Dallo studio, **📄 Rapporti**.

- **Giudizi**: la *probabilità* dice quanto è atteso che un giudizio sia vero, la *fiducia* quanto sono solide le fonti. Sono due cose diverse e il rapporto le tiene separate.
- **Capitoli automatici**: cronologia, arrivi e partenze, anomalie, danni, calore, aerei, navi, riprese con le impronte. Una fonte senza risultati è dichiarata, distinguendo chi non ha visto niente da chi non è stato consultato.
- **Edizioni**: **Emetti** conserva una copia che non cambia più; il file è controllato con la sua impronta ogni volta che lo si scarica, e con le riprese a ogni verifica del registro di custodia. Per il PDF basta stamparlo dal browser.
- **Riservatezza**: le coordinate compaiono solo se lo chiedi. Senza, restano fuori anche gli orari, le marche degli aerei e la potenza esatta dei punti di calore, con cui il posto si ritroverebbe negli archivi pubblici, e le posizioni nei nomi delle riprese. Ciò che scrivi tu compare com'è: rileggilo.
- **Testo non salvato**: se la sessione scade mentre scrivi, dopo l'accesso la pagina propone di riprenderlo.

### Ora dello scatto dall'ombra

Nella vista di analisi, in **Altezza e ora dalle ombre**: si indica la data, si preme **Ricava l'ora da un'ombra** e si traccia l'ombra di un oggetto verticale e sottile, dalla base alla punta. OrbitalEye ricava da che parte era il sole e l'ora UTC corrispondente, con il margine dovuto alla lunghezza dell'ombra, e la usa per le altezze.

Serve una ripresa con la posizione e una data certa. Più l'ombra è lunga, più l'ora è precisa: conviene ripetere con due o tre oggetti. Provato su un'immagine di Antakya con l'ora nota (08:24 UTC): dalla direzione del sole nei metadati si ottiene 08:24, da un'ombra di 15 m tracciata a mano 08:16, con margine fra 08:05 e 08:27.

### Catena di custodia

Serve a dimostrare che l'immagine di un report è quella acquisita, e quando.

- **Al salvataggio** ogni file riceve l'impronta SHA-256. Le riprese già in archivio la ricevono al primo giro del cron o alla prima verifica, segnate come *registrate dopo*: l'impronta garantisce il file da quella data in poi, non prima.
- **Verifica**: dal riquadro **Catena di custodia** della vista di analisi, oppure per tutto l'archivio dalla pagina **Registro**. Il cron controlla a rotazione le riprese non verificate da un mese.
- **Sigillo**: numero e impronta dell'ultima riga del registro, scritti in ogni report esportato. Chi può scrivere nel database potrebbe ricalcolare tutto il registro; confrontando il sigillo di un report conservato altrove, nella pagina **Registro**, la riscrittura si scopre. Non è una marca temporale qualificata: per un uso legale va aggiunta da un servizio esterno.
- **Confine**: la catena comincia quando il file arriva a OrbitalEye. Non dice nulla su ciò che la fonte ha fatto prima.

### Identificare velivoli, navi e veicoli

- **Dalle misure**: nella vista di analisi, con lo strumento Misura traccia l'apertura alare (da un'estremità all'altra delle ali; per un elicottero il diametro del rotore) e la lunghezza (dal muso alla coda). Etichettandole "apertura alare" e "lunghezza" vengono scelte da sole nel riquadro **Identifica velivolo dalle misure**. Scegli la forma delle ali che vedi sulla ripresa e premi **Trova tipi compatibili**. Con **🏷 Annota** il tipo scelto diventa un'annotazione intorno al velivolo, con un punto di domanda: è un'ipotesi da confermare guardando motori, impennaggi, forma della fusoliera.
- **Automaticamente**: **🎯 Rileva oggetti** trova aerei, elicotteri, navi e veicoli. I lati dei riquadri sono un limite superiore delle dimensioni (includono margine e spesso l'ombra), e i tipi compatibili ne tengono conto. Scegli un tipo fra quelli proposti e salva come annotazioni. Il modello può sbagliare o mancare oggetti, soprattutto piccoli: l'opzione **Cerca anche oggetti piccoli** ingrandisce l'immagine prima del rilevamento ed è più lenta (su un processore desktop di qualche anno, da qualche secondo a un paio di minuti).
- **Il tipo, dal rilevamento**: nella tabella degli oggetti rilevati, per ogni velivolo, compaiono tre righe:
  - i tipi compatibili con le misure della sagoma;
  - "👁 simile a": i tipi più simili per aspetto fra quelli che hai già identificato;
  - "🛩 MAR20": per i 20 tipi militari che il classificatore conosce.

  La ★ segna l'indizio più forte. Per una nave ci sono le misure dello scafo e le classi navali compatibili; per un veicolo la classe di lunghezza. Clic su un tipo per usarlo come etichetta.
- **Verifica**: ✓ conferma un oggetto (con il tipo scelto), ✗ lo scarta, ✎ corregge classe e tipo, 🎯 su un'annotazione segna un oggetto che il rilevamento non ha trovato. Le verifiche alimentano la libreria visiva e la pagina **Qualità del rilevamento**, che misura sui tuoi dati quanto rilevamento e identificazione sono affidabili.
- **Fra due date**: nel confronto, con l'opzione "Confronta anche gli oggetti" (attiva di serie), il riquadro **Oggetti** e l'elenco **Oggetti comparsi e spariti** dicono cosa è cambiato oggetto per oggetto. Un velivolo spostato di qualche decina di metri risulta sparito da un posto e comparso in un altro. Uno diverso nella stessa piazzola, con dimensioni diverse, risulta sostituito.
- **Nel tempo**: il pannello **Storico dell'area** dello studio riassume, data per data, conteggi e tipi identificati; **Rileva sulle riprese mancanti** esegue il rilevamento su tutte le riprese adatte, e **CSV** esporta la tabella. Con ▦ su un rettangolo o un poligono disegnato su una ripresa crei una **zona di conteggio** (un piazzale, una banchina, un deposito): lo storico conta gli oggetti al suo interno in ogni ripresa dello studio.

### Annotazioni, misurazioni e regioni

Le annotazioni sono forme vettoriali disegnabili a mano — **rettangolo, polilinea, poligono** (vertici trascinabili) — su qualunque vista, con colore, etichetta e note. Sono persistenti e legate alla ripresa/confronto. Le regioni rilevate automaticamente diventano annotazioni con un click ("✎ Annota"), preservando le coordinate esatte del rilevamento.

Nella vista di analisi ripresa singola sono disponibili anche **misurazioni** di distanza reale sul terreno (persistenti, con etichette), la **stima di altezza da ombra** (un intervallo, finché non si indica l'ora dello scatto, che si può [ricavare dall'ombra](#ora-dello-scatto-dallombra)) e una **barra di scala** sovrapponibile. Un'annotazione si sposta trascinandone il bordo; dentro se ne può disegnare un'altra. Annotazioni, misurazioni e scala possono essere **incorporate a scelta** nelle immagini salvate o condivise.

### Condivisione ed export

- **Condivisione** (Telegram / X) di una ripresa, di un confronto o del riepilogo di uno studio: gesto sempre manuale e previewabile, con didascalia modificabile e registro di controllo. Nessun contenuto viene mai pubblicato automaticamente.
- **Data e fonte**: la didascalia proposta riporta la data reale dell'immagine (non quella del download) e l'attribuzione richiesta dalla fonte.
- **Formato**: *Scheda di pubblicazione* (predefinito) — l'immagine con una fascia in basso: titolo (modificabile), data reale e sensore, barra di scala, freccia del nord (ruotata per le aree ruotate) e attribuzione completa; *Scheda con Prima e Dopo affiancate* per i confronti, con data su ciascuna; *Striscia data e fonte*; *Solo immagine*. Le immagini sono composte sul server, quindi Telegram, la copia per X (**📋 Copia**) e l'anteprima (**👁 Anteprima**) sono identiche. Data, fonte e scheda non vengono mai scritte nelle riprese salvate in archivio né nel frammento per la ricerca inversa. La scheda non riporta coordinate: compaiono solo nel riquadro dei dati tecnici, se lo attivi.
- **Firma OrbitalEye** (attiva di serie, disattivabile): «**OrbitalEye** · github.com/Indr1d-C0ld/OrbitalEye», in piccolo in basso a destra. Nella scheda sta sotto la fascia, nella striscia in coda al testo, con *Solo immagine* in un'etichetta discreta nell'angolo; anche sulle riprese dell'album.
- **Riquadro dati tecnici** (spento di serie, perché rivela la posizione): un riquadro sotto l'immagine, che non la copre, per chi deve valutare o ritrovare l'immagine.
  - *Ripresa o ritaglio:* fonte, sensore con fornitore e prodotto, data di acquisizione (con l'ora UTC per Sentinel), risoluzione del sensore e scala dell'immagine, orbita e nuvole (Sentinel), data del download; centro e box SO·NE in gradi decimali WGS84 ed estensione dell'area mostrata (del solo frammento, per un ritaglio), orientamento se ruotata; elaborazioni (ritaglio, regolazioni, filtri, annotazioni incluse, sovrapposizioni); oggetti del rilevamento automatico nell'area mostrata, da verificare; ora di composizione.
  - *Confronto o riepilogo:* data, sensore e fonte di Prima e Dopo, scala, centro, box ed estensione, vista pubblicata, allineamento, metodo di confronto, variazione (% dell'area e m²), pre-elaborazione, oggetti comparsi e spariti.
- **Album e file a piena risoluzione** (Telegram): per un confronto, un album con l'immagine principale e le due riprese a piena dimensione, ciascuna con la propria data; per qualunque condivisione, la stessa immagine anche come file, senza la compressione di Telegram.
- **Revisione**: con una chat di revisione configurata, l'opzione **Passa dalla revisione** (attiva di default) manda il contenuto prima lì, con un link alla pagina **📤 Pubblicazioni**. Lì si vede com'è, si può correggere la didascalia, e lo si **approva** — solo allora parte, identico, verso il canale — o lo si **scarta**. La chat di revisione riceve l'esito. Il bot non riceve comandi da Telegram: l'approvazione avviene sempre nella piattaforma, dopo il login.
- **Export GIS** (KML, GeoJSON, GeoTIFF), pronto per Google Earth / QGIS, da una ripresa o da un confronto: impronta delle riprese, annotazioni, misurazioni, oggetti rilevati, zone di conteggio e, per un confronto, differenze e oggetti comparsi, spariti o rimasti. I file contengono coordinate: sono per l'analista, non per la pubblicazione. La conversione in coordinate geografiche è esatta anche per le riprese ruotate e per ritagli e copie derivate (che conservano l'area geografica della sorgente); solo per un'immagine caricata a mano senza alcun riferimento viene usata, con un avviso esplicito, l'area dello studio.
- **Singola immagine**: download diretto con nome file descrittivo.
- **Confronto**: ZIP con le due riprese originali, le immagini di risultato, i livelli GIS, un report HTML autonomo (apribile offline, con tutti i parametri/statistiche/regioni/annotazioni e la scheda di provenienza di ogni ripresa), gli stessi dati in JSON e le impronte dei file in `SHA256SUMS.txt`, da controllare con `sha256sum -c`. Gli originali delle fonti entrano fino a 200 MB ciascuno.
- **Libreria**: export massivo (tutta la libreria, il risultato di una ricerca, o una selezione) in un unico ZIP con una sottocartella per confronto, senza gli originali delle fonti.

## Configurazione avanzata

Dalla pagina **Impostazioni** puoi modificare in qualunque momento, senza toccare file:
- Credenziali Copernicus (Sentinel Hub) e token Esri (sincronizzate automaticamente col servizio Python)
- Fonti personali: livelli di un servizio WMS o WMTS, oppure modello URL (con nome, attribuzione e zoom massimo)
- Bot Telegram per la condivisione (token + chat id; restano nel DB, mai in un file versionato), chat di revisione facoltativa e indirizzo pubblico della piattaforma (per il link "approva" nei messaggi di revisione)
- Parametri di analisi predefiniti (metodo diff, soglia, area minima blob, kernel morfologico, opacità overlay)
- **Avvisi degli alert**: la chat Telegram che li riceve e quanto dicono (vedi sotto)
- Password dell'account; il pannello **Accessi** elenca gli ultimi accessi e i tentativi falliti

I segreti salvati (Client Secret, chiave Esri, token del bot) non vengono più mostrati: un campo lasciato vuoto non li cambia, la casella accanto li rimuove.

Per inviare file più grandi dei limiti dell'API pubblica di Telegram si può
usare un [server Bot API locale](https://github.com/tdlib/telegram-bot-api):
basta indicarne l'indirizzo in `webapp/config/config.php` con la chiave
`telegram_api_base` (vedi `config.example.php`).

Lo **scaricamento pianificato** richiede una voce cron che invochi
periodicamente `webapp/cli/run_scheduled_downloads.php` (es. ogni 6 ore); le
pianificazioni si creano e si gestiscono dall'interfaccia (sezione
scaricamento di uno studio e pagina **Pianificazioni**). Ogni controllo
verifica prima se la fonte ha qualcosa di nuovo (catalogo Copernicus,
metadati Esri) e scarica solo in quel caso: un controllo senza novità costa
una richiesta leggera e ha esito "niente di nuovo". Lo stesso cron aggiorna le
[serie sorvegliate](#sentinel-nel-tempo) ogni due giorni ed esegue
anche la **manutenzione dello storage**: le anteprime mai salvate e i resti dei
confronti interrotti vengono rimossi dopo 48 ore; i confronti riusciti restano
nella cronologia dello studio finché non li elimini. Lo stesso giro registra le
impronte che mancano e verifica una parte dell'archivio (vedi [Catena di custodia](#catena-di-custodia)). Un'esecuzione alla volta (lock), e le
pianificazioni rispettano la cadenza impostata anche se il giro precedente è
terminato qualche secondo dopo l'orario del cron.

Il **registro degli aerei** ha bisogno di una seconda voce, ogni quarto d'ora: un
aereo attraversa un'area in pochi minuti e il giro ogni sei ore non lo vedrebbe.
Se nessuno studio lo usa, lo script finisce subito senza toccare la rete.

```cron
*/15 * * * * php /percorso/a/OrbitalEye/webapp/cli/sample_sources.php >/dev/null 2>&1
```

- **Errori**: un controllo non riuscito si ripete al giro del cron successivo,
  poi a distanze crescenti fino a un giorno, senza aspettare l'intervallo intero. Al
  terzo errore di fila parte un alert, e un altro quando torna a funzionare.
- **Aggiornamenti Esri**: una data nuova va letta uguale in due giri distinti
  prima di scaricare. Il servizio dei metadati a volte risponde male per
  qualche minuto, e un solo giro bastava a dare un falso aggiornamento.
- **Cron fermo**: se il controllo non gira da più di un giorno, la pagina
  **Pianificazioni** e il menu lo dicono.
- **Avvisi su Telegram** (facoltativi): in **Impostazioni** indica una chat
  privata con il bot, o un gruppo ristretto, diversa dal canale delle
  condivisioni, perché gli avvisi dicono quali luoghi sorvegli. Partono solo
  testi, mai immagini; con il contenuto *Minimo* il messaggio dice soltanto
  quanti alert ci sono. Se Telegram non risponde restano in coda e ripartono al
  giro dopo, per tre giorni. Il pulsante che apre la piattaforma richiede un
  indirizzo pubblico con un dominio; altrimenti l'indirizzo compare nel testo.

### API per le app

L'[app per Android](app-android/README.md), o un programma proprio, usa gli stessi indirizzi delle pagine in `api/`, con una chiave al posto della sessione:

```bash
curl -H 'X-OrbitalEye-App: 1' -H 'Content-Type: application/json' \
     -d '{"username":"…","password":"…","device":"il mio programma"}' https://esempio.org/orbitaleye/api/token.php
curl -H 'Authorization: Bearer <chiave>' https://esempio.org/orbitaleye/api/overview.php
```

- La chiave si vede una volta sola: nel database ne resta l'impronta. Decade dopo 90 giorni senza uso o cambiando la password, e si revoca da **Impostazioni → Dispositivi collegati**.
- Apre le API e le immagini, mai le pagine del sito. Se il server non passa l'intestazione `Authorization` a PHP, vale anche `X-OrbitalEye-Token`.
- `overview.php`, `studies.php`, `captures.php` e `comparisons.php` danno in JSON stato, studi, riprese (con le coordinate di ogni punto dell'immagine) e confronti; date in UTC, nessun percorso del server.

### Salvataggio e pulizia

- **Salvataggio**: servono il database (`webapp/data/orbitaleye.sqlite`), la cartella `storage/` e i due file di configurazione. Il database si copia anche a sito acceso con `sqlite3 webapp/data/orbitaleye.sqlite "VACUUM INTO '/percorso/copia.sqlite'"`; copiare il file a mano non basta, perché le ultime modifiche possono essere ancora in `orbitaleye.sqlite-wal`. Per ripristinare una copia si ferma Apache, si tolgono `orbitaleye.sqlite-wal` e `orbitaleye.sqlite-shm` e si mette la copia al posto del database. La copia contiene le credenziali salvate: va protetta come l'originale.
- **File rimasti in `storage/raw/`** che nessuna ripresa nomina più, per esempio dopo uno scaricamento interrotto: `php webapp/cli/clean_raw.php` li elenca, con `--elimina` li toglie.

Per le riprese Esri archiviate prima che la data reale venisse letta al
download (o se il servizio metadati non aveva risposto):

```bash
php webapp/cli/refresh_esri_metadata.php            # solo quelle senza metadati
php webapp/cli/refresh_esri_metadata.php --dry-run  # mostra cosa cambierebbe
php webapp/cli/refresh_esri_metadata.php --all      # tutte
```

Le etichette generate automaticamente vengono aggiornate con la data
dell'immagine; quelle scritte a mano non vengono toccate.

## Sicurezza

- Un solo account, password con hashing nativo PHP (`password_hash`), tempi di risposta uguali per utenti esistenti e inesistenti
- **Tentativi di accesso** contati nel database per indirizzo di provenienza, non nel cookie: dopo 8 errori si aspettano 5 minuti, poi sempre di più fino a un'ora. Se gli errori arrivano da molti indirizzi si fermano quelli mai visti, non quello da cui accedi di solito né un browser da cui sei già entrato: chi prova password a caso non chiude fuori te. Ogni rifiuto finisce nel log di PHP come `OrbitalEye: accesso rifiutato da …`, leggibile da fail2ban
- **Primo account** protetto dal codice di installazione. Se il database sparisce ma ci sono già riprese, OrbitalEye si ferma con un errore invece di ripartire vuoto e aperto a chiunque
- Cookie di sessione dedicato e limitato al percorso dell'installazione, `HttpOnly`, `SameSite=Lax`, `Secure` in HTTPS. Vale solo una sessione aperta da OrbitalEye: quelle create da altre applicazioni PHP dello stesso server, che condividono la cartella delle sessioni, sono rifiutate. Cambiare password chiude tutte le altre sessioni
- **Solo HTTPS**, se si indica `https_url`: chi apre il sito in chiaro da un altro computer viene rimandato all'indirizzo sicuro prima di ricevere un cookie o di scrivere la password, e le API rispondono 403
- Ogni azione che modifica dati è una richiesta POST, PUT o DELETE con il **token anti-CSRF** della sessione
- Le **esportazioni** lasciano una riga nel registro di custodia, quindi partono solo dalle pagine della piattaforma o da un'app collegata: un collegamento su un altro sito non può farne comparire a tuo nome
- **App collegate**: una chiave casuale per dispositivo, di cui il server conserva solo l'impronta; revocabile, decade cambiando la password
- **Content Security Policy**: girano solo gli script della piattaforma, marcati a ogni pagina con un codice monouso; niente incorniciamento in altri siti. Font, mappa e script sono inclusi: il browser contatta solo Esri (tasselli della mappa) e, quando cerchi un luogo, Nominatim
- File con segreti (`config.php`, `.env`, credenziali dinamiche) a permessi `640`; database e storage non leggibili da altri utenti della macchina (`fix_permissions.sh`), mai serviti via HTTP
- Le immagini arrivano al browser solo tramite `media.php`, limitato alle cartelle delle riprese e ai formati immagine: file di configurazione e credenziali non sono raggiungibili nemmeno da una sessione autenticata
- Protezione da path traversal su tutti gli endpoint che accettano percorsi file; testo inserito dall'analista (etichette, note, colori, titoli) sempre inserito come testo, mai come HTML
- `storage/` e le altre cartelle sensibili sono protette da `.htaccess` (`Require all denied`) indipendentemente da come è configurato il document root
- Il servizio Python richiede una chiave condivisa (`X-OrbitalEye-Key`, confrontata a tempo costante; il valore segnaposto dell'esempio viene rifiutato), non espone CORS ed è pensato per restare su `127.0.0.1`, mai esposto direttamente; parametri e dimensioni delle immagini sono limitati prima di arrivare a OpenCV
- Le API rispondono sempre in JSON, anche in caso di sessione scaduta (401) o errore interno, e l'interfaccia segnala ogni salvataggio non riuscito invece di perderlo in silenzio

**Che cosa resta a chi installa**
- **Altre applicazioni sullo stesso dominio**: se OrbitalEye sta in un sottopercorso (opzione B), una falla XSS in un'altra applicazione dello stesso dominio può agire con la tua sessione. Nessun controllo interno lo impedisce: per separarle serve un dominio o sottodominio dedicato (opzione A).
- **Dietro un proxy**: i tentativi si contano sull'indirizzo che vede Apache. Se davanti c'è un reverse proxy, attiva `mod_remoteip` indicando solo quel proxy, altrimenti tutti i visitatori sembrano uno solo.

## Struttura del progetto

Vedi [Architettura](#architettura) sopra per l'albero delle cartelle principali. In più:

- `webapp/migrations/` — migrazioni del database (`NNN_descrizione.sql`), applicate una volta sola, in ordine, al primo accesso dopo un aggiornamento e registrate in `schema_migrations`. `schema.sql` resta lo schema di base, idempotente; le migrazioni servono a ciò che lo schema da solo non può fare (aggiungere colonne, trasformare dati)
- `webapp/cli/run_job.php` — esecutore dei lavori in background, avviato dal webserver uno per lavoro, che aspetta il suo turno se ce ne sono già troppi (nessun demone da installare; se `exec` è disabilitato il lavoro gira dentro la richiesta). Gli errori d'avvio finiscono in `webapp/data/jobs.log`, che il webserver deve poter scrivere (ci pensa `fix_permissions.sh`)
- `python-service/requirements.txt` elenca le librerie usate, `requirements.lock` le versioni esatte di tutte, anche indirette, con le impronte SHA-256; in testa c'è il comando per rigenerarlo
- `python-service/contract.json` — le richieste che il servizio di analisi accetta e le risposte che dà. Un campo che non conosce lo rifiuta; le prove del webapp confrontano con questo file ogni richiesta che costruiscono e ogni risposta finta che usano, quelle del servizio le risposte vere. Dopo aver cambiato un modello in `app/routers/` o in `app/answers.py`, o un filtro, si rigenera, da `python-service/`, con `venv/bin/python -m app.contract`
- `webapp/src/CaptureMeta.php` — l'unica classe che conosce la forma dei metadati di una ripresa (`captures.meta_json`): un campo nuovo si aggiunge lì
- `webapp/src/` — le classi dipendono l'una dall'altra in una direzione sola: `webapp/tests/StructureTest.php` fallisce se nasce un ciclo
- `webapp/public/assets/js/` — uno script per pagina (`study.js`, `analyze.js`, …) che mette insieme le sue parti, un file per parte (`compare-form.js`, `comparison-stage.js`, `detection-panel.js`, …); i calcoli stanno in moduli senza pagina, provati da soli (`measure.js`, `overlay-geometry.js`, `comparison-summary.js`, …). Quali file carica una pagina lo dice la sua chiamata a `page_scripts()`. Nessuna compilazione: i file sono quelli serviti
- `app-android/` — l'app, con il suo README e le sue prove
- `webapp/tests/`, `python-service/tests/` — test automatici, su database e storage temporanei, senza contattare servizi esterni:

```bash
php webapp/tests/run.php
node --test webapp/tests/*.test.js
cd python-service && venv/bin/python -m unittest discover -s tests -t .
```

 I file `*.example.*` (config, `.env`) sono i template versionati: copiali e personalizzali, non modificare direttamente eventuali file generati a runtime.

## Librerie e servizi di terze parti

- [FastAPI](https://fastapi.tiangolo.com/) / [Uvicorn](https://www.uvicorn.org/) — servizio di analisi
- [OpenCV](https://opencv.org/) / [NumPy](https://numpy.org/) — elaborazione immagini
- [rasterio](https://rasterio.readthedocs.io/) (BSD-3-Clause), con [GDAL](https://gdal.org/) e [PROJ](https://proj.org/) (MIT) inclusi nel pacchetto — lettura e scrittura dei GeoTIFF e sistemi di coordinate
- [Leaflet](https://leafletjs.com/) — selettore mappa interattivo (incluso in `webapp/public/assets/leaflet/`)
- [Orbitron](https://fonts.google.com/specimen/Orbitron) e [Share Tech Mono](https://fonts.google.com/specimen/Share+Tech+Mono) — caratteri dell'interfaccia, licenza SIL Open Font 1.1 (inclusi in `webapp/public/assets/fonts/` con le licenze)
- [Esri World Street Map](https://www.esri.com/) — tile di navigazione della mappa
- [Nominatim](https://nominatim.org/) / [OpenStreetMap](https://www.openstreetmap.org/) — ricerca luogo
- [Copernicus Data Space Ecosystem](https://dataspace.copernicus.eu/) — imagery Sentinel-2 e Sentinel-1
- [ESA WorldCover 2021](https://esa-worldcover.org/) (CC BY 4.0) — dove ci sono edifici, per la mappa dei danni. © ESA WorldCover project / Contains modified Copernicus Sentinel data (2021) processed by ESA WorldCover consortium
- [PWTT](https://github.com/oballinger/PWTT) di Ollie Ballinger — metodo della mappa dei danni, riscritto da zero, nessun suo file incluso. "Open Access Battle Damage Detection via Pixel-Wise T-Test on Sentinel-1 Imagery", [arXiv:2405.06323](https://arxiv.org/abs/2405.06323)
- [sgp4](https://pypi.org/project/sgp4/) di Brandon Rhodes (MIT) — propagazione delle orbite; dati da [CelesTrak](https://celestrak.org/)
- [adsb.lol](https://www.adsb.lol/) — velivoli con transponder, licenza [ODbL](https://opendatacommons.org/licenses/odbl/)
- [NASA FIRMS](https://firms.modaps.eosdis.nasa.gov/) — punti di calore VIIRS, del sistema LANCE della NASA (parte di ESDIS)
- [Landsat](https://www.usgs.gov/landsat-missions) (U.S. Geological Survey) e Sentinel-2 dal [Planetary Computer](https://planetarycomputer.microsoft.com/) di Microsoft — archivi per le animazioni
- [FFmpeg](https://ffmpeg.org/) — animazioni in MP4, usato se installato
- HOTMAP — condizioni per i fuochi attivi: S. W. Murphy et al., *Remote Sensing of Environment*, 2016, nella forma di G. H. de Almeida Pereira et al., [arXiv:2101.03409](https://arxiv.org/abs/2101.03409)
- [Esri World Imagery](https://www.esri.com/) e [World Imagery Wayback](https://livingatlas.arcgis.com/wayback/) — imagery satellitare ad alta risoluzione, attuale e storica
- [MapTilesDownloader](https://github.com/AliFlux/MapTilesDownloader) di Ali Ashraf (MIT) — modello delle fonti a tasselli personali e formati degli archivi importati; funzioni riscritte, nessun suo file incluso
- [Ultralytics YOLO11](https://docs.ultralytics.com/) — modello di rilevamento orientato (YOLO11s-OBB), licenza AGPL-3.0; non incluso, si installa con `python-service/tools/fetch_detector_model.sh`
- [DOTA](https://captain-whu.github.io/DOTA/) — dataset di immagini aeree su cui è addestrato il modello: i pesi sono destinati a uso di ricerca, non commerciale
- [DINOv2](https://github.com/facebookresearch/dinov2) di Meta — vettori della libreria visiva (DINOv2-small, Apache-2.0); non incluso, si installa con `python-service/tools/fetch_embedding_model.sh`
- [MAR20](https://gcheng-nwpu.github.io/) — dataset di velivoli militari su cui si addestra il classificatore dei tipi, licenza CC BY-NC 4.0 (uso non commerciale e di ricerca); non incluso. W. Yu, G. Cheng, M. Wang, Y. Yao, X. Xie, X. Yao, J. Han, "MAR20: A Benchmark for Military Aircraft Recognition in Remote Sensing Images", *National Remote Sensing Bulletin*, 2022
- [Wikipedia](https://en.wikipedia.org/) — dimensioni dei velivoli nella tabella `webapp/src/aircraft_types.json`, tratte dalle schede tecniche delle voci indicate per ciascun tipo (testi CC BY-SA 4.0)
- [Wikipedia](https://en.wikipedia.org/) — dimensioni delle classi navali nella tabella `webapp/src/ship_types.json`, tratte dalle schede (infobox) delle voci della Wikipedia in inglese indicate per ciascuna classe, con la revisione letta; la tabella è un adattamento distribuito con la stessa licenza (CC BY-SA 4.0)

## Stato del progetto

La piattaforma è completa per l'uso previsto. Il registro delle modifiche, con le prove fatte per ogni funzione, è in [CHANGELOG.md](CHANGELOG.md).

**Limiti noti**
- **Confronti già salvati:** non vengono rifatti quando migliora il metodo. Quelli fra riprese senza coordinate eseguiti prima del 29/12/2026 vanno ripetuti: il rifinimento dell'allineamento poteva inventare cambiamenti.
- **Allineamento dai soli dettagli:** con poca fiducia può essere sbagliato, e il confronto lo segnala. La soglia è prudente: segna come incerti anche alcuni allineamenti giusti.
- **Navi grandi:** sono rilevate intere da una seconda passata a 1 m/pixel, il cui riquadro è grossolano; la misura dello scafo lo corregge quasi sempre, con errori fino al 6% sulla lunghezza.
- **Portaerei con strutture sul ponte:** alcune (per esempio con tende o lavori in corso) non sono riconosciute dal modello di rilevamento.
- **Classi navali con le stesse misure:** navi di dimensioni simili (a ~150 m molte classi) restano un gruppo di candidati; l'identificazione finale è dell'analista.
- **Classificatore MAR20:** conosce solo 20 tipi militari, soprattutto statunitensi e russi; per gli altri valgono misure e libreria visiva. I caccia sono il suo punto debole.
- **Veicoli:** a 0,3–0,5 m/pixel il modello esatto non si riconosce. Le soglie delle classi di lunghezza sono da tarare sulle verifiche.
- **Sagome dei velivoli:** oltre 0,5 m/pixel apertura e lunghezza possono risultare corte fino al 20%, e a volte scambiate fra loro.
- **Nuvole:** la maschera c'è solo per i passaggi Sentinel-2 scaricati con questa versione o una successiva; per gli altri il confronto avvisa.
- **Danni dal radar nei primi giorni:** con due o tre passaggi dopo l'evento la soglia si alza per non segnare rumore, e si vede solo circa un terzo dei danni; la mappa lo dice. Conviene rifarla dopo un mese.
- **Danni dal radar:** indicano dove guardare, non quali edifici sono crollati. Il metodo tende a segnalare anche attorno ai danni veri; il controllo misura il rumore del posto, non questo effetto.
- **Fuochi attivi:** solo quelli accesi all'ora del passaggio, a metà mattina, con pixel di 20 m; qualche tetto metallico può dare un falso allarme.
- **Serie temporali:** la media di un'area nasconde ciò che ne riguarda una piccola parte; dove ci sono acqua e terra insieme anche NDVI e NBR seguono il livello dell'acqua.
- **Aerei con transponder:** la copertura dipende dai ricevitori volontari; il registro prende uno sguardo ogni quarto d'ora, non ogni passaggio.
- **Navi dal radar:** scambia per navi alcune strutture vicino a riva; due navi affiancate possono contare per una. Solo dove Sentinel-1 riprende il mare, di solito le acque costiere.
- **Passaggi dei satelliti:** calcolati con l'angolo massimo dichiarato di ogni satellite; il piano di ripresa vero lo decide il gestore.
- **Immagini Esri:** alcune basi sono sfocate dal fornitore (per esempio la base navale di Tolone).
- **GeoTIFF importati prima del 29/12/2026:** se avevano uno scostamento radiometrico, per un NDVI giusto vanno importati di nuovo.
- **GeoTIFF non ortorettificati:** con i soli coefficienti RPC non sono importati, vanno prima ortorettificati in un GIS; con i soli punti di controllo la posizione è approssimata da una trasformazione lineare.
- **WMS e WMTS:** solo livelli pubblici o con chiave nell'indirizzo, in Web Mercator o in gradi WGS84; i servizi con nome utente e password non sono previsti.
- **Misure di qualità:** precisione del rilevamento e dell'identificazione si misurano sulle verifiche dell'analista: la pagina **Qualità del rilevamento** dice quanto sono affidabili sui propri dati solo dopo alcune decine di verifiche.

**Sviluppi possibili** (valutati, non realizzati)
- **Modello di rilevamento più recente:** YOLO26 è stato provato sulle stesse riprese il 24/12/2026 e non adottato: trova gli stessi aerei, ma scambia più spesso per un aereo la croce gialla di una pista chiusa.
- **Tipi di velivolo mancanti:** completare la tabella con A220, C919, ARJ21, 747-8 e 777-200.
- **Taratura della sagoma:** con RarePlanes (CC BY-SA 4.0).
- **Altri classificatori:**
  - aerei civili, con MTARSI-INNAR (CC BY 4.0) o FAIR1M (uso accademico, registrazione);
  - classi navali, con ShipRSImageNet (uso accademico).
- **Altre fonti d'immagine:**
  - radar ad alta risoluzione gratuito sui siti scelti dal fornitore (Umbra Open Data, CC BY 4.0);
  - acquisti mirati, che però rivelano area d'interesse e identità.
- **Correlazione AIS** automatica con le navi viste dal radar, da archivi scaricabili in blocco (solo alcune acque, senza le navi militari).

## Licenza

Distribuito con licenza **GNU General Public License v3.0** — vedi [LICENSE](LICENSE).
