<?php
declare(strict_types=1);

require_once __DIR__ . '/OfficialReceiptService.php';
require_once __DIR__ . '/PaymentMoney.php';
require_once __DIR__ . '/SchoolSalesInventoryService.php';

/**
 * SS-BR-04, SS-BR-06, SS-BR-07, SS-BR-08, SS-BR-09:
 * Processes student-linked School Sales Cash-Only checkout against the normalized catalog
 * using exact integer centavo arithmetic (PaymentMoney) and atomic inventory deduction.
 */
class CashSaleService
{
    private const MAX_CENTAVOS = 9999999999; // DECIMAL(10,2)

    public function __construct(private PDO $pdo, private ?PDO $corePdo = null) {}

    /**
     * @param array<int,array{sale_variant_id:mixed,quantity:mixed}> $items
     * @param string|int|float $cashReceived Exact decimal string preferred; strict Cash-Only tender.
     */
    public function create(
        int $studentId,
        int $cashierId,
        array $items,
        string|int|float $cashReceived,
        string $remarks = '',
        string $idempotencyKey = '',
        string $paymentMethod = 'Cash'
    ): array {
        // SS-BR-07: Strict CASH-ONLY enforcement. PayMongo QR Ph / online / digital methods are hard-blocked.
        if (strcasecmp(trim($paymentMethod), 'Cash') !== 0) {
            throw new InvalidArgumentException('School Sales are strictly Cash-Only. PayMongo QR Ph and digital payment methods are prohibited.');
        }
        if ($studentId <= 0 || $cashierId <= 0 || !$items) {
            throw new InvalidArgumentException('Student and at least one school item are required.');
        }
        if (!preg_match('/^[A-Za-z0-9._:-]{16,128}$/', $idempotencyKey)) {
            throw new InvalidArgumentException('The sale request expired. Refresh the page and try again.');
        }

        $cashReceivedMoney = self::parseMoneyInput($cashReceived);
        $cashReceivedCentavos = $cashReceivedMoney->toCentavos();

        $requested = [];
        foreach ($items as $item) {
            $variantId = (int)($item['sale_variant_id'] ?? 0);
            $quantity = (int)($item['quantity'] ?? 0);
            if ($variantId <= 0 || $quantity <= 0 || $quantity > 100) {
                throw new InvalidArgumentException('Each school item needs a valid quantity.');
            }
            $requested[$variantId] = ($requested[$variantId] ?? 0) + $quantity;
            if ($requested[$variantId] > 100) {
                throw new InvalidArgumentException('A school-item quantity cannot exceed 100.');
            }
        }
        ksort($requested, SORT_NUMERIC);

        $inventoryService = new SchoolSalesInventoryService($this->pdo, $this->corePdo);
        $hasInventoryTable = $inventoryService->inventoryTableInstalled();

        (new OfficialReceiptService($this->pdo))->ensureSequence();
        $this->pdo->beginTransaction();
        try {
            // D-1b lock order: OR sequence -> catalogue rows -> inventory rows -> applicability rows -> student row.
            $receipts = new OfficialReceiptService($this->pdo);
            $receipts->lock();

            $marks = implode(',', array_fill(0, count($requested), '?'));
            $catalogStmt = $this->pdo->prepare("SELECT v.sale_variant_id,v.variant_code,v.variant_name,v.size_label,i.sale_item_id,i.item_code,i.item_name,i.applicability_mode,c.sale_category_id,c.category_code,c.category_name,t.type_code AS item_type_code,t.type_name AS item_type_name,p.sale_variant_price_id,p.amount,p.effective_from,p.effective_to,b.book_title,b.author AS book_author,b.publisher AS book_publisher,b.edition AS book_edition,b.isbn AS book_isbn FROM school_sale_item_variants v JOIN school_sale_items i ON i.sale_item_id=v.sale_item_id AND i.status='Active' JOIN school_sale_categories c ON c.sale_category_id=i.sale_category_id AND c.status='Active' JOIN school_sale_item_types t ON t.sale_item_type_id=i.sale_item_type_id AND t.status='Active' JOIN school_sale_variant_prices p ON p.sale_variant_id=v.sale_variant_id AND p.status='Active' AND p.effective_from<=UTC_TIMESTAMP() AND (p.effective_to IS NULL OR p.effective_to>UTC_TIMESTAMP()) LEFT JOIN school_sale_book_details b ON b.sale_item_id=i.sale_item_id WHERE v.status='Active' AND v.sale_variant_id IN ({$marks}) ORDER BY v.sale_variant_id,p.sale_variant_price_id FOR UPDATE");
            $catalogStmt->execute(array_keys($requested));
            $catalogRows = $catalogStmt->fetchAll(PDO::FETCH_ASSOC);

            $trackedInventory = [];
            if ($hasInventoryTable) {
                $invStmt = $this->pdo->prepare("SELECT sale_variant_id, available_qty FROM school_sales_inventory WHERE sale_variant_id IN ({$marks}) ORDER BY sale_variant_id FOR UPDATE");
                $invStmt->execute(array_keys($requested));
                foreach ($invStmt->fetchAll(PDO::FETCH_ASSOC) as $invRow) {
                    $trackedInventory[(int)$invRow['sale_variant_id']] = (int)$invRow['available_qty'];
                }
            }

            $itemIds = array_values(array_unique(array_map(fn(array $r): int => (int)$r['sale_item_id'], $catalogRows)));
            $applicability = [];
            if ($itemIds !== []) {
                $applicabilityStmt = $this->pdo->prepare('SELECT sale_item_id, program_code, year_level FROM school_sale_item_applicability WHERE sale_item_id IN ('
                    . implode(',', array_fill(0, count($itemIds), '?')) . ") AND status='Active' ORDER BY sale_item_id FOR UPDATE");
                $applicabilityStmt->execute($itemIds);
                foreach ($applicabilityStmt->fetchAll(PDO::FETCH_ASSOC) as $a) {
                    $applicability[(int)$a['sale_item_id']][] = $a;
                }
            }

            $this->pdo->prepare('SELECT student_id FROM students WHERE student_id=? FOR UPDATE')->execute([$studentId]);

            // Replay check (OR sequence was locked but never consumed).
            $duplicate = $this->pdo->prepare('SELECT cs.cash_sale_id, ct.official_receipt_number, ct.school_sale_total, ct.change_amount FROM cashier_transactions ct JOIN cash_sales cs ON cs.cashier_transaction_id = ct.cashier_transaction_id WHERE ct.cashier_user_id = ? AND ct.idempotency_key = ? LIMIT 1');
            $duplicate->execute([$cashierId, $idempotencyKey]);
            if ($existing = $duplicate->fetch(PDO::FETCH_ASSOC)) {
                $this->pdo->commit();
                $totalDec = PaymentMoney::fromDecimalString((string)$existing['school_sale_total'], self::MAX_CENTAVOS)->toDecimalString();
                $changeDec = PaymentMoney::fromDecimalString((string)$existing['change_amount'], self::MAX_CENTAVOS)->toDecimalString();
                return [
                    'cash_sale_id' => (int)$existing['cash_sale_id'],
                    'receipt_number' => $existing['official_receipt_number'],
                    'total' => $totalDec,
                    'change' => $changeDec,
                    'payment_method' => 'Cash',
                    'duplicate' => true,
                ];
            }

            $studentStmt = $this->pdo->prepare("SELECT s.student_id, UPPER(NULLIF(TRIM(s.course), '')) AS program_code, NULLIF(TRIM(s.year_level), '') AS year_level, (SELECT b.academic_year FROM billing b WHERE b.student_id=s.student_id ORDER BY b.created_at DESC LIMIT 1) AS academic_year, (SELECT b.semester FROM billing b WHERE b.student_id=s.student_id ORDER BY b.created_at DESC LIMIT 1) AS semester FROM students s WHERE s.student_id=?");
            $studentStmt->execute([$studentId]);
            $student = $studentStmt->fetch(PDO::FETCH_ASSOC);
            if (!$student) throw new RuntimeException('Student record not found.');

            $catalog = [];
            foreach ($catalogRows as $row) {
                $variantId = (int)$row['sale_variant_id'];
                if (isset($catalog[$variantId])) throw new RuntimeException('A selected school item has conflicting active prices.');
                $this->assertApplicable($row, $student, $applicability[(int)$row['sale_item_id']] ?? []);
                if ($row['item_type_code'] === 'BOOK' && trim((string)($row['book_title'] ?? '')) === '') {
                    throw new RuntimeException('A selected book is missing required catalog details.');
                }
                $catalog[$variantId] = $row;
            }
            if (count($catalog) !== count($requested)) {
                throw new RuntimeException('One or more selected school items are no longer available.');
            }

            // SS-BR-06: Validate available stock before consuming OR number or creating sale rows.
            foreach ($requested as $variantId => $quantity) {
                if (array_key_exists($variantId, $trackedInventory) && $trackedInventory[$variantId] < $quantity) {
                    throw new SchoolSalesInventoryException('INSUFFICIENT_STOCK', 'Insufficient available stock for ' . $catalog[$variantId]['item_name'] . '.', 409);
                }
            }

            // SS-BR-04: Exact integer-centavo subtotal & total calculation (zero floats).
            $lines = [];
            $totalCentavos = 0;
            foreach ($requested as $variantId => $quantity) {
                $row = $catalog[$variantId];
                $unitCentavos = PaymentMoney::fromDecimalString((string)$row['amount'], self::MAX_CENTAVOS)->toCentavos();
                $lineCentavos = $unitCentavos * $quantity;
                $totalCentavos += $lineCentavos;
                $lines[] = [$row, $quantity, PaymentMoney::fromCentavos($lineCentavos, self::MAX_CENTAVOS)->toDecimalString()];
            }
            if ($totalCentavos <= 0 || $cashReceivedCentavos < $totalCentavos) {
                throw new RuntimeException('Cash received cannot be less than the school-sale total. Partial payments are not supported.');
            }

            $totalDecimal = PaymentMoney::fromCentavos($totalCentavos, self::MAX_CENTAVOS)->toDecimalString();
            $cashReceivedDecimal = $cashReceivedMoney->toDecimalString();
            $changeDecimal = PaymentMoney::fromCentavos($cashReceivedCentavos - $totalCentavos, self::MAX_CENTAVOS)->toDecimalString();

            $receipt = $receipts->consume();
            $correlationId = $this->uuidV4();
            $transactionNumber = 'CS-' . gmdate('Ymd-His') . '-' . strtoupper(bin2hex(random_bytes(3)));

            $transactionStmt = $this->pdo->prepare("INSERT INTO cashier_transactions (transaction_number,transaction_type,student_id,cashier_user_id,academic_year_snapshot,semester_snapshot,fee_total,school_sale_total,grand_total,cash_received,change_amount,official_receipt_number,idempotency_key,correlation_id,status) VALUES (?,'SCHOOL_SALE',?,?,?,?,0,?,?,?,?,?,?,?,'Completed')");
            $transactionStmt->execute([$transactionNumber, $studentId, $cashierId, $student['academic_year'] ?? null, $student['semester'] ?? null, $totalDecimal, $totalDecimal, $cashReceivedDecimal, $changeDecimal, $receipt, $idempotencyKey, $correlationId]);
            $transactionId = (int)$this->pdo->lastInsertId();

            $saleStmt = $this->pdo->prepare('INSERT INTO cash_sales (cashier_transaction_id,student_id,cashier_id,receipt_number,academic_year_snapshot,year_level_snapshot,total_amount,cash_received,change_amount,remarks) VALUES (?,?,?,?,?,?,?,?,?,?)');
            $saleStmt->execute([$transactionId, $studentId, $cashierId, $receipt, $student['academic_year'] ?? null, $student['year_level'] ?? null, $totalDecimal, $cashReceivedDecimal, $changeDecimal, $remarks !== '' ? $remarks : null]);
            $saleId = (int)$this->pdo->lastInsertId();

            $lineStmt = $this->pdo->prepare("INSERT INTO cash_sale_items (cash_sale_id,sale_item_id,sale_variant_id,sale_variant_price_id,sale_category_id,category_name_snapshot,category_code_snapshot,item_type_code_snapshot,item_type_name_snapshot,item_name_snapshot,item_code_snapshot,variant_code_snapshot,variant_name_snapshot,size_label_snapshot,unit_price_snapshot,price_effective_from_snapshot,price_effective_to_snapshot,applicability_mode_snapshot,student_program_snapshot,student_year_level_snapshot,applicability_result_snapshot,book_title_snapshot,book_author_snapshot,book_publisher_snapshot,book_edition_snapshot,book_isbn_snapshot,quantity,line_total) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?, 'MATCHED',?,?,?,?,?,?,?)");
            $deductedVariants = [];
            foreach ($lines as [$row, $quantity, $lineTotalDecimal]) {
                $lineStmt->execute([$saleId, $row['sale_item_id'], $row['sale_variant_id'], $row['sale_variant_price_id'], $row['sale_category_id'], $row['category_name'], $row['category_code'], $row['item_type_code'], $row['item_type_name'], $row['item_name'], $row['item_code'], $row['variant_code'], $row['variant_name'], $row['size_label'], $row['amount'], $row['effective_from'], $row['effective_to'], $row['applicability_mode'], $student['program_code'], $student['year_level'], $row['book_title'], $row['book_author'], $row['book_publisher'], $row['book_edition'], $row['book_isbn'], $quantity, $lineTotalDecimal]);
                if (array_key_exists((int)$row['sale_variant_id'], $trackedInventory)) {
                    $inventoryService->deductForSaleInTx((int)$row['sale_variant_id'], $quantity, $saleId, $cashierId, $correlationId, true);
                    $deductedVariants[] = (int)$row['sale_variant_id'];
                }
            }

            $this->pdo->commit();
            if ($deductedVariants !== []) {
                $inventoryService->syncAlertsAfterCommit($deductedVariants);
            }
            return [
                'cash_sale_id' => $saleId,
                'receipt_number' => $receipt,
                'total' => $totalDecimal,
                'change' => $changeDecimal,
                'payment_method' => 'Cash',
                'duplicate' => false,
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) $this->pdo->rollBack();
            throw $e;
        }
    }

    private static function parseMoneyInput(string|int|float $value): PaymentMoney
    {
        if (is_int($value)) {
            if ($value < 0) throw new InvalidArgumentException('Cash received cannot be negative.');
            return PaymentMoney::fromDecimalString((string)$value . '.00', self::MAX_CENTAVOS);
        }
        if (is_string($value)) {
            return PaymentMoney::fromDecimalString($value, self::MAX_CENTAVOS);
        }
        // Backward-compatible safe conversion for legacy numeric test callers.
        $formatted = sprintf('%.2F', $value);
        return PaymentMoney::fromDecimalString($formatted, self::MAX_CENTAVOS);
    }

    /** @param list<array<string,mixed>> $assignments */
    private function assertApplicable(array $item, array $student, array $assignments): void
    {
        if ($item['applicability_mode'] === 'ALL' && $assignments === []) return;
        if ($item['applicability_mode'] !== 'RESTRICTED' || !$student['program_code'] || !$student['year_level']) {
            throw new RuntimeException('A selected school item is not applicable to this student.');
        }
        foreach ($assignments as $assignment) {
            $programMatches = $assignment['program_code'] === null || strtoupper(trim($assignment['program_code'])) === $student['program_code'];
            $yearMatches = $assignment['year_level'] === null || trim($assignment['year_level']) === $student['year_level'];
            if ($programMatches && $yearMatches) return;
        }
        throw new RuntimeException('A selected school item is not applicable to this student.');
    }

    private function uuidV4(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
