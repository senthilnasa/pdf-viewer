<?php
/**
 * Helper functions
 * PDF Viewer Platform
 */

// -------------------------------------------------------------------------
// Bootstrap — call once at entry points
// -------------------------------------------------------------------------

function bootstrap(): array
{
    // Auto-load all required classes if not already loaded
    if (!class_exists('EmailProvider')) {
        require_once ROOT . '/includes/EmailProvider.php';
    }
    if (!class_exists('EmailTemplate')) {
        require_once ROOT . '/includes/EmailTemplate.php';
    }
    if (!class_exists('AuditLog')) {
        require_once ROOT . '/includes/AuditLog.php';
    }
    if (!class_exists('Notification')) {
        require_once ROOT . '/includes/Notification.php';
    }
    if (!class_exists('StorageFactory')) {
        require_once ROOT . '/includes/Storage.php';
    }
    if (!class_exists('Scheduler')) {
        require_once ROOT . '/includes/Scheduler.php';
    }
    if (!class_exists('Category')) {
        require_once ROOT . '/includes/Category.php';
    }
    if (!class_exists('ChunkedUpload')) {
        require_once ROOT . '/includes/ChunkedUpload.php';
    }

    $appConfig = ROOT . '/config/app.php';
    // install.php lives in the app root. dirname(SCRIPT_NAME) is the folder
    // of the *current* script, so /admin/... and /api/... redirected to the
    // non-existent /admin/install.php (404) on an uninstalled app.
    $installer = appBasePath() . '/install.php';

    if (!file_exists($appConfig) || !file_exists(ROOT . '/config/database.php')) {
        header('Location: ' . $installer);
        exit;
    }
    $config = require $appConfig;
    if (!is_array($config)) {
        // Config file exists but is empty/malformed — delete and re-run installer
        @unlink($appConfig);
        header('Location: ' . $installer);
        exit;
    }
    date_default_timezone_set($config['timezone'] ?? 'UTC');

    // Start auth / session
    global $auth;
    $auth = new Auth($config);
    $auth->startSession();

    // Demo mode pseudo-cron: auto-reset when interval elapses
    if (!defined('SKIP_DEMO_CRON')) {
        try {
            if (getSetting('demo_mode', false)) {
                $interval  = (int)getSetting('demo_reset_interval', 30) * 60; // seconds
                $lastReset = (int)getSetting('demo_last_reset_at', 0);
                if ($interval > 0 && (time() - $lastReset) >= $interval) {
                    demoResetSettings();
                }
            }
        } catch (Throwable $_) {}
    }

    return $config;
}

/**
 * URL path of the application root ('' when installed at the web root,
 * '/pdf-viewer' in a subdirectory), derived from the running script without
 * needing config/app.php (which may not exist yet).
 */
function appBasePath(): string
{
    $scriptName = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $scriptFile = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    $root       = realpath(ROOT);

    if ($scriptFile && $root) {
        $scriptFile = str_replace('\\', '/', $scriptFile);
        $root       = rtrim(str_replace('\\', '/', $root), '/');
        if (str_starts_with($scriptFile, $root . '/')) {
            $rel = substr($scriptFile, strlen($root)); // e.g. "/admin/index.php"
            if ($rel !== '' && str_ends_with($scriptName, $rel)) {
                return rtrim(substr($scriptName, 0, -strlen($rel)), '/');
            }
        }
    }

    // Fallback: strip the app's own sub-folders from the script's directory
    $dir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
    return (string)preg_replace('#/(admin|api|viewer|errors)(/partials)?$#', '', $dir);
}

// -------------------------------------------------------------------------
// Output helpers
// -------------------------------------------------------------------------

function e(mixed $val): string
{
    return htmlspecialchars((string)$val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Versioned URL for a local asset, e.g. asset('assets/js/admin-ajax.js').
 * Static files are cached for a month (.htaccess) and by Cloudflare, so
 * without a version tag browsers keep running old JS after a deploy.
 */
function asset(string $path): string
{
    $mtime = @filemtime(ROOT . '/' . ltrim($path, '/'));
    return $path . ($mtime ? '?v=' . $mtime : '');
}

function json_response(array $data, int $code = 200): never
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}

// -------------------------------------------------------------------------
// Request helpers
// -------------------------------------------------------------------------

function post(string $key, mixed $default = ''): mixed
{
    return $_POST[$key] ?? $default;
}

function get(string $key, mixed $default = ''): mixed
{
    return $_GET[$key] ?? $default;
}

function isPost(): bool
{
    return $_SERVER['REQUEST_METHOD'] === 'POST';
}

function csrfField(): string
{
    global $auth;
    $token = $auth->generateCsrfToken();
    return '<input type="hidden" name="csrf_token" value="' . e($token) . '">';
}

function isAjaxRequest(): bool
{
    return strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
}

/** Parse php.ini shorthand ("8M", "1G") into bytes. 0 = unlimited. */
function iniBytes(string $value): int
{
    $value = trim($value);
    if ($value === '') return 0;
    $num  = (int)$value;
    return match (strtolower(substr($value, -1))) {
        'g'     => $num * 1024 ** 3,
        'm'     => $num * 1024 ** 2,
        'k'     => $num * 1024,
        default => $num,
    };
}

/**
 * Largest upload this server will actually accept: the smallest of the app
 * limit, upload_max_filesize and post_max_size (minus multipart overhead).
 */
function effectiveUploadLimit(int $appLimit): int
{
    $limits = [$appLimit];
    foreach (['upload_max_filesize', 'post_max_size'] as $ini) {
        $b = iniBytes((string)ini_get($ini));
        if ($b > 0) $limits[] = $ini === 'post_max_size' ? max(0, $b - 64 * 1024) : $b;
    }
    return (int)min(array_filter($limits, fn($v) => $v > 0) ?: [$appLimit]);
}

/** Send an error as JSON for AJAX callers, plain text otherwise, and stop. */
function requestError(int $code, string $message): never
{
    http_response_code($code);
    if (isAjaxRequest()) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'message' => $message]);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }
    exit;
}

function verifyCsrf(): void
{
    global $auth;

    // When a request body exceeds post_max_size PHP silently discards ALL of
    // it ($_POST and $_FILES are empty). That used to surface as a misleading
    // "403 Invalid CSRF token" on large PDF uploads. Report the real cause.
    $contentLength = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    $postMax       = iniBytes((string)ini_get('post_max_size'));
    if (isPost() && empty($_POST) && empty($_FILES) && $postMax > 0 && $contentLength > $postMax) {
        requestError(413, sprintf(
            'The upload is too large for this server (%s MB sent, the PHP post_max_size limit is %s). '
            . 'Upload a smaller file or raise upload_max_filesize / post_max_size.',
            number_format($contentLength / 1048576, 1),
            ini_get('post_max_size')
        ));
    }

    $token = post('csrf_token') ?: ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!is_string($token) || !$auth->validateCsrfToken($token)) {
        requestError(403, 'Your session has expired or the form is out of date. Please reload the page and try again.');
    }
}

// -------------------------------------------------------------------------
// Pagination
// -------------------------------------------------------------------------

function paginate(int $total, int $perPage, int $currentPage, string $urlPattern): array
{
    $totalPages = max(1, (int)ceil($total / $perPage));
    $currentPage = max(1, min($currentPage, $totalPages));
    return [
        'total'        => $total,
        'per_page'     => $perPage,
        'current_page' => $currentPage,
        'total_pages'  => $totalPages,
        'offset'       => ($currentPage - 1) * $perPage,
        'url_pattern'  => $urlPattern,
    ];
}

// -------------------------------------------------------------------------
// Email provider config helper
// -------------------------------------------------------------------------

/**
 * Build the config array EmailManager/SMTPEmailProvider expect, sourced
 * from DB-backed settings (configurable via Settings → Email / SMTP).
 */
function emailProviderConfig(): array
{
    return [
        'email_provider'  => getSetting('email_provider', 'smtp'),
        // ?: so an empty stored value (the default seed) still falls back
        'from_email'      => getSetting('email_from', '') ?: 'noreply@example.com',
        'from_name'       => getSetting('email_from_name', '') ?: getSetting('site_name', 'PDF Viewer'),
        'smtp_host'       => getSetting('smtp_host', ''),
        'smtp_port'       => (int)getSetting('smtp_port', 587),
        'smtp_username'   => getSetting('smtp_username', ''),
        'smtp_password'   => getSetting('smtp_password', ''),
        'smtp_encryption' => getSetting('smtp_encryption', 'tls'),
        'log_file'        => sys_get_temp_dir() . '/pdfviewer-emails.log',
    ];
}

// -------------------------------------------------------------------------
// Settings DB helpers
// -------------------------------------------------------------------------

/**
 * Per-request settings cache shared by getSetting()/setSetting() so a value
 * written during the request is immediately visible to later reads (previously
 * getSetting() kept a private static cache that setSetting() never updated, so
 * pages re-rendered after a save showed the old values).
 */
function &settingsCache(): array
{
    static $cache = [];
    return $cache;
}

function getSetting(string $key, mixed $default = null): mixed
{
    $cache = &settingsCache();
    if (!array_key_exists($key, $cache)) {
        $row = Database::fetchOne('SELECT value, type FROM settings WHERE `key` = ?', [$key]);
        if ($row === false) {
            // Not stored — return the caller's default without caching it, so
            // different callers can supply different defaults for the same key.
            return $default;
        }
        $cache[$key] = castSetting($row['value'], $row['type']);
    }
    return $cache[$key];
}

function setSetting(string $key, mixed $value, string $type = 'string'): void
{
    if (is_bool($value)) {
        $value = $value ? '1' : '0';
    }
    $strVal = is_array($value) || is_object($value) ? json_encode($value) : (string)$value;
    Database::query(
        'INSERT INTO settings (`key`, `value`, `type`) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE `value` = ?, `type` = ?',
        [$key, $strVal, $type, $strVal, $type]
    );
    $cache = &settingsCache();
    $cache[$key] = castSetting($strVal, $type);
}

/** Drop all cached settings (after bulk writes such as a demo reset). */
function clearSettingsCache(): void
{
    $cache = &settingsCache();
    $cache = [];
}

function castSetting(?string $value, string $type): mixed
{
    $value ??= '';
    return match ($type) {
        'boolean' => (bool)(int)$value,
        'integer' => (int)$value,
        'json'    => json_decode($value, true),
        default   => $value,
    };
}

// -------------------------------------------------------------------------
// Demo Mode helpers
// -------------------------------------------------------------------------

/**
 * Save all current non-demo settings as the baseline snapshot.
 * Called when demo mode is first activated or admin clicks "Take Snapshot".
 */
function demoTakeSnapshot(): void
{
    try {
        $rows     = Database::fetchAll('SELECT `key`, `value`, `type` FROM settings WHERE `key` NOT LIKE "demo\_%"');
        $snapshot = [];
        foreach ($rows as $row) {
            $snapshot[$row['key']] = ['value' => $row['value'], 'type' => $row['type']];
        }
        $json = json_encode($snapshot);
        Database::query(
            'INSERT INTO settings (`key`, `value`, `type`) VALUES ("demo_snapshot", ?, "json")
             ON DUPLICATE KEY UPDATE `value` = ?, `type` = "json"',
            [$json, $json]
        );
    } catch (Throwable $_) {}
}

/**
 * Restore all settings to the demo snapshot.
 * Called by pseudo-cron on page load or by the cron endpoint.
 */
function demoResetSettings(): void
{
    try {
        $snapshotJson = Database::fetchScalar('SELECT value FROM settings WHERE `key` = "demo_snapshot"');
        if (!$snapshotJson) return;

        $snapshot = json_decode($snapshotJson, true);
        if (!is_array($snapshot)) return;

        // One transaction: visitors never observe a half-restored settings set
        Database::transaction(function () use ($snapshot) {
            foreach ($snapshot as $key => $entry) {
                Database::query(
                    'INSERT INTO settings (`key`, `value`, `type`) VALUES (?, ?, ?)
                     ON DUPLICATE KEY UPDATE `value` = ?, `type` = ?',
                    [$key, $entry['value'], $entry['type'], $entry['value'], $entry['type']]
                );
            }
        });

        // Record reset time (direct query to avoid cache issues)
        $ts = (string)time();
        Database::query(
            'INSERT INTO settings (`key`, `value`, `type`) VALUES ("demo_last_reset_at", ?, "integer")
             ON DUPLICATE KEY UPDATE `value` = ?, `type` = "integer"',
            [$ts, $ts]
        );
        clearSettingsCache();
    } catch (Throwable $_) {}
}

// -------------------------------------------------------------------------
// Admin nav helper
// -------------------------------------------------------------------------

function adminNav(string $current): string
{
    $items = [
        'dashboard'  => ['Dashboard',    'admin/index.php',    'M3 12l2-2m0 0l7-7 7 7M5 10v10a1 1 0 001 1h3m10-11l2 2m-2-2v10a1 1 0 01-1 1h-3m-6 0a1 1 0 001-1v-4a1 1 0 011-1h2a1 1 0 011 1v4a1 1 0 001 1m-6 0h6'],
        'pdfs'       => ['PDF Manager',  'admin/pdfs.php',     'M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
        'analytics'  => ['Analytics',    'admin/analytics.php','M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z'],
        'reports'    => ['Reports',      'admin/reports.php',  'M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
        'team'       => ['Team',         'admin/team.php',     'M12 4.354a4 4 0 110 5.292M15 21H3v-1a6 6 0 0112 0v1zm0 0h6v-1a6 6 0 00-9-5.197M13 7a4 4 0 11-8 0 4 4 0 018 0z'],
        'audit'      => ['Audit Logs',   'admin/audit-logs.php','M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z'],
        'settings'   => ['Settings',     'admin/settings.php', 'M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z'],
    ];

    $html = '';
    foreach ($items as $key => [$label, $href, $icon]) {
        $active = $current === $key ? 'active' : '';
        $html .= <<<HTML
<a href="{$href}" class="nav-item {$active}">
    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" width="20" height="20">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{$icon}"/>
    </svg>
    <span>{$label}</span>
</a>
HTML;
    }
    return $html;
}

// -------------------------------------------------------------------------
// Date formatting
// -------------------------------------------------------------------------

function timeAgo(string $datetime): string
{
    $diff = time() - strtotime($datetime);
    if ($diff < 60)       return 'just now';
    if ($diff < 3600)     return floor($diff / 60) . 'm ago';
    if ($diff < 86400)    return floor($diff / 3600) . 'h ago';
    if ($diff < 2592000)  return floor($diff / 86400) . 'd ago';
    return date('M j, Y', strtotime($datetime));
}

function formatDate(string $datetime, string $format = 'M j, Y'): string
{
    return date($format, strtotime($datetime));
}

// -------------------------------------------------------------------------
// CSV export
// -------------------------------------------------------------------------

/**
 * Neutralise spreadsheet formula injection: visitor-controlled values such as
 * the User-Agent or Referer header could otherwise start with =, +, - or @ and
 * be executed as a formula when the exported CSV is opened in Excel/Sheets.
 */
function csvSafeCell(mixed $value): mixed
{
    if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $value;
    }
    return $value;
}

function exportCsv(array $rows, string $filename): never
{
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Pragma: no-cache');

    $out = fopen('php://output', 'w');
    if (!empty($rows)) {
        fputcsv($out, array_keys($rows[0]));
        foreach ($rows as $row) {
            fputcsv($out, array_map('csvSafeCell', $row));
        }
    }
    fclose($out);
    exit;
}
