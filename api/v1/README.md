# External Cross-Group REST API (`/api/v1`)

All external integrations (Student Portal, Registrar, Enrollment, SMS2 Core) enter strictly through [`index.php`](index.php) and are authenticated by `ServiceGatewayMiddleware` (HMAC-SHA256 `S0-7` service identity, sliding-window rate limit, UUID v4 `X-Correlation-Id`, and `Idempotency-Key` on writes).

## Directory Layout

| Path | Owning Domain / Consumer | Endpoints |
|---|---|---|
| `index.php` | Strangler Gateway Front Controller | Routes all `/api/v1/*` traffic through `StranglerGatewayRouter` |
| `controllers/StudentPortalRestController.php` | Student Portal (`student:self` + `X-Student-Ref`) | All `/api/v1/me/payments/*` Phase 1 endpoints + legacy `/me/billing*`, `/me/payments`, `/me/payment-intents*`, `/me/payment-concerns` |
| `controllers/RegistrarRestController.php` | Registrar (`billing:students:read`, `enrollment:events:write`) | `GET /registrar/students/{studentRef}/financial-clearance`, `POST /registrar/students/sync` |
| `controllers/CradRestController.php` | CRAD (`crad:fees:read`, `crad:payments:read`) | `GET /crad/fees`, `GET /crad/students/{student_number}/fees`, `GET /crad/payments/status`, `GET /crad/payments` |
| `controllers/EnrollmentRestController.php` | Enrollment (`enrollment:events:write`) | `POST /enrollment/payment-step-events` |
| `controllers/NotificationsRestController.php` | SMS2 Core (`notifications:read`, closes `V-07`) | `GET /notifications`, `POST /notifications/read` |

---

## HMAC-SHA256 Request Signing (`student:self`)

Configure service keys via `PAYMENT_SERVICE_KEYS` (see [`modules/payment/.env.example`](../../modules/payment/.env.example)). Every request to `/api/v1/me/payments/*` requires:

| Header | Required | Description |
|---|---|---|
| `X-Client-Id` | Yes | Active `key_id` from `PAYMENT_SERVICE_KEYS` (e.g., `student-portal-2026a`) |
| `X-Timestamp` | Yes | Current Unix timestamp in seconds (300s replay window) |
| `X-Correlation-Id` | Yes | Lowercase UUID v4 trace identifier |
| `Idempotency-Key` | Writes (`POST`) | Unique caller-supplied idempotency token for safe retries |
| `X-Student-Ref` | Yes (`student:self`) | Authenticated student's `student_number` (`^S[0-9]{9}$`, e.g., `S230000001` or test `S269990001`; canonical identity — path/body student IDs are never trusted) |
| `X-Signature` | Yes | `v1=<hex_hmac_sha256>` over the 7-line canonical string `PMS-HMAC-v1\nMETHOD\nPATH_WITH_QUERY\nTIMESTAMP\nSHA256(RAW_BODY)\nIDEMPOTENCY_KEY\nSTUDENT_REF` (note: `X-Correlation-Id` is NOT part of the canonical string; `SHA256(RAW_BODY)` is line 5) |

#### PHP Client Signing Example (`ServiceRequestSigner` parity)
```php
$method         = 'GET';
$pathWithQuery  = '/api/v1/me/payments/summary';
$timestamp      = (string) time();
$rawBody        = ''; // JSON body string on POST; empty string on GET
$idempotencyKey = ''; // Required on POST; empty string on GET
$studentRef     = 'S269990001';
$correlationId  = sprintf('%08x-%04x-4%03x-8%03x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0xfff), random_int(0, 0xfff), random_int(0, 0xffffffffffff));

$canonical = implode("\n", [
    'PMS-HMAC-v1',
    strtoupper($method),
    $pathWithQuery,
    $timestamp,
    hash('sha256', $rawBody),
    $idempotencyKey,
    $studentRef,
]);
$signature = 'v1=' . hash_hmac('sha256', $canonical, $serviceKeySecret);

$headers = [
    'X-Client-Id: ' . $serviceKeyId,
    'X-Timestamp: ' . $timestamp,
    'X-Correlation-Id: ' . $correlationId,
    'X-Student-Ref: ' . $studentRef,
    'X-Signature: ' . $signature,
];
if ($idempotencyKey !== '') {
    $headers[] = 'Idempotency-Key: ' . $idempotencyKey;
}
```

All `/api/v1/me/*` responses return `Cache-Control: no-store` and enforce strict student ownership (`404` on cross-student resource access).

---

## Student Portal Payment API (`/api/v1/me/payments/*`)

| # | Method & Path | Purpose | Notes |
|---|---|---|---|
| 1 | `GET /api/v1/me/payments/summary` | Multi-term authoritative account summary (`StudentBalanceReadModelService`), separate `student_credit`, enabled `available_channels` + convenience fees, `active_environment`, unexpired `pending_intents` | Optional `?as_of=YYYY-MM-DD[ HH:MM:SS]` (Asia/Manila; malformed returns `422 AS_OF_DATE_INVALID`) |
| 2 | `GET /api/v1/me/payments/soa/{billingId}` | Authoritative Statement of Account (OR-03 DEBIT/CREDIT, allocation reversals, G-3 credits) + official verified payments | Strict ownership (`404 BILLING_NOT_FOUND`); optional `?as_of=` |
| 3 | `GET /api/v1/me/payments/history` | Official verified payments (`PaymentReportingScope::officialCondition`, zero sandbox `test` Verified leak) + active-env non-Verified attempts + completed `school_sales[]` net of executed OR-04 reversals | Exact decimal centavo strings (zero floats) |
| 4 | `GET /api/v1/me/payments/receipt/{type}/{id}` | Structured receipt for `type` in `payment` or `cash_sale` (includes allocations / OR-04 refund disclosures & `reprint_count`) | `400 INVALID_RECEIPT_TYPE` on unsupported type; `404 RECEIPT_NOT_FOUND` on foreign or test-mode payment |
| 5 | `POST /api/v1/me/payments/checkout` | Production PayMongo checkout (`qrph`, `gcash`, `maya`, `card`) validated by OR-03/G-3 `PaymentValidationService` with two-phase `Pending` reservation & `STUDENT_PORTAL_URL`-allowlisted redirects | Returns `201` on creation (`qr_image` / `checkout_url`), `409 PENDING_PAYMENT_EXISTS` on concurrent target, `409 IDEMPOTENCY_CONFLICT` if the same `Idempotency-Key` is reused with different parameters, `502 PAYMENT_PROVIDER_UNAVAILABLE` on provider failure. **Idempotent replay note:** exact-match replays (`200`, `idempotent_replay: true`) return the persisted payment state with `qr_image: null` and `checkout_url: null` because transient gateway QR/checkout payloads are not stored in the database |
| 6 | `GET /api/v1/me/payments/checkout/{ref}/status` | Live checkout status with automatic `MARK_EXPIRED_IF_DUE` sweep for overdue `Pending` attempts | Strict ownership (`404 PAYMENT_INTENT_NOT_FOUND`) |
| 7 | `POST /api/v1/me/payments/checkout/{ref}/cancel` | Transitions a `Pending` checkout attempt to `Cancelled` (`MARK_CANCELLED`) | `409` if already `Verified`; `404` on cross-student ref |
| 8 | `GET /api/v1/me/payments/concerns` | Lists student's Phase 3B payment concerns (`workflow_status`, `can_reply`, `ocr_status`, `aub_reference`, `updated_at`) | Scoped strictly to `X-Student-Ref` |
| 9 | `GET /api/v1/me/payments/concerns/{concernId}` | Full student-safe concern detail, `latest_officer_request`, safe receipt metadata (zero raw storage path leak), and student-visible timeline | Strict ownership (`404 CONCERN_NOT_FOUND`) |
| 10 | `POST /api/v1/me/payments/concerns` | Submits a Phase 3B concern via `PaymentConcernWorkflowService::submitConcern()` with optional base64 `receipt_attachment` (`ocr_status = 'Not Scanned'`, Manual Scan Only) | Idempotent on `Idempotency-Key` (`200 idempotent_replay: true` on exact retry, `409 IDEMPOTENCY_CONFLICT` on mismatched payload); see **Receipt Attachment Policy** below |
| 11 | `POST /api/v1/me/payments/concerns/{concernId}/reply` | Submits student response when concern is in `Waiting for Student` status (with optional replacement receipt) | Idempotent on `Idempotency-Key` (`200 idempotent_replay: true` on exact retry, `409 IDEMPOTENCY_CONFLICT` on mismatched payload); `409` if not in `Waiting for Student`; `404` on cross-student ID |

### Receipt Attachment Policy (`POST /concerns` & `POST /concerns/{id}/reply`)
- Stored via `PrivateReceiptStorageService::storeBytes()` in private database-backed receipt storage (`db-receipt:...`, never publicly exposed).
- **Image-only formats:** `image/jpeg`, `image/png`, `image/webp` verified by server-side `finfo` magic bytes (non-images such as HTML or PDF are rejected with `422 UNSUPPORTED_RECEIPT_TYPE`).
- **Maximum size:** **5 MB** (`5,242,880` raw bytes; oversized payloads return `422 RECEIPT_TOO_LARGE`).

---

## Outbound Student Portal Webhooks (`khnny/sms2-student-portal/webhook.php`)

When `STUDENT_PORTAL_WEBHOOK_URL` and `STUDENT_PORTAL_WEBHOOK_SECRET` are configured, `StudentPortalWebhookService` dispatches non-fatal signed HTTPS POST webhooks on student-facing financial events (and cleanly no-ops when unset):

### Webhook Headers & Signature Formula
```http
POST /webhook.php HTTP/1.1
Content-Type: application/json; charset=utf-8
X-SMS2-Timestamp: 1797762000
X-SMS2-Signature: sha256=<hex(HMAC-SHA256(timestamp + "." + rawBody, STUDENT_PORTAL_WEBHOOK_SECRET))>
```

#### PHP Verification Example (`webhook.php`)
```php
$rawBody   = (string) file_get_contents('php://input');
$timestamp = (string) ($_SERVER['HTTP_X_SMS2_TIMESTAMP'] ?? '');
$signature = (string) ($_SERVER['HTTP_X_SMS2_SIGNATURE'] ?? '');
$secret    = (string) getenv('STUDENT_PORTAL_WEBHOOK_SECRET');

$valid = ctype_digit($timestamp)
    && abs(time() - (int) $timestamp) <= 300
    && hash_equals('sha256=' . hash_hmac('sha256', $timestamp . '.' . $rawBody, $secret), $signature);
```

### Automatic Billing Email Configuration
New and mid-term billing notifications also send HTML + plain-text emails via `includes/mail.php` (`smsSendMail()`) when SMTP is configured through `SMS2_SMTP_HOST` / `SMS2_SMTP_PORT` / `SMS2_SMTP_ENCRYPTION` / `SMS2_SMTP_USERNAME` / `SMS2_SMTP_PASSWORD` / `SMS2_MAIL_FROM_EMAIL` environment variables or the Core DB `system_settings` table (`smtp_host`, etc.). Email delivery cleanly no-ops when SMTP is unconfigured. Bulk Ready-to-Bill runs exceeding `3` students (`StudentBillingNotifier::MAX_SYNC_BULK_STUDENTS`) write in-app bells immediately and spill outbound webhooks/emails over to `service_event_outbox` for asynchronous delivery with retry backoff.

### Webhook Payload Schema
```json
{
  "id": "550e8400-e29b-41d4-a716-446655440000",
  "type": "payment.billing_posted",
  "subjects": {
    "student_ids": ["S202600001"]
  },
  "data": {
    "message": "New mid-term fee (Mid-Term Lab Kit Fee) of ₱750.00 was added for 2026-2027 1st. Updated remaining balance: ₱3,250.00.",
    "billing_id": 42,
    "term": "2026-2027 1st",
    "added_amount": "750.00",
    "remaining_balance": "3250.00",
    "is_mid_term": true,
    "fee_names": ["Mid-Term Lab Kit Fee"]
  }
}
```

### Emitted Event Types
| Event Type | Trigger |
|---|---|
| `payment.billing_posted` | Initial enrollment billing or mid-term fee append (`published-schedule-billing.php`, `ready-to-bill.php`, `OutboxDispatcher`, `ManagedBillingNotificationDispatcher`) |
| `payment.verified` | Official verified payment posted (`PaymentNotificationService::notifyVerifiedPayment` & `OutboxDispatcher`) |
| `payment.concern_updated` | Accounting Officer updates concern (`request_information`, `resolve`, `reject`, `reopen`) |
| `payment.credit_updated` | Approved Student Credit application posted or cash refund executed (`student-credit-requests.php`) |

---

## CRAD Read-Only REST API (`/api/v1/crad/*`)

Authenticated via `PMS-HMAC-v1` (service key holding `crad:fees:read` and/or `crad:payments:read` — `X-Student-Ref` is NOT sent on CRAD service routes). All responses set `Cache-Control: no-store` and strictly exclude non-CRAD tuition, miscellaneous, and school sales records.

| # | Method & Path | Scope | Purpose |
|---|---|---|---|
| 1 | `GET /api/v1/crad/fees` | `crad:fees:read` | Official active CRAD fee catalog (`CRAD-RES1`, `CRAD-RES2`, etc.) with exact decimal & centavo amounts |
| 2 | `GET /api/v1/crad/students/{student_number}/fees` | `crad:fees:read` | Main Step 9 clearance endpoint (`^S[0-9]{9}$`, e.g. `S269990001`). `crad_cleared` is `true` ONLY when `remaining_balance === "0.00"` AND `payment_status` is `Paid` or `Verified` |
| 3 | `GET /api/v1/crad/payments/status` | `crad:payments:read` | Targeted lookup by `student_number`, `assessment_id`, `reference_number`, `receipt_number`, or `transaction_id` (CRAD-allocated payments only) |
| 4 | `GET /api/v1/crad/payments` | `crad:payments:read` | Paginated incremental CRAD payment feed (`?updated_since=ISO8601&limit=100&cursor=0`) |

See [`docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md`](../../docs/api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md) for signing examples, curl commands, and additional cross-group schemas.
