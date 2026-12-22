# SMS2 Integration Microservice (Phase 6)

Standalone PHP 8.4 microservice owning external integration boundaries with zero hardcoded secrets and zero direct `payments` table writes (`V-01` clean):
- **PayMongo QR Ph Webhooks:** HMAC signature verification (`PayMongoWebhookSecurityService`), `webhook_event_id` deduplication, `paymongo_transactions` recording, and `service_event_outbox` publication.
- **Google Cloud Vision OCR:** Disabled by default (`ocr_service_config`); strictly manual-trigger only (`manual_trigger === true`) queuing `evidence.ocr_requested` outbox jobs (supporting evidence only).
- **AUB CSV Intake Validation:** UTF-8, 5 MB cap, SHA-256 duplicate file rejection against `bank_statements`, and exact centavo row totals.
- **HMA / BCP Registrar Bridge:** Upserts `students` read model while preserving historical financial tables untouched.

## Internal HTTP Contracts (`/internal/v1/integrations/*`)
| Method | Endpoint | Auth | Purpose |
|---|---|---|---|
| `GET` | `/internal/v1/integrations/status` | `integrations:read` | Safe S0-6 config & readiness summary (zero secrets) |
| `POST` | `/internal/v1/integrations/paymongo/webhooks` | `Paymongo-Signature` HMAC | Verified PayMongo webhook intake & deduplication |
| `POST` | `/internal/v1/integrations/ocr/manual-scan` | `integrations:ocr:trigger` | Manual-only OCR outbox enqueue (`409` when disabled, `422` if non-manual) |
| `POST` | `/internal/v1/integrations/aub/validate-csv` | `integrations:aub:validate` | SHA-256 duplicate check + structural AUB CSV validation |
| `POST` | `/internal/v1/integrations/registrar/students/sync` | `enrollment:events:write` | HMA/BCP student enrollment sync |
