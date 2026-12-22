# Session and Authentication Boundary Report

**Evidence level:** Source verified only; no local/HostForge session was exercised. G0 NOT APPROVED.

## Existing boundary

Payment browser pages and session-authenticated APIs include SMS2 Core configuration/authentication/security helpers and use the Core session identity and permission service. Permission lookup failure is fail-closed according to P0-C source review; explicit revocation overrides grant. Student routes use Payment student references linked to Core user identity where required. Payment financial writes use the Payment database connection; Core is still an authentication and activity/audit authority in several routes.

The session configuration uses `SMS2SESSID`, cookie-only strict sessions, HttpOnly, SameSite=Lax, Secure when HTTPS is detected, root path, and a 30-minute default idle timeout (setting may override). Session destruction and login redirect on timeout are source-defined. Do not assume login-time ID regeneration or session cookie sharing across separate domains until tested.

## Authorization controls to retain

- Authenticate each browser page/API request; reject stale or unauthenticated actors.
- Perform server-side role/permission checks on every read/write route; fail closed when Core permission lookup is unavailable.
- Preserve object-level student ownership and Payment record association checks.
- Preserve CSRF validation for browser-originated state changes; use provider HMAC and timestamp verification for webhook instead of browser CSRF/session.
- Preserve payment state/environment/amount checks, webhook-to-local payment matching, idempotency, transaction rollback, and audit actor/correlation provenance.
- Keep service credentials separate from browser sessions; do not forward Core session cookies to Registrar or payment providers.

## Migration boundary

Payment-owned staff authentication must not silently convert Core user IDs, Payment `student_id`, and external student `user_id` into one namespace. Keep historical actor columns immutable unless an approved source-qualified mapping plan says otherwise. Browser staff sessions and machine-to-machine API authentication remain separate. Any future session cookie name/domain/rotation change requires explicit cross-app compatibility tests and logout/expiry verification.

## Tests still required

Local synthetic test identities: login, MFA, session fixation/regeneration, idle expiry, logout invalidation, CSRF denial, role/permission denial, permission service outage, object ownership denial, browser session isolation across modules, and API bearer-token separation. HostForge checklist is authorization-dependent and must only be executed after access approval.
