<?php
/**
 * SMS 2 - Logout
 */
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !csrfVerify()) {
    header('Location: ' . BASE_URL . (isAuthenticated() ? '/dashboard/index.php' : '/login/login.php'));
    exit;
}

logout();

require_once ROOT_PATH . '/includes/module-controls.php';
if (function_exists('smsIsSystemInMaintenance') && smsIsSystemInMaintenance()) {
    header('Location: ' . BASE_URL . '/account/maintenance.php');
    exit;
}

header('Location: ' . BASE_URL . '/login/login.php');
exit;
