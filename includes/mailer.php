<?php
/**
 * Email Verification Mailer Helper
 * Mendukung Brevo Transactional Email API v3, SMTP Relay, dan Mode Simulasi Lokal.
 */

if (!function_exists('ensureEmailVerificationColumns')) {
    function ensureEmailVerificationColumns(PDO $db): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $cols = $db->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
        if (!in_array('email_verified_at', $cols, true)) {
            $db->exec("ALTER TABLE users ADD COLUMN email_verified_at DATETIME NULL");
        }
        if (!in_array('email_verify_otp', $cols, true)) {
            $db->exec("ALTER TABLE users ADD COLUMN email_verify_otp VARCHAR(10) NULL");
        }
        if (!in_array('email_verify_expires', $cols, true)) {
            $db->exec("ALTER TABLE users ADD COLUMN email_verify_expires DATETIME NULL");
        }
        try {
            $colInfo = $db->query("SHOW COLUMNS FROM users LIKE 'status'")->fetch();
            if ($colInfo && str_contains(strtolower((string)$colInfo['Type']), 'enum') && !str_contains(strtolower((string)$colInfo['Type']), 'inactive')) {
                $db->exec("ALTER TABLE users MODIFY COLUMN status ENUM('active', 'inactive', 'suspended') NOT NULL DEFAULT 'active'");
            }
        } catch (Throwable $e) {
            // Abaikan jika gagal
        }
    }
}

if (!function_exists('buildEmailOtpHtml')) {
    function buildEmailOtpHtml(string $toName, string $otpCode): string
    {
        $safeName = htmlspecialchars($toName, ENT_QUOTES, 'UTF-8');
        $safeOtp  = htmlspecialchars($otpCode, ENT_QUOTES, 'UTF-8');

        return "
            <div style=\"font-family:Arial,Helvetica,sans-serif;max-width:520px;margin:0 auto;padding:28px;border:1px solid #e2e8f0;border-radius:14px;background:#ffffff;\">
                <div style=\"margin-bottom:16px;\">
                    <span style=\"display:inline-block;background:#101c34;color:#ffffff;font-weight:700;font-size:13px;padding:6px 12px;border-radius:99px;\">LAYAR LITERASI</span>
                </div>
                <h2 style=\"color:#101c34;margin:0 0 12px;\">Verifikasi Alamat Email</h2>
                <p style=\"color:#334155;font-size:14px;line-height:1.6;\">Halo <strong>{$safeName}</strong>,</p>
                <p style=\"color:#334155;font-size:14px;line-height:1.6;\">Terima kasih telah mendaftar di Perpustakaan Digital <strong>Layar Literasi</strong>. Masukkan kode OTP 6 digit berikut untuk mengaktifkan akun Anda:</p>
                <div style=\"background:#f6f9fc;border:1.5px dashed #2f5da8;border-radius:12px;padding:18px;text-align:center;margin:20px 0;\">
                    <span style=\"font-size:32px;font-weight:800;letter-spacing:8px;color:#2f5da8;\">{$safeOtp}</span>
                </div>
                <p style=\"color:#64748b;font-size:12.5px;line-height:1.5;margin-bottom:0;\">Kode berlaku selama <strong>15 menit</strong>. Jangan bagikan kode ini kepada siapa pun.</p>
            </div>
        ";
    }
}

if (!function_exists('sendEmailViaBrevo')) {
    function sendEmailViaBrevo(string $toEmail, string $toName, string $subject, string $htmlBody): array
    {
        $apiKey      = defined('BREVO_API_KEY') ? trim((string)BREVO_API_KEY) : '';
        $senderEmail = defined('BREVO_SENDER_EMAIL') ? trim((string)BREVO_SENDER_EMAIL) : '';
        $senderName  = defined('BREVO_SENDER_NAME') && trim((string)BREVO_SENDER_NAME) !== ''
            ? trim((string)BREVO_SENDER_NAME)
            : 'Layar Literasi';

        if ($apiKey === '') {
            return ['sent' => false, 'mode' => 'unconfigured'];
        }
        if ($senderEmail === '' || !filter_var($senderEmail, FILTER_VALIDATE_EMAIL)) {
            return ['sent' => false, 'mode' => 'error', 'detail' => 'BREVO_SENDER_EMAIL belum diisi dengan email pengirim yang valid di config/app.php.'];
        }

        $payload = json_encode([
            'sender' => [
                'name'  => $senderName,
                'email' => $senderEmail,
            ],
            'to' => [
                [
                    'email' => $toEmail,
                    'name'  => $toName,
                ],
            ],
            'subject'     => $subject,
            'htmlContent' => $htmlBody,
        ], JSON_UNESCAPED_UNICODE);

        $url      = 'https://api.brevo.com/v3/smtp/email';
        $response = false;
        $httpCode = 0;
        $errMsg   = '';

        if (function_exists('curl_init')) {
            $ch = curl_init();
            curl_setopt_array($ch, [
                CURLOPT_URL            => $url,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 20,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $payload,
                CURLOPT_HTTPHEADER     => [
                    'accept: application/json',
                    'api-key: ' . $apiKey,
                    'content-type: application/json',
                ],
            ]);
            $response = curl_exec($ch);
            $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $errMsg   = curl_error($ch);
            curl_close($ch);
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "accept: application/json\r\napi-key: {$apiKey}\r\ncontent-type: application/json\r\n",
                    'content'       => $payload,
                    'timeout'       => 20,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer'      => false,
                    'verify_peer_name' => false,
                ],
            ]);
            $response = @file_get_contents($url, false, $ctx);
            if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
                $httpCode = (int)$m[1];
            }
            if ($response === false) {
                $errMsg = 'Gagal menghubungi API Brevo.';
            }
        }

        if ($errMsg !== '' || $response === false) {
            return ['sent' => false, 'mode' => 'error', 'detail' => $errMsg ?: 'Koneksi ke Brevo API gagal.'];
        }

        $decoded = json_decode((string)$response, true);
        if ($httpCode >= 200 && $httpCode < 300) {
            return ['sent' => true, 'mode' => 'brevo', 'message_id' => $decoded['messageId'] ?? null];
        }

        $apiDetail = $decoded['message'] ?? ($decoded['code'] ?? ('HTTP ' . $httpCode));
        return ['sent' => false, 'mode' => 'error', 'detail' => 'Brevo API (' . $httpCode . '): ' . $apiDetail];
    }
}

if (!function_exists('smtpReadResponse')) {
    function smtpReadResponse($socket): array
    {
        $response = '';
        $code = 0;
        while ($line = fgets($socket, 515)) {
            $response .= $line;
            if (preg_match('/^(\d{3})([\s-])/', $line, $m)) {
                $code = (int)$m[1];
                if ($m[2] === ' ') {
                    break;
                }
            } else {
                break;
            }
        }
        return ['code' => $code, 'text' => trim($response)];
    }
}

if (!function_exists('smtpSendCommand')) {
    function smtpSendCommand($socket, string $cmd, array $expectedCodes): array
    {
        if ($cmd !== '') {
            fwrite($socket, $cmd . "\r\n");
        }
        $res = smtpReadResponse($socket);
        if (!in_array($res['code'], $expectedCodes, true)) {
            return ['ok' => false, 'error' => "SMTP error ({$res['code']}): {$res['text']}"];
        }
        return ['ok' => true, 'res' => $res];
    }
}

if (!function_exists('sendEmailViaSmtp')) {
    function sendEmailViaSmtp(string $toEmail, string $toName, string $subject, string $htmlBody): array
    {
        $host = defined('SMTP_HOST') ? trim((string)SMTP_HOST) : '';
        $user = defined('SMTP_USER') ? trim((string)SMTP_USER) : '';
        $pass = defined('SMTP_PASS') ? trim((string)SMTP_PASS) : '';
        $port = defined('SMTP_PORT') ? (int)SMTP_PORT : 587;
        $enc  = defined('SMTP_ENCRYPTION') ? strtolower(trim((string)SMTP_ENCRYPTION)) : 'tls';
        $fromEmail = (defined('SMTP_FROM_EMAIL') && trim((string)SMTP_FROM_EMAIL) !== '')
            ? trim((string)SMTP_FROM_EMAIL)
            : ((defined('BREVO_SENDER_EMAIL') && trim((string)BREVO_SENDER_EMAIL) !== '') ? trim((string)BREVO_SENDER_EMAIL) : $user);
        $fromName  = defined('SMTP_FROM_NAME') ? trim((string)SMTP_FROM_NAME) : 'Layar Literasi';

        if ($host === '' || $user === '' || $pass === '') {
            return ['sent' => false, 'mode' => 'unconfigured'];
        }

        $remote = ($enc === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . $port;
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($remote, $errno, $errstr, 15);
        if (!$socket) {
            return ['sent' => false, 'mode' => 'error', 'detail' => "Koneksi SMTP gagal: {$errstr} ({$errno})"];
        }

        stream_set_timeout($socket, 15);

        try {
            $greet = smtpSendCommand($socket, '', [220]);
            if (!$greet['ok']) {
                fclose($socket);
                return ['sent' => false, 'mode' => 'error', 'detail' => $greet['error']];
            }

            $ehlo = smtpSendCommand($socket, 'EHLO localhost', [250]);
            if (!$ehlo['ok']) {
                fclose($socket);
                return ['sent' => false, 'mode' => 'error', 'detail' => $ehlo['error']];
            }

            if ($enc === 'tls') {
                $tls = smtpSendCommand($socket, 'STARTTLS', [220]);
                if (!$tls['ok']) {
                    fclose($socket);
                    return ['sent' => false, 'mode' => 'error', 'detail' => $tls['error']];
                }
                if (!@stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                    fclose($socket);
                    return ['sent' => false, 'mode' => 'error', 'detail' => 'Gagal mengaktifkan enkripsi TLS SMTP.'];
                }
                $ehlo2 = smtpSendCommand($socket, 'EHLO localhost', [250]);
                if (!$ehlo2['ok']) {
                    fclose($socket);
                    return ['sent' => false, 'mode' => 'error', 'detail' => $ehlo2['error']];
                }
            }

            foreach ([
                ['AUTH LOGIN', [334]],
                [base64_encode($user), [334]],
                [base64_encode($pass), [235]],
                ['MAIL FROM:<' . $fromEmail . '>', [250]],
                ['RCPT TO:<' . $toEmail . '>', [250, 251]],
                ['DATA', [354]],
            ] as [$cmd, $codes]) {
                $step = smtpSendCommand($socket, $cmd, $codes);
                if (!$step['ok']) {
                    fclose($socket);
                    return ['sent' => false, 'mode' => 'error', 'detail' => $step['error']];
                }
            }

            $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
            $headers = [
                'Date: ' . date('r'),
                'From: ' . $fromName . ' <' . $fromEmail . '>',
                'To: ' . $toName . ' <' . $toEmail . '>',
                'Subject: ' . $encodedSubject,
                'MIME-Version: 1.0',
                'Content-Type: text/html; charset=UTF-8',
                'Content-Transfer-Encoding: base64',
            ];

            $payload = implode("\r\n", $headers) . "\r\n\r\n" . chunk_split(base64_encode($htmlBody)) . "\r\n.";
            $sendData = smtpSendCommand($socket, $payload, [250]);
            smtpSendCommand($socket, 'QUIT', [221]);
            fclose($socket);

            if (!$sendData['ok']) {
                return ['sent' => false, 'mode' => 'error', 'detail' => $sendData['error']];
            }
            return ['sent' => true, 'mode' => 'smtp'];
        } catch (Throwable $e) {
            if (is_resource($socket)) {
                fclose($socket);
            }
            return ['sent' => false, 'mode' => 'error', 'detail' => $e->getMessage()];
        }
    }
}

if (!function_exists('sendEmailOtp')) {
    function sendEmailOtp(string $toEmail, string $toName, string $otpCode): array
    {
        $subject  = 'Kode Verifikasi Email - Layar Literasi';
        $htmlBody = buildEmailOtpHtml($toName, $otpCode);

        // 1. Prioritas utama: Brevo API v3
        $brevoRes = sendEmailViaBrevo($toEmail, $toName, $subject, $htmlBody);
        if ($brevoRes['mode'] !== 'unconfigured') {
            return $brevoRes;
        }

        // 2. Fallback: SMTP (termasuk Brevo SMTP Relay jika dikonfigurasi)
        $smtpRes = sendEmailViaSmtp($toEmail, $toName, $subject, $htmlBody);
        if ($smtpRes['mode'] !== 'unconfigured') {
            return $smtpRes;
        }

        // 3. Mode Simulasi Lokal jika belum ada kredensial Brevo/SMTP
        return ['sent' => false, 'mode' => 'simulation'];
    }
}
