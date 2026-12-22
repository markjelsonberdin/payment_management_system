# BR-02 Owner Actions — Staff Identity Evidence

**BR-02 is OPEN. No owner approval or actual identity extract is on file.**

| Owner | Required action / evidence | Safe handling | Completion evidence |
|---|---|---|---|
| Core Identity / HR | Supply authoritative identity key definition, role history, lifecycle states, disabled/deleted behavior, and ID reuse/reassignment policy; produce only the approved extract | Approve purpose/scope first; immutable HR key held by trusted extractor; raw IDs and PII remain in protected system | Dated schema/semantics attestation and restricted extract reference; no raw identity values in repo |
| DBA | Provide current Core auth/identity schema-only DDL/metadata (`users`, role/permission tables, identity-related FKs/unique constraints and session/MFA relationship metadata as approved); attest source environment/date | Read-only export, schema only, no user inserts; sanitize host/account/definer details; protected delivery | Versioned sanitized DDL/metadata with server/version and DBA provenance; reviewed as authoritative current source |
| Security / Privacy | Approve minimum columns, HMAC/token generation and independent key custody, authorized reviewers, destination, retention/deletion, and risk handling | Key stays outside extract/repo; pseudonymous output treated as sensitive; access logged | Dated approval with exact extract version/scope and custody controls |
| Accounting | Confirm semantics for the 42 actor fields affecting financial/audit history; approve historical display, former/unresolved actor handling, and prohibition on rewriting financial rows | Review field classifications and aggregate reference counts only; no student/payment rows in extract | Signed field-classification and immutable-history decision |
| QA | After extract authorization, run repeatable offline checks for duplicate stable keys, one-to-one mapping, numeric collisions, ambiguity, orphans, disabled/deleted/reassigned IDs and namespace conflicts | Restricted offline environment; publish aggregates and pseudonymous case refs only | Reproducible script/version, result counts and adjudication list in approved restricted store |
| MIS / Payment owner | Approve new Payment identity namespace and resolver as provisional architecture; ensure resolver cannot grant auth or permissions | Design review only until G0; no code/migration in this work item | Signed architecture decision and behavior requirements |
| Release / Deployment | Keep Phase 1/cutover gated; define future rollback and preserve prior auth until explicit authorization | No account changes or production migration before separate approval | Recorded gate decision after all G0 requirements close |

## Extract manifest fields

Record extractor owner role, approval reference, source namespace(s), as-of time, schema version/hash, token algorithm/version, key-custody reference (not key value), row counts, filters, and reviewer access. Do not include names, email, usernames, raw numeric IDs, passwords, MFA/passkey secrets, tokens, student identifiers, or financial facts. Proposed target identity tokens must remain blank unless immutable evidence supports a candidate.

## Approval questions

1. Core Identity/HR: What is the immutable canonical staff key, and can it be reused or reassigned?
2. DBA: Which exact Core DDL artifact is authoritative for the current environment, and what is its effective date/version?
3. Security: Who holds the HMAC keys and where may tokenized evidence be reviewed and retained?
4. Accounting: Are all 42 field classifications and neutral unresolved-history labels acceptable?
5. QA: Which controlled procedure and reviewer independently attest one-to-one/collision/orphan results?
6. MIS/Payment: Does the owner approve independent Payment staff IDs plus source-qualified read-only historical resolution, subject to evidence and schema approval?

Until these actions are complete, do not mark BR-02 or G0-05/06/07 resolved.
