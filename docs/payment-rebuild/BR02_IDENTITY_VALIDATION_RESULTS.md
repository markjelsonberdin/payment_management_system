# BR-02 Identity Validation Results

**Status: PENDING — no authorized sanitized extract or authoritative deployed Core identity DDL was supplied. BR-02 OPEN. G0 NO-GO; Phase 1 NOT AUTHORIZED.**

## Verified source/schema findings

- Current staff session identity is Core `users.id`, represented as integer `$_SESSION['user_id']`; this is a source-level fact documented in P0-D and Core auth analysis.
- No separate Payment-owned staff identity registry was found in the inspected current source. This is a repository-source finding, not proof about every deployed schema or service.
- The actor matrix documents 42 reference fields across 28 Payment tables. It separates staff actors, possible system/provider actors, student/domain references, and notification recipients. Some actor semantics remain ambiguous.
- The inspected Payment DDL uses numeric actor references without evidenced cross-database FKs to Core staff. Numeric type compatibility does not establish identity equivalence.
- Payment `students.student_id` is the Payment-local student key; `students.user_id` is an external Core/Registrar user reference. These namespaces must remain separate from staff actors.
- `docs/qa/sms2_core_test_schema.proposed.sql` is a proposed test schema only. It is not authoritative Core identity DDL and cannot be used to claim production key type/lifecycle or grants.

## Evidence availability

| Evidence | Availability | Verification status |
|---|---|---|
| Source-level Core session key use | Available in local source review | Source documented |
| 42-field actor reference matrix | Available | Source documented; field semantics require owner review |
| Payment schema actor column shape | Available in local source DDL | Source documented; deployed comparison pending |
| Authoritative deployed Core identity DDL | Not supplied in approved docs | PENDING; request DBA/Core Identity |
| Staff lifecycle / ID reuse policy | Not supplied | PENDING; request Core Identity/HR |
| Approved sanitized mapping extract | Not supplied or accessed | PENDING; no row analysis performed |
| One-to-one, duplicate, collision, ambiguous mappings | Requires extract | PENDING; no counts asserted |
| Orphan, disabled/deleted, reassigned identifiers | Requires extract and lifecycle history | PENDING; no counts asserted |
| Target Payment-owned ID candidates | No target registry exists in reviewed source | PENDING; no IDs proposed |

## Collision analysis

No actual staff records, actor values, raw IDs, or production database were accessed. Therefore all duplicate/collision/orphan/ambiguous/reassignment/lifecycle/namespace-conflict results remain **PENDING**. No zero counts or pass rates are claimed. See the existing `ID_COLLISION_ANALYSIS.md` for method and exact G0-05/06/07 requirements.

## Provisional architecture evaluation

The existing provisional recommendation remains the safer design, but it is not an approved implementation decision:

1. Mint future staff principals in a new Payment-owned namespace; do not seed from Core numeric IDs.
2. Resolve history through a source-qualified, versioned legacy actor resolver; never match by bare integer.
3. Keep historical actor columns and all financial rows unchanged.
4. Keep Payment `students.student_id` separate from external `students.user_id` and staff identities.
5. Resolver is read-only provenance/display, not authentication or authorization. Unresolved and former actors remain neutral labels until verified.

The mapping storage/schema and any dual-read/write transition require separate design and owner approval. No schema change is authorized here.

## Closure conditions

BR-02 cannot close until G0-05, G0-06, and G0-07 have their required evidence, all ambiguous cases are adjudicated, and Core Identity/HR, Security, DBA, Accounting, and QA approvals are recorded with provenance. The exact owner actions are in `BR02_OWNER_ACTIONS.md`.
