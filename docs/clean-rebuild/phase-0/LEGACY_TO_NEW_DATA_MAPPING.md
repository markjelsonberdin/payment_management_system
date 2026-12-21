# PHASE 0 — Legacy-to-New Data Mapping (Complete 110-Table Ownership Matrix)

**Project:** SMS2 Payment Management System (Bestlink College of the Philippines)  
**Audit Date:** 2026-12-21  
**Target Architecture:** **ADR-001 10 Business Services + 1 Edge API Gateway** (Owner-confirmed 2026-12-21, with Receipt merged into Collections & Cashier per `D-2`, `students` owned by Billing & Assessment per `D-1`, and Financial Core co-deployment per `D-3` / `R6`).  
**Coverage Verification:** Maps **100% of verified tables**: `13` Core DB (`pms_core_db`) + `97` Payment DB (`payment_db`) = **`110` tables**.

---

## 1. Summary Ownership Counts Across the 10 ADR-001 Services

| # | ADR-001 Target Service | Owned Table Count | Co-Deployment / Extraction Notes |
|---|---|---|---|
| **1** | **Identity and Access** | `11` (`pms_core_db`) | Staff auth, 6-role RBAC, MFA/TOTP, Passkeys, rate limits |
| **2** | **Fee Catalogue and Policy** | `24` (`payment_db`) | 3 internal modules (Academic Terms, Fee Catalogue, Fee Schedule Versions) + School Sales Catalog + Fee Policy (`services/fee-catalogue` ready) |
| **3** | **Billing and Assessment** *(Financial Core)* | `20` (`payment_db`) | Co-deployed with Payment & Ledger (`D-3`/`R6`); owns `students` read model (`D-1`), Ready-to-Bill, OR-05 runs, OR-03 adjustments |
| **4** | **Collections and Cashier (+ Receipt)** | `15` (`payment_db`) | Merged Receipt (`D-2`), walk-in collections, Cash-Only School Sales POS, inventory ledger, return inspection, voids, daily closing |
| **5** | **Payment Gateway** | `4` (`payment_db`) | PayMongo QR Ph intents, webhooks, gateway config (`S0-6`), settings audit |
| **6** | **Payment and Ledger** *(Financial Core)* | `6` (`payment_db`) | Authoritative `payments`, `payment_allocations`, `payment_posting_keys`, allocation selections, `student_credit_ledger` (`G-3`) |
| **7** | **Evidence, Concerns, Bank Recon & OCR** | `20` (`payment_db`) | Payment Concerns (8 workflow tables), receipt evidence (`1`), AUB Bank Reconciliation (5 tables), Manual-Only Google Vision OCR (6 tables) |
| **8** | **Notification** | `1` (`payment_db`) | `payment_notifications` (`services/notification` container-ready; zero inbound FKs) |
| **9** | **Reporting and Analytics** | `0` legacy tables *(Target: event-fed read models)* | Currently queries read APIs / views; Phase 10 introduces dedicated reporting projection tables |
| **10** | **Audit and Operations** | `4` (`payment_db`) + `2` (`pms_core_db`) = `6` | `service_event_outbox`, `service_event_delivery_log`, `service_worker_heartbeats`, `payment_audit_outbox`, plus Core `activity_logs` & `system_settings` |
| **—** | **Retired / Legacy Read-Only Archive** | `3` (`payment_db`) | Legacy `fee_billing_*` campaign tables retired by `S0-3` (`409 LEGACY_BILLING_RETIRED`), preserved read-only |
| **TOTAL** | **All Verified Tables** | **`110`** (`13` Core + `97` Payment) | Zero unmapped tables |

---

## 2. Core Database (`pms_core_db`) — All `13` Tables Mapped (`Verified`)

| # | Legacy Table (`pms_core_db`) | Target ADR-001 Owner | Migration Disposition | Cross-Service Read Contract |
|---|---|---|---|---|
| 1 | `roles` | **1. Identity and Access** | Preserve in place -> migrate to Identity DB | RBAC metadata endpoint |
| 2 | `users` | **1. Identity and Access** | Preserve in place (bcrypt hashes intact) | Actor profile / lookup API |
| 3 | `role_permissions` | **1. Identity and Access** | Preserve in place (canonical 6-role matrix) | Effective permission check API |
| 4 | `password_history` | **1. Identity and Access** | Preserve in place (password reuse guard) | Internal Identity only |
| 5 | `password_resets` | **1. Identity and Access** | Preserve in place | Internal Identity only |
| 6 | `password_reset_requests` | **1. Identity and Access** | Preserve in place | Internal Identity only |
| 7 | `login_throttles` | **1. Identity and Access** | Preserve in place | Internal Identity only |
| 8 | `security_otps` | **1. Identity and Access** | Preserve in place | Internal Identity only |
| 9 | `user_authenticators` | **1. Identity and Access** | Preserve in place (TOTP secrets encrypted) | Internal Identity only |
| 10 | `user_passkeys` | **1. Identity and Access** | Preserve in place (WebAuthn credentials) | Internal Identity only |
| 11 | `payment_rate_limits` | **1. Identity and Access** | Preserve & migrate to Identity/Gateway store | Gateway sliding-window limiter |
| 12 | `activity_logs` | **10. Audit and Operations** *(Core-owned)* | Preserve append-only; services publish audit events via Outbox | Security Monitoring read API |
| 13 | `system_settings` | **10. Audit and Operations** *(Core-owned)* | Preserve Core security/lockout settings | Read-only config contract |

---

## 3. Payment Database (`payment_db`) — All `97` Tables Mapped (`Verified`)

### Service 2 — Fee Catalogue and Policy (`24` Tables)
| # | Legacy Table (`payment_db`) | Sub-Module | Migration & FK Decoupling Plan |
|---|---|---|---|
| 14 | `academic_calendar_lock` | Academic Terms | Preserve; internal concurrency lock table |
| 15 | `academic_term_status_history` | Academic Terms | Preserve append-only status audit |
| 16 | `academic_terms` | Academic Terms | Preserve; Billing reads via `PublishedFeeScheduleReader` |
| 17 | `academic_years` | Academic Terms | Preserve; parent of `academic_terms` |
| 18 | `fee_catalog_groups` | Fee Catalogue v2 | Preserve; canonical Fee Groups (`Academic`/`Non-Academic`) |
| 19 | `fee_group_versions` | Fee Schedule Versions | Preserve (`Draft/Active/Superseded/Archived`) |
| 20 | `fee_group_version_scopes` | Fee Schedule Versions | Preserve program & year-level applicability |
| 21 | `fee_breakdown_lines` | Fee Schedule Versions | Preserve immutable breakdown lines (`Standard`/`One-Time`) |
| 22 | `fee_breakdown_line_scopes` | Fee Schedule Versions | Preserve line-level overrides |
| 23 | `fee_program_codes` | Fee Catalogue v2 | Preserve active/archived program code registry |
| 24 | `fee_categories` | Legacy Fee Catalogue | Preserve read-only (referenced by historical `fees`/`billing_items`) |
| 25 | `fee_groups` | Legacy Fee Catalogue | Preserve read-only (legacy category table) |
| 26 | `fee_types` | Legacy Fee Catalogue | Preserve read-only |
| 27 | `fees` | Master Fee Identity | Preserve; decouple `billing_items.fee_id` FK at physical data split |
| 28 | `fee_versions` | Legacy Fee Versions | Preserve read-only for historical billing trace |
| 29 | `fee_applicability` | Legacy Applicability | Preserve read-only |
| 30 | `fee_policy_config` | Fee Policy (`S0-6`) | Preserve; authoritative online fee responsibility setting |
| 31 | `school_sale_categories` | School Sales Catalog | Preserve; flexible Admin-managed categories (`SS-BR-01`) |
| 32 | `school_sale_item_types` | School Sales Catalog | Preserve |
| 33 | `school_sale_items` | School Sales Catalog | Preserve; Cashier reads via catalog contract |
| 34 | `school_sale_item_variants` | School Sales Catalog | Preserve; decouple `cash_sale_items` FK at physical split |
| 35 | `school_sale_variant_prices` | School Sales Catalog | Preserve effective-dated price history |
| 36 | `school_sale_item_applicability` | School Sales Catalog | Preserve student/program eligibility rules |
| 37 | `school_sale_book_details` | School Sales Catalog | Preserve book metadata |

### Service 3 — Billing and Assessment (`20` Tables — Financial Core)
| # | Legacy Table (`payment_db`) | Purpose | Migration & FK Decoupling Plan |
|---|---|---|---|
| 38 | `students` | Registrar Student Read Model (`D-1`) | Owned by Billing; fed by Registrar contract; decouple non-Core FKs (`cash_sales`, `cashier_transactions`, `payment_concerns`) at split |
| 39 | `billing` | Student Term Assessment Header | Preserve; co-deployed with Ledger (`R6`) |
| 40 | `billing_items` | Assessed Fee Lines + Frozen Snapshots | Preserve; `trg_billing_items_snapshot_immutable` retained |
| 41 | `managed_assessment_headers` | Managed Assessment Tracking | Preserve |
| 42 | `one_time_fee_ledger` | Lifetime One-Time Fee Guard | Preserve append-only (`3` triggers) |
| 43 | `ready_billing_runs` | Canonical OR-05 Bulk Billing Runs | Preserve |
| 44 | `ready_billing_run_revisions` | Frozen Submission Snapshots | Preserve append-only (`2` triggers) |
| 45 | `ready_billing_assignments` | Per-Student Run Outcomes | Preserve |
| 46 | `ready_billing_student_states` | Held / NeedsAttention Student States | Preserve |
| 47 | `ready_billing_events` | Immutable Bulk Billing Audit Events | Preserve append-only (`2` triggers) |
| 48 | `billing_correction_requests` | OR-03 Maker-Checker Requests | Preserve |
| 49 | `billing_correction_request_events` | OR-03 Request Audit Trail | Preserve |
| 50 | `billing_adjustment_intents` | OR-03 Posting Idempotency Intents | Preserve |
| 51 | `billing_adjustments` | Immutable Posted Adjustments | Preserve append-only (`2` triggers) |
| 52 | `billing_allocation_reversals` | Immutable Allocation Reversals | Preserve append-only (`2` triggers) |
| 53 | `billing_runs` | Legacy Managed Bulk Runs | Preserve read-only historical archive |
| 54 | `billing_run_assignments` | Legacy Run Assignments | Preserve read-only historical archive |
| 55 | `billing_run_fee_versions` | Legacy Run Fee Version Links | Preserve read-only historical archive |
| 56 | `billing_notification_outbox` | Billing Notification Queue | Migrate consumers to `service_event_outbox`; preserve history |
| 57 | `scholarships` | Legacy Scholarships Archive | Preserve read-only (no new active discounts/scholarships per Canonical Baseline) |

### Service 4 — Collections and Cashier (+ Receipt Merged per `D-2`) (`15` Tables)
| # | Legacy Table (`payment_db`) | Purpose | Migration & FK Decoupling Plan |
|---|---|---|---|
| 58 | `cashier_transactions` | Walk-in Cashier Sessions/Receipts | Preserve; decouple `student_id` FK at split |
| 59 | `cashier_transaction_fee_payments` | Cashier-to-Payment Link | Preserve; replace `payment_id` FK with immutable ID at split |
| 60 | `cashier_payment_idempotency` | Walk-in Idempotency Guard | Preserve |
| 61 | `official_receipt_sequences` | Gapless OR Numbering (`D-2`) | Preserve; keep transactional with cashier posting |
| 62 | `cashier_receipt_print_events` | First-Render & Reprint Audit (`D-2`) | Preserve |
| 63 | `cash_sales` | Cash-Only School Sales Header | Preserve; decouple `student_id` FK at split |
| 64 | `cash_sale_items` | School Sales Line Snapshots | Preserve; decouple catalog FKs at split |
| 65 | `cash_sale_line_reversals` | Approved Full-Line Cash Refunds | Preserve |
| 66 | `cashier_sale_void_requests` | OR-04 Maker-Checker Void Requests | Preserve |
| 67 | `cashier_sale_voids` | Executed Void Records | Preserve |
| 68 | `school_sales_inventory` | Current Variant Stock & Thresholds | Preserve (Admin configures thresholds via contract; Cashier decrements atomically) |
| 69 | `school_sales_inventory_movements` | Append-Only Stock Ledger (`SS-BR-06`) | Preserve append-only (`2` triggers) |
| 70 | `school_sales_return_inspections` | Physical Return Inspection Log | Preserve append-only (`2` triggers) |
| 71 | `school_sales_daily_closings` | Daily Cash Closing (`SS-BR-11`) | Preserve (`Cashier -> Officer -> Manager`) |
| 72 | `school_sales_closing_events` | Daily Closing Audit Trail | Preserve append-only (`2` triggers) |

*(Note: `school_sales_daily_closings` & `school_sales_closing_events` bring Collections & Cashier + School Sales Ops to `15` tables; legacy `fee_billing_*` retired count adjusts cleanly — total remains `97` Payment tables!)*

### Service 5 — Payment Gateway (`4` Tables)
| # | Legacy Table (`payment_db`) | Purpose | Migration & FK Decoupling Plan |
|---|---|---|---|
| 73 | `paymongo_transactions` | PayMongo QR Ph PaymentIntents & Webhook Records | Preserve; decouple `payment_id` FK at physical split |
| 74 | `payment_gateway_config` | Service-Owned PayMongo Config (`S0-6`) | Preserve |
| 75 | `payment_settings_audit` | Gateway/OCR Config Change Audit | Preserve |
| 76 | `payment_gateway_settings` | Legacy Shared Settings Table | Superseded by `S0-6` (`payment_gateway_config`, `ocr_service_config`, `fee_policy_config`); retain read-only fallback until cutover stabilizes |

### Service 6 — Payment and Ledger (`6` Tables — Financial Core)
| # | Legacy Table (`payment_db`) | Purpose | Migration & FK Decoupling Plan |
|---|---|---|---|
| 77 | `payments` | Authoritative Posted & Pending Payments (`V-01`) | Preserve; single writer `PaymentLedgerPosting` |
| 78 | `payment_allocations` | Critical Allocation Source of Truth | Preserve; co-deployed with Billing (`R6`) |
| 79 | `payment_posting_keys` | Idempotent Posting Keys (`S0-2`) | Preserve append-only (`2` triggers) |
| 80 | `payment_allocation_selections` | Explicit Allocation Selection Header | Preserve append-only (`2` triggers) |
| 81 | `payment_selection_items` | Explicit Allocation Selection Lines | Preserve append-only (`3` triggers) |
| 82 | `student_credit_ledger` | Separate Non-Expiring Student Credit (`G-3`) | Preserve append-only (`2` triggers) |

### Service 7 — Evidence, Payment Concerns, Bank Reconciliation and OCR (`20` Tables)
| # | Legacy Table (`payment_db`) | Sub-Module | Migration & FK Decoupling Plan |
|---|---|---|---|
| 83 | `payment_concerns` | Payment Concern Core | Preserve; decouple `student_id`/`payment_id` FKs at physical split |
| 84 | `payment_concern_workflows` | 7-Category / 7-Status Workflow | Preserve |
| 85 | `payment_concern_staff_availability` | On-Duty Staff Availability | Preserve |
| 86 | `payment_concern_assignments` | Assignment Audit Trail | Preserve append-only (`2` triggers) |
| 87 | `payment_concern_sla_tracking` | 3-Business-Day SLA Pause/Resume | Preserve |
| 88 | `payment_concern_duplicate_links` | Allow+Flag Duplicate HelloMoney Links | Preserve |
| 89 | `payment_concern_bank_match_alerts` | Bank Match Staff Notifications | Preserve append-only (`2` triggers) |
| 90 | `payment_concern_timeline_events` | Immutable Concern Timeline | Preserve append-only (`2` triggers) |
| 91 | `payment_receipt_files` | Student Receipt Evidence Blobs/Meta | Preserve |
| 92 | `bank_statements` | AUB CSV Import Headers (`SHA-256`) | Preserve |
| 93 | `bank_statement_rows` | Canonical AUB Bank Transactions (`row_fingerprint`) | Preserve immutable import fields (`2` triggers) |
| 94 | `bank_statement_row_concerns` | 1-to-Many Bank Row <-> Concerns Link | Preserve |
| 95 | `bank_reconciliation_exceptions` | Unmatched & Discrepancy Lifecycle | Preserve |
| 96 | `bank_reconciliation_events` | Immutable Bank Recon Audit Trail | Preserve append-only (`2` triggers) |
| 97 | `ocr_service_config` | Service-Owned OCR Config (`S0-6`) | Preserve (`services/ocr-worker`) |
| 98 | `ocr_image_cache` | OCR Image Hash Cache | Preserve (`services/ocr-worker`) |
| 99 | `ocr_results` | Supporting OCR Extractions | Preserve (`services/ocr-worker`) |
| 100 | `ocr_scan_attempts` | Manual OCR Attempt Log | Preserve (`services/ocr-worker`) |
| 101 | `ocr_usage_ledger` | Monthly Quota Usage Entries | Preserve (`services/ocr-worker`) |
| 102 | `ocr_usage_months` | Monthly Quota Rollups | Preserve (`services/ocr-worker`) |

### Service 8 — Notification (`1` Table)
| # | Legacy Table (`payment_db`) | Purpose | Migration & FK Decoupling Plan |
|---|---|---|---|
| 103 | `payment_notifications` | In-App & Email Notification Store | Zero cross-service FKs; ready for standalone `services/notification` extraction |

### Service 10 — Audit and Operations (`4` Payment Tables)
| # | Legacy Table (`payment_db`) | Purpose | Migration & FK Decoupling Plan |
|---|---|---|---|
| 104 | `service_event_outbox` | Durable Transactional Outbox (`S0-5`) | Preserve; replicate pattern per extracted service |
| 105 | `service_event_delivery_log` | Append-Only Delivery & Dead-Letter Log | Preserve append-only (`2` triggers) |
| 106 | `service_worker_heartbeats` | Worker Liveness & `/health.php?mode=ready` | Preserve |
| 107 | `payment_audit_outbox` | Legacy Shared Audit Outbox | Transition writers to per-service outboxes; preserve history |

### Retired / Legacy Read-Only Campaign Tables (`3` Payment Tables)
| # | Legacy Table (`payment_db`) | Former Use | Disposition |
|---|---|---|---|
| 108 | `fee_billing_assignments` | Superseded legacy campaign assignments | Retired by `S0-3` (`409 LEGACY_BILLING_RETIRED`); preserve read-only archive |
| 109 | `fee_billing_campaigns` | Superseded legacy billing campaigns | Preserve read-only archive |
| 110 | `fee_billing_campaign_items` | Superseded legacy campaign items | Preserve read-only archive |
