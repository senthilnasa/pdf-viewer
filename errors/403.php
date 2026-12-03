<?php
/**
 * Custom 403 — Access Forbidden
 *
 * Used as the Apache ErrorDocument and included by Auth::requireRole()
 * (inside a method — hence `global $config`), which may set $errorMessage.
 * Must render even when the app is not installed / the DB is down.
 */
http_response_code(403);

$siteName   = 'PDF Viewer';
$faviconUrl = '';
$logoUrl    = '';
$brandColor = '#4f46e5';
$baseUrl    = '';
$_loggedIn  = false;
try {
    if (!defined('ROOT')) define('ROOT', dirname(__DIR__));
    // Only bootstrap if helpers not already loaded (avoids double-bootstrap when
    // this file is included from Auth::requireRole mid-request)
    if (!function_exists('getSetting') &&
        file_exists(ROOT . '/includes/helpers.php') &&
        file_exists(ROOT . '/config/app.php') &&
        file_exists(ROOT . '/config/database.php')) {
        require_once ROOT . '/includes/Database.php';
        require_once ROOT . '/includes/Auth.php';
        require_once ROOT . '/includes/helpers.php';
        $config = bootstrap();
    }
    if (function_exists('getSetting')) {
        global $config;
        $_c         = is_array($config ?? null) ? $config : [];
        $baseUrl    = rtrim((string)($_c['base_url'] ?? ''), '/');
        $siteName   = (string)getSetting('site_name', $_c['site_name'] ?? 'PDF Viewer');
        $faviconUrl = (string)getSetting('favicon_url', '');
        $brandColor = (string)getSetting('theme_color', '#4f46e5');
        $_prefs     = getSetting('viewer_global_prefs', []);
        $logoUrl    = is_array($_prefs) ? trim((string)($_prefs['header_logo'] ?? '')) : '';
        $_auth      = $GLOBALS['auth'] ?? null;
        $_loggedIn  = is_object($_auth) && method_exists($_auth, 'isLoggedIn') && $_auth->isLoggedIn();
    }
} catch (Throwable $_) {}

if ($baseUrl === '') {
    // Not configured: derive the install path from this request (…/errors/403.php or …/admin/x.php)
    $baseUrl = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/x/y'))), '/');
}
if (!preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $brandColor)) $brandColor = '#4f46e5';
if ($logoUrl !== '' && !preg_match('#^(https?://|/)#i', $logoUrl)) $logoUrl = '';
if ($faviconUrl === '') $faviconUrl = $baseUrl . '/assets/images/favicon.svg';
$_cssVer  = @filemtime(dirname(__DIR__) . '/assets/css/public.css') ?: '';
$_h       = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$homeUrl  = $baseUrl . '/';
$loginUrl = $baseUrl . '/admin/login.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Access denied — <?= $_h($siteName) ?></title>
    <link rel="icon" href="<?= $_h($faviconUrl) ?>">
    <link rel="stylesheet" href="<?= $_h($baseUrl . '/assets/css/public.css' . ($_cssVer ? '?v=' . $_cssVer : '')) ?>">
    <style>:root{--brand:<?= $_h($brandColor) ?>}</style>
</head>
<body class="status-page is-danger">

<header class="site-header">
    <div class="container header-inner">
        <a href="<?= $_h($homeUrl) ?>" class="brand">
            <?php if ($logoUrl): ?>
                <img src="<?= $_h($logoUrl) ?>" alt="" class="brand-logo">
            <?php else: ?>
                <span class="brand-mark"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg></span>
            <?php endif; ?>
            <span class="brand-name"><?= $_h($siteName) ?></span>
        </a>
    </div>
</header>

<main class="status-main">
    <div class="status-card">
        <div class="status-icon">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
        </div>
        <h1 class="status-title">Access denied</h1>
        <p class="status-text">
            <?php if (!empty($errorMessage)): ?>
                <?= $_h($errorMessage) ?>
            <?php else: ?>
                You don’t have permission to view this page. If you think this is a mistake, sign in with another account or contact the administrator.
            <?php endif; ?>
        </p>
        <div class="status-actions">
            <?php if ($_loggedIn): ?>
            <a href="<?= $_h($baseUrl . '/admin/') ?>" class="btn btn-primary">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 5a1 1 0 011-1h4a1 1 0 011 1v5a1 1 0 01-1 1H5a1 1 0 01-1-1V5zm10 0a1 1 0 011-1h4a1 1 0 011 1v2a1 1 0 01-1 1h-4a1 1 0 01-1-1V5zM4 15a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1v-4zm10-3a1 1 0 011-1h4a1 1 0 011 1v7a1 1 0 01-1 1h-4a1 1 0 01-1-1v-7z"/></svg>
                Back to dashboard
            </a>
            <?php else: ?>
            <a href="<?= $_h($loginUrl) ?>" class="btn btn-primary">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 16l-4-4m0 0l4-4m-4 4h14m-5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h7a3 3 0 013 3v1"/></svg>
                Sign in
            </a>
            <?php endif; ?>
            <a href="<?= $_h($homeUrl) ?>" class="btn btn-ghost">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/></svg>
                Browse documents
            </a>
        </div>
    </div>
</main>

<footer class="site-footer">
    <div class="container footer-inner">
        <span>&copy; <?= date('Y') ?> <a href="<?= $_h($homeUrl) ?>"><?= $_h($siteName) ?></a></span>
        <span>Error 403</span>
    </div>
</footer>

</body>
</html>
