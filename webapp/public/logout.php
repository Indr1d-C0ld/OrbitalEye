<?php
require __DIR__ . '/../src/bootstrap.php';
// Solo via POST (vedi il modulo in partials/nav.php): un link GET permetteva
// a qualunque altro sito di disconnettere l'analista.
// Con la sessione già scaduta non c'è niente da chiudere: index.php porta al login.
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !Auth::check()) {
    header('Location: index.php');
    exit;
}
Security::requireCsrf(false);
Auth::logout();
header('Location: login.php');
