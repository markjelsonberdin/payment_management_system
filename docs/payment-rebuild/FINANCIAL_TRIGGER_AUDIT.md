# Financial Trigger Audit

**Scope:** static review of repository DDL only. No live trigger metadata or database execution was accessed. G0 remains NOT APPROVED.

| Trigger | Table/event | Timing | Observed body/effect | Dependency / invariant |
|---|---|---|---|---|
| `before_billing_items_insert` | `billing_items` / INSERT | BEFORE | Signals SQLSTATE 45000 when `NEW.paid_amount > NEW.amount`; sets remaining to amount minus paid; sets Paid, Partial, or Unpaid from derived values. | Prevents overpayment on insert and derives item balance/status. Negative values are not explicitly rejected by this trigger. |
| `before_billing_items_update` | `billing_items` / UPDATE | BEFORE | Same overpayment check and remaining/status calculation. | Runs for the update caused by allocation trigger. No paired allocation UPDATE/DELETE trigger was found in this trigger file. |
| `before_billing_insert` | `billing` / INSERT | BEFORE | Sets remaining to `GREATEST(0, total_amount - discount_amount)` and status Paid if no remaining amount, otherwise Unpaid. | Initializes header balance/status. No UPDATE counterpart appears in this four-trigger set. |
| `after_payment_allocations_insert` | `payment_allocations` / INSERT | AFTER | Adds `NEW.allocated_amount` to the target billing item's `paid_amount`; that UPDATE invokes the billing-item BEFORE UPDATE trigger. | Requires allocation target to exist and amounts to be valid; expected to participate in the same transaction as the allocation. |

## DEFINER and security context

The reviewed dump declares an explicit `DEFINER` for each trigger. Identity is intentionally redacted from this repository document. The trigger definitions do not specify `SQL SECURITY`; MariaDB trigger execution uses the definer security context. The active definer account, privileges, portability, and creation behavior on the target server are unknown and require DBA verification. Do not copy definer credentials or grant strings into this archive.

## Compatibility and limitations

Local source dump header reports MariaDB 11.8.8. This is not evidence of the HostForge target version. Trigger syntax uses `SIGNAL SQLSTATE '45000'`, compound bodies, and a trigger-issued UPDATE. Validate on the exact target MariaDB release, with its SQL mode and definer privileges, in isolated staging. Check trigger ordering if other triggers exist on the same tables.

Static repository search/service review found the canonical allocation path inserts allocation rows and no direct application `UPDATE`/`DELETE` path for `payment_allocations` in the inspected Payment module. This does not prove no external job, administrative SQL, or deployed code mutates those rows. If allocation rows can be changed/deleted, the current trigger set does not automatically reverse the denormalized paid balance; such changes require a separately designed and approved reconciliation path.

## Required DBA evidence

Obtain `SHOW CREATE TRIGGER` for all four triggers, `INFORMATION_SCHEMA.TRIGGERS` metadata (timing/event/table/definer/action order), definer existence and required privileges, and trigger inventory for the exact target schema. Keep export confidential; redact account names before adding evidence to this archive.
