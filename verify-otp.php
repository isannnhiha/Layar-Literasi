<?php
/**
 * Verifikasi Kode OTP WhatsApp
 * Layar Literasi Digital Library
 */
$pageTitle = "Verifikasi Kode OTP";
require_once __DIR__ . '/config/app.php';

if (empty($_SESSION['reset_user_id'])) {
    header('Location: ' . BASE_URL . '/forgot-password.php');
    exit;
}

$db = getDB();
$userId = (int) $_SESSION['reset_user_id'];
$flashNotice = $_SESSION['otp_flash_notice'] ?? null;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('verifyCsrf') && !verifyCsrf()) {
        $error = 'Sesi keamanan tidak valid. Silakan coba lagi.';
    } else {
        $inputOtp = preg_replace('/\D+/', '', trim($_POST['otp_code'] ?? ''));

        if (strlen($inputOtp) !== 6) {
            $error = 'Masukkan 6 digit kode OTP dengan benar.';
        } else {
            $stmt = $db->prepare("
                SELECT id, reset_otp, reset_otp_expires 
                FROM users 
                WHERE id = ? 
                LIMIT 1
            ");
            $stmt->execute([$userId]);
            $user = $stmt->fetch();

            if (!$user || empty($user['reset_otp'])) {
                $error = 'Kode OTP tidak ditemukan. Silakan kirim ulang kode.';
            } elseif (strtotime($user['reset_otp_expires']) < time()) {
                $error = 'Kode OTP sudah kedaluwarsa (lebih dari 10 menit). Silakan minta kode baru.';
            } elseif (!hash_equals((string) $user['reset_otp'], $inputOtp)) {
                $error = 'Kode OTP salah. Periksa kembali pesan WhatsApp Anda.';
            } else {
                // OTP valid -> izinkan ganti password
                $_SESSION['reset_verified_user_id'] = $userId;
                unset($_SESSION['otp_flash_notice']);
                header('Location: ' . BASE_URL . '/reset-password.php');
                exit;
            }
        }
    }
}

require_once __DIR__ . '/includes/header.php';
?>

<section class="py-5" style="min-height: 80vh; background: #f8fafc;">
    <div class="container py-4">
        <div class="row justify-content-center">
            <div class="col-md-6 col-lg-5">
                <div class="card border-0 shadow-lg rounded-4 p-4 p-md-5">
                    <div class="text-center mb-4">
                        <div class="mx-auto mb-3 d-flex align-items-center justify-content-center rounded-4 text-white" style="width: 60px; height: 60px; background: #0b1f3a;">
                            <i class="bi bi-shield-lock-fill fs-3 text-warning"></i>
                        </div>
                        <h3 class="fw-bold text-dark mb-1">Verifikasi Kode OTP</h3>
                        <p class="text-muted small mb-0">
                            Masukkan 6 digit kode verifikasi yang telah dikirimkan ke WhatsApp Anda.
                        </p>
                    </div>

                    <?php if ($flashNotice): ?>
                        <div class="alert alert-<?= e($flashNotice['type']) ?> rounded-3 small fw-semibold">
                            <i class="bi bi-info-circle-fill me-1"></i> <?= e($flashNotice['text']) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger rounded-3 small d-flex align-items-center gap-2">
                            <i class="bi bi-exclamation-triangle-fill"></i>
                            <span><?= e($error) ?></span>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="">
                        <?= function_exists('csrfField') ? csrfField() : '' ?>

                        <div class="mb-4">
                            <label for="otp_code" class="form-label fw-semibold small text-dark d-block text-center">
                                Kode OTP (6 Digit)
                            </label>
                            <input type="text" class="form-control form-control-lg text-center fw-bold"
                                   id="otp_code" name="otp_code" maxlength="6" inputmode="numeric" pattern="[0-9]{6}"
                                   placeholder="••••••" autocomplete="one-time-code" required
                                   style="letter-spacing: 0.65rem; font-size: 1.6rem;">
                        </div>

                        <button type="submit" class="btn btn-orange w-100 py-2.5 rounded-pill fw-semibold shadow-sm mb-3">
                            Verifikasi Kode <i class="bi bi-check-circle ms-1"></i>
                        </button>

                        <div class="d-flex justify-content-between align-items-center small">
                            <a href="<?= BASE_URL ?>/forgot-password.php" class="text-decoration-none text-secondary">
                                <i class="bi bi-arrow-left me-1"></i> Ubah Nomor
                            </a>
                            <a href="<?= BASE_URL ?>/forgot-password.php" class="text-decoration-none fw-semibold text-primary">
                                Kirim Ulang OTP
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>