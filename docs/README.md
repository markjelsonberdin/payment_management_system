# SMS2 Payment Management System — Documentation Index

**Repository:** `markjelsonberdin/payment_management_system`  
**Active Rebuild Branch:** `full-fcking-rebuild-deadline-before-january`  
**Last Updated:** 2026-12-20  
**Language Policy:** All repository documentation (`.md` files) is maintained strictly in professional English.

---

## 1. Master Rebuild Blueprint & Governance

| Document | Purpose |
|---|---|
| [../CLAUDE.md](../CLAUDE.md) | Permanent engineering rules, 6-role RBAC baseline, financial integrity invariants, security standards, and Git/production safety rules. |
| [SMS2_REBUILD_MASTER_VISION.md](SMS2_REBUILD_MASTER_VISION.md) | End-to-end rebuild architecture vision covering existing features, unmerged branch inventory, remaining backend/frontend/security/API/DB work, and microservices integration plan. |
| [SMS2_PRE_JANUARY_ROADMAP.md](SMS2_PRE_JANUARY_ROADMAP.md) | Unified Phase-based Pre-January Rebuild & Microservices Transition Roadmap (Phases 1–6 completed & verified). |
| [SMS2_PRODUCTION_CUTOVER_RUNBOOK.md](SMS2_PRODUCTION_CUTOVER_RUNBOOK.md) | Ordered production migration, pre-migration backup (`@@log_bin = 0`), HostForge `G0` parity, smoke verification, and rollback runbook. |
| [SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md](SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md) | Cross-group REST integration handoff guide for Student Portal, Registrar, Enrollment, and SMS2 Core (`/api/v1` HMAC-SHA256 contracts). |
| [accounting-authority-and-rbac-decisions.md](accounting-authority-and-rbac-decisions.md) | Owner-approved role authority matrix (`OR-01` through `OR-05`) establishing `accounting_manager` and strict Maker-Checker separation. |

---

## 2. Authoritative Module Business Specifications

| Module | Document | Status |
|---|---|---|
| **Overall Billing Process** | [sms2-billing-process.md](sms2-billing-process.md) | Approved Baseline (v1.1, 2026-12-20) |
| **Fee Setup** | [sms2-fee-setup-specification.md](sms2-fee-setup-specification.md) | Approved Baseline (v1.1, 2026-12-20) |
| **School Sales** | [school-sales-business-rules.md](school-sales-business-rules.md) | Approved Baseline (v1.1, 2026-12-20) |
| **Payment Concerns & OCR** | [sms2-payment-concern-specification.md](sms2-payment-concern-specification.md) | Approved Baseline (v1.1, 2026-12-20, Option A) |

---

## 3. Financial Calculation & OR-03 Adjustment Specifications

| Document | Purpose |
|---|---|
| [or03-financial-calculation-foundation.md](or03-financial-calculation-foundation.md) | Exact-centavo formulas, gross/effective assessed amounts, net allocations, Student Credit separation, and historical as-of reporting (`Asia/Manila`). |
| [or03-financial-adjustment-technical-specification.md](or03-financial-adjustment-technical-specification.md) | Compensating adjustments, evidence requirements, exact-version Manager approval, and atomic posting contracts. |
| [accounting-officer-correction-catalogue.md](accounting-officer-correction-catalogue.md) | Scoped catalogue of permitted Accounting Officer corrections and approval boundaries. |
| [or03-financial-calculation-design-phase4-3b.md](or03-financial-calculation-design-phase4-3b.md) | Technical design for exact-money core, immutable posting events, and shared read models. |
| [or03-runtime-and-draft-revision-implementation.md](or03-runtime-and-draft-revision-implementation.md) | Runtime notes for Managed Billing Draft revision history and OR-03 approval intent. |
| [or03-database-verification-phase3.md](or03-database-verification-phase3.md), [or03-financial-formula-audit.md](or03-financial-formula-audit.md), [or03-ledger-and-balance-audit.md](or03-ledger-and-balance-audit.md) | Supporting local schema and calculation audits. |

---

## 4. Microservices Architecture, APIs, Integrations & Security

| Document | Purpose |
|---|---|
| [payment-rebuild/01-decisions/ADR-001_MICROSERVICES_FIRST_HYBRID.md](payment-rebuild/01-decisions/ADR-001_MICROSERVICES_FIRST_HYBRID.md) | Approved microservices-first Hybrid architecture decision. |
| [payment-rebuild/05-architecture/LOGICAL_SYSTEM_ARCHITECTURE.md](payment-rebuild/05-architecture/LOGICAL_SYSTEM_ARCHITECTURE.md) | Target 10-service logical topology, BPA-to-service mapping, external integrations, and inter-service contracts. |
| [payment-rebuild/05-architecture/API_CONTRACT_CATALOGUE.md](payment-rebuild/05-architecture/API_CONTRACT_CATALOGUE.md) | Proposed `/api/v1` external and `/internal/v1` service REST contracts. |
| [payment-rebuild/05-architecture/DATA_OWNERSHIP_MATRIX.md](payment-rebuild/05-architecture/DATA_OWNERSHIP_MATRIX.md) | Strict per-service database table ownership and boundary violation remediation plan. |
| [payment-rebuild/05-architecture/SECURITY_ARCHITECTURE.md](payment-rebuild/05-architecture/SECURITY_ARCHITECTURE.md) | Boundary security controls and S0-7 HMAC-signed service identity specification. |
| [payment-rebuild/05-architecture/SERVICE_INVENTORY.md](payment-rebuild/05-architecture/SERVICE_INVENTORY.md), [BOUNDARY_VIOLATIONS.md](payment-rebuild/05-architecture/BOUNDARY_VIOLATIONS.md), [DEPLOYMENT_CONSTRAINTS.md](payment-rebuild/05-architecture/DEPLOYMENT_CONSTRAINTS.md), [EXTRACTION_PLAN.md](payment-rebuild/05-architecture/EXTRACTION_PLAN.md) | Service inventory, HostForge deployment constraints, and phased extraction sequence. |
| [google-ocr-rest-migration-boundary.md](google-ocr-rest-migration-boundary.md) | Google Cloud Vision OCR ownership, shared services, quota guards, and manual-scan boundary. |

---

## 5. Historical Technical Decisions, Migrations & Verification Evidence

- **Academic Year & Term Decisions:** [payment-rebuild/01-decisions/J5_Master_Register_J5.1-J5.50.md](payment-rebuild/01-decisions/J5_Master_Register_J5.1-J5.50.md)
- **Fee Setup Technical Register (FS-01..FS-09):** [payment-rebuild/01-decisions/FS_Fee_Setup_Decisions_FS-01_to_FS-09.md](payment-rebuild/01-decisions/FS_Fee_Setup_Decisions_FS-01_to_FS-09.md) *(superseded on terminology/hierarchy by `docs/sms2-fee-setup-specification.md`)*
- **Tuition Enrollment Priority (TU-1/TU-2):** [payment-rebuild/01-decisions/TU_Tuition_Enrollment_Priority_2026-12-03.md](payment-rebuild/01-decisions/TU_Tuition_Enrollment_Priority_2026-12-03.md)
- **Rebuild Progress Log & Test Reports:** [payment-rebuild/PROGRESS.md](payment-rebuild/PROGRESS.md) and `docs/payment-rebuild/03-tests/`
- **SDD Technical References:** [sdd/specs/SPEC-20-billing-and-assessment.md](sdd/specs/SPEC-20-billing-and-assessment.md) and [sdd/specs/SPEC-30-payment-history-and-ledger.md](sdd/specs/SPEC-30-payment-history-and-ledger.md)
- **Migration Impact Notes:** `database/migrations/*.md` and `modules/payment/database/migrations/*.md`
