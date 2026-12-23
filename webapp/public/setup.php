<?php
require __DIR__ . '/../src/bootstrap.php';

if (Auth::hasAnyUser()) {
    header('Location: login.php');
    exit;
}

$error = null;

if (FirstRun::code() === '') {
    http_response_code(500);
    error_log('OrbitalEye: impossibile scrivere ' . FirstRun::codeFile());
    $error = 'Il server non riesce a scrivere il codice di installazione in webapp/data: controlla i permessi (fix_permissions.sh).';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Security::requireCsrf(false);
    $username = trim($_POST['username'] ?? '');
    $password = $_POST['password'] ?? '';
    $password2 = $_POST['password2'] ?? '';

    // Il codice giusto passa sempre: 64 bit non si indovinano, e il freno ai
    // tentativi altrui non deve fermare chi sta installando.
    if (!FirstRun::codeValid((string) ($_POST['code'] ?? ''))) {
        $error = LoginGuard::begin(Security::clientNetwork()) === null
            ? 'Troppi codici sbagliati: riprova più tardi.' : 'Codice di installazione sbagliato.';
    } elseif (strlen($username) < 3) {
        $error = 'Username troppo corto (minimo 3 caratteri).';
    } elseif (strlen($password) < 8) {
        $error = 'La password deve avere almeno 8 caratteri.';
    } elseif ($password !== $password2) {
        $error = 'Le due password non coincidono.';
    } elseif (!FirstRun::createAccount($username, $password)) {
        $error = 'Un account esiste già: accedi con quello.';
    } else {
        Auth::attempt($username, $password);
        header('Location: index.php');
        exit;
    }
}

$pageTitle = 'Setup iniziale';
require __DIR__ . '/partials/head.php';
?>
<div class="auth-wrap">
  <div class="auth-box">
    <div class="logo">◈ ORBITALEYE</div>
    <div class="sub">Configurazione account operatore</div>
    <?php if ($error): ?><div class="alert alert-error"><?= e($error) ?></div><?php endif; ?>
    <form method="post"><?= Security::csrfField() ?>
      <div class="field">
        <label>Codice di installazione</label>
        <input type="text" name="code" required autofocus autocomplete="off" spellcheck="false">
        <div class="hint">È sul server, nel file <code class="k">webapp/data/<?= e(basename(FirstRun::codeFile())) ?></code> (<code class="k">sudo cat</code>). Dimostra che sei tu ad averlo installato.</div>
      </div>
      <div class="field">
        <label>Username</label>
        <input type="text" name="username" required>
      </div>
      <div class="field">
        <label>Password</label>
        <input type="password" name="password" required minlength="8">
      </div>
      <div class="field">
        <label>Conferma password</label>
        <input type="password" name="password2" required minlength="8">
      </div>
      <button class="btn btn-primary" type="submit" style="width:100%;">Crea account e accedi</button>
    </form>
  </div>
</div>
<?php require __DIR__ . '/partials/footer_bare.php'; ?>
