<?php
/**
 * Personal /security page.
 * Super Admin → Account Settings (Login Security).
 * Staff/student → their module Security Settings.
 */
require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
requireAuth();

$role = getCurrentUserRoleKey();
$map = [
    'finance' => 'payment',
    'student' => 'student_portal',
];
$mod = $map[$role] ?? 'dashboard';
if ($mod === 'dashboard') {
    header('Location: ' . BASE_URL . '/dashboard/index.php');
} else {
    header('Location: ' . BASE_URL . '/account/module-security.php?module=' . urlencode($mod) . '&tab=logs');
}
exit;
