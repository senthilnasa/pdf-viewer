<?php
define('ROOT', dirname(__DIR__));
require ROOT . '/includes/Database.php';
require ROOT . '/includes/Auth.php';
require ROOT . '/includes/PDF.php';
require ROOT . '/includes/Analytics.php';
require ROOT . '/includes/helpers.php';
require_once ROOT . '/admin/partials/ui.php';

$config = bootstrap();
$auth->requireRole('editor');

$user        = $auth->currentUser();
$pdfManager  = new PDF($config);
$categoryMgr = new Category();
$action     = get('action', 'list');
// $id may arrive via GET (edit/share links) or POST (delete/update hidden field)
$id         = (int)(get('id', 0) ?: post('id', 0));
$siteName   = getSetting('site_name', $config['site_name']);

// Field limits — mirrored in the form's HTML attributes (database.sql column sizes)
const PDF_TITLE_MAX = 255;
const PDF_SLUG_MAX  = 100;   // PDF::sanitizeSlug() truncates at 100
const PDF_DESC_MAX  = 5000;
const PDF_META_TITLE_MAX = 255;
const PDF_META_DESC_MAX  = 500;
const SHARE_DAYS_MAX  = 3650;
const SHARE_VIEWS_MAX = 1000000;

$error      = '';
$errorField = '';   // form field the error belongs to (inline message in the form)
$success    = '';

// ------------------------------------------------------------------
// Handle POST actions
// ------------------------------------------------------------------
if (isPost()) {
    verifyCsrf();
    $isAjax     = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    $postAction = (string)post('_action');
    $chunker    = new ChunkedUpload($config['upload_directory'], $pdfManager->maxUploadSize());

    // ── Chunked upload endpoints (used by admin-ajax.js for every PDF) ──
    // Each request carries ≤ 1 MB, so large PDFs no longer hit server
    // request timeouts (408) or body-size limits (413).
    if ($postAction === 'chunk_init') {
        json_response($chunker->init((int)$user['id'], (int)post('size', 0), (string)post('name', '')));
    }
    if ($postAction === 'chunk_append') {
        json_response($chunker->append(
            (int)$user['id'],
            (string)post('upload_id', ''),
            (int)post('offset', -1),
            $_FILES['chunk'] ?? []
        ));
    }

    // A file sent in chunks arrives as an upload id instead of $_FILES
    $chunkId  = (string)post('chunk_upload_id', '');
    $hasFile  = !empty($_FILES['pdf_file']['name']) || $chunkId !== '';
    $receiveUpload = function () use ($chunkId, $chunker, $pdfManager, $user): array {
        return $chunkId !== ''
            ? $pdfManager->handleChunkedUpload($chunker->finalize((int)$user['id'], $chunkId))
            : $pdfManager->handleUpload($_FILES['pdf_file']);
    };

    /** Shared field checks for upload + update. Returns [error, field] or ['', '']. */
    $checkCommon = function (string $title, string $rawSlug, string $desc, string $metaTitle, string $metaDesc): array {
        if ($title === '')                            return ['Title is required.', 'title'];
        if (mb_strlen($title) > PDF_TITLE_MAX)        return ['Title must be ' . PDF_TITLE_MAX . ' characters or fewer.', 'title'];
        if (mb_strlen($rawSlug) > PDF_SLUG_MAX)       return ['Slug must be ' . PDF_SLUG_MAX . ' characters or fewer.', 'slug'];
        if (mb_strlen($desc) > PDF_DESC_MAX)          return ['Description must be ' . PDF_DESC_MAX . ' characters or fewer.', 'description'];
        if (mb_strlen($metaTitle) > PDF_META_TITLE_MAX) return ['Meta title must be ' . PDF_META_TITLE_MAX . ' characters or fewer.', 'meta_title'];
        if (mb_strlen($metaDesc) > PDF_META_DESC_MAX) return ['Meta description must be ' . PDF_META_DESC_MAX . ' characters or fewer.', 'meta_desc'];
        return ['', ''];
    };

    $handled = in_array($postAction, ['upload', 'update', 'delete', 'create_share', 'delete_share'], true);

    // Upload new PDF
    if ($postAction === 'upload') {
        $title       = trim((string)post('title'));
        $description = trim((string)post('description'));
        $visibility  = post('visibility', 'public');
        $metaTitle   = trim((string)post('meta_title'));
        $metaDesc    = trim((string)post('meta_desc'));
        $rawSlug     = trim((string)post('slug'));
        $customSlug  = $pdfManager->sanitizeSlug($rawSlug);
        $enableDownload = (int)post('enable_download', 1);
        $showInCatalog  = (int)post('show_in_catalog', 1);
        $categoryId     = post('category_id') !== '' ? (int)post('category_id') : null;

        [$error, $errorField] = $checkCommon($title, $rawSlug, $description, $metaTitle, $metaDesc);
        if ($error) {
            // reported below
        } elseif ($rawSlug !== '' && $customSlug === '') {
            [$error, $errorField] = ['Slug may only contain letters, numbers and dashes.', 'slug'];
        } elseif ($customSlug !== '' && !$pdfManager->isUniqueSlug($customSlug)) {
            [$error, $errorField] = ['That slug is already in use. Please choose a different one.', 'slug'];
        } elseif (!$hasFile) {
            [$error, $errorField] = ['Please select a PDF file.', 'pdf_file'];
        } elseif ($showInCatalog && !$categoryId) {
            [$error, $errorField] = ['Select a category for documents shown in the catalog.', 'category_id'];
        } elseif ($categoryId && !$categoryMgr->getById($categoryId)) {
            [$error, $errorField] = ['Selected category does not exist.', 'category_id'];
        } else {
            $upload = $receiveUpload();
            if (!$upload['success']) {
                [$error, $errorField] = [$upload['error'], 'pdf_file'];
            } else {
                $slug = $customSlug ?: $pdfManager->generateSlug($title);
                $newId = $pdfManager->create([
                    'title'          => $title,
                    'description'    => $description,
                    'slug'           => $slug,
                    'file_path'      => $upload['file_path'],
                    'file_size'      => $upload['file_size'],
                    'visibility'     => in_array($visibility, ['public','private']) ? $visibility : 'public',
                    'meta_title'     => $metaTitle ?: $title,
                    'meta_desc'      => $metaDesc,
                    'enable_download'=> $enableDownload ? 1 : 0,
                    'show_in_catalog'=> $showInCatalog ? 1 : 0,
                    'category_id'    => $categoryId,
                    'created_by'     => $user['id'],
                ]);
                if ($newId) {
                    AuditLog::log(AuditLog::ACTION_PDF_UPLOADED, $user['id'], 'pdf', $newId, ['title' => $title]);
                    $success = 'PDF uploaded successfully!';
                    $action  = 'list';
                } else {
                    [$error, $errorField] = ['That slug is already in use. Please choose a different one.', 'slug'];
                    @unlink($upload['file_path']);
                }
            }
        }
    }

    // Update PDF metadata
    if ($postAction === 'update' && $id) {
        $showInCatalog = (int)post('show_in_catalog', 1);
        $categoryId    = post('category_id') !== '' ? (int)post('category_id') : null;

        $rawSlug       = trim((string)post('slug'));
        $visibility    = post('visibility', 'public');
        $status        = post('status', 'active');

        $data = [
            'title'          => trim((string)post('title')),
            'description'    => trim((string)post('description')),
            'slug'           => $pdfManager->sanitizeSlug($rawSlug),
            // Invalid enum values would throw a PDOException under strict SQL mode
            'visibility'     => in_array($visibility, ['public', 'private'], true) ? $visibility : 'public',
            'status'         => in_array($status, ['active', 'inactive'], true) ? $status : 'active',
            'meta_title'     => trim((string)post('meta_title')),
            'meta_desc'      => trim((string)post('meta_desc')),
            'enable_download'=> (int)post('enable_download', 1) ? 1 : 0,
            'show_in_catalog'=> $showInCatalog ? 1 : 0,
            'category_id'    => $categoryId,
        ];

        if (!$pdfManager->getById($id)) {
            $error = 'Document not found.';
        } else {
            [$error, $errorField] = $checkCommon($data['title'], $rawSlug, $data['description'], $data['meta_title'], $data['meta_desc']);
            if ($error) {
                // reported below
            } elseif ($data['slug'] === '') {
                // An empty slug used to be saved as-is, making the document unreachable.
                [$error, $errorField] = ['Slug is required and may only contain letters, numbers and dashes.', 'slug'];
            } elseif (!$pdfManager->isUniqueSlug($data['slug'], $id)) {
                [$error, $errorField] = ['That slug is already in use. Please choose a different one.', 'slug'];
            } elseif ($showInCatalog && !$categoryId) {
                [$error, $errorField] = ['Select a category for documents shown in the catalog.', 'category_id'];
            } elseif ($categoryId && !$categoryMgr->getById($categoryId)) {
                [$error, $errorField] = ['Selected category does not exist.', 'category_id'];
            }
        }

        // Handle file replacement (only after all validation passed, so a
        // rejected edit no longer deletes/replaces the existing file)
        if (!$error && $hasFile) {
            $upload = $receiveUpload();
            if (!$upload['success']) {
                [$error, $errorField] = [$upload['error'], 'pdf_file'];
            } else {
                $pdfManager->replaceFile($id, $upload['file_path'], $upload['file_size']);
            }
        }

        if (!$error) {
            if ($pdfManager->update($id, $data)) {
                AuditLog::log(AuditLog::ACTION_PDF_UPDATED, $user['id'], 'pdf', $id);
                $success = 'PDF updated successfully!';
                $action  = 'list';
            } else {
                [$error, $errorField] = ['Update failed. The slug may already be in use.', 'slug'];
            }
        }
    }

    // Delete PDF
    if ($postAction === 'delete' && $id) {
        if ($user['role'] !== 'admin') {
            $error = 'Only administrators can delete documents.';
        } elseif ($pdfManager->delete($id)) {
            AuditLog::log(AuditLog::ACTION_PDF_DELETED, $user['id'], 'pdf', $id);
            $success = 'PDF deleted.';
            $action  = 'list';
        } else {
            $error = 'Document not found.';
        }
    }

    // Create share link
    $shareToken = null;
    $shareUrl   = null;
    if ($postAction === 'create_share' && $id) {
        $expiresRaw = trim((string)post('expires_days', '0'));
        $viewsRaw   = trim((string)post('max_views', '0'));
        $linkPass   = (string)post('link_password');
        if ($expiresRaw !== '' && (!ctype_digit($expiresRaw) || (int)$expiresRaw > SHARE_DAYS_MAX)) {
            [$error, $errorField] = ['Expiry must be a whole number of days between 0 and ' . SHARE_DAYS_MAX . '.', 'expires_days'];
        } elseif ($viewsRaw !== '' && (!ctype_digit($viewsRaw) || (int)$viewsRaw > SHARE_VIEWS_MAX)) {
            [$error, $errorField] = ['Max views must be a whole number between 0 and ' . number_format(SHARE_VIEWS_MAX) . '.', 'max_views'];
        } elseif ($linkPass !== '' && strlen($linkPass) < 4) {
            [$error, $errorField] = ['A link password must be at least 4 characters.', 'link_password'];
        } elseif (strlen($linkPass) > 72) {
            [$error, $errorField] = ['A link password must be 72 characters or fewer.', 'link_password'];
        }
        $pdf_for_share = $error ? null : $pdfManager->getById($id);
        if (!$error && !$pdf_for_share) {
            $error = 'Document not found.';
        } elseif (!$error) {
            $opts = [
                'expires_days' => (int)$expiresRaw ?: null,
                'max_views'    => (int)$viewsRaw ?: null,
                'password'     => $linkPass !== '' ? $linkPass : null,
            ];
            $shareToken = $pdfManager->createShareLink($id, $user['id'], array_filter($opts, fn($v) => $v !== null));
            $shareUrl   = $config['base_url'] . '/pdf/' . rawurlencode($pdf_for_share['slug']) . '?token=' . $shareToken;
            AuditLog::log(AuditLog::ACTION_SHARE_LINK_CREATED, $user['id'], 'pdf', $id);
            $success = 'Share link created!';
        }
    }

    // Delete share link
    if ($postAction === 'delete_share') {
        $linkId = (int)post('link_id');
        $pdfManager->deleteShareLink($linkId);
        AuditLog::log(AuditLog::ACTION_SHARE_LINK_DELETED, $user['id'], 'share_link', $linkId);
        $success = 'Share link removed.';
    }

    // Unknown / missing _action (or an id-less update/delete) used to answer
    // {"success":true,"message":""} — a blank "success" toast for nothing.
    if (!$handled || (!$error && !$success)) {
        $error = $handled ? 'Document not found.' : 'Unknown request — please reload the page and try again.';
    }

    // Re-populate the submitted form after a validation error (non-AJAX path)
    if ($error && in_array($postAction, ['upload', 'update', 'create_share'], true)) {
        formKeep(true, $postAction);
    }

    if ($isAjax) {
        header('Content-Type: application/json');
        $resp = ['success' => !$error, 'message' => $error ?: $success];
        if ($error && $errorField) {
            $resp['errors'] = [$errorField => $error];
        }
        if (!$error) {
            if ($shareToken) {
                $resp['shareToken'] = $shareToken;
                $resp['shareUrl']   = $shareUrl;
                // Don't auto-reload: that wiped the "copy this link" modal
                // after ~1s. The page reloads when the modal is closed.
                $resp['reload']        = false;
                $resp['reloadOnClose'] = true;
            } elseif (in_array($postAction, ['upload', 'update'])) {
                $resp['redirect'] = 'pdfs.php';
            } else {
                $resp['reload'] = true;
            }
        }
        echo json_encode($resp);
        exit;
    }
}

// ------------------------------------------------------------------
// Load data for views
// ------------------------------------------------------------------
$pdf = null;
if (in_array($action, ['edit', 'share']) && $id) {
    $pdf = $pdfManager->getById($id);
    if (!$pdf) { $error = 'Document not found.'; $action = 'list'; }
}

$search     = is_string(get('search', '')) ? mb_substr(trim(get('search', '')), 0, 100) : '';
$fStatus    = in_array(get('status'), ['active', 'inactive'], true) ? get('status') : '';
$fVis       = in_array(get('visibility'), ['public', 'private'], true) ? get('visibility') : '';
$docs = ($action === 'list') ? $pdfManager->getAll(array_filter(['search' => $search, 'status' => $fStatus, 'visibility' => $fVis])) : [];
$hasFilters = $search !== '' || $fStatus !== '' || $fVis !== '';
$view       = get('view') === 'grid' ? 'grid' : 'table';
$totalBytes = array_sum(array_map(fn($d) => (int)$d['file_size'], $docs));
$shareLinks = ($action === 'share' && $pdf) ? $pdfManager->getShareLinks($id) : [];
$categoryOptions = in_array($action, ['upload', 'edit']) ? $categoryMgr->getFlatWithDepth() : [];
$maxUpload  = $pdfManager->maxUploadSize();
$pdfBaseUrl = rtrim($config['base_url'], '/') . '/pdf/';

/** Render <option> tags for the category <select>, indenting children. */
function renderCategoryOptions(array $categoryOptions, ?int $selectedId): string
{
    if (empty($categoryOptions)) {
        return '<option value="" disabled>No categories yet — create one first</option>';
    }
    $html = '';
    foreach ($categoryOptions as $cat) {
        $indent = str_repeat('&nbsp;&nbsp;&nbsp;&nbsp;', $cat['depth']);
        $prefix = $cat['depth'] > 0 ? '— ' : '';
        $selected = ((int)$cat['id'] === $selectedId) ? 'selected' : '';
        $html .= '<option value="' . (int)$cat['id'] . '" ' . $selected . '>' . $indent . $prefix . e($cat['name']) . '</option>';
    }
    return $html;
}

/** Inline server error for a field (rendered by admin-validate.js on load). */
function fieldErr(string $name): string
{
    global $error, $errorField;
    return ($error && $errorField === $name) ? ' data-server-error="' . e($error) . '"' : '';
}

// Breadcrumbs for the topbar
$breadcrumbs = [['Content', null], ['Documents', 'pdfs.php']];
if ($action === 'upload') $breadcrumbs[] = ['Upload'];
elseif ($action === 'edit' && $pdf) $breadcrumbs[] = [mb_strimwidth($pdf['title'], 0, 40, '…')];
elseif ($action === 'share' && $pdf) $breadcrumbs[] = ['Share links'];
else $breadcrumbs = [['Content', null], ['Documents']];

// Values for the upload / edit form: submitted values after an error, else stored/defaults
$fa = $action === 'edit' ? 'update' : 'upload';
$fv = [
    'title'           => old('title',           $pdf['title'] ?? '', $fa),
    'slug'            => old('slug',            $pdf['slug'] ?? '', $fa),
    'description'     => old('description',     $pdf['description'] ?? '', $fa),
    'visibility'      => old('visibility',      $pdf['visibility'] ?? 'public', $fa),
    'status'          => old('status',          $pdf['status'] ?? 'active', $fa),
    'enable_download' => old('enable_download', isset($pdf) ? (string)(int)$pdf['enable_download'] : '1', $fa),
    'show_in_catalog' => old('show_in_catalog', isset($pdf) ? (string)(int)$pdf['show_in_catalog'] : '1', $fa),
    'category_id'     => old('category_id',     isset($pdf['category_id']) ? (string)$pdf['category_id'] : '', $fa),
    'meta_title'      => old('meta_title',      $pdf['meta_title'] ?? '', $fa),
    'meta_desc'       => old('meta_desc',       $pdf['meta_desc'] ?? '', $fa),
];
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= $action === 'upload' ? 'Upload PDF' : ($action === 'edit' ? 'Edit PDF' : ($action === 'share' ? 'Share Links' : 'Documents')) ?> — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
    <script src="../<?= asset('assets/js/admin-ajax.js') ?>" defer></script>
    <script src="../<?= asset('assets/js/admin-thumbs.js') ?>" defer></script>
    <style>
        .form-layout { display: grid; grid-template-columns: minmax(0, 1fr) 320px; gap: 1.5rem; align-items: start; }
        .form-layout > div > .card:last-child { margin-bottom: 0; }
        .form-layout .form-actions { grid-column: 1 / -1; margin-top: 0; }
        @media (max-width: 1024px) { .form-layout { grid-template-columns: minmax(0, 1fr); } }
        .doc-facts { display: grid; grid-template-columns: auto 1fr; gap: .5rem 1rem; font-size: .8125rem; }
        .doc-facts dt { color: var(--text-muted); }
        .doc-facts dd { text-align: right; color: var(--text); font-weight: 500; font-variant-numeric: tabular-nums; }
        .grid-share { grid-template-columns: minmax(0, 2fr) minmax(0, 3fr); }
        @media (max-width: 1024px) { .grid-share { grid-template-columns: minmax(0, 1fr); } }
        .share-url { font-family: var(--font-mono); font-size: .75rem; height: 30px; min-width: 220px; }
    </style>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">

    <?php if ($error && !$errorField): ?><?= alertBox('error', $error) ?><?php endif; ?>
    <?php if ($error && $errorField): ?><?= alertBox('error', 'Please correct the highlighted field and try again.') ?><?php endif; ?>
    <?php if ($success): ?><?= alertBox('success', $success) ?><?php endif; ?>

    <!-- ======================== LIST ======================== -->
    <?php if ($action === 'list'):
        $qsBase = array_filter(['search' => $search, 'status' => $fStatus, 'visibility' => $fVis, 'view' => $view === 'grid' ? 'grid' : '']);
        $chipUrl = function (array $set) use ($qsBase): string {
            $q = array_filter(array_merge($qsBase, $set), fn($v) => $v !== '' && $v !== null);
            return 'pdfs.php' . ($q ? '?' . http_build_query($q) : '');
        };
        $isAdminUser = $user['role'] === 'admin';
    ?>
    <?= pageHeader(
        'Documents',
        number_format(count($docs)) . ' ' . (count($docs) === 1 ? 'document' : 'documents') . ($hasFilters ? ' match your filters' : '') . ' · ' . $pdfManager->humanFileSize($totalBytes) . ' total',
        '<a href="?action=upload" class="btn btn-primary">' . icon('upload', 16) . 'Upload PDF</a>'
    ) ?>

    <div class="card">
        <div class="toolbar">
            <form method="GET" class="search-input" role="search" data-novalidate>
                <?php if ($fStatus): ?><input type="hidden" name="status" value="<?= e($fStatus) ?>"><?php endif; ?>
                <?php if ($fVis): ?><input type="hidden" name="visibility" value="<?= e($fVis) ?>"><?php endif; ?>
                <?php if ($view === 'grid'): ?><input type="hidden" name="view" value="grid"><?php endif; ?>
                <?= icon('search', 15) ?>
                <label for="docSearch" class="sr-only">Search documents</label>
                <input type="search" id="docSearch" name="search" class="form-control" placeholder="Search by title or slug…" value="<?= e($search) ?>" maxlength="100">
            </form>
            <button type="button" class="btn btn-sm btn-outline filter-toggle" aria-controls="docFilters" aria-expanded="false"><?= icon('filter', 15) ?>Filters<?= ($fStatus || $fVis) ? ' <span class="badge badge-primary">' . (($fStatus ? 1 : 0) + ($fVis ? 1 : 0)) . '</span>' : '' ?></button>
            <div class="filter-sheet" id="docFilters">
                <div class="filter-sheet-body chips">
                    <div class="filter-sheet-head"><span>Filters</span><button type="button" class="btn btn-icon" data-filter-close aria-label="Close filters"><?= icon('x', 18) ?></button></div>
                    <a href="<?= e($chipUrl(['status' => '', 'visibility' => ''])) ?>" class="chip <?= !$fStatus && !$fVis ? 'active' : '' ?>">All</a>
                    <a href="<?= e($chipUrl(['status' => $fStatus === 'active' ? '' : 'active'])) ?>" class="chip <?= $fStatus === 'active' ? 'active' : '' ?>">Active</a>
                    <a href="<?= e($chipUrl(['status' => $fStatus === 'inactive' ? '' : 'inactive'])) ?>" class="chip <?= $fStatus === 'inactive' ? 'active' : '' ?>">Inactive</a>
                    <a href="<?= e($chipUrl(['visibility' => $fVis === 'public' ? '' : 'public'])) ?>" class="chip <?= $fVis === 'public' ? 'active' : '' ?>"><?= icon('globe', 13) ?>Public</a>
                    <a href="<?= e($chipUrl(['visibility' => $fVis === 'private' ? '' : 'private'])) ?>" class="chip <?= $fVis === 'private' ? 'active' : '' ?>"><?= icon('lock', 13) ?>Private</a>
                    <?php if ($hasFilters): ?><a href="pdfs.php<?= $view === 'grid' ? '?view=grid' : '' ?>" class="chip"><?= icon('x', 13) ?>Clear</a><?php endif; ?>
                </div>
            </div>
            <span class="toolbar-spacer"></span>
            <div class="segmented" role="group" aria-label="Layout">
                <a href="<?= e($chipUrl(['view' => ''])) ?>" data-view="table" class="<?= $view !== 'grid' ? 'active' : '' ?>" title="Table view" aria-label="Table view"<?= $view !== 'grid' ? ' aria-current="true"' : '' ?>><?= icon('list', 15) ?></a>
                <a href="<?= e($chipUrl(['view' => 'grid'])) ?>" data-view="grid" class="<?= $view === 'grid' ? 'active' : '' ?>" title="Grid view" aria-label="Grid view"<?= $view === 'grid' ? ' aria-current="true"' : '' ?>><?= icon('grid', 15) ?></a>
            </div>
        </div>

        <?php if (empty($docs)): ?>
            <?php if ($hasFilters): ?>
            <div class="empty-state">
                <span class="empty-icon"><?= icon('search', 22) ?></span>
                <h3>No matching documents</h3>
                <p><?php if ($search !== ''): ?>Nothing matches &ldquo;<?= e($search) ?>&rdquo;<?php else: ?>No documents match these filters<?php endif; ?>. Try a different search or clear the filters.</p>
                <a href="pdfs.php" class="btn btn-outline">Clear filters</a>
            </div>
            <?php else: ?>
            <div class="empty-state">
                <span class="empty-icon"><?= icon('document', 22) ?></span>
                <h3>No documents yet</h3>
                <p>Upload your first PDF to publish it with the viewer, share links and analytics.</p>
                <a href="?action=upload" class="btn btn-primary"><?= icon('upload', 16) ?>Upload PDF</a>
            </div>
            <?php endif; ?>
        <?php elseif ($view === 'grid'): ?>
        <div class="doc-grid" id="docCollection">
            <?php foreach ($docs as $doc): $docUrl = '../pdf/' . rawurlencode($doc['slug']); ?>
            <div class="doc-card" data-id="<?= (int)$doc['id'] ?>" data-url="<?= e($pdfBaseUrl . rawurlencode($doc['slug'])) ?>">
                <label class="doc-check"><input type="checkbox" class="bulk-check" value="<?= (int)$doc['id'] ?>" aria-label="Select <?= e($doc['title']) ?>"></label>
                <a href="?action=edit&amp;id=<?= (int)$doc['id'] ?>" class="doc-card-cover"<?= (int)$doc['file_size'] <= 25 * 1048576 ? ' data-thumb-src="' . e('../api/serve-pdf.php?id=' . (int)$doc['id']) . '" data-thumb-key="' . (int)$doc['id'] . '-' . e(strtotime($doc['updated_at'] ?? $doc['created_at'])) . '"' : '' ?> aria-label="Edit <?= e($doc['title']) ?>" tabindex="-1">
                    <?= icon('document', 28) ?>
                </a>
                <div class="doc-card-body">
                    <a href="?action=edit&amp;id=<?= (int)$doc['id'] ?>" class="doc-card-title" title="<?= e($doc['title']) ?>"><?= e($doc['title']) ?></a>
                    <span class="badges">
                        <span class="badge badge-dot badge-<?= $doc['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e($doc['status']) ?></span>
                        <?php if ($doc['visibility'] === 'private'): ?><span class="badge badge-warning">Private</span><?php endif; ?>
                    </span>
                    <div class="doc-card-meta"><span><?= number_format($doc['total_views']) ?> views</span><span><?= $pdfManager->humanFileSize($doc['file_size']) ?></span></div>
                    <div class="doc-card-actions">
                        <a href="<?= e($docUrl) ?>" target="_blank" rel="noopener" class="btn btn-icon" title="Open in viewer" aria-label="Open in viewer"><?= icon('eye', 16) ?></a>
                        <a href="?action=share&amp;id=<?= (int)$doc['id'] ?>" class="btn btn-icon" title="Share links" aria-label="Share links"><?= icon('link', 16) ?></a>
                        <a href="analytics.php?pdf_id=<?= (int)$doc['id'] ?>" class="btn btn-icon" title="Analytics" aria-label="Analytics"><?= icon('chart', 16) ?></a>
                        <?php if ($isAdminUser): ?>
                        <form method="POST" data-ajax onsubmit="return confirm('Delete this PDF permanently? This cannot be undone.')" style="margin-left:auto">
                            <?= csrfField() ?>
                            <input type="hidden" name="_action" value="delete">
                            <input type="hidden" name="id" value="<?= (int)$doc['id'] ?>">
                            <button type="submit" class="btn btn-icon danger btn-danger" title="Delete" aria-label="Delete <?= e($doc['title']) ?>"><?= icon('trash', 16) ?></button>
                        </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
        <?php else: ?>
        <div class="card-body flush">
            <div class="table-responsive">
            <table class="table" id="docCollection">
                <thead><tr>
                    <th class="check-cell"><label class="doc-check"><input type="checkbox" id="bulkAll" aria-label="Select all documents"></label></th>
                    <th>Document</th>
                    <th class="hide-sm">Category</th>
                    <th>Status</th>
                    <th class="num">Views</th>
                    <th class="num hide-sm">Size</th>
                    <th class="hide-md">Updated</th>
                    <th class="col-actions"><span class="sr-only">Actions</span></th>
                </tr></thead>
                <tbody>
                <?php foreach ($docs as $doc): $docUrl = '../pdf/' . rawurlencode($doc['slug']); ?>
                <tr data-id="<?= (int)$doc['id'] ?>" data-url="<?= e($pdfBaseUrl . rawurlencode($doc['slug'])) ?>">
                    <td class="check-cell"><label class="doc-check"><input type="checkbox" class="bulk-check" value="<?= (int)$doc['id'] ?>" aria-label="Select <?= e($doc['title']) ?>"></label></td>
                    <td>
                        <div class="cell-doc">
                            <span class="cell-doc-icon"><?= icon('document', 16) ?></span>
                            <span class="cell-doc-text">
                                <a href="?action=edit&amp;id=<?= (int)$doc['id'] ?>" class="cell-doc-title" title="<?= e($doc['title']) ?>"><strong><?= e($doc['title']) ?></strong></a>
                                <span class="cell-doc-sub">/pdf/<?= e($doc['slug']) ?></span>
                            </span>
                        </div>
                    </td>
                    <td class="hide-sm">
                        <?php if ($doc['category_name']): ?>
                            <span class="nowrap"><?php if ($doc['category_parent_name']): ?><span class="muted"><?= e($doc['category_parent_name']) ?> / </span><?php endif; ?><?= e($doc['category_name']) ?></span>
                        <?php else: ?>
                            <span class="muted">Uncategorized</span>
                        <?php endif; ?>
                    </td>
                    <td>
                        <span class="badges">
                            <span class="badge badge-dot badge-<?= $doc['status'] === 'active' ? 'success' : 'secondary' ?>"><?= e($doc['status']) ?></span>
                            <?php if ($doc['visibility'] === 'private'): ?><span class="badge badge-warning" title="Login required"><?= icon('lock', 11) ?>Private</span><?php endif; ?>
                            <?php if (!$doc['show_in_catalog']): ?><span class="badge badge-secondary" title="Not listed in the public catalog">Unlisted</span><?php endif; ?>
                        </span>
                    </td>
                    <td class="num"><?= number_format($doc['total_views']) ?></td>
                    <td class="num hide-sm"><?= $pdfManager->humanFileSize($doc['file_size']) ?></td>
                    <td class="nowrap muted hide-md" title="Created <?= e(formatDate($doc['created_at'], 'M j, Y H:i')) ?>"><?= e(formatDate($doc['updated_at'] ?? $doc['created_at'])) ?></td>
                    <td class="col-actions">
                        <div class="btn-group">
                            <a href="<?= e($docUrl) ?>" target="_blank" rel="noopener" class="btn btn-icon" title="Open in viewer" aria-label="Open in viewer"><?= icon('eye', 16) ?></a>
                            <a href="?action=edit&amp;id=<?= (int)$doc['id'] ?>" class="btn btn-icon" title="Edit" aria-label="Edit"><?= icon('pencil', 16) ?></a>
                            <a href="?action=share&amp;id=<?= (int)$doc['id'] ?>" class="btn btn-icon" title="Share links" aria-label="Share links"><?= icon('link', 16) ?></a>
                            <a href="analytics.php?pdf_id=<?= (int)$doc['id'] ?>" class="btn btn-icon" title="Analytics" aria-label="Analytics"><?= icon('chart', 16) ?></a>
                            <?php if ($isAdminUser): ?>
                            <form method="POST" data-ajax onsubmit="return confirm('Delete this PDF permanently? This cannot be undone.')">
                                <?= csrfField() ?>
                                <input type="hidden" name="_action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$doc['id'] ?>">
                                <button type="submit" class="btn btn-icon danger btn-danger" title="Delete" aria-label="Delete"><?= icon('trash', 16) ?></button>
                            </form>
                            <?php endif; ?>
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

    <!-- Bulk action bar -->
    <div class="bulk-bar" id="bulkBar" role="region" aria-label="Bulk actions" aria-live="polite">
        <span><strong id="bulkCount">0</strong> selected</span>
        <button type="button" class="btn btn-sm btn-ghost" id="bulkCopy"><?= icon('copy', 15) ?>Copy links</button>
        <?php if ($isAdminUser): ?><button type="button" class="btn btn-sm btn-danger" id="bulkDelete"><?= icon('trash', 15) ?>Delete</button><?php endif; ?>
        <button type="button" class="btn btn-sm btn-ghost" id="bulkClear" aria-label="Clear selection"><?= icon('x', 15) ?></button>
    </div>
    <input type="hidden" id="bulkCsrf" value="<?= e($auth->generateCsrfToken()) ?>">

    <!-- ======================== UPLOAD / EDIT ======================== -->
    <?php elseif ($action === 'upload' || ($action === 'edit' && $pdf)): $isEdit = $action === 'edit'; ?>
    <div class="page-header">
        <div class="page-header-text">
            <a href="pdfs.php" class="back-link"><?= icon('arrow-left', 14) ?>Documents</a>
            <h1><?= $isEdit ? 'Edit document' : 'Upload PDF' ?></h1>
            <p class="page-subtitle"><?= $isEdit ? e($pdf['title']) : 'Add a PDF to your library. Fields marked * are required.' ?></p>
        </div>
        <?php if ($isEdit): ?>
        <div class="page-actions">
            <a href="../pdf/<?= e(rawurlencode($pdf['slug'])) ?>" target="_blank" rel="noopener" class="btn btn-outline"><?= icon('eye', 16) ?>View</a>
            <a href="?action=share&amp;id=<?= $id ?>" class="btn btn-outline"><?= icon('link', 16) ?>Share links</a>
        </div>
        <?php endif; ?>
    </div>

    <form method="POST" <?= $isEdit ? 'action="?action=edit&amp;id=' . $id . '"' : '' ?> enctype="multipart/form-data" data-ajax class="form-layout" id="pdfForm">
        <?= csrfField() ?>
        <input type="hidden" name="_action" value="<?= $isEdit ? 'update' : 'upload' ?>">
        <?php if ($isEdit): ?><input type="hidden" name="id" value="<?= $id ?>"><?php endif; ?>

        <div>
            <div class="card">
                <div class="card-header"><div><h2 class="card-title">Document</h2><p class="card-description">The file and how it is titled and addressed.</p></div></div>
                <div class="card-body">
                    <div class="form-group">
                        <label class="form-label" for="pdfFile"><?= $isEdit ? 'Replace PDF file' : 'PDF file' . reqMark() ?><?= $isEdit ? '<span class="optional">(optional)</span>' : '' ?></label>
                        <div class="file-drop">
                            <div class="file-drop-empty">
                                <span class="file-drop-icon"><?= icon('upload', 18) ?></span>
                                <div class="file-drop-title">Click to choose a PDF<span class="hide-sm"> or drag it here</span></div>
                                <div class="file-drop-sub">PDF only · up to <?= $pdfManager->humanFileSize($maxUpload) ?> · large files upload in resumable parts</div>
                            </div>
                            <div class="file-preview" aria-live="polite">
                                <div class="file-preview-cover"><?= icon('document', 24) ?></div>
                                <div class="file-preview-info">
                                    <div class="file-preview-name"></div>
                                    <div class="file-preview-meta"></div>
                                    <span class="file-preview-change">Click or drop another file to replace</span>
                                </div>
                            </div>
                            <input type="file" name="pdf_file" id="pdfFile" accept=".pdf,application/pdf" data-pdf-preview <?= $isEdit ? '' : 'required' ?>
                                   data-max-size="<?= $maxUpload ?>"
                                   data-msg-required="Please choose a PDF file to upload."
                                   data-chunk-url="pdfs.php" data-chunk-bytes="<?= ChunkedUpload::chunkSize() ?>"<?= fieldErr('pdf_file') ?>>
                        </div>
                        <?php if ($isEdit): ?>
                        <small class="form-hint">Current file: <span class="mono"><?= e(basename($pdf['file_path'])) ?></span> (<?= $pdfManager->humanFileSize($pdf['file_size']) ?>). Leave empty to keep it.</small>
                        <?php elseif (formKeeping('upload')): ?>
                        <small class="form-hint">For security, browsers can&rsquo;t keep a chosen file after an error — please choose it again.</small>
                        <?php endif; ?>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pdfTitle">Title<?= reqMark() ?></label>
                        <input type="text" name="title" id="pdfTitle" class="form-control" required maxlength="<?= PDF_TITLE_MAX ?>" data-counter
                               value="<?= e($fv['title']) ?>" placeholder="e.g. Annual Report 2025"<?= fieldErr('title') ?>>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pdfSlug">URL slug<?= $isEdit ? reqMark() : '<span class="optional">(optional)</span>' ?></label>
                        <div class="input-group">
                            <span class="input-addon">/pdf/</span>
                            <input type="text" name="slug" id="pdfSlug" class="form-control" maxlength="<?= PDF_SLUG_MAX ?>" data-slug
                                   <?= $isEdit ? 'required' : 'data-slug-source="#pdfTitle" placeholder="auto-generated-from-title"' ?>
                                   data-slug-preview="#slugPreview" autocapitalize="off" spellcheck="false"
                                   value="<?= e($fv['slug']) ?>"<?= fieldErr('slug') ?>>
                        </div>
                        <div class="url-preview" id="slugPreview" data-base="<?= e($pdfBaseUrl) ?>"><?= e($pdfBaseUrl) ?><strong><?= e($fv['slug'] ?: 'auto-generated-from-title') ?></strong></div>
                        <small class="form-hint">Lowercase letters, numbers and dashes.<?= $isEdit ? ' Changing it breaks existing links to this document.' : ' Filled in from the title until you edit it.' ?></small>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pdfDesc">Description<span class="optional">(optional)</span></label>
                        <textarea name="description" id="pdfDesc" class="form-control" rows="4" maxlength="<?= PDF_DESC_MAX ?>" data-counter<?= fieldErr('description') ?>><?= e($fv['description']) ?></textarea>
                    </div>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><div><h2 class="card-title">Search engine listing</h2><p class="card-description">How this document appears in search results and link previews.</p></div></div>
                <div class="card-body">
                    <div class="form-group">
                        <label class="form-label" for="metaTitle">Meta title<span class="optional">(defaults to the title)</span></label>
                        <input type="text" name="meta_title" id="metaTitle" class="form-control" maxlength="<?= PDF_META_TITLE_MAX ?>" data-counter data-counter-soft="60"
                               value="<?= e($fv['meta_title']) ?>"<?= fieldErr('meta_title') ?>>
                        <small class="form-hint">Search engines show about 60 characters.</small>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="metaDesc">Meta description</label>
                        <textarea name="meta_desc" id="metaDesc" class="form-control" rows="3" maxlength="<?= PDF_META_DESC_MAX ?>" data-counter data-counter-soft="160"<?= fieldErr('meta_desc') ?>><?= e($fv['meta_desc']) ?></textarea>
                        <small class="form-hint">Aim for 120–160 characters.</small>
                    </div>
                </div>
            </div>
        </div>

        <div>
            <div class="card">
                <div class="card-header"><h2 class="card-title">Publishing</h2></div>
                <div class="card-body">
                    <?php if ($isEdit): ?>
                    <div class="form-group">
                        <label class="form-label" for="pdfStatus">Status</label>
                        <select name="status" id="pdfStatus" class="form-control">
                            <option value="active"<?= selectedIf($fv['status'], 'active') ?>>Active</option>
                            <option value="inactive"<?= selectedIf($fv['status'], 'inactive') ?>>Inactive (hidden everywhere)</option>
                        </select>
                    </div>
                    <?php endif; ?>
                    <div class="form-group">
                        <label class="form-label" for="pdfVisibility">Visibility</label>
                        <select name="visibility" id="pdfVisibility" class="form-control">
                            <option value="public"<?= selectedIf($fv['visibility'], 'public') ?>>Public</option>
                            <option value="private"<?= selectedIf($fv['visibility'], 'private') ?>>Private (login required)</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="pdfDownload">Allow download</label>
                        <select name="enable_download" id="pdfDownload" class="form-control">
                            <option value="1"<?= selectedIf($fv['enable_download'], '1') ?>>Yes</option>
                            <option value="0"<?= selectedIf($fv['enable_download'], '0') ?>>No</option>
                        </select>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="<?= $isEdit ? 'edit' : 'upload' ?>_show_in_catalog">Show in catalog</label>
                        <select name="show_in_catalog" class="form-control" id="<?= $isEdit ? 'edit' : 'upload' ?>_show_in_catalog" data-toggles="#<?= $isEdit ? 'edit' : 'upload' ?>_category_wrap">
                            <option value="1"<?= selectedIf($fv['show_in_catalog'], '1') ?>>Yes</option>
                            <option value="0"<?= selectedIf($fv['show_in_catalog'], '0') ?>>No — library only</option>
                        </select>
                        <small class="form-hint">Hidden documents stay reachable by link but aren&rsquo;t listed on the public catalog page.</small>
                    </div>
                    <div class="form-group" id="<?= $isEdit ? 'edit' : 'upload' ?>_category_wrap" style="<?= $fv['show_in_catalog'] === '0' ? 'display:none' : '' ?>">
                        <label class="form-label" for="pdfCategory">Category<?= reqMark() ?></label>
                        <select name="category_id" id="pdfCategory" class="form-control"
                                data-required-if="#<?= $isEdit ? 'edit' : 'upload' ?>_show_in_catalog=1"
                                data-msg-required="Choose a category — documents shown in the catalog need one."<?= fieldErr('category_id') ?>>
                            <option value="">Select a category…</option>
                            <?= renderCategoryOptions($categoryOptions, $fv['category_id'] !== '' ? (int)$fv['category_id'] : null) ?>
                        </select>
                        <small class="form-hint"><a href="categories.php" target="_blank" rel="noopener">Manage categories</a></small>
                    </div>
                </div>
            </div>

            <?php if ($isEdit): ?>
            <div class="card">
                <div class="card-header"><h2 class="card-title">Details</h2></div>
                <div class="card-body">
                    <dl class="doc-facts">
                        <dt>File size</dt><dd><?= $pdfManager->humanFileSize($pdf['file_size']) ?></dd>
                        <?php if (!empty($pdf['page_count'])): ?><dt>Pages</dt><dd><?= number_format($pdf['page_count']) ?></dd><?php endif; ?>
                        <dt>Created</dt><dd><?= e(formatDate($pdf['created_at'])) ?></dd>
                        <dt>Updated</dt><dd><?= e(formatDate($pdf['updated_at'] ?? $pdf['created_at'])) ?></dd>
                    </dl>
                    <a href="analytics.php?pdf_id=<?= $id ?>" class="btn btn-sm btn-outline btn-block" style="margin-top:1rem"><?= icon('chart', 15) ?>View analytics</a>
                </div>
            </div>
            <?php endif; ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="btn btn-primary"><?= $isEdit ? icon('check', 16) . 'Save changes' : icon('upload', 16) . 'Upload PDF' ?></button>
            <a href="pdfs.php" class="btn btn-outline">Cancel</a>
        </div>
    </form>

    <!-- ======================== SHARE LINKS ======================== -->
    <?php elseif ($action === 'share' && $pdf): ?>
    <div class="page-header">
        <div class="page-header-text">
            <a href="pdfs.php" class="back-link"><?= icon('arrow-left', 14) ?>Documents</a>
            <h1>Share links</h1>
            <p class="page-subtitle"><?= e($pdf['title']) ?> — private links with optional expiry, view limit and password.</p>
        </div>
        <div class="page-actions">
            <a href="?action=edit&amp;id=<?= $id ?>" class="btn btn-outline"><?= icon('pencil', 16) ?>Edit document</a>
        </div>
    </div>

    <div class="grid-3-2 grid-share">
        <div class="card" style="align-self:start">
            <div class="card-header"><div><h2 class="card-title">Create a link</h2><p class="card-description">Anyone with the link can open this document.</p></div></div>
            <form method="POST" action="?action=share&amp;id=<?= $id ?>" data-ajax>
                <div class="card-body">
                    <?= csrfField() ?>
                    <input type="hidden" name="_action" value="create_share">
                    <input type="hidden" name="id" value="<?= $id ?>">
                    <div class="grid-2">
                        <div class="form-group">
                            <label class="form-label" for="shareDays">Expires after (days)</label>
                            <input type="number" name="expires_days" id="shareDays" class="form-control" min="0" max="<?= SHARE_DAYS_MAX ?>" step="1" inputmode="numeric"
                                   value="<?= e(old('expires_days', '30', 'create_share')) ?>"<?= fieldErr('expires_days') ?>>
                            <small class="form-hint">0 = never expires</small>
                        </div>
                        <div class="form-group">
                            <label class="form-label" for="shareViews">Max views</label>
                            <input type="number" name="max_views" id="shareViews" class="form-control" min="0" max="<?= SHARE_VIEWS_MAX ?>" step="1" inputmode="numeric"
                                   value="<?= e(old('max_views', '0', 'create_share')) ?>"<?= fieldErr('max_views') ?>>
                            <small class="form-hint">0 = unlimited</small>
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="form-label" for="sharePass">Password<span class="optional">(optional)</span></label>
                        <input type="password" name="link_password" id="sharePass" class="form-control" minlength="4" maxlength="72" autocomplete="new-password"<?= fieldErr('link_password') ?>>
                        <small class="form-hint">Recipients must enter it before the document opens.</small>
                    </div>
                </div>
                <div class="card-footer">
                    <button type="submit" class="btn btn-primary"><?= icon('link', 16) ?>Generate link</button>
                </div>
            </form>
        </div>

        <div class="card" style="align-self:start">
            <div class="card-header"><h2 class="card-title">Active links</h2><span class="badge badge-secondary"><?= count($shareLinks) ?></span></div>
            <?php if (empty($shareLinks)): ?>
            <div class="empty-state">
                <span class="empty-icon"><?= icon('link', 22) ?></span>
                <h3>No share links yet</h3>
                <p>Create a link to share this document privately.</p>
            </div>
            <?php else: ?>
            <div class="card-body flush">
                <div class="table-responsive">
                <table class="table">
                    <thead><tr><th>Link</th><th class="num">Views</th><th class="hide-sm">Expires</th><th class="col-actions"><span class="sr-only">Actions</span></th></tr></thead>
                    <tbody>
                    <?php foreach ($shareLinks as $link):
                        $url = $config['base_url'] . '/pdf/' . rawurlencode($pdf['slug']) . '?token=' . $link['token'];
                        $expired = $link['expires_at'] && strtotime($link['expires_at']) < time();
                    ?>
                    <tr>
                        <td><input type="text" class="form-control share-url" id="share-<?= (int)$link['id'] ?>" value="<?= e($url) ?>" readonly onclick="this.select()" aria-label="Share URL"></td>
                        <td class="num"><?= (int)$link['view_count'] ?> / <?= $link['max_views'] !== null ? (int)$link['max_views'] : '∞' ?></td>
                        <td class="nowrap hide-sm"><?php if ($expired): ?><span class="badge badge-danger">Expired</span><?php else: ?><?= $link['expires_at'] ? e(formatDate($link['expires_at'])) : '<span class="muted">Never</span>' ?><?php endif; ?></td>
                        <td class="col-actions">
                            <div class="btn-group">
                                <button type="button" class="btn btn-icon" title="Copy link" aria-label="Copy link" onclick="var i=document.getElementById('share-<?= (int)$link['id'] ?>'); if (window.copyText) copyText(i.value, null, i).then(function(){ showToast('Link copied to clipboard.', 'success', 2000); });"><?= icon('copy', 16) ?></button>
                                <form method="POST" action="?action=share&amp;id=<?= $id ?>" data-ajax onsubmit="return confirm('Delete this share link? Anyone using it will lose access.')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="_action" value="delete_share">
                                    <input type="hidden" name="link_id" value="<?= (int)$link['id'] ?>">
                                    <button type="submit" class="btn btn-icon danger btn-danger" title="Delete link" aria-label="Delete link"><?= icon('trash', 16) ?></button>
                                </form>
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
    </div>
    <?php endif; ?>

    </div><!-- end admin-content -->
</div>

<script>
// Remember the table / grid choice
(function () {
    var links = document.querySelectorAll('.segmented [data-view]');
    if (!links.length) return;
    links.forEach(function (a) { a.addEventListener('click', function () { try { localStorage.setItem('admin-docs-view', a.getAttribute('data-view')); } catch (_) {} }); });
    var params = new URLSearchParams(location.search), saved = null;
    try { saved = localStorage.getItem('admin-docs-view'); } catch (_) {}
    if (!params.has('view') && saved === 'grid' && !document.querySelector('.doc-grid')) {
        params.set('view', 'grid');
        location.replace('pdfs.php?' + params.toString());
    }
})();

// Bulk selection (copy links; delete for admins — one request per document via the existing endpoint)
(function () {
    var coll = document.getElementById('docCollection'), bar = document.getElementById('bulkBar');
    if (!coll || !bar) return;
    var all = document.getElementById('bulkAll');
    function checks() { return Array.prototype.slice.call(coll.querySelectorAll('.bulk-check')); }
    function selected() { return checks().filter(function (c) { return c.checked; }); }
    function sync() {
        var sel = selected();
        document.getElementById('bulkCount').textContent = sel.length;
        bar.classList.toggle('show', sel.length > 0);
        coll.classList.toggle('has-selection', sel.length > 0);
        checks().forEach(function (c) { var row = c.closest('tr, .doc-card'); if (row) row.classList.toggle('is-selected', c.checked); });
        if (all) { all.checked = sel.length && sel.length === checks().length; all.indeterminate = sel.length > 0 && !all.checked; }
    }
    coll.addEventListener('change', function (e) { if (e.target.classList.contains('bulk-check')) sync(); });
    if (all) all.addEventListener('change', function () { checks().forEach(function (c) { c.checked = all.checked; }); sync(); });
    document.getElementById('bulkClear').addEventListener('click', function () { checks().forEach(function (c) { c.checked = false; }); sync(); });
    document.getElementById('bulkCopy').addEventListener('click', function () {
        var urls = selected().map(function (c) { return c.closest('[data-url]').getAttribute('data-url'); });
        if (window.copyText) copyText(urls.join('\n')).then(function () { showToast(urls.length + ' link' + (urls.length === 1 ? '' : 's') + ' copied to the clipboard.', 'success', 2500); });
    });
    var del = document.getElementById('bulkDelete');
    if (del) del.addEventListener('click', function () {
        var ids = selected().map(function (c) { return c.value; });
        if (!ids.length || !confirm('Delete ' + ids.length + ' document' + (ids.length === 1 ? '' : 's') + ' permanently? This cannot be undone.')) return;
        var csrf = document.getElementById('bulkCsrf').value, done = 0, failed = [];
        del.disabled = true;
        ids.reduce(function (p, id) {
            return p.then(function () {
                var fd = new FormData(); fd.set('csrf_token', csrf); fd.set('_action', 'delete'); fd.set('id', id);
                return fetch('pdfs.php', { method: 'POST', headers: { 'X-Requested-With': 'XMLHttpRequest' }, body: fd })
                    .then(function (r) { return r.json(); })
                    .then(function (d) { if (d.success) done++; else failed.push(d.message || ('#' + id)); }, function () { failed.push('#' + id); })
                    .then(function () { del.innerHTML = 'Deleting ' + (done + failed.length) + '/' + ids.length + '…'; });
            });
        }, Promise.resolve()).then(function () {
            showToast(done + ' deleted' + (failed.length ? ', ' + failed.length + ' failed: ' + failed[0] : '.'), failed.length ? 'error' : 'success');
            setTimeout(function () { location.reload(); }, 900);
        });
    });
})();

// "Show in catalog" toggles the (then required) category field
document.querySelectorAll('select[data-toggles]').forEach(function (sel) {
    var target = document.querySelector(sel.getAttribute('data-toggles'));
    if (!target) return;
    sel.addEventListener('change', function () { target.style.display = this.value === '1' ? '' : 'none'; });
});
</script>
</body>
</html>
