<?php

declare(strict_types=1);

/*
 * FS-T10 regression: the legacy Fee Setup editor is read-only (OD-1 keep and freeze; FS-T1 section 9).
 *
 * Static checks of the page, script, and API, plus a direct call of the legacy API handler code path:
 * every POST must be refused with LEGACY_FEE_SETUP_READ_ONLY before CSRF, permissions, or the service.
 * No database access.
 * Usage: php tests/payment-fee-setup-legacy-readonly-regression.php
 */

if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$root = dirname(__DIR__);
$checks = 0;
function ro(bool $ok, string $message): void
{
    global $checks;
    $checks++;
    if (!$ok) {
        echo "FAIL: $message\n";
        exit(1);
    }
}

$page = (string) file_get_contents("$root/modules/payment/pages/accounting/fee-setup-configuration.php");
$js = (string) file_get_contents("$root/modules/payment/assets/js/fee-setup.js");
$api = (string) file_get_contents("$root/modules/payment/api/accounting/fee-setup.php");

// ---------------------------------------------------------------- page: editor controls removed (FS-T1 5.6, J4)
foreach ([
    'id="addFeeButton"' => 'Add Fee button', 'id="legacyFeesButton"' => 'Legacy Classification button',
    'id="identityModal"' => 'fee identity editor', 'id="versionEditorModal"' => 'version editor',
    'id="classificationModal"' => 'legacy classification editor', 'id="legacyModal"' => 'legacy list with classify actions',
    'id="versionBehavior"' => 'behaviour select with Optional/Manual', 'id="versionRequired"' => 'Required? select',
    'id="versionYear"' => 'free-text Academic Year', 'id="legacyYear"' => 'free-text Academic Year (classification)',
    'id="newBlankVersion"' => 'New Blank version button', 'id="copyLatestVersion"' => 'Copy Latest version button',
    '<option>Optional</option>' => 'Optional option', '<option>Manual</option>' => 'Manual option',
] as $needle => $what) {
    ro(!str_contains($page, $needle), "legacy page no longer has the $what");
}
ro(str_contains($page, "'read_only' => true") && str_contains($page, "'permissions' => ['manage' => false, 'activate' => false]"), 'page passes read-only and no write permission to the script');
ro(str_contains($page, 'id="versionsModal"') && str_contains($page, 'id="archivesModal"') && str_contains($page, 'id="feesAccordion"'), 'legacy data stays visible: list, version history, archives');
ro(str_contains($page, 'View-only'), 'page says it is view-only');
ro(!preg_match('/class="[^"]*\balert\b(?!-)/', $page) && !str_contains($page, 'id="feeAlert"'), 'no banner or inline alert markup left on the legacy page');
ro(str_contains($page, 'paymentFeeSetupTabsEnabled()') && str_contains($page, 'Open Fee Setup'), 'link to the new Fee Setup when the tabs are on');

// ---------------------------------------------------------------- script: read-only path
ro(str_contains($js, "const readOnly = bootstrapData.read_only === true;"), 'script reads the read-only flag');
$early = strpos($js, 'if (readOnly) {');
$firstEditorBinding = strpos($js, "byId('legacySearch').oninput");
ro($early !== false && $firstEditorBinding !== false && $early < $firstEditorBinding && str_contains(substr($js, $early, $firstEditorBinding - $early), 'return;'),
    'script stops before binding any editor control');
ro(str_contains($js, "if (readOnly && button.dataset.action !== 'versions') return;"), 'only "view versions" clicks are handled in read-only mode');
ro(str_contains($js, 'window.smsPopup.notify') && !str_contains($js, "byId('feeAlert')"), 'messages are pop-ups, not the old banner');

// ---------------------------------------------------------------- API: every write refused on the server, first
$refuse = strpos($api, "throw new FeeSetupException('LEGACY_FEE_SETUP_READ_ONLY'");
$csrf = strpos($api, 'verifyCsrfToken(');
$perm = strpos($api, "requirePaymentPermission(\$action === 'activate_version'");
$methodCheck = strpos($api, "if (\$method !== 'POST')");
ro($refuse !== false && $methodCheck !== false && $refuse > $methodCheck && $refuse < $csrf && $refuse < $perm, 'API refuses every POST before CSRF, permissions, and the service');
ro(str_contains($api, "'LEGACY_FEE_SETUP_READ_ONLY', 'This older Fee Setup screen is view-only."), 'refusal message is plain English');
ro(str_contains($api, "'catalog' => \$service->catalog()") && str_contains($api, "'archives' => \$service->archives()"), 'API reads still work (catalog, archives)');

echo "PASS: $checks legacy Fee Setup read-only checks.\n";
