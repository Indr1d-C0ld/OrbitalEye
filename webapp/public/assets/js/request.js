/**
 * Richieste alle API: un solo client per tutte le pagine (caricato da
 * partials/head.php), con gli errori in italiano e lo stato HTTP in err.status.
 */

/** JSON di risposta; con un corpo la richiesta è una POST, salvo `method`. */
async function apiRequest(url, body, method) {
  const options = body || method ? { method: method || 'POST' } : undefined;
  if (body) Object.assign(options, { headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(body) });
  let res;
  try {
    res = await fetch(url, options);
  } catch (e) {
    throw new Error('il server non risponde. Controlla la connessione e riprova.'); // il browser lo direbbe in inglese
  }
  let data;
  try { data = await res.json(); } catch (e) { throw Object.assign(new Error('risposta non valida dal server (HTTP ' + res.status + ')'), { status: res.status }); }
  if (!res.ok) throw Object.assign(new Error((data && data.error) || 'errore ' + res.status), { status: res.status });
  return data;
}

/**
 * Ripete un salvataggio non riuscito finché riesce o ci si rinuncia: quello
 * che è stato scritto o disegnato non va rifatto per un attimo senza rete.
 *
 * @param {string} failure es. "Annotazione non salvata"
 * @return {Promise<*>} il risultato di fn, o undefined se si è rinunciato
 */
async function saveOrRetry(failure, fn) {
  for (;;) {
    try {
      return await fn();
    } catch (err) {
      if (!window.confirm(`${failure}: ${err.message}\n\nRiprovare?`)) return undefined;
    }
  }
}

/** Riga per un elenco che non si è potuto leggere: dirlo vuoto sarebbe falso, e farebbe rifare il lavoro. */
function notLoadedRow(what, err, retry) {
  const row = document.createElement('div');
  row.className = 'hint text-danger';
  row.setAttribute('role', 'alert');
  row.textContent = `${what}: ${err.message} `;
  const btn = document.createElement('button');
  btn.type = 'button';
  btn.className = 'btn btn-sm';
  btn.textContent = '↻ Riprova';
  btn.addEventListener('click', () => { btn.disabled = true; retry(); });
  row.appendChild(btn);
  return row;
}
