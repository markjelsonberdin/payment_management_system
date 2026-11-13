# P0-G Risk Register

| Risk | Evidence | Mitigation | Status |
|---|---|---|---|
| Local session path warning | First RBAC enforcement run warned on default sandbox temp path; process-only temp path rerun passed | Keep application security unchanged; isolate test session path | Investigated |
| DB tests mutate wrong database | Many MariaDB/reporting tests write fixtures; some enforce `_test` DSN | Require isolated credentials and verify active database guard before running | Pending |
| Historical results confused with current results | Existing test baseline has prior PASS counts | Maintain separate evidence labels; this task reran only four | Controlled |
| Trigger/allocation runtime behavior unknown | P0-E source-only, no MariaDB staging | Exact-version synthetic trigger and concurrency tests | Pending |
| Incomplete reversal/refund coverage | No full staged lifecycle evidence | Synthetic lifecycle and Accounting reconciliation | Pending |
| Browser/session/API integration gaps | No integrated browser or cross-service run | Run authorized synthetic staging route matrix | Pending |
| Webhook/provider config mismatch | Local signature fixture only | Verify staged config with signed synthetic fixtures; no live transaction | Pending |
| Scheduler/outbox may not execute | Source worker exists; host schedule unknown | Prove schedule, retry, and backlog alert in stage | Pending |
| Premature G0 | RBAC, identity, schema, runtime owner sign-offs pending | Keep G0 closed until all P0 blockers reviewed | Open |
