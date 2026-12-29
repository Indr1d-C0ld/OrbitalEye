<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

$studyId = (int) ($_GET['id'] ?? 0);
$study = $studyId ? Study::find($studyId) : null;
if (!$study) {
    http_response_code(404);
    exit('Studio non trovato');
}

$captures = Capture::forStudy($studyId);
$comparisons = array_map([ObjectChange::class, 'refresh'], Comparison::forStudy($studyId));
$defaults = AppSettings::all();

// Didascalia di default per il riepilogo di studio (condivisione Telegram/X):
// dati generici non sensibili, MAI coordinate esatte — l'analista le
// aggiunge lui a mano se vuole includerle, editando il campo prima
// dell'invio. Il riepilogo condivide sempre l'ULTIMO confronto salvato
// (vedi api/share.php), quindi ha senso solo se ne esiste almeno uno.
$latestComparison = Comparison::latestSaved($studyId);
$studySummaryCaption = null;

// Provenienza di ogni ripresa (data reale dell'immagine, attribuzione della
// fonte — vedi ImageryAttribution): mostrata nelle miniature e usata dal
// browser per comporre didascalia e striscia della coppia confrontata.
$imageryById = [];
foreach ($captures as $c) {
    $info = ImageryAttribution::forCapture($c);
    $lines = explode("\n", $info['caption_line']);
    $imageryById[(int) $c['id']] = [
        'date' => $info['date'],
        'date_label' => $info['date_label'],
        'credit' => $info['credit'],
        // Ultima riga della didascalia = frase di attribuzione richiesta
        // dalla fonte (la prima riga contiene la data, già nei date_label).
        'credit_sentence' => count($lines) > 1 ? end($lines) : ($info['kind'] === 'custom' ? $info['caption_line'] : ''),
        'is_esri' => $info['is_esri'],
        // Stessa chiave = stessa foto (vedi ImageryAttribution::acquisitionKey).
        'acquisition' => $info['acquisition_key'],
        'view_geometry' => $info['view_geometry'],
    ];
}
$summaryImagery = null;
if ($latestComparison) {
    $summaryImagery = ImageryAttribution::forCaptures([
        'Prima' => Capture::find((int) $latestComparison['capture_a_id']),
        'Dopo' => Capture::find((int) $latestComparison['capture_b_id']),
    ]);
}
if ($latestComparison) {
    $latestStats = json_decode($latestComparison['stats_json'] ?? '', true) ?: [];
    $changedPct = isset($latestStats['changed_ratio']) ? round($latestStats['changed_ratio'] * 100, 2) : null;
    $studySummaryCaption = trim(
        'Studio: ' . $study['title']
        . ($study['area_name'] ? ' — ' . $study['area_name'] : '')
        . ' — ' . count($captures) . ' riprese, ' . count($comparisons) . ' confronti'
        . ($changedPct !== null ? " — ultima variazione rilevata: {$changedPct}%" : '')
        . ' — OrbitalEye'
    ) . ($summaryImagery && $summaryImagery['caption_line'] !== '' ? "\n" . $summaryImagery['caption_line'] : '');
}

$pageTitle = $study['title'];
$activeNav = 'dashboard';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel">
  <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:10px;">
    <div>
      <h2><?= e($study['title']) ?></h2>
      <div class="hint">
        <?= e($study['area_name'] ?: 'Nessuna area specificata') ?>
        <?php if ($study['bbox_json']): $bb = json_decode($study['bbox_json'], true); ?>
          &nbsp;·&nbsp; bbox: <?= implode(', ', array_map(fn($v) => round($v, 5), $bb)) ?>
        <?php endif; ?>
      </div>
      <?php if ($study['notes']): ?><p style="color:var(--text-secondary); max-width:700px;"><?= nl2br(e($study['notes'])) ?></p><?php endif; ?>
    </div>
    <div class="tag-row">
    <a class="btn btn-sm" href="sentinel.php?id=<?= (int)$study['id'] ?>" title="Serie temporali di vegetazione, acqua e radar, con avviso quando qualcosa cambia; danni agli edifici dal radar dopo un evento">🛰 Sentinel nel tempo</a>
    <a class="btn btn-sm" href="sources.php?id=<?= (int)$study['id'] ?>" title="Passaggi dei satelliti, aerei, punti di calore, navi dal radar e cronologia di tutte le fonti">⌖ Fonti incrociate</a>
    <a class="btn btn-sm" href="objects.php?id=<?= (int)$study['id'] ?>" title="Ogni velivolo, nave o mezzo seguito di ripresa in ripresa">📈 Oggetti nel tempo</a>
    <a class="btn btn-sm" href="animation.php?id=<?= (int)$study['id'] ?>" title="Video e GIF dalle riprese dello studio o da quarant'anni di archivio Landsat">🎞 Animazioni</a>
    <a class="btn btn-sm" href="report.php?study_id=<?= (int)$study['id'] ?>" title="Rapporto di analisi con giudizi, fonti e affidabilità">📄 Rapporti</a>
    <button class="btn btn-danger btn-sm" data-delete="study" data-id="<?= (int)$study['id'] ?>" data-redirect="index.php">Elimina studio</button>
    </div>
  </div>

  <?php if ($latestComparison): ?>
    <div style="margin-top:14px; padding-top:14px; border-top:1px solid var(--line);">
      <label for="study-share-caption" style="display:flex; align-items:center; gap:6px;">Riepilogo di studio <span class="info-tip" tabindex="0" data-tip="Condivide l'ultimo confronto salvato di questo studio (immagine overlay) con una didascalia che riassume conteggi e ultima variazione rilevata. Anteprima e didascalia sono sempre modificabili prima dell'invio.">?</span></label>
      <textarea id="study-share-caption" rows="4" style="width:100%; margin-top:6px;"><?= e($studySummaryCaption) ?></textarea>
      <?php $publishPrefix = 'study'; $publishKind = 'comparison'; $publishTitle = $study['title']; require __DIR__ . '/partials/publish_options.php'; ?>
      <?php $esriNoticeVisible = $summaryImagery && $summaryImagery['is_esri']; require __DIR__ . '/partials/esri_share_notice.php'; ?>
      <div class="tag-row" style="margin-top:8px;">
        <button type="button" class="btn btn-sm" id="study-share-preview-btn">👁 Anteprima</button>
        <button type="button" class="btn btn-primary btn-sm" id="study-share-telegram-btn">📤 Invia su Telegram</button>
        <button type="button" class="btn btn-sm" id="study-share-copy-btn">📋 Copia immagine negli appunti</button>
        <button type="button" class="btn btn-sm" id="study-share-twitter-btn">🐦 Apri su X</button>
      </div>
      <span class="hint" id="study-share-status"></span>
    </div>
  <?php endif; ?>
</div>

<div class="grid grid-2">
  <div class="panel">
    <h2>Acquisizione riprese</h2>
    <div class="viewer-tabs">
      <button type="button" class="tab-btn active" data-tab="tab-upload">Carica manualmente</button>
      <button type="button" class="tab-btn" data-tab="tab-sentinelhub">Copernicus (Sentinel)</button>
      <button type="button" class="tab-btn" data-tab="tab-esri">Esri World Imagery</button>
      <button type="button" class="tab-btn" data-tab="tab-tiles">Fonte personale</button>
    </div>

    <div id="tab-upload" class="tab-pane">
      <form id="upload-form">
        <input type="hidden" name="study_id" value="<?= (int)$studyId ?>">
        <div class="field">
          <label for="up-image">File immagine (PNG / JPEG / WEBP)</label>
          <input id="up-image" type="file" name="image" accept="image/png,image/jpeg,image/webp" required>
        </div>
        <div class="grid grid-2">
          <div class="field">
            <label for="up-label">Etichetta</label>
            <input id="up-label" type="text" name="label" placeholder="es. Prima — Gen 2024">
          </div>
          <div class="field">
            <label for="up-capture-date">Data ripresa</label>
            <input id="up-capture-date" type="date" name="capture_date">
          </div>
        </div>
        <div class="field">
          <label for="up-attribution">Fonte / attribuzione <span class="info-tip" tabindex="0" data-tip="Chi ha prodotto l'immagine e con quale licenza (es. &quot;Regione Toscana, ortofoto 2024, CC BY 4.0&quot;). Verrà citata nelle didascalie e sull'immagine quando la condividi. Facoltativo.">?</span></label>
          <input id="up-attribution" type="text" name="attribution" maxlength="200" placeholder="es. Regione Toscana — ortofoto 2024 (CC BY 4.0)">
        </div>
        <button class="btn btn-primary" type="submit">Carica</button>
        <span class="hint" id="upload-status"></span>
      </form>

      <form id="geotiff-form" class="chunked-form" data-kind="geotiff" data-job="import_geotiff" style="margin-top:16px; padding-top:16px; border-top:1px solid var(--line);">
        <input type="hidden" name="study_id" value="<?= (int)$studyId ?>">
        <div class="field">
          <label for="gt-archive">Importa un GeoTIFF <span class="info-tip" tabindex="0" data-tip="Un raster georiferito (ortofoto, prodotto satellitare, esportazione di QGIS) in qualunque sistema di coordinate. Diventa una ripresa con la sua posizione esatta; il file originale resta conservato, con la sua impronta. Fino a 2 GB; oltre 25 megapixel la copia di lavoro si riduce.">?</span></label>
          <input id="gt-archive" type="file" name="archive" accept=".tif,.tiff,.gtiff,image/tiff" required>
        </div>
        <?php if (!empty($study['bbox_json'])): ?>
        <div class="checkbox-row field"><input type="checkbox" name="crop" value="1" id="geotiff-crop" checked><label for="geotiff-crop" style="margin:0;">Solo l'area dello studio <span class="info-tip" tabindex="0" data-tip="Ritaglia la copia di lavoro sull'area dello studio, così un file molto esteso conserva il suo dettaglio. L'originale resta intero.">?</span></label></div>
        <?php endif; ?>
        <div class="grid grid-2">
          <div class="field">
            <label for="gt-label">Etichetta</label>
            <input id="gt-label" type="text" name="label" maxlength="200" placeholder="dal nome del file">
          </div>
          <div class="field">
            <label for="gt-capture-date">Data dell'immagine</label>
            <input id="gt-capture-date" type="date" name="capture_date">
          </div>
        </div>
        <div class="field">
          <label for="gt-attribution">Fonte / attribuzione</label>
          <input id="gt-attribution" type="text" name="attribution" maxlength="200" placeholder="dai metadati, se ci sono">
        </div>
        <details class="field">
          <summary class="hint">Bande e sistema di coordinate</summary>
          <div class="grid grid-3" style="margin-top:8px;">
            <div class="field">
              <label for="gt-bands">Bande R,G,B <span class="info-tip" tabindex="0" data-tip="Quali bande usare come rosso, verde e blu, contando da 1. Vuoto: quelle dichiarate dal file, o le prime tre.">?</span></label>
              <input id="gt-bands" type="text" name="bands" placeholder="auto (es. 3,2,1)">
            </div>
            <div class="field">
              <label for="gt-nir-band">Banda infrarossa <span class="info-tip" tabindex="0" data-tip="Vicino infrarosso, per NDVI, NDWI e falso colore. Vuoto: quella dichiarata dal file, o la quarta di quattro.">?</span></label>
              <input id="gt-nir-band" type="number" name="nir_band" min="1" max="99" placeholder="auto">
            </div>
            <div class="field">
              <label for="gt-epsg">Codice EPSG <span class="info-tip" tabindex="0" data-tip="Serve solo se il file ha una posizione ma non dice in quale sistema di coordinate (es. 32632 = UTM 32N, 3003 = Gauss-Boaga ovest).">?</span></label>
              <input id="gt-epsg" type="text" name="epsg" placeholder="dal file">
            </div>
          </div>
        </details>
        <button class="btn btn-primary" type="submit">Importa</button>
        <span class="hint chunked-status"></span>
      </form>
    </div>

    <div id="tab-sentinelhub" class="tab-pane" style="display:none;">
      <form id="sentinelhub-form" class="fetch-form" data-source="sentinelhub">
        <input type="hidden" name="study_id" value="<?= (int)$studyId ?>">
        <input type="hidden" name="source" value="sentinelhub">
        <div class="field">
          <label>Area di interesse <span class="info-tip" tabindex="0" data-tip="Disegna un rettangolo trascinando sulla mappa (o scrivi le coordinate a mano nei campi sotto). Passa a Satellite se vuoi riconoscere visivamente l'area prima di selezionarla.">?</span></label>
          <div class="stage-toolbar">
            <div class="mode-toggle">
              <button type="button" class="mode-btn" id="sh-map-draw" title="Trascina per disegnare l'area">✎ Disegna area</button>
              <button type="button" class="mode-btn active" id="sh-map-pan" title="Trascina per spostare la mappa">✋ Sposta mappa</button>
            </div>
            <div class="mode-toggle" style="gap:6px; align-items:center;">
              <span class="hint" title="Ruota l'area da scaricare: il servizio scarica automaticamente una zona di raccolta più ampia e ritaglia poi la ripresa già ruotata come mostrato in anteprima sulla mappa.">↻ Rotazione</span>
              <input type="range" id="sh-map-rotation" name="rotation" min="-180" max="180" value="0" step="1" style="width:100px;" aria-label="Rotazione dell'area, in gradi">
              <span class="hint" id="sh-map-rotation-out">0°</span>
              <button type="button" class="btn btn-sm" id="sh-map-rotation-reset" title="Azzera la rotazione">↺</button>
            </div>
            <div class="mode-toggle">
              <button type="button" class="mode-btn active" id="sh-map-osm" title="Mappa stradale (Esri World Street Map)">🗺 Mappa</button>
              <button type="button" class="mode-btn" id="sh-map-sat" title="Vista satellitare (solo per riconoscimento visivo)">🛰 Satellite</button>
            </div>
          </div>
          <div id="sh-map-picker" style="height:320px; border:1px solid var(--line-bright); border-radius:3px; margin-bottom:14px;"></div>
        </div>

        <div class="grid grid-4">
          <div class="field"><label for="sh-min-lon">Min Lon</label><input type="text" id="sh-min-lon" name="min_lon" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[0]) : '' ?>" required></div>
          <div class="field"><label for="sh-min-lat">Min Lat</label><input type="text" id="sh-min-lat" name="min_lat" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[1]) : '' ?>" required></div>
          <div class="field"><label for="sh-max-lon">Max Lon</label><input type="text" id="sh-max-lon" name="max_lon" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[2]) : '' ?>" required></div>
          <div class="field"><label for="sh-max-lat">Max Lat</label><input type="text" id="sh-max-lat" name="max_lat" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[3]) : '' ?>" required></div>
        </div>
        <div class="field">
          <label>Satellite <span class="info-tip" tabindex="0" data-tip="Sentinel-2 è un satellite ottico: fotografie a colori (e infrarosso per gli indici spettrali), ma solo di giorno e senza nuvole. Sentinel-1 è un radar: vede di notte e attraverso le nuvole; superfici lisce come piste e piazzali risultano scure, edifici e oggetti metallici (velivoli compresi) punti chiari. Entrambi a ~10 m per pixel: servono aree di qualche chilometro.">?</span></label>
          <div class="mode-toggle" style="flex-wrap:wrap; gap:14px;">
            <label class="checkbox-row"><input type="radio" name="mission" value="sentinelhub" checked> Sentinel-2 · ottico</label>
            <label class="checkbox-row"><input type="radio" name="mission" value="sentinel1"> Sentinel-1 · radar</label>
          </div>
        </div>
        <div class="grid grid-3">
          <div class="field"><label for="sh-date-from">Da data</label><input id="sh-date-from" type="date" name="date_from" value="<?= e(date('Y-m-d', strtotime('-30 days'))) ?>" max="<?= e(date('Y-m-d')) ?>" required></div>
          <div class="field"><label for="sh-date-to">A data</label><input id="sh-date-to" type="date" name="date_to" value="<?= e(date('Y-m-d')) ?>" max="<?= e(date('Y-m-d')) ?>" required></div>
          <div class="field s2-only">
            <label for="sh-max-cloud-coverage">Nuvole max sull'area (%) <span class="info-tip" tabindex="0" data-tip="Calcolate sulla tua area, non sull'intero tassello di 110 km: un passaggio con il 60% di nuvole sul tassello può avere l'area perfettamente sgombra, e viceversa.">?</span></label>
            <input id="sh-max-cloud-coverage" type="number" name="max_cloud_coverage" value="20" min="0" max="100">
          </div>
        </div>
        <div class="tag-row">
          <button type="button" class="btn pass-search-btn">🔎 Cerca passaggi</button>
          <button class="btn btn-primary" type="submit"><span class="s2-only">Scarica il passaggio migliore del periodo</span><span class="s1-only" style="display:none;">Scarica il passaggio più recente del periodo</span></button>
        </div>
        <span class="hint fetch-status"></span>
        <div class="pass-list" style="margin-top:10px;"></div>

        <div class="schedule-panel" style="margin-top:16px; padding-top:16px; border-top:1px solid var(--line);">
          <label class="checkbox-row" style="cursor:pointer;">
            <input type="checkbox" class="schedule-toggle">
            <span>↻ Scaricamento automatico pianificato per quest'area (controlla se è arrivata una ripresa diversa e ti avvisa — vedi 🔔 Alert)</span>
          </label>
          <div class="schedule-fields grid grid-2" style="display:none; margin-top:10px;">
            <div class="field">
              <label for="sh-schedule-interval-value">Ogni</label>
              <div style="display:flex; gap:6px; align-items:center;">
                <input id="sh-schedule-interval-value" type="number" class="schedule-interval-value" value="1" min="1" style="width:70px;">
                <select class="schedule-interval-unit" aria-label="Unità dell'intervallo">
                  <option value="1">giorni</option>
                  <option value="7">settimane</option>
                </select>
              </div>
            </div>
            <div class="field">
              <label for="sh-schedule-window-days" title="Il primo passaggio si cerca in questo periodo; poi ogni controllo cerca solo i passaggi successivi all'ultimo scaricato.">Primo passaggio: ultimi</label>
              <div style="display:flex; gap:6px; align-items:center;">
                <input id="sh-schedule-window-days" type="number" class="schedule-window-days" value="30" min="1" max="365" style="width:70px;"> <span class="hint">giorni</span>
              </div>
            </div>
          </div>
          <div class="hint schedule-fields" style="display:none; margin-top:6px;">
            Si scarica solo quando c'è un passaggio nuovo: per Sentinel-2 con nuvole sull'area entro la soglia qui sopra, per Sentinel-1 della stessa orbita del primo (stessa geometria di vista, confrontabile). Ogni nuova ripresa viene confrontata con la precedente e ti arriva un alert con la variazione rilevata.
          </div>
          <button type="button" class="btn btn-sm schedule-save-btn" style="display:none; margin-top:10px;">Attiva pianificazione</button>
          <span class="hint schedule-status"></span>
          <div class="schedule-list" style="margin-top:10px;"></div>
        </div>
      </form>
      <div class="hint" style="margin-top:10px;">Copernicus: un passaggio ogni 2–5 giorni per ciascun satellite, archivio dal 2015 (Sentinel-2) e dal 2014 (Sentinel-1). Ogni ripresa è un singolo passaggio con data e ora certe. Risoluzione ~10 m/pixel. Richiede credenziali configurate in <a href="settings.php">Impostazioni</a>.</div>
    </div>

    <div id="tab-esri" class="tab-pane" style="display:none;">
      <form id="esri-form" class="fetch-form" data-source="esri">
        <input type="hidden" name="study_id" value="<?= (int)$studyId ?>">
        <input type="hidden" name="source" value="esri">
        <div class="field">
          <label>Area di interesse <span class="info-tip" tabindex="0" data-tip="Disegna un rettangolo trascinando sulla mappa (o scrivi le coordinate a mano nei campi sotto). Passa a Satellite se vuoi riconoscere visivamente l'area prima di selezionarla.">?</span></label>
          <div class="stage-toolbar">
            <div class="mode-toggle">
              <button type="button" class="mode-btn" id="esri-map-draw" title="Trascina per disegnare l'area">✎ Disegna area</button>
              <button type="button" class="mode-btn active" id="esri-map-pan" title="Trascina per spostare la mappa">✋ Sposta mappa</button>
            </div>
            <div class="mode-toggle" style="gap:6px; align-items:center;">
              <span class="hint" title="Ruota l'area da scaricare: il servizio scarica automaticamente una zona di raccolta più ampia e ritaglia poi la ripresa già ruotata come mostrato in anteprima sulla mappa.">↻ Rotazione</span>
              <input type="range" id="esri-map-rotation" name="rotation" min="-180" max="180" value="0" step="1" style="width:100px;" aria-label="Rotazione dell'area, in gradi">
              <span class="hint" id="esri-map-rotation-out">0°</span>
              <button type="button" class="btn btn-sm" id="esri-map-rotation-reset" title="Azzera la rotazione">↺</button>
            </div>
            <div class="mode-toggle">
              <button type="button" class="mode-btn active" id="esri-map-osm" title="Mappa stradale (Esri World Street Map)">🗺 Mappa</button>
              <button type="button" class="mode-btn" id="esri-map-sat" title="Vista satellitare (solo per riconoscimento visivo)">🛰 Satellite</button>
            </div>
          </div>
          <div id="esri-map-picker" style="height:320px; border:1px solid var(--line-bright); border-radius:3px; margin-bottom:14px;"></div>
        </div>

        <div class="grid grid-4">
          <div class="field"><label for="esri-min-lon">Min Lon</label><input type="text" id="esri-min-lon" name="min_lon" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[0]) : '' ?>" required></div>
          <div class="field"><label for="esri-min-lat">Min Lat</label><input type="text" id="esri-min-lat" name="min_lat" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[1]) : '' ?>" required></div>
          <div class="field"><label for="esri-max-lon">Max Lon</label><input type="text" id="esri-max-lon" name="max_lon" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[2]) : '' ?>" required></div>
          <div class="field"><label for="esri-max-lat">Max Lat</label><input type="text" id="esri-max-lat" name="max_lat" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[3]) : '' ?>" required></div>
        </div>
        <div class="tag-row">
          <button class="btn btn-primary" type="submit">Scarica l'immagine attuale</button>
          <button type="button" class="btn wayback-search-btn" title="Le versioni del mosaico Esri pubblicate dal 2014 in cui l'immagine di quest'area è diversa, ciascuna con la data reale dell'acquisizione">🕰 Versioni storiche</button>
        </div>
        <span class="hint fetch-status"></span>
        <div class="wayback-list" style="margin-top:10px;"></div>

        <div class="schedule-panel" style="margin-top:16px; padding-top:16px; border-top:1px solid var(--line);">
          <label class="checkbox-row" style="cursor:pointer;">
            <input type="checkbox" class="schedule-toggle">
            <span>↻ Scaricamento automatico pianificato per quest'area (controlla se è arrivata una ripresa diversa e ti avvisa — vedi 🔔 Alert)</span>
          </label>
          <div class="schedule-fields grid grid-2" style="display:none; margin-top:10px;">
            <div class="field">
              <label for="esri-schedule-interval-value">Ogni</label>
              <div style="display:flex; gap:6px; align-items:center;">
                <input id="esri-schedule-interval-value" type="number" class="schedule-interval-value" value="1" min="1" style="width:70px;">
                <select class="schedule-interval-unit" aria-label="Unità dell'intervallo">
                  <option value="1">giorni</option>
                  <option value="7">settimane</option>
                </select>
              </div>
            </div>
            <div class="field">
              <label for="esri-schedule-threshold" title="Percentuale di pixel cambiati sotto la quale una nuova ripresa è considerata identica alla precedente e viene scartata automaticamente.">Soglia duplicato</label>
              <div style="display:flex; gap:6px; align-items:center;">
                <input id="esri-schedule-threshold" type="number" class="schedule-threshold" value="0.5" min="0" max="100" step="0.1" style="width:70px;"> <span class="hint">% variazione minima</span>
              </div>
            </div>
          </div>
          <button type="button" class="btn btn-sm schedule-save-btn" style="display:none; margin-top:10px;">Attiva pianificazione</button>
          <span class="hint schedule-status"></span>
          <div class="schedule-list" style="margin-top:10px;"></div>
        </div>
      </form>
      <div class="hint" style="margin-top:10px;">Esri World Imagery: risoluzione spesso sub-metrica, ma un mosaico aggiornato di rado — la data reale dell'immagine viene letta dai metadati Esri e mostrata sulla ripresa. Le versioni storiche vengono dall'archivio Wayback di Esri (dal 2014). Funziona anche senza API key per uso leggero (impostabile in <a href="settings.php">Impostazioni</a> per uso sostenuto).</div>
    </div>

    <div id="tab-tiles" class="tab-pane" style="display:none;">
      <?php $tileSources = TileSources::forClient(); ?>
      <?php if (!$tileSources): ?>
        <div class="hint" style="margin-bottom:12px;">Nessuna fonte personale: aggiungine una in <a href="settings.php#fonti">Impostazioni</a>, dall'indirizzo di un servizio WMS o WMTS o con un modello URL come <code class="k">https://…/{z}/{x}/{y}.png</code>.</div>
      <?php else: ?>
      <form id="tiles-form" class="fetch-form" data-source="tiles">
        <input type="hidden" name="study_id" value="<?= (int)$studyId ?>">
        <input type="hidden" name="source" value="tiles">
        <div class="field">
          <label>Area di interesse <span class="info-tip" tabindex="0" data-tip="Disegna un rettangolo trascinando sulla mappa (o scrivi le coordinate a mano nei campi sotto). La mappa di base serve solo a riconoscere l'area: i tasselli arrivano dalla fonte scelta qui sotto.">?</span></label>
          <div class="stage-toolbar">
            <div class="mode-toggle">
              <button type="button" class="mode-btn" id="tiles-map-draw" title="Trascina per disegnare l'area">✎ Disegna area</button>
              <button type="button" class="mode-btn active" id="tiles-map-pan" title="Trascina per spostare la mappa">✋ Sposta mappa</button>
            </div>
            <div class="mode-toggle" style="gap:6px; align-items:center;">
              <span class="hint" title="Ruota l'area da scaricare: il servizio scarica automaticamente una zona di raccolta più ampia e ritaglia poi la ripresa già ruotata come mostrato in anteprima sulla mappa.">↻ Rotazione</span>
              <input type="range" id="tiles-map-rotation" name="rotation" min="-180" max="180" value="0" step="1" style="width:100px;" aria-label="Rotazione dell'area, in gradi">
              <span class="hint" id="tiles-map-rotation-out">0°</span>
              <button type="button" class="btn btn-sm" id="tiles-map-rotation-reset" title="Azzera la rotazione">↺</button>
            </div>
            <div class="mode-toggle">
              <button type="button" class="mode-btn active" id="tiles-map-osm" title="Mappa stradale (Esri World Street Map)">🗺 Mappa</button>
              <button type="button" class="mode-btn" id="tiles-map-sat" title="Vista satellitare (solo per riconoscimento visivo)">🛰 Satellite</button>
            </div>
          </div>
          <div id="tiles-map-picker" style="height:320px; border:1px solid var(--line-bright); border-radius:3px; margin-bottom:14px;"></div>
        </div>

        <div class="grid grid-4">
          <div class="field"><label for="tiles-min-lon">Min Lon</label><input type="text" id="tiles-min-lon" name="min_lon" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[0]) : '' ?>" required></div>
          <div class="field"><label for="tiles-min-lat">Min Lat</label><input type="text" id="tiles-min-lat" name="min_lat" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[1]) : '' ?>" required></div>
          <div class="field"><label for="tiles-max-lon">Max Lon</label><input type="text" id="tiles-max-lon" name="max_lon" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[2]) : '' ?>" required></div>
          <div class="field"><label for="tiles-max-lat">Max Lat</label><input type="text" id="tiles-max-lat" name="max_lat" value="<?= $study['bbox_json'] ? e((string)json_decode($study['bbox_json'],true)[3]) : '' ?>" required></div>
        </div>
        <div class="field">
          <label for="tiles-source">Fonte</label>
          <select name="tile_source_id" id="tiles-source">
            <?php foreach ($tileSources as $ts): ?>
              <option value="<?= e($ts['id']) ?>" data-max-zoom="<?= (int) $ts['max_zoom'] ?>" data-tile-px="<?= (int) $ts['tile_px'] ?>"<?= $ts['needs_date'] ? ' data-dates="' . e($ts['dates'] ?: 'non dichiarate') . '"' : '' ?>><?= e($ts['name']) ?></option>
            <?php endforeach; ?>
          </select>
        </div>
        <div class="grid grid-2">
          <div class="field">
            <label for="tiles-zoom">Zoom <span class="info-tip" tabindex="0" data-tip="Automatico: il livello più dettagliato che sta nei limiti di una ripresa (25 megapixel, 600 tasselli). Se la fonte a quel livello non ha immagini si scende da soli, e la ripresa indica lo zoom ottenuto.">?</span></label>
            <select name="zoom" id="tiles-zoom"><option value="">Automatico</option></select>
          </div>
          <div class="field">
            <label for="tiles-capture-date">Data dell'immagine <span class="info-tip" tabindex="0" data-tip="Le fonti a tasselli non dichiarano quando è stata scattata la foto, e il mosaico può mescolare epoche diverse. Se la conosci indicala: serve a ordinare le riprese e a dire il vero nelle pubblicazioni. Altrimenti la ripresa resta con data non nota.">?</span></label>
            <input id="tiles-capture-date" type="date" name="capture_date">
          </div>
        </div>
        <div class="hint" id="tiles-dates" style="margin-bottom:6px;"></div>
        <div class="hint" id="tiles-estimate" style="margin-bottom:10px;"></div>
        <div class="tag-row">
          <button class="btn btn-primary" type="submit">Scarica la ripresa</button>
        </div>
        <span class="hint fetch-status"></span>
      </form>
      <div class="hint" style="margin-top:10px;">Fonti aggiunte da te in <a href="settings.php">Impostazioni</a>. Verifica che i loro termini permettano lo scarico: la responsabilità è di chi aggiunge la fonte.</div>
      <?php endif; ?>

      <form id="tiles-import-form" class="chunked-form" data-kind="tiles" data-job="import_tiles" style="margin-top:16px; padding-top:16px; border-top:1px solid var(--line);">
        <input type="hidden" name="study_id" value="<?= (int)$studyId ?>">
        <div class="field">
          <label for="ti-archive">Importa un archivio di tasselli (MBTiles, o ZIP con cartelle z/x/y) <span class="info-tip" tabindex="0" data-tip="Il risultato di MapTilesDownloader (o di Sestante): nel formato MBTiles o repo, oppure la cartella output compressa in ZIP. Diventa una ripresa georiferita con tutta l'area dell'archivio. Fino a 2 GB.">?</span></label>
          <input id="ti-archive" type="file" name="archive" accept=".mbtiles,.sqlite,.db,.zip" required>
        </div>
        <div class="grid grid-2">
          <div class="field">
            <label for="ti-label">Etichetta</label>
            <input id="ti-label" type="text" name="label" maxlength="200" placeholder="dal nome del file">
          </div>
          <div class="field">
            <label for="ti-capture-date">Data dell'immagine</label>
            <input id="ti-capture-date" type="date" name="capture_date">
          </div>
          <div class="field">
            <label for="ti-zoom">Zoom <span class="info-tip" tabindex="0" data-tip="Il livello da usare, se l'archivio ne ha diversi. Vuoto: il più dettagliato.">?</span></label>
            <input id="ti-zoom" type="number" name="zoom" min="0" max="<?= TileSources::MAX_ZOOM ?>" placeholder="auto">
          </div>
          <div class="field">
            <label for="ti-attribution">Fonte / attribuzione</label>
            <input id="ti-attribution" type="text" name="attribution" maxlength="200" placeholder="dai metadati, se ci sono">
          </div>
        </div>
        <button class="btn btn-primary" type="submit">Importa</button>
        <span class="hint chunked-status"></span>
      </form>
    </div>
  </div>

  <div class="panel">
    <h2>Riprese in archivio (<?= count($captures) ?>)</h2>
    <div class="hint" style="margin-bottom:10px;">Seleziona due riprese: prima <span class="badge badge-cyan">A · PRIMA</span> poi <span class="badge badge-amber">B · DOPO</span>. <a class="btn btn-sm" id="open-viewer-link" href="#" style="display:none; margin-left:8px;" title="Le due riprese scelte una accanto all'altra o alternate, allineate dalle coordinate: non serve eseguire un confronto">⧉ Apri nel visore A/B</a></div>
    <div class="thumb-grid" id="capture-grid">
      <?php foreach ($captures as $c):
          $linked = Capture::linkedComparisons((int) $c['id']);
          $confirmMsg = 'Eliminare questa ripresa? L\'operazione non è reversibile.';
          if ($linked) {
              $confirmMsg .= ' Verranno eliminati anche i ' . count($linked) . ' confronto/i che la usano'
                  . (array_filter($linked, fn($l) => $l['is_saved_to_library']) ? ' (inclusi alcuni salvati in libreria)' : '') . '.';
          }
          $cMeta = CaptureMeta::of($c);
          $hasNir = $cMeta->nir() !== null;
          $hasSwir = $cMeta->swir() !== null;
      ?>
        <div class="thumb-card" data-capture-id="<?= (int)$c['id'] ?>">
          <div class="thumb"><img loading="lazy" src="<?= e(thumb_url($c['relative_path'])) ?>" style="<?= e(Capture::displayStyle($c)) ?>" alt=""></div>
          <div class="meta">
            <div class="lbl"><?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?></div>
            <?php $ci = $imageryById[(int) $c['id']] ?? null; ?>
            <div title="<?= e($ci && $ci['date_label'] ? ucfirst($ci['date_label']) : 'Data dell\'immagine non nota') ?>">
              📅 <?= $ci && $ci['date'] ? format_date_it($ci['date']) : format_date_it($c['capture_date']) ?> · <?= e(Capture::sourceLabel($c)) ?>
            </div>
            <div class="btn-row" style="margin-top:6px;">
              <a class="btn btn-sm" href="export_capture.php?id=<?= (int)$c['id'] ?>" title="Scarica il file immagine originale">⬇ Scarica</a>
              <button type="button" class="btn btn-sm btn-danger"
                data-delete="capture" data-id="<?= (int)$c['id'] ?>" data-confirm="<?= e($confirmMsg) ?>">
                Elimina
              </button>
            </div>
            <div class="btn-row">
              <button type="button" class="btn btn-sm"
                data-enhance="<?= (int)$c['id'] ?>" data-url="<?= e(storage_url($c['relative_path'])) ?>" data-label="<?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?>"
                title="Applica filtri di miglioramento (elaborati lato server) a questa sola ripresa, senza eseguire un confronto">
                ✨ Migliora
              </button>
              <a class="btn btn-sm" href="analyze_capture.php?id=<?= (int)$c['id'] ?>"
                title="Apri la vista di analisi dedicata: zoom/panning approfondito, regolazioni in tempo reale (luminosità, contrasto, saturazione, nitidezza) e annotazioni, su questa sola ripresa.">
                🔬 Analizza
              </a>
            </div>
            <?php if ($hasNir): ?>
              <div class="btn-row">
                <button type="button" class="btn btn-sm"
                  data-spectral="ndvi" data-id="<?= (int)$c['id'] ?>" data-label="<?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?>"
                  title="NDVI: evidenzia la vegetazione (verde = densa/in salute, giallo/bruno = scarsa o assente) a partire dalla banda infrarossa scaricata con questa ripresa.">
                  🌿 NDVI
                </button>
                <button type="button" class="btn btn-sm"
                  data-spectral="false_color_ir" data-id="<?= (int)$c['id'] ?>" data-label="<?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?>"
                  title="Falso colore infrarosso: la vegetazione viva appare in rosso acceso, utile per distinguere vegetazione reale da superfici solo apparentemente verdi (o viceversa).">
                  🌈 Falso colore IR
                </button>
              </div>
              <div class="btn-row">
                <button type="button" class="btn btn-sm"
                  data-spectral="ndwi" data-id="<?= (int)$c['id'] ?>" data-label="<?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?>"
                  title="NDWI: evidenzia i corpi d'acqua (blu = acqua, bruno/grigio = terra/vegetazione) a partire dalla stessa banda infrarossa usata per l'NDVI.">
                  💧 NDWI
                </button>
                <?php if ($hasSwir): ?>
                  <button type="button" class="btn btn-sm"
                    data-spectral="swir" data-id="<?= (int)$c['id'] ?>" data-label="<?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?>"
                    title="Falso colore a onde corte: attraversa il fumo e le foschie leggere, mostra il terreno bruciato in rosso-bruno e i fuochi in arancio e giallo.">
                    🛰 Onde corte
                  </button>
                <?php endif; ?>
              </div>
            <?php endif; ?>
            <?php if ($hasSwir): ?>
              <div class="btn-row">
                <button type="button" class="btn btn-sm"
                  data-spectral="fire" data-id="<?= (int)$c['id'] ?>" data-label="<?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?>"
                  title="Fuochi attivi e fonti di calore intenso (incendi, torce di gas, colate) al momento del passaggio, con le coordinate.">
                  🔥 Fuochi
                </button>
                <button type="button" class="btn btn-sm"
                  data-spectral="nbr" data-id="<?= (int)$c['id'] ?>" data-label="<?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?>"
                  title="NBR: distingue la vegetazione sana (verde) dal terreno bruciato o nudo (rosso-bruno). Per misurare il bruciato confronta due riprese, prima e dopo.">
                  🟤 NBR
                </button>
                <button type="button" class="btn btn-sm"
                  data-spectral="ndmi" data-id="<?= (int)$c['id'] ?>" data-label="<?= e($c['label'] ?: ('Ripresa #' . $c['id'])) ?>"
                  title="NDMI: acqua contenuta nella vegetazione (blu = umida, bruno = secca). Mostra irrigazione, siccità e stress delle piante.">
                  💦 Umidità
                </button>
              </div>
            <?php elseif ($hasNir && ($c['source'] ?? '') === 'sentinelhub'): ?>
              <div class="hint">Scaricata senza le onde corte: per bruciato, umidità e fuochi scarica di nuovo questo passaggio.</div>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      <?php if (empty($captures)): ?>
        <div class="empty-state" style="grid-column: 1/-1;">Nessuna ripresa ancora caricata.</div>
      <?php endif; ?>
    </div>
  </div>
</div>

<div class="panel" id="enhance-panel" style="display:none;">
  <h2>Miglioramento immagine singola</h2>
  <div class="hint" style="margin-bottom:12px;">Applica filtri di enhancing a <strong id="enhance-target-label"></strong> senza eseguire un confronto — utile per pulire/valutare una ripresa da sola, o per ottenerne una versione migliorata da scaricare o riusare in un confronto.</div>
  <div class="grid grid-2">
    <div>
      <div class="checkbox-row field"><input type="checkbox" id="eh-wb"><label for="eh-wb" style="margin:0;">Bilanciamento del bianco <span class="info-tip" tabindex="0" data-tip="Corregge eventuali dominanti di colore (es. dovute a condizioni atmosferiche o al sensore) tramite l'algoritmo gray-world, rendendo i colori dell'immagine più naturali e bilanciati.">?</span></label></div>
      <div class="checkbox-row field"><input type="checkbox" id="eh-denoise"><label for="eh-denoise" style="margin:0;">Riduzione rumore <span class="info-tip" tabindex="0" data-tip="Attenua il rumore fotografico/di compressione, utile per pulire una ripresa rumorosa prima di esportarla o riusarla in un confronto.">?</span></label></div>
      <div class="grid grid-2" style="margin-bottom:4px;">
        <select id="eh-denoise-method" aria-label="Metodo di riduzione del rumore">
          <option value="gaussian">Gaussiano</option>
          <option value="median">Mediano</option>
          <option value="bilateral">Bilaterale</option>
          <option value="nlmeans">Non-local means</option>
        </select>
        <input type="range" id="eh-denoise-strength" aria-label="Intensità della riduzione del rumore" min="1" max="10" value="3">
      </div>
      <div class="hint" style="margin-bottom:12px;">Gaussiano: sfocatura morbida generica. Mediano: efficace contro il rumore isolato tipo "sale e pepe". Bilaterale: riduce il rumore preservando meglio i bordi netti. Non-local means: il più efficace, anche il più lento. Lo slider a destra ne regola l'intensità (valori alti = più filtro, rischio di perdere dettagli reali).</div>
      <div class="checkbox-row field"><input type="checkbox" id="eh-clahe"><label for="eh-clahe" style="margin:0;">CLAHE (contrasto adattivo) <span class="info-tip" tabindex="0" data-tip="Migliora il contrasto locale dell'immagine in modo adattivo, utile su riprese con foschia o forte variazione di illuminazione tra zone diverse della stessa immagine.">?</span></label></div>
      <div class="field">
        <label for="eh-clahe-clip">Intensità (clip limit) <span class="val" id="eh-val-clahe-clip" style="margin-left:auto;">2.0</span></label>
        <input type="range" id="eh-clahe-clip" min="1" max="8" step="0.5" value="2.0">
      </div>
      <div class="field" style="margin-bottom:12px;">
        <label for="eh-clahe-grid">Località (dimensione tile) <span class="val" id="eh-val-clahe-grid" style="margin-left:auto;">8</span></label>
        <input type="range" id="eh-clahe-grid" min="2" max="16" step="1" value="8">
      </div>
    </div>
    <div>
      <div class="checkbox-row field"><input type="checkbox" id="eh-hist-eq"><label for="eh-hist-eq" style="margin:0;">Equalizzazione istogramma <span class="info-tip" tabindex="0" data-tip="Ridistribuisce l'intera gamma tonale dell'immagine per massimizzare il contrasto globale. Alternativa più semplice e uniforme al CLAHE: usa questa se il CLAHE introduce aloni innaturali, il CLAHE se invece serve un miglioramento più localizzato. Di norma non servono entrambe insieme.">?</span></label></div>
      <div class="checkbox-row field"><input type="checkbox" id="eh-edge"><label for="eh-edge" style="margin:0;">Contorni (Canny) <span class="info-tip" tabindex="0" data-tip="Sostituisce l'immagine con la mappa dei bordi netti: utile per isolare il profilo di strutture/edifici dal resto della scena.">?</span></label></div>
      <div class="grid grid-2" style="margin-bottom:12px;">
        <div class="field">
          <label for="eh-edge-low">Soglia bassa <span class="val" id="eh-val-edge-low" style="margin-left:auto;">50</span></label>
          <input type="range" id="eh-edge-low" min="0" max="255" step="5" value="50">
        </div>
        <div class="field">
          <label for="eh-edge-high">Soglia alta <span class="val" id="eh-val-edge-high" style="margin-left:auto;">150</span></label>
          <input type="range" id="eh-edge-high" min="0" max="255" step="5" value="150">
        </div>
      </div>
      <div class="checkbox-row field"><input type="checkbox" id="eh-gamma-enabled"><label for="eh-gamma-enabled" style="margin:0;">Correzione gamma <span class="info-tip" tabindex="0" data-tip="Schiarisce o scurisce l'immagine in modo non lineare. Valori sopra 1 schiariscono le zone scure, valori sotto 1 le scuriscono ulteriormente. Utile su riprese sovra/sotto-esposte.">?</span></label></div>
      <div class="field">
        <label for="eh-gamma">Gamma <span class="val" id="eh-val-gamma" style="margin-left:auto;">1.0</span></label>
        <input type="range" id="eh-gamma" min="0.2" max="3" step="0.1" value="1.0">
      </div>
      <div class="checkbox-row field"><input type="checkbox" id="eh-sharpen"><label for="eh-sharpen" style="margin:0;">Sharpening <span class="info-tip" tabindex="0" data-tip="Accentua i bordi e i dettagli fini dell'immagine, utile per rendere più leggibili i contorni di strutture in riprese leggermente sfocate.">?</span></label></div>
      <div class="field">
        <label for="eh-sharpen-amount">Intensità sharpen <span class="info-tip" tabindex="0" data-tip="Quanto applicare l'accentuazione dei bordi: valori alti possono introdurre aloni artificiali attorno ai contorni.">?</span><span class="val" id="eh-val-sharpen" style="margin-left:auto;">1.0</span></label>
        <input type="range" id="eh-sharpen-amount" min="0" max="3" step="0.1" value="1.0">
      </div>
      <div class="checkbox-row field"><input type="checkbox" id="eh-desaturate"><label for="eh-desaturate" style="margin:0;">Desaturazione B/N <span class="info-tip" tabindex="0" data-tip="Riduce gradualmente la saturazione del colore verso il bianco e nero. Utile per concentrarsi su bordi/texture/ombre (i cambiamenti strutturali reali) invece che su variazioni di colore dovute a stagione, angolo solare o sensore diverso, che possono distrarre o confondere la lettura.">?</span></label></div>
      <div class="field">
        <label for="eh-desaturate-amount">Intensità desaturazione <span class="val" id="eh-val-desaturate" style="margin-left:auto;">1.0</span></label>
        <input type="range" id="eh-desaturate-amount" min="0" max="1" step="0.05" value="1.0">
        <div class="hint">0 = colore originale invariato, 1 = bianco e nero completo. Valori intermedi attenuano le dominanti cromatiche senza eliminarle del tutto.</div>
      </div>
    </div>
  </div>
  <button class="btn btn-primary" type="button" id="enhance-apply-btn" title="Applica i filtri selezionati e genera un'anteprima prima/dopo, senza salvare nulla in archivio.">▶ Applica e anteprima</button>
  <button class="btn btn-sm" type="button" id="eh-values-reset-btn" title="Riporta gli slider (clip limit, tile, soglie, gamma, sharpen, desaturazione) ai valori predefiniti, senza deselezionare i filtri.">↺ Reset valori slider</button>
  <button class="btn btn-sm" type="button" id="enhance-close-btn" title="Chiude il pannello senza salvare l'anteprima generata.">✕ Chiudi</button>
  <span class="hint" id="enhance-status"></span>

  <div class="grid grid-2" id="enhance-preview-row" style="display:none; margin-top:16px;">
    <div>
      <h3>Originale</h3>
      <div class="viewer-stage"><img id="enhance-img-before" style="width:100%; display:block;" alt=""></div>
    </div>
    <div>
      <h3>Con filtri applicati</h3>
      <div class="viewer-stage"><img id="enhance-img-after" style="width:100%; display:block;" alt=""></div>
      <div style="display:flex; gap:8px; margin-top:10px; flex-wrap:wrap;">
        <input type="text" id="enhance-save-label" placeholder="Etichetta (opzionale)" aria-label="Etichetta della nuova ripresa" style="flex:1; min-width:160px;">
        <button class="btn btn-primary btn-sm" type="button" id="enhance-save-btn" title="Salva l'anteprima come nuova ripresa permanente in archivio, riusabile in qualunque confronto futuro.">💾 Salva come nuova ripresa</button>
      </div>
    </div>
  </div>
</div>

<div class="panel" id="spectral-panel" style="display:none;">
  <h2 id="spectral-title">Indice spettrale</h2>
  <div class="hint" style="margin-bottom:12px;" id="spectral-hint"></div>
  <div class="grid grid-2">
    <div>
      <h3>Vero colore</h3>
      <div class="viewer-stage"><img id="spectral-img-before" style="width:100%; display:block;" alt=""></div>
    </div>
    <div>
      <h3 id="spectral-result-title">Risultato</h3>
      <div class="viewer-stage"><img id="spectral-img-after" style="width:100%; display:block;" alt=""></div>
      <div style="display:flex; gap:8px; margin-top:10px; flex-wrap:wrap;">
        <input type="text" id="spectral-save-label" placeholder="Etichetta (opzionale)" aria-label="Etichetta della nuova ripresa" style="flex:1; min-width:160px;">
        <button class="btn btn-primary btn-sm" type="button" id="spectral-save-btn" title="Salva il risultato come nuova ripresa permanente in archivio.">💾 Salva come nuova ripresa</button>
      </div>
    </div>
  </div>
  <div id="spectral-fire" style="display:none; margin-top:12px;"></div>
  <button class="btn btn-sm" type="button" id="spectral-close-btn" style="margin-top:10px;">✕ Chiudi</button>
  <span class="hint" id="spectral-status"></span>
</div>

<div class="panel" id="control-points-panel" style="display:none;">
  <h2>Editor punti di controllo (allineamento manuale)</h2>
  <div class="hint" style="margin-bottom:12px;">
    Clicca un punto su <strong>A</strong> (un dettaglio riconoscibile: un incrocio, un angolo di edificio, ecc.), poi clicca lo <strong>stesso identico punto reale</strong> su B: la coppia si evidenzia con lo stesso numero e colore su entrambe le immagini. Servono almeno <strong>3 punti</strong> (4+ tollerano qualche imprecisione di click grazie al filtro RANSAC). Usa zoom e trascinamento per posizionare i punti con precisione.
  </div>
  <div class="tag-row" style="margin-bottom:12px;">
    <button type="button" class="btn btn-sm cp-mode-btn active" data-mode="point">✎ Punto <span class="info-tip" tabindex="0" data-tip="Clic su un'immagine posiziona un punto di controllo. Passa a Sposta per trascinare la vista senza rischiare di piazzare punti per sbaglio.">?</span></button>
    <button type="button" class="btn btn-sm cp-mode-btn" data-mode="pan">✋ Sposta</button>
  </div>
  <div class="grid grid-2">
    <div style="min-width:0;">
      <h3>A — riferimento</h3>
      <div class="tag-row" style="margin-bottom:6px;">
        <button type="button" class="btn btn-sm cp-zoom-btn" data-target="a" data-zoom="fit">Adatta</button>
        <button type="button" class="btn btn-sm cp-zoom-btn" data-target="a" data-zoom="1">100%</button>
        <button type="button" class="btn btn-sm cp-zoom-btn" data-target="a" data-zoom="2">200%</button>
        <button type="button" class="btn btn-sm cp-zoom-btn" data-target="a" data-zoom="4">400%</button>
      </div>
      <div class="field" style="margin-bottom:6px;">
        <label for="cp-zoom-slider-a" style="margin:0;">Zoom <span class="val" id="cp-zoom-val-a" style="margin-left:auto;">100%</span></label>
        <input type="range" id="cp-zoom-slider-a" min="10" max="800" step="1" value="100">
      </div>
      <div class="cp-scroll" id="cp-scroll-a" style="overflow:auto; max-height:420px; border:1px solid var(--border-color, #333); position:relative;">
        <div class="cp-wrap" id="cp-wrap-a" style="position:relative; display:inline-block; line-height:0;">
          <img id="cp-img-a" src="" alt="" style="display:block; max-width:none;">
        </div>
      </div>
    </div>
    <div style="min-width:0;">
      <h3>B — da allineare</h3>
      <div class="tag-row" style="margin-bottom:6px;">
        <button type="button" class="btn btn-sm cp-zoom-btn" data-target="b" data-zoom="fit">Adatta</button>
        <button type="button" class="btn btn-sm cp-zoom-btn" data-target="b" data-zoom="1">100%</button>
        <button type="button" class="btn btn-sm cp-zoom-btn" data-target="b" data-zoom="2">200%</button>
        <button type="button" class="btn btn-sm cp-zoom-btn" data-target="b" data-zoom="4">400%</button>
      </div>
      <div class="field" style="margin-bottom:6px;">
        <label for="cp-zoom-slider-b" style="margin:0;">Zoom <span class="val" id="cp-zoom-val-b" style="margin-left:auto;">100%</span></label>
        <input type="range" id="cp-zoom-slider-b" min="10" max="800" step="1" value="100">
      </div>
      <div class="cp-scroll" id="cp-scroll-b" style="overflow:auto; max-height:420px; border:1px solid var(--border-color, #333); position:relative;">
        <div class="cp-wrap" id="cp-wrap-b" style="position:relative; display:inline-block; line-height:0;">
          <img id="cp-img-b" src="" alt="" style="display:block; max-width:none;">
        </div>
      </div>
    </div>
  </div>
  <div class="tag-row" style="margin-top:10px;">
    <button type="button" class="btn btn-sm" id="cp-undo-btn">↶ Annulla ultimo punto</button>
    <button type="button" class="btn btn-sm" id="cp-clear-btn">🗑 Cancella tutti</button>
    <button type="button" class="btn btn-sm" id="cp-preview-btn">👁 Anteprima allineamento</button>
    <button type="button" class="btn btn-primary btn-sm" id="cp-save-btn">💾 Salva punti</button>
    <button type="button" class="btn btn-sm" id="cp-close-btn">✕ Chiudi</button>
  </div>
  <div class="hint" id="cp-status" style="margin-top:6px;"></div>
  <div class="grid grid-2" id="cp-preview-row" style="display:none; margin-top:16px;">
    <div>
      <h3>B allineata su A</h3>
      <div class="viewer-stage"><img id="cp-preview-aligned" style="width:100%; display:block;" alt=""></div>
    </div>
    <div>
      <h3>Sovrapposizione (blend 50/50)<span class="info-tip" tabindex="0" data-tip="A e B allineata mescolate al 50%: se l'allineamento è buono i dettagli invarianti (edifici, strade) appaiono nitidi; un disallineamento residuo si vede come uno sdoppiamento/fantasma dei contorni.">?</span></h3>
      <div class="viewer-stage"><img id="cp-preview-blend" style="width:100%; display:block;" alt=""></div>
    </div>
  </div>
</div>

<div class="panel" id="compare-panel" style="display:none;">
  <h2>Configurazione confronto</h2>
  <div class="grid grid-2">
    <div>
      <h3>Rilevamento differenze</h3>
      <div class="field">
        <label>Preset di sensibilità <span class="info-tip" tabindex="0" data-tip="Imposta in un click soglia, area minima blob e kernel morfologico su una combinazione bilanciata. Puoi comunque affinare ogni valore manualmente dopo aver scelto un preset.">?</span></label>
        <div class="tag-row">
          <button type="button" class="btn btn-sm sensitivity-preset" data-threshold="60" data-minarea="300" data-morph="5">Bassa (solo cambi marcati)</button>
          <button type="button" class="btn btn-sm sensitivity-preset" data-threshold="30" data-minarea="40" data-morph="3">Media (bilanciata)</button>
          <button type="button" class="btn btn-sm sensitivity-preset" data-threshold="15" data-minarea="10" data-morph="1">Alta (cambi sottili)</button>
        </div>
      </div>
      <div class="field">
        <label for="opt-diff-method">Metodo diff <span class="info-tip" tabindex="0" data-tip="Automatico: robusto per le riprese ad alta risoluzione (sotto 1,5 m/pixel), SSIM per Sentinel. Robusto: uniforma i colori delle due riprese e confronta colore e luminosità a celle di 2 m; non risente della trama del terreno né di scarti di qualche metro fra le fonti, vede velivoli, edifici, cantieri, ma non oggetti più piccoli di qualche metro. SSIM: confronta la struttura locale pixel per pixel; adatto a Sentinel, sotto il metro segna come cambiata quasi tutta l'area fra epoche diverse. Differenza assoluta: confronta i pixel direttamente, veloce ma sensibile a luce e colore.">?</span></label>
        <select id="opt-diff-method">
          <?php foreach (ComparisonRunner::DIFF_METHODS as $value => $label): ?>
            <option value="<?= e($value) ?>" <?= $defaults['default_diff_method'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field">
        <label for="opt-threshold">Soglia threshold <span class="info-tip" tabindex="0" data-tip="Valore (0-255) sopra il quale una differenza tra le due immagini viene considerata un cambiamento reale. Più alta = meno falsi positivi ma rischio di perdere cambi sottili. Più bassa = più sensibile ma più rumore.">?</span><span class="val" id="val-threshold" style="margin-left:auto;"><?= e($defaults['default_threshold']) ?></span></label>
        <input type="range" id="opt-threshold" min="1" max="255" value="<?= e($defaults['default_threshold']) ?>">
        <div class="hint">Più alta = meno sensibile (meno falsi positivi, rischio di perdere cambi sottili).</div>
      </div>
      <div class="checkbox-row field">
        <input type="checkbox" id="opt-otsu">
        <label for="opt-otsu" style="margin:0;">Soglia automatica (Otsu) — ignora lo slider sopra <span class="info-tip" tabindex="0" data-tip="Calcola automaticamente la soglia migliore analizzando la distribuzione delle differenze nell'immagine, invece di usare il valore fisso impostato sopra. Utile quando non sai quale soglia impostare.">?</span></label>
      </div>
      <div class="field">
        <label for="opt-minarea">Area minima blob (px²) <span class="info-tip" tabindex="0" data-tip="Scarta le zone di cambiamento più piccole di questo numero di pixel². Aumentala per eliminare rumore fotografico e micro-variazioni; abbassala se rischi di perdere piccoli dettagli rilevanti.">?</span><span class="val" id="val-minarea" style="margin-left:auto;"><?= e($defaults['default_min_blob_area']) ?></span></label>
        <input type="range" id="opt-minarea" min="0" max="2000" step="10" value="<?= e($defaults['default_min_blob_area']) ?>">
        <div class="hint">Scarta le regioni di cambiamento più piccole di questa area (riduce falsi positivi da rumore).</div>
      </div>
      <div class="field">
        <label for="opt-morph">Pulizia morfologica (kernel) <span class="info-tip" tabindex="0" data-tip="Dimensione del filtro usato per ripulire la maschera delle differenze: rimuove i puntini isolati (rumore) e richiude piccoli buchi dentro le aree di cambiamento reale, per ottenere regioni più compatte e leggibili.">?</span><span class="val" id="val-morph" style="margin-left:auto;"><?= e($defaults['default_morph_kernel']) ?></span></label>
        <input type="range" id="opt-morph" min="1" max="15" step="2" value="<?= e($defaults['default_morph_kernel']) ?>">
      </div>
      <div class="field">
        <label for="opt-alpha">Opacità overlay <span class="info-tip" tabindex="0" data-tip="Trasparenza del colore usato per evidenziare le zone di cambiamento nell'immagine overlay. Valori più alti rendono l'evidenziazione più marcata.">?</span><span class="val" id="val-alpha" style="margin-left:auto;"><?= e($defaults['default_overlay_alpha']) ?></span></label>
        <input type="range" id="opt-alpha" min="0.05" max="0.9" step="0.05" value="<?= e($defaults['default_overlay_alpha']) ?>">
      </div>
      <?php if ($studyZones = array_filter(StudyZone::forStudy($studyId), fn($z) => count($z['polygon'] ?? []) >= 3)): ?>
      <div class="field">
        <label for="opt-zone">Solo in una zona <span class="info-tip" tabindex="0" data-tip="Limita differenze, conteggi e oggetti a una zona di conteggio dello studio, di qualunque forma: un piazzale, un molo, un isolato. La ripresa A deve avere le coordinate. L'allineamento e i colori si calcolano comunque su tutta l'area comune.">?</span></label>
        <select id="opt-zone">
          <option value="">Tutta l'area comune</option>
          <?php foreach ($studyZones as $z): ?><option value="<?= (int) $z['id'] ?>"><?= e($z['name']) ?></option><?php endforeach; ?>
        </select>
      </div>
      <?php endif; ?>
      <div class="checkbox-row field">
        <input type="checkbox" id="opt-objects" checked>
        <label for="opt-objects" style="margin:0;">Confronta anche gli oggetti (velivoli, navi, veicoli) <span class="info-tip" tabindex="0" data-tip="Usa il rilevamento automatico su entrambe le riprese (lo esegue se manca) e confronta gli oggetti trovati per posizione geografica, categoria e dimensioni: comparsi, spariti, rimasti. Non risente di ombre, colori o trama del terreno. Solo per riprese georiferite più dettagliate di 2 m/pixel; un oggetto spostato di qualche decina di metri risulta sparito da un posto e comparso in un altro.">?</span></label>
      </div>
      <div class="checkbox-row field">
        <input type="checkbox" id="opt-mask-clouds" checked>
        <label for="opt-mask-clouds" style="margin:0;">Escludi le nuvole (Sentinel-2) <span class="info-tip" tabindex="0" data-tip="Lascia fuori dal confronto le zone coperte da nuvole, veli e ombre di nuvole in una delle due riprese, secondo la classificazione di Copernicus: nell'overlay sono velate di grigio, e il risultato dice quanta area è rimasta esclusa. Vale per le riprese Sentinel-2 scaricate da questa versione in poi; per Esri le nuvole non sono note.">?</span></label>
      </div>
      <div class="checkbox-row field" id="opt-align-row">
        <input type="checkbox" id="opt-align" checked>
        <label for="opt-align" style="margin:0;">Allinea automaticamente le due riprese prima del confronto <span class="info-tip" tabindex="0" data-tip="Corregge piccoli disallineamenti tra le due riprese (rotazione, traslazione, scala) prima di confrontarle, tramite riconoscimento automatico dei punti in comune (motore ORB+ECC). Consigliato quasi sempre: senza allineamento, anche un piccolo scostamento nell'inquadratura genera falsi cambiamenti lungo tutti i bordi degli oggetti.">?</span></label>
      </div>
      <div class="field">
        <label>Modalità di allineamento <span class="info-tip" tabindex="0" data-tip="Automatico: se entrambe le riprese sono georiferite (scaricate da Copernicus o Esri, o derivate da queste) le allinea dalle coordinate geografiche, il metodo più affidabile fra fonti ed epoche diverse, e poi rifinisce confrontando le immagini; altrimenti cerca punti in comune nelle immagini (ORB+ECC). Solo dalle immagini: sempre il secondo metodo. Manuale: indichi tu coppie di punti corrispondenti — per le immagini caricate senza coordinate, quando il resto non basta.">?</span></label>
        <div class="tag-row">
          <button type="button" class="btn btn-sm align-mode-btn active" data-mode="auto">Automatico</button>
          <button type="button" class="btn btn-sm align-mode-btn" data-mode="features">Solo dalle immagini</button>
          <button type="button" class="btn btn-sm align-mode-btn" data-mode="manual">Manuale (punti di controllo)</button>
        </div>
        <div id="manual-align-block" style="display:none; margin-top:8px;">
          <div class="hint" id="manual-align-status">Nessun punto salvato per questa coppia di riprese.</div>
          <button type="button" class="btn btn-sm" id="open-control-points-btn" style="margin-top:6px;">✏️ Apri editor punti di controllo</button>
        </div>
      </div>
    </div>
    <div>
      <h3>Enhancement pre-analisi (applicato a entrambe le riprese)</h3>
      <div class="checkbox-row field"><input type="checkbox" id="opt-wb"><label for="opt-wb" style="margin:0;">Bilanciamento del bianco (gray-world) <span class="info-tip" tabindex="0" data-tip="Corregge eventuali dominanti di colore causate da condizioni atmosferiche o sensori diversi tra le due riprese, per renderle più comparabili prima del confronto.">?</span></label></div>
      <div class="checkbox-row field"><input type="checkbox" id="opt-denoise"><label for="opt-denoise" style="margin:0;">Riduzione rumore <span class="info-tip" tabindex="0" data-tip="Attenua il rumore fotografico/di compressione prima del confronto, riducendo i falsi positivi causati da variazioni casuali di singoli pixel piuttosto che da cambiamenti reali.">?</span></label></div>
      <div class="grid grid-2" style="margin-bottom:4px;">
        <select id="opt-denoise-method" aria-label="Metodo di riduzione del rumore">
          <option value="gaussian">Gaussiano</option>
          <option value="median">Mediano</option>
          <option value="bilateral">Bilaterale</option>
          <option value="nlmeans">Non-local means</option>
        </select>
        <input type="range" id="opt-denoise-strength" aria-label="Intensità della riduzione del rumore" min="1" max="10" value="3">
      </div>
      <div class="hint" style="margin-bottom:12px;">Gaussiano: sfocatura morbida generica. Mediano: efficace contro il rumore isolato tipo "sale e pepe". Bilaterale: riduce il rumore preservando meglio i bordi netti. Non-local means: il più efficace, anche il più lento. Lo slider a destra ne regola l'intensità (valori alti = più filtro, rischio di perdere dettagli reali).</div>
      <div class="checkbox-row field"><input type="checkbox" id="opt-clahe"><label for="opt-clahe" style="margin:0;">CLAHE (contrasto adattivo) <span class="info-tip" tabindex="0" data-tip="Migliora il contrasto locale dell'immagine in modo adattivo, utile su riprese con foschia o forte variazione di illuminazione tra zone diverse della stessa immagine.">?</span></label></div>
      <div class="field">
        <label for="opt-clahe-clip">Intensità (clip limit) <span class="info-tip" tabindex="0" data-tip="Quanto il contrasto locale può essere amplificato in ogni zona: valori alti = più contrasto ma rischio di aloni/rumore amplificato, valori bassi = effetto più delicato.">?</span><span class="val" id="val-clahe-clip" style="margin-left:auto;">2.0</span></label>
        <input type="range" id="opt-clahe-clip" min="1" max="8" step="0.5" value="2.0">
      </div>
      <div class="field" style="margin-bottom:12px;">
        <label for="opt-clahe-grid">Località (dimensione tile) <span class="info-tip" tabindex="0" data-tip="Dimensione delle zone in cui l'immagine viene divisa per calcolare il contrasto locale: valori bassi (tile più piccole) = effetto più localizzato/dettagliato, valori alti = più simile a un'equalizzazione globale.">?</span><span class="val" id="val-clahe-grid" style="margin-left:auto;">8</span></label>
        <input type="range" id="opt-clahe-grid" min="2" max="16" step="1" value="8">
      </div>
      <div class="checkbox-row field"><input type="checkbox" id="opt-hist-eq"><label for="opt-hist-eq" style="margin:0;">Equalizzazione istogramma <span class="info-tip" tabindex="0" data-tip="Ridistribuisce l'intera gamma tonale dell'immagine per massimizzare il contrasto globale. Alternativa più semplice e uniforme al CLAHE: usa questa se il CLAHE introduce aloni innaturali, il CLAHE se invece serve un miglioramento più localizzato. Di norma non servono entrambe insieme.">?</span></label></div>
      <div class="checkbox-row field"><input type="checkbox" id="opt-gamma-enabled"><label for="opt-gamma-enabled" style="margin:0;">Correzione gamma <span class="info-tip" tabindex="0" data-tip="Schiarisce o scurisce l'immagine in modo non lineare. Valori sopra 1 schiariscono le zone scure, valori sotto 1 le scuriscono ulteriormente. Utile su riprese sovra/sotto-esposte.">?</span></label></div>
      <div class="field">
        <label for="opt-gamma">Gamma <span class="val" id="val-gamma" style="margin-left:auto;">1.0</span></label>
        <input type="range" id="opt-gamma" min="0.2" max="3" step="0.1" value="1.0">
      </div>
      <div class="checkbox-row field"><input type="checkbox" id="opt-sharpen"><label for="opt-sharpen" style="margin:0;">Sharpening <span class="info-tip" tabindex="0" data-tip="Accentua i bordi e i dettagli fini dell'immagine, utile per rendere più leggibili i contorni di strutture in riprese leggermente sfocate.">?</span></label></div>
      <div class="field">
        <label for="opt-sharpen-amount">Intensità sharpen <span class="info-tip" tabindex="0" data-tip="Quanto applicare l'accentuazione dei bordi: valori alti possono introdurre aloni artificiali attorno ai contorni.">?</span><span class="val" id="val-sharpen" style="margin-left:auto;">1.0</span></label>
        <input type="range" id="opt-sharpen-amount" min="0" max="3" step="0.1" value="1.0">
      </div>
      <div class="checkbox-row field"><input type="checkbox" id="opt-desaturate"><label for="opt-desaturate" style="margin:0;">Desaturazione B/N <span class="info-tip" tabindex="0" data-tip="Riduce gradualmente la saturazione del colore verso il bianco e nero su entrambe le riprese prima del confronto. Utile per concentrarsi su bordi/texture/ombre (i cambiamenti strutturali reali) invece che su variazioni di colore dovute a stagione, angolo solare o sensore diverso tra le due riprese, che possono generare falsi positivi cromatici.">?</span></label></div>
      <div class="field">
        <label for="opt-desaturate-amount">Intensità desaturazione <span class="val" id="val-desaturate" style="margin-left:auto;">1.0</span></label>
        <input type="range" id="opt-desaturate-amount" min="0" max="1" step="0.05" value="1.0">
        <div class="hint">0 = colore originale invariato, 1 = bianco e nero completo.</div>
      </div>
    </div>
  </div>
  <button class="btn btn-primary" id="run-compare-btn" style="margin-top:10px;">▶ Esegui confronto</button>
  <button type="button" class="btn btn-sm" id="opt-values-reset-btn" style="margin-top:10px;" title="Riporta gli slider di enhancement (clip limit, tile, gamma, sharpen, desaturazione) ai valori predefiniti, senza deselezionare i filtri.">↺ Reset valori slider</button>
  <span class="hint" id="compare-status"></span>
</div>

<div class="panel" id="results-panel" style="display:none;">
  <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px;">
    <h2 style="margin:0;">Report differenze</h2>
    <div style="display:flex; flex-wrap:wrap; gap:8px; align-items:center;">
      <input type="text" id="result-title" placeholder="Titolo del confronto (opzionale)" aria-label="Titolo del confronto" style="width:260px; max-width:100%; display:inline-block;">
      <a class="btn btn-sm" id="comparison-viewer-link" href="#" title="Le due riprese allineate, a tutta pagina">⧉ Visore A/B a tutta pagina</a>
      <a class="btn btn-sm" id="export-comparison-btn" href="#" title="Scarica uno ZIP con riprese originali, immagini di risultato e report">⬇ Esporta pacchetto</a>
      <details class="menu" id="comparison-gis">
        <summary class="btn btn-sm" title="Livelli e immagini georiferite, per QGIS e Google Earth">⬇ GIS</summary>
        <div class="menu-items">
          <a data-gis="api/export_geo.php?format=kml">KML — differenze, oggetti, annotazioni</a>
          <a data-gis="api/export_geo.php?format=geojson">GeoJSON — gli stessi livelli</a>
          <a data-gis="export_geotiff.php?view=aligned_b">GeoTIFF — B riallineata</a>
          <a data-gis="export_geotiff.php?view=overlay">GeoTIFF — differenze sovrapposte</a>
          <a data-gis="export_geotiff.php?view=heatmap">GeoTIFF — mappa di calore</a>
          <a data-gis="export_geotiff.php?view=mask">GeoTIFF — maschera</a>
          <?php foreach (['burn_change' => 'bruciato', 'vegetation_change' => 'vegetazione', 'water_change' => 'acqua'] as $view => $name): ?>
            <a data-gis="export_geotiff.php?view=<?= $view ?>" data-needs-view="<?= $view ?>">GeoTIFF — <?= $name ?></a>
          <?php endforeach; ?>
        </div>
      </details>
      <button class="btn btn-primary btn-sm" id="save-library-btn">💾 Salva in libreria</button>
    </div>
  </div>

  <div class="alert alert-warning" id="same-acquisition-warning" style="display:none; margin-top:12px;"></div>
  <div class="alert alert-warning" id="cmp-reliability-warning" style="display:none; margin-top:12px;"></div>
  <div class="grid grid-4" id="result-stats" style="margin:16px 0;"></div>

  <div class="viewer-tabs">
    <button type="button" class="view-tab-btn active" data-view="overlay">Overlay differenze <span class="info-tip" tabindex="0" data-tip="La ripresa 'dopo' con le zone di cambiamento evidenziate in ciano semi-trasparente e delimitate da riquadri numerati (uno per regione rilevata). È la vista principale per capire a colpo d'occhio dove sono i cambiamenti e la loro estensione relativa l'uno rispetto all'altro.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="heatmap">Heatmap <span class="info-tip" tabindex="0" data-tip="Mappa di calore della differenza calcolata pixel per pixel (SSIM o differenza assoluta), prima di applicare la soglia: più il colore tende al bianco/giallo, maggiore è la differenza in quel punto. A differenza dell'overlay (sì/no cambiamento) mostra l'intensità in modo continuo — utile per capire quanto è netto un cambiamento, non solo dove si trova.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="swipe">⧉ Visore A/B <span class="info-tip" tabindex="0" data-tip="Le due riprese (A, e B riallineata su A) con zoom e spostamento comuni: affiancate, con la tendina, alternate nello stesso punto o in dissolvenza. Nessuna elaborazione: solo le due foto reali, per un controllo a occhio prima di fidarsi dell'analisi automatica.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="mask">Maschera <span class="info-tip" tabindex="0" data-tip="Maschera binaria bianco/nero: bianco dove la differenza supera la soglia impostata ed è sopravvissuta alla pulizia dal rumore, nero altrove. È esattamente l'area che l'algoritmo sta contando come cambiamento — utile per capire concretamente cosa include (o esclude) il calcolo delle statistiche e delle regioni.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="edges">Contorni <span class="info-tip" tabindex="0" data-tip="Rilevamento dei bordi (Canny) sulla ripresa 'dopo': evidenzia il profilo netto di strutture ed elementi. Utile per distinguere il contorno di una nuova costruzione dal rumore diffuso di un cambiamento non strutturale (es. variazione di colore/umidità del terreno), che nell'overlay potrebbe sembrare simile.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="burn_change" data-needs-view="burn_change">🔥 Bruciato <span class="info-tip" tabindex="0" data-tip="Differenza dell'indice NBR fra prima e dopo (dNBR), in classi di gravità: giallo bassa, arancio medio-bassa, rosso medio-alta, viola alta, verde ricrescita. Rende al meglio con un 'dopo' vicino all'evento e un 'prima' della stessa stagione. Raccolti, arature e siccità danno un segnale simile a quello del fuoco.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="vegetation_change" data-needs-view="vegetation_change">🌿 Vegetazione <span class="info-tip" tabindex="0" data-tip="Dove l'NDVI è sceso (rosso) o salito (verde) di almeno 0,2: taglio di alberi, sbancamenti, raccolti, ricrescita. Fra stagioni diverse cambia tutta la campagna: confronta lo stesso periodo dell'anno.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="water_change" data-needs-view="water_change">💧 Acqua <span class="info-tip" tabindex="0" data-tip="Acqua comparsa (ciano), ritirata (arancio) e presente in entrambe le riprese (blu), dall'indice NDWI: allagamenti, livello di invasi e bacini, linea di costa.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="original-a">📷 Originale A <span class="info-tip" tabindex="0" data-tip="La ripresa 'prima' così come effettivamente usata nel calcolo: con gli stessi filtri di enhancement pre-analisi eventualmente selezionati (identici a quelli applicati a B), ma senza overlay/heatmap/altre viste elaborate. Se non hai selezionato alcun filtro, coincide con la foto originale.">?</span></button>
    <button type="button" class="view-tab-btn" data-view="original-b">📷 Originale B <span class="info-tip" tabindex="0" data-tip="La ripresa 'dopo' così come effettivamente usata nel calcolo: riallineata geometricamente su A e con gli stessi filtri di enhancement pre-analisi eventualmente selezionati, ma senza overlay/heatmap/altre viste elaborate.">?</span></button>
  </div>

  <div style="margin:12px 0; padding:12px; border:1px solid var(--line); border-radius:4px;">
    <label for="cmp-share-caption" style="display:flex; align-items:center; gap:6px;">Condividi la vista corrente <span class="info-tip" tabindex="0" data-tip="Condivide l'immagine attualmente selezionata sopra (overlay/heatmap/maschera/contorni/originali — non disponibile per il visore A/B, che non è un'immagine salvata). Anteprima e didascalia sono sempre modificabili prima dell'invio, mai una pubblicazione automatica.">?</span></label>
    <textarea id="cmp-share-caption" rows="4" style="width:100%; margin-top:6px;"></textarea>
    <?php $publishPrefix = 'cmp'; $publishKind = 'comparison'; $publishTitle = $study['title']; require __DIR__ . '/partials/publish_options.php'; ?>
    <div id="cmp-esri-notice" style="display:none;"><?php $esriNoticeVisible = true; require __DIR__ . '/partials/esri_share_notice.php'; ?></div>
    <div class="tag-row" style="margin-top:8px;">
      <button type="button" class="btn btn-sm" id="cmp-share-preview-btn">👁 Anteprima</button>
      <button type="button" class="btn btn-primary btn-sm" id="cmp-share-telegram-btn">📤 Invia su Telegram</button>
      <button type="button" class="btn btn-sm" id="cmp-share-copy-btn">📋 Copia immagine negli appunti</button>
      <button type="button" class="btn btn-sm" id="cmp-share-twitter-btn">🐦 Apri su X</button>
    </div>
    <span class="hint" id="cmp-share-status"></span>
  </div>

  <div class="grid grid-2" id="result-grid">
    <div>
      <div class="stage-toolbar" id="stage-toolbar">
        <div class="mode-toggle" id="mode-toggle">
          <button type="button" class="mode-btn" data-mode="annotate" title="Trascina per disegnare un'annotazione">✎ Annota</button>
          <button type="button" class="mode-btn active" data-mode="pan" title="Trascina per spostare l'immagine ingrandita">✋ Sposta</button>
        </div>
        <div class="zoom-controls">
          <button type="button" class="btn btn-sm" id="zoom-out" title="Riduci zoom">−</button>
          <span class="zoom-level" id="zoom-level">100%</span>
          <button type="button" class="btn btn-sm" id="zoom-in" title="Aumenta zoom">+</button>
          <button type="button" class="btn btn-sm" id="zoom-reset" title="Ripristina zoom e posizione">Reset</button>
        </div>
      </div>

      <div class="viewer-stage" id="stage-single">
        <div class="zoom-viewport" id="stage-viewport">
          <div class="zoom-content" id="stage-content">
            <img id="stage-img" src="" alt="">
            <canvas id="annotate-canvas"></canvas>
          </div>
        </div>
      </div>
      <div class="hint series-legend" id="stage-legend" style="display:none;"></div>
      <div id="stage-ab" style="display:none;"></div>
      <?php $geoBarId = 'cmp-geo-bar'; require __DIR__ . '/partials/geo_bar.php'; ?>
      <div class="hint" style="margin-top:8px;" id="stage-hint">Modalità <strong>Annota</strong>: trascina per disegnare un&rsquo;annotazione. Modalità <strong>Sposta</strong>: trascina per spostare l'immagine quando sei ingrandito. Rotellina del mouse per zoomare (o i pulsanti +/−).</div>
    </div>
    <div>
      <h3>Regioni di cambiamento rilevate</h3>
      <div class="hint" style="margin-bottom:8px;">Clicca una regione (qui o direttamente il suo riquadro sull'immagine) per ingrandirla automaticamente. "✎ Annota" la trasforma in un'annotazione con un click.</div>
      <div class="region-list" id="region-list"></div>
      <div id="object-change-section" style="display:none;">
        <h3 style="margin-top:18px;">Oggetti comparsi e spariti</h3>
        <div class="hint" id="object-change-hint" style="margin-bottom:8px;"></div>
        <label class="checkbox-row" style="margin-bottom:8px;"><input type="checkbox" id="show-objects" checked> Mostra sull'immagine <span class="hint">(verde: comparso, rosso: sparito, grigio: rimasto, cioè stesso posto e misure compatibili)</span></label>
        <div class="region-list" id="object-list"></div>
      </div>
      <h3 style="margin-top:18px;">Annotazioni</h3>
      <div id="annotation-list"></div>
    </div>
  </div>
</div>

<div class="panel">
  <h2>Storico confronti dello studio</h2>
  <?php if (empty($comparisons)): ?>
    <div class="empty-state">Nessun confronto ancora eseguito per questo studio.</div>
  <?php else: ?>
    <div class="table-responsive">
    <table>
      <thead><tr><th>Data</th><th>Titolo</th><th>Cambiamento</th><th>Regioni</th><th></th></tr></thead>
      <tbody>
        <?php foreach ($comparisons as $cmp): $stats = json_decode($cmp['stats_json'], true); ?>
          <tr>
            <td><?= format_datetime_it($cmp['created_at']) ?></td>
            <td><?= e($cmp['title'] ?: '—') ?> <?= $cmp['is_saved_to_library'] ? '<span class="badge badge-green">libreria</span>' : '' ?></td>
            <td><?= isset($stats['changed_ratio']) ? round($stats['changed_ratio'] * 100, 2) . '%' : '—' ?><?php if ($zoneName = json_decode($cmp['params_json'] ?? '', true)['zone_name'] ?? null): ?><div class="hint">zona <?= e($zoneName) ?></div><?php endif; ?></td>
            <td><?= $stats['num_regions'] ?? '—' ?></td>
            <td>
              <button class="btn btn-sm" data-load-comparison="<?= (int)$cmp['id'] ?>">Apri</button>
              <a class="btn btn-sm" href="export_comparison.php?id=<?= (int)$cmp['id'] ?>" title="Scarica ZIP (immagini + report)">⬇ Esporta</a>
              <button class="btn btn-sm btn-danger" data-delete="comparison" data-id="<?= (int)$cmp['id'] ?>">Elimina</button>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
    </div>
  <?php endif; ?>
</div>

<div class="panel" id="area-history-panel">
  <h2>📈 Storico dell'area <span class="info-tip" tabindex="0" data-tip="Per ogni ripresa, nell'ordine della data reale dell'immagine: quanti aerei, elicotteri, navi e veicoli ha trovato il rilevamento automatico, e quali tipi di velivolo hai identificato: nelle annotazioni (etichette che corrispondono a un tipo della tabella, es. 'P-8 Poseidon') o confermando un oggetto. Il rilevamento richiede riprese dettagliate (fino a 2 m/pixel): le riprese Sentinel non sono adatte. I conteggi tengono conto delle tue verifiche: gli oggetti scartati non contano, quelli aggiunti sì. Senza verifiche dipendono dalla soglia di confidenza e da cosa è visibile, e sono indicativi.">?</span></h2>
  <div id="area-history-chart"></div>
  <div class="tag-row" style="margin:8px 0;">
    <button type="button" class="btn btn-sm" id="area-history-detect-all" title="Esegue il rilevamento automatico (confidenza 0,25) su ogni ripresa adatta che non l'ha ancora: una alla volta, può richiedere qualche minuto">🎯 Rileva sulle riprese mancanti</button>
    <a class="btn btn-sm" href="api/area_history.php?study_id=<?= (int)$studyId ?>&amp;format=csv" title="Tabella per un foglio di calcolo">⬇ CSV</a>
    <span class="hint" id="area-history-status"></span>
  </div>
  <div id="area-history-table"><div class="hint">Caricamento…</div></div>
</div>

<script nonce="<?= Security::nonce() ?>">
window.ORBITALEYE = {
  studyId: <?= (int)$studyId ?>,
  // display_ratio: larghezza/altezza con cui mostrarla (Capture::displayRatio);
  // geo_affine: da frazioni dell'immagine a gradi (Geo::affine).
  captures: <?= js_json(array_map(fn($c) => $c + ['display_ratio' => Capture::displayRatio($c), 'geo_affine' => Geo::affine(Capture::resolveGeoRef($c))], $captures)) ?>,
  comparisons: <?= js_json(array_map(function($c) {
      $c['stats'] = json_decode($c['stats_json'], true);
      $c['regions'] = json_decode($c['regions_json'], true);
      $c['result_paths'] = json_decode($c['result_paths_json'], true);
      return $c;
  }, $comparisons)) ?>,
  // Ultimo confronto SALVATO in libreria: è quello del "Riepilogo di studio"
  // (lo stesso che il server condivide su Telegram, vedi api/share.php).
  latestSavedComparisonId: <?= $latestComparison ? (int) $latestComparison['id'] : 'null' ?>,
  // Provenienza per ripresa e del riepilogo (vedi sopra e ImageryAttribution).
  imagery: <?= js_json((object) $imageryById) ?>,
  summaryImagery: <?= js_json($summaryImagery ? ['strip' => $summaryImagery['strip'], 'isEsri' => $summaryImagery['is_esri']] : null) ?>,
  mediaBase: 'media.php?path='
};
</script>
<!-- Leaflet 1.9.4 servito localmente (assets/leaflet/), non da CDN: ogni
     apertura di questa pagina comunicava altrimenti a unpkg.com IP,
     user-agent e referer dell'analista — incoerente con l'attenzione
     OPSEC seguita ovunque nel resto della piattaforma — e la mappa di
     selezione dell'area smetteva di funzionare se il CDN era
     irraggiungibile. I file sono identici a quelli ufficiali: hash
     SHA-256 verificati contro gli attributi integrity usati prima. -->
<link rel="stylesheet" href="assets/leaflet/leaflet.css">
<script nonce="<?= Security::nonce() ?>" src="assets/leaflet/leaflet.js"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/coords.js?v=<?= @filemtime(__DIR__ . '/assets/js/coords.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/geo-bar.js?v=<?= @filemtime(__DIR__ . '/assets/js/geo-bar.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/ab-viewer.js?v=<?= @filemtime(__DIR__ . '/assets/js/ab-viewer.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/map-picker.js?v=<?= @filemtime(__DIR__ . '/assets/js/map-picker.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/zoom-pan.js?v=<?= @filemtime(__DIR__ . '/assets/js/zoom-pan.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/enhance-steps.js?v=<?= @filemtime(__DIR__ . '/assets/js/enhance-steps.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/enhance-panel.js?v=<?= @filemtime(__DIR__ . '/assets/js/enhance-panel.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/spectral-panel.js?v=<?= @filemtime(__DIR__ . '/assets/js/spectral-panel.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/control-points.js?v=<?= @filemtime(__DIR__ . '/assets/js/control-points.js') ?: time() ?>"></script>
<script nonce="<?= Security::nonce() ?>" src="assets/js/study.js?v=<?= @filemtime(__DIR__ . '/assets/js/study.js') ?: time() ?>"></script>

<?php require __DIR__ . '/partials/footer.php'; ?>
