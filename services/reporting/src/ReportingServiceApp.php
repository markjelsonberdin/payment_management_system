<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentMoney.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentReportingScope.php';
require_once __DIR__ . '/../../../modules/payment/includes/AccountingReportingPeriod.php';
require_once __DIR__ . '/../../../modules/payment/includes/AccountingReportingService.php';
require_once __DIR__ . '/../../../modules/payment/includes/AccountingOfficerDashboardService.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentAdminReportingService.php';
require_once __DIR__ . '/../../../modules/payment/includes/SchoolSalesDailyClosingService.php';

/**
 * Phase 10 (Reporting & Analytics Service): Strictly READ-ONLY HTTP App.
 *
 * Enforces:
 * - GET-only routes; zero DML/DDL mutations; runs under least-privilege `SELECT`-only `svc_reporting` DB grants.
 * - Zero PHP float casts (`PaymentMoney` integer centavos for financial oversight metrics).
 * - Role-scoped read isolation via S0-7 HMAC scopes:
 *     * `reporting:manager:read`        -> Financial oversight, collections, CSV export
 *     * `reporting:officer:read`        -> Operational billing queue dashboard (no financial oversight leakage)
 *     * `reporting:admin:read`          -> Fee setup & term readiness + online gateway config
 *     * `reporting:school-sales:read`   -> Strictly separated `SCHOOL_SALES_ONLY` reconciliation report
 *     * `reporting:reconciliation:read` -> Bank reconciliation statement & row status metrics
 * - CSV export neutralizes spreadsheet formula injection (`=`, `+`, `-`, `@`, tab, CR).
 */
final class ReportingServiceApp
{
    private const MAX_CENTAVOS = 999999999999;

    private readonly AccountingReportingService $accounting;
    private readonly AccountingOfficerDashboardService $officerDashboard;
    private readonly PaymentAdminReportingService $adminDashboard;
    private readonly SchoolSalesDailyClosingService $schoolSalesReport;
    private readonly ServiceHttpKernel $kernel;

    public function __construct(
        private readonly PDO $pdo,
        private readonly ServiceGatewayMiddleware $middleware,
        ?ServiceStructuredLogger $logger = null
    ) {
        $this->accounting = new AccountingReportingService($pdo);
        $this->officerDashboard = new AccountingOfficerDashboardService($pdo);
        $this->adminDashboard = new PaymentAdminReportingService($pdo);
        $this->schoolSalesReport = new SchoolSalesDailyClosingService($pdo);
        $this->kernel = new ServiceHttpKernel('sms2-reporting-service', $logger);
        $this->registerRoutes();
    }

    public function handle(GatewayHttpRequest $request): GatewayHttpResponse
    {
        return $this->kernel->handle($request);
    }

    private function registerRoutes(): void
    {
        // 1. Accounting Manager — Full Financial Oversight Dashboard (exact centavos)
        $this->kernel->addRoute('GET', '#^/internal/v1/reporting/dashboards/manager$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'reporting:manager:read');
            $ay = trim((string) ($req->query['academic_year'] ?? ''));
            $sem = trim((string) ($req->query['semester'] ?? ''));
            if ($ay === '' || !in_array($sem, ['1st', '2nd', 'Summer'], true)) {
                $latest = $this->pdo->query('SELECT academic_year, semester FROM billing ORDER BY academic_year DESC, billing_id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
                $ay = $ay !== '' ? $ay : (string) ($latest['academic_year'] ?? '');
                $sem = in_array($sem, ['1st', '2nd', 'Summer'], true) ? $sem : (string) ($latest['semester'] ?? '1st');
            }

            $netAssessed = '0.00';
            $outstanding = '0.00';
            $officialCollections = '0.00';
            $assessmentCount = 0;

            if ($ay !== '') {
                $bStmt = $this->pdo->prepare(
                    "SELECT COUNT(*) AS cnt,
                            COALESCE(SUM(total_amount - COALESCE(discount_amount, 0)), 0) AS net_assessed,
                            COALESCE(SUM(CASE WHEN billing_status IN ('Unpaid', 'Partial') THEN remaining_balance ELSE 0 END), 0) AS outstanding
                     FROM billing
                     WHERE academic_year = ? AND semester = ?"
                );
                $bStmt->execute([$ay, $sem]);
                $bRow = $bStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $assessmentCount = (int) ($bRow['cnt'] ?? 0);
                $netAssessed = self::exactMoneyString((string) ($bRow['net_assessed'] ?? '0.00'));
                $outstanding = self::exactMoneyString((string) ($bRow['outstanding'] ?? '0.00'));

                $cStmt = $this->pdo->prepare(
                    'SELECT COALESCE(SUM(pa.allocated_amount), 0) AS collected
                     FROM payment_allocations pa
                     JOIN payments p ON p.payment_id = pa.payment_id
                     JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
                     JOIN billing b ON b.billing_id = bi.billing_id
                     WHERE ' . PaymentReportingScope::officialCondition('p') . '
                       AND b.academic_year = ? AND b.semester = ?'
                );
                $cStmt->execute([$ay, $sem]);
                $officialCollections = self::exactMoneyString((string) ($cStmt->fetchColumn() ?: '0.00'));
            }

            $pendingBulk = (int) $this->pdo->query("SELECT COUNT(*) FROM ready_billing_runs WHERE status IN ('SUBMITTED', 'RESUBMITTED')")->fetchColumn();
            $pendingVoids = (int) $this->pdo->query("SELECT COUNT(*) FROM cashier_sale_void_requests WHERE status = 'Pending'")->fetchColumn();
            $openConcerns = (int) $this->pdo->query("SELECT COUNT(*) FROM payment_concern_workflows WHERE workflow_status NOT IN ('Resolved', 'Rejected')")->fetchColumn();
            $recon = $this->loadBankReconciliationSummary();

            return ServiceJsonResponse::ok([
                'service' => 'sms2-reporting-service',
                'timezone' => AccountingReportingPeriod::TIMEZONE,
                'scope' => ['academic_year' => $ay, 'semester' => $sem],
                'financial_overview' => [
                    'net_assessed_amount' => $netAssessed,
                    'outstanding_balance' => $outstanding,
                    'official_academic_collections' => $officialCollections,
                    'assessment_record_count' => $assessmentCount,
                ],
                'approval_queue' => [
                    'pending_bulk_billing_runs' => $pendingBulk,
                    'pending_school_sale_voids' => $pendingVoids,
                ],
                'reconciliation_summary' => [
                    'statements_total' => $recon['statements']['total'],
                    'statements_in_progress' => $recon['statements']['in_progress'],
                    'statements_completed' => $recon['statements']['completed'],
                    'open_exceptions' => $recon['rows']['exception'],
                ],
                'payment_concerns_summary' => [
                    'open_concerns' => $openConcerns,
                ],
            ], $caller->correlationId);
        });

        // 2. Accounting Officer — Operational Billing Dashboard (zero financial oversight leakage)
        $this->kernel->addRoute('GET', '#^/internal/v1/reporting/dashboards/officer$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'reporting:officer:read');
            $actorId = isset($req->query['actor_user_id']) && ctype_digit((string) $req->query['actor_user_id'])
                ? (int) $req->query['actor_user_id']
                : null;
            try {
                $data = $this->officerDashboard->load($req->query, $actorId);
            } catch (InvalidArgumentException $e) {
                return ServiceJsonResponse::error(422, 'INVALID_DASHBOARD_SCOPE', $e->getMessage(), $caller->correlationId);
            }
            unset($data['ok']);
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-reporting-service'], $data),
                $caller->correlationId
            );
        });

        // 3. Accounting Admin — Term Readiness & Online Gateway Telemetry
        $this->kernel->addRoute('GET', '#^/internal/v1/reporting/dashboards/admin$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'reporting:admin:read');
            try {
                $gatewayOverview = $this->adminDashboard->load($req->query);
            } catch (InvalidArgumentException $e) {
                return ServiceJsonResponse::error(422, 'INVALID_REPORTING_PERIOD', $e->getMessage(), $caller->correlationId);
            }
            unset($gatewayOverview['ok']);

            $termRow = $this->pdo->query(
                "SELECT
                    COUNT(*) AS total_terms,
                    COALESCE(SUM(CASE WHEN status = 'OPEN' THEN 1 ELSE 0 END), 0) AS open_terms,
                    COALESCE(SUM(CASE WHEN status = 'UPCOMING' THEN 1 ELSE 0 END), 0) AS upcoming_terms,
                    COALESCE(SUM(CASE WHEN status = 'CLOSED' THEN 1 ELSE 0 END), 0) AS closed_terms
                 FROM academic_terms"
            )->fetch(PDO::FETCH_ASSOC) ?: [];

            $activeGroups = (int) $this->pdo->query("SELECT COUNT(*) FROM fee_catalog_groups WHERE status = 'Active'")->fetchColumn();
            $draftVersions = (int) $this->pdo->query("SELECT COUNT(*) FROM fee_group_versions WHERE status = 'Draft'")->fetchColumn();

            return ServiceJsonResponse::ok([
                'service' => 'sms2-reporting-service',
                'timezone' => AccountingReportingPeriod::TIMEZONE,
                'term_readiness' => [
                    'total_terms' => (int) ($termRow['total_terms'] ?? 0),
                    'open_terms' => (int) ($termRow['open_terms'] ?? 0),
                    'upcoming_terms' => (int) ($termRow['upcoming_terms'] ?? 0),
                    'closed_terms' => (int) ($termRow['closed_terms'] ?? 0),
                    'active_fee_groups' => $activeGroups,
                    'draft_fee_schedules' => $draftVersions,
                ],
                'gateway_overview' => $gatewayOverview,
            ], $caller->correlationId);
        });

        // 4. Paginated Academic Collections & Receivables Report (`Asia/Manila`)
        $this->kernel->addRoute('GET', '#^/internal/v1/reporting/collections$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'reporting:manager:read');
            $page = max(1, (int) ($req->query['page'] ?? 1));
            $pageSize = max(1, min(100, (int) ($req->query['page_size'] ?? 25)));
            try {
                $filters = $this->accounting->filters($req->query);
                $report = $this->accounting->reportPageNormalized($filters, $page, $pageSize);
            } catch (InvalidArgumentException $e) {
                return ServiceJsonResponse::error(422, 'INVALID_COLLECTION_FILTER', $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-reporting-service'], $report),
                $caller->correlationId
            );
        });

        // 5. Verified Collections CSV Export (Formula-Injection Safe)
        $this->kernel->addRoute('GET', '#^/internal/v1/reporting/export/collections$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'reporting:manager:read');
            try {
                $filters = $this->accounting->filters($req->query);
                $report = $this->accounting->reportNormalized($filters);
            } catch (InvalidArgumentException $e) {
                return ServiceJsonResponse::error(422, 'INVALID_EXPORT_FILTER', $e->getMessage(), $caller->correlationId);
            }

            $rows = is_array($report['recent_collections'] ?? null) ? $report['recent_collections'] : [];
            $csvLines = [self::csvRow([
                'Payment ID',
                'Verified At (Asia/Manila)',
                'Receipt Number',
                'Reference Number',
                'Student Number',
                'Student Name',
                'Channel',
                'Method',
                'Fee Breakdown',
                'Total Applied (PHP)',
            ])];
            foreach ($rows as $r) {
                $csvLines[] = self::csvRow([
                    (string) ($r['payment_id'] ?? ''),
                    (string) ($r['verified_at'] ?? ''),
                    (string) ($r['receipt_number'] ?? ''),
                    (string) ($r['reference_number'] ?? ''),
                    (string) ($r['student_number'] ?? ''),
                    (string) ($r['full_name'] ?? ''),
                    (string) ($r['payment_channel'] ?? ''),
                    (string) ($r['payment_method'] ?? ''),
                    (string) ($r['allocation_breakdown'] ?? ''),
                    self::exactMoneyString((string) ($r['total_applied'] ?? '0.00')),
                ]);
            }

            return ServiceJsonResponse::ok([
                'service' => 'sms2-reporting-service',
                'timezone' => AccountingReportingPeriod::TIMEZONE,
                'filename' => sprintf('sms2_collections_%s_%s.csv', $filters['academic_year'], $filters['semester']),
                'row_count' => count($rows),
                'csv' => implode("\n", $csvLines) . "\n",
            ], $caller->correlationId);
        });

        // 6. Strictly Separated School Sales & Cash Reconciliation Report
        $this->kernel->addRoute('GET', '#^/internal/v1/reporting/school-sales$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'reporting:school-sales:read');
            $start = trim((string) ($req->query['start_date'] ?? ''));
            $end = trim((string) ($req->query['end_date'] ?? ''));
            try {
                $report = $this->schoolSalesReport->salesAndReconciliationReport($start, $end);
            } catch (SchoolSalesClosingException $e) {
                return ServiceJsonResponse::error($e->httpStatus, $e->errorCode, $e->getMessage(), $caller->correlationId);
            }
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-reporting-service'], $report),
                $caller->correlationId
            );
        });

        // 7. Bank Reconciliation Summary Report
        $this->kernel->addRoute('GET', '#^/internal/v1/reporting/bank-reconciliation$#', function (GatewayHttpRequest $req): GatewayHttpResponse {
            $caller = $this->middleware->authenticate($req, 'reporting:reconciliation:read');
            $summary = $this->loadBankReconciliationSummary();
            return ServiceJsonResponse::ok(
                array_merge(['service' => 'sms2-reporting-service', 'timezone' => AccountingReportingPeriod::TIMEZONE], $summary),
                $caller->correlationId
            );
        });
    }

    /** @return array<string,mixed> */
    private function loadBankReconciliationSummary(): array
    {
        $st = $this->pdo->query(
            "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status = 'Pending' THEN 1 ELSE 0 END), 0) AS pending,
                COALESCE(SUM(CASE WHEN status = 'In Progress' THEN 1 ELSE 0 END), 0) AS in_progress,
                COALESCE(SUM(CASE WHEN status = 'Completed' THEN 1 ELSE 0 END), 0) AS completed,
                COALESCE(SUM(CASE WHEN status = 'Reopened' THEN 1 ELSE 0 END), 0) AS reopened
             FROM bank_statements"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        $rw = $this->pdo->query(
            "SELECT
                COUNT(*) AS total,
                COALESCE(SUM(CASE WHEN status = 'Matched' THEN 1 ELSE 0 END), 0) AS matched,
                COALESCE(SUM(CASE WHEN status = 'Suggested' THEN 1 ELSE 0 END), 0) AS suggested,
                COALESCE(SUM(CASE WHEN status = 'Exception' THEN 1 ELSE 0 END), 0) AS exception_count,
                COALESCE(SUM(CASE WHEN status = 'Discrepancy' THEN 1 ELSE 0 END), 0) AS discrepancy,
                COALESCE(SUM(CASE WHEN status = 'Not Applicable' THEN 1 ELSE 0 END), 0) AS not_applicable,
                COALESCE(SUM(CASE WHEN is_near_duplicate = 1 THEN 1 ELSE 0 END), 0) AS near_duplicates
             FROM bank_statement_rows"
        )->fetch(PDO::FETCH_ASSOC) ?: [];

        return [
            'statements' => [
                'total' => (int) ($st['total'] ?? 0),
                'pending' => (int) ($st['pending'] ?? 0),
                'in_progress' => (int) ($st['in_progress'] ?? 0),
                'completed' => (int) ($st['completed'] ?? 0),
                'reopened' => (int) ($st['reopened'] ?? 0),
            ],
            'rows' => [
                'total' => (int) ($rw['total'] ?? 0),
                'matched' => (int) ($rw['matched'] ?? 0),
                'suggested' => (int) ($rw['suggested'] ?? 0),
                'exception' => (int) ($rw['exception_count'] ?? 0),
                'discrepancy' => (int) ($rw['discrepancy'] ?? 0),
                'not_applicable' => (int) ($rw['not_applicable'] ?? 0),
                'near_duplicates' => (int) ($rw['near_duplicates'] ?? 0),
            ],
        ];
    }

    private static function exactMoneyString(string $raw): string
    {
        $clean = trim($raw);
        if ($clean === '') {
            return '0.00';
        }
        $neg = str_starts_with($clean, '-');
        $abs = $neg ? substr($clean, 1) : $clean;
        $formatted = PaymentMoney::fromDecimalString($abs, self::MAX_CENTAVOS)->toDecimalString();
        return ($neg && $formatted !== '0.00' ? '-' : '') . $formatted;
    }

    /**
     * Neutralizes spreadsheet formula injection (CSV/Excel DDE) and RFC-4180 quotes cells.
     *
     * @param list<string> $fields
     */
    private static function csvRow(array $fields): string
    {
        $escaped = [];
        foreach ($fields as $value) {
            $v = str_replace(["\r\n", "\r", "\n"], ' ', $value);
            $trimmedLead = ltrim($v, " \t");
            if ($trimmedLead !== '' && in_array($trimmedLead[0], ['=', '+', '-', '@', '|'], true)) {
                $v = "'" . $v;
            }
            if (str_contains($v, ',') || str_contains($v, '"')) {
                $v = '"' . str_replace('"', '""', $v) . '"';
            }
            $escaped[] = $v;
        }
        return implode(',', $escaped);
    }
}
