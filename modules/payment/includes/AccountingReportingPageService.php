<?php
declare(strict_types=1);
require_once __DIR__.'/PaymentMoney.php';
require_once __DIR__.'/AccountingReportingService.php';
final class AccountingReportingPageService {
 private AccountingReportingService $service;
 public function __construct(private PDO $pdo){$this->service=new AccountingReportingService($pdo);}
 private function nullableCentavos(mixed $value):?int
 {
  if($value===null||$value===''){return null;}
  if($value instanceof PaymentMoney||is_int($value)||is_string($value)){
   try{return PaymentMoney::signedCentavosFromDecimal($value);}catch(Throwable){return null;}
  }
  if(is_float($value)){
   if(!is_finite($value)){return null;}
   return PaymentMoney::signedCentavosFromDecimal(sprintf('%.2F',$value));
  }
  return null;
 }
 private function centavos(mixed $value):int{return $this->nullableCentavos($value)??0;}
 public function load(array $input):array{return $this->loadForDashboard($input);}
 public function loadForDashboard(array $input):array
 {
  $f=$this->service->filters($input);[$page,$pageSize]=$this->pagination($input);$d=$this->finishForWeb($this->service->reportPageNormalized($f,$page,$pageSize),$f);$this->schoolSales($d,$f);$d['data_basis']=[
   'collections'=>'Verified allocations counted once per allocation using payment verified_at; online amounts qualify only with live QR Ph and PayMongo intent evidence.',
   'gross_net'=>'Net applied academic fee allocations after deducting posted billing allocation reversals (billing_allocation_reversals). processing_fee and checkout_total are not merchant settlement fee or net payout evidence.',
   'outstanding'=>'Authoritative current student receivables for the selected academic year and semester, incorporating posted OR-03 billing adjustments, allocation reversals, and G-3 credit applications.',
   'efficiency'=>'Term-to-date net verified allocations plus posted credit applications divided by current effective net assessed billing for the selected academic year and semester.',
   'sales'=>'Completed School Sales line items by sold_at, net of recorded line reversals; sales are separate from academic fee collections and may not have semester attribution.',
   ];$this->dashboardMetrics($d);return$d;
 }
 public function loadForWeb(array $input):array
 {
  $f=$this->service->filters($input);[$page,$pageSize]=$this->pagination($input);
  return $this->finishForWeb($this->service->reportPageNormalized($f,$page,$pageSize),$f);
 }
 public function loadForExport(array $input):array
 {
  $f=$this->service->filters($input);
  return $this->finishForExport($this->service->reportNormalized($f),$f);
 }
 private function pagination(array $input):array
 {
  $page=filter_var($input['page']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]])?:1;
  $pageSize=filter_var($input['page_size']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]])?:25;
  return[$page,$pageSize];
 }
 private function finishForWeb(array $d,array $f):array
 {
  $d['generated_at']=(new DateTimeImmutable('now',new DateTimeZone(AccountingReportingPeriod::TIMEZONE)))->format(DATE_ATOM);
  $d['trend']=$this->trend($f);
  $d['section_status']['trend']=$d['trend']['labels']?'ok':'no_data';
  $this->picklists($d);
  $this->efficiency($d,$f);
  $this->dashboardBreakdowns($d,$f);
  $this->outstandingSnapshot($d,$f);
  $this->addReconciliation($d);
  return$d;
 }
 private function finishForExport(array $d,array $f):array
 {
  $d['generated_at']=(new DateTimeImmutable('now',new DateTimeZone(AccountingReportingPeriod::TIMEZONE)))->format(DATE_ATOM);
  $this->efficiency($d,$f);
  if($f['fee_category']){
   foreach($this->categoryRows($f['fee_category']) as $category)$d['scope']['fee_category_name']=$category['category_name'];
  }
  return$d;
 }
 /** Shared category metadata query; export failures propagate to its generic error handler. */
 private function categoryRows(?int $categoryId=null):array
 {
  $sql='SELECT category_id,category_name FROM fee_categories';
  if($categoryId===null)return$this->pdo->query($sql.' ORDER BY category_name')->fetchAll(PDO::FETCH_ASSOC);
  $q=$this->pdo->prepare($sql.' WHERE category_id=?');$q->execute([$categoryId]);return$q->fetchAll(PDO::FETCH_ASSOC);
 }
 private function dashboardBreakdowns(array &$d,array $f):void
 {
  $r=$f['range'];
  try{
   $params=[];[$join,$where]=$this->allocationScope($f,$r['start_at'],$r['end_exclusive'],$params);
   $bankEvidence="EXISTS (SELECT 1 FROM bank_statement_rows bsr JOIN bank_statements bs ON bs.id=bsr.statement_id WHERE bsr.status='Matched' AND bsr.matched_payment_id=p.payment_id AND bs.source_bank='AUB' AND bs.status IN ('Processed','In Progress','Completed','Reopened'))";
   $methodCase="CASE
     WHEN p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.verified_by IS NOT NULL THEN 'Cash'
     WHEN p.transaction_type='Online' AND p.payment_method='Online' AND p.payment_channel='QRPh' AND p.gateway_environment='live' THEN 'QR Ph'
     WHEN p.transaction_type='Payment Concern' AND p.payment_method='Bank Transfer' AND p.payment_channel='Bank' AND {$bankEvidence} THEN 'Bank Transfer'
     ELSE 'Unclassified' END";
   $sql="SELECT {$methodCase} label,COALESCE(SUM(pa.allocated_amount),0) total
     {$join} {$where} GROUP BY label";
   $q=$this->pdo->prepare($sql);$q->execute($params);$map=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$map[$row['label']]=$this->centavos($row['total']??'0.00');
   if($this->hasTable('billing_allocation_reversals')&&$f['payment_channel']===null&&$f['payment_method']===null&&$f['search']===''){
    $startSql=AccountingReportingPeriod::sql($r['start_at']);
    $endSql=AccountingReportingPeriod::sql($r['end_exclusive']);
    $rp=[$f['academic_year'],$f['semester'],$startSql,$endSql];
    $itemSql='SELECT DISTINCT bar.billing_item_id
      FROM billing_allocation_reversals bar
      JOIN billing b ON b.billing_id=bar.billing_id
      JOIN billing_items bi ON bi.billing_item_id=bar.billing_item_id
      JOIN fees f ON f.fee_id=bi.fee_id
      WHERE b.academic_year=? AND b.semester=? AND bar.effective_posted_at>=? AND bar.effective_posted_at<?';
    if($f['fee_category']){$itemSql.=' AND f.category_id=?';$rp[]=$f['fee_category'];}
    $iq=$this->pdo->prepare($itemSql);$iq->execute($rp);
    $itemIds=array_values(array_unique(array_map('intval',$iq->fetchAll(PDO::FETCH_COLUMN))));
    if($itemIds!==[]){
     $ph=implode(',',array_fill(0,count($itemIds),'?'));
     $rq=$this->pdo->prepare("SELECT bar.reversal_id,bar.billing_item_id,bar.payment_allocation_id,bar.reversed_amount,bar.effective_posted_at
       FROM billing_allocation_reversals bar
       WHERE bar.billing_item_id IN ({$ph}) AND bar.effective_posted_at<?
       ORDER BY bar.effective_posted_at ASC,bar.reversal_id ASC");
     $rq->execute(array_merge($itemIds,[$endSql]));
     $allRevs=$rq->fetchAll(PDO::FETCH_ASSOC);

     $aq=$this->pdo->prepare("SELECT pa.allocation_id,pa.billing_item_id,pa.allocated_amount,p.verified_at,{$methodCase} label
       FROM payment_allocations pa
       JOIN payments p ON p.payment_id=pa.payment_id
       WHERE pa.billing_item_id IN ({$ph}) AND ".PaymentReportingScope::officialCondition('p').' AND p.verified_at IS NOT NULL AND p.verified_at<?
       ORDER BY p.verified_at DESC,pa.allocation_id DESC');
     $aq->execute(array_merge($itemIds,[$endSql]));
     $poolByItem=[];$slotByAllocId=[];
     foreach($aq->fetchAll(PDO::FETCH_ASSOC) as $ar){
      $iid=(int)$ar['billing_item_id'];
      $idx=count($poolByItem[$iid]??[]);
      $poolByItem[$iid][]=[
       'allocation_id'=>(int)$ar['allocation_id'],
       'label'=>(string)$ar['label'],
       'verified_at'=>(string)$ar['verified_at'],
       'remaining'=>$this->centavos($ar['allocated_amount']??'0.00'),
      ];
      $slotByAllocId[(int)$ar['allocation_id']]=['item_id'=>$iid,'idx'=>$idx];
     }
     foreach($allRevs as $rr){
      $revC=$this->centavos($rr['reversed_amount']??'0.00');
      if($revC<=0){continue;}
      $revPostedAt=(string)$rr['effective_posted_at'];
      $inPeriod=$revPostedAt>=$startSql;
      $paidAllocId=$rr['payment_allocation_id']!==null?(int)$rr['payment_allocation_id']:null;
      if($paidAllocId!==null&&isset($slotByAllocId[$paidAllocId])){
       $meta=$slotByAllocId[$paidAllocId];
       $slot=&$poolByItem[$meta['item_id']][$meta['idx']];
       $slot['remaining']=max(0,$slot['remaining']-$revC);
       if($inPeriod){$map[$slot['label']]=($map[$slot['label']]??0)-$revC;}
       unset($slot);
       continue;
      }
      $iid=(int)$rr['billing_item_id'];
      $left=$revC;
      if(isset($poolByItem[$iid])){
       foreach($poolByItem[$iid] as &$slot){
        if($left<=0){break;}
        if($slot['remaining']<=0||$slot['verified_at']>$revPostedAt){continue;}
        $take=min($left,$slot['remaining']);
        $slot['remaining']-=$take;
        $left-=$take;
        if($inPeriod){$map[$slot['label']]=($map[$slot['label']]??0)-$take;}
       }unset($slot);
      }
      if($left>0&&$inPeriod){$map['Unclassified']=($map['Unclassified']??0)-$left;}
     }
    }
   }
   $d['payment_methods']=[];foreach(['Cash','QR Ph','Bank Transfer','Unclassified'] as $label)$d['payment_methods'][]=['label'=>$label,'total'=>PaymentMoney::signedCentavosToDecimalString($map[$label]??0)];
   $d['section_status']['payment_methods']='ok';
   if(($map['Unclassified']??0)>0)$d['integrity_warnings'][]='Some eligible allocation amounts have missing or conflicting payment-method evidence and are shown as Unclassified.';
  }catch(Throwable $e){$d['payment_methods']=[];$d['section_status']['payment_methods']='error';}
 }
 private function allocationScope(array $f,DateTimeImmutable $start,DateTimeImmutable $end,array &$params):array
 {
  $params=[$f['academic_year'],$f['semester'],AccountingReportingPeriod::sql($start),AccountingReportingPeriod::sql($end)];
  $join='FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN billing b ON b.billing_id=bi.billing_id JOIN fees f ON f.fee_id=bi.fee_id LEFT JOIN fee_categories fc ON fc.category_id=f.category_id';
  $where='WHERE '.PaymentReportingScope::officialCondition('p').' AND b.academic_year=? AND b.semester=? AND p.verified_at>=? AND p.verified_at<?';
  if($f['payment_channel']){$where.=' AND p.payment_channel=?';$params[]=$f['payment_channel'];}
  if($f['payment_method']){$where.=' AND p.payment_method=?';$params[]=$f['payment_method'];}
  if($f['search']!==''){$where.=' AND (p.reference_number LIKE ? OR p.receipt_number LIKE ? OR EXISTS (SELECT 1 FROM students sr WHERE sr.student_id=p.student_id AND (sr.student_number LIKE ? OR sr.full_name LIKE ?)))';$like='%'.$f['search'].'%';array_push($params,$like,$like,$like,$like);}
  if($f['fee_category']){$where.=' AND f.category_id=?';$params[]=$f['fee_category'];}
  return[$join,$where];
 }
 private function outstandingSnapshot(array &$d,array $f):void
 {
  $hasAssessment=(int)($d['kpis']['assessment_record_count']??0)>0;$d['kpis']['outstanding_as_of']=$hasAssessment?$d['generated_at']:null;$d['section_status']['outstanding_balance']=$hasAssessment?'ok':'no_data';$d['section_status']['assessment']=$hasAssessment?'available':'unavailable';if(!$hasAssessment){$d['kpis']['outstanding_balance']=null;$d['kpis']['net_assessed_amount']=null;}
 }
 private function schoolSales(array &$d,array $f):void
 {
  $d['school_sales']=['total'=>null,'categories'=>[],'units'=>null,'semester_attribution'=>'not_supported','disclosure'=>'School sales are reported separately by sale date; the source does not reliably attribute every sale to an academic semester.'];
  try{
   $start=AccountingReportingPeriod::sql($f['range']['start_at']);$end=AccountingReportingPeriod::sql($f['range']['end_exclusive']);
   $sql="SELECT COALESCE(NULLIF(csi.category_name_snapshot,''),'Unmapped') label,SUM(GREATEST(csi.line_total-COALESCE(r.refunded_line_total,0),0)) total,SUM(GREATEST(csi.quantity-CASE WHEN r.cash_sale_line_reversal_id IS NULL THEN 0 ELSE r.quantity_snapshot END,0)) units
     FROM cash_sales cs JOIN cash_sale_items csi ON csi.cash_sale_id=cs.cash_sale_id LEFT JOIN cash_sale_line_reversals r ON r.original_cash_sale_line_id=csi.cash_sale_line_id
     WHERE cs.sale_status='Completed' AND cs.sold_at>=? AND cs.sold_at<? GROUP BY COALESCE(NULLIF(csi.category_name_snapshot,''),'Unmapped') ORDER BY total DESC";
   $q=$this->pdo->prepare($sql);$q->execute([$start,$end]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
   $totalSalesCentavos=0;
   $d['school_sales']['categories']=array_map(function(array $row) use (&$totalSalesCentavos):array{
    $lineC=$this->centavos($row['total']??'0.00');
    $totalSalesCentavos+=$lineC;
    return['label'=>(string)$row['label'],'total'=>PaymentMoney::signedCentavosToDecimalString($lineC),'units'=>(int)$row['units']];
   },$rows);
   $d['school_sales']['total']=PaymentMoney::signedCentavosToDecimalString($totalSalesCentavos);
   $d['school_sales']['units']=array_sum(array_column($d['school_sales']['categories'],'units'));
   $d['section_status']['school_sales']=$rows?'ok':'no_data';
  }catch(Throwable $e){$d['school_sales']['categories']=[];$d['school_sales']['total']=null;$d['school_sales']['units']=null;$d['section_status']['school_sales']='unavailable';$d['school_sales']['disclosure']='School sales are unavailable because the required sale or reversal records are not available in this database.';}
 }
 private ?array $tablePresence=null;
 private function hasTable(string $table):bool
 {
  if($this->tablePresence===null){
   $this->tablePresence=[];
   $names=$this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)==='sqlite'
    ?$this->pdo->query("SELECT name FROM sqlite_master WHERE type='table'")->fetchAll(PDO::FETCH_COLUMN)
    :$this->pdo->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
   foreach($names as $n)$this->tablePresence[strtolower((string)$n)]=true;
  }
  return $this->tablePresence[strtolower($table)]??false;
 }
 private function addReconciliation(array &$d):void
 {
  $totalC=$this->centavos($d['kpis']['official_academic_collections']??'0.00');
  $reversalsC=$this->centavos($d['kpis']['allocation_reversals']??'0.00');
  $categoryTotalC=0;
  foreach($d['fee_categories']??[] as $row){$categoryTotalC+=$this->centavos($row['total']??'0.00');}
  $methodTotalC=0;
  foreach($d['payment_methods']??[] as $row){$methodTotalC+=$this->centavos($row['total']??'0.00');}
  $categoryOk=($d['section_status']['fee_categories']??'')!=='error'&&$totalC===$categoryTotalC;
  $methodOk=($d['section_status']['payment_methods']??'')!=='error'&&$totalC===$methodTotalC;
  $d['reconciliation']=[
   'collections_total'=>PaymentMoney::signedCentavosToDecimalString($totalC),
   'allocation_reversals'=>PaymentMoney::signedCentavosToDecimalString($reversalsC),
   'category_total'=>PaymentMoney::signedCentavosToDecimalString($categoryTotalC),
   'payment_method_total'=>PaymentMoney::signedCentavosToDecimalString($methodTotalC),
   'categories_match'=>$categoryOk,
   'payment_methods_match'=>$methodOk,
   'status'=>$categoryOk&&$methodOk?'matched':'discrepancy',
  ];
  if(!$categoryOk)$d['integrity_warnings'][]='Fee-category allocation totals do not reconcile to Total Collections.';
  if(!$methodOk)$d['integrity_warnings'][]='Payment-method totals, including Unclassified, do not reconcile to Total Collections.';
 }
 private function dashboardMetrics(array &$d):void
 {
  $totalC=$this->nullableCentavos($d['kpis']['official_academic_collections']??null);
  $d['dashboard_metrics']=['progress'=>['available'=>false,'collected_percentage'=>null,'outstanding_percentage'=>null,'message'=>'Progress is unavailable because the current assessment, term-to-date collections, and current balance are incomplete or do not reconcile.']];
  $categoryAvailable=($d['section_status']['fee_categories']??'')!=='error'&&$totalC!==null;
  if(isset($d['fee_categories'])&&is_array($d['fee_categories'])){foreach($d['fee_categories'] as &$row){$amountC=$this->nullableCentavos($row['total']??null);$row['percentage_of_collections']=$categoryAvailable&&$totalC>0&&$amountC!==null?round(($amountC*100)/$totalC,1):null;}unset($row);}
  $methodsAvailable=($d['section_status']['payment_methods']??'')!=='error'&&$totalC!==null;
  if(isset($d['payment_methods'])&&is_array($d['payment_methods'])){foreach($d['payment_methods'] as &$row){$amountC=$this->nullableCentavos($row['total']??null);$row['percentage_of_collections']=$methodsAvailable&&$totalC>0&&$amountC!==null?round(($amountC*100)/$totalC,1):null;}unset($row);}
  $k=$d['kpis']??[];$assessedC=$this->nullableCentavos($k['net_assessed_amount']??null);$collectedC=$this->nullableCentavos($k['term_to_date_collections']??null);$creditAppliedC=$this->centavos($k['credit_applied']??'0.00');$outstandingC=$this->nullableCentavos($k['outstanding_balance']??null);
  $settledC=$collectedC!==null?($collectedC+$creditAppliedC):null;
  $progressAvailable=($d['section_status']['outstanding_balance']??'')==='ok'&&$assessedC!==null&&$assessedC>0&&$settledC!==null&&$outstandingC!==null&&($assessedC-$settledC-$outstandingC)===0;
  if($progressAvailable){$collectedPercentage=round(($settledC*100)/$assessedC,1);$d['dashboard_metrics']['progress']=['available'=>true,'collected_percentage'=>$collectedPercentage,'outstanding_percentage'=>round(100-$collectedPercentage,1),'message'=>null];}
 }
 private function trend(array $f):array{$r=$f['range'];$unit=$r['period']==='today'?'hour':($r['period']==='year'?'month':'day');$current=$this->series($f,$r['start_at'],$r['end_exclusive'],$unit);$prior=$r['prior_start']?$this->series($f,$r['prior_start'],$r['prior_end_exclusive'],$unit):['values'=>[],'digital'=>[],'cash'=>[]];return['labels'=>$current['labels'],'current'=>$current['values'],'digital'=>$current['digital'],'cash'=>$current['cash'],'prior'=>$prior['values'],'comparison_label'=>$r['comparison_label']];}
 private function series(array $f,DateTimeImmutable $start,DateTimeImmutable $end,string $unit):array{$p=[$f['academic_year'],$f['semester']];$sql=' FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN billing b ON b.billing_id=bi.billing_id JOIN fees f ON f.fee_id=bi.fee_id WHERE '.PaymentReportingScope::officialCondition('p').' AND b.academic_year=? AND b.semester=?';if($f['payment_channel']){$sql.=' AND p.payment_channel=?';$p[]=$f['payment_channel'];}if($f['payment_method']){$sql.=' AND p.payment_method=?';$p[]=$f['payment_method'];}if($f['search']!==''){$sql.=' AND (p.reference_number LIKE ? OR p.receipt_number LIKE ? OR EXISTS (SELECT 1 FROM students sr WHERE sr.student_id=p.student_id AND (sr.student_number LIKE ? OR sr.full_name LIKE ?)))';$like='%'.$f['search'].'%';array_push($p,$like,$like,$like,$like);}if($f['fee_category']){$sql.=' AND f.category_id=?';$p[]=$f['fee_category'];}$fmt=$unit==='hour'?'%Y-%m-%d %H:00:00':($unit==='month'?'%Y-%m-01 00:00:00':'%Y-%m-%d 00:00:00');$p[]=AccountingReportingPeriod::sql($start);$p[]=AccountingReportingPeriod::sql($end);$q=$this->pdo->prepare("SELECT DATE_FORMAT(p.verified_at,'$fmt') bucket,SUM(pa.allocated_amount) total,SUM(CASE WHEN p.payment_method='Walk-in' OR p.payment_channel='Cash' THEN pa.allocated_amount ELSE 0 END) cash_total,SUM(CASE WHEN p.payment_method='Walk-in' OR p.payment_channel='Cash' THEN 0 ELSE pa.allocated_amount END) digital_total".$sql.' AND p.verified_at>=? AND p.verified_at<? GROUP BY bucket');$q->execute($p);$map=[];foreach($q->fetchAll(PDO::FETCH_ASSOC)as$row)$map[$row['bucket']]=[PaymentMoney::signedCentavosToDecimalString($this->centavos($row['total']??'0.00')),PaymentMoney::signedCentavosToDecimalString($this->centavos($row['digital_total']??'0.00')),PaymentMoney::signedCentavosToDecimalString($this->centavos($row['cash_total']??'0.00'))];$cursor=$unit==='hour'?$start->setTime((int)$start->format('H'),0):($unit==='month'?$start->modify('first day of this month')->setTime(0,0):$start->setTime(0,0));$last=$end->modify('-1 microsecond');$last=$unit==='hour'?$last->setTime((int)$last->format('H'),0):($unit==='month'?$last->modify('first day of this month')->setTime(0,0):$last->setTime(0,0));$labels=[];$values=[];$digital=[];$cash=[];while($cursor<=$last){$k=$cursor->format('Y-m-d H:i:s');$labels[]=$cursor->format($unit==='hour'?'g A':($unit==='month'?'M':'M j'));$entry=$map[$k]??['0.00','0.00','0.00'];$values[]=$entry[0];$digital[]=$entry[1];$cash[]=$entry[2];$cursor=$cursor->modify('+1 '.$unit);}return['labels'=>$labels,'values'=>$values,'digital'=>$digital,'cash'=>$cash];}
 private function picklists(array &$d):void{try{$years=$this->pdo->query('SELECT DISTINCT YEAR(p.verified_at) report_year FROM payments p JOIN payment_allocations pa ON pa.payment_id=p.payment_id WHERE p.payment_status=\'Verified\' AND p.verified_at IS NOT NULL AND '.PaymentReportingScope::officialCondition('p').' ORDER BY report_year DESC')->fetchAll(PDO::FETCH_COLUMN);$years=array_map('intval',$years);$currentYear=(int)(new DateTimeImmutable('now',new DateTimeZone(AccountingReportingPeriod::TIMEZONE)))->format('Y');if(!in_array($currentYear,$years,true))$years[]=$currentYear;rsort($years,SORT_NUMERIC);$d['filter_options']=['terms'=>$this->pdo->query("SELECT academic_year,semester FROM billing GROUP BY academic_year,semester ORDER BY academic_year DESC,FIELD(semester,'1st','2nd','Summer')")->fetchAll(PDO::FETCH_ASSOC),'channels'=>$this->pdo->query('SELECT DISTINCT payment_channel FROM payments ORDER BY payment_channel')->fetchAll(PDO::FETCH_COLUMN),'methods'=>$this->pdo->query('SELECT DISTINCT payment_method FROM payments WHERE payment_method IS NOT NULL AND payment_method<>\'\' ORDER BY payment_method')->fetchAll(PDO::FETCH_COLUMN),'categories'=>$this->categoryRows(),'report_years'=>$years];foreach($d['filter_options']['categories']as$c)if((int)$c['category_id']===(int)($d['scope']['fee_category']??0))$d['scope']['fee_category_name']=$c['category_name'];$d['section_status']['filter_options']='ok';}catch(Throwable $e){$d['filter_options']=['terms'=>[],'channels'=>[],'methods'=>[],'categories'=>[],'report_years'=>[]];$d['section_status']['filter_options']='error';}}
 private function efficiency(array &$d,array $f):void{$cutoffSql=AccountingReportingPeriod::sql($f['range']['end_exclusive']);$p=[$f['academic_year'],$f['semester'],$cutoffSql];$q=$this->pdo->prepare('SELECT COALESCE(SUM(pa.allocated_amount),0) FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN billing b ON b.billing_id=bi.billing_id WHERE '.PaymentReportingScope::officialCondition('p').' AND b.academic_year=? AND b.semester=? AND p.verified_at<?');$q->execute($p);$validC=$this->centavos($q->fetchColumn()??'0.00');$revC=0;if($this->hasTable('billing_allocation_reversals')){$rq=$this->pdo->prepare('SELECT COALESCE(SUM(bar.reversed_amount),0) FROM billing_allocation_reversals bar JOIN billing b ON b.billing_id=bar.billing_id WHERE b.academic_year=? AND b.semester=? AND bar.effective_posted_at<?');$rq->execute($p);$revC=$this->centavos($rq->fetchColumn()??'0.00');}$nC=max(0,$validC-$revC);$creditC=0;if($this->hasTable('student_credit_ledger')){$cq=$this->pdo->prepare("SELECT COALESCE(SUM(scl.amount),0) FROM student_credit_ledger scl JOIN billing b ON b.billing_id=scl.applied_billing_id WHERE scl.entry_type='CREDIT_APPLICATION' AND scl.applied_billing_id IS NOT NULL AND b.academic_year=? AND b.semester=? AND scl.effective_posted_at<?");$cq->execute($p);$creditC=$this->centavos($cq->fetchColumn()??'0.00');}$settledC=$nC+$creditC;$netC=$this->nullableCentavos($d['kpis']['net_assessed_amount']??null);$d['kpis']['term_to_date_collections']=PaymentMoney::signedCentavosToDecimalString($nC);$d['kpis']['credit_applied']=PaymentMoney::signedCentavosToDecimalString($creditC);$d['kpis']['collection_efficiency']=$netC!==null&&$netC>0?($settledC*100)/$netC:null;$d['kpis']['efficiency_formula']='(Term-to-date net verified allocations + posted credit applications) ÷ current effective net assessed amount × 100';$d['kpis']['efficiency_basis']='Current-assessment-based term-to-date indicator; not a historical collection rate.';$d['kpis']['snapshot_note']='Outstanding Balance is the current AY/Semester balance snapshot. Collections use verified_at in the selected date range; efficiency uses term-to-date net allocations plus posted credit applications against current effective assessment.';if($netC!==null&&$netC>0&&$settledC>$netC)$d['integrity_warnings'][]='Collection Efficiency exceeds 100%.';}
}
