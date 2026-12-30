/**
 * Confronto per oggetti (ObjectChange.php): velivoli, navi e veicoli comparsi,
 * spariti e rimasti, in elenco e disegnati sulle viste del confronto.
 *
 * @param {object} deps.stage riquadro del confronto (comparison-stage.js)
 * @return {{show: function, draw: function}} show(oggetti del confronto o null); draw(ctx, canvas)
 */
function setupComparisonObjects({ stage }) {
  const $ = (sel) => document.querySelector(sel);
  const { esc, comma } = OrbitalText;
  const { STATUS } = ComparisonSummary;
  const statusOf = (o) => STATUS[o.status] || STATUS.unchanged;
  const list = $('#object-list'), toggle = $('#show-objects');
  let objects = null;
  toggle.addEventListener('change', () => stage.redraw());

  const outline = (o) => (o.polygon && o.polygon.length ? o.polygon : null);

  /** Riquadro da inquadrare, in pixel dell'immagine; senza contorno (oggetti rimasti) un intorno del centro. */
  function box(o, w, h) {
    const points = outline(o) || [o.center];
    const pad = outline(o) ? 12 : 60;
    const xs = points.map((p) => p[0] * w), ys = points.map((p) => p[1] * h);
    const x = Math.min(...xs) - pad, y = Math.min(...ys) - pad;
    return { x, y, w: Math.max(...xs) + pad - x, h: Math.max(...ys) + pad - y };
  }

  function focus(index, view) {
    stage.focus((w, h) => box(objects.objects[index], w, h), {
      view,
      done: () => document.querySelectorAll('.object-item').forEach((el) => el.classList.toggle('selected', Number(el.dataset.objectIndex) === index)),
    });
  }

  /** Il tipo identificato, o quelli compatibili con le misure. */
  function typeHtml(o) {
    if (o.type) return ` <strong>${esc(o.type)}</strong>`;
    if (!o.compatible) return '';
    const names = o.compatible.map((c) => `${esc(c.name)} ${Math.round(c.compatibility * 100)}%`).join(', ');
    return ` <span style="color:var(--text-muted);">(${names ? 'compatibili per misure: ' + names : 'tipo non determinabile dalle misure'})</span>`;
  }

  function row(o, i) {
    const { color, sign, label } = statusOf(o);
    const size = o.size_m ? ` ${comma(o.size_m[0])}×${comma(o.size_m[1])} m` : '';
    const div = document.createElement('div');
    div.className = 'region-item object-item';
    div.dataset.objectIndex = i;
    div.innerHTML = `
      <span><span style="color:${color}; font-weight:bold;">${sign} ${label}</span> — ${esc(o.label)}${esc(size)}${typeHtml(o)}${o.verified ? ' <span class="badge badge-green" title="Confermato nelle tue verifiche">✓</span>' : ''}</span>
      <span style="display:flex; gap:4px; flex-wrap:wrap;">
        <button type="button" class="btn btn-sm" data-object-view="original-a" title="Mostra nella ripresa A (prima)">📷 A</button>
        <button type="button" class="btn btn-sm" data-object-view="original-b" title="Mostra nella ripresa B (dopo), allineata su A">📷 B</button>
      </span>`;
    div.addEventListener('click', (e) => {
      const button = e.target.closest('button');
      focus(i, button ? button.dataset.objectView : null);
    });
    return div;
  }

  function show(found) {
    objects = found && found.available ? found : null;
    list.innerHTML = '';
    $('#object-change-section').style.display = found ? '' : 'none';
    if (!found) return;
    $('#object-change-hint').textContent = ComparisonSummary.objectsHint(found);
    if (!objects) return;
    if ((objects.objects || []).length) list.append(...objects.objects.map(row));
    else list.innerHTML = '<div class="hint">Nessun velivolo, nave o veicolo rilevato nell\'area comune.</div>';
  }

  // Nel sistema di A, lo stesso delle viste del confronto (B è allineata su A).
  function draw(ctx, canvas) {
    if (!objects || !objects.objects || !toggle.checked) return;
    const at = (p) => [p[0] * canvas.width, p[1] * canvas.height];
    ctx.save();
    ctx.lineWidth = 2;
    ctx.font = 'bold 12px "Share Tech Mono", monospace';
    objects.objects.forEach((o) => {
      const { color, sign } = statusOf(o);
      const points = outline(o), [cx, cy] = at(o.center);
      ctx.strokeStyle = ctx.fillStyle = ctx.shadowColor = color;
      ctx.shadowBlur = o.status === 'unchanged' ? 0 : 6;
      ctx.setLineDash(o.status === 'disappeared' ? [5, 4] : []);
      ctx.beginPath();
      if (points) {
        points.forEach((p, i) => (i ? ctx.lineTo(...at(p)) : ctx.moveTo(...at(p))));
        ctx.closePath();
      } else {
        ctx.arc(cx, cy, 5, 0, 2 * Math.PI); // rimasti: solo il centro
      }
      ctx.stroke();
      ctx.setLineDash([]);
      ctx.shadowBlur = 0;
      const top = points ? Math.min(...points.map((p) => at(p)[1])) : cy;
      ctx.fillText(sign + o.n, cx - 6, top - 4);
    });
    ctx.restore();
  }

  return { show, draw };
}
