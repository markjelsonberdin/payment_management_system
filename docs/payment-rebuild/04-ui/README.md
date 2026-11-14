# FS-T5a: Academic Terms Tab — Static Mockup

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Authorization | Owner: FS-T5a only. Static UI mockup for owner review and the Figma basis. No backend wiring, no API, no database, no permission changes. Local only, no push. G0 stays NO-GO. |
| Status | Built and screenshotted. **Awaiting owner review.** Not wired to `AcademicTermService`. |
| Data | **All synthetic.** Names such as "Sample Admin A" and IDs such as `SAMPLE-P-0012` are invented. No real student, staff, payment, or term data. |

## Files

| File | Purpose |
|---|---|
| `fs-t5-academic-terms-mockup.html` | The mockup. Open it directly in a browser (`file://`). |
| `assets/fs-t5-mockup.css` | Layout helpers for this tab. Uses only existing tokens (`theme.css`, `app-redesign.css`) and the `payment-status` colours from `payment-components.css`. No new colours. |
| `assets/fs-t5-mockup.js` | Sample data, the J5 rules the screens show, and the review-state jumps. |
| `screenshots/*.png` | One image per state (list below). **Kept on disk only, not committed** (about 4 MB; ignored in `.gitignore`). Regenerate them with headless Chrome and `?shot=1#<state>`. |

The mockup loads the real repository styles by relative path, in the same order as `includes/header.php`: Bootstrap, Inter, Tabler icons (CDN, as in production), `theme.css`, `app-redesign.css`, `payment-components.css`. It uses `payment-page`, `payment-page-header`, `payment-filter-bar`, `payment-empty-state`, `payment-status`, and `payment-modal-section-title` conventions. The sidebar and top bar are simplified stand-ins, not the real `includes/sidebar.php` and `navbar.php`.

## How to review

1. Open the HTML file. The page shows the default sample data.
2. Click any button to walk the flows. Saves, opens, closes, and archives change the sample data in the page only, and reset on reload.
3. Use **Review states** (bottom-right, mockup only) to jump to any state below. Each jump resets the sample data for that state.
4. The **Dark theme** switch in the review panel shows the dark theme. `?theme=dark` does the same.

## Screens and the rules they implement

| # | State (`#hash`) | Screenshot | What it shows | Rule |
|---|---|---|---|---|
| 1 | `#overview` | `01-overview.png` | One **Fee Setup** menu item. Three tabs: Fee Schedule, Fee Catalogue, Academic Terms. Academic Terms is built. Filter bar: search by AY, filter by status (Upcoming included), sort newest or oldest | FS-T1 tab plan; FS-08 (Accounting Admin only, no read-only mode); J5.35, OR-01 |
| 1 | `#tab-schedule` | `02-placeholder-tab.png` | The other two tabs are placeholders only | FS-T7, FS-T8 build them |
| 2 | `#overview` | `01-overview.png` | Academic Years list: label, dates, **derived** status (Upcoming, Active, Completed, Archived), term count. Completed and Archived years are View-only with no Add Term or Edit | J5.18, OR-04, OR-13; D.1b |
| 2 | `#ay-create` | `04-ay-create.png` | Add Academic Year modal: label, start, end, description | J5.13, J5.19 |
| 2 | `#ay-edit-upcoming` | `05-ay-edit-upcoming.png` | Edit an Upcoming year: label and dates editable; reason required | OR-04, J5.19 |
| 2 | `#ay-edit-active` | `06-ay-edit-active-label-locked.png` | Edit an Active year: label locked (a term was opened); dates editable only if every term stays inside | OR-04, I4, `ACADEMIC_YEAR_LABEL_LOCKED` |
| 3 | `#overview` | `01-overview.png` | Terms grouped under each AY: term name, semester, dates, status badge (Upcoming, Open, Closed, Archived). The sample data has exactly one Open term | J5.10, J5.41, D.1 |
| 4 | `#term-create` | `07-term-create.png` | Add Term modal. Fields: AY, semester type, term name, description/remarks, start, end. Only Upcoming or Active years are offered | J5.40, OR-10, J5.12, OR-04 |
| 4 | `#term-edit-upcoming` | `08-term-edit-upcoming.png` | Edit an Upcoming term: every field editable, reason required | D.2, OR-01, OR-05, OR-14, J5.37 |
| 4 | `#term-edit-open` | `09-term-edit-open-locks.png` | Edit an Open term that has billing: AY and semester **locked** ("Fixed once the term is opened"); start and end **locked** ("Billing exists for this term"); name and description editable | D.2, J5.39, OR-09, I4 |
| 5 | `#open-confirm` | `10-open-confirm.png` | Open confirmation summary: AY, term name, semester, dates, current status, and the five checks (required fields, AY accepts terms, dates inside AY, no overlap, no other Open term). Explicit "Yes, open term". The button disables and shows "Opening…" on the first click, so a double-click sends one request | J5.43, J5.41, OR-10c; `openingChecks()`; FS-T1 test row "double-click Open sends one request" |
| 5 | `#open-failed` | `11-open-failed.png` | Open failure: names the conflicting term (1st Semester is Open) and marks the failed check. "Nothing was changed. The term is still Upcoming." | J5.44, `TERM_OPEN_BLOCKED` |
| 6 | `#close-blocked` | `12-close-blocked.png` | Close dialog, **blocked**: each blocker named with its items: pending payment verification, unresolved concerns (including a Rejected concern with no review reason), concerns **not linked to a payment** (block every term), unfinished reconciliation. Close button off. Permanent warning shown | J5.24–J5.26, I1, I2, J5.31; `PaymentTermCloseBlockerReader` codes |
| 6 | `#close-ready` | `13-close-ready.png` | Close dialog, **ready**: all checks passed, the OR-07 manual confirmation checkbox, mandatory reason, "Closing is permanent" warning. Unpaid balances do not block | J5.24, J5.25, OR-07, J5.31, J5.1 (Rev 5) |
| 7 | `#archive-closed` | `14-archive-closed.png` | Archive a Closed term: mandatory reason, permanent warning | J5.28 |
| 7 | `#archive-upcoming` | `15-archive-never-opened.png` | Archive a never-opened Upcoming term: extra warning that the AY + Semester is **retired forever**, and its Draft fees are archived with it | OR-12, J5.9, OR-15(c) |
| 8 | `#details-open` | `16-details-history-open.png` | Term details panel with status history: when, action, by, reason. History is permanent | J5.33 |
| 9 | `#view-closed` | `17-view-only-closed.png` | Closed term: View-only. No Edit. Archive is the only action | J5.32, D.2 |
| 9 | `#view-archived` | `18-view-only-archived.png` | Archived term: View-only. No actions | J5.32, D.2 |
| 9 | all | all | **No Reopen and no Restore button anywhere, not even disabled** | UI-05 (task rule), J5.2, OR-03, J5.32 |
| 10 | `#success` | `19-success-dialog.png` | Success dialog with icon | CLAUDE.md §14 |
| 10 | `#error` | `20-error-dialog.png` | Error dialog with icon (another user changed the term) | CLAUDE.md §14; `ACADEMIC_TERM_CONCURRENCY_CONFLICT` |
| 10 | `#error-fields` | `21-error-missing-fields.png` | Missing-field error as a dialog stacked over the form, not inline | CLAUDE.md §14 |
| 10 | `#empty` | `03-empty-state.png` | Empty state when no academic year exists | CLAUDE.md §14 (clear empty state) |
| — | `#overview?theme=dark` | `22-dark-overview.png`, `23-dark-close-ready.png` | Dark theme | CLAUDE.md §14 |
| — | `#overview` at 500 px | `24-narrow-overview.png` | Narrow layout: table rows stack, actions wrap | CLAUDE.md §14 |

**No banners and no inline alerts.** Every message (success, error, warning, confirmation) is a modal or dialog with an icon. The "permanent" and "retired forever" notes are parts of their confirmation dialogs, not page banners. Field lock hints are small helper text under the field, not alerts. Validation errors open a dialog that lists the fields.

## Wording used on screen

Plain English, per the owner rule. Examples: "This term cannot be opened yet", "Closing is permanent", "Fixed once the term is opened", "Locked. Billing exists for this term." The check and blocker titles are plain-English versions of the service codes, so FS-T5 wiring can map them one to one.

## Owner decisions for FS-T5 (2026-11-14)

Recorded in `../01-decisions/J5_Master_Register_J5.1-J5.50.md` Rev 6.

| Decision | Effect on FS-T5 |
|---|---|
| **Archive Academic Year (J5.16) is included in the Academic Terms tab.** | FS-T5 adds an "Archive" action on each Completed year, with a mandatory reason, a confirmation, and a permanent warning, using `archiveYear` (at least one term, every term Closed or Archived). **Not drawn in this mockup yet**; the Completed year header currently shows "View-only". |
| **ISS-25 resolved:** accounting_officer sees term name and status only inside Billing screens, never the Fee Setup tab (FS-08, OR-11). | Nothing to build now. The Fee Setup tab stays Accounting Admin only. |
| **ISS-06 stays deferred.** Archive readiness uses only confirmed checks. | Term archive: Closed, or Upcoming and never opened (OR-12), reason, confirmation. AY archive: J5.16 checks, reason, confirmation. **Documented gap:** the OR-06 check for remaining non-critical pending activity is not enforced, and the Archive dialogs show no such list, until ISS-06 lists the activity types. This matches `AcademicTermService::archiveTerm`, which already notes the gap. |

## Not in this mockup

- **Archive Academic Year** dialog. Approved for the tab (see above); to be drawn or built in FS-T5.
- Wiring, API, CSRF, server-side RBAC, and real data. All FS-T5.

## Findings during the build

> **Corrected 2026-11-14.** Finding 1 first said `pms-ui` did not exist in the repository. That was wrong: it is missing only on this branch. It exists on `main`.

1. **`pms-ui` is on `main`, not on this branch.** `assets/css/pms-ui.css`, `assets/js/pms-ui.js`, and `includes/ui-components.php` were added on `main` in `e32b3ab8` (2026-11-03), after this branch's base `4447a59`. The mockup uses the kit that is on this branch: Bootstrap 5 + `theme.css` + `app-redesign.css` + `payment-components.css`.
2. **`assets/css/components.css` does not exist on this branch or on `main`.** `assets/js/sms-confirm.js` says the `.sms-confirm-modal` styles live there. The shared pop-up on `main` is `sms-popup` (`assets/css/sms-popup.css`, `assets/js/sms-popup.js`, `smsPopup.notify()` and `smsPopup.confirm()`, added in `a4982b53`). The mockup's dialogs (`fs-dialog`, `fs-dialog-icon`) follow the same structure: icon, title, message, actions. FS-T5 should use `sms-popup` once it is ported to this branch.
3. **Dark theme contrast.** On this branch, `app-redesign.css` fixes `.btn-outline-primary` text at `#17477f` in every theme, which is hard to read on dark surfaces, and form text is faint. Both are already fixed on `main` (`a4982b53` for outline buttons, `1dfe44c8` for form text). The mockup fixes the buttons for this page only, with the `--sms-primary-light` token.
4. **UI-05** is quoted from the task. Its source text is not in the repository; the rule as stated ("no Reopen or Restore buttons anywhere, not even disabled") matches J5.2, OR-03, and J5.32.

## Verification

| Check | Result |
|---|---|
| All 24 screenshots captured with headless Chrome (`--screenshot`, `?shot=1` disables animation) | Done |
| Each state opens the expected dialog or panel (checked with `--dump-dom` on 8 states) | PASS: openModal, closeModal ×2, archiveModal, detailsPanel, termModal + msgModal, none for overview and empty |
| Console errors on those 8 states | 0 |
| No `.alert` or banner markup in the HTML or JS | PASS |
| No Reopen or Restore control | PASS (the word appears only in a code comment) |
| Click-through flows (save, open, close, archive changing the sample data) | **Not tested.** The state jumps call the same functions the buttons call, and `#error-fields` runs the term Save handler, but the confirm handlers that change the sample data were not exercised in a browser |
| Narrow phone width below 500 px | Not captured. Headless Chrome on this machine will not render narrower than about 500 px |

---

# FS-T7–T9: Fee Schedule, Fee Catalogue, Copy Schedule — Static Mockup

| Field | Value |
|---|---|
| Date | 2026-11-14 |
| Basis | The owner's preferred design (`code.html` + screenshot, 2026-11-14), built from the UI prompt for frames 1, 2, 5, 6 |
| Status | Built and screenshotted. **Awaiting owner review.** Not wired to `FeeCatalogService` or a version service. |
| Data | **All synthetic** (codes such as `GRP-4F21A9`, names such as "Sample Admin A"). |

## Files

| File | Purpose |
|---|---|
| `fs-t7-t9-fee-setup-mockup.html` | The mockup. Open it directly (`file://`). **Review states** (bottom-right) jumps to every state; the Dark theme switch is inside it |
| `assets/fs-t7-mockup.css` | Page styles on top of `fs-t5-mockup.css`; existing tokens and the payment-status palette only |
| `assets/fs-t7-mockup.js` | Sample data, rules, and review states. Money is handled as strings and whole centavos (no floating point) |
| `screenshots/fs-t7-t9/*.png` | 27 states + 4 dark + 3 phone (390 px). Gitignored |

## What was kept from the preferred design

Header with Copy Schedule; term bar (AY, semester, status pill); categories as headings with "N groups scheduled"; group cards with priority chip, name, code, version pill, "Applies to", group total on the right, and actions; the Draft card tinted amber; lines table; the dashed "no schedule yet" card; Edit Draft with live total and reason; Activate confirmation; version history drawer; Copy Schedule; Add group; archive with reason; payment priority; reorder breakdowns; program codes drawer; loading, empty, error, and view-only states; light, dark, and phone.

## What was changed, and why (approved rules win)

| Preferred design | Mockup | Rule |
|---|---|---|
| Tailwind CDN, its own colours | Bootstrap + `theme.css` + `app-redesign.css` + `payment-components.css` + `sms-popup` | Batch UI rule: existing kit only, no new colours |
| Own pop-up markup | The real `smsPopup.notify` / `smsPopup.confirm` | CLAUDE.md §14 |
| Activate: "Zero-Billing Integrity… will immediately make this breakdown effective for upcoming student enrollment bills"; "Previous version archived" | "Activating does not bill anyone. Bills already made stay the same. The current active version becomes **Superseded**"; summary, lines, and four checks; not-ready view | FS-02 rules 3, 6; FS-07 rule 2 |
| Activate asks for a reason | Confirmation only | No reason rule for activation in FS-02 (reason is required for edits and archives) |
| Edit Draft: applicability shown as fixed chips; amounts only | Programs and Year levels each chosen explicitly ("All" or exact values), nothing pre-selected; behaviour, per-line "Same as group / Narrow" (inside the group's choice), order up/down, add and remove lines | FS-07 rule 1, J2, J4, FS-05 |
| Number inputs summed with `parseFloat` | Text inputs parsed as strings into centavos; 0 and more than 2 decimals rejected | FS-04, FS-T1 review fix #3 |
| Per-line "Status" column (Active / Pending Activation) | Removed; the version has the status | Lines have no status of their own |
| Top "History Drawer" button | History per group (clock button on each card) | History belongs to one group |
| Activate always enabled | Disabled in an Upcoming term with the hint "Activate when the term is open" | OR-15 |
| Copy Schedule: one step, fixed target | Step 1: source (Closed/Archived only, same semester of the previous year suggested) and target (Upcoming/Open); step 2: what is copied, groups skipped, archived breakdowns skipped (warning) | FS-02 Copy Schedule rules 1–7 |
| Archive item: "This is permanent" | Catalogue archive: "You can restore it later"; draft archive: permanent | FS-01 rules 3–4 vs FS-02 rule 4 |
| Add group: "Exclude…" checkbox (unchecked by default) | Yes / No radio, nothing pre-selected; category fixed note | FS-09 rule 10 (explicit choice) |
| Payment priority: a fixed list | Number per group, duplicates rejected, blank allowed | FS-05 |
| Program codes: "Active Registrar Programs", `BSCrim` | Admin list with add (capitals, no spaces) and archive | OD-2, OD-11 |
| Tuition: "Billed directly upon course assessment generation" | "Tuition is per unit… set up later… Until then, tuition is not billed." | FS-09 rule 3 |
| Empty term: "start with default groups"; error: "central accounting database" | Plain wording; no default groups exist | Plain English rule |
| Academic Terms tab redesigned (Archive on an Open term, "Setup Schedule", "Audit Logs") | Kept as built in FS-T5b | Approved FS-T5a mockup; J5.28 (an Open term cannot be archived) |

## Verification

| Check | Result |
|---|---|
| 27 review states + dark + 390 px captured with headless Chrome over CDP | Done |
| Console errors across all states | 0 |
| `.alert` elements | none |
| Click-through flows (save, activate, copy, catalogue actions) | Work in the page with sample data; reset on reload. Not connected to any service |
