<?php
/**
 * Share link error page (invalid / expired / limit reached)
 * Variables available: $siteName, $config, $shareErrorReason (optional)
 */
$_baseUrl    = rtrim((string)($config['base_url'] ?? ''), '/');
$_prefs      = getSetting('viewer_global_prefs', []);
$_logoUrl    = is_array($_prefs) ? trim((string)($_prefs['header_logo'] ?? '')) : '';
if ($_logoUrl !== '' && !preg_match('#^(https?://|/)#i', $_logoUrl)) $_logoUrl = '';
$_brandColor = (string)getSetting('theme_color', '#4f46e5');
if (!preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $_brandColor)) $_brandColor = '#4f46e5';

[$_errTitle, $_errText] = match ($shareErrorReason ?? null) {
    'expired'       => ['This link has expired', 'The share link you followed is no longer active. Ask the document owner for a new link.'],
    'limit_reached' => ['View limit reached', 'This share link has been opened the maximum number of times. Ask the document owner for a new link.'],
    'not_found'     => ['Link not found', 'This share link is invalid or has been revoked. Ask the document owner for a new link.'],
    default         => ['Link unavailable', 'This share link is invalid, has expired, or has reached its view limit. Ask the document owner for a new link.'],
};
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Link Unavailable — <?= e($siteName) ?></title>
    <?php
    try {
        if (file_exists(ROOT . '/admin/partials/head-meta.php')) {
            require ROOT . '/admin/partials/head-meta.php';
        }
    } catch (Throwable $_) {}
    ?>
    <link rel="stylesheet" href="<?= e($_baseUrl . '/' . asset('assets/css/public.css')) ?>">
    <style>:root{--brand:<?= e($_brandColor) ?>}</style>
</head>
<body class="status-page is-danger">

<header class="site-header">
    <div class="container header-inner">
        <a href="<?= e($_baseUrl) ?>/" class="brand">
            <?php if ($_logoUrl): ?>
                <img src="<?= e($_logoUrl) ?>" alt="" class="brand-logo">
            <?php else: ?>
                <span class="brand-mark"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg></span>
            <?php endif; ?>
            <span class="brand-name"><?= e($siteName) ?></span>
        </a>
    </div>
</header>

<main class="status-main">
    <div class="status-card">
        <div class="status-icon">
            <?php if (($shareErrorReason ?? null) === 'expired'): ?>
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            <?php else: ?>
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1M4 4l16 16"/></svg>
            <?php endif; ?>
        </div>
        <h1 class="status-title"><?= e($_errTitle) ?></h1>
        <p class="status-text"><?= e($_errText) ?></p>
        <div class="status-actions">
            <a href="<?= e($_baseUrl) ?>/" class="btn btn-primary">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 11H5m14 0a2 2 0 012 2v6a2 2 0 01-2 2H5a2 2 0 01-2-2v-6a2 2 0 012-2m14 0V9a2 2 0 00-2-2M5 11V9a2 2 0 012-2m0 0V5a2 2 0 012-2h6a2 2 0 012 2v2M7 7h10"/></svg>
                Browse documents
            </a>
        </div>
    </div>
</main>

<footer class="site-footer">
    <div class="container footer-inner">
        <span>&copy; <?= date('Y') ?> <a href="<?= e($_baseUrl) ?>/"><?= e($siteName) ?></a></span>
        <span>Secure document link</span>
    </div>
</footer>

</body>
</html>
