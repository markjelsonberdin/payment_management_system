# FS-UI-R1 Part 1: Design System and Page Shell (Report)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Spec | `docs/payment-rebuild/04-ui/FS-UI-R1_SPEC.md` (committed with this part) |
| Branch | `ui/fs-ui-r1-part1` from `rebuild/future-payment-system` at `919a714` |
| Scope | **Part 1 only:** design tokens and classes, plus the page shell (header, tabs, sticky toolbar, buttons, tags, overflow menu, result pop-ups, dialog anatomy). Tab contents are Part 2. Dialog bodies, the drawer, states and the acceptance set are Part 3. |
| Rules kept | No API, service, SQL, permission or business-rule change. Markup, CSS and presentation JS only. No new colours: the tabs test checks every hex value against the shared kit. Messages stay pop-ups (no banners). |
| Skill check | `payment-ui-builder` skill compared with the spec: no conflict for Part 1. |

## 1. What changed

**Design system** (`fee-setup-tabs.css`, page-scoped):
- **Tokens:** type scale 24/18/16/15/14/13/12 px, 8 px grid, card padding 20, card gap 16, section gap 24, row 48, buttons 36/32, radii 9/12, tag 22.
- **Uppercase:** only table headers (12px/600, .04em). Section, summary, step, category, term-bar and total labels are sentence case.
- **Buttons:**
  - primary = navy `#17477f` fill;
  - a `btn-success` renders as primary (no green buttons);
  - secondary = surface fill, 1px border, navy text (light navy in dark mode);
  - ghost (`fs-btn-ghost`) and icon (`fs-icon-btn`) classes;
  - danger keeps the existing fill;
  - visible focus ring on every button.
- **Overflow menu:**
  - `.fs-more` is a 32px ghost icon button, for Part 2;
  - `.fs-menu` uses Bootstrap's dropdown, with 14px items and `.is-danger` items.
- **Tags:**
  - `.fs-tag` in green, amber, blue, gray, outline and gray-outline variants;
  - the existing `.payment-status` pills on this page take the tag size and drop their icons.
- **Result pop-ups:**
  - only on this page (`html.fs-ui`): 420px, 40px round icon, 16px/600 title, navy OK button;
  - the shared `sms-popup` files are unchanged.
- **Dialog anatomy:**
  - widths: 480px (`fs-w-sm`), 640px (`fs-w-md`), 880px (`fs-w-lg`);
  - max height 85vh, with the body scrolling and the header and footer fixed;
  - title 18px/600, with one 13px muted context line;
  - footer aligned right.

**Page shell** (`fee-setup.php`):
- **Header:**
  - plain "Fee Setup" title, with the icon and the subtitle removed;
  - Schedule tab: "Copy schedule". It is primary only while the term has no versions, otherwise secondary (`fee-setup-schedule.js`).
  - Catalogue tab: "Add group" (primary) plus a "More" menu with Program codes and Set payment priority.
  - Terms tab: "Add academic year". The header "Add Term" is removed; it stays on each academic year.
- **Tabs:** 15px/600, 16px icon, 2px navy underline. On narrow screens the row scrolls sideways.
- **Toolbars:** the three tab toolbars are no longer cards. Each is one sticky row under the navbar. Their contents (one term select, compact filters) are Part 2.
- **Dialogs:**
  - every dialog has its spec width;
  - the uppercase eyebrows ("Confirm", "Not ready", "Fee Catalogue", "Academic Year", …) are removed;
  - where context helps, the dialog shows a context line such as "1st Semester · AY 2026–2027" (`FeeSetupKit.termContext`);
  - the Activate button is primary navy (was green).

## 2. Moved or removed

| Item | Now |
|---|---|
| Subtitle "Set up academic years, terms, and the fee schedule…" | Removed |
| Header "Add Term" | Removed; still on each academic year card |
| Header "Program codes", "Set payment priority" | In the Catalogue "More" menu |
| Title icon | Removed |
| Dialog eyebrows | Removed, or turned into the context line |
| Green "Yes, activate" | Navy primary |

## 3. Not done (later parts)

- **Part 2, the three tabs:**
  - the single term select;
  - the group card layout;
  - removing GRP-/BRK- codes, "Same as group", the Standard tags and the coloured draft card and total;
  - ⋯ menus on cards and rows;
  - Catalogue row actions;
  - the Terms card and toolbar labels.
- **Part 3:**
  - dialog bodies (Edit draft, Activate summary, checks block, Close/Open/Archive, Add group, Reorder, Copy steps);
  - the version history drawer as a list;
  - the loading, empty and error states;
  - responsive actions moved into ⋯;
  - the full before/after acceptance set and the static markup grep.
- **Buttons with icons in the tab contents:** some secondary buttons there still show icons. They are rendered by the tab code and change in Part 2.

## 4. Tests (MariaDB 11.8.8, `innodb_snapshot_isolation` ON, PHP 8.2.12)

| Test | Result |
|---|---|
| **New:** `tests/payment-fee-setup-ui-r1-regression.php` (static) | **PASS 66**. Mutation: putting `btn-success` back on Activate makes it FAIL. File restored, `cmp` identical. |
| Fee Setup tabs, including the no-new-colours check | PASS 39 |
| Legacy view-only | PASS 26 |
| Shared UI port | PASS 7 |
| Fee Setup backend | PASS 55 |
| Academic term service, API, lock order | PASS 165 / 60 / 8 of 8 |
| Fee catalogue, schedule, copy, published | PASS 46 / 50 / 22 / 45 |
| Ledger contract, webhook, cashier OR race, allocation, D-1 snapshot | PASS 71 / 37 / 18 / 24 / 16 |
| **Full suite (85 runs)** | **74 PASS, 0 code failures** |

**`run-academic-term-tests`: SUITE FAIL 1 of 10.**
- The failure is `payment-academic-term-concurrency`, the known FS-T10b flake. It is a timing check: "truly parallel" was 29/30, while every correctness check was 30/30.
- The same test **passed** on its own in the same run, and passed 3 out of 3 re-runs.

**NOT RUN (environment, same as before):**
- 4 payment-history export tests (need `payment_history_test`);
- accounting reporting;
- `managed-billing-run` (needs the Phase 5 migration on the test DB);
- personnel preflight (needs Core);
- the OCR probe;
- School Sales catalogue concurrency (needs a Core `_test` DB).

## 5. Screenshots

**Location:** `docs/payment-rebuild/04-ui/screenshots/fs-ui-r1-part1/{before,after}/`. Kept on disk and not committed (the folder is ignored). Taken with headless Chrome over CDP, 1440 px wide, plus 390 px narrow.

**After (17):**
- schedule (light);
- catalogue, and catalogue with the More menu open;
- terms;
- sticky toolbar while scrolled: it sits at 64 px, right under the navbar;
- schedule and terms in dark mode;
- schedule and catalogue at 390 px;
- success, error and dark pop-ups;
- Add academic year (480 px);
- Activate (640 px, light and dark);
- Edit draft (880 px, 85vh);
- an empty term with "Copy schedule" as primary.

**Before (8):** the same views before the change.

**Measured in the browser:**
- title 24px/600, tabs 15px, dialog titles 18px/600;
- pop-up 420 px with a round icon;
- 0 console errors, 0 `.alert` elements.

**Note:** the "after" set was taken again in the fix-up (section 6), which replaces it.

**Data and harness:** the data was synthetic, made in `pms_payment_db_test` through the real APIs by a local harness:
- the harness is `php -S` plus a router that signs in a local Accounting Admin, using a local copy of the core DB (`pms_core_db_ui_test`);
- the harness lives in the session scratchpad only and is not committed;
- the test DB was backed up first (`backups/pms_payment_db_test-11.8.8-pre-fs-ui-r1-20261117.sql`), then recreated before the suite run.

## 6. Fix-up after owner review (2026-11-18)

Same branch, no Part 2 work. UI only: no API, SQL or permission change.

| # | Owner item | Done |
|---|---|---|
| 1 | Empty term: one primary on the page | The header "Copy schedule" is the only primary. The empty-term card is text only. "Create draft" is secondary, with no icon. Remaining Title Case labels are now sentence case: "Add academic year", "Add term", and the two "Copy schedule needs…" messages. |
| 2 | Activate checks | All pass: one row, "All N checks passed", with a Show/Hide control (`aria-expanded`). Any failure: the list is expanded, failures come first with their reason, and a "1 of 5 checks failed" row heads it. A passed check has no sub-text, except the line count. A failed term check says why ("Drafts can be activated only while the term is Open."). |
| 3 | Edit draft | The order column header is screen-reader text only (no "ORDE/R" wrap). A selected chip has a navy fill and a ✓. Its state stays the native checkbox `checked`, see the note below. The total label is "Group total". |
| 4 | Mobile tabs | Below 576 px the tabs read "Schedule · Catalogue · Terms" with no icons. All three fit: `scrollWidth 332 = clientWidth 332` at 390 px. The full names stay the accessible names (`aria-label`). |
| 5 | Sticky toolbar | Offset 0 inside `.sms-content`, which starts under the 64 px navbar: measured bar top 64 = navbar bottom 64, so there is no gap. Solid page background across the whole content width. A 1px line shows only while stuck (`is-stuck`, set by `fee-setup-common.js`). |
| 6 | "More" button | Same secondary look, open or closed: white fill, `#e5eaf0` border, navy text, 36 px. Cause of the old look: the `.show` state used the hover tint, and the shared `:is(#feeSetupPage, …)` rules carry ID specificity. |
| 7 | Screenshots 01–19 | One fixture for all shots, made through the real APIs: Miscellaneous v1 Active, Laboratory v1 Draft, and Uniform v1 Draft with an archived line in the Open term; one Upcoming term. **Every pop-up is real:** the success pop-up comes from a real activation ("Laboratory v1 is now active. No one was billed."), and the error pop-ups from a real refused save ("An amount cannot be zero. (line 1)"). New shots: 18 (failed check, expanded, failures first) and 19 (all passed, expanded). |

**Note on item 3 (`aria-pressed`):** `aria-pressed` was not added.
- The chips are native checkboxes (`input.btn-check` with a `label`). Screen readers already announce "checked" or "not checked".
- `aria-pressed` is valid only on a button. On a checkbox it is invalid ARIA.
- Turning the chips into toggle buttons would mean changing the editor's event handling. That belongs in Part 3 (Edit draft), if still wanted.

**Count note:** the server sends **5** checks for activation (term open, at least one line, applies-to chosen, no archived breakdown, valid scope values). So the row reads "All 5 checks passed". The number always comes from the server.

**Still Part 2:** two primary buttons on a draft card ("Edit draft" and "Activate"). The spec makes "Edit" secondary in Part 2.

### Fix-up tests (MariaDB 11.8.8, snapshot isolation ON)

| Test | Result |
|---|---|
| `payment-fee-setup-ui-r1-regression` | **PASS 86** (66 + 20 fix-up checks) |
| Fee Setup tabs | PASS 39 |
| `run-academic-term-tests` | **SUITE PASS 10/10** |
| **Full suite (85 runs)** | **75 PASS, 0 FAIL** |

**NOT RUN (environment, as before):**
- 4 payment-history export tests;
- accounting reporting;
- `managed-billing-run` (Phase 5 migration);
- personnel preflight;
- the OCR probe;
- School Sales catalogue concurrency.

**Browser:**
- 19 shots, 0 console errors;
- probes: dialog widths 480/640/880, pop-up 420, `is-stuck` true while scrolled.
