<?php
/**
 * Share link password entry form
 * Variables available: $siteName, $token, $slug, $sharePassError, $config
 */
$_baseUrl    = rtrim((string)($config['base_url'] ?? ''), '/');
$_formAction = $_baseUrl . '/pdf/' . rawurlencode((string)$slug) . '?token=' . urlencode((string)$token);
$_prefs      = getSetting('viewer_global_prefs', []);
$_logoUrl    = is_array($_prefs) ? trim((string)($_prefs['header_logo'] ?? '')) : '';
if ($_logoUrl !== '' && !preg_match('#^(https?://|/)#i', $_logoUrl)) $_logoUrl = '';
$_brandColor = (string)getSetting('theme_color', '#4f46e5');
if (!preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $_brandColor)) $_brandColor = '#4f46e5';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>Password Required — <?= e($siteName) ?></title>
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
<body class="status-page">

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
    <div class="status-card is-boxed">
        <div class="status-icon is-solid">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
        </div>

        <h1 class="status-title">Password Required</h1>
        <p class="status-text">This document is password-protected. Enter the password you were given to continue.</p>

        <form method="POST" action="<?= e($_formAction) ?>" class="status-form">
            <?php if (!empty($sharePassError)): ?>
            <div class="alert alert-error" role="alert">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4m0 4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                <span><?= e($sharePassError) ?></span>
            </div>
            <?php endif; ?>

            <label class="field-label" for="share_pass">Password</label>
            <div class="input-wrap">
                <input type="password" name="share_pass" id="share_pass" class="input"
                       placeholder="Enter password…" required autofocus
                       autocomplete="current-password"<?= !empty($sharePassError) ? ' aria-invalid="true"' : '' ?>>
                <button type="button" class="toggle-vis" aria-label="Show password" aria-pressed="false" onclick="
                    var i=document.getElementById('share_pass'), show=i.type==='password';
                    i.type=show?'text':'password';
                    this.setAttribute('aria-pressed', show);
                    this.setAttribute('aria-label', show?'Hide password':'Show password');
                    i.focus();
                ">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                </button>
            </div>
            <button type="submit" class="btn btn-primary btn-block">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 11V7a4 4 0 118 0m-4 8v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2z"/></svg>
                Unlock document
            </button>
        </form>

        <p class="status-note">Don’t have the password? Ask the person who shared this link.</p>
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
