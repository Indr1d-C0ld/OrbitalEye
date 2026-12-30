/**
 * Mini-anteprima della pagina di analisi: una miniatura in basso a destra che
 * compare SOLO quando l'anteprima vera è fuori vista (IntersectionObserver sul
 * pannello, nessun costo a ogni scorrimento). Sostituisce il pannello che
 * restava fisso in alto e copriva tutto.
 *
 * @param {HTMLImageElement} deps.image copia di lavoro: se ne seguono src e filtri
 * @param {number} deps.pixelAspect larghezza/altezza a terra di un pixel (Capture::pixelAspect)
 */
function setupFloatingPreview({ image, pixelAspect }) {
  const $ = (id) => document.getElementById('an-' + id);
  const floating = $('floating-preview');
  const floatingImg = $('floating-preview-img');
  const previewPanel = $('preview-panel');
  const closeBtn = $('floating-preview-close');
  const dragHandle = $('floating-preview-drag');
  if (!floating || !floatingImg || !previewPanel || !closeBtn || !dragHandle) return;

  let dismissed = false;

  // Riempie il riquadro come object-fit: contain, ma con le proporzioni
  // reali (contain userebbe quelle del file).
  if (pixelAspect !== 1 && image.style.aspectRatio) {
    const ratio = parseFloat(image.style.aspectRatio);
    floatingImg.parentElement.style.containerType = 'size';
    floatingImg.style.cssText += `width:min(100cqw, ${100 * ratio}cqh); height:auto; aspect-ratio:${ratio}; object-fit:fill; margin:0 auto;`;
  }

  // Si osserva l'immagine, invece di intercettare ogni punto che la cambia.
  function syncImage() {
    floatingImg.src = image.src;
    floatingImg.style.filter = image.style.filter || '';
  }
  syncImage();
  new MutationObserver(syncImage).observe(image, { attributes: true, attributeFilter: ['src', 'style'] });

  new IntersectionObserver(([entry]) => {
    if (entry.isIntersecting) {
      floating.classList.remove('visible');
      dismissed = false; // torna disponibile per la prossima volta che scorri via
    } else if (!dismissed) {
      floating.classList.add('visible');
    }
  }, { threshold: 0 }).observe(previewPanel);

  const back = () => previewPanel.scrollIntoView({ behavior: 'smooth', block: 'start' });
  floatingImg.addEventListener('click', back);
  floatingImg.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); back(); }
  });
  closeBtn.addEventListener('click', () => {
    dismissed = true;
    floating.classList.remove('visible');
  });

  // ---------- Posizione e dimensione ----------
  // Ricordate per pagina, sopravvivono al ricaricamento. Il ridimensionamento
  // è quello nativo del browser (CSS resize: both, vedi style.css).
  const posKey = 'oe_floating_preview_pos:' + location.pathname;

  // left/top espliciti: finché l'elemento resta ancorato con right/bottom,
  // spostarlo non avrebbe alcun effetto visibile.
  function place(left, top) {
    floating.style.left = left + 'px';
    floating.style.top = top + 'px';
    floating.style.right = 'auto';
    floating.style.bottom = 'auto';
  }

  try {
    const g = JSON.parse(localStorage.getItem(posKey)) || {};
    if (typeof g.left === 'number' && typeof g.top === 'number') {
      // Posizione salvata su una finestra più grande: va riportata dentro lo
      // schermo attuale, altrimenti restava fuori vista, irraggiungibile.
      const w = typeof g.width === 'number' ? g.width : 200;
      const h = typeof g.height === 'number' ? g.height : 150;
      place(
        Math.max(0, Math.min(g.left, window.innerWidth - Math.min(w, window.innerWidth))),
        Math.max(0, Math.min(g.top, window.innerHeight - Math.min(h, window.innerHeight))),
      );
    }
    if (typeof g.width === 'number') floating.style.width = g.width + 'px';
    if (typeof g.height === 'number') floating.style.height = g.height + 'px';
  } catch (e) { /* geometria salvata corrotta: ignora, restano i default CSS */ }

  function saveGeometry() {
    const rect = floating.getBoundingClientRect();
    if (!rect.width || !rect.height) return; // nascosta: niente da salvare
    try {
      localStorage.setItem(posKey, JSON.stringify({
        left: rect.left, top: rect.top, width: rect.width, height: rect.height,
      }));
    } catch (e) { /* archivio del browser non disponibile: solo non ricordata */ }
  }

  // Trascinamento dalla sola intestazione: l'immagine, al clic, riporta
  // all'anteprima completa.
  let dragOffsetX = 0, dragOffsetY = 0, dragging = false;
  dragHandle.addEventListener('pointerdown', (e) => {
    dragging = true;
    const rect = floating.getBoundingClientRect();
    place(rect.left, rect.top);
    dragOffsetX = e.clientX - rect.left;
    dragOffsetY = e.clientY - rect.top;
    dragHandle.setPointerCapture(e.pointerId);
    e.preventDefault();
  });
  dragHandle.addEventListener('pointermove', (e) => {
    if (!dragging) return;
    const maxLeft = window.innerWidth - floating.offsetWidth;
    const maxTop = window.innerHeight - floating.offsetHeight;
    place(
      Math.min(Math.max(0, e.clientX - dragOffsetX), Math.max(0, maxLeft)),
      Math.min(Math.max(0, e.clientY - dragOffsetY), Math.max(0, maxTop)),
    );
  });
  // Il puntatore catturato si libera da solo alla fine, anche se il telefono
  // interrompe il gesto (pointercancel): prima restava agganciata al dito.
  ['pointerup', 'pointercancel'].forEach((type) => dragHandle.addEventListener(type, () => {
    if (!dragging) return;
    dragging = false;
    saveGeometry();
  }));

  // Il browser non dice quando un ridimensionamento è finito: si aspetta che
  // la dimensione resti ferma un momento.
  let resizeSaveTimer = null;
  new ResizeObserver(() => {
    if (!floating.classList.contains('visible')) return; // ignora quello "silenzioso" da nascosta
    clearTimeout(resizeSaveTimer);
    resizeSaveTimer = setTimeout(saveGeometry, 300);
  }).observe(floating);
}
