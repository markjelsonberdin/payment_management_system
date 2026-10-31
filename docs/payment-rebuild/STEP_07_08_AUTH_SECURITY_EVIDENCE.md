# Payment staff authentication — Step 8 security review

**Scope:** Draft PR #10, isolated development only. Review date: 2026-10-31.
**Institutional G0:** **NO-GO / NOT APPROVED.** This is not an approval record and does not grant permission to deploy, migrate identity, or process real payments.

## Evidence inventory

| Claim | Evidence | Result |
|---|---|---|
| Four allowed staff roles, deny students/unknown | `tests/payment-staff-access-policy-regression.php` | Tested in Windows CI |
| Authoritative Core actor match and role status | `tests/payment-staff-core-pdo-regression.php`, synthetic SQLite | Synthetic only; Core authority/DDL still requires approval |
| Session generation, idle/absolute expiry, role drift | `PaymentStaffAccessPolicy.php`, unit and HTTP tests | Synthetic tests |
| MFA assurance and password-only rejection | `PaymentStaffAuthAssurance.php`, `tests/payment-staff-auth-assurance-regression.php` | Simulated verified factor; **not a TOTP/WebAuthn cryptographic test** |
| Login handoff from successful handlers | `login/verify-2fa.php`, `api/passkey.php`, `PaymentStaffDevCoreLoginBridge.php` | Feature-flagged, default off; actual app not browser-UAT verified |
| PHP session cookie rotation/logout in HTTP | `tests/payment-staff-http-regression.php` | Isolated PHP built-in server, synthetic user |
| Browser form, redirect, logout | `tests/payment-staff-browser.synthetic.cjs` | Synthetic Playwright fixture only; check Actions run status |
| No production mutations | Draft/unmerged PR #10; no deployment actions | Repository-level evidence; not a proof of live environment state |

## Step 7 local browser/UAT — **NOT VERIFIED**

A GitHub Actions fixture does **not** establish that the user's currently running XAMPP instance is configured, isolated, or safe.

Required before declaring Step 7 complete:
1. Verify standalone Windows checkout and synthetic-only Core + Payment databases, **not** original SMS2 checkout or HostForge.
2. Confirm server SAPI, session save directory, host binding, provider/network isolation, and fail-fast controls. Never enable test flags in production.
3. Test actual SMS2 password, TOTP and passkey handlers with synthetic credentials via localhost; verify session cookie regeneration and HttpOnly/SameSite behavior.
4. Verify all four Payment dashboards, all protected APIs, permission deny, role change, suspended user, session invalidation, logout and recovery.
5. Verify email OTP remains independently governed; it is **not** mislabeled as TOTP.
6. Collect sanitized screenshots, network traces (no tokens, passwords, cookies or secrets), request/response status and signed-off tester evidence.

## Step 8 review findings — **OPEN**

- **S8-01 Critical — Legacy Core recovery password:** `includes/authentication.php` currently recognizes environment recovery password `SMS2_RECOVERY_PASSWORD` as alternate sign-in and resets a user's password hash. Requires separate policy, explicit disable-by-default decision, logging and regression tests before release.
- **S8-02 High — Proof integration scope:** New assurance proof is currently stamped at enabled, trusted TOTP/WebAuthn success hook and used by the dev routing gate; it is **not** globally enforced on every existing Payment staff page/API. An authorized staff member might access legacy routes using the existing authorization stack. Review and enforce consistently before production.
- **S8-03 High — Identity source of truth:** Core staff identity schema and session-generation semantics have not been institutionally approved/reconciled. No live identity migration authorized.
- **S8-04 High — Authorization:** Four-role bundles and explicit permissions require Accounting/MIS/Core owner review, including route-to-capability mapping and explicit denies.
- **S8-05 High — Local browser/UAT and security scan:** No evidence yet from the actual local XAMPP app, real Core TOTP/WebAuthn implementation, dependency scan, or full browser regression.
- **S8-06 High — Financial safety:** Schema parity, DB triggers, immutable ledger invariants, staging restore/rollback and real provider sandbox isolation have not been validated here.
- **S8-07 Medium — Test harness safety:** The synthetic browser fixture uses a runner-secret header, loopback restrictions, CLI-server-only SAPI and disposable sessions. It MUST NOT be exposed as a real login or deployed to HostForge.
- **S8-08 Medium — Session assurance design:** Additional review needed for server-side proof lifecycle, revocation, reauthentication, step-up enforcement and authorization at API boundaries. Never trust a client-supplied factor string.

## Disposition

- **Step 7: IN PROGRESS — automated synthetic browser testing only.** Actual local XAMPP UAT remains unverified.
- **Step 8: REVIEW COMPLETED AS A DOCUMENT; SECURITY SIGN-OFF: BLOCKED.**
- **PR #10 must remain draft/unmerged.** No release, production configuration changes, real financial posting, or P1 authorization implied.

## Required approvals and evidence to close the gates

Core Identity/HR/DBA for authoritative actor and lifecycle; MIS/Security for authenticator, session/recovery policy and monitoring; Accounting for payment role permissions and invariants; owner of isolated Windows DEV for browser test results; deployment owner for staging restoration/rollback. Record dated decisions and objective evidence, not assumptions.
