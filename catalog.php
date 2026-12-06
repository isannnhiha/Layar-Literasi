<?php
/**
 * Book Catalog - Search, Filter, Browse Books, Quick Peek Drawer & Shelf View
 * Layar Literasi Digital Library
 */
$pageTitle = "Katalog Buku Digital";
require_once __DIR__ . '/config/app.php';

$db = getDB();

// Input Parameters (Tanpa filter stok)
$search = trim($_GET['q'] ?? '');
$categorySlug = trim($_GET['category'] ?? '');
$tier = trim($_GET['tier'] ?? '');
$sort = trim($_GET['sort'] ?? 'newest');
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = 8;
$offset = ($page - 1) * $perPage;

// Fetch all categories for filter
$allCategories = $db->query("SELECT * FROM categories ORDER BY name ASC")->fetchAll();

// Build Query
$where = ["1=1"];
$params = [];

if ($search !== '') {
    $where[] = "(b.title LIKE ? OR b.author LIKE ? OR b.isbn LIKE ? OR b.publisher LIKE ?)";
    $term = "%$search%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}

if ($categorySlug !== '') {
    $where[] = "c.slug = ?";
    $params[] = $categorySlug;
}

if (in_array($tier, ['REGULER', 'VIP'], true)) {
    $where[] = "b.membership_tier = ?";
    $params[] = $tier;
}

$whereClause = implode(" AND ", $where);

// Sorting
switch ($sort) {
    case 'popular':
        $orderBy = "b.views_count DESC";
        break;
    case 'rating':
        $orderBy = "b.rating DESC";
        break;
    case 'title_asc':
        $orderBy = "b.title ASC";
        break;
    case 'newest':
    default:
        $orderBy = "b.id DESC";
        break;
}

// Count total
$countSql = "SELECT COUNT(*) FROM books b JOIN categories c ON b.category_id = c.id WHERE $whereClause";
$stmtCount = $db->prepare($countSql);
$stmtCount->execute($params);
$totalBooks = (int)$stmtCount->fetchColumn();
$totalPages = ceil($totalBooks / $perPage);

// Fetch Books
$sql = "
    SELECT b.*, c.name AS category_name, c.slug AS category_slug 
    FROM books b 
    JOIN categories c ON b.category_id = c.id 
    WHERE $whereClause 
    ORDER BY $orderBy 
    LIMIT $perPage OFFSET $offset
";
$stmt = $db->prepare($sql);
$stmt->execute($params);
$books = $stmt->fetchAll();

// Helper tampilan label akses REGULER atau VIP  yang kontras & mudah dibaca
function renderClearTierBadge($tierRaw) {
    $t = strtolower(trim((string)$tierRaw));
    if ($t === 'vip') {
        return '<span class="tier-pill tier-pill-vip"><i class="bi bi-gem"></i> VIP</span>';
    }

    return '<span class="tier-pill tier-pill-reguler"><i class="bi bi-unlock-fill"></i> REGULER</span>';
}

require_once __DIR__ . '/includes/header.php';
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

/* Tombol Melayang "Intip Isi" di Kartu Buku */
.book-cover-wrap {
    position: relative;
    overflow: hidden;
}

.btn-quick-peek {
    position: absolute;
    left: 50%;
    bottom: 12px;
    transform: translate(-50%, 14px);
    opacity: 0;
    z-index: 5;
    background: rgba(15, 23, 42, 0.88);
    backdrop-filter: blur(6px);
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.22);
    border-radius: 999px;
    padding: 6px 14px;
    font-size: 0.76rem;
    font-weight: 600;
    white-space: nowrap;
    box-shadow: 0 8px 20px rgba(15, 23, 42, 0.35);
    transition: all 0.24s cubic-bezier(0.22, 1, 0.36, 1);
    cursor: pointer;
}

.book-card:hover .btn-quick-peek,
.book-cover-wrap:hover .btn-quick-peek {
    opacity: 1;
    transform: translate(-50%, 0);
}

.btn-quick-peek:hover {
    background: #f97316;
    border-color: #f97316;
    color: #ffffff;
}

/* Panel Slide-Over Quick Peek Drawer */
.quick-peek-offcanvas {
    width: 480px !important;
    max-width: 94vw;
}

/* Mini 3D Book Cover di dalam Drawer */
.mini-3d-stage {
    perspective: 900px;
    width: 112px;
    height: 156px;
    flex-shrink: 0;
    cursor: pointer;
    --mini-thickness: 18px;
}

.mini-3d-book {
    width: 100%;
    height: 100%;
    position: relative;
    transform-style: preserve-3d;
    transform: rotateY(-20deg) rotateX(5deg);
    transition: transform 0.25s ease;
}

.mini-3d-stage:hover .mini-3d-book {
    transform: rotateY(-6deg) rotateX(2deg) scale(1.03);
}

.mini-3d-front {
    position: absolute;
    inset: 0;
    border-radius: 2px 7px 7px 2px;
    overflow: hidden;
    background: #1e293b;
    transform: translateZ(calc(var(--mini-thickness) / 2));
    box-shadow: 0 12px 24px rgba(15, 23, 42, 0.24);
}

.mini-3d-front img {
    width: 100%;
    height: 100%;
    object-fit: cover;
}

.mini-3d-pages {
    position: absolute;
    top: 3px;
    bottom: 3px;
    right: 0;
    width: var(--mini-thickness);
    background: repeating-linear-gradient(90deg, #fff 0px, #f1f5f9 2px, #cbd5e1 2px, #e2e8f0 3px);
    transform: rotateY(90deg) translateZ(calc(var(--mini-thickness) / 2 - 2px));
}

.mini-3d-spine {
    position: absolute;
    top: 0;
    bottom: 0;
    left: 0;
    width: var(--mini-thickness);
    background: #0f172a;
    transform: rotateY(-90deg) translateZ(calc(var(--mini-thickness) / 2));
    border-radius: 2px 0 0 2px;
}

/* Kotak Cuplikan Halaman 1 PDF */
.qp-pdf-preview-box {
    background: #f1f5f9;
    border: 1px solid #e2e8f0;
    border-radius: 14px;
    padding: 12px;
    text-align: center;
    position: relative;
}

#qpPdfCanvas {
    width: 100%;
    height: auto;
    border-radius: 8px;
    background: #ffffff;
    box-shadow: 0 8px 22px rgba(15, 23, 42, 0.12);
}

/* Cursor Glow Halus pada Kartu Buku */
.book-card {
    position: relative;
    overflow: hidden;
    --glow-x: 50%;
    --glow-y: 50%;
    --glow-opacity: 0;
}

.book-card::after {
    content: "";
    position: absolute;
    inset: 0;
    border-radius: inherit;
    background: radial-gradient(
        260px circle at var(--glow-x) var(--glow-y),
        rgba(59, 130, 246, 0.14),
        rgba(249, 115, 22, 0.06) 45%,
        transparent 75%
    );
    opacity: var(--glow-opacity);
    transition: opacity 0.25s ease;
    pointer-events: none;
    z-index: 4;
}

.book-card:hover {
    border-color: rgba(59, 130, 246, 0.28);
}

/* Mode Tampilan Rak Buku Kayu Virtual 3D */
.view-toggle-group .btn {
    font-size: 0.78rem;
    font-weight: 600;
    padding: 5px 11px;
}

.catalog-shelf-wrapper {
    display: flex;
    flex-direction: column;
    gap: 28px;
}

.wooden-shelf-row {
    background: linear-gradient(180deg, #f8fafc 0%, #f1f5f9 100%);
    border: 1px solid #e2e8f0;
    border-radius: 18px;
    padding: 24px 20px 0;
    box-shadow: 0 8px 24px rgba(15, 23, 42, 0.04);
}

.shelf-books-track {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 20px;
    align-items: end;
    padding-bottom: 14px;
    perspective: 900px;
}

@media (max-width: 991.98px) {
    .shelf-books-track {
        grid-template-columns: repeat(2, minmax(0, 1fr));
    }
}

.shelf-book-item {
    display: flex;
    flex-direction: column;
    align-items: center;
    text-align: center;
    position: relative;
}

.shelf-book-cover {
    position: relative;
    width: 126px;
    height: 178px;
    border-radius: 3px 8px 8px 3px;
    overflow: hidden;
    background: #1e293b;
    box-shadow:
        -6px 8px 14px rgba(15, 23, 42, 0.22),
        inset 4px 0 8px rgba(255, 255, 255, 0.16);
    transform: translateZ(0) rotateY(0deg);
    transform-origin: left center;
    transition: transform 0.28s cubic-bezier(0.22, 1, 0.36, 1), box-shadow 0.28s ease;
    cursor: pointer;
}

.shelf-book-cover img {
    width: 100%;
    height: 100%;
    object-fit: cover;
    display: block;
}

.shelf-book-item:hover .shelf-book-cover {
    transform: translate3d(4px, -10px, 28px) rotateY(-14deg) rotateX(2deg);
    box-shadow:
        -12px 20px 26px rgba(15, 23, 42, 0.32),
        inset 4px 0 10px rgba(255, 255, 255, 0.25);
}

.shelf-book-peek-btn {
    position: absolute;
    left: 50%;
    bottom: 8px;
    transform: translate(-50%, 8px);
    opacity: 0;
    background: rgba(15, 23, 42, 0.9);
    color: #ffffff;
    border: 1px solid rgba(255, 255, 255, 0.22);
    border-radius: 999px;
    padding: 3px 10px;
    font-size: 0.68rem;
    font-weight: 600;
    white-space: nowrap;
    transition: all 0.2s ease;
    cursor: pointer;
}

.shelf-book-item:hover .shelf-book-peek-btn {
    opacity: 1;
    transform: translate(-50%, 0);
}

.shelf-book-title {
    margin-top: 10px;
    font-size: 0.8rem;
    font-weight: 700;
    color: #0f172a;
    text-decoration: none;
    display: -webkit-box;
    -webkit-line-clamp: 1;
    -webkit-box-orient: vertical;
    overflow: hidden;
    max-width: 155px;
}

.shelf-book-title:hover {
    color: #f97316;
}

.shelf-book-author {
    font-size: 0.72rem;
    color: #64748b;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    max-width: 155px;
    margin-bottom: 6px;
}

/* Papan Rak Kayu Realistis & Bayangan */
.wooden-plank {
    height: 16px;
    margin: 0 -20px;
    background: linear-gradient(180deg, #c68b59 0%, #a46b3e 55%, #7c4d28 100%);
    border-top: 2px solid #deb086;
    border-radius: 0 0 14px 14px;
    box-shadow:
        0 10px 18px rgba(15, 23, 42, 0.22),
        inset 0 -3px 6px rgba(0, 0, 0, 0.28);
    position: relative;
}

.wooden-plank::after {
    content: "";
    position: absolute;
    left: 24px;
    right: 24px;
    bottom: -10px;
    height: 10px;
    background: radial-gradient(ellipse at center, rgba(15, 23, 42, 0.24) 0%, transparent 75%);
    pointer-events: none;
}
</style>

<!-- Catalog Header Banner -->
<div class="py-4 bg-white border-bottom">
    <div class="container">
        <nav aria-label="breadcrumb">
            <ol class="breadcrumb mb-2" style="font-size: 0.85rem;">
                <li class="breadcrumb-item"><a href="<?= BASE_URL ?>/index.php" class="text-decoration-none">Beranda</a></li>
                <li class="breadcrumb-item active" aria-current="page">Katalog Buku</li>
            </ol>
        </nav>
        <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center">
            <div>
                <h1 class="h3 fw-bold text-dark mb-1">Katalog Buku Digital</h1>
                <p class="text-muted small mb-0">Menampilkan <?= count($books) ?> dari <?= $totalBooks ?> koleksi buku digital</p>
            </div>
            <?php if ($search || $categorySlug || $tier): ?>
                <a href="<?= BASE_URL ?>/catalog.php" class="btn btn-sm btn-outline-danger mt-2 mt-md-0 rounded-pill">
                    <i class="bi bi-x-circle me-1"></i> Reset Semua Filter
                </a>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="container py-4">
    <div class="row g-4">
        <!-- Sidebar Filters -->
        <div class="col-lg-3">
            <div class="card border-0 shadow-sm rounded-4 p-3 sticky-top" style="top: 90px; z-index: 10;">
                <h5 class="fw-bold mb-3 d-flex align-items-center gap-2">
                    <i class="bi bi-funnel text-primary"></i> Filter Pencarian
                </h5>

                <form action="<?= BASE_URL ?>/catalog.php" method="GET">
                    <!-- Search Input -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Kata Kunci</label>
                        <div class="input-group">
                            <span class="input-group-text bg-light border-end-0"><i class="bi bi-search text-muted"></i></span>
                            <input type="text" name="q" class="form-control bg-light border-start-0" placeholder="Judul, Penulis, ISBN..." value="<?= e($search) ?>">
                        </div>
                    </div>

                    <!-- Category Filter -->
                    <div class="mb-3">
                        <label class="form-label small fw-semibold text-muted">Kategori</label>
                        <select name="category" class="form-select bg-light">
                            <option value="">Semua Kategori</option>
                            <?php foreach ($allCategories as $c): ?>
                                <option value="<?= e($c['slug']) ?>" <?= ($categorySlug === $c['slug']) ? 'selected' : '' ?>>
                                    <?= e($c['name']) ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <!-- Membership Tier Filter -->
                    <div class="mb-4">
                        <label class="form-label small fw-semibold text-muted">Tingkat Akses Paket</label>
                        <select name="tier" class="form-select bg-light mb-2">
                            <option value="">Semua Tingkatan</option>
                            <option value="reguler" <?= ($tier === 'reguler') ? 'selected' : '' ?>>reguler (Gratis)</option>
                            <option value="vip" <?= ($tier === 'vip') ? 'selected' : '' ?>>vip</option>
                        </select>
                        <div class="d-flex flex-wrap gap-1">
                            <a href="<?= BASE_URL ?>/catalog.php?tier=reguler" class="badge text-decoration-none rounded-pill px-2.5 py-1.5" style="background:#059669;color:#fff;">Reguler</a>
                            <a href="<?= BASE_URL ?>/catalog.php?tier=vip" class="badge text-decoration-none rounded-pill px-2.5 py-1.5" style="background:#d97706;color:#fff;">Vip</a>
                        </div>
                    </div>

                    <!-- Submit Filter -->
                    <button type="submit" class="btn btn-primary w-100 py-2 rounded-pill fw-semibold mb-2">
                        Terapkan Filter
                    </button>
                    <?php if ($search || $categorySlug || $tier): ?>
                        <a href="<?= BASE_URL ?>/catalog.php" class="btn btn-light w-100 py-2 rounded-pill text-muted small">
                            Hapus Filter
                        </a>
                    <?php endif; ?>
                </form>
            </div>
        </div>

        <!-- Catalog Books Grid -->
        <div class="col-lg-9">
            <!-- Sort and View Toolbar -->
            <div class="card border-0 shadow-sm rounded-4 p-3 mb-4">
                <div class="d-flex flex-column flex-sm-row justify-content-between align-items-sm-center gap-2">
                    <span class="text-muted small">
                        <?php if ($totalBooks > 0): ?>
                            Menampilkan <strong><?= $offset + 1 ?>-<?= min($totalBooks, $offset + $perPage) ?></strong> dari <strong><?= $totalBooks ?></strong> buku
                        <?php else: ?>
                            Tidak ada buku ditemukan
                        <?php endif; ?>
                    </span>

                    <div class="d-flex flex-wrap align-items-center gap-2">
                        <!-- Switch Tampilan Grid Kartu vs Rak Buku Kayu -->
                        <div class="btn-group view-toggle-group" role="group" aria-label="Mode tampilan katalog">
                            <button type="button" class="btn btn-primary active" id="btnViewGrid" title="Tampilan Grid">
                                <i class="bi bi-grid-3x3-gap me-1"></i> Grid
                            </button>
                            <button type="button" class="btn btn-outline-secondary" id="btnViewShelf" title="Tampilan Rak Buku Kayu">
                                <i class="bi bi-bookshelf me-1"></i> Rak Kayu
                            </button>
                        </div>

                        <form action="<?= BASE_URL ?>/catalog.php" method="GET" class="d-flex align-items-center gap-2">
                            <?php if ($search): ?><input type="hidden" name="q" value="<?= e($search) ?>"><?php endif; ?>
                            <?php if ($categorySlug): ?><input type="hidden" name="category" value="<?= e($categorySlug) ?>"><?php endif; ?>
                            <?php if ($tier): ?><input type="hidden" name="tier" value="<?= e($tier) ?>"><?php endif; ?>
                            
                            <label class="text-muted small text-nowrap">Urutkan:</label>
                            <select name="sort" class="form-select form-select-sm" onchange="this.form.submit()" style="min-width: 150px;">
                                <option value="newest" <?= ($sort === 'newest') ? 'selected' : '' ?>>Terbaru</option>
                                <option value="popular" <?= ($sort === 'popular') ? 'selected' : '' ?>>Paling Populer</option>
                                <option value="rating" <?= ($sort === 'rating') ? 'selected' : '' ?>>Rating Tertinggi</option>
                                <option value="title_asc" <?= ($sort === 'title_asc') ? 'selected' : '' ?>>Judul A - Z</option>
                            </select>
                        </form>
                    </div>
                </div>
            </div>

            <!-- Books Grid -->
            <?php if (empty($books)): ?>
                <div class="card border-0 shadow-sm rounded-4 p-5 text-center">
                    <i class="bi bi-journal-x display-1 text-muted mb-3"></i>
                    <h4 class="fw-bold text-dark">Tidak Ada Buku Ditemukan</h4>
                    <p class="text-muted max-w-500 mx-auto mb-4">
                        Maaf, kami tidak menemukan buku yang sesuai dengan filter atau kata kunci "<?= e($search) ?>". Coba ganti kata kunci atau reset filter.
                    </p>
                    <div>
                        <a href="<?= BASE_URL ?>/catalog.php" class="btn btn-orange px-4 py-2 rounded-pill">
                            Lihat Semua Koleksi Buku
                        </a>
                    </div>
                </div>
            <?php else: ?>
                <!-- 1. Tampilan Grid Kartu -->
                <div class="row g-3 g-md-4" id="catalogGridView">
                    <?php foreach ($books as $book): ?>
                        <?php 
                            $isFav = isLoggedIn() ? isBookFavorited($_SESSION['user_id'], $book['id']) : false;
                            $bookCoverUrl = getBookCoverUrl($book['cover_image']);
                            $bookYearVal = $book['publication_year'] ?? ($book['year'] ?? ($book['tahun_terbit'] ?? '-'));
                            $bookDescVal = trim((string)($book['description'] ?? ($book['synopsis'] ?? ''))) ?: 'Belum ada ringkasan cerita untuk buku ini.';
                            $rawPdf = trim((string)($book['pdf_file'] ?? ''));
                            $bookPdfUrl = $rawPdf !== '' ? UPLOADS_URL . '/pdfs/' . basename($rawPdf) : '';
                        ?>
                        <div class="col-6 col-md-6 col-lg-4 col-xl-3">
                            <div class="book-card">
                                <!-- Cover Wrapper -->
                                <div class="book-cover-wrap">
                                    <img src="<?= $bookCoverUrl ?>" alt="<?= e($book['title']) ?>" class="book-cover-img" loading="lazy">
                                    
                                    <!-- Tier Badge Kontras Tinggi -->
                                    <div class="book-badge-tier">
                                        <?= renderClearTierBadge($book['membership_tier']) ?>
                                    </div>

                                    <!-- Favorite Toggle Button -->
                                    <button type="button" class="btn-fav-toggle <?= $isFav ? 'active' : '' ?>" data-book-id="<?= $book['id'] ?>" title="<?= $isFav ? 'Hapus dari Favorit' : 'Simpan ke Favorit' ?>" aria-label="<?= $isFav ? 'Hapus dari favorit' : 'Tambah ke favorit' ?>">
                                        <i class="bi <?= $isFav ? 'bi-heart-fill' : 'bi-heart' ?>"></i>
                                    </button>

                                    <!-- Tombol Melayang Intip Isi -->
                                    <button type="button"
                                            class="btn-quick-peek"
                                            data-bs-toggle="offcanvas"
                                            data-bs-target="#quickPeekDrawer"
                                            data-id="<?= (int)$book['id'] ?>"
                                            data-title="<?= e($book['title']) ?>"
                                            data-author="<?= e($book['author']) ?>"
                                            data-category="<?= e($book['category_name']) ?>"
                                            data-tier="<?= e(strtolower($book['membership_tier'])) ?>"
                                            data-rating="<?= number_format((float)$book['rating'], 1) ?>"
                                            data-pages="<?= (int)($book['pages'] ?? 0) ?>"
                                            data-year="<?= e((string)$bookYearVal) ?>"
                                            data-description="<?= e($bookDescVal) ?>"
                                            data-cover="<?= e($bookCoverUrl) ?>"
                                            data-pdf="<?= e($bookPdfUrl) ?>"
                                            data-read-url="<?= BASE_URL ?>/read.php?id=<?= (int)$book['id'] ?>"
                                            data-detail-url="<?= BASE_URL ?>/book-detail.php?id=<?= (int)$book['id'] ?>">
                                        <i class="bi bi-eye me-1"></i> Intip Isi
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

                                    <!-- Card Actions -->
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

                <!-- 2. Tampilan Rak Buku Kayu Virtual 3D -->
                <div class="catalog-shelf-wrapper d-none" id="catalogShelfView">
                    <?php foreach (array_chunk($books, 4) as $shelfRow): ?>
                        <div class="wooden-shelf-row">
                            <div class="shelf-books-track">
                                <?php foreach ($shelfRow as $book): ?>
                                    <?php
                                        $bookCoverUrl = getBookCoverUrl($book['cover_image']);
                                        $bookYearVal = $book['publication_year'] ?? ($book['year'] ?? ($book['tahun_terbit'] ?? '-'));
                                        $bookDescVal = trim((string)($book['description'] ?? ($book['synopsis'] ?? ''))) ?: 'Belum ada ringkasan cerita untuk buku ini.';
                                        $rawPdf = trim((string)($book['pdf_file'] ?? ''));
                                        $bookPdfUrl = $rawPdf !== '' ? UPLOADS_URL . '/pdfs/' . basename($rawPdf) : '';
                                    ?>
                                    <div class="shelf-book-item">
                                        <div class="shelf-book-cover" onclick="window.location.href='<?= BASE_URL ?>/book-detail.php?id=<?= (int)$book['id'] ?>'">
                                            <img src="<?= $bookCoverUrl ?>" alt="<?= e($book['title']) ?>" loading="lazy">
                                            <div class="position-absolute top-0 start-0 m-1" style="transform: scale(0.82); transform-origin: top left;">
                                                <?= renderClearTierBadge($book['membership_tier']) ?>
                                            </div>
                                            <button type="button"
                                                    class="shelf-book-peek-btn btn-quick-peek"
                                                    data-bs-toggle="offcanvas"
                                                    data-bs-target="#quickPeekDrawer"
                                                    data-id="<?= (int)$book['id'] ?>"
                                                    data-title="<?= e($book['title']) ?>"
                                                    data-author="<?= e($book['author']) ?>"
                                                    data-category="<?= e($book['category_name']) ?>"
                                                    data-tier="<?= e(strtolower($book['membership_tier'])) ?>"
                                                    data-rating="<?= number_format((float)$book['rating'], 1) ?>"
                                                    data-pages="<?= (int)($book['pages'] ?? 0) ?>"
                                                    data-year="<?= e((string)$bookYearVal) ?>"
                                                    data-description="<?= e($bookDescVal) ?>"
                                                    data-cover="<?= e($bookCoverUrl) ?>"
                                                    data-pdf="<?= e($bookPdfUrl) ?>"
                                                    data-read-url="<?= BASE_URL ?>/read.php?id=<?= (int)$book['id'] ?>"
                                                    data-detail-url="<?= BASE_URL ?>/book-detail.php?id=<?= (int)$book['id'] ?>">
                                                <i class="bi bi-eye me-1"></i> Intip
                                            </button>
                                        </div>
                                        <a href="<?= BASE_URL ?>/book-detail.php?id=<?= (int)$book['id'] ?>" class="shelf-book-title" title="<?= e($book['title']) ?>">
                                            <?= e($book['title']) ?>
                                        </a>
                                        <div class="shelf-book-author"><?= e($book['author']) ?></div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="wooden-plank"></div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <!-- Pagination -->
                <?php if ($totalPages > 1): ?>
                    <nav class="mt-5" aria-label="Page navigation">
                        <ul class="pagination justify-content-center">
                            <li class="page-item <?= ($page <= 1) ? 'disabled' : '' ?>">
                                <a class="page-link rounded-circle m-1" href="?<?= http_build_query(array_merge($_GET, ['page' => $page - 1])) ?>">
                                    <i class="bi bi-chevron-left"></i>
                                </a>
                            </li>
                            <?php for ($i = 1; $i <= $totalPages; $i++): ?>
                                <li class="page-item <?= ($page == $i) ? 'active' : '' ?>">
                                    <a class="page-link rounded-circle m-1" href="?<?= http_build_query(array_merge($_GET, ['page' => $i])) ?>">
                                        <?= $i ?>
                                    </a>
                                </li>
                            <?php endfor; ?>
                            <li class="page-item <?= ($page >= $totalPages) ? 'disabled' : '' ?>">
                                <a class="page-link rounded-circle m-1" href="?<?= http_build_query(array_merge($_GET, ['page' => $page + 1])) ?>">
                                    <i class="bi bi-chevron-right"></i>
                                </a>
                            </li>
                        </ul>
                    </nav>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>

<!-- OFFCANVAS SLIDE-OVER DRAWER: INTIP ISI BUKU -->
<div class="offcanvas offcanvas-end border-0 shadow-lg quick-peek-offcanvas" tabindex="-1" id="quickPeekDrawer" aria-labelledby="quickPeekLabel">
    <div class="offcanvas-header border-bottom px-4 py-3 bg-white">
        <div class="d-flex align-items-center gap-2 overflow-hidden">
            <span class="badge bg-warning-subtle text-warning-emphasis border border-warning-subtle rounded-pill px-2.5 py-1 flex-shrink-0">
                <i class="bi bi-eye-fill me-1"></i> Intip Isi
            </span>
            <h6 class="offcanvas-title fw-bold text-dark mb-0 text-truncate" id="quickPeekLabel">Pratinjau Cepat</h6>
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="offcanvas" aria-label="Tutup"></button>
    </div>

    <div class="offcanvas-body p-4 bg-white">
        <!-- Mini 3D Cover + Metadata Utama -->
        <div class="d-flex gap-3 align-items-start mb-4">
            <div class="mini-3d-stage" id="qpMini3dStage">
                <div class="mini-3d-book">
                    <div class="mini-3d-front">
                        <img id="qpCoverImg" src="" alt="Cover Buku">
                    </div>
                    <div class="mini-3d-pages"></div>
                    <div class="mini-3d-spine"></div>
                </div>
            </div>

            <div class="flex-grow-1 overflow-hidden">
                <div class="d-flex flex-wrap align-items-center gap-1 mb-1">
                    <span id="qpCategory" class="badge bg-light text-primary border">Kategori</span>
                    <span id="qpTier" class="tier-pill tier-pill-reguler">REGULER</span>
                </div>
                <h5 id="qpTitle" class="fw-bold text-dark mb-1" style="line-height: 1.3;">Judul Buku</h5>
                <p id="qpAuthor" class="small text-muted mb-2">oleh Penulis</p>

                <div class="d-flex flex-wrap gap-2 small text-secondary bg-light p-2 rounded-3">
                    <span><i class="bi bi-star-fill text-warning"></i> <strong id="qpRating">0.0</strong></span>
                    <span>&bull;</span>
                    <span><i class="bi bi-file-earmark-text"></i> <span id="qpPages">0</span> Hal</span>
                    <span>&bull;</span>
                    <span><i class="bi bi-calendar3"></i> <span id="qpYear">-</span></span>
                </div>
            </div>
        </div>

        <!-- Sinopsis Singkat -->
        <div class="mb-4">
            <h6 class="fw-bold text-dark small text-uppercase mb-2">Ringkasan Cerita</h6>
            <p id="qpDescription" class="small text-secondary mb-0" style="line-height: 1.65; max-height: 115px; overflow-y: auto; white-space: pre-line;"></p>
        </div>

        <!-- Cuplikan Halaman 1 PDF -->
        <div>
            <div class="d-flex justify-content-between align-items-center mb-2">
                <h6 class="fw-bold text-dark small text-uppercase mb-0">
                    <i class="bi bi-filetype-pdf text-danger me-1"></i> Cuplikan Halaman 1
                </h6>
                <span id="qpPdfBadge" class="badge bg-success-subtle text-success border border-success-subtle rounded-pill">PDF Siap</span>
            </div>

            <div class="qp-pdf-preview-box" id="qpPdfWrap">
                <div id="qpPdfSpinner" class="py-4">
                    <div class="spinner-border spinner-border-sm text-primary mb-1" role="status"></div>
                    <div class="small text-muted">Merender halaman pertama...</div>
                </div>
                <canvas id="qpPdfCanvas" class="d-none"></canvas>
                <div id="qpNoPdfMsg" class="d-none py-4 text-muted small">
                    <i class="bi bi-file-earmark-x fs-4 d-block mb-1"></i>
                    File pratinjau PDF belum tersedia untuk buku ini.
                </div>
            </div>
        </div>
    </div>

    <!-- Footer Tombol Aksi (Tanpa Unduh PDF) -->
    <div class="offcanvas-footer border-top p-3 bg-light d-flex gap-2">
        <a id="qpReadBtn" href="#" class="btn btn-orange rounded-pill fw-semibold flex-grow-1 shadow-sm">
            <i class="bi bi-book-half me-1"></i> Baca Online
        </a>
        <a id="qpDetailBtn" href="#" class="btn btn-outline-primary rounded-pill px-4 fw-semibold">
            Detail
        </a>
    </div>
</div>

<script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
<script>
document.addEventListener('DOMContentLoaded', () => {
    if (window.pdfjsLib) {
        pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';
    }

    const qpLabel       = document.getElementById('quickPeekLabel');
    const qpMini3dStage = document.getElementById('qpMini3dStage');
    const qpCoverImg    = document.getElementById('qpCoverImg');
    const qpCategory    = document.getElementById('qpCategory');
    const qpTier        = document.getElementById('qpTier');
    const qpTitle       = document.getElementById('qpTitle');
    const qpAuthor      = document.getElementById('qpAuthor');
    const qpRating      = document.getElementById('qpRating');
    const qpPages       = document.getElementById('qpPages');
    const qpYear        = document.getElementById('qpYear');
    const qpDescription = document.getElementById('qpDescription');
    const qpPdfBadge    = document.getElementById('qpPdfBadge');
    const qpPdfWrap     = document.getElementById('qpPdfWrap');
    const qpPdfSpinner  = document.getElementById('qpPdfSpinner');
    const qpPdfCanvas   = document.getElementById('qpPdfCanvas');
    const qpNoPdfMsg    = document.getElementById('qpNoPdfMsg');
    const qpReadBtn     = document.getElementById('qpReadBtn');
    const qpDetailBtn   = document.getElementById('qpDetailBtn');

    let renderToken = 0;

    function renderFirstPagePreview(pdfUrl, token) {
        if (!window.pdfjsLib || !pdfUrl) {
            qpPdfSpinner.classList.add('d-none');
            qpNoPdfMsg.classList.remove('d-none');
            return;
        }

        pdfjsLib.getDocument(pdfUrl).promise.then(pdfDoc => {
            if (token !== renderToken) return;
            return pdfDoc.getPage(1);
        }).then(page => {
            if (!page || token !== renderToken) return;

            const containerWidth = Math.max(280, (qpPdfWrap.clientWidth || 380) - 24);
            const unscaled = page.getViewport({ scale: 1 });
            const dpr = window.devicePixelRatio || 1;
            const scale = (containerWidth / unscaled.width) * dpr;
            const viewport = page.getViewport({ scale });

            const ctx = qpPdfCanvas.getContext('2d');
            qpPdfCanvas.width = viewport.width;
            qpPdfCanvas.height = viewport.height;

            return page.render({ canvasContext: ctx, viewport }).promise;
        }).then(() => {
            if (token !== renderToken) return;
            qpPdfSpinner.classList.add('d-none');
            qpPdfCanvas.classList.remove('d-none');
        }).catch(() => {
            if (token !== renderToken) return;
            qpPdfSpinner.classList.add('d-none');
            qpNoPdfMsg.classList.remove('d-none');
        });
    }

    document.querySelectorAll('.btn-quick-peek').forEach(btn => {
        btn.addEventListener('click', (e) => {
            e.stopPropagation();
            const token = ++renderToken;

            const pages = parseInt(btn.dataset.pages, 10) || 0;
            const pdfUrl = btn.dataset.pdf || '';
            const tierVal = (btn.dataset.tier || 'reguler').toLowerCase();

            qpLabel.textContent       = btn.dataset.title;
            qpCoverImg.src            = btn.dataset.cover;
            qpCategory.textContent    = btn.dataset.category;

            if (tierVal === 'vip') {
                qpTier.className = 'tier-pill tier-pill-vip';
                qpTier.innerHTML = '<i class="bi bi-gem"></i> VIP';
            } else {
                qpTier.className = 'tier-pill tier-pill-reguler';
                qpTier.innerHTML = '<i class="bi bi-unlock-fill"></i> REGULER';
            }

            qpTitle.textContent       = btn.dataset.title;
            qpAuthor.textContent      = 'oleh ' + btn.dataset.author;
            qpRating.textContent      = btn.dataset.rating;
            qpPages.textContent       = pages > 0 ? pages : '-';
            qpYear.textContent        = btn.dataset.year || '-';
            qpDescription.textContent = btn.dataset.description;

            const thickness = Math.max(14, Math.min(34, Math.round((pages || 150) / 10)));
            qpMini3dStage.style.setProperty('--mini-thickness', thickness + 'px');

            qpDetailBtn.href = btn.dataset.detailUrl;

            qpPdfCanvas.classList.add('d-none');
            qpNoPdfMsg.classList.add('d-none');
            qpPdfSpinner.classList.remove('d-none');

            if (pdfUrl !== '') {
                qpPdfBadge.className   = 'badge bg-success-subtle text-success border border-success-subtle rounded-pill';
                qpPdfBadge.textContent = 'PDF Siap Dibaca';
                qpReadBtn.href         = btn.dataset.readUrl;
                qpReadBtn.classList.remove('d-none');

                setTimeout(() => renderFirstPagePreview(pdfUrl, token), 180);
            } else {
                qpPdfBadge.className   = 'badge bg-secondary-subtle text-secondary border rounded-pill';
                qpPdfBadge.textContent = 'Belum Ada PDF';
                qpReadBtn.classList.add('d-none');
                qpPdfSpinner.classList.add('d-none');
                qpNoPdfMsg.classList.remove('d-none');
            }
        });
    });

    // Cursor Glow Halus di Kartu Buku
    document.querySelectorAll('.book-card').forEach(card => {
        card.addEventListener('mousemove', (e) => {
            const rect = card.getBoundingClientRect();
            const x = ((e.clientX - rect.left) / rect.width) * 100;
            const y = ((e.clientY - rect.top) / rect.height) * 100;
            card.style.setProperty('--glow-x', `${x.toFixed(1)}%`);
            card.style.setProperty('--glow-y', `${y.toFixed(1)}%`);
            card.style.setProperty('--glow-opacity', '1');
        });

        card.addEventListener('mouseleave', () => {
            card.style.setProperty('--glow-opacity', '0');
        });
    });

    // Switch Tampilan Grid vs Rak Buku Kayu 3D
    const btnViewGrid  = document.getElementById('btnViewGrid');
    const btnViewShelf = document.getElementById('btnViewShelf');
    const gridView     = document.getElementById('catalogGridView');
    const shelfView    = document.getElementById('catalogShelfView');

    function setCatalogView(mode) {
        if (!gridView || !shelfView || !btnViewGrid || !btnViewShelf) return;
        const isShelf = mode === 'shelf';

        gridView.classList.toggle('d-none', isShelf);
        shelfView.classList.toggle('d-none', !isShelf);

        btnViewGrid.classList.toggle('active', !isShelf);
        btnViewGrid.classList.toggle('btn-primary', !isShelf);
        btnViewGrid.classList.toggle('btn-outline-secondary', isShelf);

        btnViewShelf.classList.toggle('active', isShelf);
        btnViewShelf.classList.toggle('btn-primary', isShelf);
        btnViewShelf.classList.toggle('btn-outline-secondary', !isShelf);

        try {
            localStorage.setItem('ll_catalog_view_mode', mode);
        } catch (err) {}
    }

    if (btnViewGrid && btnViewShelf) {
        btnViewGrid.addEventListener('click', () => setCatalogView('grid'));
        btnViewShelf.addEventListener('click', () => setCatalogView('shelf'));

        try {
            const savedMode = localStorage.getItem('ll_catalog_view_mode');
            if (savedMode === 'shelf') {
                setCatalogView('shelf');
            }
        } catch (err) {}
    }
});
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>