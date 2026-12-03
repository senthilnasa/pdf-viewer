<?php
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/EmailProvider.php';
require ROOT . '/includes/EmailTemplate.php';
require ROOT . '/includes/AuditLog.php';
require ROOT . '/includes/Notification.php';
require ROOT . '/includes/helpers.php';
require_once ROOT . '/admin/partials/ui.php';

$config = bootstrap();
$auth->requireLogin();

$user = $auth->currentUser();
$siteName = getSetting('site_name', $config['site_name']);
$error = '';
$errorField = '';
$success = '';

if (isPost()) {
    verifyCsrf();
    $action = (string)post('_action', '');

    if ($action === 'update_profile') {
        $name = trim(post('name'));
        if (mb_strlen($name) < 2) {
            [$error, $errorField] = ['Name must be at least 2 characters.', 'name'];
        } elseif (mb_strlen($name) > 120) {
            // users.name is VARCHAR(120): longer values threw "Data too long" (500)
            [$error, $errorField] = ['Name must be 120 characters or fewer.', 'name'];
        } else {
            Database::query('UPDATE users SET name = ? WHERE id = ?', [$name, $user['id']]);
            $_SESSION['user_name'] = $name;
            $success = 'Profile updated successfully.';
            $user = $auth->currentUser();
            AuditLog::log(AuditLog::ACTION_PROFILE_UPDATED, $user['id'], 'user', $user['id'], ['name' => $name]);
        }
    } elseif ($action === 'change_password') {
        $current = post('current_password');
        $newPass = post('new_password');
        $confirm = post('confirm_password');

        if (!password_verify((string)$current, (string)$user['password'])) {
            [$error, $errorField] = ['Current password is incorrect.', 'current_password'];
        } elseif (strlen((string)$newPass) < 8) {
            [$error, $errorField] = ['New password must be at least 8 characters.', 'new_password'];
        } elseif (strlen((string)$newPass) > 72) {
            // bcrypt ignores everything after 72 bytes
            [$error, $errorField] = ['New password must be 72 characters or fewer.', 'new_password'];
        } elseif ($newPass !== $confirm) {
            [$error, $errorField] = ['Passwords do not match.', 'confirm_password'];
        } else {
            $hash = password_hash($newPass, PASSWORD_BCRYPT);
            Database::query('UPDATE users SET password = ? WHERE id = ?', [$hash, $user['id']]);
            session_regenerate_id(true);
            $success = 'Password changed successfully.';
            AuditLog::log(AuditLog::ACTION_PASSWORD_CHANGED, $user['id'], 'user', $user['id']);
        }
    } elseif ($action === 'change_email') {
        $newEmail = trim(post('new_email'));
        $password = post('password');

        if (!filter_var($newEmail, FILTER_VALIDATE_EMAIL) || strlen($newEmail) > 191) {
            [$error, $errorField] = ['Enter a valid email address, e.g. name@example.com.', 'new_email'];
        } elseif (!password_verify((string)$password, (string)$user['password'])) {
            [$error, $errorField] = ['Password is incorrect.', 'password'];
        } elseif ($newEmail === $user['email']) {
            [$error, $errorField] = ['The new email must be different from your current one.', 'new_email'];
        } else {
            $existing = Database::fetchOne('SELECT id FROM users WHERE email = ? AND id != ?', [$newEmail, $user['id']]);
            if ($existing) {
                [$error, $errorField] = ['This email is already in use.', 'new_email'];
            } else {
                $oldEmail = $user['email']; // capture BEFORE reloading the row
                Database::query('UPDATE users SET email = ? WHERE id = ?', [$newEmail, $user['id']]);
                $_SESSION['user_email'] = $newEmail;
                $success = 'Email updated successfully.';
                $user = $auth->currentUser();
                AuditLog::log(AuditLog::ACTION_EMAIL_CHANGED, $user['id'], 'user', $user['id'], ['old_email' => $oldEmail, 'new_email' => $newEmail]);
            }
        }
    } else {
        $error = 'Unknown request — please reload the page and try again.';
    }
    // Keep what was typed in the submitted form (never the passwords)
    if ($error) formKeep(true, $action);
}
?>
<?php
/** data-server-error for the field that failed (only in the submitted form). */
function pErr(string $name): string
{
    global $error, $errorField;
    return ($error && $errorField === $name) ? ' data-server-error="' . e($error) . '"' : '';
}
$_pwAction = $action ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Profile — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
    <script src="../<?= asset('assets/js/admin-ajax.js') ?>" defer></script>
    <style>
        .profile-head { display: flex; align-items: center; gap: 1rem; }
        .profile-head .user-avatar { width: 48px; height: 48px; font-size: 1.125rem; }
    </style>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">
        <div class="page-header">
            <div class="profile-head">
                <span class="user-avatar"><?= e(strtoupper(mb_substr($user['name'] ?? 'U', 0, 1))) ?></span>
                <div class="page-header-text">
                    <h1><?= e($user['name']) ?></h1>
                    <p class="page-subtitle"><?= e($user['email']) ?> · <?= e(ucfirst($user['role'])) ?></p>
                </div>
            </div>
        </div>

        <?php if ($error && !$errorField): ?><?= alertBox('error', $error) ?><?php endif; ?>
        <?php if ($error && $errorField): ?><?= alertBox('error', 'Please fix the highlighted field and try again.') ?><?php endif; ?>
        <?php if ($success): ?><?= alertBox('success', $success) ?><?php endif; ?>

        <!-- Account -->
        <section class="settings-section">
            <div class="settings-section-info">
                <h2>Account</h2>
                <p>Your display name appears in the admin panel, audit logs and invitation emails.</p>
            </div>
            <div class="settings-section-body">
                <form method="POST" class="card">
                    <div class="card-body">
                        <?= csrfField() ?>
                        <input type="hidden" name="_action" value="update_profile">
                        <div class="form-group">
                            <label class="form-label" for="pName">Name<?= reqMark() ?></label>
                            <input type="text" name="name" id="pName" class="form-control" required minlength="2" maxlength="120" data-counter autocomplete="name"
                                   value="<?= e(old('name', $user['name'], 'update_profile')) ?>"<?= pErr('name') ?>>
                        </div>
                        <dl class="dl" style="margin-top:1rem">
                            <dt>Email</dt><dd><?= e($user['email']) ?></dd>
                            <dt>Role</dt><dd><?= e(ucfirst($user['role'])) ?></dd>
                            <dt>Member since</dt><dd><?= e(formatDate((string)($user['created_at'] ?? ''))) ?></dd>
                        </dl>
                    </div>
                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary">Save profile</button>
                    </div>
                </form>
            </div>
        </section>

        <!-- Password -->
        <section class="settings-section">
            <div class="settings-section-info">
                <h2>Password</h2>
                <p>Use at least 8 characters. A longer passphrase with a mix of letters, numbers and symbols is stronger.</p>
            </div>
            <div class="settings-section-body">
                <form method="POST" class="card">
                    <div class="card-body">
                        <?= csrfField() ?>
                        <input type="hidden" name="_action" value="change_password">
                        <input type="text" name="username" value="<?= e($user['email']) ?>" autocomplete="username" hidden aria-hidden="true" tabindex="-1" data-novalidate>
                        <div class="form-group">
                            <label class="form-label" for="pCurrent">Current password<?= reqMark() ?></label>
                            <div class="input-reveal">
                                <input type="password" name="current_password" id="pCurrent" class="form-control" required autocomplete="current-password"<?= pErr('current_password') ?>>
                                <button type="button" class="reveal-btn" aria-label="Show password" aria-pressed="false"><?= icon('eye', 16) ?></button>
                            </div>
                        </div>
                        <div class="grid-2">
                            <div class="form-group">
                                <label class="form-label" for="pNew">New password<?= reqMark() ?></label>
                                <div class="input-reveal">
                                    <input type="password" name="new_password" id="pNew" class="form-control" minlength="8" maxlength="72" required autocomplete="new-password" data-strength<?= pErr('new_password') ?>>
                                    <button type="button" class="reveal-btn" aria-label="Show password" aria-pressed="false"><?= icon('eye', 16) ?></button>
                                </div>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="pConfirm">Confirm new password<?= reqMark() ?></label>
                                <input type="password" name="confirm_password" id="pConfirm" class="form-control" required autocomplete="new-password" data-match="#pNew"<?= pErr('confirm_password') ?>>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary">Update password</button>
                    </div>
                </form>
            </div>
        </section>

        <!-- Email -->
        <section class="settings-section">
            <div class="settings-section-info">
                <h2>Email address</h2>
                <p>Used to sign in and for password resets. Confirm with your current password.</p>
            </div>
            <div class="settings-section-body">
                <form method="POST" class="card">
                    <div class="card-body">
                        <?= csrfField() ?>
                        <input type="hidden" name="_action" value="change_email">
                        <div class="grid-2">
                            <div class="form-group">
                                <label class="form-label" for="pEmail">New email address<?= reqMark() ?></label>
                                <input type="email" name="new_email" id="pEmail" class="form-control" required maxlength="191" autocomplete="email" placeholder="<?= e($user['email']) ?>"
                                       value="<?= e(old('new_email', '', 'change_email')) ?>"<?= pErr('new_email') ?>>
                            </div>
                            <div class="form-group">
                                <label class="form-label" for="pEmailPass">Current password<?= reqMark() ?></label>
                                <input type="password" name="password" id="pEmailPass" class="form-control" required autocomplete="current-password"<?= pErr('password') ?>>
                            </div>
                        </div>
                    </div>
                    <div class="card-footer">
                        <button type="submit" class="btn btn-primary">Update email</button>
                    </div>
                </form>
            </div>
        </section>
    </div>
</div>

</body>
</html>
