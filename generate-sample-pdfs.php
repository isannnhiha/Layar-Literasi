<?php
/**
 * Generator File PDF Otomatis untuk Seluruh Koleksi Buku
 * Jalankan sekali lewat browser, lalu hapus file ini setelah selesai.
 */
require_once __DIR__ . '/config/app.php';

$db = getDB();
$pdfDir = UPLOADS_PATH . '/pdfs';
if (!is_dir($pdfDir)) {
    mkdir($pdfDir, 0777, true);
}

// Cek kolom sinopsis yang tersedia di tabel books
$cols = $db->query("SHOW COLUMNS FROM books")->fetchAll(PDO::FETCH_COLUMN);
$descCol = null;
foreach (['description', 'synopsis', 'summary', 'content'] as $candidate) {
    if (in_array($candidate, $cols, true)) {
        $descCol = $candidate;
        break;
    }
}

function pdfEscape(string $text): string
{
    $ascii = iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $text);
    if ($ascii === false) {
        $ascii = preg_replace('/[^\x20-\x7E]/', '', $text);
    }
    $ascii = preg_replace('/\s+/', ' ', trim($ascii));
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $ascii);
}

function buildBookPdf(string $title, string $author, string $synopsis): string
{
    // Halaman 1: Sampul & Identitas Buku
    $p1  = "0.06 0.11 0.20 rg 0 700 595 142 re f\n";
    $p1 .= "0.98 0.45 0.09 rg 50 692 130 5 re f\n";
    $p1 .= "1 1 1 rg BT /F2 11 Tf 50 780 Td (LAYAR LITERASI - PERPUSTAKAAN DIGITAL) Tj ET\n";
    $p1 .= "0.80 0.85 0.92 rg BT /F1 10 Tf 50 760 Td (Edisi Baca Online PDF.js) Tj ET\n";

    $titleLines = explode("\n", wordwrap($title, 34, "\n", true));
    $y = 620;
    foreach (array_slice($titleLines, 0, 4) as $line) {
        $p1 .= "0.06 0.11 0.20 rg BT /F2 22 Tf 50 {$y} Td (" . pdfEscape($line) . ") Tj ET\n";
        $y -= 30;
    }

    $y -= 10;
    $p1 .= "0.35 0.40 0.48 rg BT /F1 13 Tf 50 {$y} Td (Penulis: " . pdfEscape($author) . ") Tj ET\n";
    $p1 .= "0.55 0.60 0.68 rg BT /F1 10 Tf 50 65 Td (Halaman 1 dari 2 - Gunakan tombol Berikutnya di toolbar untuk membaca sinopsis) Tj ET\n";

    // Halaman 2: Sinopsis & Pratinjau Bacaan
    $p2  = "0.98 0.45 0.09 rg 50 785 45 4 re f\n";
    $p2 .= "0.06 0.11 0.20 rg BT /F2 15 Tf 50 760 Td (SINOPSIS & PRATINJAU BUKU) Tj ET\n";
    $p2 .= "0.40 0.45 0.52 rg BT /F1 10 Tf 50 740 Td (" . pdfEscape($title . ' - ' . $author) . ") Tj ET\n";

    $bodyText = trim($synopsis) !== ''
        ? $synopsis
        : "Selamat membaca buku digital \"{$title}\" karya {$author} di platform Layar Literasi. Dokumen ini merupakan pratinjau baca online untuk menguji fitur pembaca interaktif PDF.js, pengaturan zoom, layar penuh, serta penyimpanan progres halaman otomatis.";

    $bodyLines = explode("\n", wordwrap($bodyText, 78, "\n", true));
    $y2 = 700;
    foreach (array_slice($bodyLines, 0, 34) as $line) {
        $p2 .= "0.15 0.18 0.24 rg BT /F1 11 Tf 50 {$y2} Td (" . pdfEscape($line) . ") Tj ET\n";
        $y2 -= 18;
    }

    $objects = [
        1 => "<< /Type /Catalog /Pages 2 0 R >>",
        2 => "<< /Type /Pages /Kids [3 0 R 5 0 R] /Count 2 >>",
        3 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 4 0 R /Resources << /Font << /F1 7 0 R /F2 8 0 R >> >> >>",
        4 => "<< /Length " . strlen($p1) . " >>\nstream\n{$p1}endstream",
        5 => "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Contents 6 0 R /Resources << /Font << /F1 7 0 R /F2 8 0 R >> >> >>",
        6 => "<< /Length " . strlen($p2) . " >>\nstream\n{$p2}endstream",
        7 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>",
        8 => "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold >>",
    ];

    $pdf = "%PDF-1.4\n";
    $offsets = [0];
    foreach ($objects as $num => $body) {
        $offsets[$num] = strlen($pdf);
        $pdf .= "{$num} 0 obj\n{$body}\nendobj\n";
    }

    $xrefPos = strlen($pdf);
    $pdf .= "xref\n0 " . (count($objects) + 1) . "\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size " . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF";

    return $pdf;
}

$selectDesc = $descCol ? ", `{$descCol}` AS synopsis" : ", '' AS synopsis";
$books = $db->query("SELECT id, title, author {$selectDesc} FROM books")->fetchAll();
$upd = $db->prepare("UPDATE books SET pdf_file = ? WHERE id = ?");

echo "<h3>Hasil Pembuatan File PDF Otomatis:</h3><ul>";
foreach ($books as $b) {
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $b['title']), '-'));
    $fileName = "book-{$b['id']}-{$slug}.pdf";
    $pdfBinary = buildBookPdf($b['title'], $b['author'] ?? 'Penulis', $b['synopsis'] ?? '');
    file_put_contents($pdfDir . '/' . $fileName, $pdfBinary);
    $upd->execute([$fileName, $b['id']]);
    echo "<li><strong>" . htmlspecialchars($b['title']) . "</strong> &rarr; <code>uploads/pdfs/{$fileName}</code> (Berhasil)</li>";
}
echo "</ul><p><a href='" . BASE_URL . "/index.php'>Kembali ke Beranda &amp; Uji Tombol Baca</a></p>";