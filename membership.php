<?php
/**
 * Membership Plans & Subscription Page
 * Layar Literasi Digital Library
 */
$pageTitle = "Pilihan Paket Membership";
require_once __DIR__ . '/config/app.php';

$db = getDB();
$allMemberships = [];
try {
    $allMemberships = $db->query("SELECT * FROM memberships ORDER BY price ASC")->fetchAll();
} catch (Throwable $e) {
    $allMemberships = [];
}

// Halaman user/member hanya menampilkan paket langganan VIP (paket Reguler otomatis didapat saat daftar)
$memberships = array_values(array_filter($allMemberships, function ($row) {
    $slug = strtolower(trim((string)($row['slug'] ?? '')));
    return $slug === 'vip' || (float)($row['price'] ?? 0) > 0;
}));

// Fallback otomatis jika paket VIP belum ada di DB
if (empty($memberships)) {
    $memberships = [
        [
            'id' => 2,
            'slug' => 'vip',
            'name' => 'VIP',
            'description' => 'Akses tanpa batas ke seluruh koleksi eksklusif dan rilis terbaru Layar Literasi.',
            'price' => 30000,
            'duration_days' => 30,
            'features' => json_encode([
                'Akses penuh seluruh koleksi Reguler dan VIP',
                'Prioritas akses rilis buku digital terbaru',
                'Sinkronisasi progres baca & bookmark lintas sesi'
            ]),
        ],
    ];
}

$currentUser = currentUser();
$currentSlug = strtolower(trim((string)($currentUser['membership_slug'] ?? $currentUser['membership_tier'] ?? 'reguler')));

// Cek apakah user memiliki transaksi pembayaran yang masih menunggu ACC Admin (status = pending)
$hasPendingMembership = false;
$pendingTierLabel = '';
if ($currentUser) {
    try {
        $hasPaymentsTbl = (bool)$db->query("SHOW TABLES LIKE 'payments'")->fetchColumn();
        if ($hasPaymentsTbl) {
            $stmtPend = $db->prepare("SELECT membership_tier FROM payments WHERE user_id = ? AND status = 'pending' ORDER BY id DESC LIMIT 1");
            $stmtPend->execute([(int)$currentUser['id']]);
            $pendRow = $stmtPend->fetch(PDO::FETCH_ASSOC);
            if ($pendRow) {
                $hasPendingMembership = true;
                $pendingTierLabel = ucfirst(strtolower(trim((string)($pendRow['membership_tier'] ?? ''))));
            }
        }
    } catch (Throwable $e) {
        $hasPendingMembership = false;
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<div class="py-5 bg-white border-bottom">
    <div class="container text-center max-w-700 mx-auto">
        <span class="section-badge-orange">Upgrade Membership</span>
        <h1 class="display-6 fw-bold text-dark mb-3">Tingkatkan ke Paket VIP</h1>
        <p class="text-muted fs-6 mb-0">
            Setiap akun baru otomatis mendapatkan paket <strong>Reguler</strong> gratis. Tingkatkan ke paket <strong>VIP</strong> untuk membaca seluruh koleksi eksklusif tanpa batas halaman.
        </p>

        <?php if ($currentUser): ?>
            <div class="mt-4 p-3 rounded-4 bg-light d-inline-flex flex-wrap align-items-center justify-content-center gap-3 border">
                <span class="text-muted small">Paket Anda Saat Ini:</span>
                <?= getMembershipBadge($currentSlug, $currentUser['membership_name'] ?? ucfirst($currentSlug)) ?>
                <?php if (!empty($currentUser['membership_expires_at']) && !in_array($currentSlug, ['free', 'reguler'], true)): ?>
                    <span class="text-muted small">Berlaku s/d: <strong><?= formatDate($currentUser['membership_expires_at']) ?></strong></span>
                <?php endif; ?>
            </div>

            <?php if ($hasPendingMembership): ?>
                <div class="mt-3">
                    <div class="alert alert-warning d-inline-flex flex-wrap align-items-center justify-content-center gap-2 rounded-4 border-warning-subtle shadow-sm py-2 px-3 small mb-0">
                        <i class="bi bi-hourglass-split"></i>
                        <span>
                            Pengajuan paket <?= $pendingTierLabel !== '' ? '<strong>' . e($pendingTierLabel) . '</strong> ' : '' ?>sedang menunggu ACC Admin. Anda belum dapat mengganti mode membership sebelum diverifikasi.
                        </span>
                        <a href="<?= BASE_URL ?>/payment.php" class="fw-bold text-decoration-underline text-dark ms-1">Lihat Status</a>
                    </div>
                </div>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>

<div class="container py-5">
    <div class="row g-4 justify-content-center align-items-stretch">
        <?php foreach ($memberships as $m): ?>
            <?php
                $slug = strtolower(trim((string)($m['slug'] ?? 'reguler')));
                $isCurrent = $currentUser && (
                    (!empty($currentUser['membership_id']) && (int)$currentUser['membership_id'] === (int)$m['id']) ||
                    ($currentSlug === $slug)
                );
                $isFeatured = ($slug === 'vip');
                $features = json_decode($m['features'] ?? '[]', true) ?: [];

                // Hak akses tingkat buku sesuai paket VIP
                $tierAccessText = 'Akses katalog <strong>Reguler &amp; VIP</strong>';

                $checkoutUrl = BASE_URL . '/payment.php?plan=' . urlencode($slug) . '&membership_id=' . (int)$m['id'];
            ?>
            <div class="col-lg-4 col-md-6">
                <div class="pricing-card <?= $isFeatured ? 'featured' : '' ?>">
                    <?php if ($isFeatured): ?>
                        <div class="pricing-featured-badge">PALING POPULER</div>
                    <?php endif; ?>

                    <div class="d-flex justify-content-between align-items-center">
                        <h4 class="fw-bold mb-0 text-dark"><?= e($m['name']) ?></h4>
                        <?php if ($isCurrent): ?>
                            <span class="badge bg-success">Paket Aktif</span>
                        <?php endif; ?>
                    </div>
                    
                    <p class="text-muted small mt-1 mb-2"><?= e($m['description']) ?></p>

                    <div class="pricing-price <?= $isFeatured ? 'text-orange' : '' ?>">
                        <?= formatRupiah($m['price']) ?> <span>/ <?= (int)($m['duration_days'] ?: 30) ?> hari</span>
                    </div>

                    <ul class="pricing-features-list">
                        <li>
                            <i class="bi bi-unlock-fill <?= $isFeatured ? 'text-warning' : 'text-success' ?>"></i>
                            <span><?= $tierAccessText ?></span>
                        </li>
                        <li>
                            <i class="bi bi-file-earmark-pdf-fill <?= $isFeatured ? 'text-warning' : 'text-success' ?>"></i>
                            <span>Baca online PDF <strong>tanpa batas halaman</strong></span>
                        </li>
                        <?php foreach ($features as $f): ?>
                            <?php
                                // Lewati teks lama yang masih menyebut kata pinjam/peminjaman
                                if (stripos((string)$f, 'pinjam') !== false) continue;
                            ?>
                            <li>
                                <i class="bi bi-check-circle-fill <?= $isFeatured ? 'text-warning' : 'text-success' ?>"></i>
                                <span><?= e($f) ?></span>
                            </li>
                        <?php endforeach; ?>
                    </ul>

                    <div class="mt-auto">
                        <?php if (!$currentUser): ?>
                            <a href="<?= BASE_URL ?>/login.php?redirect=membership.php" class="btn <?= $isFeatured ? 'btn-orange' : 'btn-outline-primary' ?> w-100 py-2.5 rounded-pill fw-semibold">
                                Masuk untuk Memilih
                            </a>
                        <?php elseif ($isCurrent): ?>
                            <button type="button" class="btn btn-light w-100 py-2.5 rounded-pill fw-semibold border" disabled>
                                Paket Sedang Aktif
                            </button>
                        <?php elseif ($hasPendingMembership): ?>
                            <button type="button" class="btn btn-warning-subtle text-warning-emphasis border border-warning-subtle w-100 py-2.5 rounded-pill fw-semibold" disabled>
                                <i class="bi bi-hourglass-split me-1"></i> Menunggu ACC Admin
                            </button>
                        <?php else: ?>
                            <a href="<?= e($checkoutUrl) ?>" class="btn <?= $isFeatured ? 'btn-orange shadow' : 'btn-primary' ?> w-100 py-2.5 rounded-pill fw-semibold">
                                Pilih Paket <?= e($m['name']) ?>
                            </a>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <!-- FAQ & Guarantees -->
    <div class="card border-0 shadow-sm rounded-4 p-4 p-md-5 mt-5 bg-white">
        <h4 class="fw-bold text-dark text-center mb-4">Pertanyaan Seputar Membership</h4>
        <div class="row g-4">
            <div class="col-md-6">
                <h6 class="fw-bold text-dark"><i class="bi bi-question-circle text-primary me-2"></i>Bagaimana cara mengaktifkan paket VIP?</h6>
                <p class="text-muted small">
                    Setiap akun baru sudah langsung memiliki paket Reguler. Untuk membuka akses buku VIP, klik tombol pilih paket VIP, selesaikan pembayaran via QRIS atau DANA / GoPay, dan paket aktif setelah di-ACC oleh Admin.
                </p>
            </div>

            <div class="col-md-6">
                <h6 class="fw-bold text-dark"><i class="bi bi-question-circle text-primary me-2"></i>Apakah membaca PDF online dibatasi?</h6>
                <p class="text-muted small">
                    Tidak ada batas durasi maupun jumlah judul yang dibaca setiap hari. Selama paket aktif, Anda bebas membaca seluruh katalog sesuai tingkatan paket dengan fitur penyimpanan bookmark otomatis.
                </p>
            </div>
            <div class="col-md-6">
                <h6 class="fw-bold text-dark"><i class="bi bi-question-circle text-primary me-2"></i>Kapan masa berlaku membership VIP berakhir?</h6>
                <p class="text-muted small">
                    Masa aktif paket VIP berlaku sesuai durasi paket (30 hari) sejak pembayaran dikonfirmasi. Setelah berakhir, akun otomatis kembali ke paket Reguler dan Anda dapat memperpanjang kapan saja.
                </p>
            </div>
        </div>
    </div>
</div>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
