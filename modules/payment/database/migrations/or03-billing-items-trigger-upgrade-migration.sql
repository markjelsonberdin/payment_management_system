-- OR-03 Billing Items Trigger Upgrade Migration (HIGH-10)
-- Upgrades `before_billing_items_update` on base production schemas (`payment_db-05.sql` / `payment_db_triggers.sql`)
-- to incorporate immutable `billing_adjustments` (DEBIT/CREDIT), `billing_allocation_reversals`, and
-- `student_credit_ledger` (`CREDIT_APPLICATION`), allowing legitimate payments on OR-03 DEBIT-reopened items
-- without triggering SQLSTATE 45000 ("Paid amount cannot exceed billing item amount.").
-- Also drops legacy Batch-4J CHECK constraints on `billing_items` that conflict with OR-03 DEBIT reopenings.

ALTER TABLE `billing_items` DROP CONSTRAINT IF EXISTS `chk_billing_items_paid_not_over_amount`;
ALTER TABLE `billing_items` DROP CONSTRAINT IF EXISTS `chk_billing_items_remaining_consistent`;

DROP TRIGGER IF EXISTS `before_billing_items_update`;

DELIMITER ;;
CREATE TRIGGER `before_billing_items_update` BEFORE UPDATE ON `billing_items` FOR EACH ROW BEGIN
    DECLARE v_net_adj DECIMAL(12,2) DEFAULT 0.00;
    DECLARE v_reversed DECIMAL(12,2) DEFAULT 0.00;
    DECLARE v_credit_app DECIMAL(12,2) DEFAULT 0.00;
    DECLARE v_effective DECIMAL(12,2) DEFAULT 0.00;
    DECLARE v_net_paid DECIMAL(12,2) DEFAULT 0.00;

    SELECT COALESCE(SUM(CASE WHEN adjustment_type = 'DEBIT' THEN ABS(amount) ELSE -ABS(amount) END), 0.00)
      INTO v_net_adj
      FROM billing_adjustments
     WHERE billing_item_id = NEW.billing_item_id;

    SELECT COALESCE(SUM(reversed_amount), 0.00)
      INTO v_reversed
      FROM billing_allocation_reversals
     WHERE billing_item_id = NEW.billing_item_id;

    SELECT COALESCE(SUM(amount), 0.00)
      INTO v_credit_app
      FROM student_credit_ledger
     WHERE entry_type = 'CREDIT_APPLICATION'
       AND applied_billing_item_id = NEW.billing_item_id;

    SET v_effective = GREATEST(0.00, NEW.amount + v_net_adj);
    SET v_net_paid = GREATEST(0.00, NEW.paid_amount - v_reversed);

    IF (v_net_paid + v_credit_app) > v_effective THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Paid amount cannot exceed billing item amount.';
    END IF;

    SET NEW.remaining_amount = GREATEST(0.00, v_effective - v_net_paid - v_credit_app);

    IF NEW.remaining_amount <= 0 THEN
        SET NEW.status = 'Paid';
    ELSEIF (v_net_paid + v_credit_app) > 0 THEN
        SET NEW.status = 'Partial';
    ELSE
        SET NEW.status = 'Unpaid';
    END IF;
END;;
DELIMITER ;
