# S0-2b Code Review — Cashier Walk-in through the Ledger Contract

| Field | Value |
|---|---|
| Branch | `ledger/s0-2b-cashier-posting` @ `c2bece6c292aba3bddfefe6e7c477d482e46ffbd` (remote, verified 2026-11-24) |
| Commits | `49a4e4f` S0-2b; `2c0c5a6` report file-count fix (doc only); `c2bece6` cherry-pick of `4bfab75` (patch-id identical: `d968ecf1…`) |
| Base | `c8168cb` (`rebuild/future-payment-system`, unchanged) |
| Reviewed | Production diff in full: `PaymentLedgerPosting.php`, `InProcessPaymentLedger.php`, `OfficialReceiptService.php`, `CashierWalkInPaymentService.php`, `PaymentSecurityService.php`, `PaymentNotificationService.php`, `webhook.php`, `payment-collection-portal.php`. Tests: guards, AC tags, parity and mutation design. Report structure and counts |
| Not reviewed here | `tests/suite-runner-skip-77` (`cee0f26`, `1ed1f57`, `517ebd8`): separate review (`tests-suite-runner-skip-77_review.md`) |
| Verdict | **APPROVE for merge into `rebuild/future-payment-system`** (merge is a separate task, S0-2b-M). No blocking findings |

## What was checked

| Area | Result |
|---|---|
| Handoff decisions S2B-1 A, S2B-2, S2B-3 A | Followed. Key = receipt number in `payments.reference_number`; no schema change; `allocation_context` not set (known gap) |
| D-1b lock order | Kept: OR lock → claim → billing/items → validation → `consume()` → `postPayment` (insert + allocate) → claim completed. Race tests 18 and 20/20 on 11.8.8 with snapshot isolation |
| Writer #12 | Gone: no `INSERT`/`UPDATE`/`DELETE` on `payments` or `payment_allocations` in the service |
| No float | Walk-in path, `validatePaymentContext`, webhook audit and notification amount: centavos or DECIMAL strings. `string|float` kept on `notifyVerifiedPayment` only for the concern caller (S0-2c) |
| GATEWAY unchanged | New command parameters are appended with defaults; GATEWAY refuses selection/tender/remarks; `toArray()` unchanged when `changeAmount` is null; contract test 71 PASS |
| Fingerprint compatibility | `fromCentavos()` gives the same text as `number_format($float, 2, '.', '')`; parity test compares against the formula quoted from `c8168cb` (not circular); 7/7 float-sensitive forms identical |
| Amount limits | Service `money()` (8 digits) and `LedgerMoney::MAX_CENTAVOS` (99,999,999.99) agree |
| Parity | 0 differences vs `c8168cb` on 11.8.8 and 10.4.32 (46 scenarios + state + race) |
| Mutations | M1–M4 all caught |

## Findings (non-blocking)

| ID | Severity | Finding | Action |
|---|---|---|---|
| R-1 | nit | `validatePaymentContext` now reads stored balances with `storedToCentavos`, which refuses NULL or negative values (`STORED_AMOUNT_INVALID`). The old float code compared them and gave a business message. The posting is still refused (fail closed), but the Cashier sees a different message. Parity fixtures have clean data, so this edge is not covered | Before production (G0), run a read-only check for NULL or negative `billing.remaining_balance` / `billing_items.remaining_amount`. Record in S0-2b2 |
| R-2 | nit | Remarks with invalid UTF-8 are now refused by the Ledger ("Remarks must be plain trimmed text.") instead of by a database error. Same outcome (refused, nothing posted), different message | None needed; note only |
| R-3 | nit (architecture) | The Ledger contract file `require`s `OfficialReceiptService.php` (Collections & Cashier) for `RECEIPT_NUMBER_PATTERN`, so the contract depends on a caller. This followed the handoff ("a shared constant is fine") | In S0-2b2, move the pattern into the contract (or a shared constant file) and let `OfficialReceiptService` refer to it |

## Process notes

- Two Claude Code sessions worked in the same worktree, test DB and port 3307. A second follow-up message led to three unapproved local commits. They were split out to `tests/suite-runner-skip-77` without loss; only reviewed S0-2b work is on the ledger branch. Rule going forward: one session per worktree, one instruction list per run.
- Environment-only FAILs (managed-billing-run, School Sales catalog concurrency, accounting reporting) fail identically on `c8168cb` with the same setup: not caused by S0-2b.
- FS-T10b flake (`payment-academic-term-concurrency`): 8/10 PASS on head; S0-2b touches no academic-term code. Needs its own fix task.

## Next (each needs owner approval)

1. S0-2b-M: merge `ledger/s0-2b-cashier-posting` into `rebuild/future-payment-system` (merge only, no rebase or force-push).
2. Fix RR-1 to RR-3 on `tests/suite-runner-skip-77`, then its own merge task.
3. SDD-T13 docs commit (SPEC-A1 rev 4, README SPEC-A1 row, CH4 plan, this review and the runner review).
4. S0-2b2 (full `SELECTED_ITEMS`), after its Figma frame for the Cashier screen.
