/**
 * Filtri del servizio di analisi, letti dal modulo che li sceglie: "Migliora"
 * (study.js, campi eh-…) e "Filtri avanzati" (analyze.js, campi an-…). Un solo
 * elenco, nell'ordine in cui si applicano; i nomi sono quelli di contract.json.
 *
 * In node (test): module.exports = EnhanceSteps.
 */
const EnhanceSteps = (() => {
  const text = (v) => v, whole = (v) => parseInt(v, 10), decimal = (v) => parseFloat(v);

  // [filtro, spunta, { parametro: [campo, tipo] }]
  const FILTERS = [
    ['white_balance', 'wb', {}],
    ['denoise', 'denoise', { method: ['denoise-method', text], strength: ['denoise-strength', whole] }],
    ['clahe', 'clahe', { clip_limit: ['clahe-clip', decimal], tile_grid_size: ['clahe-grid', whole] }],
    ['histogram_equalization', 'hist-eq', {}],
    ['edge_detect', 'edge', { low: ['edge-low', whole], high: ['edge-high', whole] }],
    ['gamma', 'gamma-enabled', { gamma: ['gamma', decimal] }],
    ['sharpen', 'sharpen', { amount: ['sharpen-amount', decimal] }],
    ['desaturate', 'desaturate', { amount: ['desaturate-amount', decimal] }],
  ];

  // Cursori con il valore scritto accanto: [campo, etichetta, valore iniziale].
  const SLIDERS = [
    ['clahe-clip', 'val-clahe-clip', '2.0'],
    ['clahe-grid', 'val-clahe-grid', '8'],
    ['edge-low', 'val-edge-low', '50'],
    ['edge-high', 'val-edge-high', '150'],
    ['gamma', 'val-gamma', '1.0'],
    ['sharpen-amount', 'val-sharpen', '1.0'],
    ['desaturate-amount', 'val-desaturate', '1.0'],
  ];

  /**
   * Filtri spuntati. In analisi gamma e nitidezza non sono qui ma fra le
   * regolazioni in tempo reale, con gli stessi nomi: conta solo una spunta.
   * @param {function} field campo dal nome senza prefisso, null se il modulo non l'ha
   */
  function read(field) {
    return FILTERS.filter(([, box]) => field(box)?.type === 'checkbox' && field(box).checked)
      .map(([filter, , params]) => ({
        filter,
        params: Object.fromEntries(Object.entries(params).map(([name, [id, type]]) => [name, type(field(id).value)])),
      }));
  }

  /**
   * Valori accanto ai cursori, e il pulsante che li riporta com'erano: solo i
   * valori, le spunte e l'immagine restano.
   * @param {string[]} fields cursori del modulo
   */
  function bindSliders(field, fields, resetButton) {
    const sliders = SLIDERS.filter(([id]) => fields.includes(id));
    sliders.forEach(([id, out]) => {
      field(id).addEventListener('input', () => { field(out).textContent = field(id).value; });
    });
    resetButton.addEventListener('click', () => sliders.forEach(([id, out, initial]) => {
      field(id).value = initial;
      field(out).textContent = initial;
    }));
  }

  return { read, bindSliders };
})();

if (typeof module !== 'undefined') module.exports = EnhanceSteps;
