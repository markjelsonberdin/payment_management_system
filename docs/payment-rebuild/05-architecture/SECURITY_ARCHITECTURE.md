# Security Architecture and S0-7 Service Identity (PROPOSED)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Branch | `arch/logical-system-architecture` (PR #24), base `rebuild/future-payment-system` (`38b91bd`) |
| Checklist items | P0 section E, "Service-to-service auth (scoped tokens), rate limits, one error format, correlation IDs"; EXTRACTION_PLAN.md **S0-7**; API catalogue decision **A-6** (token format, approved to be decided in S0-7) |
| Status | Decisions S-1 to S-5 (section 10) were **APPROVED by the owner on 2026-11-17** as recommended. The rest is PROPOSED. Nothing here is implemented. G0 stays NOT APPROVED. |
| Verification target | OWASP ASVS 5.0.0 Level 2, the project target. A target is not proof of compliance; this document claims none. |
| Changes made | Documentation only. |

**Labels.** **ACTUAL**: verified in `38b91bd`. **PROPOSED**: this document's recommendation.

## 1. What this document adds, and what it does not repeat

The identity and session work already exists as Phase 0 documents. This document **links** to them and does not repeat them:

| Topic | Existing document (status) |
|---|---|
| Staff identity move from Core to Payment | `IDENTITY_MIGRATION_DECISION.md` (provisional), `LEGACY_ACTOR_RESOLUTION_DESIGN.md`, `STAFF_ID_MAPPING_SPEC.md` |
| Session and authentication boundary | `SESSION_AND_AUTH_BOUNDARY_REPORT.md`, `CORE_AUTH_DEPENDENCY_REPORT.md` |
| Migration risks and security invariants | `AUTH_MIGRATION_RISKS.md` |
| Roles and permissions | `docs/accounting-authority-and-rbac-decisions.md` (OR-01..OR-05, 6 canonical roles including active `accounting_manager`), `docs/sms2-payment-concern-specification.md` (10 `payment_concern.*` capabilities), `docs/sms2-fee-setup-specification.md`, `docs/school-sales-business-rules.md` |
| Security regression tests | `SECURITY_REGRESSION_CHECKLIST.md` |

**New here:**
1. The security controls at every boundary of the logical architecture (section 3).
2. **The S0-7 design**: how Payment services and external systems prove who they are, and how a student's identity reaches Payment from the other department's Student Portal (sections 4 and 5).
3. Scopes per consumer, mapped to the API catalogue (section 6).
4. Findings noticed while writing this (section 8).

## 2. Security principles for every service (PROPOSED)

1. **Authentication, authorization, object ownership, CSRF, webhook signature and idempotency are separate controls.** Passing one never implies another (`AUTH_MIGRATION_RISKS.md`, invariants).
2. **Deny by default.** Every endpoint lists its scope. A missing scope returns `403`.
3. **Internal is not trusted.** A call between Payment services carries its own credential, even while both run in one process.
4. **Fail closed.** If identity, permission or a dependency check cannot complete, the request stops and creates nothing.
5. **The subject comes from the credential, never from the request.** This covers the student in `/me/` endpoints and the staff actor in audit records.
6. **Secrets live in per-app HostForge variables with the secret flag** (Q-5, ACTUAL answer). Never in the repository, in logs or in documents.
7. **Least privilege in the database** (D-4, APPROVED): separate deploy and runtime users, then one user per service.

## 3. Controls at each boundary (PROPOSED)

| Boundary | Authentication | Authorization | Other controls |
|---|---|---|---|
| Staff browser → Payment pages | Today: Core session `SMS2SESSID`, cookie-only, HttpOnly, SameSite=Lax, Secure on HTTPS, 30-minute idle timeout (ACTUAL). Later: the Payment-owned staff login (provisional identity decision). MFA and passkeys (ACTUAL in Core; MIS Admin MFA turned on 2026-11-16). | Six-role ceiling (`mis_admin`, `accounting_admin`, `accounting_manager`, `accounting_officer`, `cashier`, `student`) plus explicit grants checked server-side; object scope; Maker-Checker enforced for Bulk Billing (`billing.bulk.approve`), Cashier/School Sales voids & refunds (OR-04), and all OR-03 already-posted financial corrections (Option A, including Payment Concern posted-record adjustments) | CSRF on every state change (ACTUAL); security headers (ACTUAL `includes/security.php`, see F-1 and F-2) |
| Student Portal (other department) → `/api/v1/me/...` | Service credential of the Portal **plus** a delegated student assertion (section 5) | Scope `student:self`; the student is taken from the assertion; another student's resource returns `404` | Rate limit per student and per consumer; request size limit; audit of every money action |
| Registrar, Enrollment, Core → `/api/v1/...` | Service credential per consumer (section 4) | One scope set per consumer (section 6) | Idempotency key on every `POST`; rate limit per consumer |
| PayMongo → `/api/v1/webhooks/paymongo` | Signature on the raw body, `Paymongo-Signature` (ACTUAL `PayMongoWebhookSecurityService::verifySignature`) | Event type allow-list; amount and reference must match the intent (ACTUAL `webhook.php:231-235`) | De-duplicate on event id; out-of-order safe; no session and no CSRF on this path |
| Payment service → Payment service (`/internal/v1`) | Service credential per Payment service (section 4). While in-process, the caller passes a service context that is checked the same way. | Scopes per provider endpoint (section 6) | Correlation id; idempotency for every money call (`postPayment`) |
| Payment → external providers (PayMongo, Vision, SMTP, Registrar) | Provider credential in the secret variables of the **owning service only** | — | Timeouts, bounded retries, never forward a staff session cookie (`SESSION_AND_AUTH_BOUNDARY_REPORT.md`) |
| Service → database | One user per service (D-4) | Grants on its own tables only (`DATA_OWNERSHIP_MATRIX.md`, section 6) | Prepared statements (project rule); no cross-service writes |

## 4. S0-7 part 1: service credentials (PROPOSED)

### Options compared

| Option | How it works | Fits HostForge and PHP today? | Revocation | Replay protection | Effort |
|---|---|---|---|---|---|
| **(a) HMAC-signed requests with a per-client key** | Each client has a key id and a secret. It signs the method, path, timestamp, body hash and idempotency key. The receiver looks up the key id, checks the signature with `hash_equals`, the timestamp window and the scopes. | **Yes.** Uses only `hash_hmac`, already used for the PayMongo webhook, so the team knows the pattern. Per-app secrets exist (Q-5). | Remove or rotate the key id | **Yes**: the timestamp window plus a nonce or idempotency cache | Low |
| (b) Opaque bearer API key | A random key in `Authorization: Bearer`; the receiver stores its hash and scopes | Yes | Rotate the key | **No**: a leaked key works until rotated, and the body is not protected | Lowest |
| (c) Signed JWT from a token endpoint | Identity and Access issues short-lived signed tokens (client credentials) | Needs a JWT library, key management and clock sync | Short expiry; harder to revoke early | Expiry only | Medium-High |
| (d) Mutual TLS | Client certificates | **Unknown**: app-to-app networking on HostForge is not confirmed (Q-4b) | Certificate revocation | Transport level | High |

**Recommendation: (a) HMAC-signed requests.**
- It protects the body and stops replays without adding a token server.
- It reuses a pattern the code already has.
- It works the same between Payment services and with external consumers.
- (c) can come later, together with the Payment-owned staff login, if a token server is needed anyway.

### Proposed request format

Pseudocode, not an approved specification:

```
X-Client-Id:      <key id>                      (one per consumer or Payment service)
X-Timestamp:      <unix seconds>                (accepted window: ±300 s)
X-Correlation-Id: <uuid v4>
Idempotency-Key:  <uuid v4 or source id>        (required on POST)
X-Signature:      v1=<hex HMAC-SHA256(secret, method + "\n" + path_with_query + "\n" + timestamp
                                       + "\n" + sha256(body) + "\n" + idempotency_key)>
```

**Receiver rules:**
- Unknown or disabled key id → `401`.
- Timestamp outside the window → `401`.
- Signature mismatch, compared with `hash_equals` → `401`.
- Missing scope → `403`.
- A repeated `(key id, idempotency key)` with a different body hash → `409`.

**Key handling:**
- One key per consumer and per Payment service, never shared.
- Secrets live in per-app variables.
- Rotation through two active key ids per client, so it needs no downtime.
- Rotate at least every 180 days (proposed) and at once after a suspected leak.

## 5. S0-7 part 2: delegated student identity (PROPOSED)

**The problem.** The Student Portal belongs to another department (G-1). It authenticates the student. Payment must know *which* student is asking, but must never accept a student id that a browser or caller could change.

| Option | How it works | Strength | Depends on |
|---|---|---|---|
| **(a) Portal-asserted student, inside the signed request** | The Portal adds `X-Student-Ref` and includes it in the HMAC signature (section 4). Payment trusts the Portal's assertion only for `student:self` scopes, with per-student rate limits and an audit record. | As strong as the Portal's own login. A compromised Portal could act for any student, but only through `/me/` endpoints, never staff ones. | Only S0-7 part 1 |
| (b) Short-lived signed student assertion from the identity provider | The student's identity provider (Core or the other department's SSO) issues a signed, short-lived assertion. The Portal forwards it, and Payment verifies it with the provider's public key. | Strongest: Payment checks the student itself | The other department or Core must issue verifiable assertions (for example OpenID Connect) |
| (c) Payment token exchange | The Portal asks Payment for a short-lived student token, then uses it | Same trust as (a), plus one more call | A Payment token endpoint |

**Recommendation:**
- **(a) now**, because it needs nothing from the other department beyond their service key.
- **(b) as the target**, when Core or the other department can issue signed assertions. Agree it with them during integration in December.

### Student reference

The `student_ref` in assertions and responses should be the **Registrar student number**, not the internal `students.student_id`. Reasons:
- Internal ids must not be exposed (project rule).
- `IDENTITY_MIGRATION_DECISION.md` keeps the Payment `student_id`, the Core `user_id` and staff ids as separate namespaces.

Decision S-2.

## 6. Scopes per consumer (PROPOSED, from `API_CONTRACT_CATALOGUE.md`)

| Consumer | Scopes | Endpoints |
|---|---|---|
| Student Portal | `student:self` | `/api/v1/me/billing*`, `/me/payments*`, `/me/payment-intents*`, `/me/payment-concerns*` |
| Enrollment Department | `enrollment:events:write` | `POST /api/v1/enrollment/payment-step-events` |
| Core (SMS2) | `notifications:read` | `GET /api/v1/notifications` |
| Billing and Assessment | `fee-catalogue:read`, `ledger:close-blockers:read` (none needed in-process) | `/internal/v1/terms/{id}/published-fee-schedule` |
| Fee Catalogue and Policy | `billing:term-activity:read`, `ledger:close-blockers:read` | `/internal/v1/terms/{id}/billing-activity`, `/close-blockers` |
| Payment Gateway | `ledger:payments:write`, `ledger:pending-status:write`, `fee-catalogue:fee-policy:read` | `POST /internal/v1/ledger/payments`, `.../pending-status`, `/fee-catalogue/payment-fee-policy` |
| Collections and Cashier | `ledger:payments:write`, `billing:balance:read`, `billing:students:read`, `fee-catalogue:school-sales:read` | `/internal/v1/ledger/payments`, `/billing/students/{ref}/balance`, `/billing/students/{ref}`, `/fee-catalogue/school-sale-items` |
| Evidence and OCR | `ledger:payments:write`, `ledger:posted-payments:read`, `billing:students:read` | `/internal/v1/ledger/payments`, `/ledger/posted-payments` |

`ledger:payments:write` is the most sensitive scope. Only three Payment services hold it. Every use carries an idempotency key and is audited. No external consumer ever receives it.

## 7. Threats on the new boundaries (PROPOSED controls)

| Threat | Where | Control |
|---|---|---|
| A caller changes the student id to read another student's balance | `/api/v1/me/...` | The student comes from the signed assertion; the path has no student id (A-1); cross-student requests return `404` |
| A replayed or altered service request posts a payment twice | `/internal/v1/ledger/payments` | Body hash and timestamp in the signature; idempotency key stored under a unique key; same key with a different body returns `409` |
| A forged or replayed PayMongo webhook | `/api/v1/webhooks/paymongo` | Raw-body signature (ACTUAL); event id de-duplication; amount and reference must match the intent (ACTUAL) |
| A leaked service key | any | Per-consumer keys, scopes, rotation with two active keys, rate limits, alert on use from an unexpected source |
| One compromised service writes another's tables | database | One database user per service with grants on its own tables only (D-4, R5) |
| An internal call is trusted because it is internal | `/internal/v1` | Same credential check as external calls (principle 3) |
| Secrets in logs or responses | everywhere | The redaction rule; the error body carries a code and a correlation id only |
| A dependency outage turns into "allow" | identity, permissions, Ledger | Fail closed (principle 4); `503` and nothing created |

## 8. Findings noticed while writing this (ACTUAL; not fixed here)

| ID | Finding | Evidence | Severity | Suggested follow-up |
|---|---|---|---|---|
| F-1 | The Content Security Policy allows `'unsafe-inline'` scripts, which weakens XSS protection | `includes/security.php:26` (CSP `script-src 'self' 'unsafe-inline' ...`); `style-src` also allows it (`:27`) | Medium | Move inline scripts to files, or use nonces; then remove `'unsafe-inline'`. A separate task with UI regression tests. |
| F-2 | No `Strict-Transport-Security` header is set by the application | `includes/security.php` sets other headers but not HSTS; a search of the whole repository finds no `Strict-Transport-Security` | Low to Medium (depends on HostForge) | First check whether HostForge's proxy already sends HSTS (read-only); if not, add it with a short max-age first |
| F-3 | One production database user has `ALL PRIVILEGES` | FS-T12 evidence, 2026-11-17 | Medium | Already decided: D-4 |

## 9. Tests required before S0-7 is accepted (PROPOSED)

- **Service credentials:**
  - unknown key id;
  - disabled key;
  - timestamp outside the window;
  - altered body;
  - altered path;
  - missing signature;
  - missing scope (`403`);
  - replayed request with a different body (`409`);
  - rotated key: the old key fails after the rotation window.
- **Delegated student:**
  - a request without `X-Student-Ref`;
  - `X-Student-Ref` not covered by the signature;
  - another student's payment or concern (`404`);
  - per-student rate limit.
- **Fail closed:** key store unavailable → `503` and nothing created.
- **Logging:** no secret, signature or full key appears in any log (log scan).
- **Existing suites must stay green**, unchanged: `SECURITY_REGRESSION_CHECKLIST.md`, plus the CSRF and role-denial tests.

## 10. Decisions

**S-1 to S-5 were APPROVED by the owner on 2026-11-17, as recommended below.** Follow-ups from S-5 are in the roadmap checklist, section F.

| ID | Decision | Approved |
|---|---|---|
| S-1 | Service credential mechanism | **(a) HMAC-signed requests** with per-client keys |
| S-2 | Student reference in the API | **Registrar student number**, not the internal `student_id` |
| S-3 | Delegated student identity | **(a) Portal-asserted inside the signature** now; **(b) signed assertions** as the target, agreed with the other department |
| S-4 | Key rotation period | **180 days**, and immediately after a suspected leak |
| S-5 | F-1 and F-2 follow-up tasks | Open a separate task for each; check HostForge for HSTS first (read-only) |
