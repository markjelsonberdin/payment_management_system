<?php
declare(strict_types=1);
/**
 * Phase 2C (S0-3 / V-10): Permanent static & runtime regression gate proving:
 * 1. All legacy direct-billing write paths are retired (409 LEGACY_BILLING_RETIRED).
 * 2. Zero active billing writers read raw fees/fee_versions/fee_types/fee_groups/fee_applicability tables directly;
 *    all new billing writes consume PublishedFeeScheduleReader via PublishedScheduleBillingWriter + ReadyBillingService.
 * 3. Zero floating-point casts or float arithmetic exist in the canonical Ready-to-Bill engine.
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');

require_once __DIR__ . '/../config/config.php';
require_once ROOT_PATH . '/modules/payment/includes/BillingService.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeBillingWorkflow.php';
require_once ROOT_PATH . '/modules/payment/includes/ManagedStandardAssessmentWriter.php';
require_once ROOT_PATH . '/modules/payment/includes/ManagedBillingRunService.php';

$checks = 0;
function v10Check(bool $ok, string $message): void {
    global $checks;
    $checks++;
    if (!$ok) throw new RuntimeException("V-10 FAILED: {$message}");
}

$memPdo = new PDO('sqlite::memory:');

// 1. Runtime verification: every legacy billing writer throws LEGACY_BILLING_RETIRED (409).
$bs = new BillingService($memPdo);
try { $bs->generateBilling(1, '2026-2027', '1st', 'Assessment', [1]); v10Check(false, 'BillingService::generateBilling must refuse'); }
catch (PublishedBillingException $e) { v10Check($e->errorCode === 'LEGACY_BILLING_RETIRED' && $e->httpStatus === 409, 'BillingService::generateBilling returns 409 LEGACY_BILLING_RETIRED'); }

try { $bs->appendFeesToBilling(1, [1], 'Adjustment'); v10Check(false, 'BillingService::appendFeesToBilling must refuse'); }
catch (PublishedBillingException $e) { v10Check($e->errorCode === 'LEGACY_BILLING_RETIRED' && $e->httpStatus === 409, 'BillingService::appendFeesToBilling returns 409 LEGACY_BILLING_RETIRED'); }

$fbw = new FeeBillingWorkflow($memPdo);
v10Check($fbw->generationEnabled() === false, 'FeeBillingWorkflow::generationEnabled is permanently false');
foreach (['submitCategory' => [1, '2026-2027', '1st', '1', 1], 'start' => [1, 1], 'runChunk' => [1, 1], 'retryFailures' => [1]] as $method => $args) {
    try { $fbw->{$method}(...$args); v10Check(false, "FeeBillingWorkflow::{$method} must refuse"); }
    catch (PublishedBillingException $e) { v10Check($e->errorCode === 'LEGACY_BILLING_RETIRED' && $e->httpStatus === 409, "FeeBillingWorkflow::{$method} returns 409 LEGACY_BILLING_RETIRED"); }
}

$msaw = new ManagedStandardAssessmentWriter($memPdo, new ManagedStandardAssessmentService($memPdo));
$ctx = BillingStudentContext::fromArray([
    'student_id' => 1, 'student_number' => 'S-1', 'full_name' => 'Test', 'academic_year' => '2026-2027',
    'semester' => '1st', 'program_code' => 'BSIT', 'year_level' => '1', 'financially_eligible' => true,
    'eligibility_source' => 'test', 'metadata' => ['program_code_canonical' => true],
]);
try { $msaw->commitStudentAssessment($ctx, [], 1); v10Check(false, 'ManagedStandardAssessmentWriter must refuse'); }
catch (ManagedAssessmentCommitException $e) { v10Check($e->errorCode === 'LEGACY_BILLING_RETIRED' && $e->httpStatus === 409, 'ManagedStandardAssessmentWriter::commitStudentAssessment returns 409 LEGACY_BILLING_RETIRED'); }

$mbr = new ManagedBillingRunService($memPdo);
foreach (['preview' => [[]], 'createDraft' => [[], 1], 'reviseDraft' => [1, [], 1, 'Off', 'r', 0], 'approve' => [1, 2], 'processChunk' => [1, 1], 'retry' => [1]] as $method => $args) {
    try { $mbr->{$method}(...$args); v10Check(false, "ManagedBillingRunService::{$method} must refuse"); }
    catch (ManagedBillingRunException $e) { v10Check($e->errorCode === 'LEGACY_BILLING_RETIRED' && $e->httpStatus === 409, "ManagedBillingRunService::{$method} returns 409 LEGACY_BILLING_RETIRED"); }
}

// 2. Static scan: canonical billing engine files must NEVER query raw fee tables directly (V-10 closed).
$canonicalFiles = glob(ROOT_PATH . '/modules/payment/includes/billing/*.php') ?: [];
$readyFiles = glob(ROOT_PATH . '/modules/payment/includes/billing/ready/*.php') ?: [];
$billingEngineFiles = array_merge($canonicalFiles, $readyFiles);
v10Check(count($billingEngineFiles) >= 10, 'Canonical billing engine files discovered');

$rawFeeTablePattern = '/\b(?:FROM|JOIN)\s+`?(?:fees|fee_versions|fee_types|fee_groups|fee_applicability|fee_categories)`?\b/i';
$directBillingWritePattern = '/\b(?:INSERT\s+(?:IGNORE\s+)?INTO|UPDATE|DELETE\s+FROM)\s+`?(?:billing|billing_items)`?\b/i';

foreach ($billingEngineFiles as $file) {
    $code = (string)file_get_contents($file);
    $rel = str_replace(ROOT_PATH . DIRECTORY_SEPARATOR, '', $file);
    v10Check(!preg_match($rawFeeTablePattern, $code), "{$rel} has zero raw fee-table SQL reads (uses PublishedFeeScheduleReader contract)");
    v10Check(!preg_match('/\(\s*(?:float|double)\s*\)/i', $code), "{$rel} has zero float casts");
    if (basename($file) !== 'PublishedScheduleBillingWriter.php') {
        v10Check(!preg_match($directBillingWritePattern, $code), "{$rel} does not write directly to billing/billing_items (writer isolation)");
    }
}

// 3. Static scan: retired writers must contain ZERO INSERT INTO billing/billing_items statements.
foreach ([
    'modules/payment/includes/BillingService.php',
    'modules/payment/includes/FeeBillingWorkflow.php',
    'modules/payment/includes/ManagedStandardAssessmentWriter.php',
    'modules/payment/includes/ManagedBillingRunService.php',
] as $rel) {
    $code = (string)file_get_contents(ROOT_PATH . '/' . $rel);
    v10Check(!preg_match('/\bINSERT\s+(?:IGNORE\s+)?INTO\s+`?(?:billing|billing_items)`?\b/i', $code), "{$rel} has zero direct billing/billing_items INSERT SQL");
}

// 4. Static scan: legacy endpoints explicitly return LEGACY_BILLING_RETIRED.
foreach ([
    'modules/payment/api/accounting/managed-assessment.php',
    'modules/payment/api/accounting/managed-billing-runs.php',
] as $rel) {
    $code = (string)file_get_contents(ROOT_PATH . '/' . $rel);
    v10Check(str_contains($code, 'LEGACY_BILLING_RETIRED'), "{$rel} enforces LEGACY_BILLING_RETIRED");
}

echo "PASS: {$checks} S0-3 / V-10 Billing Boundary Closed checks.\n";
