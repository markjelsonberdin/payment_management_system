# Internal Service-to-Service REST API (`/internal/v1`)

Private inter-service HTTP contracts mirroring in-process PHP interfaces byte-for-byte so extracted containers (`services/notification`, `services/ocr-worker`, `services/fee-catalogue`) swap cleanly behind the Strangler Gateway with zero business-logic rewrites.

## Directory Layout

| Path | Owning Context | Endpoints |
|---|---|---|
| `index.php` | Internal Gateway Front Controller | Routes all `/internal/v1/*` traffic through `StranglerGatewayRouter` |
| `controllers/InternalContractsRestController.php` | Fee Catalogue, Billing & Ledger Contracts | `GET /terms/{termId}/published-fee-schedule`, `GET /fee-policy`, `GET /school-sales/catalog`, `GET /billing/term-activity`, `GET /billing/students/{studentRef}/balance`, `POST /ledger/close-blockers`, `POST /ledger/pending-status`, `GET /ledger/posted-payments/{paymentId}` |
