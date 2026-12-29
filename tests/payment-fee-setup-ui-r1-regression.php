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
$fn0 = static function (string $src, string $start, string $end): string {
    $a = strpos($src, $start); $b = $a === false ? false : strpos($src, $end, $a + 1);
    return ($a === false || $b === false) ? '' : substr($src, $a, $b - $a);
};

// ---------------------------------------------------------------- design tokens (sizes only, existing colours)
foreach (['--fs-text-title: 1.5rem', '--fs-text-dialog: 1.125rem', '--fs-text-card: 1rem', '--fs-text-tab: .9375rem', '--fs-text-body: .875rem',
          '--fs-text-meta: .8125rem', '--fs-text-th: .75rem', '--fs-card-pad: 1.25rem', '--fs-card-gap: 1rem', '--fs-section-gap: 1.5rem',
          '--fs-row-min: 3rem', '--fs-btn-h: 2.25rem', '--fs-btn-h-sm: 2rem', '--fs-btn-radius: 9px', '--fs-card-radius: 12px', '--fs-tag-h: 1.375rem'] as $token) {
    $check(str_contains($css, $token), "token $token");
}
$check(preg_match('/fee-setup-tabs\.css\?v=\d+/', $page) === 1, 'stylesheet version bumped so browsers load the new rules');

// ---------------------------------------------------------------- page shell
$headerStart = strpos($page, '<header class="mgr-header fs-page-header">');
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
$check(str_contains($common, 'function termContext(') && str_contains($tabs, 'K.termContext(t.semester_type, t.ay_code)'), 'context line names the term');
$check(!preg_match("#Kicker'\)\.textContent = [^;]*'(Confirm|Not ready)'#", $tabs . $schedule), 'context line never says Confirm or Not ready');

// ---------------------------------------------------------------- result pop-ups
$check(str_contains($common, "document.documentElement.classList.add('fs-ui')"), 'pop-up styles scoped to this page');
$check(str_contains($css, '.fs-ui .sms-popup__dialog:not(.sms-popup__dialog--wide) { max-width: 420px; }')
    && str_contains($css, 'width: 40px; height: 40px; border-radius: 50%;'), 'result pop-up: 420px, 40px round icon');

// ---------------------------------------------------------------- part 1 fix-up (owner review 2026-11-18)
// 1. Empty term: one primary on the page (the header "Copy schedule"); the empty card is text only; "Create draft" is secondary.
$check(!str_contains($schedule, 'data-sch-action="copy"'), 'empty term card has no copy button (the header one is the only primary)');
$check(str_contains($schedule, 'class="btn btn-sm btn-outline-primary" data-sch-action="create"'), '"Create draft" is secondary');
foreach (['>Copy Schedule<', "'Copy Schedule", 'Add Academic Year', '>Add Term<', "'Add Term'"] as $title) $check(!str_contains($page . $tabs . $schedule . $read('modules/payment/assets/js/fee-setup-copy.js'), $title), "sentence case: no \"$title\"");
// 2. Checks block (shared since part 3): collapsed when all pass; when any fails, only the failing checks, expanded.
$block = $fn0($common, 'function checksBlock(', 'function gate(');
$check(str_contains($block, "All ' + items.length + ' checks passed") && str_contains($block, 'data-checks-toggle aria-expanded="false" aria-controls="'), 'all passed: one row with a Show control');
$check(str_contains($block, "failed.map(function (c) { return row(c, 'is-fail'); })") && str_contains($block, "(ok ? ' hidden' : '')"), 'any failure: only the failing checks, expanded');
$check(str_contains($schedule, "K.checksBlock('actChecks'"), 'Activate uses the checks block');
$check(str_contains($schedule, "if (c.passed && c.check !== 'HAS_LINES') return '';"), 'a passed check has no sub-text repeating its title');
$check(str_contains($css, '.fs-checks > li[hidden] { display: none; }'), 'collapsed items are hidden');
// 3. Edit draft: no header text for the drag column (part 3), clear chip selected state, "Total" row.
$check(str_contains($schedule, '<div class="fs-line-row is-head" aria-hidden="true"><span></span><span>Fee</span>'), 'drag column has no header text');
$check(str_contains($css, '.fs-dialog .btn-check:checked + .btn::before { content: "\2713"; }') || str_contains($css, '.fs-dialog .btn-check:checked + .btn::before { content: "\2713"; font-weight: 700; }'), 'selected chip shows a check mark');
$check(str_contains($page, '<div class="fs-total-row"><span>Total</span><strong id="dTotal">') && !str_contains($page, 'preview; the server computes'), 'total row "Total ₱x"');
// 4. Mobile tabs: short labels below 576px, full accessible names.
foreach (['Fee Schedule', 'Fee Catalogue', 'Academic Terms'] as $tab) $check(str_contains($page, 'aria-label="' . $tab . '"'), "tab \"$tab\" keeps its full accessible name");
$check(substr_count($page, 'class="fs-tab-prefix"') === 3 && str_contains($css, '.fs-tab-prefix, .fs-tabs .nav-link .ti { display: none; }'), 'tab prefixes hidden on phones');
// 5. Sticky toolbar: solid background across the width, 1px line only while stuck.
$check(str_contains($common, "bar.classList.toggle('is-stuck'") && str_contains($css, '.fs-toolbar-sticky.is-stuck::after { opacity: 1; }'), 'stuck state draws the 1px line');
// 6. "More" keeps the secondary style when open.
$check(str_contains($css, "#feeSetupPage .fs-page-header .dropdown-toggle.show {"), "\"More\" stays secondary when open");

// ---------------------------------------------------------------- PART 2: tab contents (2026-11-18)
$fn = static function (string $src, string $start, string $end): string {
    $a = strpos($src, $start); $b = $a === false ? false : strpos($src, $end, $a + 1);
    return ($a === false || $b === false) ? '' : substr($src, $a, $b - $a);
};
$copy = $read('modules/payment/assets/js/fee-setup-copy.js');
$card = $fn($schedule, 'function versionCard(', 'function btn(');
$empty = $fn($schedule, 'function emptyCard(', 'function narrowWords(');
$groupCard = $fn($catalogue, 'function groupCard(', 'function btn(');
$termRow = $fn($tabs, 'function rowActions(', 'function btn(');
$check($card !== '' && $empty !== '' && $groupCard !== '' && $termRow !== '', 'part 2 renderers found');
// Global: tab label spacing, text-only secondary buttons, no codes in lists.
foreach (['Fee </span>Schedule', 'Fee </span>Catalogue', 'Academic </span>Terms'] as $label) {
    $check(str_contains($page, '<span class="fs-tab-label"><span class="fs-tab-prefix">' . $label . '</span></button>'), "tab label \"$label\" is one inline run (one space)");
}
$check(
    strpos($page, 'id="tabbtn-terms"') < strpos($page, 'id="tabbtn-catalogue"')
    && strpos($page, 'id="tabbtn-catalogue"') < strpos($page, 'id="tabbtn-schedule"'),
    'process-first tab order: Academic Terms -> Fee Catalogue -> Fee Schedule'
);
$check(
    str_contains($page, 'id="schCopyBtn" data-sch-action="copy"><i class="ti ti-copy"')
    && str_contains($catalogue, 'fs-cat-section-card')
    && str_contains($tabs, "(icon ? '<i class=\"ti ' + icon + '\" aria-hidden=\"true\"></i>' : '')"),
    'action buttons carry Tabler icons and Fee Catalogue renders structured section cards'
);
$check(!str_contains($card . $empty . $groupCard, 'fs-code') && !preg_match('/esc\((?:g\.group_code|l\.fee_code|b\.fee_code)\)/', $schedule . $catalogue), 'no GRP-/BRK- codes in lists');
// Part 3 (acceptance 2 wins over the part 2 note): no system codes anywhere visible, the drawer header included.
$check(!str_contains($schedule, 'group_code') && !str_contains($schedule, 'fee_code') && str_contains($schedule, "\$('historyContext').textContent = g.group_name || ''"), 'no group code in the version history drawer');
$check(!str_contains($fn($schedule, 'function renderDraft(', 'function updateTotal('), 'esc(l.code)'), 'no fee codes in the edit-draft lines');
// Fee Schedule: one primary per card, normal-colour totals, tags only when needed.
$check(substr_count($card, "'btn-primary'") === 1 && substr_count($card, 'btn btn-sm btn-primary" disabled') === 1 && !str_contains($card, 'btn-success'), 'draft card: Activate is the only primary (enabled or disabled)');
foreach (["btn('edit', vid, 'Edit draft', 'btn-outline-primary')", "btn('archive', vid, 'Archive draft', 'btn-outline-primary')", "btn('duplicate', vid, 'Make a new draft', 'btn-outline-primary')"] as $b) $check(str_contains($card, $b), "secondary: $b");
$check(!str_contains($css, '.fs-group.is-draft') && !str_contains($card, 'is-draft'), 'no coloured draft card or total');
$check(str_contains($card, "(l.behavior !== 'Standard' ? '<span class=\"fs-tag is-outline\">'") && !str_contains($card, "'is-muted') + '\">' + esc(l.behavior)"), 'behavior: a tag only when not Standard');
$check(!str_contains($card . $empty, 'Same as group') && str_contains($card, "'<td data-label=\"Applies to\">' + esc(narrow) + '</td>'"), 'applies to: only when narrower than the group');
$check(str_contains($schedule, '<span class="fs-meta fs-priority-unset">Priority not set</span>') && str_contains($catalogue, '<span class="fs-meta fs-priority-unset">Priority not set</span>'), '"Priority not set" is muted text, no pill');
$check(str_contains($schedule, "'<span class=\"fs-chip is-priority\">Priority '"), 'a set priority stays a tag');
$check(str_contains($page, 'id="historyPanel"') && str_contains($page, 'class="offcanvas offcanvas-end fs-panel fs-panel-480"') && str_contains($page, '<ul class="fs-history-list" id="historyRows"></ul>')
    && str_contains($css, '.fs-panel.fs-panel-480 { width: min(480px, 100vw); }'), 'version history is a 480px right drawer with a list');
$check(str_contains($schedule, 'historyPanel.show();') && !str_contains($schedule, "<table class=\"table fs-history"), 'history opens the drawer, not a dialog or table');
$check(str_contains($page, 'id="tbTerm"') && !str_contains($page, 'id="tbAy"') && !str_contains($page, 'id="tbSem"'), 'one term select');
// Fee Catalogue: no Active tag; row and group "⋯" menus.
$check(!str_contains($catalogue, '>Active</span>') && str_contains($catalogue, "status === 'Archived' ? '<span class=\"fs-tag is-gray\">Archived</span>' : ''"), 'only an Archived tag, never Active');
$check(str_contains($groupCard, "btn('edit-group'") && str_contains($groupCard, "btn('add-bd'") && str_contains($groupCard, "K.actionSet(g.group_name, a, more)")
    && str_contains($groupCard, "label: 'Reorder', attrs: 'data-cat-action=\"reorder\"") && str_contains($groupCard, "label: 'Archive', attrs: 'data-cat-action=\"archive-group\""), 'group: Edit and Add breakdown visible; Reorder and Archive in the menu');
$check(str_contains($groupCard, "label: 'Rename', attrs: 'data-cat-action=\"rename-bd\"") && str_contains($groupCard, "K.moreMenu(b.fee_name, items)") && !str_contains($groupCard, "btn('rename-bd'"), 'row: Rename and Archive in a row menu');
// Academic Terms: one contextual action and a menu; no Semester column; J5.35 filters unchanged.
$check(str_contains($termRow, "btn('open-term', t,") && str_contains($termRow, "btn('close-term', t,") && str_contains($termRow, 'K.actionSet(t.term_name, main, more)'), 'row: one contextual action + menu');
foreach (['data-action="details"', 'data-action="edit-term"', 'data-action="archive-term"'] as $a) $check(str_contains($termRow, $a), "row menu holds $a");
$check(!str_contains($tabs, '<th>Semester</th>') && str_contains($tabs, '<th>Term</th><th>Dates</th><th>Status</th>'), 'no Semester column');
$check(str_contains($css, '.fs-row-actions { flex-wrap: nowrap; align-items: center; }'), 'row actions never wrap');
$check(str_contains($tabs, "['fAy', 'fStatus', 'fSort'].forEach(function (id) { \$(id).addEventListener(id === 'fAy' ? 'input' : 'change', render); });")
    && str_contains($page, 'id="fAy" type="search"') && str_contains($page, 'id="fStatus"') && str_contains($page, 'id="fSort"'), 'J5.35 search, filter and sort unchanged');
foreach (['startClose(tid)', 'startArchive(tid)', 'startAyArchive(ay)', 'startOpen(tid)'] as $c) $check(str_contains($tabs, $c), "confirmation kept: $c");
// "⋯" menus: keyboard accessible through the Bootstrap dropdown (Enter/Space, arrows, Esc).
$more = $fn($common, 'function moreMenu(', 'function dateTime(');
$check(str_contains($more, 'data-bs-toggle="dropdown"') && str_contains($more, 'aria-expanded="false"') && str_contains($more, 'aria-label="More actions for ')
    && str_contains($more, 'title="More actions"') && str_contains($more, 'class="dropdown-item') && str_contains($more, '<button type="button" class="fs-more"'), 'menu: button toggle with aria-label, tooltip, button items');
$check(str_contains($more, '{"strategy":"fixed"}'), 'menu is not clipped by a scrolling table');

// ---------------------------------------------------------------- PART 3: dialogs, drawers, states, responsive, a11y (2026-11-18)
$all = $page . $schedule . $catalogue . $tabs . $copy . $common;
$p3 = static fn(string $id): string => $fn0($page, 'id="' . $id . '"', '<!-- ============');
// Part 2 review fixes.
$check(preg_match('#@media \(max-width: 767\.98px\) \{[^}]*\.fs-lines tbody td:empty \{ display: none; \}#s', $css) === 1, 'fix 1: phones hide a label row with no value');
$check(!preg_match('/group_code|fee_code/', $schedule . $catalogue . $copy . $tabs), 'fix 2: no GRP-/BRK- codes rendered anywhere (drawer and Edit draft included)');
// Activate (640).
$act = $p3('activateModal');
$check(str_contains($schedule, "'Activate ' + v.group_name + ' v' + v.version_no + '?'"), 'Activate: title "Activate <Group> v<N>?"');
$check(str_contains($schedule, "\$('actKicker').textContent = termText("), 'Activate: the context line is the term');
$check(!preg_match('/actMsg|actSub|actIcon|is ready\.|Check the summary below/', $act . $schedule) && !str_contains($schedule, "pill('Draft') + ' → ' + pill('Active')"), 'Activate: no "is ready" block, no Draft→Active diagram');
$check(str_contains($schedule, "[['Applies to', ") && str_contains($schedule, "['Total', ") && str_contains($schedule, "['Fees', fees]"), 'Activate: summary list Applies to · Total · Fees');
$check(str_contains($schedule, "(l.behavior !== 'Standard' ? ' <span class=\"fs-tag is-outline ms-1\">'") && !str_contains($schedule, "'is-info' : 'is-muted'"), 'Activate: only a non-standard behaviour is tagged');
$check(str_contains($act, '<p class="fs-dialog-note mt-3 mb-0" id="actNote">Activating does not bill anyone.') && !str_contains($act, 'fs-dialog-note is-info'), 'Activate: the "does not bill anyone" note is one muted line');
$check(str_contains($act, '</i>Activate</button>') && str_contains($schedule, "\$('actConfirm').hidden = !ok;"), 'Activate: main button "Activate"; a failing check still cannot activate');
// Edit draft (880).
$dr = $p3('draftModal');
$check(!str_contains($dr, 'fs-choice') && !str_contains($dr . $schedule, 'Nothing is chosen for you'), 'Edit draft: no boxes inside, no "Nothing is chosen for you"');
$check(str_contains($schedule, '<span aria-hidden="true">+</span> Add fee') && str_contains($schedule, 'title="Every fee in this group is already added"') && str_contains($schedule, 'id="dAddBtn" disabled'), 'Edit draft: "+ Add fee" ghost under the table, disabled with a tooltip');
$check(strpos($dr, 'id="dLines"') < strpos($dr, 'id="dAddWrap"'), 'Edit draft: "+ Add fee" sits under the table');
$check(str_contains($schedule, 'class="fs-drag" draggable="true"') && str_contains($schedule, "K.sortable(\$('dLines')"), 'Edit draft: drag handle (mouse and arrow keys)');
$check(str_contains($schedule, 'class="fs-remove" data-remove aria-label="Remove ') && str_contains($css, '.fs-remove:is(:hover, :focus-visible) { background: var(--sms-surface-muted); color: var(--sms-danger); }'), 'Edit draft: ghost × remove, danger on hover');
// FS-07: a new draft opens with neither "All" nor "Choose" selected.
$check(!preg_match('#id="d(Prog|Year)(All|Some)"[^>]*checked#', $dr), 'FS-07: no radio is checked in the markup');
$check(str_contains($schedule, 'all_programs: v ? v.all_programs : null') && str_contains($schedule, 'all_year_levels: v ? v.all_year_levels : null'), 'FS-07: a new draft starts with nothing chosen');
$check(str_contains($schedule, "\$('dProgAll').checked = draft.all_programs === true; \$('dProgSome').checked = draft.all_programs === false;")
    && str_contains($schedule, "\$('dYearAll').checked = draft.all_year_levels === true; \$('dYearSome').checked = draft.all_year_levels === false;"), 'FS-07: null checks neither "All" nor "Choose"');
$check(str_contains($dr, '>All</label>') && str_contains($dr, '>Choose</label>'), 'Edit draft: the choices read "All" and "Choose"');
// Open, Close, Archive (640): same anatomy; Close keeps OR-07 and the Reason; Close and Archive are danger.
$check(!str_contains($page, 'fs-dialog-hero') && !str_contains($catalogue, 'fs-dialog-hero'), 'no icon hero blocks in dialogs');
$close = $p3('closeModal');
$check(str_contains($close, 'id="closeAssessed"') && str_contains($close, 'I confirm every enrolled student in this term has been assessed.') && str_contains($close, 'id="closeReason"'), 'Close keeps the OR-07 checkbox and the Reason');
foreach (['closeConfirm', 'archiveConfirm', 'ayArchiveConfirm', 'fsArchiveConfirm'] as $id) $check(str_contains($page, 'class="btn btn-danger" id="' . $id . '"'), "$id is danger");
$check(str_contains($tabs, 'return !closeCtx.blocked && $(\'closeAssessed\').checked && !!$(\'closeReason\').value.trim();'), 'Close: main button disabled until checks pass, OR-07 is ticked and a reason is given');
foreach (['openChecks', 'closeBlockers', 'ayArchiveChecks'] as $id) $check(str_contains($tabs, "K.checksBlock('$id'") || str_contains($tabs, "checkItems('$id'"), "$id uses the checks block");
// Add group (480), Reorder fees (480), Copy schedule (640, 2 steps).
$add = $fn0($catalogue, 'function addGroup(', 'function editGroup(');
$check(str_contains($add, "title: 'Add group'") && str_contains($add, "Can\\'t be changed later.") && str_contains($add, "optional('fcDesc', 'Description', '')")
    && str_contains($add, 'Include in enrollment payments?') && str_contains($add, '>Non-academic</label>') && str_contains($add, "reasonField("), 'Add group: Category, Name, Description (optional), enrollment Yes/No, Reason');
$ro = $fn0($catalogue, 'function reorder(', '// ------------------------------------------------------------------ program codes');
$check(str_contains($ro, "title: 'Reorder fees'") && str_contains($ro, 'class="fs-drag" draggable="true"') && str_contains($ro, 'fs-btn-ghost fs-icon-btn" data-up') && str_contains($ro, 'title="Move up"') && str_contains($ro, 'K.sortable('), 'Reorder fees: numbered rows, drag handle, up/down ghost icons');
$cp = $p3('copyModal');
$check(str_contains($cp, '<span class="fs-step-no">1</span>Choose terms') && str_contains($cp, '<span class="fs-step-no">2</span>Review') && !str_contains($cp, 'col-md-6'), 'Copy: step indicator "1 Choose terms · 2 Review"; full-width selects');
$check(str_contains($copy, "'Already has a schedule in this term'") && str_contains($copy, "'The group is archived'") && str_contains($copy, "Archived in the catalogue") && str_contains($copy, "'Skipped (' + skipped.length + ')'"), 'Copy step 2: copied and skipped lists, each skip with its reason');
// Required "*", "(optional)", every Reason labelled "Reason", main buttons disabled until valid.
$check(!preg_match('/>Reason for [a-z]/', $all) && substr_count($page, 'rows="3"') >= 8, 'Reason fields: label "Reason", 3 rows');
foreach (['ayDesc', 'tDesc'] as $id) $check(preg_match('#for="' . $id . '">Description <span class="fs-optional">\(optional\)</span>#', $page) === 1, "$id says (optional)");
$check(substr_count($tabs, 'K.gate(') === 5 && substr_count($schedule, 'K.gate(') === 2 && substr_count($catalogue, 'K.gate(') === 2 && substr_count($copy, 'K.gate(') === 1, 'main buttons disabled until valid in every form dialog');
// Drawers and states.
$check(str_contains($page, '>History can\'t be edited.</p>') && str_contains($page, '<ul class="fs-history-list" id="detailsHistory"></ul>'), 'drawers: lists with the "can\'t be edited" note');
$check(!preg_match('#<section id="tab-.*?spinner-border#s', $fn0($page, '<section id="tab-terms"', '<?php if ($canManageTerms): ?>
<!--')) && substr_count($page, 'class="fs-skeleton-list"') === 3, 'loading: skeleton rows in all three tabs, no spinner');
$check(str_contains($common, "actionLabel: 'Retry'") && str_contains($schedule, 'K.loadFailed(') && str_contains($catalogue, 'K.loadFailed(') && str_contains($tabs, 'K.loadFailed('), 'load error: an error pop-up with Retry on every tab');
$check(!preg_match('/class="(?:[^"]*\s)?alert(?:-[a-z]+)?(?:\s[^"]*)?"/', $all) && !str_contains($all, 'role="alert"'), 'no banners or inline alerts');
// Responsive.
$check(preg_match('#@media \(max-width: 1199\.98px\) \{\s*\.fs-applies-sub \{ display: block; \}\s*\.fs-lines th:nth-child\(3\), \.fs-lines td:nth-child\(3\) \{ display: none; \}#', $css) === 1, '768–1199px: Applies-to moves under the fee name');
$check(str_contains($css, '@media (min-width: 768px) { .fs-narrow-only { display: none !important; } }') && str_contains($css, '@media (max-width: 767.98px) { .fs-wide-only { display: none !important; } }'), '<768px: actions go into the "⋯" menu');
$check(str_contains($card, 'K.actionSet(v.group_name, a, [])') && str_contains($tabs, "K.actionSet('AY ' + y.ay_code, visible, more)"), 'schedule cards and year headers use the responsive action set');
// Accessibility.
$check(substr_count($page, 'class="btn-close"') === substr_count($page, 'aria-label="Close" title="Close"'), 'every × has an aria-label and a tooltip');
$check(str_contains($common, '__fsTrigger') && str_contains($common, "t.focus();"), 'focus returns to the trigger when a dialog or drawer closes');
$check(!str_contains($page, 'data-bs-keyboard="false"'), 'Esc closes every dialog (Bootstrap focus trap kept)');

// ---------------------------------------------------------------- closeout (2026-11-18)
$check(str_contains($common, "action.classList.add('fs-retry')") && str_contains($css, '.fs-ui .sms-popup__button.fs-retry,') && str_contains($css, '{ background: #17477f; color: #fff; }'), 'load-error Retry is the primary navy button (page-scoped)');
$check(!is_file($root . '/assets/css/sms-popup.css') || !str_contains($read('assets/css/sms-popup.css'), 'fs-retry'), 'the shared pop-up CSS is not changed');
$check(str_contains($schedule, "(l.breakdown_archived ? ' <span class=\"fs-tag is-gray ms-1\">Archived</span>' : '')"), 'Activate fees list tags an archived fee "Archived" (same tag as the card)');

echo "PASS: $checks FS-UI-R1 checks (part 1 shell and design system, part 2 tab contents, part 3 dialogs, drawers, states, responsive, a11y, FS-07).\n";
