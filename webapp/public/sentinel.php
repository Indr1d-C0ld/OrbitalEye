<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

/** Sorveglianza Sentinel di uno studio: serie temporali e danni dal radar. */
$studyId = (int) ($_GET['id'] ?? 0);
$study = $studyId ? Study::find($studyId) : null;
if (!$study) {
    http_response_code(404);
    exit('Studio non trovato');
}

$areas = StudyArea::choices($study);
$quota = CopernicusQuota::usage();
$maps = DamageMap::forStudy($studyId);
$km2 = fn(float $v) => number_format($v, $v < 10 ? 2 : 0, ',', '.') . ' km²';

$pageTitle = $study['title'] . ' — Sentinel nel tempo';
$activeNav = 'dashboard';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<div class="panel">
  <div style="display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap;">
    <a class="btn btn-sm" href="study.php?id=<?= $studyId ?>">← Torna allo studio</a>
    <span class="hint" title="Conta solo le richieste di OrbitalEye. Il piano gratuito si azzera a inizio mese."><?= $quota ? e(CopernicusQuota::text($quota)) : 'Quota Copernicus non disponibile: il servizio di analisi non risponde.' ?></span>
  </div>
</div>

<?php if (!$areas): ?>
  <div class="alert alert-warning">Questo studio non ha un'area, né zone, né riprese georiferite: indica l'area dello studio o scarica una ripresa per usare questa pagina.</div>
<?php endif; ?>

<div class="panel">
  <h2>Serie temporali</h2>
  <p class="hint">A ogni passaggio dei Sentinel, il valore medio dell'area: vegetazione, bruciato, umidità e acqua dall'ottico, eco di edifici e vegetazione dal radar. Li calcola Copernicus, senza scaricare immagini: tre anni di storia costano quanto poche riprese, e molto meno se l'area è piccola. Una serie rende al meglio su un'area omogenea (un bosco, un invaso, un deposito, un campo): su una città intera i cambiamenti si annullano nella media.</p>

  <form id="series-form" class="sentinel-form">
    <div class="field"><label for="sf-area">Area</label>
      <select id="sf-area" name="area"><?php foreach ($areas as $key => $a): ?><option value="<?= e($key) ?>"><?= e($a['name'] . ' (' . $km2($a['km2']) . ')') ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="sf-name">Nome</label><input type="text" id="sf-name" name="name" maxlength="<?= AreaSeries::MAX_NAME ?>" placeholder="come l'area"></div>
    <div class="field"><label for="sf-years">Storia</label>
      <select id="sf-years" name="years"><?php foreach (range(1, AreaSeries::MAX_YEARS) as $y): ?><option value="<?= $y ?>"<?= $y === 3 ? ' selected' : '' ?>><?= $y === 1 ? 'un anno' : "$y anni" ?></option><?php endforeach; ?></select></div>
    <div class="field"><label>Sensori</label>
      <div class="tag-row">
        <?php foreach (AreaSeries::SENSORS as $key => $name): ?>
          <label class="checkbox-row"><input type="checkbox" name="sensors" value="<?= $key ?>"<?= $key === 's2' ? ' checked' : '' ?>> <?= e($name) ?></label>
        <?php endforeach; ?>
      </div></div>
    <div class="field"><label>Sorveglianza <span class="info-tip" tabindex="0" data-tip="La serie si aggiorna da sola ogni due giorni e crea un alert quando un valore esce da ciò che ci si aspettava, confermato dal passaggio dopo. L'atteso viene dagli ultimi passaggi, dalla loro tendenza e dalla stessa stagione degli anni prima: con almeno due anni di storia i falsi allarmi stagionali calano molto.">?</span></label>
      <label class="checkbox-row"><input type="checkbox" name="watch"> Aggiorna da sola e avvisa</label></div>
    <div class="field" style="align-self:end;">
      <button type="submit" class="btn btn-primary"<?= $areas ? '' : ' disabled' ?>>Crea la serie</button>
      <div class="hint" id="series-cost" role="status"></div>
    </div>
  </form>
  <div class="hint" id="series-status" role="status"></div>

  <div id="series-view" style="display:none;">
    <div class="sentinel-toolbar">
      <label class="hint" for="series-select">Serie</label><select id="series-select"></select>
      <label class="hint" for="series-range">Periodo</label>
      <select id="series-range"><option value="0">tutto</option><option value="730">ultimi 2 anni</option><option value="365">ultimo anno</option><option value="90">ultimi 90 giorni</option></select>
      <span id="series-orbit-box"><label class="hint" for="series-orbit">Orbita radar</label> <select id="series-orbit"></select></span>
      <span class="sentinel-actions">
        <button type="button" class="btn btn-sm" id="series-refresh" title="Leggi i passaggi nuovi">↻ Aggiorna</button>
        <a class="btn btn-sm" id="series-csv" href="#">⬇ CSV</a>
        <button type="button" class="btn btn-sm btn-danger" id="series-delete">Elimina</button>
      </span>
    </div>
    <div class="sentinel-toolbar">
      <label class="checkbox-row"><input type="checkbox" id="series-watch"> Sorvegliata</label>
      <label class="hint" for="series-sensitivity">Sensibilità</label>
      <select id="series-sensitivity"><option value="low">bassa: solo cambiamenti grandi</option><option value="normal">normale</option><option value="high">alta: più segnalazioni, più falsi allarmi</option></select>
      <span class="hint" id="series-info"></span>
    </div>
    <div class="hint series-legend"><span class="item"><span class="key key-line"></span>valore</span><span class="item"><span class="key key-band"></span>atteso</span><span class="item"><span class="key key-anomaly">▲▼</span>fuori dall'atteso, confermato</span></div>
    <div id="series-charts" class="series-charts"></div>
    <h3>Valori fuori dall'atteso</h3>
    <div id="series-events"></div>
    <details><summary class="hint">Tutti i valori in tabella</summary><div id="series-table" class="table-responsive" style="max-height:320px; overflow:auto;"></div></details>
  </div>
</div>

<div class="panel">
  <h2>Danni agli edifici dal radar</h2>
  <p class="hint">Dopo un terremoto, un'esplosione, un bombardamento: confronta l'eco radar degli edifici dopo la data dell'evento con quella di tutto l'anno prima, e segna dove è cambiata più di quanto oscillasse di suo. Lo stesso calcolo, ripetuto sugli ultimi passaggi prima dell'evento, fa da controllo e sceglie la soglia adatta al posto. Il radar vede di notte e sotto le nuvole. Servono almeno due passaggi dopo l'evento sulla stessa orbita: di norma due o tre settimane. Misura un cambiamento, non la causa: anche demolizioni e cantieri lasciano questo segno.</p>

  <form id="damage-form" class="sentinel-form">
    <div class="field"><label for="df-area">Area</label>
      <select id="df-area" name="area"><?php foreach ($areas as $key => $a): ?><option value="<?= e($key) ?>"><?= e($a['name'] . ' (' . $km2($a['km2']) . ')') ?></option><?php endforeach; ?></select></div>
    <div class="field"><label for="df-margin">Allarga di <span class="info-tip" tabindex="0" data-tip="Un'area con un lato sotto i <?= DamageMap::MIN_SIDE_M ?> m viene comunque allargata fino a lì: su poche decine di pixel radar il metodo non funziona.">?</span></label>
      <select id="df-margin" name="margin_m"><option value="0">niente</option><option value="500">500 m per lato</option><option value="1000">1 km per lato</option><option value="2000">2 km per lato</option><option value="5000">5 km per lato</option></select></div>
    <div class="field"><label for="df-event">Data dell'evento</label><input type="date" id="df-event" name="event" max="<?= gmdate('Y-m-d') ?>" required></div>
    <div class="field"><label for="df-post">Guarda i <span class="info-tip" tabindex="0" data-tip="Più mesi dopo l'evento danno una stima più stabile, ma includono anche demolizioni, sgomberi e ricostruzione.">?</span></label>
      <select id="df-post" name="post_months"><option value="1">30 giorni dopo</option><option value="2" selected>2 mesi dopo</option><option value="3">3 mesi dopo</option><option value="6">6 mesi dopo</option></select></div>
    <div class="field"><label for="df-title">Titolo</label><input type="text" id="df-title" name="title" maxlength="120" placeholder="facoltativo"></div>
    <div class="field"><label>Dove <span class="info-tip" tabindex="0" data-tip="Fuori dagli abitati il metodo segnala campi arati e corsi d'acqua. Le zone costruite vengono dalla mappa ESA WorldCover 2021, letta dal suo archivio pubblico su Amazon: al servizio arriva la richiesta del foglio che contiene l'area.">?</span></label>
      <label class="checkbox-row"><input type="checkbox" name="built_mask" checked> Solo nelle zone costruite</label></div>
    <div class="field" style="align-self:end;"><button type="submit" class="btn btn-primary"<?= $areas ? '' : ' disabled' ?>>Cerca i passaggi</button></div>
  </form>
  <div id="damage-plan" style="display:none;"></div>
  <div class="hint" id="damage-status" role="status"></div>

  <div id="damage-view" style="display:none;">
    <div class="sentinel-toolbar">
      <label class="hint" for="damage-select">Mappa</label><select id="damage-select"></select>
      <label class="hint" for="damage-threshold">Soglia</label>
      <select id="damage-threshold">
        <?php foreach (DamageMap::ACCURACY as $t => [$precision, $recall]): ?>
          <option value="<?= $t ?>">T &gt; <?= str_replace('.', ',', (string) $t) ?>: <?= ['2' => 'ampia', '3.3' => 'equilibrata', '4' => 'prudente', '5' => 'solo i segnali più forti'][(string) $t] ?></option>
        <?php endforeach; ?>
      </select>
      <label class="hint" for="damage-opacity">Opacità</label><input type="range" id="damage-opacity" min="10" max="100" value="75" style="width:110px;">
      <label class="checkbox-row"><input type="checkbox" id="damage-sat" checked> Satellite</label>
      <label class="checkbox-row" id="damage-control-box" title="Lo stesso calcolo sugli ultimi passaggi prima dell'evento: ciò che si vede qui cambiava già"><input type="checkbox" id="damage-control"> Mostra il controllo</label>
      <span class="sentinel-actions">
        <details class="menu"><summary class="btn btn-sm">⬇ GIS</summary><div class="menu-items">
          <a data-damage="kml">KML — zone oltre la soglia</a><a data-damage="geojson">GeoJSON — le stesse zone</a><a data-damage="tif">GeoTIFF — valori T</a></div></details>
        <button type="button" class="btn btn-sm btn-danger" id="damage-delete">Elimina</button>
      </span>
    </div>
    <div class="grid grid-4" id="damage-stats" style="margin:12px 0;"></div>
    <div id="damage-map"></div>
    <div class="hint series-legend" id="damage-legend"></div>
    <p class="hint" id="damage-note"></p>
    <h3>Zone più estese</h3>
    <div id="damage-spots"></div>
  </div>
</div>

<link rel="stylesheet" href="assets/leaflet/leaflet.css">
<script nonce="<?= Security::nonce() ?>">
window.SENTINEL = <?= js_json([
    'studyId' => $studyId,
    'metrics' => array_map(fn($m) => ['name' => $m['name'], 'what' => $m['what'], 'unit' => $m['unit'], 'min' => $m['min'], 'sensor' => $m['sensor']], SeriesAnomaly::METRICS),
    'accuracy' => DamageMap::ACCURACY,
    'maps' => array_map(fn($m) => ['id' => $m['id'], 'title' => $m['title']], $maps),
]) ?>;
</script>
<?php foreach (['assets/leaflet/leaflet.js', 'assets/js/page.js', 'assets/js/series-chart.js', 'assets/js/sentinel.js'] as $src): ?>
<script nonce="<?= Security::nonce() ?>" src="<?= $src ?>?v=<?= @filemtime(__DIR__ . '/' . $src) ?: time() ?>"></script>
<?php endforeach; ?>

<?php require __DIR__ . '/partials/footer.php'; ?>
