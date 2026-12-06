<?php
/**
 * Global Header Component
 * Layar Literasi Digital Library
 */
require_once __DIR__ . '/../config/app.php';
$currentUser = currentUser();
$pageTitle = isset($pageTitle) ? $pageTitle . ' - ' . APP_NAME : APP_NAME . ' - ' . APP_TAGLINE;

// Cek notifikasi tenggat peminjaman (H-2, Hari Ini, atau Terlambat) untuk user yang login
$dueNotifications = [];
$borrowingsPageUrl = BASE_URL . '/catalog.php';

if (isLoggedIn()) {
    foreach (['my-borrowings.php', 'borrowings.php', 'loans.php', 'member/dashboard.php', 'dashboard.php'] as $candidatePage) {
        if (is_file(__DIR__ . '/../' . $candidatePage)) {
            $borrowingsPageUrl = BASE_URL . '/' . $candidatePage;
            break;
        }
    }

    try {
        $dbHeader = getDB();
        $hasBorrowings = $dbHeader->query("SHOW TABLES LIKE 'borrowings'")->fetchColumn();
        $hasLoans      = !$hasBorrowings ? $dbHeader->query("SHOW TABLES LIKE 'loans'")->fetchColumn() : false;
        $borrowTable   = $hasBorrowings ? 'borrowings' : ($hasLoans ? 'loans' : '');

        if ($borrowTable !== '') {
            $cols      = $dbHeader->query("SHOW COLUMNS FROM `$borrowTable`")->fetchAll(PDO::FETCH_COLUMN);
            $dueCol    = in_array('due_date', $cols, true) ? 'due_date' : (in_array('return_date', $cols, true) ? 'return_date' : (in_array('tanggal_kembali', $cols, true) ? 'tanggal_kembali' : ''));
            $statusCol = in_array('status', $cols, true) ? 'status' : '';

            if ($dueCol !== '') {
                $statusFilter = $statusCol !== '' ? "AND br.`$statusCol` IN ('borrowed', 'active', 'overdue', 'dipinjam', 'terlambat')" : "";
                $stmtDue = $dbHeader->prepare("
                    SELECT br.id, br.book_id, br.`$dueCol` AS due_dt, b.title
                    FROM `$borrowTable` br
                    JOIN books b ON br.book_id = b.id
                    WHERE br.user_id = ?
                      $statusFilter
                      AND DATE(br.`$dueCol`) <= DATE_ADD(CURDATE(), INTERVAL 2 DAY)
                    ORDER BY br.`$dueCol` ASC
                    LIMIT 5
                ");
                $stmtDue->execute([$_SESSION['user_id']]);
                $rowsDue = $stmtDue->fetchAll();

                $todayTs = strtotime(date('Y-m-d'));
                foreach ($rowsDue as $row) {
                    $dueTs    = strtotime(date('Y-m-d', strtotime($row['due_dt'])));
                    $diffDays = (int) round(($dueTs - $todayTs) / 86400);
                    $dueNotifications[] = [
                        'book_id'   => (int) $row['book_id'],
                        'title'     => $row['title'],
                        'due_date'  => date('d M Y', $dueTs),
                        'diff_days' => $diffDays,
                    ];
                }
            }
        }
    } catch (Throwable $e) {
        $dueNotifications = [];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="description" content="Layar Literasi - Platform perpustakaan digital modern dengan ribuan koleksi buku, baca online PDF, dan manajemen peminjaman interaktif.">
    <meta name="csrf-token" content="<?= e(generateCsrfToken()) ?>">
    <meta name="base-url" content="<?= e(BASE_URL) ?>">
    
    <title><?= e($pageTitle) ?></title>
    
    <!-- Google Fonts: Plus Jakarta Sans & Inter -->
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    
    <!-- Bootstrap 5.3.3 CSS -->
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <!-- Bootstrap Icons -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    
    <!-- SweetAlert2 CSS -->
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    
    <!-- Custom Style matching Figma UI/UX -->
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/style.css?v=<?= @filemtime(ROOT_PATH . '/assets/css/style.css') ?: time() ?>">
    <?php if (isset($extraCss)): ?>
        <?= $extraCss ?>
    <?php endif; ?>
</head>
<body>
<?php require_once __DIR__ . '/navbar.php'; ?>

<?php if (isLoggedIn()): ?>
<!-- Komponen Lonceng Notifikasi Tenggat Peminjaman (Otomatis terpasang di Navbar) -->
<div id="llNotificationMount" class="d-none">
    <div class="dropdown d-inline-flex align-items-center me-2" id="llDueBellDropdown">
        <button class="btn btn-sm position-relative rounded-circle d-flex align-items-center justify-content-center"
                type="button"
                data-bs-toggle="dropdown"
                aria-expanded="false"
                title="Notifikasi Tenggat Peminjaman"
                style="width: 38px; height: 38px; background: rgba(255,255,255,0.1); border: 1px solid rgba(255,255,255,0.18); color: #fff;">
            <i class="bi <?= count($dueNotifications) > 0 ? 'bi-bell-fill text-warning' : 'bi-bell' ?>"></i>
            <?php if (count($dueNotifications) > 0): ?>
                <span class="position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger" style="font-size: 0.65rem;">
                    <?= count($dueNotifications) ?>
                </span>
            <?php endif; ?>
        </button>

        <div class="dropdown-menu dropdown-menu-end shadow-lg border-0 rounded-4 p-0 mt-2" style="width: 320px; max-width: 92vw; z-index: 1060;">
            <div class="px-3 py-2.5 border-bottom d-flex align-items-center justify-content-between bg-light rounded-top-4">
                <span class="fw-bold small text-dark">
                    <i class="bi bi-clock-history text-warning me-1"></i> Tenggat Peminjaman
                </span>
                <span class="badge bg-primary-subtle text-primary rounded-pill">
                    <?= count($dueNotifications) ?> Info
                </span>
            </div>

            <div class="list-group list-group-flush" style="max-height: 260px; overflow-y: auto;">
                <?php if (empty($dueNotifications)): ?>
                    <div class="p-3 text-center small text-muted">
                        <i class="bi bi-check-circle-fill text-success d-block fs-5 mb-1"></i>
                        Tidak ada pinjaman yang mendekati jatuh tempo.
                    </div>
                <?php else: ?>
                    <?php foreach ($dueNotifications as $notif): ?>
                        <?php
                            $d = $notif['diff_days'];
                            if ($d < 0) {
                                $badgeClass = 'bg-danger-subtle text-danger';
                                $statusText = 'Terlambat ' . abs($d) . ' hari';
                            } elseif ($d === 0) {
                                $badgeClass = 'bg-warning-subtle text-warning-emphasis';
                                $statusText = 'Jatuh tempo hari ini';
                            } else {
                                $badgeClass = 'bg-info-subtle text-info-emphasis';
                                $statusText = 'Sisa ' . $d . ' hari lagi';
                            }
                        ?>
                        <a href="<?= e($borrowingsPageUrl) ?>" class="list-group-item list-group-item-action px-3 py-2.5">
                            <div class="d-flex justify-content-between align-items-start gap-2">
                                <span class="fw-semibold text-dark small text-truncate" style="max-width: 185px;" title="<?= e($notif['title']) ?>">
                                    <?= e($notif['title']) ?>
                                </span>
                                <span class="badge <?= $badgeClass ?> rounded-pill" style="font-size: 0.68rem;">
                                    <?= $statusText ?>
                                </span>
                            </div>
                            <small class="text-muted d-block mt-1" style="font-size: 0.74rem;">
                                Batas kembali: <?= e($notif['due_date']) ?>
                            </small>
                        </a>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>

            <div class="p-2 border-top text-center bg-light rounded-bottom-4">
                <a href="<?= e($borrowingsPageUrl) ?>" class="small fw-semibold text-decoration-none">
                    Lihat Semua Peminjaman &rarr;
                </a>
            </div>
        </div>
    </div>
</div>
<script>
document.addEventListener('DOMContentLoaded', () => {
    const mount = document.getElementById('llNotificationMount');
    const bell  = document.getElementById('llDueBellDropdown');
    const nav   = document.querySelector('nav.navbar');
    if (!mount || !bell || !nav) return;

    const targetArea =
        nav.querySelector('.navbar-collapse .d-flex:last-child') ||
        nav.querySelector('.navbar-collapse .navbar-nav:last-of-type') ||
        nav.querySelector('.container, .container-fluid');

    if (targetArea) {
        if (targetArea.classList.contains('navbar-nav')) {
            const li = document.createElement('li');
            li.className = 'nav-item d-flex align-items-center';
            li.appendChild(bell);
            targetArea.insertBefore(li, targetArea.lastElementChild);
        } else {
            targetArea.insertBefore(bell, targetArea.firstChild);
        }
        mount.remove();
    }
});
</script>
<?php endif; ?>

<?php require_once __DIR__ . '/alerts.php'; ?>
<main>