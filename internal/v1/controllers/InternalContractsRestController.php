<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/FeeSchedulePublishedReader.php';
require_once __DIR__ . '/../../../modules/payment/includes/BillingTermActivityReader.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentTermCloseBlockerReader.php';
require_once __DIR__ . '/../../../modules/payment/includes/ServiceSettingsRepository.php';
require_once __DIR__ . '/../../../modules/payment/includes/StudentBalanceReadModelService.php';
require_once __DIR__ . '/../../../modules/payment/includes/ledger/InProcessPaymentLedger.php';

/**
 * Internal Service-to-Service REST Controller (`/internal/v1/*`).
 * Mirrors in-process PHP interfaces byte-for-byte for zero-downtime service extraction.
 */
final class InternalContractsRestController
{
    public function __construct(private readonly PDO $pdo) {}

    public function getPublishedSchedule(VerifiedServiceCaller $caller, int $termId): GatewayHttpResponse
    {
        return self::ok($caller, (new FeeSchedulePublishedReader($this->pdo))->publishedSchedule($termId));
    }

    public function getFeePolicy(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $repo = new ServiceSettingsRepository($this->pdo);
        $policy = $repo->get(ServiceSettingsRepository::OWNER_FEE_POLICY, 'fee_policy', 'absorb_by_school');
        return self::ok($caller, [
            'fee_policy' => $policy,
            'owner' => ServiceSettingsRepository::OWNER_FEE_POLICY,
        ]);
    }

    public function getSchoolSalesCatalog(VerifiedServiceCaller $caller): GatewayHttpResponse
    {
        $stmt = $this->pdo->query(
            "SELECT i.sale_item_id, i.item_code, i.item_name, i.status,
                    v.sale_variant_id, v.variant_code, v.variant_name, v.sku, v.status AS variant_status
             FROM school_sale_items i
             LEFT JOIN school_sale_item_variants v ON v.sale_item_id = i.sale_item_id
             WHERE i.status = 'Active'
             ORDER BY i.sale_item_id ASC, v.sale_variant_id ASC
             LIMIT 500"
        );
        return self::ok($caller, ['items' => $stmt->fetchAll(PDO::FETCH_ASSOC)]);
    }

    public function getTermActivity(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $ayCode = trim((string) ($request->query['ay_code'] ?? ''));
        $semester = trim((string) ($request->query['semester'] ?? ''));
        if ($ayCode === '' || $semester === '') {
            throw new GatewayRouteException('INVALID_TERM_QUERY', 'ay_code and semester query parameters are required.', 400);
        }
        $hasActivity = (new BillingTermActivityReader($this->pdo))->hasFinancialActivity($ayCode, $semester);
        return self::ok($caller, [
            'ay_code' => $ayCode,
            'semester' => $semester,
            'has_financial_activity' => $hasActivity,
        ]);
    }

    public function getStudentBalance(VerifiedServiceCaller $caller, string $studentRef, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentRef);
        $asOf = isset($request->query['as_of']) ? trim((string) $request->query['as_of']) : null;
        $summary = (new StudentBalanceReadModelService($this->pdo))
            ->studentAccountSummary($student['student_id'], $asOf !== '' ? $asOf : null);
        return self::ok($caller, $summary);
    }

    public function getCloseBlockers(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $term = $request->jsonBody();
        foreach (['academic_term_id', 'ay_code', 'semester_type', 'start_date', 'end_date'] as $field) {
            if (!isset($term[$field]) || trim((string) $term[$field]) === '') {
                throw new GatewayRouteException('INVALID_TERM_PAYLOAD', "Missing required field '{$field}'.", 400);
            }
        }
        $blockers = (new PaymentTermCloseBlockerReader($this->pdo))->closeBlockers($term);
        return self::ok($caller, ['blockers' => $blockers]);
    }

    public function updatePendingStatus(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $body = $request->jsonBody();
        $paymentId = (int) ($body['payment_id'] ?? 0);
        $studentId = (int) ($body['student_id'] ?? 0);
        $newStatus = trim((string) ($body['new_status'] ?? ''));

        if ($paymentId <= 0 || $studentId <= 0 || !in_array($newStatus, ['Cancelled', 'Expired', 'Failed'], true)) {
            throw new GatewayRouteException('INVALID_PENDING_STATUS', 'Valid payment_id, student_id, and target status are required.');
        }

        $changeKind = match ($newStatus) {
            'Cancelled' => PendingStatusChangeCommand::MARK_CANCELLED,
            'Expired' => PendingStatusChangeCommand::MARK_EXPIRED_BY_ID,
            'Failed' => PendingStatusChangeCommand::MARK_INIT_FAILED,
        };
        $remarks = $changeKind === PendingStatusChangeCommand::MARK_INIT_FAILED
            ? trim((string) ($body['remarks'] ?? 'Marked failed via internal gateway'))
            : null;

        $this->pdo->beginTransaction();
        try {
            $changed = (new InProcessPaymentLedger($this->pdo))->changePendingStatus(
                new PendingStatusChangeCommand(
                    change: $changeKind,
                    paymentId: $paymentId,
                    remarks: $remarks
                )
            );
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return self::ok($caller, ['payment_id' => $paymentId, 'status' => $newStatus, 'changed' => $changed > 0]);
    }

    public function getPostedPayment(VerifiedServiceCaller $caller, int $paymentId): GatewayHttpResponse
    {
        $pStmt = $this->pdo->prepare(
            "SELECT payment_id, student_id, billing_id, transaction_type, payment_method, payment_channel,
                    amount, reference_number, receipt_number, payment_status, payment_date, verified_at
             FROM payments WHERE payment_id = ? LIMIT 1"
        );
        $pStmt->execute([$paymentId]);
        $payment = $pStmt->fetch(PDO::FETCH_ASSOC);
        if (!$payment) {
            throw new GatewayRouteException('PAYMENT_NOT_FOUND', 'Payment record not found.', 404);
        }
        $aStmt = $this->pdo->prepare(
            'SELECT allocation_id, billing_item_id, allocated_amount, allocated_at FROM payment_allocations WHERE payment_id = ? ORDER BY allocation_id ASC'
        );
        $aStmt->execute([$paymentId]);
        $payment['allocations'] = $aStmt->fetchAll(PDO::FETCH_ASSOC);
        return self::ok($caller, $payment);
    }

    /** @param array<string,mixed> $data */
    private static function ok(VerifiedServiceCaller $caller, array $data, int $status = 200): GatewayHttpResponse
    {
        return new GatewayHttpResponse(
            $status,
            ['ok' => true, 'correlation_id' => $caller->correlationId, 'data' => $data],
            ['X-Correlation-Id' => $caller->correlationId]
        );
    }
}
