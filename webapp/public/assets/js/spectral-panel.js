/**
 * Pannello degli indici spettrali dello studio: NDVI, NDWI, falsi colori, fuochi.
 *
 * Disponibili solo per riprese Sentinel-2 scaricate con le bande in più (vedi
 * fetch_red_nir e fetch_swir lato servizio Python); i pulsanti sulla scheda
 * ripresa compaiono solo per le bande presenti.
 *
 * @param {function} deps.applyAspect fn(img, id ripresa): proporzioni reali (study.js)
 * @return {{open: function}} open(id ripresa, indice, etichetta)
 */
function setupSpectralPanel({ applyAspect }) {
  const $ = (sel) => document.querySelector(sel);
  const { esc } = OrbitalText;
  const panel = $('#spectral-panel');

  const TITLES = {
    ndvi: 'NDVI (vigore vegetazione)', ndwi: 'NDWI (corpi d\'acqua)', false_color_ir: 'Falso colore infrarosso',
    swir: 'Falso colore a onde corte', fire: 'Fuochi attivi', nbr: 'NBR (terreno bruciato)', ndmi: 'NDMI (umidità della vegetazione)',
  };
  const HINTS = {
    ndvi: 'Verde = vegetazione densa/in salute, giallo/bruno = vegetazione scarsa o assente (suolo nudo, superfici artificiali, acqua).',
    ndwi: 'Blu = acqua, bruno/grigio = terra/vegetazione: utile per individuare corpi d\'acqua o allagamenti a colpo d\'occhio, invece di dedurli per esclusione dalla sola mappa NDVI.',
    false_color_ir: 'La vegetazione viva appare in rosso acceso (riflette molto il vicino infrarosso): utile per distinguere vegetazione reale da superfici solo apparentemente verdi, o viceversa.',
    swir: 'Bande a onde corte e infrarosso: il fumo diventa quasi trasparente, i fuochi sono arancio e gialli, il terreno bruciato di recente è rosso-bruno, la vegetazione verde, l\'acqua nera.',
    fire: 'In ciano il contorno dei punti roventi al momento del passaggio, sul falso colore a onde corte. Lo stesso segnale viene da incendi, torce di gas, altiforni e lava; tetti metallici molto riflettenti possono dare falsi allarmi isolati. Il passaggio è a metà mattina: un fuoco notturno non si vede.',
    nbr: 'Verde = vegetazione sana, giallo e arancio = rada o secca, rosso-bruno = bruciata o suolo nudo; grigio-blu = acqua o ombra piena, dove l\'indice non vale. Un solo passaggio non distingue il bruciato dal terreno arato: per misurarlo confronta un prima e un dopo.',
    ndmi: 'Blu = vegetazione ricca d\'acqua, bianco = intermedia, bruno = secca o suolo nudo: irrigazione, siccità, stress delle piante.',
  };

  // Elenco dei fuochi trovati, con le coordinate da copiare.
  function renderFire(fire) {
    const box = $('#spectral-fire');
    box.style.display = fire ? '' : 'none';
    if (!fire) return;
    const area = (m2) => (m2 == null ? '—' : m2 >= 10000 ? (m2 / 10000).toFixed(1).replace('.', ',') + ' ha' : Math.round(m2) + ' m²');
    if (!fire.groups.length) {
      box.innerHTML = '<div class="hint">Nessun punto rovente in questa ripresa. Fuochi piccoli, coperti da nuvole o accesi in altre ore non si vedono.</div>';
      return;
    }
    const rows = fire.groups.map((g, i) => {
      const where = g.lat == null ? '' : g.lat.toFixed(5) + ', ' + g.lon.toFixed(5);
      return `<tr><td>${i + 1}</td><td>${esc(area(g.area_m2))}</td><td class="mono">${esc(where || '—')}</td>`
        + `<td>${where ? `<button type="button" class="btn btn-sm" data-copy="${esc(where)}">Copia</button>` : ''}</td></tr>`;
    });
    box.innerHTML = `<h3>${fire.total_groups === 1 ? 'Un gruppo di punti roventi' : fire.total_groups + ' gruppi di punti roventi'}, ${esc(area(fire.area_m2))} in tutto${fire.total_groups > fire.groups.length ? ` (qui i ${fire.groups.length} più estesi)` : ''}</h3>`
      + '<div class="table-responsive"><table><thead><tr><th>#</th><th>Superficie</th><th>Coordinate</th><th></th></tr></thead><tbody>'
      + rows.join('') + '</tbody></table></div>';
    box.querySelectorAll('[data-copy]').forEach((b) => b.addEventListener('click', async () => {
      try {
        await navigator.clipboard.writeText(b.dataset.copy);
        b.textContent = 'Copiate';
      } catch (e) {
        b.textContent = 'Non copiate';
      }
    }));
  }

  async function open(captureId, mode, label) {
    const capture = window.ORBITALEYE.captures.find((c) => c.id === captureId);
    // Solo il nodo di testo: textContent sull'intestazione cancellava anche
    // l'icona del pannello collassabile aggiunta da common.js.
    const spectralTitle = $('#spectral-title');
    const titleText = TITLES[mode] || 'Indice spettrale';
    if (spectralTitle.firstChild && spectralTitle.firstChild.nodeType === 3) spectralTitle.firstChild.nodeValue = titleText;
    else spectralTitle.insertBefore(document.createTextNode(titleText), spectralTitle.firstChild);
    $('#spectral-hint').textContent = HINTS[mode] || '';
    $('#spectral-result-title').textContent = (TITLES[mode] || 'Risultato') + ' — ' + (label || ('ripresa #' + captureId));
    ['#spectral-img-before', '#spectral-img-after'].forEach((sel) => applyAspect($(sel), captureId));
    $('#spectral-img-before').src = capture ? window.ORBITALEYE.mediaBase + encodeURIComponent(capture.relative_path) : '';
    $('#spectral-img-after').src = '';
    $('#spectral-save-label').value = '';
    $('#spectral-status').textContent = 'Calcolo in corso...';
    renderFire(null);
    panel.style.display = '';
    panel.scrollIntoView({ behavior: 'smooth', block: 'start' });

    panel.dataset.captureId = captureId;
    panel.dataset.mode = mode;
    panel.dataset.relativePath = '';
    // Stesso principio del pannello filtri: solo l'ultima richiesta conta.
    const reqToken = String(Date.now()) + Math.random();
    panel.dataset.reqToken = reqToken;

    try {
      const res = await fetch('api/spectral_view.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ capture_id: captureId, mode }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Errore');
      if (panel.dataset.reqToken !== reqToken) return; // superata da un'altra apertura
      $('#spectral-img-after').src = data.url + '&_=' + Date.now();
      panel.dataset.relativePath = data.relative_path;
      $('#spectral-save-btn').disabled = false;
      renderFire(data.fire);
      if (data.note) $('#spectral-hint').textContent = `${HINTS[mode] || ''} ⚠ ${data.note}`;
      $('#spectral-status').textContent = 'Fatto.';
    } catch (err) {
      if (panel.dataset.reqToken === reqToken) $('#spectral-status').textContent = 'Errore: ' + err.message;
    }
  }

  $('#spectral-close-btn').addEventListener('click', () => { panel.style.display = 'none'; });

  $('#spectral-save-btn').addEventListener('click', async (e) => {
    const relativePath = panel.dataset.relativePath;
    const captureId = parseInt(panel.dataset.captureId, 10);
    if (!relativePath || !captureId) return;
    const status = $('#spectral-status');
    e.target.disabled = true; // come sopra, nei filtri
    status.textContent = 'Salvataggio in corso...';
    try {
      const res = await fetch('api/save_enhanced_capture.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          source_capture_id: captureId,
          relative_path: relativePath,
          label: $('#spectral-save-label').value || (TITLES[panel.dataset.mode] || 'Indice spettrale'),
          steps: [{ filter: panel.dataset.mode, params: {} }],
        }),
      });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Errore');
      reloadWhenFree(status, 'Salvata come nuova ripresa.', 500);
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
      e.target.disabled = false;
    }
  });

  return { open };
}
