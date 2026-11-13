# P0-D Approval Checklist — Historical Staff Identity Mapping

**Status:** Pending. Do not mark G0 approved. The collision analysis is pending an authorized sanitized extract.

| ID | Approval / evidence required | Owner(s) | Status |
|---|---|---|---|
| ID-01 | Confirm authoritative current Core `users.id` SQL type, uniqueness/sequence behavior, and whether IDs can be reused; provide current schema-only DDL | Core Identity + DBA | Pending; repository lacks authoritative current Core DDL |
| ID-02 | Confirm authoritative staff identity key independent of username/email and source of role/lifecycle history | Core Identity + HR | Pending |
| ID-03 | Confirm whether a current Payment-owned staff principal registry exists outside this checkout; document ID type and ownership if so | MIS + DBA | Pending; none found in inspected source |
| ID-04 | Approve each of the 42 actor/reference field classifications; especially nullable/system/batch/recipient fields | Accounting + MIS + DBA | Draft classifications in `ACTOR_IDENTITY_REFERENCE_MATRIX.csv` |
| ID-05 | Approve the sanitized read-only extract scope, pseudonymization method, keyed HMAC custody, retention and reviewer access | Security + DBA + Privacy owner | Pending; no extract created |
| ID-06 | Confirm mapping extract excludes names, emails, usernames, credentials, MFA/passkeys, student financial values and raw IDs | Security + Privacy owner | Pending |
| ID-07 | Run aggregate one-to-one, duplicate, collision, orphan, disabled/deleted, reassignment and namespace analysis | Core Identity + DBA + QA | Pending; no mapping data available |
| ID-08 | Adjudicate every conflict/manual case with immutable evidence; prevent same-number fallback | Core Identity/HR + Accounting | Pending |
| ID-09 | Approve the provisional source-qualified resolver design and explicit treatment of former/system/unresolved actors | MIS + Accounting + Security | Pending |
| ID-10 | Confirm `students.student_id` Payment-local and `students.user_id` external Core/Registrar remain separate in all schemas/contracts | Registrar + Payment owner + QA | Source schema distinction confirmed; contract review pending |
| ID-11 | Design future Payment staff ID format, session subject, role snapshot and audit attribution; separately approve additive storage compatibility | MIS + Security + DBA | Pending; no schema change authorized |
| ID-12 | Confirm historical actor columns and financial records remain unchanged; define checksum and row-count proof | Accounting + QA + DBA | Pending |
| ID-13 | Define migration tests for collision, orphan, deleted/disabled, reassigned, NULL/system, cross-namespace equality, student separation, resolver outage and no-write behavior | QA + Security | Pending |
| ID-14 | Approve rollback: disable new auth/resolver path, revoke new sessions, preserve append-only mapping evidence, restore prior auth without actor rewrite | Release + MIS + DBA | Pending |
| ID-15 | Obtain separate RBAC policy sign-off; identity mapping must not imply role/permission grants or superadmin rights | MIS + Accounting + Security | Pending; P0-C RBAC sign-off is still outstanding |
| ID-16 | Confirm deployed SHA, cutover rehearsal, backups/restore, release owner and explicit production gate | Release + DBA | Pending; G0 not approved |

## Sign-off record

- Core Identity / HR: __________________________ Date: __________
- Accounting: __________________________________ Date: __________
- MIS / Payment owner: _________________________ Date: __________
- Security / Privacy: __________________________ Date: __________
- DBA: _________________________________________ Date: __________
- QA / Release: _________________________________ Date: __________
- Sanitized analysis artifact reference (restricted): __________________________
- Approved exceptions and expiry: ___________________________________________

No signatures or extract are present. This checklist is not authorization to access production data, migrate accounts, or perform a cutover.

## BR-02 evidence status
- [ ] Approved Core identity DDL/schema-only metadata and ID lifecycle attestation supplied by DBA/Core Identity.
- [ ] Security/Privacy approves extract fields, HMAC custody, destination, retention, and reviewers.
- [ ] Core Identity/HR produces authorized sanitized extract under controlled access; no raw IDs/PII leave custody.
- [ ] QA completes duplicate/collision/ambiguity/orphan/disabled/deleted/reassignment/namespace analysis and records only safe aggregates in restricted evidence.
- [ ] Accounting approves historical display and confirms actor fields/financial rows remain unchanged.
- [ ] MIS/Core Identity, Security, DBA, Accounting, QA approve the provisional resolver/mapping policy and rollback tests.

BR-02 remains OPEN; G0-05/G0-06/G0-07 remain pending or blocked. No extract, production query, or migration was performed.

