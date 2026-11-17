# FS-T1: Fee Setup Gap Analysis and Implementation Plan

| Item | Value |
|---|---|
| Task | FS-T1, read-only gap analysis and plan |
| Date | 2026-11-13 |
| Gate | G0 = NO-GO, P1 = UNAUTHORIZED. This document authorizes nothing. |
| Status of every proposal below | PROPOSED, pending review by the project owner |
| Code, SQL, or database changes made | None |
| Revision | **Rev 4, 2026-11-14**: the later decisions (OR-15, FS-01, FS-07, FS-09) are applied to the body; OD-11 answered; review fixes #1 (L5 scope), #3 (no float), #4 (line order) added; the NULL-passes-CHECK rule made general; `row_version` kept only where it is needed. Rev 3 (2026-11-13) answered OD-2, OD-5, OD-7, OD-8, OD-9. Rev 2 applied the owner's review "FS-T1 Review — Mga Sagot at Puna". See section 13 for what changed. |
| Commit target | A branch made from `rebuild/future-payment-system`, **not** `claude/adoring-shannon-5re0km` / PR #21 (OD-10, answered). |

> **Repository copy, 2026-11-13.** Copied from the Project document (Rev 3). Two changes were made, both marked "updated 2026-11-13 (OR-15)": the FS-T8 and FS-T9 rows of the test plan (section 8), as the owner's handoff required. Everything else is the Rev 3 text.
>
> **Later decisions win over this document.** The rules below were approved after Rev 3. They are recorded in `FS_Fee_Setup_Decisions_FS-01_to_FS-09.md` and `J5_Master_Register_J5.1-J5.50.md` (Rev 4) in this folder. The affected text below is kept as written, for history.
>
> | FS-T1 Rev 3 text | Now | Later decision |
> |---|---|---|
> | Versions only in the Open term (section 5.2 FS-02 row, section 6.3 enforcement row "Versions only in an OPEN term", R6, OD-6); Copy Schedule target must be Open | **Superseded.** Draft versions may be created and edited, and Copy Schedule may target, an **Upcoming or Open** term. Activation and assessments stay Open-only. Drafts do not lock term dates; they stay with the term on AY or semester correction, are archived with an unused Upcoming term, and stay Drafts when the term opens | J5 OR-15 (amends J5.7 rule 6), FS-02 rules 1 and 8, Copy Schedule rule 2 |
> | Copy Schedule source (section 5.2) | **Added.** The default source offered is the same semester of the previous AY; Accounting Admin may pick another | FS-02 Copy Schedule rule 1 |
> | J2 "default All" (section 5.1); `applies_to_all_programs` and `applies_to_all_year_levels` `DEFAULT 1` (section 6.3) | **Superseded.** No default. Accounting Admin chooses each dimension explicitly (specific values or "All"); blank never means All; the activation confirmation shows the applicability in plain words. The proposed column defaults must change when migration B is written (FS-T6) | FS-07 rules 1 and 2 |
> | OD-5 "configured as a Fixed amount for now" (sections 5.1, 6.4.1, 11) | **Superseded.** No shared Fixed tuition. Until the Registrar units contract exists, Accounting Officer encodes each student's units from the COR, with the COR reference stored and audited | FS-09 rule 3 |
> | OD-12 (fractional units) | **Partly answered.** Units are whole numbers. Still open: lecture + lab, or lab only | FS-09 rule 2 and Open list |
> | OD-13 (does enrollment priority include tuition?) | **Answered.** No. A Fee Group flag `excluded_from_enrollment_priority` on the Tuition group, snapshotted on each billing item, replaces the `category_id = 1` checks. Enrollment-priority allocation is used only at the Cashier at enrollment | FS-09 rules 10 and 11 |
> | FS-T15, N12, R12 (allow online tuition) | **Clarified.** Online (PayMongo) is post-enrollment only; the student pays selected items, which may include the tuition excess; the amount must equal the outstanding balance of the selected items exactly; never enrollment priority. Backend-enforced | FS-09 rules 14 and 15 |
> | Tuition and EJA (not covered in Rev 3) | **Added.** EJA is a built-in Tuition rule: an automatic Billing grant line = min(tuition, cap), cap ₱10,500 per student per semester (configuration), snapshotted on each billing. Tuition billing and the grant line ship in the same release. Cashier overpayment: credit (applied in the same transaction) or change; no stored credit | FS-09 rules 4 to 8 and 12 |
> | FS-01 rows (section 5.2) | **Extended.** Accounting Admin may also **create** Fee Groups under the two fixed categories | FS-01 rule 1 |
> | J4 and the removal of Optional, Manual, Required (sections 5.1, 5.6, FS-T10) | **Confirmed.** J4 supersedes the 2026-11-08 Required/Optional decision | FS reconciliation #1 |
> | OD-11 (who maintains the program list) | **Answered 2026-11-14 (owner):** accounting_admin, through `fee.manage` | FS-08 |
>
> **Rev 4 (2026-11-14):** the rows above are now applied in the body (sections 5, 6, 8, 10, 11), marked "Rev 4". Section 13 lists every change. The Rev 3 wording that they replace is kept only where it explains history.

Labels used throughout:
- **ACTUAL**: verified by reading the file at the commit named in section 1.
- **TARGET**: an approved rule from the handoff (sections 3 to 5).
- **PROPOSED**: my recommendation, not approved.
- **NOT TESTED**: nothing was executed against a database.

---

## 1. Git state and source baseline

### 1.1 What was verified (ACTUAL)

| Check | Result |
|---|---|
| `git rev-parse --show-toplevel` | `/home/user/payment_management_system` (a cloud container clone) |
| `git branch --show-current` | `claude/adoring-shannon-5re0km` |
| `git log -1 --oneline` | `e7e5b2c Separate Student Billing from student payment and balance settlement` |
| `git status --short` | clean before this file was written |
| Recorded baseline `4447a59a28499a51e01409dd404366d8e5df18ae` | **Exists.** 2026-10-25, "Validate PayMongo credential mode before readiness". It is an ancestor of `main` and of this branch. |
| `main` (`80dcc2b`) vs baseline | `main` is **36 commits ahead** of `4447a59`. |
| Branch `rebuild/future-payment-system` | **Not on the remote.** The only remote rebuild branch is `rebuild/01-payment-staff-access-foundation` (`998178b`). |
| `docs/fee-setup/` | **Did not exist.** The three decision documents are not in the repository. |

### 1.2 Differences from the handoff (section 2)

1. **Different worktree.** The handoff names `D:\Payment-Rebuild-Lab\workspace\payment-future-system`. This analysis ran in a cloud clone. I cannot see that Windows worktree.
2. **Different branch.** `rebuild/future-payment-system` is not pushed. If it has local commits after `4447a59`, this analysis does not include them.
3. **Missing decision documents.** `J5_Master_Register_J5.1-J5.50.md`, `Fee_Setup_Decisions_FS-01_FS-06.md`, and `fee-setup-ui.html` are not in the repository. The approved rules were taken **only from the handoff summary** (sections 3 to 5). Anything the summary leaves out is listed as open.

### 1.3 How the ambiguity was handled

All code analysis was done on an extracted snapshot of the recorded baseline `4447a59` (`git archive`, read-only, in a scratch folder; the repository was not modified). I then compared it with `main` `80dcc2b` for every fee-related file:

| File | Baseline vs `main` |
|---|---|
| `FeeSetupService.php`, `api/accounting/fee-setup.php`, `fee-setup.js`, `fee-setup.css` | identical |
| `ManagedStandardAssessmentService.php`, `ManagedStandardAssessmentWriter.php`, `ManagedBillingRunService.php`, `PaymentAllocationService.php`, `PaymentValidationService.php` | identical |
| All fee and managed-billing migrations | identical |
| `pages/accounting/fee-setup-configuration.php` | cosmetic only: header text and badge, 7 lines |
| `fetch_collection_billing.php` | changed, but the `JOIN fee_categories` at line 72 is the same on both |
| `student-portal/pages/account-balance.php` | changed (17 lines); live `fee_categories` join present on both |
| `includes/authentication.php`, `config/config.php` | changed; `fee.*` grants and the menu entry are the same on both |

**Conclusion:** the findings below hold for both `4447a59` and `main`. Line numbers refer to `4447a59` unless marked "main".

**Re-verify step (required before FS-T3):** run `git log --oneline 4447a59..HEAD` on `rebuild/future-payment-system` in the Windows worktree. If it prints any commits that touch the files above, re-check the affected rows.

---

## 2. Files inspected

| Area | Files |
|---|---|
| Service | `modules/payment/includes/FeeSetupService.php` (947 lines) |
| API | `modules/payment/api/accounting/fee-setup.php` (122) |
| Page / JS | `modules/payment/pages/accounting/fee-setup-configuration.php` (151), `assets/js/fee-setup.js` (511) |
| Billing | `ManagedStandardAssessmentService.php` (121), `ManagedStandardAssessmentWriter.php` (59), `ManagedBillingRunService.php` (141), `BillingService.php` (selected lines) |
| Payment | `PaymentAllocationService.php:195-225`, `PaymentValidationService.php:60-112`, `api/fetch_collection_billing.php:60-80`, `api/cashier-dashboard-data.php:122-127` |
| Reports / portal | `AccountingReportingService.php:10`, `AccountingReportingPageService.php:83`, `student-portal/pages/account-balance.php:84-156` |
| RBAC / menu | `includes/authentication.php:370-395, 1775, 1808-1815`; `config/config.php:297-319` |
| Audit | `includes/StructuredActivityAuditWriter.php`; `phase5b-catalog-audit-outbox-contract.md`; `phase5b-school-sales-foundation-migration.sql:144-183` |
| Migrations | `add_fee_setup_database_foundation.sql`, `add_unique_fee_version_term.sql`, `preflight_fee_version_term_conflicts.sql`, `rollback_*`, `allow_fee_billing_per_year_level.sql`, `managed-billing-migration.sql`, `payment_db_triggers.sql`, `phase5b-school-sales-foundation-migration.sql` |
| Base schema | `tests/fixtures/accounting-reporting-test-schema.sql`. This is the only versioned base schema in the repository; the production schema is not committed. |
| UI tokens | `assets/css/app-redesign.css:4` (`--sms-primary: #17477f`), `modules/payment/assets/css/payment-components.css` (exists) |

**Not found in the repository:**
- a canonical P0–P9 task register;
- `TRANSITION_STATUS.md`;
- any `academic_years` or `academic_terms` table.

---

## 3. Current schema map (ACTUAL, from migrations and fixture)

> These migrations say "PREPARE ONLY" in their headers. **Which of them are applied in the dev and production databases is unknown** (Phase 0).

```
fee_categories (legacy)       category_id, category_name, priority_order, status
   ▲ ON DELETE SET NULL         used by allocation priority, cashier, reports, student portal
fees                          fee_id INT UNSIGNED, fee_code (unique), category_id (nullable),
   │                            fee_type_id, fee_name VARCHAR(100), default_amount, is_required,
   │                            status, identity_status ENUM(Active,Archived), description
   ├── fee_type_id ──► fee_types (8 seeded rows) ──► fee_groups (2 rows: ACADEMIC, NON_ACADEMIC)
   ▼
fee_versions                  ONE VERSION PER FEE per AY + semester
                                academic_year VARCHAR(20) (free text), semester ENUM(1st,2nd,Summer),
                                amount DECIMAL(10,2) CHECK >= 0,
                                behavior ENUM(Standard,One-Time,Optional,Manual), is_required,
                                effective_status ENUM(Draft,Active,Archived),
                                UNIQUE(active_fee_id, academic_year, semester)   [one Active]
                                UNIQUE(fee_id, academic_year, semester)          [uq_fee_versions_term]
   ▼
fee_applicability             per fee version: (course, year_level) pairs with explicit All flags

billing                       billing_id, student_id, billing_type ENUM(Enrollment,Assessment,Adjustment),
                                academic_year, semester, total_amount, discount_amount,
                                remaining_balance, billing_status
billing_items                 billing_id (FK ON DELETE CASCADE), fee_id (FK NOT NULL), fee_name,
                                source_context, amount, paid_amount, remaining_amount, status,
                                fee_version_id (managed), UNIQUE(billing_id, fee_version_id)
managed_assessment_headers    UNIQUE(student_id, academic_year, semester)
payment_audit_outbox          durable audit outbox (School Sales, Phase 5B)
```

Key types to match in any new FK (ACTUAL, fixture): `fees.fee_id`, `billing.billing_id`, `billing_items.billing_item_id`, and `students.student_id` are all `INT(10) UNSIGNED`; `fee_versions.fee_version_id` is `BIGINT(20) UNSIGNED`. The fee tables use `utf8mb4_general_ci`; the newer Phase 5B tables use `utf8mb4_uca1400_ai_ci`.

---

## 4. Audit leads from 2026-11-04, re-verified

| # | Lead | Result | Evidence |
|---|---|---|---|
| L1 | `fee_versions` is per fee, not per group | **ACTUAL** | `add_fee_setup_database_foundation.sql:43-70`; `FeeSetupService::createDraftVersion` (342) takes a `feeId` |
| L2 | `fee_groups` holds ACADEMIC / NON_ACADEMIC (effectively the new categories) | **ACTUAL** | foundation `:104-106` |
| L3 | `fee_types` seeded with Laboratory as a type and Supplementary under ACADEMIC | **ACTUAL** | foundation `:111` (LABORATORY), `:113` (SUPPLEMENTARY under ACADEMIC) |
| L4 | **HIGH:** a managed fee with `category_id = NULL` disappears from cashier, allocation, and payment validation | **ACTUAL**, and wider than reported | `FeeSetupService.php:230-232` inserts `category_id` = NULL. INNER JOIN in `PaymentAllocationService.php:205,216` and `fetch_collection_billing.php:72`. `PaymentValidationService.php:83` rejects NULL as "uncategorized" online. `:105` `f.category_id != 1` evaluates to NULL, so these items drop out of the enrollment-priority sum. |
| L5 | **HIGH:** assessment duplicate check uses `fee_version_id` only, so a new version can double-charge | **ACTUAL** (latent today) | `ManagedStandardAssessmentService.php:98,117`; `ManagedStandardAssessmentWriter.php:38`; `managed-billing-migration.sql:8`. Today `uq_fee_versions_term` blocks a second version in the same term, which hides the bug. **It becomes live the moment FS-02 Superseded is allowed.** If `uq_fee_versions_term` is not applied in a database, it is already live there (archive v1, activate v2). |
| L6 | **HIGH:** `uq_fee_versions_term` permanently reserves a term once a version is archived | **ACTUAL** | `add_unique_fee_version_term.sql:3-4`; also enforced in code: `FeeSetupService::assertVersionTermAvailable` (865-884) has no status filter |
| L7 | Billing snapshots name and amount, but reads category and description live | **ACTUAL** | Snapshot: `ManagedStandardAssessmentWriter.php:35,40`. Live category: `account-balance.php:86-89`, `AccountingReportingService.php:10`, `PaymentAllocationService.php:205`. Live description: `account-balance.php:86` (`f.description`) |
| L8 | `logActivity` runs after commit and swallows failures | **ACTUAL** | `FeeSetupService.php:936-944` catches and only logs to `error_log`; called after `commit()`, e.g. `:236` then `:245`. Wired to `logActivity` in `fee-setup.php:46-47`. |
| L9 | Float conversion in money parsing | **ACTUAL** | `FeeSetupService.php:729` `round((float) …)`; `:146,198,564,894`; `ManagedStandardAssessmentService.php:78`; `ManagedStandardAssessmentWriter.php:53` (header recalculation in float) |
| L10 | No adjustment workflow (`Adjustment` enum, no writer, no table) | **ACTUAL** | `billing_type` has 'Adjustment' (fixture). No adjustment table or service found. `BillingService::appendFeesToBilling` (154-159) **appends items to an existing billing** and recalculates totals. This is a legacy edit-in-place path, not an adjustment workflow. |
| L11 | No Academic Term entity | **ACTUAL** | No `academic_years` or `academic_terms` anywhere. AY is free text checked by regex (`FeeSetupService.php:719`, `ManagedBillingRunService.php:87`) |
| L12 | Version editor: free-text AY, Optional/Manual, Required?, `min="0"` | **ACTUAL** | `fee-setup-configuration.php:111`; the same controls exist in the legacy modal (`:138`) |

**New findings (not in the 2026-11-04 audit):**

| # | Finding | Evidence |
|---|---|---|
| N1 | A breakdown's name **cannot be renamed** after first activation. This conflicts with FS-01. | `FeeSetupService.php:257-262` (`IDENTITY_LOCKED`) |
| N2 | Archiving a breakdown requires archiving all its Draft and Active versions first, and **there is no restore**. Under FS-01, archive should affect future Drafts only. | `FeeSetupService.php:323-331`; no restore method exists |
| N3 | A fee version can be activated for **any** AY string. FS-02 says versions exist only for the Open term. | `versionPayload` 716-744; `activateVersion` 426-466 |
| N4 | One-Time fees require Accounting selection (`ONE_TIME_ELIGIBLE` is reviewable). J4 says every breakdown is mandatory. | `ManagedStandardAssessmentService.php:100` |
| N5 | `billing_items` → `billing` uses **ON DELETE CASCADE**, which puts financial history at risk. Owner review: change it to **RESTRICT** in FS-T12 (migration C), because financial records are append-only. | fixture `billing_items_ibfk_1` |
| N6 | The managed writer **rewrites** `billing.total_amount`, `remaining_balance`, and `billing_status`. This conflicts with ISS-16, under which the balance must be derivable and the original billing never edited. | `ManagedStandardAssessmentWriter.php:51-55` |
| N7 | `payment_audit_outbox` already exists as a design: catalog mutation and audit row commit together in the Payment DB, then are delivered to Core asynchronously. It can be reused to fix L8 without inventing anything new. | `phase5b-catalog-audit-outbox-contract.md`; DDL `phase5b-school-sales-foundation-migration.sql:144-183` |
| N8 | A migration header names the production target as MariaDB **11.8.8**. This is a claim in a file, not verified by me. If true, `uca1400` collations and all features proposed here are supported. | `phase5b-school-sales-foundation-migration.sql:3` |
| N9 | The repository rules file says "modular monolith". `CLAUDE.md`, the skills, and FS-06 say microservices with module-owned tables. FS-06 is treated here as the approved rule. **Fixed 2026-11-14:** the rules file and the worktree `CLAUDE.md` §3 now say microservices-first (owner). | `modules/payment/.agents/rules/payment-system.md` |
| N10 | `docs/bpa/README.md` AD-1 and FS-1 still say "four canonical categories". This conflicts with J1 (two categories). The docs need updating in a separate documentation task. | `docs/bpa/README.md` |
| N11 | **No local program list exists anywhere.** School Sales gets valid programs and year levels only from Registrar active cohorts over REST, and **fails closed** (`CANONICAL_APPLICABILITY_SOURCE_UNAVAILABLE`) when Registrar is not configured. Its comment says "no local program list is invented". Format used: program code = `strtoupper(trim(...))`, non-empty; year level = one of the strings `'1'`, `'2'`, `'3'`, `'4'`. | `SchoolSalesApplicabilityScopeProvider.php:14-68` (interface `:7-12`); `RegistrarCohortClient.php:51-68` (cohorts endpoint `/enrollment/cohorts`, needs `REGISTRAR_API_BASE_URL` or explicit endpoints, `:20-25, 80-90`) |
| N12 | **Tuition is blocked online in four places**, all keyed on legacy `category_id = 1`: the online validator, the general validator, the enrollment-priority allocation, and the student portal. | `OnlinePaymentValidationService.php:29-32` (message: "Tuition is covered by the EJA Foundation"); `PaymentValidationService.php:83, 105`; `PaymentAllocationService.php` excludes `TUITION_CATEGORY_ID = 1` (`:10`) in `ENROLLMENT_PRIORITY` (`:211-222`) and in Online `SPECIFIC_ITEM` (`:228-231`); `student-portal/pages/account-balance.php:136, 156` ("Skip Tuition") |
| N13 | **No source of enrolled units exists.** `RegistrarCohortClient` returns AY, semester, status, program, and year level; `BillingStudentContext` has no units field; no Payment code reads units. | `RegistrarCohortClient.php:27-68`; `BillingStudentContext.php:12-24` |

---

## 5. Gap matrix

Columns: approved rule (TARGET) → current behaviour (ACTUAL, file:line) → change needed (PROPOSED) → risk.

### 5.1 Hierarchy, pricing, behavior (J1–J4, FS-04)

| Rule | Current | Change | Risk |
|---|---|---|---|
| J1: exactly two fixed categories, no CRUD | `fee_groups` rows ACADEMIC/NON_ACADEMIC with an `Active/Inactive` status (foundation `:6-17,104-106`). No UI CRUD exists, but the table permits more rows. | `category_code ENUM('ACADEMIC','NON_ACADEMIC')` on the new group table. Two values, enforced by the database, no table. | Low |
| J1: Misc and Supplementary are **groups** | `fee_types`: MISCELLANEOUS (Non-Academic), SUPPLEMENTARY under **Academic**, LABORATORY as its own type (foundation `:108-123`) | New `fee_catalog_groups`. Do not reuse `fee_types` (wrong seed, and its name clashes). | Medium: seed confusion if reused |
| J1: breakdowns sit under a group | `fees` rows link to a `fee_type`, but each has its **own** version and amount (L1) | Reuse `fees` as the **breakdown master** (keeps `billing_items.fee_id` FK and One-Time history keyed by `fee_id`). Add `fee_catalog_group_id`. | Medium: `fees` carries legacy columns |
| J1: group total always computed | No group total exists anywhere (service, API, JS) | Computed as `SUM(amount)` of the version's lines; never stored, never editable | Low |
| J2 + **FS-07 (Rev 4): group applicability on program and year level, no default; each dimension is chosen explicitly (specific values or "All"); blank never means All**; breakdown may only narrow | Per-fee-version (course, year) **pairs** (`fee_applicability`, foundation `:72-102`); matching in `ManagedStandardAssessmentService.php:107-116` | Per-dimension scope on the group version; line-level "inherit or narrow"; subset check in the service at save and at activation | Medium: subset rule is service-only |
| J3: one amount per breakdown per version | One amount per fee version | Amount on the breakdown line | Low |
| **FS-09 rules 1–3, 9 (Rev 4; supersedes OD-5's "Fixed amount for now"): tuition = billable units × rate per unit; units are whole numbers; units are outside the Payment system (Registrar owns them); until the Registrar units contract exists, tuition is not assessed** | No per-unit support; no units source (N13) | **No tuition line is assessed** before the units contract (FS-T13 must skip tuition). Per-unit lines come only with migration D (section 6.4.1, FS-T16). The rate is entered by Accounting Admin, **never hardcoded or seeded**. The Payment system never creates, encodes, or edits units. | Medium: tuition excess is not billed until DEF-11 |
| **FS-09 rule 10 (Rev 4): enrollment priority excludes tuition through a Fee Group flag** | Legacy `category_id = 1` checks (N12) | `fee_catalog_groups.excluded_from_enrollment_priority` (section 6.3), set by Accounting Admin on the Tuition group, snapshotted on each billing item in migration C (section 6.4). It replaces the `category_id = 1` checks in FS-T13/FS-T15. | Medium |
| **FS-09 rules 14–15 (Rev 4; clarifies OD-5 "tuition can be paid online"): online is post-enrollment only; the amount equals the outstanding balance of the selected items exactly; never enrollment priority** | Blocked in four places (N12) | Remove the `category_id = 1` blocks in a separate payment task (FS-T15). Not a Fee Setup change. | **High**: changes a money path and an explicit legacy rule |
| J4: all mandatory; behavior Standard or One-Time only | `behavior` ENUM has Optional and Manual; `is_required` column (foundation `:50-51`; service `:24`; page `:111`); assessment branches for Optional, Manual, and Reviewable (`ManagedStandardAssessmentService.php:99-102`) | `behavior ENUM('Standard','One-Time')`, no `is_required` on the new tables; the new assessment path has no reviewable branch | Medium: two billing paths during transition |
| FS-04: amount > 0 | Accepts 0: `FeeSetupService.php:729-731`, `CHECK (amount >= 0)` (foundation `:68`), UI `min="0"`. Assessment later flags ≤ 0 as a config error (`:93`). | `CHECK (amount > 0)` on lines; service rejects more than 2 decimals instead of rounding | Low |
| **Review fix #3 (Rev 4): no float anywhere in money** | `round((float) …)` in parsing and header recalculation (L9) | Amounts travel as **strings** (API in and out) and are stored as `DECIMAL(10,2)`. The service parses with a pattern (`^[0-9]{1,8}(\.[0-9]{1,2})?$`), rejects more than 2 decimals, rejects JSON numbers (PHP would decode them as float), and rejects 0. Sums (group total) are computed by MariaDB in DECIMAL, never in PHP float. | Low |

### 5.2 Catalogue and versions (FS-01, FS-02, FS-03)

| Rule | Current | Change | Risk |
|---|---|---|---|
| FS-01: rename with reason and audit. **OD-9 (Rev 3): Draft lines follow the catalogue name; the snapshot is taken at activation; Active and Superseded never change.** | Rename blocked after first activation (N1) | Allow rename. `*_name_snapshot` columns stay NULL while Draft and are filled inside the activation transaction. | Low |
| FS-01: archive and restore; restore blocked by a non-archived duplicate name | Archive requires no Draft/Active versions; no restore (N2) | `status` Active/Archived plus a generated `active_name_key` with a UNIQUE index. The database itself blocks restoring onto a duplicate name. | Low |
| **FS-01 rule 1 (Rev 4): Accounting Admin also creates Fee Groups**, under one of the two fixed categories, with a mandatory reason | No group CRUD (groups are seeded `fee_groups` rows) | `FeeCatalogService::createGroup` (FS-T7). `group_code` is system-generated and never changes; the category is chosen at creation and never changes. | Low |
| FS-02: Draft → Active → Superseded / Archived | No `Superseded`; enum is Draft/Active/Archived | New enum; supersede happens only inside the activation transaction | Medium |
| FS-02 rules 1, 8 + **OR-15 (Rev 4): Drafts in an Upcoming or Open term; activation in the Open term only** | Any AY string (N3) | `academic_term_id` FK. Under a term row lock, the service allows Draft create and edit while the term is Upcoming or Open, and allows activation only while it is Open. Drafts in an Upcoming term bill nothing, do not lock term dates, follow the term on an AY or semester correction (same `academic_term_id`), stay Drafts when the term opens, and are **archived together with an Upcoming term archived unused** (OR-12): `AcademicTermService::archiveTerm` calls the version service in the same transaction (FS-T8). | Medium |
| FS-02: Active immutable; change = duplicate → Draft → activate | Active rows can't be edited ✓; no duplicate function | `duplicateVersion` creates a Draft with `source_version_id` | Low |
| FS-02: replacement in the same term | **Blocked** by `uq_fee_versions_term` (L6) | New table has only "one Active" and (proposed) "one Draft" per group per term; Superseded and Archived are not reserved | **High** if L5 is not fixed first (double charge) |
| FS-02: activation never bills | ✓ `activateVersion` updates only `fee_versions` (`:426-466`) | Keep | — |
| FS-02: Copy Schedule as Drafts, skip existing groups, skip archived breakdowns with a warning. **Rev 4 (OR-15, Copy Schedule rules 1–2): source is a Closed or Archived term (default offered: the same semester of the previous AY); target is an Upcoming or Open term** | Not implemented | `copySchedule(sourceTermId, targetTermId)`; idempotent because of the skip rule | Low |
| FS-03: One-Time charged once per student over the whole stay, keyed by breakdown ID | History check by `fee_id` ✓ but compares names for legacy rows (`:118`); needs Accounting selection (N4); no database guarantee | Append-only `one_time_fee_ledger` (CHARGE and REVERSAL entries), written in the assessment transaction. No `UNIQUE(student_id, fee_id)`, so the open FS-03 reversal question stays open (Rev 2). | Medium |
| FS-03: retries idempotent per student and breakdown | Idempotent per `fee_version_id` only (L5) | `UNIQUE(billing_id, term_breakdown_key)` on `billing_items` (section 6.4), **plus one assessment billing per student-term (Rev 4, review fix #1, section 6.4)** | **High** |

### 5.3 Ownership, allocation, access (FS-05, FS-06, FS-08)

| Rule | Current | Change | Risk |
|---|---|---|---|
| FS-05: oldest term → group priority → breakdown order | `ORDER BY fc.priority_order, bi.billing_item_id`, legacy categories (`PaymentAllocationService.php:200-224`) | Snapshot `group_priority_snapshot` and `line_order_snapshot` on items now; switch allocation only after Accounting gives the order | **High** until switched (see L4) |
| **Review fix #4 (Rev 4): breakdown order inside a Draft** | — | `UNIQUE(fee_group_version_id, sort_order)` makes a one-row-at-a-time reorder collide (two lines briefly share a number). The Draft's lines are therefore **replaced as a whole in one transaction**: the service locks the Draft, deletes its lines and line scopes, and inserts the full new list with `sort_order` 1..n. A Draft's lines are working content, not history; Active, Superseded, and Archived lines are never touched. | Low |
| FS-06: one Fee Catalogue & Policy service, three modules owning their tables; Billing reads only | One `FeeSetupService` mixes catalogue and versions; no term module; billing reads `fee_versions`, `fee_types`, `fee_groups` directly (`ManagedStandardAssessmentService.php:72-75`) | Three services (`AcademicTermService`, `FeeCatalogService`, `FeeScheduleVersionService`) plus one read contract `PublishedFeeScheduleReader`. Billing calls only the reader. | Medium |
| FS-08: Fee Setup screens for Accounting Admin only | ✓ Only `accounting_admin` has `fee.*` (`authentication.php:1812`); `fee.activate` needs an explicit grant (`:382`) | Add term permissions (section 6.6); keep accounting-admin-only | Low |
| OR-11: officer and cashier see term name and status inside Billing and Collections only | N/A (no terms) | Billing pages read term via the reader, with no `fee.*` permission | ISS-25 open |

### 5.4 Academic Year and Term (J5, OR-01 to OR-14)

| Rule | Current | Change | Risk |
|---|---|---|---|
| Term lifecycle UPCOMING → OPEN → CLOSED → ARCHIVED; no reopen, restore, or delete | Nothing exists (L11) | `academic_terms.status` plus a transition guard in the service (and optionally a trigger) | Medium |
| Only one Open term, enforced by the DB under concurrency | — | Generated `open_marker` plus UNIQUE (the same pattern as `fee_versions.active_fee_id`) | Low |
| AY + semester unique regardless of status | — | `UNIQUE(academic_year_id, semester_type)` with no status column in the key | Low |
| No date overlap across all terms in every status; dates inclusive; next-day start is adjacent | — | Service check under a single calendar lock row. MariaDB has **no range-exclusion constraint**. | Medium: service-only |
| Open checks, confirmation, specific errors, no partial update, failed attempt audited | — | Transactional `openTerm`. A failed attempt is audited **after rollback** in its own short transaction, so the failure record survives. | Low |
| Close: manual, reason, blocked by pending verification, unfinished reconciliation, concerns, and enrolled-not-assessed (checkbox for now); unpaid balances do not block | — | `closeTerm` with a blocker report. Blocker queries are read contracts into Payment and Billing. | **ISS-06 and ISS-15 open**: the blocker list is incomplete |
| Archive: Closed, or never-opened Upcoming; reason; blocked by non-critical pending activity | — | `archiveTerm` | ISS-06 open |
| Collection continues on Closed and Archived terms | Nothing blocks payments by term today | No change. Add a regression test so later work cannot add a block by accident. | Low |
| Edits while Upcoming: name, remarks, dates, AY, semester (uniqueness re-run); while Open: name and remarks, dates only until any billing or payment exists | — | Field allow-list per status, plus a "term has financial activity" check via the Billing read contract | Medium |
| Every edit has a reason and an audit record with previous and new values | Audit after commit, swallowed (L8) | `payment_audit_outbox` row in the same transaction (N7) | Low |
| AY status derived: Upcoming, Active, Completed; Archived explicit | — | Computed in `AcademicTermService::yearStatus()`; only `archived_at` stored | Low |
| AY archive: at least one term, all Closed or Archived, not the current AY | — | Service rule. "Current AY" = the AY of the Open term; if there is none, the AY of the most recently opened term (by `opened_at`). **ANSWERED, OD-7.** | Low |

### 5.5 Billing integration (target)

| Rule | Current | Change | Risk |
|---|---|---|---|
| One billing item per applicable breakdown, with snapshots of category, group, breakdown, amount, behavior, term, and version | Item per fee version; snapshots only name, amount, and version (L7) | New snapshot columns on `billing_items`, plus `academic_term_id` on the billing header | Medium (Billing-owned table) |
| Never recalculate existing bills; corrections go through adjustment | Writer rewrites header totals (N6); legacy append path (L10) | Out of FS scope; blocked by ISS-15 and ISS-16 | **High**, but owned by Billing |
| Managed fees visible to cashier and allocation | Hidden by NULL category (L4) | **Must be fixed before any billing from the new schedule** (FS-T13) | **High** |

### 5.6 UI (section 5 of the handoff)

| Rule | Current | Change |
|---|---|---|
| One menu item with three tabs (Fee Schedule, Fee Catalogue, Academic Terms); editors in modals | One menu item ✓ (`config.php:319`, permission `fee.view`); one accordion page with five modals | Rebuild the page body as tabs; keep the page shell, `payment-page-header`, and modal convention |
| No Optional, Manual, or Required; no free-text AY; no Legacy Classification button | All present (`page:55-56, 111, 138`) | Remove from the new editor; the AY comes from the Open term |
| Tokens: `app-redesign.css` (`#17477f`), `payment-components.css` | ✓ both exist | Reuse; no new colours |

---

## 6. Proposed schema delta (PROPOSED only, not executable migration files)

### 6.1 Design choices and why

1. **Additive only.** The legacy tables (`fee_groups`, `fee_types`, `fee_versions`, `fee_applicability`, `fee_categories`) stay untouched. They are retired later in a separately approved "contract" step. *Why:* production history references them, and DDL in MariaDB is not transactional.
2. **Categories are an ENUM, not a table.** *Why:* there are exactly two, fixed, with no CRUD. An ENUM is the simplest thing the database can enforce. A table only helps if categories ever need attributes.
3. **`fees` is reused as the breakdown master.** *Why:* `billing_items.fee_id` is a NOT NULL FK to `fees`, and FS-03 keys One-Time by breakdown ID. A new master table would mean a second FK and a history split.
4. **Generated-column + UNIQUE pattern** for "only one X". *Why:* it already exists in this repository (`fee_versions.active_fee_id`, School Sales applicability) and works in MariaDB without triggers.
5. **No new cross-module foreign keys from Billing into Fee Catalogue tables.** *Why:* FS-06 says each module owns its tables and Billing only reads. Billing stores **snapshots** plus ids. The existing `billing_items.fee_id → fees` FK stays as transitional coupling, to be removed only at service extraction.
6. **Collation:** match the related tables. `utf8mb4_general_ci` is used for tables joined to `fees` and `billing` (avoids "Illegal mix of collations" on joins). Phase 0 must confirm the server version.

### 6.2 Module: AY & Term (owner: Fee Catalogue & Policy → AY & Term)

```sql
-- PROPOSED. Single row used only as a lock, so that AY and term date checks
-- run one at a time. MariaDB has no range-exclusion constraint.
CREATE TABLE academic_calendar_lock (
  lock_id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  CONSTRAINT chk_academic_calendar_lock_single CHECK (lock_id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
-- seed: INSERT INTO academic_calendar_lock (lock_id) VALUES (1);

CREATE TABLE academic_years (
  academic_year_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  ay_code          CHAR(9) NOT NULL,                 -- 'YYYY-YYYY'
  start_date       DATE NOT NULL,                    -- calendar date, Asia/Manila, inclusive
  end_date         DATE NOT NULL,
  description      VARCHAR(500) NULL,
  archived_at      DATETIME NULL,                    -- the only stored status; others are derived
  archived_by      INT UNSIGNED NULL,
  archive_reason   VARCHAR(500) NULL,
  row_version      INT UNSIGNED NOT NULL DEFAULT 1,  -- optimistic check for edits
  created_by       INT UNSIGNED NOT NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (academic_year_id),
  UNIQUE KEY uq_academic_years_code (ay_code),
  KEY idx_academic_years_dates (start_date, end_date),
  CONSTRAINT chk_academic_years_dates CHECK (end_date >= start_date),
  CONSTRAINT chk_academic_years_code  CHECK (ay_code REGEXP '^[0-9]{4}-[0-9]{4}$'),
  CONSTRAINT chk_academic_years_archive CHECK (
    (archived_at IS NULL AND archived_by IS NULL AND archive_reason IS NULL)
    OR (archived_at IS NOT NULL AND archived_by IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE academic_terms (
  academic_term_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  academic_year_id INT UNSIGNED NOT NULL,
  semester_type    ENUM('1st','2nd','Summer') NOT NULL,  -- same values billing.semester uses today
  term_name        VARCHAR(100) NOT NULL,
  description      VARCHAR(500) NULL,
  start_date       DATE NOT NULL,
  end_date         DATE NOT NULL,
  status           ENUM('UPCOMING','OPEN','CLOSED','ARCHIVED') NOT NULL DEFAULT 'UPCOMING',
  opened_at DATETIME NULL, opened_by INT UNSIGNED NULL,
  closed_at DATETIME NULL, closed_by INT UNSIGNED NULL, close_reason VARCHAR(500) NULL,
  not_assessed_confirmed TINYINT(1) NULL,              -- manual checkbox until Registrar data exists
  archived_at DATETIME NULL, archived_by INT UNSIGNED NULL, archive_reason VARCHAR(500) NULL,
  row_version      INT UNSIGNED NOT NULL DEFAULT 1,
  created_by       INT UNSIGNED NOT NULL,
  created_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at       TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  -- 1 only while OPEN, otherwise NULL. A UNIQUE index allows many NULLs but only one 1,
  -- so the database itself refuses a second Open term, even under concurrent requests.
  open_marker TINYINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'OPEN' THEN 1 ELSE NULL END) PERSISTENT,
  PRIMARY KEY (academic_term_id),
  UNIQUE KEY uq_academic_terms_year_semester (academic_year_id, semester_type), -- any status: never reused
  UNIQUE KEY uq_academic_terms_single_open (open_marker),
  KEY idx_academic_terms_dates (start_date, end_date),
  KEY idx_academic_terms_status (status),
  CONSTRAINT fk_academic_terms_year FOREIGN KEY (academic_year_id)
    REFERENCES academic_years (academic_year_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT chk_academic_terms_dates CHECK (end_date >= start_date),
  CONSTRAINT chk_academic_terms_state CHECK (
       (status = 'UPCOMING' AND opened_at IS NULL AND closed_at IS NULL)
    OR (status = 'OPEN'     AND opened_at IS NOT NULL AND closed_at IS NULL)
    OR (status = 'CLOSED'   AND opened_at IS NOT NULL AND closed_at IS NOT NULL
                            AND CHAR_LENGTH(TRIM(close_reason)) > 0)
    OR (status = 'ARCHIVED' AND archived_at IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- Append-only history for the "status history" panel (UI frame 7).
CREATE TABLE academic_term_status_history (
  status_history_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  academic_term_id  INT UNSIGNED NOT NULL,
  from_status ENUM('UPCOMING','OPEN','CLOSED','ARCHIVED') NULL,   -- NULL = created
  to_status   ENUM('UPCOMING','OPEN','CLOSED','ARCHIVED') NOT NULL,
  reason      VARCHAR(500) NULL,
  actor_user_id INT UNSIGNED NOT NULL,
  correlation_id CHAR(36) NOT NULL,                  -- links to payment_audit_outbox
  created_at  TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (status_history_id),
  KEY idx_term_status_history_term (academic_term_id, created_at),
  CONSTRAINT fk_term_status_history_term FOREIGN KEY (academic_term_id)
    REFERENCES academic_terms (academic_term_id) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

> **FS-T3 note (2026-11-13):** the SQL above is the proposal. The applied version is `modules/payment/database/migrations/fee-setup-v2-terms-migration.sql`. It fixes a defect: a CHECK passes when it evaluates to NULL, so `CHAR_LENGTH(TRIM(reason)) > 0` alone accepted a NULL `archive_reason` or `close_reason`. Every reason check now also tests `IS NOT NULL`. Other tightening is listed in `fee-setup-v2-terms-schema-impact.md` (D1–D6). The same defect exists in sections 6.3 and 6.4; see the notes there.

**How each rule is enforced:**

| Rule | Enforcement |
|---|---|
| One Open term system-wide | **DB**: `uq_academic_terms_single_open` |
| AY + semester unique forever | **DB**: `uq_academic_terms_year_semester` (status not in the key) |
| AY code unique | **DB**: `uq_academic_years_code` |
| End date ≥ start date | **DB**: CHECK |
| Required fields per status (reason on close and archive) | **DB**: `chk_academic_terms_state` |
| No overlap across all terms (and across AYs) | **Service**, inside a transaction holding `SELECT … FROM academic_calendar_lock WHERE lock_id = 1 FOR UPDATE`. Overlap test, inclusive: `existing.start_date <= :new_end AND existing.end_date >= :new_start`. A next-day start does not match, so it counts as adjacent. |
| Term dates inside their AY dates (**J5.20, APPROVED**; was OD-4) | **Service**, under the same calendar lock: `term.start_date >= ay.start_date AND term.end_date <= ay.end_date`. The reverse check also applies: editing AY dates is rejected if any of its terms would fall outside. A CHECK cannot compare two tables, so this cannot be a DB constraint. |
| Allowed transitions only (no reopen) | **Service** (`AcademicTermService::assertTransition`). Optional **trigger** as a second guard, only if Phase 0 confirms TRIGGER privilege on HostForge. |
| Field edit allow-list per status | **Service** |
| Dates editable while Open only until financial activity exists | **Service**, via Billing read contract `TermActivityReader::hasAnyActivity(termId)` (billing, statement, or payment in any status) |
| AY derived status | **Service** (computed from terms; only `archived_at` stored) |
| Audit in the same transaction | **Service**: `payment_audit_outbox` insert before `commit()` |

**Lock order (prevents deadlocks):** calendar lock → AY row → term row → group row → version row. Every write path follows this order.

### 6.3 Modules: Fee Catalogue and Fee Schedule Versions

> **NULL-passes-CHECK defect (found in FS-T3, 2026-11-13). Must be fixed in migration B (FS-T6).** A CHECK passes when it evaluates to NULL, and `CHAR_LENGTH(TRIM(NULL)) > 0` is NULL. As written below, these accept an Archived row with a NULL `archive_reason`:
> - `chk_fee_catalog_groups_archive` (Archived branch)
> - `chk_fgv_state` (Archived branch)
>
> Migration B must write each as `archive_reason IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0`, and its validation must include a NULL-reason insert that is expected to fail, beside the blank-reason test. `chk_fgv_scope_value` and `chk_fbl_scope_value` are not affected because `scope_value` is `NOT NULL`.
>
> **Rev 4: general rule for every migration from now on.** Any CHECK that requires a value must test `column IS NOT NULL` explicitly, and the validation script must try a NULL for that column and expect a failure. The SQL below is rewritten this way (Rev 4).
>
> **Rev 4: `row_version` only where it is needed.** It stays on `fee_group_versions` (Drafts are edited in long-lived dialogs; a stale save must get 409) and on the AY and term tables already applied. It is **dropped from `fee_catalog_groups`**: rename and archive carry a reason and are short single-field changes, duplicate names are stopped by the unique key, and the group row is locked during each change. Lines and scope rows have none, because they are replaced as a whole under the version's `row_version` (review fix #4).

```sql
-- PROPOSED. Fee Group master (stable identity). Category is a fixed ENUM.
CREATE TABLE fee_catalog_groups (
  fee_catalog_group_id INT UNSIGNED NOT NULL AUTO_INCREMENT,
  category_code   ENUM('ACADEMIC','NON_ACADEMIC') NOT NULL,
  group_code      VARCHAR(60) NOT NULL,               -- system-generated, immutable
  group_name      VARCHAR(100) NOT NULL,              -- renamable (FS-01)
  description     VARCHAR(500) NULL,
  allocation_priority SMALLINT UNSIGNED NULL,         -- FS-05; NULL until Accounting gives the order
  excluded_from_enrollment_priority TINYINT(1) NOT NULL DEFAULT 0,  -- Rev 4, FS-09 rule 10 (Tuition group = 1).
                                                      -- The API requires an explicit value on create.
  status          ENUM('Active','Archived') NOT NULL DEFAULT 'Active',
  archived_at DATETIME NULL, archived_by INT UNSIGNED NULL, archive_reason VARCHAR(500) NULL,
  -- Rev 4: no row_version here (see the note above).
  created_by      INT UNSIGNED NOT NULL,
  created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  -- Name only counts while Active. Restoring onto a duplicate active name fails in the DB (FS-01).
  -- general_ci collation makes the comparison case-insensitive.
  active_name_key VARCHAR(100) GENERATED ALWAYS AS (CASE WHEN status = 'Active' THEN group_name END) PERSISTENT,
  PRIMARY KEY (fee_catalog_group_id),
  UNIQUE KEY uq_fee_catalog_groups_code (group_code),
  UNIQUE KEY uq_fee_catalog_groups_active_name (active_name_key),   -- OD-8: system-wide, non-archived only (answered)
  CONSTRAINT chk_fee_catalog_groups_archive CHECK (           -- Rev 4: IS NOT NULL (NULL-passes-CHECK)
    (status = 'Active' AND archived_at IS NULL AND archived_by IS NULL AND archive_reason IS NULL)
    OR (status = 'Archived' AND archived_at IS NOT NULL AND archived_by IS NOT NULL
        AND archive_reason IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0)),
  CONSTRAINT chk_fee_catalog_groups_name CHECK (group_name IS NOT NULL AND CHAR_LENGTH(TRIM(group_name)) > 0),
  CONSTRAINT chk_fee_catalog_groups_flag CHECK (excluded_from_enrollment_priority IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- PROPOSED. Reuse fees as the Fee Breakdown master. Legacy rows keep fee_catalog_group_id = NULL
-- and are unaffected by the new unique key (NULLs never collide).
ALTER TABLE fees
  ADD COLUMN fee_catalog_group_id INT UNSIGNED NULL AFTER fee_type_id,
  ADD COLUMN catalog_active_name_key VARCHAR(100) GENERATED ALWAYS AS (
    CASE WHEN fee_catalog_group_id IS NOT NULL AND identity_status = 'Active' THEN fee_name END) PERSISTENT,
  ADD UNIQUE KEY uq_fees_catalog_active_name (fee_catalog_group_id, catalog_active_name_key),
  ADD CONSTRAINT fk_fees_catalog_group FOREIGN KEY (fee_catalog_group_id)
    REFERENCES fee_catalog_groups (fee_catalog_group_id) ON DELETE RESTRICT ON UPDATE RESTRICT;
-- Note: a PERSISTENT generated column rebuilds the table (copy algorithm). Small table; dev first.
-- Archive/restore reason and actor for breakdowns go to payment_audit_outbox, so no extra columns
-- on the legacy fees table. A breakdown can never move to another group (service rule).

-- PROPOSED. Fee Group Version: one schedule of one group for one term.
CREATE TABLE fee_group_versions (
  fee_group_version_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  fee_catalog_group_id INT UNSIGNED NOT NULL,
  academic_term_id     INT UNSIGNED NOT NULL,
  version_no           INT UNSIGNED NOT NULL,           -- increases per group, across terms
  status ENUM('Draft','Active','Superseded','Archived') NOT NULL DEFAULT 'Draft',
  category_code_snapshot ENUM('ACADEMIC','NON_ACADEMIC') NOT NULL,
  group_name_snapshot  VARCHAR(100) NULL,             -- NULL while Draft; set at activation (OD-9)
  -- Rev 4, FS-07 rule 1: NO default. NULL = "not chosen yet" (a Draft may be saved before the
  -- choice); 1 = All; 0 = the listed scope values. Activation requires both chosen (chk_fgv_state).
  applies_to_all_programs    TINYINT(1) NULL,
  applies_to_all_year_levels TINYINT(1) NULL,
  source_kind ENUM('NEW','DUPLICATE','COPY_SCHEDULE') NOT NULL DEFAULT 'NEW',
  source_version_id    BIGINT UNSIGNED NULL,
  superseded_by_version_id BIGINT UNSIGNED NULL,
  created_by INT UNSIGNED NOT NULL, updated_by INT UNSIGNED NULL,
  activated_at DATETIME NULL, activated_by INT UNSIGNED NULL,
  superseded_at DATETIME NULL,
  archived_at DATETIME NULL, archived_by INT UNSIGNED NULL, archive_reason VARCHAR(500) NULL,
  row_version INT UNSIGNED NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  active_group_key INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'Active' THEN fee_catalog_group_id END) PERSISTENT,
  draft_group_key  INT UNSIGNED GENERATED ALWAYS AS (CASE WHEN status = 'Draft'  THEN fee_catalog_group_id END) PERSISTENT,
  PRIMARY KEY (fee_group_version_id),
  UNIQUE KEY uq_fgv_group_version_no (fee_catalog_group_id, version_no),
  UNIQUE KEY uq_fgv_one_active_per_term (active_group_key, academic_term_id),
  UNIQUE KEY uq_fgv_one_draft_per_term  (draft_group_key, academic_term_id),   -- OD-3: one Draft per group per term (answered)
  KEY idx_fgv_term_status (academic_term_id, status),
  CONSTRAINT fk_fgv_group  FOREIGN KEY (fee_catalog_group_id) REFERENCES fee_catalog_groups (fee_catalog_group_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_fgv_term   FOREIGN KEY (academic_term_id) REFERENCES academic_terms (academic_term_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_fgv_source FOREIGN KEY (source_version_id) REFERENCES fee_group_versions (fee_group_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_fgv_superseded_by FOREIGN KEY (superseded_by_version_id) REFERENCES fee_group_versions (fee_group_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT chk_fgv_state CHECK (                            -- Rev 4: IS NOT NULL everywhere a value is required
       (status = 'Draft'      AND activated_at IS NULL AND archived_at IS NULL)
    OR (status = 'Active'     AND activated_at IS NOT NULL AND activated_by IS NOT NULL AND superseded_at IS NULL
        AND group_name_snapshot IS NOT NULL
        AND applies_to_all_programs IS NOT NULL AND applies_to_all_year_levels IS NOT NULL)
    OR (status = 'Superseded' AND activated_at IS NOT NULL AND superseded_at IS NOT NULL AND superseded_by_version_id IS NOT NULL
        AND applies_to_all_programs IS NOT NULL AND applies_to_all_year_levels IS NOT NULL)
    OR (status = 'Archived'   AND archived_at IS NOT NULL AND archived_by IS NOT NULL
        AND archive_reason IS NOT NULL AND CHAR_LENGTH(TRIM(archive_reason)) > 0)),
  CONSTRAINT chk_fgv_applicability_flags CHECK (
    (applies_to_all_programs IS NULL OR applies_to_all_programs IN (0, 1))
    AND (applies_to_all_year_levels IS NULL OR applies_to_all_year_levels IN (0, 1)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- PROPOSED. Fee Breakdown line inside a version. One amount (J3), > 0 (FS-04).
CREATE TABLE fee_breakdown_lines (
  fee_breakdown_line_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  fee_group_version_id  BIGINT UNSIGNED NOT NULL,
  fee_id                INT UNSIGNED NOT NULL,          -- breakdown master
  breakdown_name_snapshot VARCHAR(100) NULL,           -- NULL while Draft; set at activation (OD-9)
  amount   DECIMAL(10,2) NOT NULL,
  behavior ENUM('Standard','One-Time') NOT NULL DEFAULT 'Standard',   -- J4
  sort_order SMALLINT UNSIGNED NOT NULL,                -- FS-05 breakdown order within the group
  inherits_programs    TINYINT(1) NOT NULL DEFAULT 1,   -- 1 = same as group; 0 = narrowed
  inherits_year_levels TINYINT(1) NOT NULL DEFAULT 1,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (fee_breakdown_line_id),
  UNIQUE KEY uq_fee_breakdown_lines_fee (fee_group_version_id, fee_id),
  UNIQUE KEY uq_fee_breakdown_lines_order (fee_group_version_id, sort_order),
  KEY idx_fee_breakdown_lines_fee (fee_id),
  CONSTRAINT fk_fbl_version FOREIGN KEY (fee_group_version_id) REFERENCES fee_group_versions (fee_group_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_fbl_fee     FOREIGN KEY (fee_id) REFERENCES fees (fee_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT chk_fbl_amount CHECK (amount > 0 AND amount <= 99999999.99)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- PROPOSED. Scope values. Rows exist only when the matching "all"/"inherits" flag is 0.
-- Explicit flags avoid the "blank means All" trap the current code already warns about.
CREATE TABLE fee_group_version_scopes (
  scope_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  fee_group_version_id BIGINT UNSIGNED NOT NULL,
  dimension   ENUM('PROGRAM','YEAR_LEVEL') NOT NULL,
  scope_value VARCHAR(60) NOT NULL,
  PRIMARY KEY (scope_id),
  UNIQUE KEY uq_fgv_scope (fee_group_version_id, dimension, scope_value),
  CONSTRAINT fk_fgv_scope_version FOREIGN KEY (fee_group_version_id) REFERENCES fee_group_versions (fee_group_version_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT chk_fgv_scope_value CHECK (CHAR_LENGTH(TRIM(scope_value)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE fee_breakdown_line_scopes (
  scope_id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  fee_breakdown_line_id BIGINT UNSIGNED NOT NULL,
  dimension   ENUM('PROGRAM','YEAR_LEVEL') NOT NULL,
  scope_value VARCHAR(60) NOT NULL,
  PRIMARY KEY (scope_id),
  UNIQUE KEY uq_fbl_scope (fee_breakdown_line_id, dimension, scope_value),
  CONSTRAINT fk_fbl_scope_line FOREIGN KEY (fee_breakdown_line_id) REFERENCES fee_breakdown_lines (fee_breakdown_line_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT chk_fbl_scope_value CHECK (CHAR_LENGTH(TRIM(scope_value)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

#### 6.3.1 Program source for applicability (OD-2, ANSWERED in Rev 3)

> **FS-T6 note (2026-11-14):** the applied version is `modules/payment/database/migrations/fee-setup-v2-catalog-migration.sql`. Its validation found that `program_code = UPPER(TRIM(program_code))` below is **case-insensitive** under `utf8mb4_general_ci` and accepts `'bsit'`. The applied CHECKs compare with `BINARY`. Other tightening is listed in `fee-setup-v2-catalog-schema-impact.md` (B1–B6).

Answer: an admin-maintained list, in the same code format as Registrar. Checked first (N11): there is no existing local list. The only program source is Registrar active cohorts, which are not connected (DEF-11), so School Sales fails closed today.

```sql
-- PROPOSED. Temporary reference list until the Registrar connection exists.
-- Same format as RegistrarSchoolSalesApplicabilityScopeProvider: UPPER(TRIM(code)), non-empty.
-- Same length as school_sale_item_applicability.program_code (VARCHAR(60)).
CREATE TABLE fee_program_codes (
  program_code   VARCHAR(60) NOT NULL,
  program_name   VARCHAR(150) NOT NULL,
  status         ENUM('Active','Archived') NOT NULL DEFAULT 'Active',
  created_by     INT UNSIGNED NOT NULL,
  created_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at     TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (program_code),
  CONSTRAINT chk_fee_program_codes_format CHECK (
    program_code = UPPER(TRIM(program_code)) AND CHAR_LENGTH(program_code) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

- **Year levels need no table.** Use the same fixed set the Registrar provider accepts: `'1'`, `'2'`, `'3'`, `'4'` (`SchoolSalesApplicabilityScopeProvider.php:32, 62`).
- **One interface, two sources.** Add `FeeApplicabilityScopeProvider` with the same method names as the School Sales interface (`isCanonicalProgram`, `isCanonicalYearLevel`). Implement it first with `AdminProgramListScopeProvider` (reads `fee_program_codes`). When Registrar is connected, swap in a Registrar-backed provider. Fee Setup code does not change.
- **Archiving a program code** blocks new scope rows only. Existing versions keep their scope values; nothing is rewritten.
- **When Registrar arrives:** run a reconciliation report listing admin codes that Registrar does not return. Keep them blocked until reviewed; never auto-rename (R11).
- **Who maintains the list: ANSWERED (OD-11, owner 2026-11-14):** `accounting_admin` through `fee.manage`, because FS-08 keeps Fee Setup Accounting-Admin-only.

**Applicability matching (PROPOSED, J2):**
- A student matches a group version if both hold:
  - `applies_to_all_programs = 1`, or the student's program is in the version's PROGRAM scopes;
  - `applies_to_all_year_levels = 1`, or the student's year level is in the version's YEAR_LEVEL scopes.
- A line applies if the group version matches **and** each dimension is either inherited, or the student's value is in the line's scopes.
- **Narrow-only check (service, at save and activation):** for each dimension where the line is narrowed, every line value must be inside the group's set. If the group is "All", any value is allowed.

**How each rule is enforced:**

| Rule | Enforcement |
|---|---|
| One Active version per group per term | **DB**: `uq_fgv_one_active_per_term` |
| One Draft per group per term (OD-3, ANSWERED) | **DB**: `uq_fgv_one_draft_per_term` |
| Amount > 0, at most 2 decimals | **DB** CHECK for > 0 and DECIMAL(10,2) scale. **Service** rejects input with more than 2 decimals (the DB would round silently). |
| Breakdown appears once per version | **DB**: `uq_fee_breakdown_lines_fee` |
| Names in a Draft follow the catalogue; frozen at activation (OD-9) | **Read**: a Draft shows `fees.fee_name` and `fee_catalog_groups.group_name` live. **Service**, inside the activation transaction: copy the current names into `group_name_snapshot` and every line's `breakdown_name_snapshot`. **DB**: `chk_fgv_state` requires `group_name_snapshot` on Active. Line snapshots are service-checked (a CHECK cannot read the parent version's status). |
| A Draft that contains an archived breakdown cannot be activated | **Service**: activation rejects it and names the line to remove. This matches Copy Schedule, which skips archived breakdowns. |
| Scope values are valid program codes and year levels (OD-2) | **Service**, through `FeeApplicabilityScopeProvider` (section 6.3.1) |
| Restore blocked by a duplicate active name | **DB**: generated `active_name_key` / `catalog_active_name_key` + UNIQUE |
| ~~Versions only in an OPEN term~~ **Rev 4 (OR-15):** Draft create/edit in an Upcoming or Open term; activation in the Open term only | **Service**, under a term row lock (lock order: calendar → AY → term → group → version) |
| Applicability chosen explicitly on both dimensions before activation (FS-07) | **DB**: `chk_fgv_state` requires both flags NOT NULL on Active and Superseded. **Service**: activation rejects a NULL flag (`APPLICABILITY_NOT_CHOSEN`) and a flag of 0 with no scope rows. The activation confirmation states the applicability in plain words (FS-07 rule 2). |
| Money never in float (review fix #3) | **Service** parses amount strings by pattern, rejects JSON numbers, more than 2 decimals, and 0. **API** returns amounts as strings. **Read query** computes group totals in DECIMAL. |
| Line order without collisions (review fix #4) | **Service** replaces the Draft's whole line list in one transaction (delete Draft lines and line scopes, insert 1..n). |
| Group may be excluded from enrollment priority (FS-09 rule 10) | **DB** column; **Service** requires an explicit value on group create; snapshotted per billing item in migration C. |
| Drafts of an Upcoming term archived with it (OR-12, OR-15) | **Service**: `AcademicTermService::archiveTerm` calls the version service inside its own transaction (FS-T8). |
| Active, Superseded, Archived versions and their lines immutable | **Service** (all writes check `status = 'Draft'` under a lock). Optional trigger guard after Phase 0. |
| Activation needs at least one line, and at least one scope value where a flag is 0 | **Service** |
| Narrow-only applicability | **Service** |
| Supersede is atomic | **Service**, one transaction: lock group → set old Active to Superseded (frees the unique key) → set Draft to Active. **The order matters**, otherwise the unique key rejects it. |
| Copy Schedule idempotent | **Service**, skip rule: a group that already has any version in the target term is skipped, so a re-run creates nothing |
| Group total | **Read query** `SUM(amount)`; not stored |

### 6.4 Billing snapshot and idempotency (owner: Billing & Assessment; consumes the published schedule)

> **NULL-passes-CHECK defect (found in FS-T3, 2026-11-13). Must be fixed in migration C (FS-T12).** `chk_otfl_shape` (REVERSAL branch) accepts a REVERSAL with a NULL `reason`, for the same reason as in section 6.3. Migration C must write it as `reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0`, and its validation must include a NULL-reason REVERSAL that is expected to fail.

> **Implemented 2026-11-17 (FS-T12), local dev only:** `modules/payment/database/migrations/billing-schedule-snapshot-*.sql`. The NULL-reason fix is in (validation T32). Differences from the text below, all tightening:
> - One CHARGE per student and breakdown is enforced by the database (`charge_no` with CHECK `= 1`), not only by the service. Re-charge stays open: only that CHECK would change.
> - Review fix #1 is enforced through student/term copies on the item. A composite FK keeps them equal to the billing, and the unique key is on (student, term, breakdown) across billings.
> - `group_priority_snapshot` is named `allocation_priority_snapshot`.
> - There are triggers for snapshot immutability and an append-only ledger.
>
> See `billing-schedule-snapshot-schema-impact.md` and `03-tests/FS-T12_MIGRATION_C_REPORT.md`.

```sql
-- PROPOSED. Billing-owned change; part of the billing integration task, not Fee Setup.
ALTER TABLE billing
  ADD COLUMN academic_term_id INT UNSIGNED NULL AFTER semester;   -- term snapshot at header level

ALTER TABLE billing_items
  ADD COLUMN fee_group_version_id   BIGINT UNSIGNED NULL AFTER fee_version_id,
  ADD COLUMN fee_breakdown_line_id  BIGINT UNSIGNED NULL AFTER fee_group_version_id,
  ADD COLUMN category_code_snapshot ENUM('ACADEMIC','NON_ACADEMIC') NULL,
  ADD COLUMN fee_catalog_group_id_snapshot INT UNSIGNED NULL,
  ADD COLUMN group_name_snapshot    VARCHAR(100) NULL,
  ADD COLUMN behavior_snapshot      ENUM('Standard','One-Time') NULL,
  ADD COLUMN group_priority_snapshot SMALLINT UNSIGNED NULL,
  ADD COLUMN line_order_snapshot    SMALLINT UNSIGNED NULL,
  ADD COLUMN excluded_from_enrollment_priority_snapshot TINYINT(1) NULL,   -- Rev 4, FS-09 rule 10
  -- Equals fee_id only for items created from the new schedule. With UNIQUE(billing_id, key),
  -- the same breakdown can never be charged twice on one student-term billing, whichever
  -- version produced it. This fixes L5.
  ADD COLUMN term_breakdown_key INT UNSIGNED GENERATED ALWAYS AS (
    CASE WHEN fee_breakdown_line_id IS NOT NULL THEN fee_id END) PERSISTENT,
  ADD UNIQUE KEY uq_billing_items_term_breakdown (billing_id, term_breakdown_key),
  ADD CONSTRAINT chk_billing_items_schedule_snapshot CHECK (
    fee_breakdown_line_id IS NULL OR (
      fee_group_version_id IS NOT NULL AND category_code_snapshot IS NOT NULL
      AND fee_catalog_group_id_snapshot IS NOT NULL AND group_name_snapshot IS NOT NULL
      AND behavior_snapshot IS NOT NULL AND line_order_snapshot IS NOT NULL
      AND excluded_from_enrollment_priority_snapshot IS NOT NULL));

-- PROPOSED (Rev 2). FS-03: One-Time is charged once per student over the whole stay.
-- Append-only ledger: a reversal is a NEW row pointing at the charge it reverses; no row is
-- ever updated or deleted. Rev 1 used UNIQUE(student_id, fee_id), which would have made a
-- reversed One-Time charge impossible to charge again forever. That would silently decide
-- the open FS-03 question, so it was removed (owner review).
CREATE TABLE one_time_fee_ledger (
  ledger_entry_id   BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  student_id        INT UNSIGNED NOT NULL,
  fee_id            INT UNSIGNED NOT NULL,     -- breakdown id, never the name
  entry_type        ENUM('CHARGE','REVERSAL') NOT NULL,
  billing_item_id   INT UNSIGNED NOT NULL,     -- the charged item (for REVERSAL: the item being reversed)
  reverses_entry_id BIGINT UNSIGNED NULL,      -- set only on REVERSAL
  reason            VARCHAR(500) NULL,         -- required on REVERSAL (CHECK below)
  actor_user_id     INT UNSIGNED NOT NULL,
  correlation_id    CHAR(36) NOT NULL,         -- links to payment_audit_outbox
  created_at        TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (ledger_entry_id),
  KEY idx_otfl_student_fee (student_id, fee_id),
  UNIQUE KEY uq_otfl_item_entry (billing_item_id, entry_type),   -- one CHARGE and at most one REVERSAL per item
  UNIQUE KEY uq_otfl_reverses (reverses_entry_id),               -- a charge can be reversed only once
  CONSTRAINT fk_otfl_student  FOREIGN KEY (student_id) REFERENCES students (student_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_otfl_item     FOREIGN KEY (billing_item_id) REFERENCES billing_items (billing_item_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT fk_otfl_reverses FOREIGN KEY (reverses_entry_id) REFERENCES one_time_fee_ledger (ledger_entry_id) ON DELETE RESTRICT ON UPDATE RESTRICT,
  CONSTRAINT chk_otfl_shape CHECK (
       (entry_type = 'CHARGE'   AND reverses_entry_id IS NULL)
    OR (entry_type = 'REVERSAL' AND reverses_entry_id IS NOT NULL
        AND reason IS NOT NULL AND CHAR_LENGTH(TRIM(reason)) > 0))   -- Rev 4: IS NOT NULL (NULL-passes-CHECK)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
```

**Review fix #1 (Rev 4, owner text, 2026-11-14): the scope of the L5 fix.** `UNIQUE(billing_id, term_breakdown_key)` only prevents a double charge inside one billing row. FS-T12 (migration C) acceptance must explicitly require **one assessment billing per student-term**, and must include a test proving that a second billing row for the same student and term (for example an Adjustment billing or a rerun) cannot carry the same breakdown charge again. Billing work is out of the FS-T5b to FS-T10 batch, so this is only documented here (see the FS-T12 row in section 8 and R2).

**How the One-Time rule is enforced (Rev 2):**

| Rule | Enforcement |
|---|---|
| A charge is reversed at most once | **DB**: `uq_otfl_reverses`, `uq_otfl_item_entry` |
| A reversal always has a reason and points at a charge | **DB**: `chk_otfl_shape` + self FK |
| No row is ever edited or deleted | **Service** (insert-only repository). Optional `BEFORE UPDATE` / `BEFORE DELETE` trigger guard after Phase 0 confirms TRIGGER privilege. |
| Do not charge again | **Service**, while holding the student row lock that the writer already takes (`ManagedStandardAssessmentWriter.php:20`). **Until FS-03 is decided**, the strictest rule applies: if **any** CHARGE row exists for (student, breakdown), the breakdown is skipped, even if it was reversed. If FS-03 later allows re-charging, only this service rule changes to "skip only if there is a CHARGE without a REVERSAL". **No schema change is needed either way.** |
| Retries are idempotent | `uq_billing_items_term_breakdown` stops a second item on the same billing; `uq_otfl_item_entry` stops a second CHARGE row for the same item |

The trade-off: the "no second active charge" rule moves from a DB unique key to a service check under a row lock. That is safe because every assessment path already serializes on the student row, and the concurrency test in section 8 must prove it.

**Rev 2: `billing_items` → `billing` FK from CASCADE to RESTRICT (owner review).** Migration C also replaces the `ON DELETE CASCADE` FK (N5):

```sql
-- PROPOSED. The constraint name comes from the fixture; Phase 0 must confirm the real name.
ALTER TABLE billing_items
  DROP FOREIGN KEY billing_items_ibfk_1,
  ADD CONSTRAINT fk_billing_items_billing FOREIGN KEY (billing_id)
    REFERENCES billing (billing_id) ON DELETE RESTRICT ON UPDATE RESTRICT;
```

- Preflight must search the code for any `DELETE FROM billing` path, because that path would start failing.
  - **ACTUAL at `4447a59`:** no application PHP deletes from `billing`.
  - Two test files do: `tests/managed-billing-run-mariadb-regression.php` and `tests/managed-billing-writer-mariadb-regression.php`. Their cleanup must delete child rows first, or they will fail after this change.
- Rollback restores the CASCADE definition exactly, but only in dev.

**Why the term is on the billing header and not on every item:** an item belongs to exactly one billing, and a billing to exactly one student-term. Storing the term once avoids two copies that could disagree. The managed header uniqueness then moves to `(student_id, academic_term_id)` in the billing task.

**Why there are no FKs from these columns to Fee Catalogue tables:** FS-06. Billing validates ids through the published-schedule reader at write time and keeps the snapshot values.

### 6.4.1 Future: per-unit tuition (migration D, not part of phase 1)

OD-5 (Rev 3): tuition is per unit, ₱529 per unit (owner-stated), and needs enrolled units from Registrar. ~~Until units exist, tuition is configured as a **Fixed** line.~~ **Rev 4 (FS-09 rule 3): there is no Fixed tuition. Until the Registrar units contract exists, tuition is not assessed at all; units are whole numbers (no rounding rule, `units_snapshot` can be `SMALLINT UNSIGNED`); the Payment system never creates or edits units.** Per-unit is designed now only so phase 1 does not block it; it is **not built** in FS-T3 to FS-T14. Tuition billing and the EJA grant line ship together (FS-09 rule 8).

```sql
-- PROPOSED, later. Additive; existing Fixed lines are unaffected.
ALTER TABLE fee_breakdown_lines
  ADD COLUMN calc_type ENUM('FIXED','PER_UNIT') NOT NULL DEFAULT 'FIXED' AFTER fee_id;
-- For PER_UNIT, amount holds the rate per unit (e.g. 529.00, entered by Accounting Admin).

ALTER TABLE billing_items
  ADD COLUMN calc_type_snapshot ENUM('FIXED','PER_UNIT') NULL,
  ADD COLUMN units_snapshot     DECIMAL(5,2) NULL,   -- from Registrar at assessment time
  ADD COLUMN unit_rate_snapshot DECIMAL(10,2) NULL,
  ADD CONSTRAINT chk_billing_items_per_unit CHECK (
    calc_type_snapshot IS NULL OR calc_type_snapshot = 'FIXED'
    OR (units_snapshot > 0 AND unit_rate_snapshot > 0));
```

- **Amount** = `units_snapshot × unit_rate_snapshot`, computed in DECIMAL and stored in `billing_items.amount`. **Never float.** The rounding rule is needed only if units can be fractional (OD-12).
- **Group total:** a Per-Unit line is shown as "₱rate per unit" and is **excluded** from the static group total, because the total depends on each student's units.
- **Blocked by:** the Registrar units contract (DEF-11) and OD-12.
- **J3 note:** per-unit pricing is a refinement of J3 ("one amount per breakdown") for rate-based lines. The decision documents should record it so J3 and OD-5 do not contradict each other.

### 6.5 Audit, inside the same transaction

- Reuse `payment_audit_outbox` (N7). Every Fee Setup and term mutation inserts one outbox row **before** `commit()`, with:
  - `entity_type` (`academic_year`, `academic_term`, `fee_catalog_group`, `fee_breakdown`, `fee_group_version`);
  - `before_state` and `after_state` JSON (previous and new values);
  - the reason in `detail`, and a UUID `correlation_id`.
- If the business change rolls back, its audit row rolls back with it. If Core is down, delivery retries later; the business change is never repeated.
- **Failed attempts**, for example a failed Open: the main transaction rolls back, then one outbox row with `action = 'term_open_failed'` is written in its own short transaction.
- **Dependency:** Phase 0 must confirm `payment_audit_outbox` exists in the dev DB. If it does not, migration A creates it with the identical Phase 5B DDL, and **its rollback must never drop it**, because School Sales shares it.

### 6.6 Permissions (PROPOSED; `academic_term.manage` implemented in FS-T5b, 2026-11-14)

The admin program list (section 6.3.1) uses `fee.manage`; no new permission is needed for it.

| Permission | Role | Notes |
|---|---|---|
| `fee.view`, `fee.manage`, `fee.activate` (existing) | accounting_admin | unchanged; `fee.activate` keeps explicit grant |
| `academic_term.manage` (new) | accounting_admin | create and edit AY and terms, open, close, archive. Add to the explicit-grant list like `fee.activate`, because open and close are permanent. |
| none | accounting_officer, cashier | term name and status come through the Billing and Collections read contract, not Fee Setup permissions (ISS-25) |
| none | mis_admin, student | per OR-11 |

---

## 7. Migration plan (dev DB only)

Convention, following the repository: `*-preflight.sql`, `*-migration.sql`, `*-validation.sql`, `*-rollback.sql`, `*-schema-impact.md`. Each header says **DEV ONLY / PREPARE ONLY**, the target database, and the MariaDB version. No `USE` statement.

| Migration | Contents | Preflight refuses if | Rollback refuses if |
|---|---|---|---|
| **A. `fee-setup-v2-terms`** | `academic_calendar_lock` + seed, `academic_years`, `academic_terms`, `academic_term_status_history`; `payment_audit_outbox` only if missing | MariaDB version below the agreed minimum; tables already exist with a different shape; no CHECK support | any row in `academic_years` or `academic_terms` |
| **B. `fee-setup-v2-catalog`** | `fee_catalog_groups`, `fees` columns and key, `fee_group_versions`, `fee_breakdown_lines`, both scope tables | migration A missing; `fees.fee_id` type is not `INT UNSIGNED` | any row in the new tables, or any `fees.fee_catalog_group_id` set |
| **C. `billing-schedule-snapshot`** (Billing workstream) | `billing.academic_term_id`; `billing_items` snapshot columns and key; `one_time_fee_ledger`; `billing_items → billing` FK changed from CASCADE to **RESTRICT** (Rev 2) | B missing; existing duplicate `(billing_id, fee_id)` pairs among managed items; the real FK name differs from the fixture | any row with `fee_breakdown_line_id` set, or any row in `one_time_fee_ledger` |

**Rules:**
- MariaDB DDL commits implicitly. A failed migration halfway is recovered by the rollback script plus the backup, **never** by assuming a transactional rollback.
- Take a backup of the dev DB before each migration.
- Validation scripts check that every table, key, and CHECK exists. They also attempt inserts that should fail (inside a transaction, then rolled back), such as a second OPEN term or a line with amount 0.
- Nothing touches production. Production use needs a separate approval after G0.

**Legacy fees (OD-1): ANSWERED, keep and freeze.** The owner withdrew the 2026-11-04 "wipe" idea. Production has billing and payments pointing at legacy fees, and dev must behave like production. The options are kept below for the record:

| Option | What happens | Assessment |
|---|---|---|
| **(a) Keep and freeze** (chosen) | Legacy `fees`, `fee_versions`, `fee_types`, `fee_groups` rows stay unchanged, with `fee_catalog_group_id = NULL`. Accounting re-enters the real catalogue through the new UI. The old editor becomes read-only. | Same path works in dev and production. No guessing of mappings. History intact. |
| (b) Automatic mapping | A script maps legacy fees to groups and breakdowns. | Needs the official mapping from Accounting. Wrong seeds (L3) make guessing unsafe. |
| (c) Wipe in dev | Delete legacy fee data in dev only. | Dev stops resembling production; the production path still needs (a) or (b). Requires explicit approval. |

---

## 8. Test plan

Environment for all database tests: a dedicated MariaDB `_test` database, the same way the existing `tests/payment-fee-setup-backend-regression.php` works. **NOT TESTED in this run**; no database here.

| Task | Positive | Negative | Authorization | Idempotency / concurrency | Financial invariant |
|---|---|---|---|---|---|
| FS-T3 migration A | tables, keys, CHECKs exist | second OPEN insert fails; duplicate AY + semester fails (even when ARCHIVED); `end < start` fails; CLOSED without reason fails | — | apply → rollback → apply leaves the same schema | rollback refuses when rows exist |
| FS-T4 term service | create, edit (each status), open, close, archive; AY derived status for each case | overlap (all statuses, inclusive ends); term dates outside AY dates rejected, and AY date edit that would push a term outside rejected (J5.20); adjacent next-day allowed; reopen, restore, delete rejected; edit AY while Open rejected; date edit after any billing or payment rejected; close with blockers rejected; archive an opened Upcoming term rejected | officer, cashier, mis_admin, student → 403 on every write | two parallel Open requests: exactly one succeeds; two parallel date edits: no overlap results | failed Open writes no partial change; audit outbox row exists for every success, and for failed attempts |
| FS-T5 term API and UI | frames 3, 4, 7 render; confirmation summary shown | specific error messages; CSRF missing → 403 | menu and page hidden from non-admin; direct URL → 403 | double-click Open sends one request | — |
| FS-T6 migration B *(Rev 4)* | as A | line `amount = 0` fails; duplicate breakdown in version fails; restore onto an active duplicate name fails; second Active per group-term fails; **Archived group or version with a NULL reason fails, beside the blank-reason test (NULL-passes-CHECK)**; **Active version with a NULL applicability flag fails (FS-07)** | — | apply → rollback → apply | legacy `fees` rows unchanged (row count and checksum before and after) |
| FS-T7 catalogue *(Rev 4)* | **create** groups (FS-01 rule 1) with the enrollment-priority flag chosen explicitly; rename, archive, restore groups and breakdowns, with reason; set allocation priority and breakdown order; add and archive program codes | restore with active duplicate name (system-wide among non-archived, OD-8); rename without reason; move breakdown to another group; program code with lowercase or spaces rejected; year level outside `'1'`–`'4'` rejected | 403 for non-admin | parallel rename to the same name: one wins | rename changes the name shown in **Drafts** but not in any Active, Superseded, or billing snapshot (OD-9) |
| FS-T8 versions *(updated 2026-11-13, OR-15)* | create Draft (**Upcoming or Open term**), edit, duplicate, activate (Open term only), supersede, archive; group total equals the sum of lines; activation fills every name snapshot; Drafts in an Upcoming term stay Drafts when the term opens; **(Rev 4) reorder by replacing the whole line list; an Upcoming term archived unused archives its Drafts** | **Draft in a Closed or Archived term**; **activate a Draft in an Upcoming term → rejected**; activate with no lines; amount with 3 decimals; **(Rev 4) amount sent as a JSON number, amount 0, applicability not chosen at activation, behavior other than Standard or One-Time**; line widening group scope; edit Active, Superseded, Archived; activate a Draft containing an archived breakdown; scope value not in the program list or not in `'1'`–`'4'` | `fee.activate` without explicit grant → 403 | stale `row_version` → 409; two parallel activations of different Drafts for one group: one wins, one Active remains | activation creates zero billing rows (count before = after); a Draft in an Upcoming term does not lock term dates (OR-15) |
| FS-T9 copy schedule *(updated 2026-11-13, OR-15)* | Drafts created in the target term (**Upcoming or Open**) from a Closed or Archived source | source is Open or Upcoming; **target is Closed or Archived** | 403 for non-admin | re-run creates nothing (skip rule); archived breakdowns skipped with a warning | nothing auto-activated; source unchanged |
| FS-T11 read contract | returns Active versions, lines, and scopes for a term | unknown term; Draft and Superseded never returned | — | — | amounts returned as strings or centavos, never float |
| FS-T12 migration C *(Rev 4: review fix #1)* | as A; **one assessment billing per student-term is enforced (acceptance criterion)** | **a second billing row for the same student and term (for example an Adjustment billing or a rerun) cannot carry the same breakdown charge again**; second item for the same breakdown on one billing fails; REVERSAL with a NULL reason fails; second CHARGE row for the same item fails; second REVERSAL of one charge fails; REVERSAL without reason fails; `DELETE FROM billing` with items now fails (RESTRICT) | — | apply → rollback → apply; two parallel assessments for one student: one One-Time CHARGE only | existing billing rows unchanged; reversed One-Time is **not** charged again while FS-03 is open |
| FS-T13 assessment switch | one item per applicable breakdown with full snapshot | narrowed line excluded for a non-matching student | — | retry adds nothing; replacement version does **not** double-charge | managed items visible in cashier fetch, allocation, and online validation |

---

## 9. Task sequence

**Canonical register:** no P0–P9 task register exists in this repository, so these tasks **cannot be mapped to it yet**. The `FS-T*` IDs are working labels only until mapped.

Every task below except FS-T2 needs **G0 authorization**. FS-T2 is preparation work only.

| Task | Scope | Depends on | Blocked by |
|---|---|---|---|
| **FS-T2** | Phase 0 evidence: `SHOW CREATE TABLE` for fee, billing, allocation, and outbox tables in dev; applied-migration list; `SELECT VERSION()` on XAMPP and HostForge; real FK name on `billing_items.billing_id` | The three decision documents are in `docs/fee-setup/` of the rebuild branch; `rebuild/future-payment-system` is pushed | You (database access; read-only query list to be prepared) |
| **FS-T3** | Migration A (terms), dev only | FS-T2 | G0 |
| **FS-T4** | `AcademicTermService` + tests | FS-T3 | ISS-06 for the full close/archive blocker list (can ship with the confirmed blockers and the manual checkbox) |
| **FS-T5** | Term API + Academic Terms tab (frames 3, 4, 7) | FS-T4 | — |
| **FS-T6** | Migration B (catalogue and versions), dev only | FS-T3 | G0 |
| **FS-T7** | `FeeCatalogService` + API + Fee Catalogue tab (frame 5); admin program list + `FeeApplicabilityScopeProvider` | FS-T6 | — (OD-11 answered, Rev 4) |
| **FS-T8** | `FeeScheduleVersionService` + API + Fee Schedule tab and edit modal (frames 1, 2) | FS-T5, FS-T7 | — |
| **FS-T9** | Copy Schedule (frame 6) | FS-T8 | — |
| **FS-T10** | Retire legacy editor controls: remove Optional, Manual, Required, free-text AY, and the Legacy button; old endpoints become read-only (OD-1: keep and freeze) | FS-T8 | — |
| **FS-T11** | `PublishedFeeScheduleReader` + `TermActivityReader` contracts and tests | FS-T8 | — |
| **FS-T12** | Migration C (billing snapshot, One-Time ledger, `billing_items → billing` FK to RESTRICT), Billing workstream | FS-T11 | G0 |
| **FS-T13** | Assessment reads the new schedule; fix the NULL-category visibility (L4) in allocation, cashier fetch, and online validation | FS-T12 | FS-05 order, DEF-11 (student program and year) |
| **FS-T14** | Allocation ordering by snapshots (FS-05) | FS-T13 | FS-05 |
| **FS-T15** | Allow online tuition payment (OD-5): remove the four `category_id = 1` blocks (N12), with full payment regression. Payment workstream, not Fee Setup. | FS-T13 | OD-13 (does enrollment priority now include tuition?) |
| **FS-T16** | Per-unit tuition: migration D + assessment uses Registrar units (section 6.4.1) | FS-T13 | DEF-11 units contract, OD-12 |
| **Later** | Close any real term | an adjustment workflow exists and is tested (owner review) | ISS-15 (adjustment workflow) and ISS-16 (derived balance). **No real term may be closed before ISS-15 is done**, because after closing, the old term can no longer be assessed (J5.7, J5.8). |

**Hard ordering rule:** no billing may be generated from the new schedule until FS-T13 has fixed L4 and L5. Otherwise students get charges the cashier cannot see, or get charged twice.

---

## 10. Risks

| # | Severity | Risk | Mitigation |
|---|---|---|---|
| R1 | High | L4: new-schedule items invisible to cashier, allocation, and online validation | Hard ordering rule (section 9); FS-T13 acceptance test |
| R2 | High | L5: double charge once Superseded exists | `uq_billing_items_term_breakdown`; ship migration C before any replacement is used in billing. **Rev 4 (review fix #1):** that key works only inside one billing row, so FS-T12 must also enforce one assessment billing per student-term and test a second billing row for the same student-term |
| R3 | High | Deployed schema unknown; migrations marked PREPARE ONLY | FS-T2 before FS-T3 |
| R4 | Medium | Date overlap is service-enforced only | Calendar lock row; concurrency test |
| R5 | Medium | Two billing paths (legacy and managed) coexist | FS-T10 makes legacy setup read-only; billing switch is a separate approved task |
| R6 | ~~Low (accepted)~~ **Closed (Rev 4)** | ~~"Versions only for the Open term" means next-term fees can be prepared only after the current term is closed and the next one opened~~ | **Resolved by OR-15:** Drafts can be prepared in an Upcoming term while the current term runs; only activation waits for the term to open. |
| R7 | Medium | Writer rewrites billing totals (N6) | Out of FS scope; ISS-16 |
| R8 | Medium | Rebuild branch not visible here | Re-verify step in section 1.3 |
| R9 | Low | Collation mix (`general_ci` vs `uca1400`) | Match related tables; Phase 0 confirms the version |
| R10 | Low | Docs drift: `docs/bpa` AD-1 "four categories", rules file "modular monolith" (N9, N10); `docs/bpa` C4 still describes tuition as not payable online (EJA) | Separate documentation task |
| R11 | Medium | Admin program codes may not match Registrar codes later | Same format as Registrar; reconciliation report when Registrar connects; never auto-rename |
| R12 | High | Online tuition (OD-5) reverses an explicit legacy rule in four code paths (N12) | Separate task FS-T15 with payment regression tests; not mixed into Fee Setup work |

---

## 11. Open decisions

These need an owner decision before the task that depends on them. Answers come only from the owner; none were decided by this analysis.

| ID | Decision | Options | Recommendation | Needed before |
|---|---|---|---|---|
| OD-1 | Legacy fees in dev | keep and freeze / auto-map / wipe | **ANSWERED: keep and freeze** (owner withdrew "wipe") | — |
| OD-2 | Program code list while there is no Registrar connection | — | **ANSWERED: admin-maintained list, Registrar code format** (`UPPER(TRIM)`, year levels `'1'`–`'4'`). No existing local source was found (N11). Section 6.3.1. | — |
| OD-3 | Allow more than one Draft per group per term? | one / many | **ANSWERED: one.** One Draft and one Active per group per term. `uq_fgv_one_draft_per_term` stays. | — |
| OD-4 | Must term dates fall inside their AY dates? | — | **ANSWERED: yes, APPROVED in J5.20.** Enforced by the service (section 6.2). | — |
| OD-5 | Tuition online and per unit | — | **ANSWERED: tuition can be paid online; tuition is per unit at ₱529 per unit (owner-stated), which needs units from Registrar; configured as a Fixed amount for now.** FS-T15 and FS-T16; section 6.4.1. | — |
| OD-6 | Confirm the operational implication of R6 | — | **ANSWERED: accepted in J5.7 and J5.8** (see R6; open early per J5.42) | — |
| OD-7 | Meaning of "current AY" for AY archive | — | **ANSWERED: the AY of the Open term; if none, the AY of the most recently opened term.** | — |
| OD-8 | Scope of group-name uniqueness | — | **ANSWERED: system-wide, non-archived only.** Matches `uq_fee_catalog_groups_active_name`. | — |
| OD-9 | Does a rename update existing Drafts? | — | **ANSWERED: yes. Draft lines read the name from the catalogue; the snapshot is taken at activation; Active and Superseded never change.** Applied to group names too, for consistency. | — |
| OD-10 | Commit target for this document | — | **ANSWERED: a branch made from `rebuild/future-payment-system`, never PR #21.** Not committed by this session, because that branch is not on the remote yet. | — |
| OD-11 | Who maintains the admin program list? | accounting_admin (`fee.manage`) / mis_admin | **ANSWERED (owner, 2026-11-14): accounting_admin maintains the admin program code list through `fee.manage`** (FS-08: Fee Setup is Accounting Admin only) | — |
| OD-12 | Can enrolled units be fractional (e.g. 1.5)? Which units count for tuition (lecture, lab, both)? | whole units only / decimals allowed | **ANSWERED (FS-09 rules 2–3): whole numbers only. Which units count is the Registrar's decision, outside the Payment system.** | — |
| OD-13 | Now that tuition is payable online, does **enrollment-priority** allocation include tuition? Today it excludes tuition (N12). | include / keep excluded | **ANSWERED (FS-09 rule 10): no.** The Fee Group flag `excluded_from_enrollment_priority` replaces the `category_id = 1` checks | — |

Still open from the handoff: ISS-01, ISS-06, ISS-15, ISS-16, FS-03 re-charge after reversal (the Rev 2 ledger keeps this open on purpose), FS-05 order, DEF-11, Phase 0. ISS-25 was resolved on 2026-11-14 (FS-08 rule 3).

**Still waiting for an answer (Rev 4):** none of the OD items. Open FS items are listed in `FS_Fee_Setup_Decisions_FS-01_to_FS-09.md` ("Still Pending"): EJA cap for Summer and where the cap is configured, mid-year transferees (FS-03), the real group priority and breakdown order (FS-05).

---

## 12. Rollback considerations

- Each migration has its own rollback script that **refuses** to run once business rows exist. After that point, recovery is forward-only (a new corrective migration) or restore from backup.
- `payment_audit_outbox` is shared with School Sales; no fee-setup rollback may drop it.
- The `fees` change adds columns and a key only. Rollback drops them in reverse order (FK, unique key, generated column, column), and only while no row has `fee_catalog_group_id` set.
- Application rollback: the new tabs sit behind a feature flag until FS-T10. Turning the flag off returns the old page, which keeps working because no legacy table is changed.
- Billing migration C has the strictest rule: once any billing item carries a breakdown line id, rollback is forward-only, because those are financial records.

---

## 13. Revision history

### Rev 2 (2026-11-13): owner review "FS-T1 Review — Mga Sagot at Puna"

| Review item | Change in this document |
|---|---|
| Do not push to `claude/adoring-shannon-5re0km` / PR #21; use a branch made from `rebuild/future-payment-system` | Header and OD-10 updated. This session did not commit the file. |
| Decision documents missing from the clone | Still missing. FS-T2 now depends on them being in `docs/fee-setup/` of the rebuild branch. |
| OD-1 keep and freeze | Section 7 and OD-1 marked answered |
| OD-3 one Draft per group per term | OD-3 marked answered; `uq_fgv_one_draft_per_term` stays |
| OD-4 term dates inside AY (J5.20) | Enforcement row added in section 6.2; FS-T4 tests added |
| OD-6 accepted (J5.7, J5.8, J5.42) | R6 lowered to accepted; OD-6 marked answered |
| `UNIQUE(student, breakdown)` would block re-charging a reversed One-Time | Replaced `one_time_fee_charges` with append-only `one_time_fee_ledger`. The strictest rule (never re-charge) stays in the service until FS-03 is decided. Changing it later needs no schema change. |
| `billing_items → billing` CASCADE should be RESTRICT | Added to migration C (FS-T12), with preflight, test, and the two affected test files |
| An adjustment workflow (ISS-15) is required before closing any real term | Added to the task sequence ("Later" row) |

### Rev 3 (2026-11-13): answers to OD-2, OD-5, OD-7, OD-8, OD-9

| Answer | Change in this document |
|---|---|
| OD-2: admin-maintained list; check existing sources first; use the Registrar code format | Checked `RegistrarCohortClient.php` and `SchoolSalesApplicabilityScopeProvider.php`: no local list exists; Registrar cohorts are the only source and are not connected (N11). Added `fee_program_codes`, year levels `'1'`–`'4'`, and a `FeeApplicabilityScopeProvider` interface (section 6.3.1). New OD-11. |
| OD-5: tuition payable online; per unit at ₱529, needs Registrar units; Fixed amount for now | Found four online-tuition blocks (N12) and no units source (N13). Added FS-T15 (online tuition, payment workstream) and FS-T16 (per-unit, migration D, section 6.4.1). ₱529 is configuration, never hardcoded. New OD-12, OD-13; risks R11, R12. |
| OD-7: AY of the Open term, else of the most recently opened term | Section 5.4 row updated |
| OD-8: system-wide, non-archived only | Confirms the existing design (`uq_fee_catalog_groups_active_name`) |
| OD-9: Drafts follow the catalogue; snapshot at activation | `group_name_snapshot` and `breakdown_name_snapshot` are now NULL while Draft and filled during activation; activation blocked if a Draft contains an archived breakdown; FS-01 row and FS-T7/FS-T8 tests updated |

### Repository copy (2026-11-13)

| Change | Reason |
|---|---|
| FS-T8 row: Draft allowed in an Upcoming or Open term; negative case is now "Draft in a Closed or Archived term"; added "activate a Draft in an Upcoming term → rejected"; Draft does not lock term dates | J5 OR-15, as the owner's handoff required |
| FS-T9 row: target may be Upcoming or Open; negative case is now "target is Closed or Archived" | J5 OR-15, as the owner's handoff required |
| Header note listing later decisions that supersede or clarify this text | FS reconciliation and J5 Rev 4 (2026-11-13) |

### Rev 4 (2026-11-14): later decisions applied, OD-11, review fixes (owner, autonomous batch)

| Item | Change in this document |
|---|---|
| OR-15 (FS-02 rules 1, 8; Copy Schedule rules 1–2) | Section 5.2 rows: Drafts in an Upcoming or Open term, activation Open only, Drafts archived with an unused Upcoming term, Copy Schedule source and target. Enforcement table in 6.3. FS-T8 test row. R6 closed |
| FS-01 rule 1 | Section 5.2: Accounting Admin creates Fee Groups. FS-T7 test row |
| FS-07 rule 1 | Section 5.1 J2 row; `applies_to_all_*` have **no default** (NULL = not chosen); `chk_fgv_state` requires both on Active and Superseded; FS-T6 and FS-T8 test rows |
| FS-09 (rules 1–3, 9, 10, 14–15) | Section 5.1: no Fixed tuition, tuition not assessed until the units contract, units out of scope; `excluded_from_enrollment_priority` on `fee_catalog_groups` and its billing snapshot; section 6.4.1 note. OD-12 and OD-13 answered |
| OD-11 | Answered: accounting_admin through `fee.manage` (section 6.3.1, section 11) |
| Review fix #1 (L5 scope, owner text) | Section 6.4 note; FS-T12 row requires one assessment billing per student-term and a second-billing test; R2 |
| Review fix #3 (no float) | Section 5.1 row; enforcement row in 6.3: amounts as strings, pattern parsing, DECIMAL sums |
| Review fix #4 (line order) | Section 5.3 row; enforcement row in 6.3: a Draft's lines are replaced as a whole in one transaction |
| NULL-passes-CHECK | Made a general rule for every migration; `chk_fee_catalog_groups_archive`, `chk_fgv_state`, `chk_otfl_shape` rewritten with `IS NOT NULL`; NULL tests added to the FS-T6 and FS-T12 rows |
| `row_version` | Kept on `fee_group_versions` (and the applied AY and term tables); dropped from `fee_catalog_groups` (note in 6.3) |
| ISS-25 | Marked resolved (2026-11-14) in section 11 |
