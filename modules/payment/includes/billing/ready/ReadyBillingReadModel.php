<?php
declare(strict_types=1);
require_once __DIR__.'/ReadyBillingCohortProvider.php';
require_once __DIR__.'/ReadyBillingManifest.php';
require_once __DIR__.'/../PublishedScheduleBillingWriter.php';

final class ReadyBillingReadModel
{
    public const TABS=['New','Transferee','Returning','Continuing','All'];
    public const DEFAULT_FRESHNESS_HOURS=24;

    public function __construct(private readonly PDO $pdo,private readonly PublishedBillingTermReader $terms,private readonly ReadyBillingCohortProvider $source){}

    public function term(int $id):array
    {
        $mapped=$this->terms->resolve($id);
        if($mapped===null)throw new PublishedBillingException('TERM_NOT_FOUND','No academic term selected.');
        if($mapped['term']['status']!=='OPEN')throw new PublishedBillingException('TERM_NOT_OPEN','Billing can only be prepared for an OPEN academic term.',409);
        if($mapped['term']['semester_type']==='Summer')throw new PublishedBillingException('SUMMER_NOT_BILLED','Summer billing is currently not enabled.',409);
        if(!$mapped['has_published_schedule'])throw new PublishedBillingException('NO_PUBLISHED_SCHEDULE','No published fee schedule is active for this academic term.',409);
        return $mapped['term'];
    }

    public function sourceMetadata():array
    {
        if($this->source instanceof ReadyBillingCohortMetadataProvider)return $this->source->lastSourceMetadata();
        return ['retrieved_at'=>null,'eligibility_cutoff_at'=>null,'duplicates'=>[]];
    }

    public static function freshnessHours():int
    {
        $raw=getenv('PAYMENT_REGISTRAR_FRESHNESS_HOURS');
        if($raw!==false&&ctype_digit(trim((string)$raw))&&(int)$raw>=1&&(int)$raw<=720)return (int)$raw;
        return self::DEFAULT_FRESHNESS_HOURS;
    }

    /**
     * Section 6.3: Evaluate Registrar source data freshness against the configurable threshold (default 24h).
     * Holds/refuses Bulk Billing when retrieved Registrar data is older than the allowed freshness window.
     */
    public function assertSourceFreshness(?array $meta=null):array
    {
        $meta=$meta??$this->sourceMetadata();
        $maxHours=self::freshnessHours();
        $retrieved=$meta['retrieved_at']??null;
        if($retrieved===null)return $meta+['freshness_hours'=>$maxHours,'is_fresh'=>true];
        $tz=new DateTimeZone('Asia/Manila');
        try{
            $retrievedDt=new DateTimeImmutable($retrieved,$tz);
        }catch(Throwable){
            throw new PublishedBillingException('REGISTRAR_DATA_STALE','Registrar source retrieval timestamp is invalid. Refresh Registrar data before billing.',409);
        }
        $now=new DateTimeImmutable('now',$tz);
        $ageSeconds=$now->getTimestamp()-$retrievedDt->getTimestamp();
        if($ageSeconds>($maxHours*3600)){
            throw new PublishedBillingException('REGISTRAR_DATA_STALE','Registrar source data exceeds the configured '.$maxHours.'-hour freshness window. Hold the Bulk Billing run until Registrar data is refreshed.',409);
        }
        return $meta+['freshness_hours'=>$maxHours,'is_fresh'=>true];
    }

    public function students(int $termId,?int $studentId=null):array
    {
        $term=$this->term($termId);$rows=$this->source->students($term);
        if($studentId!==null)$rows=array_values(array_filter($rows,static fn(array $row):bool=>$row['student_id']===$studentId));
        $q=$this->pdo->prepare('SELECT student_id,state,reason,safe_error_code,assignment_id FROM ready_billing_student_states WHERE academic_term_id=?');$q->execute([$termId]);$states=[];
        foreach($q->fetchAll(PDO::FETCH_ASSOC) as $s)$states[(int)$s['student_id']]=$s;
        foreach($rows as &$row){
            $q=$this->pdo->prepare("SELECT academic_year,semester,academic_term_id,billing_id,remaining_balance FROM billing WHERE student_id=? AND billing_type IN ('Enrollment','Assessment') ORDER BY billing_id");
            $q->execute([$row['student_id']]);$history=$q->fetchAll(PDO::FETCH_ASSOC);
            $previous=$term['semester_type']==='2nd'?[$term['ay_code'],'1st']:[((int)substr($term['ay_code'],0,4)-1).'-'.((int)substr($term['ay_code'],5,4)-1),'2nd'];
            $earlier=false;$previousBilled=false;$current=null;$debt=false;
            foreach($history as $bill){
                $sem=PublishedBillingSemester::canonical($bill['semester']);$year=trim($bill['academic_year']);
                if((int)$bill['academic_term_id']===$termId || ($year===$term['ay_code'] && $sem===$term['semester_type'])){$current=(int)$bill['billing_id'];continue;}
                $before=$year<$term['ay_code'] || ($year===$term['ay_code'] && $term['semester_type']==='2nd' && $sem==='1st');
                if(!$before)continue;
                if(LedgerMoney::storedToCentavos($bill['remaining_balance'])>0)$debt=true;
                if($sem===null||$sem==='Summer')continue;
                $earlier=true;if([$year,$sem]===$previous)$previousBilled=true;
            }
            $type=$earlier?($previousBilled?'Continuing':'Returning'):(strtolower((string)$row['admission_type'])==='transferee'?'Transferee':'New');
            $row['type']=$type;$row['type_label']=$type==='New'&&$row['admission_type']===null?'New (type not given)':$type;
            $row['earlier_balance']=$debt;$row['billing_id']=$current;
            $state=$states[$row['student_id']]??null;
            $row['state']=$state['state']??null;$row['reason']=$state['reason']??null;
            $row['safe_error_code']=$state['safe_error_code']??null;
            $row['state_assignment_id']=isset($state['assignment_id'])?(int)$state['assignment_id']:null;
            $row['group_key']=($row['program_code']??'Missing').':'.($row['year_level']??'Missing');
            $row['context_error']=$row['program_code']===null?'PROGRAM_REQUIRED':($row['year_level']===null?'YEAR_REQUIRED':null);
        }unset($row);
        return $rows;
    }

    public function scope(int $term,array $selector):array
    {
        $allowed=['tab','groups','students','all','operation','joined_since','search'];
        if(array_diff(array_keys($selector),$allowed)!==[])throw new PublishedBillingException('SCOPE_INVALID','Refresh the selected scope.',422);
        $tab=$selector['tab']??'All';$operation=$selector['operation']??'Generate';
        if(!in_array($tab,self::TABS,true)||!in_array($operation,['Generate','AddMissing','Reprocess'],true))throw new PublishedBillingException('SCOPE_INVALID','Select a valid tab and operation.');
        $groups=$selector['groups']??[];$ids=$selector['students']??[];$all=$selector['all']??false;
        if(!is_array($groups)||!array_is_list($groups)||!is_array($ids)||!array_is_list($ids)||!is_bool($all)||($all&&($groups!==[]||$ids!==[]))||(!$all&&$groups===[]&&$ids===[]))throw new PublishedBillingException('SCOPE_INVALID','Select a group or students to preview.');
        foreach($groups as $g)if(!is_string($g)||strlen($g)>160)throw new PublishedBillingException('SCOPE_INVALID','Invalid group.');
        foreach($ids as $id)if(!is_int($id)||$id<1)throw new PublishedBillingException('SCOPE_INVALID','Invalid student.');
        if(count(array_unique($groups))!==count($groups)||count(array_unique($ids))!==count($ids))throw new PublishedBillingException('SCOPE_INVALID','Duplicate selection.');
        $since=$selector['joined_since']??'';
        if(!is_string($since)||($since!==''&&(!preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/D',$since)||strtotime($since)===false)))throw new PublishedBillingException('SCOPE_INVALID','Invalid date filter.');
        $search=$selector['search']??'';if(!is_string($search)||mb_strlen($search)>120)throw new PublishedBillingException('SCOPE_INVALID','Invalid search.');
        $rows=$this->students($term);$selected=[];$foundGroups=[];$foundIds=[];
        foreach($rows as $row){
            if($tab!=='All' && $row['type']!==$tab)continue;
            if($since!=='' && str_replace(' ','T',$row['joined_at'])<$since)continue;
            if($search!==''&&!self::matches($row,$search))continue;
            if($operation==='Generate' && $row['billing_id']!==null)continue;
            if($operation!=='Reprocess' && $row['state']==='NeedsAttention')continue;
            if($operation==='AddMissing' && $row['billing_id']===null)continue;
            if($operation==='Reprocess' && $row['state']!=='NeedsAttention')continue;
            if(!$all && !in_array($row['group_key'],$groups,true) && !in_array($row['student_id'],$ids,true))continue;
            $selected[]=$row;$foundGroups[]=$row['group_key'];$foundIds[]=$row['student_id'];
        }
        if(array_diff($groups,$foundGroups)!==[]||array_diff($ids,$foundIds)!==[])throw new PublishedBillingException('SCOPE_INVALID','One or more selections are no longer in the active tab. Refresh and try again.',409);
        if($selected===[])throw new PublishedBillingException('SCOPE_EMPTY','No students match the selected scope.',409);
        return $selected;
    }

    public static function matches(array $row,string $search):bool
    {
        return mb_stripos(implode(' ',[$row['program_name'],$row['program_code']??'',$row['student_number'],$row['full_name']]),trim($search))!==false;
    }
}
