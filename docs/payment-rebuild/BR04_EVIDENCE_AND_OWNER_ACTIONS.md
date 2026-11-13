# BR-04 Evidence and Owner Actions

**BR-04 status: OPEN. No production or external service calls were made. G0 remains NO-GO.**

## Evidence recorded

- Source route/integration/session/job documents reused from P0-F.
- Local PHP CLI 8.2.12 and Apache binary 2.4.58 observed; Apache was not running. PHP extensions are CLI evidence only.
- Payment `.env` presence and configuration risk checked without printing values: loopback DB host, DB name not explicitly test-named, PayMongo test+live secret assignments and Google credential path configured. This proves the checkout is not demonstrably isolated for application requests; no route was requested.
- All 83 route/dependency rows appear in `BR04_ROUTE_EXECUTION_EVIDENCE.csv`; no HTTP status was observed. Internal includes/retired endpoints are marked not applicable for direct HTTP probing. All other route runtime checks remain PENDING.
- Source-only API, auth, webhook, and scheduler evidence is documented; remote availability and deployment configuration are not verified.

## Owner actions

| Owner | Evidence/action required | Completion evidence |
|---|---|---|
| Development | Provide safe local test configuration separated from `.env`; map route methods/status/auth contracts and mock Core/Registrar/PayMongo/Vision dependencies | Sanitized config manifest; mock contract test logs; route matrix updates |
| DBA | Confirm isolated `_test` DB ownership, schema, credentials scope and no production/shared target; provide approved test DB access only if testing is authorized | Dated DB environment attestation; test connection guard/logs; no production data |
| Security | Approve local/staging test secret handling, cookie/session test identities, network egress restrictions, and provider mock use | Written authorization and isolation review |
| MIS / Core Identity | Confirm Core session/permission boundary and test identity/role grants; approve Core API contract | Dated contract and synthetic grant evidence |
| Registrar / Student Portal owner | Confirm endpoints, schemas, auth/TLS, ownership and error behavior in an approved test tenant | Versioned API contract and mock/staging evidence |
| PayMongo integration owner | Confirm test-mode webhook configuration and event contract without live transaction; no secrets in reports | Owner attestation and synthetic signed-fixture results |
| QA | Execute allowed route/auth/API/webhook/session tests only in proven isolated environment; record methods/statuses/logs | Commands, timestamps, redacted logs and assertions |
| Release / Deployment | Supply authorized HostForge deployment SHA/runtime/extensions/routes/worker schedule/webhook registration and explicit probe authorization | Signed sanitized deployment manifest and approval reference |
| Accounting | Review synthetic posting/allocation/receipt/reversal controls if any staged write suite is authorized | Before/after synthetic control totals and sign-off |

## Closure conditions

Do not close BR-04 until G0-11 local/authorized runtime and HostForge checks, G0-12 owner-approved API contracts, G0-13 staging webhook evidence, G0-14 scheduler/outbox evidence, and required G0-15 tests have been completed. Every route remains pending until safely tested or explicitly classified not applicable; no source claim is promoted to runtime status without actual logs and authorization.
