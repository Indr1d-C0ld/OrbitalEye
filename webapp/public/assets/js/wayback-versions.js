/**
 * Versioni storiche del mosaico Esri (archivio Wayback).
 *
 * In node (test): module.exports = WaybackVersions.
 */
const WaybackVersions = {
  /**
   * Versioni consecutive con la stessa acquisizione (rielaborata, o col
   * fornitore rinominato): un gruppo solo, con la versione più recente e le
   * date delle altre.
   *
   * @param {{release: number, date: string}[]} versions dalla più recente
   * @param {Object<number, string|null>} signatures impronta dell'acquisizione; senza, la versione resta sola
   * @return {{version: object, same: object[]}[]}
   */
  group(versions, signatures) {
    const groups = [];
    versions.forEach((version) => {
      const last = groups[groups.length - 1];
      const signature = signatures[version.release];
      if (last && signature && signature === signatures[last.version.release]) last.same.push(version);
      else groups.push({ version, same: [] });
    });
    return groups;
  },
};

/**
 * Elenco delle versioni storiche sull'area, da scaricare una per una.
 *
 * @param {HTMLFormElement} deps.form
 * @param {function} deps.area fn(): studio, fonte e area del modulo
 * @param {function} deps.download fn({ wayback_release })
 */
function setupWaybackVersions({ form, area, download }) {
  const { esc, date } = OrbitalText;
  const btn = form.querySelector('.wayback-search-btn');
  const listEl = form.querySelector('.wayback-list');
  const status = form.querySelector('.fetch-status');
  const catalog = (body) => apiRequest('api/imagery_catalog.php', body);
  let searchToken = 0;

  // Le versioni trovate valgono per l'area cercata (vedi sentinel-passes.js).
  form.addEventListener('areachange', () => {
    const had = btn.disabled || listEl.firstChild;
    searchToken++;
    listEl.innerHTML = '';
    btn.disabled = false;
    if (had) status.textContent = 'Area cambiata: cerca di nuovo le versioni storiche.';
  });

  btn.addEventListener('click', async () => {
    const { bbox } = area();
    const token = ++searchToken;
    const stale = () => token !== searchToken;
    btn.disabled = true;
    status.textContent = 'Cerco nell\'archivio Wayback le versioni con un\'immagine diversa (può richiedere una ventina di secondi)...';
    listEl.innerHTML = '';
    try {
      const versions = (await catalog({ action: 'wayback', bbox })).versions || [];
      if (stale()) return;
      status.textContent = versions.length
        ? versions.length + ' versioni dell\'archivio con tasselli diversi: leggo la data reale di ciascuna...'
        : 'Nessuna versione storica trovata per quest\'area.';
      if (!versions.length) return;
      const rows = render(versions);
      const signatures = await readDates(versions, rows, bbox, stale);
      if (stale()) return;
      const groups = WaybackVersions.group(versions, signatures);
      groups.forEach((g) => showGroup(g, rows));
      status.textContent = groups.length + ' immagini diverse nell\'archivio al centro dell\'area, dalla più recente'
        + (groups.length < versions.length ? ' (' + versions.length + ' versioni: quelle con la stessa acquisizione sono raggruppate, "+N" sulla prima).' : '.');
    } catch (err) {
      if (!stale()) status.textContent = 'Errore: ' + err.message;
    } finally {
      if (!stale()) btn.disabled = false;
    }
  });

  /** @return {Map<number, HTMLElement>} riga di ogni versione */
  function render(versions) {
    listEl.innerHTML = `<div class="table-responsive pass-table"><table><thead><tr>
        <th>Versione archivio</th><th>Immagine del</th><th>Dettagli</th><th></th>
      </tr></thead><tbody>${versions.map((v) => `<tr>
        <td>${esc(date(v.date))}</td><td class="wb-date hint">…</td><td class="wb-detail hint"></td>
        <td><button type="button" class="btn btn-sm wayback-dl-btn">Scarica</button></td>
      </tr>`).join('')}</tbody></table></div>`;
    const rows = new Map();
    listEl.querySelectorAll('tbody tr').forEach((row, i) => {
      const { release } = versions[i];
      rows.set(release, row);
      row.querySelector('.wayback-dl-btn').addEventListener('click', () => download({ wayback_release: release }));
    });
    return rows;
  }

  /** Date reali: una richiesta per versione, al massimo 4 alla volta. @return {Promise<object>} impronte per versione */
  async function readDates(versions, rows, bbox, stale) {
    const queue = versions.slice();
    const signatures = {};
    const worker = async () => {
      while (queue.length && !stale()) {
        const { release } = queue.shift();
        const cell = rows.get(release).querySelector('.wb-date');
        try {
          const info = await catalog({ action: 'wayback_imagery', bbox, release });
          signatures[release] = info.signature || null;
          cell.textContent = info.date_min === info.date_max ? date(info.dominant_date) : date(info.date_min) + ' – ' + date(info.date_max);
          cell.classList.remove('hint');
          rows.get(release).querySelector('.wb-detail').textContent = info.detail || '';
        } catch (err) {
          cell.textContent = 'non disponibile';
        }
      }
    };
    await Promise.all([worker(), worker(), worker(), worker()]);
    return signatures;
  }

  function showGroup({ version, same }, rows) {
    if (!same.length) return;
    const cell = rows.get(version.release).querySelector('td');
    cell.title = 'Stessa immagine anche nelle versioni del ' + same.map((v) => date(v.date)).join(', ');
    cell.textContent += ' (+' + same.length + ')';
    same.forEach((v) => { rows.get(v.release).style.display = 'none'; });
  }
}

if (typeof module !== 'undefined') module.exports = WaybackVersions;
