// Esegue un evalscript di Sentinel Hub come farebbe il servizio, per provarlo
// senza rete: node evalscript.js richiesta.json dati.bin risultato.bin
// La richiesta elenca i tasselli (data e bande) e le dimensioni; i dati sono le
// bande in fila, float32. Vedi _evalscript.py.
const fs = require('fs');
const vm = require('vm');
const [reqFile, dataFile, outFile] = process.argv.slice(2);
const req = JSON.parse(fs.readFileSync(reqFile, 'utf8'));
const raw = fs.readFileSync(dataFile);
const data = new Float32Array(raw.buffer, raw.byteOffset, raw.length / 4);
const n = req.width * req.height;

const ctx = vm.createContext({});
// Il servizio ha funzioni sue già dichiarate: uno script che ne ripete il nome
// viene rifiutato con "Identifier 'index' has already been declared".
vm.runInContext('const index = (a, b) => (a + b === 0 ? 0 : (a - b) / (a + b));', ctx);
vm.runInContext(req.script, ctx);
const setup = vm.runInContext('setup()', ctx);
const input = Array.isArray(setup.input) && typeof setup.input[0] === 'object' ? setup.input[0].bands : (setup.input.bands || setup.input);
const outputs = (Array.isArray(setup.output) ? setup.output : [setup.output]).map((o) => ({ id: o.id || 'default', bands: o.bands || 1, type: o.sampleType || 'AUTO' }));
// Come il servizio: un'uscita intera non conserva decimali né valori negativi.
const LIMIT = { UINT8: 255, UINT16: 65535 };
const store = (v, type) => (LIMIT[type] ? Math.min(LIMIT[type], Math.max(0, Math.round(v))) : v);
const mosaicking = setup.mosaicking || 'SIMPLE';

let tiles = req.tiles.map((t, k) => ({ date: t.date, _k: k }));
if (mosaicking === 'TILE' && vm.runInContext('typeof preProcessScenes', ctx) === 'function') {
  ctx.__c = { scenes: { tiles } };
  tiles = vm.runInContext('preProcessScenes(__c)', ctx).scenes.tiles;
}
const at = (t, band, i) => {
  const b = req.bands.indexOf(band);
  if (b < 0) throw new Error('Banda chiesta ma non fornita: ' + band);
  return data[(t._k * req.bands.length + b) * n + i];
};
const sample = (t, i) => { const s = {}; for (const b of input) s[b] = at(t, b, i); return s; };
const evaluate = vm.runInContext('evaluatePixel', ctx);
const total = outputs.reduce((a, o) => a + o.bands, 0);
const out = new Float32Array(total * n);
for (let i = 0; i < n; i++) {
  let r;
  if (mosaicking === 'TILE') {
    r = evaluate(tiles.map((t) => sample(t, i)), tiles);
  } else {
    // SIMPLE: il primo tassello con dati, dal più recente.
    const t = tiles.find((x) => at(x, 'dataMask', i)) || tiles[0];
    r = t ? evaluate(sample(t, i)) : new Array(total).fill(0);
  }
  let k = 0;
  for (const o of outputs) {
    const v = Array.isArray(r) ? r : r[o.id];
    if (!v || v.length !== o.bands) throw new Error(`Uscita ${o.id}: attese ${o.bands} bande`);
    for (let b = 0; b < o.bands; b++) out[(k++) * n + i] = store(v[b], o.type);
  }
}
fs.writeFileSync(outFile, Buffer.from(out.buffer));
process.stdout.write(JSON.stringify({ outputs, mosaicking, sampleType: (Array.isArray(setup.output) ? setup.output[0] : setup.output).sampleType || 'AUTO', used: tiles.length }));
