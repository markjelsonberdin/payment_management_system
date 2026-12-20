# SMS2 — School Sales Business Rules Specification

**Version:** 1.1  
**Date:** 2026-12-20  
**Status:** Owner-Approved Business Rules (Aligned with Active `accounting_manager` Role)  
**System:** SMS2 Payment Management System (`markjelsonberdin/payment_management_system`)  
**Institution:** Bestlink College of the Philippines  
**Related Specifications:**
- [Overall Billing Process](sms2-billing-process.md)
- [Accounting Authority and RBAC Decision Record](accounting-authority-and-rbac-decisions.md)
- [Logical System Architecture](payment-rebuild/05-architecture/LOGICAL_SYSTEM_ARCHITECTURE.md)

---

# 1. Purpose and Scope

This document defines the authoritative business rules for the **School Sales** domain within the SMS2 Payment Management System.

School Sales manages the sale of physical school products and items to students, including:
- Product catalog management and flexible product categories.
- Effective-dated product pricing.
- Student eligibility rules.
- Inventory configuration, stock tracking, and movement history.
- Cashier checkout and **cash-only** transactions.
- Digital receipts and immutable transaction history.
- Refund and void request/approval workflows.
- Daily cash closing and independent cash reconciliation.
- Sales, inventory, and cash reconciliation reporting.

**Out of Scope:** Full procurement workflows (supplier management, purchase orders, vendor payables) are outside the current scope.

---

# 2. Roles and Responsibilities

| Role | Responsibility |
|---|---|
| **Accounting Admin (`accounting_admin`)** | Owns product categories, product catalog, effective-dated pricing, product activation/deactivation, initial inventory configuration, stock-in recording, and manual stock adjustments. |
| **Cashier (`cashier`)** | Owns all School Sales transactions, checkout, cash collection, physical product release, digital receipt issuance, stock discrepancy reporting, refund/void request submission, approved cash refund execution, and daily cash closing. |
| **Accounting Officer (`accounting_officer`)** | Performs independent daily cash reconciliation verification and financial monitoring. |
| **Accounting Manager (`accounting_manager`)** | **Active required canonical role (OR-01 / OR-04).** Reviews and approves or returns School Sales refund and void requests, and handles escalated/unresolved cash reconciliation discrepancies. |
| **System** | Performs exact decimal/centavo calculations, eligibility/stock validation, automatic stock deductions, digital receipt generation, and tamper-resistant audit recording. |

**Ownership Boundary:** Do not confuse product catalog ownership with transaction ownership. Accounting Admin manages *what* the school sells; Cashier manages *the actual selling process*; Accounting Officer independently verifies daily cash closing; Accounting Manager approves voids, refunds, and escalated discrepancies.

---

# 3. Product Catalog Rules

## 3.1 Product Categories (`SS-BR-01`)
Accounting Admin owns product category management and must be able to:
- Create categories.
- Rename categories.
- Deactivate categories.
- Organize categories.
- Assign products to categories.

Categories must be flexible and must **not** be hardcoded to Uniforms, Books, or School Supplies.

## 3.2 Product Information (`SS-BR-02`)
Products must support flexible, category-appropriate attributes without forcing every product to share identical fields. Supported fields include:
- Product name, category, description, SKU/product code, and image.
- Variants (size, color, type, and category-specific attributes such as book metadata).

## 3.3 Product Availability (`SS-BR-03`)
- Products must be explicitly activated by Accounting Admin before becoming available for purchase.
- Deactivated products must not appear as available for new sales while preserving historical transaction references.

---

# 4. Product Pricing Rules (`SS-BR-04`)

Accounting Admin owns product pricing.

- Maintain effective-dated price records.
- Historical prices must remain preserved.
- Completed transactions must permanently retain their original unit prices.
- Price changes must never modify historical transactions.
- Cashier cannot independently modify product prices.
- All monetary calculations must use integer centavos or exact `DECIMAL` arithmetic (never floating-point).

---

# 5. Student Eligibility (`SS-BR-05`)

School Sales must support both:
1. Automatic validation using authoritative student information.
2. Configurable eligibility rules per product.

Eligibility criteria may depend on course/program, year level, and student status.

---

# 6. Inventory Management (`SS-BR-06`)

Supported inventory capabilities:
- Initial stock configuration.
- Stock-in recording.
- Real-time available stock monitoring.
- Automatic stock deduction upon successful sale completion (within the sale transaction).
- Manual stock adjustments with mandatory documented reason.
- Low-stock alerts.
- Complete append-only inventory movement history.

**Division of Duties:**
- Accounting Admin owns inventory configuration, stock-in, and manual stock corrections.
- Cashier physically releases products and reports stock discrepancies or damaged items.

---

# 7. Cashier Operational Workflow and Cash-Only Payment Rules (`SS-BR-07`, `SS-BR-08`)

**Payment Method Rule:** **CASH ONLY.**

PayMongo QR Ph and all other digital/online payment methods are strictly excluded from School Sales. Partial payments are not supported.

**Mandatory Checkout Sequence:**
1. Validate selected products (active and valid).
2. Validate student eligibility (where applicable).
3. Validate available stock quantity.
4. Retrieve current effective product unit prices.
5. Calculate line subtotals and transaction total using exact centavo arithmetic.
6. Record cash received from the student.
7. Validate sufficient tender and calculate exact change.
8. Complete the transaction atomically.
9. Automatically deduct inventory and record stock movement.
10. Generate and persist the digital receipt.

---

# 8. Receipt and Transaction Records (`SS-BR-09`)

Every completed School Sales transaction must preserve:
- Unique transaction reference (and receipt reference compliant with BCP accounting terminology).
- Student information (where applicable).
- Itemized products, quantities, unit prices, and line subtotals.
- Transaction total.
- Payment method (`Cash`), cash received, and change.
- Cashier identification and exact transaction timestamp (`Asia/Manila`).

Completed transactions are immutable and must never be deleted or silently overwritten.

---

# 9. Refund and Void Management (`SS-BR-10`)

Any purchased product may be submitted for a refund or void if a valid reason is provided. Accounting Manager is the active, mandatory approval authority (OR-04).

**Workflow:**
1. Student requests a refund (or Cashier identifies a voidable error).
2. Cashier retrieves the original transaction.
3. Cashier records the mandatory reason and supporting details.
4. Cashier submits the refund/void request.
5. **Accounting Manager** independently reviews the request.
6. **Accounting Manager** approves or returns the request (with mandatory remarks when returned).
7. Upon approval, Cashier executes the cash refund or authorized void.
8. System records the refund/void transaction and updates audit history.

**Rules:**
- Valid reason is mandatory.
- Cashier cannot approve their own refund or void request.
- Do **not** assign temporary or fallback approval authority to Accounting Admin or Accounting Officer.
- Refunds/voids must reference the original transaction.
- Duplicate refunds/voids must be prevented (idempotency and status locks).
- Refund amount cannot exceed the eligible original transaction amount.
- Original transactions remain preserved and immutable.
- Returned physical products must undergo physical inspection; **only resellable returned products** may be restored to available stock (with an inventory movement record).
- All refund and void actions require a complete audit trail.

---

# 10. Cash Reconciliation (`SS-BR-11`)

Cashier owns cash collection and daily cash closing. Accounting Officer independently verifies daily reconciliation.

**Authoritative Formulas:**
- `Expected Cash = Opening Cash + Cash Sales - Approved Cash Refunds`
- `Variance = Actual Cash - Expected Cash`

**Workflow:**
1. Cashier records opening cash.
2. Cashier processes cash sales throughout the shift/day.
3. System tracks all cash sales and approved cash refunds.
4. Cashier counts actual physical cash at closing.
5. System calculates expected cash and variance.
6. Cashier submits the daily closing report.
7. Accounting Officer independently verifies the submitted figures against system records.
8. Any variance/discrepancy requires documented explanations.
9. Unresolved or significant discrepancies are escalated to **Accounting Manager**.

Never modify or delete completed sales transactions to artificially eliminate reconciliation discrepancies.

---

# 11. Reporting Requirements (`SS-BR-12`)

Provide RBAC-controlled reporting for:
- Daily sales summary.
- Product sales and category sales breakdowns.
- Cashier sales summaries.
- Cash collection and approved refund/void summaries.
- Inventory availability, stock movement history, and low-stock monitoring.
- Daily cash reconciliation and cash discrepancy reports.

School Sales revenue must remain clearly distinguishable from Student Tuition/Assessment collections in financial reports.

---

# 12. Business Rule Identifiers

| Rule ID | Summary |
|---|---|
| `SS-BR-01` | Accounting Admin owns flexible, non-hardcoded product categories. |
| `SS-BR-02` | Category-appropriate flexible product attributes and variants. |
| `SS-BR-03` | Explicit product activation required before sale; deactivated items unavailable for new sales. |
| `SS-BR-04` | Effective-dated historical pricing; immutable unit prices on completed sales; Cashier cannot edit prices. |
| `SS-BR-05` | Automatic student-data validation plus configurable per-product eligibility rules. |
| `SS-BR-06` | Inventory tracking with automatic sale deduction, Admin-owned stock-in/adjustments, low-stock alerts, and movement ledger. |
| `SS-BR-07` | Cash-only settlement; PayMongo QR Ph and digital payment methods strictly excluded; no partial payments. |
| `SS-BR-08` | Cashier owns checkout, cash collection, product release, and receipt issuance. |
| `SS-BR-09` | Immutable digital receipts and itemized transaction history following BCP accounting terminology. |
| `SS-BR-10` | Refund/void Maker-Checker: Cashier submits, Accounting Manager approves (OR-04), physical inspection before stock restoration. |
| `SS-BR-11` | Daily cash closing by Cashier, independent verification by Accounting Officer, discrepancy escalation to Accounting Manager. |
| `SS-BR-12` | RBAC-enforced sales, inventory, and cash reconciliation reporting separate from academic fee collections. |

---

# 13. Architecture Boundaries

Respect the SMS2 microservices-first target architecture (ADR-001 Hybrid):

1. **Product Catalog & Pricing Management** -> Owned by `Fee Catalogue & Policy` service (`school_sales.catalog.view/manage/activate`).
2. **School Sales Transactions & Receipts** -> Owned by `Collections & Cashier` service (`payment.school_sales`).
3. **Inventory Management** -> Logical inventory bounded context coordinated with Catalog (Admin configuration) and Cashier (atomic stock deduction on sale / restock on approved resellable return).
4. **Cash Reconciliation** -> Owned by `Collections & Cashier` with read-only verification by Accounting Officer and escalation to Accounting Manager.
5. **Reporting & Audit** -> Owned by `Reporting & Analytics` and `Audit & Operations` (per-service outbox).

Initially, these modules operate within the modular PHP application with strict table ownership and service contracts before independent service extraction.

---

# 14. Implementation Dependencies

- **Accounting Manager Role Integration:** Accounting Manager (`accounting_manager`) is an active, required canonical role (OR-01, OR-04). The role and void-approval backend (`CashierSaleVoidService.php` and migrations) exist on the Dec 14 feature branches (`feat/or03-money-core-2026-12-14`) and must be integrated and tested on the unified rebuild branch before enabling School Sales voids/refunds.
- **Inventory & Flexible Catalog Extensions:** Flexible dynamic product attributes, stock-in/adjustment ledger, low-stock alerts, and daily cash-closing/reconciliation tables must be designed via additive, preflighted migrations compatible with MariaDB 11.8.8.
- **BCP Receipt Terminology:** Official/Acknowledgment Receipt numbering and format remain subject to final BCP Accounting sign-off.
