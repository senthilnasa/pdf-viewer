<?php
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';
require_once ROOT . '/admin/partials/ui.php';

$config = bootstrap();

// Post-login destination: only same-site absolute paths ("/pdf/x?token=…"),
// never "//evil.com" or "https://…" (open redirect).
$redirectTo = (string)(post('redirect', '') ?: get('redirect', ''));
if ($redirectTo === '' || $redirectTo[0] !== '/' || str_starts_with($redirectTo, '//')
    || str_contains($redirectTo, '\\') || preg_match('/[\r\n]/', $redirectTo)) {
    $redirectTo = '';
}
$afterLogin = $redirectTo !== '' ? $redirectTo : $config['base_url'] . '/admin/';

// Redirect if already logged in (and the account is still active)
if ($auth->isLoggedIn() && $auth->currentUser()) {
    redirect($afterLogin);
}

// Errors passed back from the Google OAuth callback (escaped on output)
$error = is_string(get('error', '')) ? mb_substr(get('error', ''), 0, 200) : '';
$success = '';

// Process login
if (isPost()) {
    verifyCsrf();
    $email    = trim(post('email'));
    $password = post('password');
    $ip       = Analytics::getClientIp();

    $result = $auth->login($email, $password, $ip);
    if ($result['success']) {
        redirect($afterLogin);
    } else {
        $error = $result['error'];
    }
}

$siteName = getSetting('site_name', $config['site_name']);
$demoMode = !empty($config['demo_mode']);
$googleEnabled = getSetting('google_oauth_enabled', false);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign in — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
</head>
<body class="auth-page">
<?php
// Keep the typed email after a failed sign-in (never the password)
$_loginEmail = isPost() ? (string)post('email') : ($demoMode ? (string)($config['demo_email'] ?? '') : '');
?>
<main class="auth-card">
    <div class="auth-header">
        <div class="auth-logo"><svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="22" height="22" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5zM14 3v5h5"/></svg></div>
        <h1>Sign in to <?= e($siteName) ?></h1>
        <p>Welcome back — enter your details to continue.</p>
    </div>
    <div class="auth-body">
        <?php if ($demoMode): ?>
        <div class="demo-notice">
            <strong>Demo mode:</strong> <code><?= e($config['demo_email'] ?? '') ?></code> / <code><?= e($config['demo_password'] ?? '') ?></code>
        </div>
        <?php endif; ?>

        <?= alertBox('error', $error) ?>
        <?= alertBox('success', $success) ?>

        <?php if ($googleEnabled && getSetting('google_client_id', '')): ?>
        <a href="../api/auth.php?action=google_login" class="btn-google">
            <svg width="18" height="18" viewBox="0 0 24 24" aria-hidden="true"><path fill="#4285F4" d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z"/><path fill="#34A853" d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z"/><path fill="#FBBC05" d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z"/><path fill="#EA4335" d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z"/></svg>
            Continue with Google
        </a>
        <div class="divider">or</div>
        <?php endif; ?>

        <form method="POST">
            <?= csrfField() ?>
            <?php if ($redirectTo !== ''): ?><input type="hidden" name="redirect" value="<?= e($redirectTo) ?>"><?php endif; ?>
            <div class="form-group">
                <label class="form-label" for="loginEmail">Email address</label>
                <input type="email" name="email" id="loginEmail" class="form-control" required maxlength="191" <?= $_loginEmail === '' ? 'autofocus' : '' ?>
                       value="<?= e($_loginEmail) ?>" autocomplete="username" placeholder="you@company.com">
            </div>
            <div class="form-group">
                <div class="label-row">
                    <label class="form-label" for="loginPassword">Password</label>
                    <a href="forgot-password.php" class="forgot-link">Forgot password?</a>
                </div>
                <div class="input-reveal">
                    <input type="password" name="password" id="loginPassword" class="form-control" required <?= $_loginEmail !== '' && !$demoMode ? 'autofocus' : '' ?>
                           value="<?= $demoMode ? e($config['demo_password'] ?? '') : '' ?>" autocomplete="current-password" data-msg-required="Enter your password.">
                    <button type="button" class="reveal-btn" aria-label="Show password" aria-pressed="false"><?= icon('eye', 16) ?></button>
                </div>
            </div>
            <button type="submit" class="btn btn-primary" data-busy-text="Signing in…">Sign in</button>
        </form>
    </div>
</main>
<p class="auth-legal">&copy; <?= date('Y') ?> <?= e($siteName) ?></p>
</body>
</html>
