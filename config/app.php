<?php
/**
 * Application Core Configuration
 * Perpustakaan Digital "Layar Literasi"
 */

// Timezone
date_default_timezone_set('Asia/Jakarta');

// Error reporting (tampilkan error hanya di lingkungan lokal)
$currentHostName = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
$isLocalEnv = (str_starts_with($currentHostName, 'localhost') || str_starts_with($currentHostName, '127.0.0.1'));
ini_set('display_errors', $isLocalEnv ? '1' : '0');
error_reporting($isLocalEnv ? E_ALL : (E_ALL & ~E_DEPRECATED & ~E_STRICT));

// Masa berlaku maksimal sesi perangkat aktif (7 hari dengan sliding expiration)
defined('DEVICE_SESSION_LIFETIME') or define('DEVICE_SESSION_LIFETIME', 7 * 86400);

if (!function_exists('isHttpsRequest')) {
    function isHttpsRequest(): bool {
        if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') {
            return true;
        }
        if (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443) {
            return true;
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https') {
            return true;
        }
        return false;
    }
}

// Secure Session Initialization
if (session_status() === PHP_SESSION_NONE) {
    $isHttps = isHttpsRequest();
    ini_set('session.cookie_httponly', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_samesite', 'Lax');
    ini_set('session.gc_maxlifetime', (string) DEVICE_SESSION_LIFETIME);
    ini_set('session.cookie_lifetime', (string) DEVICE_SESSION_LIFETIME);
    if ($isHttps) {
        ini_set('session.cookie_secure', '1');
    }
    session_set_cookie_params([
        'lifetime' => DEVICE_SESSION_LIFETIME,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Global HTTP Security Headers
if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('X-XSS-Protection: 1; mode=block');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

// Auto-detect Base URL
if (!defined('BASE_URL')) {
    $protocol = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off' || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443)) ? "https://" : "http://";
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    
    // Determine subdirectory if running in subfolder
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $dirName = dirname($scriptName);
    
    // Normalize root folder
    if ($dirName === '/' || $dirName === '\\') {
        $subDir = '';
    } else {
        // If we are in subdirectories like /admin or /member or /api, strip them to get app root
        $parts = explode('/', trim($dirName, '/'));
        $filtered = [];
        foreach ($parts as $p) {
            if (in_array($p, ['admin', 'member', 'api', 'includes', 'config', 'assets', 'uploads'])) {
                break;
            }
            $filtered[] = $p;
        }
        $subDir = empty($filtered) ? '' : '/' . implode('/', $filtered);
    }
    
    define('BASE_URL', rtrim($protocol . $host . $subDir, '/'));
}

// App Constants
define('APP_NAME', 'Layar Literasi');
define('APP_TAGLINE', 'Perpustakaan Digital Modern Indonesia');
define('ROOT_PATH', dirname(__DIR__));
define('UPLOADS_PATH', ROOT_PATH . '/uploads');
define('ASSETS_URL', BASE_URL . '/assets');
define('UPLOADS_URL', BASE_URL . '/uploads');

// WhatsApp Gateway (Fonnte API)
if (!defined('FONNTE_TOKEN')) {
    define('FONNTE_TOKEN', 'JXfHBhUuuVg4FvoTWY71');
}

// Email / Brevo API Configuration (https://app.brevo.com -> SMTP & API -> API Keys)
if (!defined('BREVO_API_KEY'))      define('BREVO_API_KEY', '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');          // Contoh: 'xkeysib-...'
if (!defined('BREVO_SENDER_EMAIL')) define('BREVO_SENDER_EMAIL', 'ikhsangusti3@gmail.com');     // Email pengirim terverifikasi di Brevo
if (!defined('BREVO_SENDER_NAME'))  define('BREVO_SENDER_NAME', 'Layar Literasi');

// Email / SMTP Configuration (alternatif jika pakai SMTP Relay; kosongkan semua untuk Mode Simulasi Lokal)
if (!defined('SMTP_HOST'))       define('SMTP_HOST', '');          // Brevo SMTP: 'smtp-relay.brevo.com'
if (!defined('SMTP_PORT'))       define('SMTP_PORT', 587);         // 587 (TLS) atau 465 (SSL)
if (!defined('SMTP_USER'))       define('SMTP_USER', '');          // Login SMTP Brevo
if (!defined('SMTP_PASS'))       define('SMTP_PASS', '');          // SMTP Key Brevo
if (!defined('SMTP_ENCRYPTION')) define('SMTP_ENCRYPTION', 'tls'); // 'tls' atau 'ssl'
if (!defined('SMTP_FROM_EMAIL')) define('SMTP_FROM_EMAIL', '');    // Default mengikuti SMTP_USER / BREVO_SENDER_EMAIL
if (!defined('SMTP_FROM_NAME'))  define('SMTP_FROM_NAME', 'Layar Literasi');

// Load Database
require_once __DIR__ . '/database.php';
// Load CSRF helper
require_once __DIR__ . '/csrf.php';
// Load General helpers
require_once ROOT_PATH . '/includes/helpers.php';
// Load Auth Middleware
require_once ROOT_PATH . '/includes/auth_middleware.php';
// Validasi otomatis Single Active Device Session pada setiap request yang memiliki sesi aktif
enforceActiveSessionIfPresent();

// Dynamic Time-Based Greeting Helper (WIB)
if (!function_exists('getTimeGreeting')) {
    function getTimeGreeting(?string $userName = null): array
    {
        $hour = (int) date('H');

        if ($hour >= 4 && $hour < 11) {
            $sapaan = 'Selamat Pagi';
            $pesan  = 'Awali pagi dengan semangat baru dan temukan bacaan inspiratif hari ini.';
            $ikon   = 'bi-sunrise-fill text-warning';
        } elseif ($hour >= 11 && $hour < 15) {
            $sapaan = 'Selamat Siang';
            $pesan  = 'Waktunya rehat sejenak dan lanjutkan petualangan membacamu di Layar Literasi.';
            $ikon   = 'bi-sun-fill text-warning';
        } elseif ($hour >= 15 && $hour < 18) {
            $sapaan = 'Selamat Sore';
            $pesan  = 'Temani waktu santai soremu dengan koleksi buku pilihan terbaik.';
            $ikon   = 'bi-sunset-fill text-orange';
        } else {
            $sapaan = 'Selamat Malam';
            $pesan  = 'Nikmati ketenangan malam sambil menambah wawasan sebelum beristirahat.';
            $ikon   = 'bi-moon-stars-fill text-info';
        }

        $namaDepan = '';
        if (!empty($userName)) {
            $namaDepan = trim(explode(' ', trim($userName))[0]);
        }

        $judul = $namaDepan !== ''
            ? "{$sapaan}, {$namaDepan}! Selamat Datang di Layar Literasi"
            : "{$sapaan}! Selamat Datang di Layar Literasi";

        return [
            'sapaan' => $sapaan,
            'judul'  => $judul,
            'pesan'  => $pesan,
            'ikon'   => $ikon,
            'jam'    => date('H:i') . ' WIB',
        ];
    }
}