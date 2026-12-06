<?php
/**
 * Verifikasi Email (Kode OTP 6 Digit saat Pendaftaran)
 * Layar Literasi Digital Library
 */
$pageTitle = "Verifikasi Email";
require_once __DIR__ . '/config/app.php';
require_once __DIR__ . '/includes/mailer.php';

if (isLoggedIn()) {
    redirect('index.php');
}

if (empty($_SESSION['pending_verify_user_id'])) {
    redirect('register.php');
}

$db = getDB();
ensureEmailVerificationColumns($db);

$userId      = (int) $_SESSION['pending_verify_user_id'];
$targetEmail = (string) ($_SESSION['pending_verify_email'] ?? '');
$notice      = $_SESSION['email_otp_notice'] ?? null;
$error       = '';

$stmtUser = $db->prepare("SELECT id, name, email, role, status, email_verified_at, email_verify_otp, email_verify_expires FROM users WHERE id = ? LIMIT 1");
$stmtUser->execute([$userId]);
$pendingUser = $stmtUser->fetch();

if (!$pendingUser) {
    unset($_SESSION['pending_verify_user_id'], $_SESSION['pending_verify_email'], $_SESSION['email_otp_notice']);
    redirect('register.php');
}

$targetEmail = $pendingUser['email'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    $action = $_POST['action'] ?? 'verify';

    if ($action === 'resend') {
        $newOtp    = (string) random_int(100000, 999999);
        $expiresAt = date('Y-m-d H:i:s', strtotime('+15 minutes'));

        $db->prepare("UPDATE users SET email_verify_otp = ?, email_verify_expires = ? WHERE id = ?")
           ->execute([$newOtp, $expiresAt, $userId]);

        $sendResult = sendEmailOtp($targetEmail, $pendingUser['name'], $newOtp);

        if (!empty($sendResult['sent'])) {
            $_SESSION['email_otp_notice'] = [
                'type' => 'success',
                'text' => 'Kode OTP baru telah dikirim ke ' . $targetEmail . '.',
            ];
        } elseif ($sendResult['mode'] === 'error') {
            $_SESSION['email_otp_notice'] = [
                'type' => 'warning',
                'text' => 'Gagal kirim email (' . $sendResult['detail'] . '). Kode OTP baru Anda: ' . $newOtp,
            ];
        } else {
            $_SESSION['email_otp_notice'] = [
                'type' => 'warning',
                'text' => 'Mode Simulasi Lokal Aktif. Kode OTP baru Anda: ' . $newOtp,
            ];
        }

        redirect('verify-email.php');
    } else {
        $inputOtp = preg_replace('/\D+/', '', trim($_POST['otp_code'] ?? ''));

        if (strlen($inputOtp) !== 6) {
            $error = 'Masukkan 6 digit kode OTP dengan benar.';
        } elseif (empty($pendingUser['email_verify_otp'])) {
            $error = 'Kode OTP tidak ditemukan. Silakan klik Kirim Ulang OTP.';
        } elseif (!empty($pendingUser['email_verify_expires']) && strtotime($pendingUser['email_verify_expires']) < time()) {
            $error = 'Kode OTP sudah kedaluwarsa (lebih dari 15 menit). Silakan minta kode baru.';
        } elseif (!hash_equals((string)$pendingUser['email_verify_otp'], $inputOtp)) {
            $error = 'Kode OTP salah. Silakan periksa kembali email Anda.';
        } else {
            // Verifikasi berhasil -> aktifkan akun & daftarkan sesi perangkat tunggal -> halaman selamat 3 detik
            $db->prepare("
                UPDATE users
                SET status = 'active',
                    email_verified_at = NOW(),
                    email_verify_otp = NULL,
                    email_verify_expires = NULL
                WHERE id = ?
            ")->execute([$userId]);

            unset($_SESSION['pending_verify_user_id'], $_SESSION['pending_verify_email'], $_SESSION['email_otp_notice']);

            establishSingleDeviceSession($db, $userId, $pendingUser);
            $_SESSION['just_registered'] = true;

            redirect('member/dashboard.php');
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
                            <i class="bi bi-envelope-check-fill fs-3 text-warning"></i>
                        </div>
                        <h3 class="fw-bold text-dark mb-1">Verifikasi Email Anda</h3>
                        <p class="text-muted small mb-0">
                            Masukkan 6 digit kode verifikasi yang dikirimkan ke
                            <strong class="text-dark d-block mt-1"><?= e($targetEmail) ?></strong>
                        </p>
                    </div>

                    <?php if ($notice): ?>
                        <div class="alert alert-<?= e($notice['type']) ?> rounded-3 small fw-semibold">
                            <i class="bi bi-info-circle-fill me-1"></i> <?= e($notice['text']) ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger rounded-3 small d-flex align-items-center gap-2">
                            <i class="bi bi-exclamation-triangle-fill"></i>
                            <span><?= e($error) ?></span>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="">
                        <?= getCsrfField() ?>
                        <input type="hidden" name="action" value="verify">

                        <div class="mb-4">
                            <label for="otp_code" class="form-label fw-semibold small text-dark d-block text-center">
                                Kode Verifikasi Email (6 Digit)
                            </label>
                            <input type="text" class="form-control form-control-lg text-center fw-bold"
                                   id="otp_code" name="otp_code" maxlength="6" inputmode="numeric" pattern="[0-9]{6}"
                                   placeholder="••••••" autocomplete="one-time-code" required autofocus
                                   style="letter-spacing: 0.65rem; font-size: 1.6rem;">
                        </div>

                        <button type="submit" class="btn btn-orange w-100 py-2.5 rounded-pill fw-semibold shadow-sm mb-3">
                            Verifikasi & Aktifkan Akun <i class="bi bi-check-circle ms-1"></i>
                        </button>
                    </form>

                    <div class="d-flex justify-content-between align-items-center small pt-2 border-top">
                        <a href="<?= BASE_URL ?>/register.php" class="text-decoration-none text-secondary">
                            <i class="bi bi-arrow-left me-1"></i> Daftar Ulang
                        </a>
                        <form method="POST" action="" class="d-inline">
                            <?= getCsrfField() ?>
                            <input type="hidden" name="action" value="resend">
                            <button type="submit" class="btn btn-link p-0 small fw-semibold text-primary text-decoration-none">
                                Kirim Ulang OTP
                            </button>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>
