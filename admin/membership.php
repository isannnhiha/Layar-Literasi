<?php
/**
 * Admin Membership & Payments Management (Figma: Membership — Admin)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';
requireAdmin();

$db = getDB();

// Pastikan tabel memberships & payments siap
$db->exec("
    CREATE TABLE IF NOT EXISTS memberships (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(50) NOT NULL,
        slug VARCHAR(50) NOT NULL UNIQUE,
        price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        duration_days INT NOT NULL DEFAULT 30,
        max_borrow_days INT NOT NULL DEFAULT 3,
        max_borrow_count INT NOT NULL DEFAULT 2,
        can_read_premium TINYINT(1) NOT NULL DEFAULT 0,
        badge_color VARCHAR(20) NOT NULL DEFAULT 'secondary',
        description TEXT,
        features TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

$db->exec("
    CREATE TABLE IF NOT EXISTS payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        membership_id INT NOT NULL,
        membership_tier VARCHAR(30) NOT NULL DEFAULT 'vip',
        order_id VARCHAR(50) NOT NULL UNIQUE,
        amount DECIMAL(10,2) NOT NULL,
        payment_method VARCHAR(50) NOT NULL,
        status ENUM('pending', 'success', 'failed') NOT NULL DEFAULT 'pending',
        proof_image VARCHAR(255) DEFAULT NULL,
        notes VARCHAR(255) DEFAULT NULL,
        payment_date DATETIME DEFAULT NULL,
        paid_at DATETIME DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
");

// Sinkronisasi kolom opsional pada payments
$payCols = $db->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('membership_tier', $payCols, true)) {
    $db->exec("ALTER TABLE payments ADD COLUMN membership_tier VARCHAR(30) NOT NULL DEFAULT 'vip'");
    $payCols[] = 'membership_tier';
}
if (!in_array('notes', $payCols, true)) {
    $db->exec("ALTER TABLE payments ADD COLUMN notes VARCHAR(255) NULL");
    $payCols[] = 'notes';
}
if (!in_array('paid_at', $payCols, true)) {
    $db->exec("ALTER TABLE payments ADD COLUMN paid_at DATETIME NULL");
    $payCols[] = 'paid_at';
}

// Pastikan paket default Reguler & VIP tersedia jika tabel kosong
$mbrCount = (int)$db->query("SELECT COUNT(*) FROM memberships")->fetchColumn();
if ($mbrCount === 0) {
    $db->exec("
        INSERT INTO memberships (id, name, slug, price, duration_days, max_borrow_days, max_borrow_count, can_read_premium, badge_color, description, features) VALUES
        (1, 'Reguler', 'reguler', 0.00, 365, 3, 2, 0, 'secondary', 'Akses koleksi terbuka dan baca online gratis.', '[\"Akses buku kategori Reguler\",\"Baca online tanpa batas\",\"Mode kertas Terang, Sepia, & Malam\"]'),
        (2, 'VIP', 'vip', 30000.00, 30, 14, 10, 1, 'warning', 'Akses seluruh buku, e-book, dan PDF eksklusif.', '[\"Akses SEMUA buku termasuk VIP\",\"Baca online tanpa batas\",\"Resume otomatis & bookmark tak terbatas\"]')
    ");
}

/**
 * Helper aktifkan paket ke akun user saat pembayaran sukses / diubah Admin
 */
function syncUserMembership(PDO $db, int $userId, int $membershipId, string $slug, int $durationDays, ?string $customExpires = null): void
{
    $userCols = $db->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
    $updates = [];
    $params  = [];

    if (in_array('membership_id', $userCols, true)) {
        $updates[] = "membership_id = ?";
        $params[]  = $membershipId;
    }
    if (in_array('membership_tier', $userCols, true)) {
        $updates[] = "membership_tier = ?";
        $params[]  = $slug;
    }
    if (in_array('membership_expires_at', $userCols, true)) {
        if ($slug === 'reguler' || $slug === 'free' || $durationDays <= 0) {
            $updates[] = "membership_expires_at = NULL";
        } elseif ($customExpires !== null && $customExpires !== '') {
            $updates[] = "membership_expires_at = ?";
            $params[]  = $customExpires;
        } else {
            $updates[] = "membership_expires_at = DATE_ADD(CURDATE(), INTERVAL {$durationDays} DAY)";
        }
    }

    if (!empty($updates)) {
        $params[] = $userId;
        $db->prepare("UPDATE users SET " . implode(', ', $updates) . " WHERE id = ?")->execute($params);
    }
}

// Proses POST (CRUD Paket Membership, Ubah Paket Anggota & Transaksi Pembayaran)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'save_plan') {
            $planId         = (int)($_POST['plan_id'] ?? 0);
            $name           = trim($_POST['name'] ?? '');
            $slugRaw        = trim($_POST['slug'] ?? '');
            $price          = max(0, (float)($_POST['price'] ?? 0));
            $durationDays   = max(1, (int)($_POST['duration_days'] ?? 30));
            $canReadPremium = !empty($_POST['can_read_premium']) ? 1 : 0;
            $description    = trim($_POST['description'] ?? '');
            $featuresRaw    = trim($_POST['features_text'] ?? '');

            if ($name === '') {
                throw new RuntimeException('Nama paket membership wajib diisi.');
            }

            $slug = $slugRaw !== '' ? slugify($slugRaw) : slugify($name);
            $featuresList = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $featuresRaw))));
            $featuresJson = json_encode($featuresList, JSON_UNESCAPED_UNICODE);
            $badgeColor   = $canReadPremium ? 'warning' : 'secondary';

            if ($planId > 0) {
                $stmtChk = $db->prepare("SELECT COUNT(*) FROM memberships WHERE slug = ? AND id != ?");
                $stmtChk->execute([$slug, $planId]);
                if ((int)$stmtChk->fetchColumn() > 0) {
                    throw new RuntimeException("Slug '{$slug}' sudah digunakan paket lain.");
                }

                $stmtUpd = $db->prepare("
                    UPDATE memberships
                    SET name = ?, slug = ?, price = ?, duration_days = ?,
                        can_read_premium = ?, badge_color = ?, description = ?, features = ?
                    WHERE id = ?
                ");
                $stmtUpd->execute([
                    $name, $slug, $price, $durationDays,
                    $canReadPremium, $badgeColor, $description, $featuresJson, $planId
                ]);
                $_SESSION['flash_success'] = "Paket '{$name}' berhasil diperbarui!";
            } else {
                $stmtChk = $db->prepare("SELECT COUNT(*) FROM memberships WHERE slug = ?");
                $stmtChk->execute([$slug]);
                if ((int)$stmtChk->fetchColumn() > 0) {
                    $slug .= '-' . rand(10, 99);
                }

                $stmtIns = $db->prepare("
                    INSERT INTO memberships (name, slug, price, duration_days, can_read_premium, badge_color, description, features)
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                ");
                $stmtIns->execute([
                    $name, $slug, $price, $durationDays,
                    $canReadPremium, $badgeColor, $description, $featuresJson
                ]);
                $_SESSION['flash_success'] = "Paket baru '{$name}' berhasil ditambahkan!";
            }
        } elseif ($action === 'delete_plan') {
            $planId = (int)($_POST['plan_id'] ?? 0);
            if ($planId > 0) {
                $stmtUsed = $db->prepare("SELECT COUNT(*) FROM users WHERE membership_id = ?");
                $stmtUsed->execute([$planId]);
                if ((int)$stmtUsed->fetchColumn() > 0) {
                    throw new RuntimeException('Paket tidak dapat dihapus karena masih digunakan oleh anggota.');
                }
                $db->prepare("DELETE FROM memberships WHERE id = ?")->execute([$planId]);
                $_SESSION['flash_success'] = 'Paket membership berhasil dihapus.';
            }
        } elseif ($action === 'change_member_plan') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $planId       = (int)($_POST['membership_id'] ?? 0);
            $expiresAt    = trim($_POST['membership_expires_at'] ?? '');

            if ($targetUserId <= 0 || $planId <= 0) {
                throw new RuntimeException('Data anggota dan paket tidak valid.');
            }

            $stmtPlan = $db->prepare("SELECT * FROM memberships WHERE id = ? LIMIT 1");
            $stmtPlan->execute([$planId]);
            $planRow = $stmtPlan->fetch();
            if (!$planRow) {
                throw new RuntimeException('Paket membership tidak ditemukan.');
            }

            $slug = strtolower(trim((string)$planRow['slug']));
            $dur  = max(1, (int)$planRow['duration_days']);
            syncUserMembership($db, $targetUserId, $planId, $slug, $dur, $expiresAt);

            $_SESSION['flash_success'] = 'Paket membership anggota berhasil diubah ke ' . $planRow['name'] . '!';
        } elseif ($action === 'create_payment') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $planId       = (int)($_POST['membership_id'] ?? 0);
            $method       = trim($_POST['payment_method'] ?? 'QRIS');
            $status       = in_array($_POST['status'] ?? '', ['pending', 'success', 'failed'], true) ? $_POST['status'] : 'success';
            $notes        = trim($_POST['notes'] ?? '');
            $customAmount = $_POST['amount'] !== '' ? max(0, (float)$_POST['amount']) : null;

            if ($targetUserId <= 0 || $planId <= 0) {
                throw new RuntimeException('Pilih anggota dan paket membership dengan benar.');
            }

            $stmtPlan = $db->prepare("SELECT * FROM memberships WHERE id = ? LIMIT 1");
            $stmtPlan->execute([$planId]);
            $planRow = $stmtPlan->fetch();
            if (!$planRow) {
                throw new RuntimeException('Paket membership tidak ditemukan.');
            }

            $amount       = $customAmount ?? (float)$planRow['price'];
            $slug         = strtolower(trim((string)$planRow['slug']));
            $durationDays = max(1, (int)$planRow['duration_days']);
            $orderId      = 'INV-LL-' . date('Ymd') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 5));
            $nowStr       = date('Y-m-d H:i:s');

            $insertCols = ['user_id', 'membership_id', 'membership_tier', 'amount', 'payment_method', 'status', 'notes'];
            $insertVals = [$targetUserId, $planId, $slug, $amount, $method, $status, $notes !== '' ? $notes : 'Input manual oleh Admin'];

            if (in_array('order_id', $payCols, true)) {
                $insertCols[] = 'order_id';
                $insertVals[] = $orderId;
            }
            if (in_array('invoice_code', $payCols, true)) {
                $insertCols[] = 'invoice_code';
                $insertVals[] = $orderId;
            }
            if (in_array('payment_date', $payCols, true)) {
                $insertCols[] = 'payment_date';
                $insertVals[] = $nowStr;
            }
            if (in_array('paid_at', $payCols, true)) {
                $insertCols[] = 'paid_at';
                $insertVals[] = $status === 'success' ? $nowStr : null;
            }

            $placeholders = implode(', ', array_fill(0, count($insertCols), '?'));
            $db->prepare("INSERT INTO payments (" . implode(', ', $insertCols) . ") VALUES ({$placeholders})")->execute($insertVals);

            if ($status === 'success') {
                syncUserMembership($db, $targetUserId, $planId, $slug, $durationDays);
            }

            $_SESSION['flash_success'] = "Transaksi {$orderId} berhasil dicatat" . ($status === 'success' ? ' dan paket anggota langsung diaktifkan!' : '.');
        } elseif ($action === 'approve_all_payments') {
            $pendingRows = $db->query("SELECT * FROM payments WHERE status = 'pending' ORDER BY id ASC")->fetchAll();
            if (empty($pendingRows)) {
                $_SESSION['flash_success'] = 'Tidak ada transaksi menunggu persetujuan.';
            } else {
                $count = 0;
                foreach ($pendingRows as $pRow) {
                    $db->prepare("UPDATE payments SET status = 'success', paid_at = NOW() WHERE id = ?")->execute([(int)$pRow['id']]);
                    $mId = (int)($pRow['membership_id'] ?? 2);
                    $stmtM = $db->prepare("SELECT * FROM memberships WHERE id = ? LIMIT 1");
                    $stmtM->execute([$mId]);
                    $mRow = $stmtM->fetch();
                    $slug = strtolower(trim((string)($mRow['slug'] ?? $pRow['membership_tier'] ?? 'vip')));
                    $dur  = max(1, (int)($mRow['duration_days'] ?? 30));
                    syncUserMembership($db, (int)$pRow['user_id'], $mId, $slug, $dur);
                    $count++;
                }
                $_SESSION['flash_success'] = "Sebanyak {$count} transaksi pending berhasil di-ACC dan paket anggota langsung aktif.";
            }
        } elseif (in_array($action, ['approve_payment', 'reject_payment'], true)) {
            $paymentId = (int)($_POST['payment_id'] ?? 0);
            $stmtPay = $db->prepare("SELECT * FROM payments WHERE id = ? LIMIT 1");
            $stmtPay->execute([$paymentId]);
            $pRow = $stmtPay->fetch();
            if ($pRow) {
                $newStatus = $action === 'approve_payment' ? 'success' : 'failed';
                $db->prepare("UPDATE payments SET status = ?, paid_at = ? WHERE id = ?")->execute([
                    $newStatus,
                    $newStatus === 'success' ? date('Y-m-d H:i:s') : null,
                    $paymentId
                ]);
                if ($newStatus === 'success') {
                    $mId = (int)($pRow['membership_id'] ?? 2);
                    $stmtM = $db->prepare("SELECT * FROM memberships WHERE id = ? LIMIT 1");
                    $stmtM->execute([$mId]);
                    $mRow = $stmtM->fetch();
                    $slug = strtolower(trim((string)($mRow['slug'] ?? $pRow['membership_tier'] ?? 'vip')));
                    $dur  = max(1, (int)($mRow['duration_days'] ?? 30));
                    syncUserMembership($db, (int)$pRow['user_id'], $mId, $slug, $dur);
                }
                $_SESSION['flash_success'] = $newStatus === 'success'
                    ? 'Pembayaran berhasil di-ACC dan paket anggota diaktifkan.'
                    : 'Transaksi ditandai gagal/ditolak.';
            }
        } elseif ($action === 'delete_payment') {
            $paymentId = (int)($_POST['payment_id'] ?? 0);
            if ($paymentId > 0) {
                $db->prepare("DELETE FROM payments WHERE id = ?")->execute([$paymentId]);
                $_SESSION['flash_success'] = 'Riwayat transaksi berhasil dihapus.';
            }
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
    }

    header('Location: ' . BASE_URL . '/admin/membership.php');
    exit;
}

// Ambil paket + jumlah anggota per paket
$plans = $db->query("
    SELECT m.*, COUNT(u.id) AS member_count
    FROM memberships m
    LEFT JOIN users u ON u.membership_id = m.id AND u.role = 'member'
    GROUP BY m.id
    ORDER BY m.price ASC, m.id ASC
")->fetchAll();

// Hitung KPI
$totalMembers = (int)$db->query("SELECT COUNT(*) FROM users WHERE role = 'member'")->fetchColumn();
$regulerCount = 0;
$vipCount     = 0;
$vipPrice     = 30000;
foreach ($plans as $pl) {
    $s = strtolower(trim((string)$pl['slug']));
    if ($s === 'vip' || !empty($pl['can_read_premium'])) {
        $vipCount += (int)$pl['member_count'];
        $vipPrice = (float)$pl['price'];
    } else {
        $regulerCount += (int)$pl['member_count'];
    }
}
$totalSuccessRevenue = (float)$db->query("SELECT COALESCE(SUM(amount), 0) FROM payments WHERE status = 'success'")->fetchColumn();
$vipSubscriptionValue = max($totalSuccessRevenue, $vipCount * $vipPrice);

// Daftar Anggota Reguler & VIP (ditampilkan pada halaman Admin Membership)
$memberTierFilter = strtolower(trim($_GET['member_tier'] ?? ''));
$memberSearch     = trim($_GET['member_q'] ?? '');

$mWhere  = ["u.role = 'member'"];
$mParams = [];
if ($memberSearch !== '') {
    $mWhere[] = "(u.name LIKE ? OR u.email LIKE ?)";
    $mParams[] = "%$memberSearch%";
    $mParams[] = "%$memberSearch%";
}
if ($memberTierFilter === 'vip') {
    $mWhere[] = "LOWER(COALESCE(m.slug, 'reguler')) = 'vip'";
} elseif ($memberTierFilter === 'reguler') {
    $mWhere[] = "LOWER(COALESCE(m.slug, 'reguler')) != 'vip'";
}

$stmtMemberPlans = $db->prepare("
    SELECT u.id, u.name, u.email, u.status, u.membership_id, u.membership_expires_at,
           COALESCE(m.name, 'Reguler') AS plan_name,
           LOWER(COALESCE(m.slug, 'reguler')) AS plan_slug
    FROM users u
    LEFT JOIN memberships m ON u.membership_id = m.id
    WHERE " . implode(' AND ', $mWhere) . "
    ORDER BY FIELD(LOWER(COALESCE(m.slug, 'reguler')), 'vip', 'reguler'), u.id ASC
");
$stmtMemberPlans->execute($mParams);
$memberTierRows = $stmtMemberPlans->fetchAll();

// Filter transaksi
$search = trim($_GET['q'] ?? '');
$statusFilter = trim($_GET['status'] ?? '');
$where = ["1=1"];
$params = [];
if ($search !== '') {
    $where[] = "(u.name LIKE ? OR u.email LIKE ? OR p.order_id LIKE ?)";
    $t = "%$search%";
    $params[] = $t;
    $params[] = $t;
    $params[] = $t;
}
if (in_array($statusFilter, ['pending', 'success', 'failed'], true)) {
    $where[] = "p.status = ?";
    $params[] = $statusFilter;
}

$stmtPayments = $db->prepare("
    SELECT p.*, u.name AS user_name, u.email AS user_email, m.name AS plan_name, m.slug AS plan_slug
    FROM payments p
    LEFT JOIN users u ON p.user_id = u.id
    LEFT JOIN memberships m ON p.membership_id = m.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY FIELD(p.status, 'pending', 'success', 'failed'), p.id DESC
");
$stmtPayments->execute($params);
$payments = $stmtPayments->fetchAll();

$pendingCount = (int)$db->query("SELECT COUNT(*) FROM payments WHERE status = 'pending'")->fetchColumn();
$allMembersList = $db->query("SELECT id, name, email FROM users WHERE role = 'member' ORDER BY name ASC")->fetchAll();

$pageTitle = "Membership";
$pageSubtitle = "Kelola paket, status anggota Reguler & VIP, dan pembayaran.";
$activeAdminNav = "membership";
require_once __DIR__ . '/includes/header.php';
?>

<!-- 4 Kartu KPI -->
<div class="ll-kpi-grid">
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($totalMembers, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Total Anggota</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($regulerCount, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Anggota Reguler</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value is-blue"><?= number_format($vipCount, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Anggota VIP</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value is-compact"><?= formatRupiah($vipSubscriptionValue) ?></div>
        <div class="ll-kpi-label">Nilai Langganan VIP</div>
    </div>
</div>

<!-- Kartu Paket Membership (Bisa Edit & Tambah Langsung Lewat Web) -->
<div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
    <div>
        <h5 class="fw-bold mb-0" style="color: var(--ll-slate);">Pengaturan Paket Membership</h5>
        <small style="color: var(--ll-mute);">Paket Reguler otomatis diberikan saat mendaftar; user hanya berlangganan VIP.</small>
    </div>
    <button type="button" class="ll-btn-blue" id="btnAddPlan" data-bs-toggle="modal" data-bs-target="#modalPlan">
        <i class="bi bi-plus-lg"></i> Tambah Paket
    </button>
</div>

<div class="row g-3">
    <?php foreach ($plans as $pl):
        $plSlug     = strtolower(trim((string)$pl['slug']));
        $isVipPlan  = ($plSlug === 'vip' || !empty($pl['can_read_premium']));
        $isFreePlan = ((float)$pl['price'] <= 0);
        $featuresArr = json_decode((string)($pl['features'] ?? '[]'), true) ?: [];
        $featuresText = implode("\n", $featuresArr);
    ?>
    <div class="col-md-6">
        <div class="ll-panel h-100 d-flex flex-column justify-content-between">
            <div>
                <div class="d-flex justify-content-between align-items-start gap-2 mb-2">
                    <h5 class="fw-bold mb-0 text-uppercase" style="font-size: 20px; color: var(--ll-ink);">
                        <?= e($pl['name']) ?>
                    </h5>
                    <span class="ll-pill <?= $isVipPlan ? 'll-pill-warn' : 'll-pill-ok' ?>">
                        <?= (int)$pl['member_count'] ?> anggota
                    </span>
                </div>

                <div class="fw-bold mb-2" style="font-size: 28px; color: var(--ll-ink);">
                    <?= $isFreePlan ? 'Gratis' : formatRupiah($pl['price']) ?>
                    <?php if (!$isFreePlan): ?>
                        <span class="fw-normal" style="font-size: 13px; color: var(--ll-mute);">/ <?= (int)$pl['duration_days'] ?> hari</span>
                    <?php endif; ?>
                </div>

                <p class="mb-2" style="font-size: 13px; color: var(--ll-mute);">
                    <?= e($pl['description'] ?? '-') ?>
                </p>

                <?php if (!empty($featuresArr)): ?>
                    <p class="mb-3 fw-medium" style="font-size: 12px; color: var(--ll-mute);">
                        <?= e(implode(' · ', array_slice($featuresArr, 0, 3))) ?>
                    </p>
                <?php endif; ?>
            </div>

            <div class="d-flex align-items-center justify-content-between pt-3 border-top" style="border-color: var(--ll-line) !important;">
                <small style="color: var(--ll-mute);">
                    Slug: <code><?= e($pl['slug']) ?></code> &bull; Akses VIP: <strong><?= !empty($pl['can_read_premium']) ? 'Ya' : 'Tidak' ?></strong>
                </small>
                <div class="d-flex gap-2">
                    <button type="button"
                            class="ll-btn-soft btn-edit-plan"
                            data-bs-toggle="modal"
                            data-bs-target="#modalPlan"
                            data-id="<?= (int)$pl['id'] ?>"
                            data-name="<?= e($pl['name']) ?>"
                            data-slug="<?= e($pl['slug']) ?>"
                            data-price="<?= (float)$pl['price'] ?>"
                            data-duration="<?= (int)$pl['duration_days'] ?>"
                            data-premium="<?= !empty($pl['can_read_premium']) ? '1' : '0' ?>"
                            data-description="<?= e($pl['description'] ?? '') ?>"
                            data-features="<?= e($featuresText) ?>">
                        <i class="bi bi-pencil-square"></i> Edit Paket
                    </button>

                    <?php if (!in_array($plSlug, ['reguler', 'vip'], true)): ?>
                        <form method="POST" class="d-inline">
                            <?= getCsrfField() ?>
                            <input type="hidden" name="action" value="delete_plan">
                            <input type="hidden" name="plan_id" value="<?= (int)$pl['id'] ?>">
                            <button type="button" class="ll-action-link danger btn-confirm-delete" data-name="paket <?= e($pl['name']) ?>">Hapus</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
    <?php endforeach; ?>
</div>

<!-- Daftar Anggota Reguler & VIP -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <div>
            <h2 class="ll-panel-title">Daftar Anggota Reguler & VIP</h2>
            <small style="color: var(--ll-mute);">Pantau siapa saja anggota yang menggunakan paket Reguler maupun VIP.</small>
        </div>

        <form method="GET" class="d-flex flex-wrap align-items-center gap-2">
            <input type="text" name="member_q" class="ll-search-input" placeholder="Cari nama atau email anggota..." value="<?= e($memberSearch) ?>">
            <select name="member_tier" class="ll-select-input" onchange="this.form.submit()">
                <option value="">Semua Paket (<?= $totalMembers ?>)</option>
                <option value="reguler" <?= $memberTierFilter === 'reguler' ? 'selected' : '' ?>>Reguler (<?= $regulerCount ?>)</option>
                <option value="vip" <?= $memberTierFilter === 'vip' ? 'selected' : '' ?>>VIP (<?= $vipCount ?>)</option>
            </select>
            <?php if ($memberSearch !== '' || $memberTierFilter !== ''): ?>
                <a href="<?= BASE_URL ?>/admin/membership.php" class="ll-btn-soft">Reset</a>
            <?php endif; ?>
        </form>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>ID Anggota</th>
                    <th>Nama</th>
                    <th>Email</th>
                    <th>Paket</th>
                    <th>Berlaku Sampai</th>
                    <th>Status</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($memberTierRows)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-4 text-muted">Tidak ada anggota yang sesuai filter.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($memberTierRows as $mr):
                        $mCode    = sprintf('A-%03d', (int)$mr['id']);
                        $isVipMbr = ($mr['plan_slug'] === 'vip');
                        $mStatus  = strtolower(trim((string)($mr['status'] ?? 'active')));
                    ?>
                    <tr>
                        <td><?= e($mCode) ?></td>
                        <td class="fw-bold"><?= e($mr['name']) ?></td>
                        <td><?= e($mr['email']) ?></td>
                        <td>
                            <span class="ll-pill <?= $isVipMbr ? 'll-pill-warn' : 'll-pill-ok' ?>">
                                <?= e($isVipMbr ? 'VIP' : $mr['plan_name']) ?>
                            </span>
                        </td>
                        <td>
                            <?php if ($isVipMbr && !empty($mr['membership_expires_at'])): ?>
                                <?= e(formatDate($mr['membership_expires_at'])) ?>
                            <?php else: ?>
                                <span style="color: var(--ll-mute);"><?= $isVipMbr ? '-' : 'Selamanya' ?></span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="<?= $mStatus === 'active' ? 'll-text-ok' : 'll-text-warn' ?>">
                                <?= $mStatus === 'active' ? 'Aktif' : ucfirst($mStatus) ?>
                            </span>
                        </td>
                        <td class="text-end text-nowrap">
                            <button type="button"
                                    class="ll-action-link btn-change-member-plan"
                                    data-bs-toggle="modal"
                                    data-bs-target="#modalMemberPlan"
                                    data-user-id="<?= (int)$mr['id'] ?>"
                                    data-user-name="<?= e($mr['name']) ?>"
                                    data-plan-id="<?= (int)($mr['membership_id'] ?? 1) ?>"
                                    data-expires="<?= e($mr['membership_expires_at'] ?? '') ?>">
                                Ubah Paket
                            </button>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="ll-table-footer">
        Menampilkan <?= count($memberTierRows) ?> anggota (Reguler: <?= $regulerCount ?> · VIP: <?= $vipCount ?>)
    </div>
</div>

<!-- Tabel Langganan Terbaru & Verifikasi Pembayaran -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <div>
            <h2 class="ll-panel-title">Langganan Terbaru</h2>
            <small style="color: var(--ll-mute);">Kelola pembayaran anggota, ACC transaksi, atau catat pembayaran baru lewat web.</small>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <form method="GET" class="d-flex flex-wrap align-items-center gap-2">
                <input type="text" name="q" class="ll-search-input" placeholder="Cari anggota atau invoice..." value="<?= e($search) ?>">
                <select name="status" class="ll-select-input" onchange="this.form.submit()">
                    <option value="">Semua Status</option>
                    <option value="pending" <?= $statusFilter === 'pending' ? 'selected' : '' ?>>Menunggu ACC</option>
                    <option value="success" <?= $statusFilter === 'success' ? 'selected' : '' ?>>Lunas</option>
                    <option value="failed" <?= $statusFilter === 'failed' ? 'selected' : '' ?>>Gagal</option>
                </select>
                <?php if ($search !== '' || $statusFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/admin/membership.php" class="ll-btn-soft">Reset</a>
                <?php endif; ?>
            </form>

            <?php if ($pendingCount > 0): ?>
                <form method="POST" class="d-inline" onsubmit="return confirm('ACC semua (<?= $pendingCount ?>) transaksi pending dan aktifkan paket masing-masing anggota?');">
                    <?= getCsrfField() ?>
                    <input type="hidden" name="action" value="approve_all_payments">
                    <button type="submit" class="btn btn-sm btn-success rounded-3 fw-bold px-3 py-2">
                        <i class="bi bi-check2-all me-1"></i> ACC All (<?= $pendingCount ?>)
                    </button>
                </form>
            <?php endif; ?>

            <button type="button" class="ll-btn-blue" data-bs-toggle="modal" data-bs-target="#modalCreatePayment">
                <i class="bi bi-plus-lg"></i> Catat Pembayaran
            </button>
        </div>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>Anggota</th>
                    <th>Paket</th>
                    <th>Nominal</th>
                    <th>Metode</th>
                    <th>Tanggal</th>
                    <th>Pembayaran</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($payments)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">Belum ada data langganan atau transaksi pembayaran.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($payments as $pay):
                        $payId    = (int)$pay['id'];
                        $planLbl  = $pay['plan_name'] ?? strtoupper((string)($pay['membership_tier'] ?? 'VIP'));
                        $amount   = (float)($pay['amount'] ?? 0);
                        $method   = trim((string)($pay['payment_method'] ?? '—'));
                        $status   = strtolower(trim((string)($pay['status'] ?? 'pending')));
                        $dateRaw  = $pay['payment_date'] ?? $pay['created_at'] ?? null;
                        $dateFmt  = $dateRaw ? date('d M Y', strtotime((string)$dateRaw)) : '-';
                        $invCode  = (string)($pay['order_id'] ?? $pay['invoice_code'] ?? ('#' . $payId));

                        $proofFile = trim((string)($pay['proof_image'] ?? ''));
                        $proofUrl  = '';
                        $isPdf     = false;
                        if ($proofFile !== '') {
                            $clean = ltrim($proofFile, '/');
                            if (str_starts_with($clean, 'uploads/')) {
                                $proofUrl = BASE_URL . '/' . $clean;
                            } elseif (str_starts_with($clean, 'payments/')) {
                                $proofUrl = BASE_URL . '/uploads/' . $clean;
                            } else {
                                $proofUrl = BASE_URL . '/uploads/payments/' . $clean;
                            }
                            $isPdf = (strtolower(pathinfo($clean, PATHINFO_EXTENSION)) === 'pdf');
                        }
                    ?>
                    <tr>
                        <td>
                            <div class="fw-bold"><?= e($pay['user_name'] ?? 'Anggota') ?></div>
                            <small style="color: var(--ll-mute);"><?= e($invCode) ?></small>
                        </td>
                        <td><?= e(strtoupper($planLbl)) ?></td>
                        <td><?= $amount <= 0 ? 'Gratis' : formatRupiah($amount) ?></td>
                        <td><?= e($method ?: '—') ?></td>
                        <td><?= e($dateFmt) ?></td>
                        <td>
                            <?php if ($status === 'success'): ?>
                                <span class="ll-pill ll-pill-ok">Lunas</span>
                            <?php elseif ($status === 'pending'): ?>
                                <span class="ll-pill ll-pill-warn">Menunggu</span>
                            <?php else: ?>
                                <span class="ll-pill ll-pill-err">Gagal</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <?php if ($proofUrl !== ''): ?>
                                <button type="button"
                                        class="ll-action-link btn-view-proof"
                                        data-url="<?= e($proofUrl) ?>"
                                        data-pdf="<?= $isPdf ? '1' : '0' ?>"
                                        data-inv="<?= e($invCode) ?>"
                                        data-user="<?= e($pay['user_name'] ?? 'Anggota') ?>"
                                        data-tier="<?= e($planLbl) ?>"
                                        data-amount="<?= e(formatRupiah($amount)) ?>"
                                        data-notes="<?= e($pay['notes'] ?? '') ?>">
                                    Bukti
                                </button>
                            <?php endif; ?>

                            <?php if ($status === 'pending'): ?>
                                <form method="POST" class="d-inline">
                                    <?= getCsrfField() ?>
                                    <input type="hidden" name="payment_id" value="<?= $payId ?>">
                                    <button type="submit" name="action" value="approve_payment" class="ll-action-link" onclick="return confirm('ACC pembayaran <?= e($invCode) ?>?');">ACC</button>
                                    <button type="submit" name="action" value="reject_payment" class="ll-action-link danger" onclick="return confirm('Tolak pembayaran <?= e($invCode) ?>?');">Tolak</button>
                                </form>
                            <?php endif; ?>

                            <form method="POST" class="d-inline">
                                <?= getCsrfField() ?>
                                <input type="hidden" name="action" value="delete_payment">
                                <input type="hidden" name="payment_id" value="<?= $payId ?>">
                                <button type="button" class="ll-action-link danger btn-confirm-delete" data-name="transaksi <?= e($invCode) ?>">Hapus</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="ll-table-footer">
        Menampilkan <?= count($payments) ?> transaksi langganan
    </div>
</div>

<!-- MODAL EDIT / TAMBAH PAKET MEMBERSHIP (Tanpa Kuota & Durasi Pinjam) -->
<div class="modal fade" id="modalPlan" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="save_plan">
            <input type="hidden" name="plan_id" id="planIdInput" value="0">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold" id="modalPlanTitle">Edit Paket Membership</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Nama Paket <span class="text-danger">*</span></label>
                        <input type="text" name="name" id="planNameInput" class="form-control" placeholder="Contoh: VIP" required>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Slug Paket</label>
                        <input type="text" name="slug" id="planSlugInput" class="form-control" placeholder="reguler atau vip" required>
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Harga (Rp)</label>
                        <input type="number" name="price" id="planPriceInput" class="form-control" min="0" step="500" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Masa Aktif Paket (Hari)</label>
                        <input type="number" name="duration_days" id="planDurationInput" class="form-control" min="1" required>
                    </div>
                    <div class="col-md-4">
                        <label class="form-label small fw-semibold">Hak Akses Buku VIP</label>
                        <select name="can_read_premium" id="planPremiumSelect" class="form-select">
                            <option value="0">Tidak (Hanya Reguler)</option>
                            <option value="1">Ya (Semua Buku + VIP)</option>
                        </select>
                    </div>
                </div>

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Deskripsi Paket</label>
                    <input type="text" name="description" id="planDescInput" class="form-control" placeholder="Ringkasan singkat manfaat paket...">
                </div>

                <div class="mb-0">
                    <label class="form-label small fw-semibold">Daftar Fitur <span class="text-muted fw-normal">(1 fitur per baris)</span></label>
                    <textarea name="features_text" id="planFeaturesInput" class="form-control" rows="4" placeholder="Akses SEMUA buku termasuk VIP&#10;Baca online tanpa batas"></textarea>
                </div>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Paket</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL UBAH PAKET ANGGOTA -->
<div class="modal fade" id="modalMemberPlan" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="change_member_plan">
            <input type="hidden" name="user_id" id="mpUserIdInput">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold">Ubah Paket Anggota</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <p class="small text-muted mb-3">Anggota: <strong id="mpUserNameLabel" class="text-dark"></strong></p>

                <div class="mb-3">
                    <label class="form-label small fw-semibold">Pilih Paket Membership</label>
                    <select name="membership_id" id="mpPlanSelect" class="form-select" required>
                        <?php foreach ($plans as $pl): ?>
                            <option value="<?= (int)$pl['id'] ?>">
                                <?= e($pl['name']) ?> (<?= (float)$pl['price'] <= 0 ? 'Gratis' : formatRupiah($pl['price']) ?>)
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="mb-0">
                    <label class="form-label small fw-semibold">Berlaku Sampai <span class="text-muted fw-normal">(kosongkan untuk otomatis +durasi paket VIP / selamanya untuk Reguler)</span></label>
                    <input type="date" name="membership_expires_at" id="mpExpiresInput" class="form-control">
                </div>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL CATAT PEMBAYARAN MANUAL -->
<div class="modal fade" id="modalCreatePayment" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="create_payment">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold">Catat Pembayaran / Aktivasi Paket</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Pilih Anggota <span class="text-danger">*</span></label>
                    <select name="user_id" class="form-select" required>
                        <option value="">-- Pilih Anggota --</option>
                        <?php foreach ($allMembersList as $mbr): ?>
                            <option value="<?= (int)$mbr['id'] ?>"><?= e($mbr['name']) ?> (<?= e($mbr['email']) ?>)</option>
                        <?php endforeach; ?>
                    </select>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Paket Membership <span class="text-danger">*</span></label>
                        <select name="membership_id" id="payPlanSelect" class="form-select" required>
                            <?php foreach ($plans as $pl): ?>
                                <option value="<?= (int)$pl['id'] ?>" data-price="<?= (float)$pl['price'] ?>" <?= strtolower((string)$pl['slug']) === 'vip' ? 'selected' : '' ?>>
                                    <?= e($pl['name']) ?> (<?= (float)$pl['price'] <= 0 ? 'Gratis' : formatRupiah($pl['price']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Nominal (Rp)</label>
                        <input type="number" name="amount" id="payAmountInput" class="form-control" min="0" value="<?= (float)$vipPrice ?>">
                    </div>
                </div>

                <div class="row g-3 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Metode Pembayaran</label>
                        <select name="payment_method" class="form-select">
                            <option value="QRIS">QRIS</option>
                            <option value="DANA">DANA</option>
                            <option value="GoPay">GoPay</option>
                            <option value="Transfer Bank">Transfer Bank</option>
                            <option value="Tunai / Admin">Tunai / Admin</option>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Status Pembayaran</label>
                        <select name="status" class="form-select">
                            <option value="success">Lunas (Aktifkan Langsung)</option>
                            <option value="pending">Menunggu Verifikasi</option>
                        </select>
                    </div>
                </div>

                <div class="mb-0">
                    <label class="form-label small fw-semibold">Catatan (Opsional)</label>
                    <input type="text" name="notes" class="form-control" placeholder="Contoh: Pembayaran perpanjangan VIP">
                </div>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Transaksi</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL PREVIEW BUKTI PEMBAYARAN -->
<div class="modal fade" id="modalProofPreview" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 shadow-lg rounded-4">
            <div class="modal-header border-bottom px-4 py-3">
                <h6 class="modal-title fw-bold">Bukti Pembayaran <span id="proofInvTitle" class="text-primary"></span></h6>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body p-4 text-center">
                <p class="small text-muted mb-3">
                    <strong id="proofUserLabel" class="text-dark"></strong> &bull;
                    Paket <strong id="proofTierLabel"></strong> (<strong id="proofAmountLabel" class="text-primary"></strong>)
                    <span id="proofNotesLabel" class="d-block mt-1"></span>
                </p>
                <img id="proofImgPreview" src="" alt="Bukti Bayar" class="img-fluid rounded-3 border d-none" style="max-height: 55vh;">
                <iframe id="proofPdfPreview" src="" class="w-100 border rounded-3 d-none" style="height: 50vh;"></iframe>
            </div>
            <div class="modal-footer border-top px-4 py-3 justify-content-between">
                <a id="proofFullLink" href="#" target="_blank" class="ll-btn-soft">Buka Penuh</a>
                <button type="button" class="ll-btn-blue" data-bs-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

<?php
$extraJs = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', () => {
    const planModalTitle = document.getElementById('modalPlanTitle');
    const planIdInput    = document.getElementById('planIdInput');
    const planNameInput  = document.getElementById('planNameInput');
    const planSlugInput  = document.getElementById('planSlugInput');
    const planPriceInput = document.getElementById('planPriceInput');
    const planDurInput   = document.getElementById('planDurationInput');
    const planPrem       = document.getElementById('planPremiumSelect');
    const planDesc       = document.getElementById('planDescInput');
    const planFeatures   = document.getElementById('planFeaturesInput');

    document.getElementById('btnAddPlan')?.addEventListener('click', () => {
        planModalTitle.textContent = 'Tambah Paket Membership Baru';
        planIdInput.value    = '0';
        planNameInput.value  = '';
        planSlugInput.value  = '';
        planPriceInput.value = '30000';
        planDurInput.value   = '30';
        planPrem.value       = '0';
        planDesc.value       = '';
        planFeatures.value   = '';
    });

    document.querySelectorAll('.btn-edit-plan').forEach(btn => {
        btn.addEventListener('click', () => {
            planModalTitle.textContent = 'Edit Paket: ' + btn.dataset.name;
            planIdInput.value    = btn.dataset.id;
            planNameInput.value  = btn.dataset.name;
            planSlugInput.value  = btn.dataset.slug;
            planPriceInput.value = btn.dataset.price;
            planDurInput.value   = btn.dataset.duration;
            planPrem.value       = btn.dataset.premium;
            planDesc.value       = btn.dataset.description;
            planFeatures.value   = btn.dataset.features;
        });
    });

    document.querySelectorAll('.btn-change-member-plan').forEach(btn => {
        btn.addEventListener('click', () => {
            document.getElementById('mpUserIdInput').value        = btn.dataset.userId;
            document.getElementById('mpUserNameLabel').textContent = btn.dataset.userName;
            document.getElementById('mpPlanSelect').value         = btn.dataset.planId || '1';
            document.getElementById('mpExpiresInput').value       = btn.dataset.expires || '';
        });
    });

    const payPlanSelect  = document.getElementById('payPlanSelect');
    const payAmountInput = document.getElementById('payAmountInput');
    payPlanSelect?.addEventListener('change', () => {
        const opt = payPlanSelect.options[payPlanSelect.selectedIndex];
        if (opt && payAmountInput) {
            payAmountInput.value = opt.dataset.price || 0;
        }
    });

    const proofModalEl = document.getElementById('modalProofPreview');
    const proofModal = proofModalEl ? new bootstrap.Modal(proofModalEl) : null;
    document.querySelectorAll('.btn-view-proof').forEach(btn => {
        btn.addEventListener('click', () => {
            const url = btn.dataset.url;
            const isPdf = btn.dataset.pdf === '1';
            document.getElementById('proofInvTitle').textContent = btn.dataset.inv;
            document.getElementById('proofUserLabel').textContent = btn.dataset.user;
            document.getElementById('proofTierLabel').textContent = btn.dataset.tier;
            document.getElementById('proofAmountLabel').textContent = btn.dataset.amount;
            document.getElementById('proofNotesLabel').textContent = btn.dataset.notes || '';
            document.getElementById('proofFullLink').href = url;

            const img = document.getElementById('proofImgPreview');
            const pdf = document.getElementById('proofPdfPreview');
            if (isPdf) {
                img.classList.add('d-none');
                pdf.classList.remove('d-none');
                pdf.src = url;
            } else {
                pdf.classList.add('d-none');
                img.classList.remove('d-none');
                img.src = url;
            }
            proofModal?.show();
        });
    });
});
</script>
HTML;
require_once __DIR__ . '/includes/footer.php';
?>
