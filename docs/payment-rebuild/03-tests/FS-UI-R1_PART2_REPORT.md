# FS-UI-R1 Part 2: The Three Tab Contents (Report)

| Field | Value |
|---|---|
| Date | 2026-11-18 |
| Spec | `docs/payment-rebuild/04-ui/FS-UI-R1_SPEC.md`, tabs 1–3; owner list of 2026-11-18 |
| Branch | `ui/fs-ui-r1-part2`, from `ui/fs-ui-r1-part1` at `9fe390d` |
| Scope | Presentation only. **Not changed:** server logic, API responses, validation, permissions and FS-01..FS-07 behaviour. Every confirmation dialog is kept. Part 3 is not started. |

## 1. What changed

### Global
- **Tab labels:** the label is now one inline run, so "Fee Schedule" has exactly one normal space. The browser measures 3.8 px between the words; before, the 8 px flex gap split them.
- **Secondary buttons:** text only, everywhere on the page. This includes "Try again" and the "Add" button in Edit draft. Only primary, danger and icon-only buttons have icons. Icon-only buttons keep an `aria-label` and a tooltip (`title`).
- **No GRP-/BRK- codes in lists or tables.** This covers schedule cards and lines, catalogue groups and rows, and the Edit draft lines. The group code now shows only in the version history drawer, under the group name.

### Fee Schedule
- **Toolbar:** one Term select, grouped by academic year, newest first ("1st Semester · AY 2026–2027"), with the status tag beside it. The sentence "Drafts can be activated in this term." is removed. The Upcoming and closed-term hints stay.
- **Card actions:** one primary per card.
  - Draft: "Edit draft" and "Archive draft" are secondary; "Activate" is primary (disabled with a tooltip outside an Open term).
  - Active: "Make a new draft" is secondary.
  - Version history is an icon-only ghost button.
- **No coloured card or total:** the draft card background and the orange draft total are gone. The "Draft · v1" tag shows the state.
- **Header:**
  - name and version tag ("Active · v1"), with the applies-to line as 13px muted text;
  - "Total" label;
  - the description lines under each category are removed;
  - "Not included in enrollment payments" is a gray outline tag.
- **Lines:**
  - columns are Fee · Behavior · Applies to · Amount, with Amount last, right-aligned, 120 px, and fixed widths so all cards line up;
  - Behavior shows a tag only when it is not Standard ("One-Time", navy outline);
  - Applies to shows only the narrowed part ("1st year", "BSCS only"); it is empty when the line is the same as the group.
- **Priority:** "Priority not set" is muted text. A set priority stays a tag.
- **Version history:**
  - a 480 px right drawer (offcanvas, not a modal) with a list instead of a table;
  - each item shows the version, status tag and total, the term, and "Activated Nov 18, 2026, 10:58 AM by …" (or "Not activated");
  - no horizontal scroll;
  - footer note "History can't be edited.";
  - dates are formatted from the server string, never through `Date()`.

### Fee Catalogue
- **Tags:** no "Active" tag on groups or rows. Only "Archived".
- **Group header:** "Edit" and "Add breakdown" are visible (secondary). A "⋯" menu holds "Reorder" (only with two or more active breakdowns) and "Archive" (danger, last). An archived group shows "Restore".
- **Rows:** order number, then name, then the Archived tag when needed, then a row "⋯" menu with Rename and Archive (danger), or Restore for an archived row.
- **Toolbar:** "Show archived". The long sentence is now the tooltip.

### Academic Terms
- **Each row:** one visible contextual action plus a "⋯" menu.
  - Contextual action: Upcoming → "Open"; Open → "Close"; Closed/Archived → none.
  - Menu: "Details" (or "View details"), "Edit" (Upcoming/Open), and "Archive" (danger, only when OR-12 allows).
  - Actions never wrap: measured on one line at 1440 and 390 px.
- **Confirmations:**
  - Open, Close, Archive and Archive year still call `startOpen`, `startClose`, `startArchive` and `startAyArchive`, the existing confirmation dialogs.
  - No Reopen or Restore control was added.
- **Columns:**
  - the Semester column is removed;
  - the Term column shows "1st Semester";
  - a custom term name shows as a muted second line only when it differs from "<semester>, AY <year>";
  - the term description stays in Details.
- **Year header:** "Add term" is visible; "Edit" and "Archive year" are in the "⋯" menu.
- **J5.35 search, filter and sort:** unchanged. Same markup and handlers; the regression checks the exact handler line.

### The "⋯" menu (`FeeSetupKit.moreMenu`)
- **What it is:** a 32 px ghost button (`aria-label="More actions for <name>"`, tooltip "More actions") and a Bootstrap 5.3 dropdown with button items. Destructive items go last, after a divider, in the danger colour.
- **Not clipped:** Popper `strategy: fixed`, so the menu is not clipped by a scrolling table.
- **Keyboard (measured in the browser):**
  - Enter opens the menu (`aria-expanded="true"`);
  - ArrowDown moves to "Details", then "Edit";
  - Esc closes it and returns focus to the "⋯" button.

## 2. Tests (MariaDB 11.8.8, `innodb_snapshot_isolation` ON)

| Test | Result |
|---|---|
| `payment-fee-setup-ui-r1-regression` | **PASS 123** (86 + 37 part 2 checks) |
| Mutation: "Edit draft" made primary again | FAIL as expected ("Activate is the only primary"); file restored, `cmp` identical |
| Mutation: a BRK code put back in a catalogue row | FAIL as expected ("no GRP-/BRK- codes in lists"); file restored, `cmp` identical |
| Fee Setup tabs (RBAC, flag, no banners, escaping, no new colours) | PASS 39 |
| Legacy view-only, shared UI, Fee Setup backend | PASS 26 / 7 / 55 |
| `run-academic-term-tests` | **SUITE PASS 10/10** |
| **Full suite (85 runs)** | **75 PASS, 0 FAIL** |

**NOT RUN (environment, as before):**
- 4 payment-history export tests;
- accounting reporting;
- `managed-billing-run` (Phase 5 migration);
- personnel preflight;
- the OCR probe;
- School Sales catalogue concurrency.

The part 2 checks cover:
- codes, "Same as group", Standard tags and icons on secondary buttons are gone;
- one primary per card;
- the history drawer;
- the "⋯" menu markup (toggle, `aria-label`, tooltip, button items, fixed strategy);
- tab label spacing;
- no Semester column;
- J5.35 kept;
- confirmations kept.

## 3. Screenshots and browser evidence

**Location:** `docs/payment-rebuild/04-ui/screenshots/fs-ui-r1-part2/`. 23 PNG files plus `browser-probes.json`. Kept on disk only (the folder is ignored).

**Shots:**
- 01–19: same fixture as the Part 1 fix-up;
- 20: version drawer;
- 21: catalogue row menu;
- 22: terms row menu, opened with the keyboard;
- 23: terms at 390 px.

**Fixture:** made through the real APIs on `pms_payment_db_test`:
- Miscellaneous v1 Active;
- Uniform v1 Draft with an archived line;
- Laboratory v1 Draft;
- an Open term and an Upcoming term.

Shot 10 activates Laboratory for real ("Laboratory v1 is now active. No one was billed."), so it runs last.

**Measured:**

| Measure | Result |
|---|---|
| Codes in the schedule | 0 |
| "Same as group" on the page | none |
| Standard tags | 0 |
| Secondary buttons with an icon | 0 |
| Primaries per card | Miscellaneous 0, Uniform 1, Laboratory 1 |
| Total colour | normal heading colour on every card |
| Drawer | 480 px, offcanvas, no modal open, no horizontal scroll |
| Terms headers | Term, Dates, Status, (actions) |
| Tabs at 390 px | fit |
| Console errors | 0 |

**Harness user:** shown as "UI Harness". The local core-DB copy `pms_core_db_ui_test` was changed so no real name appears in the screenshots. The dev `pms_core_db` was not touched.

## 4. Not done (Part 3)

- **Dialog bodies:**
  - Edit draft: the "Applies to" layout without boxes, the "Nothing is chosen for you…" hint, the "Same as group" select default, the drag handle;
  - Activate summary without table borders, plus the Draft→Active diagram;
  - Open, Close, Archive, Add group, Reorder and Copy steps.
- **Details drawer:** still a table, with icons removed from its secondary buttons.
- **States:** the loading, empty and error states (skeletons, Retry pop-up).
- **Narrow screens:** below 768 px, actions moved into ⋯.
- **Acceptance:** the full before/after acceptance set and the rendered-markup grep test.
