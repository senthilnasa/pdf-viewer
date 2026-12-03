<?php
require_once __DIR__ . '/ui.php';

// NB: must not be called $currentPage — pages such as audit-logs.php use that
// for their pagination and this include used to overwrite it with a string.
$_sbPage = basename($_SERVER['PHP_SELF'], '.php');
$navMap = [
    'index'         => 'dashboard',
    'pdfs'          => 'pdfs',
    'categories'    => 'categories',
    'analytics'     => 'analytics',
    'reports'       => 'reports',
    'team'          => 'team',
    'viewer-style'  => 'branding',
    'audit-logs'    => 'audit',
    'settings'      => 'settings',
];
// Pages outside the main nav (profile, notifications) highlight nothing here
$currentKey = $navMap[$_sbPage] ?? '';

$_sidebarUser = $auth->currentUser();
$_role        = $_sidebarUser['role'] ?? '';
$_isAdmin     = $_role === 'admin';
$_isEditor    = in_array($_role, ['admin', 'editor'], true);
$_siteNameSb  = (string)getSetting('site_name', 'PDF Viewer');

// [section label => [key => [label, href, icon]]] — only links the current role can open
$_navSections = [
    'Content' => array_filter([
        'dashboard'  => ['Dashboard',  '../admin/index.php',      'home'],
        'pdfs'       => $_isEditor ? ['Documents',  '../admin/pdfs.php',       'document'] : null,
        'categories' => $_isEditor ? ['Categories', '../admin/categories.php', 'folder'] : null,
    ]),
    'Insights' => [
        'analytics' => ['Analytics', '../admin/analytics.php', 'chart'],
        'reports'   => ['Reports',   '../admin/reports.php',   'report'],
    ],
    'Admin' => $_isAdmin ? [
        'team'     => ['Team',         '../admin/team.php',         'users'],
        'settings' => ['Settings',     '../admin/settings.php',     'settings'],
        'branding' => ['Viewer style', '../admin/viewer-style.php', 'palette'],
        'audit'    => ['Audit log',    '../admin/audit-logs.php',   'shield'],
    ] : [],
];

// Command palette data (rendered once, read by admin-shell.js)
$_cmdDocs = [];
try {
    foreach (Database::fetchAll('SELECT id, title, slug FROM pdf_documents ORDER BY updated_at DESC LIMIT 300') as $_d) {
        $_cmdDocs[] = [
            't' => $_d['title'],
            's' => '/pdf/' . $_d['slug'],
            'u' => $_isEditor ? '../admin/pdfs.php?action=edit&id=' . (int)$_d['id'] : '../admin/analytics.php?pdf_id=' . (int)$_d['id'],
        ];
    }
} catch (Throwable $_) {}
$_cmdActions = [];
if ($_isEditor) {
    $_cmdActions[] = ['t' => 'Upload a PDF', 'u' => '../admin/pdfs.php?action=upload', 'i' => 'upload'];
    $_cmdActions[] = ['t' => 'New category', 'u' => '../admin/categories.php?new=1', 'i' => 'folder'];
}
if ($_isAdmin) $_cmdActions[] = ['t' => 'Invite a team member', 'u' => '../admin/team.php?invite=1', 'i' => 'users'];
$_cmdActions[] = ['t' => 'Toggle dark mode', 'u' => '#theme', 'i' => 'palette'];
$_cmdActions[] = ['t' => 'My profile', 'u' => '../admin/profile.php', 'i' => 'user'];
$_cmdActions[] = ['t' => 'Open the public site', 'u' => '../', 'i' => 'external'];
$_cmdActions[] = ['t' => 'Log out', 'u' => '../api/auth.php?action=logout', 'i' => 'logout'];
?>
<aside class="admin-sidebar" id="sidebar" aria-label="Main navigation">
    <div class="sidebar-logo">
        <a href="../admin/" class="sidebar-workspace" title="<?= e($_siteNameSb) ?>">
            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" width="28" height="28" aria-hidden="true"><path d="M14 3H7a2 2 0 0 0-2 2v14a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V8l-5-5zM14 3v5h5"/></svg>
            <span class="ws-text"><span class="ws-name"><?= e($_siteNameSb) ?></span><span class="ws-sub">Admin workspace</span></span>
        </a>
        <button type="button" class="sidebar-collapse hide-sm" id="sidebarCollapse" aria-label="Collapse sidebar" title="Collapse sidebar"><?= icon('arrow-left', 16) ?></button>
        <button type="button" class="sidebar-close" id="sidebarClose" aria-label="Close menu"><?= icon('x', 16) ?></button>
    </div>
    <nav class="sidebar-nav">
        <?php foreach ($_navSections as $_secLabel => $_items): if (!$_items) continue; ?>
            <div class="nav-section-label"><?= e($_secLabel) ?></div>
            <?php foreach ($_items as $key => [$label, $href, $ico]): ?>
            <a href="<?= e($href) ?>" class="nav-item <?= $currentKey === $key ? 'active' : '' ?>" title="<?= e($label) ?>"<?= $currentKey === $key ? ' aria-current="page"' : '' ?>>
                <?= icon($ico, 18) ?>
                <span><?= e($label) ?></span>
            </a>
            <?php endforeach; ?>
        <?php endforeach; ?>
    </nav>
    <div class="sidebar-footer">
        <a href="../" target="_blank" rel="noopener" class="nav-item" title="View site">
            <?= icon('external', 18) ?><span>View site</span>
        </a>
        <div class="sidebar-footer-row">
            <a href="../admin/profile.php" class="sidebar-user <?= $_sbPage === 'profile' ? 'active' : '' ?>" title="My profile">
                <span class="user-avatar"><?= e(strtoupper(mb_substr($_sidebarUser['name'] ?? 'U', 0, 1))) ?></span>
                <span class="sidebar-user-text"><strong><?= e($_sidebarUser['name'] ?? '') ?></strong><span><?= e($_sidebarUser['email'] ?? '') ?></span></span>
            </a>
            <a href="../api/auth.php?action=logout" class="sidebar-icon-btn" title="Log out" aria-label="Log out"><?= icon('logout', 16) ?></a>
        </div>
    </div>
</aside>
<div class="sidebar-backdrop" id="sidebarBackdrop" aria-hidden="true"></div>

<!-- Mobile bottom tab bar -->
<nav class="mobile-tabbar" aria-label="Quick navigation">
    <a href="../admin/index.php" class="<?= $currentKey === 'dashboard' ? 'active' : '' ?>"><?= icon('home', 22) ?>Home</a>
    <?php if ($_isEditor): ?>
    <a href="../admin/pdfs.php" class="<?= $currentKey === 'pdfs' ? 'active' : '' ?>"><?= icon('document', 22) ?>Documents</a>
    <a href="../admin/pdfs.php?action=upload" class="tab-cta" aria-label="Upload PDF"><span class="cta-circle"><?= icon('plus', 22) ?></span>Upload</a>
    <?php else: ?>
    <a href="../admin/reports.php" class="<?= $currentKey === 'reports' ? 'active' : '' ?>"><?= icon('report', 22) ?>Reports</a>
    <a href="../admin/notifications.php" class="<?= $_sbPage === 'notifications' ? 'active' : '' ?>"><?= icon('bell', 22) ?>Alerts</a>
    <?php endif; ?>
    <a href="../admin/analytics.php" class="<?= $currentKey === 'analytics' ? 'active' : '' ?>"><?= icon('chart', 22) ?>Analytics</a>
    <button type="button" id="tabbarMore" aria-controls="sidebar"><?= icon('menu', 22) ?>More</button>
</nav>

<script type="application/json" id="cmdk-data"><?= json_encode(['docs' => $_cmdDocs, 'actions' => $_cmdActions], JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE) ?></script>
<script src="../<?= asset('assets/js/admin-shell.js') ?>" defer></script>
