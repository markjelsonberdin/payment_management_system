# PHASE 0 — Security Audit

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Audit Scope:** Read-only assessment of authentication, RBAC, session management, CSRF, rate limiting, input/upload validation, webhook security, secrets, database privileges, and audit logging.

---

## 1. Security Control Verification Matrix (`Verified`)

| Security Domain | Current Implementation & Evidence | Status | Clean Rebuild Requirement |
|---|---|---|---|
| **Password Storage & Reuse** | `password_hash` (bcrypt), `password_history` table (`A-01`), forced `must_change_password=1` on admin reset (`PaymentPersonnelService.php`) | **Verified — Strong** | Preserve unchanged in Identity Service. |
| **MFA / TOTP & Passkeys** | `includes/totp.php`, `includes/passkey.php` (`userVerification => 'required'`, server enforces `($flags & 0x04) === 0x04`), `user_authenticators`, `user_passkeys` | **Verified — Strong** | Preserve in Identity Service; evaluate extending mandatory MFA to `accounting_manager` & `accounting_admin`. |
| **Login Throttling, Lockout & CAPTCHA** | Per-login SHA-256 throttle key (IP-independent so IP rotation cannot reset attempts), Turnstile CAPTCHA (`smsCaptchaVerifyRequest`), Core DB `SET time_zone = '+08:00'` | **Verified — Strong** | `tests/payment-login-hardening-regression.php` (`47/47 PASS`). |
| **Server-Side RBAC & Role Ceilings** | Dual enforcement: `paymentRoleAllowsPermission()` static ceiling + `paymentEffectivePermission()` Core DB lookup; zero `superadmin`/`sms_admin` bypasses; strict role-scoped sidebar | **Verified — Strong** | Enforce at both API Gateway and every microservice endpoint (zero frontend-only checks). |
| **Service-to-Service Auth (`S0-7`)** | `ServiceRequestAuthentication.php` + `ServiceGatewayMiddleware.php` (HMAC-SHA256 signature, timestamp replay window, scoped client keys via `PAYMENT_SERVICE_KEYS`, `X-Student-Ref` delegation, `429` sliding-window limiter) | **Verified — Strong** | Mandate on every `/api/v1` and `/internal/v1` call across all 10 services. |
| **CSRF & Session Security** | CSRF token rotation on login (`session_regenerate_id(true)`), `csrfVerify()` on logout and state-changing portal calls, `SMS_PASSIVE_REQUEST` on background polls so idle timeout is never artificially extended, absolute session limit | **Verified — Strong** | Preserve in Web BFF / Identity Service. |
| **Webhook Signature Verification** | `PayMongoWebhookSecurityService.php` verifies PayMongo HMAC signatures before processing; rejects unsigned/tampered payloads; idempotent `payment_posting_keys` | **Verified — Strong** | Retain in Payment Gateway Service. |
| **SQL Injection & XSS Defense** | Parameterized PDO statements across services; safe DOM rendering (`textContent`/`createTextNode` / strict HTML escaping); `PaymentSafeError` prevents leaking stack traces or DB internals | **Verified — Strong** | `tests/payment-safe-error-pages-regression.php` (`43/43 PASS`), `tests/payment-security-hardening-regression.php` (`96/96 PASS`). |
| **File Uploads & Receipt Storage** | `PrivateReceiptStorageService.php` stores receipts outside webroot (`PAYMENT_PRIVATE_RECEIPT_ROOT`), validated MIME/size (`5M` cap in `Dockerfile`), authorized download endpoint | **Verified — Strong** | Preserve private storage mount in Evidence/OCR Service. |
| **Web Access & Secret Protection** | `.htaccess` returns `403 Forbidden` on `services/`, `scripts/`, `api/v1/controllers/`, `internal/v1/controllers/`, `.env`, `storage/`; env vars authoritative over `.env` | **Verified — Strong** | Verified live on HostForge Staging (`403` confirmed). |
| **Audit Logging (`RB-7`)** | Append-only `activity_logs` (Core) + domain append-only event tables (`43` Payment triggers) + `RB-7` authorization-denial logging closed in Phase 5 | **Verified — Strong** | Standardize audit event envelope (`correlation_id`, `actor_id`, `role`, `action`, `target_ref`) via Outbox. |

---

## 2. Security Gaps to Close in Clean Rebuild & Pre-Cutover (`Verified Gaps`)

1. **Production DB Least-Privilege Split (`D-4` — `High Priority`):** Production HostForge currently runs with a single `ALL PRIVILEGES` DB user. Execute `database/migrations/d4-least-privilege-db-users.sql` during cutover to separate Deploy/DDL credentials from DML-only runtime credentials, and assign per-service DB users as each of the 10 services is extracted.
2. **CSP `'unsafe-inline'` Removal (`Medium Priority`):** Security headers (`frame-ancestors 'self'`, `object-src 'none'`, `form-action`) are active, but legacy inline `<script>` blocks prevent removing `'unsafe-inline'` from `script-src`. Phase 11 removes remaining inline scripts and moves to strict nonce/external-script CSP.
3. **Production `PAYMENT_SERVICE_KEYS` Rotation Policy (`High Priority — Pre-Cutover`):** `PAYMENT_SERVICE_KEYS` is not yet configured on live HostForge `payment-2`. Generate high-entropy per-consumer HMAC secrets (separate keys for Student Portal, Registrar, Enrollment, SMS2 Core, and internal services) before merging to `main`.
4. **Workspace-Level Legacy Env Var Hygiene (`Low Priority`):** HostForge workspace `/environment-variables` still holds 23 unused legacy keys (`CRAD_DB_*`, old `PAYMONGO_SECRET_KEY`). Audit and purge after production cutover so old secrets cannot be inherited accidentally.
5. **External CDN SRI Dependency (`Low Priority`):** Tabler Icons CSS currently loads from `cdn.jsdelivr.net` with valid SRI hash (`sha384-...`). Bundling Tabler Icons locally under `assets/vendor/tabler/` in Phase 11 removes the final external frontend origin.
