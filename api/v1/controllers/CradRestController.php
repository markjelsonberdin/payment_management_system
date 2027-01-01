<?php
declare(strict_types=1);

require_once __DIR__ . '/../../../modules/payment/includes/gateway/ServiceGatewayMiddleware.php';
require_once __DIR__ . '/../../../modules/payment/includes/StudentBalanceReadModelService.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentMoney.php';
require_once __DIR__ . '/../../../modules/payment/includes/PaymentReportingScope.php';

/**
 * External REST API Controller — CRAD Management System Read-Only Integration (`/api/v1/crad/*`).
 *
 * Security & Financial Invariants:
 * - Strictly read-only; CRAD never creates assessments, modifies fees, or posts payments.
 * - Strict data minimization: ONLY CRAD / Research fee items (CRAD-*, RES-*, CRAD-RES1, CRAD-RES2,
 *   or CRAD / Research catalog group) and CRAD-allocated payments are ever returned.
 * - Exact integer-centavo math via StudentBalanceReadModelService & PaymentMoney (zero PHP floats).
 * - Strict 3-part clearance gate: `crad_cleared === true` ONLY when `remaining_balance === "0.00"`
 *   AND `payment_status` is `Paid` or `Verified`.
 */
final class CradRestController
{
    private const MAX_CENTAVOS = 999999999999;

    /** @var list<string> */
    private readonly array $cradPrefixes;
    /** @var array<string, bool> */
    private array $tableCache = [];

    public function __construct(private readonly PDO $pdo)
    {
        $raw = trim((string) (getenv('CRAD_FEE_CODE_PREFIXES') ?: 'CRAD-,RES-'));
        $prefixes = [];
        foreach (explode(',', $raw) as $part) {
            $clean = strtoupper(trim($part));
            if ($clean !== '') {
                $prefixes[] = $clean;
            }
        }
        $this->cradPrefixes = $prefixes !== [] ? array_values(array_unique($prefixes)) : ['CRAD-', 'RES-'];
    }

    /**
     * Endpoint 1: GET /api/v1/crad/fees (scope: crad:fees:read)
     * Returns official active CRAD fee catalog items from PMS Fee Setup.
     */
    public function getFeesCatalog(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $academicYear = trim($this->queryParam($request, 'academic_year'));
        $semester = trim($this->queryParam($request, 'semester'));
        $programCode = strtoupper(trim($this->queryParam($request, 'program_code')));
        $feeCodeFilter = strtoupper(trim($this->queryParam($request, 'fee_code')));

        $fees = [];
        $seenKey = [];

        // 1. Active published schedule lines joined with academic terms & catalog groups
        if ($this->hasTable('fee_group_versions') && $this->hasTable('fee_breakdown_lines') && $this->hasTable('fee_catalog_groups')) {
            $where = ["v.status = 'Active'"];
            $params = [];
            if ($academicYear !== '') {
                $where[] = 'y.ay_code = ?';
                $params[] = $academicYear;
            }
            if ($semester !== '') {
                $where[] = 't.semester_type = ?';
                $params[] = $semester;
            }
            if ($feeCodeFilter !== '') {
                $where[] = 'UPPER(COALESCE(f.fee_code, \'\')) = ?';
                $params[] = $feeCodeFilter;
            }

            $sql = "SELECT f.fee_id, f.fee_code, f.fee_name, f.description,
                           l.breakdown_name_snapshot, l.amount,
                           g.category_code, g.group_code, g.group_name,
                           y.ay_code AS academic_year, t.semester_type AS semester,
                           v.fee_group_version_id, l.fee_breakdown_line_id
                    FROM fee_group_versions v
                    JOIN fee_catalog_groups g ON g.fee_catalog_group_id = v.fee_catalog_group_id
                    JOIN academic_terms t ON t.academic_term_id = v.academic_term_id
                    JOIN academic_years y ON y.academic_year_id = t.academic_year_id
                    JOIN fee_breakdown_lines l ON l.fee_group_version_id = v.fee_group_version_id
                    LEFT JOIN fees f ON f.fee_id = l.fee_id
                    WHERE " . implode(' AND ', $where) . "
                    ORDER BY y.ay_code DESC, t.academic_term_id DESC, l.sort_order ASC, l.fee_breakdown_line_id ASC";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            foreach ($rows as $row) {
                $feeCode = strtoupper(trim((string) ($row['fee_code'] ?? '')));
                $groupCode = strtoupper(trim((string) ($row['group_code'] ?? '')));
                $groupName = trim((string) ($row['group_name'] ?? ''));
                $feeName = trim((string) ($row['breakdown_name_snapshot'] ?? $row['fee_name'] ?? ''));

                if (!$this->isCradFee($feeCode, $groupCode, $groupName, $feeName)) {
                    continue;
                }
                if ($programCode !== '' && !$this->versionAppliesToProgram((int) $row['fee_group_version_id'], (int) $row['fee_breakdown_line_id'], $programCode)) {
                    continue;
                }

                $centavos = PaymentMoney::fromDecimalString((string) ($row['amount'] ?? '0.00'), self::MAX_CENTAVOS)->toCentavos();
                $decimal = PaymentMoney::fromCentavos($centavos, self::MAX_CENTAVOS)->toDecimalString();
                $desc = trim((string) ($row['description'] ?? '')) ?: $feeName;
                $category = strtoupper((string) ($row['category_code'] ?? '')) === 'ACADEMIC' ? 'Academic' : 'Non-Academic';
                $dedupKey = ($row['fee_id'] ?? '0') . '|' . $row['academic_year'] . '|' . $row['semester'];
                $seenKey[$dedupKey] = true;

                $fees[] = [
                    'fee_id' => $row['fee_id'] !== null ? (int) $row['fee_id'] : null,
                    'fee_code' => $feeCode !== '' ? $feeCode : ('CRAD-' . (int) ($row['fee_id'] ?? 0)),
                    'fee_description' => $desc,
                    'description' => $desc,
                    'fee_name' => $feeName,
                    'fee_category' => $category,
                    'fee_group' => $groupName !== '' ? $groupName : 'CRAD / Research',
                    'amount' => $decimal,
                    'amount_centavos' => $centavos,
                    'currency' => 'PHP',
                    'academic_year' => (string) ($row['academic_year'] ?? ''),
                    'semester' => (string) ($row['semester'] ?? ''),
                    'status' => 'Active',
                ];
            }
        }

        // 2. Fallback: active CRAD rows in `fees` table not yet bound to an active schedule version
        if ($fees === [] && $this->hasTable('fees')) {
            $hasGroups = $this->hasTable('fee_catalog_groups');
            $sql = $hasGroups
                ? "SELECT f.fee_id, f.fee_code, f.fee_name, f.description, f.default_amount,
                          g.category_code, g.group_code, g.group_name
                   FROM fees f
                   LEFT JOIN fee_catalog_groups g ON g.fee_catalog_group_id = f.fee_catalog_group_id
                   WHERE COALESCE(f.identity_status, f.status, 'Active') = 'Active'
                   ORDER BY f.fee_id ASC"
                : "SELECT f.fee_id, f.fee_code, f.fee_name, f.description, f.default_amount,
                          'NON_ACADEMIC' AS category_code, '' AS group_code, '' AS group_name
                   FROM fees f
                   WHERE COALESCE(f.identity_status, f.status, 'Active') = 'Active'
                   ORDER BY f.fee_id ASC";
            $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $feeCode = strtoupper(trim((string) ($row['fee_code'] ?? '')));
                $groupCode = strtoupper(trim((string) ($row['group_code'] ?? '')));
                $groupName = trim((string) ($row['group_name'] ?? ''));
                $feeName = trim((string) ($row['fee_name'] ?? ''));
                if ($feeCodeFilter !== '' && $feeCode !== $feeCodeFilter) {
                    continue;
                }
                if (!$this->isCradFee($feeCode, $groupCode, $groupName, $feeName)) {
                    continue;
                }
                $centavos = PaymentMoney::fromDecimalString((string) ($row['default_amount'] ?? '0.00'), self::MAX_CENTAVOS)->toCentavos();
                $decimal = PaymentMoney::fromCentavos($centavos, self::MAX_CENTAVOS)->toDecimalString();
                $desc = trim((string) ($row['description'] ?? '')) ?: $feeName;
                $fees[] = [
                    'fee_id' => (int) $row['fee_id'],
                    'fee_code' => $feeCode !== '' ? $feeCode : ('CRAD-' . (int) $row['fee_id']),
                    'fee_description' => $desc,
                    'description' => $desc,
                    'fee_name' => $feeName,
                    'fee_category' => strtoupper((string) ($row['category_code'] ?? '')) === 'ACADEMIC' ? 'Academic' : 'Non-Academic',
                    'fee_group' => $groupName !== '' ? $groupName : 'CRAD / Research',
                    'amount' => $decimal,
                    'amount_centavos' => $centavos,
                    'currency' => 'PHP',
                    'academic_year' => $academicYear,
                    'semester' => $semester,
                    'status' => 'Active',
                ];
            }
        }

        return $this->json(200, [
            'ok' => true,
            'correlation_id' => $caller->correlationId,
            'data' => [
                'currency' => 'PHP',
                'catalog_source' => 'pms_fee_setup',
                'fees' => $fees,
            ],
        ], $caller->correlationId);
    }

    /**
     * Endpoint 2: GET /api/v1/crad/students/{student_number}/fees (scope: crad:fees:read)
     * Main CRAD Step 9 clearance check — returns ONLY CRAD-related assessments for the student.
     */
    public function getStudentFees(VerifiedServiceCaller $caller, string $studentNumber, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $normalizedRef = strtoupper(trim($studentNumber));
        $student = ServiceGatewayMiddleware::resolveStudentByRef($this->pdo, $normalizedRef);
        $summary = (new StudentBalanceReadModelService($this->pdo))->studentAccountSummary($student['student_id']);

        $academicYear = trim($this->queryParam($request, 'academic_year'));
        $semester = trim($this->queryParam($request, 'semester'));
        $feeCodeFilter = strtoupper(trim($this->queryParam($request, 'fee_code')));
        $statusFilter = strtolower(trim($this->queryParam($request, 'status')));

        $feeMetaMap = $this->loadFeeMetadataMap();
        $assessments = [];
        $allCleared = true;

        foreach ((array) ($summary['terms'] ?? []) as $term) {
            if ($academicYear !== '' && (string) ($term['academic_year'] ?? '') !== $academicYear) {
                continue;
            }
            if ($semester !== '' && (string) ($term['semester'] ?? '') !== $semester) {
                continue;
            }

            foreach ((array) ($term['items'] ?? []) as $item) {
                $feeId = $item['fee_id'] ?? null;
                $meta = ($feeId !== null && isset($feeMetaMap[(int) $feeId])) ? $feeMetaMap[(int) $feeId] : null;
                $feeCode = strtoupper(trim((string) ($meta['fee_code'] ?? '')));
                $groupCode = strtoupper(trim((string) ($meta['group_code'] ?? '')));
                $groupName = trim((string) ($meta['group_name'] ?? ''));
                $feeName = trim((string) ($item['fee_name'] ?? $meta['fee_name'] ?? ''));

                if (!$this->isCradFee($feeCode, $groupCode, $groupName, $feeName)) {
                    continue;
                }

                $resolvedCode = $feeCode !== '' ? $feeCode : $this->inferCradCode($feeName, $feeId);
                if ($feeCodeFilter !== '' && strtoupper($resolvedCode) !== $feeCodeFilter) {
                    continue;
                }

                $effectiveC = (int) ($item['effective_amount_centavos'] ?? 0);
                $netAllocC = (int) ($item['net_allocated_centavos'] ?? 0);
                $creditAppC = (int) ($item['credit_applications_centavos'] ?? 0);
                $paidTotalC = $netAllocC + $creditAppC;
                $remainingC = (int) ($item['outstanding_centavos'] ?? 0);
                $debitC = (int) ($item['debit_adjustments_centavos'] ?? 0);
                $creditC = (int) ($item['credit_adjustments_centavos'] ?? 0);
                $adjNetC = $debitC - $creditC;

                $paymentStatus = (string) ($item['status'] ?? 'Unpaid');
                if ($statusFilter !== '' && strtolower($paymentStatus) !== $statusFilter) {
                    continue;
                }

                $remainingDecimal = PaymentMoney::fromCentavos($remainingC, self::MAX_CENTAVOS)->toDecimalString();
                $cradCleared = ($remainingC === 0 && $remainingDecimal === '0.00' && in_array($paymentStatus, ['Paid', 'Verified'], true));
                if (!$cradCleared) {
                    $allCleared = false;
                }

                $desc = trim((string) ($meta['description'] ?? '')) ?: $feeName;
                $category = ($meta !== null && strtoupper((string) ($meta['category_code'] ?? '')) === 'ACADEMIC') ? 'Academic' : 'Non-Academic';
                $adjPrefix = $adjNetC < 0 ? '-' : '';
                $adjDecimal = $adjPrefix . PaymentMoney::fromCentavos(abs($adjNetC), self::MAX_CENTAVOS)->toDecimalString();

                $assessments[] = [
                    'assessment_id' => (int) ($term['billing_id'] ?? 0),
                    'billing_item_id' => (int) ($item['billing_item_id'] ?? 0),
                    'fee_id' => $feeId !== null ? (int) $feeId : null,
                    'fee_code' => $resolvedCode,
                    'fee_description' => $desc,
                    'description' => $desc,
                    'fee_category' => $category,
                    'applicable_transaction_type' => 'CRAD_FEE',
                    'academic_year' => (string) ($term['academic_year'] ?? ''),
                    'semester' => (string) ($term['semester'] ?? ''),
                    'amount_due' => PaymentMoney::fromCentavos($effectiveC, self::MAX_CENTAVOS)->toDecimalString(),
                    'amount_due_centavos' => $effectiveC,
                    'adjustments_amount' => $adjDecimal,
                    'amount_paid' => PaymentMoney::fromCentavos($paidTotalC, self::MAX_CENTAVOS)->toDecimalString(),
                    'amount_paid_centavos' => $paidTotalC,
                    'remaining_balance' => $remainingDecimal,
                    'remaining_balance_centavos' => $remainingC,
                    'currency' => 'PHP',
                    'payment_status' => $paymentStatus,
                    'crad_cleared' => $cradCleared,
                    'cleared' => $cradCleared,
                    'assessment_date' => $this->toManilaIso((string) ($term['created_at'] ?? '')),
                    'due_date' => null,
                ];
            }
        }

        if ($assessments === []) {
            $allCleared = false;
        }

        $portalBase = rtrim((string) (getenv('STUDENT_PORTAL_URL') ?: 'https://student.bestlinksms2portal.com'), '/');
        $payUrl = $portalBase . '/payment/index.php';

        return $this->json(200, [
            'ok' => true,
            'correlation_id' => $caller->correlationId,
            'data' => [
                'student_number' => $student['student_number'],
                'full_name' => $student['full_name'],
                'program_code' => $student['course'] ?? '',
                'year_level' => is_numeric($student['year_level'] ?? null) ? (int) $student['year_level'] : (string) ($student['year_level'] ?? ''),
                'all_crad_fees_cleared' => $allCleared,
                'assessments' => $assessments,
                'fees' => $assessments,
                'payment_instructions' => [
                    'mode' => 'EXISTING_PMS_CHANNELS',
                    'student_portal_url' => $payUrl,
                    'accepted_channels' => [
                        'Walk-in Cashier (Cash)',
                        'Student Portal Online (PayMongo QR Ph)',
                        'HelloMoney / AUB Bank Transfer (verified via Bank Reconciliation)',
                    ],
                    'notes' => 'Students pay through official PMS channels. CRAD re-queries this endpoint to confirm crad_cleared=true.',
                ],
            ],
        ], $caller->correlationId);
    }

    /**
     * Endpoint 3: GET /api/v1/crad/payments/status (scope: crad:payments:read)
     * Targeted payment verification lookup strictly scoped to CRAD-allocated payments.
     */
    public function getPaymentStatus(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $studentNumber = strtoupper(trim($this->queryParam($request, 'student_number')));
        $assessmentId = (int) $this->queryParam($request, 'assessment_id', '0');
        $referenceNumber = trim($this->queryParam($request, 'reference_number'));
        $receiptNumber = trim($this->queryParam($request, 'receipt_number'));
        $transactionId = (int) $this->queryParam($request, 'transaction_id', '0');

        if ($studentNumber === '' && $assessmentId <= 0 && $referenceNumber === '' && $receiptNumber === '' && $transactionId <= 0) {
            throw new GatewayRouteException(
                'INVALID_QUERY',
                'At least one filter is required: student_number, assessment_id, reference_number, receipt_number, or transaction_id.',
                400
            );
        }

        $where = [];
        $params = [];
        if ($studentNumber !== '') {
            $where[] = 'UPPER(s.student_number) = ?';
            $params[] = $studentNumber;
        }
        if ($assessmentId > 0) {
            $where[] = 'p.billing_id = ?';
            $params[] = $assessmentId;
        }
        if ($referenceNumber !== '') {
            $where[] = 'p.reference_number = ?';
            $params[] = $referenceNumber;
        }
        if ($receiptNumber !== '') {
            $where[] = 'p.receipt_number = ?';
            $params[] = $receiptNumber;
        }
        if ($transactionId > 0) {
            $where[] = 'p.payment_id = ?';
            $params[] = $transactionId;
        }

        $rows = $this->fetchCradScopedPayments($where, $params, 50);
        if ($rows === [] && ($referenceNumber !== '' || $receiptNumber !== '' || $transactionId > 0)) {
            throw new GatewayRouteException('PAYMENT_NOT_FOUND', 'No CRAD payment matching the requested criteria was found.', 404);
        }

        return $this->json(200, [
            'ok' => true,
            'correlation_id' => $caller->correlationId,
            'data' => [
                'currency' => 'PHP',
                'transactions' => $rows,
            ],
        ], $caller->correlationId);
    }

    /**
     * Endpoint 4: GET /api/v1/crad/payments (scope: crad:payments:read)
     * Incremental polling feed for CRAD reconciliation.
     */
    public function listPayments(VerifiedServiceCaller $caller, GatewayHttpRequest $request): GatewayHttpResponse
    {
        $updatedSinceRaw = trim($this->queryParam($request, 'updated_since'));
        $studentNumber = strtoupper(trim($this->queryParam($request, 'student_number')));
        $cursor = max(0, (int) $this->queryParam($request, 'cursor', '0'));
        $limit = (int) $this->queryParam($request, 'limit', '100');
        if ($limit < 1) {
            $limit = 1;
        }
        if ($limit > 200) {
            $limit = 200;
        }

        $where = [];
        $params = [];
        if ($updatedSinceRaw !== '') {
            $manilaSince = $this->parseToManilaMysql($updatedSinceRaw);
            if ($manilaSince === null) {
                throw new GatewayRouteException('INVALID_TIMESTAMP', 'updated_since must be a valid ISO 8601 timestamp.', 422);
            }
            $where[] = 'COALESCE(p.verified_at, p.created_at) >= ?';
            $params[] = $manilaSince;
        }
        if ($studentNumber !== '') {
            $where[] = 'UPPER(s.student_number) = ?';
            $params[] = $studentNumber;
        }
        if ($cursor > 0) {
            $where[] = 'p.payment_id > ?';
            $params[] = $cursor;
        }

        $fetched = $this->fetchCradScopedPayments($where, $params, $limit + 1);
        $hasMore = count($fetched) > $limit;
        if ($hasMore) {
            array_pop($fetched);
        }
        $nextCursor = ($hasMore && $fetched !== []) ? (int) $fetched[count($fetched) - 1]['transaction_id'] : null;

        return $this->json(200, [
            'ok' => true,
            'correlation_id' => $caller->correlationId,
            'data' => [
                'currency' => 'PHP',
                'transactions' => $fetched,
                'next_cursor' => $nextCursor,
                'has_more' => $hasMore,
                'server_time_manila' => (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format(DateTimeInterface::ATOM),
                'recommended_next_poll_seconds' => 300,
            ],
        ], $caller->correlationId);
    }

    /**
     * Fetches payments strictly scoped to CRAD billing items (allocated verified payments
     * or non-verified gateway attempts on billings that contain a CRAD item).
     *
     * @param list<string> $extraWhere
     * @param list<mixed> $extraParams
     * @return list<array<string, mixed>>
     */
    private function fetchCradScopedPayments(array $extraWhere, array $extraParams, int $limit): array
    {
        $feeMetaMap = $this->loadFeeMetadataMap();
        $officialCond = PaymentReportingScope::officialCondition('p');

        // Only return official verified payments (zero sandbox test Verified leak) or non-verified attempts
        $where = array_merge(
            ["(({$officialCond}) OR p.payment_status IN ('Pending', 'Cancelled', 'Expired'))"],
            $extraWhere
        );

        $sql = "SELECT p.payment_id, p.billing_id, p.student_id, s.student_number, s.full_name,
                       p.amount, p.payment_method, p.payment_channel, p.transaction_type,
                       p.payment_status, p.reference_number, p.payment_intent_id, p.receipt_number,
                       p.payment_date, p.verified_at, p.created_at,
                       b.academic_year, b.semester
                FROM payments p
                JOIN students s ON s.student_id = p.student_id
                LEFT JOIN billing b ON b.billing_id = p.billing_id
                WHERE " . implode(' AND ', $where) . "
                ORDER BY COALESCE(p.verified_at, p.created_at) ASC, p.payment_id ASC
                LIMIT " . max(1, min(500, $limit * 3));

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($extraParams);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($candidates === []) {
            return [];
        }

        $balanceSvc = new StudentBalanceReadModelService($this->pdo);
        $billingCache = [];
        $out = [];

        $allocStmt = $this->pdo->prepare(
            'SELECT pa.billing_item_id, pa.allocated_amount, bi.fee_id, bi.fee_name
             FROM payment_allocations pa
             JOIN billing_items bi ON bi.billing_item_id = pa.billing_item_id
             WHERE pa.payment_id = ?
             ORDER BY pa.allocation_id ASC'
        );

        foreach ($candidates as $p) {
            if (count($out) >= $limit) {
                break;
            }

            $pid = (int) $p['payment_id'];
            $billingId = (int) ($p['billing_id'] ?? 0);
            $allocStmt->execute([$pid]);
            $allocRows = $allocStmt->fetchAll(PDO::FETCH_ASSOC);

            $cradAllocatedCentavos = 0;
            $cradItems = [];

            foreach ($allocRows as $al) {
                $fid = $al['fee_id'] !== null ? (int) $al['fee_id'] : null;
                $meta = ($fid !== null && isset($feeMetaMap[$fid])) ? $feeMetaMap[$fid] : null;
                $fCode = strtoupper(trim((string) ($meta['fee_code'] ?? '')));
                $gCode = strtoupper(trim((string) ($meta['group_code'] ?? '')));
                $gName = trim((string) ($meta['group_name'] ?? ''));
                $fName = trim((string) ($al['fee_name'] ?? $meta['fee_name'] ?? ''));

                if (!$this->isCradFee($fCode, $gCode, $gName, $fName)) {
                    continue;
                }
                $c = PaymentMoney::fromDecimalString((string) ($al['allocated_amount'] ?? '0.00'), self::MAX_CENTAVOS)->toCentavos();
                $cradAllocatedCentavos += $c;
                $cradItems[] = [
                    'billing_item_id' => (int) $al['billing_item_id'],
                    'fee_code' => $fCode !== '' ? $fCode : $this->inferCradCode($fName, $fid),
                    'fee_description' => trim((string) ($meta['description'] ?? '')) ?: $fName,
                    'allocated_amount' => PaymentMoney::fromCentavos($c, self::MAX_CENTAVOS)->toDecimalString(),
                    'allocated_amount_centavos' => $c,
                ];
            }

            // For Pending/Cancelled/Expired attempts without allocations yet, include only if their billing has CRAD items
            $status = (string) ($p['payment_status'] ?? '');
            if ($cradItems === []) {
                if (!in_array($status, ['Pending', 'Cancelled', 'Expired'], true) || $billingId <= 0) {
                    continue;
                }
                if (!array_key_exists($billingId, $billingCache)) {
                    $billingCache[$billingId] = $balanceSvc->billingSummary($billingId);
                }
                $bSummary = $billingCache[$billingId];
                $hasCradItemOnBilling = false;
                foreach ((array) ($bSummary['items'] ?? []) as $bi) {
                    $fid = $bi['fee_id'] ?? null;
                    $meta = ($fid !== null && isset($feeMetaMap[(int) $fid])) ? $feeMetaMap[(int) $fid] : null;
                    if ($this->isCradFee(
                        strtoupper(trim((string) ($meta['fee_code'] ?? ''))),
                        strtoupper(trim((string) ($meta['group_code'] ?? ''))),
                        trim((string) ($meta['group_name'] ?? '')),
                        trim((string) ($bi['fee_name'] ?? ''))
                    )) {
                        $hasCradItemOnBilling = true;
                        break;
                    }
                }
                if (!$hasCradItemOnBilling) {
                    continue;
                }
            }

            // Determine allow_crad_progress: true ONLY when Verified AND all CRAD items covered by this payment have 0.00 balance
            $allowProgress = false;
            if ($status === 'Verified' && $cradItems !== [] && $billingId > 0) {
                if (!array_key_exists($billingId, $billingCache)) {
                    $billingCache[$billingId] = $balanceSvc->billingSummary($billingId);
                }
                $bSummary = $billingCache[$billingId];
                $itemOutstandingMap = [];
                foreach ((array) ($bSummary['items'] ?? []) as $bi) {
                    $itemOutstandingMap[(int) $bi['billing_item_id']] = [
                        'outstanding_centavos' => (int) ($bi['outstanding_centavos'] ?? 0),
                        'status' => (string) ($bi['status'] ?? 'Unpaid'),
                    ];
                }
                $allCoveredZero = true;
                foreach ($cradItems as $ci) {
                    $st = $itemOutstandingMap[$ci['billing_item_id']] ?? null;
                    if ($st === null || $st['outstanding_centavos'] !== 0 || !in_array($st['status'], ['Paid', 'Verified'], true)) {
                        $allCoveredZero = false;
                        break;
                    }
                }
                $allowProgress = $allCoveredZero;
            }

            $reportedAmountC = $cradItems !== []
                ? $cradAllocatedCentavos
                : PaymentMoney::fromDecimalString((string) ($p['amount'] ?? '0.00'), self::MAX_CENTAVOS)->toCentavos();

            $paymentDateIso = !empty($p['payment_date'])
                ? $this->toManilaIso((string) $p['payment_date'])
                : $this->toManilaIso((string) ($p['verified_at'] ?: ($p['created_at'] ?? '')));
            $intentId = trim((string) ($p['payment_intent_id'] ?? ''));
            $confirmationNumber = $intentId !== '' ? $intentId : (string) ($p['reference_number'] ?? '');

            $out[] = [
                'transaction_id' => $pid,
                'assessment_id' => $billingId > 0 ? $billingId : null,
                'student_number' => (string) ($p['student_number'] ?? ''),
                'full_name' => (string) ($p['full_name'] ?? ''),
                'academic_year' => (string) ($p['academic_year'] ?? ''),
                'semester' => (string) ($p['semester'] ?? ''),
                'reference_number' => (string) ($p['reference_number'] ?? ''),
                'confirmation_number' => $confirmationNumber,
                'receipt_number' => $status === 'Verified' ? ((string) ($p['receipt_number'] ?? '') ?: null) : null,
                'payment_method' => (string) ($p['payment_method'] ?? ''),
                'payment_channel' => (string) ($p['payment_channel'] ?? ''),
                'transaction_type' => (string) ($p['transaction_type'] ?? ''),
                'payment_status' => $status,
                'allow_crad_progress' => $allowProgress,
                'crad_amount' => PaymentMoney::fromCentavos($reportedAmountC, self::MAX_CENTAVOS)->toDecimalString(),
                'crad_amount_centavos' => $reportedAmountC,
                'currency' => 'PHP',
                'crad_items' => $cradItems,
                'payment_date' => $paymentDateIso,
                'verified_at' => $p['verified_at'] ? $this->toManilaIso((string) $p['verified_at']) : null,
                'created_at' => $this->toManilaIso((string) ($p['created_at'] ?? '')),
            ];
        }

        return $out;
    }

    private function isCradFee(string $feeCode, string $groupCode, string $groupName, string $feeName): bool
    {
        $codeUpper = strtoupper(trim($feeCode));
        foreach ($this->cradPrefixes as $prefix) {
            if ($codeUpper !== '' && str_starts_with($codeUpper, $prefix)) {
                return true;
            }
        }
        $gCodeUpper = strtoupper(trim($groupCode));
        if (in_array($gCodeUpper, ['CRAD', 'RESEARCH'], true)) {
            return true;
        }
        $gNameUpper = strtoupper(trim($groupName));
        if ($gNameUpper === 'CRAD' || $gNameUpper === 'CRAD / RESEARCH' || str_starts_with($gNameUpper, 'CRAD ')) {
            return true;
        }
        $fNameUpper = strtoupper(trim($feeName));
        foreach ($this->cradPrefixes as $prefix) {
            if ($fNameUpper !== '' && str_starts_with($fNameUpper, $prefix)) {
                return true;
            }
        }
        return false;
    }

    private function inferCradCode(string $feeName, ?int $feeId): string
    {
        $upper = strtoupper(trim($feeName));
        if (preg_match('/\b(CRAD-[A-Z0-9_-]+|RES-[A-Z0-9_-]+)\b/', $upper, $m)) {
            return $m[1];
        }
        if (str_contains($upper, 'RESEARCH 1')) {
            return 'CRAD-RES1';
        }
        if (str_contains($upper, 'RESEARCH 2')) {
            return 'CRAD-RES2';
        }
        return 'CRAD-' . ($feeId !== null ? (string) $feeId : 'FEE');
    }

    /** @return array<int, array<string, mixed>> */
    private function loadFeeMetadataMap(): array
    {
        if (!$this->hasTable('fees')) {
            return [];
        }
        $hasGroups = $this->hasTable('fee_catalog_groups');
        $sql = $hasGroups
            ? 'SELECT f.fee_id, f.fee_code, f.fee_name, f.description, g.category_code, g.group_code, g.group_name
               FROM fees f
               LEFT JOIN fee_catalog_groups g ON g.fee_catalog_group_id = f.fee_catalog_group_id'
            : "SELECT f.fee_id, f.fee_code, f.fee_name, f.description, 'NON_ACADEMIC' AS category_code, '' AS group_code, '' AS group_name
               FROM fees f";
        $map = [];
        foreach ($this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[(int) $row['fee_id']] = $row;
        }
        return $map;
    }

    private function versionAppliesToProgram(int $versionId, int $lineId, string $programCode): bool
    {
        if (!$this->hasTable('fee_group_version_scopes')) {
            return true;
        }
        $q = $this->pdo->prepare('SELECT scope_type, program_code FROM fee_group_version_scopes WHERE fee_group_version_id = ?');
        $q->execute([$versionId]);
        $scopes = $q->fetchAll(PDO::FETCH_ASSOC);
        if ($scopes !== []) {
            $matched = false;
            foreach ($scopes as $s) {
                $st = strtoupper((string) ($s['scope_type'] ?? ''));
                $pc = strtoupper(trim((string) ($s['program_code'] ?? '')));
                if ($st === 'ALL' || $pc === '' || $pc === $programCode) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                return false;
            }
        }
        if ($this->hasTable('fee_breakdown_line_scopes')) {
            $lq = $this->pdo->prepare('SELECT scope_type, program_code FROM fee_breakdown_line_scopes WHERE fee_breakdown_line_id = ?');
            $lq->execute([$lineId]);
            $lScopes = $lq->fetchAll(PDO::FETCH_ASSOC);
            if ($lScopes !== []) {
                foreach ($lScopes as $s) {
                    $st = strtoupper((string) ($s['scope_type'] ?? ''));
                    $pc = strtoupper(trim((string) ($s['program_code'] ?? '')));
                    if ($st === 'ALL' || $pc === '' || $pc === $programCode) {
                        return true;
                    }
                }
                return false;
            }
        }
        return true;
    }

    private function hasTable(string $table): bool
    {
        if (array_key_exists($table, $this->tableCache)) {
            return $this->tableCache[$table];
        }
        try {
            $q = $this->pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ? LIMIT 1');
            $q->execute([$table]);
            $this->tableCache[$table] = $q->fetchColumn() !== false;
        } catch (Throwable) {
            $this->tableCache[$table] = false;
        }
        return $this->tableCache[$table];
    }

    private function queryParam(GatewayHttpRequest $request, string $key, string $default = ''): string
    {
        if (array_key_exists($key, $request->query) && !is_array($request->query[$key])) {
            return (string) $request->query[$key];
        }
        $qPos = strpos($request->pathWithQuery, '?');
        if ($qPos !== false) {
            $parsed = [];
            parse_str(substr($request->pathWithQuery, $qPos + 1), $parsed);
            if (array_key_exists($key, $parsed) && !is_array($parsed[$key])) {
                return (string) $parsed[$key];
            }
        }
        return $default;
    }

    private function toManilaIso(string $mysqlDatetime): ?string
    {
        $clean = trim($mysqlDatetime);
        if ($clean === '') {
            return null;
        }
        try {
            $tz = new DateTimeZone('Asia/Manila');
            return (new DateTimeImmutable($clean, $tz))->format(DateTimeInterface::ATOM);
        } catch (Throwable) {
            return $clean;
        }
    }

    private function parseToManilaMysql(string $iso): ?string
    {
        try {
            $dt = new DateTimeImmutable($iso);
            return $dt->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $body */
    private function json(int $status, array $body, string $correlationId): GatewayHttpResponse
    {
        return new GatewayHttpResponse(
            $status,
            $body,
            [
                'Cache-Control' => 'no-store',
                'X-Correlation-Id' => $correlationId,
            ]
        );
    }
}
