<?php
/**
 * Admin Book Inventory Management (Figma: Inventaris)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';
requireAdmin();

$db = getDB();

// Pastikan kolom pendukung di tabel books tersedia
$bookColumns = $db->query("SHOW COLUMNS FROM books")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('pdf_file', $bookColumns, true)) {
    $db->exec("ALTER TABLE books ADD COLUMN pdf_file VARCHAR(255) NULL");
    $bookColumns[] = 'pdf_file';
}
if (!in_array('pdf_url', $bookColumns, true)) {
    $db->exec("ALTER TABLE books ADD COLUMN pdf_url VARCHAR(500) NULL");
    $bookColumns[] = 'pdf_url';
}
if (!in_array('format', $bookColumns, true)) {
    $db->exec("ALTER TABLE books ADD COLUMN format VARCHAR(30) NOT NULL DEFAULT 'PDF'");
    $bookColumns[] = 'format';
}
if (!in_array('status', $bookColumns, true)) {
    $db->exec("ALTER TABLE books ADD COLUMN status ENUM('active', 'inactive') NOT NULL DEFAULT 'active'");
    $bookColumns[] = 'status';
}

// Pastikan default kolom rating adalah 0.0 (bukan 4.8) agar buku baru mulai dari rating 0.0
$ratingColInfo = $db->query("SHOW COLUMNS FROM books LIKE 'rating'")->fetch();
if ($ratingColInfo && (string)($ratingColInfo['Default'] ?? '') === '4.8') {
    $db->exec("ALTER TABLE books MODIFY COLUMN rating DECIMAL(2,1) NOT NULL DEFAULT 0.0");
}

// Pastikan kolom membership_tier mendukung nilai 'reguler' dan 'vip' (migrasi dari enum lama free/basic/premium)
$tierColInfo = $db->query("SHOW COLUMNS FROM books LIKE 'membership_tier'")->fetch();
if (!$tierColInfo) {
    $db->exec("ALTER TABLE books ADD COLUMN membership_tier VARCHAR(20) NOT NULL DEFAULT 'reguler'");
    $bookColumns[] = 'membership_tier';
} else {
    $tierType = strtolower((string)($tierColInfo['Type'] ?? ''));
    if (str_starts_with($tierType, 'enum(') && (!str_contains($tierType, "'reguler'") || !str_contains($tierType, "'vip'"))) {
        $db->exec("ALTER TABLE books MODIFY COLUMN membership_tier VARCHAR(20) NOT NULL DEFAULT 'reguler'");
        $db->exec("UPDATE books SET membership_tier = 'vip' WHERE LOWER(membership_tier) = 'premium'");
        $db->exec("UPDATE books SET membership_tier = 'reguler' WHERE LOWER(membership_tier) IN ('free', 'basic', '') OR membership_tier IS NULL");
    }
}

$yearCol = null;
foreach (['publication_year', 'year', 'tahun_terbit', 'published_year'] as $col) {
    if (in_array($col, $bookColumns, true)) {
        $yearCol = $col;
        break;
    }
}

$descCol = null;
foreach (['description', 'synopsis', 'summary'] as $col) {
    if (in_array($col, $bookColumns, true)) {
        $descCol = $col;
        break;
    }
}
$hasPagesCol = in_array('pages', $bookColumns, true);

$rootDir = realpath(__DIR__ . '/..');
$uploadDir = $rootDir . '/uploads/covers';
$pdfUploadDir = $rootDir . '/uploads/pdfs';
if (!is_dir($uploadDir)) @mkdir($uploadDir, 0777, true);
if (!is_dir($pdfUploadDir)) @mkdir($pdfUploadDir, 0777, true);

function handleCoverUpload(array $file, string $targetDir): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'filename' => null];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Gagal mengunggah file gambar (kode error: ' . $file['error'] . ').'];
    }
    if ($file['size'] > 5 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Ukuran file cover maksimal 5MB.'];
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
        return ['ok' => false, 'error' => 'Format gambar harus JPG, JPEG, PNG, atau WEBP.'];
    }
    $safeName = 'cover_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
    $destination = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $safeName;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        return ['ok' => false, 'error' => 'Tidak dapat menyimpan file cover ke folder server.'];
    }
    return ['ok' => true, 'filename' => $safeName];
}

function handlePdfUpload(array $file, string $targetDir): array
{
    if (!isset($file['error']) || $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => true, 'filename' => null];
    }
    if ($file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'error' => 'Gagal mengunggah file PDF (kode error: ' . $file['error'] . ').'];
    }
    if ($file['size'] > 30 * 1024 * 1024) {
        return ['ok' => false, 'error' => 'Ukuran file PDF maksimal 30MB.'];
    }
    $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
    if ($ext !== 'pdf') {
        return ['ok' => false, 'error' => 'Format e-book bacaan wajib berupa file .PDF'];
    }
    $safeName = 'ebook_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.pdf';
    $destination = rtrim($targetDir, '/\\') . DIRECTORY_SEPARATOR . $safeName;
    if (!move_uploaded_file($file['tmp_name'], $destination)) {
        return ['ok' => false, 'error' => 'Tidak dapat menyimpan file PDF ke folder uploads/pdfs/.'];
    }
    return ['ok' => true, 'filename' => $safeName];
}

// Proses Form POST (Create, Update, Delete)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $title       = trim($_POST['title'] ?? '');
            $author      = trim($_POST['author'] ?? '');
            $categoryId  = (int)($_POST['category_id'] ?? 0);
            $isbn        = trim($_POST['isbn'] ?? '');
            $publisher   = trim($_POST['publisher'] ?? '');
            $pubYear     = (int)($_POST['publication_year'] ?? date('Y'));
            $pages       = max(1, (int)($_POST['pages'] ?? 100));
            $format      = in_array($_POST['format'] ?? '', ['PDF', 'E-book', 'Audiobook'], true) ? $_POST['format'] : 'PDF';
            $tierInput   = strtolower(trim((string)($_POST['membership_tier'] ?? 'reguler')));
            $tier        = in_array($tierInput, ['reguler', 'vip'], true) ? $tierInput : 'reguler';
            $status      = in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
            $pdfUrl      = trim($_POST['pdf_url'] ?? '');
            $description = trim($_POST['description'] ?? '');

            if ($title === '' || $author === '' || $categoryId <= 0) {
                throw new RuntimeException('Judul buku, penulis, dan kategori wajib diisi.');
            }

            $uploadCover = handleCoverUpload($_FILES['cover_image'] ?? [], $uploadDir);
            if (!$uploadCover['ok']) throw new RuntimeException($uploadCover['error']);

            $uploadPdf = handlePdfUpload($_FILES['pdf_file'] ?? [], $pdfUploadDir);
            if (!$uploadPdf['ok']) throw new RuntimeException($uploadPdf['error']);

            $data = [
                'category_id'     => $categoryId,
                'title'           => $title,
                'author'          => $author,
                'isbn'            => $isbn !== '' ? $isbn : null,
                'publisher'       => $publisher !== '' ? $publisher : 'Penerbit Umum',
                'format'          => $format,
                'membership_tier' => $tier,
                'status'          => $status,
                'cover_image'     => $uploadCover['filename'] ?: 'default-book.png',
                'pdf_file'        => $uploadPdf['filename'],
                'pdf_url'         => $pdfUrl !== '' ? $pdfUrl : null,
            ];

            if (in_array('slug', $bookColumns, true)) {
                $data['slug'] = slugify($title) . '-' . rand(100, 999);
            }
            if ($yearCol !== null) {
                $data[$yearCol] = $pubYear > 0 ? $pubYear : (int)date('Y');
            }
            if ($hasPagesCol) {
                $data['pages'] = $pages;
            }
            if ($descCol !== null) {
                $data[$descCol] = $description;
            }
            if (in_array('rating', $bookColumns, true)) {
                $data['rating'] = 0.0;
            }

            $fields = array_keys($data);
            $placeholders = array_fill(0, count($fields), '?');
            $stmt = $db->prepare("INSERT INTO books (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")");
            $stmt->execute(array_values($data));

            $_SESSION['flash_success'] = 'Buku baru "' . $title . '" berhasil ditambahkan ke inventaris!';
        } elseif ($action === 'update') {
            $id          = (int)($_POST['book_id'] ?? 0);
            $title       = trim($_POST['title'] ?? '');
            $author      = trim($_POST['author'] ?? '');
            $categoryId  = (int)($_POST['category_id'] ?? 0);
            $isbn        = trim($_POST['isbn'] ?? '');
            $publisher   = trim($_POST['publisher'] ?? '');
            $pubYear     = (int)($_POST['publication_year'] ?? date('Y'));
            $pages       = max(1, (int)($_POST['pages'] ?? 100));
            $format      = in_array($_POST['format'] ?? '', ['PDF', 'E-book', 'Audiobook'], true) ? $_POST['format'] : 'PDF';
            $tierInput   = strtolower(trim((string)($_POST['membership_tier'] ?? 'reguler')));
            $tier        = in_array($tierInput, ['reguler', 'vip'], true) ? $tierInput : 'reguler';
            $status      = in_array($_POST['status'] ?? '', ['active', 'inactive'], true) ? $_POST['status'] : 'active';
            $pdfUrl      = trim($_POST['pdf_url'] ?? '');
            $description = trim($_POST['description'] ?? '');

            if ($id <= 0 || $title === '' || $author === '' || $categoryId <= 0) {
                throw new RuntimeException('Data buku tidak lengkap.');
            }

            $stmtOld = $db->prepare("SELECT cover_image, pdf_file FROM books WHERE id = ?");
            $stmtOld->execute([$id]);
            $oldRow   = $stmtOld->fetch();
            $oldCover = $oldRow['cover_image'] ?? null;
            $oldPdf   = $oldRow['pdf_file'] ?? null;

            $uploadCover = handleCoverUpload($_FILES['cover_image'] ?? [], $uploadDir);
            if (!$uploadCover['ok']) throw new RuntimeException($uploadCover['error']);

            $uploadPdf = handlePdfUpload($_FILES['pdf_file'] ?? [], $pdfUploadDir);
            if (!$uploadPdf['ok']) throw new RuntimeException($uploadPdf['error']);

            $finalCover = $uploadCover['filename'] ?? $oldCover;
            $finalPdf   = $uploadPdf['filename'] ?? $oldPdf;

            $updateData = [
                'category_id'     => $categoryId,
                'title'           => $title,
                'author'          => $author,
                'isbn'            => $isbn !== '' ? $isbn : null,
                'publisher'       => $publisher !== '' ? $publisher : 'Penerbit Umum',
                'format'          => $format,
                'membership_tier' => $tier,
                'status'          => $status,
                'cover_image'     => $finalCover,
                'pdf_file'        => $finalPdf,
                'pdf_url'         => $pdfUrl !== '' ? $pdfUrl : null,
            ];

            if ($yearCol !== null) {
                $updateData[$yearCol] = $pubYear > 0 ? $pubYear : (int)date('Y');
            }
            if ($hasPagesCol) {
                $updateData['pages'] = $pages;
            }
            if ($descCol !== null) {
                $updateData[$descCol] = $description;
            }

            $setClauses = [];
            foreach (array_keys($updateData) as $col) {
                $setClauses[] = "{$col} = ?";
            }
            $params = array_values($updateData);
            $params[] = $id;

            $db->prepare("UPDATE books SET " . implode(', ', $setClauses) . " WHERE id = ?")->execute($params);

            if ($uploadCover['filename'] && $oldCover && $oldCover !== $uploadCover['filename'] && $oldCover !== 'default-book.png') {
                $oldPath = rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . basename($oldCover);
                if (is_file($oldPath)) @unlink($oldPath);
            }
            if ($uploadPdf['filename'] && $oldPdf && $oldPdf !== $uploadPdf['filename']) {
                $oldPdfPath = rtrim($pdfUploadDir, '/\\') . DIRECTORY_SEPARATOR . basename($oldPdf);
                if (is_file($oldPdfPath)) @unlink($oldPdfPath);
            }

            $_SESSION['flash_success'] = 'Perubahan buku "' . $title . '" berhasil disimpan!';
        } elseif ($action === 'delete') {
            $id = (int)($_POST['book_id'] ?? 0);
            if ($id > 0) {
                $stmtOld = $db->prepare("SELECT cover_image, pdf_file FROM books WHERE id = ?");
                $stmtOld->execute([$id]);
                $oldRow   = $stmtOld->fetch();
                $oldCover = $oldRow['cover_image'] ?? null;
                $oldPdf   = $oldRow['pdf_file'] ?? null;

                $db->prepare("DELETE FROM books WHERE id = ?")->execute([$id]);

                if ($oldCover && $oldCover !== 'default-book.png') {
                    $oldPath = rtrim($uploadDir, '/\\') . DIRECTORY_SEPARATOR . basename($oldCover);
                    if (is_file($oldPath)) @unlink($oldPath);
                }
                if ($oldPdf) {
                    $oldPdfPath = rtrim($pdfUploadDir, '/\\') . DIRECTORY_SEPARATOR . basename($oldPdf);
                    if (is_file($oldPdfPath)) @unlink($oldPdfPath);
                }
                $_SESSION['flash_success'] = 'Buku berhasil dihapus dari inventaris.';
            }
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
    }

    header('Location: ' . BASE_URL . '/admin/books.php');
    exit;
}

// Ambil paket membership dari DB agar label dropdown selalu sinkron
$tierPlans = [];
try {
    $tierPlans = $db->query("SELECT name, slug FROM memberships ORDER BY price ASC")->fetchAll();
} catch (Throwable $e) {
    $tierPlans = [];
}

// KPI Inventaris
$totalKoleksi   = (int)$db->query("SELECT COUNT(*) FROM books")->fetchColumn();
$koleksiVip     = (int)$db->query("SELECT COUNT(*) FROM books WHERE LOWER(membership_tier) IN ('vip', 'premium')")->fetchColumn();
$koleksiReguler = $totalKoleksi - $koleksiVip;
$pembacaAktif   = (int)$db->query("SELECT COUNT(DISTINCT user_id) FROM reading_progress")->fetchColumn();

// Filter & Pencarian
$categories = $db->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll();
$search     = trim($_GET['q'] ?? '');
$catFilter  = (int)($_GET['cat'] ?? 0);
$tierFilter = strtolower(trim($_GET['tier'] ?? ''));

$where  = ["1=1"];
$params = [];
if ($search !== '') {
    $where[] = "(b.title LIKE ? OR b.author LIKE ? OR b.isbn LIKE ? OR c.name LIKE ?)";
    $term = "%$search%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}
if ($catFilter > 0) {
    $where[] = "b.category_id = ?";
    $params[] = $catFilter;
}
if ($tierFilter === 'vip') {
    $where[] = "LOWER(b.membership_tier) IN ('vip', 'premium')";
} elseif ($tierFilter === 'reguler') {
    $where[] = "LOWER(COALESCE(b.membership_tier, '')) NOT IN ('vip', 'premium')";
}

$stmtBooks = $db->prepare("
    SELECT b.*, c.name AS category_name,
           (SELECT COUNT(*) FROM reading_progress rp WHERE rp.book_id = b.id) AS readers_count
    FROM books b
    LEFT JOIN categories c ON b.category_id = c.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY b.id ASC
");
$stmtBooks->execute($params);
$books = $stmtBooks->fetchAll();

$pageTitle = "Inventaris";
$pageSubtitle = "Kelola buku, format, dan tingkat akses (Reguler/VIP).";
$activeAdminNav = "inventaris";
require_once __DIR__ . '/includes/header.php';
?>

<!-- 4 Kartu KPI (Sesuai Figma Inventaris) -->
<div class="ll-kpi-grid">
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($totalKoleksi, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Total Koleksi</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($koleksiReguler, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Koleksi Reguler</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value is-blue"><?= number_format($pembacaAktif, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Pembaca Aktif</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($koleksiVip, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Koleksi VIP</div>
    </div>
</div>

<!-- Daftar Buku -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <h2 class="ll-panel-title">Daftar Buku</h2>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <form action="<?= BASE_URL ?>/admin/books.php" method="GET" class="d-flex flex-wrap align-items-center gap-2">
                <input type="text" name="q" class="ll-search-input" placeholder="Cari judul atau kategori..." value="<?= e($search) ?>">
                <select name="cat" class="ll-select-input" onchange="this.form.submit()">
                    <option value="">Semua Kategori</option>
                    <?php foreach ($categories as $c): ?>
                        <option value="<?= (int)$c['id'] ?>" <?= $catFilter === (int)$c['id'] ? 'selected' : '' ?>><?= e($c['name']) ?></option>
                    <?php endforeach; ?>
                </select>
                <select name="tier" class="ll-select-input" onchange="this.form.submit()">
                    <option value="">Semua Akses</option>
                    <option value="reguler" <?= $tierFilter === 'reguler' ? 'selected' : '' ?>>Reguler</option>
                    <option value="vip" <?= $tierFilter === 'vip' ? 'selected' : '' ?>>VIP</option>
                </select>
                <?php if ($search !== '' || $catFilter > 0 || $tierFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/admin/books.php" class="ll-btn-soft">Reset</a>
                <?php endif; ?>
            </form>

            <a href="<?= BASE_URL ?>/admin/categories.php" class="ll-btn-soft">
                <i class="bi bi-tags"></i> Kategori
            </a>

            <button type="button" class="ll-btn-blue" data-bs-toggle="modal" data-bs-target="#modalAddBook">
                <i class="bi bi-plus-lg"></i> Tambah Buku
            </button>
        </div>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>ID Buku</th>
                    <th>Judul</th>
                    <th>Kategori</th>
                    <th>Format</th>
                    <th>Akses</th>
                    <th>Pembaca</th>
                    <th>Status</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($books)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-5 text-muted">Belum ada data buku yang ditemukan.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($books as $book):
                        $bookCode   = sprintf('B-%03d', (int)$book['id']);
                        $bookYear   = $yearCol ? ($book[$yearCol] ?? '') : '';
                        $bookPages  = $hasPagesCol ? ($book['pages'] ?? '') : '';
                        $bookDesc   = $descCol ? ($book[$descCol] ?? '') : '';
                        $bookFormat = $book['format'] ?? (!empty($book['pdf_file']) ? 'PDF' : 'E-book');
                        $bookTier   = strtolower(trim((string)($book['membership_tier'] ?? 'reguler')));
                        $bookTier   = in_array($bookTier, ['vip', 'premium'], true) ? 'vip' : 'reguler';
                        $bookStatus = strtolower(trim((string)($book['status'] ?? 'active')));
                        $readersNum = max((int)($book['readers_count'] ?? 0), (int)($book['views_count'] ?? 0));
                        $hasPdf     = !empty($book['pdf_file']) || !empty($book['pdf_url']);
                    ?>
                    <tr>
                        <td><?= e($bookCode) ?></td>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <img src="<?= getBookCoverUrl($book['cover_image']) ?>" alt="<?= e($book['title']) ?>" style="width: 32px; height: 44px; object-fit: cover; border-radius: 5px; border: 1px solid var(--ll-line); flex-shrink: 0;">
                                <div>
                                    <div class="fw-bold" style="color: var(--ll-ink);"><?= e($book['title']) ?></div>
                                    <small style="color: var(--ll-mute);"><?= e($book['author']) ?></small>
                                </div>
                            </div>
                        </td>
                        <td><?= e($book['category_name'] ?? '-') ?></td>
                        <td><?= e($bookFormat) ?></td>
                        <td>
                            <span class="<?= $bookTier === 'vip' ? 'll-text-warn' : '' ?>">
                                <?= $bookTier === 'vip' ? 'VIP' : 'Reguler' ?>
                            </span>
                        </td>
                        <td><?= number_format($readersNum, 0, ',', '.') ?></td>
                        <td>
                            <?php if ($bookStatus === 'active'): ?>
                                <span class="ll-text-ok">Aktif</span>
                            <?php else: ?>
                                <span class="ll-text-warn">Nonaktif</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if ($hasPdf): ?>
                                <a href="<?= BASE_URL ?>/read.php?id=<?= (int)$book['id'] ?>" target="_blank" class="ll-action-link" title="Baca PDF">Baca</a>
                            <?php endif; ?>

                            <button type="button"
                                    class="ll-action-link btn-edit-book"
                                    data-bs-toggle="modal"
                                    data-bs-target="#modalEditBook"
                                    data-id="<?= (int)$book['id'] ?>"
                                    data-title="<?= e($book['title']) ?>"
                                    data-author="<?= e($book['author']) ?>"
                                    data-category="<?= (int)$book['category_id'] ?>"
                                    data-isbn="<?= e($book['isbn'] ?? '') ?>"
                                    data-publisher="<?= e($book['publisher'] ?? '') ?>"
                                    data-year="<?= e((string)$bookYear) ?>"
                                    data-pages="<?= e((string)$bookPages) ?>"
                                    data-description="<?= e((string)$bookDesc) ?>"
                                    data-format="<?= e($bookFormat) ?>"
                                    data-tier="<?= e($bookTier) ?>"
                                    data-status="<?= e($bookStatus) ?>"
                                    data-pdf="<?= e($book['pdf_file'] ?? '') ?>"
                                    data-pdf-url="<?= e($book['pdf_url'] ?? '') ?>"
                                    data-cover="<?= e(getBookCoverUrl($book['cover_image'])) ?>">
                                Edit
                            </button>

                            <form action="<?= BASE_URL ?>/admin/books.php" method="POST" class="d-inline">
                                <?= getCsrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="book_id" value="<?= (int)$book['id'] ?>">
                                <button type="button" class="ll-action-link danger btn-confirm-delete" data-name="<?= e($book['title']) ?>">Hapus</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="ll-table-footer">
        Menampilkan <?= count($books) ?> buku dari <?= number_format($totalKoleksi, 0, ',', '.') ?> koleksi
    </div>
</div>

<!-- MODAL EDIT BUKU -->
<div class="modal fade" id="modalEditBook" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form action="<?= BASE_URL ?>/admin/books.php" method="POST" enctype="multipart/form-data" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="book_id" id="editBookId">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold">Edit Buku, Cover & File PDF</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <div class="d-flex align-items-center gap-3 p-3 bg-light rounded-3 h-100 border">
                            <img id="editCoverPreview" src="" alt="Preview Cover" style="width: 56px; height: 76px; object-fit: cover; border-radius: 6px; border: 1px solid #cbd5e1;">
                            <div class="flex-grow-1 overflow-hidden">
                                <label class="form-label small fw-bold mb-1">Cover Buku (.JPG / .PNG)</label>
                                <input type="file" name="cover_image" id="editCoverInput" class="form-control form-control-sm" accept=".jpg,.jpeg,.png,.webp">
                                <small class="text-muted d-block mt-1" style="font-size: 0.72rem;">Kosongkan jika tidak diganti.</small>
                            </div>
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="p-3 bg-light rounded-3 h-100 border">
                            <label class="form-label small fw-bold mb-1"><i class="bi bi-file-earmark-pdf-fill text-danger me-1"></i> File E-Book (.PDF)</label>
                            <input type="file" name="pdf_file" id="editPdfInput" class="form-control form-control-sm" accept="application/pdf,.pdf">
                            <small id="editPdfStatus" class="d-block mt-1 text-muted" style="font-size: 0.75rem;">Belum ada file PDF.</small>
                        </div>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-8">
                        <label class="form-label small fw-semibold">Judul Buku <span class="text-danger">*</span></label>
                        <input type="text" name="title" id="editTitle" class="form-control" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Format</label>
                        <select name="format" id="editFormat" class="form-select">
                            <option value="PDF">PDF</option>
                            <option value="E-book">E-book</option>
                            <option value="Audiobook">Audiobook</option>
                        </select>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Penulis <span class="text-danger">*</span></label>
                        <input type="text" name="author" id="editAuthor" class="form-control" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Kategori <span class="text-danger">*</span></label>
                        <select name="category_id" id="editCategory" class="form-select" required>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>"><?= e($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Penerbit</label>
                        <input type="text" name="publisher" id="editPublisher" class="form-control">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">ISBN</label>
                        <input type="text" name="isbn" id="editIsbn" class="form-control">
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Tahun</label>
                        <input type="number" name="publication_year" id="editYear" class="form-control" min="1900" max="2099">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Halaman</label>
                        <input type="number" name="pages" id="editPages" class="form-control" min="1">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Akses Paket</label>
                        <select name="membership_tier" id="editTier" class="form-select">
                            <option value="reguler">Reguler</option>
                            <option value="vip">VIP</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Status</label>
                        <select name="status" id="editStatus" class="form-select">
                            <option value="active">Aktif</option>
                            <option value="inactive">Nonaktif</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold">URL PDF Eksternal (Opsional)</label>
                    <input type="url" name="pdf_url" id="editPdfUrl" class="form-control" placeholder="https://...">
                </div>

                <div class="mb-0">
                    <label class="form-label small fw-semibold">Sinopsis & Ringkasan</label>
                    <textarea name="description" id="editDescription" class="form-control" rows="3"></textarea>
                </div>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL TAMBAH BUKU BARU -->
<div class="modal fade" id="modalAddBook" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form action="<?= BASE_URL ?>/admin/books.php" method="POST" enctype="multipart/form-data" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="create">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold">Tambah Buku Baru</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Upload Cover Buku (.JPG / .PNG)</label>
                        <input type="file" name="cover_image" class="form-control" accept=".jpg,.jpeg,.png,.webp">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold"><i class="bi bi-file-earmark-pdf-fill text-danger me-1"></i> Upload File E-Book (.PDF)</label>
                        <input type="file" name="pdf_file" class="form-control" accept="application/pdf,.pdf">
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-8">
                        <label class="form-label small fw-semibold">Judul Buku <span class="text-danger">*</span></label>
                        <input type="text" name="title" class="form-control" placeholder="Contoh: Laut Bercerita" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Format</label>
                        <select name="format" class="form-select">
                            <option value="PDF">PDF</option>
                            <option value="E-book">E-book</option>
                            <option value="Audiobook">Audiobook</option>
                        </select>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Penulis <span class="text-danger">*</span></label>
                        <input type="text" name="author" class="form-control" placeholder="Nama Penulis" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Kategori <span class="text-danger">*</span></label>
                        <select name="category_id" class="form-select" required>
                            <option value="">-- Pilih Kategori --</option>
                            <?php foreach ($categories as $cat): ?>
                                <option value="<?= (int)$cat['id'] ?>"><?= e($cat['name']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Penerbit</label>
                        <input type="text" name="publisher" class="form-control">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">ISBN</label>
                        <input type="text" name="isbn" class="form-control">
                    </div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Tahun</label>
                        <input type="number" name="publication_year" class="form-control" value="<?= date('Y') ?>" min="1900" max="2099">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Halaman</label>
                        <input type="number" name="pages" class="form-control" value="200" min="1">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Akses Paket</label>
                        <select name="membership_tier" class="form-select">
                            <option value="reguler">Reguler</option>
                            <option value="vip">VIP</option>
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small fw-semibold">Status</label>
                        <select name="status" class="form-select">
                            <option value="active">Aktif</option>
                            <option value="inactive">Nonaktif</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold">URL PDF Eksternal (Opsional)</label>
                    <input type="url" name="pdf_url" class="form-control" placeholder="https://...">
                </div>

                <div class="mb-0">
                    <label class="form-label small fw-semibold">Sinopsis Singkat</label>
                    <textarea name="description" class="form-control" rows="2"></textarea>
                </div>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Buku</button>
            </div>
        </form>
    </div>
</div>

<?php
$extraJs = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', () => {
    const editPreview = document.getElementById('editCoverPreview');
    const editInput   = document.getElementById('editCoverInput');
    const editPdf     = document.getElementById('editPdfInput');
    const editPdfSt   = document.getElementById('editPdfStatus');

    document.querySelectorAll('.btn-edit-book').forEach(btn => {
        btn.addEventListener('click', () => {
            document.getElementById('editBookId').value      = btn.dataset.id;
            document.getElementById('editTitle').value       = btn.dataset.title;
            document.getElementById('editAuthor').value      = btn.dataset.author;
            document.getElementById('editCategory').value    = btn.dataset.category;
            document.getElementById('editPublisher').value   = btn.dataset.publisher;
            document.getElementById('editIsbn').value        = btn.dataset.isbn;
            document.getElementById('editYear').value        = btn.dataset.year || '';
            document.getElementById('editPages').value       = btn.dataset.pages || '';
            document.getElementById('editDescription').value = btn.dataset.description || '';
            document.getElementById('editFormat').value      = btn.dataset.format || 'PDF';
            document.getElementById('editTier').value        = btn.dataset.tier || 'reguler';
            document.getElementById('editStatus').value      = btn.dataset.status || 'active';
            document.getElementById('editPdfUrl').value      = btn.dataset.pdfUrl || '';
            editPreview.src = btn.dataset.cover;
            if (editInput) editInput.value = '';
            if (editPdf) editPdf.value = '';
            if (editPdfSt) {
                editPdfSt.innerHTML = btn.dataset.pdf
                    ? `<span class="text-success fw-semibold"><i class="bi bi-check-circle-fill"></i> Terpasang:</span> ${btn.dataset.pdf}`
                    : `<span class="text-secondary">Belum ada file PDF terpasang.</span>`;
            }
        });
    });

    editInput?.addEventListener('change', (e) => {
        const file = e.target.files[0];
        if (file) editPreview.src = URL.createObjectURL(file);
    });
});
</script>
HTML;
require_once __DIR__ . '/includes/footer.php';
?>
