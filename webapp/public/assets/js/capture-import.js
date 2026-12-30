/**
 * Riprese da un file: un'immagine caricata a mano, un archivio di tasselli o un
 * GeoTIFF. Gli ultimi due arrivano fino a 2 GB: si inviano a pezzi, per non
 * dipendere dal limite di caricamento di PHP, e si importano con un lavoro in
 * background (TileImporter.php, GeoTiff.php).
 */
function setupCaptureImport() {
  const CHUNK_BYTES = 1500000;

  /** Un invio per volta: `send` restituisce il messaggio di riuscita, poi la pagina si ricarica (se è libera). */
  function onSubmit(form, status, send) {
    const button = form.querySelector('button[type="submit"]');
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      if (form.dataset.busy === '1') return;
      form.dataset.busy = '1';
      button.disabled = true;
      let reloading = false;
      try {
        reloading = reloadWhenFree(status, await send());
      } catch (err) {
        status.textContent = 'Errore: ' + err.message;
      }
      if (reloading) return;
      form.dataset.busy = '';
      button.disabled = false;
    });
  }

  const uploadForm = document.getElementById('upload-form');
  if (uploadForm) {
    const status = document.getElementById('upload-status');
    onSubmit(uploadForm, status, async () => {
      status.textContent = 'Caricamento in corso...';
      const res = await fetch('api/upload_capture.php', { method: 'POST', body: new FormData(uploadForm) });
      const data = await res.json();
      if (!res.ok) throw new Error(data.error || 'Errore');
      return 'Caricato.';
    });
  }

  /** Invia il file a pezzi. @return {Promise<string|null>} id del caricamento sul server */
  async function sendChunks(file, kind, status) {
    let uploadId = null;
    for (let offset = 0; offset < file.size; offset += CHUNK_BYTES) {
      status.textContent = `Invio del file: ${Math.floor((offset / file.size) * 100)}%`;
      const part = new FormData();
      part.append('chunk', file.slice(offset, offset + CHUNK_BYTES), 'chunk');
      part.append('offset', String(offset));
      part.append('kind', kind);
      if (uploadId) part.append('upload_id', uploadId);
      const res = await fetch('api/import_tiles.php', { method: 'POST', body: part });
      let data;
      try { data = await res.json(); } catch (err) { throw new Error('il server non ha accettato il file (HTTP ' + res.status + ')'); }
      if (!res.ok) throw new Error(data.error || 'Errore');
      uploadId = data.upload_id;
    }
    return uploadId;
  }

  document.querySelectorAll('.chunked-form').forEach((form) => {
    const status = form.querySelector('.chunked-status');
    // Un GeoTIFF già arrivato sul server e non importato (manca il codice
    // EPSG, bande sbagliate) non si rimanda da capo.
    let sent = null;
    onSubmit(form, status, async () => {
      const fd = new FormData(form);
      const file = fd.get('archive');
      const key = [file.name, file.size, file.lastModified].join('|');
      const known = form.dataset.kind === 'geotiff' && sent && sent.key === key ? sent.id : null;
      sent = null;
      sent = { key, id: known || await sendChunks(file, form.dataset.kind, status) };
      const params = Object.fromEntries([...fd].filter(([k]) => k !== 'archive' && k !== '_csrf'));
      try {
        await runJob(form.dataset.job, {
          ...params,
          study_id: parseInt(params.study_id, 10),
          upload_id: sent.id,
          filename: file.name,
          size: file.size,
        }, status);
      } catch (err) {
        if (/ripeti il caricamento/.test(err.message)) sent = null;
        throw err;
      }
      return 'Ripresa importata.';
    });
  });
}
