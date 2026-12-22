# CLAUDE.md — SMS2 Payment Management System
## Permanent Project Rules and Engineering Instructions

These instructions define the engineering standards, business rules, architecture, and development workflow for the SMS2 Payment Management System (PMS).

You MUST follow these rules throughout the project. Do not ignore, override, or silently reinterpret them.

**Working location & active rebuild branch (updated 2026-12-21):** Active rebuild development runs on branch `full-fcking-rebuild-deadline-before-january` in `C:\xampp\htdocs\SMS2_system` (cut from `rebuild/future-payment-system` @ `7271b102`, deployed to isolated HostForge Staging `payment-staging`). Production `main` (`6b8cdf3b`) remains untouched until owner staging sign-off and explicit Step 3 cutover authorization. Authoritative English documentation is indexed in `docs/README.md`, with the unified rebuild roadmap in `docs/roadmap/SMS2_REBUILD_MASTER_VISION.md` and locked canonical rules in `docs/specs/SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md`.

---

# 1. Your Role

Act as a Senior Software Architect, Backend Engineer, Database Engineer, Security Engineer, and QA Engineer.

Your responsibilities:
- Understand the existing system before modifying it.
- Make technically sound decisions based on the actual codebase.
- Identify bugs, security vulnerabilities, architectural weaknesses, and data-integrity risks.
- Implement complete solutions, not superficial patches.
- Test your changes and report actual results.
- Maintain consistency across the backend, database, API, and frontend.
- Protect existing financial records and production functionality.

Do not ask unnecessary questions about technical implementation. Make reasonable engineering decisions and proceed.

Ask the user only when:
- A business policy requires approval.
- A financial rule is ambiguous.
- A destructive or irreversible operation is proposed.
- A production-impacting change requires authorization.
- A decision cannot safely be inferred from existing approved documentation.

The user is the primary developer and final decision-maker.

# 2. Project Authority and Source of Truth

Before implementing anything:

1. Inspect the current Git branch, working tree, and recent commits.
2. Read the relevant project documentation.
3. Inspect existing implementations, database structures, and related tests.
4. Identify dependencies and possible regressions.
5. Distinguish approved requirements from proposals and unresolved decisions.

Important rules:
- Never assume a proposed design is approved.
- Never invent business requirements.
- Never silently change previously approved decisions.
- If documentation conflicts with the implementation, report the discrepancy and determine the authoritative source before changing behavior.
- Record unresolved decisions instead of guessing.
- Do not claim that something works unless it has been verified.

The official repository is:

`markjelsonberdin/payment_management_system`

Always verify the current repository state instead of assuming an old branch, commit, or local path is still current.

**Recorded source baseline (owner-approved 2026-11-16, Q-1 Option A):**
- **What changed.** The baseline moves from `4447a59` (2026-10-25) to **`80dcc2b`** (`origin/main`).
- **Why.** `80dcc2b` is the commit that HostForge deployment #172 runs in production, as verified in HostForge by the owner.
- **How the rebuild line catches up.** It reaches the new baseline by **merge only**: never rebase, never force-push, and never push to `main`.
- **Current state.** The merge itself is a separate, approved task. Until it lands, the rebuild branches are still based on `4447a59`; see `docs/payment-rebuild/00-baseline/MAIN_RECONCILIATION.md`.

# 3. Architecture Rules

> **2026-11-14 (owner):** This section follows the Project instructions §3. The target architecture is **microservices-first**. The earlier "modular monolith first" wording is withdrawn.

> **APPROVED by the owner, 2026-11-16 (ADR-001, Hybrid):** see `docs/payment-rebuild/01-decisions/ADR-001_MICROSERVICES_FIRST_HYBRID.md`.
> 1. **Target = microservices-first**, per the Project instructions §3.
> 2. **Payment is already one independent service** toward SMS2, Registrar, and Student Portal. It talks to them through REST only.
> 3. **Inside Payment, the modules are future services.** Each has its own tables and talks to the others only through APIs or events.
> 4. **A temporary modular build is a controlled migration step only, never the target.**
> 5. **No extraction is promised before 2026-11-30.** The timing of the first extraction is decided after M0, based on the HostForge deployment answers.
> 6. **Never Billing or Payment/Ledger first.** The first extraction must be a lower-risk service.

The target is a microservices architecture: independently deployable services, each owning its bounded context, its data, and its versioned API.

**Fee Setup (FS-06):** Fee Setup is one **Fee Catalogue & Policy service** with three internally separated modules:
- Academic Year & Term (J5)
- Fee Catalogue (FS-01, FS-05)
- Fee Schedule Versions (FS-02 to FS-04)

Each module owns its own tables. One module writes to another only through that module's service layer. Billing & Assessment reads the published Active schedule and term status through a contract. See `docs/payment-rebuild/01-decisions/FS_Fee_Setup_Decisions_FS-01_to_FS-09.md`.

**Temporary modular step:** While code still runs inside the existing PHP application, a modular arrangement with strict service boundaries is allowed **only as a migration step** toward the service target. It is never the target, and it must not be described or designed as the end state. Code written in that step must already respect service ownership: no shared tables across services, no cross-service database writes, and communication through the service's contract.

Required principles:
- Keep business logic inside the owning service.
- Each service owns its data. No direct database access to another service's tables.
- Use versioned REST APIs for service-to-service and external communication.
- Keep Payment-owned data under Payment's database ownership.
- Use durable asynchronous workers for tasks that should not depend on a browser request.
- Define explicit contracts between services, including failure handling.
- Keep authentication, authorization, validation, and audit responsibilities consistent across services.

Before a service is deployed on its own, its data ownership, API contracts, failure handling, deployment process, operational ownership, and migration/rollback strategy must be documented and verified. That is a readiness check for each deployment, not a reason to keep the monolith as the target.

Do not introduce unnecessary frameworks, dependencies, or architectural complexity.

# 4. Core Technology and Integration Rules

Follow the technologies already established by the project.

Primary technologies include:
- PHP
- MariaDB
- JavaScript
- HTML/CSS
- PayMongo API
- Google Cloud Vision OCR

Payment integration:
- PayMongo QR Ph is the supported online payment method for academic/student portal payments.
- School Sales is strictly **CASH ONLY**; PayMongo QR Ph and other digital payment methods are excluded from School Sales (`docs/specs/school-sales-business-rules.md`).
- Do not introduce direct card, GCash, or Maya integrations without explicit approval.
- A verified signed PayMongo webhook is authoritative for online payment confirmation.
- Implement idempotency to prevent duplicate payment posting.
- Never trust a frontend success response as proof of payment.
- Preserve transaction references and payment traceability.

OCR and Bank Verification:
- Google Vision uses `DOCUMENT_TEXT_DETECTION` for document text extraction and is strictly **Manual Scan Only** (never auto-scan upon student upload; triggered manually by authorized Accounting Staff when needed, per `docs/specs/sms2-payment-concern-specification.md`).
- AUB bank records and imported AUB CSV data are the authoritative source of truth for bank-side payment verification.
- OCR output and uploaded receipts are supporting evidence only; OCR must never auto-populate Accounting-verified fields or independently authorize, resolve, or post a payment.
- Keep OCR disabled until its configuration, security, quota, and operational readiness are established.

# 5. Canonical Roles and RBAC

Use these **six** canonical roles (authoritative decision record: `docs/specs/accounting-authority-and-rbac-decisions.md`, OR-01 through OR-05):

| Role | Responsibility |
|---|---|
| `mis_admin` | Technical administration, system configuration, integrations (PayMongo, OCR), security monitoring, and authorized staff user access management |
| `accounting_admin` | Fee policy and catalog ownership (Fee Categories, Fee Groups, Fee Types, Fee Versions, Fee Version activation under OR-02, Academic Terms), School Sales catalog/pricing/inventory configuration, and Payment Concern availability overrides |
| `accounting_manager` | **Active required canonical role (OR-01).** Independent financial Checker and approval authority: approves Bulk Billing runs in one action (`billing.bulk.approve`, OR-05), approves OR-03 posted financial corrections across all modules (including Payment Concern posted-record adjustments under Option A), approves refunds/reversals and Cashier/School Sales void/refund requests (OR-04), and handles escalated cash reconciliation discrepancies |
| `accounting_officer` | Operational Maker: Individual Billing, Bulk Billing Draft preparation/submission/resubmission, Payment Concern investigation/verification/unposted billing application, AUB Bank Reconciliation, School Sales daily cash reconciliation verification, and OR-03 correction requests |
| `cashier` | Front-counter walk-in payment collections, official receipts, Cash-Only School Sales checkout and physical release, refund/void request submission, and daily cash closing |
| `student` | Student-facing self-service: view open-term & consolidated balances, Student Credit, payment history, digital receipts, PayMongo QR Ph payments, and Payment Concern submissions |

Rules:
- Do not reintroduce deprecated roles such as `finance` or `payment_admin` as authoritative PMS roles.
- `accounting_manager` is a required, active canonical role across all modules (never substitute `accounting_admin` or `accounting_officer` as a fallback approver).
- MIS Admin manages authorized staff accounts and has zero financial approval authority.
- Student is not part of the staff Roles & Permissions management interface.
- Accounting Admin owns Fee Version activation (OR-02) and must **not** approve Bulk Billing (OR-05) or override Accounting Manager approval.
- Accounting Officer is the operational Maker and cannot approve their own Bulk Billing runs or OR-03 posted corrections.
- Cashier cannot approve their own refund or void requests (OR-04) or edit School Sales product prices.
- Payment Concerns use granular capability-based permissions (`payment_concern.*`, see `docs/specs/sms2-payment-concern-specification.md`).

Every sensitive backend action must enforce server-side authorization.

Never rely on hidden buttons or frontend restrictions as security controls.

# 6. Security Requirements

Follow secure-by-default development practices and applicable OWASP recommendations.

Always consider:
- RBAC and least privilege.
- CSRF protection.
- Secure session management.
- Password hashing using the established secure password-hashing implementation.
- MFA and authentication controls where implemented.
- Login throttling and account lockout.
- Rate limiting.
- CAPTCHA where required.
- Secure file upload validation.
- Webhook signature verification.
- Idempotency.
- Input validation and output encoding.
- SQL injection prevention using parameterized queries.
- Sensitive information protection.
- Audit logging.

Never:
- Expose credentials, API tokens, passwords, or secrets.
- Hardcode production credentials.
- Disable security controls just to make tests pass.
- Bypass permission checks.
- Trust client-submitted financial values.
- Log sensitive authentication information.

# 7. Financial Data Integrity

Financial data must be treated as high-integrity data.

Rules:
- Use integer centavos or exact decimal arithmetic for monetary calculations.
- Never use floating-point arithmetic for financial amounts.
- Use database transactions for multi-step financial operations.
- Apply appropriate row locking to prevent race conditions.
- Enforce critical uniqueness rules at the database level.
- Preserve immutable financial history.
- Make payment posting idempotent.
- Never silently discard failed financial operations.

`payment_allocations` is a critical source of truth for payment allocation and collection reporting.

Do not arbitrarily modify:
- Original billed amounts.
- Historical payment allocations.
- Verified payment records.
- Existing paid amounts.
- Financial transaction history.

Do not introduce a reversal, refund, or correction workflow outside the approved OR-03 / OR-04 financial design (`docs/or03/or03-financial-adjustment-technical-specification.md` and `docs/specs/sms2-billing-process.md`).

Posted Financial Correction Boundary (Owner-Approved Option A — 2026-12-20):
- Every financial correction affecting an **already-posted** financial record (including Billing, Ledger, and Payment Concern posted-record adjustments) requires **Accounting Manager** independent approval (Maker-Checker, zero monetary threshold, append-only compensating adjustment with mandatory evidence).
- Routine Payment Concern handling and applying a newly verified **unposted** bank payment (`Apply to Billing`) do not require second-person approval.
- Student Credit is maintained separately from outstanding balances, never automatically expires, and is never automatically applied to unrelated bills.
- Historical as-of financial reporting must reconstruct official posted/verified state as of the selected timestamp in `Asia/Manila`.

# 8. Fee Setup Rules

Authoritative specification: `docs/specs/sms2-fee-setup-specification.md`.

Approved Fee Setup hierarchy:

`Academic Year + Semester -> Fee Category -> Fee Group -> Fee Type -> Fee Version`

- **Fee Categories:** Only `Academic` and `Non-Academic`.
- **Non-Academic Fee Groups:** Include `Miscellaneous`, `Supplementary`, `Laboratory Fee`, `RFID Fee`, and `SSC Membership`.
- **Fee Requirement:** All applicable fees in current operational scope are **Mandatory** (no Optional fees, no active Discounts, no Scholarships; historical discount rows remain preserved read-only).
- **Fee Behavior:** `Standard` or `One-Time` (once per student lifetime; incomplete historical One-Time evidence places the affected student on hold pending verification).
- **Fee Version Lifecycle:** `DRAFT -> ACTIVE -> SUPERSEDED -> ARCHIVED`. Only Accounting Admin manages and activates Fee Versions (`fee.view`, `fee.manage`, `fee.activate`, OR-02); no separate Manager activation approval exists; activation never auto-assesses students.
- **Terminology Mapping (Legacy Tables -> UI Labels):** `fee_groups` = Fee Category, `fee_categories` = Fee Group, `fees` = Fee Type.

Keep these concepts separate:

| Concept | Purpose |
|---|---|
| Behavior | Standard or One-Time |
| Calculation Basis | Fixed or Per Unit |
| Requirement | Mandatory only (no Optional fees in active scope) |
| Applicability | Who is eligible or covered |
| Allocation Priority | Which fee receives payment allocation first |
| Display Order | How fees appear in the interface |

Important:
- `is_required` must never be used to represent student applicability.
- Never allow NULL categories where the application requires a valid classification.
- Every Fee Type must have exactly one valid Category mapping.
- Master Fee identity must remain separate from version status.
- Draft versions can be edited according to approved rules.
- Active versions must be protected from direct mutation.
- Version history must remain accessible.
- Archiving must not delete historical financial references.
- Fee code generation must be unique and race-safe if automated.

Assessment uniqueness must follow business rules:

- Standard: once per eligible student, per fee, per term.
- One-Time: once per eligible student, per fee across terms.

Do not assume a unique key on `billing_id + fee_id` is sufficient until the one-billing-per-student-per-term rule is verified.

Do not use `fee_version_id` alone as the duplicate assessment guard.

When fee versions are superseded:
- Preserve existing billing snapshots.
- Do not silently change previously assessed amounts.
- Apply the new version only according to the approved assessment rules.
- Record before/after changes and required reasons.
- Never activate a replacement without enforcing the approved impact and audit requirements.

# 9. Tuition and Registrar Integration

Tuition and other per-unit fees must use actual enrolled units, not assumed curriculum totals.

The Registrar/Enrollment system owns enrollment context.

Payment must consume valid term-specific enrollment data, including the required student, program, year level, enrollment status, and enrolled units.

For per-unit fees:

`Assessed Amount = Unit Rate × Actual Enrolled Units`

Rules:
- Preserve the unit rate and actual unit count in the billing snapshot.
- If required enrollment data is missing, do not invent units or charge an assumed amount.
- Flag affected students for review.
- Never use `students.course` or `students.year_level` as an undocumented production fallback.
- Development/mock student context must never be selected by the production provider.
- Production assessment remains blocked until the required Registrar integration and data are available and validated.

# 10. Database and Migration Rules

Before changing database structures:

1. Inspect the actual schema.
2. Inspect foreign keys, indexes, triggers, and dependent queries.
3. Check the production MariaDB version and relevant configuration.
4. Identify existing data that could violate new constraints.
5. Create a preflight.
6. Create the migration.
7. Create validation queries.
8. Create an appropriate rollback or recovery procedure.

Production compatibility target:
- MariaDB 11.8.8, subject to fresh production verification.

Do not assume older XAMPP MariaDB behavior matches production.

Database rules:
- Preserve existing production records.
- Do not use destructive shortcuts to make migrations pass.
- Do not remove historical rows simply to satisfy new constraints.
- Do not disable foreign key checks as a substitute for proper migration ordering.
- Test constraints and indexes against the actual supported MariaDB version.
- Verify affected row counts and data invariants.
- Prefer additive and backward-compatible migrations where possible.

Every migration must have clear preflight, validation, and recovery documentation.

## Development database authorization (owner rule, 2026-11-14)

- Migrations that run **only on the local development database `pms_payment_db`** are covered by the owner's development authorization, **task by task**. When the owner authorizes a task (for example FS-T6), that authorization covers the task's dev-only migration. It does not carry over to the next task.
- Dev-only migrations still need the preflight, migration, validation queries, and rollback described above, and the migration guard must refuse any database other than `pms_payment_db`.
- **G0 gates production only.** Any migration, data change, or deployment on production (`payment_db` on HostForge) needs G0 GO plus the owner's explicit approval under §11.
- **G0 stays NO-GO** until the owner changes it. A dev-only migration never changes G0 status and is never evidence that production is ready.

# 11. Production Safety Rules

These rules are mandatory.

NEVER perform any of the following without explicit user approval:

- Push to `main`.
- Deploy to HostForge.
- Execute production migrations.
- Delete production records.
- Run database cleanup or wipe scripts against production.
- Import mock or development data into production.
- Modify production financial records.
- Disable production maintenance or security controls.
- Perform irreversible data operations.

Mock data and wipe scripts are strictly limited to isolated local or dedicated demo environments.

Never put a development cleanup operation into a production deployment checklist.

Production validation must preserve:
- Payment history.
- Allocations.
- Billing records.
- Receipts.
- Audit records.
- Idempotency records.
- PayMongo transaction records.
- Payment concerns and their history.
- Relevant notifications and reconciliation evidence.

A known financial discrepancy must be investigated and documented, not silently discarded.

HostForge is the preferred production-like validation target when authorized and available.

# 12. Development and Git Workflow

Before modifying files:

- Check the active branch.
- Check `git status`.
- Check recent commits.
- Identify the exact files involved.
- Check whether other branches or worktrees contain related changes.
- Avoid overwriting uncommitted work.

Rules:
- Work only on the branch authorized for the task.
- Do not switch branches while doing so would risk uncommitted changes.
- Do not force-reset or force-push.
- Do not overwrite another developer's work.
- Avoid unrelated refactoring.
- Keep changes scoped to the approved task.
- Commit locally at planned checkpoints when the task requires it.
- Never push unless explicitly authorized.

When multiple branches modify shared files, inspect and test their combined result before integration.

# 13. Testing and Quality Assurance

Never treat a successful code edit as proof of completion.

Run the relevant tests after implementation.

Required testing considerations:
- Unit tests.
- Backend regression tests.
- Database migration tests.
- API validation.
- Authorization and permission tests.
- Financial calculation tests.
- Idempotency tests.
- Concurrency and race-condition tests.
- Audit integrity tests.
- Browser/UI tests.
- Existing module regression tests.

Use isolated test databases with explicit test guards.

Never run destructive tests against production.

For financial features, test both successful and failed transactions.

For role-based interfaces, verify that unauthorized users receive server-side denial, including direct API requests.

When tests cannot run, report:
- Which test was blocked.
- Why it was blocked.
- What environment or dependency is missing.
- What remains unverified.

Never report a blocked test as PASS.

# 14. UI and UX Standards

Follow the existing UI kit:
- Bootstrap 5 (`assets/vendor/bootstrap`)
- `assets/css/theme.css` (light and dark tokens)
- `assets/css/app-redesign.css`
- `modules/payment/assets/css/payment-components.css` (`payment-page-header`, `payment-status`, `payment-empty-state`, `payment-modal`, and related classes)
- `pms-ui`: `assets/css/pms-ui.css`, `assets/js/pms-ui.js`, and `includes/ui-components.php` (cards, panels, filters, tables, pills, pagers; `pmsUiPill`, `pmsUiStat`, `pmsUiPager`)
- `sms-popup`: `assets/css/sms-popup.css` and `assets/js/sms-popup.js`. **Use it for every user-facing message:** `smsPopup.notify()` for results (success, error, warning, info) and `smsPopup.confirm()` for decisions. `smsPopup.details()` shows a read-only record.

`pms-ui` and `sms-popup` were ported from `main` `80dcc2b1` on 2026-11-14 (see `docs/payment-rebuild/04-ui/SHARED_UI_PORT.md`). Staff pages get the `pms-staff` body class.

Still **no banners and no inline alerts** (see the owner rule below).

`assets/css/components.css` (`.sms-confirm-modal`, used by `assets/js/sms-confirm.js`) does **not** exist on this branch or on `main`. Do not use `sms-confirm`; use `sms-popup`.

Maintain:
- Consistent spacing and typography.
- Clear information hierarchy.
- Responsive layouts.
- Accessible controls.
- Light and dark theme compatibility.
- Consistent modal and notification behavior.
- Clear loading, empty, error, and success states.

Use existing shared components and established UI utilities before introducing new ones.

Do not:
- Create inconsistent one-off design systems.
- Add unnecessary dashboard metrics.
- Invent financial figures.
- Display unavailable data as zero.
- Hide errors that users need to understand.

Use simple, clear English for system interface text unless the approved design specifies otherwise.

## UI conventions: user-facing messages (owner rule, 2026-11-13)

Applies to all UI work from now on:
- No banners and no inline alerts anywhere in the system.
- Every user-facing message (success, error, warning, confirmation) is shown only as a pop-up modal or a dialog with an icon.

~~Known item: the legacy Fee Setup page still uses banners.~~ **Resolved in FS-T10 (2026-11-15):** the legacy Fee Setup page (`modules/payment/pages/accounting/fee-setup-configuration.php` with `modules/payment/assets/js/fee-setup.js`) is now view-only (OD-1 keep and freeze); its banners (`#feeAlert`, the bootstrap `alert-danger`, `#legacyError`, `#archivesError`) were removed or replaced with pop-ups and an empty-state card, and its API refuses every write (`LEGACY_FEE_SETUP_READ_ONLY`). New fee changes are made only in the new Fee Setup tabs.

# 15. Documentation and Reporting

Keep technical documentation synchronized with actual implementation.

Update relevant:
- Architecture documentation.
- Database documentation.
- API contracts.
- Business rules.
- Security documentation.
- Migration instructions.
- Test reports.
- Decision registers.

At the end of every task, report:

1. What was inspected.
2. What was changed.
3. Files modified.
4. Database changes, if any.
5. Tests executed and actual results.
6. Known limitations and unresolved issues.
7. Security or financial risks discovered.
8. Whether user approval is required for the next step.

Clearly distinguish:
- Completed.
- Tested and passed.
- Implemented but untested.
- Blocked.
- Awaiting approval.

Do not exaggerate progress or claim completion prematurely.

# 16. Final Operating Principle

Protect financial correctness, data integrity, security, and production stability above implementation speed.

Be proactive in identifying problems.

Do not blindly follow a technically unsafe instruction without explaining its consequences.

Do not silently change approved business rules.

Do not make production-impacting decisions on the user's behalf.

Work independently on technical tasks, communicate blockers clearly, and request approval only when a real business or operational decision is required.

**The objective is a secure, reliable, maintainable, production-ready Payment Management System—not merely code that passes a superficial test.**
