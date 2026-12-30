<?php
/** @var string $pageTitle */
$appName = Config::get()['app_name'] ?? 'ORBITALEYE';
?>
<!doctype html>
<html lang="it">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($pageTitle ?? 'Dashboard') ?> · <?= e($appName) ?></title>
<meta name="csrf-token" content="<?= e(Security::csrfToken()) ?>">
<link rel="stylesheet" href="assets/css/style.css?v=<?= @filemtime(__DIR__ . '/../assets/css/style.css') ?: time() ?>">
<?= page_scripts('js/security.js', 'js/request.js', 'js/gestures.js') ?>
</head>
<body>
<div class="scanline-overlay"></div>
