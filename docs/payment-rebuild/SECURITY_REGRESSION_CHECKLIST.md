# Security Regression Checklist — P0-G

**Current-task execution:** only role-matrix and RBAC enforcement isolated regressions were run; both pass. All browser/staging/production checks below remain pending unless covered by named source tests.

- [ ] Unauthenticated requests denied for every protected page/API.
- [x] Source RBAC role ceilings and high-risk denials: regression PASS (231 role matrix checks; 24 enforcement checks).
- [ ] Core permission lookup outage fails closed in actual isolated integration.
- [ ] Explicit revocation overrides grant; no role ceiling escalation across all routes.
- [ ] Accounting Admin, Officer, MIS Admin, Cashier and student denied/allowed route matrix tested.
- [ ] Object-level ownership verified for billing/payment/concern/student; cross-student access denied.
- [ ] CSRF required on each browser-originated state change and rejected when missing/invalid.
- [ ] Session cookie flags, ID rotation after auth/MFA, idle expiration, logout invalidation and fixation tests pass.
- [ ] Cross-app session/cookie boundaries tested; no Core session cookie forwarded to service APIs.
- [ ] API bearer/service credentials are separate from browser auth and scoped least privilege.
- [ ] Webhook signature/timestamp checks reject forged, stale, wrong-mode and malformed payloads; duplicate handling is idempotent.
- [x] Synthetic PayMongo webhook signature regression: 5 assertions PASS during this task.
- [ ] Error/log responses contain no secrets, tokens, cookies, personal data or raw provider payloads.
- [ ] Rate limiting, replay prevention, and resource authorization checked for OCR/export endpoints.
- [ ] HostForge route reachability and denied cases verified only after explicit authorization.

Any authorization bypass, permission outage fail-open, session fixation/logout failure, cross-object access, invalid webhook acceptance, secret leak, or unexpected mutation is NO-GO.
