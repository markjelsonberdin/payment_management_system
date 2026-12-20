# S0-7 Slice 1: Service Identity Library (Report)

| Field | Value |
|---|---|
| Date | 2026-11-17 |
| Authorization | Owner, 2026-11-17: "go" for S0-7 slice 1 (library and unit tests only), on a new branch from the rebuild line, with push and a draft PR. Design decisions S-1 to S-4 and A-1 approved the same day (`05-architecture/SECURITY_ARCHITECTURE.md`, PR #24). |
| Branch / base | `security/s0-7-service-identity` from `rebuild/future-payment-system` `38b91bd`. Nothing to `main`. |
| Changes | Two new files. No existing file is changed. No endpoint, schema, data or configuration change. |
| Not in this slice | Wiring into endpoints (no `/api/v1` endpoint exists yet); a replay cache for GET requests; rate limits per client and per student (`PaymentRateLimiter` is reused when endpoints are wired); signed student assertions from an identity provider (S-3 target) |

## What was built

**`modules/payment/includes/ServiceRequestAuthentication.php`** (one file, no new dependency):

| Piece | Purpose |
|---|---|
| `EnvServiceKeyStore` | Reads the keys from one per-app secret variable, `PAYMENT_SERVICE_KEYS` (JSON). Any mistake makes the whole store unavailable (**503**, fail closed): bad JSON, a secret under 32 characters, an unknown scope, a duplicate key id, or a bad status. Mistakes are never skipped silently. |
| `ServiceRequestSigner` | Builds the signed string and the headers a caller sends. It signs the method, the path with its query, the timestamp, the SHA-256 of the body, the idempotency key and the student ref. |
| `ServiceRequestVerifier` | Checks a request in a fixed order: format checks (**400**), then authentication (**401**), then authorization (**403**). Signatures are compared with `hash_equals`. |
| `VerifiedServiceCaller` | What an endpoint receives after verification: client, key id, scopes, the signed student ref (only for `student:self`), correlation id and idempotency key |

**Behaviour decided in code (within the approved design):**

| Rule | Why |
|---|---|
| Unknown key, disabled key, stale timestamp and wrong signature all return the same `401 SERVICE_AUTH_FAILED` | A caller cannot probe which key ids exist. The exact reason is kept in `ServiceAuthException::$reason`, for server logs only. |
| The scope is checked only after the signature | A bad signature on a missing scope answers 401, not 403, so scopes cannot be probed without a valid key. |
| `X-Student-Ref` is required for `student:self` and refused (400) on every other scope | Keeps delegated student identity and service identity apart (`IDENTITY_MIGRATION_DECISION.md`) |
| Student ref format: 1 to 32 letters, digits or hyphens | The Registrar student-number format is not confirmed yet (DEF-11). This accepts every plausible number and rejects SQL, HTML or path characters. **Tighten it when Registrar confirms the format.** |
| `Idempotency-Key` is required on POST, PUT, PATCH and DELETE | API catalogue, section 1. The idempotency *store* belongs to each owning service and comes with each endpoint. |
| Timestamp window: ±300 seconds | `SECURITY_ARCHITECTURE.md`, section 4 |
| Header names | As documented: `X-Client-Id` carries the **key id**, so a client can hold two keys during rotation (S-4) |

## Tests

`tests/payment-service-identity-regression.php`, run with PHP 8.3.6 CLI in the cloud container. No database is needed.

| Result | Detail |
|---|---|
| **PASS: 110 checks** | Key store: valid config, 8 invalid configs → 503 each, and no secret in any message. Signed GET and POST pass. 16 authentication failures → 401: unknown key, disabled key, timestamp ±301 s, non-numeric timestamp, changed body (amount), changed body (whitespace), changed method, path, query or idempotency key, signature from another key, malformed signature, wrong version, student ref changed after signing, missing signature, no credentials. 6 shape failures → 400. Scope denials → 403. Rotation: second key works, removed key fails. Hygiene: no secret, signature or signed string in any message; `hash_equals` used; the library prints and logs nothing. |
| **Mutation check: 10/10 caught** | Each change below made the test fail. The file was restored after each run. Changes: `==` instead of `hash_equals`; no timestamp window; student ref not signed; body not signed; scope checked before the signature; disabled key accepted; bad config fails open; idempotency not required on POST; secret leaked into the reason; student ref allowed on a service scope. |
| `php -l` | No syntax errors in either file |
| **NOT TESTED** | PHP 8.2 and 8.4. Production PHP is still unknown (Q-11). The code avoids features newer than PHP 8.1, but it was run only on 8.3. |

## Next slices (proposed)

1. Wire the verifier into the first `/internal/v1` endpoint when one is built. The likely first one is `GET /internal/v1/terms/{termId}/published-fee-schedule`, the HTTP form of FS-T11.
2. Per-client and per-student rate limits, using `PaymentRateLimiter`.
3. A replay cache for GET requests, if a security review asks for it. Reads are bounded by the 300-second window.
4. Signed student assertions (S-3 target), once the other department or Core can issue them.
