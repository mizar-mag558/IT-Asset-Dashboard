<?php
if (!isset($pageTitle)) $pageTitle = 'Dashboard';
$user = currentUser();
$currentPage = basename($_SERVER['PHP_SELF'], '.php');
$scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME']);
$basePath = str_contains($scriptName, '/pages/')
    ? rtrim(dirname(dirname($scriptName)), '/.')
    : rtrim(dirname($scriptName), '/.');

function navLink(string $href, string $icon, string $label, string $current): string {
    $base   = basename($href, '.php');
    $active = ($base === $current || ($current === 'index' && $base === 'dashboard')) ? 'active' : '';
    return '<a href="' . $href . '" id="nav-' . $base . '" class="nav-link ' . $active . '">'
         . '<span class="nav-icon">' . $icon . '</span>'
         . '<span class="nav-label">' . $label . '</span>'
         . '</a>';
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?= h($pageTitle) ?> — IT Asset Dashboard</title>
<link rel="icon" type="image/svg+xml" href="<?= h($basePath) ?>/assets/favicon.svg?v=1">
<link rel="stylesheet" href="<?= h($basePath) ?>/assets/css/style.css?v=1">
<script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.0/dist/chart.umd.min.js"></script>
</head>
<body>

<div class="layout">
  <aside class="sidebar">
    <div class="sidebar-header">
      <div class="brand">
        <img src="<?= h($basePath) ?>/assets/img/logo.png" alt="IT Asset Dashboard" class="brand-logo">
        <div class="brand-text">
          <div class="brand-name">IT Asset Dashboard</div>
          <div class="brand-sub">IT Asset Intelligence</div>
        </div>
      </div>
    </div>

    <nav class="sidebar-nav">
      <div class="nav-section-label">Overview</div>
      <?= navLink($basePath . '/dashboard.php', '▦', 'Dashboard', $currentPage) ?>

      <div class="nav-section-label">Inventory</div>
      <?= navLink($basePath . '/pages/inventory.php', '🗄', 'Stock Inventory', $currentPage) ?>
      <?= navLink($basePath . '/pages/requests.php', '📋', 'HW Requests', $currentPage) ?>

      <div class="nav-section-label">Intelligence</div>
      <?= navLink($basePath . '/pages/analyzer.php', '🤖', 'AI Analyzer', $currentPage) ?>
      <?= navLink($basePath . '/pages/forecast.php', '📈', 'Demand Forecast', $currentPage) ?>
      <?= navLink($basePath . '/pages/orders.php', '🛒', 'Purchase Orders', $currentPage) ?>
      <?php if (($user['role'] ?? '') === 'admin'): ?>
      <div class="nav-section-label">Admin</div>
      <?= navLink($basePath . '/pages/admin-database.php', 'DB', 'Database Viewer', $currentPage) ?>
      <?php endif; ?>
    </nav>

    <div class="sidebar-footer">
      <a href="<?= $basePath ?>/pages/profile.php" class="user-card <?= $currentPage === 'profile' ? 'active' : '' ?>">
        <div class="user-avatar">
          <?php if (!empty($user['avatar_url'])): ?>
            <img src="<?= h($user['avatar_url']) ?>" alt="avatar">
          <?php else: ?>
            <?= strtoupper(mb_substr($user['name'], 0, 1)) ?>
          <?php endif; ?>
        </div>
        <div class="user-info">
          <div class="user-name"><?= h($user['name']) ?></div>
          <div class="user-role"><?= h(ucfirst($user['role'])) ?></div>
        </div>
        <span class="user-settings">⚙</span>
      </a>
      <a href="<?= $basePath ?>/auth/logout.php" class="logout-btn">Sign Out</a>
    </div>
  </aside>

  <main class="main-content">
    <div class="topbar">
      <div class="topbar-left">
        <h1 class="page-title"><?= h($pageTitle) ?></h1>
      </div>
      <div class="topbar-right" style="display:flex;align-items:center;gap:10px">
        <button id="tour-btn-help" class="tour-help-btn" title="Open guided tour">?</button>
        <span class="date-badge"><?= date('D, M j Y') ?></span>
      </div>
    </div>
    <div class="content-area">
