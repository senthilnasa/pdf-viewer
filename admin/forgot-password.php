<?php
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';
require_once ROOT . '/admin/partials/ui.php';

$config   = bootstrap();
$siteName = getSetting('site_name', $config['site_name']);
$step     = get('step', 'request');
$token    = get('token', '');
$error    = '';
$success  = '';

if (isPost()) {
    verifyCsrf();
    if ($step === 'request') {
        $email = trim(post('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Invalid email.';
        } else {
            // The token is only ever delivered by email. It used to be printed
            // on this page, which let ANY visitor reset ANY account's password
            // (including the admin's) just by typing its email address. The
            // response is also identical whether or not the account exists.
            $auth->generateResetToken($email);
            $success = 'If an account exists for that email, a password reset link has been sent to it.';
        }
    } elseif ($step === 'reset') {
        $token       = post('token') ?: $token;
        $newPassword = post('new_password');
        $confirm     = post('confirm_password');

        if (strlen((string)$newPassword) < 8) {
            $error = 'Password must be at least 8 characters.';
        } elseif (strlen((string)$newPassword) > 72) {
            $error = 'Password must be 72 characters or fewer.';
        } elseif ($newPassword !== $confirm) {
            $error = 'Passwords do not match.';
        } else {
            $user = $auth->validateResetToken($token);
            if (!$user) {
                $error = 'Invalid or expired reset link.';
            } else {
                $auth->resetPassword($user['id'], $newPassword);
                $success = 'Password updated!';
            }
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reset password — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
</head>
<body class="auth-page">
<main class="auth-card">
    <div class="auth-header">
        <div class="auth-logo"><?= icon($step === 'reset' ? 'key' : 'lock', 22) ?></div>
        <h1><?= $step === 'reset' ? 'Choose a new password' : 'Reset your password' ?></h1>
        <p><?= $step === 'reset' ? 'Use at least 8 characters.' : 'Enter your account email and we will send you a reset link.' ?></p>
    </div>
    <div class="auth-body">
        <?= alertBox('error', $error) ?>
        <?php if ($success): ?><?= alertBox('success', $success, $step === 'reset' ? ' <a href="login.php">Sign in now</a>' : '') ?>
        <?php elseif ($step === 'request'): ?>
        <form method="POST">
            <?= csrfField() ?>
            <div class="form-group">
                <label class="form-label" for="fpEmail">Email address</label>
                <input type="email" name="email" id="fpEmail" class="form-control" required maxlength="191" autofocus autocomplete="email" placeholder="you@company.com"
                       value="<?= e(isPost() ? (string)post('email') : '') ?>">
            </div>
            <button type="submit" class="btn btn-primary" data-busy-text="Sending…">Send reset link</button>
        </form>
        <?php elseif ($step === 'reset'): ?>
        <form method="POST">
            <?= csrfField() ?>
            <input type="hidden" name="token" value="<?= e($token) ?>">
            <div class="form-group">
                <label class="form-label" for="fpNew">New password</label>
                <div class="input-reveal">
                    <input type="password" name="new_password" id="fpNew" class="form-control" minlength="8" maxlength="72" required autofocus autocomplete="new-password" data-strength>
                    <button type="button" class="reveal-btn" aria-label="Show password" aria-pressed="false"><?= icon('eye', 16) ?></button>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="fpConfirm">Confirm password</label>
                <input type="password" name="confirm_password" id="fpConfirm" class="form-control" required autocomplete="new-password" data-match="#fpNew">
            </div>
            <button type="submit" class="btn btn-primary" data-busy-text="Updating…">Update password</button>
        </form>
        <?php endif; ?>
        <p class="auth-footer"><a href="login.php">&larr; Back to sign in</a></p>
    </div>
</main>
</body>
</html>
