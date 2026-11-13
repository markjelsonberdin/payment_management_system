# Trigger Compatibility — P0-E Source Review

**Status:** Four triggers verified from repository SQL source only. Live metadata, exact deployed definitions, definer grants, target MariaDB version, and staging restore remain pending. G0 NOT APPROVED.

See [`../FINANCIAL_TRIGGER_AUDIT.md`](../FINANCIAL_TRIGGER_AUDIT.md) for event/timing/body and security analysis, and [`../SCHEMA_COMPATIBILITY_REPORT.md`](../SCHEMA_COMPATIBILITY_REPORT.md) for version evidence and required DBA comparison.

The local source dump header reports MariaDB 11.8.8; do not infer HostForge uses that version. Four source definitions: `before_billing_items_insert`, `before_billing_items_update`, `before_billing_insert`, and `after_payment_allocations_insert`. All declare explicit definers in source; identities are intentionally omitted. There are no allocation UPDATE/DELETE triggers in the reviewed trigger file. Determine whether any other writer can mutate allocations before approving a migration.
