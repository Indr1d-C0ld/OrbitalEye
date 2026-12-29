/**
 * Regolazioni della copia di lavoro sui pixel (analyze.js): le stesse formule
 * dei filtri CSS e SVG dell'anteprima, nello stesso ordine, così il file salvato
 * è ciò che si vede. E lo sfondo trasparente di un'immagine sovrapposta.
 * Lavorano su un vettore RGBA (ImageData.data), senza DOM.
 *
 * In node (test): module.exports = ImageAdjust.
 */
const ImageAdjust = (() => {
  const clamp255 = (v) => (v < 0 ? 0 : (v > 255 ? 255 : v));

  /** Matrice 3×3 della nitidezza; amount 0-100 dallo slider, 0 = nessun effetto. */
  function sharpenKernel(amount) {
    const k = (amount / 100) * 2;
    return [0, -k, 0, -k, 1 + 4 * k, -k, 0, -k, 0];
  }

  /**
   * Luminosità, contrasto, saturazione, gamma, nitidezza, in quest'ordine.
   * @param {object} adjust { brightness, contrast, saturate: %, sharpen: 0-100, gamma }
   */
  function apply(data, w, h, adjust) {
    const b = adjust.brightness / 100;
    const c = adjust.contrast / 100;
    const s = adjust.saturate / 100;
    // Matrice di saturazione che conserva la luminanza, quella di saturate() nei browser.
    const sm = [
      0.213 + 0.787 * s, 0.715 - 0.715 * s, 0.072 - 0.072 * s,
      0.213 - 0.213 * s, 0.715 + 0.285 * s, 0.072 - 0.072 * s,
      0.213 - 0.213 * s, 0.715 - 0.715 * s, 0.072 + 0.928 * s,
    ];
    // Stessa formula di gamma_correction() in enhance.py.
    const gammaLut = new Float64Array(256);
    for (let v = 0; v < 256; v++) gammaLut[v] = adjust.gamma !== 1.0 ? Math.pow(v / 255, 1 / adjust.gamma) * 255 : v;
    const level = (v) => gammaLut[clamp255(Math.round(v))];

    for (let i = 0; i < data.length; i += 4) {
      // Limite a 0-255 dopo OGNI passo, come fa il browser fra un filtro CSS
      // e il successivo: con un solo limite finale, luminosità alta seguita
      // da contrasto basso dava un file salvato visibilmente più chiaro di
      // quello visto in anteprima (es. 200 -> 191 a schermo, 255 nel file).
      const r = clamp255((clamp255(data[i] * b) - 128) * c + 128);
      const g = clamp255((clamp255(data[i + 1] * b) - 128) * c + 128);
      const bl = clamp255((clamp255(data[i + 2] * b) - 128) * c + 128);
      data[i] = level(sm[0] * r + sm[1] * g + sm[2] * bl);
      data[i + 1] = level(sm[3] * r + sm[4] * g + sm[5] * bl);
      data[i + 2] = level(sm[6] * r + sm[7] * g + sm[8] * bl);
    }
    if (adjust.sharpen > 0) sharpen(data, w, h, sharpenKernel(adjust.sharpen));
  }

  function sharpen(data, w, h, kernel) {
    const src = new Uint8ClampedArray(data); // com'era prima
    for (let y = 0; y < h; y++) {
      for (let x = 0; x < w; x++) {
        for (let ch = 0; ch < 3; ch++) {
          let sum = 0, ki = 0;
          for (let ky = -1; ky <= 1; ky++) {
            for (let kx = -1; kx <= 1; kx++, ki++) {
              const sx = Math.min(w - 1, Math.max(0, x + kx));
              const sy = Math.min(h - 1, Math.max(0, y + ky));
              sum += src[(sy * w + sx) * 4 + ch] * kernel[ki];
            }
          }
          data[(y * w + x) * 4 + ch] = clamp255(sum);
        }
      }
    }
  }

  /**
   * Rende trasparenti i pixel vicini a un colore, con una sfumatura (fino a 1,4
   * volte la soglia) che evita il bordo a scaletta.
   * @param {string} hex '#rrggbb'
   * @param {number} tolerance 0-100, sulla distanza massima fra due colori
   */
  function chromaKey(data, hex, tolerance) {
    const [r0, g0, b0] = [1, 3, 5].map((i) => parseInt(hex.slice(i, i + 2), 16));
    const threshold = (tolerance / 100) * Math.sqrt(3 * 255 * 255);
    const featherEnd = threshold * 1.4;
    for (let i = 0; i < data.length; i += 4) {
      const dr = data[i] - r0, dg = data[i + 1] - g0, db = data[i + 2] - b0;
      const dist = Math.sqrt(dr * dr + dg * dg + db * db);
      if (dist <= threshold) {
        data[i + 3] = 0;
      } else if (dist < featherEnd) {
        data[i + 3] = Math.round(data[i + 3] * ((dist - threshold) / (featherEnd - threshold)));
      }
    }
  }

  return { sharpenKernel, apply, chromaKey };
})();

if (typeof module !== 'undefined') module.exports = ImageAdjust;
