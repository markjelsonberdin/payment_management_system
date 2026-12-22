# Authentication and Data Dependency Graph — Phase 0 Static Review

**Scope:** Current local Payment source, 2026-10-27. Static source trace; not live/deployment verification.

```mermaid
flowchart LR
  Browser[Staff browser] --> Pages[Payment PHP pages / API handlers]
  Pages --> CoreAuth[SMS2 Core session + authentication.php]
  CoreAuth --> CoreDB[(sms2_db: users, roles, role_permissions, auth/security state)]
  Pages --> PaySvc[Payment services / repositories]
  PaySvc --> PayDB[(payment_db: billing, payments, allocations, receipts, audit/outbox)]
  PaySvc --> Registrar[RegistrarStudentClient]
  Registrar --> StudentCache[(payment_db.students reference cache)]
  Registrar --> RegistrarAPI[Configured Registrar API when set]
  Registrar --> CoreFallback[Same-host SMS2 student endpoint fallback]
  StudentPortal[Student Portal session] --> StudentAPI[Student-facing Payment APIs]
  StudentAPI --> PaySvc
  PayMongo[PayMongo webhook] --> SignedHook[Raw request signature + event processing]
  SignedHook --> PaySvc
```

## Staff request path

1. Shared `config/config.php` loads environment config/session setup; `includes/authentication.php` resolves the authenticated Core user and role.
2. Payment page handlers usually call `requireAuth()` and `requirePaymentPermission()`. The shared `includes/layout-start.php` also checks auth and module access before rendering the common SMS2 navbar/sidebar/header.
3. `paymentEffectivePermission()` reads Core `role_permissions`; the hard-coded Payment role bundle is the ceiling. Missing DB access fails closed. Selected high-risk operations require explicit grants.
4. Financial operations use the separate Payment PDO. The UI is shared with SMS2, but data services are under `modules/payment`.

## Route guard classes that need explicit migration treatment

- Staff session + exact Payment permission.
- Staff session + object/row scope (for example secure receipt access).
- Student session + student role/ownership checks.
- Compatibility wrapper that delegates to a canonical guarded endpoint.
- Retired handler returning HTTP 410.
- Provider webhook authenticated by signature/idempotency rather than staff session.

These classes must remain distinct in the new architecture; do not put webhooks or service clients behind the staff browser cookie.

## Unresolved dependency evidence

- Deployed/session runtime and Core explicit grants not exported or inspected.
- HostForge cron/worker configuration not accessible from local source.
- Current Registrar API endpoint/auth contract and consumer owners not verified.
- Static route CSV records literal guards; includes, shared middleware, object scope, and indirect service calls still require route-by-route confirmation.
