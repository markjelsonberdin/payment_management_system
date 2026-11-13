# Financial Regression Checklist — P0-G

**Current-task execution:** allocation integrity regression passed 24 SQLite in-memory assertions. No financial DB, provider, or live transaction was used. All other items remain pending unless expressly evidenced by source or historical baseline.

- [x] Allocation integrity unit regression: PASS, 24 assertions during this task.
- [ ] Billing header/item trigger calculations verified on target MariaDB staging.
- [ ] Positive, zero, negative, overpayment and discount/remaining edge cases tested.
- [ ] Partial payments and multiple allocations across fee categories reconcile exactly.
- [ ] Payment allocations sum exactly once; duplicate payment/webhook replay cannot post twice.
- [ ] Concurrent allocation and retry produce no over-allocation or duplicate receipt.
- [ ] Payment-to-student/billing/item associations enforced; foreign-key and unique constraints match deployed schema.
- [ ] Cashier receipts, cash received/change, transaction and sale-line snapshots remain atomic.
- [ ] Receipt sequence reservation is safe under rollback/retry/concurrency.
- [ ] Refund/reversal/void workflows retain original records and reconcile through approved compensating entries.
- [ ] School sale voids/line reversals preserve inventory/financial trail; no invented settlement fee treatment.
- [ ] Reporting method/category totals reconcile to allocation total, including Unclassified/Unmapped.
- [ ] Webhook currency/amount/environment and provider resource identity match local pending payment.
- [ ] Processing fee, checkout total, and merchant net settlement are not conflated.
- [ ] Before/after control totals agree; no unintended financial mutation; independent Accounting sign-off recorded.
- [ ] Rollback restores schema and financial state from isolated backup without ad hoc reversal SQL.

Any duplicate posting, unexplained balance delta, missing trigger/constraint, incorrect allocation/receipt/reversal, or unreconciled report is NO-GO.
