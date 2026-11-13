# P0-F Runtime Risks

**Status:** source-only review; runtime evidence pending. G0 remains NOT APPROVED.

1. **HostForge runtime unknown:** deployed SHA, PHP version/extensions, routes, Apache config, env secrets, DB connectivity, volumes, scheduler, and health checks are not evidenced here. Do not infer from Dockerfile.
2. **Core session coupling:** Payment depends on Core authentication/session and permission helpers. Splitting staff auth can break route access, logout, CSRF, idle timeout, or shared cross-app navigation if cookie/session boundaries are not explicitly tested.
3. **Permission source outage:** Core permission lookup is fail-closed. Preserve this during migration; availability behavior must not grant access on timeout.
4. **Student ID namespace ambiguity:** Payment-side cache uses `student_id` with `user_id`; Registrar fallback code has a legacy fallback mapping `user_id` to student ID if missing. Verify authoritative contract and never infer identity equivalence.
5. **Unauthenticated/misconfigured integration endpoints:** Registrar student search client source shows no bearer token; cohort client only adds one when configured. Confirm network boundary, authorization, and TLS in target environment.
6. **External API timeout/resilience:** registrar clients have 5s/8s timeouts and no explicit retries in inspected code. PayMongo has 10s connect/30s total timeout. Vision SDK timeout behavior is not confirmed.
7. **Webhook exposure and replay:** source signature/timestamp checks exist; deployed URL, secret mode mapping, proxy header/body preservation, delivery retry, and idempotency constraints remain unverified.
8. **Background jobs may not run:** notification dispatcher and outbox code exist, but HostForge scheduler/worker setup is absent from repo evidence. Pending rows can accumulate if no worker runs.
9. **No cross-database atomic commit:** Payment mutations/outbox and Core activity logs can be on different DB hosts. Durable outbox idempotency/retry and reconciliation must remain intact.
10. **OCR data boundary:** credential path/project, private receipt storage mount, quota state, and external image handling are environment-dependent. No OCR request was made.
11. **Local and hosted config drift:** local `config/local.php` and Payment `.env` loader may differ from platform env; platform variables take precedence. Never paste secret values into source artifacts.
12. **No local/staging/production runtime validation:** static route matrix is not reachability evidence. Route smoke tests require synthetic identities and explicit local/staging authorization.

## Stop conditions

Any permission bypass, student-object access across identities, payment status mismatch, duplicate allocation under retry, missing webhook signature rejection, absent required extension, schema mismatch, broken logout/session expiry, unavailable outbox/notification worker, or unexplained runtime-vs-source drift blocks G0.
