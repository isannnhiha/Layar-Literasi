<?php
/**
 * Admin Layout Header (Figma Sidebar Design)
 * Layar Literasi Digital Library
 */
require_once dirname(__DIR__, 2) . '/config/app.php';
requireAdmin();

$adminPageTitle = $pageTitle ?? 'Admin Panel';
$adminSubtitle  = $pageSubtitle ?? '';
$currentAdminFile = basename($_SERVER['PHP_SELF'] ?? 'index.php');

$activeNav = $activeAdminNav ?? match ($currentAdminFile) {
    'index.php' => 'dashboard',
    'members.php' => 'members',
    'devices.php' => 'devices',
    'books.php', 'categories.php' => 'inventaris',
    'reports.php', 'reading-activity.php' => 'reading',
    'membership.php' => 'membership',
    default => 'dashboard',
};

// Kumpulkan flash message dari helper getFlash() atau $_SESSION['flash_success'/'flash_error']
$adminAlerts = [];
$globalFlash = getFlash();
if ($globalFlash) {
    $adminAlerts[] = $globalFlash;
}
if (!empty($_SESSION['flash_success'])) {
    $adminAlerts[] = ['type' => 'success', 'message' => $_SESSION['flash_success']];
    unset($_SESSION['flash_success']);
}
if (!empty($_SESSION['flash_error'])) {
    $adminAlerts[] = ['type' => 'danger', 'message' => $_SESSION['flash_error']];
    unset($_SESSION['flash_error']);
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="csrf-token" content="<?= e(generateCsrfToken()) ?>">
    <meta name="base-url" content="<?= e(BASE_URL) ?>">
    <title><?= e($adminPageTitle) ?> - <?= APP_NAME ?></title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css">
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/sweetalert2@11/dist/sweetalert2.min.css">
    <link rel="stylesheet" href="<?= ASSETS_URL ?>/css/admin-figma.css?v=<?= @filemtime(ROOT_PATH . '/assets/css/admin-figma.css') ?: time() ?>">
    <?php if (isset($extraCss)): ?>
        <?= $extraCss ?>
    <?php endif; ?>
</head>
<body class="admin-figma-body">

<div class="ll-sidebar-backdrop" id="llSidebarBackdrop"></div>

<div class="ll-admin-shell">
    <!-- Sidebar (Figma #26344a) -->
    <aside class="ll-admin-sidebar" id="llAdminSidebar">
        <a href="<?= BASE_URL ?>/admin/index.php" class="ll-admin-brand">
           <img src="<?= ASSETS_URL ?>/images/logo.jpg" alt="Logo" style="width:34px;height:34px;object-fit:cover;border-radius:9px;">
            <div class="ll-admin-brand-text">
                Layar<br>Literasi
            </div>
        </a>

        <a href="<?= BASE_URL ?>/admin/index.php" class="ll-admin-nav-link <?= $activeNav === 'dashboard' ? 'active' : '' ?>">
            <i class="bi bi-grid-1x2-fill"></i>
            <span>Dashboard</span>
        </a>
        <a href="<?= BASE_URL ?>/admin/members.php" class="ll-admin-nav-link <?= $activeNav === 'members' ? 'active' : '' ?>">
            <i class="bi bi-people-fill"></i>
            <span>Anggota</span>
        </a>
        <a href="<?= BASE_URL ?>/admin/books.php" class="ll-admin-nav-link <?= $activeNav === 'inventaris' ? 'active' : '' ?>">
            <i class="bi bi-journal-bookmark-fill"></i>
            <span>Inventaris</span>
        </a>
        <a href="<?= BASE_URL ?>/admin/reports.php" class="ll-admin-nav-link <?= $activeNav === 'reading' ? 'active' : '' ?>">
            <i class="bi bi-bar-chart-line-fill"></i>
            <span>Aktivitas Baca</span>
        </a>
        <a href="<?= BASE_URL ?>/admin/membership.php" class="ll-admin-nav-link <?= $activeNav === 'membership' ? 'active' : '' ?>">
            <i class="bi bi-gem"></i>
            <span>Membership</span>
        </a>
        <a href="<?= BASE_URL ?>/admin/devices.php" class="ll-admin-nav-link <?= $activeNav === 'devices' ? 'active' : '' ?>">
            <i class="bi bi-laptop"></i>
            <span>Perangkat Aktif</span>
        </a>

        <div class="ll-admin-sidebar-footer">
            <a href="<?= BASE_URL ?>/admin/categories.php" class="ll-admin-nav-link subtle <?= $currentAdminFile === 'categories.php' ? 'active' : '' ?>">
                <i class="bi bi-tags"></i>
                <span>Kategori Buku</span>
            </a>
            <a href="<?= BASE_URL ?>/index.php" class="ll-admin-nav-link subtle">
                <i class="bi bi-globe2"></i>
                <span>Lihat Website</span>
            </a>
            <a href="<?= BASE_URL ?>/logout.php" class="ll-admin-nav-link subtle subtle-danger">
                <i class="bi bi-box-arrow-right"></i>
                <span>Keluar</span>
            </a>
        </div>
    </aside>

    <!-- Main Content -->
    <main class="ll-admin-main">
        <div class="ll-admin-header">
            <div class="d-flex align-items-start gap-3">
                <button type="button" class="ll-mobile-nav-btn mt-1" id="llMobileNavBtn" aria-label="Buka Menu">
                    <i class="bi bi-list fs-4"></i>
                </button>
                <div>
                    <h1 class="ll-admin-title"><?= e($adminPageTitle) ?></h1>
                    <?php if ($adminSubtitle !== ''): ?>
                        <p class="ll-admin-subtitle"><?= e($adminSubtitle) ?></p>
                    <?php endif; ?>
                </div>
            </div>

            <div class="d-flex align-items-center gap-2 flex-shrink-0">
                <?php if (!empty($adminHeaderActions)): ?>
                    <?= $adminHeaderActions ?>
                <?php endif; ?>
                <span class="ll-role-badge">ADMIN / OWNER</span>
            </div>
        </div>

        <?php foreach ($adminAlerts as $al): ?>
            <div class="alert alert-<?= e($al['type']) ?> alert-dismissible fade show rounded-4 border-0 shadow-sm mb-0" role="alert">
                <i class="bi <?= $al['type'] === 'success' ? 'bi-check-circle-fill' : ($al['type'] === 'danger' ? 'bi-exclamation-octagon-fill' : 'bi-info-circle-fill') ?> me-2"></i>
                <?= e($al['message']) ?>
                <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Tutup"></button>
            </div>
        <?php endforeach; ?>
