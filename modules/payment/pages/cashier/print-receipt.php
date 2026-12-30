<?php
declare(strict_types=1);

/**
 * Bestlink College of the Philippines — Printable Cashier Payment Receipt / Invoice (Exempt) — Student's Copy.
 * Zero PHP float arithmetic: all monetary values and amount-in-words conversion operate on exact integer centavos.
 */
require_once __DIR__ . '/../../../../config/config.php';
require_once ROOT_PATH . '/includes/authentication.php';
require_once ROOT_PATH . '/includes/audit.php';
require_once __DIR__ . '/../../database/db_connect.php';
require_once __DIR__ . '/../../includes/PaymentMoney.php';

requireAuth();
$paymentId = (int) ($_GET['payment_id'] ?? 0);
$saleId = (int) ($_GET['cash_sale_id'] ?? 0);
if ($paymentId === 0 && $saleId === 0 && isset($_GET['type'], $_GET['id'])) {
    $aliasType = strtolower(trim((string) $_GET['type']));
    $aliasId = (int) $_GET['id'];
    if ($aliasType === 'payment' && $aliasId > 0) {
        $paymentId = $aliasId;
    } elseif ($aliasType === 'cash_sale' && $aliasId > 0) {
        $saleId = $aliasId;
    }
}
if (($paymentId > 0) === ($saleId > 0)) {
    http_response_code(422);
    exit('Choose exactly one receipt record.');
}

$role = getCurrentUserRoleKey();
$viewerId = (int) getCurrentUserId();
$isStudent = $role === 'student';
$isCashier = $role === 'cashier';
$canReport = paymentEffectivePermission($role, 'ledger.view');
$recordType = $paymentId > 0 ? 'payment' : 'cash_sale';
$recordId = $paymentId > 0 ? $paymentId : $saleId;
$receipt = null;
$lines = [];

try {
    if ($paymentId > 0) {
        $stmt = $pdo->prepare("SELECT p.payment_id, p.student_id, p.verified_by AS cashier_id, p.receipt_number, p.reference_number, p.amount, p.cash_received, p.change_amount, p.payment_date, p.verified_at AS created_at, p.remarks, p.payment_status, s.user_id AS student_user_id, s.student_number, s.full_name, s.course, s.year_level, b.academic_year, b.semester FROM payments p JOIN students s ON s.student_id=p.student_id LEFT JOIN billing b ON b.billing_id=p.billing_id WHERE p.payment_id=? AND p.transaction_type='Walk-in' AND p.payment_channel='Cash' LIMIT 1");
        $stmt->execute([$paymentId]);
        $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($receipt) {
            $lineStmt = $pdo->prepare('SELECT 0 AS cash_sale_line_id, bi.fee_name AS description, 1 AS quantity, pa.allocated_amount AS unit_price, pa.allocated_amount AS line_total FROM payment_allocations pa JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id WHERE pa.payment_id=? ORDER BY pa.allocated_at, pa.allocation_id');
            $lineStmt->execute([$paymentId]);
            $lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        $stmt = $pdo->prepare("SELECT cs.cash_sale_id, cs.student_id, cs.cashier_id, cs.receipt_number, cs.total_amount AS amount, cs.cash_received, cs.change_amount, cs.sold_at AS created_at, cs.remarks, cs.sale_status AS payment_status, s.user_id AS student_user_id, s.student_number, s.full_name, s.course, s.year_level, cs.academic_year_snapshot AS academic_year, '' AS semester FROM cash_sales cs JOIN students s ON s.student_id=cs.student_id WHERE cs.cash_sale_id=? LIMIT 1");
        $stmt->execute([$saleId]);
        $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($receipt) {
            $lineStmt = $pdo->prepare('SELECT cash_sale_line_id, item_name_snapshot AS description, quantity, unit_price_snapshot AS unit_price, line_total FROM cash_sale_items WHERE cash_sale_id=? ORDER BY cash_sale_line_id');
            $lineStmt->execute([$saleId]);
            $lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Throwable $e) {
    error_log('Cashier receipt query failed: ' . $e->getMessage());
    http_response_code(503);
    exit('Receipt data is temporarily unavailable.');
}

if (!$receipt || ($paymentId > 0 && $receipt['payment_status'] !== 'Verified') || ($saleId > 0 && $receipt['payment_status'] !== 'Completed')) {
    http_response_code(404);
    exit('Completed cashier receipt not found.');
}
if ($isStudent && (int) $receipt['student_user_id'] !== $viewerId) {
    smsLogAccessDenied('Another student receipt');
    http_response_code(403);
    exit('You may only open your own receipt.');
}
if ($isCashier && (int) $receipt['cashier_id'] !== $viewerId) {
    smsLogAccessDenied('Another cashier receipt');
    http_response_code(403);
    exit('You may only open receipts you processed.');
}
if (!$isStudent && !$isCashier && !$canReport) {
    smsLogAccessDenied('Receipt');
    http_response_code(403);
    exit('Receipt access denied.');
}

$voidRecords = [];
$lineReversals = [];
$refundedCentavos = 0;
if ($saleId > 0) {
    try {
        $voidStmt = $pdo->prepare(
            "SELECT cashier_sale_void_id, refund_slip_number, refund_total, reason, completed_at
             FROM cashier_sale_voids
             WHERE original_cash_sale_id = ? AND status = 'Completed'
             ORDER BY completed_at ASC, cashier_sale_void_id ASC"
        );
        $voidStmt->execute([$saleId]);
        $voidRecords = $voidStmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $revStmt = $pdo->prepare(
            "SELECT r.original_cash_sale_line_id, r.quantity_snapshot, r.refunded_line_total, v.refund_slip_number, v.completed_at
             FROM cash_sale_line_reversals r
             JOIN cashier_sale_voids v ON v.cashier_sale_void_id = r.cashier_sale_void_id
             WHERE r.original_cash_sale_id = ? AND v.status = 'Completed'"
        );
        $revStmt->execute([$saleId]);
        foreach ($revStmt->fetchAll(PDO::FETCH_ASSOC) as $rev) {
            $lid = (int) $rev['original_cash_sale_line_id'];
            $revC = PaymentMoney::signedCentavosFromDecimal((string) ($rev['refunded_line_total'] ?? '0.00'));
            $refundedCentavos += $revC;
            $lineReversals[$lid] = [
                'quantity' => (int) ($rev['quantity_snapshot'] ?? 0),
                'refunded_centavos' => $revC,
                'refund_slip_number' => (string) ($rev['refund_slip_number'] ?? ''),
                'completed_at' => (string) ($rev['completed_at'] ?? ''),
            ];
        }
    } catch (Throwable $ignored) {
        $voidRecords = [];
        $lineReversals = [];
        $refundedCentavos = 0;
    }
}

/** Exact integer-centavo English peso-words converter (zero floats). */
$centavosToPesoWords = static function (int $centavos): string {
    $abs = abs($centavos);
    $pesos = intdiv($abs, 100);
    $rem = $abs % 100;

    $ones = [
        0 => 'ZERO', 1 => 'ONE', 2 => 'TWO', 3 => 'THREE', 4 => 'FOUR',
        5 => 'FIVE', 6 => 'SIX', 7 => 'SEVEN', 8 => 'EIGHT', 9 => 'NINE',
        10 => 'TEN', 11 => 'ELEVEN', 12 => 'TWELVE', 13 => 'THIRTEEN', 14 => 'FOURTEEN',
        15 => 'FIFTEEN', 16 => 'SIXTEEN', 17 => 'SEVENTEEN', 18 => 'EIGHTEEN', 19 => 'NINETEEN',
    ];
    $tens = [
        2 => 'TWENTY', 3 => 'THIRTY', 4 => 'FORTY', 5 => 'FIFTY',
        6 => 'SIXTY', 7 => 'SEVENTY', 8 => 'EIGHTY', 9 => 'NINETY',
    ];

    $underThousand = static function (int $n) use ($ones, $tens): string {
        $parts = [];
        if ($n >= 100) {
            $parts[] = $ones[intdiv($n, 100)] . ' HUNDRED';
            $n = $n % 100;
        }
        if ($n >= 20) {
            $t = $tens[intdiv($n, 10)];
            $u = $n % 10;
            $parts[] = $u > 0 ? ($t . '-' . $ones[$u]) : $t;
        } elseif ($n > 0) {
            $parts[] = $ones[$n];
        }
        return implode(' ', $parts);
    };

    if ($pesos === 0) {
        $pesoWords = 'ZERO';
    } else {
        $scales = [1000000000 => 'BILLION', 1000000 => 'MILLION', 1000 => 'THOUSAND', 1 => ''];
        $chunks = [];
        $left = $pesos;
        foreach ($scales as $div => $label) {
            if ($left >= $div) {
                $q = intdiv($left, $div);
                $left = $left % $div;
                $w = $underThousand($q);
                $chunks[] = $label !== '' ? ($w . ' ' . $label) : $w;
            }
        }
        $pesoWords = implode(' ', $chunks);
    }

    $unit = $pesos === 1 ? 'PESO' : 'PESOS';
    if ($rem > 0) {
        return $pesoWords . ' ' . $unit . ' AND ' . str_pad((string) $rem, 2, '0', STR_PAD_LEFT) . '/100 ONLY';
    }
    return $pesoWords . ' ' . $unit . ' ONLY';
};

$grossCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($receipt['amount'] ?? '0.00'));
$cashReceivedCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($receipt['cash_received'] ?? '0.00'));
$changeCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($receipt['change_amount'] ?? '0.00'));
$netCentavos = max(0, $grossCentavos - $refundedCentavos);
$voidStatusStamp = '';
if ($refundedCentavos > 0) {
    $voidStatusStamp = $netCentavos <= 0 ? 'VOIDED / REFUNDED' : 'PARTIALLY REFUNDED';
}

$cashierName = 'Cashier #' . (int) $receipt['cashier_id'];
try {
    $core = db();
    if ($core) {
        $cashierStmt = $core->prepare('SELECT full_name FROM users WHERE id=? LIMIT 1');
        $cashierStmt->execute([(int) $receipt['cashier_id']]);
        $cashierName = $cashierStmt->fetchColumn() ?: $cashierName;
    }
} catch (Throwable $ignored) {
}

$renderEventId = 0;
$firstRenderEventId = 0;
try {
    $event = $pdo->prepare('INSERT INTO cashier_receipt_print_events (record_type,record_id,rendered_by) VALUES (?,?,?)');
    $event->execute([$recordType, $recordId, $viewerId]);
    $renderEventId = (int) $pdo->lastInsertId();
    $first = $pdo->prepare('SELECT receipt_print_event_id FROM cashier_receipt_print_events WHERE record_type=? AND record_id=? ORDER BY rendered_at ASC, receipt_print_event_id ASC LIMIT 1');
    $first->execute([$recordType, $recordId]);
    $firstRenderEventId = (int) $first->fetchColumn();
} catch (Throwable $ignored) {
}

$isReprint = $firstRenderEventId > 0 && $renderEventId !== $firstRenderEventId;
logActivity('render_cashier_receipt', sprintf('Rendered %s receipt %s%s.', $recordType, $receipt['receipt_number'] ?: $receipt['reference_number'], $isReprint ? ' (reprint)' : ''), 'payment', $viewerId);

$receiptNumber = (string) ($receipt['receipt_number'] ?: $receipt['reference_number']);
$seriesNumber = $saleId > 0 ? ('SS-SER-' . date('Y', strtotime((string) $receipt['created_at']))) : ('OR-SER-' . date('Y', strtotime((string) $receipt['created_at'])));
$issuedDateSlash = date('m/d/Y', strtotime((string) $receipt['created_at']));
$issuedDateDash = date('m-d-Y', strtotime((string) $receipt['created_at']));
$issuedTime = date('h:i A', strtotime((string) $receipt['created_at']));
$academicTermLabel = trim((string) ($receipt['semester'] ?: '') . ' ' . (string) ($receipt['academic_year'] ?: ''));
$studentProgramLine = trim((string) $receipt['course'] . ' — Year ' . (string) $receipt['year_level'] . ($academicTermLabel !== '' ? (' · ' . $academicTermLabel) : ''));
$amountInWords = $centavosToPesoWords($netCentavos);
$minTableRows = 6;
$actualRowCount = max(1, count($lines));
$blankRowsCount = max(0, $minTableRows - $actualRowCount);

$schoolTin = trim((string) (getenv('SMS2_SCHOOL_TIN') ?: '')) ?: '[SCHOOL TIN]';
$birPermitOcn = trim((string) (getenv('SMS2_BIR_PERMIT_OCN') ?: '')) ?: '—';
$birAtpDate = trim((string) (getenv('SMS2_BIR_ATP_DATE') ?: '')) ?: '—';
$looseLeafNo = trim((string) (getenv('SMS2_LOOSE_LEAF_NO') ?: '')) ?: '—';
$footerTag = trim((string) (getenv('SMS2_RECEIPT_FOOTER_TAG') ?: '')) ?: 'INTERNAL SCHOOL RECEIPT · STUDENT COPY';

$autoPrint = $isCashier && (string) ($_GET['autoprint'] ?? '') === '1';
$backUrl = BASE_URL . ($saleId > 0 ? '/modules/payment/pages/cashier/payment-collection-portal.php?view=school-items' : '/modules/payment/pages/cashier/payment-collection-portal.php');
$e = static fn (mixed $v): string => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>BCP Invoice (Exempt) - <?= $e($receiptNumber) ?></title>
<style>
@page { size: A4 portrait; margin: 10mm; }
* { box-sizing: border-box; }
body {
    margin: 0;
    background: #e5e9f0;
    color: #181818;
    font-family: Arial, Helvetica, sans-serif;
    -webkit-print-color-adjust: exact;
    print-color-adjust: exact;
}
.toolbar {
    max-width: 192mm;
    margin: 14px auto 10px;
    display: flex;
    justify-content: flex-end;
    align-items: center;
    gap: 8px;
}
.toolbar button, .toolbar a {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    padding: 8px 15px;
    border: 1px solid #173b7a;
    border-radius: 8px;
    background: #173b7a;
    color: #fff;
    text-decoration: none;
    font-weight: 700;
    font-size: 13px;
    cursor: pointer;
    transition: background-color .14s ease, border-color .14s ease, transform .14s ease, box-shadow .14s ease;
}
.toolbar button:hover {
    background: #122e61;
    transform: translateY(-1px);
    box-shadow: 0 4px 12px rgba(23,59,122,.22);
}
.toolbar a {
    background: #fff;
    color: #173b7a;
    border-color: #cbd5e1;
}
.toolbar a:hover {
    background: #f1f5f9;
    border-color: #173b7a;
    transform: translateY(-1px);
}
.toolbar svg { width: 16px; height: 16px; flex-shrink: 0; }

/* Official Cream Invoice Paper Container */
.receipt {
    width: 192mm;
    min-height: 274mm;
    margin: 0 auto 18px;
    padding: 9mm 10mm 8mm;
    background: #faf4e6;
    border: 1px solid #c9bfab;
    box-shadow: 0 8px 26px rgba(15, 23, 42, .12);
    display: flex;
    flex-direction: column;
    position: relative;
}

/* 1. School Letterhead */
.school-head {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    margin-bottom: 4px;
}
.school-logo {
    width: 74px;
    height: 74px;
    object-fit: contain;
    flex-shrink: 0;
}
.school-info {
    flex: 1;
    text-align: center;
    padding-right: 16px;
}
.school-info h1 {
    margin: 0;
    font-family: Georgia, "Times New Roman", serif;
    font-size: 18px;
    font-weight: 700;
    letter-spacing: .3px;
    text-transform: uppercase;
    color: #111;
}
.school-info p {
    margin: 2px 0 0;
    font-family: Georgia, "Times New Roman", serif;
    font-size: 10.5px;
    line-height: 1.38;
    color: #1c1c1c;
}

/* 2. INVOICE (EXEMPT) + Series / Cash Sales / Invoice No. / Date */
.invoice-title-bar {
    text-align: right;
    margin: 2px 0 4px;
}
.invoice-title-bar .inv-main {
    font-family: Georgia, "Times New Roman", serif;
    font-size: 23px;
    font-weight: 700;
    letter-spacing: .8px;
    line-height: 1.05;
    color: #111;
}
.invoice-title-bar .inv-sub {
    font-size: 11.5px;
    font-weight: 700;
    letter-spacing: .5px;
    color: #1c1c1c;
    margin-top: 1px;
    padding-right: 14px;
}

.meta-split {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    gap: 12px;
    margin-bottom: 8px;
}
.meta-left {
    width: 44%;
}
.series-line {
    font-size: 13px;
    font-weight: 700;
    letter-spacing: .3px;
    margin-bottom: 6px;
    color: #111;
}
.chk-row {
    display: flex;
    align-items: center;
    gap: 7px;
    font-size: 11.5px;
    font-weight: 600;
    margin-bottom: 4px;
    color: #181818;
}
.chk-box {
    width: 15px;
    height: 15px;
    border: 1.4px solid #181818;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    font-size: 12px;
    font-weight: 700;
    line-height: 1;
    background: transparent;
}
.meta-right {
    width: 52%;
    text-align: right;
}
.stamp-row {
    margin-bottom: 4px;
}
.reprint-stamp {
    display: inline-block;
    border: 1.8px solid #b91c1c;
    color: #b91c1c;
    font-weight: 700;
    font-size: 10px;
    letter-spacing: .5px;
    padding: 2px 7px;
    margin-left: 5px;
}
.void-stamp {
    display: inline-block;
    border: 1.8px solid #b91c1c;
    background: #fef2f2;
    color: #b91c1c;
    font-weight: 700;
    font-size: 10.5px;
    letter-spacing: .6px;
    padding: 2px 8px;
    text-transform: uppercase;
}
.inv-no-row {
    font-size: 13px;
    margin-bottom: 6px;
}
.inv-no-row .inv-num {
    font-size: 19px;
    font-weight: 700;
    color: #d14343;
    letter-spacing: .6px;
    margin-left: 4px;
}
.date-box {
    display: inline-table;
    border-collapse: collapse;
    width: 82%;
}
.date-box td {
    border: 1.2px solid #181818;
    padding: 4px 8px;
    font-size: 11.5px;
}
.date-box td.lbl {
    width: 30%;
    text-align: center;
    font-weight: 600;
}
.date-box td.val {
    text-align: center;
    font-weight: 700;
    letter-spacing: .3px;
}

/* 3. SOLD TO Box */
.sold-to-box {
    border: 1.2px solid #181818;
    margin-bottom: 10px;
}
.sold-to-head {
    padding: 4px 10px;
    font-size: 13px;
    font-weight: 700;
    letter-spacing: .4px;
    border-bottom: 1.2px solid #181818;
}
.sold-to-body {
    padding: 7px 10px 9px;
}
.sold-row {
    display: flex;
    align-items: flex-end;
    margin-bottom: 7px;
    font-size: 11.5px;
}
.sold-row:last-child { margin-bottom: 0; }
.sold-lbl {
    width: 118px;
    flex-shrink: 0;
    font-weight: 500;
}
.sold-colon {
    width: 14px;
    flex-shrink: 0;
    text-align: center;
    font-weight: 700;
}
.sold-val {
    flex: 1;
    border-bottom: 1px solid #181818;
    padding: 0 4px 2px;
    font-weight: 700;
    min-height: 17px;
}

/* Void Disclosure Note (when partially/fully refunded) */
.void-note {
    border: 1.2px solid #b91c1c;
    background: #fef2f2;
    color: #7f1d1d;
    font-size: 10px;
    padding: 5px 8px;
    margin-bottom: 8px;
}

/* 4. Main Items Table */
.items-tbl {
    width: 100%;
    border-collapse: collapse;
    margin-bottom: 10px;
}
.items-tbl th, .items-tbl td {
    border: 1.2px solid #181818;
    padding: 5.5px 8px;
    font-size: 11px;
}
.items-tbl th {
    text-align: center;
    font-weight: 600;
    font-size: 11.5px;
    line-height: 1.25;
    padding: 7px 6px;
}
.items-tbl td.col-desc { width: 52%; text-align: left; }
.items-tbl td.col-qty  { width: 12%; text-align: center; }
.items-tbl td.col-unit { width: 17%; text-align: right; font-variant-numeric: tabular-nums; }
.items-tbl td.col-amt  { width: 19%; text-align: right; font-variant-numeric: tabular-nums; font-weight: 600; }
.items-tbl tr.blank-row td { height: 24px; }
.line-refund {
    display: block;
    color: #b91c1c;
    font-size: 9.5px;
    margin-top: 2px;
    font-weight: 700;
}

/* 5. Bottom Split: Left (Words + Cashier Sign) | Right (Totals + SC/PWD) */
.bottom-split {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    gap: 14px;
    margin-top: 2px;
}
.bottom-left {
    width: 48%;
    padding-top: 18px;
}
.received-chk {
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 600;
    margin-bottom: 10px;
}
.words-line {
    border-bottom: 1.2px solid #181818;
    min-height: 20px;
    padding: 0 4px 3px;
    font-size: 10.5px;
    font-weight: 700;
    text-align: center;
    line-height: 1.3;
}
.words-caption {
    text-align: center;
    font-size: 10px;
    margin-top: 3px;
    margin-bottom: 24px;
}
.cashier-sign {
    width: 82%;
    margin: 0 auto 8px;
    text-align: center;
}
.cashier-name-line {
    border-bottom: 1.2px solid #181818;
    padding-bottom: 3px;
    font-size: 11.5px;
    font-weight: 700;
    min-height: 18px;
}
.cashier-role-lbl {
    font-size: 11px;
    font-weight: 700;
    letter-spacing: .5px;
    margin-top: 3px;
}
.validity-notes {
    text-align: center;
    font-size: 9px;
    line-height: 1.45;
    margin-top: 6px;
}
.validity-notes .underline-tax {
    text-decoration: underline;
    font-weight: 600;
}

.bottom-right {
    width: 50%;
}
.totals-tbl, .scpwd-tbl {
    width: 100%;
    border-collapse: collapse;
}
.totals-tbl td, .scpwd-tbl td {
    border: 1.2px solid #181818;
    padding: 5px 8px;
    font-size: 11px;
}
.totals-tbl td.t-lbl {
    width: 56%;
    text-align: center;
    line-height: 1.25;
}
.totals-tbl td.t-val {
    width: 44%;
    text-align: right;
    font-variant-numeric: tabular-nums;
    font-weight: 600;
}
.totals-tbl tr.refund-row td {
    color: #b91c1c;
    font-weight: 700;
}
.totals-tbl tr.due-row td {
    font-weight: 700;
    font-size: 12px;
    padding: 7px 8px;
}
.cash-tender-note {
    font-size: 9.8px;
    text-align: right;
    margin: 4px 2px 8px;
    color: #2b2b2b;
    font-variant-numeric: tabular-nums;
}
.scpwd-tbl td.s-lbl {
    width: 56%;
    text-align: center;
    font-size: 10px;
    line-height: 1.25;
    padding: 6px 6px;
}
.scpwd-tbl td.s-val {
    width: 44%;
}

/* 6. Footer Strip */
.receipt-footer {
    margin-top: auto;
    padding-top: 14px;
}
.copy-heading {
    font-family: Georgia, "Times New Roman", serif;
    font-size: 15.5px;
    font-weight: 700;
    letter-spacing: .4px;
    margin: 0 0 6px;
    color: #111;
}
.permit-grid {
    display: flex;
    justify-content: space-between;
    align-items: flex-end;
    gap: 10px;
    font-size: 9.5px;
    line-height: 1.65;
}
.permit-col { flex: 1; }
.permit-tag {
    text-align: right;
    color: #b94a48;
    font-weight: 700;
    font-size: 9.5px;
    letter-spacing: .3px;
}

@media print {
    body { background: #fff; }
    .toolbar, .no-print { display: none !important; }
    .receipt {
        width: auto;
        min-height: 270mm;
        margin: 0;
        padding: 4mm 6mm;
        background: #fff;
        border: 0;
        box-shadow: none;
    }
    .items-tbl { page-break-inside: auto; }
    .items-tbl tr { page-break-inside: avoid; }
}
</style>
</head>
<body>

<div class="toolbar no-print">
<?php if ($isCashier): ?>
    <a href="<?= $e($backUrl) ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M5 12l6 6"/><path d="M5 12l6-6"/></svg><span>Return to Counter</span></a>
<?php else: ?>
    <a href="<?= $e($backUrl) ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M5 12l6 6"/><path d="M5 12l6-6"/></svg><span>Back / Done</span></a>
<?php endif; ?>
    <button type="button" onclick="window.print()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 17h2a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2h-14a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h2"/><path d="M17 9v-4a2 2 0 0 0-2-2h-6a2 2 0 0 0-2 2v4"/><path d="M7 13m0 2a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-6a2 2 0 0 1-2-2z"/></svg><span>Print Student Copy</span></button>
</div>

<main class="receipt">
    <!-- 1. Institutional Letterhead -->
    <header class="school-head">
        <img class="school-logo" src="<?= $e(BASE_URL) ?>/images/bcp-logo-source.png" alt="Bestlink College of the Philippines Logo">
        <div class="school-info">
            <h1>BESTLINK COLLEGE OF THE PHILIPPINES, INC.</h1>
            <p>
                NON-VAT REG. TIN <?= $e($schoolTin) ?><br>
                1071 QUIRINO HIGHWAY KALIGAYAHAN NOVALICHES 1124<br>
                QUEZON CITY NCR, SECOND DISTRICT PHILIPPINES<br>
                TEL. # 3417-4355 / 8930-1565
            </p>
        </div>
    </header>

    <!-- 2. Invoice Title + Series / Checkboxes / Invoice No. / Date -->
    <div class="invoice-title-bar">
        <div class="inv-main">INVOICE</div>
        <div class="inv-sub">(EXEMPT)</div>
    </div>

    <section class="meta-split">
        <div class="meta-left">
            <div class="series-line"><?= $e($seriesNumber) ?></div>
            <div class="chk-row"><span class="chk-box">&#10003;</span><span>CASH SALES<?= $saleId > 0 ? ' (School Item)' : ' (Academic Fee)' ?></span></div>
            <div class="chk-row"><span class="chk-box"></span><span>CHARGE SALES</span></div>
        </div>
        <div class="meta-right">
            <?php if ($voidStatusStamp !== '' || $isReprint): ?>
                <div class="stamp-row">
                    <?php if ($voidStatusStamp !== ''): ?><span class="void-stamp"><?= $e($voidStatusStamp) ?></span><?php endif; ?>
                    <?php if ($isReprint): ?><span class="reprint-stamp">REPRINT — NOT VALID AS ORIGINAL</span><?php endif; ?>
                </div>
            <?php endif; ?>
            <div class="inv-no-row">Invoice No.<span class="inv-num"><?= $e($receiptNumber) ?></span></div>
            <table class="date-box">
                <tr>
                    <td class="lbl">Date:</td>
                    <td class="val"><?= $e($issuedDateSlash) ?> &nbsp; <?= $e($issuedTime) ?></td>
                </tr>
            </table>
        </div>
    </section>

    <!-- 3. SOLD TO Section -->
    <section class="sold-to-box">
        <div class="sold-to-head">SOLD TO:</div>
        <div class="sold-to-body">
            <div class="sold-row">
                <span class="sold-lbl">Registered Name</span>
                <span class="sold-colon">:</span>
                <span class="sold-val"><?= $e($receipt['full_name']) ?> &nbsp; (Student No.: <?= $e($receipt['student_number']) ?>)</span>
            </div>
            <div class="sold-row">
                <span class="sold-lbl">TIN</span>
                <span class="sold-colon">:</span>
                <span class="sold-val"></span>
            </div>
            <div class="sold-row">
                <span class="sold-lbl">Business Address</span>
                <span class="sold-colon">:</span>
                <span class="sold-val"><?= $e($studentProgramLine) ?></span>
            </div>
            <div class="sold-row">
                <span class="sold-lbl"></span>
                <span class="sold-colon"></span>
                <span class="sold-val"><?= !empty($receipt['remarks']) ? ('Remarks: ' . $e($receipt['remarks'])) : '' ?></span>
            </div>
        </div>
    </section>

    <?php if ($voidStatusStamp !== ''): ?>
        <div class="void-note">
            <strong><?= $e($voidStatusStamp) ?>:</strong> Approved OR-04 cash refund(s) recorded<?php if ($voidRecords): ?> (Slip <?= $e(implode(', ', array_map(static fn (array $v): string => (string) ($v['refund_slip_number'] ?? ''), $voidRecords))) ?>)<?php endif; ?>.
            Total Refunded: <?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($refundedCentavos))) ?> · Net Amount Paid: <?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($netCentavos))) ?>.
        </div>
    <?php endif; ?>

    <!-- 4. Item Description / Quantity / Unit Price / Amount Table -->
    <table class="items-tbl">
        <thead>
            <tr>
                <th>Item Description/<br>Nature of Service</th>
                <th>Quantity</th>
                <th>Unit Price</th>
                <th>Amount</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($lines): ?>
                <?php foreach ($lines as $line):
                    $lid = (int) ($line['cash_sale_line_id'] ?? 0);
                    $rev = $lid > 0 ? ($lineReversals[$lid] ?? null) : null;
                ?>
                    <tr>
                        <td class="col-desc">
                            <?= $e($line['description']) ?>
                            <?php if ($rev !== null): ?>
                                <span class="line-refund">REFUNDED: <?= (int) $rev['quantity'] ?> unit(s) (−<?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $rev['refunded_centavos']))) ?><?php if ($rev['refund_slip_number'] !== ''): ?> · <?= $e($rev['refund_slip_number']) ?><?php endif; ?>)</span>
                            <?php endif; ?>
                        </td>
                        <td class="col-qty"><?= (int) $line['quantity'] ?></td>
                        <td class="col-unit"><?= $e(PaymentMoney::formatPeso((string) $line['unit_price'])) ?></td>
                        <td class="col-amt"><?= $e(PaymentMoney::formatPeso((string) $line['line_total'])) ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td class="col-desc">Cash payment allocation</td>
                    <td class="col-qty">1</td>
                    <td class="col-unit"><?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($grossCentavos))) ?></td>
                    <td class="col-amt"><?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($grossCentavos))) ?></td>
                </tr>
            <?php endif; ?>
            <?php for ($b = 0; $b < $blankRowsCount; $b++): ?>
                <tr class="blank-row"><td></td><td></td><td></td><td></td></tr>
            <?php endfor; ?>
        </tbody>
    </table>

    <!-- 5. Bottom Split: Amount in Words & Cashier Signature | Totals & SC/PWD Box -->
    <section class="bottom-split">
        <div class="bottom-left">
            <div class="received-chk"><span class="chk-box">&#10003;</span><span>Received the amount of</span></div>
            <div class="words-line"><?= $e($amountInWords) ?></div>
            <div class="words-caption">(in words)</div>

            <div class="cashier-sign">
                <div class="cashier-name-line"><?= $e($cashierName) ?></div>
                <div class="cashier-role-lbl">CASHIER</div>
            </div>
            <div class="validity-notes">
                <div>VALID ONLY IF COUNTER SIGNED BY CASHIER</div>
                <div class="underline-tax">THIS DOCUMENT IS NOT VALID FOR CLAIM OF INPUT TAXES.</div>
            </div>
        </div>

        <div class="bottom-right">
            <table class="totals-tbl">
                <tr>
                    <td class="t-lbl">Total Sales</td>
                    <td class="t-val"><?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($grossCentavos))) ?></td>
                </tr>
                <tr>
                    <td class="t-lbl">Less: Discount<br>(SC/PWD/NAAC/MOVI/SP)</td>
                    <td class="t-val">₱0.00</td>
                </tr>
                <tr>
                    <td class="t-lbl">Less: Withholding Tax</td>
                    <td class="t-val">—</td>
                </tr>
                <?php if ($refundedCentavos > 0): ?>
                <tr class="refund-row">
                    <td class="t-lbl">Less: Approved Refund</td>
                    <td class="t-val">−<?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($refundedCentavos))) ?></td>
                </tr>
                <?php endif; ?>
                <tr class="due-row">
                    <td class="t-lbl">TOTAL AMOUNT DUE</td>
                    <td class="t-val"><?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($netCentavos))) ?></td>
                </tr>
            </table>
            <div class="cash-tender-note">
                Cash Received: <strong><?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($cashReceivedCentavos))) ?></strong>
                &nbsp;|&nbsp;
                Change: <strong><?= $e(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($changeCentavos))) ?></strong>
            </div>

            <table class="scpwd-tbl">
                <tr>
                    <td class="s-lbl">SC/PWD/NAAC/MOVI/<br>Solo Parent ID No.:</td>
                    <td class="s-val"></td>
                </tr>
                <tr>
                    <td class="s-lbl">SC/PWD/NAAC/MOVI/<br>SP Signature:</td>
                    <td class="s-val"></td>
                </tr>
            </table>
        </div>
    </section>

    <!-- 6. Footer Strip -->
    <footer class="receipt-footer">
        <div class="copy-heading">STUDENT'S COPY</div>
        <div class="permit-grid">
            <div class="permit-col">
                <div>BIR Permit OCN: <?= $e($birPermitOcn) ?></div>
                <div>Loose Leaf Permit No.: <?= $e($looseLeafNo) ?></div>
            </div>
            <div class="permit-col">
                <div>Date of ATP: <?= $e($birAtpDate) ?></div>
                <div>Date Issued: <?= $e($issuedDateDash) ?></div>
            </div>
            <div class="permit-col permit-tag">
                <?= $e($footerTag) ?>
            </div>
        </div>
    </footer>
</main>

<?php if ($autoPrint): ?><script>window.addEventListener("load",()=>window.print(),{once:true});</script><?php endif; ?>
</body>
</html>
