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
$errorField = '';
$success  = '';

$_inviteUrl  = null;
$_inviteNote = '';
$_toastType  = null;

/** Send the invitation email; returns [sent, reason]. Never throws. */
$sendInviteEmail = function (string $email, string $name, string $role, string $url) use ($siteName, &$user): array {
    try {
        // Don't let a dead/blocked SMTP server hang the request until a proxy
        // (e.g. Cloudflare, 100 s) kills it — that looked like "Add user is broken"
        // while the user row had in fact been created.
        @set_time_limit(60);
        $emailData = EmailTemplate::invitationEmail(['name' => $name ?: $email, 'role' => $role], $url, $siteName, $user['name']);
        $r = EmailManager::send($email, $emailData['subject'], $emailData['html'], $emailData['plain'], [], emailProviderConfig());
        return [!empty($r['success']), (string)($r['message'] ?? '')];
    } catch (Throwable $e) {
        error_log('[pdf-viewer] invitation email failed: ' . $e->getMessage());
        return [false, $e->getMessage()];
    }
};

if (isPost()) {
    verifyCsrf();
    $isAjax     = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    $postAction = post('_action');

    if ($postAction === 'invite') {
        $email = trim((string)post('email'));
        $name  = trim((string)post('name'));
        $role  = (string)post('role', 'viewer');
        // "invite" = email a link so they choose their own password;
        // "password" = create the account right away (works without email).
        $mode  = post('mode', 'invite') === 'password' ? 'password' : 'invite';
        $pass  = (string)post('password', '');

        if ($email === '') {
            [$error, $errorField] = ['Email address is required.', 'email'];
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 191) {
            [$error, $errorField] = ['Enter a valid email address, e.g. name@example.com.', 'email'];
        } elseif (mb_strlen($name) > 120) {
            [$error, $errorField] = ['Name must be 120 characters or fewer.', 'name'];
        } elseif (!in_array($role, ['admin', 'editor', 'viewer'], true)) {
            [$error, $errorField] = ['Invalid role.', 'role'];
        } elseif ($mode === 'password' && strlen($pass) < 8) {
            [$error, $errorField] = ['Password must be at least 8 characters.', 'password'];
        } elseif ($mode === 'password' && strlen($pass) > 72) {
            [$error, $errorField] = ['Password must be 72 characters or fewer.', 'password'];
        } elseif ($mode === 'password' && !hash_equals($pass, (string)post('password_confirm', ''))) {
            [$error, $errorField] = ['Passwords do not match.', 'password_confirm'];
        } elseif (Database::fetchOne('SELECT id FROM users WHERE email = ?', [$email])) {
            [$error, $errorField] = ['A user with this email already exists.', 'email'];
        } else {
            $token = bin2hex(random_bytes(32));
            try {
                if ($mode === 'password') {
                    $newUserId = (int)Database::insert(
                        "INSERT INTO users (name, email, role, status, password, auth_provider) VALUES (?, ?, ?, 'active', ?, 'local')",
                        [$name ?: $email, $email, $role, password_hash($pass, PASSWORD_BCRYPT)]
                    );
                } else {
                    // Invites expire after 7 days; see accept-invite.php
                    $newUserId = (int)Database::insert(
                        "INSERT INTO users (name, email, role, status, invite_token, invite_expires, auth_provider)
                         VALUES (?, ?, ?, 'invited', ?, DATE_ADD(NOW(), INTERVAL 7 DAY), 'local')",
                        [$name ?: $email, $email, $role, $token]
                    );
                }
            } catch (PDOException $e) {
                if (!Database::isDuplicateKey($e)) throw $e;
                $newUserId = 0; // concurrent request for the same email
            }

            if (empty($newUserId)) {
                [$error, $errorField] = ['A user with this email already exists.', 'email'];
            } elseif ($mode === 'password') {
                AuditLog::log(AuditLog::ACTION_USER_CREATED, $user['id'], 'user', $newUserId, ['email' => $email, 'role' => $role]);
                $success = 'User added. ' . ($name ?: $email) . ' can sign in now with the password you set.';
            } else {
                $_inviteUrl = $config['base_url'] . '/admin/accept-invite.php?token=' . $token;
                AuditLog::log(AuditLog::ACTION_INVITATION_SENT, $user['id'], 'user', $newUserId, ['email' => $email, 'role' => $role]);

                [$sent, $why] = $sendInviteEmail($email, $name, $role, $_inviteUrl);
                if ($sent) {
                    $success     = 'Invitation sent to ' . $email . '.';
                    $_inviteNote = 'We emailed them this link too. It is valid for 7 days.';
                } else {
                    $success     = 'Invitation created, but the email could not be sent — copy the link and send it yourself.';
                    $_inviteNote = 'Email not sent' . ($why !== '' ? ' (' . $why . ')' : '') . '. Check Settings → Email, or send this link yourself. It is valid for 7 days.';
                    $_toastType  = 'warning';
                }
            }
        }
    }

    // New invite link for someone who hasn't accepted yet (lost / expired link)
    if ($postAction === 'invite_link') {
        $memberId = (int)post('member_id');
        $member   = Database::fetchOne("SELECT id, name, email, role FROM users WHERE id = ? AND status = 'invited'", [$memberId]);
        if (!$member) {
            $error = 'This person has already accepted their invitation or no longer exists.';
        } else {
            $token = bin2hex(random_bytes(32));
            Database::query(
                "UPDATE users SET invite_token = ?, invite_expires = DATE_ADD(NOW(), INTERVAL 7 DAY) WHERE id = ? AND status = 'invited'",
                [$token, $memberId]
            );
            $_inviteUrl = $config['base_url'] . '/admin/accept-invite.php?token=' . $token;
            AuditLog::log(AuditLog::ACTION_INVITATION_SENT, $user['id'], 'user', $memberId, ['email' => $member['email'], 'resent' => true]);
            if (post('send_email') === '1') {
                [$sent, $why] = $sendInviteEmail($member['email'], $member['name'], $member['role'], $_inviteUrl);
                $success     = $sent ? 'Invitation re-sent to ' . $member['email'] . '.' : 'New invite link created, but the email could not be sent.';
                $_inviteNote = $sent ? 'A new link was emailed. The previous link no longer works.' : 'Email not sent' . ($why !== '' ? ' (' . $why . ')' : '') . '. Copy this link and send it yourself. The previous link no longer works.';
                if (!$sent) $_toastType = 'warning';
            } else {
                $success     = 'New invite link created for ' . $member['email'] . '.';
                $_inviteNote = 'Valid for 7 days. The previous link no longer works.';
            }
        }
    }

    if ($postAction === 'update_role') {
        $memberId = (int)post('member_id');
        $newRole  = post('role');
        if ($memberId === $user['id']) {
            $error = "You cannot change your own role.";
        } elseif (!in_array($newRole, ['admin', 'editor', 'viewer'])) {
            $error = 'Invalid role.';
        } else {
            Database::query('UPDATE users SET role = ? WHERE id = ?', [$newRole, $memberId]);
            AuditLog::log(AuditLog::ACTION_USER_ROLE_CHANGED, $user['id'], 'user', $memberId, ['new_role' => $newRole]);
            $success = 'Role updated.';
        }
    }

    if ($postAction === 'deactivate') {
        $memberId = (int)post('member_id');
        if ($memberId === $user['id']) {
            $error = "You cannot deactivate your own account.";
        } else {
            Database::query("UPDATE users SET status = 'inactive' WHERE id = ?", [$memberId]);
            AuditLog::log(AuditLog::ACTION_USER_DEACTIVATED, $user['id'], 'user', $memberId);
            $success = 'User deactivated.';
        }
    }

    if ($postAction === 'activate') {
        $memberId = (int)post('member_id');
        // Only re-activate *inactive* accounts. Activating an "invited" user
        // (no password yet) invalidated their invite link and locked them out.
        $stmt = Database::query("UPDATE users SET status = 'active' WHERE id = ? AND status = 'inactive'", [$memberId]);
        if ($stmt->rowCount() > 0) {
            AuditLog::log(AuditLog::ACTION_USER_ACTIVATED, $user['id'], 'user', $memberId);
            $success = 'User activated.';
        } else {
            $error = 'Only inactive users can be activated. Invited users must accept their invitation.';
        }
    }

    if ($postAction === 'delete') {
        $memberId = (int)post('member_id');
        if ($memberId === $user['id']) {
            $error = 'You cannot delete your own account.';
        } else {
            $docCount = (int)Database::fetchScalar('SELECT COUNT(*) FROM pdf_documents WHERE created_by = ?', [$memberId]);
            if ($docCount > 0) {
                // pdf_documents.created_by is ON DELETE RESTRICT — the DELETE
                // used to throw an uncaught PDOException (HTML 500 for AJAX).
                $error = "This user owns {$docCount} document(s). Deactivate the account instead, or reassign/delete their documents first.";
            } else {
                Database::query('DELETE FROM users WHERE id = ?', [$memberId]);
                AuditLog::log(AuditLog::ACTION_USER_DELETED, $user['id'], 'user', $memberId);
                $success = 'User deleted.';
            }
        }
    }

    if (!in_array($postAction, ['invite', 'invite_link', 'update_role', 'deactivate', 'activate', 'delete'], true)) {
        $error = 'Unknown request — please reload the page and try again.';
    }
    if ($error && $postAction === 'invite') {
        formKeep(true, 'invite');   // non-AJAX: re-open the invite dialog with the typed values
    }

    if ($isAjax) {
        header('Content-Type: application/json');
        $resp = ['success' => !$error, 'message' => $error ?: $success, 'reload' => !$error];
        if ($error && $errorField) $resp['errors'] = [$errorField => $error];
        if ($_toastType) $resp['toastType'] = $_toastType;
        if ($_inviteUrl) {
            $resp['inviteUrl']     = $_inviteUrl;
            $resp['inviteNote']    = $_inviteNote;
            $resp['reload']        = false; // modal shows URL, reload after dismiss
            $resp['reloadOnClose'] = true;
        }
        echo json_encode($resp);
        exit;
    }
}

// CSV export
if (get('export') === 'users_csv') {
    $rows = Database::fetchAll(
        "SELECT name, email, role, status, created_at, last_login FROM users ORDER BY created_at DESC"
    );
    exportCsv($rows, 'users-' . date('Ymd') . '.csv');
}

$members = Database::fetchAll(
    'SELECT *, (SELECT COUNT(*) FROM pdf_documents WHERE created_by = users.id) AS pdf_count FROM users ORDER BY created_at DESC'
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Team — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
    <script src="../<?= asset('assets/js/admin-ajax.js') ?>" defer></script>
    <style>
        .role-select { height: 30px; font-size: .8125rem; width: auto; min-width: 110px; padding-left: .5rem; box-shadow: none; }
        .role-form { display: inline-flex; margin: 0; }
        .add-mode { display: grid; grid-template-columns: 1fr 1fr; gap: .5rem; }
        .add-mode-opt { position: relative; display: block; cursor: pointer; }
        .add-mode-opt input { position: absolute; opacity: 0; pointer-events: none; }
        .add-mode-opt > span {
            display: flex; flex-direction: column; gap: .2rem; height: 100%;
            padding: .7rem .8rem; border: 1px solid var(--border, #e2e8f0); border-radius: 10px;
            transition: border-color .15s, box-shadow .15s, background .15s;
        }
        .add-mode-opt strong { display: inline-flex; align-items: center; gap: .4rem; font-size: .85rem; }
        .add-mode-opt small { color: var(--text-muted, #64748b); font-size: .75rem; line-height: 1.35; }
        .add-mode-opt:hover > span { border-color: var(--primary, #4f46e5); }
        .add-mode-opt input:checked + span {
            border-color: var(--primary, #4f46e5);
            box-shadow: 0 0 0 3px color-mix(in srgb, var(--primary, #4f46e5) 18%, transparent);
            background: color-mix(in srgb, var(--primary, #4f46e5) 6%, transparent);
        }
        .add-mode-opt input:focus-visible + span { outline: 2px solid var(--primary, #4f46e5); outline-offset: 2px; }
        @media (max-width: 480px) { .add-mode { grid-template-columns: 1fr; } }
    </style>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">
        <?php
        $_counts = ['active' => 0, 'invited' => 0, 'inactive' => 0];
        foreach ($members as $m) { if (isset($_counts[$m['status']])) $_counts[$m['status']]++; }
        ?>
        <?= pageHeader(
            'Team',
            number_format(count($members)) . ' members · ' . $_counts['active'] . ' active' . ($_counts['invited'] ? ' · ' . $_counts['invited'] . ' pending invite' . ($_counts['invited'] === 1 ? '' : 's') : ''),
            '<a href="?export=users_csv" class="btn btn-outline">' . icon('download', 16) . 'Export CSV</a>'
            . '<button type="button" class="btn btn-primary" onclick="openInviteModal()">' . icon('plus', 16) . 'Add member</button>'
        ) ?>

        <?php if ($error && !$errorField): ?><?= alertBox('error', $error) ?><?php endif; ?>
        <?php if ($success): ?><?= alertBox('success', $success, $_inviteUrl ? '<div style="margin-top:.375rem"><code style="word-break:break-all">' . e($_inviteUrl) . '</code></div>' : '') ?><?php endif; ?>

        <div class="card">
            <div class="card-body flush">
                <div class="table-responsive">
                <table class="table">
                    <thead><tr>
                        <th>Member</th>
                        <th>Role</th>
                        <th>Status</th>
                        <th class="num hide-sm">PDFs</th>
                        <th class="hide-md">Last login</th>
                        <th class="col-actions"><span class="sr-only">Actions</span></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($members as $member): $isMe = (int)$member['id'] === (int)$user['id']; ?>
                    <tr>
                        <td>
                            <div class="cell-user">
                                <span class="user-avatar"><?= e(strtoupper(mb_substr($member['name'], 0, 1))) ?></span>
                                <span style="min-width:0">
                                    <strong class="nowrap"><?= e($member['name']) ?></strong><?php if ($isMe): ?> <span class="badge badge-secondary">You</span><?php endif; ?>
                                    <span class="cell-sub"><?= e($member['email']) ?></span>
                                </span>
                            </div>
                        </td>
                        <td>
                            <?php if (!$isMe): ?>
                            <form method="POST" class="role-form" data-ajax>
                                <?= csrfField() ?>
                                <input type="hidden" name="_action" value="update_role">
                                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                <label class="sr-only" for="role-<?= (int)$member['id'] ?>">Role for <?= e($member['name']) ?></label>
                                <select name="role" id="role-<?= (int)$member['id'] ?>" class="form-control role-select" onchange="this.form.requestSubmit ? this.form.requestSubmit() : this.form.submit()">
                                    <option value="admin"<?= selectedIf($member['role'], 'admin') ?>>Admin</option>
                                    <option value="editor"<?= selectedIf($member['role'], 'editor') ?>>Editor</option>
                                    <option value="viewer"<?= selectedIf($member['role'], 'viewer') ?>>Viewer</option>
                                </select>
                            </form>
                            <?php else: ?>
                                <span class="badge badge-primary"><?= e($member['role']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td><span class="badge badge-dot badge-<?= $member['status']==='active'?'success':($member['status']==='invited'?'warning':'secondary') ?>"><?= e($member['status']) ?></span></td>
                        <td class="num hide-sm"><?= number_format($member['pdf_count']) ?></td>
                        <td class="nowrap muted hide-md"><?= $member['last_login'] ? timeAgo($member['last_login']) : 'Never' ?></td>
                        <td class="col-actions">
                            <?php if (!$isMe): ?>
                            <div class="btn-group">
                            <?php if ($member['status'] === 'active'): ?>
                            <form method="POST" data-ajax onsubmit="return confirm('Deactivate this user? They will no longer be able to sign in.')">
                                <?= csrfField() ?>
                                <input type="hidden" name="_action" value="deactivate">
                                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-ghost btn-warning-ghost" title="Deactivate">Deactivate</button>
                            </form>
                            <?php elseif ($member['status'] === 'invited'): ?>
                            <form method="POST" data-ajax>
                                <?= csrfField() ?>
                                <input type="hidden" name="_action" value="invite_link">
                                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-ghost" title="Create a new invite link (the old one stops working)">Invite link</button>
                            </form>
                            <form method="POST" data-ajax>
                                <?= csrfField() ?>
                                <input type="hidden" name="_action" value="invite_link">
                                <input type="hidden" name="send_email" value="1">
                                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-ghost" title="Email a new invite link">Resend</button>
                            </form>
                            <?php elseif ($member['status'] === 'inactive'): ?>
                            <form method="POST" data-ajax>
                                <?= csrfField() ?>
                                <input type="hidden" name="_action" value="activate">
                                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                <button type="submit" class="btn btn-sm btn-ghost" title="Activate">Activate</button>
                            </form>
                            <?php endif; ?>
                            <form method="POST" data-ajax onsubmit="return confirm('Delete this user permanently?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="_action" value="delete">
                                <input type="hidden" name="member_id" value="<?= (int)$member['id'] ?>">
                                <button type="submit" class="btn btn-icon danger btn-danger" title="Delete user" aria-label="Delete <?= e($member['name']) ?>"><?= icon('trash', 16) ?></button>
                            </form>
                            </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Invite Modal -->
<div class="modal" id="inviteModal" role="dialog" aria-modal="true" aria-labelledby="inviteModalTitle">
    <div class="modal-backdrop" onclick="closeInviteModal()"></div>
    <div class="modal-dialog">
        <div class="modal-header">
            <div><h3 id="inviteModalTitle">Add a team member</h3><p id="inviteModalSub">They&rsquo;ll get a link to set their own password (valid for 7 days).</p></div>
            <button type="button" class="modal-close" aria-label="Close" onclick="closeInviteModal()">&times;</button>
        </div>
        <form method="POST" data-ajax id="inviteForm">
            <?= csrfField() ?>
            <input type="hidden" name="_action" value="invite">
            <div class="modal-body">
                <?php $_im = old('mode', 'invite', 'invite') === 'password' ? 'password' : 'invite'; ?>
                <div class="form-group">
                    <span class="form-label" id="inviteModeLabel">How should they get access?</span>
                    <div class="add-mode" role="radiogroup" aria-labelledby="inviteModeLabel">
                        <label class="add-mode-opt">
                            <input type="radio" name="mode" value="invite"<?= $_im === 'invite' ? ' checked' : '' ?>>
                            <span><strong><?= icon('mail', 16) ?>Send an invite link</strong><small>They choose their own password</small></span>
                        </label>
                        <label class="add-mode-opt">
                            <input type="radio" name="mode" value="password"<?= $_im === 'password' ? ' checked' : '' ?>>
                            <span><strong><?= icon('key', 16) ?>Set a password now</strong><small>Works without email — share it securely</small></span>
                        </label>
                    </div>
                </div>
                <div class="form-group">
                    <label class="form-label" for="inviteEmail">Email address<?= reqMark() ?></label>
                    <input type="email" name="email" id="inviteEmail" class="form-control" required maxlength="191" autocomplete="off" placeholder="name@company.com"
                           value="<?= e(old('email', '', 'invite')) ?>"<?= $errorField === 'email' ? ' data-server-error="' . e($error) . '"' : '' ?>>
                </div>
                <div class="form-group">
                    <label class="form-label" for="inviteName">Name<span class="optional">(optional)</span></label>
                    <input type="text" name="name" id="inviteName" class="form-control" maxlength="120" autocomplete="off" placeholder="Defaults to the email address"
                           value="<?= e(old('name', '', 'invite')) ?>"<?= $errorField === 'name' ? ' data-server-error="' . e($error) . '"' : '' ?>>
                </div>
                <div class="form-group">
                    <label class="form-label" for="inviteRole">Role</label>
                    <?php $_ir = old('role', 'viewer', 'invite'); ?>
                    <select name="role" id="inviteRole" class="form-control">
                        <option value="viewer"<?= selectedIf($_ir, 'viewer') ?>>Viewer — view analytics and reports</option>
                        <option value="editor"<?= selectedIf($_ir, 'editor') ?>>Editor — upload and manage documents</option>
                        <option value="admin"<?= selectedIf($_ir, 'admin') ?>>Admin — full access, including settings</option>
                    </select>
                </div>
                <div id="invitePasswordFields"<?= $_im === 'password' ? '' : ' hidden' ?>>
                    <div class="form-group">
                        <label class="form-label" for="invitePassword">Password<?= reqMark() ?></label>
                        <input type="password" name="password" id="invitePassword" class="form-control" minlength="8" maxlength="72" autocomplete="new-password" data-strength
                               required<?= $_im === 'password' ? '' : ' disabled' ?><?= $errorField === 'password' ? ' data-server-error="' . e($error) . '"' : '' ?>>
                        <small class="form-hint">At least 8 characters. They can change it later under Profile.</small>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="invitePasswordConfirm">Confirm password<?= reqMark() ?></label>
                        <input type="password" name="password_confirm" id="invitePasswordConfirm" class="form-control" maxlength="72" autocomplete="new-password" data-match="#invitePassword"
                               required<?= $_im === 'password' ? '' : ' disabled' ?><?= $errorField === 'password_confirm' ? ' data-server-error="' . e($error) . '"' : '' ?>>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeInviteModal()">Cancel</button>
                <button type="submit" class="btn btn-primary" id="inviteSubmit"><?= icon('mail', 16) ?><span>Send invite</span></button>
            </div>
        </form>
    </div>
</div>
<script>
function openInviteModal() {
    document.getElementById('inviteModal').classList.add('open');
    setTimeout(function () { document.getElementById('inviteEmail').focus(); }, 60);
}
function closeInviteModal() {
    document.getElementById('inviteModal').classList.remove('open');
}
// Invite link vs. set-a-password: hidden password fields are disabled so
// neither the browser nor the live validator requires them.
(function () {
    var form = document.getElementById('inviteForm');
    function syncMode() {
        var pw = form.querySelector('input[name=mode]:checked').value === 'password';
        var box = document.getElementById('invitePasswordFields');
        box.hidden = !pw;
        box.querySelectorAll('input').forEach(function (i) { i.disabled = !pw; });
        document.querySelector('#inviteSubmit span').textContent = pw ? 'Add user' : 'Send invite';
        document.getElementById('inviteModalSub').textContent = pw
            ? 'The account is active right away — share the password with them securely.'
            : 'They’ll get a link to set their own password (valid for 7 days).';
    }
    form.querySelectorAll('input[name=mode]').forEach(function (r) { r.addEventListener('change', syncMode); });
    syncMode();
})();
if (new URLSearchParams(location.search).get('invite') === '1') document.addEventListener('DOMContentLoaded', openInviteModal);
<?php if (formKeeping('invite')): ?>
document.addEventListener('DOMContentLoaded', openInviteModal); // non-AJAX invite failed: show it again, values kept
<?php endif; ?>
</script>
</body>
</html>
