<?php
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';
require_once ROOT . '/admin/partials/ui.php';

$config = bootstrap();
$auth->requireRole('admin');

$user     = $auth->currentUser();
$siteName = getSetting('site_name', $config['site_name']);
$error    = '';
$errors   = [];   // field => message (shown inline, also returned to AJAX)
$success  = '';

// Validation rules — mirrored in the HTML attributes below
const SET_SITE_NAME_MAX = 100;
const SET_TEXT_MAX      = 255;
const GA_ID_PATTERN     = '^G-[A-Za-z0-9]{4,20}$';
const DOMAIN_LIST_PATTERN = '^\s*[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+(\s*,\s*[A-Za-z0-9-]+(\.[A-Za-z0-9-]+)+)*\s*,?\s*$';

/** Full http(s) URL check shared by base_url and the OAuth redirect URI. */
function isHttpUrl(string $v): bool
{
    return (bool)filter_var($v, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $v);
}

if (isPost()) {
    verifyCsrf();
    $isAjax = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';

    $action = (string)post('_action', 'save');

    if ($action === 'take_snapshot') {
        demoTakeSnapshot();
        setSetting('demo_activated_at', time(), 'integer');
        setSetting('demo_last_reset_at', time(), 'integer');
        $success = 'Snapshot taken. Demo mode will auto-reset to this state on each cycle.';

    } elseif ($action === 'reset_now') {
        demoResetSettings();
        $success = 'Settings have been reset to the demo snapshot.';

    } elseif ($action === 'regen_token') {
        setSetting('demo_cron_token', bin2hex(random_bytes(24)), 'string');
        $success = 'Cron token regenerated.';

    } elseif ($action === 'send_test_email') {
        $testTo = trim((string)post('test_email_to')) ?: $user['email'];
        if (!filter_var($testTo, FILTER_VALIDATE_EMAIL)) {
            $errors['test_email_to'] = 'Enter a valid email address to send the test to.';
        } else {
            $emailData = EmailTemplate::welcomeEmail(['name' => 'there'], $siteName);
            $testHtml = '<p style="background:#eef2ff;border-left:4px solid #4f46e5;padding:10px 14px;border-radius:4px;margin-bottom:16px">This is a <strong>test email</strong> sent from ' . e($siteName) . ' to verify your email configuration.</p>' . $emailData['html'];
            $result = EmailManager::send($testTo, 'Test Email — ' . $siteName, $testHtml, 'This is a test email sent to verify your email configuration.', [], emailProviderConfig());
            if ($result['success']) {
                // Plain text: escaped once at output time (alert / toast)
                $success = 'Test email sent to ' . $testTo . ' via ' . ($result['provider'] ?? 'unknown') . '.';
            } else {
                $error = 'Failed to send test email: ' . ($result['message'] ?? 'unknown error');
            }
        }
        if ($errors || $error) formKeep(true, 'send_test_email');

    } elseif ($action === 'save') {
        // ── Validate everything first; nothing is saved while a field is invalid ──
        $siteNameIn = trim((string)post('site_name'));
        $baseUrlIn  = rtrim(trim((string)post('base_url')), '/');
        $emailFrom  = trim((string)post('email_from'));
        $portIn     = trim((string)post('smtp_port', '587'));
        $gaId       = trim((string)post('ga_measurement_id'));
        $redirect   = rtrim(trim((string)post('google_redirect_uri')), '/');
        $domainsIn  = trim((string)post('google_allowed_domains', ''));

        if ($siteNameIn === '')                              $errors['site_name'] = 'Site name is required.';
        elseif (mb_strlen($siteNameIn) > SET_SITE_NAME_MAX)  $errors['site_name'] = 'Site name must be ' . SET_SITE_NAME_MAX . ' characters or fewer.';
        if ($baseUrlIn !== '' && !isHttpUrl($baseUrlIn))     $errors['base_url'] = 'Base URL must be a full http:// or https:// URL.';
        if ($emailFrom !== '' && (!filter_var($emailFrom, FILTER_VALIDATE_EMAIL) || strlen($emailFrom) > 191)) {
            $errors['email_from'] = 'Enter a valid sender address, e.g. noreply@yourdomain.com.';
        }
        if (mb_strlen(trim((string)post('email_from_name'))) > SET_SITE_NAME_MAX) $errors['email_from_name'] = 'Sender name must be ' . SET_SITE_NAME_MAX . ' characters or fewer.';
        if (mb_strlen(trim((string)post('smtp_host'))) > SET_TEXT_MAX)  $errors['smtp_host'] = 'SMTP host is too long.';
        if (!ctype_digit($portIn) || (int)$portIn < 1 || (int)$portIn > 65535) $errors['smtp_port'] = 'Port must be a whole number between 1 and 65535.';
        if (mb_strlen(trim((string)post('smtp_username'))) > SET_TEXT_MAX) $errors['smtp_username'] = 'SMTP username is too long.';
        if ($gaId !== '' && !preg_match('/' . GA_ID_PATTERN . '/', $gaId)) $errors['ga_measurement_id'] = 'A GA4 measurement ID looks like G-XXXXXXXXXX.';
        if (mb_strlen(trim((string)post('cloudflare_token'))) > SET_TEXT_MAX) $errors['cloudflare_token'] = 'Token is too long.';
        if (mb_strlen(trim((string)post('google_client_id'))) > SET_TEXT_MAX) $errors['google_client_id'] = 'Client ID is too long.';
        if ($redirect !== '' && !isHttpUrl($redirect))      $errors['google_redirect_uri'] = 'Redirect URI must be a full http:// or https:// URL.';
        if ($domainsIn !== '' && !preg_match('/' . DOMAIN_LIST_PATTERN . '/', $domainsIn)) {
            $errors['google_allowed_domains'] = 'Use domain names separated by commas, e.g. example.com, example.org.';
        }
        if (post('google_oauth_enabled') && trim((string)post('google_client_id')) === '') {
            $errors['google_client_id'] = 'Client ID is required when Google sign-in is enabled.';
        }

        if ($errors) {
            formKeep(true, 'save');
        } else {
            // Normal save
            $demoWasEnabled = getSetting('demo_mode', false);

            $keys = [
                'site_name'            => ['string', $siteNameIn],
                'enable_public_view'   => ['boolean', post('enable_public_view', '0')],
                'analytics_enabled'    => ['boolean', post('analytics_enabled', '0')],
                'enable_download'      => ['boolean', post('enable_download', '0')],
                'enable_flipbook'      => ['boolean', post('enable_flipbook', '0')],
                'default_view'         => ['string',  in_array(post('default_view'), ['pdf','flipbook']) ? post('default_view') : 'pdf'],
                'ga_measurement_id'    => ['string',  $gaId],
                'cloudflare_token'     => ['string',  trim((string)post('cloudflare_token'))],
                'google_oauth_enabled'   => ['boolean', post('google_oauth_enabled', '0')],
                'google_client_id'       => ['string',  trim((string)post('google_client_id'))],
                'google_redirect_uri'    => ['string',  $redirect],
                'google_allowed_domains' => ['json',    array_values(array_filter(array_map('trim', explode(',', $domainsIn))))],
                'demo_mode'              => ['boolean', post('demo_mode', '0')],
                'demo_reset_interval'    => ['integer', max(5, (int)post('demo_reset_interval', 30))],
                'email_provider'         => ['string',  in_array(post('email_provider'), ['smtp', 'phpmailer', 'null'], true) ? post('email_provider') : 'smtp'],
                'email_from'             => ['string',  $emailFrom],
                'email_from_name'        => ['string',  trim((string)post('email_from_name'))],
                'smtp_host'              => ['string',  trim((string)post('smtp_host'))],
                'smtp_port'              => ['integer', (int)$portIn],
                'smtp_username'          => ['string',  trim((string)post('smtp_username'))],
                'smtp_encryption'        => ['string',  in_array(post('smtp_encryption'), ['tls', 'ssl', 'none']) ? post('smtp_encryption') : 'tls'],
            ];

            // Only overwrite the stored SMTP password if a new one was actually typed
            // (the form field is left blank on load so we never echo the secret back).
            if (post('smtp_password') !== '') {
                $keys['smtp_password'] = ['string', post('smtp_password')];
            }
            // Same for the Google client secret (no longer echoed into the page)
            if (post('google_client_secret') !== '') {
                $keys['google_client_secret'] = ['string', post('google_client_secret')];
            }

            foreach ($keys as $key => [$type, $value]) {
                setSetting($key, $value, $type);
            }

            // Also update base_url in config file if changed
            if ($baseUrlIn !== '' && $baseUrlIn !== rtrim((string)$config['base_url'], '/')) {
                require_once ROOT . '/includes/Installer.php';
                $appConfig = file_get_contents(ROOT . '/config/app.php');
                $appConfig = Installer::setConfigValue($appConfig, 'base_url', $baseUrlIn);
                Installer::atomicWrite(ROOT . '/config/app.php', $appConfig);
                $config['base_url'] = $baseUrlIn;
            }

            // Demo mode just activated: init state
            if (!$demoWasEnabled && post('demo_mode')) {
                setSetting('demo_activated_at', time(), 'integer');
                setSetting('demo_last_reset_at', time(), 'integer');
                if (!getSetting('demo_cron_token', '')) {
                    setSetting('demo_cron_token', bin2hex(random_bytes(24)), 'string');
                }
                demoTakeSnapshot();
                $success = 'Settings saved. Demo mode activated and snapshot taken.';
            } else {
                $success = 'Settings saved.';
            }
            $siteName = getSetting('site_name', $config['site_name']);
        }
    } else {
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

// Load current settings
$settings = [
    'site_name'            => getSetting('site_name', $config['site_name']),
    'enable_public_view'   => getSetting('enable_public_view', true),
    'analytics_enabled'    => getSetting('analytics_enabled', true),
    'enable_download'      => getSetting('enable_download', true),
    'enable_flipbook'      => getSetting('enable_flipbook', true),
    'default_view'         => getSetting('default_view', 'pdf'),
    'ga_measurement_id'    => getSetting('ga_measurement_id', ''),
    'cloudflare_token'     => getSetting('cloudflare_token', ''),
    'google_oauth_enabled'   => getSetting('google_oauth_enabled', false),
    'google_client_id'       => getSetting('google_client_id', ''),
    'google_client_secret'   => getSetting('google_client_secret', ''),
    'google_redirect_uri'    => getSetting('google_redirect_uri', $config['base_url'] . '/api/auth.php?action=google_callback'),
    'google_allowed_domains' => getSetting('google_allowed_domains', []),
    'demo_mode'              => getSetting('demo_mode', false),
    'demo_reset_interval'    => (int)getSetting('demo_reset_interval', 30),
    'demo_activated_at'      => (int)getSetting('demo_activated_at', 0),
    'demo_last_reset_at'     => (int)getSetting('demo_last_reset_at', 0),
    'demo_cron_token'        => getSetting('demo_cron_token', ''),
    'demo_has_snapshot'      => (bool)Database::fetchScalar('SELECT 1 FROM settings WHERE `key` = "demo_snapshot"'),
    'email_provider'         => getSetting('email_provider', 'smtp'),
    'email_from'             => getSetting('email_from', ''),
    'email_from_name'        => getSetting('email_from_name', ''),
    'smtp_host'              => getSetting('smtp_host', ''),
    'smtp_port'              => (int)getSetting('smtp_port', 587),
    'smtp_username'          => getSetting('smtp_username', ''),
    'smtp_has_password'      => getSetting('smtp_password', '') !== '',
    'smtp_encryption'        => getSetting('smtp_encryption', 'tls'),
];
$googleDomains = implode(', ', (array)($settings['google_allowed_domains'] ?? []));
$phpMailerAvailable = PHPMailerEmailProvider::isAvailable();

// Values shown in the form: what was submitted after a failed save, else stored
$v = [];
foreach (['site_name', 'ga_measurement_id', 'cloudflare_token', 'google_client_id', 'google_redirect_uri',
          'email_provider', 'email_from', 'email_from_name', 'smtp_host', 'smtp_port', 'smtp_username',
          'smtp_encryption', 'default_view', 'demo_reset_interval'] as $k) {
    $v[$k] = (string)old($k, (string)$settings[$k], 'save');
}
$v['base_url']               = (string)old('base_url', (string)$config['base_url'], 'save');
$v['google_allowed_domains'] = (string)old('google_allowed_domains', $googleDomains, 'save');
foreach (['enable_public_view', 'analytics_enabled', 'enable_download', 'enable_flipbook', 'google_oauth_enabled', 'demo_mode'] as $k) {
    $v[$k] = oldChecked($k, (bool)$settings[$k], 'save');
}

/** data-server-error attribute for a field that failed server validation. */
function serr(string $name): string
{
    global $errors;
    return isset($errors[$name]) ? ' data-server-error="' . e($errors[$name]) . '"' : '';
}

// Demo mode computed values
$demoNextReset = 0;
if ($settings['demo_mode'] && $settings['demo_reset_interval'] > 0 && $settings['demo_last_reset_at']) {
    $demoNextReset = $settings['demo_last_reset_at'] + ($settings['demo_reset_interval'] * 60);
}
$demoCronUrl    = $config['base_url'] . '/cron.php?token=' . urlencode($settings['demo_cron_token']);
$demoCronPhpCmd = 'php ' . ROOT . '/cron.php';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Settings — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
    <script src="../<?= asset('assets/js/admin-ajax.js') ?>" defer></script>
    <style>
        .demo-stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 1px; background: var(--border); border: 1px solid var(--border); border-radius: var(--radius); overflow: hidden; margin: 1rem 0; }
        .demo-stats > div { background: var(--bg-secondary); padding: .625rem .875rem; }
        .demo-stats .k { font-size: .6875rem; font-weight: 600; text-transform: uppercase; letter-spacing: .05em; color: var(--text-muted); }
        .demo-stats .v { font-size: .875rem; font-weight: 600; color: var(--text); margin-top: .125rem; font-variant-numeric: tabular-nums; }
        .code-row { display: flex; gap: .5rem; align-items: stretch; margin-bottom: .75rem; }
        .code-row code { flex: 1; min-width: 0; display: block; padding: .5rem .625rem; font-size: .75rem; word-break: break-all; background: var(--bg-secondary); }
        .code-label { font-size: .75rem; color: var(--text-muted); margin-bottom: .25rem; }
        .test-email-row { display: flex; gap: .5rem; align-items: flex-start; flex-wrap: wrap; }
        .test-email-row .form-group { flex: 1 1 220px; margin: 0; }
    </style>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">
        <?= pageHeader('Settings', 'Site identity, viewer behaviour, analytics, email delivery and sign-in.') ?>

        <?php if ($error && !$errors): ?><?= alertBox('error', $error) ?><?php endif; ?>
        <?php if ($errors): ?><?= alertBox('error', count($errors) === 1 ? 'Please fix the highlighted field — nothing was saved.' : 'Please fix the ' . count($errors) . ' highlighted fields — nothing was saved.') ?><?php endif; ?>
        <?php if ($success): ?><?= alertBox('success', $success) ?><?php endif; ?>

        <!-- Test email lives visually inside the Email section; its controls belong to this form -->
        <form method="POST" id="testEmailForm" data-ajax>
            <?= csrfField() ?>
            <input type="hidden" name="_action" value="send_test_email">
        </form>

        <div class="settings-layout">
        <nav class="section-nav" aria-label="Settings sections">
            <div class="section-nav-title">On this page</div>
            <a href="#sec-general"><?= icon('home', 15) ?>General</a>
            <a href="#sec-viewer"><?= icon('eye', 15) ?>Viewer</a>
            <a href="#sec-analytics"><?= icon('chart', 15) ?>Analytics</a>
            <a href="#sec-email"><?= icon('mail', 15) ?>Email delivery</a>
            <a href="#sec-google"><?= icon('key', 15) ?>Google sign-in</a>
            <a href="#sec-demo"><?= icon('clock', 15) ?>Demo mode</a>
        </nav>
        <div>
        <form method="POST" data-ajax data-dirty-track id="settingsForm">
            <?= csrfField() ?>
            <!-- Default button for implicit submission (Enter key). Without it the
                 first submit button in the form — "Take Snapshot Now" — was used,
                 so pressing Enter in any field took a demo snapshot instead of saving. -->
            <button type="submit" name="_action" value="save" hidden tabindex="-1" aria-hidden="true"></button>

            <!-- General -->
            <section class="settings-section" id="sec-general">
                <div class="settings-section-info">
                    <h2>General</h2>
                    <p>Your site&rsquo;s name and the public address used in links, emails and share URLs.</p>
                </div>
                <div class="settings-section-body">
                    <div class="card"><div class="card-body">
                        <div class="form-group">
                            <label class="form-label" for="site_name">Site name<?= reqMark() ?></label>
                            <input type="text" name="site_name" id="site_name" class="form-control" required maxlength="<?= SET_SITE_NAME_MAX ?>" data-counter
                                   value="<?= e($v['site_name']) ?>"<?= serr('site_name') ?>>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="base_url">Base URL</label>
                            <input type="url" name="base_url" id="base_url" class="form-control" placeholder="https://docs.example.com" maxlength="255"
                                   value="<?= e($v['base_url']) ?>"<?= serr('base_url') ?>>
                            <small class="form-hint">Full URL without a trailing slash. Saving a new value updates <code>config/app.php</code>.</small>
                        </div>
                    </div></div>
                </div>
            </section>

            <!-- Viewer -->
            <section class="settings-section" id="sec-viewer">
                <div class="settings-section-info">
                    <h2>Viewer</h2>
                    <p>What visitors can do when they open a document.</p>
                </div>
                <div class="settings-section-body">
                    <div class="card"><div class="card-body">
                        <div class="toggle-row">
                            <div class="toggle-row-text"><div class="toggle-row-title">Public viewing</div><div class="toggle-row-desc">Anyone with the link can read public documents without signing in.</div></div>
                            <label class="toggle-label"><input type="checkbox" name="enable_public_view" value="1" aria-label="Public viewing" <?= $v['enable_public_view'] ? 'checked' : '' ?>></label>
                        </div>
                        <div class="toggle-row">
                            <div class="toggle-row-text"><div class="toggle-row-title">Download button</div><div class="toggle-row-desc">Show a download button in the viewer (documents can still turn it off).</div></div>
                            <label class="toggle-label"><input type="checkbox" name="enable_download" value="1" aria-label="Download button" <?= $v['enable_download'] ? 'checked' : '' ?>></label>
                        </div>
                        <div class="toggle-row">
                            <div class="toggle-row-text"><div class="toggle-row-title">Flipbook mode</div><div class="toggle-row-desc">Let visitors switch to a page-turning flipbook view.</div></div>
                            <label class="toggle-label"><input type="checkbox" name="enable_flipbook" value="1" aria-label="Flipbook mode" <?= $v['enable_flipbook'] ? 'checked' : '' ?>></label>
                        </div>
                        <hr class="section-divider">
                        <div class="form-group">
                            <span class="form-label" id="defaultViewLabel">Default view when a document opens</span>
                            <div class="choice-group" role="radiogroup" aria-labelledby="defaultViewLabel">
                                <label class="choice-card"><input type="radio" name="default_view" value="pdf" <?= $v['default_view'] === 'pdf' ? 'checked' : '' ?>><?= icon('document', 16) ?>PDF viewer</label>
                                <label class="choice-card"><input type="radio" name="default_view" value="flipbook" <?= $v['default_view'] === 'flipbook' ? 'checked' : '' ?>><?= icon('book', 16) ?>Flipbook</label>
                            </div>
                            <small class="form-hint">Flipbook only takes effect while Flipbook mode is enabled.</small>
                        </div>
                    </div></div>
                </div>
            </section>

            <!-- Analytics -->
            <section class="settings-section" id="sec-analytics">
                <div class="settings-section-info">
                    <h2>Analytics</h2>
                    <p>Built-in visit and page tracking, plus optional third-party analytics.</p>
                </div>
                <div class="settings-section-body">
                    <div class="card"><div class="card-body">
                        <div class="toggle-row">
                            <div class="toggle-row-text"><div class="toggle-row-title">Built-in analytics</div><div class="toggle-row-desc">Record visits and page views for the Analytics and Reports pages.</div></div>
                            <label class="toggle-label"><input type="checkbox" name="analytics_enabled" value="1" aria-label="Built-in analytics" <?= $v['analytics_enabled'] ? 'checked' : '' ?>></label>
                        </div>
                        <hr class="section-divider">
                        <div class="grid-2">
                            <div class="form-group">
                                <label class="form-label" for="ga_measurement_id">Google Analytics 4 ID<span class="optional">(optional)</span></label>
                                <input type="text" name="ga_measurement_id" id="ga_measurement_id" class="form-control mono" placeholder="G-XXXXXXXXXX"
                                       pattern="<?= e(GA_ID_PATTERN) ?>" data-msg-pattern="A GA4 measurement ID looks like G-XXXXXXXXXX." autocapitalize="characters" spellcheck="false"
                                       value="<?= e($v['ga_measurement_id']) ?>"<?= serr('ga_measurement_id') ?>>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="cloudflare_token">Cloudflare Web Analytics token<span class="optional">(optional)</span></label>
                                <input type="text" name="cloudflare_token" id="cloudflare_token" class="form-control mono" maxlength="<?= SET_TEXT_MAX ?>" spellcheck="false"
                                       value="<?= e($v['cloudflare_token']) ?>"<?= serr('cloudflare_token') ?>>
                            </div>
                        </div>
                    </div></div>
                </div>
            </section>

            <!-- Email -->
            <section class="settings-section" id="sec-email">
                <div class="settings-section-info">
                    <h2>Email delivery</h2>
                    <p>Used for invitations, password resets and notifications. Save your changes, then send a test message.</p>
                </div>
                <div class="settings-section-body">
                    <div class="card"><div class="card-body">
                        <div class="form-group">
                            <label class="form-label" for="email_provider">Delivery method</label>
                            <select name="email_provider" id="email_provider" class="form-control">
                                <option value="smtp"<?= selectedIf($v['email_provider'], 'smtp') ?>>SMTP — built-in client</option>
                                <option value="phpmailer"<?= selectedIf($v['email_provider'], 'phpmailer') ?>>PHPMailer (SMTP)<?= $phpMailerAvailable ? ' — recommended' : ' — not installed' ?></option>
                                <option value="null"<?= selectedIf($v['email_provider'], 'null') ?>>Disabled — log only (development / demo)</option>
                            </select>
                            <small class="form-hint">&ldquo;Log only&rdquo; writes emails to a local file instead of sending them.
                                PHPMailer uses the SMTP settings below<?= $phpMailerAvailable ? '' : ' (run <code>composer install</code> to enable it; until then the built-in client is used)' ?>.</small>
                        </div>
                        <div class="grid-2">
                            <div class="form-group">
                                <label class="form-label" for="email_from">From address</label>
                                <input type="email" name="email_from" id="email_from" class="form-control" placeholder="noreply@yourdomain.com" maxlength="191"
                                       value="<?= e($v['email_from']) ?>"<?= serr('email_from') ?>>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="email_from_name">From name</label>
                                <input type="text" name="email_from_name" id="email_from_name" class="form-control" placeholder="<?= e($siteName) ?>" maxlength="<?= SET_SITE_NAME_MAX ?>"
                                       value="<?= e($v['email_from_name']) ?>"<?= serr('email_from_name') ?>>
                            </div>
                        </div>
                        <hr class="section-divider">
                        <div class="form-section-title">SMTP server</div>
                        <div class="grid-2">
                            <div class="form-group">
                                <label class="form-label" for="smtp_host">Host</label>
                                <input type="text" name="smtp_host" id="smtp_host" class="form-control" placeholder="smtp.mailtrap.io" maxlength="<?= SET_TEXT_MAX ?>" spellcheck="false" autocapitalize="off"
                                       value="<?= e($v['smtp_host']) ?>"<?= serr('smtp_host') ?>>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="smtp_port">Port</label>
                                <input type="number" name="smtp_port" id="smtp_port" class="form-control" min="1" max="65535" step="1" inputmode="numeric" required
                                       value="<?= e($v['smtp_port']) ?>"<?= serr('smtp_port') ?>>
                                <small class="form-hint">Usually 587 (TLS) or 465 (SSL).</small>
                            </div>
                        </div>
                        <div class="grid-2">
                            <div class="form-group">
                                <label class="form-label" for="smtp_username">Username</label>
                                <input type="text" name="smtp_username" id="smtp_username" class="form-control" maxlength="<?= SET_TEXT_MAX ?>" autocomplete="off" spellcheck="false" autocapitalize="off"
                                       value="<?= e($v['smtp_username']) ?>"<?= serr('smtp_username') ?>>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="smtp_password">Password</label>
                                <input type="password" name="smtp_password" id="smtp_password" class="form-control" autocomplete="new-password" placeholder="<?= $settings['smtp_has_password'] ? '••••••••  (leave blank to keep)' : '' ?>">
                            </div>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="smtp_encryption">Encryption</label>
                            <select name="smtp_encryption" id="smtp_encryption" class="form-control" style="max-width:220px">
                                <option value="tls"<?= selectedIf($v['smtp_encryption'], 'tls') ?>>TLS (STARTTLS)</option>
                                <option value="ssl"<?= selectedIf($v['smtp_encryption'], 'ssl') ?>>SSL</option>
                                <option value="none"<?= selectedIf($v['smtp_encryption'], 'none') ?>>None</option>
                            </select>
                        </div>
                    </div>
                    <div class="card-footer" style="justify-content:flex-start">
                        <div class="test-email-row" style="width:100%">
                            <div class="form-group">
                                <label class="sr-only" for="test_email_to">Send a test email to</label>
                                <input type="email" name="test_email_to" id="test_email_to" form="testEmailForm" class="form-control" maxlength="191"
                                       placeholder="Send a test to <?= e($user['email']) ?>" value="<?= e(old('test_email_to', '', 'send_test_email')) ?>"<?= serr('test_email_to') ?>>
                            </div>
                            <button type="submit" form="testEmailForm" class="btn btn-outline"><?= icon('mail', 16) ?>Send test email</button>
                        </div>
                    </div></div>
                </div>
            </section>

            <!-- Google OAuth -->
            <section class="settings-section" id="sec-google">
                <div class="settings-section-info">
                    <h2>Google sign-in</h2>
                    <p>Let team members sign in with their Google account. Create OAuth credentials in the Google Cloud Console.</p>
                </div>
                <div class="settings-section-body">
                    <div class="card"><div class="card-body">
                        <div class="toggle-row">
                            <div class="toggle-row-text"><div class="toggle-row-title">Enable Google sign-in</div><div class="toggle-row-desc">Shows &ldquo;Continue with Google&rdquo; on the login page.</div></div>
                            <label class="toggle-label"><input type="checkbox" name="google_oauth_enabled" id="google_oauth_enabled" value="1" aria-label="Enable Google sign-in" <?= $v['google_oauth_enabled'] ? 'checked' : '' ?>></label>
                        </div>
                        <hr class="section-divider">
                        <div class="form-group">
                            <label class="form-label" for="google_client_id">Client ID</label>
                            <input type="text" name="google_client_id" id="google_client_id" class="form-control mono" maxlength="<?= SET_TEXT_MAX ?>" spellcheck="false" autocapitalize="off"
                                   data-required-if="#google_oauth_enabled" data-msg-required="Client ID is required when Google sign-in is enabled."
                                   value="<?= e($v['google_client_id']) ?>"<?= serr('google_client_id') ?>>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="google_client_secret">Client secret</label>
                            <input type="password" name="google_client_secret" id="google_client_secret" class="form-control" autocomplete="new-password" placeholder="<?= $settings['google_client_secret'] !== '' ? '••••••••  (leave blank to keep)' : '' ?>">
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="google_redirect_uri">Authorized redirect URI</label>
                            <input type="url" name="google_redirect_uri" id="google_redirect_uri" class="form-control mono" maxlength="<?= SET_TEXT_MAX ?>"
                                   value="<?= e($v['google_redirect_uri']) ?>"<?= serr('google_redirect_uri') ?>>
                            <small class="form-hint">Copy this into Google Cloud Console &rarr; Credentials &rarr; Authorized redirect URIs.</small>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="google_allowed_domains">Allowed email domains<span class="optional">(optional)</span></label>
                            <input type="text" name="google_allowed_domains" id="google_allowed_domains" class="form-control" placeholder="example.com, example.org"
                                   pattern="<?= e(DOMAIN_LIST_PATTERN) ?>" data-msg-pattern="Use domain names separated by commas, e.g. example.com, example.org."
                                   value="<?= e($v['google_allowed_domains']) ?>"<?= serr('google_allowed_domains') ?>>
                            <small class="form-hint">Comma-separated. Leave empty to allow any Google account.</small>
                        </div>
                    </div></div>
                </div>
            </section>

            <!-- Demo Mode -->
            <section class="settings-section" id="sec-demo">
                <div class="settings-section-info">
                    <h2>Demo mode</h2>
                    <p>For public demos: shows demo credentials on the login page and periodically restores settings to a saved snapshot.</p>
                    <?php if ($settings['demo_mode']): ?><span class="badge badge-warning badge-dot">Active</span><?php endif; ?>
                </div>
                <div class="settings-section-body">
                    <div class="card"><div class="card-body">
                        <div class="toggle-row">
                            <div class="toggle-row-text"><div class="toggle-row-title">Enable demo mode</div><div class="toggle-row-desc">Demo credentials are set in <code>config/app.php</code> (<code>demo_email</code> / <code>demo_password</code>).</div></div>
                            <label class="toggle-label"><input type="checkbox" name="demo_mode" value="1" aria-label="Enable demo mode" <?= $v['demo_mode'] ? 'checked' : '' ?> id="demo_mode_toggle"></label>
                        </div>

                        <div id="demo-options" style="<?= $v['demo_mode'] ? '' : 'display:none' ?>">
                            <hr class="section-divider">
                            <?php if ($settings['demo_mode']): ?>
                            <?= alertBox('warning', 'Settings auto-reset to the snapshot every ' . $settings['demo_reset_interval'] . ' minute' . ($settings['demo_reset_interval'] != 1 ? 's' : '') . '. Visitors can change settings freely — they are restored automatically.') ?>
                            <?php endif; ?>
                            <div class="form-group">
                                <label class="form-label" for="demo_reset_interval">Auto-reset interval</label>
                                <select name="demo_reset_interval" id="demo_reset_interval" class="form-control" style="max-width:220px">
                                    <?php foreach ([5=>'5 minutes',10=>'10 minutes',15=>'15 minutes',30=>'30 minutes',60=>'1 hour',120=>'2 hours',360=>'6 hours',720=>'12 hours',1440=>'24 hours'] as $val => $label): ?>
                                    <option value="<?= $val ?>"<?= selectedIf($v['demo_reset_interval'], $val) ?>><?= $label ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </div>

                            <div class="demo-stats">
                                <div><div class="k">Activated</div><div class="v"><?= $settings['demo_activated_at'] ? date('M j, H:i', $settings['demo_activated_at']) : '—' ?></div></div>
                                <div><div class="k">Last reset</div><div class="v"><?= $settings['demo_last_reset_at'] ? date('M j, H:i', $settings['demo_last_reset_at']) : '—' ?></div></div>
                                <div><div class="k">Next reset</div><div class="v" id="demo-next-reset" data-ts="<?= $demoNextReset ?>"><?= $demoNextReset > time() ? date('M j, H:i', $demoNextReset) : ($settings['demo_mode'] ? 'Imminent' : '—') ?></div></div>
                                <div><div class="k">Snapshot</div><div class="v" style="color:<?= $settings['demo_has_snapshot'] ? 'var(--success)' : 'var(--danger)' ?>"><?= $settings['demo_has_snapshot'] ? 'Saved' : 'None' ?></div></div>
                            </div>

                            <div style="display:flex;gap:.5rem;flex-wrap:wrap;margin-bottom:1.25rem">
                                <button type="submit" name="_action" value="take_snapshot" class="btn btn-sm btn-outline" formnovalidate><?= icon('camera', 15) ?>Take snapshot now</button>
                                <?php if ($settings['demo_has_snapshot']): ?>
                                <button type="submit" name="_action" value="reset_now" class="btn btn-sm btn-danger-outline" formnovalidate
                                        onclick="return confirm('Reset all settings to the demo snapshot now?')"><?= icon('refresh', 15) ?>Reset now</button>
                                <?php endif; ?>
                            </div>

                            <div class="form-section-title">Server cron <span class="text-muted" style="font-weight:400">(optional — a pseudo-cron also runs on page loads)</span></div>
                            <div class="code-label">Cron URL</div>
                            <div class="code-row"><code id="cron-url"><?= e($demoCronUrl) ?></code><button type="button" onclick="copyToClipboard('cron-url', this)" class="btn btn-sm btn-outline">Copy</button></div>
                            <div class="code-label">crontab — HTTP (hourly)</div>
                            <div class="code-row"><code id="cron-cmd-http">0 * * * * wget -qO- "<?= e($demoCronUrl) ?>" > /dev/null 2>&1</code><button type="button" onclick="copyToClipboard('cron-cmd-http', this)" class="btn btn-sm btn-outline">Copy</button></div>
                            <div class="code-label">crontab — PHP CLI (hourly)</div>
                            <div class="code-row"><code id="cron-cmd-cli">0 * * * * php <?= e(ROOT) ?>/cron.php >> /var/log/pdfviewer-cron.log 2>&1</code><button type="button" onclick="copyToClipboard('cron-cmd-cli', this)" class="btn btn-sm btn-outline">Copy</button></div>
                            <div style="display:flex;align-items:center;gap:.75rem;flex-wrap:wrap">
                                <div style="flex:1;min-width:200px">
                                    <div class="code-label">Secret token</div>
                                    <code><?= $settings['demo_cron_token'] ? e(substr($settings['demo_cron_token'], 0, 8)) . '••••••••••••••••' : 'Not generated yet' ?></code>
                                </div>
                                <button type="submit" name="_action" value="regen_token" class="btn btn-sm btn-outline" formnovalidate
                                        onclick="return confirm('Regenerate the cron token? The old URL will stop working.')"><?= icon('key', 15) ?>Regenerate</button>
                            </div>
                        </div><!-- /demo-options -->
                    </div></div>
                </div>
            </section>

            <div class="form-savebar">
                <span class="savebar-status"><span class="when-clean">All changes saved</span><span class="when-dirty">You have unsaved changes</span></span>
                <button type="button" class="btn btn-ghost" onclick="if (confirm('Discard your unsaved changes?')) { this.form.classList.remove('is-dirty'); location.reload(); }">Discard</button>
                <button type="submit" name="_action" value="save" class="btn btn-primary"><?= icon('check', 16) ?>Save settings</button>
            </div>
        </form>
        </div>
        </div><!-- /settings-layout -->
    </div>
</div>

<script>
// Section nav: highlight the section in view
(function () {
    var links = Array.prototype.slice.call(document.querySelectorAll('.section-nav a'));
    if (!links.length || !('IntersectionObserver' in window)) return;
    var map = {};
    links.forEach(function (a) { map[a.getAttribute('href').slice(1)] = a; });
    var io = new IntersectionObserver(function (entries) {
        entries.forEach(function (en) {
            if (!en.isIntersecting) return;
            links.forEach(function (a) { a.classList.remove('active'); a.removeAttribute('aria-current'); });
            var a = map[en.target.id]; if (a) { a.classList.add('active'); a.setAttribute('aria-current', 'true'); }
        });
    }, { rootMargin: '-30% 0px -60% 0px' });
    document.querySelectorAll('.settings-section[id]').forEach(function (sec) { io.observe(sec); });
})();

// Toggle demo options visibility
document.getElementById('demo_mode_toggle').addEventListener('change', function() {
    document.getElementById('demo-options').style.display = this.checked ? '' : 'none';
});

// Countdown timer for next reset
(function() {
    var el = document.getElementById('demo-next-reset');
    if (!el) return;
    var ts = parseInt(el.dataset.ts, 10);
    if (!ts) return;

    function update() {
        var remaining = ts - Math.floor(Date.now() / 1000);
        if (remaining <= 0) {
            el.textContent = 'Imminent';
            el.style.color = 'var(--danger)';
            return;
        }
        var h = Math.floor(remaining / 3600);
        var m = Math.floor((remaining % 3600) / 60);
        var s = remaining % 60;
        var parts = [];
        if (h) parts.push(h + 'h');
        if (m || h) parts.push(m + 'm');
        parts.push(s + 's');
        el.textContent = parts.join(' ');
        el.style.color = remaining < 60 ? 'var(--danger)' : remaining < 300 ? 'var(--warning)' : 'var(--text)';
    }
    update();
    setInterval(update, 1000);
})();

// Copy to clipboard
// (navigator.clipboard is undefined on plain-HTTP installs; window.copyText
// from admin-ajax.js falls back to execCommand('copy').)
function copyToClipboard(id, btn) {
    var node = document.getElementById(id);
    var text = node.textContent;
    if (window.copyText) { window.copyText(text, btn); return; }
    // admin-ajax.js not loaded: select the text so the user can press Ctrl+C
    var range = document.createRange();
    range.selectNodeContents(node);
    var sel = window.getSelection();
    sel.removeAllRanges();
    sel.addRange(range);
}
</script>
</body>
</html>
