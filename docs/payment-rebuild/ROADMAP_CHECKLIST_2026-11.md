# Payment System Checklist: Target 2026-11-30

**Goal:** by 2026-11-30, everything the Payment system owns is built, tested, and approved. The only work left is **integration** (Registrar, SMS2/Core, Student Portal).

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

**B. Finish Fee Setup (dev)**
- [ ] **(dev)** FS-T11: published schedule read contract (`PublishedFeeScheduleReader`), amounts as strings
- [ ] **(dev)** Fix float use in legacy `FeeSetupService` (lines 146, 198, 564, 729 to 740, 894) or stop using its read path
- [ ] **(dev)** Concurrency harness flake (FS-T10b)
- [ ] **(dev)** MariaDB 11.8 test of migrations A, B, and the grant (needs a local 11.8 instance)
- [ ] **(you)** Review and merge `fee-setup/fs-t5b-t10-batch` into the rebuild branch (not `main`)

### Week 2 (Nov 23 to 30): billing and money paths, test DB only

**C. Billing (dev; production stays blocked until G0)**
- [ ] **(dev)** FS-T12: migration C (billing snapshot, One-Time ledger, `billing_items` FK to RESTRICT, one assessment billing per student-term, NULL-reason REVERSAL refused)
- [ ] **(dev)** FS-T13: assessment reads the new schedule; fix L4 (new fees visible to cashier, allocation, online validation); tuition skipped. Student program and year come through an interface with a test double, because the real data is integration (DEF-11).
- [ ] **(dev)** FS-T14: allocation order by snapshot (needs FS-05 from section A)
- [ ] **(dev)** FS-T15: online tuition (remove the four `category_id = 1` blocks) with full payment regression

**D. Existing money workflows: prove they still work (dev, test DB)**
- [ ] **(dev)** Run `FINANCIAL_REGRESSION_CHECKLIST.md`: cashier collection, receipts, allocations, school sales, reports
- [ ] **(dev)** PayMongo QR Ph: signed webhook, replay and duplicate events never post twice
- [ ] **(dev)** Payment concerns and reconciliation flows
- [ ] **(dev)** Run `SECURITY_REGRESSION_CHECKLIST.md`: direct API calls by wrong roles get 403, CSRF on every write

**E. Integration readiness (so December is wiring only)**
- [ ] **(dev)** Write `/api/v1` contracts: Registrar enrollment and units (in), student balance, SOA, payment history (out), Core identity
- [ ] **(dev)** Interfaces and test doubles in Payment for each external source; the production provider stays off until real data exists
- [ ] **(dev)** Service-to-service auth (scoped tokens), rate limits, one error format, correlation IDs
- [ ] **(dev)** Contract tests against mock consumers

**F. Security and operations**
- [ ] **(you)** Set `SMS2_APP_KEY` so MFA can be turned on
- [ ] **(you)** Run read-only checks on HostForge: schema-only dump (G0-08), trigger metadata (G0-09), runtime (G0-11), webhook config (G0-13), scheduler and outbox (G0-14)
- [ ] **(dev)** Compare the HostForge evidence with the repo and report the differences
- [ ] **(dev)** Backup and rollback runbook (G0-16)
- [ ] **(you)** Decide whether OCR stays paused past November (current state: off)

**Done means:** every P0 box is checked, the test suites pass, and every remaining open item needs Registrar, SMS2/Core, or production access.

---

## P1: Integration (December, after P0)

- [ ] Registrar: enrolled units and program and year per student per term (DEF-11)
- [ ] FS-T16: per-unit tuition (migration D), using Registrar units
- [ ] Core identity: staff ID mapping and collision checks (G0-05, G0-06, G0-07)
- [ ] Student Portal and SMS2 switch to the Payment `/api/v1` endpoints
- [ ] Staging restore rehearsal (G0-10)
- [ ] Full financial and security regression acceptance (G0-15)
- [ ] **(you)** G0 approval (G0-17), then production migrations with your explicit approval

---

## P0 (moved up by ADR-001, 2026-11-16): Microservices-first, Hybrid path

The target is microservices (ADR-001, APPROVED). Payment is one independent service toward SMS2, Registrar, and Student Portal, and it uses REST only. Inside Payment, the modules are future services. The boundary work below starts now. **No extraction is promised before Nov 30**: the timing is decided after **M0**, from the HostForge deployment answers. Billing and Payment/Ledger are never extracted first.

- [ ] **(dev)** M0 (docs only; scope to be confirmed by the owner)
- [ ] **(you)** HostForge deployment answers (needed to time the first extraction)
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
