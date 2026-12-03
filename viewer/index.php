<?php
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';

$config     = bootstrap();
$pdfManager = new PDF($config);

// Array params (?slug[]=x) used to reach typed methods and fatally error (500)
$slug  = is_string($v = get('slug', ''))  ? $v : '';
$token = is_string($v = get('token', '')) ? $v : '';

// ------------------------------------------------------------------
// Resolve document
// ------------------------------------------------------------------
$pdf = $pdfManager->getBySlug($slug);

if (!$pdf) {
    // Plain text — errors/404.php escapes it on output (was double-escaped).
    $errorMessage = $slug
        ? 'The document "' . $slug . '" could not be found. It may have been removed or the link is incorrect.'
        : 'No document was specified in the URL.';
    http_response_code(404);
    include ROOT . '/errors/404.php';
    exit;
}

// Share link token flow
$shareLink = null;
if ($token) {
    $rawLink = $pdfManager->getShareLinkByToken($token);

    $sharePass      = get('share_pass', post('share_pass', ''));
    $sharePass      = is_string($sharePass) ? trim($sharePass) : '';
    $sharePassError = '';

    if ($rawLink && $rawLink['password']) {
        // Password-protected link: show form if password not submitted yet,
        // unless this exact token was already verified earlier in the session
        // (needed so refreshes / PDF.js range requests don't re-prompt).
        $alreadyVerified = !empty($_SESSION['share_verified'][$token]);

        if (!$alreadyVerified && $_SERVER['REQUEST_METHOD'] !== 'POST' && !isset($_GET['share_pass'])) {
            $siteName = getSetting('site_name', $config['site_name'] ?? 'PDF Viewer');
            include ROOT . '/viewer/partials/share-password-form.php';
            exit;
        }

        // Even when the password was verified earlier in this session, the
        // link's expiry / view limit must still be enforced. Previously a
        // verified session skipped ALL checks, so an expired or exhausted
        // link kept working for as long as the session lived.
        $check = $pdfManager->checkShareLink($rawLink, $sharePass);
        if ($alreadyVerified && !$check['ok'] && $check['reason'] === 'invalid_password') {
            $check = ['ok' => true, 'reason' => null];
        }
        if (!$check['ok'] && $check['reason'] !== 'invalid_password') {
            unset($_SESSION['share_verified'][$token]);
        }

        if (!$check['ok']) {
            if ($check['reason'] === 'invalid_password') {
                // Wrong password — re-show the form with an error, not a hard 403.
                $siteName       = getSetting('site_name', $config['site_name'] ?? 'PDF Viewer');
                $sharePassError = 'Incorrect password. Please try again.';
                include ROOT . '/viewer/partials/share-password-form.php';
                exit;
            }
            $siteName        = getSetting('site_name', $config['site_name'] ?? 'PDF Viewer');
            $shareErrorReason = $check['reason'];
            http_response_code(403);
            include ROOT . '/viewer/partials/share-error.php';
            exit;
        }

        $shareLink = $rawLink;
        $_SESSION['share_verified'][$token] = true;
    } else {
        // No password required — normal validation
        $check = $pdfManager->checkShareLink($rawLink);
        if (!$check['ok']) {
            $siteName         = getSetting('site_name', $config['site_name'] ?? 'PDF Viewer');
            $shareErrorReason = $check['reason'];
            http_response_code(403);
            include ROOT . '/viewer/partials/share-error.php';
            exit;
        }
        $shareLink = $rawLink;
    }

    if ($shareLink['slug'] !== $slug) {
        $siteName         = getSetting('site_name', $config['site_name'] ?? 'PDF Viewer');
        $shareErrorReason = 'not_found';
        http_response_code(403);
        include ROOT . '/viewer/partials/share-error.php';
        exit;
    }

    // Exactly one real "view" counted per page load, regardless of how many
    // range requests the PDF viewer subsequently makes against serve-pdf.php.
    if (!$pdfManager->recordShareLinkView($shareLink['id'])) {
        // Lost the race for the last permitted view
        $siteName         = getSetting('site_name', $config['site_name'] ?? 'PDF Viewer');
        $shareErrorReason = 'limit_reached';
        http_response_code(403);
        include ROOT . '/viewer/partials/share-error.php';
        exit;
    }
    // Let serve-pdf.php stream the file for the view we just counted, even if
    // that view consumed the last one allowed by max_views.
    $_SESSION['share_granted'][$token] = true;
}

// Access control
if ($pdf['visibility'] === 'private' && !$shareLink) {
    if (!$auth->isLoggedIn()) {
        redirect($config['base_url'] . '/admin/login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? ''));
    }
}

// Public viewing setting
if (!getSetting('enable_public_view', true) && !$auth->isLoggedIn() && !$shareLink) {
    redirect($config['base_url'] . '/admin/login.php');
}

// Track visit (analytics)
if (getSetting('analytics_enabled', true)) {
    Analytics::recordVisit($pdf['id']);
}

// Load viewer preferences (header/footer config)
// Global prefs applied first, per-document prefs override them
$globalPrefsRaw = Database::fetchScalar("SELECT value FROM settings WHERE `key` = 'viewer_global_prefs'");
$globalPrefs    = json_decode($globalPrefsRaw ?: '{}', true) ?: [];

$docPrefsRaw = Database::fetchScalar("SELECT value FROM settings WHERE `key` = ?", ['viewer_prefs_' . $pdf['id']]);
$docPrefs    = json_decode($docPrefsRaw ?: '{}', true) ?: [];

$prefs = array_merge([
    'show_header'     => true,
    'show_footer'     => true,
    'header_logo'     => '',
    'header_title'    => $pdf['title'],
    'header_subtitle' => '',
    'header_bg'       => '#1e293b',
    'header_color'    => '#ffffff',
    'footer_text'     => getSetting('site_name', $config['site_name']) . ' · Powered by PDF Viewer',
    'footer_bg'       => '#0f172a',
    'footer_color'    => '#94a3b8',
    'show_page_num'   => true,
    'show_file_info'  => true,
    'show_share_btn'  => true,
    'show_download'   => true,
    'theme'           => 'dark',
], $globalPrefs, $docPrefs);

// A blank title saved in the Header & Footer Manager means "use the
// document's own title" (the form says so) — it used to blank every title.
if (trim((string)$prefs['header_title']) === '') {
    $prefs['header_title'] = $pdf['title'];
}
// Only known themes reach the class attribute / CSS
if (!in_array($prefs['theme'], ['dark', 'light', 'auto'], true)) {
    $prefs['theme'] = 'dark';
}

// Security: style prefs cannot override the actual download permission
$prefs['show_download'] = $prefs['show_download']
    && (bool)$pdf['enable_download']
    && (bool)getSetting('enable_download', true);

$siteName  = getSetting('site_name', $config['site_name']);
$metaTitle = ($pdf['meta_title'] ?: $pdf['title']) . ($config['meta_title_suffix'] ?? ' | PDF Viewer'); // escaped once in <title>
$metaDesc  = $pdf['meta_desc'] ?: $pdf['description'] ?? '';
$gaId      = getSetting('ga_measurement_id', '');
// "Enable Flipbook Mode" setting was saved but never read: the Flipbook
// button and the "default view = flipbook" auto-open were always active.
$flipbookEnabled = (bool)getSetting('enable_flipbook', $config['enable_flipbook'] ?? true);
$defaultView     = $flipbookEnabled ? getSetting('default_view', 'pdf') : 'pdf';
$cfToken   = getSetting('cloudflare_token', '');

// Serve PDF through API (never expose direct path)
$pdfUrl = $config['base_url'] . '/api/serve-pdf.php?id=' . $pdf['id']
    . ($token ? '&token=' . urlencode($token) : '');

$shareUrl = $config['base_url'] . '/pdf/' . $pdf['slug'];
// Root-relative prefix for local assets. Relative "../assets" broke when the
// page was opened as /pdf/{slug}/ (trailing slash) or /viewer/index.php?slug=.
$assetBase = rtrim((string)(parse_url($config['base_url'], PHP_URL_PATH) ?? ''), '/');
$fileSizeHuman = $pdfManager->humanFileSize($pdf['file_size']);

// ------------------------------------------------------------------
// Presentation helpers: inline SVG icons for the viewer chrome
// ------------------------------------------------------------------
$ico = static function (string $name, int $size = 18): string {
    static $paths = [
        'doc'        => 'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z',
        'disk'       => 'M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4',
        'share'      => 'M4 12v7a2 2 0 002 2h12a2 2 0 002-2v-7M16 6l-4-4-4 4M12 2v13',
        'download'   => 'M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4',
        'edit'       => 'M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z',
        'book'       => 'M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.746 0 3.332.477 4.5 1.253v13C19.832 18.477 18.246 18 16.5 18c-1.746 0-3.332.477-4.5 1.253',
        'dots-v'     => 'M12 5h.01M12 12h.01M12 19h.01',
        'dots-h'     => 'M5 12h.01M12 12h.01M19 12h.01',
        'sidebar'    => 'M5 4h14a1 1 0 011 1v14a1 1 0 01-1 1H5a1 1 0 01-1-1V5a1 1 0 011-1zm4 0v16',
        'prev'       => 'M15 19l-7-7 7-7',
        'next'       => 'M9 5l7 7-7 7',
        'up'         => 'M5 15l7-7 7 7',
        'down'       => 'M19 9l-7 7-7-7',
        'minus'      => 'M5 12h14',
        'plus'       => 'M12 5v14m7-7H5',
        'fit-width'  => 'M3 12h18M7 8l-4 4 4 4M17 8l4 4-4 4',
        'fit-page'   => 'M8 3H5a2 2 0 00-2 2v3m18 0V5a2 2 0 00-2-2h-3m0 18h3a2 2 0 002-2v-3M3 16v3a2 2 0 002 2h3',
        'rotate'     => 'M21 4v6h-6M19.36 15a8 8 0 11-1.88-8.32L21 10',
        'expand'     => 'M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4',
        'collapse'   => 'M9 4v5H4m11-5v5h5M9 20v-5H4m11 5v-5h5',
        'search'     => 'M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z',
        'close'      => 'M6 18L18 6M6 6l12 12',
        'copy'       => 'M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z',
        'check'      => 'M5 13l4 4L19 7',
        'link'       => 'M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1',
        'mail'       => 'M3 8l7.89 5.26a2 2 0 002.22 0L21 8M5 19h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z',
        'chat'       => 'M8 12h.01M12 12h.01M16 12h.01M21 12c0 4.418-4.03 8-9 8a9.863 9.863 0 01-4.255-.949L3 20l1.395-3.72C3.512 15.042 3 13.574 3 12c0-4.418 4.03-8 9-8s9 3.582 9 8z',
        'more-share' => 'M8.684 13.342C8.886 12.938 9 12.482 9 12c0-.482-.114-.938-.316-1.342m0 2.684a3 3 0 110-2.684m0 2.684l6.632 3.316m-6.632-6l6.632-3.316m0 0a3 3 0 105.367-2.684 3 3 0 00-5.367 2.684zm0 9.316a3 3 0 105.368 2.684 3 3 0 00-5.368-2.684z',
        'home'       => 'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6',
    ];
    $w = in_array($name, ['dots-v', 'dots-h'], true) ? '3' : '1.8';
    return '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="' . $w
        . '" stroke-linecap="round" stroke-linejoin="round" width="' . $size . '" height="' . $size
        . '" aria-hidden="true" focusable="false"><path d="' . ($paths[$name] ?? '') . '"/></svg>';
};
$brandIco = static function (string $name): string {
    static $paths = [
        'x'        => 'M18.244 2.25h3.308l-7.227 8.26 8.502 11.24H16.17l-5.214-6.817L4.99 21.75H1.68l7.73-8.835L1.254 2.25H8.08l4.713 6.231zm-1.161 17.52h1.833L7.084 4.126H5.117z',
        'linkedin' => 'M20.447 20.452h-3.554v-5.569c0-1.328-.027-3.037-1.852-3.037-1.853 0-2.136 1.445-2.136 2.939v5.667H9.351V9h3.414v1.561h.046c.477-.9 1.637-1.85 3.37-1.85 3.601 0 4.267 2.37 4.267 5.455v6.286zM5.337 7.433a2.062 2.062 0 01-2.063-2.065 2.064 2.064 0 112.063 2.065zm1.782 13.019H3.555V9h3.564v11.452z',
        'facebook' => 'M24 12.073C24 5.405 18.627 0 12 0S0 5.405 0 12.073C0 18.1 4.388 23.094 10.125 24v-8.437H7.078v-3.49h3.047V9.43c0-3.007 1.792-4.669 4.533-4.669 1.312 0 2.686.235 2.686.235v2.953H15.83c-1.491 0-1.956.925-1.956 1.874v2.25h3.328l-.532 3.49h-2.796V24C19.612 23.094 24 18.1 24 12.073z',
    ];
    return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="currentColor" width="18" height="18" aria-hidden="true" focusable="false"><path d="' . ($paths[$name] ?? '') . '"/></svg>';
};
$isLoggedIn  = $auth->isLoggedIn();
$hasHeader   = !empty($prefs['show_header']);
$hasFooter   = !empty($prefs['show_footer']);
$shareTitle  = (string)$pdf['title'];
$shareLinks  = [
    ['x',        'X',        'https://twitter.com/intent/tweet?url=' . urlencode($shareUrl) . '&text=' . urlencode($shareTitle)],
    ['linkedin', 'LinkedIn', 'https://www.linkedin.com/sharing/share-offsite/?url=' . urlencode($shareUrl)],
    ['facebook', 'Facebook', 'https://www.facebook.com/sharer/sharer.php?u=' . urlencode($shareUrl)],
    ['whatsapp', 'WhatsApp', 'https://wa.me/?text=' . urlencode($shareTitle . ' ' . $shareUrl)],
    ['email',    'Email',    'mailto:?subject=' . rawurlencode($shareTitle) . '&body=' . rawurlencode($shareUrl)],
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= e($metaTitle) ?></title>
    <meta name="description" content="<?= e($metaDesc) ?>">
    <!-- OpenGraph -->
    <meta property="og:title" content="<?= e($pdf['meta_title'] ?: $pdf['title']) ?>">
    <meta property="og:description" content="<?= e($metaDesc) ?>">
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?= e($shareUrl) ?>">
    <meta name="twitter:card" content="summary">
    <?php if ($gaId): ?>
    <script async src="https://www.googletagmanager.com/gtag/js?id=<?= e(rawurlencode($gaId)) ?>"></script>
    <script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config',<?= json_encode($gaId, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);</script>
    <?php endif; ?>
    <?php if ($cfToken): ?>
    <script defer src='https://static.cloudflareinsights.com/beacon.min.js' data-cf-beacon='<?= e(json_encode(['token' => $cfToken])) ?>'></script>
    <?php endif; ?>
    <link rel="stylesheet" href="<?= e($assetBase) ?>/<?= asset('assets/css/viewer.css') ?>">
    <?php if ($flipbookEnabled): ?>
    <link rel="stylesheet" href="<?= e($assetBase) ?>/<?= asset('assets/css/flipbook.css') ?>">
    <?php endif; ?>
</head>
<body class="vw viewer-theme-<?= e($prefs['theme']) ?><?= $hasHeader ? ' has-header' : '' ?><?= $hasFooter ? ' has-footer' : '' ?>" id="viewerBody">
<a class="vw-skip" href="#canvasScroll">Skip to document</a>

<!-- ================================================================
     VIEWER HEADER  (colours / logo / titles from Header & Footer Manager)
================================================================ -->
<?php if ($hasHeader): ?>
<header class="vw-header" style="background:<?= e($prefs['header_bg']) ?>;color:<?= e($prefs['header_color']) ?>">
    <div class="vw-brand">
        <?php if ($prefs['header_logo']): ?>
        <img src="<?= e($prefs['header_logo']) ?>" alt="Logo" class="vw-logo">
        <?php else: ?>
        <div class="vw-logo-mark" aria-hidden="true"><?= $ico('doc', 20) ?></div>
        <?php endif; ?>
        <div class="vw-titles">
            <h1 class="vw-title" title="<?= e($prefs['header_title']) ?>"><?= e($prefs['header_title']) ?></h1>
            <?php if ($prefs['header_subtitle']): ?>
            <p class="vw-subtitle"><?= e($prefs['header_subtitle']) ?></p>
            <?php endif; ?>
        </div>
    </div>

    <?php if ($prefs['show_file_info']): ?>
    <div class="vw-meta" aria-label="Document details">
        <span class="vw-chip"><?= $ico('doc', 14) ?><span data-page-count>— pages</span></span>
        <span class="vw-chip"><?= $ico('disk', 14) ?><span><?= e($fileSizeHuman) ?></span></span>
    </div>
    <?php endif; ?>

    <div class="vw-actions">
        <?php if ($prefs['show_share_btn']): ?>
        <button type="button" class="vw-hbtn" id="shareBtn" title="Share this document" aria-label="Share" aria-haspopup="dialog" aria-expanded="false" aria-controls="sharePanel">
            <?= $ico('share') ?><span class="vw-hbtn-label">Share</span>
        </button>
        <?php endif; ?>
        <?php if ($prefs['show_download']): ?>
        <a class="vw-hbtn vw-hide-sm" href="<?= e($pdfUrl . '&download=1') ?>" download="<?= e($pdf['title']) ?>.pdf" title="Download PDF" aria-label="Download">
            <?= $ico('download') ?><span class="vw-hbtn-label">Download</span>
        </a>
        <?php endif; ?>
        <?php if ($isLoggedIn): ?>
        <a class="vw-hbtn vw-hbtn-ghost vw-hide-sm" href="<?= e($assetBase) ?>/admin/pdfs.php?action=edit&amp;id=<?= (int)$pdf['id'] ?>" title="Edit in admin" aria-label="Edit">
            <?= $ico('edit') ?><span class="vw-hbtn-label">Edit</span>
        </a>
        <?php endif; ?>
        <?php if ($flipbookEnabled): ?>
        <button type="button" class="vw-cta" id="flipbookToggle" title="Read as a flipbook" onclick="openFlipbook()">
            <?= $ico('book') ?><span>Flipbook</span>
        </button>
        <?php endif; ?>
        <?php if ($prefs['show_download'] || $isLoggedIn || $prefs['show_file_info']): ?>
        <button type="button" class="vw-hbtn vw-icon-only vw-show-sm" id="headerMoreBtn" title="More" aria-label="More options" aria-haspopup="menu" aria-expanded="false" aria-controls="headerMenu">
            <?= $ico('dots-v') ?>
        </button>
        <?php endif; ?>
    </div>

    <?php if ($prefs['show_download'] || $isLoggedIn || $prefs['show_file_info']): ?>
    <div class="vw-pop vw-menu" id="headerMenu" role="menu" aria-label="More options" hidden>
        <?php if ($prefs['show_file_info']): ?>
        <div class="vw-menu-info">
            <span><?= $ico('doc', 14) ?><span data-page-count>— pages</span></span>
            <span><?= $ico('disk', 14) ?><?= e($fileSizeHuman) ?></span>
        </div>
        <?php endif; ?>
        <?php if ($prefs['show_download']): ?>
        <a class="vw-menu-item" role="menuitem" href="<?= e($pdfUrl . '&download=1') ?>" download="<?= e($pdf['title']) ?>.pdf"><?= $ico('download') ?>Download PDF</a>
        <?php endif; ?>
        <?php if ($isLoggedIn): ?>
        <a class="vw-menu-item" role="menuitem" href="<?= e($assetBase) ?>/admin/pdfs.php?action=edit&amp;id=<?= (int)$pdf['id'] ?>"><?= $ico('edit') ?>Edit document</a>
        <?php endif; ?>
    </div>
    <?php endif; ?>

    <?php if ($prefs['show_share_btn']): ?>
    <!-- Share popover -->
    <div class="vw-pop vw-share" id="sharePanel" role="dialog" aria-labelledby="shareHeading" hidden>
        <div class="vw-share-head">
            <div>
                <h2 id="shareHeading">Share document</h2>
                <p><?= e($pdf['title']) ?></p>
            </div>
            <button type="button" class="vw-icon-btn" data-close-pop aria-label="Close share panel" title="Close"><?= $ico('close', 16) ?></button>
        </div>
        <label class="vw-field-label" for="shareUrl">Link</label>
        <div class="vw-copy">
            <?= $ico('link', 16) ?>
            <input type="text" id="shareUrl" value="<?= e($shareUrl) ?>" readonly spellcheck="false">
            <button type="button" class="vw-btn-primary" id="copyShareBtn" aria-live="polite">
                <span class="vw-copy-ico"><?= $ico('copy', 15) ?></span><span class="vw-done-ico"><?= $ico('check', 15) ?></span>
                <span class="vw-copy-label">Copy</span>
            </button>
        </div>
        <div class="vw-social" role="list">
            <?php foreach ($shareLinks as [$net, $label, $href]): ?>
            <a role="listitem" class="vw-social-btn vw-net-<?= e($net) ?>" href="<?= e($href) ?>"<?= $net !== 'email' ? ' target="_blank" rel="noopener noreferrer"' : '' ?> aria-label="Share via <?= e($label) ?>">
                <span class="vw-social-ico"><?php
                    if ($net === 'email') echo $ico('mail');
                    elseif ($net === 'whatsapp') echo $ico('chat');
                    else echo $brandIco($net);
                ?></span>
                <span class="vw-social-label"><?= e($label) ?></span>
            </a>
            <?php endforeach; ?>
        </div>
        <button type="button" class="vw-btn-ghost" id="nativeShareBtn" hidden><?= $ico('more-share', 16) ?>More sharing options</button>
    </div>
    <?php endif; ?>
</header>
<?php endif; ?>

<!-- ================================================================
     TOOLBAR  (desktop: bar under the header; phones: floating bottom dock)
================================================================ -->
<div class="vw-toolbar" id="viewerToolbar" role="toolbar" aria-label="Document tools">
    <div class="tb-group tb-left">
        <button type="button" class="tb-btn" id="thumbnailToggle" data-action="thumbs" title="Page thumbnails (T)" aria-label="Toggle page thumbnails" aria-pressed="false" aria-controls="thumbnailSidebar">
            <?= $ico('sidebar') ?>
        </button>
        <span class="tb-sep tb-hide-sm" aria-hidden="true"></span>
        <button type="button" class="tb-btn" id="prevPage" title="Previous page (←)" aria-label="Previous page"><?= $ico('prev') ?></button>
        <div class="tb-page">
            <input type="text" id="pageNum" value="1" inputmode="numeric" autocomplete="off" aria-label="Page number" enterkeyhint="go">
            <span class="tb-page-total"><span class="tb-of">of</span> <span id="pageCount">—</span></span>
        </div>
        <button type="button" class="tb-btn" id="nextPage" title="Next page (→)" aria-label="Next page"><?= $ico('next') ?></button>
    </div>

    <div class="tb-group tb-center tb-hide-sm">
        <button type="button" class="tb-btn" id="zoomOut" data-action="zoom-out" title="Zoom out (−)" aria-label="Zoom out"><?= $ico('minus') ?></button>
        <div class="tb-select">
            <select id="zoomSelect" aria-label="Zoom level">
                <option value="auto" selected>Automatic</option>
                <option value="page-width">Fit width</option>
                <option value="page-fit">Fit page</option>
                <option value="0.5">50%</option>
                <option value="0.75">75%</option>
                <option value="1">100%</option>
                <option value="1.25">125%</option>
                <option value="1.5">150%</option>
                <option value="2">200%</option>
                <option value="3">300%</option>
                <option value="4">400%</option>
            </select>
            <?= $ico('down', 14) ?>
        </div>
        <button type="button" class="tb-btn" id="zoomIn" data-action="zoom-in" title="Zoom in (+)" aria-label="Zoom in"><?= $ico('plus') ?></button>
        <span class="tb-sep" aria-hidden="true"></span>
        <button type="button" class="tb-btn" data-action="fit-width" data-fit="page-width" title="Fit to width" aria-label="Fit to width" aria-pressed="false"><?= $ico('fit-width') ?></button>
        <button type="button" class="tb-btn" data-action="fit-page" data-fit="page-fit" title="Fit whole page" aria-label="Fit whole page" aria-pressed="false"><?= $ico('fit-page') ?></button>
    </div>

    <div class="tb-group tb-right">
        <button type="button" class="tb-btn tb-hide-sm" id="rotateBtn" data-action="rotate" title="Rotate clockwise (R)" aria-label="Rotate clockwise"><?= $ico('rotate') ?></button>
        <button type="button" class="tb-btn tb-hide-sm" id="fullscreenBtn" data-action="fullscreen" title="Fullscreen (F)" aria-label="Toggle fullscreen" aria-pressed="false">
            <span class="ico-enter"><?= $ico('expand') ?></span><span class="ico-exit"><?= $ico('collapse') ?></span>
        </button>
        <span class="tb-sep tb-hide-sm" aria-hidden="true"></span>
        <button type="button" class="tb-btn" id="searchToggle" data-action="search" title="Find in document (Ctrl+F)" aria-label="Find in document" aria-expanded="false" aria-controls="searchBar"><?= $ico('search') ?></button>
        <?php if ($flipbookEnabled && !$hasHeader): ?>
        <button type="button" class="vw-cta vw-cta-sm" id="flipbookToggle" title="Read as a flipbook" onclick="openFlipbook()">
            <?= $ico('book') ?><span>Flipbook</span>
        </button>
        <?php endif; ?>
        <button type="button" class="tb-btn tb-show-sm" id="toolsMoreBtn" title="More tools" aria-label="More tools" aria-haspopup="menu" aria-expanded="false" aria-controls="toolsMenu"><?= $ico('dots-h') ?></button>
    </div>

    <!-- Compact tools sheet (phones) -->
    <div class="vw-pop vw-tools" id="toolsMenu" role="menu" aria-label="View options" hidden>
        <div class="vw-tools-zoom">
            <button type="button" class="tb-btn" data-action="zoom-out" data-keep aria-label="Zoom out"><?= $ico('minus') ?></button>
            <span id="zoomLabel" aria-live="polite">Fit width</span>
            <button type="button" class="tb-btn" data-action="zoom-in" data-keep aria-label="Zoom in"><?= $ico('plus') ?></button>
        </div>
        <button type="button" class="vw-menu-item" role="menuitem" data-action="fit-width" data-fit="page-width"><?= $ico('fit-width') ?>Fit to width</button>
        <button type="button" class="vw-menu-item" role="menuitem" data-action="fit-page" data-fit="page-fit"><?= $ico('fit-page') ?>Fit whole page</button>
        <button type="button" class="vw-menu-item" role="menuitem" data-action="rotate" data-keep><?= $ico('rotate') ?>Rotate page</button>
        <button type="button" class="vw-menu-item vw-fs-item" role="menuitem" data-action="fullscreen"><?= $ico('expand') ?>Fullscreen</button>
    </div>
</div>

<!-- ================================================================
     MAIN VIEWER LAYOUT
================================================================ -->
<div class="vw-layout" id="viewerLayout">
    <div class="thumb-backdrop" id="thumbBackdrop" aria-hidden="true"></div>
    <aside class="vw-thumbs" id="thumbnailSidebar" aria-label="Page thumbnails">
        <div class="vw-thumbs-head">
            <span>Pages</span>
            <span class="vw-thumbs-count" id="thumbCount">—</span>
        </div>
        <div class="vw-thumb-list" id="thumbnailList"></div>
    </aside>

    <main class="vw-main" id="canvasArea">
        <div class="vw-readbar" aria-hidden="true"><div id="readProgress"></div></div>
        <div class="vw-loadbar" id="loadBar" aria-hidden="true"><div id="loadBarFill"></div></div>

        <!-- Find in document -->
        <div class="vw-search" id="searchBar" role="search" hidden>
            <?= $ico('search', 16) ?>
            <input type="search" id="searchInput" placeholder="Find in document" autocomplete="off" spellcheck="false" aria-label="Find in document" enterkeyhint="search">
            <span class="vw-search-count" id="searchMatches" aria-live="polite"></span>
            <span class="tb-sep" aria-hidden="true"></span>
            <button type="button" class="tb-btn tb-btn-sm" id="searchPrev" title="Previous match (Shift+Enter)" aria-label="Previous match" disabled><?= $ico('up', 16) ?></button>
            <button type="button" class="tb-btn tb-btn-sm" id="searchNext" title="Next match (Enter)" aria-label="Next match" disabled><?= $ico('down', 16) ?></button>
            <button type="button" class="tb-btn tb-btn-sm" id="searchClose" title="Close (Esc)" aria-label="Close search"><?= $ico('close', 16) ?></button>
        </div>

        <div class="canvas-scroll" id="canvasScroll" tabindex="-1">
            <div id="pdfContainer"></div>
        </div>

        <div class="vw-page-badge" id="pageBadge" aria-hidden="true"></div>
        <div class="vw-loading" id="toolbarLoading" role="status" aria-live="polite">
            <div class="vw-loading-doc" aria-hidden="true"><?= $ico('doc', 26) ?></div>
            <span id="loadingText">Loading document…</span>
        </div>
    </main>
</div>

<!-- ================================================================
     VIEWER FOOTER
================================================================ -->
<?php if ($hasFooter): ?>
<footer class="vw-footer" style="background:<?= e($prefs['footer_bg']) ?>;color:<?= e($prefs['footer_color']) ?>">
    <div class="vw-footer-left">
        <?php
        $footerText = $prefs['footer_text'];
        // Render "Powered by PDF Viewer" as a clickable link
        $footerHtml = e($footerText);
        $footerHtml = preg_replace(
            '/Powered by PDF Viewer/i',
            'Powered by <a href="https://github.com/senthilnasa/pdf-viewer" target="_blank" rel="noopener">PDF Viewer</a>',
            $footerHtml
        );
        echo $footerHtml;
        ?>
    </div>
    <div class="vw-footer-center">
        <?php if ($prefs['show_page_num']): ?>
        <span id="footerPage">Page 1 of —</span>
        <?php endif; ?>
    </div>
    <div class="vw-footer-right">
        <a href="<?= e($config['base_url']) ?>/"><?= e($siteName) ?></a>
    </div>
</footer>
<?php endif; ?>

<!-- ================================================================
     FLIPBOOK (assets/js/flipbook.js + assets/css/flipbook.css)
================================================================ -->
<?php if ($flipbookEnabled): ?>
<!-- Floating flipbook launcher (phones: the toolbar button scrolls out of view) -->
<button type="button" class="fb-fab" onclick="openFlipbook()" aria-label="Open flipbook">
    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" width="20" height="20"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.746 0 3.332.477 4.5 1.253v13C19.832 18.477 18.246 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
    <span>Flipbook</span>
</button>
<div class="fb-overlay fb-hidden fb-theme-ambient" id="fbOverlay" role="dialog" aria-modal="true" aria-label="Flipbook: <?= e($prefs['header_title']) ?>">
    <div class="fb-backdrop" aria-hidden="true"></div>
    <div class="fb-readbar" aria-hidden="true"><div id="fbReadBar"></div></div>

    <!-- Top bar -->
    <header class="fb-top">
        <div class="fb-brand">
            <div class="fb-brand-icon" aria-hidden="true">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" width="18" height="18"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.746 0 3.332.477 4.5 1.253v13C19.832 18.477 18.246 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>
            </div>
            <div class="fb-brand-text">
                <div class="fb-title"><?= e($prefs['header_title']) ?></div>
                <div class="fb-sub" id="fbSub">Opening…</div>
            </div>
        </div>
        <div class="fb-actions">
            <button type="button" class="fb-btn fb-hide-sm" id="fbZoomOut" title="Zoom out (−)" aria-label="Zoom out">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM13 10H7"/></svg>
            </button>
            <span class="fb-zoom-label fb-hide-sm" id="fbZoomLabel">100%</span>
            <button type="button" class="fb-btn fb-hide-sm" id="fbZoomIn" title="Zoom in (+)" aria-label="Zoom in">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0zM10 7v3m0 0v3m0-3h3m-3 0H7"/></svg>
            </button>
            <span class="fb-sep fb-hide-sm"></span>
            <button type="button" class="fb-btn fb-hide-sm" id="fbLayoutBtn" title="Switch layout">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 5h7v14H4a1 1 0 01-1-1V6a1 1 0 011-1zm9 0h7a1 1 0 011 1v12a1 1 0 01-1 1h-7V5z"/></svg>
                <span class="fb-lbl">Two pages</span>
            </button>
            <button type="button" class="fb-btn" id="fbThemeBtn" title="Backdrop" aria-label="Choose backdrop">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"/></svg>
            </button>
            <button type="button" class="fb-btn fb-hide-xs" id="fbSoundBtn" title="Page-turn sound (S)" aria-label="Toggle sound">
                <svg class="fb-ico-on" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.536 8.464a5 5 0 010 7.072m2.828-9.9a9 9 0 010 12.728M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"/></svg>
                <svg class="fb-ico-off" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" style="display:none"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5.586 15H4a1 1 0 01-1-1v-4a1 1 0 011-1h1.586l4.707-4.707C10.923 3.663 12 4.109 12 5v14c0 .891-1.077 1.337-1.707.707L5.586 15z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 14l2-2m0 0l2-2m-2 2l-2-2m2 2l2 2"/></svg>
            </button>
            <button type="button" class="fb-btn" id="fbFullBtn" title="Fullscreen (F)" aria-label="Fullscreen" aria-pressed="false">
                <svg class="fb-ico-exit" style="display:none" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 4v5H4m11-5v5h5M9 20v-5H4m11 5v-5h5"/></svg>
                <svg class="fb-ico-enter" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 8V4m0 0h4M4 4l5 5m11-1V4m0 0h-4m4 0l-5 5M4 16v4m0 0h4m-4 0l5-5m11 5l-5-5m5 5v-4m0 4h-4"/></svg>
            </button>
            <button type="button" class="fb-btn fb-hide-sm" id="fbHelpBtn" title="Keyboard shortcuts (?)" aria-label="Keyboard shortcuts">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8.228 9c.549-1.165 2.03-2 3.772-2 2.21 0 4 1.343 4 3 0 1.4-1.278 2.575-3.006 2.907-.542.104-.994.54-.994 1.093m0 3h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            </button>
            <span class="fb-sep fb-hide-sm"></span>
            <button type="button" class="fb-btn fb-hide-sm" id="fbToPdf" title="Back to the standard PDF viewer">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                <span class="fb-lbl">PDF view</span>
            </button>
            <button type="button" class="fb-btn fb-btn-primary" id="fbClose" title="Close flipbook (Esc)" aria-label="Close flipbook">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M6 18L18 6M6 6l12 12"/></svg>
            </button>
        </div>
    </header>

    <!-- Popovers -->
    <div class="fb-pop" id="fbThemePop" role="menu" aria-label="Backdrop">
        <h4>Backdrop</h4>
        <div class="fb-themes">
            <button type="button" class="fb-theme-opt" data-theme="ambient"><i class="fb-swatch-ambient"></i><b>Ambient</b></button>
            <button type="button" class="fb-theme-opt" data-theme="midnight"><i class="fb-swatch-midnight"></i><b>Midnight</b></button>
            <button type="button" class="fb-theme-opt" data-theme="studio"><i class="fb-swatch-studio"></i><b>Studio</b></button>
            <button type="button" class="fb-theme-opt" data-theme="walnut"><i class="fb-swatch-walnut"></i><b>Walnut desk</b></button>
        </div>
    </div>
    <div class="fb-pop" id="fbHelpPop" role="dialog" aria-label="Keyboard shortcuts">
        <h4>Keyboard shortcuts</h4>
        <div class="fb-keys">
            <span><kbd>←</kbd> <kbd>→</kbd></span><span>Turn pages (also Space, PgUp/PgDn)</span>
            <span><kbd>Home</kbd> <kbd>End</kbd></span><span>First / last page</span>
            <span><kbd>+</kbd> <kbd>−</kbd> <kbd>0</kbd></span><span>Zoom in / out / reset</span>
            <span><kbd>F</kbd></span><span>Fullscreen</span>
            <span><kbd>T</kbd></span><span>Show / hide page strip</span>
            <span><kbd>P</kbd></span><span>Autoplay</span>
            <span><kbd>S</kbd></span><span>Sound on / off</span>
            <span><kbd>Esc</kbd></span><span>Close</span>
        </div>
    </div>

    <!-- Stage -->
    <div class="fb-stage" id="fbStage">
        <div class="fb-loading" id="fbLoading">
            <div class="fb-loader-book" aria-hidden="true"><span></span><span></span><span></span></div>
            <div class="fb-loading-text" id="fbLoadingText">Preparing your flipbook…</div>
            <div class="fb-progress"><div id="fbProgressBar"></div></div>
        </div>

        <button type="button" class="fb-arrow fb-arrow-prev" id="fbPrev" title="Previous page" aria-label="Previous page">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 19l-7-7 7-7"/></svg>
        </button>

        <div class="fb-zoom-layer" id="fbZoomLayer">
            <div class="fb-frame" id="fbFrame">
                <div class="fb-book-shadow"></div>
                <div class="fb-edge fb-edge-l"></div>
                <div class="fb-edge fb-edge-r"></div>
                <div id="fbBook"></div>
                <div class="fb-spine"></div>
            </div>
        </div>

        <button type="button" class="fb-arrow fb-arrow-next" id="fbNext" title="Next page" aria-label="Next page">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 5l7 7-7 7"/></svg>
        </button>

        <div class="fb-toast" id="fbToast" role="status"><span></span><button type="button" class="fb-btn"></button></div>
        <div class="fb-hint" id="fbHint" aria-hidden="true"><div class="fb-hint-hand"></div>Swipe to turn the page · pinch to zoom</div>
    </div>

    <!-- Dock -->
    <div class="fb-dock-wrap">
        <div class="fb-thumbs" id="fbThumbs" aria-label="Pages"></div>
        <div class="fb-dock">
            <button type="button" class="fb-btn" id="fbDockPrev" title="Previous page" aria-label="Previous page">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M15 19l-7-7 7-7"/></svg>
            </button>
            <div class="fb-scrub">
                <input type="range" id="fbScrub" min="1" max="1" value="1" step="1" aria-label="Go to page">
                <div class="fb-scrub-preview" id="fbScrubPreview" aria-hidden="true"><canvas></canvas><span></span></div>
            </div>
            <div class="fb-pill" id="fbPill">— / —</div>
            <button type="button" class="fb-btn" id="fbDockNext" title="Next page" aria-label="Next page">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M9 5l7 7-7 7"/></svg>
            </button>
            <span class="fb-sep"></span>
            <button type="button" class="fb-btn fb-autoplay" id="fbPlayBtn" title="Autoplay (P)" aria-label="Autoplay" aria-pressed="false">
                <svg class="fb-ico-play" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 24 24"><path d="M8 5.14v13.72a1 1 0 001.5.86l11.04-6.86a1 1 0 000-1.72L9.5 4.28A1 1 0 008 5.14z"/></svg>
                <svg class="fb-ico-pause" xmlns="http://www.w3.org/2000/svg" fill="currentColor" viewBox="0 0 24 24" style="display:none"><path d="M7 4h3.5v16H7zM13.5 4H17v16h-3.5z"/></svg>
            </button>
            <button type="button" class="fb-btn" id="fbThumbsBtn" title="Page strip (T)" aria-label="Show page strip" aria-pressed="false">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zm10 0a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"/></svg>
            </button>
        </div>
    </div>
</div>
<?php endif; ?>

<!-- PDF.js -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js" crossorigin="anonymous"></script>
<script>
// Config passed from PHP
const VIEWER_CONFIG = {
    pdfUrl:         <?= json_encode($pdfUrl) ?>,
    pdfId:          <?= (int)$pdf['id'] ?>,
    title:          <?= json_encode((string)$pdf['title'], JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    shareUrl:       <?= json_encode($shareUrl, JSON_HEX_TAG | JSON_HEX_AMP) ?>,
    analyticsUrl:   <?= json_encode($config['base_url'] . '/api/analytics.php') ?>,
    enableAnalytics:<?= json_encode(getSetting('analytics_enabled', true)) ?>,
    showThumbs:     true,
    defaultView:    <?= json_encode($defaultView) ?>,
};
</script>
<script src="<?= e($assetBase) ?>/<?= asset('assets/js/viewer.js') ?>"></script>

<?php if ($flipbookEnabled): ?>
<!-- StPageFlip — MIT licence -->
<script src="https://cdn.jsdelivr.net/npm/page-flip@2.0.7/dist/js/page-flip.browser.js"></script>
<script>
window.FLIPBOOK_CONFIG = {
    pdfUrl:    <?= json_encode($pdfUrl) ?>,
    docKey:    <?= (int)$pdf['id'] ?>,
    soundBase: <?= json_encode($assetBase . '/assets/sounds/') ?>,
};
</script>
<script src="<?= e($assetBase) ?>/<?= asset('assets/js/flipbook.js') ?>"></script>
<?php endif; ?>
</body>
</html>
