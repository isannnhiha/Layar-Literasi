<?php
/**
 * Admin Dashboard (Figma: Dashboard Admin)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';
requireAdmin();

$db = getDB();

// Pastikan tabel pendukung tersedia
$db->exec("
    CREATE TABLE IF NOT EXISTS reading_progress (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        book_id INT NOT NULL,
        current_page INT NOT NULL DEFAULT 1,
        total_pages INT NOT NULL DEFAULT 1,
        percentage DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        last_read_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY unique_user_book_progress (user_id, book_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$db->exec("
    CREATE TABLE IF NOT EXISTS book_reviews (
        id INT AUTO_INCREMENT PRIMARY KEY,
        book_id INT NOT NULL,
        user_id INT NULL,
        reviewer_name VARCHAR(100) NOT NULL,
        rating TINYINT NOT NULL,
        comment TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_book_id (book_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Pastikan kolom format & status pada books tersedia
$bookCols = $db->query("SHOW COLUMNS FROM books")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('format', $bookCols, true)) {
    $db->exec("ALTER TABLE books ADD COLUMN format VARCHAR(30) NOT NULL DEFAULT 'PDF'");
}
if (!in_array('status', $bookCols, true)) {
    $db->exec("ALTER TABLE books ADD COLUMN status ENUM('active', 'inactive') NOT NULL DEFAULT 'active'");
}
$tierColInfo = $db->query("SHOW COLUMNS FROM books LIKE 'membership_tier'")->fetch();
if ($tierColInfo) {
    $tierType = strtolower((string)($tierColInfo['Type'] ?? ''));
    if (str_starts_with($tierType, 'enum(') && (!str_contains($tierType, "'reguler'") || !str_contains($tierType, "'vip'"))) {
        $db->exec("ALTER TABLE books MODIFY COLUMN membership_tier VARCHAR(20) NOT NULL DEFAULT 'reguler'");
        $db->exec("UPDATE books SET membership_tier = 'vip' WHERE LOWER(membership_tier) = 'premium'");
        $db->exec("UPDATE books SET membership_tier = 'reguler' WHERE LOWER(membership_tier) IN ('free', 'basic', '') OR membership_tier IS NULL");
    }
}

// Hapus ulasan dari dashboard jika diminta
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'delete_review') {
    verifyCsrfOrDie();
    $reviewId  = (int)($_POST['review_id'] ?? 0);
    $bookIdRef = (int)($_POST['book_id'] ?? 0);
    if ($reviewId > 0) {
        $db->prepare("DELETE FROM book_reviews WHERE id = ?")->execute([$reviewId]);
        if ($bookIdRef > 0) {
            $stmtAvg = $db->prepare("SELECT COALESCE(ROUND(AVG(rating), 1), 0.0) FROM book_reviews WHERE book_id = ?");
            $stmtAvg->execute([$bookIdRef]);
            $avgRating = (float)$stmtAvg->fetchColumn();
            $db->prepare("UPDATE books SET rating = ? WHERE id = ?")->execute([$avgRating, $bookIdRef]);
        }
        $_SESSION['flash_success'] = 'Ulasan pembaca berhasil dihapus.';
    }
    header('Location: ' . BASE_URL . '/admin/index.php');
    exit;
}

// 1. Statistik KPI (Sesuai Figma: Total Anggota, Total Koleksi, Pembaca Aktif, Pembaca VIP)
$totalAnggota  = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'member'")->fetchColumn();
$totalKoleksi  = (int)$db->query("SELECT COUNT(*) FROM books")->fetchColumn();
$pembacaAktif  = (int)$db->query("SELECT COUNT(DISTINCT user_id) FROM reading_progress")->fetchColumn();

$pembacaVip = 0;
try {
    $pembacaVip = (int)$db->query("
        SELECT COUNT(*) FROM users u
        JOIN memberships m ON u.membership_id = m.id
        WHERE u.role = 'member' AND LOWER(m.slug) = 'vip'
    ")->fetchColumn();
} catch (Throwable $e) {
    $pembacaVip = 0;
}
$pembacaReguler = max(0, $totalAnggota - $pembacaVip);
$denomAnggota   = max(1, $totalAnggota);
$pctReguler     = (int)round(($pembacaReguler / $denomAnggota) * 100);
$pctVip         = 100 - $pctReguler;

// 2. Data Grafik 7 Hari (Statistik Pembaca 7 hari: Sen..Min)
$dayNames = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
$dailyBars = [];
for ($i = 6; $i >= 0; $i--) {
    $dKey = date('Y-m-d', strtotime("-{$i} days"));
    $wIdx = (int)date('w', strtotime($dKey));
    $dailyBars[$dKey] = ['label' => $dayNames[$wIdx], 'count' => 0];
}
$rows7d = $db->query("
    SELECT DATE(last_read_at) AS d, COUNT(*) AS cnt
    FROM reading_progress
    WHERE last_read_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    GROUP BY DATE(last_read_at)
")->fetchAll();
foreach ($rows7d as $r7) {
    if (isset($dailyBars[$r7['d']])) {
        $dailyBars[$r7['d']]['count'] = (int)$r7['cnt'];
    }
}
$maxBar = max(1, max(array_column($dailyBars, 'count')));

// 3. Cek pembayaran pending untuk notifikasi cepat
$pendingPaymentsCount = 0;
try {
    $pendingPaymentsCount = (int)$db->query("SELECT COUNT(*) FROM payments WHERE status = 'pending'")->fetchColumn();
} catch (Throwable $e) {
    $pendingPaymentsCount = 0;
}

// 4. Tabel Inventaris ringkas di Dashboard (dengan search)
$search = trim($_GET['q'] ?? '');
$whereSql = "1=1";
$params = [];
if ($search !== '') {
    $whereSql = "(b.title LIKE ? OR c.name LIKE ? OR b.author LIKE ?)";
    $t = "%$search%";
    $params = [$t, $t, $t];
}

$stmtInv = $db->prepare("
    SELECT b.*, c.name AS category_name,
           (SELECT COUNT(*) FROM reading_progress rp WHERE rp.book_id = b.id) AS readers_count
    FROM books b
    LEFT JOIN categories c ON b.category_id = c.id
    WHERE {$whereSql}
    ORDER BY b.id ASC
    LIMIT 10
");
$stmtInv->execute($params);
$inventoryBooks = $stmtInv->fetchAll();

// 5. Ulasan Pembaca Terbaru
$recentReviews = $db->query("
    SELECT r.*, b.title AS book_title
    FROM book_reviews r
    JOIN books b ON r.book_id = b.id
    ORDER BY r.created_at DESC
    LIMIT 4
")->fetchAll();

$categories = $db->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll();

// 6. Perangkat Aktif Terbaru (Ringkasan Keamanan Single Active Device)
ensureDeviceSecurityTables($db);
$nowDeviceStr = date('Y-m-d H:i:s');
$stmtActiveDevCount = $db->prepare("SELECT COUNT(*) FROM user_devices WHERE expires_at > ?");
$stmtActiveDevCount->execute([$nowDeviceStr]);
$activeDevicesCount = (int)$stmtActiveDevCount->fetchColumn();

$stmtDashDevices = $db->prepare("
    SELECT ud.user_id, ud.device_name, ud.ip_address, ud.created_at, ud.last_activity, ud.expires_at,
           u.name AS user_name, u.email AS user_email, u.role AS user_role
    FROM user_devices ud
    JOIN users u ON ud.user_id = u.id
    WHERE ud.expires_at > ?
    ORDER BY ud.last_activity DESC
    LIMIT 5
");
$stmtDashDevices->execute([$nowDeviceStr]);
$dashActiveDevices = $stmtDashDevices->fetchAll();

$pageTitle = "Dashboard Admin";
$pageSubtitle = "";
$activeAdminNav = "dashboard";
require_once __DIR__ . '/includes/header.php';
?>

<?php if ($pendingPaymentsCount > 0): ?>
    <div class="alert alert-warning border-0 rounded-4 shadow-sm d-flex flex-wrap justify-content-between align-items-center gap-2 mb-0">
        <div>
            <i class="bi bi-hourglass-split me-2"></i>
            Terdapat <strong><?= $pendingPaymentsCount ?> transaksi membership</strong> yang menunggu verifikasi (ACC Admin).
        </div>
        <a href="<?= BASE_URL ?>/admin/membership.php" class="ll-btn-blue">Verifikasi Sekarang</a>
    </div>
<?php endif; ?>

<!-- 4 Kartu KPI (Sesuai Figma Dashboard Admin) -->
<div class="ll-kpi-grid">
    <a href="<?= BASE_URL ?>/admin/members.php" class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($totalAnggota, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Total Anggota</div>
    </a>
    <a href="<?= BASE_URL ?>/admin/books.php" class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($totalKoleksi, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Total Koleksi</div>
    </a>
    <a href="<?= BASE_URL ?>/admin/reports.php" class="ll-kpi-card">
        <div class="ll-kpi-value is-blue"><?= number_format($pembacaAktif, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Pembaca Aktif</div>
    </a>
    <a href="<?= BASE_URL ?>/admin/membership.php" class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($pembacaVip, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Pembaca VIP</div>
    </a>
</div>

<!-- Baris Grafik: Statistik Pembaca (7 hari) + Statistik Membership -->
<div class="ll-charts-row">
    <a href="<?= BASE_URL ?>/admin/reports.php" class="ll-panel text-decoration-none">
        <div class="d-flex justify-content-between align-items-center mb-3">
            <h2 class="ll-panel-title" style="font-size: 18px;">Statistik Pembaca (7 hari)</h2>
            <span style="font-size: 12px; color: var(--ll-mute);">Lihat Detail &rarr;</span>
        </div>
        <div class="ll-bars-wrap" style="height: 150px;">
            <?php foreach ($dailyBars as $dbBar):
                $hPx = $dbBar['count'] > 0 ? max(22, (int)round(($dbBar['count'] / $maxBar) * 110)) : 14;
            ?>
                <div class="ll-bar-col">
                    <div class="ll-bar-rect" style="height: <?= $hPx ?>px; max-width: 38px;" title="<?= $dbBar['count'] ?> sesi"></div>
                    <span class="ll-bar-label"><?= e($dbBar['label']) ?></span>
                </div>
            <?php endforeach; ?>
        </div>
    </a>

    <a href="<?= BASE_URL ?>/admin/membership.php" class="ll-panel text-decoration-none d-flex flex-column justify-content-center">
        <h2 class="ll-panel-title mb-3" style="font-size: 18px;">Statistik Membership</h2>
        <div class="ll-stacked-bar mb-3">
            <div class="ll-stacked-reguler" style="width: <?= $pctReguler ?>%;"></div>
            <div class="ll-stacked-vip" style="width: <?= $pctVip ?>%;"></div>
        </div>
        <div class="text-center" style="font-size: 13px; color: var(--ll-mute);">
            Reguler <?= $pctReguler ?>% &nbsp;&middot;&nbsp; VIP <?= $pctVip ?>%
        </div>
    </a>
</div>

<!-- Panel Inventaris di Dashboard (Sesuai Figma Dashboard Admin) -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <h2 class="ll-panel-title">Inventaris</h2>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <form method="GET" class="d-flex align-items-center gap-2">
                <input type="text" name="q" class="ll-search-input" placeholder="Cari judul atau kategori..." value="<?= e($search) ?>">
                <?php if ($search !== ''): ?>
                    <a href="<?= BASE_URL ?>/admin/index.php" class="ll-btn-soft">Reset</a>
                <?php endif; ?>
            </form>
            <button type="button" class="ll-btn-blue" data-bs-toggle="modal" data-bs-target="#modalDashAddBook">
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
                <?php if (empty($inventoryBooks)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-4 text-muted">Belum ada buku yang cocok.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($inventoryBooks as $bk):
                        $code   = sprintf('B-%03d', (int)$bk['id']);
                        $format = $bk['format'] ?? (!empty($bk['pdf_file']) ? 'PDF' : 'E-book');
                        $tierRaw = strtolower(trim((string)($bk['membership_tier'] ?? 'reguler')));
                        $tier    = in_array($tierRaw, ['vip', 'premium'], true) ? 'vip' : 'reguler';
                        $status = strtolower(trim((string)($bk['status'] ?? 'active')));
                        $readers = max((int)($bk['readers_count'] ?? 0), (int)($bk['views_count'] ?? 0));
                    ?>
                    <tr>
                        <td><?= e($code) ?></td>
                        <td class="fw-bold"><?= e($bk['title']) ?></td>
                        <td><?= e($bk['category_name'] ?? '-') ?></td>
                        <td><?= e($format) ?></td>
                        <td><span class="<?= $tier === 'vip' ? 'll-text-warn' : '' ?>"><?= $tier === 'vip' ? 'VIP' : 'Reguler' ?></span></td>
                        <td><?= number_format($readers, 0, ',', '.') ?></td>
                        <td>
                            <span class="<?= $status === 'active' ? 'll-text-ok' : 'll-text-warn' ?>">
                                <?= $status === 'active' ? 'Aktif' : 'Nonaktif' ?>
                            </span>
                        </td>
                        <td class="text-end text-nowrap">
                            <a href="<?= BASE_URL ?>/admin/books.php?q=<?= urlencode($bk['title']) ?>" class="ll-action-link">Edit</a>
                            <form action="<?= BASE_URL ?>/admin/books.php" method="POST" class="d-inline">
                                <?= getCsrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="book_id" value="<?= (int)$bk['id'] ?>">
                                <button type="button" class="ll-action-link danger btn-confirm-delete" data-name="<?= e($bk['title']) ?>">Hapus</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="ll-table-footer d-flex justify-content-between align-items-center">
        <span>Menampilkan <?= count($inventoryBooks) ?> koleksi terbaru</span>
        <a href="<?= BASE_URL ?>/admin/books.php" class="ll-action-link">Kelola Semua Inventaris &rarr;</a>
    </div>
</div>

<!-- Panel Perangkat Aktif (Single Active Device Security) -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <div>
            <h2 class="ll-panel-title" style="font-size: 18px;">Keamanan Perangkat Aktif</h2>
            <small style="color: var(--ll-mute);">1 akun hanya diizinkan aktif pada 1 perangkat secara bersamaan.</small>
        </div>
        <div class="d-flex align-items-center gap-2">
            <span class="ll-pill ll-pill-neutral"><?= number_format($activeDevicesCount, 0, ',', '.') ?> aktif</span>
            <a href="<?= BASE_URL ?>/admin/devices.php" class="ll-action-link">Kelola Perangkat &rarr;</a>
        </div>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>Pengguna</th>
                    <th>Perangkat / Browser</th>
                    <th>IP Terakhir</th>
                    <th>Aktivitas Terakhir</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($dashActiveDevices)): ?>
                    <tr>
                        <td colspan="5" class="text-center py-4 text-muted">Belum ada sesi perangkat aktif.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($dashActiveDevices as $dDev): ?>
                        <tr>
                            <td>
                                <div class="fw-bold small"><?= e($dDev['user_name']) ?></div>
                                <small class="text-muted"><?= e($dDev['user_email']) ?></small>
                            </td>
                            <td><span class="small fw-semibold"><?= e($dDev['device_name']) ?></span></td>
                            <td><code><?= e($dDev['ip_address']) ?></code></td>
                            <td><span class="small"><?= formatDateTime($dDev['last_activity']) ?></span></td>
                            <td class="text-end">
                                <form action="<?= BASE_URL ?>/admin/devices.php" method="POST" class="d-inline">
                                    <?= getCsrfField() ?>
                                    <input type="hidden" name="action" value="reset_device">
                                    <input type="hidden" name="user_id" value="<?= (int)$dDev['user_id'] ?>">
                                    <input type="hidden" name="reason" value="Reset cepat dari Dashboard Admin">
                                    <button type="button" class="ll-action-link danger btn-confirm-delete" data-name="sesi perangkat <?= e($dDev['user_name']) ?>">Reset</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- Panel Moderasi Ulasan Pembaca -->
<?php if (!empty($recentReviews)): ?>
<div class="ll-panel">
    <div class="ll-panel-header">
        <h2 class="ll-panel-title" style="font-size: 18px;">Ulasan Pembaca Terbaru</h2>
        <span class="ll-pill ll-pill-neutral"><?= count($recentReviews) ?> ulasan</span>
    </div>
    <div class="row g-3">
        <?php foreach ($recentReviews as $rev): ?>
            <div class="col-md-6">
                <div class="p-3 rounded-3 border" style="background: var(--ll-bg); border-color: var(--ll-line) !important;">
                    <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                        <div>
                            <strong class="small"><?= e($rev['reviewer_name']) ?></strong>
                            <span class="text-warning ms-2 small">
                                <?php for ($i = 1; $i <= 5; $i++): ?>
                                    <i class="bi <?= $i <= (int)$rev['rating'] ? 'bi-star-fill' : 'bi-star' ?>"></i>
                                <?php endfor; ?>
                            </span>
                        </div>
                        <form method="POST" class="d-inline">
                            <?= getCsrfField() ?>
                            <input type="hidden" name="action" value="delete_review">
                            <input type="hidden" name="review_id" value="<?= (int)$rev['id'] ?>">
                            <input type="hidden" name="book_id" value="<?= (int)$rev['book_id'] ?>">
                            <button type="button" class="ll-action-link danger btn-confirm-delete" data-name="ulasan ini">Hapus</button>
                        </form>
                    </div>
                    <div class="small fw-semibold mb-1" style="color: var(--ll-blue);"><?= e($rev['book_title']) ?></div>
                    <p class="small mb-0" style="color: var(--ll-mute);"><?= e($rev['comment']) ?></p>
                </div>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<?php endif; ?>

<!-- MODAL TAMBAH BUKU LANGSUNG DARI DASHBOARD -->
<div class="modal fade" id="modalDashAddBook" tabindex="-1" aria-hidden="true">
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
                        <label class="form-label small fw-semibold">Cover Buku (.JPG / .PNG)</label>
                        <input type="file" name="cover_image" class="form-control" accept=".jpg,.jpeg,.png,.webp">
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">File E-Book (.PDF)</label>
                        <input type="file" name="pdf_file" class="form-control" accept="application/pdf,.pdf">
                    </div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-8">
                        <label class="form-label small fw-semibold">Judul Buku <span class="text-danger">*</span></label>
                        <input type="text" name="title" class="form-control" required>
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
                        <input type="text" name="author" class="form-control" required>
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
                        <label class="form-label small fw-semibold">Akses Paket</label>
                        <select name="membership_tier" class="form-select">
                            <option value="reguler">Reguler</option>
                            <option value="vip">VIP</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Status</label>
                        <select name="status" class="form-select">
                            <option value="active">Aktif</option>
                            <option value="inactive">Nonaktif</option>
                        </select>
                    </div>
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

<?php require_once __DIR__ . '/includes/footer.php'; ?>
