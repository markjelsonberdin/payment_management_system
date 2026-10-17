<?php
/**
 * SMS 2 - API Endpoint: Get Available Payment Channels
 * Purpose: Returns the dynamically available payment channels for the student,
 * based on Admin Settings, Environment (Test/Live), and PayMongo capabilities.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once __DIR__ . '/../../../../includes/authentication.php';

header('Content-Type: application/json');

// 1. Security Check
if (!isAuthenticated()) {
    echo json_encode(['success' => false, 'error' => 'Unauthorized']);
    http_response_code(401);
    exit;
}

require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/paymongo/PayMongoService.php';
require_once __DIR__ . '/../../includes/PaymentChannelService.php';

if (getCurrentUserRoleKey() !== 'student' || !userCanAccessModule('student_portal')) {
    http_response_code(403);
    echo json_encode(['success' => false, 'error' => 'STUDENT_PORTAL_ACCESS_REQUIRED']);
    exit;
}

try {
    $paymongo = new PayMongoService();
    $channelService = new PaymentChannelService($pdo);
    
    $env = $channelService->getActiveEnvironment();
    $statuses = $channelService->getChannelStatuses($paymongo, $env);
    
    $availableChannels = [];
    foreach ($statuses as $code => $data) {
        if (($env === 'live' && $code !== 'qrph') || !$data['admin_enabled']) {
            continue;
        }
        if ($env === 'test' && $data['status'] === 'TEST_ONLY_UNVERIFIED') {
            $availableChannels[] = [
                'code' => $code,
                'available' => true,
                'name' => ['card' => 'Card / Debit', 'gcash' => 'GCash', 'maya' => 'Maya', 'qrph' => 'QR Ph'][$code] ?? $code,
                'environment' => 'test',
                'test_only' => true,
                'verification_status' => 'UNVERIFIED',
            ];
        } elseif ($env === 'live' && $code === 'qrph' && $data['status'] === 'AVAILABLE') {
            $availableChannels[] = [
                'code' => $code,
                'available' => true,
                'name' => 'QR Ph',
                'environment' => 'live',
                'test_only' => false,
                'verification_status' => 'VERIFIED_ACTIVE',
            ];
        }
    }

    echo json_encode([
        'success' => true,
        'environment' => $env,
        'channels' => $availableChannels
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'error' => 'Failed to retrieve available channels.'
    ]);
    http_response_code(500);
}
