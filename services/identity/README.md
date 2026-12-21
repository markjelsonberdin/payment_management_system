# SMS2 Identity & Access Microservice (ADR-001 Service #1)

Standalone PHP 8.4 microservice owning authentication, 6-role canonical RBAC policy evaluation, MFA/TOTP & Passkey readiness status, IP-independent login throttling (`login_throttles`), password-history reuse protection (`password_history`), and DB-backed API rate limiting (`payment_rate_limits`).

## Data Ownership (`pms_core_db` — Least-Privilege `svc_identity`)
- Read/Write: `roles`, `users`, `role_permissions`, `password_history`, `password_resets`, `password_reset_requests`, `login_throttles`, `security_otps`, `user_authenticators`, `user_passkeys`, `payment_rate_limits`
- Read-Only: `system_settings`
- **Zero** access to `payment_db`; **zero** runtime DDL privileges.

## Authenticated Internal HTTP Contracts (`S0-7` HMAC-SHA256)
| Method | Endpoint | Required Scope | Purpose |
|---|---|---|---|
| `POST` | `/internal/v1/identity/authenticate` | `identity:auth:verify` | Bcrypt credential check, IP-independent lockout enforcement, MFA/Passkey status (zero secrets) |
| `POST` | `/internal/v1/identity/authorize` | `identity:rbac:read` | Live dual-layer RBAC check (`users.status`, role ceiling, retired capability guard, DB explicit deny) |
| `GET` | `/internal/v1/identity/users/{id}` | `identity:users:read` | Sanitized actor profile, MFA/Passkey counts, and effective canonical permissions |
| `GET` | `/internal/v1/identity/roles/{roleKey}/permissions` | `identity:rbac:read` | Effective canonical permissions for one of the 6 SMS2 roles |
| `POST` | `/internal/v1/identity/rate-limit/check` | `identity:auth:verify` | DB-backed `payment_rate_limits` quota check (`200` / `429`) |
| `GET` | `/health.php` & `/health.php?mode=ready` | Public (internal) | Liveness and Core DB readiness probes |
