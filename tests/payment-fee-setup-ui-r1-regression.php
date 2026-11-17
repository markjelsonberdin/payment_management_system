<?php
declare(strict_types=1);
/*
 * FS-UI-R1 PART 1 regression (static, no database): design system tokens and classes, the page shell,
 * and the common dialog anatomy of the new Fee Setup page. Spec: docs/payment-rebuild/04-ui/FS-UI-R1_SPEC.md.
 * Tab contents (PART 2) and the dialog bodies, drawers and states (PART 3) are checked by later parts.
 */
if (PHP_SAPI !== 'cli') throw new RuntimeException('CLI only');
$root = dirname(__DIR__);
$read = static fn(string $file): string => str_replace("\r\n", "\n", (string) file_get_contents($root . '/' . $file));
$checks = 0;
$check = static function (bool $ok, string $what) use (&$checks): void {
    $checks++;
    if (!$ok) { echo "FAIL: $what\n"; exit(1); }
};

$page = $read('modules/payment/pages/accounting/fee-setup.php');
$css = $read('modules/payment/assets/css/fee-setup-tabs.css');
$common = $read('modules/payment/assets/js/fee-setup-common.js');
$schedule = $read('modules/payment/assets/js/fee-setup-schedule.js');
$catalogue = $read('modules/payment/assets/js/fee-setup-catalogue.js');
$tabs = $read('modules/payment/assets/js/fee-setup-tabs.js');

// ---------------------------------------------------------------- design tokens (sizes only, existing colours)
foreach (['--fs-text-title: 1.5rem', '--fs-text-dialog: 1.125rem', '--fs-text-card: 1rem', '--fs-text-tab: .9375rem', '--fs-text-body: .875rem',
          '--fs-text-meta: .8125rem', '--fs-text-th: .75rem', '--fs-card-pad: 1.25rem', '--fs-card-gap: 1rem', '--fs-section-gap: 1.5rem',
          '--fs-row-min: 3rem', '--fs-btn-h: 2.25rem', '--fs-btn-h-sm: 2rem', '--fs-btn-radius: 9px', '--fs-card-radius: 12px', '--fs-tag-h: 1.375rem'] as $token) {
    $check(str_contains($css, $token), "token $token");
}
$check(str_contains($page, "fee-setup-tabs.css?v=4"), 'stylesheet version bumped so browsers load the new rules');

// ---------------------------------------------------------------- page shell
$headerStart = strpos($page, '<header class="payment-page-header fs-page-header">');
$header = $headerStart === false ? '' : substr($page, $headerStart, strpos($page, '</header>', $headerStart) - $headerStart);
$check($header !== '', 'page header present');
$check(!str_contains($page, 'payment-page-lede') && !str_contains($page, 'Set up academic years, terms, and the fee schedule'), 'subtitle removed');
$check(str_contains($header, '<h1 class="payment-page-title">Fee Setup</h1>'), 'title is plain "Fee Setup"');
$check(!str_contains($header, 'create-term'), 'header "Add Term" removed (it stays per academic year)');
$check(str_contains($tabs, 'data-action="create-term" data-ay="'), 'per academic year "Add Term" still exists');
foreach (['termsPageActions', 'schedulePageActions', 'cataloguePageActions'] as $group) {
    $start = strpos($header, 'id="' . $group . '"');
    $next = strpos($header, 'class="payment-page-actions"', $start + 1);
    $block = substr($header, $start, ($next === false ? strlen($header) : $next) - $start);
    $check(substr_count($block, 'btn-primary') <= 1, "$group: at most one primary button");
}
$check(str_contains($header, '>Add academic year</button>'), 'Academic Terms header: "Add academic year"');
$check(str_contains($header, 'id="schCopyBtn"') && str_contains($header, '>Copy schedule</button>'), 'Fee Schedule header: "Copy schedule"');
$check(str_contains($schedule, "copyBtn.classList.toggle('btn-primary', !any)"), '"Copy schedule" is primary only when the term has no versions');
$check(str_contains($header, 'data-cat-action="add-group"') && str_contains($header, 'data-bs-toggle="dropdown"')
    && str_contains($header, 'class="dropdown-menu dropdown-menu-end fs-menu"'), 'Fee Catalogue header: "Add group" + "More" menu');
$check(preg_match('#fs-menu.*data-cat-action="codes".*data-cat-action="priority"#s', $header) === 1, '"More" holds Program codes and Set payment priority');
$check(str_contains($css, '.fs-tabs .nav-link .ti { font-size: 1rem; }') && str_contains($css, 'border-bottom: 2px solid transparent'), 'tabs: 16px icon, 2px underline');
$check(substr_count($page, 'class="fs-toolbar-sticky') === 3 && !str_contains($page, 'fs-card fs-termbar') && !str_contains($page, 'fs-card fs-toolbar'), 'three tab toolbars are sticky rows, not cards');
$check(str_contains($css, 'position: sticky; top: 0;'), 'toolbar sticks under the navbar');

// ---------------------------------------------------------------- buttons, overflow menu, tags
$check(!str_contains($page, 'btn-success'), 'no green buttons in the page markup');
$check(str_contains($css, ':is(.btn-primary, .btn-success)') && str_contains($css, 'background: #17477f;'), 'a success button renders as navy primary');
$check(str_contains($css, '.fs-btn-ghost') && str_contains($css, '.fs-icon-btn'), 'ghost and icon button classes');
$check(str_contains($css, '.fs-more {') && str_contains($css, '.fs-menu .dropdown-item.is-danger'), 'overflow menu classes, danger items');
foreach (['is-green', 'is-amber', 'is-blue', 'is-gray', 'is-outline', 'is-outline-gray'] as $variant) $check(str_contains($css, ".fs-tag.$variant"), "tag $variant");
$check(str_contains($css, '.payment-status > .ti { display: none; }'), 'tags carry no icons');

// ---------------------------------------------------------------- dialog anatomy
$check(!str_contains($page, 'fs-dialog-kicker') && !str_contains($catalogue, 'kicker:'), 'no uppercase eyebrows');
$widths = ['ayModal' => 'sm', 'termModal' => 'md', 'openModal' => 'md', 'closeModal' => 'md', 'archiveModal' => 'md', 'ayArchiveModal' => 'md',
           'draftModal' => 'lg', 'activateModal' => 'md', 'fsArchiveModal' => 'md', 'copyModal' => 'md', 'fcFormModal' => 'sm'];
foreach ($widths as $id => $w) {
    $check(preg_match('#id="' . $id . '"[^>]*>\s*<div class="modal-dialog[^"]*\bfs-w-' . $w . '\b#', $page) === 1, "$id width fs-w-$w");
}
$check(str_contains($css, '.fs-dialog .modal-dialog.fs-w-sm { max-width: 480px; }') && str_contains($css, 'fs-w-md { max-width: 640px; }')
    && str_contains($css, 'fs-w-lg { max-width: 880px; }') && str_contains($css, 'max-height: 85vh;'), 'dialog widths 480/640/880, max 85vh');
foreach (['openKicker', 'closeKicker', 'draftKicker', 'actKicker', 'fcFormKicker'] as $id) {
    $check(str_contains($page, '<p class="fs-dialog-context" id="' . $id . '"></p>'), "$id is a context line under the title");
}
$check(str_contains($common, 'function termContext(') && str_contains($tabs, 'FeeSetupKit.termContext(t.semester_type, t.ay_code)'), 'context line names the term');
$check(!preg_match("#Kicker'\)\.textContent = [^;]*'(Confirm|Not ready)'#", $tabs . $schedule), 'context line never says Confirm or Not ready');

// ---------------------------------------------------------------- result pop-ups
$check(str_contains($common, "document.documentElement.classList.add('fs-ui')"), 'pop-up styles scoped to this page');
$check(str_contains($css, '.fs-ui .sms-popup__dialog:not(.sms-popup__dialog--wide) { max-width: 420px; }')
    && str_contains($css, 'width: 40px; height: 40px; border-radius: 50%;'), 'result pop-up: 420px, 40px round icon');

echo "PASS: $checks FS-UI-R1 part 1 checks (tokens, page shell, buttons, tags, menu, dialog anatomy, pop-ups).\n";
