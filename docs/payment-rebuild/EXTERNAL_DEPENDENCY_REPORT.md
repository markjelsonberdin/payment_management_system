# External Dependency Report — P0-F

**Evidence:** local source/config review. No live calls, secrets, personal records, or provider requests were used.

| Dependency | Payment responsibility / contract | Authentication and timeout | Ownership and fallback | Runtime status |
|---|---|---|---|---|
| SMS2 Core | Staff login/session, roles, permission lookup, some activity/audit writes | Shared Core PHP session; DB access uses Core config; Core API transports need per-client review | Core owns staff identity/permission state; fail closed when permission lookup fails | Source verified; runtime pending |
| Student Portal / Registrar | Student reference resolution and cohort/enrollment context | `RegistrarStudentClient` GET search has 5s timeout, no bearer auth visible in this client; `RegistrarCohortClient` uses optional bearer token and 8s timeout | Registrar owns authoritative student/cohort identity; Payment local student cache/reference is used for billing; search returns null on failure, cohort client throws unavailable/invalid response | Source verified; endpoint ownership/production reachability pending |
| PayMongo | Checkout sessions/payment intents, status/capability checks, webhooks | Provider API secret-key Basic auth, cURL connect 10s / total 30s; webhook HMAC/timestamp verification | PayMongo owns provider event; Payment owns local payment state/allocation. Checkout create supports idempotency header; do not issue live operations in audit | Source verified; configured credentials/endpoints pending |
| Google Cloud Vision | Receipt OCR DOCUMENT_TEXT_DETECTION | Google client ADC via credential path/project env; provider SDK timeout/retry not established from current review | Google processes image; Payment controls private storage, quotas/cache/audit; fail-closed when configuration unavailable | Source verified; no runtime request |
| Core audit/activity | Structured events from Payment mutation/outbox to Core activity store | Payment outbox + writer; exact transport authentication/method still to be traced | Payment outbox durable mutation record; Core owns activity log; no cross-DB atomicity | Contract partially documented; runtime pending |
| Email/notification provider | Managed billing notification delivery | Dispatcher/provider transport details need exact route/service follow-up | Payment outbox tracks delivery attempts/status; no scheduler config located in repo | Source partial; runtime pending |

Direct database coupling: Payment intentionally opens a separate financial DB connection, while Core auth helpers may open the Core DB. `RegistrarStudentClient` queries the Payment-side `students` cache first, then calls an API for a missing student and syncs the local reference. This is not an observed direct SQL connection to Registrar/Core student tables. Verify all other cross-module PDO helpers before architecture migration.

Detailed endpoint fields and statuses are in `API_INTEGRATION_CONTRACT_MATRIX.csv`. A source contract is not proof that the remote service is reachable or that a deployed token is valid.
