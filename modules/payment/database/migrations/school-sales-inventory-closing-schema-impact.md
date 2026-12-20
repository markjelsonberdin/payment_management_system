# Schema Impact — Phase 3A School Sales Inventory Ledger, Return Inspections & Daily Cash Closing

**Migration Set:** `school-sales-inventory-closing-{preflight,migration,validation,rollback}.sql`  
**Business Rules Covered:** `SS-BR-06`, `SS-BR-10`, `SS-BR-11`, `SS-BR-12` (`docs/school-sales-business-rules.md` v1.1).  
**Preserved Tables:** Zero destructive changes to `school_sale_categories`, `school_sale_items`, `school_sale_item_variants`, `school_sale_variant_prices`, `cash_sales`, `cash_sale_items`, or `cashier_sale_voids`.

## New Tables

1. **`school_sales_inventory` (InnoDB):** Current `available_qty >= 0` and configurable `low_stock_threshold` per `sale_variant_id`.
2. **`school_sales_inventory_movements` (InnoDB, append-only):** Immutable stock movement ledger (`INITIAL_STOCK`, `STOCK_IN`, `SALE_DEDUCTION`, `MANUAL_ADJUSTMENT`, `RETURN_RESTOCK`, `DAMAGE_REPORT`) with idempotency key, `balance_before`/`balance_after` invariant check, mandatory reason, and `BEFORE UPDATE`/`BEFORE DELETE` triggers.
3. **`school_sales_return_inspections` (InnoDB, append-only):** Records mandatory physical inspection (`RESELLABLE` vs `DAMAGED_NON_RESELLABLE`) for approved/executed void returns; enforces `restock_movement_id IS NOT NULL` for resellable restocks and `NULL` for damaged non-resellable returns, protected by append-only triggers.
4. **`school_sales_daily_closings` (InnoDB):** Daily Cash Closing per `(business_date, cashier_user_id)` tracking `opening_cash`, `cash_sales_total`, `approved_refunds_total`, `expected_cash`, `actual_cash`, `variance_amount`, independent Accounting Officer verification (`verified_by <> cashier_user_id`), and Accounting Manager discrepancy escalation/resolution (`resolved_by <> cashier_user_id`).
5. **`school_sales_closing_events` (InnoDB, append-only):** Immutable transition audit trail protected by `BEFORE UPDATE`/`BEFORE DELETE` triggers.
