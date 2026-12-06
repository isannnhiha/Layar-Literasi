<?php
/**
 * Admin Member Management (Figma: Anggota)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__) . '/config/app.php';
requireAdmin();

$db = getDB();

// Pastikan kolom status & phone tersedia di tabel users
$userCols = $db->query("SHOW COLUMNS FROM users")->fetchAll(PDO::FETCH_COLUMN);
if (!in_array('status', $userCols, true)) {
    $db->exec("ALTER TABLE users ADD COLUMN status VARCHAR(20) NOT NULL DEFAULT 'active'");
    $userCols[] = 'status';
} else {
    // Pastikan enum/kolom status mendukung 'inactive'
    try {
        $colInfo = $db->query("SHOW COLUMNS FROM users LIKE 'status'")->fetch();
        if ($colInfo && str_contains(strtolower((string)$colInfo['Type']), 'enum') && !str_contains(strtolower((string)$colInfo['Type']), 'inactive')) {
            $db->exec("ALTER TABLE users MODIFY COLUMN status ENUM('active', 'inactive', 'suspended') NOT NULL DEFAULT 'active'");
        }
    } catch (Throwable $e) {
        // Abaikan jika gagal
    }
}
if (!in_array('phone', $userCols, true)) {
    $db->exec("ALTER TABLE users ADD COLUMN phone VARCHAR(20) NULL");
    $userCols[] = 'phone';
}

$hasMembershipIdCol = in_array('membership_id', $userCols, true);
$hasTierCol         = in_array('membership_tier', $userCols, true);
$hasExpiresCol      = in_array('membership_expires_at', $userCols, true);

// Ambil daftar paket dari tabel memberships
$plansList = [];
try {
    $plansList = $db->query("SELECT * FROM memberships ORDER BY price ASC, id ASC")->fetchAll();
} catch (Throwable $e) {
    $plansList = [];
}
$plansById = [];
foreach ($plansList as $p) {
    $plansById[(int)$p['id']] = $p;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrfOrDie();
    $action = $_POST['action'] ?? '';

    try {
        if ($action === 'create') {
            $name         = trim($_POST['name'] ?? '');
            $email        = trim($_POST['email'] ?? '');
            $phone        = trim($_POST['phone'] ?? '');
            $password     = $_POST['password'] ?? '';
            $membershipId = (int)($_POST['membership_id'] ?? 1);
            $expiresAt    = trim($_POST['membership_expires_at'] ?? '');
            $status       = in_array($_POST['status'] ?? '', ['active', 'inactive', 'suspended'], true) ? $_POST['status'] : 'active';

            if ($name === '' || $email === '' || strlen($password) < 6) {
                throw new RuntimeException('Nama, email valid, dan password minimal 6 karakter wajib diisi.');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Format email tidak valid.');
            }

            $stmtCheck = $db->prepare("SELECT COUNT(*) FROM users WHERE email = ?");
            $stmtCheck->execute([$email]);
            if ((int)$stmtCheck->fetchColumn() > 0) {
                throw new RuntimeException('Email tersebut sudah terdaftar.');
            }

            $selectedPlan = $plansById[$membershipId] ?? reset($plansById);
            $planSlug     = strtolower(trim((string)($selectedPlan['slug'] ?? 'reguler')));
            $durationDays = max(1, (int)($selectedPlan['duration_days'] ?? 30));

            if ($expiresAt === '' && $planSlug !== 'reguler' && $planSlug !== 'free') {
                $expiresAt = date('Y-m-d', strtotime("+{$durationDays} days"));
            }

            $data = [
                'name'     => $name,
                'email'    => $email,
                'phone'    => $phone !== '' ? $phone : null,
                'password' => password_hash($password, PASSWORD_DEFAULT),
                'role'     => 'member',
                'status'   => $status,
            ];
            if ($hasMembershipIdCol && $selectedPlan) {
                $data['membership_id'] = (int)$selectedPlan['id'];
            }
            if ($hasTierCol) {
                $data['membership_tier'] = $planSlug;
            }
            if ($hasExpiresCol) {
                $data['membership_expires_at'] = $expiresAt !== '' ? $expiresAt : null;
            }
            if (in_array('email_verified_at', $userCols, true)) {
                $data['email_verified_at'] = date('Y-m-d H:i:s');
            }

            $fields = array_keys($data);
            $placeholders = array_fill(0, count($fields), '?');
            $db->prepare("INSERT INTO users (" . implode(', ', $fields) . ") VALUES (" . implode(', ', $placeholders) . ")")->execute(array_values($data));

            $_SESSION['flash_success'] = 'Anggota baru "' . $name . '" berhasil ditambahkan!';
        } elseif ($action === 'update') {
            $id           = (int)($_POST['user_id'] ?? 0);
            $name         = trim($_POST['name'] ?? '');
            $email        = trim($_POST['email'] ?? '');
            $phone        = trim($_POST['phone'] ?? '');
            $newPassword  = $_POST['password'] ?? '';
            $membershipId = (int)($_POST['membership_id'] ?? 0);
            $expiresAt    = trim($_POST['membership_expires_at'] ?? '');
            $status       = in_array($_POST['status'] ?? '', ['active', 'inactive', 'suspended'], true) ? $_POST['status'] : 'active';

            if ($id <= 0 || $name === '' || $email === '') {
                throw new RuntimeException('Data anggota tidak lengkap.');
            }
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Format email tidak valid.');
            }

            $stmtEmail = $db->prepare("SELECT COUNT(*) FROM users WHERE email = ? AND id != ?");
            $stmtEmail->execute([$email, $id]);
            if ((int)$stmtEmail->fetchColumn() > 0) {
                throw new RuntimeException('Email sudah digunakan akun lain.');
            }

            $updates = ['name = ?', 'email = ?', 'phone = ?', 'status = ?'];
            $params  = [$name, $email, $phone !== '' ? $phone : null, $status];

            if ($membershipId > 0 && isset($plansById[$membershipId])) {
                $pl = $plansById[$membershipId];
                $plSlug = strtolower(trim((string)$pl['slug']));
                if ($hasMembershipIdCol) {
                    $updates[] = 'membership_id = ?';
                    $params[]  = $membershipId;
                }
                if ($hasTierCol) {
                    $updates[] = 'membership_tier = ?';
                    $params[]  = $plSlug;
                }
                if ($hasExpiresCol) {
                    if ($expiresAt === '' && $plSlug !== 'reguler' && $plSlug !== 'free') {
                        $dur = max(1, (int)($pl['duration_days'] ?? 30));
                        $expiresAt = date('Y-m-d', strtotime("+{$dur} days"));
                    } elseif ($plSlug === 'reguler' || $plSlug === 'free') {
                        $expiresAt = '';
                    }
                    $updates[] = 'membership_expires_at = ?';
                    $params[]  = $expiresAt !== '' ? $expiresAt : null;
                }
            } elseif ($hasExpiresCol) {
                $updates[] = 'membership_expires_at = ?';
                $params[]  = $expiresAt !== '' ? $expiresAt : null;
            }

            if ($newPassword !== '') {
                if (strlen($newPassword) < 6) {
                    throw new RuntimeException('Password baru minimal 6 karakter.');
                }
                $updates[] = 'password = ?';
                $params[]  = password_hash($newPassword, PASSWORD_DEFAULT);
            }

            $params[] = $id;
            $db->prepare("UPDATE users SET " . implode(', ', $updates) . " WHERE id = ? AND role = 'member'")->execute($params);

            $_SESSION['flash_success'] = 'Data anggota "' . $name . '" berhasil diperbarui!';
        } elseif ($action === 'toggle_status') {
            $id = (int)($_POST['user_id'] ?? 0);
            if ($id > 0) {
                $stmtCur = $db->prepare("SELECT status FROM users WHERE id = ? AND role = 'member'");
                $stmtCur->execute([$id]);
                $curStatus = $stmtCur->fetchColumn();
                if ($curStatus !== false) {
                    $nextStatus = ($curStatus === 'active') ? 'inactive' : 'active';
                    $db->prepare("UPDATE users SET status = ? WHERE id = ? AND role = 'member'")->execute([$nextStatus, $id]);
                    if ($nextStatus !== 'active') {
                        ensureDeviceSecurityTables($db);
                        $db->prepare("DELETE FROM user_devices WHERE user_id = ?")->execute([$id]);
                    }
                    $_SESSION['flash_success'] = 'Status anggota diubah menjadi ' . ($nextStatus === 'active' ? 'Aktif' : 'Nonaktif') . '.';
                }
            }
        } elseif ($action === 'delete') {
            $id = (int)($_POST['user_id'] ?? 0);
            if ($id > 0) {
                try {
                    $stmtLoan = $db->prepare("SELECT COUNT(*) FROM borrowings WHERE user_id = ? AND status IN ('borrowed', 'overdue')");
                    $stmtLoan->execute([$id]);
                    if ((int)$stmtLoan->fetchColumn() > 0) {
                        throw new RuntimeException('Anggota tidak bisa dihapus karena masih memiliki peminjaman aktif.');
                    }
                } catch (Throwable $e) {
                    if (str_contains($e->getMessage(), 'peminjaman aktif')) throw $e;
                }
                $db->prepare("DELETE FROM users WHERE id = ? AND role = 'member'")->execute([$id]);
                $_SESSION['flash_success'] = 'Data anggota berhasil dihapus.';
            }
        }
    } catch (Throwable $e) {
        $_SESSION['flash_error'] = $e->getMessage();
    }

    header('Location: ' . BASE_URL . '/admin/members.php');
    exit;
}

// Hitung KPI Anggota (keseluruhan)
$allRawMembers = $db->query("
    SELECT u.id, u.status, u.membership_id, u.membership_expires_at, m.slug AS plan_slug, m.name AS plan_name
    FROM users u
    LEFT JOIN memberships m ON u.membership_id = m.id
    WHERE u.role = 'member'
")->fetchAll();

$totalAnggota    = count($allRawMembers);
$anggotaVip      = 0;
$anggotaReguler  = 0;
$anggotaNonaktif = 0;

foreach ($allRawMembers as $rm) {
    $st = strtolower(trim((string)($rm['status'] ?? 'active')));
    if ($st !== 'active') {
        $anggotaNonaktif++;
    }
    $slug = strtolower(trim((string)($rm['plan_slug'] ?? 'reguler')));
    if ($slug === 'vip') {
        $anggotaVip++;
    } else {
        $anggotaReguler++;
    }
}

// Parameter Filter
$search       = trim($_GET['q'] ?? '');
$tierFilter   = strtolower(trim($_GET['tier'] ?? ''));
$statusFilter = strtolower(trim($_GET['status'] ?? ''));

$where  = ["u.role = 'member'"];
$params = [];

if ($search !== '') {
    if (preg_match('/^A-0*(\d+)$/i', $search, $mId)) {
        $where[] = "(u.id = ? OR u.name LIKE ? OR u.email LIKE ?)";
        $params[] = (int)$mId[1];
        $params[] = "%$search%";
        $params[] = "%$search%";
    } else {
        $where[] = "(u.name LIKE ? OR u.email LIKE ?)";
        $params[] = "%$search%";
        $params[] = "%$search%";
    }
}
if (in_array($statusFilter, ['active', 'inactive', 'suspended'], true)) {
    $where[] = "LOWER(COALESCE(u.status, 'active')) = ?";
    $params[] = $statusFilter;
}
if (in_array($tierFilter, ['reguler', 'vip'], true)) {
    if ($tierFilter === 'vip') {
        $where[] = "LOWER(COALESCE(m.slug, 'reguler')) = 'vip'";
    } else {
        $where[] = "LOWER(COALESCE(m.slug, 'reguler')) != 'vip'";
    }
}

$stmtList = $db->prepare("
    SELECT u.*, m.name AS plan_name, m.slug AS plan_slug,
           (SELECT COUNT(*) FROM reading_progress rp WHERE rp.user_id = u.id) AS books_read_count
    FROM users u
    LEFT JOIN memberships m ON u.membership_id = m.id
    WHERE " . implode(' AND ', $where) . "
    ORDER BY u.id ASC
");
$stmtList->execute($params);
$members = $stmtList->fetchAll();

$pageTitle = "Anggota";
$pageSubtitle = "Kelola data anggota dan status keanggotaan perpustakaan.";
$activeAdminNav = "members";
require_once __DIR__ . '/includes/header.php';
?>

<!-- 4 Kartu KPI (Sesuai Figma Anggota) -->
<div class="ll-kpi-grid">
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($totalAnggota, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Total Anggota</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value"><?= number_format($anggotaReguler, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Anggota Reguler</div>
    </div>
    <div class="ll-kpi-card">
        <div class="ll-kpi-value is-blue"><?= number_format($anggotaVip, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Anggota VIP</div>
    </div>
    <div class="ll-kpi-card is-orange-outline">
        <div class="ll-kpi-value is-brown"><?= number_format($anggotaNonaktif, 0, ',', '.') ?></div>
        <div class="ll-kpi-label">Anggota Nonaktif</div>
    </div>
</div>

<!-- Daftar Anggota -->
<div class="ll-panel">
    <div class="ll-panel-header">
        <h2 class="ll-panel-title">Daftar Anggota</h2>

        <div class="d-flex flex-wrap align-items-center gap-2">
            <form action="<?= BASE_URL ?>/admin/members.php" method="GET" class="d-flex flex-wrap align-items-center gap-2">
                <input type="text" name="q" class="ll-search-input" placeholder="Cari nama atau ID anggota..." value="<?= e($search) ?>">
                <select name="tier" class="ll-select-input" onchange="this.form.submit()">
                    <option value="">Semua Paket</option>
                    <option value="reguler" <?= $tierFilter === 'reguler' ? 'selected' : '' ?>>Reguler</option>
                    <option value="vip" <?= $tierFilter === 'vip' ? 'selected' : '' ?>>VIP</option>
                </select>
                <select name="status" class="ll-select-input" onchange="this.form.submit()">
                    <option value="">Semua Status</option>
                    <option value="active" <?= $statusFilter === 'active' ? 'selected' : '' ?>>Aktif</option>
                    <option value="inactive" <?= $statusFilter === 'inactive' ? 'selected' : '' ?>>Nonaktif</option>
                    <option value="suspended" <?= $statusFilter === 'suspended' ? 'selected' : '' ?>>Suspended</option>
                </select>
                <?php if ($search !== '' || $tierFilter !== '' || $statusFilter !== ''): ?>
                    <a href="<?= BASE_URL ?>/admin/members.php" class="ll-btn-soft">Reset</a>
                <?php endif; ?>
            </form>

            <button type="button" class="ll-btn-blue" data-bs-toggle="modal" data-bs-target="#modalAddMember">
                <i class="bi bi-plus-lg"></i> Tambah Anggota
            </button>
        </div>
    </div>

    <div class="table-responsive">
        <table class="ll-table">
            <thead>
                <tr>
                    <th>ID Anggota</th>
                    <th>Nama</th>
                    <th>Email</th>
                    <th>Membership</th>
                    <th>Buku Dibaca</th>
                    <th>Status</th>
                    <th class="text-end">Aksi</th>
                </tr>
            </thead>
            <tbody>
                <?php if (empty($members)): ?>
                    <tr>
                        <td colspan="7" class="text-center py-5 text-muted">Tidak ada anggota yang sesuai dengan filter.</td>
                    </tr>
                <?php else: ?>
                    <?php foreach ($members as $m):
                        $memberCode = sprintf('A-%03d', (int)$m['id']);
                        $planSlug   = strtolower(trim((string)($m['plan_slug'] ?? 'reguler')));
                        $planLabel  = $m['plan_name'] ?? ($planSlug === 'vip' ? 'VIP' : 'Reguler');
                        $isVip      = ($planSlug === 'vip');
                        $mStatus    = strtolower(trim((string)($m['status'] ?? 'active')));
                        $booksRead  = (int)($m['books_read_count'] ?? 0);
                    ?>
                    <tr>
                        <td><?= e($memberCode) ?></td>
                        <td class="fw-bold"><?= e($m['name']) ?></td>
                        <td><?= e($m['email']) ?></td>
                        <td>
                            <span class="<?= $isVip ? 'll-text-warn' : '' ?>">
                                <?= e($planLabel) ?>
                            </span>
                            <?php if ($isVip && !empty($m['membership_expires_at'])): ?>
                                <small class="d-block" style="color: var(--ll-mute); font-size: 11px;">s/d <?= formatDate($m['membership_expires_at']) ?></small>
                            <?php endif; ?>
                        </td>
                        <td><?= $booksRead ?> buku</td>
                        <td>
                            <?php if ($mStatus === 'active'): ?>
                                <span class="ll-text-ok">Aktif</span>
                            <?php elseif ($mStatus === 'suspended'): ?>
                                <span class="text-danger fw-semibold">Suspended</span>
                            <?php else: ?>
                                <span class="ll-text-warn">Nonaktif</span>
                            <?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <button type="button"
                                    class="ll-action-link btn-edit-member"
                                    data-bs-toggle="modal"
                                    data-bs-target="#modalEditMember"
                                    data-id="<?= (int)$m['id'] ?>"
                                    data-code="<?= e($memberCode) ?>"
                                    data-name="<?= e($m['name']) ?>"
                                    data-email="<?= e($m['email']) ?>"
                                    data-phone="<?= e($m['phone'] ?? '') ?>"
                                    data-membership-id="<?= (int)($m['membership_id'] ?? 1) ?>"
                                    data-expires="<?= e($m['membership_expires_at'] ?? '') ?>"
                                    data-status="<?= e($mStatus) ?>">
                                Detail
                            </button>

                            <form action="<?= BASE_URL ?>/admin/members.php" method="POST" class="d-inline">
                                <?= getCsrfField() ?>
                                <input type="hidden" name="action" value="toggle_status">
                                <input type="hidden" name="user_id" value="<?= (int)$m['id'] ?>">
                                <button type="submit" class="ll-action-link" title="Aktifkan/Nonaktifkan"><?= $mStatus === 'active' ? 'Nonaktifkan' : 'Aktifkan' ?></button>
                            </form>

                            <form action="<?= BASE_URL ?>/admin/members.php" method="POST" class="d-inline">
                                <?= getCsrfField() ?>
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="user_id" value="<?= (int)$m['id'] ?>">
                                <button type="button" class="ll-action-link danger btn-confirm-delete" data-name="<?= e($m['name']) ?>">Hapus</button>
                            </form>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="ll-table-footer">
        Menampilkan <?= count($members) ?> anggota dari <?= number_format($totalAnggota, 0, ',', '.') ?> anggota
    </div>
</div>

<!-- MODAL TAMBAH ANGGOTA -->
<div class="modal fade" id="modalAddMember" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= BASE_URL ?>/admin/members.php" method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="create">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold">Tambah Anggota Baru</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Nama Lengkap <span class="text-danger">*</span></label>
                    <input type="text" name="name" class="form-control" required>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-7">
                        <label class="form-label small fw-semibold">Email <span class="text-danger">*</span></label>
                        <input type="email" name="email" class="form-control" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold">No. WhatsApp / HP</label>
                        <input type="tel" name="phone" class="form-control" placeholder="08xxxxxxxxxx">
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Password Awal (min. 6 karakter) <span class="text-danger">*</span></label>
                    <input type="password" name="password" class="form-control" minlength="6" required>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Paket Membership</label>
                        <select name="membership_id" class="form-select">
                            <?php foreach ($plansList as $pl): ?>
                                <option value="<?= (int)$pl['id'] ?>">
                                    <?= e($pl['name']) ?> (<?= (float)$pl['price'] <= 0 ? 'Gratis' : formatRupiah($pl['price']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Status Akun</label>
                        <select name="status" class="form-select">
                            <option value="active">Aktif</option>
                            <option value="inactive">Nonaktif</option>
                        </select>
                    </div>
                </div>
                <div class="mb-0">
                    <label class="form-label small fw-semibold">Berlaku Sampai <span class="text-muted fw-normal">(opsional untuk VIP)</span></label>
                    <input type="date" name="membership_expires_at" class="form-control">
                </div>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Anggota</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL DETAIL & EDIT ANGGOTA -->
<div class="modal fade" id="modalEditMember" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form action="<?= BASE_URL ?>/admin/members.php" method="POST" class="modal-content border-0 shadow-lg rounded-4">
            <?= getCsrfField() ?>
            <input type="hidden" name="action" value="update">
            <input type="hidden" name="user_id" id="editMemberId">

            <div class="modal-header border-bottom px-4 py-3">
                <h5 class="modal-title fw-bold">Detail & Edit Anggota <span id="editMemberCodeLabel" class="text-primary"></span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body p-4">
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Nama Lengkap <span class="text-danger">*</span></label>
                    <input type="text" name="name" id="editMemberName" class="form-control" required>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-7">
                        <label class="form-label small fw-semibold">Email <span class="text-danger">*</span></label>
                        <input type="email" name="email" id="editMemberEmail" class="form-control" required>
                    </div>
                    <div class="col-md-5">
                        <label class="form-label small fw-semibold">No. WhatsApp / HP</label>
                        <input type="tel" name="phone" id="editMemberPhone" class="form-control">
                    </div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Paket Membership</label>
                        <select name="membership_id" id="editMemberPlan" class="form-select">
                            <?php foreach ($plansList as $pl): ?>
                                <option value="<?= (int)$pl['id'] ?>">
                                    <?= e($pl['name']) ?> (<?= (float)$pl['price'] <= 0 ? 'Gratis' : formatRupiah($pl['price']) ?>)
                                </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-6">
                        <label class="form-label small fw-semibold">Status Akun</label>
                        <select name="status" id="editMemberStatus" class="form-select">
                            <option value="active">Aktif</option>
                            <option value="inactive">Nonaktif</option>
                            <option value="suspended">Suspended</option>
                        </select>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label small fw-semibold">Berlaku Sampai <span class="text-muted fw-normal">(kosongkan untuk Reguler)</span></label>
                    <input type="date" name="membership_expires_at" id="editMemberExpires" class="form-control">
                </div>
                <div class="mb-0">
                    <label class="form-label small fw-semibold">Reset Password <span class="text-muted fw-normal">(Opsional)</span></label>
                    <input type="password" name="password" class="form-control" minlength="6" placeholder="Kosongkan jika tidak mengubah password">
                </div>
            </div>

            <div class="modal-footer border-top px-4 py-3">
                <button type="button" class="ll-btn-soft" data-bs-dismiss="modal">Batal</button>
                <button type="submit" class="ll-btn-blue">Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<?php
$extraJs = <<<'HTML'
<script>
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.btn-edit-member').forEach(btn => {
        btn.addEventListener('click', () => {
            document.getElementById('editMemberId').value           = btn.dataset.id;
            document.getElementById('editMemberCodeLabel').textContent = btn.dataset.code;
            document.getElementById('editMemberName').value         = btn.dataset.name;
            document.getElementById('editMemberEmail').value        = btn.dataset.email;
            document.getElementById('editMemberPhone').value        = btn.dataset.phone || '';
            document.getElementById('editMemberPlan').value         = btn.dataset.membershipId || '1';
            document.getElementById('editMemberExpires').value      = btn.dataset.expires || '';
            document.getElementById('editMemberStatus').value       = btn.dataset.status || 'active';
        });
    });
});
</script>
HTML;
require_once __DIR__ . '/includes/footer.php';
?>
