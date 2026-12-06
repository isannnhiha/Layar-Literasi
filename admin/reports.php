<?php
/**
 * Admin Reading Activity & Reports (Figma: Aktivitas Baca — Admin)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';
requireAdmin();

$db = getDB();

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

// Proses Input / Edit / Hapus Progres Baca lewat web
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_progress') {
            $userId      = (int)($_POST['user_id'] ?? 0);
            $bookId      = (int)($_POST['book_id'] ?? 0);
            $currentPage = max(1, (int)($_POST['current_page'] ?? 1));
            $totalPages  = max(1, (int)($_POST['total_pages'] ?? 1));
            if ($currentPage > $totalPages) {
                $currentPage = $totalPages;
            }
            $percentage = min(100.0, round(($currentPage / $totalPages) * 100, 2));

            if ($userId <= 0 || $bookId <= 0) {
                throw new RuntimeException('Pilih anggota dan buku terlebih dahulu.');
            }

            $stmt = $db->prepare("
                INSERT INTO reading_progress (user_id, book_id, current_page, total_pages, percentage, last_read_at)
                VALUES (?, ?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE
                    current_page = VALUES(current_page),
                    total_pages  = VALUES(total_pages),
                    percentage   = VALUES(percentage),
                    last_read_at = NOW()
            ");
            $stmt->execute([$userId, $bookId, $currentPage, $totalPages, $percentage]);
            $_SESSION['flash_success'] = "Progres baca berhasil disimpan ({$percentage}%).";
        } elseif ($action === 'delete_progress') {
            $id = (int)($_POST['progress_id'] ?? 0);
            if ($id > 0) {
                $db->prepare("DELETE FROM reading_progress WHERE id = ?")->execute([$id]);
                $_SESSION['flash_success'] = 'Catatan aktivitas baca berhasil dihapus.';
            }
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
    }

    header('Location: ' . BASE_URL . '/admin/reports.php');
    exit;
}

// 1. KPI Aktivitas Baca
$pembacaAktif    = (int)$db->query("SELECT COUNT(DISTINCT user_id) FROM reading_progress")->fetchColumn();
$sedangDibaca    = (int)$db->query("SELECT COUNT(*) FROM reading_progress WHERE percentage < 100")->fetchColumn();
$selesaiBulanIni = (int)$db->query("SELECT COUNT(*) FROM reading_progress WHERE percentage >= 100 AND MONTH(last_read_at) = MONTH(CURDATE()) AND YEAR(last_read_at) = YEAR(CURDATE())")->fetchColumn();
$totalSesi       = (int)$db->query("SELECT COUNT(*) FROM reading_progress")->fetchColumn();
$avgProgress     = (float)$db->query("SELECT COALESCE(ROUND(AVG(percentage), 0), 0) FROM reading_progress")->fetchColumn();

// 2. Data Grafik 7 Hari Terakhir
$dayNames = ['Min', 'Sen', 'Sel', 'Rab', 'Kam', 'Jum', 'Sab'];
$dailyCounts = [];
for ($i = 6; $i >= 0; $i--) {
    $dKey = date('Y-m-d', strtotime("-{$i} days"));
    $wIdx = (int)date('w', strtotime($dKey));
    $dailyCounts[$dKey] = [
        'label' => $dayNames[$wIdx],
        'count' => 0,
        'is_today' => ($i === 0),
    ];
}
$rows7d = $db->query("
    SELECT DATE(last_read_at) AS d, COUNT(*) AS cnt
    FROM reading_progress
    WHERE last_read_at >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)
    GROUP BY DATE(last_read_at)
")->fetchAll();
foreach ($rows7d as $r7) {
    if (isset($dailyCounts[$r7['d']])) {
        $dailyCounts[$r7['d']]['count'] = (int)$r7['cnt'];
    }
}
$maxDayCount = max(1, max(array_column($dailyCounts, 'count')));
$rangeStartLabel = date('d M', strtotime('-6 days'));
$rangeEndLabel   = date('d M Y');

// 3. Aktivitas Terbaru (Join users & books)
$bookCols = $db->query("SHOW COLUMNS FROM books")->fetchAll(PDO::FETCH_COLUMN);
$hasFormatCol = in_array('format', $bookCols, true);

$activities = $db->query("
    SELECT rp.*, u.name AS user_name, b.title AS book_title, b.membership_tier,
           " . ($hasFormatCol ? "COALESCE(b.format, 'PDF')" : "'PDF'") . " AS book_format
    FROM reading_progress rp
    JOIN users u ON rp.user_id = u.id
    JOIN books b ON rp.book_id = b.id
    ORDER BY rp.last_read_at DESC
    LIMIT 30
")->fetchAll();

// 4. Top 10 Buku Paling Sering Dibaca
$mostReadBooks = $db->query("
    SELECT b.id, b.title, b.author, b.membership_tier, b.views_count, c.name AS category_name,
           COUNT(rp.id) AS total_pembaca,
           COALESCE(ROUND(AVG(rp.percentage), 0), 0) AS avg_progress
    FROM books b
    LEFT JOIN categories c ON b.category_id = c.id
    LEFT JOIN reading_progress rp ON b.id = rp.book_id
    GROUP BY b.id
    ORDER BY total_pembaca DESC, b.views_count DESC, avg_progress DESC
    LIMIT 10
")->fetchAll();

$membersDropdown = $db->query("SELECT id, name, email FROM users WHERE role = 'member' ORDER BY name ASC")->fetchAll();
$booksDropdown   = $db->query("SELECT id, title, pages FROM books ORDER BY title ASC")->fetchAll();

$pageTitle = "Aktivitas Baca";
$pageSubtitle = "Pantau progres dan kebiasaan membaca anggota.";
$activeAdminNav = "reading";
$adminHeaderActions = '<button type="button" onclick="window.print()" class="ll-btn-soft no-print"><i class="bi bi-printer"></i> Cetak</button>';
require_once __DIR__ . '/includes/header.php';
?>

<!-- 4 Kartu KPI (Sesuai Figma Aktivitas Baca) -->
<div class="ll-kpi-grid">
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($pembacaAktif, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Pembaca Aktif</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value is-blue"><?= number_format($sedangDibaca, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Sedang Dibaca</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($selesaiBulanIni, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Selesai Bulan Ini</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($avgProgress, 0) ?>%</div>
        <div class="ll-kpi-label">Rata-rata Progres (<?= $totalSesi ?> sesi)</div>
    </div>
</div>

<!-- Grafik Aktivitas 7 Hari Terakhir (Sesuai Figma) -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <h2 class="ll-panel-title">Aktivitas 7 Hari Terakhir</h2>
        <span style="font-size: 12px; color: var(--ll-mute);"><?= e($rangeStartLabel) ?> – <?= e($rangeEndLabel) ?> · sesi membaca</span>
    </div>

    <div class="ll-bars-wrap">
        <?php foreach ($dailyCounts as $dc):
            $heightPx = $dc['count'] > 0 ? max(16, (int)round(($dc['count'] / $maxDayCount) * 110)) : 8;
        ?>
            <div class="ll-bar-col">
                <span class="ll-bar-val"><?= $dc['count'] ?></span>
                <div class="ll-bar-rect <?= $dc['is_today'] ? 'is-highlight' : '' ?>" style="height: <?= $heightPx ?>px;"></div>
                <span class="ll-bar-label"><?= e($dc['label']) ?></span>
            </div>
        <?php endforeach; ?>
    </div>
</div>

<!-- Tabel Aktivitas Terbaru + Input/Edit Lewat Web -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <div>
            <h2 class="ll-panel-title">Aktivitas Terbaru</h2>
            <small style="color: var(--ll-mute);"><?= date('d F Y') ?></small>
        </div>

        <button type="button" class="ll-btn-blue no-print" id="btnAddProgress" data-bs-toggle="modal" data-bs-target="#modalProgress">
            <i class="bi bi-plus-lg"></i> Catat Aktivitas
        </button>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>Anggota</th>
                    <th>Buku</th>
                    <th>Format</th>
                    <th>Progres</th>
                    <th>Terakhir Baca</th>
                    <th>Status</th>
                    <th class="text-end no-print">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($activities)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">Belum ada aktivitas pembacaan yang tercatat.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($activities as $act):
                        $pct = (float)$act['percentage'];
                        $isDone = ($pct >= 100);
                        $dateFmt = $act['last_read_at'] ? date('d M Y', strtotime((string)$act['last_read_at'])) : '-';
                    ?>
                    <tr>
                        <td class="fw-bold"><?= e($act['user_name']) ?></td>
                        <td><?= e($act['book_title']) ?></td>
                        <td><?= e($act['book_format']) ?></td>
                        <td>
                            <span class="fw-semibold" style="color: var(--ll-blue);"><?= number_format($pct, 0) ?>%</span>
                            <small class="d-block" style="color: var(--ll-mute); font-size: 11px;">Hal. <?= (int)$act['current_page'] ?>/<?= (int)$act['total_pages'] ?></small>
                        </td>
                        <td><?= e($dateFmt) ?></td>
                        <td>
                            <?php if ($isDone): ?>
                                <span class="ll-pill ll-pill-ok">Selesai</span>
                            <?php else: ?>
                                <span class="ll-pill ll-pill-ok">Membaca</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap no-print">
                            <button type="button"
                                    class="ll-action-link btn-edit-progress"
                                    data-bs-toggle="modal"
                                    data-bs-target="#modalProgress"
                                    data-user-id="<?= (int)$act['user_id'] ?>"
                                    data-book-id="<?= (int)$act['book_id'] ?>"
                                    data-current="<?= (int)$act['current_page'] ?>"
                                    data-total="<?= (int)$act['total_pages'] ?>">
                                Edit
                            </button>
                            <form method="POST" class="d-inline">
                                <?= getCsrfField() ?>
                                <input type="hidden" name="action" value="delete_progress">
                                <input type="hidden" name="progress_id" value="<?= (int)$act['id'] ?>">
                                <button type="button" class="ll-action-link danger btn-confirm-delete" data-name="aktivitas <?= e($act['user_name']) ?>">Hapus</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="ll-table-footer">
        Menampilkan <?= count($activities) ?> aktivitas terbaru
    </div>
</div>

<!-- Top 10 Buku Paling Sering Dibaca -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <h2 class="ll-panel-title">Top 10 Buku Paling Sering Dibaca</h2>
        <span class="ll-pill ll-pill-neutral">Rekap Katalog</span>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>#</th>
                    <th>Judul Buku</th>
                    <th>Kategori</th>
                    <th>Akses</th>
                    <th>Total Dilihat</th>
                    <th>Rata-rata Selesai</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($mostReadBooks as $idx => $mb):
                    $tier = strtolower(trim((string)($mb['membership_tier'] ?? 'reguler')));
                ?>
                <tr>
                    <td class="fw-bold">#<?= $idx + 1 ?></td>
                    <td>
                        <div class="fw-bold"><?= e($mb['title']) ?></div>
                        <small style="color: var(--ll-mute);"><?= e($mb['author']) ?></small>
                    </td>
                    <td><?= e($mb['category_name'] ?? '-') ?></td>
                    <td><span class="<?= $tier === 'vip' ? 'll-text-warn' : '' ?>"><?= $tier === 'vip' ? 'VIP' : 'Reguler' ?></span></td>
                    <td><?= number_format(max((int)$mb['views_count'], (int)$mb['total_pembaca']), 0, ',', '.') ?></td>
                    <td class="fw-semibold" style="color: var(--ll-blue);"><?= (int)$mb['avg_progress'] ?>%</td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- MODAL INPUT / EDIT AKTIVITAS BACA -->
<div class="modal fade" id="modalProgress" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="save_progress">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold" id="modalProgressTitle">Catat / Edit Aktivitas Baca</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Anggota <span class="text-danger">*</span></label>
                    <select name="user_id" id="progUserSelect" class="form-select" required>
                        <option value="">-- Pilih Anggota --</option>
                        <?php foreach ($membersDropdown as $md): ?>
                            <option value="<?= (int)$md['id'] ?>"><?= e($md['name']) ?> (<?= e($md['email']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Buku <span class="text-danger">*</span></label>
                    <select name="book_id" id="progBookSelect" class="form-select" required>
                        <option value="">-- Pilih Buku --</option>
                        <?php foreach ($booksDropdown as $bd): ?>
                            <option value="<?= (int)$bd['id'] ?>" data-pages="<?= (int)$bd['pages'] ?>"><?= e($bd['title']) ?> (<?= (int)$bd['pages'] ?> hal.)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="row g-2">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Halaman Saat Ini</label>
                        <input type="number" name="current_page" id="progCurrentInput" class="form-control" min="1" value="1" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Total Halaman</label>
                        <input type="number" name="total_pages" id="progTotalInput" class="form-control" min="1" value="100" required>
                    </div>
                </div>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Progres</button>
            </div>
        </form>
    </div>
</div>

<?php
$extraJs = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', () => {
    const titleEl  = document.getElementById('modalProgressTitle');
    const userSel  = document.getElementById('progUserSelect');
    const bookSel  = document.getElementById('progBookSelect');
    const curInp   = document.getElementById('progCurrentInput');
    const totInp   = document.getElementById('progTotalInput');

    bookSel?.addEventListener('change', () => {
        const opt = bookSel.options[bookSel.selectedIndex];
        if (opt && opt.dataset.pages && parseInt(opt.dataset.pages, 10) > 0) {
            totInp.value = opt.dataset.pages;
        }
    });

    document.getElementById('btnAddProgress')?.addEventListener('click', () => {
        titleEl.textContent = 'Catat Aktivitas Baca Baru';
        userSel.value = '';
        bookSel.value = '';
        curInp.value  = '1';
        totInp.value  = '100';
    });

    document.querySelectorAll('.btn-edit-progress').forEach(btn => {
        btn.addEventListener('click', () => {
            titleEl.textContent = 'Edit Progres Membaca';
            userSel.value = btn.dataset.userId;
            bookSel.value = btn.dataset.bookId;
            curInp.value  = btn.dataset.current;
            totInp.value  = btn.dataset.total;
        });
    });
});
</script>
HTML;
require_once __DIR__ . '/includes/footer.php';
?>
