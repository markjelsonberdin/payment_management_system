<?php
declare(strict_types=1);
require __DIR__ . '/fixtures/payment-policy-session.php';
require_once dirname(__DIR__) . '/modules/payment/includes/PaymentStaffAuthAssurance.php';

$now = 1800000000;
$baseline = [
    'user_id' => 51, 'user_role_key' => 'cashier', 'login_at' => $now - 90,
    'last_activity' => $now - 5, 'must_change_password' => 0, 'user_kick_epoch' => 7,
];
$checks = 0;
$check = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $checks++;
};

foreach (['totp', 'passkey'] as $method) {
    foreach (['mis_admin', 'accounting_admin', 'accounting_officer', 'cashier'] as $role) {
        $session = array_replace($baseline, ['user_role_key' => $role]);
        $check(PaymentStaffAuthAssurance::stamp($session, $method, $now - 15),
            "{$role}: verified {$method} factor was recorded");
        $check(PaymentStaffAuthAssurance::verified($session, $now),
            "{$role}: server-side assurance accepted");
        PaymentStaffAuthAssurance::clear($session);
        $check(!PaymentStaffAuthAssurance::verified($session, $now),
            "{$role}: clearing assurance invalidates it");
    }
}
foreach (['password', 'email_otp', '', 'magic_link', 'TOTP'] as $method) {
    $session = $baseline;
    $check(!PaymentStaffAuthAssurance::stamp($session, $method, $now),
        "Disallowed assurance method: {$method}");
    $check(!PaymentStaffAuthAssurance::verified($session, $now),
        "No proof produced for {$method}");
}
$session = array_replace($baseline, ['pending_2fa' => ['user_id' => 51]]);
$check(!PaymentStaffAuthAssurance::stamp($session, 'passkey', $now),
    'Pending MFA prevents stamping');
$session = array_replace($baseline, ['must_change_password' => 1]);
$check(!PaymentStaffAuthAssurance::stamp($session, 'totp', $now),
    'Required password change prevents stamping');
$session = array_replace($baseline, ['user_role_key' => 'student']);
$check(!PaymentStaffAuthAssurance::stamp($session, 'passkey', $now),
    'External Student Portal is not a Payment staff role');
$session = array_replace($baseline, ['login_at' => $now + 1]);
$check(!PaymentStaffAuthAssurance::stamp($session, 'totp', $now),
    'Future login timestamp rejected');
$session = $baseline;
PaymentStaffAuthAssurance::stamp($session, 'passkey', $now - 15);
foreach ([
    ['user_id' => 52],
    ['user_role_key' => 'mis_admin'],
    ['login_at' => $now - 91],
    ['pending_2fa' => ['user_id' => 51]],
    ['must_change_password' => 1],
] as $mutation) {
    $check(!PaymentStaffAuthAssurance::verified(array_replace($session, $mutation), $now),
        'Replayed, changed, or incomplete authentication is rejected');
}
$expired = $session;
$expired['login_at'] = $now - 28800;
$expired[PaymentStaffAuthAssurance::SESSION_KEY]['login_at'] = $now - 28800;
$check(!PaymentStaffAuthAssurance::verified($expired, $now),
    'Assurance cannot exceed eight-hour session lifetime');
$future = $session;
$future[PaymentStaffAuthAssurance::SESSION_KEY]['verified_at'] = $now + 1;
$check(!PaymentStaffAuthAssurance::verified($future, $now),
    'Future verification timestamp rejected');
$forged = $session;
$forged[PaymentStaffAuthAssurance::SESSION_KEY]['method'] = 'password';
$check(!PaymentStaffAuthAssurance::verified($forged, $now),
    'Unverified password-only evidence is rejected');
$check(!PaymentStaffAuthAssurance::verified($baseline, $now),
    'No successful factor means no assurance');
echo "Payment staff MFA assurance: {$checks} assertions passed.\n";
