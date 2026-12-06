<?php
/**
 * Online PDF Reader (PDF.js + 3D Open Book + 3D Flipbook) + Auto-Save Reading Progress
 * Perpustakaan Digital "Layar Literasi"
 */
require_once __DIR__ . '/config/app.php';

$db = getDB();

// Pastikan tabel reading_progress tersedia (sinkron dengan Dashboard & Beranda)
$db->exec("
    CREATE TABLE IF NOT EXISTS reading_progress (
        id INT AUTO_INCREMENT PRIMARY KEY,
        user_id INT NOT NULL,
        book_id INT NOT NULL,
        current_page INT NOT NULL DEFAULT 1,
        total_pages INT NOT NULL DEFAULT 1,
        percentage DECIMAL(5,2) NOT NULL DEFAULT 0.00,
        last_read_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_user_book (user_id, book_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
");

// Endpoint AJAX Simpan Progres Halaman
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_GET['action'] ?? '') === 'save_progress') {
    header('Content-Type: application/json; charset=utf-8');

    $authUser = requireApiAuth();
    $csrf = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? '');
    if (!validateCsrfToken($csrf)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'success' => false, 'message' => 'CSRF token invalid']);
        exit;
    }

    $bookId      = (int) ($_POST['book_id'] ?? 0);
    $currentPage = max(1, (int) ($_POST['current_page'] ?? 1));
    $totalPages  = max(1, (int) ($_POST['total_pages'] ?? 1));
    $percentage  = min(100, round(($currentPage / $totalPages) * 100, 2));
    $userId      = (int) $authUser['id'];

    if ($bookId > 0) {
        $stmtSave = $db->prepare("
            INSERT INTO reading_progress (user_id, book_id, current_page, total_pages, percentage, last_read_at)
            VALUES (?, ?, ?, ?, ?, NOW())
            ON DUPLICATE KEY UPDATE
                current_page = VALUES(current_page),
                total_pages  = VALUES(total_pages),
                percentage   = VALUES(percentage),
                last_read_at = NOW()
        ");
        $stmtSave->execute([$userId, $bookId, $currentPage, $totalPages, $percentage]);
    }

    echo json_encode(['status' => 'ok', 'percentage' => $percentage]);
    exit;
}

$bookId = (int) ($_GET['id'] ?? 0);
if ($bookId <= 0) {
    header('Location: ' . BASE_URL . '/catalog.php');
    exit;
}

$stmtBook = $db->prepare("
    SELECT b.*, c.name AS category_name 
    FROM books b 
    LEFT JOIN categories c ON b.category_id = c.id 
    WHERE b.id = ? 
    LIMIT 1
");
$stmtBook->execute([$bookId]);
$book = $stmtBook->fetch();

if (!$book) {
    header('Location: ' . BASE_URL . '/catalog.php');
    exit;
}

// Validasi hak akses buku (VIP membutuhkan sesi login aktif & paket VIP)
$currentUser = currentUser();
$access = canAccessBook($currentUser, $book);
if (!$access['allowed']) {
    if (!empty($access['need_login'])) {
        setFlash('warning', $access['reason']);
        redirect('login.php?redirect=' . urlencode($_SERVER['REQUEST_URI'] ?? ('read.php?id=' . $bookId)));
    }
    setFlash('warning', $access['reason']);
    redirect('membership.php');
}

// Tambah jumlah dilihat
$db->prepare("UPDATE books SET views_count = views_count + 1 WHERE id = ?")->execute([$bookId]);

// Cari lokasi file PDF
$pdfUrl = '';
$rawPdf = trim((string) ($book['pdf_file'] ?? ''));

if ($rawPdf !== '') {
    $candidates = [
        ['path' => UPLOADS_PATH . '/pdfs/' . basename($rawPdf), 'url' => UPLOADS_URL . '/pdfs/' . basename($rawPdf)],
        ['path' => UPLOADS_PATH . '/' . ltrim($rawPdf, '/'),     'url' => UPLOADS_URL . '/' . ltrim($rawPdf, '/')],
    ];
    foreach ($candidates as $item) {
        if (is_file($item['path'])) {
            $pdfUrl = $item['url'];
            break;
        }
    }
}

$savedPage = 1;
if (isLoggedIn()) {
    $stmtProg = $db->prepare("SELECT current_page FROM reading_progress WHERE user_id = ? AND book_id = ? LIMIT 1");
    $stmtProg->execute([$_SESSION['user_id'], $bookId]);
    $prog = $stmtProg->fetch();
    if ($prog && (int)$prog['current_page'] > 0) {
        $savedPage = (int)$prog['current_page'];
    }
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(generateCsrfToken()) ?>">
    <title>Baca: <?= e($book['title']) ?> - <?= APP_NAME ?></title>
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/page-flip@2.0.7/dist/css/page-flip.min.css" rel="stylesheet">
    <style>
        body {
            background: radial-gradient(circle at top, #10203d 0%, #070e1c 75%);
            color: #f8fafc;
            margin: 0;
            font-family: system-ui, -apple-system, sans-serif;
            min-height: 100vh;
        }
        .reader-topbar {
            background: #101c34;
            border-bottom: 1px solid rgba(255, 255, 255, 0.1);
            position: sticky;
            top: 0;
            z-index: 1030;
            padding: 0.65rem 1rem;
        }
        .reader-toolbar-controls {
            background: #162440;
            border-bottom: 1px solid rgba(255, 255, 255, 0.08);
            padding: 0.5rem 1rem;
            position: sticky;
            top: 56px;
            z-index: 1020;
        }
        .canvas-stage {
            min-height: calc(100vh - 115px);
            display: flex;
            flex-direction: column;
            justify-content: space-between;
            align-items: center;
            padding: 0.85rem 1rem 1.15rem;
            gap: 0.65rem;
            overflow-x: auto;
            transition: background-color 0.25s ease;
        }
        .stage-watermark-bar {
            width: 100%;
            max-width: 1180px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 0.75rem;
            font-size: 0.72rem;
            letter-spacing: 0.08em;
            text-transform: uppercase;
            color: rgba(148, 163, 184, 0.62);
            padding: 0.15rem 0.5rem;
            user-select: none;
        }
        .stage-watermark-brand {
            font-weight: 700;
            color: rgba(249, 115, 22, 0.68);
        }
        .stage-quick-list {
            display: inline-flex;
            flex-wrap: wrap;
            align-items: center;
            gap: 0.45rem;
            letter-spacing: normal;
            text-transform: none;
            font-size: 0.75rem;
        }
        .stage-jump-link {
            background: rgba(255, 255, 255, 0.04);
            border: 1px solid rgba(255, 255, 255, 0.1);
            color: rgba(226, 232, 240, 0.78);
            border-radius: 999px;
            padding: 0.12rem 0.6rem;
            font-size: 0.72rem;
            cursor: pointer;
            transition: all 0.15s ease;
        }
        .stage-jump-link:hover {
            background: rgba(249, 115, 22, 0.18);
            border-color: rgba(249, 115, 22, 0.45);
            color: #fff;
        }
        #pdfCanvas {
            background: #ffffff;
            border-radius: 6px;
            box-shadow: 0 20px 50px rgba(0, 0, 0, 0.55);
            max-width: 100%;
            max-height: calc(100vh - 210px);
            width: auto;
            height: auto;
            transition: filter 0.25s ease;
            user-select: none;
        }
        .page-input {
            width: 64px;
            text-align: center;
            background: #0b1324;
            border: 1px solid rgba(255, 255, 255, 0.2);
            color: #fff;
            border-radius: 6px;
            padding: 2px 6px;
        }
        .btn-accent { background: #f97316; color: #fff; border: none; }
        .btn-accent:hover { background: #ea580c; color: #fff; }
        .paper-mode-group .btn.active,
        .view-mode-group .btn.active {
            background-color: #f97316;
            border-color: #f97316;
            color: #fff;
        }

        /* Tampilan Fisik Buku Terbuka 3D (Spine Tengah + Ketebalan Kertas + Bayangan) */
        #flipbookWrapper {
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            width: 100%;
            max-width: 1220px;
            margin: 0 auto;
            transition: filter 0.25s ease;
        }
        .book-3d-shell {
            position: relative;
            display: inline-block;
            padding: 8px 14px 12px;
            border-radius: 10px;
            background: linear-gradient(180deg, #1b2842 0%, #0f172a 100%);
            box-shadow:
                0 28px 65px rgba(0, 0, 0, 0.8),
                0 10px 24px rgba(2, 6, 23, 0.7),
                inset 0 1px 0 rgba(255, 255, 255, 0.14);
        }
        /* Ketebalan tepi kertas kiri dan kanan buku */
        .book-3d-shell::before,
        .book-3d-shell::after {
            content: "";
            position: absolute;
            top: 10px;
            bottom: 14px;
            width: 8px;
            pointer-events: none;
            z-index: 5;
        }
        .book-3d-shell::before {
            left: 6px;
            border-radius: 3px 0 0 3px;
            background: repeating-linear-gradient(
                to bottom,
                #cbd5e1 0px,
                #cbd5e1 1.5px,
                #f8fafc 1.5px,
                #f8fafc 3px
            );
            box-shadow: inset -2px 0 4px rgba(15, 23, 42, 0.35);
        }
        .book-3d-shell::after {
            right: 6px;
            border-radius: 0 3px 3px 0;
            background: repeating-linear-gradient(
                to bottom,
                #cbd5e1 0px,
                #cbd5e1 1.5px,
                #f8fafc 1.5px,
                #f8fafc 3px
            );
            box-shadow: inset 2px 0 4px rgba(15, 23, 42, 0.35);
        }
        #flipbookContainer {
            position: relative;
            border-radius: 4px;
            margin: 0 auto;
            overflow: hidden;
        }
        /* Bayangan lipatan punggung buku (gutter/spine) di tengah spread */
        #flipbookContainer::after {
            content: "";
            position: absolute;
            top: 0;
            bottom: 0;
            left: 50%;
            width: 44px;
            transform: translateX(-50%);
            pointer-events: none;
            z-index: 30;
            background: linear-gradient(
                to right,
                rgba(15, 23, 42, 0.0) 0%,
                rgba(15, 23, 42, 0.16) 35%,
                rgba(2, 6, 23, 0.42) 50%,
                rgba(15, 23, 42, 0.16) 65%,
                rgba(15, 23, 42, 0.0) 100%
            );
        }
        .flip-page {
            background: linear-gradient(90deg, #f8fafc 0%, #ffffff 18%, #ffffff 82%, #f1f5f9 100%);
            overflow: hidden;
            display: flex;
            align-items: center;
            justify-content: center;
            box-shadow: inset 0 0 28px rgba(15, 23, 42, 0.08);
        }
        .flip-page canvas {
            width: 100% !important;
            height: 100% !important;
            object-fit: contain;
            display: block;
            user-select: none;
        }
        .flip-page-placeholder {
            color: #64748b;
            font-size: 0.85rem;
            display: flex;
            flex-direction: column;
            align-items: center;
            gap: 0.4rem;
        }
    </style>
</head>
<body>

    <header class="reader-topbar">
        <div class="container-fluid d-flex align-items-center justify-content-between gap-3">
            <div class="d-flex align-items-center gap-3 overflow-hidden">
                <a href="<?= BASE_URL ?>/book-detail.php?id=<?= (int) $book['id'] ?>" class="btn btn-sm btn-outline-light rounded-pill px-3">
                    <i class="bi bi-arrow-left me-1"></i> Kembali
                </a>
                <div class="overflow-hidden">
                    <h6 class="mb-0 fw-bold text-truncate"><?= e($book['title']) ?></h6>
                    <small class="text-white-50 d-block text-truncate">
                        oleh <?= e($book['author']) ?> &bull; <?= e($book['category_name'] ?? 'Umum') ?>
                    </small>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2 flex-shrink-0">
                <span id="saveStatus" class="badge bg-dark border border-secondary text-white-50 d-none d-lg-inline-block">
                    <i class="bi bi-cloud-check text-success me-1"></i> Progres tersimpan
                </span>
                <button type="button" id="btnFullscreen" class="btn btn-sm btn-outline-light" title="Layar Penuh">
                    <i class="bi bi-arrows-fullscreen"></i>
                </button>
            </div>
        </div>
    </header>

    <div class="reader-toolbar-controls">
        <div class="container-fluid d-flex flex-wrap align-items-center justify-content-center gap-2 gap-md-3">
            <!-- Mode Tampilan: 1 Halaman vs 3D Flipbook -->
            <div class="btn-group btn-group-sm view-mode-group" role="group" aria-label="Mode Tampilan Buku">
                <button type="button" class="btn btn-outline-light active" data-viewmode="single" title="Tampilan 1 Halaman Standar">
                    <i class="bi bi-file-earmark-text me-1"></i>1 Halaman
                </button>
                <button type="button" class="btn btn-outline-light" data-viewmode="flip3d" title="Tampilan Buku Flip 3D Interaktif">
                    <i class="bi bi-book-half me-1"></i>3D Flipbook
                </button>
            </div>

            <div class="vr text-white-50 d-none d-sm-block"></div>

            <!-- Navigasi Halaman -->
            <div class="d-flex align-items-center gap-2">
                <button type="button" id="prevPage" class="btn btn-sm btn-secondary">
                    <i class="bi bi-chevron-left"></i> Sebelumnya
                </button>
                <div class="d-flex align-items-center gap-1 small">
                    <span>Hal.</span>
                    <input type="number" id="pageNumInput" class="page-input" value="<?= $savedPage ?>" min="1">
                    <span>/ <strong id="pageCount">-</strong></span>
                </div>
                <button type="button" id="nextPage" class="btn btn-sm btn-accent">
                    Berikutnya <i class="bi bi-chevron-right"></i>
                </button>
            </div>

            <div class="vr text-white-50 d-none d-sm-block"></div>

            <!-- Kontrol Zoom (Aktif pada mode 1 Halaman) -->
            <div class="d-flex align-items-center gap-1" id="zoomControlGroup">
                <button type="button" id="zoomOut" class="btn btn-sm btn-outline-light" title="Perkecil">
                    <i class="bi bi-zoom-out"></i>
                </button>
                <span id="zoomLabel" class="small px-2 text-white-50">120%</span>
                <button type="button" id="zoomIn" class="btn btn-sm btn-outline-light" title="Perbesar">
                    <i class="bi bi-zoom-in"></i>
                </button>
            </div>

            <div class="vr text-white-50 d-none d-md-block"></div>

            <!-- Mode Kertas Baca -->
            <div class="btn-group btn-group-sm paper-mode-group" role="group" aria-label="Mode Kertas Baca">
                <button type="button" class="btn btn-outline-light active" data-paper="normal" title="Kertas Putih Standar">
                    <i class="bi bi-sun me-1"></i>Terang
                </button>
            </div>

            <div class="vr text-white-50 d-none d-md-block"></div>

            <!-- Penanda & Kartu Kutipan -->
            <div class="d-flex align-items-center gap-2">
                <button type="button" id="btnAddBookmark" class="btn btn-sm btn-outline-warning rounded-pill px-3" title="Tandai halaman saat ini">
                    <i class="bi bi-bookmark-plus me-1"></i> Tandai Hal.
                </button>
                <button type="button" id="btnOpenQuoteModal" class="btn btn-sm btn-outline-info rounded-pill px-3" data-bs-toggle="modal" data-bs-target="#quoteCardModal">
                    <i class="bi bi-quote me-1"></i> Buat Kutipan
                </button>
            </div>
        </div>
    </div>

    <!-- Daftar Penanda Halaman Tersimpan (List Ringkas di Atas Panggung) -->
    <div id="bookmarkStrip" class="container-fluid px-3 pt-2 d-none" style="max-width: 1180px;">
        <div class="d-flex flex-wrap align-items-center gap-2 small bg-dark bg-opacity-50 border border-secondary border-opacity-25 rounded-3 px-3 py-1.5">
            <span class="text-warning fw-semibold"><i class="bi bi-bookmarks-fill me-1"></i> Penanda:</span>
            <div id="bookmarkList" class="d-flex flex-wrap align-items-center gap-2"></div>
        </div>
    </div>

    <main class="canvas-stage">
        <!-- Watermark & List Loncat Atas -->
        <div class="stage-watermark-bar">
            <span class="stage-watermark-brand"><i class="bi bi-book-half me-1"></i>LAYAR LITERASI</span>
            <div class="stage-quick-list" id="topQuickJump">
                <button type="button" class="stage-jump-link" data-jump-ratio="0">Awal</button>
                <button type="button" class="stage-jump-link" data-jump-ratio="0.25">25%</button>
                <button type="button" class="stage-jump-link" data-jump-ratio="0.5">50%</button>
                <button type="button" class="stage-jump-link" data-jump-ratio="0.75">75%</button>
                <button type="button" class="stage-jump-link" data-jump-ratio="1">Akhir</button>
            </div>
        </div>

        <?php if ($pdfUrl === ''): ?>
            <div class="alert alert-warning rounded-4 my-auto text-center p-4">
                <h5 class="fw-bold mb-1">File PDF Belum Ditemukan</h5>
                <p class="small mb-0">Silakan upload file <code>.pdf</code> buku ini melalui menu <strong>Dashboard Admin &rarr; Kelola Buku</strong>.</p>
            </div>
        <?php else: ?>
            <div id="loadingSpinner" class="text-center my-auto">
                <div class="spinner-border text-warning mb-2" role="status"></div>
                <p class="small text-white-50 mb-0">Memuat dokumen PDF...</p>
            </div>

            <!-- Mode 1 Halaman Standar -->
            <canvas id="pdfCanvas" class="d-none" oncontextmenu="return false;"></canvas>

            <!-- Mode 3D Flipbook Berbingkai Buku Terbuka -->
            <div id="flipbookWrapper" class="d-none" oncontextmenu="return false;">
                <div class="book-3d-shell">
                    <div id="flipbookContainer"></div>
                </div>
            </div>
        <?php endif; ?>

        <!-- Watermark & Petunjuk Bawah -->
        <div class="stage-watermark-bar">
            <span class="stage-watermark-brand">LAYAR LITERASI DIGITAL LIBRARY</span>
            <span class="d-none d-sm-inline">Geser sudut halaman atau gunakan tombol panah &larr; &rarr; untuk membalik</span>
        </div>
    </main>

    <!-- Modal Generator Kartu Kutipan (Quote Card PNG) -->
    <div class="modal fade" id="quoteCardModal" tabindex="-1" aria-labelledby="quoteCardModalLabel" aria-hidden="true">
        <div class="modal-dialog modal-lg modal-dialog-centered">
            <div class="modal-content bg-dark text-white border-secondary rounded-4">
                <div class="modal-header border-secondary">
                    <h5 class="modal-title fw-bold" id="quoteCardModalLabel">
                        <i class="bi bi-card-image text-warning me-2"></i>Buat Kartu Kutipan Buku
                    </h5>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Tutup"></button>
                </div>
                <div class="modal-body">
                    <div class="row g-4 align-items-center">
                        <div class="col-md-6">
                            <label for="quoteTextInput" class="form-label small text-white-50">Tulis atau tempel kalimat favorit dari halaman ini:</label>
                            <textarea id="quoteTextInput" class="form-control bg-black text-white border-secondary rounded-3 mb-3" rows="4" maxlength="260" placeholder="Contoh: Membaca adalah cara terbaik untuk berdialog dengan pikiran-pikiran terbaik sepanjang masa."></textarea>

                            <label class="form-label small text-white-50 d-block">Pilih Tema Kartu:</label>
                            <div class="d-flex gap-2 mb-3" id="quoteThemeGroup">
                                <button type="button" class="btn btn-sm btn-primary rounded-pill px-3 active" data-qtheme="navy">Midnight Navy</button>
                                <button type="button" class="btn btn-sm btn-outline-light rounded-pill px-3" data-qtheme="cream">Kertas Hangat</button>
                                <button type="button" class="btn btn-sm btn-outline-warning rounded-pill px-3" data-qtheme="sunset">Oranye</button>
                            </div>

                            <button type="button" id="btnDownloadQuote" class="btn btn-accent w-100 rounded-pill fw-semibold py-2">
                                <i class="bi bi-download me-1"></i> Unduh Kartu Kutipan (PNG)
                            </button>
                        </div>

                        <div class="col-md-6 text-center">
                            <canvas id="quotePreviewCanvas" width="600" height="600" class="img-fluid rounded-4 shadow border border-secondary" style="max-height: 320px;"></canvas>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/page-flip@2.0.7/dist/js/page-flip.browser.min.js"></script>
    <script>
    (function () {
        const bookId     = <?= (int) $book['id'] ?>;
        const bookTitle  = <?= json_encode($book['title']) ?>;
        const bookAuthor = <?= json_encode($book['author']) ?>;

        // 1. Mode Kertas Baca (Terang)
        const canvas          = document.getElementById('pdfCanvas');
        const flipbookWrapper = document.getElementById('flipbookWrapper');
        const paperButtons    = document.querySelectorAll('.paper-mode-group [data-paper]');

        function applyPaperMode() {
            [canvas, flipbookWrapper].forEach(el => {
                if (!el) return;
                el.classList.remove('paper-sepia', 'paper-night');
            });
            paperButtons.forEach(btn => {
                btn.classList.toggle('active', btn.dataset.paper === 'normal');
            });
            try { localStorage.setItem('ll_reader_paper_mode', 'normal'); } catch (e) {}
        }

        paperButtons.forEach(btn => {
            btn.addEventListener('click', applyPaperMode);
        });
        applyPaperMode();

        // 2. Generator Kartu Kutipan (Quote Card PNG)
        const quoteInput   = document.getElementById('quoteTextInput');
        const quoteCanvas  = document.getElementById('quotePreviewCanvas');
        const themeButtons = document.querySelectorAll('#quoteThemeGroup [data-qtheme]');
        let currentQTheme  = 'navy';

        function wrapTextLines(ctx, text, maxWidth) {
            const words = text.split(/\s+/);
            const lines = [];
            let line = '';
            for (const word of words) {
                const testLine = line ? line + ' ' + word : word;
                if (ctx.measureText(testLine).width > maxWidth && line) {
                    lines.push(line);
                    line = word;
                } else {
                    line = testLine;
                }
            }
            if (line) lines.push(line);
            return lines;
        }

        function drawQuoteCard() {
            if (!quoteCanvas) return;
            const qCtx = quoteCanvas.getContext('2d');
            const w = quoteCanvas.width;
            const h = quoteCanvas.height;

            const themes = {
                navy:   { bg1: '#0b1324', bg2: '#1e293b', text: '#f8fafc', accent: '#f97316', muted: '#94a3b8' },
                cream:  { bg1: '#fdf8f0', bg2: '#f3e8d2', text: '#1e293b', accent: '#ea580c', muted: '#64748b' },
                sunset: { bg1: '#7c2d12', bg2: '#ea580c', text: '#ffffff', accent: '#fde047', muted: '#ffedd5' }
            };
            const t = themes[currentQTheme] || themes.navy;

            const grad = qCtx.createLinearGradient(0, 0, w, h);
            grad.addColorStop(0, t.bg1);
            grad.addColorStop(1, t.bg2);
            qCtx.fillStyle = grad;
            qCtx.fillRect(0, 0, w, h);

            qCtx.strokeStyle = t.accent;
            qCtx.lineWidth = 4;
            qCtx.strokeRect(28, 28, w - 56, h - 56);

            qCtx.fillStyle = t.accent;
            qCtx.font = 'bold 72px Georgia, serif';
            qCtx.fillText('“', 54, 118);

            const rawQuote = (quoteInput?.value || '').trim() || 'Membaca adalah jendela dunia yang membuka cakrawala pengetahuan baru setiap hari.';
            qCtx.fillStyle = t.text;
            qCtx.font = '600 26px system-ui, -apple-system, sans-serif';
            const lines = wrapTextLines(qCtx, rawQuote, w - 120).slice(0, 7);
            const lineHeight = 38;
            const startY = Math.max(165, (h - lines.length * lineHeight) / 2);

            lines.forEach((ln, i) => {
                qCtx.fillText(ln, 60, startY + i * lineHeight);
            });

            const curPage = document.getElementById('pageNumInput')?.value || '1';
            qCtx.fillStyle = t.accent;
            qCtx.fillRect(60, h - 138, 64, 4);

            qCtx.fillStyle = t.text;
            qCtx.font = 'bold 20px system-ui, -apple-system, sans-serif';
            const shortTitle = bookTitle.length > 36 ? bookTitle.slice(0, 35) + '…' : bookTitle;
            qCtx.fillText(shortTitle, 60, h - 102);

            qCtx.fillStyle = t.muted;
            qCtx.font = '16px system-ui, -apple-system, sans-serif';
            qCtx.fillText(`oleh ${bookAuthor} • Hal. ${curPage}`, 60, h - 74);

            qCtx.fillStyle = t.accent;
            qCtx.font = 'bold 14px system-ui, -apple-system, sans-serif';
            qCtx.textAlign = 'right';
            qCtx.fillText('LAYAR LITERASI', w - 54, h - 52);
            qCtx.textAlign = 'left';
        }

        if (quoteInput) quoteInput.addEventListener('input', drawQuoteCard);
        themeButtons.forEach(btn => {
            btn.addEventListener('click', () => {
                currentQTheme = btn.dataset.qtheme;
                themeButtons.forEach(b => b.classList.toggle('active', b === btn));
                drawQuoteCard();
            });
        });
        document.getElementById('btnOpenQuoteModal')?.addEventListener('click', drawQuoteCard);
        document.getElementById('btnDownloadQuote')?.addEventListener('click', () => {
            drawQuoteCard();
            const link = document.createElement('a');
            link.download = `Kutipan-${bookTitle.replace(/[^a-z0-9]/gi, '_')}.png`;
            link.href = quoteCanvas.toDataURL('image/png');
            link.click();
        });
        drawQuoteCard();

        // 3. PDF.js Renderer + 3D Flipbook (StPageFlip)
        const pdfUrl = <?= json_encode($pdfUrl) ?>;
        if (!pdfUrl) return;

        pdfjsLib.GlobalWorkerOptions.workerSrc = 'https://cdnjs.cloudflare.com/ajax/libs/pdf.js/3.11.174/pdf.worker.min.js';

        let pdfDoc          = null;
        let pageNum         = <?= (int) $savedPage ?>;
        let pageRendering   = false;
        let pageNumPending  = null;
        let scale           = 1.2;
        let currentViewMode = localStorage.getItem('ll_reader_view_mode') || 'flip3d';
        let pageFlipInst    = null;
        const renderedFlipPages = new Set();

        const ctx              = canvas.getContext('2d');
        const pageInput        = document.getElementById('pageNumInput');
        const pageCountEl      = document.getElementById('pageCount');
        const zoomLabel        = document.getElementById('zoomLabel');
        const zoomControlGroup = document.getElementById('zoomControlGroup');
        const spinner          = document.getElementById('loadingSpinner');
        const saveStatus       = document.getElementById('saveStatus');
        const flipContainer    = document.getElementById('flipbookContainer');
        const viewModeButtons  = document.querySelectorAll('.view-mode-group [data-viewmode]');

        function saveProgress(current, total) {
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
            const formData = new FormData();
            formData.append('book_id', bookId);
            formData.append('current_page', current);
            formData.append('total_pages', total);

            fetch('read.php?action=save_progress', {
                method: 'POST',
                headers: { 'X-CSRF-TOKEN': csrfToken },
                body: formData
            })
                .then(async res => {
                    const data = await res.json().catch(() => ({}));
                    if (res.status === 401 || data.session_replaced) {
                        window.location.href = data.redirect || <?= json_encode(BASE_URL . '/login.php?session_status=replaced') ?>;
                        return;
                    }
                    if (data.status === 'ok' && saveStatus) {
                        saveStatus.innerHTML = `<i class="bi bi-cloud-check text-success me-1"></i> Tersimpan (${data.percentage}%)`;
                    }
                })
                .catch(() => {});
        }

        function renderSinglePage(num) {
            pageRendering = true;
            pdfDoc.getPage(num).then(function (page) {
                const viewport = page.getViewport({ scale: scale });
                canvas.height = viewport.height;
                canvas.width  = viewport.width;

                page.render({ canvasContext: ctx, viewport: viewport }).promise.then(function () {
                    pageRendering = false;
                    spinner.classList.add('d-none');
                    canvas.classList.remove('d-none');

                    pageInput.value = num;
                    zoomLabel.textContent = Math.round(scale * 100) + '%';
                    saveProgress(num, pdfDoc.numPages);

                    if (pageNumPending !== null) {
                        renderSinglePage(pageNumPending);
                        pageNumPending = null;
                    }
                });
            });
        }

        function queueRenderPage(num) {
            if (currentViewMode === 'flip3d' && pageFlipInst) {
                const targetIdx = Math.max(0, Math.min(pdfDoc.numPages - 1, num - 1));
                pageFlipInst.flip(targetIdx);
                return;
            }
            if (pageRendering) {
                pageNumPending = num;
            } else {
                renderSinglePage(num);
            }
        }

        function renderFlipPageCanvas(num) {
            if (!pdfDoc || num < 1 || num > pdfDoc.numPages || renderedFlipPages.has(num)) return;
            renderedFlipPages.add(num);

            const pageEl = flipContainer.querySelector(`.flip-page[data-page="${num}"]`);
            if (!pageEl) return;

            pdfDoc.getPage(num).then(function (page) {
                const viewport = page.getViewport({ scale: 1.5 });
                const pgCanvas = document.createElement('canvas');
                pgCanvas.width  = viewport.width;
                pgCanvas.height = viewport.height;

                page.render({ canvasContext: pgCanvas.getContext('2d'), viewport: viewport }).promise.then(function () {
                    pageEl.innerHTML = '';
                    pageEl.appendChild(pgCanvas);
                });
            });
        }

        function preloadNearbyFlipPages(centerPage) {
            for (let p = centerPage - 2; p <= centerPage + 3; p++) {
                renderFlipPageCanvas(p);
            }
        }

        function initFlipbook3D() {
            if (!pdfDoc || typeof St === 'undefined' || !St.PageFlip) {
                alert('Library 3D Flipbook belum termuat, pastikan koneksi internet aktif.');
                switchViewMode('single');
                return;
            }

            if (pageFlipInst) {
                preloadNearbyFlipPages(pageNum);
                const idx = Math.max(0, Math.min(pdfDoc.numPages - 1, pageNum - 1));
                pageFlipInst.turnToPage(idx);
                return;
            }

            flipContainer.innerHTML = '';
            renderedFlipPages.clear();

            for (let i = 1; i <= pdfDoc.numPages; i++) {
                const pageDiv = document.createElement('div');
                pageDiv.className = 'flip-page';
                pageDiv.dataset.page = i;
                if (i === 1 || i === pdfDoc.numPages) {
                    pageDiv.dataset.density = 'hard';
                }
                pageDiv.innerHTML = `<div class="flip-page-placeholder"><div class="spinner-border spinner-border-sm text-secondary"></div><span>Halaman ${i}</span></div>`;
                flipContainer.appendChild(pageDiv);
            }

            const isMobile = window.innerWidth < 768;
            const availW   = window.innerWidth - 64;
            const maxByH   = Math.round((window.innerHeight - 205) / 1.35);
            const singlePageWidth  = isMobile
                ? Math.min(390, Math.max(280, availW))
                : Math.min(560, Math.max(360, Math.min(Math.floor(availW / 2), maxByH)));
            const singlePageHeight = Math.round(singlePageWidth * 1.35);

            pageFlipInst = new St.PageFlip(flipContainer, {
                width: singlePageWidth,
                height: singlePageHeight,
                size: 'fixed',
                minWidth: 280,
                maxWidth: 580,
                minHeight: 380,
                maxHeight: 780,
                maxShadowOpacity: 0.45,
                showCover: true,
                mobileScrollSupport: false,
                usePortrait: isMobile,
                startPage: Math.max(0, Math.min(pdfDoc.numPages - 1, pageNum - 1))
            });

            pageFlipInst.loadFromHTML(flipContainer.querySelectorAll('.flip-page'));

            pageFlipInst.on('flip', (e) => {
                pageNum = (e.data || 0) + 1;
                pageInput.value = pageNum;
                preloadNearbyFlipPages(pageNum);
                saveProgress(pageNum, pdfDoc.numPages);
            });

            preloadNearbyFlipPages(pageNum);
        }

        function setupQuickJumpButtons(totalPages) {
            document.querySelectorAll('#topQuickJump [data-jump-ratio]').forEach(btn => {
                const ratio = parseFloat(btn.dataset.jumpRatio || '0');
                const targetPg = ratio <= 0 ? 1 : Math.max(1, Math.min(totalPages, Math.round(totalPages * ratio)));
                btn.onclick = () => {
                    pageNum = targetPg;
                    pageInput.value = targetPg;
                    queueRenderPage(targetPg);
                };
            });
        }

        function switchViewMode(mode) {
            currentViewMode = mode;
            try { localStorage.setItem('ll_reader_view_mode', mode); } catch (e) {}

            viewModeButtons.forEach(btn => {
                btn.classList.toggle('active', btn.dataset.viewmode === mode);
            });

            if (!pdfDoc) return;

            if (mode === 'flip3d') {
                canvas.classList.add('d-none');
                flipbookWrapper.classList.remove('d-none');
                if (zoomControlGroup) zoomControlGroup.classList.add('opacity-50');
                initFlipbook3D();
            } else {
                flipbookWrapper.classList.add('d-none');
                canvas.classList.remove('d-none');
                if (zoomControlGroup) zoomControlGroup.classList.remove('opacity-50');
                renderSinglePage(pageNum);
            }
        }

        viewModeButtons.forEach(btn => {
            btn.addEventListener('click', () => switchViewMode(btn.dataset.viewmode));
        });

        pdfjsLib.getDocument(pdfUrl).promise.then(function (pdfDoc_) {
            pdfDoc = pdfDoc_;
            pageCountEl.textContent = pdfDoc.numPages;
            pageInput.max = pdfDoc.numPages;
            if (pageNum > pdfDoc.numPages) pageNum = 1;

            setupQuickJumpButtons(pdfDoc.numPages);

            spinner.classList.add('d-none');
            switchViewMode(currentViewMode);
        }).catch(function (err) {
            spinner.innerHTML = `<div class="alert alert-danger">Gagal memuat PDF: ${err.message}</div>`;
        });

        document.getElementById('prevPage').addEventListener('click', () => {
            if (!pdfDoc) return;
            if (currentViewMode === 'flip3d' && pageFlipInst) {
                pageFlipInst.flipPrev();
            } else if (pageNum > 1) {
                pageNum--;
                queueRenderPage(pageNum);
            }
        });

        document.getElementById('nextPage').addEventListener('click', () => {
            if (!pdfDoc) return;
            if (currentViewMode === 'flip3d' && pageFlipInst) {
                pageFlipInst.flipNext();
            } else if (pageNum < pdfDoc.numPages) {
                pageNum++;
                queueRenderPage(pageNum);
            }
        });

        pageInput.addEventListener('change', function () {
            if (!pdfDoc) return;
            let target = parseInt(this.value, 10) || 1;
            target = Math.max(1, Math.min(pdfDoc.numPages, target));
            pageNum = target;
            queueRenderPage(pageNum);
        });

        document.getElementById('zoomIn').addEventListener('click', () => {
            if (currentViewMode === 'flip3d') return;
            if (pdfDoc && scale < 2.6) { scale += 0.2; queueRenderPage(pageNum); }
        });

        document.getElementById('zoomOut').addEventListener('click', () => {
            if (currentViewMode === 'flip3d') return;
            if (pdfDoc && scale > 0.6) { scale -= 0.2; queueRenderPage(pageNum); }
        });

        document.getElementById('btnFullscreen').addEventListener('click', () => {
            if (!document.fullscreenElement) document.documentElement.requestFullscreen();
            else document.exitFullscreen();
        });

        document.addEventListener('keydown', (e) => {
            if (document.activeElement === pageInput || document.activeElement === quoteInput) return;
            if (e.key === 'ArrowRight') document.getElementById('nextPage').click();
            if (e.key === 'ArrowLeft') document.getElementById('prevPage').click();
        });

        // 4. Quick Bookmark Halaman
        const bookmarkKey   = `ll_bookmarks_book_${bookId}`;
        const btnBookmark   = document.getElementById('btnAddBookmark');
        const bookmarkStrip = document.getElementById('bookmarkStrip');
        const bookmarkList  = document.getElementById('bookmarkList');

        function loadBookmarks() {
            try {
                const raw = localStorage.getItem(bookmarkKey);
                const parsed = raw ? JSON.parse(raw) : [];
                return Array.isArray(parsed) ? parsed : [];
            } catch (e) {
                return [];
            }
        }

        function saveBookmarks(list) {
            try { localStorage.setItem(bookmarkKey, JSON.stringify(list)); } catch (e) {}
        }

        function renderBookmarks() {
            if (!bookmarkStrip || !bookmarkList) return;
            const items = loadBookmarks().sort((a, b) => a.page - b.page);
            bookmarkList.innerHTML = '';

            if (items.length === 0) {
                bookmarkStrip.classList.add('d-none');
                return;
            }

            bookmarkStrip.classList.remove('d-none');
            items.forEach((item, index) => {
                const chip = document.createElement('div');
                chip.className = 'd-inline-flex align-items-center gap-1 bg-secondary bg-opacity-25 border border-light border-opacity-25 rounded-pill px-2.5 py-0.5';

                const jumpBtn = document.createElement('button');
                jumpBtn.type = 'button';
                jumpBtn.className = 'btn btn-link btn-sm text-white text-decoration-none p-0';
                jumpBtn.style.fontSize = '0.76rem';
                jumpBtn.textContent = item.note ? `Hal. ${item.page} · ${item.note}` : `Hal. ${item.page}`;
                jumpBtn.addEventListener('click', () => {
                    if (pdfDoc) {
                        pageNum = Math.max(1, Math.min(pdfDoc.numPages, item.page));
                        queueRenderPage(pageNum);
                    }
                });

                const delBtn = document.createElement('button');
                delBtn.type = 'button';
                delBtn.className = 'btn btn-link btn-sm text-white-50 text-decoration-none p-0 ms-1';
                delBtn.style.fontSize = '0.75rem';
                delBtn.title = 'Hapus penanda';
                delBtn.innerHTML = '&times;';
                delBtn.addEventListener('click', () => {
                    const updated = loadBookmarks().filter((_, idx) => idx !== index);
                    saveBookmarks(updated);
                    renderBookmarks();
                });

                chip.appendChild(jumpBtn);
                chip.appendChild(delBtn);
                bookmarkList.appendChild(chip);
            });
        }

        if (btnBookmark) {
            btnBookmark.addEventListener('click', () => {
                const current = Math.max(1, parseInt(pageInput?.value || pageNum, 10) || 1);
                const noteInput = prompt(`Catatan singkat untuk Halaman ${current} (opsional):`, '');
                if (noteInput === null) return;

                const existing = loadBookmarks().filter(b => b.page !== current);
                existing.push({ page: current, note: noteInput.trim().slice(0, 32) });
                saveBookmarks(existing);
                renderBookmarks();
            });
        }

        renderBookmarks();
    })();
    </script>
</body>
</html>