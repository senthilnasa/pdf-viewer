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
$token    = trim(get('token', ''));
$error    = '';
$success  = '';

$user = null;
if ($token) {
    // Invites expire after 7 days (NULL = legacy invite created before expiry existed)
    $user = Database::fetchOne(
        "SELECT * FROM users WHERE invite_token = ? AND status = 'invited'
           AND (invite_expires IS NULL OR invite_expires > NOW())",
        [$token]
    );
}

if (!$user && !$error) {
    $error = 'Invalid or expired invitation link.';
}

if (isPost() && $user) {
    verifyCsrf();
    $password = post('password');
    $confirm  = post('confirm');
    $name     = trim(post('name')) ?: $user['name'];

    if (mb_strlen($name) > 120) {
        $error = 'Name must be 120 characters or fewer.';
    } elseif (strlen((string)$password) < 8) {
        $error = 'Password must be at least 8 characters.';
    } elseif (strlen((string)$password) > 72) {
        $error = 'Password must be 72 characters or fewer.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $hash = password_hash($password, PASSWORD_BCRYPT);
        Database::query(
            "UPDATE users SET name = ?, password = ?, status = 'active', invite_token = NULL, invite_expires = NULL
             WHERE id = ? AND status = 'invited'",
            [$name, $hash, $user['id']]
        );
        AuditLog::log(AuditLog::ACTION_INVITATION_ACCEPTED, $user['id'], 'user', $user['id']);
        $success = 'Account activated!';
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Accept invitation — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
</head>
<body class="auth-page">
<main class="auth-card">
    <div class="auth-header">
        <div class="auth-logo"><?= icon('users', 22) ?></div>
        <h1>Join <?= e($siteName) ?></h1>
        <p><?= $user ? 'Set a password to activate your account.' : 'This invitation cannot be used.' ?></p>
    </div>
    <div class="auth-body">
        <?= alertBox('error', $error) ?>
        <?php if (!$user): ?>
        <p class="auth-footer"><a href="login.php">&larr; Back to sign in</a></p>
        <?php elseif ($success): ?><?= alertBox('success', $success, ' <a href="login.php">Sign in now</a>') ?>
        <?php else: ?>
        <p style="margin-bottom:1.25rem;color:var(--text-secondary);font-size:.875rem">You have been invited as <span class="badge badge-primary"><?= e($user['role']) ?></span></p>
        <form method="POST">
            <?= csrfField() ?>
            <div class="form-group">
                <label class="form-label" for="aiEmail">Email</label>
                <input type="email" id="aiEmail" class="form-control" value="<?= e($user['email']) ?>" disabled autocomplete="username">
            </div>
            <div class="form-group">
                <label class="form-label" for="aiName">Your name</label>
                <input type="text" name="name" id="aiName" class="form-control" value="<?= e(post('name', '') ?: $user['name']) ?>" maxlength="120" data-counter autocomplete="name">
            </div>
            <div class="form-group">
                <label class="form-label" for="aiPass">Password</label>
                <div class="input-reveal">
                    <input type="password" name="password" id="aiPass" class="form-control" minlength="8" maxlength="72" required autocomplete="new-password" data-strength>
                    <button type="button" class="reveal-btn" aria-label="Show password" aria-pressed="false"><?= icon('eye', 16) ?></button>
                </div>
            </div>
            <div class="form-group">
                <label class="form-label" for="aiConfirm">Confirm password</label>
                <input type="password" name="confirm" id="aiConfirm" class="form-control" required autocomplete="new-password" data-match="#aiPass">
            </div>
            <button type="submit" class="btn btn-primary" data-busy-text="Activating…">Activate account</button>
        </form>
        <?php endif; ?>
    </div>
</main>
</body>
</html>
