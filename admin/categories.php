<?php
/**
 * Admin Category Management (CRUD - Figma Sidebar Design)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';
requireAdmin();

$db = getDB();

$cols = [];
try {
    $cols = $db->query("SHOW COLUMNS FROM categories")->fetchAll(PDO::FETCH_COLUMN);
} catch (Throwable $e) {
    $cols = ['id', 'name', 'slug'];
}

function makeCategorySlug(string $name): string
{
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $name), '-'));
    return $slug !== '' ? $slug : 'kategori-' . rand(100, 999);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $name        = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $icon        = trim($_POST['icon'] ?? 'bi-tag');

            if ($name === '') {
                throw new RuntimeException('Nama kategori wajib diisi.');
            }

            $slug = makeCategorySlug($name);
            $stmtCheck = $db->prepare("SELECT COUNT(*) FROM categories WHERE slug = ? OR LOWER(name) = LOWER(?)");
            $stmtCheck->execute([$slug, $name]);
            if ((int)$stmtCheck->fetchColumn() > 0) {
                $slug .= '-' . rand(10, 99);
            }

            $data = ['name' => $name];
            if (in_array('slug', $cols, true)) $data['slug'] = $slug;
            if (in_array('description', $cols, true)) $data['description'] = $description !== '' ? $description : null;
            if (in_array('icon', $cols, true)) $data['icon'] = $icon !== '' ? $icon : 'bi-tag';

            $fields = array_keys($data);
            $placeholders = array_fill(0, count($fields), '?');
            $db->prepare("INSERT INTO categories (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")")->execute(array_values($data));

            $_SESSION['flash_success'] = 'Kategori "' . $name . '" berhasil ditambahkan!';
        } elseif ($action === 'update') {
            $id          = (int)($_POST['category_id'] ?? 0);
            $name        = trim($_POST['name'] ?? '');
            $description = trim($_POST['description'] ?? '');
            $icon        = trim($_POST['icon'] ?? 'bi-tag');

            if ($id <= 0 || $name === '') {
                throw new RuntimeException('Data kategori tidak valid.');
            }

            $updates = ['name = ?'];
            $params  = [$name];
            if (in_array('slug', $cols, true)) {
                $updates[] = 'slug = ?';
                $params[] = makeCategorySlug($name);
            }
            if (in_array('description', $cols, true)) {
                $updates[] = 'description = ?';
                $params[] = $description !== '' ? $description : null;
            }
            if (in_array('icon', $cols, true)) {
                $updates[] = 'icon = ?';
                $params[] = $icon !== '' ? $icon : 'bi-tag';
            }

            $params[] = $id;
            $db->prepare("UPDATE categories SET " . implode(', ', $updates) . " WHERE id = ?")->execute($params);

            $_SESSION['flash_success'] = 'Kategori "' . $name . '" berhasil diperbarui!';
        } elseif ($action === 'delete') {
            $id = (int)($_POST['category_id'] ?? 0);
            if ($id > 0) {
                $stmtCount = $db->prepare("SELECT COUNT(*) FROM books WHERE category_id = ?");
                $stmtCount->execute([$id]);
                $bookCount = (int)$stmtCount->fetchColumn();
                if ($bookCount > 0) {
                    throw new RuntimeException("Kategori tidak bisa dihapus karena masih dipakai oleh {$bookCount} buku.");
                }
                $db->prepare("DELETE FROM categories WHERE id = ?")->execute([$id]);
                $_SESSION['flash_success'] = 'Kategori berhasil dihapus.';
            }
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
    }

    header('Location: ' . BASE_URL . '/admin/categories.php');
    exit;
}

$categories = $db->query("
    SELECT c.*, COUNT(b.id) AS total_books
    FROM categories c
    LEFT JOIN books b ON c.id = b.category_id
    GROUP BY c.id
    ORDER BY c.name ASC
")->fetchAll();

$pageTitle = "Kategori Buku";
$pageSubtitle = "Kelola kategori koleksi buku perpustakaan.";
$activeAdminNav = "inventaris";
require_once __DIR__ . '/includes/header.php';
?>

<div class="ll-panel">
    <div class="ll-panel-header">
        <div>
            <h2 class="ll-panel-title">Daftar Kategori</h2>
            <small style="color: var(--ll-mute);">Tambah atau edit kategori yang tampil di halaman Inventaris dan Katalog.</small>
        </div>

        <div class="d-flex gap-2">
            <a href="<?= BASE_URL ?>/admin/books.php" class="ll-btn-soft">
                <i class="bi bi-arrow-left"></i> Kembali ke Inventaris
            </a>
            <button type="button" class="ll-btn-blue" data-bs-toggle="modal" data-bs-target="#modalAddCategory">
                <i class="bi bi-plus-lg"></i> Tambah Kategori
            </button>
        </div>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>Nama Kategori</th>
                    <?php if (in_array('slug', $cols, true)): ?><th>Slug</th><?php endif; ?>
                    <?php if (in_array('description', $cols, true)): ?><th>Deskripsi</th><?php endif; ?>
                    <th>Jumlah Buku</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($categories)): ?>
                    <tr>
                        <td colspan="5" class="text-center py-5 text-muted">Belum ada kategori buku.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($categories as $cat):
                        $bookCount = (int)($cat['total_books'] ?? 0);
                    ?>
                    <tr>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <span class="ll-pill ll-pill-neutral">
                                    <i class="bi <?= e($cat['icon'] ?? 'bi-tag') ?>"></i>
                                </span>
                                <span class="fw-bold"><?= e($cat['name']) ?></span>
                            </div>
                        </td>
                        <?php if (in_array('slug', $cols, true)): ?>
                            <td><code><?= e($cat['slug'] ?? '') ?></code></td>
                        <?php endif; ?>
                        <?php if (in_array('description', $cols, true)): ?>
                            <td style="color: var(--ll-mute);"><?= e($cat['description'] ?? '-') ?></td>
                        <?php endif; ?>
                        <td><span class="ll-pill ll-pill-neutral"><?= $bookCount ?> buku</span></td>
                        <td class="text-end text-nowrap">
                            <button type="button"
                                    class="ll-action-link btn-edit-category"
                                    data-bs-toggle="modal"
                                    data-bs-target="#modalEditCategory"
                                    data-id="<?= (int)$cat['id'] ?>"
                                    data-name="<?= e($cat['name']) ?>"
                                    data-description="<?= e($cat['description'] ?? '') ?>"
                                    data-icon="<?= e($cat['icon'] ?? 'bi-tag') ?>">
                                Edit
                            </button>

                            <form action="<?= BASE_URL ?>/admin/categories.php" method="POST" class="d-inline">
                                <?= getCsrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="category_id" value="<?= (int)$cat['id'] ?>">
                                <button type="button"
                                        class="ll-action-link danger btn-confirm-delete"
                                        data-name="<?= e($cat['name']) ?>"
                                        <?= $bookCount > 0 ? 'disabled style="opacity:0.4;cursor:not-allowed;" title="Masih ada buku di kategori ini"' : '' ?>>
                                    Hapus
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL TAMBAH KATEGORI -->
<div class="modal fade" id="modalAddCategory" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= BASE_URL ?>/admin/categories.php" method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="create">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold">Tambah Kategori Baru</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Nama Kategori <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" placeholder="Contoh: Bisnis & Finansial" required>
                </div>
                <?php if (in_array('icon', $cols, true)): ?>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Kelas Ikon Bootstrap</label>
                        <input type="text" name="icon" class="form-control" value="bi-tag" placeholder="Contoh: bi-laptop">
                    </div>
                <?php endif; ?>
                <?php if (in_array('description', $cols, true)): ?>
                    <div class="mb-0">
                        <label class="form-label small fw-semibold">Deskripsi Singkat</label>
                        <textarea name="description" class="form-control" rows="2"></textarea>
                    </div>
                <?php endif; ?>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Kategori</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL EDIT KATEGORI -->
<div class="modal fade" id="modalEditCategory" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= BASE_URL ?>/admin/categories.php" method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="category_id" id="editCategoryId">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold">Edit Kategori</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Nama Kategori <span class="text-danger">*</span></label>
                    <input type="text" name="name" id="editCategoryName" class="form-control" required>
                </div>
                <?php if (in_array('icon', $cols, true)): ?>
                    <div class="mb-3">
                        <label class="form-label small fw-semibold">Kelas Ikon Bootstrap</label>
                        <input type="text" name="icon" id="editCategoryIcon" class="form-control">
                    </div>
                <?php endif; ?>
                <?php if (in_array('description', $cols, true)): ?>
                    <div class="mb-0">
                        <label class="form-label small fw-semibold">Deskripsi Singkat</label>
                        <textarea name="description" id="editCategoryDesc" class="form-control" rows="2"></textarea>
                    </div>
                <?php endif; ?>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<?php
$extraJs = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.btn-edit-category').forEach(btn => {
        btn.addEventListener('click', () => {
            document.getElementById('editCategoryId').value   = btn.dataset.id;
            document.getElementById('editCategoryName').value = btn.dataset.name;
            const descEl = document.getElementById('editCategoryDesc');
            const iconEl = document.getElementById('editCategoryIcon');
            if (descEl) descEl.value = btn.dataset.description || '';
            if (iconEl) iconEl.value = btn.dataset.icon || 'bi-tag';
        });
    });
});
</script>
HTML;
require_once __DIR__ . '/includes/footer.php';
?>
