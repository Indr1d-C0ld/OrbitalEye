<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

/** Fonti incrociate di uno studio: passaggi dei satelliti, aerei, punti di calore, navi, cronologia. */
$studyId = (int) ($_GET['id'] ?? 0);
$study = $studyId ? Study::find($studyId) : null;
if (!$study) {
    http_response_code(404);
    exit('Studio non trovato');
}

$areas = StudyArea::choices($study);
$scans = ShipScan::forStudy($studyId);
$hasKey = (string) AppSettings::get('firms_map_key') !== '';
$km2 = fn(float $v) => number_format($v, $v < 10 ? 2 : 0, ',', '.') . ' km²';
$margins = function (string $id, array $km, int $selected): void {
    echo '<select id="' . $id . '" name="margin_m">';
    foreach ($km as $k) {
        echo '<option value="' . $k * 1000 . '"' . ($k === $selected ? ' selected' : '') . '>' . ($k ? "$k km per lato" : 'niente') . '</option>';
    }
    echo '</select>';
};

$pageTitle = $study['title'] . ' — Fonti incrociate';
$activeNav = 'dashboard';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel" data-no-collapse>
  <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
    <a class="btn btn-sm" href="study.php?id=<?= $studyId ?>">← Torna allo studio</a>
    <nav class="tag-row" aria-label="Sezioni">
      <a class="btn btn-sm" href="#passaggi">🛰 Passaggi</a><a class="btn btn-sm" href="#aerei">✈ Aerei</a><a class="btn btn-sm" href="#calore">🔥 Calore</a><a class="btn btn-sm" href="#navi">🚢 Navi</a><a class="btn btn-sm" href="#cronologia">🕒 Cronologia</a>
    </nav>
  </div>
</div>

<?php if (!$areas): ?>
  <div class="alert alert-warning">Questo studio non ha un'area, né zone, né riprese georiferite: indica l'area dello studio o scarica una ripresa per usare questa pagina.</div>
<?php endif; ?>

<div class="panel">
  <h2>Mappa</h2>
  <div class="sentinel-toolbar" style="margin-top:0;">
    <label class="hint" for="src-area">Area</label>
    <select id="src-area"><?php foreach ($areas as $key => $a): ?><option value="<?= e($key) ?>"><?= e($a['name'] . ' (' . $km2($a['km2']) . ')') ?></option><?php endforeach; ?></select>
    <label class="checkbox-row"><input type="checkbox" id="map-hotspots" checked> 🔥 Calore</label>
    <label class="checkbox-row"><input type="checkbox" id="map-aircraft" checked> ✈ Aerei</label>
    <label class="checkbox-row"><input type="checkbox" id="map-ships" checked> 🚢 Navi</label>
    <label class="checkbox-row"><input type="checkbox" id="map-radar"> Immagine radar</label>
    <label class="checkbox-row"><input type="checkbox" id="map-sat" checked> Satellite</label>
  </div>
  <div id="sources-map"></div>
  <div class="hint series-legend" id="map-legend">
    <span class="item"><span class="key key-round" style="background:#ff8f26"></span>punto di calore, più grande se più potente</span>
    <span class="item"><span class="key key-round" style="background:#00fff2"></span>aereo civile</span>
    <span class="item"><span class="key key-round" style="background:#ff2b6d"></span>aereo militare</span>
    <span class="item"><span class="key key-round" style="background:#38ffb0"></span>nave</span>
    <span class="item"><span class="key key-round" style="background:#9aa4b2"></span>punto fisso sull'acqua</span>
  </div>
</div>

<div class="panel" id="passaggi">
  <h2>Passaggi dei satelliti</h2>
  <p class="hint">Quando un satellite passerà sopra l'area, calcolato qui dalle orbite pubbliche. Per i dati gratuiti dice quando arriverà la prossima ripresa; per i commerciali quando <em>potrebbero</em> guardare lì, non se lo faranno: riprendono su ordinazione. L'area non esce dal server.</p>
  <form id="passes-form" class="sentinel-form">
    <div class="field"><label>Satelliti</label>
      <?php foreach (SatellitePasses::GROUPS as $key => $name): ?>
        <label class="checkbox-row"><input type="checkbox" name="groups" value="<?= $key ?>"<?= $key === 'free' ? ' checked' : '' ?>> <?= e($name) ?></label>
      <?php endforeach; ?></div>
    <div class="field"><label for="pf-period">Periodo</label>
      <select id="pf-period" name="period"><option value="0,3">prossimi 3 giorni</option><option value="0,7" selected>prossimi 7 giorni</option><option value="0,10">prossimi 10 giorni</option><option value="-3,3">ultimi 3 giorni</option><option value="-7,7">ultimi 7 giorni</option></select></div>
    <div class="field" style="align-self:end;"><div class="tag-row">
      <button type="submit" class="btn btn-primary"<?= $areas ? '' : ' disabled' ?>>Calcola</button>
      <?php if ($areas): ?><a class="btn" id="passes-ics" href="#" title="I prossimi 10 giorni di Sentinel e Landsat, da aprire con l'agenda del telefono o del computer">📅 Calendario</a><?php endif; ?></div></div>
  </form>
  <div class="hint" id="passes-status" role="status"></div>
  <div id="passes-list"></div>
</div>

<div class="panel" id="aerei">
  <h2>Aerei con transponder</h2>
  <p class="hint">Chi sta volando sopra l'area in questo momento, da adsb.lol, una rete di ricevitori volontari; e, se lo accendi, il registro di chi è passato. Chi vola con il transponder spento non compare, e nelle zone senza ricevitori non compare nessuno: <strong>l'assenza non prova niente</strong>. A terra quasi tutti lo spengono. <span class="info-tip" tabindex="0" data-tip="Al servizio non arriva l'area esatta ma un cerchio più grande, con il centro arrotondato.">?</span></p>
  <form id="aircraft-form" class="sentinel-form">
    <div class="field"><label for="af-margin">Allarga l'area di</label><?php $margins('af-margin', [0, 5, 10, 25, 50], 10); ?></div>
    <div class="field" style="align-self:end;"><button type="submit" class="btn btn-primary"<?= $areas ? '' : ' disabled' ?>>Chi c'è adesso</button></div>
    <div class="field"><label>Registro <span class="info-tip" tabindex="0" data-tip="Ogni quarto d'ora annota chi è sopra l'area scelta, allargata come indicato qui a fianco: una riga per velivolo e per giorno, conservata un anno. Al massimo <?= SourceWatch::KINDS['aircraft'][2] ?> studi insieme.">?</span></label>
      <label class="checkbox-row"><input type="checkbox" id="aircraft-watch"<?= $areas ? '' : ' disabled' ?>> Annota chi passa</label>
      <div class="hint" id="aircraft-watch-info"></div></div>
  </form>
  <div class="hint" id="aircraft-status" role="status"></div>
  <div id="aircraft-now"></div>
  <div id="aircraft-log" style="display:none;">
    <div class="sentinel-toolbar">
      <strong>Registro</strong>
      <label class="hint" for="aircraft-days">Periodo</label><select id="aircraft-days"><option value="1">oggi</option><option value="7" selected>ultimi 7 giorni</option><option value="30">ultimi 30 giorni</option><option value="365">tutto</option></select>
      <label class="checkbox-row"><input type="checkbox" id="aircraft-military"> Solo militari nella tabella dei passaggi</label>
      <span class="sentinel-actions"><a class="btn btn-sm" id="aircraft-csv" href="#">⬇ CSV</a><button type="button" class="btn btn-sm btn-danger" id="aircraft-clear">Svuota</button></span>
    </div>
    <div class="grid grid-4" id="aircraft-stats" style="margin:12px 0;"></div>
    <h3>Chi torna più spesso</h3>
    <div id="aircraft-regulars"></div>
    <h3>Passaggi</h3>
    <div id="aircraft-rows" class="scroll-box"></div>
    <div class="hint" id="aircraft-more"></div>
  </div>
</div>

<div class="panel" id="calore">
  <h2>Punti di calore</h2>
  <p class="hint">Dove i satelliti hanno visto qualcosa di molto più caldo dei dintorni: incendi, esplosioni, torce, altiforni. Dai sensori VIIRS (NASA FIRMS), quattro o più passaggi al giorno, di notte come di giorno, ma non sotto le nuvole. Ogni punto è il centro di un pixel di circa 375 metri: la posizione è indicativa.</p>
  <form id="hotspots-form" class="sentinel-form">
    <div class="field"><label for="hf-margin">Allarga l'area di</label><?php $margins('hf-margin', [0, 5, 10, 25, 50], 5); ?></div>
    <div class="field"><label for="hf-period">Periodo</label>
      <select id="hf-period" name="period"><option value="1">ultime 24 ore</option><option value="7" selected>ultimi 7 giorni</option><option value="dates"<?= $hasKey ? '' : ' disabled' ?>>date a scelta<?= $hasKey ? '' : ' (serve la chiave)' ?></option></select>
      <?php if (!$hasKey): ?><div class="hint">Per il passato serve una chiave gratuita della NASA, in <a href="settings.php#firms">Impostazioni</a>.</div><?php endif; ?></div>
    <div class="field" id="hf-dates" style="display:none;"><label for="hf-from">Dal – al</label>
      <div class="date-pair"><input type="date" id="hf-from" min="2012-01-20" max="<?= gmdate('Y-m-d') ?>"><input type="date" id="hf-to" aria-label="Al" min="2012-01-20" max="<?= gmdate('Y-m-d') ?>"></div></div>
    <div class="field" style="align-self:end;"><button type="submit" class="btn btn-primary"<?= $areas ? '' : ' disabled' ?>>Leggi</button></div>
    <div class="field"><label>Sorveglianza <span class="info-tip" tabindex="0" data-tip="Ogni sei ore legge i punti nell'area, allargata come indicato, e crea un alert quando ne compare uno a più di 1,5 km da quelli degli ultimi 30 giorni. Le sorgenti che bruciano sempre, come una raffineria, dopo la prima lettura non avvisano più.">?</span></label>
      <label class="checkbox-row"><input type="checkbox" id="hotspots-watch"<?= $areas ? '' : ' disabled' ?>> Avvisa se ne compaiono</label>
      <div class="hint" id="hotspots-watch-info"></div></div>
  </form>
  <div class="hint" id="hotspots-status" role="status"></div>
  <div id="hotspots-view" style="display:none;">
    <div class="sentinel-toolbar">
      <label class="hint" for="hotspots-days">Mostra</label><select id="hotspots-days"><option value="7">ultimi 7 giorni</option><option value="30">ultimi 30 giorni</option><option value="0" selected>tutti quelli letti</option></select>
      <span class="hint" id="hotspots-count"></span>
      <span class="sentinel-actions">
        <details class="menu"><summary class="btn btn-sm">⬇ Scarica</summary><div class="menu-items"><a data-hotspots="csv">CSV — tabella</a><a data-hotspots="kml">KML — Google Earth</a><a data-hotspots="geojson">GeoJSON — GIS</a></div></details>
        <button type="button" class="btn btn-sm btn-danger" id="hotspots-clear">Svuota</button></span>
    </div>
    <div id="hotspots-places" class="scroll-box"></div>
    <div class="hint" id="hotspots-more"></div>
  </div>
</div>

<div class="panel" id="navi">
  <h2>Navi dal radar</h2>
  <p class="hint">Cerca le navi nell'ultimo passaggio di Sentinel-1: il radar le vede di notte, sotto le nuvole e con l'AIS spento. Trova quelle da circa 30 metri in su; barche piccole e scafi in legno o vetroresina sfuggono. Confronta anche i passaggi prima, per riconoscere boe, piattaforme e navi ferme. Per sapere quali trasmettono, confronta posizione e ora con un servizio AIS.</p>
  <form id="ships-form" class="sentinel-form">
    <div class="field"><label for="sh-margin">Allarga l'area di <span class="info-tip" tabindex="0" data-tip="Serve mare attorno alle navi per capire che cosa è normale. L'area può arrivare a <?= ShipScan::MAX_SIDE_M / 1000 ?> km per lato.">?</span></label><?php $margins('sh-margin', [0, 2, 5, 10], 2); ?></div>
    <div class="field" style="align-self:end;"><button type="submit" class="btn btn-primary"<?= $areas ? '' : ' disabled' ?>>Cerca i passaggi</button></div>
  </form>
  <div id="ships-plan"></div>
  <div class="hint" id="ships-status" role="status"></div>
  <div id="ships-view" style="display:none;">
    <div class="sentinel-toolbar">
      <label class="hint" for="ships-select">Passaggio</label><select id="ships-select"></select>
      <span class="sentinel-actions">
        <a class="btn btn-sm" id="ships-ais" target="_blank" rel="noopener noreferrer" title="Apre Global Fishing Watch sulla stessa zona e sugli stessi giorni: a quel sito arriva la posizione che stai guardando">Confronta con l'AIS ↗</a>
        <details class="menu"><summary class="btn btn-sm">⬇ Scarica</summary><div class="menu-items"><a data-ships="csv">CSV — tabella</a><a data-ships="kml">KML — Google Earth</a><a data-ships="geojson">GeoJSON — GIS</a></div></details>
        <button type="button" class="btn btn-sm btn-danger" id="ships-delete">Elimina</button></span>
    </div>
    <div class="grid grid-4" id="ships-stats" style="margin:12px 0;"></div>
    <div id="ships-list" class="scroll-box"></div>
    <p class="hint" id="ships-note"></p>
  </div>
</div>

<div class="panel" id="cronologia">
  <h2>Cronologia</h2>
  <p class="hint">Tutto ciò che le fonti dello studio hanno visto, per data di ciò che è successo a terra e non di quando è stato scaricato. Due fonti indipendenti negli stessi giorni valgono più di una.</p>
  <div class="sentinel-toolbar" style="margin-top:0;">
    <?php foreach (StudyTimeline::KINDS as $key => [$name, $icon]): ?>
      <label class="checkbox-row"><input type="checkbox" name="kinds" value="<?= $key ?>" checked> <?= $icon . ' ' . e($name) ?></label>
    <?php endforeach; ?>
    <label class="hint" for="timeline-days">Periodo</label><select id="timeline-days"><option value="30">ultimi 30 giorni</option><option value="365">ultimo anno</option><option value="0" selected>tutto</option></select>
    <span class="sentinel-actions"><a class="btn btn-sm" id="timeline-csv" href="#">⬇ CSV</a></span>
  </div>
  <div id="timeline-chart" class="series-plot"></div>
  <div class="hint" id="timeline-status" role="status"></div>
  <div id="timeline-list" class="scroll-box"></div>
</div>

<link rel="stylesheet" href="assets/leaflet/leaflet.css">
<script nonce="<?= Security::nonce() ?>">
window.SOURCES = <?= js_json([
    'studyId' => $studyId,
    'areas' => array_map(fn($a) => StudyArea::bbox($a['ring']), $areas),
    'certainty' => SatellitePasses::CERTAINTY,
    'confidence' => Hotspots::CONFIDENCE,
    'kinds' => StudyTimeline::KINDS,
    'scans' => array_map(fn($s) => ['id' => $s['id'], 'pass_at' => $s['pass_at'], 'summary' => ShipScan::summary($s), 'area_name' => $s['area_name']], $scans),
]) ?>;
</script>
<?php foreach (['assets/leaflet/leaflet.js', 'assets/js/page.js', 'assets/js/series-chart.js', 'assets/js/timeline-chart.js', 'assets/js/sources.js'] as $src): ?>
<script nonce="<?= Security::nonce() ?>" src="<?= $src ?>?v=<?= @filemtime(__DIR__ . '/' . $src) ?: time() ?>"></script>
<?php endforeach; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
