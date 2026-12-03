<?php
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';
require_once ROOT . '/admin/partials/ui.php';

$config = bootstrap();
$auth->requireRole('viewer');

$pdfManager = new PDF($config);
$siteName   = getSetting('site_name', $config['site_name']);

/** A Y-m-d date from the query string, or $default (arrays / junk / "" ignored). */
function reportDate(string $key, string $default): string
{
    $v = get($key, '');
    if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
        $d = DateTime::createFromFormat('!Y-m-d', $v);
        if ($d && $d->format('Y-m-d') === $v) return $v;
    }
    return $default;
}

// Array / junk query values used to raise TypeErrors (trim(array)) or
// warnings; dates are validated so the SQL never sees garbage.
$_ip = get('visitor_ip', '');
$filters = [
    'pdf_id'     => is_scalar(get('pdf_id')) && (int)get('pdf_id') > 0 ? (int)get('pdf_id') : null,
    'date_from'  => reportDate('date_from', date('Y-m-d', strtotime('-30 days'))),
    'date_to'    => reportDate('date_to', date('Y-m-d')),
    'visitor_ip' => is_string($_ip) ? mb_substr(trim($_ip), 0, 64) : '',
];

// ── CSV exports ──
if (get('export') === 'csv') {
    exportCsv(Analytics::getReportData($filters), 'pdf-report-' . date('Ymd') . '.csv');
}
if (get('export') === 'summary_csv') {
    exportCsv(Analytics::getReportSummary($filters), 'pdf-summary-' . date('Ymd') . '.csv');
}

$reportData  = Analytics::getReportData($filters);
$summaryData = Analytics::getReportSummary($filters);
$userStats   = Analytics::getUserStats();
$allDocs     = $pdfManager->getAll(['status' => 'active']);

// Total views / unique in selected range (for PDF report header)
$rangeViews   = array_sum(array_column($summaryData, 'views'));
$rangeUnique  = array_sum(array_column($summaryData, 'unique_visitors'));

// ── Print / PDF mode ──
$printMode = get('print') === '1';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Reports — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
    <script src="https://cdn.jsdelivr.net/npm/chart.js@4.4.1/dist/chart.umd.min.js" defer></script>
    <style>
        /* ── User stat cards ── */
        .user-stats { display:grid; grid-template-columns:repeat(auto-fit,minmax(160px,1fr)); gap:1rem; }
        .us-card    { background:var(--bg-secondary); border:1px solid var(--border); border-radius:var(--radius); padding:.875rem 1rem; }
        .us-label   { font-size:.8125rem; font-weight:500; color:var(--text-muted); }
        .us-value   { font-size:1.5rem; font-weight:650; color:var(--text); line-height:1.15; margin:.25rem 0; letter-spacing:-.02em; font-variant-numeric:tabular-nums; }
        .us-sub     { font-size:.75rem; color:var(--text-muted); }
        .role-pill  { display:inline-block; padding:2px 10px; border-radius:9999px; font-size:.75rem; font-weight:600; }
        .pill-admin  { background:var(--primary-light); color:var(--primary-dark); }
        .pill-editor { background:#e0f2fe; color:#0369a1; }
        .pill-viewer { background:var(--bg-subtle); color:#475569; }

        /* ── Print styles ── */
        @media print {
            body { background:#fff !important; font-size:11pt; }
            .admin-sidebar, .admin-topbar, .no-print,
            .page-header .btn, form.filters-form { display:none !important; }
            .admin-main  { margin:0 !important; padding:0 !important; }
            .admin-content { padding:0 !important; }
            .card { border:1px solid #ccc !important; box-shadow:none !important; break-inside:avoid; }
            .print-header { display:block !important; }
            table { font-size:9pt; }
            th, td { padding:4px 6px !important; }
            a { color:inherit; text-decoration:none; }
        }
        .print-header { display:none; }

        /* ── Role bar ── */
        .role-bar-row { display:flex; align-items:center; gap:.5rem; margin:.3rem 0; }
        .rb-label { width:60px; font-size:.8125rem; color:var(--text-secondary); text-transform:capitalize; }
        .rb-wrap  { flex:1; height:6px; background:var(--bg-subtle); border-radius:3px; overflow:hidden; }
        .rb-fill  { height:100%; border-radius:3px; }
        .rb-count { width:30px; font-size:.8125rem; font-weight:600; color:var(--text); text-align:right; font-variant-numeric:tabular-nums; }
    </style>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">

        <!-- Print header (hidden on screen, visible when printing) -->
        <div class="print-header" style="margin-bottom:1.5rem;padding-bottom:1rem;border-bottom:2px solid #2d3748">
            <h2 style="margin:0"><?= e($siteName) ?> — Analytics Report</h2>
            <p style="margin:.25rem 0 0;color:#718096;font-size:.85rem">
                Period: <?= e($filters['date_from']) ?> → <?= e($filters['date_to']) ?> &nbsp;·&nbsp;
                Generated: <?= date('Y-m-d H:i') ?>
            </p>
        </div>

        <!-- Page header -->
        <div class="page-header no-print">
            <div class="page-header-text"><h1>Reports</h1><p class="page-subtitle"><?= e(date('M j, Y', strtotime($filters['date_from']))) ?> – <?= e(date('M j, Y', strtotime($filters['date_to']))) ?> · filter, print and export visit data</p></div>
            <div class="page-actions">
                <a href="?<?= e(http_build_query(array_merge($_GET,['export'=>'summary_csv']))) ?>" class="btn btn-outline"><?= icon('download', 16) ?>Export CSV</a>
                <button type="button" onclick="window.open('reports.php?<?= e(http_build_query(array_merge($_GET,['print'=>'1']))) ?>','_blank')" class="btn btn-outline">
                    <?= icon('report', 16) ?>Print / Save PDF
                </button>
            </div>
        </div>

        <!-- ── Filters ── -->
        <div class="card no-print" style="margin-bottom:1.5rem">
            <div class="card-body">
                <?php $_today = date('Y-m-d'); $_rangeDays = (int)round((strtotime($filters['date_to']) - strtotime($filters['date_from'])) / 86400); ?>
                <div style="display:flex;gap:.5rem;align-items:center;flex-wrap:wrap;margin-bottom:.875rem">
                    <div class="segmented" role="group" aria-label="Quick date range">
                        <?php foreach ([7, 30, 90] as $_qd): $_on = $filters['date_to'] === $_today && $_rangeDays === $_qd; ?>
                        <a href="?<?= e(http_build_query(array_filter(['pdf_id' => $filters['pdf_id'], 'visitor_ip' => $filters['visitor_ip'], 'date_from' => date('Y-m-d', strtotime('-' . $_qd . ' days')), 'date_to' => $_today]))) ?>" class="<?= $_on ? 'active' : '' ?>"<?= $_on ? ' aria-current="true"' : '' ?>>Last <?= $_qd ?> days</a>
                        <?php endforeach; ?>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline filter-toggle" aria-controls="rpFilters" aria-expanded="false"><?= icon('filter', 15) ?>Filters</button>
                </div>
                <div class="filter-sheet" id="rpFilters">
                <form method="GET" class="filters-form filter-grid filter-sheet-body" data-validate>
                    <div class="filter-sheet-head"><span>Filters</span><button type="button" class="btn btn-icon" data-filter-close aria-label="Close filters"><?= icon('x', 18) ?></button></div>
                    <div class="form-group" style="margin:0">
                        <label class="form-label" for="rpDoc">Document</label>
                        <select name="pdf_id" id="rpDoc" class="form-control">
                            <option value="">All Documents</option>
                            <?php foreach ($allDocs as $d): ?>
                            <option value="<?= (int)$d['id'] ?>" <?= $filters['pdf_id'] === (int)$d['id'] ? 'selected' : '' ?>><?= e(mb_substr($d['title'],0,40)) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="form-group" style="margin:0">
                        <label class="form-label" for="rpFrom">From</label>
                        <input type="date" name="date_from" id="rpFrom" class="form-control" required max="<?= date('Y-m-d') ?>" value="<?= e($filters['date_from']) ?>"
                               onchange="document.getElementById('rpTo').min = this.value">
                    </div>
                    <div class="form-group" style="margin:0">
                        <label class="form-label" for="rpTo">To</label>
                        <input type="date" name="date_to" id="rpTo" class="form-control" required min="<?= e($filters['date_from']) ?>" value="<?= e($filters['date_to']) ?>"
                               data-msg-min="The end date must be on or after the start date.">
                    </div>
                    <div class="form-group" style="margin:0">
                        <label class="form-label" for="rpIp">Visitor IP</label>
                        <input type="text" name="visitor_ip" id="rpIp" class="form-control mono" placeholder="e.g. 1.2.3.4" maxlength="64"
                               pattern="[0-9A-Fa-f:.]*" data-msg-pattern="Use an IPv4 / IPv6 address or part of one (digits, dots, colons)." value="<?= e($filters['visitor_ip']) ?>">
                    </div>
                    <div class="filter-actions">
                        <button type="submit" class="btn btn-primary"><?= icon('filter', 15) ?>Apply</button>
                        <a href="reports.php" class="btn btn-ghost">Reset</a>
                    </div>
                </form>
                </div>
            </div>
        </div>

        <!-- ── User Statistics ── -->
        <div class="card" style="margin-bottom:1.5rem">
            <div class="card-header">
                <h3 class="card-title">User Statistics</h3>
            </div>
            <div class="card-body">
                <div class="user-stats" style="margin-bottom:1.25rem">
                    <div class="us-card">
                        <div class="us-label">Total Users</div>
                        <div class="us-value"><?= $userStats['total'] ?></div>
                        <div class="us-sub">All registered accounts</div>
                    </div>
                    <div class="us-card">
                        <div class="us-label">Active</div>
                        <div class="us-value" style="color:#276749"><?= $userStats['active'] ?></div>
                        <div class="us-sub">Can log in</div>
                    </div>
                    <div class="us-card">
                        <div class="us-label">Inactive</div>
                        <div class="us-value" style="color:#9b2c2c"><?= $userStats['inactive'] ?></div>
                        <div class="us-sub">Suspended / pending</div>
                    </div>
                    <?php
                    $roleMap = [];
                    foreach ($userStats['by_role'] as $r) $roleMap[$r['role']] = (int)$r['count'];
                    foreach (['admin','editor','viewer'] as $role):
                        $cnt = $roleMap[$role] ?? 0;
                    ?>
                    <div class="us-card">
                        <div class="us-label"><?= ucfirst($role) ?>s</div>
                        <div class="us-value"><?= $cnt ?></div>
                        <div class="us-sub"><span class="role-pill pill-<?= $role ?>"><?= $role ?></span></div>
                    </div>
                    <?php endforeach; ?>
                </div>

                <!-- Role bars + donut side by side -->
                <div style="display:flex;gap:2rem;flex-wrap:wrap;align-items:center">
                    <div style="flex:1;min-width:180px">
                        <?php
                        $roleColors = ['admin'=>'#4f46e5','editor'=>'#0ea5e9','viewer'=>'#94a3b8'];
                        $roleTotal  = max(1, array_sum(array_values($roleMap)));
                        foreach (['admin','editor','viewer'] as $role):
                            $cnt = $roleMap[$role] ?? 0;
                            $pct = round($cnt / $roleTotal * 100);
                            $col = $roleColors[$role];
                        ?>
                        <div class="role-bar-row">
                            <div class="rb-label"><?= ucfirst($role) ?></div>
                            <div class="rb-wrap"><div class="rb-fill" style="width:<?= $pct ?>%;background:<?= $col ?>"></div></div>
                            <div class="rb-count"><?= $cnt ?></div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                    <div style="width:140px;height:140px;flex-shrink:0" class="no-print">
                        <canvas id="usersDonut"></canvas>
                    </div>
                </div>
            </div>
        </div>

        <!-- ── Summary Report ── -->
        <div class="card">
            <div class="card-header">
                <h3 class="card-title">Document Summary</h3>
                <div style="display:flex;gap:.5rem" class="no-print">
                    <a href="?<?= http_build_query(array_merge($_GET,['export'=>'summary_csv'])) ?>" class="btn btn-sm btn-outline">Export CSV</a>
                </div>
            </div>
            <!-- Period totals -->
            <div class="card-strip">
                <div><strong><?= number_format($rangeViews) ?></strong> total views</div>
                <div><strong><?= number_format($rangeUnique) ?></strong> unique visitors</div>
                <div><strong><?= count($summaryData) ?></strong> documents</div>
            </div>
            <div class="card-body" style="padding:0">
                <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Document</th><th class="hide-sm">Slug</th><th class="num">Views</th><th class="num">Unique</th><th class="hide-sm">Last visit</th></tr></thead>
                    <tbody>
                    <?php foreach ($summaryData as $row): ?>
                    <tr>
                        <td><strong><?= e($row['document']) ?></strong></td>
                        <td class="hide-sm"><code><?= e($row['slug']) ?></code></td>
                        <td class="num"><?= number_format($row['views']) ?></td>
                        <td class="num"><?= number_format($row['unique_visitors']) ?></td>
                        <td class="nowrap muted hide-sm"><?= $row['last_visit'] ? formatDate($row['last_visit']) : '—' ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($summaryData)): ?><tr><td colspan="5" class="text-center text-muted">No data</td></tr><?php endif; ?>
                    </tbody>
                </table>
                </div>
            </div>
        </div>

        <!-- ── Detailed Visit Log ── -->
        <div class="card" style="margin-top:1.5rem">
            <div class="card-header">
                <h3 class="card-title">Detailed Visit Log</h3>
                <a href="?<?= http_build_query(array_merge($_GET,['export'=>'csv'])) ?>" class="btn btn-sm btn-outline no-print">Export CSV</a>
            </div>
            <div class="card-body" style="padding:0">
                <div class="table-responsive table-scroll">
                <table class="table">
                    <thead><tr><th>Time</th><th>Document</th><th>Visitor IP</th><th class="hide-sm">Referrer</th><th class="hide-md">User agent</th></tr></thead>
                    <tbody>
                    <?php foreach (array_slice($reportData, 0, 200) as $row): ?>
                    <tr>
                        <td class="nowrap muted tabular"><?= e($row['visit_time']) ?></td>
                        <td><?= e($row['document']) ?></td>
                        <td><code><?= e($row['visitor_ip']) ?></code></td>
                        <td class="hide-sm muted" style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap" title="<?= e($row['referrer'] ?? '') ?>"><?= e(mb_substr($row['referrer'] ?? '—', 0, 60)) ?></td>
                        <td class="hide-md muted" title="<?= e($row['user_agent']) ?>" style="max-width:220px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap"><?= e(mb_substr($row['user_agent'] ?? '', 0, 60)) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($reportData)): ?><tr><td colspan="5" class="text-center text-muted">No records</td></tr><?php endif; ?>
                    </tbody>
                </table>
                </div>
                <?php if (count($reportData) > 200): ?>
                <p class="text-muted" style="padding:.75rem 1rem;font-size:.85rem">
                    Showing 200 of <?= number_format(count($reportData)) ?> records. Export CSV for full data.
                </p>
                <?php endif; ?>
            </div>
        </div>

    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    /* ── Users donut ── */
    const uCtx = document.getElementById('usersDonut');
    const rolesData = <?= json_encode(array_values($userStats['by_role'])) ?>;
    // Chart.js comes from a CDN: if it failed to load, skip charts instead of throwing
    if (uCtx && rolesData.length && typeof Chart !== 'undefined') {
        const cols = { admin:'#4f46e5', editor:'#0ea5e9', viewer:'#94a3b8' };
        new Chart(uCtx, {
            type: 'doughnut',
            data: {
                labels: rolesData.map(r => r.role.charAt(0).toUpperCase() + r.role.slice(1)),
                datasets: [{
                    data: rolesData.map(r => r.count),
                    backgroundColor: rolesData.map(r => cols[r.role] || '#718096'),
                    borderWidth: 2, borderColor: '#fff', hoverOffset: 5,
                }],
            },
            options: {
                responsive: true, maintainAspectRatio: false, cutout: '65%',
                plugins: { legend: { display: false } },
            },
        });
    }

    /* ── Auto-print when ?print=1 ── */
    <?php if ($printMode): ?>
    window.addEventListener('load', () => setTimeout(() => window.print(), 600));
    <?php endif; ?>
});
</script>
</body>
</html>
