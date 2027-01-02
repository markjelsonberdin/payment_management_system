# PMS ↔ CRAD Management System Integration — Technical Preparation & Onboarding Pack (v1.1)

**Prepared by:** SMS2 Payment Management System (PMS) Technical Team (Bestlink College of the Philippines)  
**Target Team:** CRAD Management System Development Team  
**Document Version:** 1.1 (Supersedes Dec 22, 2026 Response v1.0)  
**Date:** 2027-01-01  
**Integration Model:** Read-Only REST API (`PMS-HMAC-v1`, Pull / Polling + Incremental Reconciliation v1)  
**Status:** **Endpoints Live-Ready on PMS `main`** — Ready for Stage 2 Staging Sandbox (`payment-staging`) Onboarding

---

## 1. Summary of v1.1 Updates vs. Dec 22, 2026 Response v1.0

This v1.1 update incorporates every requirement from CRAD's follow-up reply (`reply-to-pms-team.txt`) and reconciles all implementation details with the live `SMS2_system` codebase (`CradRestController.php` + `ServiceGatewayMiddleware.php`):

| Area | v1.0 Baseline (Dec 22, 2026) | Confirmed v1.1 Reality (Live in PMS) |
|---|---|---|
| **Canonical Student ID Format** | `2026-CRAD-0001` .. `2026-CRAD-0005` | **`^S[0-9]{9}$`** (uppercase `S` + 9 digits, e.g., **`S269990001`** .. **`S269990005`**, plus Step 9 group IDs once shared). Normalized server-side via `strtoupper(trim(...))`. |
| **CRAD Fee Codes & Behavior** | Example codes (`CRAD-RES1`..`RES3`) | Confirmed **`CRAD-RES1`** (Research 1) and **`CRAD-RES2`** (Research 2), governed by `CRAD_FEE_CODE_PREFIXES="CRAD-,RES-"`. **Mandatory `One-Time` behavior** on both fees in PMS Fee Setup (enforced by `one_time_fee_ledger` UNIQUE lock so a cleared student/group is never re-billed or re-locked in a later semester). |
| **Client Rate Limit** | `60 req/min` | **`300 req/min` per client key** (`ServiceGatewayMiddleware.php`). Recommended background sync remains every 5–15 min (`recommended_next_poll_seconds: 300`). |
| **Student Payment URL** | `payment.bestlinksms2portal.com/login/login.php` | **`https://student.bestlinksms2portal.com/payment/index.php`** (Student Portal SOA page; matches PR #45). |
| **Transaction Fields (Section 9)** | Listed `payment_date` & `confirmation_number` | Confirmed live in `GET /api/v1/crad/payments/status` and `GET /api/v1/crad/payments` (`payment_date` in ISO 8601 `+08:00`; `confirmation_number` = `payment_intent_id` when applicable, else `reference_number`). |
| **Outbound Webhooks to CRAD** | N/A in v1 | **Confirmed N/A in v1** (Pull-First REST Polling via `/students/{student_number}/fees` + `/payments?updated_since=...`; Student Portal remains the only outbound webhook consumer). |
| **Section 12 Artifacts** | Marked `"Included in Sprint"` | **Delivered in Repo:** [`sms2-pms-openapi-v1.yaml`](sms2-pms-openapi-v1.yaml), [`sms2-pms-postman-collection.json`](sms2-pms-postman-collection.json), [`SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md`](SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md) (v1.1), [`scripts/seed-crad-sandbox-scenarios.php`](../../scripts/seed-crad-sandbox-scenarios.php), and [`scripts/verify-crad-integration.php`](../../scripts/verify-crad-integration.php). |

---

## 2. Environments, Base URLs & Credentials

| Environment | Base URL | Key ID | PayMongo Mode | Purpose |
|---|---|---|---|---|
| **Staging Sandbox (`payment-staging`)** | `https://payment-staging-payment-bestlinksms2portal-com.hostforgeplatforms.com/api/v1` | `crad-stg-2026a` | `test` | Stage 2 integration testing & UAT (`S269990001`–`S269990005` + Step 9 test group) |
| **Production** | `https://payment.bestlinksms2portal.com/api/v1` | `crad-prod-2026a` | `live` | Stage 3 production cutover (issued **only** after Stage 2 UAT sign-off) |

> **Security Rule:** Staging (`crad-stg-2026a`) and Production (`crad-prod-2026a`) MUST use **different 64-hex (256-bit) secrets**, delivered **out-of-band** (never committed to Git, docs, or unencrypted group chats).

---

## 3. Confirmed Endpoints & 3-Part Clearance Gate

All 4 endpoints are **read-only `GET`** routes returning `application/json; charset=utf-8` with `Cache-Control: no-store`.

| # | Method & Path | Required Scope | Purpose |
|---|---|---|---|
| 1 | `GET /api/v1/crad/fees` | `crad:fees:read` | Active CRAD fee catalog (`CRAD-RES1`, `CRAD-RES2`). Cacheable up to 1 hour. |
| 2 | `GET /api/v1/crad/students/{student_number}/fees` | `crad:fees:read` | Main Step 9 clearance endpoint (`^S[0-9]{9}$`). Query live before unlocking progress. |
| 3 | `GET /api/v1/crad/payments/status` | `crad:payments:read` | Targeted lookup by `student_number`, `assessment_id`, `reference_number`, `receipt_number`, or `transaction_id`. |
| 4 | `GET /api/v1/crad/payments` | `crad:payments:read` | Incremental cursor-paginated feed (`?updated_since=ISO8601&limit=100&cursor=0`). |

### Mandatory 3-Part Clearance Rule (Step 9)
A CRAD fee item is cleared **ONLY** when **all three** hold simultaneously:
1. `crad_cleared === true` (and alias `cleared === true`)
2. `remaining_balance === "0.00"` (exact string comparison; `remaining_balance_centavos === 0`)
3. `payment_status` is `"Paid"` or `"Verified"`

For multi-student research groups, **every group member** must satisfy all 3 conditions for the required fee (`CRAD-RES1` / `CRAD-RES2`).

---

## 4. Mock-Client Protocol Handshake Checklist (For CRAD Team)

Because CRAD's PMS client was previously tested only against a mock PMS, complete this **2-minute deterministic verification** before switching on `payment-staging`:

### 4.1 Deterministic `PMS-HMAC-v1` Test Vector
Compute the signature in CRAD's client using these exact synthetic inputs (never use this secret in Staging/Prod):

- **Secret:** `test-crad-hmac-secret-vector-32ch`
- **Method:** `GET`
- **Path with Raw Query:** `/api/v1/crad/students/S269990001/fees?fee_code=CRAD-RES1`
- **`X-Timestamp`:** `1798700000`
- **Raw Body:** `""` → **Line 5 (`SHA256("")`):** `e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855`
- **Line 6 (`Idempotency-Key`):** `""` (empty on `GET`)
- **Line 7 (`X-Student-Ref`):** `""` (MUST be empty on `/api/v1/crad/*` — do NOT send `X-Student-Ref` header)

**7-Line Canonical String (joined by `\n`, ASCII `0x0A`):**
```text
PMS-HMAC-v1
GET
/api/v1/crad/students/S269990001/fees?fee_code=CRAD-RES1
1798700000
e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855


```

**Expected `X-Signature` Header Value:**
```text
v1=45d244033b7f23704ea323bc20971fcb8f94cb6e7cc151e61e8c849a457ee58e
```

### 4.2 Mock-to-Live Compatibility Checklist
- [ ] **Auth Header Names:** CRAD sends `X-Client-Id`, `X-Timestamp`, `X-Correlation-Id` (lowercase UUID v4), and `X-Signature` (`v1=...`), and **omits** `X-Student-Ref` on all `/api/v1/crad/*` requests.
- [ ] **Clock Sync:** CRAD server clock is NTP-synced within `±300 seconds` of UTC.
- [ ] **Response Envelope:** CRAD parses `{ "ok": true, "correlation_id": "...", "data": { ... } }` (errors return `{ "ok": false, "error": "CODE", "message": "...", "correlation_id": "..." }`).
- [ ] **Fee List Key:** `GET /api/v1/crad/students/{student_number}/fees` returns both `data.assessments[]` and identical mirror `data.fees[]`, with both `crad_cleared` and `cleared` booleans on every item.
- [ ] **Exact Money Strings:** CRAD reads `amount_due`, `amount_paid`, `remaining_balance`, `crad_amount` as strings (or `*_centavos` integers) — never relying on float equality.
- [ ] **Empty Assessments:** `200 OK` with `assessments: []` and `all_crad_fees_cleared: false` is treated as **not cleared** (never auto-cleared).

---

## 5. HostForge Provisioning & Operations Runbook (For PMS Team)

### Step A — Generate High-Entropy Secrets (Run Locally, Never Commit)
```bash
# Staging secret (64 hex chars = 256-bit)
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"

# Production secret (generate a SECOND independent secret for post-UAT cutover)
php -r "echo bin2hex(random_bytes(32)) . PHP_EOL;"
```

### Step B — Merge CRAD Key into HostForge `PAYMENT_SERVICE_KEYS`
> **CRITICAL:** `EnvServiceKeyStore` fails closed (`503 SERVICE_AUTH_UNAVAILABLE`) if `PAYMENT_SERVICE_KEYS` JSON is malformed, has duplicate `key_id`s, unknown scopes, or secrets `< 32` characters. **Always preserve existing active keys** (such as `student-portal-2026a`) when adding CRAD!

```json
{
  "keys": [
    {
      "key_id": "student-portal-2026a",
      "client": "student-portal",
      "secret": "<EXISTING_STUDENT_PORTAL_SECRET>",
      "scopes": ["student:self"],
      "status": "active"
    },
    {
      "key_id": "crad-stg-2026a",
      "client": "crad-service",
      "secret": "<NEW_64_HEX_CRAD_STAGING_SECRET>",
      "scopes": ["crad:fees:read", "crad:payments:read"],
      "status": "active"
    }
  ]
}
```
Also confirm `CRAD_FEE_CODE_PREFIXES="CRAD-,RES-"` and `STUDENT_PORTAL_URL="https://student.bestlinksms2portal.com"` are set in HostForge environment variables, then redeploy `payment-staging`.

### Step C — Seed Staging Sandbox Scenarios (`S269990001`–`S269990005` + Step 9 Group)
On `payment-staging` only (never live production):
```bash
# Seed canonical 5 scenarios (CRAD-RES1, CRAD-RES2, S269990001..S269990005 + non-CRAD Tuition privacy probe)
php scripts/seed-crad-sandbox-scenarios.php --confirm-sandbox

# Once CRAD sends their Step 9 group student IDs, seed the group in one command:
php scripts/seed-crad-sandbox-scenarios.php --confirm-sandbox --group-ids=S269990011,S269990012,S269990013

# Cleanup synthetic sandbox rows when needed:
php scripts/seed-crad-sandbox-scenarios.php --confirm-sandbox --cleanup
```

### Step D — Run Live HTTPS Pre-Flight Verification Before Handing Keys to CRAD
```powershell
$env:CRAD_VERIFY_BASE_URL = "https://payment-staging-payment-bestlinksms2portal-com.hostforgeplatforms.com/api/v1"
$env:CRAD_VERIFY_KEY_ID   = "crad-stg-2026a"
$env:CRAD_VERIFY_SECRET   = "<CRAD_STAGING_SECRET>"
php scripts/verify-crad-integration.php --student=S269990001
```
Do **not** share Staging credentials with CRAD until `verify-crad-integration.php` prints **ALL CHECKS PASSED (`EXIT=0`)**.

### Step E — Key Rotation & Emergency Revocation (`S-4`)
- **Zero-downtime rotation (every ≤ 180 days):** Add `crad-prod-2026b` (`status: "active"`) alongside `crad-prod-2026a` → CRAD switches to `crad-prod-2026b` → change `crad-prod-2026a` to `"status": "disabled"` (or remove).
- **Emergency revocation:** Set `"status": "disabled"` on the compromised key in `PAYMENT_SERVICE_KEYS` and redeploy immediately (takes effect on next request; all requests with that key immediately receive `401 SERVICE_AUTH_FAILED`).

---

## 6. Stage 2 Staging UAT Scenarios & Stage 3 Production Cutover Gate

| # | Test Account (`^S[0-9]{9}$`) | Fee / State | Expected API Outcome | UAT Pass? |
|---|---|---|---|---|
| 1 | `S269990001` | `CRAD-RES1` (₱1,500.00 Verified `OR-2026-900001`) + Unpaid Tuition (₱5,000.00) | `crad_cleared: true`, `remaining_balance: "0.00"`, `payment_status: "Paid"`, **zero Tuition leaked** | [ ] |
| 2 | `S269990002` | `CRAD-RES1` (₱1,500.00 Unpaid) | `crad_cleared: false`, `remaining_balance: "1500.00"`, `payment_status: "Unpaid"` | [ ] |
| 3 | `S269990003` | `CRAD-RES2` (₱2,000.00 due, ₱500.00 Verified `OR-2026-900003`) | `crad_cleared: false`, `remaining_balance: "1500.00"`, `payment_status: "Partial"` | [ ] |
| 4 | `S269990004` | `CRAD-RES1` with `Expired` & `Cancelled` online attempts | `crad_cleared: false`; `/payments/status` returns `allow_crad_progress: false` | [ ] |
| 5 | `S269990005` | `CRAD-RES1` (₱1,500.00) + approved OR-03 `-₱500.00` CREDIT | `amount_due: "1000.00"`, `adjustments_amount: "-500.00"`, `crad_cleared: false` | [ ] |
| 6 | Step 9 Group IDs | Multi-member group (provided by CRAD) | Step 9 unlocks **only** after every member shows `crad_cleared: true` | [ ] |
| 7 | Incremental Sync | `GET /api/v1/crad/payments?updated_since=...` | Returns deterministic pages, `payment_date` (+08:00), `confirmation_number`, `recommended_next_poll_seconds: 300` | [ ] |
| 8 | Negative Security | Bad sig / `X-Student-Ref` / `S999999999` / empty status query | Returns exact `401` / `400 STUDENT_REF_NOT_ALLOWED` / `404 STUDENT_NOT_FOUND` / `400 INVALID_QUERY` | [ ] |

**Production Cutover Gate (Stage 3):** Issue `crad-prod-2026a` out-of-band **only** after all 8 UAT rows above pass on `payment-staging`, `CRAD-RES1` & `CRAD-RES2` are published in Production Fee Setup by Accounting Admin, and both teams sign Section 7 below.

---

## 7. Contacts & Approval Sign-Off (Sections 15–16)

| Role | Name | Contact Channel (Out-of-Band) | Signature / Date |
|---|---|---|---|
| **PMS Technical Contact / Owner** | Mark Jelson Berdin | *(Provided out-of-band)* | |
| **CRAD Technical Contact** | *(To be filled by CRAD team)* | *(Provided out-of-band)* | |
| **Institutional IT / Data Privacy Officer** | *(If required)* | | |
