// ---------- Menu mobile (hamburger + drawer) ----------
(function () {
    const btn = document.getElementById('hamburger-btn');
    const sidebar = document.getElementById('app-sidebar');
    const backdrop = document.getElementById('sidebar-backdrop');
    if (!btn || !sidebar || !backdrop) return;

    function setOpen(open) {
        sidebar.classList.toggle('open', open);
        backdrop.classList.toggle('open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        document.body.style.overflow = open ? 'hidden' : '';
    }

    btn.addEventListener('click', () => setOpen(!sidebar.classList.contains('open')));
    backdrop.addEventListener('click', () => setOpen(false));
    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') setOpen(false);
    });
    // Chiude il drawer quando si sceglie una voce di menu (la navigazione
    // ricarica comunque la pagina, ma evita il "salto visivo" del drawer
    // ancora aperto nel frattempo).
    sidebar.querySelectorAll('.nav a').forEach((a) => a.addEventListener('click', () => setOpen(false)));
})();

// Il "?" sta spesso dentro l'etichetta di una casella: leggere la spiegazione
// non deve spuntarla, né portare via il fuoco che la tiene aperta sul telefono.
document.addEventListener('click', (e) => {
    if (e.target.closest('label .info-tip')) e.preventDefault();
});

// ---------- Pannelli collassabili ----------
// Ogni .panel il cui primo figlio è un h2 diventa collassabile cliccando
// l'intestazione (tranne quelli con data-no-collapse, es. il pannello di
// solo titolo in cima alla pagina). Applicato genericamente qui, non nel
// markup di ogni singola pagina, così vale ovunque senza dover toccare
// pannello per pannello. Stato ricordato per pagina+pannello (chiave
// derivata dal testo dell'intestazione) in localStorage: di default tutti
// i pannelli restano aperti come oggi, si ricorda solo la scelta di
// chiuderne uno.
(function () {
    const panels = document.querySelectorAll('.panel');
    panels.forEach((panel, idx) => {
        if (panel.dataset.noCollapse !== undefined) return;
        const h2 = panel.firstElementChild;
        if (!h2 || h2.tagName !== 'H2') return;

        // Chiave dal testo dell'intestazione SENZA i contatori (es. "Riprese in
        // archivio (5)") e senza il "?" dei suggerimenti: prima la scelta di
        // chiudere il pannello andava persa appena cambiava il numero.
        const headingText = Array.from(h2.childNodes)
            .filter((n) => !(n.nodeType === 1 && n.classList.contains('info-tip')))
            .map((n) => n.textContent).join('')
            .replace(/\(\s*\d+\s*\)/g, '').trim();
        const key = 'oe_panel_collapsed:' + location.pathname + ':'
            + (headingText.replace(/\s+/g, '_').slice(0, 60) || idx);

        h2.classList.add('panel-toggle');
        const icon = document.createElement('span');
        icon.className = 'panel-toggle-icon';
        icon.setAttribute('aria-hidden', 'true');
        h2.appendChild(icon);

        function setCollapsed(collapsed) {
            panel.classList.toggle('collapsed', collapsed);
            icon.textContent = collapsed ? '▸' : '▾';
        }
        // localStorage può non essere disponibile (dati del sito bloccati,
        // finestra privata restrittiva): prima l'eccezione interrompeva la
        // configurazione e i pannelli successivi restavano senza comando.
        let stored = null;
        try { stored = localStorage.getItem(key); } catch (e) { /* non ricordato */ }
        setCollapsed(stored === '1');

        h2.addEventListener('click', (e) => {
            // Non intercetta il click sul tooltip informativo (?) dentro
            // l'intestazione: quello deve solo mostrare la spiegazione.
            if (e.target.closest('.info-tip')) return;
            const collapsed = !panel.classList.contains('collapsed');
            setCollapsed(collapsed);
            try { localStorage.setItem(key, collapsed ? '1' : '0'); } catch (e) { /* non ricordato */ }
        });
    });
})();

let deleting = false; // una alla volta: un secondo tocco chiedeva di eliminare ciò che non c'era già più
async function deleteEntity(type, id, redirectTo, confirmMessage) {
    if (deleting || !confirm(confirmMessage || 'Confermi l\'eliminazione? L\'operazione non è reversibile.')) return;
    deleting = true;
    try {
        await apiRequest('api/delete.php', { type, id });
    } catch (err) {
        deleting = false;
        alert('Eliminazione non riuscita: ' + err.message);
        return;
    }
    if (redirectTo) {
        window.location.href = redirectTo;
    } else {
        window.location.reload();
    }
}

// Pulsanti "Elimina": <button data-delete="capture" data-id="12">, con
// data-redirect e data-confirm facoltativi. Niente onclick nelle pagine: la
// Content-Security-Policy ferma gli script inline (vedi Security.php).
document.querySelectorAll('[data-delete]').forEach((btn) => {
    btn.addEventListener('click', () => {
        deleteEntity(btn.dataset.delete, parseInt(btn.dataset.id, 10), btn.dataset.redirect || null, btn.dataset.confirm);
    });
});

// Conferma prima di PUBBLICARE (Telegram, X) un'immagine Esri: i termini
// d'uso Esri chiedono un permesso preventivo per gli usi diversi da quelli
// elencati, e la pubblicazione su canali pubblici non vi rientra
// chiaramente. Una volta per pagina; la scelta resta dell'analista. Lo
// stesso avviso è sempre visibile accanto ai pulsanti.
let esriPublishConfirmed = false;
function confirmEsriPublishing(isEsri) {
    if (!isEsri || esriPublishConfirmed) return true;
    const ok = confirm(
        'Questa immagine proviene da Esri World Imagery.\n\n'
        + 'I termini d\'uso Esri consentono uso personale o interno, rapporti per clienti e '
        + 'materiale promozionale proprio; per ogni altro uso, come la pubblicazione su canali '
        + 'pubblici, chiedono un permesso preventivo.\n\n'
        + 'Procedere comunque con la pubblicazione?'
    );
    esriPublishConfirmed = ok;
    return ok;
}

// ---------- Pubblicazione (vedi PublicationBuilder.php) ----------
// Le immagini da pubblicare vengono composte sul server nel formato scelto
// (scheda, striscia, solo immagine, Prima/Dopo affiancate): queste funzioni
// leggono le opzioni di un blocco "Condividi" (partials/publish_options.php)
// e chiedono al server l'immagine composta o l'invio.
function publishOptions(prefix) {
  const el = (id) => document.getElementById(prefix + '-publish-' + id);
  return {
    format: el('format') ? el('format').value : 'strip',
    title: el('title') ? el('title').value : '',
    album: !!(el('album') && el('album').checked),
    document: !!(el('document') && el('document').checked),
    review: !!(el('review') && el('review').checked),
    signature: !el('signature') || el('signature').checked,
    telemetry: !!(el('telemetry') && el('telemetry').checked),
  };
}

function appendPublishOptions(form, prefix) {
  const o = publishOptions(prefix);
  form.append('format', o.format);
  form.append('title', o.title);
  form.append('album', o.album ? '1' : '0');
  form.append('document', o.document ? '1' : '0');
  form.append('review', o.review ? '1' : '0');
  form.append('signature', o.signature ? '1' : '0');
  form.append('telemetry', o.telemetry ? '1' : '0');
  return o;
}

// Il titolo serve solo alle schede; l'album solo se non si sceglie "solo
// immagine" per un confronto (resta comunque possibile).
document.querySelectorAll('.publish-options').forEach((box) => {
  const prefix = box.dataset.prefix;
  const format = document.getElementById(prefix + '-publish-format');
  const titleField = box.querySelector('.publish-title-field');
  const sync = () => { if (titleField) titleField.style.visibility = ['card', 'pair'].includes(format.value) ? '' : 'hidden'; };
  format.addEventListener('change', sync);
  sync();
});

// Immagine composta dal server, come partirebbe (api/publication_preview.php).
async function fetchPublicationImage(form) {
  const res = await fetch('api/publication_preview.php', { method: 'POST', body: form });
  if (!res.ok) {
    let msg = 'Anteprima non disponibile';
    try { msg = (await res.json()).error || msg; } catch (e) { /* non JSON */ }
    throw new Error(msg);
  }
  return res.blob();
}

// Anteprima in una nuova scheda: la scheda si apre subito (dentro il clic,
// così il browser non la blocca) e riceve l'immagine appena pronta.
// formOrPromise: il modulo, o la promessa che lo prepara (va passata senza
// attenderla prima, perché la scheda si deve aprire nel clic stesso).
async function openPublicationPreview(formOrPromise, statusEl) {
  const win = window.open('', '_blank');
  if (win) win.document.write('<p style="font-family:sans-serif;color:#888;">Composizione dell’anteprima…</p>');
  try {
    const blob = await fetchPublicationImage(await formOrPromise);
    const url = URL.createObjectURL(blob);
    setTimeout(() => URL.revokeObjectURL(url), 10 * 60 * 1000);
    if (win) {
      win.location.href = url;
      if (statusEl) statusEl.textContent = '';
    } else if (statusEl) {
      // Nuove schede bloccate dal browser: un link da aprire a mano.
      statusEl.textContent = '';
      const a = document.createElement('a');
      a.href = url;
      a.target = '_blank';
      a.rel = 'noopener';
      a.textContent = '👁 Apri l\u2019anteprima';
      statusEl.appendChild(a);
    }
  } catch (err) {
    if (win) win.close();
    if (statusEl) statusEl.textContent = 'Errore: ' + err.message;
  }
}

// Copia negli appunti dell'immagine composta (da incollare su X).
async function copyPublicationImage(formOrPromise, statusEl) {
  if (!window.isSecureContext || !navigator.clipboard || !navigator.clipboard.write || typeof ClipboardItem === 'undefined') {
    Promise.resolve(formOrPromise).catch(() => {}); // il modulo non serve più
    statusEl.textContent = 'Copia negli appunti non disponibile in questo browser/connessione (serve HTTPS).';
    return;
  }
  try {
    // La promessa va passata a ClipboardItem subito, dentro il gesto
    // dell'utente: Safari rifiuta la scrittura se arriva dopo un'attesa.
    const blobPromise = Promise.resolve(formOrPromise).then(fetchPublicationImage).then((b) => (b.type === 'image/png' ? b : convertToPng(b)));
    await navigator.clipboard.write([new ClipboardItem({ 'image/png': blobPromise })]);
    statusEl.textContent = 'Copiato. Ora vai su X e incolla con Ctrl+V.';
  } catch (err) {
    statusEl.textContent = 'Copia non riuscita: ' + err.message;
  }
}

// Gli appunti accettano in modo affidabile solo PNG.
async function convertToPng(blob) {
  const bitmap = await createImageBitmap(blob);
  const c = document.createElement('canvas');
  c.width = bitmap.width;
  c.height = bitmap.height;
  c.getContext('2d').drawImage(bitmap, 0, 0);
  return new Promise((resolve) => c.toBlob(resolve, 'image/png'));
}

// Invio a Telegram (diretto o in revisione). Restituisce il testo di esito.
async function sendPublication(form) {
  form.set('platform', 'telegram');
  const res = await fetch('api/share.php', { method: 'POST', body: form });
  let data;
  try {
    data = await res.json();
  } catch (e) {
    // Risposta non JSON (errore del server): un messaggio leggibile.
    throw new Error('il server non ha completato la richiesta (HTTP ' + res.status + ')');
  }
  if (!res.ok) throw new Error(data.error || 'Errore');
  if (data.queued) {
    return 'Inviata alla chat di revisione (pubblicazione #' + data.queued + '): approvala o scartala dalla pagina Pubblicazioni.'
      + (data.warning ? ' ' + data.warning : '');
  }
  return data.warning || 'Inviato su Telegram.';
}

// ---------- Lavori in background (vedi Job.php, api/jobs.php) ----------
// Scaricamenti, confronti e rilevamenti girano sul server in un processo
// separato: la pagina ne mostra l'avanzamento invece di restare ferma.

function renderJobStatus(statusEl, job) {
  if (!statusEl) return;
  statusEl.textContent = '';
  const bar = document.createElement('progress');
  bar.className = 'job-progress';
  bar.max = 100;
  bar.value = job.progress || 0;
  statusEl.appendChild(bar);
  statusEl.appendChild(document.createTextNode(' ' + (job.message || 'In corso…')));
}

// Lavori che questa pagina sta seguendo: finché ce ne sono, non si ricarica da sola.
let followedJobs = 0;

// Ricarica la pagina per mostrare ciò che è appena arrivato. Se è in corso un
// altro lavoro non lo fa (si perderebbe l'avanzamento, e con un confronto anche
// il risultato a schermo): lascia un pulsante e restituisce false.
function reloadWhenFree(statusEl, message, delayMs = 400) {
  if (followedJobs === 0) {
    statusEl.textContent = message + ' Ricarico la pagina...';
    setTimeout(() => window.location.reload(), delayMs);
    return true;
  }
  statusEl.textContent = message + ' C\'è un altro lavoro in corso: aggiorna la pagina quando è finito. ';
  const btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'btn btn-sm';
  btn.textContent = '↻ Aggiorna la pagina';
  btn.addEventListener('click', () => window.location.reload());
  statusEl.appendChild(btn);
  return false;
}

// Attende la fine di un lavoro già avviato; restituisce il risultato o
// lancia un errore con il messaggio del server.
async function waitJob(job, statusEl) {
  followedJobs++;
  try {
    return await followJob(job, statusEl);
  } finally {
    followedJobs--;
  }
}

// Senza risposta si continua a provare, sempre più di rado: il lavoro va
// avanti sul server. Prima dopo dieci secondi di rete assente (il portatile
// che si sospende, il server che riparte) la pagina lo dava per fallito.
const JOB_RETRY_MAX_MS = 15000;
const JOB_RETRY_FOR_MS = 15 * 60000;

async function followJob(job, statusEl) {
  let current = job;
  let wait = 1000;
  let lostSince = null;
  for (;;) {
    if (current.status === 'done') return current.result;
    if (current.status === 'error') throw new Error(current.error || 'Lavoro non riuscito');
    renderJobStatus(statusEl, current);
    if (lostSince !== null && statusEl) {
      statusEl.appendChild(document.createTextNode(' — connessione persa, riprovo: il lavoro continua sul server.'));
    }
    await new Promise((r) => setTimeout(r, wait));
    let gone = null; // risposta che non cambierà riprovando
    try {
      const res = await fetch('api/jobs.php?id=' + encodeURIComponent(current.id));
      const data = await res.json();
      if (!res.ok) {
        const error = new Error(data.error || 'Errore ' + res.status);
        if (res.status >= 400 && res.status < 500) gone = error;
        throw error;
      }
      current = data.job;
      lostSince = null;
      wait = 1000;
    } catch (err) {
      if (gone) throw gone; // lavoro eliminato, sessione scaduta
      lostSince ??= Date.now();
      if (Date.now() - lostSince > JOB_RETRY_FOR_MS) {
        throw new Error('impossibile seguire il lavoro (' + err.message + '): può essere finito lo stesso, aggiorna la pagina.');
      }
      wait = Math.min(JOB_RETRY_MAX_MS, wait * 1.5);
    }
  }
}

async function runJob(type, params, statusEl) {
  const res = await fetch('api/jobs.php', {
    method: 'POST', headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ type, params }),
  });
  let data;
  try { data = await res.json(); } catch (e) { throw new Error('il server non ha accettato il lavoro (HTTP ' + res.status + ')'); }
  if (!res.ok) throw new Error(data.error || 'Errore');
  return waitJob(data.job, statusEl);
}
