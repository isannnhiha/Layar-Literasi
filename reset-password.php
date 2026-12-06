<?php
/**
 * Buat Password Baru
 * Layar Literasi Digital Library
 */
$pageTitle = "Reset Password Baru";
require_once __DIR__ . '/config/app.php';

if (empty($_SESSION['reset_verified_user_id'])) {
    header('Location: ' . BASE_URL . '/forgot-password.php');
    exit;
}

$db = getDB();
$userId = (int) $_SESSION['reset_verified_user_id'];
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('verifyCsrf') && !verifyCsrf()) {
        $error = 'Sesi keamanan tidak valid. Silakan ulangi.';
    } else {
        $newPassword     = $_POST['new_password'] ?? '';
        $confirmPassword = $_POST['confirm_password'] ?? '';

        if (strlen($newPassword) < 6) {
            $error = 'Password baru minimal terdiri dari 6 karakter.';
        } elseif ($newPassword !== $confirmPassword) {
            $error = 'Konfirmasi password tidak cocok dengan password baru.';
        } else {
            $hashedPassword = password_hash($newPassword, PASSWORD_DEFAULT);

            $stmt = $db->prepare("
                UPDATE users 
                SET password = ?, reset_otp = NULL, reset_otp_expires = NULL 
                WHERE id = ?
            ");
            $stmt->execute([$hashedPassword, $userId]);

            unset($_SESSION['reset_user_id'], $_SESSION['reset_verified_user_id']);
            $_SESSION['flash_success'] = 'Password berhasil diperbarui! Silakan masuk dengan password baru Anda.';

            header('Location: ' . BASE_URL . '/login.php');
            exit;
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
                            <i class="bi bi-key-fill fs-3 text-orange"></i>
                        </div>
                        <h3 class="fw-bold text-dark mb-1">Buat Password Baru</h3>
                        <p class="text-muted small mb-0">
                            Verifikasi berhasil. Silakan masukkan password baru untuk akun Layar Literasi Anda.
                        </p>
                    </div>

                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger rounded-3 small d-flex align-items-center gap-2">
                            <i class="bi bi-exclamation-triangle-fill"></i>
                            <span><?= e($error) ?></span>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="">
                        <?= function_exists('csrfField') ? csrfField() : '' ?>

                        <div class="mb-3">
                            <label for="new_password" class="form-label fw-semibold small text-dark">Password Baru</label>
                            <div class="input-group">
                                <input type="password" class="form-control py-2" id="new_password" name="new_password"
                                       minlength="6" placeholder="Minimal 6 karakter" required>
                                <button class="btn btn-outline-secondary" type="button" onclick="togglePass('new_password', this)">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="confirm_password" class="form-label fw-semibold small text-dark">Konfirmasi Password Baru</label>
                            <div class="input-group">
                                <input type="password" class="form-control py-2" id="confirm_password" name="confirm_password"
                                       minlength="6" placeholder="Ulangi password baru" required>
                                <button class="btn btn-outline-secondary" type="button" onclick="togglePass('confirm_password', this)">
                                    <i class="bi bi-eye"></i>
                                </button>
                            </div>
                        </div>

                        <button type="submit" class="btn btn-orange w-100 py-2.5 rounded-pill fw-semibold shadow-sm">
                            Simpan Password Baru <i class="bi bi-check2-all ms-1"></i>
                        </button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>

<script>
function togglePass(inputId, btn) {
    const input = document.getElementById(inputId);
    const icon = btn.querySelector('i');
    if (input.type === 'password') {
        input.type = 'text';
        icon.className = 'bi bi-eye-slash';
    } else {
        input.type = 'password';
        icon.className = 'bi bi-eye';
    }
}
</script>

<?php require_once __DIR__ . '/includes/footer.php'; ?>