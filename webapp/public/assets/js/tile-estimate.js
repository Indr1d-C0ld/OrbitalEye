/**
 * Quanti tasselli e quanti pixel chiede un'area a un certo zoom, con i tetti di
 * tiles_client.py. Il servizio ricontrolla comunque: qui serve a sapere prima
 * che cosa si sta chiedendo.
 *
 * In node (test): module.exports = TileEstimate.
 */
const TileEstimate = (() => {
  const MAX_TILES = 600, MAX_SIDE = 8000, MAX_PIXELS = 25000000;

  const lonToX = (lon, z) => ((lon + 180) / 360) * 2 ** z;
  const latToY = (lat, z) => {
    const r = (Math.max(-85.05112878, Math.min(85.05112878, lat)) * Math.PI) / 180;
    return ((1 - Math.log(Math.tan(r) + 1 / Math.cos(r)) / Math.PI) / 2) * 2 ** z;
  };

  /**
   * @param {number[]} b [lon min, lat min, lon max, lat max]
   * @param {number} tilePx lato di un tassello: con quelli più grandi (WMS) la
   *   risoluzione è la stessa e la griglia più rada
   * @return {{tiles: number, w: number, h: number, fits: boolean, mpp: number}} pixel della ripresa e metri per pixel
   */
  function measure(b, z, tilePx = 256) {
    const g = Math.max(0, z - Math.log2(tilePx / 256));
    const tiles = (Math.floor(lonToX(b[2], g)) - Math.floor(lonToX(b[0], g)) + 1)
      * (Math.floor(latToY(b[1], g)) - Math.floor(latToY(b[3], g)) + 1);
    const lat = (((b[1] + b[3]) / 2) * Math.PI) / 180;
    const w = ((b[2] - b[0]) / 360) * 256 * 2 ** z;
    const h = (w * (b[3] - b[1])) / (b[2] - b[0]) / Math.cos(lat);
    const fits = tiles <= MAX_TILES && w * h <= MAX_PIXELS && Math.max(w, h) <= MAX_SIDE;
    return { tiles, w, h, fits, mpp: (40075016.686 * Math.cos(lat)) / (256 * 2 ** z) };
  }

  /** Lo zoom più alto che sta nei limiti, da `from` in giù. */
  function largest(b, from, tilePx) {
    let z = from;
    while (z > 1 && !measure(b, z, tilePx).fits) z--;
    return z;
  }

  return { MAX_TILES, MAX_SIDE, MAX_PIXELS, measure, largest };
})();

/** Fonte personale a tasselli: gli zoom della fonte scelta, le sue date e la stima di ciò che si scaricherà. */
function setupTileEstimate() {
  const form = document.getElementById('tiles-form');
  if (!form) return;
  const sourceEl = document.getElementById('tiles-source');
  const zoomEl = document.getElementById('tiles-zoom');
  const out = document.getElementById('tiles-estimate');
  const source = () => (sourceEl.selectedOptions[0] || { dataset: {} }).dataset;
  const maxZoom = () => parseInt(source().maxZoom, 10) || 19;
  const num = (v) => Math.round(v).toLocaleString('it-IT');

  // Un livello con immagini di date diverse: la data si chiede alla fonte.
  function showDates() {
    const { dates } = source();
    form.elements.capture_date.required = !!dates;
    document.getElementById('tiles-dates').textContent = dates ? `Questa fonte ha immagini di date diverse: indica quella che vuoi. Date dichiarate: ${dates}.` : '';
  }
  function fillZooms() {
    const keep = zoomEl.value;
    const max = maxZoom();
    zoomEl.innerHTML = '<option value="">Automatico</option>';
    for (let z = max; z >= 1; z--) zoomEl.add(new Option(String(z), String(z)));
    if (keep && parseInt(keep, 10) <= max) zoomEl.value = keep;
  }
  function update() {
    const b = ['min_lon', 'min_lat', 'max_lon', 'max_lat'].map((n) => parseFloat(String(form.elements[n].value).replace(',', '.')));
    if (b.some((v) => !Number.isFinite(v)) || b[0] >= b[2] || b[1] >= b[3]) {
      out.textContent = '';
      return;
    }
    const tilePx = parseInt(source().tilePx, 10) || 256;
    const z = parseInt(zoomEl.value, 10) || TileEstimate.largest(b, maxZoom(), tilePx);
    const m = TileEstimate.measure(b, z, tilePx);
    out.textContent = m.fits
      ? `Zoom ${z}: ${num(m.tiles)} ${m.tiles === 1 ? 'tassello' : 'tasselli'}, circa ${num(m.w)} × ${num(m.h)} px, ${m.mpp.toLocaleString('it-IT', { maximumFractionDigits: 2 })} m/pixel.`
      : `Zoom ${z}: troppo per una ripresa (${num(m.tiles)} tasselli). Per quest'area il massimo è ${TileEstimate.largest(b, z, tilePx)}.`;
  }

  fillZooms();
  showDates();
  sourceEl.addEventListener('change', () => { fillZooms(); showDates(); update(); });
  zoomEl.addEventListener('change', update);
  // La mappa scrive i campi senza generare eventi.
  setInterval(() => { if (form.offsetParent !== null) update(); }, 700);
  update();
}

if (typeof module !== 'undefined') module.exports = TileEstimate;
