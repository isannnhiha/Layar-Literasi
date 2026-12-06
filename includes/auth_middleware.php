<?php
/**
 * Authentication, Authorization & Single Active Device Security Middleware
 * Perpustakaan Digital "Layar Literasi"
 */

if (!defined('DEVICE_SESSION_LIFETIME')) {
    define('DEVICE_SESSION_LIFETIME', 7 * 86400); // 7 hari
}

/**
 * Memperbarui masa berlaku cookie PHP Session agar konsisten dengan sliding expiration 7 hari.
 */
function refreshSessionCookie(int $lifetime = DEVICE_SESSION_LIFETIME): void
{
    if (headers_sent() || session_status() !== PHP_SESSION_ACTIVE || !ini_get('session.use_cookies')) {
        return;
    }

    $params  = session_get_cookie_params();
    $isHttps = function_exists('isHttpsRequest')
        ? isHttpsRequest()
        : (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');

    setcookie(session_name(), session_id(), [
        'expires'  => time() + $lifetime,
        'path'     => $params['path'] ?: '/',
        'domain'   => $params['domain'] ?: '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => $params['samesite'] ?: 'Lax',
    ]);
}

/**
 * Memastikan tabel user_devices dan device_reset_logs tersedia.
 * Dipanggil sebelum transaksi agar tidak memicu implicit commit di tengah transaksi.
 */
function ensureDeviceSecurityTables(PDO $db): void
{
    static $ensured = false;
    if ($ensured) {
        return;
    }

    $hasDevices = (bool)$db->query("SHOW TABLES LIKE 'user_devices'")->fetchColumn();
    if (!$hasDevices) {
        $db->exec("
            CREATE TABLE IF NOT EXISTS `user_devices` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `user_id` int(11) NOT NULL,
                `device_token_hash` char(64) NOT NULL,
                `device_name` varchar(150) NOT NULL DEFAULT 'Perangkat Tidak Dikenal',
                `ip_address` varchar(45) NOT NULL DEFAULT '0.0.0.0',
                `user_agent` text DEFAULT NULL,
                `created_at` datetime NOT NULL DEFAULT current_timestamp(),
                `last_activity` datetime NOT NULL DEFAULT current_timestamp(),
                `expires_at` datetime NOT NULL,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uniq_user_devices_user_id` (`user_id`),
                UNIQUE KEY `uniq_user_devices_token_hash` (`device_token_hash`),
                KEY `idx_user_devices_expires_at` (`expires_at`),
                CONSTRAINT `fk_user_devices_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    $hasLogs = (bool)$db->query("SHOW TABLES LIKE 'device_reset_logs'")->fetchColumn();
    if (!$hasLogs) {
        $db->exec("
            CREATE TABLE IF NOT EXISTS `device_reset_logs` (
                `id` int(11) NOT NULL AUTO_INCREMENT,
                `admin_id` int(11) NOT NULL,
                `user_id` int(11) NOT NULL,
                `reset_device_name` varchar(150) DEFAULT NULL,
                `reset_ip_address` varchar(45) DEFAULT NULL,
                `admin_ip_address` varchar(45) DEFAULT NULL,
                `reason` varchar(255) DEFAULT NULL,
                `reset_at` datetime NOT NULL DEFAULT current_timestamp(),
                PRIMARY KEY (`id`),
                KEY `idx_device_reset_admin_id` (`admin_id`),
                KEY `idx_device_reset_user_id` (`user_id`),
                KEY `idx_device_reset_at` (`reset_at`),
                CONSTRAINT `fk_device_reset_admin` FOREIGN KEY (`admin_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_device_reset_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ");
    }

    $ensured = true;
}

/**
 * Mengambil alamat IP klien secara aman untuk metadata audit/admin.
 */
function getClientIpAddress(): string
{
    $candidates = [
        $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
        $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
        $_SERVER['REMOTE_ADDR'] ?? '',
    ];

    foreach ($candidates as $raw) {
        if ($raw === '') {
            continue;
        }
        $parts = explode(',', (string)$raw);
        $ip    = trim($parts[0]);
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return substr($ip, 0, 45);
        }
    }

    return '0.0.0.0';
}

/**
 * Mengurai nama browser & sistem operasi yang mudah dibaca dari User-Agent.
 */
function parseDeviceNameFromUserAgent(?string $userAgent): string
{
    $ua = trim((string)$userAgent);
    if ($ua === '') {
        return 'Perangkat Tidak Dikenal';
    }

    $browser = 'Browser Lainnya';
    if (stripos($ua, 'Edg/') !== false || stripos($ua, 'Edge/') !== false) {
        $browser = 'Microsoft Edge';
    } elseif (stripos($ua, 'OPR/') !== false || stripos($ua, 'Opera') !== false) {
        $browser = 'Opera';
    } elseif (stripos($ua, 'Chrome/') !== false && stripos($ua, 'Chromium') === false) {
        $browser = 'Google Chrome';
    } elseif (stripos($ua, 'Firefox/') !== false) {
        $browser = 'Mozilla Firefox';
    } elseif (stripos($ua, 'Safari/') !== false && stripos($ua, 'Chrome/') === false) {
        $browser = 'Safari';
    } elseif (stripos($ua, 'MSIE') !== false || stripos($ua, 'Trident/') !== false) {
        $browser = 'Internet Explorer';
    }

    $os = 'Perangkat Web';
    if (stripos($ua, 'iPhone') !== false) {
        $os = 'iPhone (iOS)';
    } elseif (stripos($ua, 'iPad') !== false) {
        $os = 'iPad (iPadOS)';
    } elseif (stripos($ua, 'Android') !== false) {
        $os = 'Android';
    } elseif (stripos($ua, 'Windows NT 10.0') !== false) {
        $os = 'Windows 10/11';
    } elseif (stripos($ua, 'Windows') !== false) {
        $os = 'Windows';
    } elseif (stripos($ua, 'Macintosh') !== false || stripos($ua, 'Mac OS X') !== false) {
        $os = 'macOS';
    } elseif (stripos($ua, 'Linux') !== false) {
        $os = 'Linux';
    }

    return substr("{$browser} · {$os}", 0, 150);
}

/**
 * Cache status validasi perangkat untuk request aktif saat ini.
 * Direset otomatis saat login baru atau pembersihan sesi.
 */
function &deviceValidationCacheSlot(): ?array
{
    static $cache = null;
    return $cache;
}

/**
 * Menghapus sesi PHP lokal dan cookie sesi tanpa menyentuh tabel user_devices.
 */
function clearLocalAuthSession(?string $noticeMessage = null, string $noticeType = 'warning', ?string $reasonCode = null): void
{
    $cache = &deviceValidationCacheSlot();
    $cache = null;

    $_SESSION = [];

    if (session_status() === PHP_SESSION_ACTIVE) {
        if (ini_get('session.use_cookies')) {
            $params  = session_get_cookie_params();
            $isHttps = function_exists('isHttpsRequest')
                ? isHttpsRequest()
                : (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off');
            setcookie(session_name(), '', [
                'expires'  => time() - 42000,
                'path'     => $params['path'] ?: '/',
                'domain'   => $params['domain'] ?: '',
                'secure'   => $isHttps,
                'httponly' => true,
                'samesite' => $params['samesite'] ?: 'Lax',
            ]);
        }
        session_destroy();
    }

    // Mulai sesi bersih baru hanya untuk menyimpan flash / notifikasi autentikasi & CSRF baru
    if (session_status() === PHP_SESSION_NONE && !headers_sent()) {
        session_start();
    }

    if ($noticeMessage !== null && $noticeMessage !== '') {
        $_SESSION['flash'] = [
            'type'    => $noticeType,
            'message' => $noticeMessage,
        ];
        $_SESSION['auth_notice'] = [
            'type'    => $noticeType,
            'reason'  => $reasonCode ?? 'invalid',
            'message' => $noticeMessage,
        ];
    }
}

/**
 * Mendaftarkan sesi perangkat aktif tunggal secara atomik (Last Login Wins).
 * Mengunci baris user dengan FOR UPDATE agar login bersamaan tidak menghasilkan sesi ganda.
 */
function establishSingleDeviceSession(PDO $db, int $userId, array $userRow = []): string
{
    ensureDeviceSecurityTables($db);

    $rawToken   = bin2hex(random_bytes(32));
    $tokenHash  = hash('sha256', $rawToken);
    $userAgent  = substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1000);
    $deviceName = parseDeviceNameFromUserAgent($userAgent);
    $ipAddress  = getClientIpAddress();
    $nowStr     = date('Y-m-d H:i:s');
    $expiresStr = date('Y-m-d H:i:s', time() + DEVICE_SESSION_LIFETIME);

    try {
        $db->beginTransaction();

        // Kunci baris user agar proses login bersamaan tereksekusi berurutan (serialized)
        $stmtLock = $db->prepare("SELECT id, role, name, status FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
        $stmtLock->execute([$userId]);
        $lockedUser = $stmtLock->fetch();

        if (!$lockedUser || ($lockedUser['status'] ?? '') !== 'active') {
            throw new RuntimeException('Akun pengguna tidak ditemukan atau tidak aktif.');
        }

        // Ganti token perangkat aktif sebelumnya secara atomik (1 user = tepat 1 record)
        $stmtUpsert = $db->prepare("
            INSERT INTO user_devices
                (user_id, device_token_hash, device_name, ip_address, user_agent, created_at, last_activity, expires_at)
            VALUES
                (?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                device_token_hash = VALUES(device_token_hash),
                device_name       = VALUES(device_name),
                ip_address        = VALUES(ip_address),
                user_agent        = VALUES(user_agent),
                created_at        = VALUES(created_at),
                last_activity     = VALUES(last_activity),
                expires_at        = VALUES(expires_at)
        ");
        $stmtUpsert->execute([
            $userId,
            $tokenHash,
            $deviceName,
            $ipAddress,
            $userAgent,
            $nowStr,
            $nowStr,
            $expiresStr,
        ]);

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        error_log('[LayarLiterasi Device Login Error] ' . $e->getMessage());
        throw new RuntimeException('Gagal menginisialisasi sesi perangkat aktif. Silakan coba kembali.');
    }

    // Regenerasi ID Session PHP untuk mencegah session fixation
    if (session_status() === PHP_SESSION_ACTIVE && !headers_sent()) {
        session_regenerate_id(true);
    }

    $_SESSION['user_id']          = $userId;
    $_SESSION['user_role']        = $userRow['role'] ?? ($lockedUser['role'] ?? 'member');
    $_SESSION['user_name']        = $userRow['name'] ?? ($lockedUser['name'] ?? '');
    $_SESSION['device_token']     = $rawToken;
    $_SESSION['device_issued_at'] = time();
    unset($_SESSION['auth_notice']);

    refreshSessionCookie(DEVICE_SESSION_LIFETIME);

    $cache = &deviceValidationCacheSlot();
    $cache = [
        'valid'   => true,
        'reason'  => 'ok',
        'message' => '',
    ];

    return $rawToken;
}

/**
 * Memvalidasi kecocokan token perangkat pada PHP Session terhadap database (fail-closed).
 * Jika valid dan $slideExpiration = true, memperpanjang masa berlaku 7 hari (sliding expiration).
 */
function validateActiveDeviceSession(bool $slideExpiration = true, bool $forceRefresh = false): array
{
    $cache = &deviceValidationCacheSlot();
    if (!$forceRefresh && $cache !== null) {
        return $cache;
    }

    $userId   = (int)($_SESSION['user_id'] ?? 0);
    $rawToken = (string)($_SESSION['device_token'] ?? '');

    if ($userId <= 0) {
        $cache = [
            'valid'   => false,
            'reason'  => 'unauthenticated',
            'message' => 'Silakan masuk ke akun Anda terlebih dahulu.',
        ];
        return $cache;
    }

    if ($rawToken === '' || strlen($rawToken) !== 64 || !ctype_xdigit($rawToken)) {
        $cache = [
            'valid'   => false,
            'reason'  => 'missing_token',
            'message' => 'Token sesi perangkat tidak valid. Silakan login kembali.',
        ];
        return $cache;
    }

    try {
        $db = getDB();
        ensureDeviceSecurityTables($db);

        // Pastikan status user masih aktif
        $stmtUser = $db->prepare("SELECT id, status FROM users WHERE id = ? LIMIT 1");
        $stmtUser->execute([$userId]);
        $userRow = $stmtUser->fetch();

        if (!$userRow || ($userRow['status'] ?? '') !== 'active') {
            $cache = [
                'valid'   => false,
                'reason'  => 'user_inactive',
                'message' => 'Akun Anda tidak aktif atau telah dinonaktifkan.',
            ];
            return $cache;
        }

        // Ambil record perangkat aktif milik user
        $stmtDev = $db->prepare("
            SELECT id, user_id, device_token_hash, expires_at
            FROM user_devices
            WHERE user_id = ?
            LIMIT 1
        ");
        $stmtDev->execute([$userId]);
        $deviceRow = $stmtDev->fetch();

        if (!$deviceRow) {
            $cache = [
                'valid'   => false,
                'reason'  => 'device_reset',
                'message' => 'Sesi perangkat Anda telah berakhir atau direset oleh administrator. Silakan login kembali.',
            ];
            return $cache;
        }

        // Cocokkan SHA-256 hash token terlebih dahulu agar perangkat yang tergantikan mendapat pesan yang tepat
        $sessionTokenHash = hash('sha256', $rawToken);
        if (!hash_equals((string)$deviceRow['device_token_hash'], $sessionTokenHash)) {
            $cache = [
                'valid'   => false,
                'reason'  => 'replaced',
                'message' => 'Sesi Anda telah berakhir karena akun digunakan untuk login di perangkat lain.',
            ];
            return $cache;
        }

        // Cek masa berlaku sesi (maksimal 7 hari)
        $expiresTs = strtotime((string)$deviceRow['expires_at']);
        if ($expiresTs === false || $expiresTs <= time()) {
            // Hapus hanya jika token hash masih milik sesi kedaluwarsa ini
            $stmtDelExp = $db->prepare("DELETE FROM user_devices WHERE id = ? AND device_token_hash = ?");
            $stmtDelExp->execute([(int)$deviceRow['id'], $sessionTokenHash]);

            $cache = [
                'valid'   => false,
                'reason'  => 'expired',
                'message' => 'Sesi Anda telah berakhir karena melewati batas waktu 7 hari tidak aktif. Silakan login kembali.',
            ];
            return $cache;
        }

        // Request valid -> perpanjang masa berlaku (sliding expiration 7 hari)
        if ($slideExpiration) {
            $nowStr     = date('Y-m-d H:i:s');
            $newExpires = date('Y-m-d H:i:s', time() + DEVICE_SESSION_LIFETIME);
            $stmtSlide  = $db->prepare("
                UPDATE user_devices
                SET last_activity = ?, expires_at = ?
                WHERE id = ? AND device_token_hash = ?
            ");
            $stmtSlide->execute([$nowStr, $newExpires, (int)$deviceRow['id'], $sessionTokenHash]);
            refreshSessionCookie(DEVICE_SESSION_LIFETIME);
        }

        $cache = [
            'valid'   => true,
            'reason'  => 'ok',
            'message' => '',
        ];
        return $cache;
    } catch (Throwable $e) {
        // Fail-closed: jika database/validasi bermasalah, tolak akses
        error_log('[LayarLiterasi Device Validation Error] ' . $e->getMessage());
        $cache = [
            'valid'   => false,
            'reason'  => 'db_error',
            'message' => 'Sistem sedang memverifikasi ulang keamanan sesi Anda. Silakan login kembali.',
        ];
        return $cache;
    }
}

/**
 * Mendeteksi apakah request berasal dari endpoint API atau AJAX JSON.
 */
function isApiOrAjaxRequest(): bool
{
    $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $scriptBase = basename($scriptName);
    $action     = (string)($_GET['action'] ?? '');

    if (strpos($scriptName, '/api/') !== false) {
        return true;
    }
    if ($scriptBase === 'quick-peek.php') {
        return true;
    }
    if ($scriptBase === 'read.php' && $action === 'save_progress') {
        return true;
    }

    $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
    $xhr    = strtolower((string)($_SERVER['HTTP_X_REQUESTED_WITH'] ?? ''));
    if (strpos($accept, 'application/json') !== false || $xhr === 'xmlhttprequest') {
        return true;
    }

    return false;
}

/**
 * Menangani sesi yang tidak valid (digantikan/expired/direset) untuk halaman HTML maupun API JSON.
 */
function handleInvalidDeviceSession(array $validationResult, ?bool $forceJson = null): void
{
    $reason    = (string)($validationResult['reason'] ?? 'invalid');
    $flashType = ($reason === 'replaced' || $reason === 'expired' || $reason === 'device_reset') ? 'warning' : 'danger';
    $message   = (string)($validationResult['message'] ?? 'Sesi Anda telah berakhir. Silakan login kembali.');

    clearLocalAuthSession($message, $flashType, $reason);

    $loginUrl = BASE_URL . '/login.php?session_status=' . urlencode($reason);
    $isJson   = $forceJson ?? isApiOrAjaxRequest();

    if ($isJson) {
        http_response_code(401);
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'success'          => false,
            'status'           => 'session_invalid',
            'need_login'       => true,
            'session_replaced' => ($reason === 'replaced'),
            'reason'           => $reason,
            'message'          => $reason === 'replaced'
                ? 'Anda telah logout secara otomatis karena akun Anda digunakan untuk login pada perangkat lain.'
                : $message,
            'redirect'         => $loginUrl,
        ]);
        exit;
    }

    header('Location: ' . $loginUrl);
    exit;
}

/**
 * Guard otomatis yang dijalankan pada setiap request ketika session PHP masih memegang user_id.
 */
function enforceActiveSessionIfPresent(): void
{
    if (empty($_SESSION['user_id'])) {
        return;
    }

    $currentScript = basename(str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? ''));
    $method        = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));

    // Logout menangani penghapusan token perangkatnya sendiri
    if ($currentScript === 'logout.php') {
        return;
    }

    // Pada POST login baru, izinkan proses login menggantikan sesi lama (Last Login Wins)
    if ($currentScript === 'login.php' && $method === 'POST') {
        return;
    }

    $validation = validateActiveDeviceSession(true);
    if (!$validation['valid']) {
        // Jika sudah di halaman login GET, cukup bersihkan sesi lokal tanpa redirect loop
        if ($currentScript === 'login.php') {
            $reason = (string)($validation['reason'] ?? 'invalid');
            $type   = in_array($reason, ['replaced', 'expired', 'device_reset'], true) ? 'warning' : 'danger';
            clearLocalAuthSession($validation['message'], $type, $reason);
            return;
        }

        handleInvalidDeviceSession($validation);
    }
}

/**
 * Menghapus record perangkat di database saat logout HANYA jika user_id & hash token cocok.
 * Sesi perangkat lain yang sudah menggantikan akun tidak akan terganggu.
 */
function logoutCurrentDevice(PDO $db): bool
{
    $deleted  = false;
    $userId   = (int)($_SESSION['user_id'] ?? 0);
    $rawToken = (string)($_SESSION['device_token'] ?? '');

    if ($userId > 0 && $rawToken !== '') {
        try {
            ensureDeviceSecurityTables($db);
            $tokenHash = hash('sha256', $rawToken);
            $stmt      = $db->prepare("DELETE FROM user_devices WHERE user_id = ? AND device_token_hash = ?");
            $stmt->execute([$userId, $tokenHash]);
            $deleted = ($stmt->rowCount() > 0);
        } catch (Throwable $e) {
            error_log('[LayarLiterasi Logout Device Error] ' . $e->getMessage());
        }
    }

    clearLocalAuthSession('Anda telah berhasil keluar dari sistem.', 'info', 'logout');
    return $deleted;
}

/**
 * Fitur Admin: Menghapus perangkat aktif pengguna dan mencatat ke audit log secara atomik.
 */
function adminResetUserDevice(PDO $db, int $adminId, int $targetUserId, string $reason = ''): array
{
    ensureDeviceSecurityTables($db);

    if ($adminId <= 0 || $targetUserId <= 0) {
        throw new RuntimeException('Parameter admin atau pengguna tidak valid.');
    }

    $adminIp    = getClientIpAddress();
    $resetAt    = date('Y-m-d H:i:s');
    $reasonText = trim($reason) !== '' ? substr(trim($reason), 0, 255) : 'Reset perangkat oleh Administrator';

    try {
        $db->beginTransaction();

        $stmtTarget = $db->prepare("SELECT id, name, email FROM users WHERE id = ? LIMIT 1 FOR UPDATE");
        $stmtTarget->execute([$targetUserId]);
        $targetUser = $stmtTarget->fetch();

        if (!$targetUser) {
            throw new RuntimeException('Pengguna tidak ditemukan.');
        }

        $stmtDev = $db->prepare("SELECT id, device_name, ip_address FROM user_devices WHERE user_id = ? LIMIT 1 FOR UPDATE");
        $stmtDev->execute([$targetUserId]);
        $activeDevice = $stmtDev->fetch();

        if (!$activeDevice) {
            throw new RuntimeException('Pengguna tersebut tidak memiliki perangkat aktif.');
        }

        $stmtDel = $db->prepare("DELETE FROM user_devices WHERE user_id = ?");
        $stmtDel->execute([$targetUserId]);

        $stmtLog = $db->prepare("
            INSERT INTO device_reset_logs
                (admin_id, user_id, reset_device_name, reset_ip_address, admin_ip_address, reason, reset_at)
            VALUES
                (?, ?, ?, ?, ?, ?, ?)
        ");
        $stmtLog->execute([
            $adminId,
            $targetUserId,
            $activeDevice['device_name'] ?? 'Perangkat Tidak Dikenal',
            $activeDevice['ip_address'] ?? '0.0.0.0',
            $adminIp,
            $reasonText,
            $resetAt,
        ]);

        $db->commit();

        return [
            'user_name'   => $targetUser['name'],
            'device_name' => $activeDevice['device_name'] ?? '-',
            'reset_at'    => $resetAt,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        if ($e instanceof RuntimeException) {
            throw $e;
        }
        error_log('[LayarLiterasi Admin Reset Device Error] ' . $e->getMessage());
        throw new RuntimeException('Terjadi kesalahan database saat mereset perangkat.');
    }
}

function isLoggedIn(): bool
{
    if (empty($_SESSION['user_id']) || empty($_SESSION['device_token'])) {
        return false;
    }
    $validation = validateActiveDeviceSession(false);
    return (bool)$validation['valid'];
}

function currentUser(): ?array
{
    static $user = null;
    static $cachedUserId = null;
    static $cachedToken  = null;

    if (!isLoggedIn()) {
        $user         = null;
        $cachedUserId = null;
        $cachedToken  = null;
        return null;
    }

    $sid   = (int)$_SESSION['user_id'];
    $token = (string)$_SESSION['device_token'];

    if ($user !== null && $cachedUserId === $sid && $cachedToken === $token) {
        return $user;
    }

    try {
        $db   = getDB();
        $stmt = $db->prepare("
            SELECT u.*, m.name AS membership_name, m.slug AS membership_slug,
                   m.max_borrow_count, m.max_borrow_days, m.can_read_premium, m.badge_color
            FROM users u
            LEFT JOIN memberships m ON u.membership_id = m.id
            WHERE u.id = ? AND u.status = 'active'
            LIMIT 1
        ");
        $stmt->execute([$sid]);
        $res = $stmt->fetch();

        if (!$res) {
            clearLocalAuthSession('Akun Anda tidak aktif atau tidak ditemukan.', 'danger', 'user_inactive');
            $user         = null;
            $cachedUserId = null;
            $cachedToken  = null;
            return null;
        }

        $user         = $res;
        $cachedUserId = $sid;
        $cachedToken  = $token;
        return $user;
    } catch (Throwable $e) {
        error_log('[LayarLiterasi currentUser Error] ' . $e->getMessage());
        return null;
    }
}

function isAdmin(): bool
{
    $u = currentUser();
    return $u && $u['role'] === 'admin';
}

function isMember(): bool
{
    $u = currentUser();
    return $u && $u['role'] === 'member';
}

function requireLogin(): void
{
    $validation = validateActiveDeviceSession(true);
    if (!$validation['valid']) {
        if (!empty($_SESSION['user_id'])) {
            handleInvalidDeviceSession($validation, false);
        }
        setFlash('warning', 'Silakan masuk ke akun Anda terlebih dahulu.');
        $currentUri = $_SERVER['REQUEST_URI'] ?? '';
        redirect('login.php?redirect=' . urlencode($currentUri));
    }
}

function requireApiAuth(): array
{
    $validation = validateActiveDeviceSession(true);
    if (!$validation['valid']) {
        handleInvalidDeviceSession($validation, true);
    }

    $user = currentUser();
    if (!$user) {
        handleInvalidDeviceSession([
            'valid'   => false,
            'reason'  => 'unauthenticated',
            'message' => 'Silakan masuk ke akun Anda terlebih dahulu.',
        ], true);
    }

    return $user;
}

function requireAdmin(): void
{
    requireLogin();
    if (!isAdmin()) {
        http_response_code(403);
        setFlash('danger', 'Akses ditolak. Halaman ini hanya untuk Administrator.');
        redirect('index.php');
    }
}

function requireMember(): void
{
    requireLogin();
    if (isAdmin()) {
        redirect('admin/index.php');
    }
}

function canAccessBook(?array $user, array $book): array
{
    $bookTier = strtolower($book['membership_tier'] ?? 'reguler');

    // Buku Reguler dapat dibaca secara bebas
    if ($bookTier === 'reguler') {
        return ['allowed' => true, 'reason' => 'Buku ini gratis untuk semua pembaca.'];
    }

    if (!$user) {
        return ['allowed' => false, 'reason' => 'Silakan login terlebih dahulu untuk mengakses buku ini.', 'need_login' => true];
    }

    if ($user['role'] === 'admin') {
        return ['allowed' => true, 'reason' => 'Akses Administrator.'];
    }

    $userTier = strtolower($user['membership_slug'] ?? 'reguler');

    if ($bookTier === 'vip') {
        if ($userTier === 'vip' || !empty($user['can_read_premium'])) {
            return ['allowed' => true, 'reason' => 'Sesuai dengan paket membership Anda.'];
        }
        return ['allowed' => false, 'reason' => 'Buku ini adalah koleksi eksklusif paket Vip.', 'need_upgrade' => true, 'required_tier' => 'Vip'];
    }

    return ['allowed' => true, 'reason' => 'OK'];
}
