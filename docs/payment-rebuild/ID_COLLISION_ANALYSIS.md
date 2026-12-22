# P0-D — ID Collision and Orphan Analysis

**Result:** **PENDING — no approved sanitized identity extract available.** No collision, orphan, reassignment, duplicate or disabled-actor count is asserted. G0 remains **NOT APPROVED**.

## Evidence reviewed without accessing account records

- Static actor inventory: 42 actor/reference fields across 28 Payment tables in `00-baseline/actor_reference_inventory.csv`.
- Static student identity inventory: Payment `students.student_id` is labeled a Payment-local key; `students.user_id` is labeled external SMS2/Registrar identity in `00-baseline/student_identity_fields.csv`.
- Local Payment schema fragment `modules/payment/database/payment_db-05.sql` and local migration definitions were inspected as schema text only. Most actor fields are numeric unsigned soft references; there are no evidenced cross-database FKs from these actor fields to Core `users.id`.
- Core auth source treats current identity as integer `users.id` / session `user_id`; current authoritative deployed Core DDL and staff records were not available or queried.
- No user rows, private ID mapping, student records, payment records, or production database were read.

## Finding by question

| Check | Result | Why |
|---|---|---|
| Same-ID identity consistency | Pending | No approved source/target identity mapping extract. Numeric equality is not proof of person equivalence. |
| Duplicate actor IDs within Core | Pending | Would require authorized aggregate/tokenized Core identity data. |
| Numeric collisions across Core, legacy references, target | Pending | Need shared keyed collision tokens or controlled protected analysis. |
| Missing/deleted/disabled historical actors | Pending | No account lifecycle data was inspected. Keep historical IDs unresolved until proven. |
| Reassigned/reused IDs | Pending | Requires authoritative staff identifier/history; username/email or numeric equality alone is insufficient. |
| Orphan historical references | Pending | Actor values were not read or joined to identity rows. |
| Multiple source namespaces | Confirmed as a design requirement | Core user IDs, Payment-local student IDs, external student `user_id`s, and future Payment-owned staff IDs are distinct domains. Some Payment actor references likely store Core IDs, but field-level certainty varies; see `ACTOR_IDENTITY_REFERENCE_MATRIX.csv`. |
| NULL/zero/system sentinel meaning | Pending by field | Schema nullability and code paths do not establish historical sentinel values. NULL must not be silently mapped to a user. |

## Required authorized analysis method

1. Approve the source systems, exact tables/columns, date/as-of scope, reviewer list, and purpose. Use a read-only database account or an approved sanitized schema/identity extract; no production write privileges.
2. Generate the tokenized extract as defined in `STAFF_ID_MAPPING_SPEC.md`. The HMAC secret remains with the authorized extractor; no raw IDs, PII, secrets or financial rows leave the protected environment.
3. Compare same-source duplicate tokens, approved identity-match tokens, and cross-source numeric-collision tokens. Count one-to-one, one-to-many, many-to-one, orphan, disabled/deleted, reused and unknown mappings separately.
4. Produce counts and pseudonymous case IDs only. Have Core Identity/HR adjudicate conflicts; Accounting confirms the immutable historical interpretation; Security approves the data handling.
5. Keep all original actor columns untouched. Store a reviewed, versioned mapping artifact only in an approved restricted location; publish only aggregate outcomes and decisions into this repository.
6. Repeat the validation against the target identity registry before cutover and compare counts/checksums. Block affected routes if unresolved actors could be attributed to another person.

## Why no result was fabricated

The local files provide field names and schema declarations, not an approved authorized mapping of actual current staff accounts to historical actor values. Inferring collisions from AUTO_INCREMENT values, schema types, fixtures, IDs shown in tests, or unrelated synthetic data would be invalid and could expose or misattribute staff. Therefore no collision rate or mapping success estimate is reported.

## BR-02 result state and exact blockers

The authorized identity extract and authoritative current Core identity DDL were not supplied among the approved documentation reviewed. `docs/qa/sms2_core_test_schema.proposed.sql` is explicitly a proposed test schema and cannot establish production Core `users` DDL, deployed keys, or identity lifecycle behavior. The companion compatibility report describes test-schema work; it is not an authoritative staff identity schema export.

| G0 blocker | Evidence required | Result now |
|---|---|---|
| G0-05 — Sanitized staff-ID mapping evidence | Approved restricted extract with namespace/source ID token, stable identity token, role/lifecycle and supported target token | PENDING; no extract supplied or accessed |
| G0-06 — Collision/duplicate/orphan verification | Read-only aggregate analysis from approved extract and actor-reference token set; adjudication of all ambiguous cases | PENDING; no counts asserted |
| G0-07 — Authoritative Core identity DDL and lifecycle | DBA-approved schema-only Core auth/identity DDL or metadata plus Core Identity/HR attestation of key/reuse/lifecycle semantics | PENDING; proposed test DDL is not sufficient |

No collision, duplicate, orphan, disabled/deleted, reassignment or namespace-conflict result is zero or passed. The data to calculate those results is unavailable. Do not close BR-02 or these G0 blockers on design documentation alone.
