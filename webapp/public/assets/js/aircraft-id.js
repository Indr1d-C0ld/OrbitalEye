/**
 * Identificazione di un velivolo dalle sue misure (pagina di analisi). La
 * tabella dei tipi è sul server (AircraftCatalog); qui la scelta delle misure e
 * i tipi compatibili trovati.
 *
 * @param {object[]} deps.measurements le misure della ripresa (sempre lo stesso vettore)
 * @param {function} deps.mpp metri per pixel, o null
 * @param {function} deps.annotate fn(misure, tipo): annotazione intorno alle misure, col nome del tipo
 * @return {{ refresh: function }} da richiamare quando le misure cambiano
 */
function setupAircraftId({ measurements, mpp, annotate }) {
  const $ = (id) => document.getElementById('an-id-' + id);
  const { esc, metres, parseMetres } = OrbitalText;
  if (!$('span-sel')) return { refresh() {} };
  const status = $('status'), results = $('results');

  // Le tendine seguono la lista delle misurazioni. La scelta è un riferimento
  // alla misura (non la sua posizione: cancellandone una le altre scalano), e
  // il valore si rilegge dalla misura a ogni ricerca (un estremo trascinato
  // cambia la distanza). Un valore scritto a mano non viene mai sovrascritto;
  // le misure etichettate "apertura"/"rotore" e "lunghezza" vengono proposte da
  // sole finché non si sceglie altro.
  const span = { select: $('span-sel'), input: $('span'), label: /apert|rotor|span/i, measure: null, typed: false };
  const length = { select: $('length-sel'), input: $('length'), label: /lungh|length/i, measure: null, typed: false };
  const fields = [span, length];

  function refresh() {
    fields.forEach((f) => {
      if (f.measure && !measurements.includes(f.measure)) {
        f.measure = null;
        if (!f.typed) f.input.value = '';
      }
      if (!f.measure && !f.typed) f.measure = measurements.find((m) => f.label.test(m.label || '')) || null;
      f.select.innerHTML = '<option value="">— misura —</option>' + measurements.map((m, i) =>
        `<option value="${i}">#${i + 1} — ${esc(OrbitalMeasure.format(m.distanceM))}${m.label ? ' · ' + esc(m.label) : ''}</option>`).join('');
      f.select.value = f.measure ? String(measurements.indexOf(f.measure)) : '';
      if (f.measure) f.input.value = metres(f.measure.distanceM);
    });
  }
  fields.forEach((f) => {
    f.select.addEventListener('change', () => {
      f.measure = f.select.value === '' ? null : (measurements[+f.select.value] || null);
      f.typed = false;
      f.input.value = f.measure ? metres(f.measure.distanceM) : '';
    });
    f.input.addEventListener('input', () => {
      f.typed = true;
      f.measure = null;
      f.select.value = '';
    });
  });
  refresh();

  // Elicotteri: la forma delle ali non si applica.
  const filter = $('filter'), wing = $('wing');
  filter.addEventListener('change', () => { wing.disabled = filter.value === 'elicottero'; });

  function table(list) {
    if (!list.length) return '<div class="hint">Nessun tipo compatibile nella tabella.</div>';
    return '<div class="table-responsive pass-table"><table><thead><tr><th>Tipo</th><th>Categoria · ali</th><th>Dimensioni (m)</th><th>Compatibilità</th><th></th></tr></thead><tbody>'
      + list.map((c, i) => {
        const dims = c.category === 'elicottero'
          ? 'rotore ' + metres(c.rotor_m) + ' · lungh. ' + metres(c.length_m)
          : metres(c.span_m) + (c.span_min_m ? ' (' + metres(c.span_min_m) + ' a freccia)' : '') + ' × ' + metres(c.length_m);
        const pct = Math.round(c.compatibility * 100);
        return `<tr><td><a href="${esc(c.wiki_url)}" target="_blank" rel="noopener noreferrer" title="Scheda tecnica (Wikipedia, si apre in una nuova scheda)">${esc(((c.maker || '') + ' ' + c.name).trim())} ↗</a>${c.note ? ' <span class="hint">(' + esc(c.note) + ')</span>' : ''}</td>
          <td class="hint">${esc(c.category)}${c.wing && c.wing !== 'rotore' ? ' · ali ' + esc(c.wing) : ''}</td><td>${esc(dims)}</td>
          <td><span class="badge ${pct >= 70 ? 'badge-green' : pct >= 30 ? 'badge-amber' : 'badge-magenta'}">${pct}%</span></td>
          <td><button type="button" class="btn btn-sm id-annotate-btn" data-i="${i}" title="Crea un'annotazione con il nome del tipo intorno alle misure scelte">🏷 Annota</button></td></tr>`;
      }).join('') + '</tbody></table></div>';
  }

  $('btn').addEventListener('click', async () => {
    refresh(); // distanze correnti delle misure scelte
    const spanM = parseMetres(span.input.value), lengthM = parseMetres(length.input.value);
    if (!spanM && !lengthM) { status.textContent = 'Indica almeno una misura.'; return; }
    status.textContent = 'Cerco…';
    const q = new URLSearchParams({ filter: filter.value });
    if (filter.value !== 'elicottero' && wing.value) q.set('wing', wing.value);
    if (spanM) q.set('span', spanM);
    if (lengthM) q.set('length', lengthM);
    if (mpp()) q.set('mpp', mpp());
    try {
      const data = await apiRequest('api/aircraft_match.php?' + q);
      const candidates = data.candidates || [];
      status.textContent = candidates.length
        ? candidates.length + ' tipi compatibili su ' + data.types + ', dal più compatibile. Da confermare guardando forma e dettagli.'
        : 'Nessuno dei ' + data.types + ' tipi in tabella è compatibile con queste misure.';
      results.innerHTML = table(candidates);
      results.querySelectorAll('.id-annotate-btn').forEach((b) => b.addEventListener('click', () => annotateType(candidates[+b.dataset.i])));
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    }
  });

  async function annotateType(type) {
    const used = fields.map((f) => f.measure).filter((m) => m && measurements.includes(m));
    if (!used.length) { status.textContent = 'Per annotare scegli le misure dalle tendine (non solo i valori a mano).'; return; }
    try {
      status.textContent = 'Annotazione "' + await annotate(used, type) + '" creata.';
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    }
  }

  return { refresh };
}
