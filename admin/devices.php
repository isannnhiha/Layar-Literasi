<?php
/**
 * Admin Active Device Management & Reset Audit Log
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';
requireAdmin();

$db = getDB();
ensureDeviceSecurityTables($db);
$currentAdmin   = currentUser();
$currentAdminId = (int)($currentAdmin['id'] ?? 0);

// Proses Aksi POST (Reset Perangkat / Bersihkan Sesi Kedaluwarsa)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'reset_device') {
            $targetUserId = (int)($_POST['user_id'] ?? 0);
            $reason       = trim((string)($_POST['reason'] ?? ''));

            if ($targetUserId <= 0) {
                throw new RuntimeException('ID pengguna tidak valid.');
            }

            $res = adminResetUserDevice($db, $currentAdminId, $targetUserId, $reason);
            $_SESSION['flash_success'] = 'Perangkat aktif "' . $res['user_name'] . '" (' . $res['device_name'] . ') berhasil direset. Pengguna harus login kembali.';
        } elseif ($action === 'cleanup_expired') {
            $nowStr = date('Y-m-d H:i:s');
            $stmtClean = $db->prepare("DELETE FROM user_devices WHERE expires_at <= ?");
            $stmtClean->execute([$nowStr]);
            $deleted = $stmtClean->rowCount();
            $_SESSION['flash_success'] = $deleted > 0
                ? "{$deleted} sesi perangkat yang sudah kedaluwarsa berhasil dibersihkan."
                : "Tidak ada sesi perangkat kedaluwarsa yang perlu dibersihkan.";
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
    }

    header('Location: ' . BASE_URL . '/admin/devices.php');
    exit;
}

$nowStr       = date('Y-m-d H:i:s');
$recentCutStr = date('Y-m-d H:i:s', time() - 15 * 60);

// 1. Statistik KPI
$stmtKpi = $db->prepare("
    SELECT
        SUM(CASE WHEN expires_at > ? THEN 1 ELSE 0 END) AS active_count,
        SUM(CASE WHEN expires_at > ? AND last_activity >= ? THEN 1 ELSE 0 END) AS recent_active_count,
        SUM(CASE WHEN expires_at <= ? THEN 1 ELSE 0 END) AS expired_count
    FROM user_devices
");
$stmtKpi->execute([$nowStr, $nowStr, $recentCutStr, $nowStr]);
$kpiRow = $stmtKpi->fetch() ?: [];

$totalActiveDevices  = (int)($kpiRow['active_count'] ?? 0);
$recentActiveDevices = (int)($kpiRow['recent_active_count'] ?? 0);
$expiredDevices      = (int)($kpiRow['expired_count'] ?? 0);
$totalResetLogs      = (int)$db->query("SELECT COUNT(*) FROM device_reset_logs")->fetchColumn();

// 2. Filter & Pencarian Perangkat Aktif
$search       = trim($_GET['q'] ?? '');
$statusFilter = strtolower(trim($_GET['status'] ?? ''));
$roleFilter   = strtolower(trim($_GET['role'] ?? ''));

$where  = ['1=1'];
$params = [];

if ($search !== '') {
    $where[] = '(u.name LIKE ? OR u.email LIKE ? OR ud.device_name LIKE ? OR ud.ip_address LIKE ?)';
    $term = "%{$search}%";
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
    $params[] = $term;
}
if ($statusFilter === 'active') {
    $where[] = 'ud.expires_at > ?';
    $params[] = $nowStr;
} elseif ($statusFilter === 'expired') {
    $where[] = 'ud.expires_at <= ?';
    $params[] = $nowStr;
}
if (in_array($roleFilter, ['member', 'admin'], true)) {
    $where[] = 'u.role = ?';
    $params[] = $roleFilter;
}

$stmtDevices = $db->prepare("
    SELECT
        ud.id,
        ud.user_id,
        ud.device_name,
        ud.ip_address,
        ud.user_agent,
        ud.created_at,
        ud.last_activity,
        ud.expires_at,
        u.name AS user_name,
        u.email AS user_email,
        u.role AS user_role,
        u.status AS user_status
    FROM user_devices ud
    JOIN users u ON ud.user_id = u.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY ud.last_activity DESC
");
$stmtDevices->execute($params);
$devices = $stmtDevices->fetchAll();

// 3. Audit Log Reset Perangkat
$resetLogs = $db->query("
    SELECT
        l.*,
        adm.name AS admin_name,
        adm.email AS admin_email,
        usr.name AS target_name,
        usr.email AS target_email
    FROM device_reset_logs l
    LEFT JOIN users adm ON l.admin_id = adm.id
    LEFT JOIN users usr ON l.user_id = usr.id
    ORDER BY l.reset_at DESC, l.id DESC
    LIMIT 25
")->fetchAll();

$pageTitle = "Perangkat Aktif";
$pageSubtitle = "Pantau perangkat aktif pengguna (Single Active Device) dan lakukan reset sesi jika diperlukan.";
$activeAdminNav = "devices";
require_once __DIR__ . '/includes/header.php';
?>

<!-- 4 Kartu KPI -->
<div class="ll-kpi-grid">
    <div class="ll-kpi-card">
        <div class="ll-kpi-value is-blue"><?= number_format($totalActiveDevices, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Perangkat Aktif</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($recentActiveDevices, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Aktif &le; 15 Menit</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($expiredDevices, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Sesi Kedaluwarsa</div>
    </div>
    <div class="ll-kpi-card is-orange-outline">
        <div class="ll-kpi-value is-brown"><?= number_format($totalResetLogs, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Riwayat Reset</div>
    </div>
</div>

<!-- Panel Daftar Perangkat Aktif -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <div>
            <h2 class="ll-panel-title">Daftar Perangkat Aktif Pengguna</h2>
            <small style="color: var(--ll-mute);">Setiap akun maksimal memiliki 1 perangkat aktif. Token keamanan disimpan sebagai hash SHA-256 dan tidak ditampilkan.</small>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <form action="<?= BASE_URL ?>/admin/devices.php" method="GET" class="d-flex flex-wrap align-items-center gap-2">
                <input type="text" name="q" class="ll-search-input" placeholder="Cari nama, email, IP, browser..." value="<?= e($search) ?>">
                <select name="status" class="ll-select-input" onchange="this.form.submit()">
                    <option value="">Semua Status</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Aktif</option>
                    <option value="expired" <?= $statusFilter === 'expired' ? 'selected' : '' ?>>Kedaluwarsa</option>
                </select>
                <select name="role" class="ll-select-input" onchange="this.form.submit()">
                    <option value="">Semua Role</option>
                    <option value="member" <?= $roleFilter === 'member' ? 'selected' : '' ?>>Member</option>
                    <option value="admin" <?= $roleFilter === 'admin' ? 'selected' : '' ?>>Admin</option>
                </select>
                <?php if ($search !== '' || $statusFilter !== '' || $roleFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/admin/devices.php" class="ll-btn-soft">Reset Filter</a>
                <?php endif; ?>
            </form>

            <?php if ($expiredDevices > 0): ?>
                <form action="<?= BASE_URL ?>/admin/devices.php" method="POST" class="d-inline">
                    <?= getCsrfField() ?>
                    <input type="hidden" name="action" value="cleanup_expired">
                    <button type="submit" class="ll-btn-soft">
                        <i class="bi bi-broom"></i> Bersihkan Kedaluwarsa
                    </button>
                </form>
            <?php endif; ?>
        </div>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>Pengguna</th>
                    <th>Perangkat &amp; Browser</th>
                    <th>IP Address Terakhir</th>
                    <th>Waktu Login</th>
                    <th>Aktivitas Terakhir</th>
                    <th>Status Perangkat</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($devices)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">
                            <i class="bi bi-laptop d-block fs-2 mb-2 opacity-50"></i>
                            Belum ada perangkat aktif yang tercatat saat ini.
                        </td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($devices as $dev):
                        $isExpired    = strtotime((string)$dev['expires_at']) <= time();
                        $isSelfDevice = ((int)$dev['user_id'] === $currentAdminId);
                        $userCode     = ($dev['user_role'] === 'admin' ? 'ADM-' : 'A-') . sprintf('%03d', (int)$dev['user_id']);
                        $uaText       = trim((string)($dev['user_agent'] ?? ''));
                        $uaShort      = strlen($uaText) > 58 ? substr($uaText, 0, 58) . '...' : $uaText;
                    ?>
                    <tr>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge bg-light text-secondary border"><?= e($userCode) ?></span>
                                <div>
                                    <div class="fw-bold" style="color: var(--ll-ink);">
                                        <?= e($dev['user_name']) ?>
                                        <?php if ($isSelfDevice): ?>
                                            <span class="badge bg-primary-subtle text-primary border border-primary-subtle ms-1" style="font-size: 10px;">Perangkat Anda</span>
                                        <?php endif; ?>
                                    </div>
                                    <small style="color: var(--ll-mute);">
                                        <?= e($dev['user_email']) ?> &middot; <?= strtoupper(e($dev['user_role'])) ?>
                                    </small>
                                </div>
                            </div>
                        </td>
                        <td>
                            <div class="fw-semibold" style="color: var(--ll-ink);">
                                <i class="bi bi-display me-1 text-primary"></i><?= e($dev['device_name']) ?>
                            </div>
                            <?php if ($uaText !== ''): ?>
                                <small class="d-block text-muted" title="<?= e($uaText) ?>" style="font-size: 11px; max-width: 260px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;">
                                    <?= e($uaShort) ?>
                                </small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <code><?= e($dev['ip_address']) ?></code>
                        </td>
                        <td>
                            <span class="small"><?= formatDateTime($dev['created_at']) ?></span>
                        </td>
                        <td>
                            <span class="small fw-semibold"><?= formatDateTime($dev['last_activity']) ?></span>
                        </td>
                        <td>
                            <?php if (!$isExpired): ?>
                                <span class="ll-text-ok"><i class="bi bi-circle-fill me-1" style="font-size: 8px;"></i>Aktif</span>
                                <small class="d-block text-muted" style="font-size: 11px;">Exp: <?= formatDateTime($dev['expires_at']) ?></small>
                            <?php else: ?>
                                <span class="ll-text-warn">Kedaluwarsa</span>
                                <small class="d-block text-muted" style="font-size: 11px;"><?= formatDateTime($dev['expires_at']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <form action="<?= BASE_URL ?>/admin/devices.php" method="POST" class="d-inline reset-device-form">
                                <?= getCsrfField() ?>
                                <input type="hidden" name="action" value="reset_device">
                                <input type="hidden" name="user_id" value="<?= (int)$dev['user_id'] ?>">
                                <input type="hidden" name="reason" value="">
                                <button type="button"
                                        class="ll-action-link danger btn-reset-device"
                                        data-user-name="<?= e($dev['user_name']) ?>"
                                        data-device-name="<?= e($dev['device_name']) ?>"
                                        data-is-self="<?= $isSelfDevice ? '1' : '0' ?>">
                                    <i class="bi bi-power me-1"></i>Reset Perangkat
                                </button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="ll-table-footer">
        Menampilkan <?= count($devices) ?> perangkat terdaftar (maksimal 1 perangkat aktif per akun)
    </div>
</div>

<!-- Audit Log Reset Perangkat -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <div>
            <h2 class="ll-panel-title" style="font-size: 18px;">Audit Log Reset Perangkat</h2>
            <small style="color: var(--ll-mute);">Mencatat ID Admin, ID Pengguna, informasi perangkat yang direset, dan waktu reset.</small>
        </div>
        <span class="ll-pill ll-pill-neutral"><?= count($resetLogs) ?> catatan terbaru</span>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>Waktu Reset</th>
                    <th>Admin Pelaku</th>
                    <th>Pengguna Target</th>
                    <th>Perangkat Direset</th>
                    <th>Alasan / Keterangan</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($resetLogs)): ?>
                    <tr>
                        <td colspan="5" class="text-center py-4 text-muted">Belum ada riwayat reset perangkat.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($resetLogs as $log): ?>
                    <tr>
                        <td class="text-nowrap"><span class="small fw-semibold"><?= formatDateTime($log['reset_at']) ?></span></td>
                        <td>
                            <div class="fw-semibold small"><?= e($log['admin_name'] ?? 'Admin') ?></div>
                            <small class="text-muted">ID Admin: #<?= (int)$log['admin_id'] ?> (IP: <?= e($log['admin_ip_address'] ?? '-') ?>)</small>
                        </td>
                        <td>
                            <div class="fw-semibold small"><?= e($log['target_name'] ?? 'Pengguna') ?></div>
                            <small class="text-muted">ID User: #<?= (int)$log['user_id'] ?></small>
                        </td>
                        <td>
                            <div class="small fw-semibold"><?= e($log['reset_device_name'] ?? '-') ?></div>
                            <small class="text-muted">IP: <?= e($log['reset_ip_address'] ?? '-') ?></small>
                        </td>
                        <td><span class="small text-muted"><?= e($log['reason'] ?? '-') ?></span></td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
$extraJs = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.btn-reset-device').forEach(btn => {
        btn.addEventListener('click', () => {
            const form       = btn.closest('form');
            const userName   = btn.dataset.userName || 'pengguna ini';
            const deviceName = btn.dataset.deviceName || 'perangkat aktif';
            const isSelf     = btn.dataset.isSelf === '1';

            const extraWarn = isSelf
                ? ' Perhatian: Ini adalah perangkat Anda sendiri; Anda akan logout setelah reset.'
                : '';

            Swal.fire({
                title: 'Reset Perangkat Pengguna?',
                html: `<p class="small text-muted mb-2">Hapus sesi perangkat <strong>${deviceName}</strong> milik <strong>${userName}</strong>?${extraWarn}</p>`,
                input: 'text',
                inputLabel: 'Alasan Reset (Opsional)',
                inputPlaceholder: 'Contoh: Permintaan pengguna / perangkat hilang',
                icon: 'warning',
                showCancelButton: true,
                confirmButtonColor: '#dc2626',
                cancelButtonColor: '#64748b',
                confirmButtonText: 'Ya, Reset Perangkat',
                cancelButtonText: 'Batal'
            }).then((result) => {
                if (result.isConfirmed && form) {
                    const reasonInput = form.querySelector('input[name="reason"]');
                    if (reasonInput) {
                        reasonInput.value = (result.value || '').trim();
                    }
                    form.submit();
                }
            });
        });
    });
});
</script>
HTML;
require_once __DIR__ . '/includes/footer.php';
?>
