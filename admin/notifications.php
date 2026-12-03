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

if (isPost()) {
    verifyCsrf();
    $action = post('_action', '');

    if ($action === 'mark_read') {
        $notifId = (int)post('notification_id');
        Notification::markAsRead($notifId, $user['id']);
        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    } elseif ($action === 'mark_all_read') {
        Notification::markAllAsRead($user['id']);
        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    } elseif ($action === 'delete') {
        $notifId = (int)post('notification_id');
        Notification::delete($notifId, $user['id']);
        header('Content-Type: application/json');
        echo json_encode(['success' => true]);
        exit;
    }
}

$notifications = Notification::getAll($user['id'], 100);
$unreadCount = Notification::getUnreadCount($user['id']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Notifications — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-ajax.js') ?>" defer></script>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">
        <?= pageHeader(
            'Notifications',
            $unreadCount ? $unreadCount . ' unread of ' . count($notifications) : (count($notifications) ? 'All caught up' : ''),
            $unreadCount > 0 ? '<button type="button" class="btn btn-outline" onclick="markAllRead()">' . icon('check', 16) . 'Mark all as read</button>' : ''
        ) ?>

        <div class="card">
            <?php if (empty($notifications)): ?>
            <div class="empty-state">
                <span class="empty-icon"><?= icon('bell', 22) ?></span>
                <h3>You&rsquo;re all caught up</h3>
                <p>Notifications about uploads, invitations and security events appear here.</p>
            </div>
            <?php else: ?>
            <div>
                <?php foreach ($notifications as $notif): ?>
                <div class="notification-item <?= $notif['read_at'] ? '' : 'unread' ?>" data-id="<?= (int)$notif['id'] ?>">
                    <span class="notif-dot" aria-hidden="true"></span>
                    <div class="notif-body">
                        <div class="notif-title"><?= e($notif['title']) ?></div>
                        <p class="notif-msg"><?= e($notif['message']) ?></p>
                        <div class="notif-meta">
                            <span class="badge badge-secondary"><?= e(str_replace('_', ' ', $notif['type'])) ?></span>
                            <span title="<?= e($notif['created_at']) ?>"><?= timeAgo($notif['created_at']) ?></span>
                            <?php if ($notif['action_url']): ?><a href="<?= e($notif['action_url']) ?>" class="btn btn-xs btn-outline">Open<?= icon('chevron-right', 12) ?></a><?php endif; ?>
                        </div>
                    </div>
                    <div class="notif-actions">
                        <?php if (!$notif['read_at']): ?>
                        <button type="button" class="btn btn-icon" onclick="markRead(<?= (int)$notif['id'] ?>)" title="Mark as read" aria-label="Mark as read"><?= icon('check', 16) ?></button>
                        <?php endif; ?>
                        <button type="button" class="btn btn-icon danger" onclick="deleteNotif(<?= (int)$notif['id'] ?>)" title="Delete" aria-label="Delete notification"><?= icon('trash', 16) ?></button>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
var NOTIF_CSRF = <?= json_encode($auth->generateCsrfToken()) ?>;
function notifPost(fields) {
    var body = new URLSearchParams(fields);
    body.set('csrf_token', NOTIF_CSRF);
    return fetch(document.location.href, {
        method: 'POST',
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        body: body
    }).then(function (r) {
        if (!r.ok) throw new Error('HTTP ' + r.status);
        return r;
    }).catch(function (err) {
        if (window.showToast) showToast('Request failed. Please reload the page and try again.', 'error');
        throw err;
    });
}

function markRead(id) {
    notifPost({ _action: 'mark_read', notification_id: id }).then(function () {
        var row = document.querySelector('[data-id="' + id + '"]');
        if (!row) return;
        row.classList.remove('unread');
        var btn = row.querySelector('button[title="Mark as read"]');
        if (btn) btn.remove();
    });
}

function markAllRead() {
    notifPost({ _action: 'mark_all_read' }).then(function () { location.reload(); });
}

function deleteNotif(id) {
    if (!confirm('Delete this notification?')) return;
    notifPost({ _action: 'delete', notification_id: id }).then(function () {
        var row = document.querySelector('[data-id="' + id + '"]');
        if (row) row.remove();
    });
}
</script>

</body>
</html>
