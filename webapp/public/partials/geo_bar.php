<?php /** Barra delle coordinate (vedi assets/js/geo-bar.js). @var string $geoBarId */ ?>
<div class="geo-bar" id="<?= e($geoBarId) ?>">
  <button type="button" class="geo-readout mono" data-geo="readout" title="Coordinata sotto il cursore. Con C la copi, con il tasto destro metti un segnaposto e la copi.">—</button>
  <select data-geo="format" aria-label="Formato delle coordinate">
    <option value="dd">Gradi decimali</option>
    <option value="dms">Gradi, primi, secondi</option>
    <option value="utm">UTM</option>
    <option value="mgrs">MGRS</option>
  </select>
  <form data-geo="form">
    <input type="text" data-geo="input" placeholder="Vai a coordinata: gradi, UTM, MGRS o link di una mappa" aria-label="Vai a coordinata" autocomplete="off" spellcheck="false">
    <button type="submit" class="btn btn-sm">Vai</button>
    <button type="button" class="btn btn-sm" data-geo="clear" style="display:none;" title="Togli il segnaposto">✕</button>
  </form>
  <span class="hint" data-geo="status" role="status"></span>
</div>
