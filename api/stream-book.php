<?php
/**
 * Secure Book Stream API - supports local PDF + remote pdf_url (Open Library / Archive.org)
 * Prevents unauthorized direct downloads and verifies permissions
 */
require_once __DIR__ . '/../config/app.php';

$bookId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($bookId <= 0) {
    http_response_code(400);
    exit('Invalid book ID.');
}

$db = getDB();
$stmt = $db->prepare("SELECT * FROM books WHERE id = ? LIMIT 1");
$stmt->execute([$bookId]);
$book = $stmt->fetch();

if (!$book) {
    http_response_code(404);
    exit('Buku tidak ditemukan.');
}

$currentUser = currentUser();
$access = canAccessBook($currentUser, $book);
if (!$access['allowed']) {
    http_response_code(!empty($access['need_login']) ? 401 : 403);
    exit('Akses ditolak: ' . ($access['reason'] ?? 'Anda tidak memiliki hak akses membaca buku ini.'));
}

// 1) Remote pdf_url -> redirect (PDF.js can fetch via our proxy to keep referrer clean)
if (!empty($book['pdf_url']) && filter_var($book['pdf_url'], FILTER_VALIDATE_URL)) {
    $url = $book['pdf_url'];
    // Allow only whitelisted hosts to avoid SSRF
    $host = parse_url($url, PHP_URL_HOST);
    $allowed = ['archive.org', 'ia800900.us.archive.org', 'ia800904.us.archive.org', 'ia802800.us.archive.org', 'www.gutenberg.org', 'www.w3.org', 'openlibrary.org'];
    $ok = false;
    foreach ($allowed as $a) {
        if (str_ends_with($host, $a) || $host === $a) { $ok = true; break; }
    }
    // Archive.org often uses *.archive.org subdomain
    if (str_ends_with($host, '.archive.org')) $ok = true;
    if (!$ok) {
        http_response_code(403);
        exit('Remote host tidak diizinkan.');
    }
    // For archive.org/gutenberg we proxy to avoid CORS, else redirect
    // Do lightweight proxy with stream
    if (ob_get_level()) ob_end_clean();
    $ctx = stream_context_create(['http' => ['timeout' => 30, 'header' => "User-Agent: LayarLiterasi/1.0\r\n"]]);
    $headers = @get_headers($url, 1);
    // Try to stream remote file directly
    header('Content-Type: application/pdf');
    header('Cache-Control: private, max-age=300');
    header('X-Content-Type-Options: nosniff');
    // Use readfile via context - simplest
    $fp = @fopen($url, 'rb', false, $ctx);
    if ($fp) {
        while (!feof($fp)) { echo fread($fp, 65536); flush(); }
        fclose($fp);
        exit;
    }
    // Fallback redirect
    header("Location: $url");
    exit;
}

// 2) Local file
$pdfFileName = $book['pdf_file'] ?? '';
$filePath = '';
if ($pdfFileName && file_exists(UPLOADS_PATH . '/books/' . $pdfFileName)) {
    $filePath = UPLOADS_PATH . '/books/' . $pdfFileName;
} else {
    $fallback = UPLOADS_PATH . '/books/sample_book_1.pdf';
    if (file_exists($fallback)) $filePath = $fallback;
}
if (!$filePath || !file_exists($filePath)) {
    http_response_code(404);
    exit('File dokumen tidak ditemukan di server.');
}
if (ob_get_level()) ob_end_clean();
header('Content-Type: application/pdf');
header('Content-Length: ' . filesize($filePath));
header('Content-Disposition: inline; filename="document_' . $book['id'] . '.pdf"');
header('Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');
header('Expires: 0');
header('X-Content-Type-Options: nosniff');
$fp = fopen($filePath, 'rb');
if ($fp) { while (!feof($fp)) { echo fread($fp, 65536); flush(); } fclose($fp); }
exit;
