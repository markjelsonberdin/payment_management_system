<?php
declare(strict_types=1);

/**
 * Offline-only evidence gate for a future synthetic Core installer.
 * A passing check is never an authorization to connect to or modify a DB.
 */
final class PaymentCoreFixtureEvidenceGate
{
    public static function assess(array $evidence): array
    {
        $deny = static fn(string $reason): array => ['status' => 'BLOCKED', 'reason' => $reason];
        if (($evidence['host'] ?? null) !== '127.0.0.1'
            || ($evidence['database'] ?? null) !== 'sms2_core_test') {
            return $deny('TARGET_NOT_ISOLATED');
        }
        foreach (['schema_owner_reference', 'fixture_authority_reference'] as $key) {
            if (!is_string($evidence[$key] ?? null) || trim($evidence[$key]) === '') {
                return $deny('AUTHORITY_EVIDENCE_MISSING');
            }
        }
        $root = is_string($evidence['root'] ?? null) ? realpath($evidence['root']) : false;
        $file = is_string($evidence['schema_file'] ?? null) ? realpath($evidence['schema_file']) : false;
        if ($root === false || $file === false || !is_file($file)
            || !str_starts_with(strtolower($file), strtolower(rtrim($root, '\\/') . DIRECTORY_SEPARATOR))) {
            return $deny('SCHEMA_EVIDENCE_MISSING_OR_OUTSIDE_ROOT');
        }
        $expected = $evidence['schema_sha256'] ?? null;
        if (!is_string($expected) || !preg_match('/^[a-f0-9]{64}$/D', $expected)) {
            return $deny('SCHEMA_HASH_MISSING');
        }
        $actual = hash_file('sha256', $file);
        if ($actual === false || !hash_equals($expected, $actual)) {
            return $deny('SCHEMA_HASH_MISMATCH');
        }
        // This class cannot verify institutional authority or deployed schema parity.
        return ['status' => 'OFFLINE_CANDIDATE_ONLY', 'reason' => 'DB_AND_APPROVAL_VERIFICATION_REQUIRED'];
    }
}
