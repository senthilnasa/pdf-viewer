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
$auth->requireRole('admin');

$siteName = getSetting('site_name', $config['site_name']);

// Filters
$action = is_string(get('action', '')) ? get('action', '') : '';
$userId = (int)get('user_id', 0);
$days = max(0, (int)get('days', 7)); // 0 = all time

// Query-string fragment that preserves the filters (incl. days=0 "all time",
// which the old `if (get($k))` check silently dropped).
$filterQs = http_build_query(array_filter(
    ['action' => $action, 'user_id' => $userId ?: '', 'days' => $days],
    fn($v) => $v !== ''
));

// Build query
$where = ['1=1'];
$params = [];

if ($action) {
    $where[] = 'a.action = ?';
    $params[] = $action;
}

if ($userId) {
    $where[] = 'a.user_id = ?';
    $params[] = $userId;
}

if ($days) {
    $where[] = 'a.logged_at >= DATE_SUB(NOW(), INTERVAL ? DAY)';
    $params[] = $days;
}

$totalRecords = (int)Database::fetchScalar(
    'SELECT COUNT(*) FROM audit_logs a WHERE ' . implode(' AND ', $where),
    $params
);

$perPage = 50;
$currentPage = max(1, (int)get('page', 1));
$totalPages = max(1, (int)ceil($totalRecords / $perPage));
$currentPage = min($currentPage, $totalPages);
$offset = ($currentPage - 1) * $perPage;

// Export CSV — the full filtered result set, not just the current 50-row page
if (get('export') === '1') {
    $logs = Database::fetchAll(
        'SELECT a.*, u.name, u.email FROM audit_logs a
         LEFT JOIN users u ON u.id = a.user_id
         WHERE ' . implode(' AND ', $where) . '
         ORDER BY a.logged_at DESC
         LIMIT 100000',
        $params
    );
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="audit-logs-' . date('Ymd') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['Timestamp', 'User', 'Email', 'Action', 'Resource', 'Resource ID', 'IP Address']);
    foreach ($logs as $log) {
        fputcsv($out, array_map('csvSafeCell', [
            $log['logged_at'],
            $log['name'] ?? 'Unknown',
            $log['email'] ?? '',
            $log['action'],
            $log['resource_type'],
            $log['resource_id'],
            $log['ip_address'],
        ]));
    }
    fclose($out);
    exit;
}

$logs = Database::fetchAll(
    'SELECT a.*, u.name, u.email FROM audit_logs a
     LEFT JOIN users u ON u.id = a.user_id
     WHERE ' . implode(' AND ', $where) . '
     ORDER BY a.logged_at DESC
     LIMIT ? OFFSET ?',
    array_merge($params, [$perPage, $offset])
);

$actions = Database::fetchAll('SELECT DISTINCT action FROM audit_logs ORDER BY action ASC');
$users = Database::fetchAll('SELECT id, name, email FROM users WHERE status = "active" ORDER BY name ASC');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Audit Logs — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">
        <?= pageHeader(
            'Audit logs',
            number_format($totalRecords) . ' event' . ($totalRecords === 1 ? '' : 's') . ($days ? ' in the last ' . ($days === 1 ? '24 hours' : $days . ' days') : ' (all time)') . ' · who did what, and when',
            '<a href="?export=1&amp;' . e($filterQs) . '" class="btn btn-outline">' . icon('download', 16) . 'Export CSV</a>'
        ) ?>

        <div class="card">
            <div class="card-body">
                <button type="button" class="btn btn-sm btn-outline filter-toggle" aria-controls="alFilters" aria-expanded="false"><?= icon('filter', 15) ?>Filters<?= ($action || $userId) ? ' <span class="badge badge-primary">' . (($action ? 1 : 0) + ($userId ? 1 : 0)) . '</span>' : '' ?></button>
                <div class="filter-sheet" id="alFilters">
                <form method="GET" class="filter-grid filter-sheet-body">
                    <div class="filter-sheet-head"><span>Filters</span><button type="button" class="btn btn-icon" data-filter-close aria-label="Close filters"><?= icon('x', 18) ?></button></div>
                    <div class="form-group" style="margin:0">
                        <label class="form-label" for="alAction">Action</label>
                        <select name="action" id="alAction" class="form-control">
                            <option value="">All Actions</option>
                            <?php foreach ($actions as $a): ?>
                            <option value="<?= e($a['action']) ?>" <?= $action === $a['action'] ? 'selected' : '' ?>>
                                <?= e(ucwords(str_replace('_', ' ', $a['action']))) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0">
                        <label class="form-label" for="alUser">User</label>
                        <select name="user_id" id="alUser" class="form-control">
                            <option value="">All Users</option>
                            <?php foreach ($users as $u): ?>
                            <option value="<?= (int)$u['id'] ?>" <?= $userId === (int)$u['id'] ? 'selected' : '' ?>>
                                <?= e($u['name']) ?> (<?= e($u['email']) ?>)
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0">
                        <label class="form-label" for="alDays">Time period</label>
                        <select name="days" id="alDays" class="form-control">
                            <option value="1" <?= $days === 1 ? 'selected' : '' ?>>Last 24 hours</option>
                            <option value="7" <?= $days === 7 ? 'selected' : '' ?>>Last 7 days</option>
                            <option value="30" <?= $days === 30 ? 'selected' : '' ?>>Last 30 days</option>
                            <option value="90" <?= $days === 90 ? 'selected' : '' ?>>Last 90 days</option>
                            <option value="0" <?= $days === 0 ? 'selected' : '' ?>>All time</option>
                        </select>
                    </div>
                    <div class="filter-actions"><button type="submit" class="btn btn-primary"><?= icon('filter', 15) ?>Apply</button><a href="audit-logs.php" class="btn btn-ghost">Reset</a></div>
                </form>
                </div>
            </div>
        </div>

        <div class="card">
            <div class="card-body flush">
                <div class="table-responsive">
                <table class="table">
                    <thead>
                        <tr>
                            <th>Time</th>
                            <th>User</th>
                            <th>Action</th>
                            <th class="hide-sm">Resource</th>
                            <th class="hide-md">IP address</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($logs)): ?>
                        <tr><td colspan="5"><div class="empty-state" style="padding:1.5rem 1rem"><span class="empty-icon"><?= icon('shield', 22) ?></span><h3>No events found</h3><p>Nothing matches these filters. Try a longer time period.</p></div></td></tr>
                        <?php else: ?>
                            <?php foreach ($logs as $log): ?>
                            <tr>
                                <td class="nowrap muted tabular" title="<?= e($log['logged_at']) ?>"><?= date('M j, Y H:i', strtotime($log['logged_at'])) ?></td>
                                <td>
                                    <?php if ($log['name']): ?>
                                    <strong><?= e($log['name']) ?></strong>
                                    <span class="cell-sub"><?= e($log['email']) ?></span>
                                    <?php else: ?>
                                    <span style="color: var(--text-muted);">Unknown</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php $_a = (string)$log['action']; $_bc = preg_match('/delet|deactiv|fail|remov/', $_a) ? 'danger' : (preg_match('/creat|upload|invit|activat|accept/', $_a) ? 'success' : (preg_match('/login|logout/', $_a) ? 'secondary' : 'primary')); ?>
                                    <span class="badge badge-<?= $_bc ?>"><?= e(ucfirst(str_replace('_', ' ', $_a))) ?></span>
                                </td>
                                <td class="hide-sm">
                                    <?php if ($log['resource_type']): ?>
                                    <?= e(ucfirst($log['resource_type'])) ?> #<?= (int)$log['resource_id'] ?>
                                    <?php else: ?>
                                    <span style="color: var(--text-muted);">—</span>
                                    <?php endif; ?>
                                </td>
                                <td class="hide-md"><code><?= e($log['ip_address']) ?></code></td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>

        <!-- Pagination -->
        <?php if ($totalPages > 1): ?>
        <div class="pagination">
            <span class="pagination-info">Showing <?= number_format($offset + 1) ?>–<?= number_format(min($offset + $perPage, $totalRecords)) ?> of <?= number_format($totalRecords) ?> · page <?= $currentPage ?> of <?= $totalPages ?></span>
            <div class="pagination-links">
            <?php if ($currentPage > 1): ?>
            <a href="?page=1&amp;<?= e($filterQs) ?>" class="btn btn-sm btn-outline">First</a>
            <a href="?page=<?= $currentPage - 1 ?>&amp;<?= e($filterQs) ?>" class="btn btn-sm btn-outline">Previous</a>
            <?php endif; ?>
            <?php if ($currentPage < $totalPages): ?>
            <a href="?page=<?= $currentPage + 1 ?>&amp;<?= e($filterQs) ?>" class="btn btn-sm btn-outline">Next</a>
            <a href="?page=<?= $totalPages ?>&amp;<?= e($filterQs) ?>" class="btn btn-sm btn-outline">Last</a>
            <?php endif; ?>
            </div>
        </div>
        <?php endif; ?>
    </div>
</div>

</body>
</html>
