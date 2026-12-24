// Pagina del visore A/B (viewer.php): scelta delle due riprese, allineamento
// dalle coordinate, correzione a mano.
(function () {
  const CFG = window.ORBITALEYE_VIEWER;
  const $ = (id) => document.getElementById(id);
  const byId = new Map(CFG.captures.map((c) => [c.id, c]));
  const viewer = createABViewer($('viewer-stage'));
  let a = null, b = null, shift = [0, 0];

  const bar = OrbitalGeo.bar($('viewer-geo-bar'), {
    affine: () => (a ? a.affine : null),
    surfaces: viewer.surfaces,
    focus: (fx, fy) => viewer.focus(fx, fy),
  });

  function load() {
    a = byId.get(parseInt($('viewer-a').value, 10));
    b = byId.get(parseInt($('viewer-b').value, 10));
    const cmp = CFG.comparison && CFG.comparison.a === a.id && CFG.comparison.b === b.id ? CFG.comparison : null;
    const notes = [];
    let warn = false, matrix = null;
    if (cmp) {
      notes.push('Allineamento del confronto: B è già riportata sulla griglia di A.');
    } else if (a.id === b.id) {
      notes.push('Stessa ripresa da entrambe le parti.');
    } else if (a.affine && b.affine) {
      matrix = OrbitalGeo.onto(a.affine, b.affine);
      const covered = OrbitalGeo.overlap(a.affine, b.affine);
      if (covered === 0) {
        notes.push('⚠ Le due riprese non hanno area in comune.');
        warn = true;
      } else {
        notes.push('Allineate dalle coordinate' + (covered < 0.995 ? `: B copre il ${Math.round(covered * 100)}% di A.` : '.'));
        if (a.mpp && b.mpp && Math.max(a.mpp, b.mpp) / Math.min(a.mpp, b.mpp) > 1.5) {
          const m = (v) => v.toFixed(v < 1 ? 2 : 1).replace('.', ',');
          notes.push(`Dettaglio diverso: ${m(a.mpp)} m/pixel la A, ${m(b.mpp)} m/pixel la B.`);
        }
      }
    } else {
      notes.push(`⚠ ${!a.affine && !b.affine ? 'Le due riprese non hanno' : (a.affine ? 'La B' : 'La A') + ' non ha'} coordinate: sono sovrapposte bordo su bordo, senza garanzia che i punti corrispondano.`);
      warn = true;
    }
    if (a.id !== b.id && a.acquisition && a.acquisition === b.acquisition) {
      notes.push('⚠ Sono la stessa acquisizione: le differenze vengono da ritaglio o elaborazione.');
      warn = true;
    }
    if (a.geometry && b.geometry && a.geometry !== b.geometry) {
      notes.push(`⚠ Radar da orbite diverse (${a.geometry} / ${b.geometry}): gran parte delle differenze è dovuta alla direzione di vista.`);
      warn = true;
    }
    const box = $('viewer-align');
    box.textContent = notes.join(' ');
    box.className = 'alert ' + (warn ? 'alert-warning' : 'alert-info');
    $('viewer-credit').textContent = [...new Set([a.credit, b.credit].filter(Boolean))].join(' · ');

    viewer.load({
      a: { url: cmp ? cmp.urlA : a.url, label: a.label },
      b: { url: cmp ? cmp.urlB : b.url, label: b.label },
      ratio: a.ratio,
      matrix,
    });
    shift = [0, 0];
    showShift();
    bar.refresh();
    history.replaceState(null, '', cmp ? `viewer.php?cmp=${cmp.id}` : `viewer.php?a=${a.id}&b=${b.id}`);
  }

  // Una georeferenza può sbagliare di qualche metro, e di quantità diverse nelle
  // due date: qui si corregge a occhio, su un particolare fermo. Vale per questa
  // vista, non cambia le riprese.
  function showShift() {
    const [x, y] = shift;
    $('viewer-nudge-status').textContent = !x && !y ? ''
      : a.mpp ? `B spostata di ${OrbitalGeo.meters(Math.hypot(x, y) * a.mpp)} (${Math.abs(x)} pixel ${x < 0 ? 'a sinistra' : 'a destra'}, ${Math.abs(y)} ${y < 0 ? 'in alto' : 'in basso'}).`
        : `B spostata di ${x}, ${y} pixel.`;
  }
  function nudge(dx, dy) {
    shift = [shift[0] + dx, shift[1] + dy];
    const h = a.width / a.ratio;
    viewer.nudge(dx / a.width, dy / h);
    showShift();
  }
  const DIR = { left: [-1, 0], right: [1, 0], up: [0, -1], down: [0, 1] };
  document.querySelectorAll('[data-nudge]').forEach((btn) => btn.addEventListener('click', (e) => {
    const k = e.shiftKey ? 10 : 1;
    nudge(DIR[btn.dataset.nudge][0] * k, DIR[btn.dataset.nudge][1] * k);
  }));
  $('viewer-nudge-reset').addEventListener('click', () => { viewer.nudge(); shift = [0, 0]; showShift(); });

  ['viewer-a', 'viewer-b'].forEach((id) => $(id).addEventListener('change', load));
  $('viewer-swap').addEventListener('click', () => {
    [$('viewer-a').value, $('viewer-b').value] = [$('viewer-b').value, $('viewer-a').value];
    load();
  });
  load();
})();
