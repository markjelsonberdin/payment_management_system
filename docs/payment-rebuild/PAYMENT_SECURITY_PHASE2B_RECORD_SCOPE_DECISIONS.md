# Phase 2B staff record-scope decision register (2026-11-01)

All rules below are **PROPOSED / PENDING INSTITUTIONAL APPROVAL**. Project-owner approval of isolated design does not grant institutional financial authority. The current Payment staff object policy defaults to deny in the explicitly enabled development branch; the legacy disabled branch retains broader staff behavior and must not be treated as record-safe. No new role grants or routes are activated here.

| Staff role | Existing permission / record | Proposed ownership or assignment rule | Required authoritative source | Decision owner | Enforcement / negative test |
| --- | --- | --- | --- | --- | --- |
| MIS Admin | `report.view`; ledger/export | Technical-only access; no financial records by default | Approved technical support exception and audit trail | MIS, Accounting, Security | PENDING; deny direct record/export without exception |
| MIS Admin | `payment.concern.evidence.review`; concern | No business-case access by default | Approved incident assignment | MIS, Accounting, Security | PENDING; deny unassigned concern |
| Accounting Admin | `billing.bulk.approve`; billing | Approved supervisory scope, maker/checker separated | Billing assignment and approval ledger | Accounting, Security | PENDING; deny own maker item and out-of-scope billing |
| Accounting Admin | `ledger.export`, `report.view`; ledger/export | Explicit authorized reporting scope only | Reporting policy and organization scope | Accounting, Security | PENDING; deny broad export without scope |
| Accounting Officer | `billing.individual.review`; billing/SOA | Assigned student or billing portfolio only | Authoritative staff-to-record assignment | Accounting, MIS | PENDING; deny cross-record SOA (`pages/accounting/view-soa.php`) |
| Accounting Officer | `payment.concern.evidence.review`; concern/receipt | Assigned concern only; receipt follows verified payment/concern link | Concern assignment, receipt ownership | Accounting, Security | PENDING; deny direct alternate concern/receipt (`api/accounting/view-receipt.php`) |
| Cashier | `payment.collection`; payment/receipt | Own authorized shift and own transaction only | Cashier shift and transaction actor provenance | Accounting, Security | PENDING; deny other-shift record; local cashier receipt check exists in `pages/cashier/print-receipt.php` |
| Cashier | `payment.walkin_history`; ledger/export | Own shift only, if approved | Shift register and export policy | Accounting, Security | PENDING; deny cross-shift `api/export-history.php` |

`PaymentStaffRecordScopeReader` defines a trusted server-side assignment-reader contract. `PaymentStaffRecordScopeResolver` composes that reader with the existing permission-and-object policy. Missing reader, denied permission, invalid object, unapproved record type or reader outage deny access. A synthetic reader proves cross-record denial in isolated tests. Neither class is wired to application routes; no real assignment table or institutional policy was invented.

Approval must specify record ownership source, reassignment lifecycle, supervisor override, maker/checker constraints, export scope, student ownership, audit requirements, and negative tests for each route before a concrete reader is implemented. In particular, `ledger` and `export` are not accepted object types by the current policy; this is a review item, not a silent grant. G0 remains NO-GO.
