# Legacy Actor Resolution Design

**Status:** Provisional architecture recommendation for review; not implemented. No schema migration authorized. G0 remains **NOT APPROVED**.

## Recommendation

Use an explicit **source-qualified legacy actor resolver** for all historical actors. Do not assume same-ID preservation. Current evidence proves that Core `users.id` is used as the session actor and passed into Payment audit/business actor fields, while most Payment actor columns are soft integer references without cross-database foreign keys. It does not prove one-to-one identity equivalence with a future Payment-owned staff key. The actual sanitized mapping and collision analysis are pending.

## Logical identity model

Every identity reference has a namespace and key, conceptually:

`(source_system, source_actor_key)`

Examples: `sms2_core:<legacy key>`, `payment_auth:<new staff principal>`, and separately `sms2_core_student:<user key>` for student auth subjects. Payment-local `students.student_id` is a domain key and is not an actor namespace. Never resolve an actor by bare integer alone.

The resolver returns a typed result rather than fabricating an account:

- verified active Payment staff principal;
- verified former/disabled staff actor (historical-only, no login);
- verified system/service actor;
- unresolved source-qualified legacy actor;
- excluded non-actor reference (e.g. notification recipient or student domain ID).

The UI may display a privacy-approved label such as “Legacy SMS2 staff actor (unresolved)” with a redacted reference token. It must not render a different current user's name merely because their numeric ID matches.

## Mapping rules

1. Map only with owner-approved immutable identity evidence and one-to-one constraints.
2. Keep source system/version and mapping evidence/reviewer metadata for audit. Avoid direct personal identifiers in general logs/docs.
3. Preserve NULL, unknown and system values as distinct statuses. Do not coerce `0`, `NULL`, deleted actor, or an absent join into an active account.
4. Do not merge different Core accounts based on same name/email alone; do not split a historical actor based on a changed role alone. Adjudicate with approved staff identity history.
5. A mapping must not grant authentication, role, permission, or access. It is display/provenance resolution only.
6. Do not update historical Payment `created_by`, `verified_by`, `reviewed_by`, `uploaded_by`, `actor_user_id`, cashier columns, or audit/outbox snapshots.
7. Keep recipient and student identity references out of staff-actor resolution. Payment `students.student_id` and Core `students.user_id` remain distinct.

## Same-ID preservation comparison

| Option | Benefit | Risk / evidence gap | Current decision |
|---|---|---|---|
| Preserve Core numeric IDs as Payment staff IDs | Potentially simpler joins if true one-to-one mapping is proven | No actual mapping evidence; target namespace could collide; ID reuse/deleted accounts unknown; couples new authority to old sequence; ambiguous historical fields/system actors | Not selected on current evidence |
| Generate Payment-owned staff IDs and keep source-qualified legacy resolver | Clear new identity ownership; historical provenance remains unchanged; handles collisions, deleted users and unresolved records safely | Requires separately designed/additive mapping storage and application integration; more operational complexity; requires protected mapping approvals | **Provisional recommendation** |

## New identity and audit attribution boundary

- Payment-owned authentication should mint the new staff principal key from an independent namespace/sequence. Do not seed it from Core `users.id` values.
- New sessions should carry only the Payment auth subject plus session/security context. Do not reuse a Core session cookie or silently accept Core role as Payment authority after cutover.
- New audit events must identify the Payment principal and role at action time, and—during transition—may record the source-qualified legacy mapping reference in separate provenance metadata.
- Current integer actor columns cannot safely hold a new unrelated numeric identity without a documented compatibility plan. Before cutover, design additive actor attribution storage or a rigorously namespaced resolver/table and dual-write/read transition; schema design requires its own approved migration.
- Existing financial facts remain immutable; add resolution as a view/service layer. Do not recalculate or rewrite payments, allocations, approvals, balances, receipts, or historical actor IDs.

## Lifecycle and operations

- Mapping states are immutable/versioned; corrections add a superseding decision with reviewer, reason, timestamp and evidence reference.
- Role changes affect current authorization only and never rewrite historical actor roles; preserve role-at-event snapshots when present.
- Deactivated accounts retain historical display via resolver but cannot authenticate. Reassigned/recreated identities receive new principal keys.
- Unresolved actors remain unresolved; no fallback to current user or generic superadmin. Sensitive audit exports should indicate unresolved provenance and may restrict details until adjudicated.
- Resolver outages fail closed for sensitive actor-specific authorization, but read-only audit pages may display a safe unresolved placeholder without denying the underlying ledger view, subject to policy.

## Cutover tests and rollback

Before any later cutover, test: one-to-one mappings; duplicates/collisions; deleted/disabled/reassigned actors; null/system/unknown actors; cross-namespace equal integers; student/user distinction; role snapshot fidelity; search/export behavior; old and new sessions; actor lookup outage; authorization unaffected by display resolution; no changes to historical amounts or actor columns. Compare pre/post row counts and canonical checksums on a protected non-production copy.

Rollback must disable new authentication routing and resolver reads without changing legacy actor columns or financial facts. Revoke new sessions/tokens, restore the previous auth authority, preserve appended mapping/audit evidence, and reconcile any events produced during dual-write. Never rollback by remapping a historical actor to a different person.

## BR-02 immutable mapping record requirements

Any future approved mapping artifact must be append-only/versioned and source-qualified. Minimum logical tuple: `(source_system_namespace, source_staff_id_token, target_system_namespace, target_identity_token, resolution_state, evidence_class, reviewer_role, reviewed_at, mapping_version)`. Enforce uniqueness for each source namespace/token to at most one target and each target to at most one source unless an approved account-merge exception is recorded. Conflicting rows must be rejected, not overwritten. Store raw key/token derivation material only in approved restricted custody; never in the application repo or ordinary audit logs.

Audit/history UI must preserve the recorded actor namespace and show a resolved current identity only when the approved mapping state is verified. Otherwise display a neutral legacy/system/unresolved label and redacted reference token. Historical financial actor columns remain unchanged. The resolver is display/provenance-only and cannot authenticate, grant roles, or authorize actions.
