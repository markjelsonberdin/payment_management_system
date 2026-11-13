# P0-D — Identity Migration Decision

**Decision record:** Provisional recommendation; pending Core Identity/HR, Accounting, Security, DBA, QA and release approval.
**G0:** NOT APPROVED. No actual user records or live DB were accessed.

## Decision sought

Choose how historical Payment actor references remain attributable when staff authentication moves from SMS2 Core to a Payment-owned authority, without rewriting historic financial rows.

## Verified facts

- Current Core authentication identifies a user by integer session `user_id`, sourced from Core `users.id`; Core role is stored/read as `role_key`.
- Payment currently has no separate staff authentication identity table in the inspected source. The user-management feature manages Payment-role staff through Core auth infrastructure.
- The current actor inventory contains 42 actor/reference columns across 28 Payment tables. Field semantics are mixed: most are staff action actors; some may be automated/system actors; `payment_notifications.recipient_user_id` is a recipient, not an actor.
- Payment schema actor references are numeric soft references; no cross-database FK to Core `users.id` was evidenced. Some Payment-domain foreign keys do exist and are unrelated to staff identity.
- Payment-local `students.student_id` is distinct from `students.user_id`, the external SMS2/Registrar user reference. This separation is mandatory.
- No approved sanitized mapping extract exists in this review. Actual uniqueness, overlap, collision, orphan, reassignment, disabled/deleted account and ID-reuse counts are unknown.

## Provisional recommendation

Adopt a new Payment-owned staff principal namespace for future authentication and use a source-qualified legacy actor resolver for history. Do **not** preserve same numeric IDs by default. Do **not** rewrite historical actor fields. Map only with owner-approved one-to-one immutable identity evidence; keep former, system, and unresolved actors distinguishable.

This is the safer evidence-based option because the source namespaces are separate and no approved identity equivalence data was supplied. It is a recommendation, not a final approved architecture or schema decision.

## Consequences and constraints

- Future Payment staff IDs are minted by the Payment auth authority, independently of Core IDs.
- New session subject, RBAC role/permission migration and historical actor lookup remain separate controls.
- Existing financial and audit rows remain byte-for-byte unchanged; any future actor mapping is additive/read-only and versioned.
- Current integer actor columns need a separately approved additive compatibility design before new Payment principal IDs can be written there. No migration is included here.
- Student identities never enter the staff mapping; a Core student `user_id` is not a Payment `student_id`.
- Unresolved history stays source-qualified and must never be attributed by numeric coincidence.

## Approval conditions before upgrading from provisional

1. Core Identity/HR confirms authoritative staff identity key, role history, account lifecycle and ID reuse rules.
2. DBA approves the minimal sanitized, read-only extract; Security approves pseudonymization/key custody.
3. Authorized analysis validates same-source uniqueness, cross-source collisions, one-to-one mapping, orphan and lifecycle cases. Publish aggregate counts only.
4. Accounting approves historical actor display, provenance retention and treatment of unresolved actors.
5. MIS/Payment approves future Payment principal format, session subject and RBAC separation; no inherited Core superadmin rights.
6. QA proves mapping, rollback, no financial row changes, no identity confusion, and fail-closed permission behavior on isolated data.
7. Release owner supplies deployed source/config evidence and an explicitly authorized cutover gate. No production rollout is implied by this record.

## Decision log

| Choice | Status |
|---|---|
| Preserve same numeric staff IDs | Not selected; no evidence to justify |
| Source-qualified historical resolver | Recommended provisionally |
| Rewrite historical actor columns | Rejected; prohibited by preservation requirement |
| Treat student/payment IDs as staff IDs | Rejected |
| Collision/orphan result | Pending authorized sanitized extract |

No database, account, code, or production configuration change is authorized by this decision record.

## BR-02 status update — evidence remains unavailable
The minimum sanitized extract contract is refined in STAFF_ID_MAPPING_SPEC.md. The only local Core DDL candidate found is docs/qa/sms2_core_test_schema.proposed.sql, which is a proposed test schema, not authoritative deployed identity DDL. No authorized extract or actual identity data was supplied or accessed. Therefore collision/mapping verdicts remain PENDING and the provisional architecture (new Payment-owned staff namespace + source-qualified resolver + immutable historical rows + separate student namespace) remains unapproved.

