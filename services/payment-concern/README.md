# SMS2 Payment Concern Microservice (Phase 7)

Standalone PHP 8.4 microservice serving the canonical 7-category / 7-status Payment Concern lifecycle over `S0-7` HMAC-SHA256 authenticated HTTP:
- On-duty Accounting Officer availability (`Available`/`Busy` + FIFO queue wakeup) & Accounting Admin override with mandatory reason
- Manual-Only OCR invariant (`ocr_status = 'Not Scanned'` on upload)
- 3-business-day SLA clock with pause/resume on `Waiting for Student` and `Waiting for Bank Verification`
- Allow + Flag duplicate HelloMoney reference linking (never auto-deleted)
- Option A approval boundary vs OR-03 independent Accounting Manager financial corrections
- Outbox events (`concern.submitted`, `concern.decided`) carrying `X-Correlation-Id`
