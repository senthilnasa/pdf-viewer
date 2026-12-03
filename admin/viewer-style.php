<?php
/**
 * Admin: Branding, Favicon & Viewer Header/Footer Manager
 */
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';
require_once ROOT . '/admin/partials/ui.php';

$config   = bootstrap();
$auth->requireRole('admin');

$siteName   = getSetting('site_name', $config['site_name']);
$error      = '';
$errors     = [];   // field => message
$success    = '';

// Limits mirrored in the form attributes
const VS_TITLE_MAX = 120;
const VS_SUBTITLE_MAX = 160;
const VS_FOOTER_MAX = 200;
const VS_SITE_NAME_MAX = 100;
const VS_TAGLINE_MAX = 160;
const VS_IMAGE_MAX = 2 * 1024 * 1024;
$activeTab  = get('tab', 'header');   // header | footer | branding
if (!in_array($activeTab, ['header', 'footer', 'branding'], true)) {
    $activeTab = 'header';   // unknown tab left every panel hidden
}

$pdfManager = new PDF($config);
$allDocs    = $pdfManager->getAll(['status' => 'active']);
$selectedId = (int)get('pdf_id', 0);

// ── Load existing viewer prefs ───────────────────────────────────────────────
$globalPrefsRaw = Database::fetchScalar("SELECT value FROM settings WHERE `key` = 'viewer_global_prefs'");
$globalPrefs    = json_decode($globalPrefsRaw ?: '{}', true) ?: [];

$docPrefsRaw = $selectedId
    ? Database::fetchScalar("SELECT value FROM settings WHERE `key` = ?", ['viewer_prefs_' . $selectedId])
    : null;
$docPrefs = json_decode($docPrefsRaw ?: '{}', true) ?: [];

$defaultPrefs = [
    'show_header'     => true,
    'show_footer'     => true,
    'header_logo'     => '',
    'header_title'    => '',
    'header_subtitle' => '',
    'header_bg'       => '#1e293b',
    'header_color'    => '#ffffff',
    'footer_text'     => $siteName . ' · Powered by PDF Viewer',
    'footer_bg'       => '#0f172a',
    'footer_color'    => '#94a3b8',
    'show_page_num'   => true,
    'show_file_info'  => true,
    'show_share_btn'  => true,
    'show_download'   => true,
    'theme'           => 'dark',
];
$prefs = array_merge($defaultPrefs, $globalPrefs, $docPrefs);

// What the viewer shows when header_title is blank: the document's own title.
$_selDoc       = $selectedId ? $pdfManager->getById($selectedId) : null;
$titleFallback = $_selDoc['title'] ?? 'Document title';

// ── Current branding settings ────────────────────────────────────────────────
$branding = [
    'favicon_url'   => getSetting('favicon_url',  $config['base_url'] . '/assets/images/favicon.svg'),
    'app_icon_url'  => getSetting('app_icon_url',  $config['base_url'] . '/assets/images/favicon.svg'),
    'theme_color'   => getSetting('theme_color',   '#4f46e5'),
    'site_name'     => getSetting('site_name',     $config['site_name']),
    'tagline'       => getSetting('tagline',       ''),
    'login_bg'      => getSetting('login_bg',      '#0f172a'),
];

// Upload helpers: the stored extension is derived from the sniffed MIME type,
// never from the client-supplied filename (which allowed e.g. a PNG/PHP
// polyglot named "logo.phtml" to be written into uploads/).
const BRANDING_IMAGE_TYPES = [
    'image/png'                => 'png',
    'image/jpeg'               => 'jpg',
    'image/gif'                => 'gif',
    'image/webp'               => 'webp',
    'image/svg+xml'            => 'svg',
    'image/x-icon'             => 'ico',
    'image/vnd.microsoft.icon' => 'ico',
];

/** @return array{0:?string,1:?string} [publicUrl, error] */
function storeBrandingImage(array $file, string $prefix, array $allowedMimes, string $baseUrl): array
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
        return [null, 'Image upload failed (error code ' . (int)($file['error'] ?? -1) . ').'];
    }
    if ($file['size'] > 2 * 1024 * 1024) {
        return [null, 'Images must be 2 MB or smaller.'];
    }
    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($file['tmp_name']);
    if (!in_array($mime, $allowedMimes, true) || !isset(BRANDING_IMAGE_TYPES[$mime])) {
        return [null, null];
    }
    $dir = ROOT . '/uploads';
    if (!is_dir($dir) || !is_writable($dir)) {
        return [null, 'Server error: the uploads directory is not writable.'];
    }
    $name = $prefix . date('Ymd_His_') . bin2hex(random_bytes(4)) . '.' . BRANDING_IMAGE_TYPES[$mime];
    if (!move_uploaded_file($file['tmp_name'], $dir . '/' . $name)) {
        return [null, 'Failed to save the uploaded image.'];
    }
    return [$baseUrl . '/uploads/' . $name, null];
}

/** Accept only #rgb / #rrggbb colours (values are written into style="" attributes). */
function hexColor(string $value, string $fallback): string
{
    $value = trim($value);
    return preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $value) ? $value : $fallback;
}

// ── POST handling ────────────────────────────────────────────────────────────
if (isPost()) {
    verifyCsrf();
    $isAjax     = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    $postAction = post('_tab', 'header');

    /* ---------- Header / Footer tab ---------- */
    if (in_array($postAction, ['header', 'footer'])) {
        $newPrefs = [
            'show_header'     => (bool)post('show_header', '0'),
            'show_footer'     => (bool)post('show_footer', '0'),
            'header_logo'     => trim(post('header_logo', '')),
            'header_title'    => trim(post('header_title', '')),
            'header_subtitle' => trim(post('header_subtitle', '')),
            'header_bg'       => hexColor(post('header_bg',    '#1e293b'), '#1e293b'),
            'header_color'    => hexColor(post('header_color', '#ffffff'), '#ffffff'),
            'footer_text'     => trim(post('footer_text',  $siteName)),
            'footer_bg'       => hexColor(post('footer_bg',    '#0f172a'), '#0f172a'),
            'footer_color'    => hexColor(post('footer_color', '#94a3b8'), '#94a3b8'),
            'show_page_num'   => (bool)post('show_page_num',  '0'),
            'show_file_info'  => (bool)post('show_file_info', '0'),
            'show_share_btn'  => (bool)post('show_share_btn', '0'),
            'show_download'   => (bool)post('show_download',  '0'),
            'theme'           => in_array(post('theme'), ['dark','light','auto']) ? post('theme') : 'dark',
        ];

        if (mb_strlen($newPrefs['header_title']) > VS_TITLE_MAX)       $errors['header_title'] = 'Header title must be ' . VS_TITLE_MAX . ' characters or fewer.';
        if (mb_strlen($newPrefs['header_subtitle']) > VS_SUBTITLE_MAX) $errors['header_subtitle'] = 'Subtitle must be ' . VS_SUBTITLE_MAX . ' characters or fewer.';
        if (mb_strlen($newPrefs['footer_text']) > VS_FOOTER_MAX)       $errors['footer_text'] = 'Footer text must be ' . VS_FOOTER_MAX . ' characters or fewer.';
        foreach (['header_bg', 'header_color', 'footer_bg', 'footer_color'] as $_ck) {
            $_raw = trim((string)post($_ck, ''));
            if ($_raw !== '' && !preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $_raw)) $errors[$_ck] = 'Use a hex colour such as #1e293b.';
        }

        // Logo upload
        if (!$errors && !empty($_FILES['logo_file']['name'])) {
            [$url, $uploadError] = storeBrandingImage(
                $_FILES['logo_file'], 'logo_',
                ['image/png', 'image/jpeg', 'image/gif', 'image/svg+xml', 'image/webp'],
                $config['base_url']
            );
            if ($url) {
                $newPrefs['header_logo'] = $url;
            } else {
                $errors['logo_file'] = $uploadError ?? 'Logo must be PNG, JPG, GIF, SVG or WebP.';
            }
        }

        // The logo field is a free-text URL too: only allow http(s) or site-relative paths
        if ($newPrefs['header_logo'] !== '' && !preg_match('#^(https?://|/)#i', $newPrefs['header_logo'])) {
            $errors['header_logo'] = 'Logo URL must start with http://, https:// or /.';
        }

        if (!$errors) {
            $toStore = $newPrefs;
            if (!$selectedId && $toStore['header_title'] === '') {
                // A blank *global* title used to be stored as "" and then
                // blanked the header of every document. Leave it unset so
                // each document falls back to its own title.
                unset($toStore['header_title']);
            }
            $json = json_encode($toStore);
            if ($selectedId) {
                Database::query(
                    "INSERT INTO settings (`key`, value, type) VALUES (?, ?, 'json') ON DUPLICATE KEY UPDATE value = ?",
                    ['viewer_prefs_' . $selectedId, $json, $json]
                );
                $success = 'Viewer style saved for this document.';
            } else {
                Database::query(
                    "INSERT INTO settings (`key`, value, type) VALUES ('viewer_global_prefs', ?, 'json') ON DUPLICATE KEY UPDATE value = ?",
                    [$json, $json]
                );
                $success = 'Global viewer style saved.';
            }
            $prefs = $newPrefs;
        } else {
            // Keep what the user entered (the upload itself can't be kept)
            $prefs = array_merge($prefs, $newPrefs);
            formKeep(true, $postAction);
        }
        $activeTab = $postAction;
    }

    /* ---------- Reset a document to the global style ---------- */
    // "Reset to Global" used to be a plain link back to the global page, which
    // left the per-document override in place.
    if ($postAction === 'reset_doc' && $selectedId) {
        Database::query('DELETE FROM settings WHERE `key` = ?', ['viewer_prefs_' . $selectedId]);
        $success   = 'This document now uses the global viewer style.';
        $prefs     = array_merge($defaultPrefs, $globalPrefs);
        $activeTab = in_array(post('return_tab'), ['header', 'footer'], true) ? post('return_tab') : 'header';
    }

    /* ---------- Branding tab ---------- */
    if ($postAction === 'branding') {
        $newThemeColor = hexColor(post('theme_color', '#4f46e5'), '#4f46e5');
        $newTagline    = trim(post('tagline',     ''));
        $newLoginBg    = hexColor(post('login_bg',    '#0f172a'), '#0f172a');
        $newSiteName   = trim(post('site_name',   $siteName));

        if ($newSiteName === '')                          $errors['site_name'] = 'Application name is required.';
        elseif (mb_strlen($newSiteName) > VS_SITE_NAME_MAX) $errors['site_name'] = 'Application name must be ' . VS_SITE_NAME_MAX . ' characters or fewer.';
        if (mb_strlen($newTagline) > VS_TAGLINE_MAX)      $errors['tagline'] = 'Tagline must be ' . VS_TAGLINE_MAX . ' characters or fewer.';
        foreach (['theme_color', 'login_bg'] as $_ck) {
            $_raw = trim((string)post($_ck, ''));
            if ($_raw !== '' && !preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $_raw)) $errors[$_ck] = 'Use a hex colour such as #4f46e5.';
        }

        if (!$errors) {
            setSetting('theme_color', $newThemeColor, 'string');
            setSetting('tagline',     $newTagline,     'string');
            setSetting('login_bg',    $newLoginBg,     'string');
            setSetting('site_name',   $newSiteName,    'string');
        }

        // Favicon upload
        if (!$errors) foreach ([
            'favicon_file' => ['favicon_url',  'favicon_'],
            'icon_file'    => ['app_icon_url',  'app_icon_'],
        ] as $field => [$settingKey, $prefix]) {
            if (!empty($_FILES[$field]['name'])) {
                [$url, $uploadError] = storeBrandingImage(
                    $_FILES[$field], $prefix, array_keys(BRANDING_IMAGE_TYPES), $config['base_url']
                );
                if ($url) {
                    setSetting($settingKey, $url, 'string');
                } else {
                    $errors[$field] = $uploadError ?? 'Icon must be a PNG, JPG, GIF, SVG, WebP or ICO image.';
                }
            }
        }

        if ($errors) {
            formKeep(true, 'branding');
            $branding = array_merge($branding, [
                'site_name'   => $newSiteName,
                'tagline'     => $newTagline,
                'theme_color' => trim((string)post('theme_color', $branding['theme_color'])),
                'login_bg'    => trim((string)post('login_bg', $branding['login_bg'])),
            ]);
        } else {
            $success = 'Branding settings saved.';
            $branding = [
                'favicon_url'  => getSetting('favicon_url',  $config['base_url'] . '/assets/images/favicon.svg'),
                'app_icon_url' => getSetting('app_icon_url', $config['base_url'] . '/assets/images/favicon.svg'),
                'theme_color'  => getSetting('theme_color',  '#4f46e5'),
                'site_name'    => getSetting('site_name',    $config['site_name']),
                'tagline'      => getSetting('tagline',      ''),
                'login_bg'     => getSetting('login_bg',     '#0f172a'),
            ];
        }
        $activeTab = 'branding';
    }

    if (!in_array($postAction, ['header', 'footer', 'branding', 'reset_doc'], true) || ($postAction === 'reset_doc' && !$selectedId)) {
        $error = 'Unknown request — please reload the page and try again.';
    }
    if ($errors && !$error) {
        $error = count($errors) === 1 ? reset($errors) : 'Please fix the ' . count($errors) . ' highlighted fields — nothing was saved.';
    }

    if ($isAjax) {
        header('Content-Type: application/json');
        $resp = ['success' => !$error, 'message' => $error ?: $success, 'reload' => !$error];
        if ($errors) $resp['errors'] = $errors;
        echo json_encode($resp);
        exit;
    }
}
?>
<?php
/** data-server-error attribute for a field that failed server validation. */
function vsErr(string $name): string
{
    global $errors;
    return isset($errors[$name]) ? ' data-server-error="' . e($errors[$name]) . '"' : '';
}
$_selDocTitle = $_selDoc['title'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Branding &amp; Viewer Style — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
    <script src="../<?= asset('assets/js/admin-ajax.js') ?>" defer></script>
    <style>
        /* ── Live preview ── */
        .preview-wrap {
            border: 1px solid var(--border); border-radius: var(--radius);
            overflow: hidden;
        }
        .preview-header {
            display: flex; align-items: center; justify-content: space-between;
            padding: .75rem 1.25rem; transition: background .2s, color .2s; gap: .75rem;
        }
        .preview-footer {
            display: flex; align-items: center; justify-content: space-between;
            padding: .5rem 1.25rem; font-size: .8125rem; gap: .75rem;
            transition: background .2s, color .2s;
        }
        .preview-canvas {
            height: 96px;
            background-color: #f1f5f9;
            background-image: radial-gradient(circle at 1px 1px, rgba(15,23,42,.08) 1px, transparent 0);
            background-size: 14px 14px;
            display: flex; align-items: center; justify-content: center;
            color: var(--text-faint); font-size: .75rem; letter-spacing: .04em; text-transform: uppercase; font-weight: 600;
        }
        .preview-logo { height: 34px; border-radius: 4px; object-fit: contain; }
        .preview-logo-ph {
            width: 34px; height: 34px; border-radius: 6px;
            background: rgba(255,255,255,.18); display: flex;
            align-items: center; justify-content: center;
        }
        .preview-actions { display: flex; gap: .375rem; font-size: .75rem; opacity: .9; flex-wrap: wrap; justify-content: flex-end; }
        .preview-pill { background: rgba(255,255,255,.16); padding: .2rem .55rem; border-radius: 4px; white-space: nowrap; }

        /* ── Icons ── */
        .icon-preview-row { display: flex; gap: 1rem; flex-wrap: wrap; align-items: stretch; margin-bottom: 1.25rem; }
        .icon-preview-box {
            border: 1px solid var(--border); border-radius: var(--radius); padding: 1rem;
            text-align: center; min-width: 130px; background: var(--bg-secondary);
        }
        .icon-preview-box img, .icon-preview-box .icon-ph {
            width: 56px; height: 56px; border-radius: 12px; object-fit: contain;
            display: block; margin: 0 auto .5rem; border: 1px solid var(--border); background: var(--bg);
        }
        .icon-preview-box .icon-ph { background: var(--primary); display: flex; align-items: center; justify-content: center; }
        .icon-label { font-size: .6875rem; color: var(--text-muted); font-weight: 600; text-transform: uppercase; letter-spacing: .05em; }

        /* ── Colour inputs ── */
        .color-row { display: flex; gap: .5rem; align-items: center; }
        .color-picker { width: 38px; height: 38px; padding: 3px; border: 1px solid var(--border-strong); border-radius: var(--radius); cursor: pointer; background: var(--bg); flex-shrink: 0; }
        .color-row .form-control { width: 120px; font-family: var(--font-mono); text-transform: lowercase; }

        .page-header form .form-control { min-width: 220px; }
        @media (max-width: 640px) {
            .preview-header { flex-wrap: wrap; }
            .page-header form { flex: 1; width: 100%; }
            .page-header form .form-control { min-width: 0; width: 100%; }
        }

        /* ── Theme selector ── */
        .theme-cards { display: flex; gap: .5rem; flex-wrap: wrap; }
        .theme-card {
            position: relative;
            border: 1px solid var(--border-strong); border-radius: var(--radius); padding: .5rem .875rem;
            cursor: pointer; display: flex; align-items: center; gap: .5rem;
            font-size: .8125rem; font-weight: 500; color: var(--text-secondary); background: var(--bg);
            transition: border-color .15s, background-color .15s, box-shadow .15s;
        }
        .theme-card:hover { border-color: #b4bcc8; }
        .theme-card:has(input:checked) { border-color: var(--primary); background: var(--primary-soft); color: var(--text); box-shadow: 0 0 0 1px var(--primary) inset; }
        .theme-card:has(input:focus-visible) { box-shadow: var(--ring); }
        .theme-card input { position: absolute; opacity: 0; pointer-events: none; }
        .theme-swatch { width: 18px; height: 18px; border-radius: 50%; border: 1px solid rgba(0,0,0,.12); }

        .toggle-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(210px, 1fr)); gap: .75rem 1rem; }
        .scope-select { display: flex; gap: .5rem; align-items: center; margin: 0; }
    </style>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">

        <div class="page-header">
            <div class="page-header-text">
                <h1>Branding &amp; viewer style</h1>
                <p class="page-subtitle">Favicon, app icon and the header / footer shown around every document.</p>
            </div>
            <div class="page-actions">
                <form method="GET" class="scope-select" data-novalidate>
                    <input type="hidden" name="tab" value="<?= e($activeTab) ?>">
                    <label class="sr-only" for="scopeSelect">Apply style to</label>
                    <select name="pdf_id" id="scopeSelect" class="form-control" onchange="this.form.submit()">
                        <option value="">Global — all documents</option>
                        <?php foreach ($allDocs as $d): ?>
                        <option value="<?= (int)$d['id'] ?>" <?= $selectedId === (int)$d['id'] ? 'selected' : '' ?>><?= e(mb_substr($d['title'],0,38)) ?></option>
                        <?php endforeach; ?>
                    </select>
                </form>
                <?php if ($selectedId && $_selDoc): ?>
                <a href="<?= e($config['base_url']) ?>/pdf/<?= e(rawurlencode($_selDoc['slug'])) ?>" target="_blank" rel="noopener" class="btn btn-outline"><?= icon('eye', 16) ?>Preview</a>
                <?php endif; ?>
            </div>
        </div>

        <?php if ($error && !$errors): ?><?= alertBox('error', $error) ?><?php endif; ?>
        <?php if ($errors): ?><?= alertBox('error', count($errors) === 1 ? 'Please fix the highlighted field — nothing was saved.' : 'Please fix the ' . count($errors) . ' highlighted fields — nothing was saved.') ?><?php endif; ?>
        <?php if ($success): ?><?= alertBox('success', $success) ?><?php endif; ?>

        <?php if ($selectedId): ?>
        <div class="alert alert-info"><?= icon('info', 16) ?><div>Editing the style for <strong><?= e($_selDocTitle) ?></strong> only. Anything you don&rsquo;t change here falls back to the global style.</div></div>
        <?php endif; ?>

        <!-- ── Tab navigation ── -->
        <div class="tab-nav" role="tablist">
            <button type="button" role="tab" class="tab-btn <?= $activeTab==='header'   ? 'active' : '' ?>" onclick="switchTab('header')"><?= icon('layout', 16) ?>Header</button>
            <button type="button" role="tab" class="tab-btn <?= $activeTab==='footer'   ? 'active' : '' ?>" onclick="switchTab('footer')"><?= icon('menu', 16) ?>Footer</button>
            <button type="button" role="tab" class="tab-btn <?= $activeTab==='branding' ? 'active' : '' ?>" onclick="switchTab('branding')"><?= icon('palette', 16) ?>Branding &amp; icons</button>
        </div>

        <!-- ═══════════════════════════ TAB: HEADER ═══════════════════════════ -->
        <div class="tab-panel <?= $activeTab==='header' ? 'active' : '' ?>" id="panel-header" role="tabpanel">
            <form method="POST" enctype="multipart/form-data" data-ajax data-dirty-track class="vs-grid">
                <?= csrfField() ?>
                <input type="hidden" name="_tab" value="header">
                <?php if ($selectedId): ?><input type="hidden" name="pdf_id" value="<?= $selectedId ?>"><?php endif; ?>

                <section class="settings-section vs-preview">
                    <div class="settings-section-info">
                        <h2>Preview</h2>
                        <p>Updates as you type. This is roughly how the bar above the document looks.</p>
                    </div>
                    <div class="settings-section-body">
                        <div class="preview-wrap">
                            <div class="preview-header" id="pvHeader"
                                 style="background:<?= e($prefs['header_bg']) ?>;color:<?= e($prefs['header_color']) ?>;<?= $prefs['show_header'] ? '' : 'display:none' ?>">
                                <div style="display:flex;align-items:center;gap:.75rem;min-width:0">
                                    <?php if ($prefs['header_logo']): ?>
                                    <img src="<?= e($prefs['header_logo']) ?>" class="preview-logo" id="pvLogo" alt="">
                                    <?php else: ?>
                                    <div class="preview-logo-ph" id="pvLogo"><?= icon('document', 18) ?></div>
                                    <?php endif; ?>
                                    <div style="min-width:0">
                                        <div style="font-weight:600;font-size:.9rem" id="pvTitle"><?= e($prefs['header_title'] ?: $titleFallback) ?></div>
                                        <div style="font-size:.75rem;opacity:.72" id="pvSubtitle"><?= e($prefs['header_subtitle']) ?></div>
                                    </div>
                                </div>
                                <div class="preview-actions">
                                    <span id="pvFileInfo" class="preview-pill" style="<?= $prefs['show_file_info']?'':'display:none' ?>">12 pages · 2.4 MB</span>
                                    <span id="pvShare" class="preview-pill" style="<?= $prefs['show_share_btn']?'':'display:none' ?>">Share</span>
                                    <span id="pvDownload" class="preview-pill" style="<?= $prefs['show_download']?'':'display:none' ?>">Download</span>
                                </div>
                            </div>
                            <div class="preview-canvas">Document</div>
                        </div>
                    </div>
                </section>

                <section class="settings-section">
                    <div class="settings-section-info">
                        <h2>Header</h2>
                        <p>Title, colours and logo of the bar shown above the document.</p>
                    </div>
                    <div class="settings-section-body">
                        <div class="card"><div class="card-body">
                            <div class="toggle-row">
                                <div class="toggle-row-text"><div class="toggle-row-title">Show header</div><div class="toggle-row-desc">Turn off for a chrome-less, full-height viewer.</div></div>
                                <label class="toggle-label"><input type="checkbox" name="show_header" value="1" aria-label="Show header" <?= $prefs['show_header']?'checked':'' ?>
                                       onchange="el('pvHeader').style.display=this.checked?'':'none'"></label>
                            </div>
                            <hr class="section-divider">
                            <div class="grid-2">
                                <div class="form-group">
                                    <label class="form-label" for="vsHeaderTitle">Header title</label>
                                    <input type="text" name="header_title" id="vsHeaderTitle" class="form-control" maxlength="<?= VS_TITLE_MAX ?>" data-counter
                                           value="<?= e($prefs['header_title']) ?>"
                                           placeholder="<?= e($titleFallback) ?>"
                                           data-fallback="<?= e($titleFallback) ?>"
                                           oninput="el('pvTitle').textContent=this.value||this.dataset.fallback"<?= vsErr('header_title') ?>>
                                    <small class="form-hint">Leave empty to use each document&rsquo;s title.</small>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="vsHeaderSub">Subtitle / tagline</label>
                                    <input type="text" name="header_subtitle" id="vsHeaderSub" class="form-control" maxlength="<?= VS_SUBTITLE_MAX ?>" data-counter
                                           value="<?= e($prefs['header_subtitle']) ?>"
                                           placeholder="e.g. Annual Report 2025"
                                           oninput="el('pvSubtitle').textContent=this.value"<?= vsErr('header_subtitle') ?>>
                                </div>
                            </div>
                            <div class="grid-2">
                                <div class="form-group">
                                    <label class="form-label" for="hdrBgTxt">Background colour</label>
                                    <div class="color-row">
                                        <input type="color" name="header_bg" class="color-picker" aria-label="Pick header background colour"
                                               value="<?= e($prefs['header_bg']) ?>"
                                               oninput="syncColor(this,'pvHeader','background','hdrBgTxt')"<?= vsErr('header_bg') ?>>
                                        <input type="text" id="hdrBgTxt" class="form-control" maxlength="7" data-hex-color data-label="Background colour" spellcheck="false"
                                               value="<?= e($prefs['header_bg']) ?>"
                                               oninput="syncTextColor(this,'pvHeader','background','header_bg')">
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="hdrColTxt">Text colour</label>
                                    <div class="color-row">
                                        <input type="color" name="header_color" class="color-picker" aria-label="Pick header text colour"
                                               value="<?= e($prefs['header_color']) ?>"
                                               oninput="syncColor(this,'pvHeader','color','hdrColTxt')"<?= vsErr('header_color') ?>>
                                        <input type="text" id="hdrColTxt" class="form-control" maxlength="7" data-hex-color data-label="Text colour" spellcheck="false"
                                               value="<?= e($prefs['header_color']) ?>"
                                               oninput="syncTextColor(this,'pvHeader','color','header_color')">
                                    </div>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="vsLogo">Logo</label>
                                <?php if ($prefs['header_logo']): ?>
                                <div style="margin-bottom:.625rem;display:flex;align-items:center;gap:.75rem">
                                    <img src="<?= e($prefs['header_logo']) ?>" alt="Current logo" style="height:40px;border-radius:6px;border:1px solid var(--border);background:var(--bg-secondary);padding:2px">
                                    <span class="text-muted" style="font-size:.8125rem">Current logo</span>
                                </div>
                                <input type="hidden" name="header_logo" value="<?= e($prefs['header_logo']) ?>">
                                <?php endif; ?>
                                <input type="file" name="logo_file" id="vsLogo" class="form-control" accept=".png,.jpg,.jpeg,.gif,.svg,.webp,image/png,image/jpeg,image/gif,image/svg+xml,image/webp"
                                       data-max-size="<?= VS_IMAGE_MAX ?>" data-msg-type="The logo must be a PNG, JPG, GIF, SVG or WebP image."
                                       onchange="previewUpload(this,'pvLogo','img')"<?= vsErr('logo_file') ?><?= vsErr('header_logo') ?>>
                                <small class="form-hint">PNG, JPG, SVG or WebP, up to 2 MB — about 36–50 px tall looks best.</small>
                            </div>
                            <hr class="section-divider">
                            <div class="form-section-title">Header buttons</div>
                            <div class="toggle-grid">
                                <label class="toggle-label">
                                    <input type="checkbox" name="show_file_info" value="1" <?= $prefs['show_file_info']?'checked':'' ?>
                                           onchange="el('pvFileInfo').style.display=this.checked?'':'none'">
                                    <span>File info (pages, size)</span>
                                </label>
                                <label class="toggle-label">
                                    <input type="checkbox" name="show_share_btn" value="1" <?= $prefs['show_share_btn']?'checked':'' ?>
                                           onchange="el('pvShare').style.display=this.checked?'':'none'">
                                    <span>Share button</span>
                                </label>
                                <label class="toggle-label">
                                    <input type="checkbox" name="show_download" value="1" <?= $prefs['show_download']?'checked':'' ?>
                                           onchange="el('pvDownload').style.display=this.checked?'':'none'">
                                    <span>Download button</span>
                                </label>
                            </div>
                        </div></div>
                    </div>
                </section>

                <section class="settings-section">
                    <div class="settings-section-info">
                        <h2>Canvas theme</h2>
                        <p>Background behind the pages. &ldquo;Auto&rdquo; follows the visitor&rsquo;s system setting.</p>
                    </div>
                    <div class="settings-section-body">
                        <div class="card"><div class="card-body">
                            <div class="theme-cards" role="radiogroup" aria-label="Canvas theme">
                                <?php foreach (['dark'=>['Dark','#0f172a'],'light'=>['Light','#f8fafc'],'auto'=>['Auto (system)','linear-gradient(90deg,#0f172a 50%,#f8fafc 50%)']] as $val => [$label, $bg]): ?>
                                <label class="theme-card">
                                    <input type="radio" name="theme" value="<?= $val ?>" <?= $prefs['theme']===$val?'checked':'' ?>>
                                    <span class="theme-swatch" style="background:<?= $bg ?>"></span>
                                    <?= $label ?>
                                </label>
                                <?php endforeach; ?>
                            </div>
                        </div></div>
                    </div>
                </section>

                <!-- Pass footer values through so they are not lost on header save -->
                <input type="hidden" name="show_footer"  value="<?= $prefs['show_footer']  ? '1' : '0' ?>">
                <input type="hidden" name="footer_text"  value="<?= e($prefs['footer_text']) ?>">
                <input type="hidden" name="footer_bg"    value="<?= e($prefs['footer_bg']) ?>">
                <input type="hidden" name="footer_color" value="<?= e($prefs['footer_color']) ?>">
                <input type="hidden" name="show_page_num" value="<?= $prefs['show_page_num'] ? '1' : '0' ?>">

                <div class="form-savebar">
                    <span class="savebar-status"><span class="when-clean"><?= $selectedId ? 'Document style' : 'Global style' ?> · all changes saved</span><span class="when-dirty">You have unsaved changes</span></span>
                    <?php if ($selectedId): ?>
                    <button type="submit" form="resetDocForm-header" class="btn btn-ghost">Reset to global</button>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary"><?= icon('check', 16) ?>Save header</button>
                </div>
            </form>
            <?php if ($selectedId): ?>
            <form method="POST" id="resetDocForm-header" data-ajax onsubmit="return confirm('Remove this document’s custom style and use the global style?')">
                <?= csrfField() ?>
                <input type="hidden" name="_tab" value="reset_doc">
                <input type="hidden" name="return_tab" value="header">
            </form>
            <?php endif; ?>
        </div><!-- /panel-header -->


        <!-- ═══════════════════════════ TAB: FOOTER ═══════════════════════════ -->
        <div class="tab-panel <?= $activeTab==='footer' ? 'active' : '' ?>" id="panel-footer" role="tabpanel">
            <form method="POST" enctype="multipart/form-data" data-ajax data-dirty-track class="vs-grid">
                <?= csrfField() ?>
                <input type="hidden" name="_tab" value="footer">
                <?php if ($selectedId): ?><input type="hidden" name="pdf_id" value="<?= $selectedId ?>"><?php endif; ?>

                <section class="settings-section vs-preview">
                    <div class="settings-section-info">
                        <h2>Preview</h2>
                        <p>The bar below the document.</p>
                    </div>
                    <div class="settings-section-body">
                        <div class="preview-wrap">
                            <div class="preview-canvas">Document</div>
                            <div class="preview-footer" id="pvFooter"
                                 style="background:<?= e($prefs['footer_bg']) ?>;color:<?= e($prefs['footer_color']) ?>;<?= $prefs['show_footer'] ? '' : 'display:none' ?>">
                                <span id="pvFooterText"><?= e($prefs['footer_text']) ?></span>
                                <span id="pvPageNum" style="<?= $prefs['show_page_num']?'':'display:none' ?>">Page 1 of 12</span>
                                <span class="hide-sm"><?= e($siteName) ?></span>
                            </div>
                        </div>
                    </div>
                </section>

                <section class="settings-section">
                    <div class="settings-section-info">
                        <h2>Footer</h2>
                        <p>Text and colours of the footer bar.</p>
                    </div>
                    <div class="settings-section-body">
                        <div class="card"><div class="card-body">
                            <div class="toggle-row">
                                <div class="toggle-row-text"><div class="toggle-row-title">Show footer</div></div>
                                <label class="toggle-label"><input type="checkbox" name="show_footer" value="1" aria-label="Show footer" <?= $prefs['show_footer']?'checked':'' ?>
                                       onchange="el('pvFooter').style.display=this.checked?'':'none'"></label>
                            </div>
                            <div class="toggle-row">
                                <div class="toggle-row-text"><div class="toggle-row-title">Page number</div><div class="toggle-row-desc">&ldquo;Page 1 of 12&rdquo; in the centre of the footer.</div></div>
                                <label class="toggle-label"><input type="checkbox" name="show_page_num" value="1" aria-label="Show page number" <?= $prefs['show_page_num']?'checked':'' ?>
                                       onchange="el('pvPageNum').style.display=this.checked?'':'none'"></label>
                            </div>
                            <hr class="section-divider">
                            <div class="form-group">
                                <label class="form-label" for="vsFooterText">Left-side text</label>
                                <input type="text" name="footer_text" id="vsFooterText" class="form-control" maxlength="<?= VS_FOOTER_MAX ?>" data-counter
                                       value="<?= e($prefs['footer_text']) ?>"
                                       oninput="el('pvFooterText').textContent=this.value"<?= vsErr('footer_text') ?>>
                                <small class="form-hint">e.g. your company name or a copyright notice.</small>
                            </div>
                            <div class="grid-2">
                                <div class="form-group">
                                    <label class="form-label" for="ftrBgTxt">Background colour</label>
                                    <div class="color-row">
                                        <input type="color" name="footer_bg" class="color-picker" aria-label="Pick footer background colour"
                                               value="<?= e($prefs['footer_bg']) ?>"
                                               oninput="syncColor(this,'pvFooter','background','ftrBgTxt')"<?= vsErr('footer_bg') ?>>
                                        <input type="text" id="ftrBgTxt" class="form-control" maxlength="7" data-hex-color data-label="Background colour" spellcheck="false"
                                               value="<?= e($prefs['footer_bg']) ?>"
                                               oninput="syncTextColor(this,'pvFooter','background','footer_bg')">
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="ftrColTxt">Text colour</label>
                                    <div class="color-row">
                                        <input type="color" name="footer_color" class="color-picker" aria-label="Pick footer text colour"
                                               value="<?= e($prefs['footer_color']) ?>"
                                               oninput="syncColor(this,'pvFooter','color','ftrColTxt')"<?= vsErr('footer_color') ?>>
                                        <input type="text" id="ftrColTxt" class="form-control" maxlength="7" data-hex-color data-label="Text colour" spellcheck="false"
                                               value="<?= e($prefs['footer_color']) ?>"
                                               oninput="syncTextColor(this,'pvFooter','color','footer_color')">
                                    </div>
                                </div>
                            </div>
                        </div></div>
                    </div>
                </section>

                <!-- Pass header values through so they are not lost on footer save -->
                <input type="hidden" name="show_header"     value="<?= $prefs['show_header']     ? '1' : '0' ?>">
                <input type="hidden" name="header_title"    value="<?= e($prefs['header_title']) ?>">
                <input type="hidden" name="header_subtitle" value="<?= e($prefs['header_subtitle']) ?>">
                <input type="hidden" name="header_bg"       value="<?= e($prefs['header_bg']) ?>">
                <input type="hidden" name="header_color"    value="<?= e($prefs['header_color']) ?>">
                <input type="hidden" name="header_logo"     value="<?= e($prefs['header_logo']) ?>">
                <input type="hidden" name="show_file_info"  value="<?= $prefs['show_file_info']  ? '1' : '0' ?>">
                <input type="hidden" name="show_share_btn"  value="<?= $prefs['show_share_btn']  ? '1' : '0' ?>">
                <input type="hidden" name="show_download"   value="<?= $prefs['show_download']   ? '1' : '0' ?>">
                <input type="hidden" name="theme"           value="<?= e($prefs['theme']) ?>">

                <div class="form-savebar">
                    <span class="savebar-status"><span class="when-clean"><?= $selectedId ? 'Document style' : 'Global style' ?> · all changes saved</span><span class="when-dirty">You have unsaved changes</span></span>
                    <?php if ($selectedId): ?>
                    <button type="submit" form="resetDocForm-footer" class="btn btn-ghost">Reset to global</button>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-primary"><?= icon('check', 16) ?>Save footer</button>
                </div>
            </form>
            <?php if ($selectedId): ?>
            <form method="POST" id="resetDocForm-footer" data-ajax onsubmit="return confirm('Remove this document’s custom style and use the global style?')">
                <?= csrfField() ?>
                <input type="hidden" name="_tab" value="reset_doc">
                <input type="hidden" name="return_tab" value="footer">
            </form>
            <?php endif; ?>
        </div><!-- /panel-footer -->


        <!-- ═══════════════════════════ TAB: BRANDING & ICONS ═══════════════════════════ -->
        <div class="tab-panel <?= $activeTab==='branding' ? 'active' : '' ?>" id="panel-branding" role="tabpanel">
            <form method="POST" enctype="multipart/form-data" data-ajax data-dirty-track>
                <?= csrfField() ?>
                <input type="hidden" name="_tab" value="branding">

                <section class="settings-section">
                    <div class="settings-section-info">
                        <h2>Site identity</h2>
                        <p>Name and colours used across the site, browser tabs and the admin panel. These are global.</p>
                    </div>
                    <div class="settings-section-body">
                        <div class="card"><div class="card-body">
                            <div class="grid-2">
                                <div class="form-group">
                                    <label class="form-label" for="vsSiteName">Application name<?= reqMark() ?></label>
                                    <input type="text" name="site_name" id="vsSiteName" class="form-control" required maxlength="<?= VS_SITE_NAME_MAX ?>" data-counter
                                           value="<?= e(old('site_name', $branding['site_name'], 'branding')) ?>"
                                           oninput="el('pvTabTitle').textContent=this.value"<?= vsErr('site_name') ?>>
                                    <small class="form-hint">Shown in browser tabs and the admin sidebar.</small>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="vsTagline">Tagline<span class="optional">(optional)</span></label>
                                    <input type="text" name="tagline" id="vsTagline" class="form-control" maxlength="<?= VS_TAGLINE_MAX ?>" data-counter
                                           value="<?= e(old('tagline', $branding['tagline'], 'branding')) ?>"
                                           placeholder="e.g. Document sharing made easy"<?= vsErr('tagline') ?>>
                                </div>
                            </div>
                            <div class="grid-2">
                                <div class="form-group">
                                    <label class="form-label" for="brandColTxt">Brand colour</label>
                                    <div class="color-row">
                                        <input type="color" name="theme_color" class="color-picker" aria-label="Pick brand colour"
                                               value="<?= e(preg_match('/^#[0-9a-f]{6}$/i', $branding['theme_color']) ? $branding['theme_color'] : '#4f46e5') ?>"
                                               oninput="brandColTxt.value=this.value"<?= vsErr('theme_color') ?>>
                                        <input type="text" id="brandColTxt" class="form-control" maxlength="7" data-hex-color data-label="Brand colour" spellcheck="false"
                                               value="<?= e($branding['theme_color']) ?>"
                                               oninput="if(/^#[0-9a-f]{6}$/i.test(this.value))this.previousElementSibling.value=this.value">
                                    </div>
                                    <small class="form-hint">Buttons, active states and the mobile browser theme colour.</small>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="loginBgTxt">Login page background</label>
                                    <div class="color-row">
                                        <input type="color" name="login_bg" class="color-picker" aria-label="Pick login background colour"
                                               value="<?= e(preg_match('/^#[0-9a-f]{6}$/i', $branding['login_bg']) ? $branding['login_bg'] : '#0f172a') ?>"
                                               oninput="loginBgTxt.value=this.value"<?= vsErr('login_bg') ?>>
                                        <input type="text" id="loginBgTxt" class="form-control" maxlength="7" data-hex-color data-label="Login background" spellcheck="false"
                                               value="<?= e($branding['login_bg']) ?>"
                                               oninput="if(/^#[0-9a-f]{6}$/i.test(this.value))this.previousElementSibling.value=this.value">
                                    </div>
                                </div>
                            </div>
                        </div></div>
                    </div>
                </section>

                <section class="settings-section">
                    <div class="settings-section-info">
                        <h2>Favicon &amp; app icon</h2>
                        <p>The browser-tab icon and the icon used when the site is added to a home screen.</p>
                    </div>
                    <div class="settings-section-body">
                        <div class="card"><div class="card-body">
                            <div class="icon-preview-row">
                                <div class="icon-preview-box">
                                    <?php if ($branding['favicon_url']): ?>
                                    <img src="<?= e($branding['favicon_url']) ?>" id="pvFavicon" alt="Favicon">
                                    <?php else: ?>
                                    <div class="icon-ph" id="pvFavicon"><svg xmlns="http://www.w3.org/2000/svg" fill="white" viewBox="0 0 24 24" width="28" height="28"><path d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg></div>
                                    <?php endif; ?>
                                    <div class="icon-label">Favicon</div>
                                </div>
                                <div class="icon-preview-box">
                                    <?php if ($branding['app_icon_url']): ?>
                                    <img src="<?= e($branding['app_icon_url']) ?>" id="pvAppIcon" alt="App icon">
                                    <?php else: ?>
                                    <div class="icon-ph" id="pvAppIcon"><svg xmlns="http://www.w3.org/2000/svg" fill="white" viewBox="0 0 24 24" width="28" height="28"><path d="M7 21h10a2 2 0 002-2V9.414a1 1 0 00-.293-.707l-5.414-5.414A1 1 0 0012.586 3H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg></div>
                                    <?php endif; ?>
                                    <div class="icon-label">App icon</div>
                                </div>
                                <div class="icon-preview-box" style="flex:1;min-width:200px;text-align:left">
                                    <div class="icon-label" style="margin-bottom:.625rem">Browser tab</div>
                                    <div style="display:flex;align-items:center;gap:.5rem;background:var(--bg);border-radius:8px 8px 0 0;padding:.45rem .75rem;border:1px solid var(--border);border-bottom:none;max-width:240px">
                                        <img src="<?= e($branding['favicon_url'] ?: $config['base_url'].'/assets/images/favicon.svg') ?>" id="pvTabIcon" alt="" style="width:16px;height:16px;border-radius:2px">
                                        <span id="pvTabTitle" style="font-size:.75rem;color:var(--text-secondary);white-space:nowrap;overflow:hidden;text-overflow:ellipsis"><?= e(old('site_name', $branding['site_name'], 'branding')) ?></span>
                                    </div>
                                    <div style="background:var(--bg);border:1px solid var(--border);border-radius:0 4px 4px 4px;padding:.4rem .75rem">
                                        <div style="height:6px;background:var(--bg-subtle);border-radius:3px;width:70%"></div>
                                    </div>
                                </div>
                            </div>

                            <div class="grid-2">
                                <div class="form-group">
                                    <label class="form-label" for="vsFavicon">Favicon</label>
                                    <input type="file" name="favicon_file" id="vsFavicon" class="form-control" accept=".ico,.png,.jpg,.jpeg,.gif,.svg,.webp,image/*"
                                           data-max-size="<?= VS_IMAGE_MAX ?>" data-msg-type="The favicon must be an ICO, PNG, JPG, GIF, SVG or WebP image."
                                           onchange="previewUpload(this,'pvFavicon','img'); previewUpload(this,'pvTabIcon','img')"<?= vsErr('favicon_file') ?>>
                                    <small class="form-hint">SVG or 32×32 PNG recommended · up to 2 MB.</small>
                                </div>
                                <div class="form-group">
                                    <label class="form-label" for="vsAppIcon">App icon (PWA / Apple touch)</label>
                                    <input type="file" name="icon_file" id="vsAppIcon" class="form-control" accept=".png,.jpg,.jpeg,.gif,.svg,.webp,image/*"
                                           data-max-size="<?= VS_IMAGE_MAX ?>" data-msg-type="The app icon must be a PNG, JPG, GIF, SVG or WebP image."
                                           onchange="previewUpload(this,'pvAppIcon','img')"<?= vsErr('icon_file') ?>>
                                    <small class="form-hint">PNG 180×180 or 192×192 recommended · up to 2 MB.</small>
                                </div>
                            </div>
                        </div></div>
                    </div>
                </section>

                <div class="form-savebar">
                    <span class="savebar-status"><span class="when-clean">All changes saved</span><span class="when-dirty">You have unsaved changes</span></span>
                    <button type="submit" class="btn btn-primary"><?= icon('check', 16) ?>Save branding</button>
                </div>
            </form>
        </div><!-- /panel-branding -->

    </div><!-- /admin-content -->
</div><!-- /admin-main -->

<script>
/* ── helpers ── */
function el(id) { return document.getElementById(id); }

function syncColor(picker, previewId, prop, txtId) {
    el(previewId).style[prop] = picker.value;
    var t = el(txtId);
    t.value = picker.value;
    t.dispatchEvent(new Event('input', { bubbles: true })); // re-validate the text field
}
function syncTextColor(txt, previewId, prop, inputName) {
    if (/^#([0-9a-f]{3}|[0-9a-f]{6})$/i.test(txt.value)) {
        el(previewId).style[prop] = txt.value;
        // keep the linked colour picker in sync (it needs #rrggbb)
        var v = txt.value.length === 4 ? '#' + txt.value.slice(1).split('').map(function (c) { return c + c; }).join('') : txt.value;
        txt.form.querySelectorAll('input[name="' + inputName + '"]').forEach(function (p) { if (p.type === 'color') p.value = v; });
    }
}
function previewUpload(input, targetId, type) {
    const file = input.files[0];
    if (!file || !/^image\//.test(file.type)) return;
    const url = URL.createObjectURL(file);
    const t = el(targetId);
    if (type === 'img') {
        if (t.tagName === 'IMG') {
            t.src = url;
        } else {
            // replace placeholder div with img
            const img = document.createElement('img');
            img.src = url;
            img.id  = targetId;
            img.style.cssText = t.style.cssText;
            img.className = t.className;
            t.replaceWith(img);
        }
    }
}

/* ── tab switching ── */
function switchTab(name) {
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.querySelectorAll('.tab-panel').forEach(p => p.classList.remove('active'));
    document.querySelector(`.tab-btn[onclick="switchTab('${name}')"]`).classList.add('active');
    el('panel-' + name).classList.add('active');
    // update URL without reload
    const u = new URL(location.href);
    u.searchParams.set('tab', name);
    history.replaceState(null, '', u);
    // the scope selector keeps the tab when switching documents
    var scopeTab = document.querySelector('.scope-select input[name=tab]');
    if (scopeTab) scopeTab.value = name;
}
</script>
</body>
</html>
