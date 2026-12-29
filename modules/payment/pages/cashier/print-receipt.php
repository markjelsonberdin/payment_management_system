<?php
/** Internal physical cashier payment receipt (not a BIR invoice). */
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
    http_response_code(422); exit('Choose exactly one receipt record.');
}

$role = getCurrentUserRoleKey(); $viewerId = (int) getCurrentUserId();
$isStudent = $role === 'student'; $isCashier = $role === 'cashier';
$canReport = paymentEffectivePermission($role, 'ledger.view');
$recordType = $paymentId > 0 ? 'payment' : 'cash_sale'; $recordId = $paymentId > 0 ? $paymentId : $saleId;
$receipt = null; $lines = [];

try {
    if ($paymentId > 0) {
        $stmt = $pdo->prepare("SELECT p.payment_id, p.student_id, p.verified_by AS cashier_id, p.receipt_number, p.reference_number, p.amount, p.cash_received, p.change_amount, p.payment_date, p.verified_at AS created_at, p.remarks, p.payment_status, s.user_id AS student_user_id, s.student_number, s.full_name, s.course, s.year_level, b.academic_year, b.semester FROM payments p JOIN students s ON s.student_id=p.student_id LEFT JOIN billing b ON b.billing_id=p.billing_id WHERE p.payment_id=? AND p.transaction_type='Walk-in' AND p.payment_channel='Cash' LIMIT 1");
        $stmt->execute([$paymentId]); $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($receipt) {
            $lineStmt = $pdo->prepare('SELECT 0 AS cash_sale_line_id, bi.fee_name AS description, 1 AS quantity, pa.allocated_amount AS unit_price, pa.allocated_amount AS line_total FROM payment_allocations pa JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id WHERE pa.payment_id=? ORDER BY pa.allocated_at, pa.allocation_id');
            $lineStmt->execute([$paymentId]); $lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    } else {
        $stmt = $pdo->prepare("SELECT cs.cash_sale_id, cs.student_id, cs.cashier_id, cs.receipt_number, cs.total_amount AS amount, cs.cash_received, cs.change_amount, cs.sold_at AS created_at, cs.remarks, cs.sale_status AS payment_status, s.user_id AS student_user_id, s.student_number, s.full_name, s.course, s.year_level, cs.academic_year_snapshot AS academic_year, '' AS semester FROM cash_sales cs JOIN students s ON s.student_id=cs.student_id WHERE cs.cash_sale_id=? LIMIT 1");
        $stmt->execute([$saleId]); $receipt = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($receipt) {
            $lineStmt = $pdo->prepare('SELECT cash_sale_line_id, item_name_snapshot AS description, quantity, unit_price_snapshot AS unit_price, line_total FROM cash_sale_items WHERE cash_sale_id=? ORDER BY cash_sale_line_id');
            $lineStmt->execute([$saleId]); $lines = $lineStmt->fetchAll(PDO::FETCH_ASSOC);
        }
    }
} catch (Throwable $e) { error_log('Cashier receipt query failed: ' . $e->getMessage()); http_response_code(503); exit('Receipt data is temporarily unavailable.'); }

if (!$receipt || ($paymentId > 0 && $receipt['payment_status'] !== 'Verified') || ($saleId > 0 && $receipt['payment_status'] !== 'Completed')) { http_response_code(404); exit('Completed cashier receipt not found.'); }
if ($isStudent && (int) $receipt['student_user_id'] !== $viewerId) { smsLogAccessDenied('Another student receipt'); http_response_code(403); exit('You may only open your own receipt.'); }
if ($isCashier && (int) $receipt['cashier_id'] !== $viewerId) { smsLogAccessDenied('Another cashier receipt'); http_response_code(403); exit('You may only open receipts you processed.'); }
if (!$isStudent && !$isCashier && !$canReport) { smsLogAccessDenied('Receipt'); http_response_code(403); exit('Receipt access denied.'); }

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

$grossCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($receipt['amount'] ?? '0.00'));
$cashReceivedCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($receipt['cash_received'] ?? '0.00'));
$changeCentavos = PaymentMoney::signedCentavosFromDecimal((string) ($receipt['change_amount'] ?? '0.00'));
$netCentavos = max(0, $grossCentavos - $refundedCentavos);
$voidStatusStamp = '';
if ($refundedCentavos > 0) {
    $voidStatusStamp = $netCentavos <= 0 ? 'VOIDED / REFUNDED' : 'PARTIALLY REFUNDED';
}

$cashierName = 'Cashier #' . (int) $receipt['cashier_id'];
try { $core = db(); if ($core) { $cashierStmt = $core->prepare('SELECT full_name FROM users WHERE id=? LIMIT 1'); $cashierStmt->execute([(int) $receipt['cashier_id']]); $cashierName = $cashierStmt->fetchColumn() ?: $cashierName; } } catch (Throwable $ignored) {}
$renderEventId = 0;
$firstRenderEventId = 0;
try {
    $event = $pdo->prepare('INSERT INTO cashier_receipt_print_events (record_type,record_id,rendered_by) VALUES (?,?,?)');
    $event->execute([$recordType,$recordId,$viewerId]);
    $renderEventId = (int) $pdo->lastInsertId();
    $first = $pdo->prepare('SELECT receipt_print_event_id FROM cashier_receipt_print_events WHERE record_type=? AND record_id=? ORDER BY rendered_at ASC, receipt_print_event_id ASC LIMIT 1');
    $first->execute([$recordType,$recordId]);
    $firstRenderEventId = (int) $first->fetchColumn();
} catch (Throwable $ignored) {}
$isReprint = $firstRenderEventId > 0 && $renderEventId !== $firstRenderEventId;
logActivity('render_cashier_receipt', sprintf('Rendered %s receipt %s%s.', $recordType, $receipt['receipt_number'] ?: $receipt['reference_number'], $isReprint ? ' (reprint)' : ''), 'payment', $viewerId);
$receiptNumber = $receipt['receipt_number'] ?: $receipt['reference_number'];
$autoPrint = $isCashier && (string) ($_GET['autoprint'] ?? '') === '1';
$backUrl = BASE_URL . ($saleId > 0 ? '/modules/payment/pages/cashier/payment-collection-portal.php?view=school-items' : '/modules/payment/pages/cashier/payment-collection-portal.php');
?>
<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Cashier Payment Receipt - <?= htmlspecialchars($receiptNumber, ENT_QUOTES, 'UTF-8') ?></title>
<style>
@page{size:A4 portrait;margin:11mm}*{box-sizing:border-box}body{margin:0;background:#eef1f5;color:#171717;font-family:Arial,Helvetica,sans-serif}.toolbar{max-width:190mm;margin:12px auto;display:flex;justify-content:flex-end;align-items:center;gap:8px}.toolbar button,.toolbar a{display:inline-flex;align-items:center;gap:6px;padding:8px 14px;border:1px solid #173b7a;border-radius:8px;background:#173b7a;color:#fff;text-decoration:none;font-weight:700;font-size:13px;cursor:pointer;transition:background-color .14s ease,border-color .14s ease,transform .14s ease,box-shadow .14s ease}.toolbar button:hover{background:#122e61;transform:translateY(-1px);box-shadow:0 4px 12px rgba(23,59,122,.22)}.toolbar a{background:#fff;color:#173b7a;border-color:#cbd5e1}.toolbar a:hover{background:#f1f5f9;border-color:#173b7a;transform:translateY(-1px)}.toolbar svg{width:16px;height:16px;flex-shrink:0}.receipt{width:190mm;min-height:270mm;margin:0 auto 12px;padding:10mm 11mm;background:#fff;border:1px solid #202020;position:relative}.school{display:flex;align-items:center;border-bottom:2px solid #161616;padding-bottom:8px}.school img{width:62px;height:62px;object-fit:contain;margin-right:13px}.school h1{font-family:Georgia,serif;font-size:19px;letter-spacing:.4px;margin:0;text-transform:uppercase}.school p{font-size:10px;line-height:1.35;margin:3px 0 0}.title-row{display:flex;justify-content:space-between;align-items:end;margin:12px 0 8px}.title-row h2{font-family:Georgia,serif;font-size:24px;letter-spacing:1px;margin:0}.receipt-no{text-align:right}.receipt-no strong{display:block;font-size:22px;color:#a33232;letter-spacing:1px}.receipt-no span{font-size:10px}.reprint{border:2px solid #a33232;color:#a33232;font-weight:bold;font-size:11px;padding:4px 7px;display:inline-block;margin-bottom:5px}.void-stamp{border:2px solid #b91c1c;background:#fef2f2;color:#b91c1c;font-weight:bold;font-size:12px;letter-spacing:.8px;padding:4px 10px;display:inline-block;margin-bottom:5px;text-transform:uppercase}.void-note{border:1px solid #b91c1c;background:#fef2f2;color:#7f1d1d;font-size:10px;padding:6px 8px;margin:8px 0}.line-refund{display:block;color:#b91c1c;font-size:10px;margin-top:2px;font-weight:bold}.meta,.items,.summary{border-collapse:collapse;width:100%}.meta td,.items td,.items th,.summary td{border:1px solid #222;padding:6px 7px;font-size:11px}.meta .label{width:18%;font-weight:bold;background:#f5f5f5}.items th{background:#eee;text-transform:uppercase;font-size:10px}.items td:nth-child(2),.items td:nth-child(3),.items td:nth-child(4){text-align:right}.items .blank td{height:23px}.summary{width:46%;margin-left:auto;margin-top:8px}.summary td:first-child{font-weight:bold;background:#f5f5f5}.summary td:last-child{text-align:right;font-weight:bold}.summary .refund-row td{color:#b91c1c}.summary .due td{font-size:13px}.signatures{display:flex;justify-content:space-between;margin-top:35px}.signatures div{width:42%;text-align:center;font-size:11px}.line{border-top:1px solid #111;margin-top:34px;padding-top:5px}.footer{position:absolute;bottom:10mm;left:11mm;right:11mm;border-top:1px solid #222;padding-top:5px}.footer strong{font-family:Georgia,serif;font-size:17px}.footer small{display:block;font-size:9px;margin-top:4px}.type{font-size:11px;margin:8px 0}.type b{border:1px solid #111;padding:3px 8px;margin-right:6px}@media print{body{background:#fff}.toolbar,.no-print{display:none}.receipt{border:0;margin:0;width:auto;min-height:0;padding:0}.footer{position:static;margin-top:20px}.items{page-break-inside:auto}.items tr{page-break-inside:avoid}}
</style></head><body>
<div class="toolbar no-print">
<?php if ($isCashier): ?><a href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M5 12l6 6"/><path d="M5 12l6-6"/></svg><span>Return to Counter</span></a><?php else: ?><a href="<?= htmlspecialchars($backUrl, ENT_QUOTES, 'UTF-8') ?>"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M5 12h14"/><path d="M5 12l6 6"/><path d="M5 12l6-6"/></svg><span>Back / Done</span></a><?php endif; ?>
<button type="button" onclick="window.print()"><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M17 17h2a2 2 0 0 0 2-2v-4a2 2 0 0 0-2-2h-14a2 2 0 0 0-2 2v4a2 2 0 0 0 2 2h2"/><path d="M17 9v-4a2 2 0 0 0-2-2h-6a2 2 0 0 0-2 2v4"/><path d="M7 13m0 2a2 2 0 0 1 2-2h6a2 2 0 0 1 2 2v4a2 2 0 0 1-2 2h-6a2 2 0 0 1-2-2z"/></svg><span>Print Student Copy</span></button>
</div>
<main class="receipt">
<header class="school"><img src="<?= htmlspecialchars(BASE_URL, ENT_QUOTES, 'UTF-8') ?>/images/bcp-logo-source.png" alt="BCP logo"><div><h1>Bestlink College of the Philippines</h1><p>1071 Quirino Highway, Kaligayahan, Novaliches, Quezon City<br>Cashier Payment Receipt — Student Copy</p></div></header>
<div class="title-row"><div><div class="type"><b>☑ CASH PAYMENT</b><?= $saleId > 0 ? ' School Sale' : ' Academic Fee Payment' ?></div><h2>PAYMENT RECEIPT</h2></div><div class="receipt-no"><?php if ($voidStatusStamp !== ''): ?><div class="void-stamp"><?= htmlspecialchars($voidStatusStamp, ENT_QUOTES, 'UTF-8') ?></div><br><?php endif; ?><?php if ($isReprint): ?><div class="reprint">REPRINT — NOT VALID AS ORIGINAL</div><br><?php endif; ?><span>Receipt No.</span><strong><?= htmlspecialchars($receiptNumber, ENT_QUOTES, 'UTF-8') ?></strong></div></div>
<?php if ($voidStatusStamp !== ''): ?>
<div class="void-note"><strong><?= htmlspecialchars($voidStatusStamp, ENT_QUOTES, 'UTF-8') ?>:</strong> Approved OR-04 cash refund(s) recorded<?php if ($voidRecords): ?> (Slip <?= htmlspecialchars(implode(', ', array_map(static fn(array $v): string => (string) ($v['refund_slip_number'] ?? ''), $voidRecords)), ENT_QUOTES, 'UTF-8') ?>)<?php endif; ?>. Total Refunded: <?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($refundedCentavos)), ENT_QUOTES, 'UTF-8') ?> · Net Amount Paid: <?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($netCentavos)), ENT_QUOTES, 'UTF-8') ?>.</div>
<?php endif; ?>
<table class="meta"><tr><td class="label">Student No.</td><td><?= htmlspecialchars($receipt['student_number'], ENT_QUOTES, 'UTF-8') ?></td><td class="label">Date / Time</td><td><?= htmlspecialchars(date('m/d/Y h:i A', strtotime($receipt['created_at'])), ENT_QUOTES, 'UTF-8') ?></td></tr><tr><td class="label">Student Name</td><td><?= htmlspecialchars($receipt['full_name'], ENT_QUOTES, 'UTF-8') ?></td><td class="label">Course / Year</td><td><?= htmlspecialchars($receipt['course'] . ' / ' . $receipt['year_level'], ENT_QUOTES, 'UTF-8') ?></td></tr><tr><td class="label">Academic Term</td><td colspan="3"><?= htmlspecialchars(trim(($receipt['semester'] ?: '') . ' ' . ($receipt['academic_year'] ?: ''))) ?: '—' ?></td></tr></table>
<table class="items"><thead><tr><th>Description / Nature of Payment</th><th>Quantity</th><th>Unit Price</th><th>Amount</th></tr></thead><tbody><?php foreach ($lines as $line): $lid = (int) ($line['cash_sale_line_id'] ?? 0); $rev = $lid > 0 ? ($lineReversals[$lid] ?? null) : null; ?><tr><td><?= htmlspecialchars($line['description'], ENT_QUOTES, 'UTF-8') ?><?php if ($rev !== null): ?><span class="line-refund">REFUNDED: <?= (int) $rev['quantity'] ?> unit(s) (−<?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos((int) $rev['refunded_centavos'])), ENT_QUOTES, 'UTF-8') ?><?php if ($rev['refund_slip_number'] !== ''): ?> · <?= htmlspecialchars($rev['refund_slip_number'], ENT_QUOTES, 'UTF-8') ?><?php endif; ?>)</span><?php endif; ?></td><td><?= (int) $line['quantity'] ?></td><td><?= htmlspecialchars(PaymentMoney::formatPeso((string) $line['unit_price']), ENT_QUOTES, 'UTF-8') ?></td><td><?= htmlspecialchars(PaymentMoney::formatPeso((string) $line['line_total']), ENT_QUOTES, 'UTF-8') ?></td></tr><?php endforeach; if (!$lines): ?><tr><td colspan="4">Cash payment allocation</td></tr><?php endif; ?></tbody></table>
<table class="summary">
<tr><td>Total Paid</td><td><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($grossCentavos)), ENT_QUOTES, 'UTF-8') ?></td></tr>
<tr><td>Cash Received</td><td><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($cashReceivedCentavos)), ENT_QUOTES, 'UTF-8') ?></td></tr>
<tr><td>Change</td><td><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($changeCentavos)), ENT_QUOTES, 'UTF-8') ?></td></tr>
<?php if ($refundedCentavos > 0): ?>
<tr class="refund-row"><td>Total Refunded</td><td>−<?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($refundedCentavos)), ENT_QUOTES, 'UTF-8') ?></td></tr>
<tr class="due"><td>NET AMOUNT PAID</td><td><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($netCentavos)), ENT_QUOTES, 'UTF-8') ?></td></tr>
<?php else: ?>
<tr class="due"><td>AMOUNT RECEIVED</td><td><?= htmlspecialchars(PaymentMoney::formatPeso(PaymentMoney::fromCentavos($grossCentavos)), ENT_QUOTES, 'UTF-8') ?></td></tr>
<?php endif; ?>
</table>
<div class="signatures"><div><div class="line"><?= htmlspecialchars($receipt['full_name'], ENT_QUOTES, 'UTF-8') ?><br><small>STUDENT / PAYOR</small></div></div><div><div class="line"><?= htmlspecialchars($cashierName, ENT_QUOTES, 'UTF-8') ?><br><small>CASHIER</small></div></div></div>
<?php if (!empty($receipt['remarks'])): ?><p style="font-size:10px;margin-top:20px"><b>Remarks:</b> <?= htmlspecialchars($receipt['remarks'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
<footer class="footer"><strong>STUDENT'S COPY</strong><small>This is an internal Cashier Payment Receipt for school records. Keep this copy for payment verification.</small></footer>
</main><?php if ($autoPrint): ?><script>window.addEventListener("load",()=>window.print(),{once:true});</script><?php endif; ?></body></html>
