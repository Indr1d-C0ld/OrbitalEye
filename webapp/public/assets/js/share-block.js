/**
 * Blocco "Condividi" (Telegram, anteprima, copia per X, X), uguale per la copia
 * di lavoro, il ritaglio, il confronto e il riepilogo dello studio. L'immagine
 * la compone il server nel formato scelto (PublicationBuilder.php); qui la
 * richiesta e i suoi pulsanti. Nulla parte mai da solo.
 *
 * @param {string} deps.prefix prefisso degli id: 'an', 'an-crop', 'cmp', 'study'
 * @param {function} deps.subject che cosa si pubblica: { kind, ref_id, study_id }
 * @param {function} [deps.content] fn(form), anche asincrona: aggiunge l'immagine o la vista
 * @param {function} [deps.missing] perché non si può ancora pubblicare, o ''
 * @param {function} deps.isEsri l'immagine viene da Esri? (avviso prima di pubblicare)
 */
function setupShareBlock({ prefix, subject, content = () => {}, missing = () => '', isEsri }) {
  const $ = (id) => document.getElementById(prefix + '-share-' + id);
  const caption = $('caption'), status = $('status');
  const telegramBtn = $('telegram-btn'), previewBtn = $('preview-btn'), copyBtn = $('copy-btn'), twitterBtn = $('twitter-btn');
  if (!caption || !telegramBtn) return;

  function baseForm() {
    const form = new FormData();
    Object.entries({ ...subject(), caption: caption.value }).forEach(([k, v]) => form.append(k, v));
    return form;
  }
  async function publishForm() {
    const form = baseForm();
    await content(form);
    appendPublishOptions(form, prefix);
    return form;
  }
  function blocked() {
    const why = missing();
    if (why) status.textContent = why;
    return !!why;
  }

  telegramBtn.addEventListener('click', async () => {
    // Disattivato durante l'invio: niente doppioni su doppio clic o tocco.
    if (telegramBtn.disabled || blocked() || !confirmEsriPublishing(isEsri())) return;
    telegramBtn.disabled = true;
    status.textContent = 'Composizione e invio in corso...';
    try {
      status.textContent = await sendPublication(await publishForm());
    } catch (err) {
      status.textContent = 'Errore: ' + err.message;
    } finally {
      telegramBtn.disabled = false;
    }
  });

  // Anteprima e copia ricevono la promessa del modulo, non il modulo: la scheda
  // e gli appunti vanno chiesti al browser dentro il clic.
  if (previewBtn) previewBtn.addEventListener('click', () => { if (!blocked()) openPublicationPreview(publishForm(), status); });

  if (copyBtn) {
    copyBtn.addEventListener('click', async () => {
      if (copyBtn.disabled || blocked()) return;
      copyBtn.disabled = true;
      try {
        await copyPublicationImage(publishForm(), status);
      } finally {
        copyBtn.disabled = false;
      }
    });
  }

  if (twitterBtn) {
    twitterBtn.addEventListener('click', () => {
      if (!confirmEsriPublishing(isEsri())) return;
      // L'intent di X accetta solo testo: l'immagine la incolla l'analista
      // ("Copia per X"). L'invio a un servizio esterno resta un gesto manuale.
      window.open('https://twitter.com/intent/tweet?text=' + encodeURIComponent(caption.value), '_blank');
      const form = baseForm();
      form.append('platform', 'twitter');
      fetch('api/share.php', { method: 'POST', body: form }).catch(() => {}); // solo registro: un errore qui non blocca l'analista
    });
  }
}
