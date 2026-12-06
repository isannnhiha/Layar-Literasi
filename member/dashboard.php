<?php
/**
 * Halaman Selamat Setelah Membuat Akun (Tampil 3 Detik -> Redirect ke index.php)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';

requireMember();

// Hanya tampil untuk user yang baru selesai membuat akun
if (empty($_SESSION['just_registered'])) {
    redirect('index.php');
}
unset($_SESSION['just_registered']);

$user = currentUser();
$homeUrl = BASE_URL . '/index.php';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta http-equiv="refresh" content="3;url=<?= e($homeUrl) ?>">
    <title>Selamat Datang - <?= APP_NAME ?></title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@500;600;700;800&display=swap" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">

    <style>
        body {
            font-family: 'Plus Jakarta Sans', system-ui, -apple-system, sans-serif;
            min-height: 100vh;
            margin: 0;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 1.25rem;
            background: radial-gradient(circle at top right, #1e3a5f 0%, #101c34 55%, #091121 100%);
            color: #1e293b;
        }
        .welcome-card {
            max-width: 520px;
            width: 100%;
            background: #ffffff;
            border-radius: 24px;
            padding: 2.5rem 2rem;
            text-align: center;
            box-shadow: 0 25px 60px rgba(2, 6, 23, 0.45);
            animation: popIn 0.45s cubic-bezier(0.16, 1, 0.3, 1);
        }
        @keyframes popIn {
            from { opacity: 0; transform: translateY(16px) scale(0.97); }
            to   { opacity: 1; transform: translateY(0) scale(1); }
        }
        .success-circle {
            width: 78px;
            height: 78px;
            border-radius: 999px;
            background: linear-gradient(135deg, #10b981 0%, #059669 100%);
            color: #ffffff;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            font-size: 2.25rem;
            margin-bottom: 1.25rem;
            box-shadow: 0 12px 24px rgba(5, 150, 105, 0.3);
        }
        .countdown-bar-track {
            height: 6px;
            background: #e2e8f0;
            border-radius: 999px;
            overflow: hidden;
            margin: 1.25rem 0 0.75rem;
        }
        .countdown-bar-fill {
            height: 100%;
            width: 100%;
            background: linear-gradient(90deg, #f97316, #ea580c);
            animation: shrink3s 3s linear forwards;
        }
        @keyframes shrink3s {
            from { width: 100%; }
            to   { width: 0%; }
        }
    </style>
</head>
<body>
    <div class="welcome-card">
        <div class="success-circle">
            <i class="bi bi-check-lg"></i>
        </div>

        <div class="mb-2">
            <span class="badge rounded-pill px-3 py-1.5 fw-bold" style="background:#dcebe2; color:#1e4d36;">
                <i class="bi bi-stars me-1"></i> Pendaftaran Berhasil
            </span>
        </div>

        <h2 class="fw-extrabold text-dark mb-2" style="font-weight: 800;">
            Selamat, <?= e($user['name'] ?? 'Anggota') ?>!
        </h2>
        <p class="text-muted mb-3" style="font-size: 0.95rem; line-height: 1.6;">
            Akun <strong>Layar Literasi</strong> Anda berhasil dibuat dan langsung aktif dengan paket
            <span class="badge rounded-pill text-white px-2.5 py-1" style="background:#059669;">REGULER</span>.
        </p>

        <div class="countdown-bar-track">
            <div class="countdown-bar-fill"></div>
        </div>

        <p class="small text-muted mb-3">
            Mengalihkan ke halaman utama dalam <strong id="secLeft" class="text-dark">3</strong> detik...
        </p>

        <a href="<?= e($homeUrl) ?>" class="btn rounded-pill px-4 py-2 fw-semibold text-white" style="background:#f97316;">
            Lanjut ke Beranda <i class="bi bi-arrow-right ms-1"></i>
        </a>
    </div>

    <script>
        (function () {
            const targetUrl = <?= json_encode($homeUrl) ?>;
            const secEl = document.getElementById('secLeft');
            let remaining = 3;

            const timer = setInterval(() => {
                remaining -= 1;
                if (secEl && remaining >= 0) {
                    secEl.textContent = remaining;
                }
                if (remaining <= 0) {
                    clearInterval(timer);
                    window.location.replace(targetUrl);
                }
            }, 1000);

            setTimeout(() => {
                window.location.replace(targetUrl);
            }, 3000);
        })();
    </script>
</body>
</html>
