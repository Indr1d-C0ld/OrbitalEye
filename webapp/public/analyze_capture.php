<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

$captureId = (int) ($_GET['id'] ?? 0);
$capture = $captureId ? Capture::find($captureId) : null;
if (!$capture) {
    http_response_code(404);
    exit('Ripresa non trovata');
}
$study = Study::find((int) $capture['study_id']);
if (!$study) {
    http_response_code(404);
    exit('Studio non trovato');
}

// Scala reale (metri/pixel) per le misurazioni: quella della ripresa o della
// sua sorgente (vedi Detection::resolveMpp). Un'immagine caricata a mano non ne
// ha una finché l'analista non la calibra: l'area dello studio non dice quale
// area copra la fotografia.
$captureMeta = CaptureMeta::of($capture);
$measureMpp = Detection::resolveMpp($capture);
// Bbox geografica "grezza" (indipendente dalla risoluzione della scala):
// serve lato client alla stima altezza da ombra (centro area -> lat/lon).
// Preferisce quella propria della ripresa, poi quella dello studio (per
// l'altezza del sole basta sapere all'incirca dove si è).
// Riferimento geografico risolto anche per le riprese derivate (vedi
// Capture::resolveGeoRef); l'area dello studio resta solo come ripiego per
// le riprese originali caricate a mano, mai per copie o ritagli.
$geoRef = Capture::resolveGeoRef($capture);
$geoBbox = $geoRef['bbox'] ?? null;
$isDerived = $captureMeta->sourceId() !== null;
if (!$geoBbox && !$isDerived && !empty($study['bbox_json'])) {
    $geoBbox = array_map('floatval', json_decode($study['bbox_json'], true));
}
// Ora del passaggio, anche per le copie e i ritagli di una ripresa Sentinel.
$passDatetime = null;
foreach (Capture::chain($capture) as [, $m]) {
    $passDatetime = $passDatetime ?? $m->s2Pass()['datetime'] ?? $m->s1Pass()['datetime'] ?? null;
}
$captureRotation = $geoRef ? (float) $geoRef['rotation'] : $captureMeta->rotation();
$rotationModel = $geoRef['rotation_model'] ?? $captureMeta->rotationModel();

// Didascalia di default per la condivisione (Telegram/X): dati generici
// non sensibili, MAI coordinate esatte — se l'analista le vuole includere
// le aggiunge lui a mano, editando il campo prima dell'invio.
// Provenienza dell'immagine: data reale (non del download), sensore e
// attribuzione richiesta dalla fonte — vedi ImageryAttribution. Il titolo
// dello studio (il luogo) apre la didascalia, la provenienza la chiude;
// l'analista la completa con ciò che ha identificato.
$imagery = ImageryAttribution::forCapture($capture);
$fetchedAt = $captureMeta->fetchedOn();
$provenanceTail = $imagery['caption_line'] !== '' ? "\n" . $imagery['caption_line'] : '';
$shareDefaultCaption = $study['title'] . ' — OrbitalEye' . $provenanceTail;
$cropShareDefaultCaption = 'Ritaglio — ' . $study['title'] . ' — OrbitalEye' . $provenanceTail;
$esriNoticeVisible = $imagery['is_esri'];
// "Scarica quest'area in dettaglio" (vedi DetailFetcher): solo per riprese
// Esri georiferite, e solo se ne vale la pena — la ripresa è almeno 1,5
// volte meno dettagliata delle immagini Esri che la compongono.
$detailNativeRes = null;
if ($imagery['is_esri'] && $geoRef && $measureMpp) {
    $native = Capture::sensorResolution($capture) ?: 0.5;
    if (($measureMpp['mpp_x'] + $measureMpp['mpp_y']) / 2 > $native * 1.5) {
        $detailNativeRes = round($native, 2);
    }
}

$pageTitle = 'Analisi — ' . ($capture['label'] ?: ('Ripresa #' . $capture['id']));
$activeNav = 'dashboard';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel">
  <div class="hint">
    <a href="study.php?id=<?= (int)$study['id'] ?>">← Torna a «<?= e($study['title']) ?>»</a>
  </div>
  <h2>🔬 Analisi ripresa singola</h2>
  <div class="hint">
    <?= e($capture['label'] ?: ('Ripresa #' . $capture['id'])) ?>
  </div>
  <div class="imagery-provenance">
    📅 <?php if ($imagery['date_label'] !== ''): ?><strong><?= e(ucfirst($imagery['date_label'])) ?></strong><?php else: ?><span class="warn">Data dell'immagine non nota</span><?php endif; ?>
    <?php if ($imagery['detail'] !== ''): ?> · <?= e($imagery['detail']) ?><?php endif; ?>
    <?php if ($fetchedAt): ?> · scaricata il <?= e(format_date_it($fetchedAt)) ?><?php endif; ?>
    <?php if ($imagery['kind'] === 'esri' && $imagery['date'] === null): ?>
      · <span class="warn">metadati Esri non disponibili: recuperali con <code>cli/refresh_esri_metadata.php --id=<?= (int) $capture['id'] ?></code></span>
    <?php endif; ?>
  </div>
</div>

<div class="panel" id="an-preview-panel">
  <h2>👁 Anteprima</h2>
  <div class="stage-toolbar">
    <div class="mode-toggle" id="an-mode-toggle">
      <button type="button" class="mode-btn active" data-mode="pan" title="Trascina per spostare la vista (su entrambi i riquadri, sincronizzati)">✋ Sposta</button>
      <button type="button" class="mode-btn" data-mode="annotate" title="Trascina sulla copia di lavoro per disegnare un'annotazione">✎ Annota</button>
      <button type="button" class="mode-btn" data-mode="measure" title="Trascina sulla copia di lavoro per misurare una distanza reale sul terreno">📏 Misura</button>
      <button type="button" class="mode-btn" data-mode="crop" title="Trascina sulla copia di lavoro per ritagliare un frammento da usare in una ricerca inversa per immagini">🔍 Ritaglia</button>
      <button type="button" class="mode-btn" data-mode="overlay" title="Trascina il corpo per spostarla, gli angoli (cerchi) per ridimensionarla, i quadratini a metà lato per inclinarla, il cerchietto in alto per ruotarla, il cerchietto lungo la guida in basso per l'opacità">🖼 Sovrapponi</button>
    </div>
    <div class="zoom-controls">
      <button type="button" class="btn btn-sm" id="an-undo-btn" disabled title="Annulla l'ultima azione (annotazione, misurazione o filtro avanzato). Scorciatoia: Ctrl+Z">↶ Annulla</button>
      <button type="button" class="btn btn-sm" id="an-zoom-out" title="Riduci zoom">−</button>
      <span class="zoom-level" id="an-zoom-level">100%</span>
      <button type="button" class="btn btn-sm" id="an-zoom-in" title="Aumenta zoom">+</button>
      <button type="button" class="btn btn-sm" id="an-zoom-reset" title="Ripristina zoom e posizione">Reset</button>
    </div>
  </div>
  <div class="hint" style="margin-bottom:10px;">Rotellina del mouse per zoomare (i due riquadri restano sincronizzati sulla stessa area, per confrontare a colpo d'occhio originale e copia di lavoro). Modalità <strong>Sposta</strong>: trascina per spostarti quando sei ingrandito. Modalità <strong>Annota</strong>: trascina per disegnarne una nuova, trascina un angolo di una già esistente per ridimensionarla o il suo bordo per spostarla. Modalità <strong>Misura</strong>: trascina per disegnarne una nuova, trascina un estremo di una già esistente per aggiustarla. Modalità <strong>Ritaglia</strong>: trascina per selezionare un frammento da usare in una ricerca inversa per immagini. Modalità <strong>Sovrapponi</strong>: agisci direttamente sull'immagine sovrapposta — trascina il corpo per spostarla, gli angoli (cerchi) per ridimensionarla, i quadratini a metà lato per inclinarla, il cerchietto in alto per ruotarla, il cerchietto sulla guida in basso per l'opacità (gli slider dedicati più sotto restano per il controllo fine, tutti sincronizzati con le maniglie). <strong>↶ Annulla</strong> (o Ctrl+Z) disfa l'ultima azione.</div>
  <div class="tag-row" style="margin-bottom:10px; align-items:center;">
    <label style="display:flex; align-items:center; gap:6px; margin:0; font-size:12px; color:var(--text-secondary);">
      Colore annotazioni <input type="color" id="an-annotate-color" value="#00fff2" title="Colore delle prossime annotazioni disegnate (quelle già esistenti si ricolorano dalla lista Annotazioni più sotto)">
    </label>
    <label style="display:flex; align-items:center; gap:6px; margin:0; font-size:12px; color:var(--text-secondary);">
      Forma
      <select id="an-annotate-shape" title="Forma delle prossime annotazioni. Rettangolo: trascina. Polilinea/Poligono: clicca per aggiungere i vertici, poi 'Termina forma' (o Invio); Esc annulla.">
        <option value="rect">Rettangolo</option>
        <option value="polyline">Polilinea</option>
        <option value="polygon">Poligono</option>
      </select>
    </label>
    <button type="button" class="btn btn-sm" id="an-annotate-finish-shape" style="display:none;">✓ Termina forma</button>
    <label style="display:flex; align-items:center; gap:6px; margin:0; font-size:12px; color:var(--text-secondary);">
      Colore misurazioni <input type="color" id="an-measure-color" value="#ffb020" title="Colore delle prossime misurazioni disegnate (quelle già esistenti si ricolorano dalla lista Misurazioni più sotto)">
    </label>
    <label style="display:flex; align-items:center; gap:6px; margin:0; font-size:12px; color:var(--text-secondary);">
      Dimensione maniglie <input type="range" id="an-handle-size" min="2" max="12" value="5" style="width:80px;" title="Raggio delle maniglie trascinabili di annotazioni e misurazioni: riducilo se ti risultano troppo ingombranti, aumentalo se fai fatica a centrarle.">
    </label>
    <span class="hint" style="margin:0;">Utile per far risaltare meglio i segni a seconda dello sfondo della ripresa.</span>
  </div>
  <?php $geoBarId = 'an-geo-bar'; require __DIR__ . '/partials/geo_bar.php'; ?>
  <div id="an-persist-status" class="alert alert-error" style="display:none; margin-bottom:10px;"></div>

  <div class="grid grid-2">
    <div>
      <h3>Originale</h3>
      <div class="viewer-stage" id="an-stage-left">
        <div class="zoom-viewport" id="an-viewport-left">
          <div class="zoom-content" id="an-content-left">
            <img id="an-img-left" src="<?= e(storage_url($capture['relative_path'])) ?>" style="<?= e(Capture::displayStyle($capture)) ?>" alt="">
          </div>
        </div>
      </div>
    </div>
    <div>
      <h3>Copia di lavoro <span class="info-tip" tabindex="0" data-tip="Gli slider qui sotto agiscono in tempo reale, in locale nel browser, senza mai toccare l'originale: nessuna elaborazione lato server finché non premi 'Salva come nuova ripresa'.">?</span></h3>
      <div class="viewer-stage" id="an-stage-right">
        <div class="zoom-viewport" id="an-viewport-right">
          <div class="zoom-content" id="an-content-right">
            <img id="an-img-right" src="<?= e(storage_url($capture['relative_path'])) ?>" style="<?= e(Capture::displayStyle($capture)) ?>" alt="">
            <img id="an-overlay-img" src="" alt="" style="display:none; position:absolute; pointer-events:none; transform-origin:center center;">
            <canvas id="an-annotate-canvas"></canvas>
          </div>
        </div>
      </div>
    </div>
  </div>
</div>

<div class="floating-preview" id="an-floating-preview">
  <button type="button" class="close-btn" id="an-floating-preview-close" title="Nascondi la mini-anteprima" aria-label="Nascondi">✕</button>
  <div class="floating-preview-header" id="an-floating-preview-drag" title="Trascina per spostare — trascina l'angolo in basso a destra per ridimensionare">
    <span class="grip">⠿</span> Anteprima
  </div>
  <div class="floating-preview-body">
    <img id="an-floating-preview-img" alt="Torna all'immagine" title="Torna all'anteprima completa" role="button" tabindex="0">
  </div>
</div>

<div class="panel">
  <h2>Sovrapposizione immagine <span class="info-tip" tabindex="0" data-tip="Carica una tua immagine (una mappa, un diagramma, un'altra foto) e sovrapponila alla copia di lavoro per confrontarla visivamente con la ripresa satellitare: resta solo nel browser finché non premi 'Salva come nuova ripresa', che la incorpora definitivamente nel file salvato.">?</span></h2>
  <div class="hint" style="margin-bottom:10px;">Caricando un'immagine si passa automaticamente a modalità <strong>🖼 Sovrapponi</strong> (pulsante in alto, sopra l'anteprima): lì agisci <strong>direttamente sull'immagine</strong> — trascina il corpo per spostarla, gli angoli (cerchi) per ridimensionarla, i quadratini a metà lato per inclinarla (skew), il cerchietto in alto per ruotarla, il cerchietto sulla guida in basso per l'opacità. Gli slider qui sotto restano per il controllo fine, sempre sincronizzati con le maniglie.</div>
  <div class="tag-row" style="margin-bottom:10px; align-items:center;">
    <input type="file" id="an-overlay-file" aria-label="Immagine da sovrapporre" accept="image/png,image/jpeg,image/webp" style="max-width:260px;">
    <button type="button" class="btn btn-sm" id="an-overlay-remove-btn">🗑 Rimuovi sovrapposizione</button>
    <button type="button" class="btn btn-sm" id="an-overlay-reset-btn">↺ Reset trasformazioni</button>
  </div>
  <div class="grid grid-2">
    <div>
      <div class="field">
        <label for="an-overlay-scale">Scala <span class="val" id="an-val-overlay-scale" style="margin-left:auto;">100%</span></label>
        <input type="range" id="an-overlay-scale" min="10" max="300" value="100">
      </div>
      <div class="field">
        <label for="an-overlay-rotation">Rotazione <span class="info-tip" tabindex="0" data-tip="Ruota l'immagine sovrapposta attorno al proprio centro.">?</span><span class="val" id="an-val-overlay-rotation" style="margin-left:auto;">0°</span></label>
        <input type="range" id="an-overlay-rotation" min="-180" max="180" value="0">
      </div>
    </div>
    <div>
      <div class="field">
        <label for="an-overlay-skewx">Inclinazione orizzontale <span class="info-tip" tabindex="0" data-tip="Inclina (shear) l'immagine sovrapposta lungo l'asse orizzontale: utile per correggere una prospettiva leggermente obliqua rispetto alla ripresa satellitare.">?</span><span class="val" id="an-val-overlay-skewx" style="margin-left:auto;">0°</span></label>
        <input type="range" id="an-overlay-skewx" min="-45" max="45" value="0">
      </div>
      <div class="field">
        <label for="an-overlay-skewy">Inclinazione verticale <span class="val" id="an-val-overlay-skewy" style="margin-left:auto;">0°</span></label>
        <input type="range" id="an-overlay-skewy" min="-45" max="45" value="0">
      </div>
      <div class="field">
        <label for="an-overlay-opacity">Opacità <span class="val" id="an-val-overlay-opacity" style="margin-left:auto;">70%</span></label>
        <input type="range" id="an-overlay-opacity" min="0" max="100" value="70">
      </div>
    </div>
  </div>
  <div class="checkbox-row field" style="margin-top:10px;">
    <input type="checkbox" id="an-overlay-chromakey-enabled">
    <label for="an-overlay-chromakey-enabled" style="margin:0;">Trasparenza per colore (chroma key) <span class="info-tip" tabindex="0" data-tip="Rende trasparente il colore scelto sull'immagine sovrapposta (es. lo sfondo bianco di una mappa/diagramma), per vedere solo i tratti utili sopra la ripresa satellitare. La tolleranza allarga la gamma di colori simili resi trasparenti, con una sfumatura ai bordi per evitare un contorno netto e frastagliato.">?</span></label>
  </div>
  <div class="grid grid-2" id="an-overlay-chromakey-fields" style="display:none;">
    <div class="field">
      <label for="an-overlay-chromakey-color">Colore da rendere trasparente</label>
      <input type="color" id="an-overlay-chromakey-color" value="#ffffff">
    </div>
    <div class="field">
      <label for="an-overlay-chromakey-tolerance">Tolleranza <span class="val" id="an-val-overlay-chromakey-tolerance" style="margin-left:auto;">20</span></label>
      <input type="range" id="an-overlay-chromakey-tolerance" min="0" max="100" value="20">
    </div>
  </div>
  <span class="hint" id="an-overlay-status"></span>
</div>

<div class="panel">
  <h2>Regolazioni in tempo reale</h2>
  <div class="grid grid-2">
    <div>
      <div class="field">
        <label for="an-brightness">Luminosità <span class="info-tip" tabindex="0" data-tip="Schiarisce o scurisce l'intera immagine in modo uniforme. Utile su riprese sovra/sotto-esposte per far emergere dettagli in ombra o troppo chiari.">?</span><span class="val" id="an-val-brightness" style="margin-left:auto;">100%</span></label>
        <input type="range" id="an-brightness" min="30" max="250" value="100">
      </div>
      <div class="field">
        <label for="an-contrast">Contrasto <span class="info-tip" tabindex="0" data-tip="Accentua o riduce la differenza tra zone chiare e scure. Utile per far risaltare strutture su sfondi poco differenziati (es. terreno uniforme, foschia).">?</span><span class="val" id="an-val-contrast" style="margin-left:auto;">100%</span></label>
        <input type="range" id="an-contrast" min="30" max="250" value="100">
      </div>
    </div>
    <div>
      <div class="field">
        <label for="an-saturate">Saturazione <span class="info-tip" tabindex="0" data-tip="A 0% desatura fino al bianco e nero completo: aiuta a concentrarsi su bordi/texture/ombre (i dettagli strutturali) invece che sul colore. Sopra 100% accentua l'intensità dei colori.">?</span><span class="val" id="an-val-saturate" style="margin-left:auto;">100%</span></label>
        <input type="range" id="an-saturate" min="0" max="200" value="100">
      </div>
      <div class="field">
        <label for="an-sharpen">Nitidezza <span class="info-tip" tabindex="0" data-tip="Accentua i bordi e i dettagli fini. Utile per rendere più leggibili i contorni di strutture in riprese leggermente sfocate. Valori alti possono introdurre aloni artificiali.">?</span><span class="val" id="an-val-sharpen" style="margin-left:auto;">0</span></label>
        <input type="range" id="an-sharpen" min="0" max="100" value="0">
      </div>
      <div class="field">
        <label for="an-gamma">Gamma <span class="info-tip" tabindex="0" data-tip="Schiarisce o scurisce l'immagine in modo non lineare. Valori sopra 1 schiariscono le zone scure, valori sotto 1 le scuriscono ulteriormente. Utile su riprese sovra/sotto-esposte.">?</span><span class="val" id="an-val-gamma" style="margin-left:auto;">1.0</span></label>
        <input type="range" id="an-gamma" min="0.2" max="3" step="0.1" value="1.0">
      </div>
    </div>
  </div>
  <div class="checkbox-row field" style="margin-top:6px;">
    <input type="checkbox" id="an-include-overlay-layer">
    <label for="an-include-overlay-layer" style="margin:0;">Includi annotazioni/misurazioni/scala <span class="info-tip" tabindex="0" data-tip="Incorpora nei pixel il livello con annotazioni, misurazioni ed eventuale barra di scala (quello che vedi ora sulla copia di lavoro), così viaggia insieme all'immagine anche fuori dallo strumento (salvataggio, Telegram, X). Sempre disattivato di default: una scelta esplicita, mai automatica — non include mai le maniglie di modifica.">?</span></label>
  </div>
  <div class="tag-row" style="margin-top:6px; align-items:center;">
    <button type="button" class="btn btn-sm" id="an-reset-btn">↺ Reset regolazioni</button>
    <input type="text" id="an-save-label" placeholder="Etichetta (opzionale)" aria-label="Etichetta della nuova ripresa" style="flex:1; min-width:160px;">
    <button type="button" class="btn btn-primary btn-sm" id="an-save-btn" title="Salva la copia di lavoro (con le regolazioni correnti applicate ai pixel) come nuova ripresa permanente in archivio.">💾 Salva come nuova ripresa</button>
  </div>
  <span class="hint" id="an-status"></span>
</div>

<div class="panel">
  <h2>Filtri avanzati <span class="info-tip" tabindex="0" data-tip="A differenza delle regolazioni sopra (istantanee, calcolate nel browser), questi filtri richiedono di analizzare l'intera immagine (istogramma, medie canale, ecc.) e vengono elaborati dal servizio di analisi — stesso identico algoritmo usato in 'Migliora' e nei confronti, per risultati coerenti in tutta la piattaforma. Premi Applica per elaborarli; il risultato diventa la nuova base su cui continuano ad agire le regolazioni in tempo reale sopra.">?</span></h2>
  <div class="grid grid-2">
    <div>
      <div class="checkbox-row field"><input type="checkbox" id="an-wb"><label for="an-wb" style="margin:0;">Bilanciamento del bianco <span class="info-tip" tabindex="0" data-tip="Corregge eventuali dominanti di colore (es. dovute a condizioni atmosferiche o al sensore) tramite l'algoritmo gray-world, rendendo i colori dell'immagine più naturali e bilanciati.">?</span></label></div>
      <div class="checkbox-row field"><input type="checkbox" id="an-denoise"><label for="an-denoise" style="margin:0;">Riduzione rumore <span class="info-tip" tabindex="0" data-tip="Attenua il rumore fotografico/di compressione, utile per pulire una ripresa rumorosa prima di esportarla o riusarla in un confronto.">?</span></label></div>
      <div class="grid grid-2" style="margin-bottom:4px;">
        <select id="an-denoise-method" aria-label="Metodo di riduzione del rumore">
          <option value="gaussian">Gaussiano</option>
          <option value="median">Mediano</option>
          <option value="bilateral">Bilaterale</option>
          <option value="nlmeans">Non-local means</option>
        </select>
        <input type="range" id="an-denoise-strength" aria-label="Intensità della riduzione del rumore" min="1" max="10" value="3">
      </div>
      <div class="hint" style="margin-bottom:12px;">Gaussiano: sfocatura morbida generica. Mediano: efficace contro il rumore isolato tipo "sale e pepe". Bilaterale: riduce il rumore preservando meglio i bordi netti. Non-local means: il più efficace, anche il più lento.</div>
      <div class="checkbox-row field"><input type="checkbox" id="an-hist-eq"><label for="an-hist-eq" style="margin:0;">Equalizzazione istogramma <span class="info-tip" tabindex="0" data-tip="Ridistribuisce l'intera gamma tonale dell'immagine per massimizzare il contrasto globale. Alternativa più semplice e uniforme al CLAHE: usa questa se il CLAHE introduce aloni innaturali, il CLAHE se invece serve un miglioramento più localizzato.">?</span></label></div>
    </div>
    <div>
      <div class="checkbox-row field"><input type="checkbox" id="an-clahe"><label for="an-clahe" style="margin:0;">CLAHE (contrasto adattivo) <span class="info-tip" tabindex="0" data-tip="Migliora il contrasto locale dell'immagine in modo adattivo, utile su riprese con foschia o forte variazione di illuminazione tra zone diverse della stessa immagine.">?</span></label></div>
      <div class="field">
        <label for="an-clahe-clip">Intensità (clip limit) <span class="val" id="an-val-clahe-clip" style="margin-left:auto;">2.0</span></label>
        <input type="range" id="an-clahe-clip" min="1" max="8" step="0.5" value="2.0">
      </div>
      <div class="field" style="margin-bottom:12px;">
        <label for="an-clahe-grid">Località (dimensione tile) <span class="val" id="an-val-clahe-grid" style="margin-left:auto;">8</span></label>
        <input type="range" id="an-clahe-grid" min="2" max="16" step="1" value="8">
      </div>
      <div class="checkbox-row field"><input type="checkbox" id="an-edge"><label for="an-edge" style="margin:0;">Contorni <span class="info-tip" tabindex="0" data-tip="Sostituisce l'immagine con la mappa dei bordi netti (Canny): utile per isolare il profilo di strutture/edifici dal resto della scena.">?</span></label></div>
      <div class="grid grid-2" style="margin-bottom:12px;">
        <div class="field">
          <label for="an-edge-low">Soglia bassa <span class="val" id="an-val-edge-low" style="margin-left:auto;">50</span></label>
          <input type="range" id="an-edge-low" min="0" max="255" step="5" value="50">
        </div>
        <div class="field">
          <label for="an-edge-high">Soglia alta <span class="val" id="an-val-edge-high" style="margin-left:auto;">150</span></label>
          <input type="range" id="an-edge-high" min="0" max="255" step="5" value="150">
        </div>
      </div>
      <div class="checkbox-row field"><input type="checkbox" id="an-desaturate"><label for="an-desaturate" style="margin:0;">Desaturazione B/N <span class="info-tip" tabindex="0" data-tip="Riduce gradualmente la saturazione del colore verso il bianco e nero. Utile per concentrarsi su bordi/texture/ombre (i cambiamenti strutturali reali) invece che su variazioni di colore dovute a stagione, angolo solare o sensore diverso, che possono distrarre o confondere la lettura.">?</span></label></div>
      <div class="field">
        <label for="an-desaturate-amount">Intensità desaturazione <span class="val" id="an-val-desaturate" style="margin-left:auto;">1.0</span></label>
        <input type="range" id="an-desaturate-amount" min="0" max="1" step="0.05" value="1.0">
      </div>
    </div>
  </div>
  <div class="tag-row" style="margin-top:6px;">
    <button type="button" class="btn btn-primary btn-sm" id="an-advanced-apply-btn">▶ Applica filtri avanzati</button>
    <button type="button" class="btn btn-sm" id="an-advanced-values-reset-btn" title="Riporta gli slider (clip limit, tile, soglie, intensità) ai valori predefiniti, senza deselezionare i filtri né toccare l'immagine.">↺ Reset valori slider</button>
    <button type="button" class="btn btn-sm" id="an-advanced-reset-btn" title="Torna all'immagine originale (annulla anche i filtri avanzati già applicati) e azzera le regolazioni in tempo reale.">🗑 Ripristina originale</button>
  </div>
  <span class="hint" id="an-advanced-status"></span>
</div>

<div class="panel">
  <h2>Annotazioni</h2>
  <div id="an-annotation-list"><div class="hint">Nessuna annotazione su questa ripresa.</div></div>
  <div class="tag-row" style="margin-top:8px;">
    <span class="hint" style="margin:0;">Esporta per i GIS <span class="info-tip" tabindex="0" data-tip="KML e GeoJSON: impronta della ripresa, annotazioni, misure, oggetti rilevati (corretti con le tue verifiche) e zone di conteggio, ciascuno nel suo livello. GeoTIFF: l'immagine con la sua posizione esatta, pixel per pixel.">?</span>:</span>
    <a class="btn btn-sm" href="api/export_geo.php?capture_id=<?= (int)$capture['id'] ?>&format=kml" title="Layer KML per Google Earth (poligoni/linee con etichette e colori)">⬇ KML</a>
    <a class="btn btn-sm" href="api/export_geo.php?capture_id=<?= (int)$capture['id'] ?>&format=geojson" title="GeoJSON per QGIS e altri strumenti GIS">⬇ GeoJSON</a>
    <?php if ($geoRef): ?>
    <a class="btn btn-sm" href="export_geotiff.php?capture_id=<?= (int)$capture['id'] ?>" title="L'immagine georiferita (EPSG:4326), da aprire in QGIS">⬇ GeoTIFF</a>
    <?php endif; ?>
  </div>
</div>

<div class="panel">
  <h2>Misurazioni <span class="info-tip" tabindex="0" data-tip="Stima calcolata dalle coordinate geografiche dell'area scaricata (o da una calibrazione manuale se non disponibili): assume una ripresa verticale (nadir) senza rilievo significativo — per oggetti alti o riprese oblique, la misura reale sul terreno può differire da quella apparente nell'immagine. Le misurazioni vengono salvate con la ripresa.">?</span></h2>
  <div class="hint" id="an-scale-status" style="margin-bottom:8px;"></div>
  <div class="checkbox-row field">
    <input type="checkbox" id="an-show-scale-bar">
    <label for="an-show-scale-bar" style="margin:0;">Mostra scala in un angolo <span class="info-tip" tabindex="0" data-tip="Sovrappone alla copia di lavoro una barra graduata (come su una cartina), tarata sulla scala reale di questa ripresa/ritaglio, per farsi subito un'idea delle proporzioni. Solo a video: non viene salvata né condivisa insieme all'immagine.">?</span></label>
  </div>
  <div id="an-measurement-list"><div class="hint">Nessuna misurazione. Passa a modalità Misura e trascina sulla copia di lavoro.</div></div>
  <div class="tag-row" style="margin-top:6px;">
    <button type="button" class="btn btn-sm" id="an-measure-clear-btn">🗑 Cancella tutte</button>
  </div>

  <div style="margin-top:14px; padding-top:12px; border-top:1px solid var(--line);">
    <h3>Altezza e ora dalle ombre <span class="info-tip" tabindex="0" data-tip="Tecnica IMINT: altezza ≈ lunghezza dell'ombra × tan(elevazione solare). Servono la data e l'ora di acquisizione (UTC) e la posizione (presa dal centro dell'area). Per Esri l'ora non è nota: se la conosci scrivila, o ricavala dalla direzione di un'ombra, che punta sempre dalla parte opposta al sole; altrimenti l'altezza è un intervallo, calcolato per un passaggio fra le 9:30 e le 14 solari del posto, le ore tipiche dei satelliti ottici. Assume terreno pianeggiante e ombra proiettata su piano orizzontale.">?</span></h3>
    <div class="grid grid-2" style="margin-bottom:8px;">
      <div class="field">
        <label for="an-shadow-date">Data acquisizione (UTC)</label>
        <input type="date" id="an-shadow-date">
      </div>
      <div class="field">
        <label for="an-shadow-time">Ora acquisizione (UTC) <span id="an-shadow-elev" class="val" style="margin-left:auto;"></span></label>
        <input type="time" id="an-shadow-time" title="Lasciala vuota se non la conosci: l'altezza sarà un intervallo">
      </div>
    </div>
    <button type="button" class="btn btn-primary btn-sm" id="an-shadow-measure-btn">📐 Misura un'ombra</button>
    <button type="button" class="btn btn-sm" id="an-shadow-time-btn" title="Dalla direzione di un'ombra e dalla data ricava l'ora dello scatto">🕑 Ricava l'ora da un'ombra</button>
    <span class="hint" id="an-shadow-status"></span>
  </div>

  <div style="margin-top:14px; padding-top:12px; border-top:1px solid var(--line);">
    <h3>Identifica velivolo dalle misure <span class="info-tip" tabindex="0" data-tip="Misura apertura alare (o diametro del rotore, per un elicottero) e lunghezza con lo strumento Misura, poi scegli qui quale misura è quale: la piattaforma propone i tipi compatibili da una tabella locale di 166 velivoli militari e civili (dimensioni dalle schede tecniche, link alla fonte per ciascuno). La compatibilità tiene conto della risoluzione della ripresa: un tipo compatibile non è un'identificazione, va confermato guardando forma delle ali, motori, impennaggi. Nessuna richiesta esterna.">?</span></h3>
    <div class="grid grid-3" style="margin-bottom:8px;">
      <div class="field">
        <label for="an-id-span-sel">Apertura alare / rotore (m)</label>
        <select id="an-id-span-sel"><option value="">— misura —</option></select>
        <input type="text" inputmode="decimal" id="an-id-span" aria-label="Apertura alare o rotore, in metri" placeholder="es. 13,1" style="margin-top:4px;">
      </div>
      <div class="field">
        <label for="an-id-length-sel">Lunghezza (m)</label>
        <select id="an-id-length-sel"><option value="">— misura —</option></select>
        <input type="text" inputmode="decimal" id="an-id-length" aria-label="Lunghezza, in metri" placeholder="es. 19,4" style="margin-top:4px;">
      </div>
      <div class="field">
        <label for="an-id-filter">Cerca fra</label>
        <select id="an-id-filter">
          <option value="ala_fissa">Aerei (ala fissa)</option>
          <option value="elicottero">Elicotteri</option>
          <option value="">Tutti</option>
          <?php foreach (AircraftCatalog::categories() as $cat): if ($cat === 'elicottero') continue; ?>
            <option value="<?= e($cat) ?>">Solo <?= e($cat) ?></option>
          <?php endforeach; ?>
        </select>
        <select id="an-id-wing" aria-label="Forma delle ali" style="margin-top:4px;" title="Forma delle ali, come si vede sulla ripresa: separa tipi con dimensioni simili (un jet e un turboelica di 35 m)">
          <option value="">Ali: qualunque forma</option>
          <?php foreach (AircraftCatalog::wings() as $wg): ?>
            <option value="<?= e($wg) ?>">Ali: <?= e($wg) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>
    <button type="button" class="btn btn-primary btn-sm" id="an-id-btn">🔎 Trova tipi compatibili</button>
    <span class="hint" id="an-id-status"></span>
    <div id="an-id-results" style="margin-top:8px;"></div>
  </div>
</div>

<div class="panel" id="an-detect-panel">
  <h2>🎯 Rilevamento automatico <span class="info-tip" tabindex="0" data-tip="Riconosce aerei, elicotteri, navi, veicoli e altri oggetti con un modello di intelligenza artificiale che gira sul tuo server (YOLO11s-OBB addestrato sul dataset DOTA): nessuna immagine lascia la piattaforma. Funziona su riprese dettagliate (fra circa 0,1 e 1–2 m/pixel, quindi Esri, non Sentinel). Per ogni velivolo misura il riquadro e propone i tipi compatibili. Il modello può sbagliare o mancare oggetti: i risultati sono da verificare. Licenze: modello AGPL-3.0 (Ultralytics), pesi addestrati su DOTA per uso di ricerca non commerciale.">?</span></h2>
  <div class="grid grid-3" style="align-items:end;">
    <div class="field">
      <label for="an-detect-conf">Confidenza minima <span class="val" id="an-detect-conf-out">0,25</span></label>
      <input type="range" id="an-detect-conf" min="0.1" max="0.9" step="0.05" value="0.25">
    </div>
    <label class="checkbox-row" style="margin:0;" title="Ingrandisce l'immagine 2× prima del rilevamento quando è sopra 0,5 m/pixel: trova meglio caccia e veicoli, ma è fino a 3–4 volte più lento.">
      <input type="checkbox" id="an-detect-small"> Cerca anche oggetti piccoli (più lento)
    </label>
    <label class="checkbox-row" style="margin:0;">
      <input type="checkbox" id="an-detect-show" checked> Mostra sulla ripresa
    </label>
    <div class="field">
      <label for="an-detect-model">Modello <span class="info-tip" tabindex="0" data-tip="Veloce: il modello di serie. Accurato: un modello più grande che trova gli stessi aerei con meno frammenti e doppioni (sulle riprese di prova 3 in meno su 52), ma impiega circa tre volte il tempo. Va installato a parte: python-service/tools/fetch_detector_model.sh con VARIANT=m.">?</span></label>
      <select id="an-detect-model"><option value="s">Veloce</option><option value="m">Accurato (circa 3× più lento)</option></select>
    </div>
  </div>
  <div class="tag-row" style="margin-top:8px;">
    <button type="button" class="btn btn-primary btn-sm" id="an-detect-btn">🎯 Rileva oggetti</button>
    <button type="button" class="btn btn-sm" id="an-detect-annotate-all" style="display:none;" title="Crea un'annotazione (poligono) per ogni aereo, elicottero e nave rilevati, con l'etichetta della classe o del tipo scelto">🏷 Salva velivoli e navi come annotazioni</button>
  </div>
  <span class="hint" id="an-detect-status"></span>
  <div id="an-detect-summary" class="tag-row" style="margin-top:8px;"></div>
  <div id="an-detect-list" style="margin-top:8px;"></div>
  <div id="an-review-box" style="display:none; margin-top:10px;">
    <div class="hint" style="margin-bottom:6px;">Verifica: ✓ conferma l'oggetto (con il tipo scelto fra i compatibili, se è un velivolo), ✗ lo segna come falso, ✎ corregge classe e tipo. Gli oggetti che il rilevamento non ha trovato si aggiungono da un'annotazione (🎯 nell'elenco delle annotazioni). Le verifiche misurano quanto sbaglia il rilevamento: vedi <a href="quality.php">Qualità del rilevamento</a>.</div>
    <label class="checkbox-row" style="margin:0;"><input type="checkbox" id="an-review-complete"> Verifica completa di questa ripresa <span class="info-tip" tabindex="0" data-tip="Segnala che hai giudicato ogni rilevamento e aggiunto gli oggetti mancati: solo così la ripresa conta per misurare quanti oggetti veri sfuggono al rilevamento.">?</span></label>
    <div id="an-review-manual" style="margin-top:6px;"></div>
  </div>
  <datalist id="an-aircraft-types"></datalist>
</div>

<div class="panel">
  <h2>Ricerca inversa e analisi per immagini <span class="info-tip" tabindex="0" data-tip="Copia o scarica il frammento, poi apri Google Lens (riconoscimento visivo) e/o un assistente AI (Gemini, Claude, ChatGPT, DeepSeek) per un'analisi/interpretazione, e incollalo/trascinalo tu: l'invio a un servizio esterno resta sempre un gesto esplicito e manuale, mai automatico — importante quando si maneggiano riprese potenzialmente sensibili.">?</span></h2>
  <div class="hint" style="margin-bottom:10px;">Passa a modalità Ritaglia e trascina sulla copia di lavoro per selezionare un frammento.</div>
  <div id="an-crop-result" style="display:none;">
    <div class="checkbox-row field" style="margin-bottom:10px;">
      <input type="checkbox" id="an-crop-include-overlay-layer">
      <label for="an-crop-include-overlay-layer" style="margin:0;">Includi annotazioni/misurazioni/scala nel frammento <span class="info-tip" tabindex="0" data-tip="Incorpora nei pixel del frammento il livello con annotazioni, misurazioni ed eventuale barra di scala, allineato all'area ritagliata. Vale per tutte le azioni qui sotto (copia, scarica, apri motori/assistenti, salva, condividi). Sempre disattivato di default: una scelta esplicita — non include mai le maniglie di modifica.">?</span></label>
    </div>
    <div class="grid grid-2">
      <div>
        <h3>Frammento ritagliato</h3>
        <div class="viewer-stage"><img id="an-crop-preview" style="width:100%; display:block;" alt=""></div>
      </div>
      <div>
        <h3>Passi</h3>
        <ol style="color:var(--text-secondary); font-size:13px; padding-left:18px; line-height:1.7;">
          <li>Copia il frammento negli appunti (o scaricalo, se preferisci).</li>
          <li>Apri Google Lens per un riconoscimento visivo, e/o Gemini/Claude/ChatGPT/DeepSeek per un'analisi/interpretazione descrittiva — sono tutti indipendenti, anche più di uno sullo stesso frammento.</li>
          <li>Incolla con Ctrl+V — o trascina il file scaricato se l'incolla non fosse supportato dal sito aperto. Sugli assistenti AI aggiungi poi una domanda, es. "Cosa riconosci in questa immagine satellitare? Stime dimensionali se possibile."</li>
        </ol>
        <div class="tag-row">
          <button type="button" class="btn btn-primary btn-sm" id="an-crop-copy-btn">📋 Copia negli appunti</button>
          <button type="button" class="btn btn-sm" id="an-crop-download-btn">⬇ Scarica frammento</button>
        </div>
        <span class="hint" id="an-crop-copy-status"></span>
        <div class="tag-row" style="margin-top:8px;">
          <button type="button" class="btn btn-sm btn-primary" id="an-crop-open-lens">🔍 Apri Google Lens ↗</button>
          <button type="button" class="btn btn-sm btn-primary" id="an-crop-open-gemini">✦ Apri Google Gemini ↗</button>
          <button type="button" class="btn btn-sm btn-primary" id="an-crop-open-claude">🤖 Apri Claude ↗</button>
          <button type="button" class="btn btn-sm btn-primary" id="an-crop-open-chatgpt">💬 Apri ChatGPT ↗</button>
          <button type="button" class="btn btn-sm btn-primary" id="an-crop-open-deepseek">🐋 Apri DeepSeek ↗</button>
        </div>
      </div>
    </div>
    <hr style="margin:18px 0; border:none; border-top:1px solid var(--border-color, #333);">
    <div class="grid grid-2">
      <div>
        <h3>Salva ritaglio <span class="info-tip" tabindex="0" data-tip="Salva il frammento (con le regolazioni correnti già applicate) come nuova ripresa permanente in archivio, associata a questo studio — riusabile in confronti futuri come qualunque altra ripresa.">?</span></h3>
        <div class="field">
          <label for="an-crop-save-label">Etichetta</label>
          <input type="text" id="an-crop-save-label" style="width:100%;" value="<?= e('Ritaglio di ' . ($capture['label'] ?: ('ripresa #' . $capture['id']))) ?>">
        </div>
        <div class="tag-row">
          <button type="button" class="btn btn-primary btn-sm" id="an-crop-save-btn">💾 Salva ritaglio come nuova ripresa</button>
          <?php if ($detailNativeRes !== null): ?>
            <button type="button" class="btn btn-sm" id="an-crop-detail-btn" title="Riscarica da Esri l'area selezionata alla risoluzione nativa delle immagini (<?= e(str_replace('.', ',', (string) $detailNativeRes)) ?> m/pixel secondo i metadati), invece di ingrandire i pixel di questa ripresa. Diventa una nuova ripresa dello studio.">🛰 Scarica quest'area in dettaglio</button>
          <?php endif; ?>
        </div>
        <span class="hint" id="an-crop-save-status"></span>
      </div>
      <div>
        <h3>Condividi ritaglio <span class="info-tip" tabindex="0" data-tip="Invia il frammento su Telegram, oppure copialo nel formato scelto e apri la finestra di composizione X per incollarlo. Il frammento qui sopra resta senza scritte (per la ricerca inversa): data, fonte e scheda vengono aggiunte solo a ciò che si pubblica. Nessuna pubblicazione automatica, il ritaglio non deve essere salvato prima per poter essere condiviso.">?</span></h3>
        <div class="field">
          <label for="an-crop-share-caption">Didascalia</label>
          <textarea id="an-crop-share-caption" rows="4" style="width:100%;"><?= e($cropShareDefaultCaption) ?></textarea>
        </div>
        <?php $publishPrefix = 'an-crop'; $publishKind = 'capture'; $publishTitle = $study['title']; require __DIR__ . '/partials/publish_options.php'; ?>
        <?php require __DIR__ . '/partials/esri_share_notice.php'; ?>
        <div class="tag-row">
          <button type="button" class="btn btn-sm" id="an-crop-share-preview-btn">👁 Anteprima</button>
          <button type="button" class="btn btn-primary btn-sm" id="an-crop-share-telegram-btn">📤 Invia su Telegram</button>
          <button type="button" class="btn btn-sm" id="an-crop-share-copy-btn">📋 Copia per X</button>
          <button type="button" class="btn btn-sm" id="an-crop-share-twitter-btn">🐦 Apri su X</button>
        </div>
        <span class="hint" id="an-crop-share-status"></span>
      </div>
    </div>
  </div>
</div>

<?php $custodyFiles = Custody::files($captureId); $custodySheet = Custody::sheet($capture); ?>
<div class="panel" id="custodia">
  <h2>Catena di custodia <span class="info-tip" tabindex="0" data-tip="L'impronta SHA-256 identifica il contenuto esatto di un file: se cambia anche un solo bit, cambia l'impronta. È presa quando la ripresa viene salvata; la verifica rilegge i file e la confronta.">?</span></h2>
  <?php foreach (array_filter([
      'Fonte' => $custodySheet['source'],
      'Sensore' => $custodySheet['sensor'],
      'Acquisita' => $custodySheet['acquired'],
      'Orbita' => $custodySheet['orbit'],
      'Scaricata' => $custodySheet['fetched_at'] ? date('d/m/Y H:i:s', strtotime($custodySheet['fetched_at'])) : null,
      'Attribuzione' => $custodySheet['attribution'],
  ]) as $k => $v): ?>
    <div class="kv"><span><?= e($k) ?></span><span><?= e((string) $v) ?></span></div>
  <?php endforeach; ?>
  <?php if ($custodyFiles): ?>
  <div class="table-responsive" style="margin-top:12px;">
    <table class="custody-table">
      <thead><tr><th>File</th><th>SHA-256</th><th>Registrata</th><th>Ultima verifica</th></tr></thead>
      <tbody>
      <?php foreach ($custodyFiles as $f): ?>
        <tr data-role="<?= e($f['role']) ?>">
          <td><?= e(ucfirst(Custody::ROLES[$f['role']] ?? $f['role'])) ?><br><span class="hint"><?= e(StorageMaintenance::formatBytes((int) $f['size_bytes'])) ?></span></td>
          <td class="mono hash full"><?= e($f['sha256']) ?></td>
          <td class="hint"><?= e(format_datetime_it($f['recorded_at'])) ?><br><?= $f['basis'] === 'creation' ? 'al salvataggio' : 'dopo il salvataggio' ?></td>
          <td class="custody-result <?= e($f['check_result'] ?? '') ?>"><?= ['ok' => '✓ integro', 'altered' => '✕ alterato', 'missing' => '✕ mancante'][$f['check_result'] ?? ''] ?? '—' ?><?php if ($f['checked_at']): ?><br><span class="hint"><?= e(format_datetime_it($f['checked_at'])) ?></span><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
    <div class="hint">Nessuna impronta registrata: la prima verifica la registra.</div>
  <?php endif; ?>
  <div class="tag-row" style="margin-top:12px; align-items:center;">
    <button type="button" class="btn btn-sm" id="custody-verify-btn">✓ Verifica ora</button>
    <?php if (isset(Custody::filesOf($capture)['original'])): ?>
      <a class="btn btn-sm" href="export_capture.php?id=<?= $captureId ?>&amp;file=original" title="Il file come è arrivato dalla fonte, prima del ritaglio o della conversione">⬇ Originale della fonte</a>
    <?php endif; ?>
    <a class="btn btn-sm" href="custody.php?capture_id=<?= $captureId ?>">🔏 Storia nel registro</a>
    <span class="hint" id="custody-verify-status" style="margin:0;"></span>
  </div>
</div>

<div class="panel">
  <h2>Condividi <span class="info-tip" tabindex="0" data-tip="Invia la copia di lavoro (con le regolazioni correnti già applicate) su Telegram, oppure apri la finestra di composizione X e incolla/trascina l'immagine a mano. Anteprima e didascalia sono sempre modificabili prima dell'invio: nessuna pubblicazione automatica.">?</span></h2>
  <div class="field">
    <label for="an-share-caption">Didascalia</label>
    <textarea id="an-share-caption" rows="4" style="width:100%;"><?= e($shareDefaultCaption) ?></textarea>
  </div>
  <?php $publishPrefix = 'an'; $publishKind = 'capture'; $publishTitle = $study['title']; require __DIR__ . '/partials/publish_options.php'; ?>
  <?php require __DIR__ . '/partials/esri_share_notice.php'; ?>
  <div class="tag-row">
    <button type="button" class="btn btn-sm" id="an-share-preview-btn">👁 Anteprima</button>
    <button type="button" class="btn btn-primary btn-sm" id="an-share-telegram-btn">📤 Invia su Telegram</button>
    <button type="button" class="btn btn-sm" id="an-share-copy-btn">📋 Copia immagine negli appunti</button>
    <button type="button" class="btn btn-sm" id="an-share-twitter-btn">🐦 Apri su X</button>
  </div>
  <span class="hint" id="an-share-status"></span>
</div>

<script nonce="<?= Security::nonce() ?>">
window.ORBITALEYE_ANALYZE = {
  // Provenienza dell'immagine per la striscia da incorporare nelle immagini
  // condivise, e per l'avviso Esri prima della pubblicazione.
  imagery: <?= js_json([
      'strip' => $imagery['strip'],
      'isEsri' => $imagery['is_esri'],
      'termsUrl' => ImageryAttribution::ESRI_TERMS_URL,
  ]) ?>,
  studyId: <?= (int)$study['id'] ?>,
  captureId: <?= (int)$capture['id'] ?>,
  imageUrl: <?= js_json(storage_url($capture['relative_path'])) ?>,
  // Scala reale già risolta (metri/pixel, per asse) se disponibile —
  // preferita alla bbox qui sopra quando presente (vedi Capture::resolveMpp
  // lato PHP e computeGeoScale() in analyze.js).
  // Larghezza/altezza a terra di un pixel, 1 se è quadrato (Capture::pixelAspect).
  pixelAspect: <?= js_json(Capture::pixelAspect($capture) ?? 1) ?>,
  mppX: <?= $measureMpp ? js_json($measureMpp['mpp_x']) : 'null' ?>,
  mppY: <?= $measureMpp ? js_json($measureMpp['mpp_y']) : 'null' ?>,
  // Data di acquisizione (per la stima altezza da ombra: pre-compila il
  // campo data; l'ora resta da inserire, non nota per Esri).
  captureDate: <?= js_json($capture['capture_date'] ?? null) ?>,
  // Dettaglio reale con cui il server decide se il rilevamento automatico
  // è possibile (vedi Detection::resolution, fino a 2 m).
  detectMpp: <?= js_json(Detection::resolution($capture)) ?>,
  // Verifica dei rilevamenti (DetectionReview): tipi della tabella dei
  // velivoli e classi che si possono indicare come vere.
  aircraftTypes: <?= js_json(array_column(AircraftCatalog::types(), 'name')) ?>,
  reviewClasses: <?= js_json(DetectionReview::CLASSES) ?>,
  reviewTypes: <?= js_json(DetectionReview::typesByClass()) ?>,
  // Data e ora esatte del passaggio, se note (Sentinel): l'ora pre-compila
  // la stima dell'altezza da ombra.
  captureDatetime: <?= js_json($passDatetime) ?>,
  // Bbox geografica grezza (per centro area -> lat/lon nella stima ombra).
  geoBbox: <?= $geoBbox ? js_json(array_map('floatval', $geoBbox)) : 'null' ?>,
  // Georeferenza propria della ripresa (non il riquadro dello studio usato
  // come ripiego): serve alle zone di conteggio.
  hasGeoRef: <?= $geoRef ? 'true' : 'false' ?>,
  // Da frazioni dell'immagine a gradi, per le coordinate sotto il cursore: solo
  // con una georeferenza propria, mai dal riquadro dello studio.
  geoAffine: <?= js_json(Geo::affine($geoRef)) ?>,
  // Angolo (gradi) applicato in fase di scaricamento se l'area era stata
  // ruotata (vedi ImageRotateCrop.php): gli assi pixel di questa immagine
  // non sono allineati a lon/lat come al solito, serve per calcolare
  // correttamente le distanze reali — vedi pixelDistance() in analyze.js.
  rotation: <?= js_json($captureRotation) ?>,
  // 'metric' = immagine ruotata in spazio metrico (pixel isotropi); assente =
  // ruotata nello spazio dei gradi (riprese precedenti). Vedi ImageRotateCrop.
  rotationModel: <?= js_json($rotationModel) ?>,
};
</script>
<script nonce="<?= Security::nonce() ?>">
document.getElementById('custody-verify-btn').addEventListener('click', async (e) => {
  const status = document.getElementById('custody-verify-status');
  e.target.disabled = true;
  status.textContent = 'Lettura dei file…';
  try {
    const res = await fetch('api/custody.php', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'verify', capture_id: <?= $captureId ?> }),
    });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'errore ' + res.status);
    // Prima verifica di una ripresa d'archivio: le impronte sono appena nate.
    if (!document.querySelector('#custodia tr[data-role]')) {
      window.location.reload();
      return;
    }
    const text = { ok: '✓ integro', altered: '✕ alterato', missing: '✕ mancante' };
    data.files.forEach((f) => {
      const cell = document.querySelector(`#custodia tr[data-role="${f.role}"] .custody-result`);
      if (!cell) return;
      cell.className = 'custody-result ' + f.result;
      cell.textContent = text[f.result] + ' · adesso';
    });
    status.textContent = data.altered || data.missing
      ? `Attenzione: ${data.altered} file alterati, ${data.missing} mancanti rispetto alle impronte registrate.`
      : (data.ok === 1 ? 'File identico a quando è stato registrato.' : `${data.ok} file identici a quando sono stati registrati.`);
  } catch (err) {
    status.textContent = 'Verifica non riuscita: ' + err.message;
  }
  e.target.disabled = false;
});
</script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/coords.js?v=<?= @filemtime(__DIR__ . '/assets/js/coords.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/geo-bar.js?v=<?= @filemtime(__DIR__ . '/assets/js/geo-bar.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/shadow.js?v=<?= @filemtime(__DIR__ . '/assets/js/shadow.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/undo.js?v=<?= @filemtime(__DIR__ . '/assets/js/undo.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/zoom-pan.js?v=<?= @filemtime(__DIR__ . '/assets/js/zoom-pan.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/enhance-steps.js?v=<?= @filemtime(__DIR__ . '/assets/js/enhance-steps.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/image-adjust.js?v=<?= @filemtime(__DIR__ . '/assets/js/image-adjust.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/measure.js?v=<?= @filemtime(__DIR__ . '/assets/js/measure.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/analyze.js?v=<?= @filemtime(__DIR__ . '/assets/js/analyze.js') ?: time() ?>"></script>

<?php require __DIR__ . '/partials/footer.php'; ?>
