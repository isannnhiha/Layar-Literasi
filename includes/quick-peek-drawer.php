<?php
/**
 * Quick Peek JSON Endpoint untuk Katalog
 * Layar Literasi Digital Library
 */
require_once __DIR__ . '/config/app.php';

header('Content-Type: application/json; charset=utf-8');

$bookId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($bookId <= 0) {
    echo json_encode(['ok' => false, 'message' => 'ID buku tidak valid.']);
    exit;
}

$db = getDB();
$stmt = $db->prepare("
    SELECT b.*, c.name AS category_name 
    FROM books b 
    LEFT JOIN categories c ON b.category_id = c.id 
    WHERE b.id = ? 
    LIMIT 1
");
$stmt->execute([$bookId]);
$book = $stmt->fetch();

if (!$book) {
    echo json_encode(['ok' => false, 'message' => 'Buku tidak ditemukan.']);
    exit;
}

// Cek keberadaan file PDF
$pdfUrl = '';
$hasPdf = false;
$rawPdf = trim((string)($book['pdf_file'] ?? ''));

if ($rawPdf !== '') {
    $candidates = [
        ['path' => UPLOADS_PATH . '/pdfs/' . basename($rawPdf), 'url' => UPLOADS_URL . '/pdfs/' . basename($rawPdf)],
        ['path' => UPLOADS_PATH . '/' . ltrim($rawPdf, '/'),     'url' => UPLOADS_URL . '/' . ltrim($rawPdf, '/')],
    ];
    foreach ($candidates as $cand) {
        if (is_file($cand['path'])) {
            $pdfUrl = $cand['url'];
            $hasPdf = true;
            break;
        }
    }
    if (!$hasPdf) {
        $pdfUrl = UPLOADS_URL . '/pdfs/' . basename($rawPdf);
        $hasPdf = true;
    }
}

$pubYear = $book['publication_year'] ?? ($book['year'] ?? ($book['tahun_terbit'] ?? ''));
$desc    = $book['description'] ?? ($book['synopsis'] ?? '');

echo json_encode([
    'ok'   => true,
    'book' => [
        'id'               => (int)$book['id'],
        'title'            => (string)$book['title'],
        'author'           => (string)$book['author'],
        'category_name'    => (string)($book['category_name'] ?? 'Umum'),
        'publisher'        => (string)($book['publisher'] ?? '-'),
        'publication_year' => !empty($pubYear) ? (string)$pubYear : '-',
        'pages'            => (int)($book['pages'] ?? 0),
        'rating'           => number_format((float)($book['rating'] ?? 0), 1),
        'stock'            => (int)($book['stock'] ?? 0),
        'membership_tier'  => strtoupper((string)($book['membership_tier'] ?? 'free')),
        'description'      => trim((string)$desc) !== '' ? (string)$desc : 'Belum ada ringkasan cerita untuk buku ini.',
        'cover_url'        => getBookCoverUrl($book['cover_image'] ?? null),
        'has_pdf'          => $hasPdf,
        'pdf_url'          => $pdfUrl,
        'read_url'         => BASE_URL . '/read.php?id=' . (int)$book['id'],
        'detail_url'       => BASE_URL . '/book-detail.php?id=' . (int)$book['id'],
    ]
]);