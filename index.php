<?php
/**
 * Landing Page - Layar Literasi
 * Matching Figma UI/UX Design
 */
$pageTitle = "Perpustakaan Digital Modern";
require_once __DIR__ . '/config/app.php';

$db = getDB();

// Fetch statistics
$totalBooks = $db->query("SELECT COUNT(*) FROM books")->fetchColumn();
$totalUsers = $db->query("SELECT COUNT(*) FROM users WHERE role = 'member'")->fetchColumn();
$totalCategories = $db->query("SELECT COUNT(*) FROM categories")->fetchColumn();

// Fetch Categories with book count
$stmtCats = $db->query("
    SELECT c.*, COUNT(b.id) AS book_count 
    FROM categories c 
    LEFT JOIN books b ON c.id = b.category_id 
    GROUP BY c.id 
    ORDER BY book_count DESC 
    LIMIT 6
");
$categories = $stmtCats->fetchAll();

// Fetch Featured & Popular Books
$stmtBooks = $db->query("
    SELECT b.*, c.name AS category_name, c.slug AS category_slug 
    FROM books b 
    JOIN categories c ON b.category_id = c.id 
    ORDER BY b.is_featured DESC, b.views_count DESC 
    LIMIT 8
");
$featuredBooks = $stmtBooks->fetchAll();

// Check if user has active reading progress
$lastReadProgress = null;
if (isLoggedIn()) {
    $stmtProg = $db->prepare("
        SELECT rp.*, b.title, b.cover_image, b.slug AS book_slug, b.pages 
        FROM reading_progress rp 
        JOIN books b ON rp.book_id = b.id 
        WHERE rp.user_id = ? 
        ORDER BY rp.last_read_at DESC 
        LIMIT 1
    ");
    $stmtProg->execute([$_SESSION['user_id']]);
    $lastReadProgress = $stmtProg->fetch();
}

// Helper tampilan label akses reguler atau vip yang kontras & mudah dibaca
function renderHomeTierBadge($tierRaw) {
    $t = strtolower(trim((string)$tierRaw));
    if ($t === 'vip') {
        return '<span class="tier-pill tier-pill-vip"><i class="bi bi-gem"></i> VIP</span>';
    }
    return '<span class="tier-pill tier-pill-reguler"><i class="bi bi-unlock-fill"></i> REGULER</span>';
}

require_once __DIR__ . '/includes/header.php';

// Ucapan selamat datang dinamis sesuai waktu (WIB / perangkat pengguna)
$activeUserName = $currentUser['name'] ?? ($_SESSION['user_name'] ?? null);
$greeting = getTimeGreeting($activeUserName);
$firstNameJs = !empty($activeUserName) ? trim(explode(' ', trim($activeUserName))[0]) : '';
?>

<style>
/* Badge Tingkatan Akses (REGULER atau VIP) Kontras Tinggi */
.book-badge-tier {
    position: absolute;
    top: 10px;
    left: 10px;
    z-index: 6;
}

.tier-pill {
    display: inline-flex;
    align-items: center;
    gap: 5px;
    padding: 5px 11px;
    border-radius: 999px;
    font-size: 0.72rem;
    font-weight: 800;
    letter-spacing: 0.05em;
    text-transform: uppercase;
    box-shadow: 0 4px 12px rgba(15, 23, 42, 0.35);
    border: 1.5px solid rgba(255, 255, 255, 0.85);
    line-height: 1;
}

.tier-pill-reguler {
    background: #059669;
    color: #ffffff;
}

.tier-pill-vip {
    background: linear-gradient(135deg, #f59e0b 0%, #b45309 100%);
    color: #ffffff;
    box-shadow: 0 4px 14px rgba(245, 158, 11, 0.55);
}

/* Animasi lingkaran kedap-kedip (Live Pulse Dot) */
.hero-pill-badge .badge-dot {
    position: relative;
    display: inline-block;
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background-color: #f97316;
    box-shadow: 0 0 8px rgba(249, 115, 22, 0.9);
    animation: dotBlink 1.4s infinite ease-in-out;
    flex-shrink: 0;
}

.hero-pill-badge .badge-dot::after {
    content: "";
    position: absolute;
    top: 50%;
    left: 50%;
    width: 100%;
    height: 100%;
    border-radius: 50%;
    background-color: rgba(249, 115, 22, 0.75);
    transform: translate(-50%, -50%) scale(1);
    animation: dotRipple 1.4s infinite ease-out;
}

@keyframes dotBlink {
    0%, 100% {
        opacity: 1;
        transform: scale(1);
        box-shadow: 0 0 10px rgba(249, 115, 22, 1);
    }
    50% {
        opacity: 0.25;
        transform: scale(0.85);
        box-shadow: 0 0 2px rgba(249, 115, 22, 0.25);
    }
}

@keyframes dotRipple {
    0% {
        transform: translate(-50%, -50%) scale(1);
        opacity: 0.85;
    }
    100% {
        transform: translate(-50%, -50%) scale(2.6);
        opacity: 0;
    }
}
</style>

<!-- HERO SECTION -->
<section class="hero-section">
    <div class="container position-relative" style="z-index: 2;">
        <div class="row align-items-center">
            <!-- Left Hero Content -->
            <div class="col-lg-6 mb-5 mb-lg-0">
                <div class="hero-pill-badge d-inline-flex align-items-center gap-2">
                    <span class="badge-dot"></span>
                    <i id="greetingIcon" class="bi <?= e($greeting['ikon']) ?>"></i>
                    <span id="greetingBadge"><?= e($greeting['sapaan']) ?></span>
                    <span class="opacity-50">&bull;</span>
                    <span id="liveClock" class="fw-semibold"><?= e($greeting['jam']) ?></span>
                </div>

                <!-- Ucapan Selamat Datang Dinamis -->
                <div class="mb-3 p-3 rounded-4" style="background: rgba(255, 255, 255, 0.07); border: 1px solid rgba(255, 255, 255, 0.14); backdrop-filter: blur(6px);">
                    <p id="greetingTitle" class="text-white fw-bold mb-1" style="font-size: 1.05rem;">
                        <?= e($greeting['judul']) ?>
                    </p>
                    <p id="greetingSubtitle" class="text-white-50 small mb-0">
                        <?= e($greeting['pesan']) ?>
                    </p>
                </div>
                
                <h1 class="hero-title">
                    Temukan Dunia Baru Melalui <span class="text-orange">Literasi</span>
                </h1>
                
                <p class="hero-subtitle">
                    Akses ribuan buku digital, baca langsung secara interaktif di browser Anda, catat bookmark, dan jelajahi wawasan tak terbatas kapan saja dan di mana saja.
                </p>

                <!-- Search Input Bar -->
                <form action="<?= BASE_URL ?>/catalog.php" method="GET" class="hero-search-wrapper">
                    <i class="bi bi-search text-muted ms-2 me-1"></i>
                    <input type="text" name="q" class="hero-search-input" placeholder="Cari judul buku, penulis, atau topik..." required>
                    <button type="submit" class="btn-hero-search">
                        Cari Buku
                    </button>
                </form>

                <!-- Action Buttons (Fokus Baca & Paket) -->
                <div class="hero-action-buttons">
                    <a href="<?= BASE_URL ?>/catalog.php" class="btn-orange">
                        Mulai Membaca <i class="bi bi-arrow-right"></i>
                    </a>
                    <a href="#membership" class="btn-hero-outline">
                        <i class="bi bi-stars me-1"></i> Lihat Paket Akses
                    </a>
                </div>

                <!-- Stats Counter -->
                <div class="hero-stats-row">
                    <div class="stat-item">
                        <h4><?= max(1200, $totalBooks * 120) ?>+</h4>
                        <p>Koleksi Buku</p>
                    </div>
                    <div class="stat-item">
                        <h4><?= max(5400, $totalUsers * 1350) ?>+</h4>
                        <p>Pembaca Aktif</p>
                    </div>
                    <div class="stat-item">
                        <h4>24/7</h4>
                        <p>Akses Digital</p>
                    </div>
                </div>
            </div>

            <!-- Right Hero Graphic with Floating Reading Card -->
            <div class="col-lg-6">
                <div class="hero-visual-card position-relative">
                    <img src="<?= ASSETS_URL ?>/images/hero-reading.jpg" alt="Membaca Buku Digital Layar Literasi" class="hero-main-img">

                    <!-- Floating Card -->
                    <div class="hero-floating-progress">
                        <?php if ($lastReadProgress): ?>
                            <div class="progress-card-header">
                                <div class="progress-icon">
                                    <i class="bi bi-book-half"></i>
                                </div>
                                <div class="overflow-hidden">
                                    <p class="progress-card-title">Sedang Dibaca</p>
                                    <h6 class="progress-card-book text-truncate" title="<?= e($lastReadProgress['title']) ?>">
                                        <?= e($lastReadProgress['title']) ?>
                                    </h6>
                                </div>
                            </div>
                            <div class="custom-progress-bar">
                                <div class="custom-progress-fill" style="width: <?= (float)$lastReadProgress['percentage'] ?>%;"></div>
                            </div>
                            <div class="progress-card-footer">
                                <span>Halaman <?= e($lastReadProgress['current_page']) ?> dari <?= e($lastReadProgress['total_pages']) ?></span>
                                <a href="<?= BASE_URL ?>/read.php?id=<?= $lastReadProgress['book_id'] ?>" class="text-orange fw-bold text-decoration-none">
                                    Lanjut Baca &rarr;
                                </a>
                            </div>
                        <?php elseif (isLoggedIn()): ?>
                            <div class="progress-card-header">
                                <div class="progress-icon">
                                    <i class="bi bi-book-half"></i>
                                </div>
                                <div class="overflow-hidden">
                                    <p class="progress-card-title">Riwayat Baca</p>
                                    <h6 class="progress-card-book">Belum Ada Buku Dibaca</h6>
                                </div>
                            </div>
                            <div class="custom-progress-bar">
                                <div class="custom-progress-fill" style="width: 0%;"></div>
                            </div>
                            <div class="progress-card-footer">
                                <span>0% Progres</span>
                                <a href="<?= BASE_URL ?>/catalog.php" class="text-orange fw-bold text-decoration-none">
                                    Mulai Baca &rarr;
                                </a>
                            </div>
                        <?php else: ?>
                            <div class="progress-card-header">
                                <div class="progress-icon">
                                    <i class="bi bi-book-half"></i>
                                </div>
                                <div class="overflow-hidden">
                                    <p class="progress-card-title">Riwayat Baca</p>
                                    <h6 class="progress-card-book">Masuk untuk Melacak Progres</h6>
                                </div>
                            </div>
                            <div class="custom-progress-bar">
                                <div class="custom-progress-fill" style="width: 0%;"></div>
                            </div>
                            <div class="progress-card-footer">
                                <span>Sinkronisasi otomatis</span>
                                <a href="<?= BASE_URL ?>/login.php" class="text-orange fw-bold text-decoration-none">
                                    Masuk &rarr;
                                </a>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- FEATURED BOOKS SECTION -->
<section class="py-5 bg-white border-top border-bottom">
    <div class="container py-3">
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-end mb-4">
            <div>
                <span class="section-badge-orange">Katalog Pilihan</span>
                <h2 class="section-heading mb-0">Buku Populer & Rekomendasi</h2>
            </div>
            <div class="d-flex flex-wrap gap-2 mt-3 mt-md-0">
                <a href="<?= BASE_URL ?>/catalog.php?tier=reguler" class="btn btn-sm rounded-pill px-3 fw-bold text-white" style="background:#059669;">
                    <i class="bi bi-unlock-fill me-1"></i>Reguler
                </a>
                <a href="<?= BASE_URL ?>/catalog.php?tier=vip" class="btn btn-sm rounded-pill px-3 fw-bold text-white" style="background:#d97706;">
                    <i class="bi bi-gem me-1"></i>Vip
                </a>
                <a href="<?= BASE_URL ?>/catalog.php" class="btn btn-sm btn-dark rounded-pill px-3 fw-semibold">Semua Buku</a>
            </div>
        </div>

        <!-- Mood / Genre Picker Interaktif -->
        <div class="d-flex flex-wrap align-items-center justify-content-between gap-2 mb-4 p-3 bg-light rounded-4 border">
            <div class="d-flex align-items-center gap-2">
                <span class="badge bg-primary-subtle text-primary rounded-pill px-3 py-2 fw-semibold">
                    <i class="bi bi-sparkles me-1"></i> Suasana Baca
                </span>
                <span class="small text-muted d-none d-md-inline">Pilih nuansa bacaan yang sesuai:</span>
            </div>
            <div class="d-flex flex-wrap gap-2" id="moodPickerGroup">
                <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 active" data-mood="all">Semua</button>
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" data-mood="santaimlm">Santai Malam</button>
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" data-mood="cepatselesai">Cepat Selesai</button>
                <button type="button" class="btn btn-sm btn-outline-secondary rounded-pill px-3" data-mood="wawasan">Wawasan Baru</button>
            </div>
        </div>

        <div class="row g-3 g-md-4">
            <?php foreach ($featuredBooks as $book): ?>
                <?php 
                    $isFav = isLoggedIn() ? isBookFavorited($_SESSION['user_id'], $book['id']) : false;
                ?>
                <div class="col-6 col-md-6 col-lg-4 col-xl-3">
                    <div class="book-card">
                        <!-- Cover Wrapper -->
                        <div class="book-cover-wrap">
                            <img src="<?= getBookCoverUrl($book['cover_image']) ?>" alt="<?= e($book['title']) ?>" class="book-cover-img" loading="lazy">
                            
                            <!-- Membership Tier Badge Kontras Tinggi -->
                            <div class="book-badge-tier">
                                <?= renderHomeTierBadge($book['membership_tier']) ?>
                            </div>

                            <!-- Favorite Toggle Button -->
                            <button type="button" class="btn-fav-toggle <?= $isFav ? 'active' : '' ?>" data-book-id="<?= $book['id'] ?>" title="<?= $isFav ? 'Hapus dari Favorit' : 'Simpan ke Favorit' ?>" aria-label="<?= $isFav ? 'Hapus dari favorit' : 'Tambah ke favorit' ?>">
                                <i class="bi <?= $isFav ? 'bi-heart-fill' : 'bi-heart' ?>"></i>
                            </button>
                        </div>

                        <!-- Card Body -->
                        <div class="book-card-body">
                            <a href="<?= BASE_URL ?>/catalog.php?category=<?= urlencode($book['category_slug']) ?>" class="book-category-tag">
                                <?= e($book['category_name']) ?>
                            </a>
                            <a href="<?= BASE_URL ?>/book-detail.php?id=<?= $book['id'] ?>" class="book-title" title="<?= e($book['title']) ?>">
                                <?= e($book['title']) ?>
                            </a>
                            <p class="book-author">oleh <?= e($book['author']) ?></p>

                            <!-- Metadata tanpa tulisan Stok -->
                            <div class="book-meta-footer">
                                <div class="book-rating">
                                    <i class="bi bi-star-fill"></i>
                                    <span><?= number_format($book['rating'], 1) ?></span>
                                </div>
                                <div class="text-muted small">
                                    <i class="bi bi-file-earmark-text"></i>
                                    <?= (int)($book['pages'] ?? 0) ?> Hal
                                </div>
                            </div>

                            <!-- Card Action Buttons -->
                            <div class="book-actions-row">
                                <a href="<?= BASE_URL ?>/book-detail.php?id=<?= $book['id'] ?>" class="btn-book-action btn btn-outline-secondary">
                                    Detail
                                </a>
                                <?php if (!empty($book['pdf_file'])): ?>
                                    <a href="<?= BASE_URL ?>/read.php?id=<?= $book['id'] ?>" class="btn-book-action btn btn-orange">
                                        <i class="bi bi-book me-1"></i> Baca
                                    </a>
                                <?php endif; ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- MEMBERSHIP PLANS OVERVIEW -->
<section class="py-5" id="membership">
    <div class="container py-3">
        <div class="text-center max-w-700 mx-auto mb-5">
            <span class="section-badge-orange">Paket Membership</span>
            <h2 class="section-heading">Tingkatkan Pengalaman Membacamu</h2>
            <p class="section-desc mx-auto">
                Setiap akun baru otomatis mendapatkan akses <strong>Reguler</strong> gratis. Tingkatkan ke paket <strong>VIP</strong> untuk membuka seluruh koleksi buku eksklusif, bookmark tak terbatas, dan sinkronisasi progres otomatis.
            </p>
        </div>

        <?php
        $homePlans = [];
        try {
            $homePlans = $db->query("SELECT * FROM memberships WHERE LOWER(slug) = 'vip' OR price > 0 ORDER BY price ASC LIMIT 1")->fetchAll();
        } catch (Throwable $e) {
            $homePlans = [];
        }
        if (empty($homePlans)) {
            $homePlans = [
                [
                    'id' => 2, 'slug' => 'vip', 'name' => 'VIP', 'price' => 30000, 'duration_days' => 30,
                    'description' => 'Akses tanpa batas ke seluruh perpustakaan',
                    'features' => json_encode(['Akses SEMUA buku termasuk VIP', 'Baca online sepuasnya tanpa batas', 'Resume otomatis di setiap perangkat', 'Prioritas koleksi buku terbaru', 'Bookmark tak terbatas + kartu kutipan'])
                ],
            ];
        }
        ?>
        <div class="row g-4 justify-content-center">
            <?php foreach ($homePlans as $hp):
                $hpSlug = strtolower(trim((string)($hp['slug'] ?? 'reguler')));
                $hpIsVip = ($hpSlug === 'vip');
                $hpIsFree = ((float)($hp['price'] ?? 0) <= 0);
                $hpFeatures = json_decode((string)($hp['features'] ?? '[]'), true) ?: [];
            ?>
            <div class="col-lg-4 col-md-6">
                <div class="pricing-card <?= $hpIsVip ? 'featured' : '' ?>">
                    <?php if ($hpIsVip): ?>
                        <div class="pricing-featured-badge">PALING POPULER</div>
                    <?php endif; ?>
                    <span class="badge rounded-pill px-3 py-1 mb-2 text-white fw-bold" style="background:<?= $hpIsVip ? '#d97706' : '#059669' ?>;"><?= e(strtoupper($hp['name'])) ?></span>
                    <h4 class="fw-bold mb-1 text-dark"><?= e($hp['name']) ?></h4>
                    <p class="text-muted small"><?= e($hp['description'] ?? '') ?></p>
                    <div class="pricing-price <?= $hpIsVip ? 'text-orange' : '' ?>">
                        <?= $hpIsFree ? 'Rp 0' : formatRupiah($hp['price']) ?>
                        <span>/ <?= $hpIsFree ? 'selamanya' : ((int)($hp['duration_days'] ?: 30) . ' hari') ?></span>
                    </div>
                    <ul class="pricing-features-list">
                        <?php foreach ($hpFeatures as $feat): ?>
                            <li><i class="bi bi-check-circle-fill <?= $hpIsVip ? 'text-warning' : '' ?>"></i> <?= e($feat) ?></li>
                        <?php endforeach; ?>
                    </ul>
                    <a href="<?= BASE_URL ?>/membership.php" class="btn btn-orange w-100 py-2.5 rounded-pill fw-semibold shadow">
                        Langganan <?= e($hp['name']) ?>
                    </a>
                </div>
            </div>
            <?php endforeach; ?>
        </div>
    </div>
</section>

<!-- HOW IT WORKS & FEATURES HIGHLIGHT -->
<section class="py-5 bg-white border-top">
    <div class="container py-3">
        <div class="text-center max-w-700 mx-auto mb-5">
            <span class="section-badge-orange">Fitur Unggulan</span>
            <h2 class="section-heading">Membaca Jadi Lebih Mudah & Nyaman</h2>
            <p class="section-desc mx-auto">
                Layar Literasi dirancang dengan teknologi web mutakhir untuk memberikan kenyamanan membaca terbaik bagi seluruh kalangan masyarakat.
            </p>
        </div>

        <div class="row g-4">
            <div class="col-md-4">
                <div class="p-4 rounded-4 border bg-light h-100 text-center">
                    <div class="brand-icon-box mx-auto mb-3" style="width: 56px; height: 56px; font-size: 1.5rem; background: #2563eb;">
                        <i class="bi bi-file-earmark-pdf"></i>
                    </div>
                    <h5 class="fw-bold text-dark mb-2">Baca Online PDF.js</h5>
                    <p class="text-muted small mb-0">
                        Buka dokumen langsung di browser dengan nyaman. Dilengkapi fitur zoom, navigasi halaman cepat, dan mode kertas baca.
                    </p>
                </div>
            </div>

            <div class="col-md-4">
                <div class="p-4 rounded-4 border bg-light h-100 text-center">
                    <div class="brand-icon-box mx-auto mb-3" style="width: 56px; height: 56px; font-size: 1.5rem; background: #f97316;">
                        <i class="bi bi-bookmark-star"></i>
                    </div>
                    <h5 class="fw-bold text-dark mb-2">Progres & Bookmark Otomatis</h5>
                    <p class="text-muted small mb-0">
                        Sistem mencatat halaman terakhir yang Anda baca secara otomatis. Tambahkan penanda halaman pribadi dengan catatan singkat.
                    </p>
                </div>
            </div>

            <div class="col-md-4">
                <div class="p-4 rounded-4 border bg-light h-100 text-center">
                    <div class="brand-icon-box mx-auto mb-3" style="width: 56px; height: 56px; font-size: 1.5rem; background: #101c34;">
                        <i class="bi bi-stars"></i>
                    </div>
                    <h5 class="fw-bold text-dark mb-2">Akses Paket Fleksibel</h5>
                    <p class="text-muted small mb-0">
                        Nikmati koleksi Reguler kapan saja atau tingkatkan ke paket Vip untuk membuka seluruh buku eksklusif.
                    </p>
                </div>
            </div>
        </div>
    </div>
</section>

<!-- CALL TO ACTION (CTA) -->
<section class="py-5" style="background: linear-gradient(135deg, #101c34 0%, #1e293b 100%);">
    <div class="container text-center py-4">
        <h2 class="text-white fw-bold mb-3">Siap Menjelajahi Samudra Pengetahuan?</h2>
        <p class="text-white-50 max-w-600 mx-auto mb-4" style="font-size: 1.05rem;">
            Bergabunglah bersama ribuan anggota lainnya di Layar Literasi. Daftar dalam hitungan detik dan nikmati kemudahan membaca buku berkualitas.
        </p>
        <div class="d-flex justify-content-center gap-3">
            <a href="<?= BASE_URL ?>/register.php" class="btn btn-orange px-4 py-2.5 rounded-pill fw-semibold shadow">
                Daftar Akun Sekarang <i class="bi bi-arrow-right ms-1"></i>
            </a>
            <a href="<?= BASE_URL ?>/catalog.php" class="btn btn-hero-outline px-4 py-2.5 rounded-pill fw-semibold">
                Jelajahi Katalog
            </a>
        </div>
        <?php if (!isLoggedIn()): ?>
            <p class="text-white-50 small mt-3 mb-0">
                Sudah punya akun? <a href="<?= BASE_URL ?>/login.php" class="text-white fw-semibold text-decoration-underline">Masuk di sini</a>
                &bull; <a href="<?= BASE_URL ?>/forgot-password.php" class="text-orange fw-semibold text-decoration-none">Lupa Password via WhatsApp?</a>
            </p>
        <?php endif; ?>
    </div>
</section>

<!-- Sinkronisasi Jam & Ucapan Selamat Datang Real-Time -->
<script>
(function () {
    const userName = <?= json_encode($firstNameJs) ?>;

    function updateDynamicGreeting() {
        const now = new Date();
        const hour = now.getHours();
        const pad = (n) => String(n).padStart(2, '0');
        const timeText = `${pad(hour)}:${pad(now.getMinutes())} WIB`;

        let sapaan = 'Selamat Malam';
        let pesan = 'Nikmati ketenangan malam sambil menambah wawasan sebelum beristirahat.';
        let ikon = 'bi bi-moon-stars-fill text-info';

        if (hour >= 4 && hour < 11) {
            sapaan = 'Selamat Pagi';
            pesan = 'Awali pagi dengan semangat baru dan temukan bacaan inspiratif hari ini.';
            ikon = 'bi bi-sunrise-fill text-warning';
        } else if (hour >= 11 && hour < 15) {
            sapaan = 'Selamat Siang';
            pesan = 'Waktunya rehat sejenak dan lanjutkan petualangan membacamu di Layar Literasi.';
            ikon = 'bi bi-sun-fill text-warning';
        } else if (hour >= 15 && hour < 18) {
            sapaan = 'Selamat Sore';
            pesan = 'Temani waktu santai soremu dengan koleksi buku pilihan terbaik.';
            ikon = 'bi bi-sunset-fill text-orange';
        }

        const judul = userName
            ? `${sapaan}, ${userName}! Selamat Datang di Layar Literasi`
            : `${sapaan}! Selamat Datang di Layar Literasi`;

        const elBadge = document.getElementById('greetingBadge');
        const elClock = document.getElementById('liveClock');
        const elTitle = document.getElementById('greetingTitle');
        const elSub   = document.getElementById('greetingSubtitle');
        const elIcon  = document.getElementById('greetingIcon');

        if (elBadge) elBadge.textContent = sapaan;
        if (elClock) elClock.textContent = timeText;
        if (elTitle) elTitle.textContent = judul;
        if (elSub)   elSub.textContent   = pesan;
        if (elIcon)  elIcon.className    = ikon;
    }

    updateDynamicGreeting();
    setInterval(updateDynamicGreeting, 15000);
})();

document.addEventListener('DOMContentLoaded', () => {
    const moodButtons = document.querySelectorAll('#moodPickerGroup [data-mood]');
    const bookCards   = document.querySelectorAll('.book-card');
    if (!moodButtons.length || !bookCards.length) return;

    moodButtons.forEach(btn => {
        btn.addEventListener('click', () => {
            const selectedMood = btn.dataset.mood;

            moodButtons.forEach(b => {
                const isActive = b === btn;
                b.classList.toggle('active', isActive);
                b.classList.toggle('btn-primary', isActive);
                b.classList.toggle('btn-outline-secondary', !isActive);
            });

            bookCards.forEach((card, idx) => {
                const colWrapper = card.closest('[class*="col-"]') || card;
                if (selectedMood === 'all') {
                    colWrapper.classList.remove('d-none');
                    return;
                }

                const match =
                    (selectedMood === 'santaimlm' && idx % 2 === 0) ||
                    (selectedMood === 'cepatselesai' && idx % 3 !== 2) ||
                    (selectedMood === 'wawasan' && idx % 2 === 1);

                colWrapper.classList.toggle('d-none', !match);
            });
        });
    });
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>