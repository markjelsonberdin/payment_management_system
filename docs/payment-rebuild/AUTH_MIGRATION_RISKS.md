# Authentication Migration Risks

**Status:** Phase 0 risk register; no migration authorized. G0 is **NOT approved**.

| Risk | Evidence / why it matters | Required mitigation before implementation | Gate |
|---|---|---|---|
| Partial route cutover leaves Core auth reachable | Payment pages/APIs commonly include Core `authentication.php`; 63 Payment entries plus 20 Core/Student dependencies are inventoried. | Complete route matrix including browser callers, wrappers, includes, and deployed reachability; migrate/deny every entry consistently. | G0 route/auth inventory |
| Session lifecycle regression | Core sets strict mode, cookie-only, HttpOnly, SameSite=Lax, HTTPS Secure, idle expiry, and shared logout/session controls. | Specify and test fixation defense, rotation, expiry, logout-all/session revocation, cookie scope, MFA transitions and CSRF for replacement sessions. | Security design + tests |
| Permission drift or privilege expansion | Payment uses Core role normalization, module checks, explicit permission grants and role ceilings. Dashboard has a `billing.bulk.approve` + `report.view` gate; MIS technical role and financial roles have distinct powers. | Obtain signed role/permission matrix; preserve deny-by-default and role ceilings; test every route/action by role including superadmin. | Owner-approved RBAC |
| Object-level authorization lost | `PaymentSecurityService` checks student ownership for billing/payment/concern objects; staff permission checks are not ownership checks. | Build object-scope inventory per endpoint and retain tests for cross-student IDs, receipt access, concerns, and payment state. | Route-level security regression |
| Student identity conflated with staff identity or Payment key | Payment `student_id`, Core `user_id`, and staff actor IDs are separate domains; Student Portal relies on authenticated user-to-student resolution. | Keep explicit namespaced/provenance mappings; prove no collisions/orphans with approved sanitized exports. Never infer same IDs. | P0 identity mapping |
| Webhook trust model changed | PayMongo callback has no Core session; it verifies HMAC over raw body, environment-specific secret, timestamp sanity, event/resource data and duplicate handling. | Keep provider signature as the trust boundary; test forged signature, environment mismatch, malformed payload, retries/idempotency and state transition. Never substitute CSRF/session auth. | Provider security regressions |
| Browser CSRF omitted or applied incorrectly | Mutating UI/API handlers use CSRF; read-only calls differ. | Enumerate method/action matrix and preserve CSRF on every browser-originated state change, including delegated handlers. | Method/CSRF matrix |
| Stale actor or inactive-account handling changes | `PayMongoIntegrationSecurity` re-reads Core user id, active status and role before sensitive MIS integration operation. | Preserve current actor revalidation (or equivalent authoritative status check), revocation behavior and audit attribution. | Actor lifecycle tests |
| Cross-database outage becomes fail-open | Payment uses separate DB while authentication/permissions use Core DB; permission failures currently have fail-closed pathways. | Define independent auth/permission availability behavior; ensure Core/auth outage never falls back to permissive role claims. | Threat model + outage tests |
| Registrar fallback bypasses intended API boundary | `RegistrarStudentClient` uses external configured base URL or same-host Core `students.php` fallback. | Document authenticated service contract, caller authorization, allowed fields, timeout/error policy, and eliminate fallback only after parity is verified. | P0 API contract |
| Route wrappers bypass or duplicate policy | Five compatibility wrappers and four 410 endpoints exist; one page file is a fragment. | Verify wrapper target and guard ordering; preserve explicit 410 behavior; don't expose fragments as routes. | Route inventory completion |
| Audit trail actor IDs become ambiguous | Core IDs are written into Payment audit/outbox and historical financial actor fields. | Agree collision-free mapping or explicit legacy actor resolver with source-system provenance; retain immutable historical attribution. | P0.4 mapping |
| Password/MFA migration is irreversible or leaks secrets | Centralized auth transfer affects password hashes, MFA/passkey materials and recovery state. | Inventory credential formats and supported transitions; never place secrets in docs/logs; stage dual-read/forced reset only with approved rollback and protected test data. | Credential migration design |
| Shared UI behavior breaks despite visual preservation | Navbar/sidebar/layout derive role, permissions and active session from Core helpers. | Keep the shared UI unchanged; provide compatibility adapter and test each role's route visibility and direct URL authorization. | UI + role UAT |
| Static source differs from production | Local branch is not deployment SHA; route reachability/runtime config unverified. | Obtain deployed SHA and hosting route config; run controlled role-denied and allowed checks only after separate authorization. | G0 deployment evidence |

## Security invariants for any later migration

Authentication, authorization, object ownership, CSRF, webhook signature, idempotency, audit provenance, session invalidation, and fail-closed behavior remain separate controls. A successful login must never imply access to Payment functions. Existing payment amounts, allocations, balances, receipts, and posting rules remain outside auth migration scope.

## Open decisions

- Confirm whether Accounting Admin dashboard truly requires bulk billing approval permission; this appears broader than read/report access.
- Approve four-role matrix and superadmin policy.
- Decide actor ID mapping after collision analysis.
- Approve staff credential/passkey/MFA migration and rollback strategy.
- Confirm Registrar/SMS2 API auth contract and whether the same-host fallback remains supported during transition.
- Obtain deployed source and reachable-route evidence.

All items remain risks/open decisions, not implementation tasks authorized by this document. G0 remains **NOT approved**.
