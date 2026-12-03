<?php
/**
 * Main entry point / router
 * PDF Viewer Platform
 */

define('ROOT', __DIR__);

require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/EmailProvider.php';
require ROOT . '/includes/EmailTemplate.php';
require ROOT . '/includes/AuditLog.php';
require ROOT . '/includes/Notification.php';
require ROOT . '/includes/helpers.php';

$config = bootstrap();
$route  = get('route', '');

// ------------------------------------------------------------------
// Sitemap
// ------------------------------------------------------------------
if ($route === 'sitemap') {
    if (!getSetting('sitemap_enabled', true)) {
        http_response_code(404);
        exit('Sitemap disabled.');
    }

    $docs = Database::fetchAll(
        "SELECT slug, updated_at FROM pdf_documents WHERE status = 'active' AND visibility = 'public' AND show_in_catalog = 1 ORDER BY updated_at DESC"
    );

    header('Content-Type: application/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
    echo '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    echo '  <url><loc>' . e($config['base_url']) . '/</loc><changefreq>weekly</changefreq></url>' . "\n";

    foreach ($docs as $doc) {
        $loc = e($config['base_url']) . '/pdf/' . e($doc['slug']);
        $lastmod = date('Y-m-d', strtotime($doc['updated_at']));
        echo "  <url><loc>{$loc}</loc><lastmod>{$lastmod}</lastmod><changefreq>monthly</changefreq></url>\n";
    }
    echo '</urlset>';
    exit;
}

// ------------------------------------------------------------------
// Home page — public document catalog
// ------------------------------------------------------------------
$pdfManager  = new PDF($config);
$categoryMgr = new Category();

$baseUrl  = rtrim((string)($config['base_url'] ?? ''), '/');
// Path-only form of base_url, for same-origin fetches (the PDF thumbnails),
// so they keep working when the site is reached via another host/scheme.
$basePath = rtrim((string)(parse_url($baseUrl, PHP_URL_PATH) ?? ''), '/');

$categoryFilter = max(0, (int)get('category', 0));
$activeCategory = $categoryFilter ? $categoryMgr->getById($categoryFilter) : false;
if ($categoryFilter && !$activeCategory) {
    // Unknown/removed category id — fall back to the full catalog.
    $categoryFilter = 0;
}

$catalogFilters = ['status' => 'active', 'visibility' => 'public', 'show_in_catalog' => 1];
if ($categoryFilter) {
    $catalogFilters['category_id'] = $categoryFilter;
}

$docs             = $pdfManager->getAll($catalogFilters);
$parentCategories = $categoryMgr->getParents();
// A sub-category filter highlights its parent pill.
$activePillId = $activeCategory ? (int)($activeCategory['parent_id'] ?: $activeCategory['id']) : 0;

$siteName = (string)getSetting('site_name', $config['site_name'] ?? 'PDF Viewer');
$tagline  = trim((string)getSetting('tagline', ''));
// GA ID is managed in Settings (DB); config/app.php is only the fallback.
$gaId = getSetting('ga_measurement_id', '') ?: ($config['ga_measurement_id'] ?? '');

$flipbookEnabled = (bool)getSetting('enable_flipbook', $config['enable_flipbook'] ?? false);

// Branding: logo comes from the global viewer header prefs, colour from Branding.
$globalPrefs = getSetting('viewer_global_prefs', []);
$logoUrl     = is_array($globalPrefs) ? trim((string)($globalPrefs['header_logo'] ?? '')) : '';
if ($logoUrl !== '' && !preg_match('#^(https?://|/)#i', $logoUrl)) {
    $logoUrl = '';
}
$brandColor = (string)getSetting('theme_color', '#4f46e5');
if (!preg_match('/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i', $brandColor)) {
    $brandColor = '#4f46e5';
}
$hex = ltrim($brandColor, '#');
if (strlen($hex) === 3) {
    $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
}
[$r, $g, $b] = array_map('hexdec', str_split($hex, 2));
$onBrand = (0.299 * $r + 0.587 * $g + 0.114 * $b) > 170 ? '#0f172a' : '#ffffff';

// Covers are rendered in the browser from page 1. PDF.js still has to walk
// the whole page tree on open, which for big non-linearized files can mean
// most of the file — so very large PDFs keep the icon cover instead.
$thumbMaxBytes = 25 * 1024 * 1024;

$totalDocs  = count($docs);
$totalPages = 0;
foreach ($docs as $d) {
    $totalPages += (int)($d['page_count'] ?? 0);
}

$pageTitle = $activeCategory ? $activeCategory['name'] . ' — ' . $siteName : $siteName;
$heroTitle = $activeCategory ? (string)$activeCategory['name'] : 'Document Library';
$heroSub   = $activeCategory
    ? (trim((string)($activeCategory['description'] ?? '')) ?: 'Documents filed under ' . $activeCategory['name'] . '.')
    : ($tagline !== '' ? $tagline : 'Browse our collection and read any document instantly in your browser — no downloads, no sign-up.');
$metaDesc   = $tagline !== '' ? $tagline : 'Browse and read documents online.';
$canonical  = $baseUrl . '/' . ($categoryFilter ? '?category=' . $categoryFilter : '');
$isLoggedIn = $auth->isLoggedIn();

$docIcon  = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="1.8" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>';
$bookIcon = '<svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"/></svg>';

?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($pageTitle) ?></title>
    <meta name="description" content="<?= e($metaDesc) ?>">
    <link rel="canonical" href="<?= e($canonical) ?>">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="<?= e($siteName) ?>">
    <meta property="og:title" content="<?= e($pageTitle) ?>">
    <meta property="og:description" content="<?= e($metaDesc) ?>">
    <meta property="og:url" content="<?= e($canonical) ?>">
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="stylesheet" href="<?= e($baseUrl . '/' . asset('assets/css/public.css')) ?>">
    <style>:root{--brand:<?= e($brandColor) ?>;--on-brand:<?= e($onBrand) ?>}</style>
    <?php if ($gaId): ?>
    <script async src="https://www.googletagmanager.com/gtag/js?id=<?= e(rawurlencode($gaId)) ?>"></script>
    <script>window.dataLayer=window.dataLayer||[];function gtag(){dataLayer.push(arguments)}gtag('js',new Date());gtag('config',<?= json_encode($gaId, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);</script>
    <?php endif; ?>
</head>
<body class="home-page">
<header class="site-header" id="siteHeader">
    <div class="container header-inner">
        <a href="<?= e($baseUrl) ?>/" class="brand">
            <?php if ($logoUrl): ?>
                <img src="<?= e($logoUrl) ?>" alt="" class="brand-logo">
            <?php else: ?>
                <span class="brand-mark"><?= $docIcon ?></span>
            <?php endif; ?>
            <span class="brand-name"><?= e($siteName) ?></span>
        </a>
        <nav class="site-nav" aria-label="Account">
            <?php if ($isLoggedIn): ?>
                <a href="<?= e($baseUrl) ?>/admin/" class="nav-link">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 5a1 1 0 011-1h4a1 1 0 011 1v5a1 1 0 01-1 1H5a1 1 0 01-1-1V5zm10 0a1 1 0 011-1h4a1 1 0 011 1v2a1 1 0 01-1 1h-4a1 1 0 01-1-1V5zM4 15a1 1 0 011-1h4a1 1 0 011 1v4a1 1 0 01-1 1H5a1 1 0 01-1-1v-4zm10-3a1 1 0 011-1h4a1 1 0 011 1v7a1 1 0 01-1 1h-4a1 1 0 01-1-1v-7z"/></svg>
                    <span>Admin<span class="nav-label-long"> panel</span></span>
                </a>
                <a href="<?= e($baseUrl) ?>/api/auth.php?action=logout" class="nav-link">Log out</a>
            <?php else: ?>
                <a href="<?= e($baseUrl) ?>/admin/login.php" class="btn btn-ghost btn-sm">
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 16l-4-4m0 0l4-4m-4 4h14m-5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h7a3 3 0 013 3v1"/></svg>
                    Sign in
                </a>
            <?php endif; ?>
        </nav>
    </div>
</header>

<main id="main">
    <section class="hero">
        <div class="container">
            <span class="hero-eyebrow"><span class="dot"></span><?= $activeCategory ? 'Category' : e($siteName) ?></span>
            <h1><?= e($heroTitle) ?></h1>
            <p class="hero-sub"><?= e($heroSub) ?></p>
            <?php if ($totalDocs): ?>
            <div class="hero-stats">
                <span>
                    <?= $docIcon ?>
                    <strong><?= number_format($totalDocs) ?></strong> <?= $totalDocs === 1 ? 'document' : 'documents' ?>
                </span>
                <?php if ($totalPages > 0): ?>
                <span>
                    <?= $bookIcon ?>
                    <strong><?= number_format($totalPages) ?></strong> <?= $totalPages === 1 ? 'page' : 'pages' ?>
                </span>
                <?php endif; ?>
            </div>
            <form class="search" role="search" action="<?= e($baseUrl) ?>/" method="get" onsubmit="return false">
                <label for="docSearch" class="sr-only">Search documents</label>
                <svg class="search-icon" xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
                <input type="search" id="docSearch" class="search-input" placeholder="Search documents…" title="Search by title, description or category" autocomplete="off" spellcheck="false" aria-controls="docGrid">
                <kbd class="search-kbd" id="searchKbd" title="Press / to search">/</kbd>
                <button type="button" class="search-clear" id="searchClear" aria-label="Clear search" hidden>
                    <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M6 18L18 6M6 6l12 12"/></svg>
                </button>
            </form>
            <?php endif; ?>
        </div>
    </section>

    <?php if (!empty($parentCategories)): ?>
    <div class="container">
        <div class="category-bar">
            <nav class="category-nav" aria-label="Categories">
                <a href="<?= e($baseUrl) ?>/" class="category-pill<?= !$categoryFilter ? ' active' : '' ?>"<?= !$categoryFilter ? ' aria-current="page"' : '' ?>>All</a>
                <?php foreach ($parentCategories as $cat): $isActive = $activePillId === (int)$cat['id']; ?>
                <a href="<?= e($baseUrl . '/?category=' . (int)$cat['id']) ?>" class="category-pill<?= $isActive ? ' active' : '' ?>"<?= $isActive ? ' aria-current="page"' : '' ?>><?= e($cat['name']) ?></a>
                <?php endforeach; ?>
            </nav>
        </div>
    </div>
    <?php endif; ?>

    <section class="catalog container" aria-labelledby="catalogTitle">
        <?php if (empty($docs)): ?>
        <div class="empty-state">
            <div class="empty-icon"><?= $docIcon ?></div>
            <h2 id="catalogTitle"><?= $activeCategory ? 'Nothing here yet' : 'No documents yet' ?></h2>
            <p><?= $activeCategory
                ? 'There are no documents in ' . e($activeCategory['name']) . ' right now. Check back soon, or browse the full library.'
                : 'Published documents will appear here as soon as they are added.' ?></p>
            <?php if ($activeCategory): ?>
            <a href="<?= e($baseUrl) ?>/" class="btn btn-primary">Browse all documents</a>
            <?php endif; ?>
        </div>
        <?php else: ?>
        <div class="catalog-toolbar">
            <h2 class="catalog-title" id="catalogTitle">
                <?= $activeCategory ? e($activeCategory['name']) : 'All documents' ?>
                <span class="catalog-count" id="resultCount" aria-live="polite"><?= number_format($totalDocs) ?></span>
            </h2>
            <?php if ($totalDocs > 1): ?>
            <label class="sr-only" for="docSort">Sort documents</label>
            <select id="docSort" class="sort-select">
                <option value="newest">Newest</option>
                <option value="title">Title A–Z</option>
                <option value="views">Most viewed</option>
            </select>
            <?php endif; ?>
        </div>

        <div class="doc-grid" id="docGrid">
            <?php foreach ($docs as $i => $doc):
                $pages     = (int)($doc['page_count'] ?? 0);
                $views     = (int)($doc['total_views'] ?? 0);
                $catName   = (string)($doc['category_name'] ?? '');
                $catParent = (string)($doc['category_parent_name'] ?? '');
                $desc      = trim((string)($doc['description'] ?? ''));
                $updated   = strtotime((string)($doc['updated_at'] ?? '')) ?: 0;
                $fileSize  = (int)($doc['file_size'] ?? 0);
                $search    = mb_strtolower(implode(' ', [(string)$doc['title'], $desc, $catParent, $catName]));
            ?>
            <a href="<?= e($baseUrl . '/pdf/' . rawurlencode((string)$doc['slug'])) ?>" class="doc-card"
               data-search="<?= e($search) ?>"
               data-title="<?= e(mb_strtolower((string)$doc['title'])) ?>"
               data-views="<?= $views ?>"
               data-order="<?= (int)$i ?>">
                <div class="doc-cover"<?php if ($fileSize <= $thumbMaxBytes): ?> data-thumb-src="<?= e($basePath . '/api/serve-pdf.php?id=' . (int)$doc['id']) ?>" data-thumb-key="<?= (int)$doc['id'] . '-' . $updated ?>"<?php endif; ?>>
                    <div class="doc-cover-fallback" aria-hidden="true"><div class="doc-cover-sheet"><?= $docIcon ?></div></div>
                    <?php if ($pages > 0 || $flipbookEnabled): ?>
                    <div class="doc-badges">
                        <?php if ($pages > 0): ?>
                        <span class="doc-badge"><?= number_format($pages) ?> <?= $pages === 1 ? 'page' : 'pages' ?></span>
                        <?php endif; ?>
                        <?php if ($flipbookEnabled): ?>
                        <span class="doc-badge doc-badge-flip" title="Can be read as a flipbook"><?= $bookIcon ?>Flipbook</span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="doc-body">
                    <?php if ($catName !== ''): ?>
                    <div class="doc-category">
                        <?php if ($catParent !== ''): ?><?= e($catParent) ?> <span class="doc-category-sep" aria-hidden="true">›</span> <?php endif; ?>
                        <?= e($catName) ?>
                    </div>
                    <?php endif; ?>
                    <h3 class="doc-title"><?= e($doc['title']) ?></h3>
                    <?php if ($desc !== ''): ?>
                    <p class="doc-desc"><?= e(mb_strimwidth($desc, 0, 160, '…')) ?></p>
                    <?php endif; ?>
                    <div class="doc-meta">
                        <span title="<?= number_format($views) ?> <?= $views === 1 ? 'view' : 'views' ?>">
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                            <?= number_format($views) ?> <?= $views === 1 ? 'view' : 'views' ?>
                        </span>
                        <?php if ($updated): ?>
                        <span>
                            <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                            <time datetime="<?= e(date('c', $updated)) ?>"><?= e(date('M j, Y', $updated)) ?></time>
                        </span>
                        <?php endif; ?>
                        <span class="doc-open" aria-hidden="true">Read →</span>
                    </div>
                </div>
            </a>
            <?php endforeach; ?>
        </div>

        <div class="empty-state" id="noResults" hidden>
            <div class="empty-icon">
                <svg xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-4.35-4.35M17 10.5a6.5 6.5 0 11-13 0 6.5 6.5 0 0113 0z"/></svg>
            </div>
            <h2>No matching documents</h2>
            <p>Nothing matches “<span id="noResultsQuery"></span>”. Try a different word or check the spelling.</p>
            <button type="button" class="btn btn-ghost" id="noResultsClear">Clear search</button>
        </div>
        <?php endif; ?>
    </section>
</main>

<footer class="site-footer">
    <div class="container footer-inner">
        <div class="footer-brand">
            <span class="brand-mark" aria-hidden="true"><?= $docIcon ?></span>
            <span>&copy; <?= date('Y') ?> <?= e($siteName) ?></span>
        </div>
        <nav class="footer-links" aria-label="Footer">
            <a href="<?= e($baseUrl) ?>/">Library</a>
            <?php if (getSetting('sitemap_enabled', true)): ?>
            <a href="<?= e($baseUrl) ?>/sitemap.xml">Sitemap</a>
            <?php endif; ?>
            <?php if (!$isLoggedIn): ?>
            <a href="<?= e($baseUrl) ?>/admin/login.php">Sign in</a>
            <?php endif; ?>
            <a href="https://github.com/senthilnasa/pdf-viewer" target="_blank" rel="noopener">Powered by PDF Viewer</a>
        </nav>
    </div>
</footer>

<script src="<?= e($baseUrl . '/' . asset('assets/js/public.js')) ?>" defer></script>
</body>
</html>
