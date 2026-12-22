# Core Authentication Dependency Report

**Phase:** 0 — source verification  
**Status:** Static source audit; G0 remains **NOT approved**  
**Scope:** Current local checkout only; no database or deployed-host access.

## Finding

The Payment module does not currently own a staff authentication authority. Its staff browser pages and most staff APIs bootstrap the SMS2 Core configuration and `includes/authentication.php`; that include starts/validates the Core session, resolves the user and role, enforces global session controls, and supplies the Payment permission helpers. A rebuild that moves Payment staff credentials therefore has to replace this dependency deliberately across every direct entry point. Merely changing the login form or Payment database connection would leave routes coupled to Core sessions and Core RBAC.

The inventory has 63 Payment PHP entries (27 under `pages/`, 36 under `api/`): 53 direct-entrypoint candidates, five wrappers, four HTTP-410 retired handlers, and one page fragment. Twenty Core/Student dependency routes are separately listed. The route-by-route static matrix is [ROUTE_AUTH_DEPENDENCY_MATRIX.csv](00-baseline/ROUTE_AUTH_DEPENDENCY_MATRIX.csv). These counts are repository source-file counts, not proof of web-server reachability.

## Current auth/session path

1. `config/config.php` establishes Core application configuration and root/base paths. Core `config/database.php` reads the Core DB settings (`SMS2_DB_*`, with a local default); Payment uses its separate `modules/payment/database/db_connect.php` connection (`PAYMENT_DB_*`, with existing generic DB fallbacks). No credentials or connection values are reproduced here.
2. `includes/authentication.php` requires `config/session.php`, Core `config/database.php`, security, audit, security workflow, and CSRF helpers, then enforces the configured idle timeout.
3. `config/session.php` uses the `SMS2SESSID` cookie, HttpOnly, SameSite=Lax, HTTPS-derived Secure, cookie-only mode, strict session mode, and starts the session. Core auth reads `user_id`, role labels/keys and other Core session state.
4. `requireAuth()` redirects unauthenticated browser requests to Core login, touches user presence, and enforces Core maintenance/force-logout controls. APIs using it commonly convert denied access into JSON/status responses in their own handler.
5. Payment-specific authorization is layered over the Core identity: `requirePaymentPermission()` / `paymentEffectivePermission()` consult Core role/permission state and Payment role ceilings. This is not equivalent to authentication and must not be dropped when migrating identity ownership.
6. Student-facing Payment APIs also rely on Core authentication/Student Portal module access and derive the linked student from the authenticated Core user. Payment `student_id` remains a separate Payment-domain identifier.

## Core-owned dependencies to retain or explicitly replace

- Staff sign-in, logout, MFA/TOTP, passkeys/WebAuthn, recovery/reset, forced password change, account profile/security, session invalidation, and staff identity/active-state lookup.
- Session cookie lifecycle, session ID rotation, idle expiry, session fixation protections, CSRF tokens, maintenance/force logout, and Core audit/security events.
- Role normalization, Payment role bundles/ceilings, explicit DB grants, module access checks, and fail-closed behavior when permission data cannot be read.
- Current-user IDs consumed by Payment audit records, actor fields, outbox records, and staff-management workflows. Any replacement identity must map to historical actors without ID collision or silent actor substitution.
- Student Portal authentication, current-user-to-student association, and student ownership checks for billing/payment/concern records.
- Registrar student lookup: `RegistrarStudentClient` uses configured `REGISTRAR_API_BASE_URL` when supplied; otherwise it falls back to the same-host Core `modules/user-management/api/students.php`. This fallback and that endpoint's own authorization boundary need a documented service contract before decoupling.
- Shared navigation/layout and module availability currently use Core role/session/module-access helpers. UI preservation does not mean the shared auth include can be removed without replacement.

## Boundaries and special routes

- PayMongo's webhook is not a browser staff session. It is POST-only in source and verifies an HMAC signature over the raw request body using the environment-specific secret, then validates event/resource context and duplicate processing. Do not add a staff-session requirement; do retain signature, environment binding, payload validation, idempotency, and state-transition checks.
- Browser/API mutations use CSRF defenses in addition to auth and permissions. Webhooks use provider signature verification instead of browser CSRF. These controls are not interchangeable.
- `PaymentSecurityService::ensurePaymentAccess()` adds object-level checks for student-owned billing/payment/concern objects. Staff route permission alone is not sufficient for student object access.
- Mis-admin integration actions also check the current Core actor row/role and active status through `PayMongoIntegrationSecurity`; this catches stale/mismatched role sessions.
- Compatibility wrappers and HTTP-410 endpoints must be evaluated separately from canonical handlers. Do not infer the wrapper is protected merely from the canonical target; verify execution order and response behavior.

## Security checks migration must preserve

Retain equivalent controls at every route: authentication before sensitive reads/writes; current active actor validation; route/action permission plus role ceiling; object ownership/scope; method allowlist; CSRF for browser-originated mutations; provider signature verification for webhooks; request validation and safe errors; rate limiting where present; idempotency/replay controls; audit/outbox actor provenance; private file access controls; and fail-closed behavior when auth, permission, or required data sources are unavailable.

## Evidence and confidence

Evidence is local source inspection of the files named above and the two current route inventories. `ROUTE_AUTH_DEPENDENCY_MATRIX.csv` records all 83 Payment plus Core/Student route/dependency rows, including static method/auth/permission/CSRF/signature hints, likely delegation, and unresolved checks. `includes/authentication.php`, `config/session.php`, Payment API/page entrypoints, `PaymentSecurityService.php`, `PayMongoIntegrationSecurity.php`, `RegistrarStudentClient.php`, and `paymongo/PayMongoWebhookSecurityService.php` were reviewed. No production data, credential contents, or live database was read.

## Remaining unknowns

- Deployed commit/source SHA, HostForge rewrite/alias/deny rules, and which listed paths are externally reachable.
- Complete verb-by-verb and object-scope behavior for each route and all JS/AJAX callers; source hints are not a substitute for route execution tests.
- Whether Core/Payment actor IDs collide and the full legacy actor mapping; requires approved sanitized mapping analysis.
- Exact ownership boundary for all Registrar/Core student lookup calls and the future service-to-service auth contract.
- Owner-approved four-role matrix, superadmin scope, and open `accounting_admin/dashboard.php` dependency on `billing.bulk.approve` plus `report.view`.
- Whether all auth helpers' indirect permission/session behavior is represented in route-level tests.

No G0 criterion is marked complete by this report. G0 remains **NOT approved**.
