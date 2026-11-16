# Payment Rebuild Progress Log

One line per task, newest last. Details are in each task's report under `docs/payment-rebuild/03-tests/`.

- 2026-11-14 Run E: lock-order test made reliable (150 ms polling, InnoDB information_schema cache rule); 50/50 runs, 3 restart cycles, full suite 5/5 PASS; no service change. Report: `03-tests/RUN-E_LOCK_ORDER_RELIABILITY.md`.
- 2026-11-14 FS-T5b: Academic Terms tab (API + tabbed Fee Setup page behind PAYMENT_FEE_SETUP_TABS_ENABLED); academic_term.manage explicit grant (local pms_core_db only); J5.16 current-AY rule added; suite 4/4, API 60, static 39, browser 26 PASS. Report: `03-tests/FS-T5b_REPORT.md`.
- 2026-11-14 FS-T1 Rev 4 (docs): OR-15, FS-01, FS-07, FS-09, OD-11, review fixes #1/#3/#4, NULL-passes-CHECK rule, row_version scope applied to the body. Report: `03-tests/FS-T1-Rev4_REPORT.md`.
- 2026-11-14 FS-T6: migration B applied on dev pms_payment_db (backup first); validation 60/60 twice (apply, rollback, re-apply); legacy fees unchanged; case-insensitive CHECK defect found and fixed. Report: `03-tests/FS-T6_REPORT.md`.
- 2026-11-14 FS-T7 (partial): FeeCatalogService + API + scope provider, 46 checks + 20/20 rename races, suite 5/5. **Fee Catalogue tab not built: STOP (no approved UI frame for FS-T7 to FS-T9).** Report: `03-tests/FS-T7_REPORT.md`.
- 2026-11-15 FS-T7 (tab): Fee Catalogue tab per the approved mockup; browser 19, static 39, suite 5/5 (x3). Report: `03-tests/FS-T7_REPORT.md`.
- 2026-11-15 FS-T8: FeeScheduleVersionService + API + Fee Schedule tab; schedule test 50 + 10/10 activation races, browser 19, suite 6/6. Report: `03-tests/FS-T8_REPORT.md`.
- 2026-11-15 FS-T9: Copy Schedule dialog (two steps, server preview); copy test 22, browser 8, suite 7/7. Report: `03-tests/FS-T9_REPORT.md`.
- 2026-11-15 FS-T10: legacy Fee Setup editor read-only (API refuses writes; editor controls, Legacy button, Optional/Manual/Required/free-text AY removed; banners removed); legacy 26, browser 9, dev legacy checksums unchanged, suite 7/7. Report: `03-tests/FS-T10_REPORT.md`.
- 2026-11-16 FS-T10c: Fee Setup backend regression runnable (test-DB seed with _test guard, rollback-only run, no float, per-session +08:00 and production sql_mode; 2 stale assertions replaced, not weakened); backend 55 x3 PASS, suite 7/7; FeeSetupService float use reported (146, 198, 564, 729-740, 894). Report: `03-tests/FS-T10c_REPORT.md`.
- 2026-11-16 M0: microservices transition baseline (docs and read-only analysis): service inventory (12 candidates -> 10 services + gateway, Receipt merged into Cashier), data ownership matrix (72 tables, file:line), 15 ranked boundary violations, deployment constraints with 10 owner questions, PROPOSED extraction plan (Notification, OCR worker, Fee Catalogue first; Billing/Ledger last), ADR-001 M0 findings appended. Report: `03-tests/M0_REPORT.md`.
