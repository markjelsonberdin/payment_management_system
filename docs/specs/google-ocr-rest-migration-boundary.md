# Google OCR integration boundary for the future REST API

Status: aligned architecture and integration boundary note (updated 2026-12-20 to align with `docs/sms2-payment-concern-specification.md`). The current Student Portal remains in place until the `/api/v1` migration is verified; this document does not authorize its premature removal.

## Configuration ownership

MIS Admin is the sole owner of Google OCR configuration. `OcrConfigurationService` reads and writes `ocr_enabled`, `ocr_project_id`, `ocr_mode`, and `ocr_monthly_limit` in the Payment database's existing `payment_gateway_settings` table. It enforces the supported `DOCUMENT_TEXT_DETECTION` mode and a 1-900 application unit limit, and records configuration changes through the existing structured audit outbox. Credentials remain server-side in `GOOGLE_APPLICATION_CREDENTIALS`; they are not stored in the settings table or returned to browser clients.

`OcrTechnicalStatusService` combines the saved configuration with runtime credential/project checks, OAuth diagnostic metadata, Payment/quota schema status, private receipt storage status, and fresh OCR-processing evidence. OAuth success alone is not OCR readiness. `READY` requires the current configuration and a successful authorized OCR processing record. Keep scanning disabled until an explicitly authorized operational test.

## Shared backend services

These remain shared Payment backend responsibilities and must not be duplicated by a future API:

- `OcrConfigurationService`: authoritative configuration, diagnostic metadata, successful-processing evidence, and configuration audit.
- `GoogleVisionOcrService`: server-side credential loading and the Vision provider call.
- `ReceiptOcrProcessor`: receipt validation, configured-feature execution, parsing, and evidence assembly.
- `OcrUsageGuardService`: quota reservation before provider calls, monthly ceiling enforcement, idempotency, cache lookup, and lifecycle ledger updates.
- `PrivateReceiptStorageService`: validation and private receipt storage/retrieval boundaries.
- `ReceiptParserService` and `ReceiptEvidenceService`: normalized payment evidence and duplicate/discrepancy indicators.
- `OcrTechnicalStatusService`: shared MIS Admin and dashboard readiness reporting.

Accounting remains the human decision-maker. **Google Vision OCR is strictly Manual Scan Only** — receipts must never be scanned automatically on student upload or concern submission; authorized Accounting Staff manually trigger `Run Google Vision OCR Scan` (and optional reruns) when needed. AUB bank records and imported AUB CSV data are the authoritative source of truth for bank-side payment verification. OCR evidence supports human review only and must never auto-populate Accounting-verified fields or automatically verify, reject, hold, or post a payment. Any adjustment to an already-posted financial record initiated from a Payment Concern requires Accounting Manager approval under OR-03 (Option A).

## Current Student Portal dependencies

The current student concern workflow is implemented in `modules/student-portal/pages/student-concern-portal.php`. It authenticates the student, resolves the student's profile, accepts a concern and receipt, stores the receipt through `PrivateReceiptStorageService`, creates the concern through `PaymentConcernService`, and lists that student's concerns. It does not call Google Vision or receive service-account credentials.

Accounting workflows are separate. The Payment Concern review page uses existing review permissions, the authorized receipt-view route enforces concern-scoped access, and `modules/payment/api/accounting/ocr-scan-concern.php` invokes the shared OCR backend under the evidence-review permission. Manual decision and verification permissions remain separate from OCR evidence access.

Do not remove the Student Portal page, shared receipt storage, concern service, or accounting integration as part of a later REST migration without first migrating and verifying each caller.

## Future REST API boundary

When the Student Portal is replaced, the API should:

1. Authenticate the student with the future API's approved identity mechanism and resolve the student profile server-side; never accept a client-supplied student identity as authority.
2. Authorize concern creation and status reads against that authenticated student's records.
3. Validate uploaded receipt content and store it through `PrivateReceiptStorageService`; return an opaque concern identifier, never a filesystem path or public storage URL.
4. Call `PaymentConcernService` for concern lifecycle operations rather than writing concern tables directly.
5. Keep OCR scanning on an authorized staff workflow. A student-facing API must not accept provider credentials, project ID, feature mode, quota, or a direct provider request.
6. For any future authorized scan route, enforce actor/concern permissions and rate limits, then call `ReceiptOcrProcessor` so reservation, quota, cache, idempotency, audit, and evidence rules cannot be bypassed.
7. Return only the minimum OCR evidence and review indicators needed by the authorized caller. Receipt bytes, raw provider payloads, credential material, and storage paths remain private.

Use API authentication scopes/claims that map to the approved granular Payment Concern permissions (`payment_concern.view`, `payment_concern.review`, `payment_concern.verify`, `payment_concern.request_information`, `payment_concern.resolve`, `payment_concern.reject`, `payment_concern.reassign`, `payment_concern.escalate`, `payment_concern.financial_correction`, `payment_concern.bank_link`). Student concern operations must be limited to the authenticated student's own concern; staff OCR scans require review authority (`payment_concern.review` / legacy `payment.concern.evidence.review`); unposted bank-verified billing applications (`Apply to Billing`) require `payment_concern.verify`; and corrections to already-posted records require `payment_concern.financial_correction` plus independent Accounting Manager approval (OR-03 Option A). Do not introduce a broader OCR permission that grants payment-decision authority.

## Database and migration boundary

The current code uses the existing `payment_gateway_settings`, `payment_concerns`, `ocr_results`, `ocr_usage_months`, `ocr_usage_ledger`, `ocr_scan_attempts`, and `ocr_image_cache` tables. This configuration finalization adds no tables and requires no migration. Future API work should reuse these services and schemas; any later schema proposal must be justified by an API requirement and reviewed separately.
