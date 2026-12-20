-- Phase 3C (Bank Reconciliation Rebuild) — Post-Migration Validation
DELIMITER //
BEGIN NOT ATOMIC
    DECLARE n INT;
    SELECT COUNT(*) INTO n FROM information_schema.tables
      WHERE table_schema=DATABASE()
        AND table_name IN ('bank_statement_row_concerns','bank_reconciliation_exceptions','bank_reconciliation_events')
        AND engine='InnoDB';
    IF n<>3 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C validation failed: expected 3 new InnoDB tables.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.triggers
      WHERE trigger_schema=DATABASE()
        AND trigger_name IN (
            'trg_bsr_immutable_import_fields',
            'trg_bsr_no_delete',
            'trg_brev_no_update',
            'trg_brev_no_delete'
        );
    IF n<>4 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C validation failed: expected 4 immutability triggers.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.statistics
      WHERE table_schema=DATABASE()
        AND table_name='bank_statement_rows'
        AND index_name='uq_bsr_row_fingerprint'
        AND non_unique=0;
    IF n<>1 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C validation failed: missing uq_bsr_row_fingerprint.';
    END IF;
    SELECT COUNT(*) INTO n FROM information_schema.statistics
      WHERE table_schema=DATABASE()
        AND table_name='bank_statement_rows'
        AND index_name='uq_bank_row_concern';
    IF n<>0 THEN
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Bank Reconciliation Phase 3C validation failed: legacy 1-to-1 uq_bank_row_concern still exists.';
    END IF;
END//
DELIMITER ;
SELECT 'BANK_RECON_PHASE3C_VALIDATION_PASS' result;
