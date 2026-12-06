<?php
/**
 * Logout Handler (Single Active Device Aware)
 * Layar Literasi Digital Library
 */
require_once __DIR__ . '/config/app.php';

$db = getDB();
logoutCurrentDevice($db);

header("Location: " . BASE_URL . "/login.php");
exit;
