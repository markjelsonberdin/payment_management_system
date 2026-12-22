# SMS2 OCR Worker Microservice (`services/ocr-worker/`)

**Extraction Package 2** — Asynchronous consumer for explicit manual-triggered Google Vision OCR scans.

## Responsibilities
- Consumes `evidence.ocr_requested` events (`manual_trigger = true`) from `service_event_outbox`.
- Reads OCR configuration exclusively from `ocr_service_config` (`S0-6`) and respects `OcrUsageGuardService` monthly ceilings.
- Never auto-scans receipts on upload, never approves/rejects/resolves Payment Concerns, and never writes Accounting-verified fields.
- Exposes `/health.php` (liveness) and `/health.php?mode=ready` (DB readiness).

## Instant Rollback
Pause `services/ocr-worker/worker.php` and continue invoking `ReceiptOcrProcessor::scan()` in-process from `modules/payment/api/accounting/ocr-scan-concern.php`. Zero schema changes required.
