# SMS2 Fee Catalogue & Policy Microservice (`services/fee-catalogue/`)

**Extraction Package 3** — Read-contract microservice for published term fee schedules (`FS-T11`), fee policy (`S0-6`), and School Sales catalog items.

## Endpoints (Authenticated via `S0-7` HMAC-SHA256)
- `GET /internal/v1/terms/{termId}/published-fee-schedule` (`fee-catalogue:read`) — identical payload to in-process `FeeSchedulePublishedReader` (verified via `HttpPublishedFeeScheduleReader`).
- `GET /internal/v1/fee-policy` (`fee-catalogue:fee-policy:read`)
- `GET /internal/v1/school-sales/catalog` (`fee-catalogue:school-sales:read`)
- `GET /health.php` (liveness) & `GET /health.php?mode=ready` (DB readiness)

## Instant Rollback
Point `HttpPublishedFeeScheduleReader` or Strangler Gateway back to `internal/v1/index.php` (or in-process `FeeSchedulePublishedReader`). Zero schema rollback required.
