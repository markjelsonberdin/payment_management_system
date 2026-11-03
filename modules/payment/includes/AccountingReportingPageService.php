<?php
declare(strict_types=1);
require_once __DIR__.'/AccountingReportingService.php';
final class AccountingReportingPageService {
 private AccountingReportingService $service;
 public function __construct(private PDO $pdo){$this->service=new AccountingReportingService($pdo);}
 public function load(array $input):array{return $this->loadForDashboard($input);}
 public function loadForDashboard(array $input):array
 {
  $f=$this->service->filters($input);[$page,$pageSize]=$this->pagination($input);$d=$this->finishForWeb($this->service->reportPageNormalized($f,$page,$pageSize),$f);$this->schoolSales($d,$f);$d['data_basis']=[
   'collections'=>'Verified allocations counted once per allocation using payment verified_at; online amounts qualify only with live QR Ph and PayMongo intent evidence.',
   'gross_net'=>'Gross applied academic fee allocations; this data source has no supported academic allocation refund/reversal records. processing_fee and checkout_total are not merchant settlement fee or net payout evidence.',
   'outstanding'=>'Current billing.remaining_balance for the selected academic year and semester; this is a current snapshot, not a historical balance.',
   'efficiency'=>'Term-to-date verified allocations divided by current net assessed billing for the selected academic year and semester.',
   'sales'=>'Completed School Sales line items by sold_at, net of recorded line reversals; sales are separate from academic fee collections and may not have semester attribution.',
   ];$this->dashboardMetrics($d);return$d;
 }
 public function loadForWeb(array $input):array
 {
  $f=$this->service->filters($input);[$page,$pageSize]=$this->pagination($input);
  return $this->finishForWeb($this->service->reportPageNormalized($f,$page,$pageSize),$f);
 }
 /** The Collection Report page: the web report plus a transaction list that can show any status. */
 public function loadForCollectionReport(array $input):array
 {
  $f=$this->service->filters($input);[$page,$pageSize]=$this->pagination($input);
  $rawStatus=$input['payment_status']??'';
  if(!is_string($rawStatus))throw new InvalidArgumentException('A report filter is invalid.');
  $d=$this->finishForWeb($this->service->reportPageNormalized($f,1,1),$f);
  $d['transactions']=$this->service->transactionPage($f,$rawStatus===''?null:$rawStatus,$page,$pageSize);
  $d['scope']['payment_status']=$rawStatus;
  return$d;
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
   $bankEvidence="EXISTS (SELECT 1 FROM bank_statement_rows bsr JOIN bank_statements bs ON bs.id=bsr.statement_id WHERE bsr.status='Matched' AND bsr.matched_payment_id=p.payment_id AND bs.source_bank='AUB' AND bs.status='Processed')";
   $sql="SELECT CASE
     WHEN p.transaction_type='Walk-in' AND p.payment_method='Walk-in' AND p.payment_channel='Cash' AND p.verified_by IS NOT NULL THEN 'Cash'
     WHEN p.transaction_type='Online' AND p.payment_method='Online' AND p.payment_channel='QRPh' AND p.gateway_environment='live' THEN 'QR Ph'
     WHEN p.transaction_type='Payment Concern' AND p.payment_method='Bank Transfer' AND p.payment_channel='Bank' AND {$bankEvidence} THEN 'Bank Transfer'
     ELSE 'Unclassified' END label,COALESCE(SUM(pa.allocated_amount),0) total
     {$join} {$where} GROUP BY label";
   $q=$this->pdo->prepare($sql);$q->execute($params);$map=[];foreach($q->fetchAll(PDO::FETCH_ASSOC) as $row)$map[$row['label']]=(float)$row['total'];
   $d['payment_methods']=[];foreach(['Cash','QR Ph','Bank Transfer','Unclassified'] as $label)$d['payment_methods'][]=['label'=>$label,'total'=>$map[$label]??0.0];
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
   $q=$this->pdo->prepare($sql);$q->execute([$start,$end]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);$d['school_sales']['categories']=array_map(static fn(array $row):array=>['label'=>(string)$row['label'],'total'=>(float)$row['total'],'units'=>(int)$row['units']],$rows);$d['school_sales']['total']=array_sum(array_column($d['school_sales']['categories'],'total'));$d['school_sales']['units']=array_sum(array_column($d['school_sales']['categories'],'units'));$d['section_status']['school_sales']=$rows?'ok':'no_data';
  }catch(Throwable $e){$d['school_sales']['categories']=[];$d['school_sales']['total']=null;$d['school_sales']['units']=null;$d['section_status']['school_sales']='unavailable';$d['school_sales']['disclosure']='School sales are unavailable because the required sale or reversal records are not available in this database.';}
 }
 private function addReconciliation(array &$d):void
 {
  $total=(float)($d['kpis']['official_academic_collections']??0);$categoryTotal=array_sum(array_map(static fn(array $row):float=>(float)($row['total']??0),$d['fee_categories']??[]));$methodTotal=array_sum(array_map(static fn(array $row):float=>(float)($row['total']??0),$d['payment_methods']??[]));
  $categoryOk=($d['section_status']['fee_categories']??'')!=='error'&&abs($total-$categoryTotal)<0.01;$methodOk=($d['section_status']['payment_methods']??'')!=='error'&&abs($total-$methodTotal)<0.01;$d['reconciliation']=['collections_total'=>$total,'category_total'=>$categoryTotal,'payment_method_total'=>$methodTotal,'categories_match'=>$categoryOk,'payment_methods_match'=>$methodOk,'status'=>$categoryOk&&$methodOk?'matched':'discrepancy'];
  if(!$categoryOk)$d['integrity_warnings'][]='Fee-category allocation totals do not reconcile to Total Collections.';
  if(!$methodOk)$d['integrity_warnings'][]='Payment-method totals, including Unclassified, do not reconcile to Total Collections.';
 }
 private function dashboardMetrics(array &$d):void
 {
  $total=$d['kpis']['official_academic_collections']??null;
  $total=is_numeric($total)?(float)$total:null;
  $d['dashboard_metrics']=['progress'=>['available'=>false,'collected_percentage'=>null,'outstanding_percentage'=>null,'message'=>'Progress is unavailable because the current assessment, term-to-date collections, and current balance are incomplete or do not reconcile.']];
  $categoryAvailable=($d['section_status']['fee_categories']??'')!=='error'&&$total!==null;
  if(isset($d['fee_categories'])&&is_array($d['fee_categories'])){foreach($d['fee_categories'] as &$row){$amount=is_numeric($row['total']??null)?(float)$row['total']:null;$row['percentage_of_collections']=$categoryAvailable&&$total>0&&$amount!==null?round($amount/$total*100,1):null;}unset($row);}
  $methodsAvailable=($d['section_status']['payment_methods']??'')!=='error'&&$total!==null;
  if(isset($d['payment_methods'])&&is_array($d['payment_methods'])){foreach($d['payment_methods'] as &$row){$amount=is_numeric($row['total']??null)?(float)$row['total']:null;$row['percentage_of_collections']=$methodsAvailable&&$total>0&&$amount!==null?round($amount/$total*100,1):null;}unset($row);}
  $k=$d['kpis']??[];$assessed=is_numeric($k['net_assessed_amount']??null)?(float)$k['net_assessed_amount']:null;$collected=is_numeric($k['term_to_date_collections']??null)?(float)$k['term_to_date_collections']:null;$outstanding=is_numeric($k['outstanding_balance']??null)?(float)$k['outstanding_balance']:null;
  $progressAvailable=($d['section_status']['outstanding_balance']??'')==='ok'&&$assessed!==null&&$assessed>0&&$collected!==null&&$outstanding!==null&&abs($assessed-$collected-$outstanding)<0.01;
  if($progressAvailable){$collectedPercentage=round($collected/$assessed*100,1);$d['dashboard_metrics']['progress']=['available'=>true,'collected_percentage'=>$collectedPercentage,'outstanding_percentage'=>round(100-$collectedPercentage,1),'message'=>null];}
 }
 private function trend(array $f):array{$r=$f['range'];$unit=$r['period']==='today'?'hour':($r['period']==='year'?'month':'day');$current=$this->series($f,$r['start_at'],$r['end_exclusive'],$unit);$prior=$r['prior_start']?$this->series($f,$r['prior_start'],$r['prior_end_exclusive'],$unit):['values'=>[]];return['labels'=>$current['labels'],'current'=>$current['values'],'prior'=>$prior['values'],'comparison_label'=>$r['comparison_label']];}
 private function series(array $f,DateTimeImmutable $start,DateTimeImmutable $end,string $unit):array{$p=[$f['academic_year'],$f['semester']];$sql=' FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN billing b ON b.billing_id=bi.billing_id JOIN fees f ON f.fee_id=bi.fee_id WHERE '.PaymentReportingScope::officialCondition('p').' AND b.academic_year=? AND b.semester=?';if($f['payment_channel']){$sql.=' AND p.payment_channel=?';$p[]=$f['payment_channel'];}if($f['payment_method']){$sql.=' AND p.payment_method=?';$p[]=$f['payment_method'];}if($f['search']!==''){$sql.=' AND (p.reference_number LIKE ? OR p.receipt_number LIKE ? OR EXISTS (SELECT 1 FROM students sr WHERE sr.student_id=p.student_id AND (sr.student_number LIKE ? OR sr.full_name LIKE ?)))';$like='%'.$f['search'].'%';array_push($p,$like,$like,$like,$like);}if($f['fee_category']){$sql.=' AND f.category_id=?';$p[]=$f['fee_category'];}$fmt=$unit==='hour'?'%Y-%m-%d %H:00:00':($unit==='month'?'%Y-%m-01 00:00:00':'%Y-%m-%d 00:00:00');$p[]=AccountingReportingPeriod::sql($start);$p[]=AccountingReportingPeriod::sql($end);$q=$this->pdo->prepare("SELECT DATE_FORMAT(p.verified_at,'$fmt') bucket,SUM(pa.allocated_amount) total".$sql.' AND p.verified_at>=? AND p.verified_at<? GROUP BY bucket');$q->execute($p);$map=[];foreach($q->fetchAll(PDO::FETCH_ASSOC)as$row)$map[$row['bucket']]=(float)$row['total'];$cursor=$unit==='hour'?$start->setTime((int)$start->format('H'),0):($unit==='month'?$start->modify('first day of this month')->setTime(0,0):$start->setTime(0,0));$last=$end->modify('-1 microsecond');$last=$unit==='hour'?$last->setTime((int)$last->format('H'),0):($unit==='month'?$last->modify('first day of this month')->setTime(0,0):$last->setTime(0,0));$labels=[];$values=[];while($cursor<=$last){$labels[]=$cursor->format($unit==='hour'?'g A':($unit==='month'?'M':'M j'));$values[]=$map[$cursor->format('Y-m-d H:i:s')]??0.0;$cursor=$cursor->modify('+1 '.$unit);}return['labels'=>$labels,'values'=>$values];}
 private function picklists(array &$d):void{try{$years=$this->pdo->query('SELECT DISTINCT YEAR(p.verified_at) report_year FROM payments p JOIN payment_allocations pa ON pa.payment_id=p.payment_id WHERE p.payment_status=\'Verified\' AND p.verified_at IS NOT NULL AND '.PaymentReportingScope::officialCondition('p').' ORDER BY report_year DESC')->fetchAll(PDO::FETCH_COLUMN);$years=array_map('intval',$years);$currentYear=(int)(new DateTimeImmutable('now',new DateTimeZone(AccountingReportingPeriod::TIMEZONE)))->format('Y');if(!in_array($currentYear,$years,true))$years[]=$currentYear;rsort($years,SORT_NUMERIC);$d['filter_options']=['terms'=>$this->pdo->query("SELECT academic_year,semester FROM billing GROUP BY academic_year,semester ORDER BY academic_year DESC,FIELD(semester,'1st','2nd','Summer')")->fetchAll(PDO::FETCH_ASSOC),'channels'=>$this->pdo->query('SELECT DISTINCT payment_channel FROM payments ORDER BY payment_channel')->fetchAll(PDO::FETCH_COLUMN),'methods'=>$this->pdo->query('SELECT DISTINCT payment_method FROM payments WHERE payment_method IS NOT NULL AND payment_method<>\'\' ORDER BY payment_method')->fetchAll(PDO::FETCH_COLUMN),'categories'=>$this->categoryRows(),'report_years'=>$years];foreach($d['filter_options']['categories']as$c)if((int)$c['category_id']===(int)($d['scope']['fee_category']??0))$d['scope']['fee_category_name']=$c['category_name'];$d['section_status']['filter_options']='ok';}catch(Throwable $e){$d['filter_options']=['terms'=>[],'channels'=>[],'methods'=>[],'categories'=>[],'report_years'=>[]];$d['section_status']['filter_options']='error';}}
 private function efficiency(array &$d,array $f):void{$p=[$f['academic_year'],$f['semester'],AccountingReportingPeriod::sql($f['range']['end_exclusive'])];$q=$this->pdo->prepare('SELECT COALESCE(SUM(pa.allocated_amount),0) FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN billing b ON b.billing_id=bi.billing_id WHERE '.PaymentReportingScope::officialCondition('p').' AND b.academic_year=? AND b.semester=? AND p.verified_at<?');$q->execute($p);$n=(float)$q->fetchColumn();$net=$d['kpis']['net_assessed_amount']===null?null:(float)$d['kpis']['net_assessed_amount'];$d['kpis']['term_to_date_collections']=$n;$d['kpis']['collection_efficiency']=$net!==null&&$net>0?$n/$net*100:null;$d['kpis']['efficiency_formula']='Term-to-date eligible allocations ÷ current net assessed amount × 100';$d['kpis']['efficiency_basis']='Current-assessment-based term-to-date indicator; not a historical collection rate.';$d['kpis']['snapshot_note']='Outstanding Balance is the current AY/Semester balance snapshot. Collections use verified_at in the selected date range; efficiency uses term-to-date allocations and current net assessment.';if($net!==null&&$net>0&&$n/$net*100>100)$d['integrity_warnings'][]='Collection Efficiency exceeds 100%.';}
}
