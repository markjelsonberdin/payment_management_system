# Staging Test Execution Plan — P0-G

This procedure requires separate DBA/Security/owner authorization. It does not authorize a deployment or production test.

1. Provision isolated staging with synthetic identities/data, no production DB route or keys, TLS, logs, and verified backup/restore.
2. Restore approved schema-only DDL; compare 49 tables, all constraints/indexes, four triggers, definer strategy, migration state, collation and server settings. Stop on unexplained drift.
3. Run RBAC/session/security suite: each role allow/deny, permission outage, revocations, CSRF, session rotation/expiry/logout, object ownership, route methods, service-auth separation.
4. Run read-only route smoke tests from the 83-row matrix, including unauthenticated/authorized/unauthorized/wrong-method/delegated/retired route behavior.
5. Run synthetic assessment, partial/multi-item allocation, idempotency/concurrency, cashier receipt/sale, refund/reversal/void and reporting reconciliation workflows. Compare exact before/after controls.
6. Use mocked provider APIs and synthetic signatures for valid/invalid/stale/duplicate/mismatched webhooks, rollback, OCR and Registrar failure cases. No live payment or provider replay.
7. Exercise one outbox/notification worker with synthetic rows: claim concurrency, duplicate correlation, retry/backoff, terminal failure and alert behavior; separately prove scheduler configuration.
8. Rehearse rollback in disposable staging from snapshot after synthetic failure. Do not assume DDL rollback reverses financial writes; prove full restore and control-total reconciliation.
9. Archive sanitized evidence and obtain separate MIS, Accounting, DBA, and Security approval.

GO/NO-GO: staging GO requires isolation, compatible schema, backup/rollback, synthetic-only data and owner approvals. Authentication migration GO additionally requires approved identity mapping and no privilege/session/object-scope regression. Financial regression GO requires no duplicate posting, exact balances/allocations/receipts/reversals, trigger proof and zero unexplained deltas. Production cutover requires a separate explicit approval and monitoring/recovery plan. Any unmet condition is NO-GO.
