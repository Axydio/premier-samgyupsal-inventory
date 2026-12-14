<?php
declare(strict_types=1);

require dirname(__DIR__) . '/app/bootstrap.php';

use App\Middleware\Auth;
use App\Services\Response;

Response::securityHeaders();
header('Cache-Control: no-store');

try {
    $user = Auth::user();
    $csrf = $user ? Auth::csrfToken() : '';
} catch (Throwable $e) {
    error_log('[premier] dashboard: ' . $e->getMessage());
    http_response_code(503);
    echo '<!doctype html><meta charset="utf-8"><title>Unavailable</title><p style="font-family:sans-serif;padding:40px">The database is temporarily unavailable. Please try again shortly.</p>';
    exit;
}
if (!$user) {
    header('Location: /');
    exit;
}
$owner = $user['role'] === 'owner';
$h = static fn (string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#a72e28">
  <meta name="robots" content="noindex">
  <title>Inventory Dashboard | Premier Samgyupsal</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;600;700&family=Manrope:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="icon" href="/assets/images/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/assets/css/style.css">
</head>
<body class="dashboard-page" data-name="<?= $h($user['name']) ?>" data-username="<?= $h($user['username']) ?>" data-role="<?= $h($user['role']) ?>" data-csrf="<?= $h($csrf) ?>">
  <a class="skip-link" href="#view-container">Skip to content</a>
  <div class="dashboard-shell">
    <aside class="sidebar" id="sidebar">
      <a class="brand sidebar-brand" href="/"><span class="brand-mark">PS</span><span>PREMIER <b>SAMGYUPSAL</b></span></a>
      <p class="sidebar-label">WORKSPACE</p>
      <nav class="sidebar-nav" aria-label="Dashboard navigation">
        <button class="nav-item active" data-view="overview"><span>⌂</span>Overview</button>
        <button class="nav-item" data-view="inventory"><span>▦</span>Stock management</button>
        <button class="nav-item" data-view="transactions"><span>↕</span>Stock in / out</button>
        <button class="nav-item" data-view="alerts"><span>⌁</span>Low-stock alerts <b class="nav-count" id="alert-count">0</b></button>
        <button class="nav-item" data-view="expiry"><span>◷</span>Expiry monitoring <b class="nav-count" id="expiry-count" hidden>0</b></button>
<?php if ($owner): ?>
        <p class="sidebar-label owner-nav-label">MANAGEMENT</p>
        <button class="nav-item owner-only" data-view="reports"><span>▤</span>Reports</button>
        <button class="nav-item owner-only" data-view="users"><span>♙</span>User accounts</button>
        <button class="nav-item owner-only" data-view="settings"><span>⚙</span>Settings</button>
<?php endif; ?>
      </nav>
      <div class="sidebar-bottom"><div class="sidebar-tip"><span>✦</span><b>Good stock habits</b><p>Record deliveries and usage as they happen to keep counts accurate.</p></div><a class="sidebar-home" href="/">← Back to home</a></div>
    </aside>
    <main class="dashboard-main">
      <header class="dash-topbar"><button class="mobile-menu" id="mobile-menu" aria-label="Toggle navigation" aria-expanded="false" aria-controls="sidebar">☰</button><div class="breadcrumb">Premier Samgyupsal <span>/</span> <b id="page-breadcrumb">Overview</b></div><div class="topbar-right"><span class="today-date" id="today-date"></span><span class="user-avatar" id="user-avatar"><?= $h(mb_strtoupper(mb_substr($user['name'], 0, 1))) ?></span><button class="user-identity" id="account-button" title="Account settings"><b id="user-name"><?= $h($user['name']) ?></b><small id="user-role"><?= $owner ? 'Owner' : 'Staff' ?></small></button><button class="logout-button" id="logout-button" title="Log out" aria-label="Log out">↪</button></div></header>
      <section id="view-container" class="view-container" aria-live="polite" tabindex="-1"></section>
    </main>
  </div>
  <div class="toast-region" id="toast-region" aria-live="polite" aria-atomic="true"></div>
  <div id="modal-root"></div>
  <script src="/assets/js/api.js"></script>
  <script src="/assets/js/dashboard.js"></script>
</body>
</html>
