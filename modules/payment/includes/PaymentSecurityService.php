<?php
/**
 * SMS 2 - Payment Security Coordinator
 * 
 * Centralized security service for the Payment Module.
 * Extends global authentication, RBAC, and CSRF with payment-specific object
 * ownership, context validation, and state validation.
 */

declare(strict_types=1);

require_once ROOT_PATH . '/includes/security.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once __DIR__ . '/ledger/PaymentLedgerPosting.php';   // S0-2b: LedgerMoney (centavos, no float)
require_once __DIR__ . '/PaymentAllocationService.php';

class PaymentSecurityService {
    private $pdo;

    public function __construct(PDO $pdo) {
        $this->pdo = $pdo;
    }

    /**
     * Enforces Role/Permission AND Object Ownership/Scope.
     * 
     * @param int $userId Authenticated user ID
     * @param string $role Authenticated user role key
     * @param string $permission The specific permission required (e.g. 'payment.ocr.scan')
     * @param int $objectId The ID of the object being accessed
     * @param string $objectType 'student', 'billing', 'payment', 'concern'
     * @return bool True if authorized, throws Exception if not.
     */
    public function ensurePaymentAccess(int $userId, string $role, string $permission, int $objectId, string $objectType): bool {
        // 1. Enforce global permission (Admin/Accounting/Cashier must have the granular permission)
        if ($role !== 'student') {
            if (!paymentRoleAllowsPermission($role, $permission) || !userCanAccessModule($permission)) {
                throw new Exception("Access Denied: Missing required permission '$permission'.");
            }
        }

        // 2. Enforce object-level scope
        if ($role === 'student') {
            return $this->validateStudentOwnership($userId, $objectId, $objectType);
        }

        // 3. For Cashier/Accounting, if they have the permission, they can access the object 
        // within the system, but we can add further constraints here if needed in the future.
        return true;
    }

    /**
     * Validates that the given object belongs to the currently logged in student.
     */
    private function validateStudentOwnership(int $userId, int $objectId, string $objectType): bool {
        // Find the student_id for the logged in user
        $stmt = $this->pdo->prepare("SELECT student_id FROM students WHERE user_id = :uid LIMIT 1");
        $stmt->execute([':uid' => $userId]);
        $studentId = $stmt->fetchColumn();

        if (!$studentId) {
            throw new Exception("Access Denied: User is not linked to a student profile.");
        }

        $isValid = false;

        switch ($objectType) {
            case 'billing':
                $stmt = $this->pdo->prepare("SELECT 1 FROM billing WHERE billing_id = ? AND student_id = ?");
                $stmt->execute([$objectId, $studentId]);
                $isValid = (bool) $stmt->fetchColumn();
                break;
            case 'payment':
                $stmt = $this->pdo->prepare("SELECT 1 FROM payments WHERE payment_id = ? AND student_id = ?");
                $stmt->execute([$objectId, $studentId]);
                $isValid = (bool) $stmt->fetchColumn();
                break;
            case 'concern':
                $stmt = $this->pdo->prepare("SELECT 1 FROM payment_concerns WHERE concern_id = ? AND student_id = ?");
                $stmt->execute([$objectId, $studentId]);
                $isValid = (bool) $stmt->fetchColumn();
                break;
            case 'student':
                $isValid = ($objectId == $studentId);
                break;
            default:
                throw new Exception("Unknown object type: $objectType");
        }

        if (!$isValid) {
            throw new Exception("Access Denied: You do not have ownership of this $objectType record.");
        }

        return true;
    }

    /**
     * Validates the context of a payment (e.g. checking if the amount is valid for the context)
     *
     * S0-2b: amounts are integer centavos (no float). Stored DECIMALs are read as strings and converted with
     * LedgerMoney::storedToCentavos(). The accept/refuse result and the message text are the same as before for the
     * same input (parity test tests/payment-cashier-walkin-ledger-mariadb-regression.php). Only caller: the Cashier.
     *
     * @param int $amountCentavos            the amount applied, in centavos
     * @param int $outstandingBalanceCentavos the billing's remaining balance, in centavos
     */
    public function validatePaymentContext(string $context, int $amountCentavos, int $outstandingBalanceCentavos, array $billingData = [], ?int $itemId = null, ?int $categoryId = null): bool {
        if ($amountCentavos <= 0) {
            throw new Exception("Invalid Payment Amount: Must be greater than zero.");
        }

        if ($amountCentavos > $outstandingBalanceCentavos && $context !== 'ENROLLMENT_PRIORITY') {
            throw new Exception("Invalid Payment Amount: Amount cannot exceed the outstanding balance.");
        }

        switch ($context) {
            case 'ENROLLMENT_PRIORITY':
                if (empty($billingData) || !isset($billingData['billing_type']) || $billingData['billing_type'] !== 'Enrollment') {
                    throw new Exception("Invalid Context: Cannot apply Enrollment Priority Mode to a non-enrollment billing.");
                }
                break;
            case 'GENERAL_PRIORITY':
                if ($outstandingBalanceCentavos <= 0) {
                    throw new Exception("Invalid Context: Cannot apply General Priority to a fully paid billing.");
                }
                break;
            case 'SPECIFIC_ITEM':
                if (!$itemId) {
                    throw new Exception("Invalid Context: Specific item must be provided for SPECIFIC_ITEM context.");
                }
                $billingId = !empty($billingData['billing_id']) ? (int)$billingData['billing_id'] : 0;
                $sql = "SELECT billing_item_id, remaining_amount FROM billing_items WHERE billing_item_id = ?";
                $params = [$itemId];
                if ($billingId > 0) {
                    $sql .= " AND billing_id = ?";
                    $params[] = $billingId;
                }
                $stmtItem = $this->pdo->prepare($sql);
                $stmtItem->execute($params);
                $item = $stmtItem->fetch(PDO::FETCH_ASSOC);
                $authItemMap = $billingId > 0 ? (new PaymentAllocationService($this->pdo))->authoritativeItemCentavosMap($billingId) : null;
                if (!$item) {
                    $itemRemainingCentavos = 0;
                } elseif ($authItemMap !== null) {
                    $itemRemainingCentavos = $authItemMap[(int) $item['billing_item_id']] ?? 0;
                } else {
                    $itemRemainingCentavos = LedgerMoney::storedToCentavos($item['remaining_amount']);
                }
                if (!$item || $itemRemainingCentavos <= 0) {
                    throw new Exception("Invalid Context: The selected item is either not payable or does not exist.");
                }
                if ($amountCentavos > $itemRemainingCentavos) {
                    throw new Exception("Invalid Payment Amount: Amount (₱" . LedgerMoney::formatCentavos($amountCentavos) . ") exceeds the item's outstanding balance (₱" . LedgerMoney::formatCentavos($itemRemainingCentavos) . ").");
                }
                break;
            case 'CATEGORY_PRIORITY':
                if (!$categoryId) {
                    throw new Exception("Invalid Context: Category must be provided for CATEGORY_PRIORITY context.");
                }
                $billingId = !empty($billingData['billing_id']) ? (int)$billingData['billing_id'] : 0;
                $authItemMap = $billingId > 0 ? (new PaymentAllocationService($this->pdo))->authoritativeItemCentavosMap($billingId) : null;
                if ($authItemMap !== null) {
                    $stmtCatIds = $this->pdo->prepare(
                        "SELECT bi.billing_item_id
                         FROM billing_items bi
                         JOIN fees f ON bi.fee_id = f.fee_id
                         WHERE f.category_id = ? AND bi.billing_id = ? AND bi.fee_group_version_id IS NULL"
                    );
                    $stmtCatIds->execute([$categoryId, $billingId]);
                    $catBalCentavos = 0;
                    foreach ($stmtCatIds->fetchAll(PDO::FETCH_COLUMN) as $catItemId) {
                        $catBalCentavos += $authItemMap[(int) $catItemId] ?? 0;
                    }
                    $catBalCentavos = min($catBalCentavos, $outstandingBalanceCentavos);
                } else {
                    $sql = "SELECT SUM(bi.remaining_amount) as cat_bal 
                            FROM billing_items bi 
                            JOIN fees f ON bi.fee_id = f.fee_id 
                            WHERE f.category_id = ? AND bi.status != 'Paid' AND bi.remaining_amount > 0";
                    $params = [$categoryId];
                    if ($billingId > 0) {
                        $sql .= " AND bi.billing_id = ?";
                        $params[] = $billingId;
                    }
                    $stmtCat = $this->pdo->prepare($sql);
                    $stmtCat->execute($params);
                    $catBal = $stmtCat->fetchColumn();   // NULL when no item matches, else a DECIMAL string
                    $catBalCentavos = ($catBal === null || $catBal === false) ? 0 : LedgerMoney::storedToCentavos($catBal);
                }
                if ($catBalCentavos <= 0) {
                    throw new Exception("Invalid Context: The selected category has no outstanding balance.");
                }
                if ($amountCentavos > $catBalCentavos) {
                    throw new Exception("Invalid Payment Amount: Amount (₱" . LedgerMoney::formatCentavos($amountCentavos) . ") exceeds the selected category's outstanding balance (₱" . LedgerMoney::formatCentavos($catBalCentavos) . ").");
                }
                break;
            default:
                throw new Exception("Invalid Allocation Context: The provided context '$context' is not recognized.");
        }

        return true;
    }

    /**
     * Validates the state of a payment/billing before allowing processing.
     */
    public function validatePaymentState(string $currentState, array $allowedStates, string $entity = "Record"): bool {
        if (!in_array($currentState, $allowedStates)) {
            throw new Exception("Invalid State: $entity is currently '$currentState', expected one of: " . implode(', ', $allowedStates));
        }
        return true;
    }
}
