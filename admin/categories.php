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

$user       = $auth->currentUser();
$categoryMgr = new Category();
$siteName   = getSetting('site_name', $config['site_name']);
$error      = '';
$errorField = '';
$success    = '';
$postAction = '';

/** Which modal field a Category error message belongs to. */
function categoryErrorField(string $msg): string
{
    return preg_match('/parent|subcategor|own sub/i', $msg) ? 'parent_id' : (preg_match('/name/i', $msg) ? 'name' : '');
}

if (isPost()) {
    verifyCsrf();
    $isAjax     = strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest';
    $postAction = (string)post('_action');

    if ($postAction === 'create') {
        $name     = trim((string)post('name'));
        $parentId = post('parent_id') !== '' ? (int)post('parent_id') : null;

        $result = $categoryMgr->create($name, $parentId);
        if ($result['success']) {
            AuditLog::log(AuditLog::ACTION_CATEGORY_CREATED, $user['id'], 'category', $result['id'], ['name' => $name, 'parent_id' => $parentId]);
            $success = $parentId ? 'Subcategory created.' : 'Category created.';
        } else {
            $error = $result['error'];
            $errorField = categoryErrorField($error);
        }
    } elseif ($postAction === 'update') {
        $id       = (int)post('id');
        $name     = trim((string)post('name'));
        $parentId = post('parent_id') !== '' ? (int)post('parent_id') : null;

        $result = $categoryMgr->update($id, $name, $parentId);
        if ($result['success']) {
            AuditLog::log(AuditLog::ACTION_CATEGORY_UPDATED, $user['id'], 'category', $id, ['name' => $name, 'parent_id' => $parentId]);
            $success = 'Category updated.';
        } else {
            $error = $result['error'];
            $errorField = categoryErrorField($error);
        }
    } elseif ($postAction === 'delete') {
        $id = (int)post('id');
        $result = $categoryMgr->delete($id);
        if ($result['success']) {
            AuditLog::log(AuditLog::ACTION_CATEGORY_DELETED, $user['id'], 'category', $id);
            $success = 'Category deleted.';
        } else {
            $error = $result['error'];
        }
    } else {
        $error = 'Unknown request — please reload the page and try again.';
    }

    if ($isAjax) {
        header('Content-Type: application/json');
        $resp = ['success' => !$error, 'message' => $error ?: $success, 'reload' => !$error];
        if ($error && $errorField) $resp['errors'] = [$errorField => $error];
        echo json_encode($resp);
        exit;
    }
    // Non-AJAX: re-open the modal with what the user typed
    if ($error && in_array($postAction, ['create', 'update'], true)) {
        formKeep(true);
    }
}

$tree    = $categoryMgr->getTree();
$parents = $categoryMgr->getParents();
$totalCats = 0;
foreach ($tree as $p) $totalCats += 1 + count($p['children']);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <?php require ROOT . '/admin/partials/head-meta.php'; ?>
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Categories — <?= e($siteName) ?></title>
    <link rel="stylesheet" href="../<?= asset('assets/css/admin.css') ?>">
    <script src="../<?= asset('assets/js/admin-validate.js') ?>" defer></script>
    <script src="../<?= asset('assets/js/admin-ajax.js') ?>" defer></script>
    <style>
        .cat-tree { list-style: none; }
        .cat-tree > li + li { border-top: 1px solid var(--border); }
        .cat-row {
            display: flex; align-items: center; justify-content: space-between;
            gap: .75rem; padding: .625rem 1.25rem; min-height: 52px;
            transition: background-color var(--dur-fast);
        }
        .cat-row:hover { background: #fafbfc; }
        .cat-row.is-parent .cat-title { font-weight: 600; color: var(--text); }
        .cat-name { display: flex; align-items: center; gap: .625rem; min-width: 0; }
        .cat-name svg { color: var(--text-faint); }
        .cat-row.is-parent .cat-name > svg { color: var(--primary); }
        .cat-title { font-size: .875rem; color: var(--text-secondary); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .cat-count { font-size: .75rem; color: var(--text-muted); font-weight: 400; white-space: nowrap; }
        .cat-children { list-style: none; border-top: 1px solid var(--border-soft); background: var(--bg-secondary); }
        .cat-children .cat-row { padding-left: 3.25rem; min-height: 44px; }
        .cat-children li + li { border-top: 1px solid var(--border-soft); }
        .cat-actions { display: flex; gap: .125rem; flex-shrink: 0; align-items: center; }
        .cat-actions form { display: inline-flex; }
        .cat-actions .btn-group { gap: .125rem; }
        @media (max-width: 640px) {
            .cat-row { padding: .625rem 1rem; }
            .cat-children .cat-row { padding-left: 2rem; }
            .cat-count { display: none; }
        }
    </style>
</head>
<body class="admin-layout">

<?php require ROOT . '/admin/partials/sidebar.php'; ?>

<div class="admin-main">
    <?php require ROOT . '/admin/partials/topbar.php'; ?>

    <div class="admin-content">
        <?= pageHeader(
            'Categories',
            'Organize the public catalog into parent categories and subcategories.',
            '<button type="button" class="btn btn-primary" onclick="openCategoryModal()">' . icon('plus', 16) . 'Add category</button>'
        ) ?>

        <?php if ($error && !$errorField): ?><?= alertBox('error', $error) ?><?php endif; ?>
        <?php if ($success): ?><?= alertBox('success', $success) ?><?php endif; ?>

        <div class="card">
            <?php if (empty($tree)): ?>
            <div class="cat-empty empty-state">
                <span class="empty-icon"><?= icon('folder', 22) ?></span>
                <h3>No categories yet</h3>
                <p>Create a parent category to start organizing the catalog. Documents shown in the catalog need a category.</p>
                <button type="button" class="btn btn-primary" onclick="openCategoryModal()"><?= icon('plus', 16) ?>Add category</button>
            </div>
            <?php else: ?>
            <div class="card-header">
                <h2 class="card-title">All categories</h2>
                <span class="text-muted"><?= $totalCats ?> total</span>
            </div>
            <ul class="cat-tree">
                <?php foreach ($tree as $parent): $pDocs = $categoryMgr->countDocuments($parent['id']); ?>
                <li>
                    <div class="cat-row is-parent">
                        <div class="cat-name">
                            <?= icon('folder', 18) ?>
                            <span class="cat-title"><?= e($parent['name']) ?></span>
                            <span class="cat-count"><?= count($parent['children']) ?> subcategor<?= count($parent['children']) === 1 ? 'y' : 'ies' ?> · <?= $pDocs ?> doc<?= $pDocs === 1 ? '' : 's' ?></span>
                        </div>
                        <div class="cat-actions"><div class="btn-group">
                            <button type="button" class="btn btn-sm btn-ghost" onclick='openCategoryModal({"parent_id": <?= (int)$parent["id"] ?>})' title="Add a subcategory"><?= icon('plus', 15) ?><span class="hide-sm">Subcategory</span></button>
                            <button type="button" class="btn btn-icon" title="Edit" aria-label="Edit <?= e($parent['name']) ?>" onclick='openCategoryModal(<?= e(json_encode(["id" => (int)$parent["id"], "name" => $parent["name"], "parent_id" => null], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>)'><?= icon('pencil', 16) ?></button>
                            <form method="POST" data-ajax onsubmit="return confirm('Delete this category?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="_action" value="delete">
                                <input type="hidden" name="id" value="<?= (int)$parent['id'] ?>">
                                <button type="submit" class="btn btn-icon danger btn-danger" title="Delete" aria-label="Delete <?= e($parent['name']) ?>"><?= icon('trash', 16) ?></button>
                            </form>
                        </div></div>
                    </div>
                    <?php if (!empty($parent['children'])): ?>
                    <ul class="cat-children">
                        <?php foreach ($parent['children'] as $child): $cDocs = $categoryMgr->countDocuments($child['id']); ?>
                        <li>
                            <div class="cat-row">
                                <div class="cat-name">
                                    <?= icon('chevron-right', 14) ?>
                                    <span class="cat-title"><?= e($child['name']) ?></span>
                                    <span class="cat-count"><?= $cDocs ?> doc<?= $cDocs === 1 ? '' : 's' ?></span>
                                </div>
                                <div class="cat-actions"><div class="btn-group">
                                    <button type="button" class="btn btn-icon" title="Edit" aria-label="Edit <?= e($child['name']) ?>" onclick='openCategoryModal(<?= e(json_encode(["id" => (int)$child["id"], "name" => $child["name"], "parent_id" => (int)$child["parent_id"]], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)) ?>)'><?= icon('pencil', 16) ?></button>
                                    <form method="POST" data-ajax onsubmit="return confirm('Delete this subcategory?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="_action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int)$child['id'] ?>">
                                        <button type="submit" class="btn btn-icon danger btn-danger" title="Delete" aria-label="Delete <?= e($child['name']) ?>"><?= icon('trash', 16) ?></button>
                                    </form>
                                </div></div>
                            </div>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                    <?php endif; ?>
                </li>
                <?php endforeach; ?>
            </ul>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Add/Edit Category Modal -->
<div class="modal" id="categoryModal" role="dialog" aria-modal="true" aria-labelledby="categoryModalTitle">
    <div class="modal-backdrop" onclick="closeCategoryModal()"></div>
    <div class="modal-dialog">
        <div class="modal-header">
            <div><h3 id="categoryModalTitle">Add category</h3><p id="categoryModalSub">Top-level categories group related subcategories.</p></div>
            <button type="button" class="modal-close" aria-label="Close" onclick="closeCategoryModal()">&times;</button>
        </div>
        <form method="POST" data-ajax id="categoryForm">
            <?= csrfField() ?>
            <input type="hidden" name="_action" id="cat_form_action" value="create">
            <input type="hidden" name="id" id="cat_id" value="">
            <div class="modal-body">
                <div class="form-group">
                    <label class="form-label" for="cat_name">Name<?= reqMark() ?></label>
                    <input type="text" name="name" id="cat_name" class="form-control" required maxlength="150" data-counter autocomplete="off" placeholder="e.g. Annual reports">
                </div>
                <div class="form-group">
                    <label class="form-label" for="cat_parent_id">Parent category</label>
                    <select name="parent_id" id="cat_parent_id" class="form-control">
                        <option value="">None — top-level category</option>
                        <?php foreach ($parents as $p): ?>
                        <option value="<?= (int)$p['id'] ?>"><?= e($p['name']) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <small class="form-hint">Two levels are supported: parent categories and their subcategories.</small>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline" onclick="closeCategoryModal()">Cancel</button>
                <button type="submit" class="btn btn-primary">Save category</button>
            </div>
        </form>
    </div>
</div>

<script>
function openCategoryModal(data) {
    data = data || {};
    var form = document.getElementById('categoryForm');
    if (window.AdminValidate) AdminValidate.clear(form);
    document.getElementById('categoryModalTitle').textContent = data.id ? 'Edit category' : (data.parent_id ? 'Add subcategory' : 'Add category');
    document.getElementById('categoryModalSub').textContent = data.id ? 'Rename it or move it under another parent.' : (data.parent_id ? 'Subcategories appear under their parent in the catalog.' : 'Top-level categories group related subcategories.');
    document.getElementById('cat_form_action').value = data.id ? 'update' : 'create';
    document.getElementById('cat_id').value = data.id || '';
    var name = document.getElementById('cat_name');
    name.value = data.name || '';
    name.dispatchEvent(new Event('input', { bubbles: true })); // refresh the counter
    document.getElementById('cat_parent_id').value = data.parent_id || '';
    document.getElementById('categoryModal').classList.add('open');
    setTimeout(function () { name.focus(); }, 50);
    if (data.serverError && window.AdminValidate) {
        var errs = {}; errs[data.serverField || 'name'] = data.serverError;
        setTimeout(function () { AdminValidate.applyServerErrors(form, errs); }, 60);
    }
}
function closeCategoryModal() {
    document.getElementById('categoryModal').classList.remove('open');
    var form = document.getElementById('categoryForm');
    form.reset();
    if (window.AdminValidate) AdminValidate.clear(form);
}
if (new URLSearchParams(location.search).get('new') === '1') document.addEventListener('DOMContentLoaded', function () { openCategoryModal(); });
<?php if (formKeeping()): ?>
// A non-AJAX save failed: re-open the dialog with what was typed
document.addEventListener('DOMContentLoaded', function () {
    openCategoryModal(<?= json_encode([
        'id'          => $postAction === 'update' ? (int)post('id') : null,
        'name'        => (string)old('name'),
        'parent_id'   => old('parent_id') !== '' ? (int)old('parent_id') : null,
        'serverError' => $error,
        'serverField' => $errorField ?: 'name',
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>);
});
<?php endif; ?>
</script>

</body>
</html>
