<?php
/**
 * Book Detail Page with Interactive 3D Book Cover
 * Layar Literasi Digital Library
 */
require_once __DIR__ . '/config/app.php';

$bookId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($bookId <= 0) {
    redirect('catalog.php');
}

$db = getDB();

// Pastikan tabel ulasan tersedia otomatis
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
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Increment views count
$db->prepare("UPDATE books SET views_count = views_count + 1 WHERE id = ?")->execute([$bookId]);

// Fetch book details
$stmt = $db->prepare("
    SELECT b.*, c.name AS category_name, c.slug AS category_slug 
    FROM books b 
    JOIN categories c ON b.category_id = c.id 
    WHERE b.id = ? 
    LIMIT 1
");
$stmt->execute([$bookId]);
$book = $stmt->fetch();

if (!$book) {
    setFlash('danger', 'Buku tidak ditemukan.');
    redirect('catalog.php');
}

$pageTitle = $book['title'];
$currentUser = currentUser();

// Proses kirim rating bintang & komentar
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['submit_review'])) {
    $reviewerName = isLoggedIn()
        ? trim((string)($currentUser['name'] ?? 'Pembaca'))
        : trim((string)($_POST['reviewer_name'] ?? ''));
    $ratingVal = (int)($_POST['rating'] ?? 0);
    $commentText = trim((string)($_POST['comment'] ?? ''));
    $userIdVal = isLoggedIn() ? (int)$currentUser['id'] : null;

    if ($reviewerName !== '' && $ratingVal >= 1 && $ratingVal <= 5 && $commentText !== '') {
        $stmtInsertRev = $db->prepare("
            INSERT INTO book_reviews (book_id, user_id, reviewer_name, rating, comment, created_at)
            VALUES (?, ?, ?, ?, ?, NOW())
        ");
        $stmtInsertRev->execute([$bookId, $userIdVal, $reviewerName, $ratingVal, $commentText]);

        // Perbarui rata-rata rating buku di tabel books agar sinkron
        $stmtAvg = $db->prepare("SELECT ROUND(AVG(rating), 1) FROM book_reviews WHERE book_id = ?");
        $stmtAvg->execute([$bookId]);
        $newAvg = (float)$stmtAvg->fetchColumn();
        if ($newAvg > 0) {
            $db->prepare("UPDATE books SET rating = ? WHERE id = ?")->execute([$newAvg, $bookId]);
        }

        setFlash('success', 'Terima kasih! Rating bintang dan ulasan Anda telah ditambahkan.');
        redirect('book-detail.php?id=' . $bookId . '#ulasan');
    } else {
        setFlash('danger', 'Harap lengkapi nama, pilih rating 1–5 bintang, dan tulis komentar Anda.');
        redirect('book-detail.php?id=' . $bookId . '#ulasan');
    }
}

// Access check
$access = canAccessBook($currentUser, $book);

// Check if favorited
$isFav = isLoggedIn() ? isBookFavorited($currentUser['id'], $book['id']) : false;

// Check user's current reading progress
$readingProgress = isLoggedIn() ? getUserReadingProgress($currentUser['id'], $book['id']) : null;

// Deteksi file PDF untuk Baca Online
$hasPdfFile = false;
$rawPdf = trim((string)($book['pdf_file'] ?? ''));
if ($rawPdf !== '') {
    $hasPdfFile = true;
}

// Hitung ketebalan buku 3D secara dinamis berdasarkan jumlah halaman (18px - 52px)
$totalPagesNum = max(60, (int)($book['pages'] ?? 150));
$bookThickness = max(18, min(52, (int)round($totalPagesNum / 7)));

// Statistik & Daftar Ulasan Pembaca
$stmtRevStats = $db->prepare("SELECT COALESCE(AVG(rating), 0) AS avg_rating, COUNT(*) AS total_reviews FROM book_reviews WHERE book_id = ?");
$stmtRevStats->execute([$bookId]);
$revStats = $stmtRevStats->fetch();

$totalReviews = (int)($revStats['total_reviews'] ?? 0);
$displayRating = $totalReviews > 0 ? round((float)$revStats['avg_rating'], 1) : (float)$book['rating'];

$starBreakdown = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
$stmtDist = $db->prepare("SELECT rating, COUNT(*) AS total FROM book_reviews WHERE book_id = ? GROUP BY rating");
$stmtDist->execute([$bookId]);
foreach ($stmtDist->fetchAll() as $rowDist) {
    $rKey = (int)$rowDist['rating'];
    if (isset($starBreakdown[$rKey])) {
        $starBreakdown[$rKey] = (int)$rowDist['total'];
    }
}

$stmtReviews = $db->prepare("SELECT * FROM book_reviews WHERE book_id = ? ORDER BY created_at DESC");
$stmtReviews->execute([$bookId]);
$reviewsList = $stmtReviews->fetchAll();

// Ambil daftar paket berbayar / VIP aktif (paket Reguler sudah otomatis didapat saat membuat akun)
$paketList = [];
try {
    $stmtPaket = $db->query("SELECT * FROM memberships WHERE price > 0 OR LOWER(slug) = 'vip' ORDER BY price ASC LIMIT 3");
    $paketList = $stmtPaket->fetchAll();
} catch (Throwable $e) {
    $paketList = [];
}

// Blok Baca Juga 1: Kategori yang sama
$stmtRelated = $db->prepare("
    SELECT b.*, c.name AS category_name, c.slug AS category_slug 
    FROM books b 
    JOIN categories c ON b.category_id = c.id 
    WHERE b.category_id = ? AND b.id != ? 
    ORDER BY b.views_count DESC 
    LIMIT 4
");
$stmtRelated->execute([$book['category_id'], $book['id']]);
$relatedBooks = $stmtRelated->fetchAll();

// Blok Baca Juga 2: Karya Penulis yang sama
$stmtAuthorBooks = $db->prepare("
    SELECT b.*, c.name AS category_name, c.slug AS category_slug 
    FROM books b 
    JOIN categories c ON b.category_id = c.id 
    WHERE b.author = ? AND b.id != ? 
    ORDER BY b.views_count DESC 
    LIMIT 4
");
$stmtAuthorBooks->execute([$book['author'], $book['id']]);
$authorBooks = $stmtAuthorBooks->fetchAll();

// Blok Baca Juga 3: Populer & Pilihan Lainnya (lintas kategori)
$stmtPopularBooks = $db->prepare("
    SELECT b.*, c.name AS category_name, c.slug AS category_slug 
    FROM books b 
    JOIN categories c ON b.category_id = c.id 
    WHERE b.id != ? AND b.category_id != ?
    ORDER BY b.views_count DESC, b.rating DESC 
    LIMIT 4
");
$stmtPopularBooks->execute([$book['id'], $book['category_id']]);
$popularBooks = $stmtPopularBooks->fetchAll();

require_once __DIR__ . '/includes/header.php';
?>

<style>
/* Interactive 3D Book Showcase */
.book-3d-wrapper {
    padding: 12px 0 6px;
    user-select: none;
}

.book-3d-stage {
    perspective: 1200px;
    width: 220px;
    height: 305px;
    margin: 0 auto;
    display: flex;
    align-items: center;
    justify-content: center;
    cursor: grab;
    position: relative;
}

.book-3d-stage:active {
    cursor: grabbing;
}

.book-3d-object {
    width: 100%;
    height: 100%;
    position: relative;
    transform-style: preserve-3d;
    transform: rotateY(-22deg) rotateX(6deg);
    transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1);
    will-change: transform;
}

.book-3d-object.is-interacting {
    transition: transform 0.06s linear;
}

/* Sampul Depan */
.book-3d-front {
    position: absolute;
    inset: 0;
    border-radius: 3px 10px 10px 3px;
    overflow: hidden;
    background: #1e293b;
    transform: translateZ(calc(var(--book-thickness) / 2));
    box-shadow: 0 18px 34px rgba(15, 23, 42, 0.24);
    backface-visibility: hidden;
}

.book-3d-front img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}

/* Lekukan Engsel Jilid di Sisi Kiri Cover */
.book-3d-crease {
    position: absolute;
    top: 0;
    bottom: 0;
    left: 0;
    width: 18px;
    background: linear-gradient(
        90deg,
        rgba(0, 0, 0, 0.42) 0%,
        rgba(255, 255, 255, 0.24) 24%,
        rgba(0, 0, 0, 0.2) 52%,
        rgba(255, 255, 255, 0.08) 72%,
        transparent 100%
    );
    pointer-events: none;
    z-index: 2;
}

/* Kilau Cahaya Dinamis Mengikuti Mouse */
.book-3d-glare {
    position: absolute;
    inset: 0;
    background: radial-gradient(
        circle at 35% 30%,
        rgba(255, 255, 255, 0.38) 0%,
        rgba(255, 255, 255, 0.08) 40%,
        rgba(255, 255, 255, 0) 70%
    );
    mix-blend-mode: screen;
    pointer-events: none;
    z-index: 3;
}

/* Tumpukan Kertas Halaman di Sisi Kanan */
.book-3d-pages {
    position: absolute;
    top: 4px;
    bottom: 4px;
    right: 0;
    width: var(--book-thickness);
    background: repeating-linear-gradient(
        90deg,
        #ffffff 0px,
        #f8fafc 2px,
        #cbd5e1 2px,
        #e2e8f0 3px
    );
    transform: rotateY(90deg) translateZ(calc(var(--book-thickness) / 2 - 3px));
    border-top: 1px solid #cbd5e1;
    border-bottom: 1px solid #cbd5e1;
    box-shadow: inset 0 0 10px rgba(15, 23, 42, 0.14);
}

/* Punggung Buku (Spine) di Sisi Kiri */
.book-3d-spine {
    position: absolute;
    top: 0;
    bottom: 0;
    left: 0;
    width: var(--book-thickness);
    background: linear-gradient(180deg, #0f172a 0%, #1e293b 50%, #0f172a 100%);
    transform: rotateY(-90deg) translateZ(calc(var(--book-thickness) / 2));
    display: flex;
    align-items: center;
    justify-content: center;
    overflow: hidden;
    border-radius: 3px 0 0 3px;
    box-shadow: inset 0 0 8px rgba(0, 0, 0, 0.5);
}

.book-3d-spine span {
    writing-mode: vertical-rl;
    transform: rotate(180deg);
    color: rgba(255, 255, 255, 0.85);
    font-size: 0.68rem;
    font-weight: 700;
    letter-spacing: 0.06em;
    text-transform: uppercase;
    white-space: nowrap;
    max-height: 260px;
    overflow: hidden;
    text-overflow: ellipsis;
}

/* Sampul Belakang */
.book-3d-back {
    position: absolute;
    inset: 0;
    border-radius: 10px 3px 3px 10px;
    background: linear-gradient(135deg, #1e293b 0%, #0f172a 100%);
    transform: rotateY(180deg) translateZ(calc(var(--book-thickness) / 2));
    box-shadow: 0 20px 40px rgba(15, 23, 42, 0.25);
}

/* Bayangan Lantai Bawah Buku */
.book-3d-floor-shadow {
    width: 185px;
    height: 18px;
    margin: 14px auto 0;
    background: radial-gradient(ellipse at center, rgba(15, 23, 42, 0.28) 0%, rgba(15, 23, 42, 0) 72%);
    border-radius: 50%;
    transition: transform 0.22s ease;
}

/* Book Spine Peek: Punggung Buku Terkait Interaktif */
.spine-rack {
    display: flex;
    align-items: flex-end;
    justify-content: center;
    gap: 8px;
    padding: 10px 8px 6px;
    background: linear-gradient(180deg, #f8fafc 0%, #e2e8f0 100%);
    border-radius: 12px;
    border-bottom: 4px solid #94a3b8;
}

.spine-strip {
    width: 34px;
    height: 112px;
    border-radius: 4px 4px 2px 2px;
    display: flex;
    align-items: center;
    justify-content: center;
    text-decoration: none;
    box-shadow: 2px 4px 8px rgba(15, 23, 42, 0.22), inset 1px 0 2px rgba(255, 255, 255, 0.25);
    transform: translateY(0);
    transition: transform 0.22s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.22s ease;
    overflow: hidden;
}

.spine-strip:hover,
.spine-strip.is-active {
    transform: translateY(-9px) scale(1.04);
    box-shadow: 0 10px 18px rgba(15, 23, 42, 0.28), inset 1px 0 3px rgba(255, 255, 255, 0.35);
}

.spine-strip span {
    writing-mode: vertical-rl;
    transform: rotate(180deg);
    color: rgba(255, 255, 255, 0.92);
    font-size: 0.64rem;
    font-weight: 700;
    letter-spacing: 0.04em;
    max-height: 98px;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
}

/* Cursor Glow Halus pada Panel Detail */
.cursor-glow-surface {
    position: relative;
    overflow: hidden;
    --glow-x: 50%;
    --glow-y: 50%;
    --glow-opacity: 0;
}

.cursor-glow-surface::before {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: radial-gradient(
        340px circle at var(--glow-x) var(--glow-y),
        rgba(59, 130, 246, 0.11),
        rgba(249, 115, 22, 0.04) 45%,
        transparent 75%
    );
    opacity: var(--glow-opacity);
    transition: opacity 0.25s ease;
    pointer-events: none;
    z-index: 2;
}

.cursor-glow-surface > * {
    position: relative;
    z-index: 3;
}

/* Pemilih Rating Bintang Interaktif */
.star-picker {
    display: inline-flex;
    flex-direction: row-reverse;
    gap: 6px;
}

.star-picker input {
    display: none;
}

.star-picker label {
    font-size: 1.65rem;
    color: #cbd5e1;
    cursor: pointer;
    transition: color 0.15s ease, transform 0.15s ease;
    margin: 0;
    line-height: 1;
}

.star-picker label:hover,
.star-picker label:hover ~ label,
.star-picker input:checked ~ label {
    color: #f59e0b;
    transform: scale(1.08);
}

/* Kotak Terpisah Khusus Paket */
.paket-section-card {
    background: linear-gradient(180deg, #f8fafc 0%, #ffffff 100%);
    border: 1px solid #dbeafe !important;
}
</style>

<!-- Breadcrumb -->
<div class="py-3 bg-white border-bottom">
    <div class="container">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-0" style="font-size: 0.85rem;">
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/index.php" class="text-decoration-none">Beranda</a></li>
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/catalog.php" class="text-decoration-none">Katalog Buku</a></li>
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/catalog.php?category=<?= urlencode($book['category_slug']) ?>" class="text-decoration-none"><?= e($book['category_name']) ?></a></li>
                <li class="breadcrumb-item active text-truncate" aria-current="page" style="max-width: 250px;"><?= e($book['title']) ?></li>
            </ol>
        </nav>
    </div>
</div>

<div class="container py-5">
    <div class="row g-5">
        <!-- Left: Book Cover 3D, Baca Online, & Kartu Paket Terpisah -->
        <div class="col-lg-4">
            <div class="sticky-top" style="top: 90px; z-index: 10;">
                <!-- KARTU 1: Sampul 3D & Aksi Baca PDF Online -->
                <div class="card border-0 shadow-sm rounded-4 p-4 text-center mb-4">
                    <!-- Interactive 3D Book Container -->
                    <div class="book-3d-wrapper mb-2" id="book3dWrapper">
                        <div class="book-3d-stage" id="book3dStage" style="--book-thickness: <?= $bookThickness ?>px;">
                            <div class="book-3d-object" id="book3dObject">
                                <!-- Sampul Depan -->
                                <div class="book-3d-front">
                                    <img src="<?= getBookCoverUrl($book['cover_image']) ?>" alt="<?= e($book['title']) ?>">
                                    <div class="book-3d-crease"></div>
                                    <div class="book-3d-glare" id="book3dGlare"></div>
                                    <div class="position-absolute top-0 end-0 m-3" style="z-index: 4;">
                                        <?= getTierBadge($book['membership_tier']) ?>
                                    </div>
                                </div>

                                <!-- Tumpukan Halaman Kertas -->
                                <div class="book-3d-pages"></div>

                                <!-- Punggung Buku -->
                                <div class="book-3d-spine">
                                    <span><?= e($book['title']) ?></span>
                                </div>

                                <!-- Sampul Belakang -->
                                <div class="book-3d-back"></div>
                            </div>
                        </div>
                        <div class="book-3d-floor-shadow" id="book3dShadow"></div>
                        <small class="text-muted d-inline-block mt-2" style="font-size: 0.74rem;">
                            <i class="bi bi-badge-3d text-primary me-1"></i> Geser kursor di atas buku untuk memutar 3D
                        </small>
                    </div>

                    <?php if (!empty($relatedBooks)): ?>
                    <!-- Book Spine Peek: Punggung Buku Terkait Interaktif -->
                    <div class="spine-peek-box mt-2 mb-3 pt-3 border-top text-start">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="small fw-semibold text-muted" style="font-size: 0.74rem;">
                                <i class="bi bi-collection text-primary me-1"></i> Intip Punggung Buku Terkait
                            </span>
                            <span class="badge bg-light text-secondary border" style="font-size: 0.68rem;"><?= count($relatedBooks) ?> Buku</span>
                        </div>

                        <div class="spine-rack" id="spineRack">
                            <?php
                                $spinePalettes = [
                                    'linear-gradient(180deg, #1e3a8a 0%, #0f172a 100%)',
                                    'linear-gradient(180deg, #9a3412 0%, #431407 100%)',
                                    'linear-gradient(180deg, #065f46 0%, #022c22 100%)',
                                    'linear-gradient(180deg, #4c1d95 0%, #1e1b4b 100%)',
                                ];
                            ?>
                            <?php foreach ($relatedBooks as $idx => $sb): ?>
                                <?php $bgSpine = $spinePalettes[$idx % count($spinePalettes)]; ?>
                                <a href="<?= BASE_URL ?>/book-detail.php?id=<?= (int)$sb['id'] ?>"
                                   class="spine-strip"
                                   style="background: <?= $bgSpine ?>;"
                                   data-title="<?= e($sb['title']) ?>"
                                   data-author="<?= e($sb['author']) ?>"
                                   data-rating="<?= number_format((float)$sb['rating'], 1) ?>"
                                   aria-label="<?= e($sb['title']) ?>">
                                    <span><?= e($sb['title']) ?></span>
                                </a>
                            <?php endforeach; ?>
                        </div>

                        <div class="spine-preview-card mt-2 p-2 rounded-3 bg-light border" id="spinePreviewCard">
                            <div class="fw-bold text-dark small text-truncate" id="spinePreviewTitle">Arahkan ke punggung buku</div>
                            <div class="d-flex justify-content-between align-items-center mt-0.5" style="font-size: 0.72rem;">
                                <span class="text-muted text-truncate pe-2" id="spinePreviewAuthor">untuk mengintip detail</span>
                                <span class="text-warning fw-semibold flex-shrink-0" id="spinePreviewRating"></span>
                            </div>
                        </div>
                    </div>
                    <?php endif; ?>

                    <!-- Favorite Button -->
                    <div class="d-flex justify-content-center gap-2 mb-3">
                        <button type="button" class="btn btn-fav-toggle-text <?= $isFav ? 'active' : '' ?>" data-book-id="<?= $book['id'] ?>" title="<?= $isFav ? 'Hapus dari Favorit' : 'Tambah ke Favorit' ?>">
                            <i class="bi <?= $isFav ? 'bi-heart-fill' : 'bi-heart' ?>"></i>
                            <span><?= $isFav ? 'Tersimpan di Favorit' : 'Tambah ke Favorit' ?></span>
                        </button>
                    </div>

                    <!-- Primary Action: Fokus Baca PDF Online Saja -->
                    <div class="d-grid gap-2">
                        <?php if (!$access['allowed']): ?>
                            <?php if (!empty($access['need_login'])): ?>
                                <div class="alert alert-light border text-start small mb-2 rounded-3">
                                    <i class="bi bi-lock-fill text-primary me-1"></i> Buku ini termasuk koleksi <strong>Gratis</strong> untuk akun terdaftar. Masuk untuk langsung membaca.
                                </div>
                                <a href="<?= BASE_URL ?>/login.php?redirect=<?= urlencode($_SERVER['REQUEST_URI']) ?>" class="btn btn-primary py-2.5 rounded-pill fw-semibold">
                                    <i class="bi bi-box-arrow-in-right me-1"></i> Masuk untuk Baca Online
                                </a>
                            <?php elseif (!empty($access['need_upgrade'])): ?>
                                <div class="alert alert-warning text-start small mb-2 border-0 rounded-3">
                                    <i class="bi bi-gem me-1"></i> Buku ini khusus akses paket <strong><?= e($access['required_tier']) ?></strong>.
                                </div>
                                <a href="<?= BASE_URL ?>/membership.php" class="btn btn-warning py-2.5 rounded-pill fw-bold text-dark shadow-sm">
                                    <i class="bi bi-stars me-1"></i> Buka dengan Paket <?= e($access['required_tier']) ?>
                                </a>
                            <?php endif; ?>
                        <?php else: ?>
                            <?php if ($hasPdfFile): ?>
                                <div class="text-start mb-1">
                                    <span class="badge bg-success-subtle text-success border border-success-subtle rounded-pill px-2.5 py-1" style="font-size: 0.72rem;">
                                        <i class="bi bi-check-circle-fill me-1"></i> Siap Dibaca Online
                                    </span>
                                </div>
                                <a href="<?= BASE_URL ?>/read.php?id=<?= $book['id'] ?>" class="btn btn-orange py-2.5 rounded-pill fw-semibold shadow">
                                    <i class="bi bi-book-half me-1"></i> Baca Online Sekarang
                                </a>
                            <?php else: ?>
                                <button type="button" class="btn btn-secondary py-2.5 rounded-pill" disabled>
                                    File PDF Belum Tersedia
                                </button>
                            <?php endif; ?>
                        <?php endif; ?>
                    </div>

                    <!-- Reading Progress if exists -->
                    <?php if ($readingProgress): ?>
                        <div class="mt-4 pt-3 border-top text-start">
                            <div class="d-flex justify-content-between align-items-center mb-1">
                                <span class="small fw-semibold text-dark">Progres Membaca Anda</span>
                                <span class="badge bg-light text-primary border"><?= (float)$readingProgress['percentage'] ?>%</span>
                            </div>
                            <div class="progress" style="height: 6px;">
                                <div class="progress-bar bg-warning" role="progressbar" style="width: <?= (float)$readingProgress['percentage'] ?>%;"></div>
                            </div>
                            <small class="text-muted d-block mt-1">Halaman <?= $readingProgress['current_page'] ?> dari <?= $readingProgress['total_pages'] ?></small>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- KARTU 2 (TERPISAH JELAS): Pembelian Paket Akses -->
                <div class="card border-0 shadow-sm rounded-4 p-4 text-start paket-section-card">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <span class="badge bg-primary-subtle text-primary border border-primary-subtle rounded-pill px-2.5 py-1" style="font-size: 0.72rem;">
                            <i class="bi bi-box2-heart me-1"></i> Pembelian Paket
                        </span>
                        <span class="text-muted" style="font-size: 0.72rem;">Opsional</span>
                    </div>

                    <h6 class="fw-bold text-dark mb-1">Paket Baca Layar Literasi</h6>
                    <p class="text-muted small mb-3">
                        Paket Reguler sudah aktif otomatis saat membuat akun. Pilih paket VIP untuk membuka seluruh koleksi buku eksklusif tanpa batas.
                    </p>

                    <?php if (!empty($paketList)): ?>
                        <div class="d-flex flex-column gap-2 mb-3">
                            <?php foreach ($paketList as $pkt): ?>
                                <?php
                                    $pktName  = $pkt['name'] ?? ($pkt['title'] ?? 'Paket VIP');
                                    $pktSlug  = strtolower(trim((string)($pkt['slug'] ?? '')));
                                    $pktPrice = (int)($pkt['price'] ?? 0);
                                    if ($pktPrice <= 0 && $pktSlug !== 'vip') {
                                        continue;
                                    }
                                ?>
                                <div class="p-2.5 rounded-3 bg-white border d-flex justify-content-between align-items-center">
                                    <div>
                                        <div class="fw-semibold text-dark small"><?= e($pktName) ?></div>
                                        <small class="text-muted" style="font-size: 0.72rem;">
                                            Rp <?= number_format($pktPrice, 0, ',', '.') ?>
                                        </small>
                                    </div>
                                    <a href="<?= BASE_URL ?>/membership.php" class="btn btn-sm btn-outline-primary rounded-pill px-3">
                                        Pilih
                                    </a>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <div class="bg-white border rounded-3 p-2.5 mb-3" style="font-size: 0.75rem;">
                        <div class="fw-semibold text-dark mb-1">Alur Singkat Aktivasi Paket:</div>
                        <div class="text-muted">1. Pilih Paket → 2. Konfirmasi Pembayaran → 3. Langsung Baca Semua Buku</div>
                    </div>

                    <a href="<?= BASE_URL ?>/membership.php" class="btn btn-outline-primary w-100 rounded-pill fw-semibold btn-sm py-2">
                        <i class="bi bi-grid-1x2 me-1"></i> Lihat & Beli Paket
                    </a>
                </div>
            </div>
        </div>

        <!-- Right: Book Synopsis, Specifications, Ulasan, & Blok Baca Juga -->
        <div class="col-lg-8">
            <!-- Panel Informasi Utama Buku -->
            <div class="card border-0 shadow-sm rounded-4 p-4 p-md-5 bg-white mb-4">
                <a href="<?= BASE_URL ?>/catalog.php?category=<?= urlencode($book['category_slug']) ?>" class="badge bg-light text-primary border px-3 py-1.5 rounded-pill fw-semibold text-decoration-none mb-2 d-inline-block">
                    <?= e($book['category_name']) ?>
                </a>
                
                <h1 class="h2 fw-bold text-dark mb-2"><?= e($book['title']) ?></h1>
                
                <p class="fs-5 text-muted mb-4">
                    Penulis: <strong class="text-dark"><?= e($book['author']) ?></strong>
                </p>

                <!-- Quick Stats Badges (Tanpa Stok) -->
                <div class="d-flex flex-wrap gap-3 p-3 bg-light rounded-4 mb-4">
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-star-fill text-warning fs-5"></i>
                        <div>
                            <span class="d-block fw-bold lh-1"><?= number_format($displayRating, 1) ?></span>
                            <small class="text-muted" style="font-size: 0.75rem;">Rating Pembaca</small>
                        </div>
                    </div>
                    <div class="border-end mx-2 d-none d-sm-block"></div>
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-chat-square-text text-info fs-5"></i>
                        <div>
                            <span class="d-block fw-bold lh-1"><?= number_format($totalReviews) ?></span>
                            <small class="text-muted" style="font-size: 0.75rem;">Ulasan</small>
                        </div>
                    </div>
                    <div class="border-end mx-2 d-none d-sm-block"></div>
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-eye text-primary fs-5"></i>
                        <div>
                            <span class="d-block fw-bold lh-1"><?= number_format($book['views_count']) ?></span>
                            <small class="text-muted" style="font-size: 0.75rem;">Kali Dilihat</small>
                        </div>
                    </div>
                    <div class="border-end mx-2 d-none d-sm-block"></div>
                    <div class="d-flex align-items-center gap-2">
                        <i class="bi bi-file-earmark-text text-secondary fs-5"></i>
                        <div>
                            <span class="d-block fw-bold lh-1"><?= $book['pages'] ?> Hal</span>
                            <small class="text-muted" style="font-size: 0.75rem;">Jumlah Halaman</small>
                        </div>
                    </div>
                </div>

                <!-- Synopsis -->
                <h4 class="fw-bold text-dark mb-3">Sinopsis & Ringkasan Buku</h4>
                <div class="text-secondary lh-lg mb-5" style="white-space: pre-line;">
                    <?= e($book['description'] ?: 'Belum ada deskripsi lengkap untuk buku ini.') ?>
                </div>

                <!-- Book Information Table -->
                <h5 class="fw-bold text-dark mb-3">Informasi Detail Buku</h5>
                <div class="table-responsive">
                    <table class="table table-bordered mb-0">
                        <tbody>
                            <tr>
                                <th class="bg-light text-muted w-25">Judul Buku</th>
                                <td><?= e($book['title']) ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light text-muted">Penulis</th>
                                <td><?= e($book['author']) ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light text-muted">Penerbit</th>
                                <td><?= e($book['publisher']) ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light text-muted">Tahun Terbit</th>
                                <td><?= !empty($book['publication_year']) ? e($book['publication_year']) : '-' ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light text-muted">Nomor ISBN</th>
                                <td><code><?= e($book['isbn'] ?: 'N/A') ?></code></td>
                            </tr>
                            <tr>
                                <th class="bg-light text-muted">Kategori</th>
                                <td><?= e($book['category_name']) ?></td>
                            </tr>
                            <tr>
                                <th class="bg-light text-muted">Format Tersedia</th>
                                <td>
                                    <span class="badge bg-danger me-1"><i class="bi bi-filetype-pdf me-1"></i>Baca Online (PDF Viewer)</span>
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </div>

            <!-- BAGIAN ULASAN: Tepat di bawah informasi utama buku -->
            <div class="card border-0 shadow-sm rounded-4 p-4 p-md-5 bg-white mb-5" id="ulasan">
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
                    <div>
                        <h4 class="fw-bold text-dark mb-1">Rating Bintang & Ulasan Pembaca</h4>
                        <p class="text-muted small mb-0">Bagikan kesanmu setelah membaca buku ini.</p>
                    </div>
                    <div class="text-end">
                        <div class="fs-4 fw-bold text-dark lh-1">
                            <i class="bi bi-star-fill text-warning me-1"></i><?= number_format($displayRating, 1) ?> <span class="fs-6 text-muted fw-normal">/ 5.0</span>
                        </div>
                        <small class="text-muted"><?= $totalReviews ?> ulasan tercatat</small>
                    </div>
                </div>

                <!-- Ringkasan Distribusi Bintang 5 -> 1 -->
                <div class="p-3 bg-light rounded-4 mb-4">
                    <?php for ($s = 5; $s >= 1; $s--): ?>
                        <?php
                            $countStar = $starBreakdown[$s];
                            $pctStar   = $totalReviews > 0 ? round(($countStar / $totalReviews) * 100) : 0;
                        ?>
                        <div class="d-flex align-items-center gap-2 mb-1.5">
                            <span class="small fw-semibold text-dark" style="width: 42px;"><?= $s ?> <i class="bi bi-star-fill text-warning"></i></span>
                            <div class="progress flex-grow-1" style="height: 8px; background-color: #e2e8f0;">
                                <div class="progress-bar bg-warning" role="progressbar" style="width: <?= $pctStar ?>%;"></div>
                            </div>
                            <span class="small text-muted text-end" style="width: 32px;"><?= $countStar ?></span>
                        </div>
                    <?php endfor; ?>
                </div>

                <!-- Form Tambah Rating & Komentar -->
                <form method="POST" action="<?= BASE_URL ?>/book-detail.php?id=<?= $book['id'] ?>#ulasan" class="border rounded-4 p-3 p-md-4 mb-4 bg-light-subtle">
                    <?= getCsrfField() ?>
                    <div class="mb-3">
                        <label class="form-label fw-semibold text-dark small d-block mb-1">Pilih Rating Bintang</label>
                        <div class="star-picker">
                            <input type="radio" id="star5" name="rating" value="5" required><label for="star5" title="5 Bintang">★</label>
                            <input type="radio" id="star4" name="rating" value="4"><label for="star4" title="4 Bintang">★</label>
                            <input type="radio" id="star3" name="rating" value="3"><label for="star3" title="3 Bintang">★</label>
                            <input type="radio" id="star2" name="rating" value="2"><label for="star2" title="2 Bintang">★</label>
                            <input type="radio" id="star1" name="rating" value="1"><label for="star1" title="1 Bintang">★</label>
                        </div>
                    </div>

                    <?php if (!isLoggedIn()): ?>
                        <div class="mb-3">
                            <label for="reviewer_name" class="form-label fw-semibold text-dark small">Nama Anda</label>
                            <input type="text" class="form-control rounded-3" id="reviewer_name" name="reviewer_name" required placeholder="Masukkan nama Anda">
                        </div>
                    <?php else: ?>
                        <div class="mb-2 small text-muted">
                            Mengulas sebagai <strong class="text-dark"><?= e($currentUser['name'] ?? 'Anggota') ?></strong>
                        </div>
                    <?php endif; ?>

                    <div class="mb-3">
                        <label for="comment" class="form-label fw-semibold text-dark small">Komentar</label>
                        <textarea class="form-control rounded-3" id="comment" name="comment" rows="3" required placeholder="Tulis komentar atau ulasan Anda mengenai isi buku ini..."></textarea>
                    </div>

                    <button type="submit" name="submit_review" class="btn btn-primary rounded-pill px-4 fw-semibold">
                        <i class="bi bi-send me-1"></i> Kirim Ulasan
                    </button>
                </form>

                <!-- Daftar Komentar Pembaca -->
                <?php if (!empty($reviewsList)): ?>
                    <div class="d-flex flex-column gap-3">
                        <?php foreach ($reviewsList as $rev): ?>
                            <div class="p-3 rounded-4 border bg-white">
                                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                                    <div>
                                        <strong class="text-dark"><?= e($rev['reviewer_name']) ?></strong>
                                        <div class="text-warning small">
                                            <?php for ($i = 1; $i <= 5; $i++): ?>
                                                <i class="bi <?= $i <= (int)$rev['rating'] ? 'bi-star-fill' : 'bi-star' ?>"></i>
                                            <?php endfor; ?>
                                        </div>
                                    </div>
                                    <small class="text-muted"><?= formatDate($rev['created_at']) ?></small>
                                </div>
                                <p class="text-secondary mb-0 mt-2 small lh-base" style="white-space: pre-line;"><?= e($rev['comment']) ?></p>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php else: ?>
                    <p class="text-muted text-center small py-3 mb-0">Belum ada ulasan untuk buku ini. Jadilah pembaca pertama yang memberi rating!</p>
                <?php endif; ?>
            </div>

            <!-- BANYAK BLOK BACA JUGA -->
            <!-- Blok Baca Juga 1: Kategori yang Sama -->
            <?php if (!empty($relatedBooks)): ?>
                <div class="mb-5">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h4 class="fw-bold text-dark mb-0">Baca Juga dalam Kategori <?= e($book['category_name']) ?></h4>
                        <a href="<?= BASE_URL ?>/catalog.php?category=<?= urlencode($book['category_slug']) ?>" class="small text-decoration-none fw-semibold">Lihat Semua</a>
                    </div>
                    <div class="row g-3 g-md-4">
                        <?php foreach ($relatedBooks as $rb): ?>
                            <div class="col-6 col-md-6 col-xl-3">
                                <div class="book-card">
                                    <div class="book-cover-wrap">
                                        <img src="<?= getBookCoverUrl($rb['cover_image']) ?>" alt="<?= e($rb['title']) ?>" class="book-cover-img" loading="lazy">
                                    </div>
                                    <div class="book-card-body">
                                        <a href="<?= BASE_URL ?>/book-detail.php?id=<?= $rb['id'] ?>" class="book-title" title="<?= e($rb['title']) ?>">
                                            <?= e($rb['title']) ?>
                                        </a>
                                        <p class="book-author"><?= e($rb['author']) ?></p>
                                        <div class="book-actions-row">
                                            <a href="<?= BASE_URL ?>/book-detail.php?id=<?= $rb['id'] ?>" class="btn btn-sm btn-outline-secondary w-100">
                                                Detail
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Blok Baca Juga 2: Karya Penulis yang Sama -->
            <?php if (!empty($authorBooks)): ?>
                <div class="mb-5">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h4 class="fw-bold text-dark mb-0">Baca Juga Karya <?= e($book['author']) ?></h4>
                    </div>
                    <div class="row g-3 g-md-4">
                        <?php foreach ($authorBooks as $ab): ?>
                            <div class="col-6 col-md-6 col-xl-3">
                                <div class="book-card">
                                    <div class="book-cover-wrap">
                                        <img src="<?= getBookCoverUrl($ab['cover_image']) ?>" alt="<?= e($ab['title']) ?>" class="book-cover-img" loading="lazy">
                                    </div>
                                    <div class="book-card-body">
                                        <a href="<?= BASE_URL ?>/book-detail.php?id=<?= $ab['id'] ?>" class="book-title" title="<?= e($ab['title']) ?>">
                                            <?= e($ab['title']) ?>
                                        </a>
                                        <p class="book-author"><?= e($ab['author']) ?></p>
                                        <div class="book-actions-row">
                                            <a href="<?= BASE_URL ?>/book-detail.php?id=<?= $ab['id'] ?>" class="btn btn-sm btn-outline-secondary w-100">
                                                Detail
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>

            <!-- Blok Baca Juga 3: Populer & Pilihan Lainnya -->
            <?php if (!empty($popularBooks)): ?>
                <div class="mb-4">
                    <div class="d-flex justify-content-between align-items-center mb-3">
                        <h4 class="fw-bold text-dark mb-0">Baca Juga Pilihan Populer Lainnya</h4>
                        <a href="<?= BASE_URL ?>/catalog.php" class="small text-decoration-none fw-semibold">Jelajahi Katalog</a>
                    </div>
                    <div class="row g-3 g-md-4">
                        <?php foreach ($popularBooks as $pb): ?>
                            <div class="col-6 col-md-6 col-xl-3">
                                <div class="book-card">
                                    <div class="book-cover-wrap">
                                        <img src="<?= getBookCoverUrl($pb['cover_image']) ?>" alt="<?= e($pb['title']) ?>" class="book-cover-img" loading="lazy">
                                    </div>
                                    <div class="book-card-body">
                                        <a href="<?= BASE_URL ?>/book-detail.php?id=<?= $pb['id'] ?>" class="book-title" title="<?= e($pb['title']) ?>">
                                            <?= e($pb['title']) ?>
                                        </a>
                                        <p class="book-author"><?= e($pb['author']) ?></p>
                                        <div class="book-actions-row">
                                            <a href="<?= BASE_URL ?>/book-detail.php?id=<?= $pb['id'] ?>" class="btn btn-sm btn-outline-secondary w-100">
                                                Detail
                                            </a>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', () => {
    const wrapper = document.getElementById('book3dWrapper');
    const bookObj = document.getElementById('book3dObject');
    const glare   = document.getElementById('book3dGlare');
    const shadow  = document.getElementById('book3dShadow');

    if (wrapper && bookObj) {
        function updateBookTransform(clientX, clientY) {
            const rect = wrapper.getBoundingClientRect();
            const nx = Math.max(-1, Math.min(1, ((clientX - rect.left) / rect.width) * 2 - 1));
            const ny = Math.max(-1, Math.min(1, ((clientY - rect.top) / rect.height) * 2 - 1));

            // Putar ke kiri memperlihatkan punggung buku, ke kanan memperlihatkan tumpukan kertas
            const rotY = -12 + nx * 42;
            const rotX = 4 - ny * 22;

            bookObj.classList.add('is-interacting');
            bookObj.style.transform = `rotateY(${rotY.toFixed(1)}deg) rotateX(${rotX.toFixed(1)}deg)`;

            if (glare) {
                const gx = 50 + nx * 40;
                const gy = 50 + ny * 40;
                glare.style.background = `radial-gradient(circle at ${gx.toFixed(1)}% ${gy.toFixed(1)}%, rgba(255,255,255,0.44) 0%, rgba(255,255,255,0.1) 42%, rgba(255,255,255,0) 72%)`;
            }

            if (shadow) {
                shadow.style.transform = `translateX(${(-nx * 14).toFixed(1)}px) scaleX(${(1 + Math.abs(nx) * 0.12).toFixed(2)})`;
            }
        }

        function resetBookTransform() {
            bookObj.classList.remove('is-interacting');
            bookObj.style.transform = 'rotateY(-22deg) rotateX(6deg)';
            if (glare) {
                glare.style.background = 'radial-gradient(circle at 35% 30%, rgba(255,255,255,0.38) 0%, rgba(255,255,255,0.08) 40%, rgba(255,255,255,0) 70%)';
            }
            if (shadow) {
                shadow.style.transform = 'translateX(0) scaleX(1)';
            }
        }

        wrapper.addEventListener('mousemove', (e) => {
            updateBookTransform(e.clientX, e.clientY);
        });

        wrapper.addEventListener('mouseleave', resetBookTransform);

        wrapper.addEventListener('touchmove', (e) => {
            if (e.touches.length > 0) {
                updateBookTransform(e.touches[0].clientX, e.touches[0].clientY);
            }
        }, { passive: true });

        wrapper.addEventListener('touchend', resetBookTransform);
    }

    // Book Spine Peek Interaktif
    const strips   = document.querySelectorAll('#spineRack .spine-strip');
    const titleEl  = document.getElementById('spinePreviewTitle');
    const authorEl = document.getElementById('spinePreviewAuthor');
    const ratingEl = document.getElementById('spinePreviewRating');

    if (strips.length && titleEl && authorEl && ratingEl) {
        function previewSpine(strip) {
            strips.forEach(s => s.classList.remove('is-active'));
            strip.classList.add('is-active');
            titleEl.textContent  = strip.dataset.title || '';
            authorEl.textContent = 'oleh ' + (strip.dataset.author || '-');
            ratingEl.innerHTML   = strip.dataset.rating ? `<i class="bi bi-star-fill"></i> ${strip.dataset.rating}` : '';
        }

        previewSpine(strips[0]);

        strips.forEach(strip => {
            strip.addEventListener('mouseenter', () => previewSpine(strip));
            strip.addEventListener('focus', () => previewSpine(strip));
        });
    }

    // Cursor Glow Halus pada Panel Detail
    const detailPanel = document.querySelector('.col-lg-8 .card');
    if (detailPanel) {
        detailPanel.classList.add('cursor-glow-surface');

        detailPanel.addEventListener('mousemove', (e) => {
            const rect = detailPanel.getBoundingClientRect();
            const x = ((e.clientX - rect.left) / rect.width) * 100;
            const y = ((e.clientY - rect.top) / rect.height) * 100;
            detailPanel.style.setProperty('--glow-x', `${x.toFixed(1)}%`);
            detailPanel.style.setProperty('--glow-y', `${y.toFixed(1)}%`);
            detailPanel.style.setProperty('--glow-opacity', '1');
        });

        detailPanel.addEventListener('mouseleave', () => {
            detailPanel.style.setProperty('--glow-opacity', '0');
        });
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>