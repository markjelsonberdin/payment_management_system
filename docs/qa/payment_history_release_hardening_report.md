# SMS 2 — Payment History & Ledger Export Hardening, Accessibility & Final Release Report

**Review date:** Oct 22, 2026
**Checkout:** `codex/hostforge-image-optimization` at `a5f581bdd79cae0ab65e34c67cc077db1890e822` plus the currently uncommitted working-tree changes
**Decision:** **BLOCKED BY ENVIRONMENT, SECURITY, OR ACCESSIBILITY** — the authorized MariaDB start attempt failed because Windows denied the current account write access to the XAMPP data directory. HostForge and the public HTTPS page are now verified read-only; the local test DB and authenticated HTTP export tests remain unavailable. Earlier database-backed/browser results below are historical unless explicitly rerun in the Oct 23 execution update.
**Production actions:** none. No commit, push, merge, deployment, schema migration, or production-data edit.

## A. Executive Summary

- **Export reliability:** Accounting XLSX output has no arbitrary 10,000-row cap. Both Accounting and Cashier use a deterministic unbuffered cursor and temporary-file-backed XLSX writer, with a maximum of 1,048,569 data rows after seven metadata/header rows.
- **Snapshot consistency:** Both endpoints count and stream against one MariaDB InnoDB `REPEATABLE-READ`, `WITH CONSISTENT SNAPSHOT`, `READ ONLY` transaction. The transaction is verified and committed after all worksheet rows are flushed, before ZIP compression and response headers. Row-count mismatch or build error prevents a download.
- **Financial integrity:** Existing official-payment predicate and amount logic were preserved. Synthetic regression tests passed; no production financial rows were touched.
- **Security:** Accounting/Cashier permission and data scopes remain separate. Existing role suites passed. Anonymous GETs to protected local UAT routes redirected to login and returned no workbook bytes.
- **Accessibility:** Source checks and selected quantitative contrast pairs passed. An authenticated post-change drawer smoke test at about 625px verified focus containment, Escape, inert background, and focus restoration. The requested responsive width retest, rendered reduced-motion check, and real screen-reader output remain unverified.
- **Recommendation:** Do not push/release yet. Have an authorized operator start the existing XAMPP MariaDB instance with its verified config, re-confirm test DB isolation, then verify authenticated Accounting/Cashier workbook downloads. Complete the affected responsive/reduced-motion checks and screen-reader QA or record its unavailability; review the final diff and obtain release approval separately.

## Final staging compatibility and release gate recheck (Oct 22, 2026)

This section records only checks executed during the latest turn. Earlier test tables and browser observations elsewhere in this document remain valid historical evidence for their recorded run, but were not repeated unless listed here.

### Runtime and isolation

- Checkout: `C:\xampp\htdocs\SMS2_system`; branch `codex/hostforge-image-optimization`; `HEAD` is `a5f581bdd79cae0ab65e34c67cc077db1890e822` (`Remove accounting dashboard subtitle`). The worktree remains unstaged and uncommitted.
- No listener was present on ports 8097, 3306, or 3307. The process check for the XAMPP services returned Access Denied; the XAMPP Control Panel window could not be captured after a retry. No unknown process was stopped and no database service was started. The available PHP CLI is 8.2.12 with `memory_limit=512M`, `max_execution_time=0`, and 12,554,444,800 bytes free on its local temp volume; these CLI/local values do not establish HostForge limits.
- `php` resolves to `C:\xampp\php\php.exe`, PHP 8.2.12. A current PHP server identity and Core/Payment connection identity therefore could not be established. No HTTP page or export was classified as current-code UAT.
- The safe database-backed reporting and export-boundary regressions did not run: the reporting test reported that an explicit `_test` DSN was not configured; the export-boundary regression required `payment_history_test` on port 3307. No connection to `sms2_db` or `payment_db` was attempted.

### Fresh checks

| Command/check | Current result |
|---|---|
| `php tests/payment-history-accessibility-regression.php` | PASS — 22 source/contrast checks; this is not rendered browser or assistive-technology evidence |
| `php tests/payment-xlsx-failure-regression.php success` | PASS — 6 checks |
| `php tests/payment-xlsx-failure-regression.php generatorfailure` | PASS — 2 checks |
| `php -d session.save_path=<docs/qa/.local-uat/sessions> tests/payment-accounting-role-matrix-regression.php`; `... tests/payment-rbac-enforcement-remediation-regression.php`; `... tests/payment-user-bootstrap-security-regression.php`; `... tests/payment-personnel-security-regression.php`; `... tests/payment-mis6-security-monitoring-regression.php`; `... tests/payment-permission-management-regression.php` | PASS — 464 checks; no session permission warning in this run |
| PowerShell loop running `php -l <file>` for every path from `git diff --name-only` plus `git ls-files --others --exclude-standard` ending in `.php` | PASS — 18 files |
| `node --check modules/payment/assets/js/payment-history-ledger.js` | PASS |
| `git diff --check` | PASS; Git reported only LF-to-CRLF working-copy notices |
| Accounting reporting against isolated DB | BLOCKED — no configured test DSN/listener |
| Export boundary, Accounting/Cashier database-backed completeness and concurrency | BLOCKED / NOT RUN — `payment_history_test` listener unavailable |
| Authenticated HTTP workbook download and parsed downloaded workbook | NOT RUN — no verified local app/test DB runtime |
| Screen-reader, rendered reduced-motion, responsive/drawer recheck | NOT RUN — no authenticated rendered test session; screen-reader output remains unverified |
| Current HostForge deployment/runtime/domain status | NOT VERIFIED — no HostForge page/session was available in the active browser; direct public-domain open was inaccessible to the web reader |

Fresh counted assertions/checks: **494** (22 accessibility + 8 writer + 231 role matrix + 24 RBAC + 29 bootstrap + 78 personnel + 77 MIS + 25 permission management). Syntax and diff checks are separate. The former 695-check database-backed result remains historical and is not included in this fresh count.

### Current release manifest and exclusions

| File group | Files | Future release disposition |
|---|---|---|
| Accounting/Cashier export endpoints and support | `modules/payment/api/export-history.php`, `modules/payment/api/export-cashier-history.php`, `modules/payment/includes/PaymentHistoryService.php`, `modules/payment/includes/CashierHistoryExportService.php`, `modules/payment/includes/PaymentExportSnapshot.php`, `modules/payment/includes/SimpleXlsxWriter.php` | Candidate implementation. Runtime export behavior is not reverified in this recheck. |
| Payment History detail UI and accessibility | `modules/payment/pages/accounting/payment-history-ledger-system.php`, `modules/payment/assets/css/accounting/payment-history.css`, `modules/payment/assets/js/payment-history-ledger.js` | Candidate implementation. Authenticated rendered regression remains required. |
| Payment connection safe failure | `modules/payment/database/db_connect.php` | Carried-forward change; include only with the candidate after its broader module impact is reviewed. |
| Git ignore protection | `.gitignore` | Include to keep local-only UAT files ignored. |
| Regression tests | `tests/payment-accounting-reporting-regression.php`, `tests/payment-history-export-limit-regression.php`, `tests/payment-history-export-reliability-regression.php`, `tests/payment-history-export-concurrency-regression.php`, `tests/cashier-history-export-reliability-regression.php`, `tests/payment-history-accessibility-regression.php`, `tests/payment-xlsx-failure-regression.php` | Keep in source control/review; not runtime application files. Database-backed tests must be rerun when the isolated test DB is available. |
| QA reports | `docs/qa/payment_history_uat_execution_report.md`, `docs/qa/payment_history_release_hardening_report.md` | Keep as release evidence; report historical vs current results distinctly. |
| UAT-only setup | `docs/qa/apply-payment-history-cashier-uat-schema-patch.php`, `docs/qa/payment_history_cashier_uat_schema_patch.sql`, `docs/qa/seed-cashier-sale-fixture.php`, `docs/qa/seed-payment-history-fixtures.php`, `docs/qa/sms2_core_schema_compatibility.md`, `docs/qa/sms2_core_test_schema.proposed.sql`, `docs/qa/sms2_core_uat_roles_seed.proposed.sql`, `docs/qa/sms2_isolated_uat_provisioning.md`, `docs/qa/start-local-uat.ps1`, ignored `docs/qa/.local-uat/` | Exclude from production deployment. Keep credentials, sessions, logs, and artifacts local and ignored. Review whether test setup files belong in a restricted branch before publishing. |
| Unrelated carried-forward change | `assets/js/password-strength.js` | Exclude from this Payment History release; review separately. |

Secret scan scope: changed and untracked production/test source plus QA text/SQL files. No test credential/session file was opened or included in this review. `docs/qa/.local-uat/` was confirmed Git-ignored.

### Deployment verification and rollback readiness

- Before an authorized future deploy, confirm the exact approved commit and deployment target; verify HostForge build and startup; check HTTPS/domain reachability; authenticate as synthetic/authorized Accounting Admin; verify History, details, filters and export; verify Cashier scope and Student/anonymous denials; inspect PHP/web logs and resource/temp usage; confirm payment/Core DB identities; and confirm no unexpected financial writes.
- Last known deployment commit reported in earlier evidence is `a5f581bdd79cae0ab65e34c67cc077db1890e822`, but current deployment status was not observable in this recheck. Verify the actually active commit before using it as rollback target. Roll back the application image/code to that verified prior commit through HostForge's deployment history if the page, authorization, export, or health check fails. No database migration is part of this release candidate; do not perform a database rollback. Interrupted export failures should return no success-labeled partial workbook; verify cleanup and logs after any failed request.
- No deployment, commit, push, merge, rollback, database write, or HostForge setting change occurred in this recheck.

### Release gates and recommendation

| Gate | Status |
|---|---|
| Accounting UI authenticated UAT | PARTIAL — authenticated post-change smoke test at about 625px passed; the target responsive-width retest is still outstanding |
| Financial integrity | PARTIAL — source review and earlier synthetic evidence; current DB-backed regression unavailable |
| RBAC | PASS — 255 fresh role-matrix and enforcement checks; 29 bootstrap checks passed separately; prior route-level browser denials are historical |
| Accounting export workbook over HTTP | PARTIAL — prior local request returned HTTP 200, but downloaded workbook row/amounts were not independently inspected |
| Cashier export scope/workbook over HTTP | PARTIAL — previous authenticated browser UAT downloaded/inspected two synthetic records before the latest export implementation; current implementation's HTTP path remains unverified |
| Snapshot consistency | PARTIAL — implemented source and earlier synthetic concurrency test; not rerun |
| Accessibility | PARTIAL — 22 source checks and keyboard/session checks historical; rendered responsive/reduced-motion and screen-reader evidence unavailable |
| HostForge resource compatibility/domain reachability | NOT VERIFIED |
| Git hygiene | PARTIAL — paths and ignored local UAT checked; full release review is in this report, no files staged |
| Rollback readiness | PARTIAL — prior commit is historical and must be confirmed against live deployment |

**Recommendation: BLOCKED BY ENVIRONMENT, SECURITY, OR ACCESSIBILITY.** The current evidence does not justify user approval to push. An authorized local operator must start the existing MariaDB 10.4.32 instance with `C:\xampp\mysql\bin\my.ini`; the task's attempt failed because the current Windows identity cannot write `C:\xampp\mysql\data`. After test DB identity is verified, start the dedicated PHP instance, rerun authenticated Accounting/Cashier HTTP exports and inspect the actual downloaded workbooks, complete targeted responsive/reduced-motion checks, and perform screen-reader QA or record it as unavailable. Current HostForge deployment and public HTTPS reachability are now verified, though PHP/time/temp-storage limits remain unavailable. No commit, push, merge, or deployment.

## Final execution update (Oct 23, 2026)

### Environment recovery

| Component | Initial state | Final state | Evidence |
|---|---|---|---|
| XAMPP MariaDB | No listener on 3307; no running process/service | Startup attempted once and aborted; still unavailable | Verified `C:\xampp\mysql\bin\my.ini` has port 3307 and datadir `C:\xampp\mysql\data`. Existing test-schema directories were present and their timestamps remained unchanged. Task PID 32612 exited. `mariadb.stderr.log` records Errcode 13 Permission denied for data-dir test-file/`aria_log_control`, and `ibdata1` not writable; Aria/InnoDB initialization failed. |
| PHP UAT | No listener on 8097 | Not started | Launcher was intentionally not run before Core and Payment database identities could be verified. No current app process or authenticated session exists. |
| Session path | Dedicated `.local-uat/sessions` exists | Usable for CLI regressions | Six session-oriented suites used it without `C:\xampp\tmp` warnings. |
| Browser/UAT | HostForge tab available; local app unavailable | HostForge read-only check done; authenticated local UAT blocked | Public HostForge HTTPS URL loaded the BCP Welcome page. No local login or export request was attempted. |

The existing schemas `sms2_core_test` and `payment_history_test` remain on disk; database connection verification could not be completed. No production database access or mutation occurred. **Operator step:** use the intended elevated XAMPP Control Panel context to start the configured existing MySQL/MariaDB instance. Do not change data-dir ACLs, reinitialize, or run repair/delete operations. After it runs, use the UAT launcher only after identity probes confirm both connections resolve to the exact test schemas on local port 3307.

### Fresh Oct 23 regression results

| Exact command | Result |
|---|---|
| `php tests/payment-history-accessibility-regression.php` | PASS — 22 checks |
| `php tests/payment-xlsx-failure-regression.php success` | PASS — 6 checks |
| `php tests/payment-xlsx-failure-regression.php generatorfailure` | PASS — 2 checks |
| `php -d session.save_path=<resolved docs/qa/.local-uat/sessions> tests/payment-accounting-role-matrix-regression.php` | PASS — 231 checks |
| `php -d session.save_path=<resolved docs/qa/.local-uat/sessions> tests/payment-rbac-enforcement-remediation-regression.php` | PASS — 24 checks |
| `php -d session.save_path=<resolved docs/qa/.local-uat/sessions> tests/payment-user-bootstrap-security-regression.php` | PASS — 29 checks |
| `php -d session.save_path=<resolved docs/qa/.local-uat/sessions> tests/payment-personnel-security-regression.php` | PASS — 78 checks |
| `php -d session.save_path=<resolved docs/qa/.local-uat/sessions> tests/payment-mis6-security-monitoring-regression.php` | PASS — 77 checks |
| `php -d session.save_path=<resolved docs/qa/.local-uat/sessions> tests/payment-permission-management-regression.php` | PASS — 25 checks |
| `php tests/payment-accounting-reporting-regression.php` | NOT EXECUTED — required `_test` DSN missing |
| `php tests/payment-history-export-reliability-regression.php 50000` | BLOCKED — test DB DSN/listener unavailable |
| `php tests/payment-history-export-concurrency-regression.php` | BLOCKED — test DB DSN/listener unavailable |
| `php tests/cashier-history-export-reliability-regression.php` | BLOCKED — test DB DSN/listener unavailable |
| PowerShell loop: `php -l` all changed/untracked `.php` paths | PASS — 18 files |
| `node --check modules/payment/assets/js/payment-history-ledger.js` | PASS |
| `git diff --check` | PASS; LF-to-CRLF notices only |

Fresh assertion count: **494**. Historical 695-check export/report run remains historical; it was not repeated due the DB blocker. No application or test fixture files were changed during this update; only these QA reports were edited.

### Current HostForge read-only verification

- Deployment #156 is marked Production/Running, all 8 stages succeeded, current runtime Healthy with 0 restarts. It deploys `main` at `a5f581bdd79cae0ab65e34c67cc077db1890e822`.
- HostForge reports 19.7 MB container memory out of 92.0 GB, `<0.01` CPU of 12 cores, 36 ms response latency, and published port 8000. Disk, PHP runtime version, PHP execution/memory limits, proxy timeout/buffering, and temp storage are not available in the current view.
- Current public URL `https://payment-payment-bestlinksms2portal-rkv7h.hostforgeplatforms.com` rendered `Welcome | BCP` at `/welcome/index.php`. The deployment log also records DNS, HTTP, and HTTPS checks succeeding when it deployed. UI metadata lists SSL as Not available, while the browser page loaded on HTTPS; certificate details were not inspected.
- The HostForge panel's architecture note says no health endpoint was inferred, but Deployment #156's stage log says the health check passed. Clarify the configured health path before a future release. Provider timing labels also disagree (`Docker Build` 35s vs pipeline `Build` 36m6s); do not add them.

### Required screen-reader check

Actual speech output remains **NOT VERIFIED**. Manual tester procedure: with NVDA or Narrator and synthetic Accounting Admin on local UAT, use heading/table navigation; verify filter labels and sortable headers; open a row's View action and confirm dialog title/status/amount announcements; Tab/Shift+Tab through the mobile drawer; Escape and verify focus returns to that row's View button; confirm the background becomes available again; test empty/error status announcements and switch between two records. Record browser, screen reader, result, and any announcement issues.

### Final recommendation

**BLOCKED BY ENVIRONMENT, SECURITY, OR ACCESSIBILITY.** HostForge and public HTTPS availability are no longer open blockers. The main blocker is OS write access for the verified local XAMPP MariaDB configuration, which prevents test DB identity checks and all current HTTP export integration tests. The post-change browser test at ~625px is historical and cannot replace the required 1200/1199/768/390/320px run; reduced motion and screen-reader evidence also remain incomplete. No database mutation, commit, push, merge, deployment, or HostForge configuration change occurred.

## B. Accounting Export Implementation

| Area | Previous behavior | Implemented behavior | Verification |
|---|---|---|---|
| Row limit | First 10,000 records; disclosed partial output | Streams all matching records up to the XLSX sheet limit | Workbooks inspected at 10,001, 25,000, 50,000 |
| Memory | `fetchAll()` result array plus accumulated worksheet XML | One PDO row at a time; one worksheet XML row string at a time; worksheet/archive on temp storage | 50,000 rows; measured PHP peak 2 MiB |
| Filters | Search, status, channel, date range, processed-by, category | Same normalized service filters and official amount calculation | Reporting regression 144; cursor identity tests |
| Sort | Whitelisted order plus payment-ID tie breaker for page query | Whitelisted sort plus stable payment-ID tie breaker | Hash of exported order equals cursor order at all volumes |
| Snapshot | Count and export were separate transactions/queries | InnoDB engine check; read-only repeatable-read consistent snapshot | MariaDB 10.4.32 UAT schema check and concurrent-write test |
| Complete metadata | Count equality could still miss row substitutions | Workbook records snapshot count, included count, isolation, snapshot time; mismatch throws before response | Actual workbook parsing and snapshot race checks |
| XLSX | Worksheet XML and all rows built in PHP strings/arrays | Incremental worksheet temp file, then ZIP package; formula-looking values remain inline strings | ZIP/XML/cell inspection; no formula nodes |
| Error handling | Generic catch was inconsistent around DB and ZIP generation | DB/cursor/write failures roll back before headers, cleanup temp files, generic response; shutdown cleanup fallback | Writer generator failure and cleanup regression |
| Sheet ceiling | 10,000 application cap | Excel's max 1,048,576 worksheet rows including 7 header/metadata rows; oversize requests refused honestly | Boundary guard source; no one-million-row workbook generated |

The read-only transaction is committed immediately after row iteration and the worksheet temp file are flushed, before ZIP packaging. This keeps the MVCC snapshot shorter than holding it during ZIP compression. It still lasts throughout the database cursor scan and worksheet writing.

## C. Accounting Export Volume Tests

All runs used only tagged synthetic records in `payment_history_test`; each workbook ZIP was opened and its worksheet parsed with `XMLReader`. Counts, ordering, stable row identity hash, inline-string cell type, and absence of formulas were checked.

| Dataset size | Expected | Actual exported | Completeness | Build time | PHP peak | Result |
|---:|---:|---:|---|---:|---:|---|
| 0 | 0 | 0 | Complete | 624.13 ms | 2 MiB | PASS |
| 1 | 1 | 1 | Complete | 7.33 ms | 2 MiB | PASS |
| 100 | 100 | 100 | Complete | 12.12 ms | 2 MiB | PASS |
| 9,999 | 9,999 | 9,999 | Complete | 713.51 ms | 2 MiB | PASS |
| 10,000 | 10,000 | 10,000 | Complete | 998.02 ms | 2 MiB | PASS |
| 10,001 | 10,001 | 10,001 | Complete | 747.22 ms | 2 MiB | PASS |
| 25,000 | 25,000 | 25,000 | Complete | 1,815.21 ms | 2 MiB | PASS |
| 50,000 | 50,000 | 50,000 | Complete | 4,021.50 ms | 2 MiB | PASS |

50,000-row compressed workbook size: 2,976,814 bytes. Build timing excludes fixture insertion and post-build ZIP inspection. PHP heap metrics do not include native libzip/RSS or operating-system file cache. Local PHP CLI had a 512 MiB memory limit and no execution-time limit; HostForge PHP/FPM timeout and temp-volume capacity were not available to inspect. Do not extrapolate local timings to production.

## D. Export Concurrency Results

`php tests/payment-history-export-concurrency-regression.php` passed four checks on isolated InnoDB tables:

1. A new matching payment committed during an export was absent from the current snapshot.
2. A pending walk-in changed to Verified with a new verification timestamp during export remained Pending in the current workbook scope.
3. A payment allocation inserted during that export remained absent from the current snapshot; the output applied amount remained NULL.
4. Two overlapping read-only export cursors returned equal counts and identical ordered payment IDs.

The test confirms expected repeatable-read behavior for concurrent insert, verification/status, and allocation changes. It does not simulate OS process kill, FPM timeout, physical disk exhaustion, or provider concurrency limits. All synthetic records/allocations were deleted after the test.

## E. Cashier Export Results

| Property | Verified behavior |
|---|---|
| Permission | `payment.walkin_history` remains required server-side |
| Scope | Walk-in payments require the current cashier's verifier ID; school sales require the current cashier ID and Completed status |
| Filters | Cashier date range/month/year, search, Verified/Completed status, Cash channel semantics preserved |
| Ordering | Timestamp descending, transaction type, then record ID descending |
| Completeness | Full result within Excel sheet ceiling, metadata and count check under same read-only snapshot |
| Full-volume test | 10,000 synthetic own verified walk-ins + 1 own completed sale; 10,001 actual rows. Other cashier's walk-in and sale excluded |
| Workbook | 10,008 worksheet rows (7 metadata/header + 10,001 data), valid ZIP/XML, identity/order hash match, formula-like item description stored as text |
| Resources | 882.92 ms build time, 2 MiB PHP peak, 550,446-byte workbook locally |

All Cashier fixture rows/items were removed. This full-volume check exercised the shared service/writer path, but not an authenticated HTTP download through the role session after the code change.

## F. Accessibility Results

Assessment target: WCAG 2.2 AA as a review guide; no certification claim.

| Requirement | Result | Evidence | Remaining issue |
|---|---|---|---|
| Form labels | Source PASS | Each search/date/channel/status input has a matching label | Rendered screen-reader check pending |
| Table semantics | Source PASS | Caption, sortable header `aria-sort`, page navigation label | Rendered screen-reader check pending |
| Status meaning | Source PASS | Icon plus visible status text; not color alone | Verify in actual screen reader |
| Desktop drawer | Source behavior retained | Complementary role at >=1200px; details update via polite live region | Needs current authenticated browser retest |
| Mobile overlay | Source PASS | Dialog role/title, modal flag, inert sibling regions, focus containment, Escape close, focus restore | Needs current authenticated browser/keyboard retest |
| Reduced motion | CSS PASS, browser NOT RUN | `prefers-reduced-motion: reduce` sets animation/transition duration to 0.01ms | Verify default/reduced interaction in browser |
| Light/dark contrast | Selected token pairs PASS | Ratios below; exact token pairs described in UAT report | Not a full computed-style scan or certification |
| Focus ring | Source fix | Opaque `--sms-primary`, replacing lower-contrast alpha blend | Browser visual contrast/check pending |
| Responsive widths | Previous UAT PASS | 1440, 1280, 1200, 1199, 1024, 768, 390, 320px | Previous run predates current `inert` patch |
| Zoom/overflow | NOT VERIFIED this task | No current 200% zoom browser run | Verify after authenticated UAT |
| Screen reader | NOT VERIFIED | Narrator/NVDA speech output was not directly observed | Must test with actual screen reader or record unavailability |

Selected source-token ratios: light body 10.35:1, strong 17.85:1, muted 4.55:1, focus 8.72:1; dark body 11.39:1, strong 15.44:1, muted 6.60:1, focus 6.65:1; status success/warning/danger/info 6.81/6.84/7.60/7.09:1. These check text or indicator color against listed opaque background colors, not all live states, mixed surfaces, or rendered pixels.

## G. Financial Integrity

- `PaymentReportingScope::officialCondition()` was not changed.
- Pending/unverified payments keep `applied_amount = NULL` in history and do not count as posted collections.
- Allocation aggregation remains scoped by selected category and uses the same service path for paginated results and export cursor.
- Processing fee, verified online checkout total, cash received, and header amount retain separate columns/semantics; amounts remain decimal strings with two places.
- Cashier export retains explicit academic payment header-vs-allocation comparison and `MISMATCH` disclosure; school sales are separate completed-sale records.
- Snapshot race tests showed late verification/allocation changes do not leak into the current export snapshot.
- Financial assertions ran only on isolated synthetic `payment_history_test`, not production records.

## H. Security and RBAC

- Accounting History page requires `ledger.view`; Accounting export requires `ledger.export`.
- Cashier Transactions/export requires `payment.walkin_history`; server filters scope to the authenticated cashier.
- Historical authenticated UAT: Accounting Admin allowed; Cashier denied Accounting History; Student denied Accounting History and Accounting export.
- New anonymous local UAT GETs returned HTTP 302 and zero body bytes for the History page, Accounting export, and Cashier export. No unauthorized workbook was returned.
- Role matrix (231), RBAC enforcement (24), permission management (25), bootstrap (29), personnel (78), MIS monitoring (77) passed.
- SQL values remain prepared parameters; sort keys remain allowlisted. Workbook text cells use XML escaping/substitute and inline-string typing. No production/test auth bypass was added to endpoint paths.
- Post-fix authenticated HTTP route/browser role checks remain to rerun after user permits the local CAPTCHA interaction.

## I. Modified Files

### Export implementation and accessibility

- `modules/payment/api/export-history.php`
- `modules/payment/api/export-cashier-history.php`
- `modules/payment/includes/PaymentExportSnapshot.php` (new)
- `modules/payment/includes/CashierHistoryExportService.php` (new)
- `modules/payment/includes/PaymentHistoryService.php`
- `modules/payment/includes/SimpleXlsxWriter.php`
- `modules/payment/pages/accounting/payment-history-ledger-system.php`
- `modules/payment/assets/css/accounting/payment-history.css`
- `modules/payment/assets/js/payment-history-ledger.js`

### Existing carried-forward changes, tests and evidence

- `.gitignore`
- `assets/js/password-strength.js` (existing uncommitted change, not part of the export fix)
- `modules/payment/database/db_connect.php` (existing safe-failure behavior, not newly changed in this hardening pass)
- `tests/payment-accounting-reporting-regression.php`
- `tests/payment-history-export-limit-regression.php` (kept as compatibility alias to the new >10,000-row full export test)
- `tests/payment-history-export-reliability-regression.php` (new)
- `tests/payment-history-export-concurrency-regression.php` (new)
- `tests/cashier-history-export-reliability-regression.php` (new)
- `tests/payment-history-accessibility-regression.php` (new)
- `tests/payment-xlsx-failure-regression.php`
- `docs/qa/payment_history_uat_execution_report.md`
- `docs/qa/payment_history_release_hardening_report.md` (this report)

Test-only schema/seed/launcher files under `docs/qa/` are not production migrations and must be excluded from deployment. Ignored `docs/qa/.local-uat/` credentials, sessions, logs, and downloaded artifacts must remain local. No `.local-uat` file is part of the proposed release.

## J. Regression Results

Newly run in this task:

| Command | Result |
|---|---|
| `php tests/payment-history-export-reliability-regression.php <n>` for each `n`: 0, 1, 100, 9999, 10000, 10001, 25000, 50000 | PASS — each output workbook inspected |
| `php tests/payment-history-export-concurrency-regression.php` | PASS — 4 checks |
| `php tests/cashier-history-export-reliability-regression.php` | PASS — 5 checks |
| `php tests/payment-xlsx-failure-regression.php success` | PASS — 6 checks |
| `php tests/payment-xlsx-failure-regression.php generatorfailure` | PASS — 2 checks |
| `php tests/payment-accounting-reporting-regression.php` | PASS — 144 checks |
| `php tests/payment-accounting-role-matrix-regression.php` | PASS — 231 checks |
| `php tests/payment-rbac-enforcement-remediation-regression.php` | PASS — 24 checks |
| `php tests/payment-user-bootstrap-security-regression.php` | PASS — 29 checks |
| `php tests/payment-personnel-security-regression.php` | PASS — 78 checks |
| `php tests/payment-mis6-security-monitoring-regression.php` | PASS — 77 checks |
| `php tests/payment-permission-management-regression.php` | PASS — 25 checks |
| `php tests/payment-history-accessibility-regression.php` | PASS — 22 checks |
| PHP syntax | PASS — 18 changed/new implementation, test, and QA PHP files |
| `node --check modules/payment/assets/js/payment-history-ledger.js` | PASS |
| `git diff --check` | PASS; line-ending notices only |

Total: 695 newly executed assertions/checks across PHP test suites and the export-volume cases. The PHP lint, Node syntax, anonymous HTTP checks, and `git diff --check` are reported separately and not added to the assertion total.

## K. Performance and Resource Findings

- Local writer path stayed at 2 MiB measured PHP heap through 50,000 rows, with a 2.98 MB final workbook; worksheet XML was file-backed.
- Local 50k build took 4.02s after fixture insertion. Local 10,001 Cashier build took 0.88s.
- `sys_get_temp_dir()` must have writable capacity for the uncompressed sheet XML plus the completed XLSX archive during ZIP packaging; this overlap is temporary and deleted in finally/shutdown paths. Actual free disk capacity was not measured.
- Production PHP/FPM timeout, Apache/proxy timeout, and temp-volume capacity are unavailable from the repo/provider view. No explicit runtime cap or deployment-specific disk budget was inferred.
- Excel sheet ceiling is 1,048,576 rows total. Larger scopes require split filters; no report is marked complete beyond that ceiling.

## L. Remaining Release Risks

1. **Release approval required:** Authenticated browser UAT of the exact changed page/API, download behavior, mobile inert focus flow, and role denials.
2. **Release approval required:** Direct screen-reader test with a supported AT, or explicit decision to ship with that test recorded as unavailable.
3. **Environment blocker:** HostForge production execution/temp-disk limits were not inspected. Local performance is evidence only for local PHP/MariaDB.
4. **Non-blocking operational improvement:** HostForge readiness warns no health endpoint was inferred, although this deployment’s health-check stage passed; choose a stable explicit health route separately.
5. **Separate pre-existing issue:** Student landing page requires absent `modules/crad/config/config.php`; not modified here.
6. **Accepted limitations:** None yet. No release risks are classified accepted without user approval.

## M. Production Readiness

| Area | Assessment |
|---|---|
| Local/UAT export readiness | PASS through 50,000 Accounting and 10,001 Cashier synthetic rows |
| Export completeness | PASS within XLSX sheet limit; oversize scope fails closed and asks for narrower filters |
| Snapshot consistency | PASS on MariaDB 10.4.32 InnoDB repeatable-read snapshot; concurrent mutation tests passed |
| Financial integrity | PASS on synthetic fixtures; no production DB validation performed |
| Security | Source/RBAC regressions PASS; anonymous route redirect PASS; authenticated HTTP rechecks pending |
| Accessibility | Source/contrast checks PASS; rendered updated drawer and actual screen reader incomplete |
| Change hygiene | Unstaged, uncommitted working-tree changes; QA-only artifacts identified; no `.local-uat` data in manifest |
| HostForge | Current deployment #156 running/healthy; public HTTP redirected to HTTPS and HTTPS login page rendered; no deployment changes made |
| Rollback | Revert this Payment History change set as a unit; no production schema migration or financial-data change to roll back |

## N. Final Recommendation

**BLOCKED BY SECURITY, ACCESSIBILITY, OR ENVIRONMENT.**

The export and concurrency defects are remediated and validated on isolated synthetic data. The remaining block is validation, not a known financial calculation defect: authenticated post-fix browser checks and actual screen-reader output are still pending, and HostForge execution/temp-storage limits cannot be established from local settings. Resolve those items, inspect the final diff, and make release approval a separate final decision. Do not commit, push, merge, or deploy automatically.

## Final local UAT addendum (Oct 22, 2026)

The user authorized local UAT. Accounting Admin authenticated against the isolated synthetic environment. Dashboard/history totals and payment detail rendered; QR Ph and Pending detail cases were inspected. `QRPH-001` filtered to one result and ₱700; Clear restored five. The pending detail disclosed a stored but nonofficial allocation without counting it as posted. Light/dark mode switching passed. On the available ~625px viewport, the updated detail drawer opened, background controls were absent from the accessibility tree, Tab remained within the drawer, Escape closed it, the ledger returned, and focus returned to the selected View button. The Accounting export request returned HTTP 200; the in-app browser did not expose a saved workbook path, so actual workbook structure/content relies on the separately inspected ZIP/XMLReader regression outputs. Exact viewport resizing above 625px and screen-reader output were not observed in this final session.

The inert-state implementation was made idempotent after a duplicate inert call during an intermediate UAT attempt left background content inaccessible after close. The fix was cache-busted as script version `v8`, then reopen/inert/Tab/Escape/focus-return was verified successfully. All eight export cardinalities, concurrency, Cashier volume, writer failure, reporting/RBAC/security and accessibility regressions were rerun and passed (695 counted checks; the compatibility alias is excluded from the total). PHP lint passed for 18 changed/new PHP files; Node syntax and `git diff --check` passed. Some PHP security regressions emitted `C:\xampp\tmp` session-permission warnings but assertions passed. The synthetic Admin session was logged out. The PHP process started for this UAT was stopped. A separate older PHP process still owns port 8097 and was not stopped.

The production-readiness recommendation remains **BLOCKED BY SECURITY, ACCESSIBILITY, OR ENVIRONMENT** because a supported assistive-technology run is still unobserved and HostForge execution timeout/temp-volume capacity remain unknown. Browser verification in this final session was limited to the available mobile-width viewport; do not treat this as production sign-off. No commit, push, merge, or deployment was performed.

## Fresh validation addendum (Oct 23, 2026)

The isolated UAT environment is available again. Read-only identity checks verified both `payment_history_test` and `sms2_core_test` on MariaDB 10.4.32, port 3307, under the expected XAMPP data directory. A loopback-only PHP server used process-level overrides for those test schemas and the dedicated `docs/qa/.local-uat/sessions` path; the application `.env` production-like fallback was not used.

All **695 unique regression checks** passed, including database-backed Accounting reporting, eight export cardinalities through 50,000 records, snapshot concurrency, Cashier scope, security/RBAC and XLSX writer success/failure. The compatibility 10,001-row alias is not double-counted. PHP lint passed for all 18 changed/new PHP files; Node syntax and `git diff --check` passed. Post-test counts confirmed zero remaining temporary volume-test rows. The authenticated synthetic Accounting Admin browser run verified the dashboard, five-row Payment History list, search/Clear behavior, detail review disclosure, Escape-close/focus return, and an actual downloaded XLSX whose ZIP/XML structure and 12 worksheet rows validated. No financial business rules were edited during UAT.

HostForge Deployment #156 remains Production/Running/Healthy with 8/8 stages, `main` at `a5f581bdd79cae0ab65e34c67cc077db1890e822`, and successful deployment-log health/DNS/HTTP/HTTPS checks. No settings or deployment changed. Deployment telemetry still reports 51m45s total, Docker Build 35s, pipeline Build 36m6s, 15m33s startup, and a 504 MB image; the Build measurements disagree. Readiness still says no explicit health endpoint was inferred despite the successful health stage. PHP runtime/proxy limits and temporary-storage capacity remain unavailable. Actual screen-reader output, exact responsive widths, and reduced-motion rendering also remain unverified.

**Updated assessment: staging/UAT evidence materially improved; production release is still blocked by accessibility and unavailable HostForge runtime/storage limits.** No commit, push, merge, or deployment was performed.

### Cashier role UAT (Oct 23, 2026)

Completed synthetic Cashier login, dashboard, own transaction history, search, receipt view, and Excel export against the isolated local UAT databases. History exposed only its one seeded Cashier transaction (₱600), and search preserved that scope. Receipt totals reconciled (₱600 paid, ₱700 tendered, ₱100 change). Export was a valid XLSX with 8 worksheet rows. Logout returned to login. Port 8097 had no listener after UAT, although Windows denied process inspection. No transaction or other financial data was changed. The release readiness block and no-push/no-deploy decision remain unchanged.

## Final release-blocker closure (Oct 23, 2026, 6:07 PM PHT)

This addendum is the latest decision and supersedes older environment states. Fresh checks in this closure: 22 accessibility source/contrast assertions PASS; 6 XLSX success checks + 2 generator-failure checks PASS; 15 relevant PHP syntax checks PASS; JavaScript syntax PASS; `git diff --check` PASS. These do not substitute for rendered assistive technology or authenticated HTTP export testing.

Screen reader: **NOT VERIFIED**; NVDA/JAWS was unavailable. Reduced-motion rendering and exact current responsive widths were not freshly rendered. HostForge Deployment #156 remains Running/Healthy, 8/8 stages, `main` at `a5f581bdd79cae0ab65e34c67cc077db1890e822`; current public HTTPS URL loaded successfully. Alerts show the current host's unreachable alert as Resolved (Sep 12, 2026), no Triggered item in the displayed list; another acknowledged alert concerns a different hostname. Workspace quota reports storage within limits, but runtime disk, PHP memory/time limits, proxy timeout/buffering, temp-volume capacity/write permissions, and download timeout are unavailable.

An authenticated small Accounting XLSX was downloaded in the earlier Oct 23 UAT and validated at 12 worksheet rows including five fixture transactions. **No authenticated 50,000-row HTTP workbook was downloaded or inspected in this closure.** The current test DB and PHP UAT ports are closed. Historical DB-backed service-level volume/concurrency checks remain historical PASS only. The code uses one InnoDB repeatable-read read-only snapshot for count and cursor, deterministic sorting, row-count verification, and temp-file cleanup. No financial calculation changed.

Cashier evidence is preserved; Cashier UAT was not repeated. Current worktree remains unstaged/uncommitted and includes unrelated `assets/js/password-strength.js` plus local QA artifacts. The Payment History candidate manifest and exclusions are documented in the UAT report. No commit, push, merge, or deployment occurred.

**Decision: BLOCKED BY HOSTING, ACCESSIBILITY, SECURITY, OR ENVIRONMENT.** Required before approval: actual screen-reader UAT; rendered reduced-motion/responsive QA; authenticated 50,000-row HTTP export inspection (or explicit approval of a documented lower export ceiling); and HostForge confirmation of PHP and temporary-storage/download limits. No deployment authorization is granted by this report.

### Operator handoff for the remaining external gates

- **UAT runtime:** An authorized operator starts the existing XAMPP MySQL instance from an elevated Control Panel with the current `C:\xampp\mysql\bin\my.ini` (no ACL, data-dir, reinstall, or repair changes). Confirm only `sms2_core_test` and `payment_history_test` at `127.0.0.1:3307`; then run from the repo PowerShell: `powershell -ExecutionPolicy Bypass -File .\docs\qa\start-local-uat.ps1`. It fails closed unless both DB identities match. Use local loopback 8097 and synthetic account only.
- **NVDA/keyboard QA:** A human QA operator signs into local UAT as synthetic Accounting Admin with NVDA or Narrator enabled, records browser/screen-reader versions and announcements for title/landmarks/headings, filters/table/status, row View, drawer content, Escape, focus restoration, and mobile modal/background behavior. Save short recording or detailed notes. This closes Gate A.
- **Responsive/reduced motion:** In browser responsive mode test 1200/1199/768/390/320px, two transaction switches, light/dark, focus/background/overflow; emulate `prefers-reduced-motion: reduce` and capture comparisons. This closes Gate B.
- **50k HTTP workbook:** In isolated DB only, verify DB identity, insert exactly tagged synthetic records, log in through normal authentication, download via protected Accounting endpoint, and independently reconcile data rows/IDs/duplicates/order/amounts/filter/completeness/temp cleanup and resource use. Roll back/delete only new tagged fixtures. If unavailable, Accounting/business owner must explicitly decide a documented lower export ceiling; no truncation or implicit acceptance.
- **HostForge request:** For app `payment`, deployment #156, request PHP web runtime/version, memory and execution/request limits, FPM and proxy timeouts/buffering, temp directory and writable capacity/available disk/permissions, worker/concurrency quota, response limits, and whether staging is available. Clarify CLI vs web values and whether workspace quota includes container temp. Request configuration confirmation only, with no production data or setting changes.

No production mutation, deployment, or release authorization is included in these handoffs.

### Security and storage observation from runtime details

A read-only runtime-detail inspection found the active container Running/Healthy on port 8000, no restarts, and **no attached volumes**; HostForge says containers are replaced rather than written to and persistent data resides in managed services. Per-container temporary capacity/write access and PHP/proxy limits remain unspecified. Workspace view showed one healthy running and one stopped instance; no lifecycle action was taken.

The runtime detail environment listing rendered some production database and live payment-gateway secret values unmasked. Values are deliberately omitted here. The page was closed without changing settings. Treat the displayed credentials as exposed to this inspection session: an authorized owner should rotate affected DB credentials and live gateway/webhook secrets via their normal providers, inspect access logs, and verify connectivity/webhook configuration afterward. No rotation was performed. This is a new release security blocker pending owner confirmation and investigation.

## Continuation — mobile source remediation and remaining gates (Oct 23, 2026)

- Changed Accounting Payment History mobile CSS only, plus stylesheet cache version `v7`. Fixes address the observed mobile shell offset, narrow navbar grid collision, breadcrumb wrapping, page title/export action wrapping, stacked filters, isolated horizontal table scroll, and full-viewport detail drawer. The header adjustments are CSS-scoped to the Payment History route; shared header/sidebar/footer PHP remains unchanged.
- Actual rendered browser recheck is **NOT VERIFIED**: Windows Computer Use could not safely resolve Chrome's current URL and stopped UI automation. No screenshots were captured after the patch. Source inspection and regression checks do not establish that the 320/390px collision is fixed in the browser. All exact responsive widths and light/dark rendering still require a fresh normal local authenticated UAT run.
- Screen-reader announcements and reduced-motion rendering remain **NOT VERIFIED**. Use NVDA or Narrator and browser `prefers-reduced-motion: reduce` emulation. The accessibility source regression is not assistive-technology certification.
- HostForge runtime/proxy/temp storage values remain **UNKNOWN**; no provider response was available. Production credential-exposure follow-up, authorized rotation confirmation, access-log review, and post-rotation connectivity/webhook verification remain **OPEN**. No secrets were retrieved or changed in this continuation.
- Earlier isolated 50,000-record authenticated HTTP export and reporting regression evidence is retained as historical evidence and was not rerun. No production financial data was used.
- Validation after this source patch: source accessibility regression, PHP lint for the touched page, JavaScript syntax, and `git diff --check` are reported in the task summary. No commit, push, merge, deployment, or production configuration/database change occurred.

**Decision: NO-GO / BLOCKED.** The source fix is ready for rendered UAT, but no release approval is recommended until mobile widths/themes, actual screen-reader behavior, reduced motion, credential-security closure, and HostForge runtime/storage constraints are verified.
### Continuation — isolated responsive CSS browser check (Oct 23, 2026, 11:37 PM PHT)

An isolated headless Chrome/Playwright harness loaded repository CSS over synthetic markup and checked 320/390/768/1199/1200/1440 px in light/dark tokens with both motion preferences (24 combinations). It found no document/body horizontal overflow; the <=991.98 px content offset is cleared and the mobile navbar computes to grid; at 320/390 px the search uses a second full-width row; the <=1199 px synthetic detail drawer stays in the viewport. Reduced-motion CSS is active when emulated. This validates CSS mechanics only, not the authenticated PHP page, real drawer semantics/focus behavior, screen-reader announcements, or financial data. No screenshots were saved.

The guarded local UAT launcher was attempted after XAMPP was reported running and failed its source-configuration/database identity guard with a PHP CLI parse/guard error before starting loopback PHP. It was not bypassed; no database connection or mutation occurred. A maintainer must repair launcher quoting/compatibility and rerun the identity checks for only `sms2_core_test` and `payment_history_test` before authenticated browser UAT. The historical authenticated 50,000-row export result was not repeated. Fresh PHP lint, JS syntax, 22 accessibility source/contrast assertions, CSS brace balance, and `git diff --check` passed.

No production data, credentials, settings, commit, push, merge, or deployment changed. Current recommendation remains **NO-GO / BLOCKED** pending authenticated rendered QA, actual screen-reader QA, security follow-up, and HostForge runtime/storage limits.


### Guarded local UAT and authenticated responsive verification (Oct 24, 2026, 12:15 AM PHT)

The PowerShell 5.1 failure was reproduced: nested quoting in the former inline `php -r` identity probe was altered by native argument parsing, producing a PHP parse error before startup. The launcher now invokes a dedicated PHP guard script, validates both actual selected test schemas and local host/port metadata, fails closed, selects an available loopback port, and creates a unique PHP session directory with a protected ACL for the current user and SYSTEM. It successfully started PID `19328` on `127.0.0.1:8099` after verifying `sms2_core_test` and `payment_history_test` on the local MariaDB host at port 3307. No production schema, global XAMPP setting, or unknown process was modified.

Fresh authenticated browser smoke verification used the actual Accounting Admin login/CAPTCHA flow and current PHP Payment History route; `payment-history.css?v=7` loaded, five synthetic rows rendered, and no page JavaScript errors or HTTP 500 responses were observed. The 24-case authenticated real-page matrix completed earlier in this same UAT run: 320/390/768/1199/1200/1440 px × light/dark × normal/reduced motion all passed layout and interaction checks. The actual reduced-motion page reported the media query active and panel/backdrop durations of `1e-05s`. Mobile modal drawer and desktop sticky detail panel behavior, keyboard containment, Escape, focus restoration, and background inertness passed. Filters and empty-state clearing worked. Pagination was not exercised because the isolated schema exposed only five synthetic rows.

Actual NVDA/Narrator speech remains **NOT VERIFIED**. A step-by-step manual screen-reader script and pass criteria were added to `payment_history_uat_execution_report.md`; do not treat the 22 source/contrast assertions as screen-reader verification. The sanitized real-app responsive and drawer screenshots are local-only under `docs/qa/.local-uat/screenshots/` and are ignored by Git.

Fresh checks passed: PHP lint for guard/helper/regression/page files, 16 UAT guard assertions, 22 accessibility source/contrast assertions, JavaScript syntax, 4 PHP/PowerShell invocation checks in PowerShell 5.1, the same 4 in PowerShell 7.6, and `git diff --check`. The former prints only line-ending normalization warnings.

No financial calculations or export code were changed in this continuation. The previously recorded 50,000 synthetic XLSX and reporting-regression results remain historical and were not rerun. Owner confirmation is still required for credential revocation/access-log review and post-rotation DB, gateway, and webhook verification. HostForge runtime, proxy, temporary storage, and concurrency limits remain unknown. No production settings/data, commit, push, merge, or deployment changed.

**Readiness:** local authenticated responsive/keyboard/reduced-motion UAT passed; production release remains pending actual screen-reader evidence, security-owner closure, and HostForge resource confirmation.

### Final working-tree manifest (reviewed Oct 24, 2026)

- **Branch / base state:** branch `codex/hostforge-image-optimization`; HEAD `a5f581bdd79cae0ab65e34c67cc077db1890e822`. Staged changes: none. The full application diff remains unstaged and must be reviewed as one release candidate before any future push.
- **Payment History and export implementation:** modified `modules/payment/api/export-history.php`, `modules/payment/api/export-cashier-history.php`, `modules/payment/api/paymongo/status.php`, `modules/payment/config/paymongo.php`, `modules/payment/database/db_connect.php`, `modules/payment/includes/PaymentHistoryService.php`, `modules/payment/includes/SimpleXlsxWriter.php`, `modules/payment/pages/accounting/payment-history-ledger-system.php`, `modules/payment/pages/mis_admin/online-payment-integration.php`, and `modules/payment/assets/{css/accounting/payment-history.css,js/payment-history-ledger.js}`; new `CashierHistoryExportService.php` and `PaymentExportSnapshot.php`. These are existing earlier task changes; this UAT continuation only made launcher/report updates and did not change financial behavior.
- **Related automated tests:** modified accounting-reporting and XLSX failure tests; new cashier/export reliability, Payment History accessibility/export concurrency/export limit/reliability, and UAT guard/invocation tests.
- **UAT/docs/provisioning material:** new untracked `docs/qa` launcher and PHP identity guard/helper, QA reports, seed helpers, proposed isolated test-schema SQL, compatibility/provisioning notes, and the cashier schema patch files. The proposed schema SQL is tracked as a worktree candidate only; this task did not run it or modify production data.
- **Other existing changes:** `.gitignore` and `assets/js/password-strength.js` are modified; `password-strength.js` is outside this UAT scope and needs separate ownership/review before release.
- **Local-only files:** `.local-uat` (synthetic account/session material, server logs, browser scripts, and screenshots) is ignored by Git. Temporary scripts created for this continuation were removed after the checks. Sanitized screenshot evidence remains local under `docs/qa/.local-uat/screenshots/`; it is not part of the push candidate.
- **Sensitive artifact scan:** no PayMongo live/test key, webhook signing secret, or Google API key token pattern was found in the modified/untracked release files. Local synthetic account data and session artifacts were not printed and remain ignored. No database dump or exported workbook was added to the release tree.
- `git diff --check` passed; Git emitted only existing LF-to-CRLF normalization warnings. No file was staged or committed; no push, merge, or deployment occurred.

#### UAT cleanup confirmation

After browser checks, PHP UAT PID `19328` (the process launched by this run) was stopped, loopback port `8099` was confirmed closed, and only its unique private session directory was removed. XAMPP MariaDB was left running. No other listener or process was stopped.
## Final production sign-off addendum — Oct 24, 2026, 4:56 PM PHT

This addendum records current sign-off status without re-dating historical validation. Earlier authenticated Accounting Admin UI/browser evidence, 24/24 responsive matrix, keyboard/drawer behavior, 22 source accessibility checks, financial/reporting regressions, Cashier UAT, and authenticated synthetic 50,000-row XLSX HTTP export remain historical PASS as recorded above. They were not rerun in this final sign-off turn.

### Current external gates

**Actual screen reader — NOT VERIFIED.** No real NVDA or Narrator announcements, recording, or human tester sign-off was captured. Source/AX assertions are not AT evidence. A human QA operator must use NVDA + Chrome (or Narrator), synthetic Accounting Admin, and guarded local UAT; validate the title/landmarks, headings, amounts, named filters, table headers/status, row View, drawer content, receipt/allocations, close control, Escape, focus return, mobile modal/background, desktop non-modal mode, and safely reproducible empty/error announcements at 390px and 1440px. Record tester, date, AT/browser versions, actual announcements and pass/fail evidence. The currently available MariaDB port 3307 was unreachable, so the latest guarded UAT startup correctly failed closed and did not start the app.

**Credential security — PENDING.** Earlier read-only HostForge inspection recorded unmasked production DB and PayMongo environment values; none are reproduced here. The historical visible HostForge activity page was only one page of a larger history, and the historical PayMongo review was limited to 50 visible events. It cannot establish complete exposure scope. The observed limited PayMongo history included API-key regeneration and a failed sign-in; the owner must confirm the failed attempt and attest to old-key revocation/current health. Webhook-secret disposition and signature/delivery status, DB credential rotation/revocation, post-rotation DB health, full relevant access review, and any additional response actions are unconfirmed. No raw secrets were accessed or modified this turn. No authorized support/account session was available, so no external message was sent.

**HostForge compatibility — PENDING.** The current browser showed only the public BCP Welcome page; no control plane, existing support request, ticket number, or provider response was available. Historical support submission has no recorded reference/reply. PHP web version/memory/time, FPM/worker and proxy timeouts, buffering, temp path/write access/capacity/lifecycle, worker concurrency, and maximum synchronous response limits remain UNKNOWN. The historical isolated 50,000-row authenticated HTTP XLSX result (50,000 records, 50,007 worksheet rows, 2,978,829 bytes) does not prove compatibility with the hosted runtime. The exporter uses PHP system temp files for an intermediate sheet and archive, then reads the completed XLSX to the response. Peak temp-disk use/RSS and HostForge limits were not measured. No production export or provider setting change was made. Current sheet capacity is 1,048,576 total rows including seven metadata/header rows; no lower 10,000-row ceiling was restored.

### Exact candidate manifest

Candidate branch: codex/hostforge-image-optimization. HEAD: a5f581bdd79cae0ab65e34c67cc077db1890e822. Fifteen tracked files are modified and additional candidate files are untracked. Nothing is staged. git diff --check passed with only line-ending warnings. The locally cached main reference reports ahead 133/behind 191 relative to cached origin/main; it was not fetched, so do not treat that as current remote evidence. Reconcile against the current target before any future push.

| File | Decision | Reason / dependency |
|---|---|---|
| modules/payment/pages/accounting/payment-history-ledger-system.php | Include | Accounting History page and drawer/export wiring. |
| modules/payment/assets/css/accounting/payment-history.css | Include | Page-specific responsive/theme styles. |
| modules/payment/assets/js/payment-history-ledger.js | Include | Filter, drawer, keyboard/focus interactions. |
| modules/payment/api/export-history.php | Include | Authenticated History export endpoint; requires snapshot/writer. |
| modules/payment/includes/PaymentHistoryService.php | Include | History and accounting query service. |
| modules/payment/includes/PaymentExportSnapshot.php | Include | Shared read-only consistent snapshot dependency of Accounting and Cashier exports. |
| modules/payment/includes/SimpleXlsxWriter.php | Include | Shared temp-file XLSX generation/download implementation used by both roles. |
| modules/payment/database/db_connect.php | Include | Shared Payment DB connection/safe-failure behavior used by this page and APIs. |
| modules/payment/api/export-cashier-history.php | Include with shared dependency | Updated endpoint uses the changed snapshot/writer; omitting could regress Cashier export. |
| modules/payment/includes/CashierHistoryExportService.php | Include with shared dependency | Required by the updated Cashier export endpoint. |
| tests/payment-accounting-reporting-regression.php | Include | Accounting financial/report regression. |
| tests/payment-xlsx-failure-regression.php | Include | XLSX failure and cleanup checks. |
| tests/cashier-history-export-reliability-regression.php | Include | Protect shared writer's Cashier path. |
| tests/payment-history-accessibility-regression.php | Include | Source-level regression only; not a human screen-reader substitute. |
| tests/payment-history-export-concurrency-regression.php | Include | Snapshot/concurrency regression. |
| tests/payment-history-export-limit-regression.php | Include | Excel worksheet boundary test; no business limit implied. |
| tests/payment-history-export-reliability-regression.php | Include | Synthetic workbook completeness/reliability. |
| tests/uat-database-guard-regression.php | Include | Local DB identity and secret-output guard regression. |
| tests/uat-launcher-invocation-regression.ps1 | Include | PowerShell CLI invocation coverage. |
| docs/qa/start-local-uat.ps1 | Include as dev-only | Guarded local launcher; end-to-end start after the latest handoff change awaits DB availability. |
| docs/qa/uat-database-guard.php | Include as dev-only | Confirms exact isolated test DB identities; no credential in JSON stdout. |
| docs/qa/uat-database-guard-lib.php | Include as dev-only | Allowlist and private credential handoff helpers. |
| docs/qa/sms2_core_schema_compatibility.md | Include as QA documentation | Documents test schema compatibility. |
| docs/qa/sms2_isolated_uat_provisioning.md | Include as QA documentation | Local isolated test setup guidance. |
| docs/qa/payment_history_uat_execution_report.md | Include as release evidence | Records historical vs current validation. |
| docs/qa/payment_history_release_hardening_report.md | Include as release evidence | Records release risks, test evidence and final gates. |
| .gitignore | Separate include | Adds exclusion for local UAT runtime artifacts; repository hygiene, not deployed application code. |
| assets/js/password-strength.js | Exclude | Unrelated password-strength UI change; retain and review separately. |
| modules/payment/config/paymongo.php | Exclude/hold separately | PayMongo environment credential parsing is outside this PHL release and still requires security-owner sign-off. |
| modules/payment/api/paymongo/status.php | Exclude/hold separately | Separate PayMongo status/health behavior change. |
| modules/payment/pages/mis_admin/online-payment-integration.php | Exclude/hold separately | Separate PayMongo admin UI change. |
| docs/qa/apply-payment-history-cashier-uat-schema-patch.php; docs/qa/payment_history_cashier_uat_schema_patch.sql | Exclude | Unapproved test-schema patch, not production migration. |
| docs/qa/seed-cashier-sale-fixture.php; docs/qa/seed-payment-history-fixtures.php | Exclude | Synthetic test fixture tools, not runtime dependencies. |
| docs/qa/sms2_core_test_schema.proposed.sql; docs/qa/sms2_core_uat_roles_seed.proposed.sql | Exclude | Unapproved proposed schema/role files. |
| docs/qa/.local-uat/** and ignored secrets/env files, database dumps/backups, service credentials, logs, student uploads, sessions and downloaded XLSX | Exclude/ignored | Local-only data/secrets; not to be committed or packaged. |

The QA launcher, test sources, and docs do not enter the current Docker image because .dockerignore excludes /docs and /tests; root .htaccess denies docs/tests URL paths. The proposed manifest is not staged. No uncertain file was deleted.

### Fresh checks and deployment safety

- PHP syntax checks passed for the guard, helper, and regression files.
- UAT guard regression passed 22 checks, including stdout secret suppression and private credential-file allowlisting/write behavior.
- PowerShell launcher invocation tests passed 4 checks on PowerShell 5.1.19041.7725 and 4 checks on PowerShell 7.6.5.
- git diff --check passed; Git reported expected LF-to-CRLF normalization warnings.
- Latest full guarded launcher run failed closed because MariaDB on 127.0.0.1:3307 was not listening; the app did not start, and the private temporary guard directory was cleaned. Do not bypass the identity guard.
- No authenticated UI, screen-reader, 50k HTTP export, provider setting, production data, or production credentials were tested or changed in this turn.
- No staging, commit, push, merge, deploy, or rollback was performed.

### Approval and rollback readiness

| Gate | Result | Blocking? |
|---|---|---|
| Authenticated responsive UAT | Historical 24/24 PASS; not re-run now | No known app regression |
| Keyboard/drawer and reduced-motion browser behavior | Historical authenticated PASS; not repeated | No known app regression |
| Accounting 50,000-row export | Historical local isolated HTTP PASS; hosting compatibility unknown | Yes for production |
| Actual NVDA/Narrator | NOT VERIFIED; handoff required | Yes |
| Production credential security | PENDING owner attestation/review | Yes |
| HostForge runtime/temp/download constraints | PENDING exact provider evidence | Yes |
| Git manifest | File-by-file proposal recorded; unstaged; target branch refs stale | Yes before push |

**Decision: 2. TECHNICALLY READY — EXTERNAL APPROVALS PENDING. Production remains NO-GO.** Historical application validation supports the current implementation, but it does not clear the mandatory human screen-reader, security-owner, or provider compatibility gates. Latest QA launcher integration is also pending because the isolated MariaDB listener is offline. Before any future push, reconcile against the current target branch and have the user review the exact manifest. Preserve application rollback through the verified prior deployment image only after confirming the actual active commit; no DB rollback is needed because this candidate contains no migration.
## Final gate closure update — Oct 24, 2026, 5:14 PM PHT

This is the current status update; older execution dates and results remain historical.

### Human QA and local environment

The current check found MariaDB port 3307 unreachable, no mysqld process, and no registered MySQL/MariaDB service. NVDA is unavailable; Narrator is installed but no actual spoken announcements were tested. No database service was started because the intended active instance could not be identified from current service/process state. No local DB files or data were changed. The latest UAT guard/startup remains fail-closed until an authorized operator starts the existing XAMPP instance and confirms only sms2_core_test/payment_history_test. Actual screen-reader QA remains **PENDING HUMAN VERIFICATION**; prior 24/24 browser UAT remains historical PASS.

### Security and HostForge

No production credentials were retrieved or changed. There was no authenticated HostForge/PayMongo console or support mailbox available; the browser showed the public BCP Welcome page. The earlier support submission had no verified ticket reference or reply. No follow-up or security attestation was obtained, and no external message was sent.

Credential exposure/access review, DB rotation/revocation, PayMongo old-key disposition and operational health, webhook secret/signature/delivery disposition, and post-rotation checks remain **PENDING**. HostForge web PHP limits, FPM/proxy timeouts, writable temp capacity/lifecycle, concurrency, and response constraints remain **UNKNOWN**. The historical local synthetic 50k export does not establish hosted compatibility. No production data, credential, setting, or export was touched.

### Fresh Git comparison and release review

The configured origin was verified as github.com/markjelsonberdin/payment_management_system.git and a non-destructive fetch of main succeeded. Current origin/main, local HEAD, and merge base all equal a5f581bdd79cae0ab65e34c67cc077db1890e822; HEAD versus origin/main is 0/0. There are no upstream commit differences or upstream changed paths. This supersedes older notes saying the refs were stale.

The working tree remains 15 modified tracked files plus 22 untracked files (37 exact files); staged diff is empty. The previous addendum's exact include/exclude table remains the proposed manifest. git diff --check passed with line-ending warnings only. Source scan found zero live key/webhook/private-key patterns and zero UAT schema-name references in production Payment paths. Both export routes retain authentication and permission checks. The current Docker ignore file excludes docs/tests and root rewrite rules deny those routes. Unapproved test schema/fixture artifacts and ignored local UAT files remain excluded. No staging/commit/push/merge/deploy occurred.

Fresh targeted checks passed: PHP lint for the three guard files; 22 UAT guard checks; four launcher invocation checks each on PowerShell 5.1 and 7.6; git diff --check. The database-backed launcher and new browser session were not run because MariaDB is unavailable. Historical reporting, Cashier, responsive, screen-reader-source, and 50k HTTP export results were not repeated.

### Handoffs and release plan

Three ready-to-send drafts for the human screen-reader tester, production security owner, and HostForge support are recorded in the current final gate-closure section of payment_history_uat_execution_report.md. No authorized recipient/channel was available, so the drafts were not sent. Human QA requires the existing isolated test schemas and normal synthetic-account login; security asks for dated non-secret disposition; HostForge asks for effective web runtime/temp/download limits and synthetic staging guidance.

Recommended commit grouping, after approval: (1) Payment History UI/backend/shared export plus required Cashier dependencies and focused regressions; (2) guarded local UAT tooling and tests; (3) QA reports and .gitignore hygiene. Keep PayMongo status/config/admin UI and password-strength changes separate. No database migration belongs in this candidate.

Before approval: complete human screen-reader evidence, obtain owner security clearance, obtain HostForge compatibility evidence or explicit approved limitation, rerun the guarded launcher after the owner restores the local DB, and review the exact staged manifest only after the user authorizes staging. Before any push, confirm the fetched target still matches or refresh again.

Rollback plan: after verifying the actually active deployment and last-known-good artifact, roll back the application image/code through HostForge's normal deployment history if health, authorization, UI, or export checks fail. This candidate adds no production migration, so do not perform a database rollback. Post-deployment smoke checks should cover public health/login, authorized Accounting history and details, filters, restricted export, Cashier scope, student/anonymous denial, PHP logs/resources/temp cleanup, and DB identity without bulk real-data exports.

**Current decision: TECHNICALLY READY — EXTERNAL APPROVALS PENDING; PRODUCTION NO-GO.** The remote comparison gate is now closed with current evidence, but screen-reader, security, and hosting gates remain open.
## External approval recheck — Oct 24, 2026, 6:17 PM PHT

No new external response or human test evidence was available. The current browser inventory contains only the public BCP Welcome page, not an authenticated provider/support view; no connected HostForge/PayMongo support or email channel was available. The three handoff drafts remain prepared but unsent.

MariaDB 127.0.0.1:3307 is still unreachable; there are no mysqld processes or registered MySQL/MariaDB services. NVDA is unavailable and Narrator has not been used for an actual test. No instance was started, no data file changed, and no guarded browser UAT ran.

Git remains on codex/hostforge-image-optimization at a5f581bdd79cae0ab65e34c67cc077db1890e822; cached origin/main matches. The prior successful fetch and 0/0 commit comparison remain the latest fetched evidence; no new fetch was needed. Working tree remains 15 modified tracked plus 22 untracked files, with an empty staged diff. git diff --check passes with line-ending warnings. No application or test files changed in this recheck.

**Current gates:** local screen-reader QA PENDING HUMAN VERIFICATION; credential security PENDING owner clearance; HostForge compatibility PENDING provider evidence. The exact manifest and three ready-to-send messages remain in the latest UAT report addenda. The production decision remains **NO-GO** until required evidence is received and verified. No staging, commit, push, merge, deployment, production access, secret change, or database mutation occurred.
