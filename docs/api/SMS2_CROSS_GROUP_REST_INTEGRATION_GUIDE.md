# SMS2 Payment Management System — Cross-Group REST Integration Handoff Guide

**Version:** 1.1  
**Date:** 2027-01-01  
**Target Consumers:** Student Portal, CRAD Management System, Registrar, Enrollment, SMS2 Core  
**API Prefix:** `/api/v1` (external cross-group consumers) and `/internal/v1` (Payment Management internal services)  
**Authentication Standard:** `S0-7` HMAC-SHA256 Signed Requests (`PMS-HMAC-v1`)  
**Rate Limits (`ServiceGatewayMiddleware`):** **300 req/min per client key** (and **60 req/min per student** on `student:self` routes)

---

## 1. Authentication & Signing Protocol (`PMS-HMAC-v1`)

Every request to `/api/v1` and `/internal/v1` must be signed using a per-client HMAC-SHA256 key configured in the Payment Management System's `PAYMENT_SERVICE_KEYS` secret environment variable.

### Required HTTP Headers

| Header | Required On | Format / Rules |
|---|---|---|
| `X-Client-Id` | All requests | Key ID assigned to your consumer team (e.g., `portal-2026a`, `crad-stg-2026a`, `registrar-2026a`, `enrollment-2026a`, `core-2026a`). Supports two simultaneous active keys per client for zero-downtime key rotation (`S-4`). |
| `X-Timestamp` | All requests | Current Unix timestamp in seconds (must be within **±300 seconds** of server UTC time). |
| `X-Correlation-Id` | All requests | RFC 4122 **UUID v4** (echoed back in the response header & JSON envelope for distributed tracing). |
| `X-Signature` | All requests | `v1=<64-char lowercase hex HMAC-SHA256>` computed over the canonical string below. |
| `Idempotency-Key` | `POST`, `PUT`, `PATCH`, `DELETE` | 1–128 characters (`[A-Za-z0-9._:-]`). Safely retries writes without duplicating payments, intents, or events. Omit (sign as empty string `""`) on `GET`. |
| `X-Student-Ref` | `student:self` routes ONLY (`/api/v1/me/...`) | Canonical Student Number (`^S[0-9]{9}$`, e.g., `S230000001`, test `S269990001`, normalized via `strtoupper(trim(...))`). **Never** send internal `student_id`. Refused (`400 STUDENT_REF_NOT_ALLOWED`) on non-student routes (including `/api/v1/crad/*`). |

### Canonical String Construction

Join exactly **7 lines** with Unix line feed (`\n`, ASCII `0x0A`):

```text
PMS-HMAC-v1
<UPPERCASE_HTTP_METHOD>
<REQUEST_PATH_WITH_RAW_QUERY_STRING>
<X-Timestamp>
<LOWERCASE_HEX_SHA256_OF_RAW_REQUEST_BODY>
<Idempotency-Key_OR_EMPTY_STRING>
<X-Student-Ref_OR_EMPTY_STRING>
```

> **Important:**
> - `<REQUEST_PATH_WITH_RAW_QUERY_STRING>` must match the exact request target starting with `/` (e.g., `/api/v1/me/billing?as_of=2026-12-20`). Do not reorder or re-encode query parameters after signing.
> - On `GET` requests with an empty body, `<LOWERCASE_HEX_SHA256_OF_RAW_REQUEST_BODY>` is `sha256("")` = `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`.
> - Monetary values are always exact DECIMAL strings (e.g., `"1500.00"`) and/or integer centavos (`150000`) — never floating-point approximations.

---

## 2. Signing Code Examples

### cURL (Bash)

```bash
KEY_ID="portal-2026a"
SECRET="replace-with-at-least-32-character-shared-secret"
METHOD="GET"
TARGET="/api/v1/me/billing"
TS=$(date +%s)
CORR="11111111-2222-4333-8444-555555555555"
STUDENT_REF="2026-000123"
BODY=""
BODY_HASH=$(printf "%s" "$BODY" | sha256sum | awk '{print $1}')
CANONICAL=$(printf "PMS-HMAC-v1\n%s\n%s\n%s\n%s\n\n%s" "$METHOD" "$TARGET" "$TS" "$BODY_HASH" "$STUDENT_REF")
SIG="v1=$(printf "%s" "$CANONICAL" | openssl dgst -sha256 -hmac "$SECRET" -hex | awk '{print $NF}')"

curl -sS "https://<payment-host>${TARGET}" \
  -H "X-Client-Id: ${KEY_ID}" \
  -H "X-Timestamp: ${TS}" \
  -H "X-Correlation-Id: ${CORR}" \
  -H "X-Student-Ref: ${STUDENT_REF}" \
  -H "X-Signature: ${SIG}"
```

### Node.js / TypeScript

```javascript
const crypto = require('crypto');

function signSms2Request({ keyId, secret, method, pathWithQuery, rawBody = '', idempotencyKey = '', studentRef = '' }) {
  const timestamp = String(Math.floor(Date.now() / 1000));
  const correlationId = crypto.randomUUID();
  const bodyHash = crypto.createHash('sha256').update(rawBody, 'utf8').digest('hex');
  const canonical = [
    'PMS-HMAC-v1',
    method.toUpperCase(),
    pathWithQuery,
    timestamp,
    bodyHash,
    idempotencyKey,
    studentRef,
  ].join('\n');
  const signature = 'v1=' + crypto.createHmac('sha256', secret).update(canonical, 'utf8').digest('hex');

  const headers = {
    'X-Client-Id': keyId,
    'X-Timestamp': timestamp,
    'X-Correlation-Id': correlationId,
    'X-Signature': signature,
  };
  if (idempotencyKey) headers['Idempotency-Key'] = idempotencyKey;
  if (studentRef) headers['X-Student-Ref'] = studentRef;
  if (rawBody) headers['Content-Type'] = 'application/json';
  return headers;
}
```

### PHP

```php
$ts = (string) time();
$bodyHash = hash('sha256', $rawBody);
$canonical = implode("\n", ['PMS-HMAC-v1', strtoupper($method), $pathWithQuery, $ts, $bodyHash, $idempotencyKey, $studentRef]);
$signature = 'v1=' . hash_hmac('sha256', $canonical, $secret);
```

### Python

```python
import hashlib, hmac, time, uuid

def sign_sms2_request(key_id, secret, method, path_with_query, raw_body="", idempotency_key="", student_ref=""):
    ts = str(int(time.time()))
    body_hash = hashlib.sha256(raw_body.encode("utf-8")).hexdigest()
    canonical = "\n".join([
        "PMS-HMAC-v1", method.upper(), path_with_query, ts, body_hash, idempotency_key, student_ref
    ])
    sig = "v1=" + hmac.new(secret.encode("utf-8"), canonical.encode("utf-8"), hashlib.sha256).hexdigest()
    headers = {
        "X-Client-Id": key_id,
        "X-Timestamp": ts,
        "X-Correlation-Id": str(uuid.uuid4()),
        "X-Signature": sig,
    }
    if idempotency_key:
        headers["Idempotency-Key"] = idempotency_key
    if student_ref:
        headers["X-Student-Ref"] = student_ref
    return headers
```

---

## 3. External Endpoint Reference (`/api/v1`)

### A. Student Portal (`scope: student:self`, requires `X-Student-Ref`)

| Method & Path | Description | Request Body / Query | Success Response |
|---|---|---|---|
| `GET /api/v1/me/billing` | Multi-term student billing & exact-centavo balance summary (`StudentCredit` separated from outstanding balances). | Optional `?as_of=YYYY-MM-DD HH:MM:SS` (`Asia/Manila`) | `200 { ok: true, data: { student_number, full_name, account_summary } }` |
| `GET /api/v1/me/billing/{termId}/soa` | Statement of Account for a specific academic term (items, OR-03 adjustments, allocations, balance). | Path `{termId}` | `200 { ok: true, data: { student_number, academic_term_id, soa } }` |
| `GET /api/v1/me/payments` | Student's verified and pending payment history. | None | `200 { ok: true, data: { student_number, payments: [...] } }` |
| `POST /api/v1/me/payment-intents` | Idempotently creates a pending online payment intent. Requires `Idempotency-Key`. | `{ billing_id, amount: "1500.00", payment_channel: "QRPh", allocation_context: "ENROLLMENT_PRIORITY" }` | `201` (new) / `200` (replay) `{ ok: true, data: { idempotent_replay, intent } }` |
| `POST /api/v1/me/payment-intents/{ref}/cancel` | Cancels a student's `Pending` intent via `InProcessPaymentLedger`. Requires `Idempotency-Key`. | `{}` | `200 { ok: true, data: { reference_number, payment_status: "Cancelled" } }` |
| `POST /api/v1/me/payment-intents/{ref}/resume` | Checks and returns resumable `Pending` intent metadata. Requires `Idempotency-Key`. | `{}` | `200 { ok: true, data: { resumable: true, intent } }` |
| `GET /api/v1/me/payment-concerns` | Lists student's submitted Payment Concerns and current workflow statuses. | None | `200 { ok: true, data: { student_number, concerns: [...] } }` |
| `POST /api/v1/me/payment-concerns` | Submits a Payment Concern (7 categories, Manual Scan Only OCR, auto-assignment, Allow+Flag duplicate HelloMoney ref). Requires `Idempotency-Key`. | `{ concern_category, hellomoney_reference, aub_reference?, payment_date, claimed_amount, description, receipt_path? }` | `201 { ok: true, data: { concern_id, workflow_status, ocr_status: "Not Scanned", ... } }` |

### B. Registrar Integration

| Method & Path | Required Scope | Description |
|---|---|---|
| `GET /api/v1/registrar/students/{studentRef}/financial-clearance` | `billing:students:read` | Returns exact-centavo consolidated outstanding balance, `financially_cleared` boolean, and separate `available_student_credit`. |
| `POST /api/v1/registrar/students/sync` | `enrollment:events:write` | Idempotently creates or updates canonical student profile (`student_number`, `full_name`, `program_code`, `year_level`, `enrollment_status`). |

### C. Enrollment Integration

| Method & Path | Required Scope | Description |
|---|---|---|
| `POST /api/v1/enrollment/payment-step-events` | `enrollment:events:write` | Idempotent intake for enrollment payment-step events (`student_number`, `academic_year`, `semester`, `event_type`). Persists durably into `service_event_outbox` keyed by `enrollment:{Idempotency-Key}`. |

### D. SMS2 Core Notifications (Closes `V-07`)

| Method & Path | Required Scope | Description |
|---|---|---|
| `GET /api/v1/notifications?user_id={id}&unread_only=1` | `notifications:read` | Fetches user payment/billing/bank-match notifications over REST (eliminates direct Core → Payment DB SQL access). |
| `POST /api/v1/notifications/read` | `notifications:read` | Marks one (`event_key`) or all unread notifications read for `user_id`. Requires `Idempotency-Key`. |

### E. CRAD Management System Read-Only Integration (`/api/v1/crad/*`)

> **Important:** Do **NOT** send `X-Student-Ref` on `/api/v1/crad/*` routes (sign line 7 of the canonical string as `""`). All responses include `Cache-Control: no-store`, return strictly CRAD-scoped fees/payments (zero Tuition/Misc/School Sales leakage), and enforce the 3-part clearance gate (`crad_cleared === true` AND `remaining_balance === "0.00"` AND `payment_status` in `["Paid", "Verified"]`). See [`sms2-pms-openapi-v1.yaml`](sms2-pms-openapi-v1.yaml), [`sms2-pms-postman-collection.json`](sms2-pms-postman-collection.json), and [`PMS_CRAD_TECHNICAL_PREPARATION_AND_ONBOARDING_v1.1.md`](PMS_CRAD_TECHNICAL_PREPARATION_AND_ONBOARDING_v1.1.md).

| Method & Path | Required Scope | Description |
|---|---|---|
| `GET /api/v1/crad/fees` | `crad:fees:read` | Official active CRAD fee catalog (`CRAD-RES1`, `CRAD-RES2`, etc.). Optional filters: `academic_year`, `semester`, `program_code`, `fee_code`. |
| `GET /api/v1/crad/students/{student_number}/fees` | `crad:fees:read` | Main Step 9 clearance endpoint (`^S[0-9]{9}$`, e.g., `S269990001`). Returns CRAD-only assessments, exact centavos, `crad_cleared`, `all_crad_fees_cleared`, and `payment_instructions`. |
| `GET /api/v1/crad/payments/status` | `crad:payments:read` | Targeted CRAD payment verification (requires at least one of `student_number`, `assessment_id`, `reference_number`, `receipt_number`, or `transaction_id`). Includes `payment_date`, `confirmation_number`, `receipt_number`, and `allow_crad_progress`. |
| `GET /api/v1/crad/payments` | `crad:payments:read` | Incremental cursor-paginated reconciliation feed (`?updated_since=ISO8601&student_number=&limit=100&cursor=0`) with `recommended_next_poll_seconds: 300`. |

---

## 4. Internal Service Contracts (`/internal/v1`)

| Method & Path | Required Scope | In-Process PHP Interface Mirrored |
|---|---|---|
| `GET /internal/v1/terms/{termId}/published-fee-schedule` | `fee-catalogue:read` | `PublishedFeeScheduleReader::publishedSchedule($termId)` (`HttpPublishedFeeScheduleReader`) |
| `GET /internal/v1/fee-policy` | `fee-catalogue:fee-policy:read` | `ServiceSettingsRepository(OWNER_FEE_POLICY)` |
| `GET /internal/v1/school-sales/catalog` | `fee-catalogue:school-sales:read` | Active School Sales catalog items & variants |
| `GET /internal/v1/billing/term-activity?ay_code=&semester=` | `billing:term-activity:read` | `TermActivityReader::hasFinancialActivity(...)` (`HttpTermActivityReader`) |
| `GET /internal/v1/billing/students/{studentRef}/balance` | `billing:balance:read` | `StudentBalanceReadModelService::studentAccountSummary(...)` |
| `POST /internal/v1/ledger/close-blockers` | `ledger:close-blockers:read` | `TermCloseBlockerReader::closeBlockers($term)` (`HttpTermCloseBlockerReader`) |
| `POST /internal/v1/ledger/pending-status` | `ledger:pending-status:write` | `InProcessPaymentLedger::changePendingStatus(...)` |
| `GET /internal/v1/ledger/posted-payments/{paymentId}` | `ledger:posted-payments:read` | Verified payment + allocations read |

---

## 5. Standard Error Envelope & HTTP Status Codes

Every error response returns JSON with `ok: false`, a stable `error` code, a user-safe `message`, and `correlation_id`:

```json
{
  "ok": false,
  "error": "SERVICE_AUTH_FAILED",
  "message": "Service authentication failed.",
  "correlation_id": "11111111-2222-4333-8444-555555555555"
}
```

| HTTP Status | Error Codes | Meaning |
|---|---|---|
| `400` | `INVALID_CORRELATION_ID`, `IDEMPOTENCY_KEY_REQUIRED`, `STUDENT_REF_REQUIRED`, `STUDENT_REF_NOT_ALLOWED`, `INVALID_JSON` | Malformed request shape or headers. |
| `401` | `SERVICE_AUTH_REQUIRED`, `SERVICE_AUTH_FAILED` | Missing, expired (±300s), disabled, or invalid HMAC signature. |
| `403` | `SCOPE_NOT_GRANTED` | Valid key, but missing required scope for the endpoint. |
| `404` | `ROUTE_NOT_FOUND`, `STUDENT_NOT_FOUND`, `BILLING_NOT_FOUND`, `TERM_NOT_FOUND` | Resource does not exist. |
| `409` | `PAYMENT_INTENT_NOT_RESUMABLE`, `IDEMPOTENCY_CONFLICT` | State conflict or incompatible idempotent replay. |
| `422` | `INVALID_AMOUNT`, `AMOUNT_EXCEEDS_BALANCE`, `INVALID_CATEGORY` | Business rule validation error. |
| `429` | `RATE_LIMIT_EXCEEDED` | Client or student sliding-window rate limit exceeded. |
| `503` | `SERVICE_AUTH_UNAVAILABLE` | Key store configuration error (fail-closed). |

---

## 6. Key Provisioning & Rotation Checklist (`PAYMENT_SERVICE_KEYS`)

Configure `PAYMENT_SERVICE_KEYS` as a HostForge secret environment variable (minimum 32-character high-entropy secret per key; rotate at least every 180 days):

```json
{
  "keys": [
    {
      "key_id": "portal-2026a",
      "client": "student-portal",
      "secret": "REPLACE_WITH_32_PLUS_CHAR_RANDOM_SECRET_PORTAL",
      "scopes": ["student:self"],
      "status": "active"
    },
    {
      "key_id": "crad-stg-2026a",
      "client": "crad-service",
      "secret": "REPLACE_WITH_64_HEX_RANDOM_SECRET_CRAD",
      "scopes": ["crad:fees:read", "crad:payments:read"],
      "status": "active"
    },
    {
      "key_id": "registrar-2026a",
      "client": "registrar",
      "secret": "REPLACE_WITH_32_PLUS_CHAR_RANDOM_SECRET_REGISTRAR",
      "scopes": ["billing:students:read", "enrollment:events:write"],
      "status": "active"
    },
    {
      "key_id": "enrollment-2026a",
      "client": "enrollment",
      "secret": "REPLACE_WITH_32_PLUS_CHAR_RANDOM_SECRET_ENROLLMENT",
      "scopes": ["enrollment:events:write"],
      "status": "active"
    },
    {
      "key_id": "core-2026a",
      "client": "sms2-core",
      "secret": "REPLACE_WITH_32_PLUS_CHAR_RANDOM_SECRET_CORE",
      "scopes": ["notifications:read"],
      "status": "active"
    }
  ]
}
```
