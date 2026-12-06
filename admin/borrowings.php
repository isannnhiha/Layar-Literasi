<?php
/**
 * Admin Borrowings Management (Figma Sidebar Design)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';
requireAdmin();

$db = getDB();

$bookCols = $db->query("SHOW COLUMNS FROM books")->fetchAll(PDO::FETCH_COLUMN);
$hasStockCol = in_array('stock', $bookCols, true);

$loanCols = $db->query("SHOW COLUMNS FROM borrowings")->fetchAll(PDO::FETCH_COLUMN);
$hasFineCol = in_array('fine_amount', $loanCols, true);
$hasReturnDateCol = in_array('return_date', $loanCols, true);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'return_book') {
            $loanId = (int)($_POST['loan_id'] ?? 0);
            if ($loanId <= 0) throw new RuntimeException('Data peminjaman tidak valid.');

            $db->beginTransaction();
            $stmtGet = $db->prepare("SELECT * FROM borrowings WHERE id = ? FOR UPDATE");
            $stmtGet->execute([$loanId]);
            $loan = $stmtGet->fetch();

            if (!$loan) throw new RuntimeException('Data peminjaman tidak ditemukan.');
            if (($loan['status'] ?? '') === 'returned') throw new RuntimeException('Buku ini sudah dikembalikan sebelumnya.');

            $updParts = ["status = 'returned'"];
            if ($hasReturnDateCol) $updParts[] = "return_date = CURDATE()";
            $db->prepare("UPDATE borrowings SET " . implode(', ', $updParts) . " WHERE id = ?")->execute([$loanId]);

            if ($hasStockCol && !empty($loan['book_id'])) {
                $db->prepare("UPDATE books SET stock = COALESCE(stock, 0) + 1 WHERE id = ?")->execute([(int)$loan['book_id']]);
            }

            $db->commit();
            $_SESSION['flash_success'] = 'Pengembalian buku berhasil dicatat dan stok diperbarui.';
        } elseif ($action === 'extend_due') {
            $loanId = (int)($_POST['loan_id'] ?? 0);
            $extraDays = max(1, min(30, (int)($_POST['extra_days'] ?? 7)));
            if ($loanId <= 0) throw new RuntimeException('Data peminjaman tidak valid.');

            $db->prepare("
                UPDATE borrowings
                SET due_date = DATE_ADD(COALESCE(NULLIF(due_date, '0000-00-00'), CURDATE()), INTERVAL ? DAY),
                    status = 'borrowed'
                WHERE id = ? AND status != 'returned'
            ")->execute([$extraDays, $loanId]);
            $_SESSION['flash_success'] = "Masa pinjam diperpanjang +{$extraDays} hari.";
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $_SESSION['flash_error'] = $e->getMessage();
    }

    header('Location: ' . BASE_URL . '/admin/borrowings.php');
    exit;
}

$search = trim($_GET['q'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');

$where = ["1=1"];
$params = [];
if ($search !== '') {
    $where[] = "(b.borrow_code LIKE ? OR u.name LIKE ? OR u.email LIKE ? OR bk.title LIKE ?)";
    $term = "%$search%";
    $params = [$term, $term, $term, $term];
}
if ($statusFilter === 'overdue') {
    $where[] = "(b.status = 'overdue' OR (b.status = 'borrowed' AND b.due_date < CURDATE()))";
} elseif (in_array($statusFilter, ['borrowed', 'returned', 'overdue'], true)) {
    $where[] = "b.status = ?";
    $params[] = $statusFilter;
}

$stmt = $db->prepare("
    SELECT b.*, u.name AS member_name, u.email AS member_email, bk.title AS book_title, bk.author AS book_author
    FROM borrowings b
    LEFT JOIN users u ON b.user_id = u.id
    LEFT JOIN books bk ON b.book_id = bk.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY b.id DESC
");
$stmt->execute($params);
$borrowings = $stmt->fetchAll();

$pageTitle = "Riwayat Peminjaman";
$pageSubtitle = "Pantau dan proses pengembalian buku anggota.";
$activeAdminNav = "inventaris";
require_once __DIR__ . '/includes/header.php';
?>

<div class="ll-panel">
    <div class="ll-panel-header">
        <h2 class="ll-panel-title">Daftar Peminjaman Buku</h2>

        <form action="<?= BASE_URL ?>/admin/borrowings.php" method="GET" class="d-flex flex-wrap align-items-center gap-2">
            <input type="text" name="q" class="ll-search-input" placeholder="Cari kode, anggota, atau buku..." value="<?= e($search) ?>">
            <select name="status" class="ll-select-input" onchange="this.form.submit()">
                <option value="">Semua Status</option>
                <option value="borrowed" <?= $statusFilter === 'borrowed' ? 'selected' : '' ?>>Dipinjam</option>
                <option value="overdue" <?= $statusFilter === 'overdue' ? 'selected' : '' ?>>Terlambat</option>
                <option value="returned" <?= $statusFilter === 'returned' ? 'selected' : '' ?>>Dikembalikan</option>
            </select>
            <?php if ($statusFilter !== '' || $search !== ''): ?>
                <a href="<?= BASE_URL ?>/admin/borrowings.php" class="ll-btn-soft">Reset</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>Kode</th>
                    <th>Anggota</th>
                    <th>Buku</th>
                    <th>Tgl Pinjam</th>
                    <th>Jatuh Tempo</th>
                    <th>Status</th>
                    <?php if ($hasFineCol): ?><th>Denda</th><?php endif; ?>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($borrowings)): ?>
                    <tr>
                        <td colspan="8" class="text-center py-5 text-muted">Belum ada data peminjaman buku.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($borrowings as $b):
                        $isOverdue = ($b['status'] === 'overdue') || ($b['status'] === 'borrowed' && !empty($b['due_date']) && strtotime($b['due_date']) < strtotime('today'));
                        $displayStatus = $isOverdue ? 'overdue' : $b['status'];
                        $fineAmount = (float)($b['fine_amount'] ?? 0);
                    ?>
                    <tr>
                        <td><code><?= e($b['borrow_code'] ?? ('#' . $b['id'])) ?></code></td>
                        <td>
                            <div class="fw-bold"><?= e($b['member_name'] ?? 'Anggota') ?></div>
                            <small style="color: var(--ll-mute);"><?= e($b['member_email'] ?? '') ?></small>
                        </td>
                        <td>
                            <div class="fw-semibold"><?= e($b['book_title'] ?? 'Buku') ?></div>
                            <small style="color: var(--ll-mute);"><?= e($b['book_author'] ?? '') ?></small>
                        </td>
                        <td><?= !empty($b['borrow_date']) ? formatDate($b['borrow_date']) : '-' ?></td>
                        <td class="<?= $isOverdue ? 'text-danger fw-bold' : '' ?>"><?= !empty($b['due_date']) ? formatDate($b['due_date']) : '-' ?></td>
                        <td>
                            <?php if ($displayStatus === 'returned'): ?>
                                <span class="ll-pill ll-pill-ok">Dikembalikan</span>
                            <?php elseif ($displayStatus === 'overdue'): ?>
                                <span class="ll-pill ll-pill-err">Terlambat</span>
                            <?php else: ?>
                                <span class="ll-pill ll-pill-warn">Dipinjam</span>
                            <?php endif; ?>
                        </td>
                        <?php if ($hasFineCol): ?>
                            <td class="<?= $fineAmount > 0 ? 'text-danger fw-bold' : '' ?>"><?= formatRupiah($fineAmount) ?></td>
                        <?php endif; ?>
                        <td class="text-end text-nowrap">
                            <?php if ($b['status'] !== 'returned'): ?>
                                <form action="<?= BASE_URL ?>/admin/borrowings.php" method="POST" class="d-inline">
                                    <?= getCsrfField() ?>
                                    <input type="hidden" name="action" value="extend_due">
                                    <input type="hidden" name="loan_id" value="<?= (int)$b['id'] ?>">
                                    <input type="hidden" name="extra_days" value="7">
                                    <button type="submit" class="ll-action-link">+7 Hari</button>
                                </form>
                                <form action="<?= BASE_URL ?>/admin/borrowings.php" method="POST" class="d-inline" onsubmit="return confirm('Tandai buku ini sudah dikembalikan?');">
                                    <?= getCsrfField() ?>
                                    <input type="hidden" name="action" value="return_book">
                                    <input type="hidden" name="loan_id" value="<?= (int)$b['id'] ?>">
                                    <button type="submit" class="ll-action-link">Kembalikan</button>
                                </form>
                            <?php else: ?>
                                <span style="color: var(--ll-mute);">Selesai</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
