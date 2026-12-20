# SMS2 Payment Management System — Documentation Index

**Repository:** `markjelsonberdin/payment_management_system`  
**Active Rebuild Branch:** `full-fcking-rebuild-deadline-before-january`  
**Last Updated:** 2026-12-21  
**Language Policy:** All repository documentation (`.md` files) is maintained strictly in professional English.

---

## 1. Master Rebuild Blueprint, Roadmap & Operations (`docs/roadmap/`)

| Document | Purpose |
|---|---|
| [../CLAUDE.md](../CLAUDE.md) | Permanent engineering rules, 6-role RBAC baseline, financial integrity invariants, security standards, and Git/production safety rules. |
| [../README.md](../README.md) | Repository directory architecture showing clean separation of REST APIs, Portal APIs, Domain Services, and Extraction Packages. |
| [roadmap/SMS2_REBUILD_MASTER_VISION.md](roadmap/SMS2_REBUILD_MASTER_VISION.md) | End-to-end rebuild architecture vision and Phase 1–7 completion inventory (v3.1). |
| [roadmap/SMS2_PRE_JANUARY_ROADMAP.md](roadmap/SMS2_PRE_JANUARY_ROADMAP.md) | Unified Phase-based Pre-January Rebuild & Microservices Transition Roadmap (`S0-1..S0-8`, `V-00..V-14`, Phases 1–7 completed & live on Staging). |
| [roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md](roadmap/SMS2_PRODUCTION_CUTOVER_RUNBOOK.md) | Ordered production migration, pre-migration backup (`@@log_bin = 0`), HostForge `G0` parity, 6-role smoke verification, and rollback runbook. |

---

## 2. External & Internal REST API Integration (`docs/api/`)

| Document | Purpose |
|---|---|
| [api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md](api/SMS2_CROSS_GROUP_REST_INTEGRATION_GUIDE.md) | Cross-group REST integration handoff guide for Student Portal, Registrar, Enrollment, and SMS2 Core (`/api/v1` HMAC-SHA256 contracts). |
| [../api/v1/README.md](../api/v1/README.md) | External REST API controller separation map (`/api/v1/controllers/*`). |
| [../internal/v1/README.md](../internal/v1/README.md) | Internal service-to-service REST contracts map (`/internal/v1/controllers/*`). |

---

## 3. Authoritative Module Business Specifications (`docs/specs/`)

| Module | Document | Status |
|---|---|---|
| **Canonical Business Rules Baseline** | [specs/SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md](specs/SMS2_CANONICAL_BUSINESS_RULES_BASELINE.md) | **Owner-Locked Master Baseline (`Finalized` / `Implementation` / `Pending`)** |
| **Accounting Authority & RBAC** | [specs/accounting-authority-and-rbac-decisions.md](specs/accounting-authority-and-rbac-decisions.md) | Approved Baseline (`OR-01`..`OR-05`) |
| **Overall Billing Process** | [specs/sms2-billing-process.md](specs/sms2-billing-process.md) | Approved Baseline (v1.1) |
| **Fee Setup** | [specs/sms2-fee-setup-specification.md](specs/sms2-fee-setup-specification.md) | Approved Baseline (v1.1) |
| **School Sales** | [specs/school-sales-business-rules.md](specs/school-sales-business-rules.md) | Approved Baseline (v1.1) |
| **Payment Concerns & OCR** | [specs/sms2-payment-concern-specification.md](specs/sms2-payment-concern-specification.md) | Approved Baseline (v1.1, Option A) |
| **Google OCR Boundary** | [specs/google-ocr-rest-migration-boundary.md](specs/google-ocr-rest-migration-boundary.md) | Approved Baseline |
| **UI/UX & Responsive Design System** | [specs/SMS2_MASTER_UI_UX_DESIGN_SYSTEM.md](specs/SMS2_MASTER_UI_UX_DESIGN_SYSTEM.md) | Approved Baseline (Production MIS Admin UI + `smsPopup` zero-banner rules) |

---

## 4. Financial Calculation & OR-03 Adjustment Specifications (`docs/or03/`)

| Document | Purpose |
|---|---|
| [or03/or03-financial-calculation-foundation.md](or03/or03-financial-calculation-foundation.md) | Exact-centavo formulas, gross/effective assessed amounts, net allocations, Student Credit separation, and historical as-of reporting (`Asia/Manila`). |
| [or03/or03-financial-adjustment-technical-specification.md](or03/or03-financial-adjustment-technical-specification.md) | Compensating adjustments, evidence requirements, exact-version Manager approval, and atomic posting contracts. |
| [or03/accounting-officer-correction-catalogue.md](or03/accounting-officer-correction-catalogue.md) | Scoped catalogue of permitted Accounting Officer corrections and approval boundaries. |
| [or03/or03-financial-calculation-design-phase4-3b.md](or03/or03-financial-calculation-design-phase4-3b.md) | Technical design for exact-money core, immutable posting events, and shared read models. |
| [or03/or03-runtime-and-draft-revision-implementation.md](or03/or03-runtime-and-draft-revision-implementation.md) | Runtime notes for Managed Billing Draft revision history and OR-03 approval intent. |
| [or03/or03-database-verification-phase3.md](or03/or03-database-verification-phase3.md), [or03/or03-financial-formula-audit.md](or03/or03-financial-formula-audit.md), [or03/or03-ledger-and-balance-audit.md](or03/or03-ledger-and-balance-audit.md) | Supporting local schema and calculation audits. |

---

## 5. Microservices Architecture, History & Verification (`docs/payment-rebuild/` & `docs/sdd/`)

| Document | Purpose |
|---|---|
| [payment-rebuild/01-decisions/ADR-001_MICROSERVICES_FIRST_HYBRID.md](payment-rebuild/01-decisions/ADR-001_MICROSERVICES_FIRST_HYBRID.md) | Approved microservices-first Hybrid architecture decision. |
| [payment-rebuild/05-architecture/LOGICAL_SYSTEM_ARCHITECTURE.md](payment-rebuild/05-architecture/LOGICAL_SYSTEM_ARCHITECTURE.md) | Target 10-service logical topology, external integrations, and inter-service contracts. |
| [payment-rebuild/05-architecture/API_CONTRACT_CATALOGUE.md](payment-rebuild/05-architecture/API_CONTRACT_CATALOGUE.md) | External `/api/v1` and internal `/internal/v1` REST contract catalogue. |
| [payment-rebuild/05-architecture/DATA_OWNERSHIP_MATRIX.md](payment-rebuild/05-architecture/DATA_OWNERSHIP_MATRIX.md) | Strict per-service database table ownership and `D-4` DB user split decision. |
| [payment-rebuild/05-architecture/SECURITY_ARCHITECTURE.md](payment-rebuild/05-architecture/SECURITY_ARCHITECTURE.md) | Boundary security controls and S0-7 HMAC-signed service identity specification. |
| [payment-rebuild/05-architecture/EXTRACTION_PLAN.md](payment-rebuild/05-architecture/EXTRACTION_PLAN.md) & [BOUNDARY_VIOLATIONS.md](payment-rebuild/05-architecture/BOUNDARY_VIOLATIONS.md) | Extraction order and boundary violation closure status. |
| [payment-rebuild/PROGRESS.md](payment-rebuild/PROGRESS.md) | Chronological engineering progress and test verification log. |
| [sdd/specs/SPEC-20-billing-and-assessment.md](sdd/specs/SPEC-20-billing-and-assessment.md) & [sdd/specs/SPEC-30-payment-history-and-ledger.md](sdd/specs/SPEC-30-payment-history-and-ledger.md) | Software design technical specifications. |
