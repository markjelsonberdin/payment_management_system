# FS-UI-R1 Part 3: Dialogs, Drawers, States, Responsive and Accessibility (Report)

| Field | Value |
|---|---|
| Date | 2026-11-18 |
| Spec | `docs/payment-rebuild/04-ui/FS-UI-R1_SPEC.md` ("DIALOGS", "STATES", "RESPONSIVE / ACCESSIBILITY / DARK MODE", "ACCEPTANCE"); owner list of 2026-11-18 |
| Branch | `ui/fs-ui-r1-part3`, from `ui/fs-ui-r1-part2` at `da148e1` |
| Scope | UI only. **Not changed:** server logic, API responses, validation, permissions and FS-01..FS-07 behaviour. Every confirmation dialog is kept. |

## 1. Fixes from the Part 2 review

1. **Mobile cards:** a label row with no value is not shown. On phones, Behavior is hidden for a Standard fee and Applies to is hidden when it is the same as the group. Measured: 0 empty label rows at 390 px.
2. **No system codes anywhere visible.** Acceptance #2 overrides the Part 2 note.
   - The version history drawer header is now "Version history" with the group name. The group code is gone.
   - The Edit draft dialog shows no codes. No GRP-/BRK- code is rendered on any tab, dialog, drawer or pop-up.

## 2. What was removed

| Where | Removed |
|---|---|
| Activate | The "Supplementary draft v2 is ready. Check the summary below." block and its icon. The v2 Draft→Active diagram. The Group, Term and Version rows. The "Standard" tags in the fee list. The blue callout box, which is now one muted 13px line. |
| Edit draft | The bordered "Programs" and "Year levels" boxes, and the box around the fees table. The "Nothing is chosen for you…" line. The breakdown select and "Add" button above the table. The grey total bar. The "Order" header text. |
| Open, Close, Archive term; Archive year; Archive draft; catalogue Archive | The icon hero block and its two sentences. The red and amber callout boxes; the permanence warning is now one muted 13px line with its bold first words. The Academic Year and Semester rows. |
| Copy schedule | The uppercase-style step labels with circle icons above the title. The two side-by-side selects that cut off the term names. Three bordered lists are replaced by two plain lists. The warning icon. |
| Reorder fees | The bordered row boxes. The explanation sentence. |
| Add group | The "(like Tuition)" text and the lock icon on the category note. |
| Term details drawer | The four-column history table, which needed horizontal scroll. It is now a list. |
| Loading | The centred spinners in the Catalogue and Terms tabs. |
| Empty and failed states | The icon cards with a bold title. |
| Catalogue | The 65% / 75% opacity on archived rows and cards. Archived text is now muted, because opacity dropped contrast to 2.56:1. |

## 3. What moved into "⋯" menus

- **Below 768 px**, every visible action moves into the card's or row's "⋯" menu, in the same order. Destructive items go last, in the danger colour.
  - Schedule card: Edit draft, Activate, Make a new draft, Version history, Archive draft (danger). A disabled Activate stays disabled in the menu, with its tooltip.
  - Catalogue group: Edit, Add breakdown, then Reorder and Archive (danger). An archived group shows Restore.
  - Academic year header: Add term, then Edit and Archive year.
  - Term row: Open or Close, then Details, Edit and Archive.
- **From 768 px up**, the visible buttons are the same as in Part 2, and the menus hold what they held in Part 2.

## 4. Dialogs

- **Activate (640):**
  - Title "Activate <Group> v<N>?", with the term as the context line.
  - Summary list without borders: Applies to, Total, and Fees (name, a One-Time tag only, amount).
  - Checks block: "All 5 checks passed" with Show, or the failing checks only.
  - Muted line: "Activating does not bill anyone. …".
  - Main button: "Activate".
  - **Failing check:** behaviour kept. The dialog cannot activate, Activate is not offered, and Cancel reads OK. The title says "<Group> v<N> cannot be activated yet".
- **Edit draft (880):**
  - Applies to has two rows, "Programs *" and "Year levels *", each with ( ) All and ( ) Choose. Chosen values appear as chips.
  - Fees table: drag handle, Fee, Amount, Behavior, Applies to, and a ghost × that turns red on hover.
  - "+ Add fee" is a ghost button under the table that opens a menu of the fees not yet added. When every fee is added, it is disabled with the tooltip "Every fee in this group is already added".
  - The total row "Total ₱x" is right-aligned, 16px/600.
  - The drag handle works with the mouse, and with the Up and Down arrow keys when it has focus.
  - **FS-07:** a new draft has neither All nor Choose selected. This was measured in the browser on "New Athletics draft": every radio was unchecked.
- **Open term, Close term, Archive term, Archive year (640):**
  - Each has a title and term context line, a summary list (Term name, Dates, Status → new status), a checks block, a Reason field, and a muted permanence line.
  - Close keeps the OR-07 checkbox ("I confirm every enrolled student in this term has been assessed. *") and the Reason.
  - Close and Archive main buttons are danger. Labels: "Open term", "Close term", "Archive term", "Archive year".
- **Add group (480):**
  - Fields: Category (Academic / Non-academic) with "Can't be changed later." as a 13px muted note; Name *; Description (optional); "Include in enrollment payments? *" Yes / No; Reason *.
  - Main button: "Add group".
- **Reorder fees (480):** numbered rows, each with a drag handle and up/down ghost icon buttons (aria-label and tooltip), plus Reason. Focus stays on the moved row.
- **Copy schedule (640, 2 steps):**
  - Step line: "1 Choose terms · 2 Review".
  - Full-width selects show full labels, e.g. "1st Semester · AY 2025–2026 (Closed), suggested". The two short helper lines stay.
  - Step 2 shows "Will be copied (n)" and "Skipped (n)". Each skip has its reason: "Already has a schedule in this term", "The group is archived", or "Archived in the catalogue".
- **Every form:**
  - Required fields are marked "*"; optional fields say "(optional)".
  - Every reason field is labelled "Reason", with 3 rows.
  - The main button is disabled until the form is valid. This covers academic year, term, close, archive term and year, archive draft, Edit draft, Copy step 1, every catalogue form, and the program codes drawer.

## 5. Drawers, states and accessibility

- **Version history:**
  - A 480 px list. Each item shows the version, status tag, total, term ("1st Semester · AY 2026–2027"), and "Activated <date> by <name>" or "Not activated".
  - "History can't be edited." stays.
  - No horizontal scroll.
- **Term details:** the status history is a list (action, date and who, reason), with "History can't be edited or deleted."
- **Loading:** skeleton rows in all three tabs.
- **Empty:** one muted sentence, plus a button where one is useful ("Add academic year", "Go to Academic Terms").
- **Load error:**
  - An error pop-up with "Retry" (and Cancel).
  - The tab keeps one muted line and a Retry button.
  - A 401 still shows "Please sign in again".
- **Responsive:** from 768 to 1199 px, the Applies-to column moves under the fee name. Measured at 1024 px: column hidden, "1st year" and "BSCS only" shown under the names. Below 768 px, cards stack and actions go into "⋯".
- **Focus:**
  - Bootstrap traps focus in every dialog and drawer, and Esc closes them; no dialog sets `data-bs-keyboard="false"`.
  - Focus now returns to the trigger when a dialog or drawer closes, including dialogs opened from a "⋯" menu item, where focus goes to the "⋯" button.
- **Icon-only buttons:** history, "⋯", ×, drag, remove and move up/down all have an aria-label and a tooltip. The shared pop-up's × gets the tooltip on this page only.
- **AA contrast:** measured on every visible text element in all 72 after-shots, light and dark: 0 failures, minimum 4.64:1.
  - **Dark pop-up danger button:** on this page it now uses the existing light danger fill, `#b42318`. The shared dark one was 3.76:1.

## 6. Tests

| Test | Result |
|---|---|
| `payment-fee-setup-ui-r1-regression` (static) | **PASS 170**: 123 before, plus 47 for Part 3, including FS-07 |
| Mutation: All pre-checked in the markup | FAIL as expected: "FS-07: no radio is checked in the markup" |
| Mutation: a new draft defaults to All | FAIL as expected: "FS-07: a new draft starts with nothing chosen" |
| Mutation: group code back in the drawer | FAIL as expected: "no group code in the version history drawer" |
| | Files restored after each mutation; `cmp` identical. |
| **New** `payment-fee-setup-ui-r1-rendered-markup` (acceptance #2) | **PASS 432 checks over 72 rendered snapshots** (every tab, dialog, drawer and pop-up; light, dark and 390 px) |
| Same test on the Part 2 markup | FAIL 15, as expected: "Same as group" ×6, "Standard" tags ×6, drawer code GRP-… ×3 |
| Same test, synthetic banner and red total | FAIL 2, as expected |
| Same test, no snapshot folder | NOT RUN (exit 2); never reported as PASS |
| Browser: FS-07, keyboard and focus | **PASS** (details below) |
| Fee Setup tabs / legacy view-only / shared UI / pop-up | PASS 39 / 26 / 7 / 21 |
| Fee Setup backend (fee catalogue, schedule, copy) | PASS 55 |
| `run-academic-term-tests` | **SUITE PASS 10/10** |
| **Full suite on MariaDB 11.8.8** (85 runs) | **76 PASS, 0 FAIL, 9 NOT RUN** |

**Browser checks for FS-07, keyboard and focus:**
- **FS-07:** a new draft has no radio checked, and Save draft is disabled until a reason is entered.
- **History drawer:** opened with Enter; focus stays inside after Tab ×3; Esc closes it and focus returns to the history button.
- **"⋯" menu to a dialog:** Enter, then ArrowDown, then Enter opens the dialog; focus stays inside after Tab ×10; Esc closes it and focus returns to "⋯".
- **Drag handle:** ArrowDown moves the line, and focus stays on the moved handle.
- Console errors: 0.

**NOT RUN in the full suite (environment, unchanged):**
- 4 payment-history export tests (no `payment_history_test` DSN);
- accounting reporting (no safe DSN);
- `managed-billing-run` (Phase 5 migration not applied to `_test`);
- personnel preflight (no core DB);
- the OCR production preflight (TLS);
- School Sales catalogue concurrency (no isolated DSNs).

**After the full suite**, three late fixes were made:
- the archived-row muted CSS;
- the pop-up × tooltip;
- the dark pop-up danger colour.

After those fixes, the static UI suites (tabs, legacy, shared UI, pop-up, ui-r1) and the rendered-markup test were run again: all PASS. The backend and database tests were not affected by these fixes and were not run again.

## 7. Screenshots

**Location:** `docs/payment-rebuild/04-ui/screenshots/fs-ui-r1-part3/` (ignored folder, on disk only).
- `after/`: 72 PNG. States 01–22 in light, dark and narrow (390 px), plus 23 (1024 px), 24–26 (keyboard) and 27–28 (narrow "⋯" menus).
- `before/`: 66 PNG. The same 22 states × 3 on the Part 2 code (`da148e1`).
- `after/rendered/` and `before/rendered/`: the HTML snapshots used by the rendered-markup test.
- `after-report.json` and `before-report.json`: probes and audits per shot.

**States (acceptance #1):**
- Schedule: active and draft (01), empty term (02), closed term (03), loading (22).
- Catalogue: normal (04), show archived (05).
- Terms (06).
- Edit draft: new (07), existing (08).
- Activate: passing (09), one failing check (10).
- Dialogs: Close term (11), Add group (12), Reorder fees (13), Copy schedule step 1 (14) and step 2 (15), Open term (21).
- Drawers: version history (16), term details (17).
- Pop-ups: success (18), error (19), load error with Retry (20).

**Fixture:** made through the real APIs on `pms_payment_db_test`.
- AY 2025–2026, 1st semester: Closed. Its Miscellaneous and Athletics schedules are active; Varsity Kit is archived after the term was closed.
- AY 2026–2027, 1st semester: Open, with Miscellaneous Active, Laboratory Draft, and Uniform Draft (archived ID Lace).
- AY 2026–2027, 2nd semester: Upcoming and empty.

The success pop-up comes from saving the Laboratory draft again; nothing was activated. The load-error pop-up comes from blocking `fetch` in the browser.

## 8. Notes and open points

- **"Same as group" in the Edit draft select.** The spec's Edit draft section names this option "Same as group", but acceptance #2 forbids the text anywhere. The option now reads "Whole group", and the other option reads "Only some…". The saved values are unchanged (`same` / `narrow`).
- **Phone label rows are uppercase.** Below 768 px, the label rows in the fee lines are uppercase 12px (CSS `::before`), as table headers. This is consistent with "uppercase only in table headers"; the audit does not read pseudo-elements.
- **Activate when a check fails.** The main button is not offered, which is the current behaviour, rather than shown disabled.

## 9. Closeout (2026-11-18)

### Changes
1. **Load-error pop-up:** [Retry] is the primary navy button (`#17477f`, hover `#123660`) in light and dark. Page-scoped: `loadFailed()` adds `.fs-retry` to that one button and `fee-setup-tabs.css` styles it. The error icon and title stay. `assets/css/sms-popup.css` is unchanged (`git diff` empty), so other pages and other pop-ups (e.g. "Archive <code>?") keep their styles.
2. **Activate dialog, Fees list:** a fee archived in the catalogue shows the "Archived" tag (`fs-tag is-gray`, the same tag as on the schedule card), before its One-Time tag if any. Measured: "ID Lace Archived ₱80.00" in the Uniform dialog.

### Re-run
| Test | Result |
|---|---|
| `payment-fee-setup-ui-r1-regression` | **PASS 173** (+3 closeout checks) |
| Mutation: Archived tag removed from the Activate list | FAIL as expected |
| Mutation: Retry back to danger | FAIL as expected; both files restored, `cmp` identical |
| Rendered markup (acceptance #2), `after/rendered` | **PASS 432 checks over 72 snapshots** |
| AA contrast, re-taken shots | 0 failures (10: min 4.97 light, 6.16 dark; 20: min 7.69 light, 9.36 dark); all 72 after-shots: 0 failures, min 4.64 |
| Console errors / icon-only buttons without name or tooltip | 0 / 0 |

Re-taken screenshots (only these changed): `after/10-activate-failing-check-{light,dark,narrow}.png` and `after/20-load-error-popup-{light,dark,narrow}.png`; their rendered snapshots and `after-report.json` entries were replaced.

### Branch lineage (actual git output; nothing merged or rebased)
```
$ git log --oneline -1 48454d5^          # parent of the first FS-UI-R1 commit
919a714 S0-2a report: record production reference_number evidence for the NOT NULL task
$ git ls-remote origin refs/heads/rebuild/future-payment-system refs/heads/merge/fs-t12-into-rebuild refs/heads/ui/fs-ui-r1-part1 refs/heads/ui/fs-ui-r1-part2 refs/heads/ui/fs-ui-r1-part3
016daa8688f9b26473e6d9eb2a3deecdf59c4288	refs/heads/merge/fs-t12-into-rebuild
919a714659b40360bae78cf1ff5d9fdd74a1c396	refs/heads/rebuild/future-payment-system
9fe390d38d9960461106db1711843561aac97904	refs/heads/ui/fs-ui-r1-part1
da148e18daee1b3d7fd4da3d8d24b0a97d427223	refs/heads/ui/fs-ui-r1-part2
94fc7ddcb1934ac4fbfb8e6af8b25d36ba743bb5	refs/heads/ui/fs-ui-r1-part3
$ git log --oneline --first-parent 919a714..ui/fs-ui-r1-part3
94fc7dd FS-UI-R1 part 3: Fee Setup dialogs, drawers, states, responsive and a11y
da148e1 FS-UI-R1 part 2: Fee Setup tab contents (schedule, catalogue, terms)
9fe390d FS-UI-R1 part 1 fix-up: one primary, checks block, chips, mobile tabs, sticky toolbar
48454d5 FS-UI-R1 part 1: Fee Setup design system and page shell
$ git merge-base --is-ancestor 016daa8 ui/fs-ui-r1-part3; echo $?
1
$ git merge-base ui/fs-ui-r1-part3 016daa8
919a714659b40360bae78cf1ff5d9fdd74a1c396
$ git log --oneline 919a714..016daa8 | wc -l
10
```
- `ui/fs-ui-r1-part1` was branched from **`919a714`**, which is the current tip of `rebuild/future-payment-system` on origin. Parts 2 and 3 are a straight line on top of it (4 commits, plus this closeout).
- `ui/fs-ui-r1-part3` does **not** contain `merge/fs-t12-into-rebuild` (`016daa8`): the common base is `919a714`, and `016daa8` adds 10 commits (FS-T12 migration C and its review records) that are not on the FS-UI-R1 line.
- File overlap between the two lines (`git diff --name-only 919a714 016daa8` vs `919a714 94fc7dd`): only `docs/payment-rebuild/PROGRESS.md`. No code file is touched by both. Integrating the two lines (merge order into `rebuild`) is a separate decision for the owner.
