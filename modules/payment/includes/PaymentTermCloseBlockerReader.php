<?php

declare(strict_types=1);

require_once __DIR__ . '/AcademicTermContracts.php';

/**
 * Payment-side, read-only implementation of TermCloseBlockerReader (FS-06, FS-T4).
 *
 * Owner-approved rules (2026-11-13):
 * - Pending payment verification on the term's billing blocks closing (J5.25).
 * - Payment concerns awaiting a decision (Pending, On Hold), or Rejected without a recorded
 *   reason, block closing (J5.26). A concern with no payment, a missing payment, or a payment
 *   without billing cannot be placed in a term; it blocks closing ANY term until resolved (I2).
 *   A term is never inferred from submission dates.
 * - Reconciliation: a bank row dated within the term that is Unmatched, or that belongs to a
 *   statement still Pending, blocks closing (I1).
 *
 * Every blocker names its records (ids only, no student data). This class only reads.
 */
final class PaymentTermCloseBlockerReader implements TermCloseBlockerReader
{
    public const ITEM_LIMIT = 100;

    private const CONCERN_OPEN = "(c.verification_status IN ('Pending', 'On Hold')
        OR (c.verification_status = 'Rejected' AND (c.remarks IS NULL OR c.remarks NOT LIKE '%[Review]%')))";

    private const CONCERN_FROM = 'FROM payment_concerns c
        LEFT JOIN payments p ON p.payment_id = c.payment_id
        LEFT JOIN billing b ON b.billing_id = p.billing_id';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function closeBlockers(array $term): array
    {
        $ay = (string) $term['ay_code'];
        $semester = (string) $term['semester_type'];
        $blockers = [];

        $this->add($blockers, 'PENDING_PAYMENT_VERIFICATION',
            'Some payments for this term are still waiting for verification.',
            "FROM payments p JOIN billing b ON b.billing_id = p.billing_id
             WHERE p.payment_status = 'Pending' AND TRIM(b.academic_year) = ? AND b.semester = ?",
            'p.payment_id, p.payment_status',
            'p.payment_id', [$ay, $semester]);

        $this->add($blockers, 'UNRESOLVED_PAYMENT_CONCERNS',
            'Some payment concerns for this term still need a decision, or were rejected without a reason.',
            self::CONCERN_FROM . ' WHERE ' . self::CONCERN_OPEN . ' AND b.billing_id IS NOT NULL
                AND TRIM(b.academic_year) = ? AND b.semester = ?',
            "c.concern_id, c.verification_status,
             CASE WHEN c.verification_status = 'Rejected' THEN 'REJECTED_WITHOUT_REASON' ELSE 'AWAITING_DECISION' END AS issue",
            'c.concern_id', [$ay, $semester]);

        $this->add($blockers, 'UNPLACED_PAYMENT_CONCERNS',
            'Some payment concerns are not linked to a payment or billing, so they block closing every term until resolved.',
            self::CONCERN_FROM . ' WHERE ' . self::CONCERN_OPEN . ' AND b.billing_id IS NULL',
            "c.concern_id, c.verification_status,
             CASE WHEN c.verification_status = 'Rejected' THEN 'REJECTED_WITHOUT_REASON' ELSE 'AWAITING_DECISION' END AS issue,
             CASE WHEN c.payment_id IS NULL THEN 'NO_PAYMENT'
                  WHEN p.payment_id IS NULL THEN 'PAYMENT_NOT_FOUND'
                  ELSE 'PAYMENT_WITHOUT_BILLING' END AS link_problem",
            'c.concern_id', []);

        $this->add($blockers, 'UNFINISHED_RECONCILIATION',
            'Some bank transactions dated in this term are not reconciled yet.',
            "FROM bank_statement_rows r JOIN bank_statements s ON s.id = r.statement_id
             WHERE r.transaction_date BETWEEN ? AND ?
               AND (r.status NOT IN ('Matched', 'Not Applicable', 'Ignored') OR s.status IN ('Pending', 'In Progress', 'Reopened'))",
            "r.id AS bank_row_id, r.statement_id, r.transaction_date,
             CASE
                WHEN r.status NOT IN ('Matched', 'Not Applicable', 'Ignored') THEN UPPER(REPLACE(r.status, ' ', '_'))
                ELSE CONCAT('STATEMENT_', UPPER(REPLACE(s.status, ' ', '_')))
             END AS issue",
            'r.transaction_date, r.id', [(string) $term['start_date'], (string) $term['end_date']]);

        return $blockers;
    }

    /**
     * @param list<array<string,mixed>> $blockers
     * @param list<string> $params
     */
    private function add(array &$blockers, string $code, string $message, string $fromWhere, string $columns,
                         string $orderBy, array $params): void
    {
        $count = $this->pdo->prepare('SELECT COUNT(*) ' . $fromWhere);
        $count->execute($params);
        $total = (int) $count->fetchColumn();
        if ($total === 0) return;

        $items = $this->pdo->prepare('SELECT ' . $columns . ' ' . $fromWhere . ' ORDER BY ' . $orderBy . ' LIMIT ' . self::ITEM_LIMIT);
        $items->execute($params);
        $rows = array_map(static function (array $row): array {
            foreach ($row as $key => $value) {
                if (is_string($value) && ctype_digit($value) && str_ends_with((string) $key, '_id')) $row[$key] = (int) $value;
            }
            return $row;
        }, $items->fetchAll(PDO::FETCH_ASSOC));

        $blockers[] = [
            'code' => $code,
            'count' => $total,
            'message' => $message,
            'items' => $rows,
            'items_truncated' => $total > count($rows),
        ];
    }
}
