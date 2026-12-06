<?php
/**
 * Database Configuration using PDO
 * Perpustakaan Digital "Layar Literasi"
 */

defined('DB_HOST') or define('DB_HOST', 'sql210.infinityfree.com');
defined('DB_NAME') or define('DB_NAME', 'if0_43588154_layarliterasi');
defined('DB_USER') or define('DB_USER', 'if0_43588154');
defined('DB_PASS') or define('DB_PASS', 'layar12345');
defined('DB_CHAR') or define('DB_CHAR', 'utf8mb4');

function getDB(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=" . DB_CHAR;
        $options = [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHAR
        ];
        try {
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
        } catch (PDOException $e) {
            error_log('[LayarLiterasi DB Connection Error] ' . $e->getMessage());
            $scriptName = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
            $isJson = strpos($scriptName, '/api/') !== false
                || (isset($_SERVER['HTTP_ACCEPT']) && stripos((string)$_SERVER['HTTP_ACCEPT'], 'application/json') !== false);
            http_response_code(503);
            if ($isJson) {
                if (!headers_sent()) {
                    header('Content-Type: application/json; charset=utf-8');
                }
                echo json_encode([
                    'success' => false,
                    'message' => 'Layanan database sedang tidak tersedia. Silakan coba beberapa saat lagi.'
                ]);
                exit;
            }
            die("Maaf, layanan database sedang tidak tersedia. Silakan coba beberapa saat lagi.");
        }
    }
    return $pdo;
}
