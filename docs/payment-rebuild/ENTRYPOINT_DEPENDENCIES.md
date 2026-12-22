# Payment Entrypoint and Dependency Notes — Phase 0 Static Review

**Evidence type:** read-only inspection of the current local source on 2026-10-27. This is not runtime tracing.

## Browser entrypoints and shared UI

- Repository root `index.php` redirects to `welcome/index.php`.
- `modules/payment/index.php` is the Payment overview dispatcher; it loads global config and Core authentication, calls `requireAuth()`, reads the Payment module page metadata, and renders shared layout components.
- Payment PHP pages are directly addressable under `modules/payment/pages/`. Most load or inherit `includes/layout-start.php`, which rechecks authentication, enforces module access, then loads the shared header/navbar/sidebar; `layout-end.php` loads footer/scripts. Preserve these templates/assets and replace the backend seam behind them, not the shared SMS2 UI globally.
- No Payment rewrite router was found in the inspected `.htaccess` rules. Static URLs are PHP file paths; compatibility wrappers/delegations exist and must be retained until caller reachability is proven.

## Current identity and financial data connections

- `config/database.php` defines the shared Core PDO via `SMS2_DB_*` environment variables, falling back to legacy `DB_*`; default database name is `sms2_db`. `includes/authentication.php` uses this connection for sessions/role permission lookups and Core user state.
- `config/session.php` starts `SMS2SESSID` with HttpOnly, SameSite=Lax, strict mode, cookie-only transport, and configurable idle timeout defaulting to 30 minutes. Session rotation, absolute lifetime, and deployed cookie settings still need complete verification.
- `modules/payment/database/db_connect.php` loads the Payment environment loader and prefers `PAYMENT_DB_*`, with `DB_*` compatibility fallback; its default database name is `payment_db`. It sets the Payment connection timezone to +08:00.
- Many Payment requests therefore depend on both Core identity/authorization and Payment financial storage. The rebuild must explicitly replace the Core auth dependency while preserving financial service semantics and existing actor attribution.

## Guards and external paths

- Browser pages use shared Core session/authentication plus Payment permission checks. Individual APIs vary: direct `requireAuth`, `isAuthenticated` + module permission, delegated wrappers, student-role checks, object-scoped `PaymentSecurityService`, or provider-signed webhook validation.
- `modules/payment/api/paymongo/webhook.php` is a provider callback path and must remain authenticated by signature/event controls rather than staff browser session. `payment-webhook.php` is a deprecated response path; confirm external registrations before retirement.
- `RegistrarStudentClient` uses `REGISTRAR_API_BASE_URL` when configured, but falls back to the same-host SMS2 user-management student endpoint otherwise. The fallback is a confirmed dependency to remove only after the authenticated Registrar API contract and outage behavior are approved.
- Search by filename did not identify a Payment scheduler/worker entrypoint in the repository. This does not rule out HostForge cron jobs or external queue/scheduler configuration.

## Pending evidence

Live HostForge source revision and rewrite/vhost configuration; complete caller/runtime trace for all 63 page/API files; exact method and object-scope matrix; scheduled-task inventory from hosting; deployed session cookie/timeout settings; approved Registrar/SMS2 API owner contracts.
