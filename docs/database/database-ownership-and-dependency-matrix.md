# SMS2 Database Ownership and Dependency Matrix

**Status: proposed ownership model from repository evidence; owner approval pending.** This document does not authorize schema changes or database consolidation.

Record unresolved owner decisions in the [database approval decision register](database-approval-decision-register.md); this matrix is not an approval record.

## Ownership matrix

| Domain | Proposed authoritative owner | Repository evidence | Dependencies / unresolved decisions |
|---|---|---|---|
| User identity and credentials | Core `sms2_db` | `config/database.php`; `includes/authentication.php`; installer documentation | Missing approved Core baseline. Confirm complete user columns, FKs, indexes, and lifecycle/security tables. |
| Core roles and shared module grants | Core `sms2_db` (`roles`, `role_permissions`) | Installer seeds; `smsNormalizeRoleKey()`, `smsRolePermissionLookupKeys()` and permission queries in `includes/authentication.php` | Installer seeds legacy `admin`/`finance`; compatibility with current Payment roles requires owner approval. |
| Sessions and authentication security | Core `sms2_db` plus PHP session runtime | Authentication/session helpers, `includes/security-workflow.php`, `includes/totp.php`, `includes/passkey.php` | Determine approved persistence/generation fields, session invalidation contract, and complete baseline table set. |
| Shared configuration | Core `system_settings` for system-wide settings; Payment gateway/OCR configuration in Payment | Installer settings seed; `payment_gateway_settings` usage in Payment APIs/services | Approve ownership of each setting and keep secrets out of schema exports/test fixtures. |
| Shared activity audit | Core `activity_logs` for shared authentication/admin events | `includes/audit.php`; installer audit seed; auth and user-management calls | Confirm required columns/indexes and audit-retention policy in Core baseline. |
| Payment financial records | Payment `payment_db` | `modules/payment/database/db_connect.php`; Payment service and API SQL | Complete Payment baseline absent; do not use full/populated dumps or incremental scripts as substitute. |
| Payment-specific authorization | Core role identity plus Payment permission bundles/grants | `paymentRolePermissionBundles()` in `includes/authentication.php`; `role_permissions` queries; Payment MIS admin APIs | Policy spans Core role identity and Payment module authorization. Confirm exact grant storage/ownership and avoid role-name assumptions. |
| Payment concern review and OCR evidence | Payment `payment_concerns`, `ocr_results`, and OCR support tables | `PaymentConcernService`, OCR services, MIS-5B migration/preflight/schema-impact | `payment_concerns` and `ocr_results` are pre-existing parents; OCR migration is additive. Verify exact baseline definitions and quota FKs. |
| Payment durable audit/outbox | Payment audit/outbox tables plus Core activity logging where application calls require it | Payment migration notes and services | Distinguish financial transaction audit ownership from shared user/admin audit; retention and delivery policy need approval. |
| Cross-database actor references | Snapshot identifiers in Payment records where documented | OCR schema-impact note explicitly says Core user identifiers are snapshots without cross-database FKs | Do not add cross-database FKs or move identity tables without a separate architecture decision. |
| Application-to-database connection boundary | Core and Payment PDO connections | `config/database.php`, `modules/payment/database/db_connect.php` | `SMS2_DB_*`/`PAYMENT_DB_*` preferred, but both retain `DB_*` fallbacks. Test configuration must explicitly set and independently verify both targets. |

## Integration assumptions to verify on approved test baselines

1. Core `users.role_key` resolves through `roles.role_key`, as used by login joins. Exact nullability, FK rules, and storage engine remain baseline questions.
2. Core permission queries expect `role_permissions` fields including role key, module key, and a granted value. Installer and RBAC preflight files provide additional shape expectations; the approved baseline must reconcile them.
3. Payment role bundles are code-defined, while explicit grants/revocations are queried from the shared permission store. Verify the intended composition and fail-closed behavior for each canonical role.
4. Payment workflows use transactions and `SELECT ... FOR UPDATE`; table engines and relevant indexes must support required locking semantics.
5. Payment concern OCR uses existing `payment_concerns` and `ocr_results`. OCR-specific support tables refer back to those objects and to one another using defined FK/key types.
6. Payment API integrations use the independent Payment PDO connection; shared login/session identity is obtained through Core. Do not infer that sharing an ID namespace creates an approved cross-database FK.
7. Some migration files target Core despite residing in the Payment migrations directory. Scope must be determined from each file header and SQL, not directory name alone.

## Decisions requiring approval

- Confirm Core and Payment ownership and authoritative baseline source.
- Approve current canonical role mapping, treatment of `admin` and `finance`, and any compatibility/conversion migration.
- Approve audit-table ownership and which events must be written to Core versus Payment outbox/audit tables.
- Approve whether user identifiers remain snapshots in Payment and prohibit cross-database constraints absent a design review.
- Approve explicit per-database environment configuration and remove ambiguity from legacy DB fallbacks in isolated test setup.
- Approve MariaDB version, charset/collation, InnoDB and locking requirements, and migration/recovery sequence.

## Boundary

This matrix is a repository-derived proposal, not a DBA sign-off or schema contract. Keep database initialization blocked until the approval checklist is complete.
