<?php
require __DIR__ . '/../src/bootstrap.php';
Auth::requireLogin();

$message = null;
$error = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'save_defaults') {
        AppSettings::setMany([
            'default_diff_method' => isset(ComparisonRunner::DIFF_METHODS[$_POST['default_diff_method'] ?? '']) ? $_POST['default_diff_method'] : 'auto',
            'default_threshold' => (int) ($_POST['default_threshold'] ?? 30),
            'default_min_blob_area' => (int) ($_POST['default_min_blob_area'] ?? 40),
            // Dispari e fra 1 e 31, come lo slider del confronto (passo 2) e il
            // servizio di analisi: un valore pari veniva mostrato tale ma lo
            // slider inviava il dispari successivo.
            'default_morph_kernel' => (function ($k) { $k = max(1, min(31, $k)); return $k % 2 ? $k : $k + 1; })((int) ($_POST['default_morph_kernel'] ?? 3)),
            'default_overlay_alpha' => (float) ($_POST['default_overlay_alpha'] ?? 0.35),
        ]);
        $message = 'Parametri predefiniti aggiornati.';
    }

    if ($action === 'save_sentinelhub') {
        AppSettings::setMany([
            'sentinelhub_client_id' => trim($_POST['sentinelhub_client_id'] ?? ''),
            'sentinelhub_client_secret' => AppSettings::secretFromForm('sentinelhub_client_secret', $_POST),
        ]);
        AppSettings::syncSentinelHubCredentialsFile();
        $message = 'Credenziali Sentinel Hub salvate e sincronizzate con il servizio di analisi.';
    }

    if ($action === 'save_esri') {
        AppSettings::setMany([
            'esri_api_key' => AppSettings::secretFromForm('esri_api_key', $_POST),
        ]);
        AppSettings::syncEsriCredentialsFile();
        $message = 'Impostazioni Esri World Imagery salvate e sincronizzate con il servizio di analisi.';
    }

    if ($action === 'add_tile_source') {
        try {
            $source = TileSources::add(
                $_POST['tile_name'] ?? '',
                $_POST['tile_template'] ?? '',
                $_POST['tile_attribution'] ?? '',
                (int) ($_POST['tile_max_zoom'] ?? 19)
            );
            $message = 'Fonte "' . $source['name'] . '" aggiunta: la trovi nella sezione Fonte personale di ogni studio.';
        } catch (InvalidArgumentException $e) {
            $error = $e->getMessage();
        }
    }

    if ($action === 'remove_tile_source') {
        TileSources::remove((string) ($_POST['tile_source_id'] ?? ''));
        $message = 'Fonte rimossa. Le riprese già scaricate restano.';
    }

    if ($action === 'save_telegram') {
        AppSettings::setMany([
            'telegram_bot_token' => AppSettings::secretFromForm('telegram_bot_token', $_POST),
            'telegram_chat_id' => trim($_POST['telegram_chat_id'] ?? ''),
            'telegram_review_chat_id' => trim($_POST['telegram_review_chat_id'] ?? ''),
            'telegram_alert_chat_id' => trim($_POST['telegram_alert_chat_id'] ?? ''),
            'telegram_alert_detail' => ($_POST['telegram_alert_detail'] ?? '') === 'minimal' ? 'minimal' : 'full',
            'public_base_url' => preg_match('#^https?://#i', trim($_POST['public_base_url'] ?? '')) ? rtrim(trim($_POST['public_base_url']), '/') : '',
        ]);
        $message = 'Impostazioni Telegram salvate.';
        $chat = trim($_POST['telegram_alert_chat_id'] ?? '');
        if ($chat !== '' && $chat === trim($_POST['telegram_chat_id'] ?? '')) {
            $error = 'Attenzione: gli avvisi degli alert vanno alla stessa chat delle condivisioni. Se è un canale pubblico, chiunque vedrà quali luoghi sorvegli.';
        }
    }

    if ($action === 'test_telegram') {
        try {
            $client = new TelegramClient();
            $client->sendMessage('OrbitalEye: test di connessione riuscito. Il canale è configurato correttamente.');
            $message = 'Messaggio di test inviato: controlla il canale/chat configurato.';
            $review = TelegramClient::forReview();
            if ($review) {
                $review->sendMessage('OrbitalEye: test di connessione riuscito. Questa è la chat di revisione.');
                $message = 'Messaggi di test inviati al canale e alla chat di revisione.';
            }
        } catch (Throwable $e) {
            $error = 'Test fallito: ' . $e->getMessage();
        }
    }

    if ($action === 'test_telegram_alert') {
        try {
            if (!AlertNotifier::enabled()) {
                throw new TelegramException('indica e salva prima il token del bot e la chat degli avvisi.');
            }
            // Con lo stesso pulsante degli avvisi veri, che Telegram può rifiutare.
            $withButton = AlertNotifier::send('🔔 OrbitalEye: test riuscito. Qui arriveranno gli avvisi degli alert.', AlertNotifier::listButton());
            $message = 'Avviso di prova inviato alla chat degli alert.'
                . ($withButton ? '' : ' Telegram non accetta pulsanti con questo indirizzo pubblico (di solito perché manca un dominio): negli avvisi l\'indirizzo comparirà nel testo.');
        } catch (Throwable $e) {
            $error = 'Test fallito: ' . $e->getMessage();
        }
    }

    if ($action === 'change_password') {
        $current = $_POST['current_password'] ?? '';
        $new = $_POST['new_password'] ?? '';
        $new2 = $_POST['new_password2'] ?? '';

        // verify() e non attempt(): serve solo ricontrollare la password,
        // senza rigenerare l'id di sessione (che scollegherebbe le altre
        // schede aperte) né incrementare il contatore anti-forza-bruta.
        if (!Auth::verify($_SESSION['username'], $current)) {
            $error = 'Password attuale errata.';
        } elseif (strlen($new) < 8) {
            $error = 'La nuova password deve avere almeno 8 caratteri.';
        } elseif ($new !== $new2) {
            $error = 'Le due password non coincidono.';
        } else {
            Auth::changePassword((int) $_SESSION['user_id'], $new);
            $message = 'Password aggiornata. Le altre sessioni aperte sono state chiuse.';
        }
    }
}

$settings = AppSettings::all();
$pageTitle = 'Impostazioni';
$activeNav = 'settings';
require __DIR__ . '/partials/head.php';
require __DIR__ . '/partials/nav.php';
?>

<?php if ($message): ?><div class="alert alert-success"><?= e($message) ?></div><?php endif; ?>
<?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>

<div class="grid grid-3">
  <div class="panel">
    <h2>Credenziali Copernicus / Sentinel Hub</h2>
    <p class="hint">Necessarie per il fetch automatico delle riprese Sentinel-2 (~10m/pixel). Crea un client OAuth gratuito su
      <a href="https://dataspace.copernicus.eu" target="_blank" rel="noopener">dataspace.copernicus.eu</a>.</p>
    <form method="post"><?= Security::csrfField() ?>
      <input type="hidden" name="action" value="save_sentinelhub">
      <div class="field">
        <label>Client ID</label>
        <input type="text" name="sentinelhub_client_id" value="<?= e($settings['sentinelhub_client_id']) ?>">
      </div>
      <div class="field">
        <label>Client Secret</label>
        <?php $hasSecret = $settings['sentinelhub_client_secret'] !== ''; ?>
        <input type="password" name="sentinelhub_client_secret" value="" autocomplete="new-password" placeholder="<?= $hasSecret ? 'già impostato: lascia vuoto per non cambiarlo' : '' ?>">
        <?php if ($hasSecret): ?><label class="checkbox-row" style="margin-top:4px;"><input type="checkbox" name="sentinelhub_client_secret_remove" value="1"> <span style="text-transform:none; letter-spacing:normal;">Rimuovi quello salvato</span></label><?php endif; ?>
      </div>
      <button class="btn btn-primary" type="submit">Salva credenziali</button>
    </form>
  </div>

  <div class="panel">
    <h2>Esri World Imagery</h2>
    <p class="hint">Risoluzione più alta (varia per area, spesso sub-metrica) tramite l'operazione REST ufficiale <code class="k">/export</code> del servizio pubblico Esri. Funziona anche senza API key per uso leggero/occasionale; per un uso sostenuto crea un account gratuito su
      <a href="https://developers.arcgis.com" target="_blank" rel="noopener">developers.arcgis.com</a> e incolla qui il token.</p>
    <form method="post"><?= Security::csrfField() ?>
      <input type="hidden" name="action" value="save_esri">
      <div class="field">
        <label>API key / token (opzionale)</label>
        <?php $hasSecret = $settings['esri_api_key'] !== ''; ?>
        <input type="password" name="esri_api_key" value="" autocomplete="new-password" placeholder="<?= $hasSecret ? 'già impostato: lascia vuoto per non cambiarlo' : '' ?>">
        <?php if ($hasSecret): ?><label class="checkbox-row" style="margin-top:4px;"><input type="checkbox" name="esri_api_key_remove" value="1"> <span style="text-transform:none; letter-spacing:normal;">Rimuovi quello salvato</span></label><?php endif; ?>
      </div>
      <button class="btn btn-primary" type="submit">Salva</button>
    </form>
  </div>

  <div class="panel">
    <h2>Fonti a tasselli personali</h2>
    <p class="hint">Qualunque servizio di mappe a tasselli, con un modello URL come in <a href="https://github.com/AliFlux/MapTilesDownloader" target="_blank" rel="noopener">MapTilesDownloader</a>: <code class="k">{x} {y} {z}</code> oppure <code class="k">{quad}</code>, più <code class="k">{-y}</code> per i server TMS e <code class="k">{s}</code> o <code class="k">{switch:0,1,2}</code> per la rotazione degli host. Si usa nella sezione <strong>Fonte personale</strong> di ogni studio.</p>
    <p class="hint">Verifica che i termini del servizio permettano lo scarico: Google e Bing, ad esempio, non lo consentono fuori dalle loro API. La responsabilità di rispettarli è di chi aggiunge la fonte.</p>
    <?php $tileSources = TileSources::forClient(); ?>
    <?php foreach ($tileSources as $ts): ?>
      <form method="post" class="tag-row" style="justify-content:space-between; margin-bottom:6px;"><?= Security::csrfField() ?>
        <input type="hidden" name="action" value="remove_tile_source">
        <input type="hidden" name="tile_source_id" value="<?= e($ts['id']) ?>">
        <span title="<?= e($ts['attribution']) ?>"><?= e($ts['name']) ?> <span class="hint"><?= e($ts['host']) ?> · zoom max <?= (int) $ts['max_zoom'] ?></span></span>
        <button class="btn btn-sm" type="submit" title="Rimuovi la fonte (le riprese già scaricate restano)">✕</button>
      </form>
    <?php endforeach; ?>
    <form method="post"<?= $tileSources ? ' style="margin-top:12px;"' : '' ?>><?= Security::csrfField() ?>
      <input type="hidden" name="action" value="add_tile_source">
      <div class="field">
        <label>Nome</label>
        <input type="text" name="tile_name" maxlength="60" placeholder="es. Ortofoto regionale">
      </div>
      <div class="field">
        <label>Modello URL <span class="info-tip" tabindex="0" data-tip="Può contenere una chiave: resta sul server e non compare nei metadati delle riprese né nelle pubblicazioni, dove va solo l'host.">?</span></label>
        <input type="text" name="tile_template" maxlength="2000" required placeholder="https://…/{z}/{x}/{y}.png" spellcheck="false" autocomplete="off">
      </div>
      <div class="field">
        <label>Fonte / attribuzione <span class="info-tip" tabindex="0" data-tip="Citata nelle didascalie e sull'immagine quando condividi una ripresa di questa fonte. Se vuota si usa il nome.">?</span></label>
        <input type="text" name="tile_attribution" maxlength="200" placeholder="es. Regione Toscana — ortofoto 2024 (CC BY 4.0)">
      </div>
      <div class="field">
        <label>Zoom massimo della fonte</label>
        <input type="number" name="tile_max_zoom" value="19" min="1" max="<?= TileSources::MAX_ZOOM ?>">
      </div>
      <button class="btn btn-primary" type="submit">Aggiungi fonte</button>
    </form>
  </div>

  <div class="panel">
    <h2>Condivisione — Telegram</h2>
    <p class="hint">Per la funzione "Condividi" su riprese, confronti e riepiloghi di studio. Crea un bot gratuito parlando con
      <a href="https://t.me/BotFather" target="_blank" rel="noopener">@BotFather</a> su Telegram, poi aggiungilo come
      <strong>amministratore</strong> (permesso "Pubblica messaggi") del canale/gruppo di destinazione — senza
      questo passaggio l'invio fallisce con "chat not found" anche con token e ID corretti.</p>
    <form method="post"><?= Security::csrfField() ?>
      <input type="hidden" name="action" value="save_telegram">
      <div class="field">
        <label>Token del bot</label>
        <?php $hasSecret = $settings['telegram_bot_token'] !== ''; ?>
        <input type="password" name="telegram_bot_token" value="" autocomplete="new-password" placeholder="<?= $hasSecret ? 'già impostato: lascia vuoto per non cambiarlo' : '' ?>">
        <?php if ($hasSecret): ?><label class="checkbox-row" style="margin-top:4px;"><input type="checkbox" name="telegram_bot_token_remove" value="1"> <span style="text-transform:none; letter-spacing:normal;">Rimuovi quello salvato</span></label><?php endif; ?>
      </div>
      <div class="field">
        <label>ID canale/chat <span class="info-tip" tabindex="0" data-tip="Per un canale è un numero negativo che inizia con -100 (es. -1001234567890). Si trova inoltrando un messaggio del canale a @userinfobot, o dai log della prima chiamata API se il bot è già stato aggiunto.">?</span></label>
        <input type="text" name="telegram_chat_id" value="<?= e($settings['telegram_chat_id']) ?>" placeholder="-1001234567890">
      </div>
      <div class="field">
        <label>ID chat di revisione (facoltativo) <span class="info-tip" tabindex="0" data-tip="Un gruppo o una chat privata in cui aggiungere lo stesso bot. Se impostata, le condivisioni Telegram possono passare prima da qui (opzione 'Passa dalla revisione'): chi deve approvare vede il contenuto esattamente come uscirà, e lo pubblica sul canale — o lo scarta — dalla pagina Pubblicazioni.">?</span></label>
        <input type="text" name="telegram_review_chat_id" value="<?= e($settings['telegram_review_chat_id']) ?>" placeholder="-1009876543210">
      </div>
      <div class="field" id="telegram-alert">
        <label>ID chat per gli avvisi degli alert (facoltativo) <span class="info-tip" tabindex="0" data-tip="Riceve un messaggio per ogni alert delle pianificazioni: nuova ripresa, controllo che non riesce. Usa una chat privata con il bot o un gruppo ristretto, non il canale delle condivisioni: gli avvisi dicono quali luoghi sorvegli. Partono solo testi, mai immagini. Vuoto = avvisi spenti.">?</span></label>
        <input type="text" name="telegram_alert_chat_id" value="<?= e($settings['telegram_alert_chat_id']) ?>" placeholder="123456789">
      </div>
      <div class="field">
        <label>Contenuto degli avvisi</label>
        <select name="telegram_alert_detail">
          <option value="full"<?= $settings['telegram_alert_detail'] !== 'minimal' ? ' selected' : '' ?>>Completo: studio, date, variazione, oggetti</option>
          <option value="minimal"<?= $settings['telegram_alert_detail'] === 'minimal' ? ' selected' : '' ?>>Minimo: solo quanti alert ci sono</option>
        </select>
      </div>
      <div class="field">
        <label>Indirizzo pubblico della piattaforma (facoltativo) <span class="info-tip" tabindex="0" data-tip="Es. https://tuo-dominio.tld/orbitaleye — serve ai pulsanti che aprono OrbitalEye dai messaggi di revisione e dagli avvisi degli alert. Il bot non riceve comandi da Telegram: l'approvazione avviene sempre nella piattaforma, dopo il login.">?</span></label>
        <input type="url" name="public_base_url" value="<?= e($settings['public_base_url']) ?>" placeholder="https://tuo-dominio.tld/orbitaleye">
      </div>
      <button class="btn btn-primary" type="submit">Salva</button>
    </form>
    <form method="post" style="margin-top:10px;"><?= Security::csrfField() ?>
      <input type="hidden" name="action" value="test_telegram">
      <button class="btn btn-sm" type="submit">✉ Invia messaggio di test</button>
    </form>
    <form method="post" style="margin-top:6px;"><?= Security::csrfField() ?>
      <input type="hidden" name="action" value="test_telegram_alert">
      <button class="btn btn-sm" type="submit">🔔 Prova l'avviso degli alert</button>
    </form>
  </div>

  <div class="panel">
    <h2>Parametri di analisi predefiniti</h2>
    <form method="post"><?= Security::csrfField() ?>
      <input type="hidden" name="action" value="save_defaults">
      <div class="field">
        <label>Metodo diff</label>
        <select name="default_diff_method">
          <?php foreach (ComparisonRunner::DIFF_METHODS as $value => $label): ?>
            <option value="<?= e($value) ?>" <?= $settings['default_diff_method'] === $value ? 'selected' : '' ?>><?= e($label) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="field"><label>Soglia threshold predefinita</label><input type="number" name="default_threshold" value="<?= e($settings['default_threshold']) ?>" min="1" max="255"></div>
      <div class="field"><label>Area minima blob predefinita</label><input type="number" name="default_min_blob_area" value="<?= e($settings['default_min_blob_area']) ?>" min="0"></div>
      <div class="field"><label>Kernel morfologico predefinito</label><input type="number" name="default_morph_kernel" value="<?= e($settings['default_morph_kernel']) ?>" min="1" max="15"></div>
      <div class="field"><label>Opacità overlay predefinita</label><input type="number" step="0.05" name="default_overlay_alpha" value="<?= e($settings['default_overlay_alpha']) ?>" min="0.05" max="1"></div>
      <button class="btn btn-primary" type="submit">Salva parametri</button>
    </form>
  </div>
</div>

<?php $access = LoginGuard::summary(); ?>
<div class="panel" style="max-width:480px;">
  <h2>Accessi</h2>
  <?php foreach ($access['logins'] as $l): ?>
    <div class="hint"><?= format_datetime_it(gmdate('Y-m-d H:i:s', (int) $l['created_at'])) ?> · <?= e($l['network']) ?></div>
  <?php endforeach; ?>
  <?php if (!$access['logins']): ?><div class="hint">Nessun accesso registrato negli ultimi 30 giorni.</div><?php endif; ?>
  <div class="hint" style="margin-top:8px;"><?= $access['failed'] ? $access['failed'] . ' tentativi falliti nelle ultime 24 ore, da ' . $access['networks'] . ($access['networks'] === 1 ? ' indirizzo.' : ' indirizzi.') : 'Nessun tentativo fallito nelle ultime 24 ore.' ?></div>
</div>

<div class="panel" style="max-width:480px;">
  <h2>Cambia password</h2>
  <p class="hint">Le altre sessioni aperte si chiudono.</p>
  <form method="post"><?= Security::csrfField() ?>
    <input type="hidden" name="action" value="change_password">
    <div class="field"><label>Password attuale</label><input type="password" name="current_password" required></div>
    <div class="field"><label>Nuova password</label><input type="password" name="new_password" required minlength="8"></div>
    <div class="field"><label>Conferma nuova password</label><input type="password" name="new_password2" required minlength="8"></div>
    <button class="btn btn-primary" type="submit">Aggiorna password</button>
  </form>
</div>

<?php require __DIR__ . '/partials/footer.php'; ?>
