<?php
require_once __DIR__ . '/config/app.php';

requireLogin();

$db          = getDB();
$currentUser = currentUser();
$userId      = (int)($currentUser['id'] ?? $_SESSION['user_id']);
$uploadsBase = defined('UPLOADS_PATH') ? UPLOADS_PATH : (__DIR__ . '/uploads');
$assetsUrl   = defined('ASSETS_URL') ? ASSETS_URL : (BASE_URL . '/assets');

// 1. Pastikan tabel payments tersedia
$db->exec("
    CREATE TABLE IF NOT EXISTS payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        invoice_code VARCHAR(50) NOT NULL,
        user_id INT NOT NULL,
        membership_id INT NULL,
        membership_tier VARCHAR(30) NOT NULL DEFAULT 'basic',
        amount DECIMAL(12,2) NOT NULL DEFAULT 0.00,
        payment_method VARCHAR(50) NOT NULL DEFAULT 'QRIS',
        proof_image VARCHAR(255) NULL,
        notes VARCHAR(255) NULL,
        status ENUM('pending', 'success', 'failed') NOT NULL DEFAULT 'pending',
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_user_id (user_id),
        INDEX idx_status (status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// 2. Cek apakah user masih memiliki transaksi pending (belum di-ACC Admin)
$stmtPending = $db->prepare("SELECT * FROM payments WHERE user_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
$stmtPending->execute([$userId]);
$pendingPayment = $stmtPending->fetch(PDO::FETCH_ASSOC);
if (!$pendingPayment) {
    $pendingPayment = null;
}

// 3. Daftar paket membership berbayar (paket Reguler otomatis didapat saat daftar akun)
$plansBySlug = [
    'vip' => ['id' => 2, 'slug' => 'vip', 'name' => 'VIP', 'price' => 30000, 'duration_days' => 30, 'description' => 'Akses tanpa batas ke seluruh koleksi Reguler dan VIP selama 30 hari.'],
];

$plansById = [];
$hasMembershipsTbl = false;
try {
    $hasMembershipsTbl = (bool)$db->query("SHOW TABLES LIKE 'memberships'")->fetchColumn();
    if ($hasMembershipsTbl) {
        foreach ($db->query("SELECT * FROM memberships ORDER BY id ASC")->fetchAll() as $row) {
            $slugKey = strtolower(trim((string)($row['slug'] ?? $row['name'] ?? '')));
            $rowPrice = (float)($row['price'] ?? 0);
            if ($slugKey !== '' && ($rowPrice > 0 || $slugKey === 'vip')) {
                $plansBySlug[$slugKey] = [
                    'id'            => (int)$row['id'],
                    'slug'          => $slugKey,
                    'name'          => $row['name'] ?? ucfirst($slugKey),
                    'price'         => $rowPrice > 0 ? $rowPrice : ($plansBySlug[$slugKey]['price'] ?? 30000),
                    'duration_days' => (int)($row['duration_days'] ?? 30),
                    'description'   => $row['description'] ?? ($plansBySlug[$slugKey]['description'] ?? ''),
                ];
                $plansById[(int)$row['id']] = $plansBySlug[$slugKey];
            }
        }
    }
} catch (Throwable $e) {
    // Fallback ke konfigurasi bawaan
}

// 4. Tentukan paket terpilih (hanya paket berbayar / VIP)
$rawSlug = strtolower(trim((string)($_GET['plan'] ?? $_GET['tier'] ?? $_POST['plan'] ?? '')));
$rawId   = (int)($_GET['membership_id'] ?? $_GET['id'] ?? $_POST['membership_id'] ?? 0);

if (!$pendingPayment && in_array($rawSlug, ['free', 'reguler'], true)) {
    setFlash('info', 'Paket Reguler sudah aktif otomatis saat Anda membuat akun. Silakan pilih paket VIP untuk upgrade.');
    redirect('membership.php');
}

if ($rawSlug !== '' && isset($plansBySlug[$rawSlug])) {
    $selectedPlan = $plansBySlug[$rawSlug];
} elseif ($rawId > 0 && isset($plansById[$rawId])) {
    $selectedPlan = $plansById[$rawId];
} else {
    $selectedPlan = $plansBySlug['vip'] ?? reset($plansBySlug);
}

if ($pendingPayment) {
    $pSlug = strtolower(trim((string)($pendingPayment['membership_tier'] ?? '')));
    $pId   = (int)($pendingPayment['membership_id'] ?? 0);
    if ($pSlug !== '' && isset($plansBySlug[$pSlug])) {
        $selectedPlan = $plansBySlug[$pSlug];
    } elseif ($pId > 0 && isset($plansById[$pId])) {
        $selectedPlan = $plansById[$pId];
    }
}

// 5. Pastikan hanya paket berbayar yang diproses ke pembayaran
$isFreePlan = (in_array($selectedPlan['slug'], ['free', 'reguler'], true) || (float)$selectedPlan['price'] <= 0);

if (!$pendingPayment && $isFreePlan) {
    setFlash('info', 'Paket Reguler sudah aktif otomatis saat Anda membuat akun. Silakan pilih paket VIP untuk upgrade.');
    redirect('membership.php');
}

// 6. Cari file gambar QRIS di assets/images/
$qrisImageUrl = '';
foreach (['qris.png', 'qris.jpg', 'qris.jpeg', 'qris.webp'] as $qFile) {
    $qPath = __DIR__ . '/assets/images/' . $qFile;
    if (is_file($qPath)) {
        $qrisImageUrl = $assetsUrl . '/images/' . $qFile . '?v=' . filemtime($qPath);
        break;
    }
}

$rawMethod = strtolower(trim((string)($_GET['method'] ?? $_POST['payment_method'] ?? 'qris')));
$isDanaTab = false;
if (strpos($rawMethod, 'dana') !== false) {
    $isDanaTab = true;
}
if (strpos($rawMethod, 'gopay') !== false) {
    $isDanaTab = true;
}

// 7. Proses Submit Pembayaran
$errorMsg = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    if ($pendingPayment) {
        $errorMsg = 'Anda masih memiliki transaksi yang menunggu ACC Admin. Tidak dapat mengubah paket sebelum diverifikasi.';
    } else {
        $paymentMethod = trim((string)($_POST['payment_method'] ?? 'QRIS'));
        $senderName    = trim((string)($_POST['sender_name'] ?? ''));

        if ($senderName === '') {
            $errorMsg = 'Nama pengirim / pemilik akun wajib diisi.';
        } else {
            $proofFileName = null;
            if (!empty($_FILES['proof_image']['name']) && $_FILES['proof_image']['error'] === UPLOAD_ERR_OK) {
                $ext = strtolower(pathinfo($_FILES['proof_image']['name'], PATHINFO_EXTENSION));
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'pdf'], true)) {
                    $errorMsg = 'Format bukti pembayaran harus JPG, PNG, WEBP, atau PDF.';
                } elseif ($_FILES['proof_image']['size'] > 3 * 1024 * 1024) {
                    $errorMsg = 'Ukuran file bukti pembayaran maksimal 3 MB.';
                } else {
                    $uploadDir = $uploadsBase . '/payments';
                    if (!is_dir($uploadDir)) {
                        mkdir($uploadDir, 0755, true);
                    }
                    $proofFileName = 'PAY_' . date('YmdHis') . '_' . $userId . '.' . $ext;
                    if (!move_uploaded_file($_FILES['proof_image']['tmp_name'], $uploadDir . '/' . $proofFileName)) {
                        $errorMsg = 'Gagal menyimpan file bukti pembayaran.';
                    }
                }
            }

            if ($errorMsg === '') {
                try {
                    $invoiceCode = 'INV-' . date('Ymd') . '-' . strtoupper(substr(uniqid(), -5));
                    $nowStr      = date('Y-m-d H:i:s');
                    $colMeta     = $db->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_ASSOC);
                    $insertData  = [];

                    foreach ($colMeta as $col) {
                        $field   = $col['Field'];
                        $type    = strtolower((string)$col['Type']);
                        $isNull  = ($col['Null'] === 'YES');
                        $default = $col['Default'];
                        $extra   = strtolower((string)$col['Extra']);

                        if (strpos($extra, 'auto_increment') !== false) {
                            continue;
                        }

                        if ($field === 'user_id') {
                            $insertData[$field] = $userId;
                        } elseif ($field === 'membership_id') {
                            $insertData[$field] = (int)$selectedPlan['id'];
                        } elseif (in_array($field, ['membership_tier', 'plan_slug', 'tier', 'package'], true)) {
                            $insertData[$field] = $selectedPlan['slug'];
                        } elseif (in_array($field, ['amount', 'total_amount', 'total_price', 'price', 'nominal'], true)) {
                            $insertData[$field] = (float)$selectedPlan['price'];
                        } elseif (in_array($field, ['payment_method', 'method', 'metode_pembayaran'], true)) {
                            $insertData[$field] = $paymentMethod;
                        } elseif (in_array($field, ['invoice_code', 'transaction_code', 'order_id', 'reference_number', 'payment_code', 'kode_transaksi'], true)) {
                            $insertData[$field] = $invoiceCode;
                        } elseif (in_array($field, ['proof_image', 'payment_proof', 'proof', 'bukti_pembayaran', 'receipt'], true)) {
                            $insertData[$field] = $proofFileName;
                        } elseif (in_array($field, ['notes', 'note', 'description', 'keterangan'], true)) {
                            $insertData[$field] = 'Pengirim: ' . $senderName;
                        } elseif ($field === 'status') {
                            $insertData[$field] = 'pending';
                        } elseif ($field === 'paid_at') {
                            $insertData[$field] = null;
                        } elseif (in_array($field, ['created_at', 'updated_at'], true)) {
                            $insertData[$field] = $nowStr;
                        } elseif (!$isNull && $default === null) {
                            $isNumericCol = false;
                            foreach (['int', 'decimal', 'float', 'double'] as $numType) {
                                if (strpos($type, $numType) !== false) {
                                    $isNumericCol = true;
                                    break;
                                }
                            }
                            if ($isNumericCol) {
                                $insertData[$field] = 0;
                            } elseif (strpos($type, 'date') !== false) {
                                $insertData[$field] = $nowStr;
                            } else {
                                $insertData[$field] = '';
                            }
                        }
                    }

                    $colsSql = implode(', ', array_map(function ($c) {
                        return "`{$c}`";
                    }, array_keys($insertData)));
                    $valsSql = implode(', ', array_fill(0, count($insertData), '?'));
                    $db->prepare("INSERT INTO payments ({$colsSql}) VALUES ({$valsSql})")->execute(array_values($insertData));

                    setFlash('success', 'Konfirmasi pembayaran (' . $invoiceCode . ') berhasil dikirim! Menunggu ACC Admin untuk mengaktifkan paket ' . $selectedPlan['name'] . '.');
                    redirect('payment.php?plan=' . urlencode($selectedPlan['slug']));
                } catch (Throwable $e) {
                    $errorMsg = 'Gagal menyimpan transaksi: ' . $e->getMessage();
                }
            }
        }
    }
}

// 8. Riwayat transaksi user
$payColsList = $db->query("SHOW COLUMNS FROM payments")->fetchAll(PDO::FETCH_COLUMN);
if ($hasMembershipsTbl && in_array('membership_id', $payColsList, true)) {
    $stmtHistory = $db->prepare("SELECT p.*, m.slug AS joined_slug FROM payments p LEFT JOIN memberships m ON p.membership_id = m.id WHERE p.user_id = ? ORDER BY p.id DESC LIMIT 5");
} else {
    $stmtHistory = $db->prepare("SELECT * FROM payments WHERE user_id = ? ORDER BY id DESC LIMIT 5");
}
$stmtHistory->execute([$userId]);
$myPayments = $stmtHistory->fetchAll();

$flash     = getFlash();
$csrfToken = function_exists('generateCsrfToken') ? generateCsrfToken() : '';
$pageTitle = 'Pembayaran Paket ' . $selectedPlan['name'];
require_once __DIR__ . '/includes/header.php';
?>

<style>
    .checkout-wrapper { position: relative; z-index: 15; }
    .method-switch-btn { position: relative; z-index: 20; cursor: pointer !important; pointer-events: auto !important; }
    .qris-zoom-trigger { cursor: zoom-in !important; pointer-events: auto !important; transition: transform 0.2s ease; }
    .qris-zoom-trigger:hover { transform: scale(1.02); }
    #qrisZoomOverlay { display: none; position: fixed; inset: 0; background: rgba(15, 23, 42, 0.85); z-index: 99999; align-items: center; justify-content: center; padding: 1rem; }
</style>

<div class="container py-5 checkout-wrapper">
    <div class="row justify-content-center">
        <div class="col-lg-10">
            <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
                <div>
                    <h1 class="h3 fw-bold text-dark mb-1">Checkout Paket Membership</h1>
                    <p class="text-muted small mb-0">Pilih metode pembayaran QRIS atau Transfer DANA / GoPay di bawah ini.</p>
                </div>

                <?php if ($pendingPayment): ?>
                    <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-3 py-2">
                        <i class="bi bi-lock-fill me-1"></i> Paket Terkunci (Menunggu ACC Admin)
                    </span>
                <?php else: ?>
                    <a href="<?= BASE_URL ?>/membership.php" class="btn btn-sm btn-outline-secondary rounded-pill px-3 fw-semibold">
                        <i class="bi bi-arrow-left me-1"></i> Detail Paket VIP
                    </a>
                <?php endif; ?>
            </div>

            <?php if ($flash): ?>
                <div class="alert alert-<?= e($flash['type']) ?> rounded-4 border-0 shadow-sm mb-4"><?= e($flash['message']) ?></div>
            <?php endif; ?>

            <?php if ($errorMsg !== ''): ?>
                <div class="alert alert-danger rounded-4 border-0 shadow-sm mb-4"><i class="bi bi-exclamation-triangle-fill me-2"></i><?= e($errorMsg) ?></div>
            <?php endif; ?>

            <div class="row g-4">
                <!-- Kiri: Paket & Metode Bayar -->
                <div class="col-md-5">
                    <div class="card border-0 shadow-sm rounded-4 p-4 h-100 bg-white">
                        <div class="d-flex justify-content-between align-items-center mb-3">
                            <span class="text-muted small fw-semibold">Paket Dipilih</span>
                            <?= getTierBadge($selectedPlan['slug']) ?>
                        </div>
                        <h3 class="fw-bold text-dark mb-1">Paket <?= e($selectedPlan['name']) ?></h3>
                        <h2 class="fw-extrabold text-primary mb-2"><?= formatRupiah($selectedPlan['price']) ?> <small class="fs-6 text-muted fw-normal">/ 30 hari</small></h2>
                        <p class="text-muted small mb-3"><?= e($selectedPlan['description']) ?></p>

                        <hr class="my-3">

                        <h6 class="fw-bold text-dark small text-uppercase mb-2">1. Pilih Metode Bayar</h6>
                        <div class="row g-2 mb-3">
                            <div class="col-6">
                                <button type="button" id="btnSelectQris" class="btn w-100 text-start p-2 rounded-3 border method-switch-btn <?= !$isDanaTab ? 'border-primary bg-primary-subtle text-primary fw-bold' : 'bg-white text-dark' ?>">
                                    <i class="bi bi-qr-code-scan d-block fs-5 mb-1"></i>
                                    <span class="small d-block">QRIS</span>
                                </button>
                            </div>
                            <div class="col-6">
                                <button type="button" id="btnSelectDana" class="btn w-100 text-start p-2 rounded-3 border method-switch-btn <?= $isDanaTab ? 'border-primary bg-primary-subtle text-primary fw-bold' : 'bg-white text-dark' ?>">
                                    <i class="bi bi-wallet2 d-block fs-5 mb-1"></i>
                                    <span class="small d-block">DANA / GoPay</span>
                                </button>
                            </div>
                        </div>

                        <!-- Panel QRIS -->
                        <div id="panelQris" class="p-3 rounded-4 bg-light border text-center <?= $isDanaTab ? 'd-none' : '' ?>">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold text-dark small">Pembayaran via QRIS</span>
                                <span class="badge bg-success-subtle text-success rounded-pill" style="font-size:0.7rem;">Semua E-Wallet</span>
                            </div>
                            <?php if ($qrisImageUrl !== ''): ?>
                                <img src="<?= e($qrisImageUrl) ?>" id="qrisThumbnailImg" alt="QRIS Cintami Mega Ayu Silviana" class="img-fluid rounded-3 border bg-white p-2 mb-2 qris-zoom-trigger" style="max-height:200px;">
                                <div class="mb-2">
                                    <button type="button" id="btnZoomQris" class="btn btn-sm btn-outline-dark rounded-pill px-3">
                                        <i class="bi bi-zoom-in me-1"></i>Perbesar QRIS
                                    </button>
                                </div>
                            <?php else: ?>
                                <div class="py-3 px-2 rounded-3 bg-white border mb-2">
                                    <i class="bi bi-qr-code-scan text-dark" style="font-size:3rem;"></i>
                                    <div class="small fw-semibold text-dark mt-1">Scan QRIS</div>
                                    <small class="text-muted d-block" style="font-size:0.7rem;">Simpan gambar di <code>assets/images/qris.png</code></small>
                                </div>
                            <?php endif; ?>
                            <div class="fw-bold text-dark small">a.n. Cintami Mega Ayu Silviana</div>
                            <small class="text-muted d-block mt-1" style="font-size:0.75rem;">Klik gambar QRIS untuk memperbesar.</small>
                        </div>

                        <!-- Panel DANA / GoPay -->
                        <div id="panelDana" class="p-3 rounded-4 bg-light border <?= !$isDanaTab ? 'd-none' : '' ?>">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold text-dark small">Transfer ke DANA</span>
                                <span class="badge bg-primary-subtle text-primary rounded-pill" style="font-size:0.7rem;">DANA & GoPay</span>
                            </div>
                            <div class="p-3 rounded-3 bg-white border mb-2">
                                <small class="text-muted d-block">Nomor Tujuan DANA</small>
                                <div class="d-flex justify-content-between align-items-center mt-1">
                                    <span class="fw-bold text-primary fs-5">0819-4613-9233</span>
                                    <button type="button" id="btnCopyDana" class="btn btn-sm btn-outline-primary rounded-pill px-2">
                                        <i class="bi bi-clipboard me-1"></i>Salin
                                    </button>
                                </div>
                                <div class="fw-semibold text-dark small mt-1">a.n. Aufa Sascha Muhammad</div>
                            </div>
                            <small class="text-muted d-block" style="font-size:0.75rem;">Transfer melalui <strong>DANA</strong> maupun <strong>GoPay</strong> diarahkan ke nomor DANA di atas.</small>
                        </div>
                    </div>
                </div>

                <!-- Kanan: Form Konfirmasi atau Status Menunggu ACC -->
                <div class="col-md-7">
                    <div class="card border-0 shadow-sm rounded-4 p-4 bg-white h-100">
                        <?php if ($pendingPayment): ?>
                            <?php
                                $pKode = $pendingPayment['invoice_code'] ?? $pendingPayment['transaction_code'] ?? $pendingPayment['order_id'] ?? ('#' . $pendingPayment['id']);
                                $pNom  = $pendingPayment['amount'] ?? $pendingPayment['total_amount'] ?? $selectedPlan['price'];
                            ?>
                            <div class="text-center py-4 my-auto">
                                <div class="d-inline-flex align-items-center justify-content-center rounded-circle bg-warning-subtle text-warning-emphasis mb-3" style="width:64px;height:64px;">
                                    <i class="bi bi-hourglass-split fs-2"></i>
                                </div>
                                <h4 class="fw-bold text-dark mb-2">Menunggu Persetujuan (ACC) Admin</h4>
                                <p class="text-muted small mx-auto mb-4" style="max-width:430px;">
                                    Pengajuan paket <strong><?= e($selectedPlan['name']) ?></strong> Anda sedang diperiksa Admin. Anda <strong>belum bisa mengganti mode membership</strong> sampai diverifikasi.
                                </p>
                                <div class="p-3 rounded-4 bg-light border text-start mx-auto mb-4" style="max-width:430px;">
                                    <div class="d-flex justify-content-between small mb-2"><span class="text-muted">No. Invoice</span><span class="fw-bold"><?= e($pKode) ?></span></div>
                                    <div class="d-flex justify-content-between small mb-2"><span class="text-muted">Paket</span><span><?= getTierBadge($selectedPlan['slug']) ?></span></div>
                                    <div class="d-flex justify-content-between small mb-2"><span class="text-muted">Metode</span><span class="fw-semibold"><?= e($pendingPayment['payment_method'] ?? '-') ?></span></div>
                                    <div class="d-flex justify-content-between small mb-2"><span class="text-muted">Nominal</span><span class="fw-bold text-primary"><?= formatRupiah($pNom) ?></span></div>
                                    <div class="d-flex justify-content-between small"><span class="text-muted">Status</span><?= getStatusBadge('pending') ?></div>
                                </div>
                                <a href="<?= BASE_URL ?>/catalog.php" class="btn btn-outline-primary rounded-pill px-4 py-2 fw-semibold">Kembali ke Katalog Buku</a>
                            </div>
                        <?php else: ?>
                            <h5 class="fw-bold text-dark mb-3"><i class="bi bi-check2-square text-primary me-2"></i>2. Konfirmasi Pembayaran</h5>
                            <form method="POST" enctype="multipart/form-data">
                                <input type="hidden" name="csrf_token" value="<?= e($csrfToken) ?>">
                                <input type="hidden" name="plan" value="<?= e($selectedPlan['slug']) ?>">
                                <input type="hidden" name="payment_method" id="paymentMethodInput" value="<?= $isDanaTab ? 'Transfer DANA / GoPay' : 'QRIS' ?>">

                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Metode Terpilih</label>
                                    <input type="text" id="paymentMethodDisplay" class="form-control rounded-3 bg-light fw-semibold text-primary" value="<?= $isDanaTab ? 'Transfer DANA / GoPay (ke DANA 0819-4613-9233)' : 'QRIS (a.n. Cintami Mega Ayu Silviana)' ?>" readonly>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Nama Pengirim / Pemilik Akun <span class="text-danger">*</span></label>
                                    <input type="text" name="sender_name" class="form-control rounded-3" value="<?= e($currentUser['name'] ?? '') ?>" placeholder="Masukkan nama pengirim" required>
                                </div>

                                <div class="mb-3">
                                    <label class="form-label small fw-semibold">Upload Bukti Pembayaran</label>
                                    <input type="file" name="proof_image" class="form-control rounded-3" accept=".jpg,.jpeg,.png,.webp,.pdf">
                                    <small class="text-muted">Format: JPG, PNG, WEBP, atau PDF (Maks. 3 MB).</small>
                                </div>

                                <div class="alert alert-info rounded-3 border-0 small py-2 mb-4">
                                    <i class="bi bi-info-circle-fill me-1"></i> Paket <strong><?= e($selectedPlan['name']) ?></strong> aktif setelah pembayaran di-ACC oleh Admin.
                                </div>

                                <div class="d-grid gap-2">
                                    <button type="submit" class="btn btn-orange rounded-pill py-2 fw-bold shadow-sm">
                                        <i class="bi bi-send-check-fill me-1"></i> Kirim Konfirmasi Pembayaran (<?= formatRupiah($selectedPlan['price']) ?>)
                                    </button>
                                    <a href="<?= BASE_URL ?>/membership.php" class="btn btn-light rounded-pill py-2 small text-muted">Kembali ke Daftar Paket</a>
                                </div>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            </div>

            <!-- Riwayat Transaksi -->
            <?php if (!empty($myPayments)): ?>
                <div class="card border-0 shadow-sm rounded-4 p-4 mt-4 bg-white">
                    <h6 class="fw-bold text-dark mb-3">Riwayat Transaksi Membership Anda</h6>
                    <div class="table-responsive">
                        <table class="table align-middle table-sm mb-0 small">
                            <thead class="table-light text-muted">
                                <tr><th>No. Invoice</th><th>Paket</th><th>Metode</th><th>Nominal</th><th>Status</th><th>Tanggal</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($myPayments as $mp): ?>
                                    <tr>
                                        <td class="fw-semibold"><?= e($mp['invoice_code'] ?? $mp['transaction_code'] ?? $mp['order_id'] ?? ('#' . $mp['id'])) ?></td>
                                        <td><?= getTierBadge((string)($mp['membership_tier'] ?? $mp['joined_slug'] ?? 'basic')) ?></td>
                                        <td><?= e($mp['payment_method'] ?? '-') ?></td>
                                        <td class="fw-semibold"><?= formatRupiah($mp['amount'] ?? $mp['total_amount'] ?? 0) ?></td>
                                        <td><?= getStatusBadge((string)($mp['status'] ?? 'pending')) ?></td>
                                        <td class="text-muted"><?= formatDateTime($mp['created_at'] ?? null) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- Modal Perbesar QRIS -->
<?php if ($qrisImageUrl !== ''): ?>
<div id="qrisZoomOverlay" role="dialog" aria-modal="true">
    <div class="bg-white rounded-4 p-4 text-center shadow-lg position-relative" style="max-width:420px;width:100%;">
        <button type="button" id="btnCloseQrisZoom" class="btn-close position-absolute top-0 end-0 m-3" aria-label="Tutup"></button>
        <span class="badge bg-success-subtle text-success rounded-pill px-3 py-1 mb-2">Scan QRIS Pembayaran</span>
        <h6 class="fw-bold text-dark mb-1">a.n. Cintami Mega Ayu Silviana</h6>
        <div class="text-primary fw-bold mb-3"><?= formatRupiah($selectedPlan['price']) ?> (Paket <?= e($selectedPlan['name']) ?>)</div>
        <img src="<?= e($qrisImageUrl) ?>" alt="QRIS Cintami Mega Ayu Silviana" class="img-fluid rounded-3 border p-2 bg-white mb-3" style="max-height:65vh;">
        <button type="button" id="btnCloseQrisZoomBottom" class="btn btn-dark rounded-pill w-100 py-2 fw-semibold">Tutup Tampilan QRIS</button>
    </div>
</div>
<?php endif; ?>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const btnQris       = document.getElementById('btnSelectQris');
    const btnDana       = document.getElementById('btnSelectDana');
    const panelQris     = document.getElementById('panelQris');
    const panelDana     = document.getElementById('panelDana');
    const methodInput   = document.getElementById('paymentMethodInput');
    const methodDisplay = document.getElementById('paymentMethodDisplay');
    const activeCls     = ['border-primary', 'bg-primary-subtle', 'text-primary', 'fw-bold'];
    const inactiveCls   = ['bg-white', 'text-dark'];

    function setMethod(type) {
        if (!panelQris) return;
        if (!panelDana) return;
        if (!btnQris) return;
        if (!btnDana) return;

        const isDana = (type === 'dana');
        panelQris.classList.toggle('d-none', isDana);
        panelDana.classList.toggle('d-none', !isDana);

        btnDana.classList.remove(...(isDana ? inactiveCls : activeCls));
        btnDana.classList.add(...(isDana ? activeCls : inactiveCls));
        btnQris.classList.remove(...(isDana ? activeCls : inactiveCls));
        btnQris.classList.add(...(isDana ? inactiveCls : activeCls));

        if (methodInput) {
            methodInput.value = isDana ? 'Transfer DANA / GoPay' : 'QRIS';
        }
        if (methodDisplay) {
            methodDisplay.value = isDana ? 'Transfer DANA / GoPay (ke DANA 0819-4613-9233)' : 'QRIS (a.n. Cintami Mega Ayu Silviana)';
        }
    }

    if (btnQris) {
        btnQris.addEventListener('click', function () {
            setMethod('qris');
        });
    }
    if (btnDana) {
        btnDana.addEventListener('click', function () {
            setMethod('dana');
        });
    }

    const overlay     = document.getElementById('qrisZoomOverlay');
    const openZoom    = function () {
        if (overlay) {
            overlay.style.display = 'flex';
        }
    };
    const closeZoom   = function () {
        if (overlay) {
            overlay.style.display = 'none';
        }
    };

    const thumb       = document.getElementById('qrisThumbnailImg');
    const btnZoom     = document.getElementById('btnZoomQris');
    const btnCloseTop = document.getElementById('btnCloseQrisZoom');
    const btnCloseBot = document.getElementById('btnCloseQrisZoomBottom');

    if (thumb) thumb.addEventListener('click', openZoom);
    if (btnZoom) btnZoom.addEventListener('click', openZoom);
    if (btnCloseTop) btnCloseTop.addEventListener('click', closeZoom);
    if (btnCloseBot) btnCloseBot.addEventListener('click', closeZoom);
    if (overlay) {
        overlay.addEventListener('click', function (e) {
            if (e.target === overlay) {
                closeZoom();
            }
        });
    }
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            closeZoom();
        }
    });

    const btnCopy = document.getElementById('btnCopyDana');
    if (btnCopy) {
        btnCopy.addEventListener('click', function () {
            const onCopied = function () {
                btnCopy.innerHTML = '<i class="bi bi-check2 me-1"></i>Tersalin';
                btnCopy.classList.replace('btn-outline-primary', 'btn-success');
                setTimeout(function () {
                    btnCopy.innerHTML = '<i class="bi bi-clipboard me-1"></i>Salin';
                    btnCopy.classList.replace('btn-success', 'btn-outline-primary');
                }, 2000);
            };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText('081946139233').then(onCopied);
            } else {
                const inp = document.createElement('input');
                inp.value = '081946139233';
                document.body.appendChild(inp);
                inp.select();
                document.execCommand('copy');
                document.body.removeChild(inp);
                onCopied();
            }
        });
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>