<?php
// Reached as "/admin" (no trailing slash) via the .htaccess / router.php
// shortcut, every relative link on the admin pages ("pdfs.php",
// "../assets/...") would resolve against the site root and break. Redirect
// to the canonical "/admin/" first so the browser's base path is right.
$_reqPath = (string)parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH);
if ($_reqPath !== '' && substr($_reqPath, -1) !== '/' && substr($_reqPath, -4) !== '.php') {
    $_qs = (string)($_SERVER['QUERY_STRING'] ?? '');
    // ltrim: never emit a protocol-relative "//host/..." Location
    header('Location: /' . ltrim($_reqPath, '/') . '/' . ($_qs !== '' ? '?' . $_qs : ''), true, 301);
    exit;
}
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';
require_once ROOT . '/admin/partials/ui.php';

$config = bootstrap();
$auth->requireLogin($config['base_url'] . '/admin/login.php');

$user       = $auth->currentUser();
$pdfManager = new PDF($config);
$pdfStats   = $pdfManager->getStats();
$analytics  = Analytics::getDashboardStats();
$range      = in_array((int)get('range', 30), [7, 30, 90], true) ? (int)get('range', 30) : 30;
$series2    = Analytics::getViewsPerDay($range * 2);          // current + previous period
$viewsData  = array_slice($series2, -$range);
$prevData   = array_slice($series2, 0, $range);
$topDocs    = Analytics::getViewsPerDocument(5);
$siteName   = getSetting('site_name', $config['site_name']);
$isAdmin    = $user['role'] === 'admin';
$canManage  = in_array($user['role'], ['admin', 'editor'], true);

$_views     = array_map('intval', array_column($viewsData, 'views'));
$_uniqDaily = array_map('intval', array_column($viewsData, 'unique_visitors'));
$viewsNow   = array_sum($_views);
$viewsPrev  = array_sum(array_map('intval', array_column($prevData, 'views')));
$uniqNow    = (int)Database::fetchScalar('SELECT COUNT(DISTINCT session_id) FROM pdf_views WHERE session_id IS NOT NULL AND visit_time >= DATE_SUB(CURDATE(), INTERVAL ? DAY)', [$range - 1]);
$uniqPrev   = (int)Database::fetchScalar('SELECT COUNT(DISTINCT session_id) FROM pdf_views WHERE session_id IS NOT NULL AND visit_time >= DATE_SUB(CURDATE(), INTERVAL ? DAY) AND visit_time < DATE_SUB(CURDATE(), INTERVAL ? DAY)', [$range * 2 - 1, $range - 1]);
$yesterday  = (int)($_views[count($_views) - 2] ?? 0);
$todayViews = (int)$analytics['today_views'];
$avgPerDay  = $range ? $viewsNow / $range : 0;

/** "+12%" / "-5%" pill comparing two periods. */
function trendBadge(int $now, int $prev): string
{
    if ($prev === 0 && $now === 0) return '<span class="trend flat">0%</span>';
    if ($prev === 0) return '<span class="trend up">' . icon('trend-up', 11) . 'New</span>';
    $pct = (int)round(($now - $prev) / $prev * 100);
    $cls = $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat');
    return '<span class="trend ' . $cls . '">' . ($pct > 0 ? icon('trend-up', 11) . '+' : ($pct < 0 ? icon('trend-down', 11) . '&minus;' : '')) . abs($pct) . '%</span>';
}

/** Tiny inline SVG sparkline (area + line) for a numeric series. */
function sparkline(array $vals): string
{
    $n = count($vals);
    if ($n < 2) return '';
    $max = max(1, max($vals));
    $pts = [];
    foreach (array_values($vals) as $i => $v) {
        $pts[] = round($i / ($n - 1) * 100, 2) . ',' . round(30 - ($v / $max) * 26 - 2, 2);
    }
    $line = 'M' . implode(' L', $pts);
    return '<svg class="sparkline" viewBox="0 0 100 30" preserveAspectRatio="none" aria-hidden="true"><path class="area" d="' . $line . ' L100,30 L0,30 Z"/><path class="line" d="' . $line . '"/></svg>';
}

// Recent activity (admins: the audit trail)
$activity = [];
if ($isAdmin) {
    try {
        $activity = Database::fetchAll(
            'SELECT a.action, a.resource_type, a.resource_id, a.logged_at, u.name FROM audit_logs a
             LEFT JOIN users u ON u.id = a.user_id ORDER BY a.logged_at DESC LIMIT 7'
        );
    } catch (Throwable $_) {}
}
function activityStyle(string $action): array
{
    if (preg_match('/fail|denied|lock/', $action)) return ['danger', 'alert'];
    if (preg_match('/delet|deactiv|remov/', $action)) return ['danger', 'trash'];
    if (preg_match('/upload|creat|invit|accept|activat/', $action)) return ['success', 'plus'];
    if (preg_match('/login|logout/', $action)) return ['', 'user'];
    return ['primary', 'pencil'];
}
$_topMax = max(1, ...array_map(fn($d) => (int)$d['total_views'], $topDocs ?: [['total_views' => 1]]));
$_hour   = (int)date('G');
$_greet  = $_hour < 12 ? 'Good morning' : ($_hour < 18 ? 'Good afternoon' : 'Good evening');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Dashboard — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" defer></script>
    <script src="../<?= asset('assets/js/admin-thumbs.js') ?>" defer></script>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">
        <div class="hero">
            <div>
                <div class="hero-date"><?= e(date('l, F j')) ?></div>
                <h1><?= e($_greet . ', ' . strtok((string)$user['name'], ' ')) ?></h1>
                <p class="page-subtitle">Here is how your documents performed over the last <?= $range ?> days.</p>
            </div>
            <div class="segmented" role="group" aria-label="Date range">
                <?php foreach ([7 => '7 days', 30 => '30 days', 90 => '90 days'] as $r => $lbl): ?>
                <a href="?range=<?= $r ?>" class="<?= $range === $r ? 'active' : '' ?>"<?= $range === $r ? ' aria-current="true"' : '' ?>><?= $lbl ?></a>
                <?php endforeach; ?>
            </div>
        </div>

        <!-- KPI cards -->
        <div class="stats-grid">
            <div class="stat-card">
                <div class="stat-head"><span class="stat-label">Views</span><span class="stat-icon blue"><?= icon('eye', 16) ?></span></div>
                <div class="stat-value"><?= number_format($viewsNow) ?></div>
                <div class="stat-meta"><?= trendBadge($viewsNow, $viewsPrev) ?><span>vs previous <?= $range ?> days</span></div>
                <?= sparkline($_views) ?>
            </div>
            <div class="stat-card">
                <div class="stat-head"><span class="stat-label">Unique visitors</span><span class="stat-icon green"><?= icon('users', 16) ?></span></div>
                <div class="stat-value"><?= number_format($uniqNow) ?></div>
                <div class="stat-meta"><?= trendBadge($uniqNow, $uniqPrev) ?><span>vs previous <?= $range ?> days</span></div>
                <?= sparkline($_uniqDaily) ?>
            </div>
            <div class="stat-card">
                <div class="stat-head"><span class="stat-label">Views today</span><span class="stat-icon orange"><?= icon('activity', 16) ?></span></div>
                <div class="stat-value"><?= number_format($todayViews) ?></div>
                <div class="stat-meta"><?= trendBadge($todayViews, $yesterday) ?><span>vs yesterday · avg <?= number_format($avgPerDay, 1) ?>/day</span></div>
                <?= sparkline(array_slice($_views, -7)) ?>
            </div>
            <div class="stat-card">
                <div class="stat-head"><span class="stat-label">Documents</span><span class="stat-icon purple"><?= icon('document', 16) ?></span></div>
                <div class="stat-value"><?= number_format($pdfStats['total']) ?></div>
                <div class="stat-meta"><?= number_format($pdfStats['active']) ?> active · <?= number_format($pdfStats['public']) ?> public · <?= number_format($pdfStats['private']) ?> private</div>
            </div>
        </div>

        <?php if ($canManage): ?>
        <div class="quick-actions">
            <a href="pdfs.php?action=upload" class="quick-action"><span class="qa-icon"><?= icon('upload', 18) ?></span><span><strong>Upload a PDF</strong><span class="qa-sub">Drag &amp; drop, up to <?= $pdfManager->humanFileSize($pdfManager->maxUploadSize()) ?></span></span></a>
            <a href="categories.php?new=1" class="quick-action"><span class="qa-icon"><?= icon('folder', 18) ?></span><span><strong>New category</strong><span class="qa-sub">Organize the public catalog</span></span></a>
            <?php if ($isAdmin): ?>
            <a href="team.php?invite=1" class="quick-action"><span class="qa-icon"><?= icon('users', 18) ?></span><span><strong>Invite a teammate</strong><span class="qa-sub">Admins, editors or viewers</span></span></a>
            <?php else: ?>
            <a href="reports.php" class="quick-action"><span class="qa-icon"><?= icon('report', 18) ?></span><span><strong>Reports</strong><span class="qa-sub">Filter and export visits</span></span></a>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="grid-3-2">
            <div class="card">
                <div class="card-header">
                    <div><h2 class="card-title">Views over time</h2><p class="card-description"><?= number_format($viewsNow) ?> views · <?= number_format($uniqNow) ?> unique visitors in the last <?= $range ?> days</p></div>
                    <a href="analytics.php?days=<?= $range ?>" class="btn btn-sm btn-ghost">Details<?= icon('chevron-right', 14) ?></a>
                </div>
                <div class="card-body">
                    <div class="chart-box is-loading"><canvas id="viewsChart" aria-label="Views per day" role="img"></canvas></div>
                </div>
            </div>

            <div class="card">
                <div class="card-header">
                    <div><h2 class="card-title">Top documents</h2><p class="card-description">All-time views</p></div>
                    <a href="analytics.php" class="btn btn-sm btn-ghost">View all<?= icon('chevron-right', 14) ?></a>
                </div>
                <?php if (empty($topDocs)): ?>
                <div class="empty-state">
                    <span class="empty-icon"><?= icon('chart', 22) ?></span>
                    <h3>No views yet</h3>
                    <p>Views appear here once people open your documents.</p>
                </div>
                <?php else: ?>
                <ol class="top-list">
                    <?php foreach ($topDocs as $i => $doc): ?>
                    <li>
                        <span class="rank"><?= $i + 1 ?></span>
                        <span class="mini-cover" data-thumb-src="../api/serve-pdf.php?id=<?= (int)$doc['id'] ?>" data-thumb-key="<?= (int)$doc['id'] ?>-mini"><?= icon('document', 16) ?></span>
                        <span class="tl-body">
                            <a href="analytics.php?pdf_id=<?= (int)$doc['id'] ?>" class="tl-title" title="<?= e($doc['title']) ?>"><?= e($doc['title']) ?></a>
                            <span class="tl-bar"><span style="width:<?= max(2, round($doc['total_views'] / $_topMax * 100)) ?>%"></span></span>
                        </span>
                        <span class="tl-num"><?= number_format($doc['total_views']) ?><small><?= number_format($doc['unique_visitors']) ?> unique</small></span>
                    </li>
                    <?php endforeach; ?>
                </ol>
                <?php endif; ?>
            </div>
        </div>

        <div class="<?= $isAdmin ? 'grid-3-2' : '' ?>">
            <!-- Recent PDFs -->
            <div class="card">
                <div class="card-header">
                    <div><h2 class="card-title">Recent documents</h2><p class="card-description">The latest active uploads</p></div>
                    <?php if ($canManage): ?><a href="pdfs.php" class="btn btn-sm btn-outline">All documents</a><?php endif; ?>
                </div>
                <?php $recentDocs = array_slice($pdfManager->getAll(['status' => 'active']), 0, 5); ?>
                <?php if (empty($recentDocs)): ?>
                <div class="empty-state">
                    <span class="empty-icon"><?= icon('document', 22) ?></span>
                    <h3>No documents yet</h3>
                    <p>Upload a PDF to start sharing it with the viewer.</p>
                    <?php if ($canManage): ?><a href="pdfs.php?action=upload" class="btn btn-primary"><?= icon('upload', 16) ?>Upload PDF</a><?php endif; ?>
                </div>
                <?php else: ?>
                <div class="card-body flush">
                    <div class="table-responsive">
                    <table class="table">
                        <thead><tr><th>Document</th><th>Visibility</th><th class="num">Views</th><th class="hide-sm">Created</th><th class="col-actions"><span class="sr-only">Actions</span></th></tr></thead>
                        <tbody>
                        <?php foreach ($recentDocs as $doc): ?>
                        <tr>
                            <td>
                                <div class="cell-doc">
                                    <span class="cell-doc-icon"><?= icon('document', 16) ?></span>
                                    <span class="cell-doc-text">
                                        <a href="../pdf/<?= e(rawurlencode($doc['slug'])) ?>" target="_blank" rel="noopener" class="cell-doc-title"><?= e($doc['title']) ?></a>
                                        <span class="cell-doc-sub">/pdf/<?= e($doc['slug']) ?></span>
                                    </span>
                                </div>
                            </td>
                            <td><span class="badge badge-dot badge-<?= $doc['visibility'] === 'public' ? 'success' : 'warning' ?>"><?= e($doc['visibility']) ?></span></td>
                            <td class="num"><?= number_format($doc['total_views']) ?></td>
                            <td class="nowrap muted hide-sm"><?= formatDate($doc['created_at']) ?></td>
                            <td class="col-actions">
                                <div class="btn-group">
                                    <?php if ($canManage): ?><a href="pdfs.php?action=edit&amp;id=<?= (int)$doc['id'] ?>" class="btn btn-icon" title="Edit" aria-label="Edit"><?= icon('pencil', 16) ?></a><?php endif; ?>
                                    <a href="analytics.php?pdf_id=<?= (int)$doc['id'] ?>" class="btn btn-icon" title="Analytics" aria-label="Analytics"><?= icon('chart', 16) ?></a>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    </div>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($isAdmin): ?>
            <div class="card">
                <div class="card-header">
                    <div><h2 class="card-title">Recent activity</h2><p class="card-description">From the audit log</p></div>
                    <a href="audit-logs.php" class="btn btn-sm btn-ghost">All<?= icon('chevron-right', 14) ?></a>
                </div>
                <?php if (empty($activity)): ?>
                <div class="empty-state"><span class="empty-icon"><?= icon('clock', 22) ?></span><h3>No activity yet</h3><p>Uploads, edits and sign-ins will show up here.</p></div>
                <?php else: ?>
                <ul class="timeline">
                    <?php foreach ($activity as $a): [$cls, $ico] = activityStyle((string)$a['action']); ?>
                    <li>
                        <span class="tl-dot <?= $cls ?>"><?= icon($ico, 13) ?></span>
                        <span class="tl-text">
                            <strong><?= e($a['name'] ?? 'Someone') ?></strong>
                            <?= e(strtolower(str_replace('_', ' ', (string)$a['action']))) ?><?php if ($a['resource_type']): ?> · <?= e($a['resource_type']) ?> #<?= (int)$a['resource_id'] ?><?php endif; ?>
                            <span class="tl-time" title="<?= e($a['logged_at']) ?>"><?= e(timeAgo($a['logged_at'])) ?></span>
                        </span>
                    </li>
                    <?php endforeach; ?>
                </ul>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    // Chart.js comes from a CDN: if it failed to load (offline, blocked), skip
    // the charts instead of throwing and breaking the rest of the page.
    var box = document.querySelector('.chart-box');
    if (typeof Chart === 'undefined') {
        console.warn('Chart.js not available — charts disabled');
        if (box) { box.classList.remove('is-loading'); box.innerHTML = '<div class="empty-inline">Chart unavailable offline.</div>'; }
        return;
    }
    const viewsData = <?= json_encode($viewsData) ?>;
    const ctx = document.getElementById('viewsChart');
    if (!ctx) return;
    const g = ctx.getContext('2d').createLinearGradient(0, 0, 0, 260);
    g.addColorStop(0, 'rgba(99,102,241,.28)');
    g.addColorStop(1, 'rgba(99,102,241,0)');

    new Chart(ctx, {
        type: 'line',
        data: {
            labels: viewsData.map(d => new Date(d.day + 'T00:00:00').toLocaleDateString(undefined, { month: 'short', day: 'numeric' })),
            datasets: [
                { label: 'Views', data: viewsData.map(d => d.views), borderColor: '#6366f1', backgroundColor: g, borderWidth: 2, tension: .35, fill: true, pointRadius: 0, pointHoverRadius: 4 },
                { label: 'Unique', data: viewsData.map(d => d.unique_visitors), borderColor: '#94a3b8', borderDash: [4, 4], borderWidth: 1.5, tension: .35, fill: false, pointRadius: 0, pointHoverRadius: 4 },
            ],
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { position: 'top', align: 'end', labels: { boxWidth: 8, boxHeight: 8, usePointStyle: true, font: { size: 12 } } } },
            scales: {
                x: { ticks: { maxTicksLimit: 8, font: { size: 11 } }, grid: { display: false }, border: { display: false } },
                y: { beginAtZero: true, ticks: { precision: 0, font: { size: 11 } }, border: { display: false } },
            },
        },
    });
    if (box) box.classList.remove('is-loading');
});
</script>
</body>
</html>
