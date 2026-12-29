<?php
// Accesso, sessione, primo account, intestazioni.

function sec_clear(): void
{
    Database::get()->exec('DELETE FROM login_attempts');
}

/** $n tentativi falliti dalla rete $net, uno ogni $step secondi a partire da $t. */
function sec_fail(string $net, int $n, int $t, int $step = 1): int
{
    for ($i = 0; $i < $n; $i++) {
        assert_true(LoginGuard::begin($net, $t + $i * $step) !== null, "tentativo $i rifiutato");
    }
    return $t + ($n - 1) * $step;
}

test('accesso: dopo 8 errori la stessa rete aspetta, le altre no', function () {
    sec_clear();
    $last = sec_fail('10.0.0.1', 8, 1_000_000);
    assert_same(300, LoginGuard::wait('10.0.0.1', $last));
    assert_same(null, LoginGuard::begin('10.0.0.1', $last + 299));
    assert_same(0, LoginGuard::wait('10.0.0.2', $last));
    // Finita l'attesa si riprova, un errore per volta.
    assert_true(LoginGuard::begin('10.0.0.1', $last + 300) !== null);
    assert_same(300, LoginGuard::wait('10.0.0.1', $last + 300));
});

test('accesso: l\'attesa raddoppia fino a un\'ora e non è infinita', function () {
    sec_clear();
    $t = 1_000_000;
    $waits = [];
    for ($i = 1; $i <= 48; $i++) {
        assert_true(LoginGuard::begin('10.0.0.1', $t) !== null, "tentativo $i");
        $w = LoginGuard::wait('10.0.0.1', $t);
        if ($i % 8 === 0) {
            $waits[] = $w;
        }
        $t += max(1, $w);
    }
    assert_same([300, 600, 1200, 2400, 3600, 3600], $waits);
});

test('accesso: un accesso riuscito azzera il conteggio della sua rete', function () {
    sec_clear();
    $t = sec_fail('10.0.0.1', 7, 1_000_000);
    LoginGuard::succeeded(LoginGuard::begin('10.0.0.1', $t + 1));
    sec_fail('10.0.0.1', 7, $t + 2);
    assert_same(0, LoginGuard::wait('10.0.0.1', $t + 9));
});

test('accesso: un attacco da molte reti ferma quelle sconosciute, non l\'operatore', function () {
    sec_clear();
    LoginGuard::succeeded(LoginGuard::begin('192.168.1.5', 999_000));
    for ($i = 0; $i < 40; $i++) {
        sec_fail("10.0.$i.1", 1, 1_000_000 + $i);
    }
    assert_same(null, LoginGuard::begin('10.9.9.9', 1_000_050));
    assert_true(LoginGuard::begin('192.168.1.5', 1_000_050) !== null, 'operatore chiuso fuori');
    assert_same(0, LoginGuard::wait('10.9.9.9', 1_000_001 + 3600));
});

test('accesso: un browser già usato entra anche da una rete nuova durante un attacco, ma si conta', function () {
    sec_clear();
    $user = api_user();
    $before = $_COOKIE;
    try {
        $_COOKIE = [];
        $_COOKIE[KnownBrowser::COOKIE] = KnownBrowser::remember($user);
        $source = LoginGuard::source();
        assert_true(str_starts_with($source, 'browser:'), $source);
        $now = time();
        for ($i = 0; $i < 40; $i++) {
            sec_fail("10.0.$i.1", 1, $now + $i);
        }
        assert_same(null, LoginGuard::begin('10.9.9.9', $now + 50), 'una rete sconosciuta deve aspettare');
        $attempt = LoginGuard::begin($source, $now + 50);
        assert_true($attempt !== null, 'il browser noto è chiuso fuori');
        // Entrato: la sua rete adesso è conosciuta, e nel registro c'è quella.
        LoginGuard::succeeded($attempt, '10.9.9.9');
        assert_true(LoginGuard::begin('10.9.9.9', $now + 51) !== null);
        assert_same('10.9.9.9', LoginGuard::summary(1)['logins'][0]['network']);
        // Non è una scappatoia: otto errori e aspetta anche lui.
        sec_fail($source, 8, $now + 60);
        assert_same(null, LoginGuard::begin($source, $now + 70));
        // Cambiata la password, o inventato il valore, non è più nessuno.
        Database::get()->prepare('UPDATE users SET password_hash = :p WHERE id = :id')->execute([':p' => 'altro', ':id' => $user['id']]);
        assert_same(null, KnownBrowser::current());
        $_COOKIE[KnownBrowser::COOKIE] = str_repeat('a', 64);
        assert_same(null, KnownBrowser::current());
    } finally {
        $_COOKIE = $before;
        sec_clear();
    }
});

test('esportazioni: solo dalle proprie pagine, perché lasciano una riga nel registro', function () {
    $ok = fn(?string $site, ?string $dest) => Security::exportAllowed(array_filter(['HTTP_SEC_FETCH_SITE' => $site, 'HTTP_SEC_FETCH_DEST' => $dest]));
    // Un link della pagina, una fetch, l'indirizzo digitato, un'app o un browser vecchio.
    assert_same([true, true, true, true], [$ok('same-origin', 'document'), $ok('same-origin', 'empty'), $ok('none', 'document'), $ok(null, null)]);
    assert_same([false, false, false, false], [$ok('cross-site', 'document'), $ok('same-site', 'document'), $ok('same-origin', 'image'), $ok('same-origin', 'iframe')]);
    $files = array_merge(glob(__DIR__ . '/../public/export_*.php'), glob(__DIR__ . '/../public/api/export_*.php'));
    assert_true(count($files) >= 5);
    foreach ($files as $f) {
        assert_true(str_contains((string) file_get_contents($f), "Auth::requireLogin();\nSecurity::requireExportAllowed();\n"), basename($f));
    }
});

test('accesso: tentativi con credenziali giuste e sbagliate, e registro degli accessi', function () {
    sec_clear();
    Database::get()->exec('DELETE FROM users');
    assert_true(FirstRun::createAccount('analista', 'una-password-lunga'));
    assert_true(Auth::verify('analista', 'una-password-lunga'));
    assert_true(!Auth::verify('analista', 'sbagliata') && !Auth::verify('nessuno', 'x'));
    LoginGuard::succeeded(LoginGuard::begin('192.168.1.5'));
    LoginGuard::begin('10.0.0.1');
    LoginGuard::begin('10.0.0.1');
    $s = LoginGuard::summary();
    assert_same([1, '192.168.1.5', 2, 1], [count($s['logins']), $s['logins'][0]['network'], $s['failed'], $s['networks']]);
});

test('primo account: uno solo, e il codice di installazione si usa una volta', function () {
    Database::get()->exec('DELETE FROM users');
    $code = FirstRun::code();
    assert_true((bool) preg_match('/^([0-9A-F]{4}-){3}[0-9A-F]{4}$/', $code), "codice: $code");
    assert_same($code, FirstRun::code());
    assert_same('0640', substr(sprintf('%o', fileperms(FirstRun::codeFile())), -4));
    assert_true(FirstRun::codeValid(' ' . strtolower(str_replace('-', '', $code)) . ' '));
    assert_true(!FirstRun::codeValid('') && !FirstRun::codeValid('0000-0000-0000-0000'));
    assert_true(FirstRun::createAccount('primo', 'password-1'));
    assert_true(!FirstRun::createAccount('secondo', 'password-2'), 'creato un secondo account');
    assert_same(['primo'], Database::get()->query('SELECT username FROM users')->fetchAll(PDO::FETCH_COLUMN));
    assert_true(!file_exists(FirstRun::codeFile()), 'codice ancora valido dopo l\'uso');
});

test('sessione: vale solo quella aperta da OrbitalEye e con la password attuale', function () {
    $user = Database::get()->query('SELECT * FROM users')->fetch();
    $print = new ReflectionMethod(Auth::class, 'fingerprint');
    // Sessione di un'altra applicazione PHP dello stesso server.
    $_SESSION = ['user_id' => $user['id'], 'username' => 'ospite'];
    assert_true(!Auth::check(), 'accettata la sessione di un\'altra applicazione');
    $_SESSION = ['user_id' => $user['id'], 'username' => 'primo', 'oe_auth' => $print->invoke(null, $user)];
    assert_true(Auth::check());
    $_SESSION['oe_auth'] = ['non', 'una', 'stringa'];
    assert_true(!Auth::check());
    $_SESSION['oe_auth'] = $print->invoke(null, $user);
    Auth::changePassword((int) $user['id'], 'password-nuova');
    assert_true(!Auth::check(), 'la sessione vecchia vale ancora dopo il cambio password');
    $_SESSION = [];
});

test('database perso: un\'installazione con riprese non riparte vuota', function () {
    $root = Config::storageRoot() . '/../perso';
    @mkdir("$root/raw", 0777, true);
    file_put_contents("$root/raw/.gitkeep", '');
    assert_true(!FirstRun::databaseLost("$root/manca.sqlite", $root), 'installazione nuova scambiata per vecchia');
    file_put_contents("$root/raw/ripresa.jpg", 'x');
    assert_true(FirstRun::databaseLost("$root/manca.sqlite", $root));
    file_put_contents("$root/vuoto.sqlite", '');
    assert_true(FirstRun::databaseLost("$root/vuoto.sqlite", $root), 'file vuoto preso per buono');
    file_put_contents("$root/c-e.sqlite", 'SQLite format 3');
    assert_true(!FirstRun::databaseLost("$root/c-e.sqlite", $root));
});

test('database perso: anche un file vuoto ferma l\'avvio, senza crearne uno nuovo', function () {
    $pdo = new ReflectionProperty(Database::class, 'pdo');
    $config = new ReflectionProperty(Config::class, 'values');
    [$oldPdo, $oldConfig] = [$pdo->getValue(), $config->getValue()];
    $root = Config::storageRoot() . '/../perso';
    file_put_contents("$root/azzerato.sqlite", '');
    try {
        $pdo->setValue(null, null);
        $config->setValue(null, ['db_path' => "$root/azzerato.sqlite", 'storage_root' => $root] + $oldConfig);
        $message = '';
        try {
            Database::get();
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        clearstatcache();
        assert_true(str_contains($message, 'installazione già in uso'), "avviato: $message");
        assert_same(0, filesize("$root/azzerato.sqlite"));
    } finally {
        $pdo->setValue(null, $oldPdo);
        $config->setValue(null, $oldConfig);
    }
});

test('cookie: percorso della sola installazione', function () {
    assert_same('/orbitaleye/', Security::cookiePath('/orbitaleye/study.php'));
    assert_same('/orbitaleye/', Security::cookiePath('/orbitaleye/api/jobs.php'));
    assert_same('/', Security::cookiePath('/index.php'));
    assert_same('/', Security::cookiePath('/api/jobs.php'));
});

test('rete di provenienza: IPv4, IPv6 per /64, IPv4 scritto come IPv6', function () {
    assert_same('192.168.1.5', Security::clientNetwork('192.168.1.5'));
    assert_same('192.168.1.5', Security::clientNetwork('::ffff:192.168.1.5'));
    assert_same('2001:db8:1:2::/64', Security::clientNetwork('2001:db8:1:2:aaaa:bbbb:cccc:dddd'));
    assert_same('sconosciuta', Security::clientNetwork('non-un-indirizzo'));
});

test('token: serve quello della sessione, dall\'intestazione o dal modulo', function () {
    $_SESSION = [];
    assert_true(!Security::csrfValid(), 'valido senza token in sessione');
    $token = Security::csrfToken();
    foreach ([['', '', false], [$token, '', true], ['', $token, true], ['altro', $token, false], ['', ['x'], false]] as [$header, $field, $expected]) {
        unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['_csrf']);
        if ($header !== '') {
            $_SERVER['HTTP_X_CSRF_TOKEN'] = $header;
        }
        if ($field !== '') {
            $_POST['_csrf'] = $field;
        }
        assert_same($expected, Security::csrfValid());
    }
    unset($_SERVER['HTTP_X_CSRF_TOKEN'], $_POST['_csrf']);
    $_SESSION = [];
});

test('pagine: ogni script ha il nonce, ogni modulo il token, nessun gestore inline, nessun font esterno', function () {
    $public = __DIR__ . '/../public';
    foreach (array_merge(glob("$public/*.php"), glob("$public/partials/*.php")) as $f) {
        $s = (string) file_get_contents($f);
        $name = basename($f);
        preg_match_all('/<script\b[^\n]*/', $s, $m);
        foreach ($m[0] as $tag) {
            assert_true(str_starts_with($tag, '<script nonce="<?= Security::nonce() ?>"'), "$name: $tag");
        }
        assert_same(preg_match_all('/<form\b[^\n]*method="post"/', $s), substr_count($s, 'Security::csrfField()'), "$name: moduli senza token");
        assert_true(!preg_match('/<[a-z][^>\n]*\son[a-z]+=/i', $s), "$name: gestore di eventi inline");
        assert_true(!str_contains($s, 'fonts.g'), "$name: font esterni");
    }
});

test('api: ogni endpoint passa da requireLogin prima di fare altro', function () {
    foreach (glob(__DIR__ . '/../public/api/*.php') as $f) {
        if (basename($f) === 'token.php') {
            continue; // è l'accesso delle app: vedi ApiTest
        }
        assert_true((bool) preg_match('/^<\?php\s+(\/\*.*?\*\/\s+|\/\/[^\n]*\n)*require __DIR__ \. \'\/\.\.\/\.\.\/src\/bootstrap\.php\';\s+Auth::requireLogin\(\);/s', (string) file_get_contents($f)), basename($f));
    }
});

test('impostazioni: un segreto non riscritto resta, e si toglie solo con la casella', function () {
    AppSettings::set('esri_api_key', 'segreta');
    assert_same('segreta', AppSettings::secretFromForm('esri_api_key', ['esri_api_key' => '  ']));
    assert_same('nuova', AppSettings::secretFromForm('esri_api_key', ['esri_api_key' => ' nuova ']));
    assert_same('', AppSettings::secretFromForm('esri_api_key', ['esri_api_key' => '', 'esri_api_key_remove' => '1']));
    AppSettings::set('esri_api_key', '');
    // Nessun valore segreto finisce nella pagina.
    $page = (string) file_get_contents(__DIR__ . '/../public/settings.php');
    foreach (['sentinelhub_client_secret', 'esri_api_key', 'telegram_bot_token'] as $key) {
        assert_true(!str_contains($page, "e(\$settings['$key'])"), $key);
    }
});

test('miniature: ridotte, in cache, e originale quando non serve', function () {
    if (!function_exists('imagecreatetruecolor')) {
        return;
    }
    $full = Config::storageRoot() . '/raw/grande.jpg';
    $img = imagecreatetruecolor(1200, 800);
    imagejpeg($img, $full);
    $thumb = Thumbnail::for($full);
    assert_true($thumb !== null && is_file($thumb), 'miniatura non creata');
    assert_same([480, 320], array_slice(getimagesize($thumb), 0, 2));
    assert_same('2770', substr(sprintf('%o', fileperms(dirname($thumb))), -4), 'il cron non potrebbe ripulirla');
    assert_same($thumb, Thumbnail::for($full));
    $small = Config::storageRoot() . '/raw/piccola.png';
    imagepng(imagecreatetruecolor(300, 200), $small);
    assert_same(null, Thumbnail::for($small));
    file_put_contents(Config::storageRoot() . '/raw/rotta.jpg', 'non è un\'immagine');
    assert_same(null, Thumbnail::for(Config::storageRoot() . '/raw/rotta.jpg'));
    array_map('unlink', [$full, $small, Config::storageRoot() . '/raw/rotta.jpg']);
});

test('in chiaro da un altro computer: si passa da HTTPS solo se il sito ne ha uno', function () {
    $before = $_SERVER;
    $url = 'https://esempio.org/orbitaleye/';
    try {
        unset($_SERVER['HTTPS'], $_SERVER['SERVER_PORT']);
        $lan = ['REMOTE_ADDR' => '192.168.1.20'];
        assert_same(true, Security::mustUseHttps($lan, $url));
        assert_same([false, false, false], [Security::mustUseHttps($lan, null), Security::mustUseHttps($lan, ''), Security::mustUseHttps($lan, 'http://esempio.org/')]);
        assert_same([false, false], [Security::mustUseHttps(['REMOTE_ADDR' => '127.0.0.1'], $url), Security::mustUseHttps(['REMOTE_ADDR' => '::1'], $url)], 'sonde e proxy locali');
        $_SERVER['HTTPS'] = 'on';
        assert_same(false, Security::mustUseHttps($lan, $url));
    } finally {
        $_SERVER = $before;
    }
});

test('HSTS: solo se richiesto, e solo in HTTPS', function () {
    $before = [$_SERVER, Config::get()];
    try {
        unset($_SERVER['SERVER_PORT']);
        $_SERVER['HTTPS'] = 'on';
        assert_true(!isset(Security::headers()['Strict-Transport-Security']), 'riguarda tutto il dominio: non si attiva da solo');
        Config::set(['hsts_max_age' => 86400] + $before[1]);
        assert_same('max-age=86400', Security::headers()['Strict-Transport-Security']);
        unset($_SERVER['HTTPS']);
        assert_true(!isset(Security::headers()['Strict-Transport-Security']));
    } finally {
        $_SERVER = $before[0];
        Config::set($before[1]);
    }
});
