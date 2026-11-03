<?php
declare(strict_types=1);
require_once __DIR__.'/PaymentReportingScope.php';require_once __DIR__.'/AccountingReportingPeriod.php';
final class AccountingReportingService
{
 public function __construct(private PDO $pdo){}
 private function rows(string $sql,array $params=[]):array{$q=$this->pdo->prepare($sql);$q->execute($params);return$q->fetchAll(PDO::FETCH_ASSOC);}
 private function num(string $sql,array $params=[]):float{$q=$this->pdo->prepare($sql);$q->execute($params);return(float)($q->fetchColumn()?:0);}
 public function filters(array $i):array{$ay=trim((string)($i['academic_year']??''));$sem=(string)($i['semester']??'');if($ay===''||!in_array($sem,['1st','2nd','Summer'],true)){$t=$this->rows('SELECT academic_year,semester FROM billing ORDER BY academic_year DESC,billing_id DESC LIMIT 1');$ay=$ay?:($t[0]['academic_year']??'');$sem=in_array($sem,['1st','2nd','Summer'],true)?$sem:($t[0]['semester']??'1st');}if($ay==='')throw new InvalidArgumentException('No academic billing cohort is available.');$r=AccountingReportingPeriod::fromRequest($i);foreach(['payment_channel','payment_method','search']as$key)if(isset($i[$key])&&!is_string($i[$key])&&!is_int($i[$key]))throw new InvalidArgumentException('A report filter is invalid.');$channel=trim((string)($i['payment_channel']??''));$category=filter_var($i['fee_category']??null,FILTER_VALIDATE_INT);$method=trim((string)($i['payment_method']??''));$search=trim((string)($i['search']??''));if(strlen($method)>50||strlen($search)>100)throw new InvalidArgumentException('A report filter is too long.');return['academic_year'=>$ay,'semester'=>$sem,'range'=>$r,'payment_channel'=>$channel?:null,'payment_method'=>$method?:null,'search'=>$search,'fee_category'=>$category&&$category>0?$category:null];}
 private function base(array $f,array &$p):array{$p=[$f['academic_year'],$f['semester']];$join=' FROM payment_allocations pa JOIN payments p ON p.payment_id=pa.payment_id JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN billing b ON b.billing_id=bi.billing_id JOIN fees f ON f.fee_id=bi.fee_id LEFT JOIN fee_categories fc ON fc.category_id=f.category_id ';$where=' WHERE '.PaymentReportingScope::officialCondition('p').' AND b.academic_year=? AND b.semester=?';if($f['payment_channel']){$where.=' AND p.payment_channel=?';$p[]=$f['payment_channel'];}if($f['payment_method']){$where.=' AND p.payment_method=?';$p[]=$f['payment_method'];}if($f['search']!==''){$where.=' AND (p.reference_number LIKE ? OR p.receipt_number LIKE ? OR EXISTS (SELECT 1 FROM students sr WHERE sr.student_id=p.student_id AND (sr.student_number LIKE ? OR sr.full_name LIKE ?)))';$like='%'.$f['search'].'%';array_push($p,$like,$like,$like,$like);}if($f['fee_category']){$where.=' AND f.category_id=?';$p[]=$f['fee_category'];}return[$join,$where];}
 private function collections(array $f,DateTimeImmutable $start,DateTimeImmutable $end):float{$p=[];[$j,$w]=$this->base($f,$p);$p[]=AccountingReportingPeriod::sql($start);$p[]=AccountingReportingPeriod::sql($end);return$this->num('SELECT COALESCE(SUM(pa.allocated_amount),0)'.$j.$w.' AND p.verified_at>=? AND p.verified_at<?',$p);}
 public function report(array $i):array{return $this->reportNormalized($this->filters($i));}
 public function reportNormalized(array $f):array{return $this->withRecent($this->reportCoreNormalized($f),$this->recentCollectionsAll($f));}
 public function reportPageNormalized(array $f,int $page,int $pageSize):array
 {
  $total=$this->recentCollectionsCount($f);$pages=$total===0?0:(int)ceil($total/$pageSize);$page=$pages===0?1:min($page,$pages);
  $recent=$total===0?[]:$this->recentCollectionsPage($f,$page,$pageSize);
  $d=$this->withRecent($this->reportCoreNormalized($f),$recent);
  $d['recent_collections_pagination']=['page'=>$page,'page_size'=>$pageSize,'total_records'=>$total,'total_pages'=>$pages,'has_previous'=>$page>1,'has_next'=>$pages>0&&$page<$pages];
  return$d;
 }
 private function reportCoreNormalized(array $f):array
 {
  $r=$f['range'];$snapshotRows=$this->rows("SELECT COUNT(*) row_count,MAX(updated_at) latest_update,COALESCE(SUM(total_amount-COALESCE(discount_amount,0)),0) net_assessed_amount,COALESCE(SUM(CASE WHEN billing_status IN ('Unpaid','Partial') THEN remaining_balance ELSE 0 END),0) outstanding_balance FROM billing WHERE academic_year=? AND semester=?",[$f['academic_year'],$f['semester']]);$snapshot=$snapshotRows[0]??['row_count'=>0,'latest_update'=>null,'net_assessed_amount'=>0,'outstanding_balance'=>0];$net=(float)$snapshot['net_assessed_amount'];$out=(float)$snapshot['outstanding_balance'];$current=$this->collections($f,$r['start_at'],$r['end_exclusive']);$cutoff=$this->termCutoff($f,$r['end_exclusive']);$eff=$net>0?$cutoff/$net*100:null;$countParams=[];[$countJoin,$countWhere]=$this->base($f,$countParams);$countParams[]=AccountingReportingPeriod::sql($r['start_at']);$countParams[]=AccountingReportingPeriod::sql($r['end_exclusive']);$paymentCount=(int)$this->num('SELECT COUNT(DISTINCT p.payment_id)'.$countJoin.$countWhere.' AND p.verified_at>=? AND p.verified_at<?',$countParams);$average=$paymentCount>0?$current/$paymentCount:null;
  $p=[];[$j,$w]=$this->base($f,$p);$p[]=AccountingReportingPeriod::sql($r['start_at']);$p[]=AccountingReportingPeriod::sql($r['end_exclusive']);$categories=$this->rows("SELECT COALESCE(NULLIF(fc.category_name,''),'Unmapped') label,SUM(pa.allocated_amount) total".$j.$w.' AND p.verified_at>=? AND p.verified_at<? GROUP BY COALESCE(NULLIF(fc.category_name,\'\'),\'Unmapped\') ORDER BY total DESC',$p);
  $p=[];[$j,$w]=$this->base($f,$p);$p[]=AccountingReportingPeriod::sql($r['start_at']);$p[]=AccountingReportingPeriod::sql($r['end_exclusive']);$channels=$this->rows('SELECT p.payment_channel label,SUM(pa.allocated_amount) total'.$j.$w.' AND p.verified_at>=? AND p.verified_at<? GROUP BY p.payment_channel ORDER BY total DESC',$p);
  return['timezone'=>AccountingReportingPeriod::TIMEZONE,'scope'=>['academic_year'=>$f['academic_year'],'semester'=>$f['semester'],'period'=>$r['period'],'period_month'=>$r['period_month'],'period_year'=>$r['period_year'],'period_label'=>$r['period_label'],'start_at'=>AccountingReportingPeriod::sql($r['start_at']),'end_exclusive'=>AccountingReportingPeriod::sql($r['end_exclusive']),'payment_channel'=>$f['payment_channel'],'payment_method'=>$f['payment_method'],'search'=>$f['search'],'fee_category'=>$f['fee_category']],'section_status'=>['kpis'=>'ok','fee_categories'=>$categories?'ok':'no_data','payment_channels'=>$channels?'ok':'no_data'],'kpis'=>['net_assessed_amount'=>$net,'outstanding_balance'=>$out,'assessment_record_count'=>(int)$snapshot['row_count'],'assessment_updated_at'=>$snapshot['latest_update'],'official_academic_collections'=>$current,'verified_payment_count'=>$paymentCount,'average_payment_amount'=>$average,'term_to_date_collections'=>$cutoff,'collection_efficiency'=>$eff,'snapshot_note'=>'Net Assessed Amount and Outstanding Balance are AY/Semester snapshots; category filters apply to collection sections only.'],'fee_categories'=>$categories,'payment_channels'=>$channels,'trend'=>['labels'=>[],'current'=>[],'prior'=>[],'comparison_label'=>$r['comparison_label']],'integrity_warnings'=>$eff!==null&&$eff>100?['Collection Efficiency exceeds 100%.']:[]];
 }
 private function withRecent(array $d,array $recent):array{$d['recent_collections']=$recent;$d['section_status']['recent_collections']=$recent?'ok':'no_data';return$d;}
 /** Statuses the report can filter on. "attention" means pending, unrecorded, or verified but not yet allocated. */
 public const TRANSACTION_STATUSES=['Verified'=>'Verified','Pending'=>'Pending','Rejected'=>'Rejected','Failed'=>'Failed','Cancelled'=>'Cancelled','Expired'=>'Expired','attention'=>'For Reconciliation'];
 private const NEEDS_ATTENTION="(p.payment_status='Pending' OR p.payment_status='' OR p.payment_status IS NULL OR (p.payment_status='Verified' AND pa.payment_id IS NULL))";
 /** Every payment in the report scope, in any status. Verified payments follow the official rule and test-mode online payments stay out. */
 private function transactionScope(array $f,?string $status,bool $useMethod=true):array
 {
  $r=$f['range'];$p=[$f['academic_year'],$f['semester'],AccountingReportingPeriod::sql($r['start_at']),AccountingReportingPeriod::sql($r['end_exclusive'])];
  $join=' FROM payments p JOIN students s ON s.student_id=p.student_id JOIN billing b ON b.billing_id=p.billing_id LEFT JOIN payment_allocations pa ON pa.payment_id=p.payment_id LEFT JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id LEFT JOIN fees f ON f.fee_id=bi.fee_id LEFT JOIN fee_categories fc ON fc.category_id=f.category_id ';
  $where=' WHERE (('.PaymentReportingScope::officialCondition('p').") OR (COALESCE(p.payment_status,'')<>'Verified' AND (p.transaction_type<>'Online' OR COALESCE(p.gateway_environment,'')<>'test'))) AND b.academic_year=? AND b.semester=? AND COALESCE(p.verified_at,p.created_at)>=? AND COALESCE(p.verified_at,p.created_at)<?";
  if($f['payment_channel']){$where.=' AND p.payment_channel=?';$p[]=$f['payment_channel'];}
  if($useMethod&&$f['payment_method']){$where.=' AND p.payment_method=?';$p[]=$f['payment_method'];}
  if($f['search']!==''){$where.=' AND (p.reference_number LIKE ? OR p.receipt_number LIKE ? OR s.student_number LIKE ? OR s.full_name LIKE ?)';$like='%'.$f['search'].'%';array_push($p,$like,$like,$like,$like);}
  if($f['fee_category']){$where.=' AND f.category_id=?';$p[]=$f['fee_category'];}
  if($status==='attention')$where.=' AND '.self::NEEDS_ATTENTION;elseif($status!==null){$where.=' AND p.payment_status=?';$p[]=$status;}
  return[$join,$where,$p];
 }
 public function transactionPage(array $f,?string $status,int $page,int $pageSize):array
 {
  if($status!==null&&!isset(self::TRANSACTION_STATUSES[$status]))throw new InvalidArgumentException('A report filter is invalid.');
  [$j,$w,$p]=$this->transactionScope($f,null);
  $counts=$this->rows("SELECT COUNT(DISTINCT p.payment_id) total,COUNT(DISTINCT CASE WHEN p.payment_status='Verified' AND pa.payment_id IS NOT NULL THEN p.payment_id END) successful,COUNT(DISTINCT CASE WHEN ".self::NEEDS_ATTENTION.' THEN p.payment_id END) attention'.$j.$w,$p)[0];
  [$j,$w,$p]=$this->transactionScope($f,$status,false);
  $methods=[];foreach($this->rows('SELECT p.payment_method label,COUNT(DISTINCT p.payment_id) total'.$j.$w.' GROUP BY p.payment_method',$p) as $row)$methods[(string)$row['label']]=(int)$row['total'];
  [$j,$w,$p]=$this->transactionScope($f,$status);
  $total=(int)$this->num('SELECT COUNT(DISTINCT p.payment_id)'.$j.$w,$p);$pages=$total===0?0:(int)ceil($total/$pageSize);$page=$pages===0?1:min($page,$pages);
  $columns='p.payment_id,p.created_at,p.verified_at,p.receipt_number,p.reference_number,p.transaction_type,p.payment_channel,p.payment_method,p.payment_status,p.verified_by,p.amount,p.processing_fee,b.academic_year,b.semester,s.student_number,s.full_name,s.course,s.year_level,s.section';
  $q=$this->pdo->prepare('SELECT '.$columns.",GROUP_CONCAT(DISTINCT COALESCE(NULLIF(fc.category_name,''),'Unmapped') ORDER BY fc.category_name SEPARATOR ', ') allocation_breakdown,GROUP_CONCAT(DISTINCT f.fee_name ORDER BY f.fee_name SEPARATOR ', ') fee_names,SUM(pa.allocated_amount) total_applied".$j.$w.' GROUP BY '.$columns.' ORDER BY COALESCE(p.verified_at,p.created_at) DESC,p.payment_id DESC LIMIT ? OFFSET ?');
  $position=1;foreach($p as $value)$q->bindValue($position++,$value);$q->bindValue($position++,$pageSize,PDO::PARAM_INT);$q->bindValue($position,($page-1)*$pageSize,PDO::PARAM_INT);$q->execute();
  $rows=$q->fetchAll(PDO::FETCH_ASSOC);$items=$this->transactionFeeItems(array_column($rows,'payment_id'),$f['fee_category']);foreach($rows as &$row)$row['fee_items']=$items[(int)$row['payment_id']]??[];unset($row);
  return['rows'=>$rows,'counts'=>['total'=>(int)$counts['total'],'successful'=>(int)$counts['successful'],'attention'=>(int)$counts['attention']],'method_counts'=>$methods,'pagination'=>['page'=>$page,'page_size'=>$pageSize,'total_records'=>$total,'total_pages'=>$pages]];
 }
 /** What each listed payment paid per fee item. A category filter narrows it the same way as the applied total. */
 private function transactionFeeItems(array $paymentIds,?int $category):array
 {
  if(!$paymentIds)return[];
  $params=array_map('intval',$paymentIds);$sql='SELECT pa.payment_id,f.fee_name,SUM(pa.allocated_amount) amount FROM payment_allocations pa JOIN billing_items bi ON bi.billing_item_id=pa.billing_item_id JOIN fees f ON f.fee_id=bi.fee_id WHERE pa.payment_id IN ('.implode(',',array_fill(0,count($params),'?')).')';
  if($category){$sql.=' AND f.category_id=?';$params[]=$category;}
  $items=[];foreach($this->rows($sql.' GROUP BY pa.payment_id,f.fee_name ORDER BY f.fee_name',$params) as $row)$items[(int)$row['payment_id']][]=['name'=>$row['fee_name'],'amount'=>(float)$row['amount']];
  return$items;
 }
 private function recentCollectionsScope(array $f):array
 {
  $p=[];[$j,$w]=$this->base($f,$p);$p[]=AccountingReportingPeriod::sql($f['range']['start_at']);$p[]=AccountingReportingPeriod::sql($f['range']['end_exclusive']);
  return[$j.' JOIN students s ON s.student_id=p.student_id ',$w.' AND p.verified_at>=? AND p.verified_at<?',$p];
 }
 private function recentCollectionsSelect():string{return 'SELECT p.payment_id,p.verified_at,p.receipt_number,p.reference_number,p.transaction_type,p.payment_channel,p.payment_method,p.payment_status,p.verified_by,MAX(b.academic_year) academic_year,MAX(b.semester) semester,MAX(s.student_number) student_number,MAX(s.full_name) full_name,GROUP_CONCAT(DISTINCT COALESCE(NULLIF(fc.category_name,\'\'),\'Unmapped\') ORDER BY COALESCE(NULLIF(fc.category_name,\'\'),\'Unmapped\') SEPARATOR \', \') allocation_breakdown,SUM(pa.allocated_amount) total_applied';}
 private function recentCollectionsGroupOrder():string{return ' GROUP BY p.payment_id,p.verified_at,p.receipt_number,p.reference_number,p.transaction_type,p.payment_channel,p.payment_method,p.payment_status,p.verified_by ORDER BY p.verified_at DESC,p.payment_id DESC';}
 private function recentCollectionsAll(array $f):array{[$j,$w,$p]=$this->recentCollectionsScope($f);return$this->rows($this->recentCollectionsSelect().$j.$w.$this->recentCollectionsGroupOrder(),$p);}
 private function recentCollectionsCount(array $f):int{[$j,$w,$p]=$this->recentCollectionsScope($f);return(int)$this->num('SELECT COUNT(DISTINCT p.payment_id)'.$j.$w,$p);}
 private function recentCollectionsPage(array $f,int $page,int $pageSize):array
 {
  [$j,$w,$p]=$this->recentCollectionsScope($f);$q=$this->pdo->prepare($this->recentCollectionsSelect().$j.$w.$this->recentCollectionsGroupOrder().' LIMIT ? OFFSET ?');$position=1;foreach($p as $value)$q->bindValue($position++,$value);$q->bindValue($position++,$pageSize,PDO::PARAM_INT);$q->bindValue($position,($page-1)*$pageSize,PDO::PARAM_INT);$q->execute();return$q->fetchAll(PDO::FETCH_ASSOC);
 } private function termCutoff(array $f,DateTimeImmutable $end):float{$p=[];[$j,$w]=$this->base($f,$p);$p[]=AccountingReportingPeriod::sql($end);return$this->num('SELECT COALESCE(SUM(pa.allocated_amount),0)'.$j.$w.' AND p.verified_at<?',$p);}
}
