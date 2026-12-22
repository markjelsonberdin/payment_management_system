---
title: Phase 12 — Full System Testing & Staging UAT Report
date: 2026-12-21
status: complete
branch: full-fcking-rebuild-deadline-before-january
production_main_commit: 6b8cdf3b
ci_gate_suites_passed: 34
ci_gate_suites_failed: 0
tags:
  - sms2/phase-12
  - sms2/uat
  - sms2/backup-restore
  - sms2/cutover-readiness
aliases:
  - Phase 12 UAT Report
  - SMS2 Staging UAT Sign-Off
---

# Phase 12 — Full System Testing & Staging UAT Report

> [!success] Phase 11E + Phase 12 Verification Passed (`34 / 34` Unified CI Suites on Live MariaDB 11.8.8)
> All 5 end-to-end cross-service workflows, live `mariadb-dump` → clean restore `₱0.00` centavo parity drill, cross-portal UI consistency checks, and zero-anomaly audit passed with **0 failures** and **0 protected layout file modifications**. Production (`origin/main` at `6b8cdf3b`) remains completely untouched pending explicit Phase 13 owner approval. Linked from [[SMS2_REBUILD_PROGRESS_HUB|SMS2 Rebuild Progress Hub]].

## End-to-End Verification Topology

```mermaid
flowchart LR
    W1["Workflow 1 ✅\nAcademic Finance\nOR-05 Maker-Checker"]
    W2["Workflow 2 ✅\nPayment Ledger\nQRPh + Cash + V-01"]
    W3["Workflow 3 ✅\nPayment Concern +\nAUB Bank Recon"]
    W4["Workflow 4 ✅\nSchool Sales POS +\nSS-BR-11 Closing"]
    W5["Workflow 5 ✅\nSELECT-Only Reporting\n+ Anomaly Audit"]
    D6["Drill 6 ✅\nmariadb-dump → Restore\n₱0.00 Parity Gate"]

    W1 --> W2 --> W3 --> W4 --> W5 --> D6
```

## Verification Scorecard

| Suite / Gate | Assertions | Result | Evidence |
| --- | --- | --- | --- |
| **Phase 11E Cross-Portal UI Consistency** (`tests/phase11e-cross-portal-ui-regression.php`) | `9 / 9` | ✅ PASS | Zero Tailwind/Material CDN, zero inline alert banners, zero raw `alert()`/`confirm()`/`prompt()`, consistent `.mgr-header` & `.mgr-mobile-card` layouts across all 19 portal screens. |
| **Workflow 1 — Academic Finance (`OR-05`)** | `3 / 3` | ✅ PASS | Self-approval blocked (`403 SELF_APPROVAL_PROHIBITED`), distinct Manager approves Run → `APPROVED_PENDING_POSTING`, exact `200000` centavo (`₱2,000.00`) assessment verified. |
| **Workflow 2 — Payment Ledger (`V-01`)** | `3 / 3` | ✅ PASS | Live QRPh payment posted (`₱1,000.00`) + idempotent replay; Cashier walk-in (`OR-2026-120001`, `₱500.00`, tendered `₱600.00`, change `₱100.00`) updates `remaining_balance` to exact `₱500.00`. |
| **Workflow 3 — Concern + AUB Reconciliation** | `4 / 4` | ✅ PASS | Auto-assignment to on-duty Officer, Manual-Only OCR (`Not Scanned`), SLA paused on `Waiting for Bank Verification`, AUB CSV imported + SHA-256 duplicate rejected (`409`), shared 1-to-many bank row linked to concern. |
| **Workflow 4 — School Sales POS & Closing** | `3 / 3` | ✅ PASS | Online PayMongo hard-blocked (`422`), Cash-Only sale (`₱251.00`, change `₱49.00`), `SS-BR-11` Daily Cash Closing matches Opening `₱1,000.00` + Sales `₱251.00` with `₱0.00` variance. |
| **Workflow 5 — Security, Reporting & Audit** | `5 / 5` | ✅ PASS | MariaDB 11.8.8 engine rejects `DELETE` on `SELECT`-only reporting user; unsigned request rejected `401` + echoed `X-Correlation-Id`; Manager dashboard returns `₱1,500.00` collections / `₱500.00` remaining; separated `SCHOOL_SALES_ONLY` returns `₱251.00`; `LegacyAnomalyAuditor` confirms `0` blockers. |
| **Drill 6 — Live Backup & Restore Parity** | `3 / 3` | ✅ PASS | `mariadb-dump --single-transaction --routines --triggers` on both `p12_core_uat` & `p12_payment_uat` restored into clean DBs; `FinancialControlTotals::compareSnapshots()` passed with **`₱0.00` drift & `0` discrepancies**. |
| **Unified CI Gate (`scripts/run-phase-gate.php --with-mariadb`)** | **`34 / 34` suites** | ✅ PASS | Duration `1m57s`, `0` skipped, `0` failed, `0` protected layout files modified. |

## Phase 13 Cutover Readiness Checklist (Awaiting Owner Sign-Off)

- [x] Phases 0–10 core backend microservices verified on live MariaDB 11.8.8
- [x] Phases 11A–11E complete (`19 / 19` portal screens, zero protected layout edits)
- [x] Phase 12 full 5 E2E workflows + real backup-restore `₱0.00` parity drill passed
- [ ] **Owner Manual Action (Phase 13 Pre-Cutover):** Take live production backup of `pms_core_db` & `payment_db` and capture pre-cutover `scripts/db-migration-reconcile.php --mode=profile` snapshot
- [ ] **Owner Manual Action (HostForge Storage):** Review `7.4 GB / 10 GB` storage headroom (`2.6 GB` free) before enabling additional standalone service containers
- [ ] **Owner Explicit Approval:** Authorize merge of `full-fcking-rebuild-deadline-before-january` → `origin/main` and post-cutover `FinancialControlTotals` parity verification
