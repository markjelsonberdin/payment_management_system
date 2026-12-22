# Payment Domain Services & Business Functions (`modules/payment/includes/`)

All financial logic, validation, RBAC enforcement helpers, and inter-service contracts live in this directory (strictly blocked from direct HTTP access by `.htaccess`). Every financial path uses exact integer centavos via `PaymentMoney` / `LedgerMoney` — zero PHP floating-point arithmetic.

## Bounded Context Map

| Bounded Context | Location | Primary Services & Contracts |
|---|---|---|
| **Payment & Ledger (Financial Core — V-01 Closed)** | `ledger/` + root | `InProcessPaymentLedger`, `PaymentLedgerPosting` (SOLE writer to `payments`), `PaymentAllocationService`, `PaymentMoney`, `StudentCreditLedgerService`, `StudentBalanceReadModelService`, `OfficialReceiptService`, `PaymentTermCloseBlockerReader` |
| **Billing & Assessment (Financial Core — V-10 Closed)** | `billing/` + `billing/ready/` + root | `PublishedScheduleBillingWriter`, `ReadyBillingService`, `ReadyBillingApiController`, `BillingCorrectionRequestService` (OR-03), `BillingTermActivityReader`, `BillingStudentContextProvider` *(legacy `BillingService`, `FeeBillingWorkflow`, `ManagedBillingRunService`, `ManagedStandardAssessmentWriter` are retired -> `409 LEGACY_BILLING_RETIRED`)* |
| **Fee Catalogue & Academic Terms** | root | `AcademicTermService`, `AcademicTermApiController`, `FeeCatalogService`, `FeeScheduleVersionService`, `FeeSchedulePublishedReader` (`PublishedFeeScheduleReader`), `PaymentFeePolicyService`, `ConvenienceFeeService` |
| **School Sales (Cash-Only)** | root | `CashSaleService`, `SchoolSalesCategoryManagementService`, `SchoolSalesCatalogService`, `SchoolSalesInventoryService`, `SchoolSalesDailyClosingService`, `CashierSaleVoidService` (OR-04), `CashierSchoolSalesCatalogService` |
| **Payment Concerns & Evidence / OCR** | `ocr/` + root | `PaymentConcernWorkflowService`, `PaymentConcernAvailabilityService`, `PaymentConcernBankMatchingService`, `PaymentConcernService`, `OcrConfigurationService`, `ocr/ReceiptOcrProcessor`, `ocr/GoogleVisionOcrService`, `ocr/OcrUsageGuardService` |
| **Bank Reconciliation** | `bank_recon/` | `BankReconciliationService` (AUB CSV import, SHA-256 file & row dedup), `BankReconciliationWorkflowService` (matching, exceptions, 1-to-many concerns, completion/reopen) |
| **PayMongo Gateway** | `paymongo/` + root | `PayMongoService`, `PayMongoConfigurationService`, `PayMongoIntegrationSecurity`, `PaymentChannelService` |
| **Strangler API Gateway & Service Auth** | `gateway/` + root | `ServiceRequestAuthentication` (`S0-7`), `ServiceGatewayMiddleware`, `StranglerGatewayRouter`, `InternalHttpAdapters` |
| **Durable Outbox, Config & Health** | `outbox/` + root | `ServiceEventOutbox`, `OutboxDispatcher`, `ServiceSettingsRepository` (`V-09` closed), `SystemHealthService` |
| **Identity, RBAC, Security & Reporting** | root | `PaymentPersonnelService`, `PaymentPermissionManagementService`, `PaymentPermissionMatrixService`, `PaymentSecurityService`, `PaymentSecurityMonitoringService`, `PaymentSafeError`, `PaymentRateLimiter`, `PaymentNotificationService`, `AccountingReportingService`, `PaymentHistoryService`, `RegistrarStudentClient`, `RegistrarCohortClient` |
