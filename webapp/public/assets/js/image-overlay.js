/**
 * Immagine propria sovrapposta alla copia di lavoro (pagina di analisi): una
 * mappa, un diagramma, un'altra foto. Resta nel browser, senza invii né
 * archivio, finché non si salva o si condivide: allora viene incorporata nel
 * file (drawOnto). La geometria è in overlay-geometry.js.
 *
 * @param {HTMLCanvasElement} deps.canvas tela di annotazioni e maniglie
 * @param {function} deps.active si è in modalità Sovrapponi?
 * @param {function} deps.scale ingrandimento della vista
 * @param {function} deps.drawRadius raggio delle maniglie; hitRadius: quello entro cui si prendono
 * @param {function} deps.redraw ridisegna la tela, maniglie comprese (vedi drawHandles)
 * @param {function} deps.pushUndo voce per l'annulla
 * @param {function} deps.enter passa alla modalità Sovrapponi
 */
function createImageOverlay({ canvas, active, scale, drawRadius, hitRadius, redraw, pushUndo, enter }) {
  const $ = (id) => document.getElementById('an-overlay-' + id);
  const el = $('img'), status = $('status');
  const size = () => [canvas.width, canvas.height];

  const START = { cx: 0.5, cy: 0.5, scale: 1.0, rotation: 0, skewX: 0, skewY: 0, opacity: 0.7 };
  const overlay = {
    img: null,
    loaded: false,
    ...START,
    baseWFrac: 0.3, baseHFrac: 0.3, // dimensione "1x", dal rapporto d'aspetto reale
    // Trasparenza selettiva per colore: utile quando l'immagine è una mappa o
    // un diagramma con uno sfondo a tinta unita (bianco, verde...) che si vuole
    // far scomparire. displaySource è la versione effettivamente disegnata: la
    // usano sia l'anteprima sia drawOnto, per restare coerenti pixel per pixel.
    chromaKeyEnabled: false,
    chromaKeyColor: '#ffffff',
    chromaKeyTolerance: 20, // 0-100
    displaySource: null,
  };

  // Copia dell'immagine con lo sfondo di quel colore trasparente. L'immagine
  // viene sempre da un file locale: con una di un altro sito il canvas non si
  // potrebbe rileggere.
  function withoutBackground(source, hexColor, tolerance) {
    const out = document.createElement('canvas');
    out.width = source.naturalWidth || source.width;
    out.height = source.naturalHeight || source.height;
    const ctx = out.getContext('2d');
    ctx.drawImage(source, 0, 0, out.width, out.height);
    const imageData = ctx.getImageData(0, 0, out.width, out.height);
    ImageAdjust.chromaKey(imageData.data, hexColor, tolerance);
    ctx.putImageData(imageData, 0, 0);
    return out;
  }

  // Da richiamare con una nuova immagine o quando cambia la chiave colore; non
  // per scala, rotazione, inclinazione e opacità, che non toccano i pixel.
  function refreshSource() {
    if (!overlay.loaded) return;
    overlay.displaySource = overlay.chromaKeyEnabled
      ? withoutBackground(overlay.img, overlay.chromaKeyColor, overlay.chromaKeyTolerance)
      : overlay.img;
    el.src = overlay.displaySource === overlay.img ? overlay.img.src : overlay.displaySource.toDataURL();
  }

  function render() {
    if (!overlay.loaded) { el.style.display = 'none'; return; }
    const w = overlay.baseWFrac * overlay.scale * canvas.width;
    const h = overlay.baseHFrac * overlay.scale * canvas.height;
    el.style.display = '';
    el.style.width = w + 'px';
    el.style.height = h + 'px';
    el.style.left = (overlay.cx * canvas.width - w / 2) + 'px';
    el.style.top = (overlay.cy * canvas.height - h / 2) + 'px';
    el.style.transform = `rotate(${overlay.rotation}deg) skew(${overlay.skewX}deg, ${overlay.skewY}deg)`;
    el.style.opacity = overlay.opacity;
    // Le maniglie stanno sulla tela di annotazioni e misure, che va ripulita
    // prima: altrimenti si accumulavano una sull'altra a ogni movimento.
    if (active()) redraw();
  }

  /** Maniglie, sopra al resto del livello: da richiamare a OGNI pulizia della tela. */
  function drawHandles(ctx) {
    if (!overlay.loaded || !active()) return;
    const { corners, edges, topMid, rotate, opacityTrack, opacity } = OverlayGeometry.handles(overlay, size(), scale());
    const r = drawRadius();
    const line = (points, close) => {
      ctx.beginPath();
      points.forEach((p, i) => (i ? ctx.lineTo(...p) : ctx.moveTo(...p)));
      if (close) ctx.closePath();
      ctx.stroke();
    };
    const disc = ([x, y], fill) => {
      ctx.beginPath();
      ctx.arc(x, y, r, 0, Math.PI * 2);
      ctx.fillStyle = fill;
      ctx.fill();
    };

    ctx.save();
    ctx.strokeStyle = '#00fff2';
    ctx.setLineDash([3, 3]);
    ctx.lineWidth = 1;
    // Contorno della selezione, per far capire subito che cosa si sta manipolando.
    line([corners.nw, corners.ne, corners.se, corners.sw], true);
    ctx.setLineDash([]);
    line([topMid, rotate]);
    line(opacityTrack);

    // Angoli: cerchi pieni (ridimensiona). Metà lati: quadratini (inclina).
    Object.values(corners).forEach((p) => disc(p, '#00fff2'));
    Object.values(edges).forEach(([x, y]) => ctx.fillRect(x - r, y - r, r * 2, r * 2));
    // Rotazione: cerchio vuoto sopra.
    disc(rotate, '#0a0a0a');
    ctx.lineWidth = 2;
    ctx.stroke();
    // Opacità: cerchio pieno che scorre lungo la guida in basso.
    disc(opacity, '#00fff2');
    ctx.strokeStyle = '#0a0a0a';
    ctx.lineWidth = 1;
    ctx.stroke();
    ctx.restore();
  }

  /** Disegna la sovrapposizione su un canvas di qualunque risoluzione. */
  function drawOnto(ctx, targetW, targetH) {
    if (!overlay.loaded) return;
    const w = overlay.baseWFrac * overlay.scale * targetW;
    const h = overlay.baseHFrac * overlay.scale * targetH;
    ctx.save();
    ctx.globalAlpha = overlay.opacity;
    ctx.translate(overlay.cx * targetW, overlay.cy * targetH);
    ctx.rotate((overlay.rotation * Math.PI) / 180);
    // Stessa matrice della funzione CSS skew(skewX, skewY): X scorre in base a
    // Y (tan skewX) e Y in base a X (tan skewY).
    ctx.transform(1, Math.tan((overlay.skewY * Math.PI) / 180), Math.tan((overlay.skewX * Math.PI) / 180), 1, 0, 0);
    ctx.drawImage(overlay.displaySource || overlay.img, -w / 2, -h / 2, w, h);
    ctx.restore();
  }

  $('file').addEventListener('change', (e) => {
    const file = e.target.files && e.target.files[0];
    if (!file) return;
    const img = new Image();
    img.onload = () => {
      overlay.img = img;
      overlay.loaded = true;
      Object.assign(overlay, OverlayGeometry.fit(img.naturalWidth / img.naturalHeight, size()), { cx: START.cx, cy: START.cy });
      refreshSource();
      render();
      // Appena caricata un'immagine si vuole quasi sempre posizionarla, e le
      // maniglie compaiono solo in questa modalità.
      enter();
      status.textContent = 'Immagine caricata (modalità Sovrapponi attiva): trascina il corpo per spostarla, gli angoli per ridimensionarla, il cerchietto in alto per ruotarla.';
    };
    img.src = URL.createObjectURL(file);
  });

  // ---------- Cursori ----------
  // [cursore, voce di overlay, valori del cursore per unità, simbolo]: scala e
  // opacità sono frazioni e il cursore è in percento, gli angoli sono in gradi.
  const SLIDERS = [
    ['scale', 'scale', 100, '%'],
    ['rotation', 'rotation', 1, '°'],
    ['skewx', 'skewX', 1, '°'],
    ['skewy', 'skewY', 1, '°'],
    ['opacity', 'opacity', 100, '%'],
  ];
  const readout = (id) => document.getElementById('an-val-overlay-' + id);
  SLIDERS.forEach(([id, key, factor, unit]) => {
    $(id).addEventListener('input', () => {
      const raw = parseFloat($(id).value);
      overlay[key] = raw / factor;
      readout(id).textContent = Math.round(raw) + unit;
      render();
    });
  });
  /** Riporta i cursori a quello che è cambiato altrove: maniglie, annulla, azzera. */
  function syncSliders(changed = SLIDERS.map(([, key]) => key)) {
    SLIDERS.filter(([, key]) => changed.includes(key)).forEach(([id, key, factor, unit]) => {
      const raw = overlay[key] * factor;
      $(id).value = raw;
      readout(id).textContent = Math.round(raw) + unit;
    });
  }

  const chromaEnabled = $('chromakey-enabled'), chromaColor = $('chromakey-color'), chromaTolerance = $('chromakey-tolerance');
  chromaEnabled.addEventListener('change', () => {
    overlay.chromaKeyEnabled = chromaEnabled.checked;
    $('chromakey-fields').style.display = overlay.chromaKeyEnabled ? '' : 'none';
    refreshSource();
  });
  chromaColor.addEventListener('input', () => {
    overlay.chromaKeyColor = chromaColor.value;
    if (overlay.chromaKeyEnabled) refreshSource();
  });
  chromaTolerance.addEventListener('input', () => {
    overlay.chromaKeyTolerance = parseInt(chromaTolerance.value, 10);
    readout('chromakey-tolerance').textContent = chromaTolerance.value;
    if (overlay.chromaKeyEnabled) refreshSource();
  });

  $('reset-btn').addEventListener('click', () => {
    Object.assign(overlay, START);
    syncSliders();
    render();
    status.textContent = 'Trasformazioni azzerate (posizione, scala, rotazione, inclinazione, opacità).';
  });

  $('remove-btn').addEventListener('click', () => {
    if (!overlay.loaded) return;
    const prev = { ...overlay };
    overlay.loaded = false;
    render();
    status.textContent = 'Sovrapposizione rimossa.';
    pushUndo(() => {
      Object.assign(overlay, prev);
      // Se nel frattempo era stata caricata un'altra immagine, a schermo c'è
      // ancora quella: va riallineato anche il resto, o il salvataggio
      // incorporava una e a schermo si vedeva l'altra.
      refreshSource();
      syncSliders();
      chromaEnabled.checked = overlay.chromaKeyEnabled;
      render();
      status.textContent = 'Rimozione sovrapposizione annullata.';
    });
  });

  return {
    get loaded() { return overlay.loaded; },
    render,
    drawHandles,
    drawOnto,
    /** Inizio di un trascinamento: la maniglia presa, o lo spostamento. null senza immagine. */
    grab(x, y) {
      if (!overlay.loaded) return null;
      const handle = OverlayGeometry.hit(overlay, size(), scale(), x, y, hitRadius());
      return { handle, dx: x - overlay.cx * canvas.width, dy: y - overlay.cy * canvas.height };
    },
    drag(grabbed, x, y) {
      if (grabbed.handle) {
        const [key, value] = OverlayGeometry.drag(overlay, size(), grabbed.handle, x, y);
        overlay[key] = value;
        syncSliders([key]);
      } else {
        overlay.cx = (x - grabbed.dx) / canvas.width;
        overlay.cy = (y - grabbed.dy) / canvas.height;
      }
      render();
    },
    /** Com'è adesso, e come ci si ritorna: per un gesto interrotto. */
    snapshot: () => ({ ...overlay }),
    restore(prev) {
      Object.assign(overlay, prev);
      syncSliders();
      render();
    },
  };
}
