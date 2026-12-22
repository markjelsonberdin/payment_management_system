# BR-03 Trigger Validation Results

**Status: Source definitions reviewed; deployed/staging validation PENDING. No trigger was queried, changed, or executed against a database. G0 NO-GO.**

## Source-defined trigger set (reused P0-E audit)

1. `before_billing_items_insert` — BEFORE INSERT `billing_items`; rejects `paid_amount > amount`; derives remaining amount and Paid/Partial/Unpaid state.
2. `before_billing_items_update` — BEFORE UPDATE `billing_items`; same checks and derived fields; invoked by the allocation insert effect.
3. `before_billing_insert` — BEFORE INSERT `billing`; derives header remaining as `GREATEST(0,total_amount-discount_amount)` and Paid/Unpaid status.
4. `after_payment_allocations_insert` — AFTER INSERT `payment_allocations`; increments matching billing item's `paid_amount`, which invokes the item update trigger.

These facts are from repository SQL only. The source dump contains explicit definers; identities remain redacted. No `SQL SECURITY` clause was found in the reviewed definitions. Actual deployed definer, privileges, trigger order, SQL mode, body, and compatibility are unverified.

## Interaction and risks

`PaymentAllocationService` validates verified payment/source/environment, payment-to-student/billing association, positive cent amounts, item eligibility and payable balance, locks relevant rows, handles full replay versus partial prior allocation, inserts allocation rows, updates summary and commits/rolls back when it owns the transaction. The allocation trigger separately updates the denormalized billing item paid total. These two layers must be tested together in one transaction on isolated target-compatible MariaDB.

The source trigger set has no allocation UPDATE/DELETE compensation trigger and does not itself reject all negative billing/allocation values. Static review found no direct Payment-module allocation UPDATE/DELETE path, but external writers/deployed code remain unknown. Test allocation insert, failed trigger, transaction rollback, duplicate/retry and concurrent requests with synthetic records. Do not add/change triggers in BR-03.

## Required validation evidence

DBA supplies sanitized deployed trigger metadata/body/order and confidential definer/privilege assessment. QA runs target-version staging fixtures proving:

- Insert/update derived balances/status at zero, partial, paid, invalid overpayment and negative edge cases according to approved rules.
- One or more allocations update the correct item once and do not exceed verified payment or payable balance.
- Failed insert/trigger/summary update rolls back allocation and all balance effects.
- Duplicate/replayed allocation does not increment paid balance twice.
- Any allocation mutation path beyond INSERT is enumerated and either prohibited or has separately approved compensation.

No deployed or staging observations are recorded yet; every test result is PENDING.
