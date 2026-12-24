<?php
/** @var string $activeNav */
/** @var string $pageTitle */
$appName = Config::get()['app_name'] ?? 'ORBITALEYE';
$serviceOk = (new PythonServiceClient())->health();
$unreadAlerts = Alert::unreadCount();
$scheduleErrors = ScheduledDownload::errorCount();
$schedulesStalled = ScheduledDownload::stalledSince() !== null;
$pendingPublications = Publication::pendingCount();
$custodyProblems = Custody::problems();
?>
<div class="mobile-topbar">
  <button type="button" class="hamburger-btn" id="hamburger-btn" aria-label="Apri il menu" aria-expanded="false">☰</button>
  <div class="logo">◈ <?= e($appName) ?></div>
</div>
<div class="sidebar-backdrop" id="sidebar-backdrop"></div>
<div class="app-shell">
  <aside class="sidebar" id="app-sidebar">
    <div class="brand">
      <div class="logo">◈ <?= e($appName) ?></div>
      <div class="tagline">Satellite Change Intelligence</div>
    </div>
    <nav class="nav">
      <a href="index.php" class="<?= $activeNav === 'dashboard' ? 'active' : '' ?>"><span class="icon">▣</span> Dashboard</a>
      <a href="new_study.php" class="<?= $activeNav === 'new_study' ? 'active' : '' ?>"><span class="icon">✚</span> Nuovo Studio</a>
      <a href="library.php" class="<?= $activeNav === 'library' ? 'active' : '' ?>"><span class="icon">▤</span> Libreria</a>
      <a href="alerts.php" class="<?= $activeNav === 'alerts' ? 'active' : '' ?>">
        <span class="icon">🔔</span> Alert
        <?php if ($unreadAlerts > 0): ?><span class="badge badge-amber" style="margin-left:6px;"><?= $unreadAlerts ?></span><?php endif; ?>
      </a>
      <a href="schedules.php" class="<?= $activeNav === 'schedules' ? 'active' : '' ?>">
        <span class="icon">⏱</span> Pianificazioni
        <?php if ($scheduleErrors > 0): ?><span class="badge" style="margin-left:6px; color:var(--danger);" title="Pianificazioni attive con l'ultimo controllo in errore"><?= $scheduleErrors ?></span><?php endif; ?>
        <?php if ($schedulesStalled): ?><span class="badge" style="margin-left:6px; color:var(--danger);" title="Il controllo automatico non gira da più di un giorno">fermo</span><?php endif; ?>
      </a>
      <a href="publications.php" class="<?= $activeNav === 'publications' ? 'active' : '' ?>">
        <span class="icon">📤</span> Pubblicazioni
        <?php if ($pendingPublications > 0): ?><span class="badge badge-amber" style="margin-left:6px;" title="In attesa di revisione"><?= $pendingPublications ?></span><?php endif; ?>
      </a>
      <a href="quality.php" class="<?= $activeNav === 'quality' ? 'active' : '' ?>"><span class="icon">🎯</span> Qualità rilevamento</a>
      <a href="custody.php" class="<?= $activeNav === 'custody' ? 'active' : '' ?>">
        <span class="icon">🔏</span> Registro
        <?php if ($custodyProblems > 0): ?><span class="badge" style="margin-left:6px; color:var(--danger);" title="File alterati o mancanti"><?= $custodyProblems ?></span><?php endif; ?>
      </a>
      <a href="settings.php" class="<?= $activeNav === 'settings' ? 'active' : '' ?>"><span class="icon">⚙</span> Impostazioni</a>
    </nav>
    <div class="sidebar-footer">
      <div><span class="status-dot <?= $serviceOk ? 'ok' : 'bad' ?>"></span>Analysis Engine <?= $serviceOk ? 'ONLINE' : 'OFFLINE' ?></div>
      <div style="margin-top:8px;"><?= e($_SESSION['username'] ?? '') ?> · <form method="post" action="logout.php" style="display:inline; margin:0;"><?= Security::csrfField() ?><button type="submit" class="link-btn">esci</button></form></div>
    </div>
  </aside>
  <main class="main">
    <div class="topbar">
      <div>
        <h1><?= e($pageTitle ?? '') ?></h1>
      </div>
    </div>
