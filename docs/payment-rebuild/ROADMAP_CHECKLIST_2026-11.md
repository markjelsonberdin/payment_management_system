> **2026-12-20 Superseded Notice:** This November 2026 checklist is preserved for historical tracking only. The active, unified **Pre-January Rebuild & Microservices Transition Roadmap** (incorporating `S0-1`..`S0-8`, `V-00`..`V-14`, extraction packages 1–3, and all 4 finalized December 2026 business specifications) is maintained at [`docs/roadmap/SMS2_PRE_JANUARY_ROADMAP.md`](../roadmap/SMS2_PRE_JANUARY_ROADMAP.md).

# Payment System Checklist: Target 2026-11-30

**Goal:** by 2026-11-30, everything the Payment system owns is built, tested, and approved. The only work left is **integration** (Registrar, Core, and the other department's Student Portal as an external `/api/v1` consumer).

**Scope (APPROVED by the owner, 2026-11-16):** this repository holds the landing page, staff login, and the Payment Management System. `modules/student-portal` is FROZEN: no new features; it is removed after the other department's portal uses our API.

**Owner:** Jay (decisions, approvals, HostForge). **Dev:** Claude (code, tests, docs).
**Rule from the master plan:** dependencies decide readiness, not the calendar. If an item below is not done, the date moves; we do not skip the gate.

Legend: `[x]` done · `[ ]` to do · **(you)** needs your decision or access · **(dev)** code or test work

---

## Already done (for reference)

- [x] Academic Year and Term module, API, tab (FS-T3 to FS-T5b), lock order and concurrency tests
- [x] Migration A and B on dev (FS-T3, FS-T6)
- [x] Fee Catalogue, Fee Schedule versions, Copy Schedule (FS-T7 to FS-T9)
- [x] Legacy Fee Setup view-only (FS-T10)
- [x] Fee Setup backend regression runnable (FS-T10c)
- [x] Receipts stored in the Payment DB; Payment independent of Super Admin; password rules (on `main` line)

---

## P0: Must be done by 2026-11-30

### Week 1 (Nov 16 to 22): decisions first, because they unblock code

**A. Owner decisions (you)**
- [ ] **(you)** G0-01: sign the RBAC policy (`RBAC_APPROVAL_CHECKLIST.md`)
- [ ] **(you)** G0-02: record the Super Admin decision (already "Super Admin is out"; write it down as approved)
- [ ] **(you)** G0-03: object and shift scopes (for example, cashier sees own shift only)
- [ ] **(you)** G0-04: maker-checker rules (who prepares, who approves billing runs and corrections)
- [ ] **(you)** G0-12: approve the API contract list (`API_INTEGRATION_CONTRACT_MATRIX.csv`), so integration is only wiring later
- [ ] **(you)** Open Fee Setup items: FS-03 (re-charge after reversal, mid-year transferees), FS-05 (real group priority for allocation), EJA cap for Summer
- [ ] **(you)** Sign-off for the `academic_term.manage` grant row (Core side)
- [ ] **(you)** Date to turn on `PAYMENT_FEE_SETUP_TABS_ENABLED` (Fee Setup is view-only until then)
- [ ] **(you)** Q-1: baseline branch, `main` (`80dcc2b1`) or the rebuild line. Nothing is merged until this is answered.
- [ ] **(you)** HostForge questions still open (`05-architecture/DEPLOYMENT_CONSTRAINTS.md`): Q-6 (scheduler or worker), Q-7 (`/data` volume), Q-11 (PHP 8.2 on the dashboard vs 8.4 in the `Dockerfile`), Q-12 (which database instance holds what), and confirming that a second app can be added (Q-2)
- [ ] **(you)** Q-13: what happens to code outside the approved scope (the research features, `modules/user-management`)
- [ ] **(Accounting)** Possible double charge (2026-11-17, local dev data): student 850 was billed fee 42, Student Handbook, twice in 2026-2027 1st semester (items 11 and 31), and both copies are paid (₱250.00 each). Accounting decides whether it is real. Any fix goes through the adjustment workflow (ISS-15); no data is changed (`03-tests/FS-T12_REVIEW_CHECKS_REPORT.md`, item 3).
- [ ] **(you)** FS-T12 review (2026-11-17): rule 4 (keep Enrollment or Assessment, recommended), the adjustment direction (a separate append-only table, so migration C is unchanged), and the triggers (§2 item 5; TRIGGER privilege confirmed on production 2026-11-17). Items 2, 3, and 4 are approved.
- [ ] **(you + Accounting)** OR format (2026-11-17): `OR-<year>-NNNNNN` is ACTUAL, not APPROVED. Accounting confirms three points: the yearly reset, official vs acknowledgment receipt, and any BIR-registered series (`03-tests/D-1b_CASHIER_OR_RACE_REPORT.md`, answer a). No change until then.

**B. Finish Fee Setup (dev)**
- [x] **(dev)** FS-T11: published schedule read contract (`PublishedFeeScheduleReader`), amounts as strings. **Done 2026-11-16** (branch `fee-setup/fs-t11-published-reader`; 45 checks + race 4,214/4,214 consistent; suite 8/8)
- [ ] **(dev)** Fix float use in legacy `FeeSetupService` (lines 146, 198, 564, 729 to 740, 894) or stop using its read path
- [ ] **(dev)** Concurrency harness flake (FS-T10b)
- [ ] **(dev)** MariaDB 11.8 test of migrations A, B, and the grant (needs a local 11.8 instance)
- [ ] **(you)** Review and merge `fee-setup/fs-t5b-t10-batch` into the rebuild branch (not `main`)

### Week 2 (Nov 23 to 30): billing and money paths, test DB only

**C. Billing (dev; production stays blocked until G0)**
- [x] **(dev)** FS-T12: migration C (billing snapshot, One-Time ledger, `billing_items` FK to RESTRICT, one assessment billing per student-term, NULL-reason REVERSAL refused). **Done 2026-11-17, local dev only** (branch `fee-setup/fs-t12-migration-c`; validation 65/65, races 20/20, suite 11/11 on 11.8.8 and 10.4.32). Not approved yet: items 2, 3, and 4 of §2 are approved, and items 1 and 5 are open (`03-tests/FS-T12_REVIEW_CHECKS_REPORT.md`).
- [ ] **(dev)** FS-T13: assessment reads the new schedule; fix L4 (new fees visible to cashier, allocation, online validation); tuition skipped. Student program and year come through an interface with a test double, because the real data is integration (DEF-11). Owner rule (2026-11-17): one billing per student-term; mid-term fees are added to the existing billing (Enrollment or Assessment), keeping each fee's own Standard or One-Time behaviour. The managed writer must append instead of refusing with `REVIEW_REQUIRED_LEGACY_TERM_BILLING` (see `03-tests/FS-T12_REVIEW_CHECKS_REPORT.md`, Owner decisions). Owner requirements for appending mid-term items (2026-11-17):
  1. The billing total is either derived from its items or updated in the same transaction that adds them. It must never be out of step with the items.
  2. Mid-term items can be added only while the term is Open (J5.1).
  3. New items join the FS-05 allocation order for future payments only. Existing allocations are not touched.
  4. Added fees are visible on the student's SOA.
- [ ] **(dev)** FS-T14: allocation order by snapshot (needs FS-05 from section A)
- [ ] **(dev)** FS-T15: online tuition (remove the four `category_id = 1` blocks) with full payment regression

**D. Existing money workflows: prove they still work (dev, test DB)**
- [ ] **(dev)** Run `FINANCIAL_REGRESSION_CHECKLIST.md`: cashier collection, receipts, allocations, school sales, reports
- [ ] **(dev)** PayMongo QR Ph: signed webhook, replay and duplicate events never post twice
- [ ] **(dev)** Payment concerns and reconciliation flows
- [ ] **(dev)** S0-2: Ledger posting contract (in-process). Gateway, Cashier, Evidence, and the frozen Student Portal module stop writing `payments` directly (S0-8). Full payment regression. If time is short, this moves to December, before any extraction.
- [ ] **(dev)** Run `SECURITY_REGRESSION_CHECKLIST.md`: direct API calls by wrong roles get 403, CSRF on every write

**E. Integration readiness (so December is wiring only)**
- [ ] **(dev)** Write `/api/v1` contracts **per owning service**, with a gateway route table: Registrar enrollment and units (in); student balance, SOA, payment history, and cancel and resume payment (out, for the other department's Student Portal as an external consumer); Core identity
- [ ] **(dev)** Interfaces and test doubles in Payment for each external source; the production provider stays off until real data exists
- [ ] **(dev)** Service-to-service auth (scoped tokens), rate limits, one error format, correlation IDs
- [ ] **(dev)** Contract tests against mock consumers

**F. Security and operations**
- [x] **(you)** Set `SMS2_APP_KEY` so MFA can be turned on. **Done 2026-11-16** as a production secret (deployment #173, same image `80dcc2b`; health, HTTP, HTTPS, and login OK). Never rotate it without a re-encryption plan.
- [x] **(you)** Remove stale `DB_*` and `DATABASE_URL` variables. **Done 2026-11-16** (deployment #173; they are in the HostForge trash and can be restored).
- [ ] **(you)** Remove `DB_CONNECTION` and `DB_DRIVER`: the repo check found no code that reads them (DEPLOYMENT_CONSTRAINTS.md P-3).
- [ ] **(you)** Delete `sms2_db` and `crad_db` about a week after 2026-11-16. They are stopped now, and the owner holds encrypted exports.
- [ ] **(you)** MIS Admin MFA turned on by itself when `SMS2_APP_KEY` was set (#173). Every MIS Admin must now enroll an authenticator app or passkey on their next sign-in. Decide whether other roles join `mfa_required_roles`.
- [ ] **(you)** Run read-only checks on HostForge: schema-only dump (G0-08), trigger metadata (G0-09; the privilege part was done 2026-11-17: `ALL PRIVILEGES` including TRIGGER, `@@log_bin = 0`), runtime (G0-11), webhook config (G0-13), scheduler and outbox (G0-14)
- [ ] **(dev)** Compare the HostForge evidence with the repo and report the differences
- [ ] **(dev)** Backup and rollback runbook (G0-16). It must assume **no point-in-time recovery** (`@@log_bin = 0`, 2026-11-17): a full backup immediately before every migration and financial data change.
- [x] **(you)** Decide whether to split the production Payment DB user. **Decided 2026-11-17 (D-4, `05-architecture/DATA_OWNERSHIP_MATRIX.md`, PR #24): split the deploy/migration user (DDL, `TRIGGER`) from the runtime user (data privileges only) before the next production migration.**
- [ ] **(you)** Check which DB user the running app connects with, then create the separate runtime user on HostForge (read-only check first; no production change without approval)
- [ ] **(you)** Decide whether OCR stays paused past November (current state: off)

**Done means:** every P0 box is checked, the test suites pass, and every remaining open item needs Registrar, SMS2/Core, or production access.

---

## P1: Integration (December, after P0)

- [ ] Registrar: enrolled units and program and year per student per term (DEF-11)
- [ ] FS-T16: per-unit tuition (migration D), using Registrar units
- [ ] Core identity: staff ID mapping and collision checks (G0-05, G0-06, G0-07)
- [ ] The other department's Student Portal and SMS2 use the Payment `/api/v1` endpoints. Then `modules/student-portal` is removed from this repository and deployment (separate task).
- [ ] Staging restore rehearsal (G0-10)
- [ ] Full financial and security regression acceptance (G0-15)
- [ ] **(you)** G0 approval (G0-17), then production migrations with your explicit approval

---

## P0 (moved up by ADR-001, 2026-11-16): Microservices-first, Hybrid path

The target is microservices (ADR-001, APPROVED). Payment is one independent service toward SMS2, Registrar, and Student Portal, and it uses REST only. Inside Payment, the modules are future services. The boundary work below starts now. **No extraction is promised before Nov 30**: the timing is decided after **M0**, from the HostForge deployment answers. Billing and Payment/Ledger are never extracted first.

- [x] **(dev)** M0: service boundaries, data ownership, extraction plan (`05-architecture/`, branch `arch/m0-service-boundaries`)
- [x] **(you)** HostForge answers, part 1 (2026-11-16): apps per subdirectory, three MariaDB instances on internal hosts, per-app secrets
- [ ] **(you)** HostForge answers, part 2: Q-2 (confirm a second app), Q-6, Q-7, Q-11, Q-12
- [ ] **(you)** Approve the M0 proposals (EXTRACTION_PLAN.md, ADR-001 "M0 findings")
- [ ] Bounded contexts named and owned: Academic Term, Fee Catalogue and Schedule, Billing and Assessment, Collections and Receipts, Online Payments (PayMongo), Reconciliation and Concerns, Identity and Access, Notifications
- [ ] Data ownership: each context writes only its own tables; no cross-context SQL
- [ ] Contexts talk only through versioned REST or events, not shared PHP classes
- [ ] Durable worker for the audit outbox and notifications (not tied to a browser request)
- [ ] Each candidate service has its own config, secrets, health check, logs, and correlation IDs
- [ ] Failure handling between services: timeouts, retries, idempotency keys
- [ ] Deploy and rollback plan for each extraction
- [ ] First extraction is a low-risk one (Notifications or OCR), never Billing or Payments first

---

## Real talk: what will not be done by 2026-11-30

| Item | Why |
|---|---|
| Full G0 approval | Needs HostForge, Core, and DBA evidence, not only code |
| Production deploy of Fee Setup or Billing | Needs G0, the 11.8 test, and your explicit approval |
| Tuition billing | Needs Registrar units (DEF-11) |
| First service extraction | Not promised before Nov 30 (ADR-001); timing decided after M0 and the HostForge answers |

**The bottleneck is section A.** The dev work in sections B to E can move fast, but FS-T14, the API contracts, and the RBAC-dependent tests wait on your decisions.
