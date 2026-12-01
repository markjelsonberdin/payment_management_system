<?php
declare(strict_types=1);
require_once __DIR__.'/billing/PublishedBillingCategoryMap.php';
require_once __DIR__.'/ledger/PaymentLedgerPosting.php';

/** Legacy category-based online validation; FS-T13a adds snapshot items without changing payment policy. */
class OnlinePaymentValidationService
{
    public function __construct(private readonly PDO $pdo) {}

    public function validatePaymentRequest($studentId,$billingId,$categoryId,$requestedAmount): array
    {
        try { $requested=LedgerMoney::toCentavos(is_int($requestedAmount)?(string)$requestedAmount:$requestedAmount); }
        catch(LedgerPostingException $e) { return ['is_valid'=>false,'message'=>'Requested amount must be greater than zero.']; }
        // The legacy online Tuition restriction is removed by FS-T15, not this task.
        if($categoryId==1)return ['is_valid'=>false,'message'=>'Tuition payments cannot be made through this channel. Tuition is covered by the EJA Foundation.'];
        $q=$this->pdo->prepare('SELECT student_id FROM students WHERE student_id=:sid');
        $q->execute([':sid'=>$studentId]);
        if(!$q->fetch())return ['is_valid'=>false,'message'=>'Student record not found or not enrolled.'];
        $q=$this->pdo->prepare('SELECT remaining_balance,billing_status FROM billing WHERE billing_id=:bid AND student_id=:sid');
        $q->execute([':bid'=>$billingId,':sid'=>$studentId]);$billing=$q->fetch(PDO::FETCH_ASSOC);
        if(!$billing)return ['is_valid'=>false,'message'=>'Billing record not found or does not belong to the student.'];
        if(LedgerMoney::storedToCentavos((string)$billing['remaining_balance'])===0 || $billing['billing_status']==='Paid')return ['is_valid'=>false,'message'=>'This billing is already fully paid.'];
        $category=PublishedBillingCategoryMap::sql();
        $q=$this->pdo->prepare("SELECT COALESCE(SUM(bi.remaining_amount),0.00) AS category_balance FROM billing_items bi JOIN fees f ON bi.fee_id=f.fee_id WHERE bi.billing_id=:bid AND ($category)=:cid");
        $q->execute([':bid'=>$billingId,':cid'=>$categoryId]);
        $balance=LedgerMoney::storedToCentavos((string)$q->fetchColumn());
        if($balance===0)return ['is_valid'=>false,'message'=>'There is no outstanding balance for the selected category in this billing.'];
        if($requested>$balance)return ['is_valid'=>false,'message'=>'Requested amount (₱'.LedgerMoney::formatCentavos($requested).') exceeds the eligible remaining balance (₱'.LedgerMoney::formatCentavos($balance).') for this category.'];
        if($balance>=100000 && $requested<100000)return ['is_valid'=>false,'message'=>'The minimum payment amount is ₱1,000.00.'];
        if($balance<100000 && $requested!==$balance)return ['is_valid'=>false,'message'=>'Since the balance is below ₱1,000.00, you must pay the exact remaining amount (₱'.LedgerMoney::formatCentavos($balance).').'];
        return ['is_valid'=>true,'message'=>'Payment request is valid.','eligible_balance'=>LedgerMoney::fromCentavos($balance)];
    }
}
