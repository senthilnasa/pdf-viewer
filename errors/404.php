<?php
/**
 * Custom 404 — Page Not Found
 *
 * Used as the Apache ErrorDocument and included by viewer/index.php for
 * unknown slugs (which may set $errorMessage — plain text, escaped here).
 * Must render even when the app is not installed / the DB is down.
 */
http_response_code(404);

$siteName   = 'PDF Viewer';
$faviconUrl = '';
$logoUrl    = '';
$brandColor = '#4f46e5';
$baseUrl    = '';
try {
    if (!defined('ROOT')) define('ROOT', dirname(__DIR__));
    // Only bootstrap when nothing has yet (viewer/index.php already did).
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
    }
} catch (Throwable $_) {}

if ($baseUrl === '') {
    // Not configured: derive the install path from this request (…/errors/404.php or …/viewer/index.php)
    $baseUrl = rtrim(str_replace('\\', '/', dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/x/y'))), '/');
}
if (!preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $brandColor)) $brandColor = '#4f46e5';
if ($logoUrl !== '' && !preg_match('#^(https?://|/)#i', $logoUrl)) $logoUrl = '';
if ($faviconUrl === '') $faviconUrl = $baseUrl . '/assets/images/favicon.svg';
$_cssVer = @filemtime(dirname(__DIR__) . '/assets/css/public.css') ?: '';
$_h      = static fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$homeUrl = $baseUrl . '/';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Page not found — <?= $_h($siteName) ?></title>
    <link rel="icon" href="<?= $_h($faviconUrl) ?>">
    <link rel="stylesheet" href="<?= $_h($baseUrl . '/assets/css/public.css' . ($_cssVer ? '?v=' . $_cssVer : '')) ?>">
    <style>:root{--brand:<?= $_h($brandColor) ?>}</style>
</head>
<body class="status-page">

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
        <div class="status-code" aria-hidden="true">404</div>
        <h1 class="status-title">Page not found</h1>
        <p class="status-text">
            <?php if (!empty($errorMessage)): ?>
                <?= $_h($errorMessage) ?>
            <?php else: ?>
                The page you’re looking for doesn’t exist, may have been moved, or the link might be mistyped.
            <?php endif; ?>
        </p>
        <div class="status-actions">
            <a href="<?= $_h($homeUrl) ?>" class="btn btn-primary">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/></svg>
                Browse documents
            </a>
            <button type="button" onclick="history.length > 1 ? history.back() : (location.href = <?= $_h(json_encode($homeUrl, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>)" class="btn btn-ghost">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18"/></svg>
                Go back
            </button>
        </div>
    </div>
</main>

<footer class="site-footer">
    <div class="container footer-inner">
        <span>&copy; <?= date('Y') ?> <a href="<?= $_h($homeUrl) ?>"><?= $_h($siteName) ?></a></span>
        <span>Error 404</span>
    </div>
</footer>

</body>
</html>
