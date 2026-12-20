-- Phase 3B (Payment Concern Rebuild & Bank Reconciliation Integration) — Post-Migration Validation
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN (
            'payment_concern_workflows',
            'payment_concern_duplicate_links',
            'payment_concern_staff_availability',
            'payment_concern_assignments',
            'payment_concern_timeline_events',
            'payment_concern_sla_tracking',
            'payment_concern_bank_match_alerts'
        )
        AND engine='InnoDB';
    IF n<>7 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B validation failed: expected 7 InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers
      WHERE trigger_schema=DATABASE()
        AND trigger_name IN (
            'trg_pca_no_update',
            'trg_pca_no_delete',
            'trg_pcte_no_update',
            'trg_pcte_no_delete',
            'trg_pcbma_no_update',
            'trg_pcbma_no_delete'
        );
    IF n<>6 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B validation failed: expected 6 append-only triggers.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.columns
      WHERE table_schema=DATABASE()
        AND table_name='payment_concerns'
        AND column_name='ocr_status'
        AND column_type LIKE '%Not Scanned%';
    IF n<>1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Payment Concern Phase 3B validation failed: payment_concerns.ocr_status missing Not Scanned value.';
    END IF;
END//
DELIMITER ;
SELECT 'PAYMENT_CONCERN_PHASE3B_VALIDATION_PASS' result;
