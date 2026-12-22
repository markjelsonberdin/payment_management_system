<?php
declare(strict_types=1);

require_once __DIR__ . '/../../_shared/bootstrap.php';
require_once __DIR__ . '/../../../modules/payment/includes/ledger/InProcessPaymentLedger.php';
require_once __DIR__ . '/../../../modules/payment/includes/StudentCreditLedgerService.php';

/**
 * Phase 5 (Payment Service — ADR-001 Service #6: Payment & Ledger).
 *
 * Strictly enforces:
 * - V-01 Single Writer Boundary: delegates EVERY write on `payments` / `payment_allocations`
 *   exclusively to `InProcessPaymentLedger` (zero direct SQL mutations here!).
 * - Zero PHP floating-point arithmetic (`PaymentMoney` / `LedgerMoney` exact integer centavos only).
 * - Atomic `service_event_outbox` `payment.posted` publication carrying `X-Correlation-Id`.
 * - G-3 Separate Non-Expiring Student Credit Ledger via `StudentCreditLedgerService`.
 */
final class PaymentLedgerService
{
    private readonly InProcessPaymentLedger $ledger;
    private readonly StudentCreditLedgerService $creditLedger;
    private readonly ServiceEventOutbox $outbox;

    public function __construct(private readonly PDO $pdo)
    {
        $this->ledger = new InProcessPaymentLedger($pdo);
        $this->creditLedger = new StudentCreditLedgerService($pdo);
        $this->outbox = new ServiceEventOutbox($pdo);
    }

    /**
     * Posts a payment atomically through `InProcessPaymentLedger` and publishes `payment.posted`
     * to `service_event_outbox` on fresh Verified postings.
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function postPayment(array $payload, string $correlationId): array
    {
        $source = strtoupper(trim((string) ($payload['source'] ?? '')));
        $idemKey = isset($payload['idempotency_key']) ? (string) $payload['idempotency_key'] : null;
        $studentId = (int) ($payload['student_id'] ?? 0);
        $billingId = (int) ($payload['billing_id'] ?? 0);
        $amount = (string) ($payload['amount'] ?? '');
        $providerTotal = isset($payload['provider_total_centavos']) ? (int) $payload['provider_total_centavos'] : null;
        $actorUserId = isset($payload['actor_user_id']) ? (int) $payload['actor_user_id'] : null;
        $remarks = array_key_exists('remarks', $payload) && $payload['remarks'] !== null
            ? trim((string) $payload['remarks'])
            : null;

        $selection = null;
        if (isset($payload['selection']) && is_array($payload['selection'])) {
            $selection = $this->buildSelection($payload['selection']);
        }

        $tender = null;
        if (isset($payload['cash_received']) && $payload['cash_received'] !== null && $payload['cash_received'] !== '') {
            $tender = new CashierTender((string) $payload['cash_received']);
        }

        $concern = null;
        if (isset($payload['concern']) && is_array($payload['concern'])) {
            $c = $payload['concern'];
            $concern = new ConcernEvidence(
                (int) ($c['concern_id'] ?? 0),
                strtoupper(trim((string) ($c['bank_reference'] ?? ''))),
                trim((string) ($c['transaction_date'] ?? '')),
                trim((string) ($c['channel'] ?? ConcernEvidence::CHANNEL_BANK_TRANSFER))
            );
        }

        $command = new PostPaymentCommand(
            $source,
            $idemKey,
            $studentId,
            $billingId,
            $amount,
            $providerTotal,
            $actorUserId,
            $selection,
            $tender,
            $remarks,
            $concern
        );

        $cid = ServiceCorrelation::isValidUuidV4($correlationId)
            ? strtolower($correlationId)
            : ServiceCorrelation::generateUuidV4();

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $res = $this->ledger->postPayment($command);

            if (!$res->replayed && $res->status === 'Verified' && $res->allocationApplied) {
                $channel = match ($source) {
                    PostPaymentCommand::SOURCE_CASHIER => 'Walk-in Cash',
                    PostPaymentCommand::SOURCE_CONCERN => 'Bank Transfer',
                    default => 'Online QRPh',
                };
                $this->outbox->publish(
                    ServiceEventOutbox::SERVICE_PAYMENT_LEDGER,
                    ServiceEventOutbox::EVENT_PAYMENT_POSTED,
                    'payment-posted:' . $res->paymentId,
                    'payment',
                    (string) $res->paymentId,
                    [
                        'payment_id' => $res->paymentId,
                        'student_id' => $studentId,
                        'billing_id' => $billingId,
                        'amount' => $res->amount,
                        'channel' => $channel,
                        'reference_number' => $res->referenceNumber,
                        'source' => $source,
                    ],
                    $cid
                );
            }

            if ($ownsTx) {
                $this->pdo->commit();
            }

            return array_merge($res->toArray(), [
                'replayed' => $res->replayed,
                'correlation_id' => $cid,
            ]);
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Creates a new Pending online gateway payment attempt via `InProcessPaymentLedger`.
     *
     * @param array<string,mixed> $payload
     * @return array{payment_id:int,reference_number:string,status:string}
     */
    public function createPendingAttempt(array $payload): array
    {
        $command = new CreatePendingGatewayAttemptCommand(
            (int) ($payload['student_id'] ?? 0),
            (int) ($payload['billing_id'] ?? 0),
            isset($payload['category_id']) && $payload['category_id'] !== null ? (int) $payload['category_id'] : null,
            trim((string) ($payload['allocation_context'] ?? 'ENROLLMENT_PRIORITY')),
            isset($payload['billing_item_id']) && $payload['billing_item_id'] !== null ? (int) $payload['billing_item_id'] : null,
            (string) ($payload['amount'] ?? ''),
            (string) ($payload['processing_fee'] ?? '0.00'),
            (string) ($payload['checkout_total'] ?? (string) ($payload['amount'] ?? '')),
            trim((string) ($payload['payment_channel'] ?? 'QRPh')),
            trim((string) ($payload['reference_number'] ?? '')),
            trim((string) ($payload['environment'] ?? 'live')),
            isset($payload['qr_expiry_minutes']) && $payload['qr_expiry_minutes'] !== null ? (int) $payload['qr_expiry_minutes'] : null
        );

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $paymentId = $this->ledger->createPendingGatewayAttempt($command);
            if ($ownsTx) {
                $this->pdo->commit();
            }
            return [
                'payment_id' => $paymentId,
                'reference_number' => $command->referenceNumber,
                'status' => 'Pending',
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Executes a Pending-only status transition via `InProcessPaymentLedger`.
     *
     * @param array<string,mixed> $payload
     * @return array{change:string,changed:int}
     */
    public function changePendingStatus(array $payload): array
    {
        $command = new PendingStatusChangeCommand(
            trim((string) ($payload['change'] ?? '')),
            isset($payload['payment_id']) && $payload['payment_id'] !== null ? (int) $payload['payment_id'] : null,
            isset($payload['provider_reference']) ? (string) $payload['provider_reference'] : null,
            isset($payload['environment']) ? (string) $payload['environment'] : null,
            isset($payload['secondary_reference']) ? (string) $payload['secondary_reference'] : null,
            isset($payload['remarks']) ? (string) $payload['remarks'] : null,
            isset($payload['replacement_reference']) ? (string) $payload['replacement_reference'] : null
        );

        $ownsTx = !$this->pdo->inTransaction();
        if ($ownsTx) {
            $this->pdo->beginTransaction();
        }
        try {
            $changed = $this->ledger->changePendingStatus($command);
            if ($ownsTx) {
                $this->pdo->commit();
            }
            return [
                'change' => $command->change,
                'changed' => $changed,
            ];
        } catch (Throwable $e) {
            if ($ownsTx && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Returns an authoritative digital receipt & allocation breakdown for a payment.
     *
     * @return array<string,mixed>
     */
    public function getPaymentReceipt(int $paymentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT p.payment_id, p.student_id, s.student_number, s.full_name, s.course, s.year_level,
                    p.billing_id, p.transaction_type, p.payment_method, p.payment_channel,
                    p.amount, p.processing_fee, p.checkout_total, p.cash_received, p.change_amount,
                    p.reference_number, p.receipt_number, p.payment_status, p.payment_date, p.verified_at, p.created_at
             FROM payments p
             INNER JOIN students s ON s.student_id = p.student_id
             WHERE p.payment_id = ?
             LIMIT 1'
        );
        $stmt->execute([$paymentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new GatewayRouteException('PAYMENT_NOT_FOUND', "Payment #{$paymentId} was not found.", 404);
        }

        $aStmt = $this->pdo->prepare(
            'SELECT pa.allocation_id, pa.billing_item_id, bi.fee_name, pa.allocated_amount, pa.allocated_at
             FROM payment_allocations pa
             INNER JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
             WHERE pa.payment_id = ?
             ORDER BY pa.allocation_id ASC'
        );
        $aStmt->execute([$paymentId]);
        $allocations = $aStmt->fetchAll(PDO::FETCH_ASSOC);

        $allocatedCentavos = 0;
        foreach ($allocations as &$a) {
            $a['allocation_id'] = (int) $a['allocation_id'];
            $a['billing_item_id'] = (int) $a['billing_item_id'];
            $allocatedCentavos += PaymentMoney::fromDecimalString((string) $a['allocated_amount'])->toCentavos();
        }
        unset($a);

        $row['payment_id'] = (int) $row['payment_id'];
        $row['student_id'] = (int) $row['student_id'];
        $row['billing_id'] = (int) $row['billing_id'];

        return [
            'payment' => $row,
            'allocations' => $allocations,
            'allocated_total_centavos' => $allocatedCentavos,
            'allocated_total_amount' => PaymentMoney::fromCentavos($allocatedCentavos)->toDecimalString(),
        ];
    }

    /**
     * Lists payment history for a student by canonical Registrar `student_number` (S-2).
     *
     * @return array<string,mixed>
     */
    public function listStudentPayments(string $studentNumber, int $limit = 50): array
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentNumber);
        $limit = max(1, min(200, $limit));

        $stmt = $this->pdo->prepare(
            "SELECT payment_id, billing_id, transaction_type, payment_method, payment_channel,
                    amount, reference_number, receipt_number, payment_status, payment_date, verified_at, created_at
             FROM payments
             WHERE student_id = ?
             ORDER BY payment_id DESC
             LIMIT {$limit}"
        );
        $stmt->execute([$student['student_id']]);
        $payments = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $verifiedCentavos = 0;
        foreach ($payments as &$p) {
            $p['payment_id'] = (int) $p['payment_id'];
            $p['billing_id'] = (int) $p['billing_id'];
            if ((string) $p['payment_status'] === 'Verified') {
                $verifiedCentavos += PaymentMoney::fromDecimalString((string) $p['amount'])->toCentavos();
            }
        }
        unset($p);

        return [
            'student' => $student,
            'verified_total_centavos' => $verifiedCentavos,
            'verified_total_amount' => PaymentMoney::fromCentavos($verifiedCentavos)->toDecimalString(),
            'payments' => $payments,
        ];
    }

    /**
     * Returns separate non-expiring Student Credit Ledger entries & exact net centavo balance (G-3).
     *
     * @return array<string,mixed>
     */
    public function getStudentCreditLedger(string $studentNumber): array
    {
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $studentNumber);
        $stmt = $this->pdo->prepare(
            'SELECT credit_entry_id, idempotency_key, entry_type, source_type, amount,
                    reference_number, reason, actor_user_id, approved_by, effective_posted_at, correlation_id
             FROM student_credit_ledger
             WHERE student_id = ?
             ORDER BY credit_entry_id ASC'
        );
        $stmt->execute([$student['student_id']]);
        $entries = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $netCentavos = 0;
        foreach ($entries as &$e) {
            $e['credit_entry_id'] = (int) $e['credit_entry_id'];
            $amt = PaymentMoney::fromDecimalString((string) $e['amount'])->toCentavos();
            if ((string) $e['entry_type'] === 'CREDIT_DEPOSIT') {
                $netCentavos += $amt;
            } else {
                $netCentavos -= $amt;
            }
        }
        unset($e);

        return [
            'student' => $student,
            'credit_balance_centavos' => $netCentavos,
            'credit_balance_amount' => PaymentMoney::fromCentavos(max(0, $netCentavos))->toDecimalString(),
            'entries' => $entries,
        ];
    }

    /**
     * Records an idempotent `CREDIT_DEPOSIT` through `StudentCreditLedgerService` (G-3).
     *
     * @param array<string,mixed> $payload
     * @return array<string,mixed>
     */
    public function recordCreditDeposit(array $payload, string $correlationId): array
    {
        $amountCentavos = PaymentMoney::fromDecimalString((string) ($payload['amount'] ?? ''))->toCentavos();
        $cid = ServiceCorrelation::isValidUuidV4($correlationId)
            ? strtolower($correlationId)
            : ServiceCorrelation::generateUuidV4();

        return $this->creditLedger->recordDeposit(
            (int) ($payload['student_id'] ?? 0),
            $amountCentavos,
            strtoupper(trim((string) ($payload['source_type'] ?? 'OVERPAYMENT'))),
            (string) ($payload['reference_number'] ?? ''),
            (string) ($payload['reason'] ?? ''),
            (int) ($payload['actor_user_id'] ?? 0),
            (string) ($payload['idempotency_key'] ?? ''),
            is_array($payload['links'] ?? null) ? $payload['links'] : [],
            $cid
        );
    }

    /** @param array<string,mixed> $sel */
    private function buildSelection(array $sel): AllocationSelection
    {
        $type = strtoupper(trim((string) ($sel['type'] ?? '')));
        $targetId = isset($sel['target_id']) && $sel['target_id'] !== null ? (int) $sel['target_id'] : null;
        $ids = [];
        if (isset($sel['billing_item_ids']) && is_array($sel['billing_item_ids'])) {
            foreach ($sel['billing_item_ids'] as $id) {
                $ids[] = (int) $id;
            }
        }
        return new AllocationSelection($type, $targetId, $ids);
    }
}
