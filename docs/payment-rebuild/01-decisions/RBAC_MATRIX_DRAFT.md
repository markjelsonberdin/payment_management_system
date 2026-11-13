# Four-Role RBAC Matrix — Draft for MIS and Accounting Sign-off

| Capability area | MIS Admin | Accounting Admin | Accounting Officer | Cashier | Evidence/status |
|---|---|---|---|---|---|
| Payment staff account lifecycle, security monitoring, integration configuration | Current source grants | No current role ceiling | No current role ceiling | No current role ceiling | Source-derived; validate Core grants |
| Fee setup and fee policy | No current role ceiling | Current source grants | View/manage only where explicit capability says so; currently Officer has no `fee.view` | No current role ceiling | Source-derived |
| Billing assessment and processing | No current role ceiling | Review/approve ceiling | Process/create/review ceiling | Limited billing review | Source-derived; confirm maker/checker |
| Payment collection and receipts | No current role ceiling | Verify/reports only | Concern/reconciliation work where granted | Cashier collection and own history | Object/row scope needs route-level confirmation |
| Reports and ledger | Technical overview only | Report and ledger ceiling | Report and ledger ceiling | Own shift/history | Export actions require explicit grants |
| Superadmin | Not a Payment role in the current bundle | No implicit authority | No implicit authority | No implicit authority | Explicit policy decision pending |

This is a source-derived draft, **not approval**. Route-level guards, explicit database grants, object scopes, and maker/checker rules must be reconciled before G0 sign-off.

## P0-C source verification update — 2026-10-27

See [VERIFIED_PERMISSION_MATRIX.csv](../00-baseline/VERIFIED_PERMISSION_MATRIX.csv) for 55 role-ceiling assignments mapped to source route/method hints and [RBAC_PERMISSION_ANALYSIS.md](../RBAC_PERMISSION_ANALYSIS.md) for implementation status and risk analysis. These are local source facts, not effective production grants. No Core database rows were inspected. The matrix and analysis remain pending owner approval; G0 is **NOT APPROVED**.
