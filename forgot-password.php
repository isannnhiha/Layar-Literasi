<?php
/**
 * Lupa Password - Kirim Kode OTP WhatsApp
 * Layar Literasi Digital Library
 */
$pageTitle = "Lupa Password";
require_once __DIR__ . '/config/app.php';

if (isLoggedIn()) {
    header('Location: ' . BASE_URL . '/index.php');
    exit;
}

$db = getDB();

// Pastikan kolom pendukung OTP tersedia di tabel users
$existingCols = $db->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('phone', $existingCols, true)) {
    $db->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(20) NULL AFTER email");
}
if (!in_array('reset_otp', $existingCols, true)) {
    $db->exec("ALTER TABLE users ADD COLUMN reset_otp VARCHAR(10) NULL");
}
if (!in_array('reset_otp_expires', $existingCols, true)) {
    $db->exec("ALTER TABLE users ADD COLUMN reset_otp_expires DATETIME NULL");
}

/**
 * Normalisasi nomor HP ke format 628xxx
 */
function normalizeWaNumber(string $raw): string
{
    $digits = preg_replace('/\D+/', '', $raw);
    if ($digits === '') {
        return '';
    }
    if (str_starts_with($digits, '0')) {
        return '62' . substr($digits, 1);
    }
    if (str_starts_with($digits, '8')) {
        return '62' . $digits;
    }
    return $digits;
}

/**
 * Kirim pesan OTP via Fonnte WhatsApp API
 */
function sendWhatsAppOtp(string $targetWa, string $userName, string $otpCode): array
{
    if (!defined('FONNTE_TOKEN') || trim(FONNTE_TOKEN) === '') {
        return ['sent' => false, 'mode' => 'simulation'];
    }

    $message = "*LAYAR LITERASI - KODE OTP*\n\n"
             . "Halo *{$userName}*,\n"
             . "Kode verifikasi reset password akun Anda adalah:\n\n"
             . "*{$otpCode}*\n\n"
             . "Kode ini berlaku selama *10 menit*. Jangan berikan kode ini kepada siapa pun.";

    $curl = curl_init();
    curl_setopt_array($curl, [
        CURLOPT_URL            => 'https://api.fonnte.com/send',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 15,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_CUSTOMREQUEST  => 'POST',
        CURLOPT_POSTFIELDS     => [
            'target'      => $targetWa,
            'message'     => $message,
            'countryCode' => '62',
        ],
        CURLOPT_HTTPHEADER     => [
            'Authorization: ' . FONNTE_TOKEN,
        ],
    ]);

    $response = curl_exec($curl);
    $httpCode = curl_getinfo($curl, CURLINFO_HTTP_CODE);
    $curlErr  = curl_error($curl);
    curl_close($curl);

    if ($curlErr || $httpCode >= 400) {
        return ['sent' => false, 'mode' => 'error', 'detail' => $curlErr ?: $response];
    }

    $decoded = json_decode((string) $response, true);
    $isOk = !empty($decoded['status']);
    $reason = $decoded['reason'] ?? ($decoded['detail'] ?? 'Perangkat WhatsApp di Fonnte belum terhubung.');

    return [
        'sent'   => $isOk,
        'mode'   => $isOk ? 'whatsapp' : 'error',
        'detail' => $reason,
    ];
}

$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (function_exists('verifyCsrfOrDie')) {
        verifyCsrfOrDie();
    } elseif (function_exists('verifyCsrf') && !verifyCsrf()) {
        $error = 'Sesi keamanan tidak valid. Silakan muat ulang halaman.';
    }

    if ($error === '') {
        $identifier = trim($_POST['identifier'] ?? '');
        $waInput    = trim($_POST['wa_override'] ?? '');

        if ($identifier === '') {
            $error = 'Masukkan email atau nomor WhatsApp yang terdaftar.';
        } else {
            $normalizedInputWa = normalizeWaNumber($identifier);
            $altLocalWa = str_starts_with($normalizedInputWa, '62')
                ? '0' . substr($normalizedInputWa, 2)
                : $normalizedInputWa;

            $stmt = $db->prepare("
                SELECT id, name, email, phone 
                FROM users 
                WHERE email = ? OR phone = ? OR phone = ? 
                LIMIT 1
            ");
            $stmt->execute([$identifier, $normalizedInputWa, $altLocalWa]);
            $user = $stmt->fetch();

            if (!$user) {
                $error = 'Akun dengan email atau nomor WhatsApp tersebut tidak ditemukan.';
            } else {
                // Gunakan nomor baru dari input jika diisi, atau ambil dari database
                $targetWa = normalizeWaNumber((string) ($user['phone'] ?? ''));
                if ($waInput !== '') {
                    $overrideWa = normalizeWaNumber($waInput);
                    if (strlen($overrideWa) >= 10) {
                        $targetWa = $overrideWa;
                        $updPhone = $db->prepare("UPDATE users SET phone = ? WHERE id = ?");
                        $updPhone->execute([$targetWa, $user['id']]);
                    }
                }

                if (strlen($targetWa) < 10) {
                    $error = 'Akun ini belum memiliki nomor WhatsApp. Silakan isi kolom Nomor WhatsApp Tujuan OTP di bawah.';
                } else {
                    $otpCode   = (string) random_int(100000, 999999);
                    $expiresAt = date('Y-m-d H:i:s', strtotime('+10 minutes'));

                    $updOtp = $db->prepare("
                        UPDATE users 
                        SET reset_otp = ?, reset_otp_expires = ? 
                        WHERE id = ?
                    ");
                    $updOtp->execute([$otpCode, $expiresAt, $user['id']]);

                    $sendResult = sendWhatsAppOtp($targetWa, $user['name'], $otpCode);

                    $_SESSION['reset_user_id'] = (int) $user['id'];
                    $_SESSION['reset_wa_target'] = $targetWa;

                    if ($sendResult['mode'] === 'whatsapp') {
                        $_SESSION['otp_flash_notice'] = [
                            'type' => 'success',
                            'text' => 'Kode OTP 6 digit telah dikirim ke WhatsApp +' . substr($targetWa, 0, 4) . '****' . substr($targetWa, -3) . '.',
                        ];
                    } elseif ($sendResult['mode'] === 'error') {
                        $_SESSION['otp_flash_notice'] = [
                            'type' => 'warning',
                            'text' => 'Gagal kirim ke WA (' . $sendResult['detail'] . '). Kode OTP sementara: ' . $otpCode,
                        ];
                    } else {
                        $_SESSION['otp_flash_notice'] = [
                            'type' => 'warning',
                            'text' => 'Mode Simulasi Lokal Aktif (Token WA belum diisi). Kode OTP Anda: ' . $otpCode,
                        ];
                    }

                    header('Location: ' . BASE_URL . '/verify-otp.php');
                    exit;
                }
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
                            <i class="bi bi-whatsapp fs-3 text-success"></i>
                        </div>
                        <h3 class="fw-bold text-dark mb-1">Lupa Password?</h3>
                        <p class="text-muted small mb-0">
                            Masukkan email atau nomor WhatsApp akun Anda untuk menerima kode verifikasi OTP.
                        </p>
                    </div>

                    <?php if ($error !== ''): ?>
                        <div class="alert alert-danger rounded-3 small d-flex align-items-center gap-2">
                            <i class="bi bi-exclamation-triangle-fill"></i>
                            <span><?= e($error) ?></span>
                        </div>
                    <?php endif; ?>

                    <form method="POST" action="">
                        <?= function_exists('getCsrfField') ? getCsrfField() : (function_exists('csrfField') ? csrfField() : '') ?>

                        <div class="mb-3">
                            <label for="identifier" class="form-label fw-semibold small text-dark">
                                Email atau Nomor WhatsApp Terdaftar
                            </label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0">
                                    <i class="bi bi-person-badge text-muted"></i>
                                </span>
                                <input type="text" class="form-control border-start-0 py-2" id="identifier" name="identifier"
                                       placeholder="contoh: nama@email.com atau 08123456789"
                                       value="<?= e($_POST['identifier'] ?? '') ?>" required>
                            </div>
                        </div>

                        <div class="mb-4">
                            <label for="wa_override" class="form-label fw-semibold small text-dark">
                                Nomor WhatsApp Tujuan OTP <span class="text-muted fw-normal">(isi jika login pakai email)</span>
                            </label>
                            <div class="input-group">
                                <span class="input-group-text bg-light border-end-0">
                                    <i class="bi bi-whatsapp text-success"></i>
                                </span>
                                <input type="tel" class="form-control border-start-0 py-2" id="wa_override" name="wa_override"
                                       placeholder="08xxxxxxxxxx"
                                       value="<?= e($_POST['wa_override'] ?? '') ?>">
                            </div>
                            <div class="form-text small">Pastikan nomor aktif di WhatsApp untuk menerima kode 6 digit.</div>
                        </div>

                        <button type="submit" class="btn btn-orange w-100 py-2.5 rounded-pill fw-semibold shadow-sm mb-3">
                            <i class="bi bi-send-fill me-1"></i> Kirim Kode OTP ke WhatsApp
                        </button>

                        <div class="text-center">
                            <a href="<?= BASE_URL ?>/login.php" class="text-decoration-none small fw-semibold text-secondary">
                                <i class="bi bi-arrow-left me-1"></i> Kembali ke Halaman Masuk
                            </a>
                        </div>
                    </form>
                </div>
            </div>
        </div>
    </div>
</section>

<?php require_once __DIR__ . '/includes/footer.php'; ?>