<?php
declare(strict_types=1);
require_once __DIR__.'/../BillingContracts.php';
require_once __DIR__.'/../../BillingStudentContextProvider.php';

interface ReadyBillingCohortProvider
{
    /** Server-owned Payment-step cohort. Never browser-authored academic facts. */
    public function students(array $term):array;
}

final class ProductionReadyBillingCohortProvider implements ReadyBillingCohortProvider
{
    public function students(array $term):array
    {
        throw new PublishedBillingException('ACADEMIC_SOURCE_UNAVAILABLE','Hindi pa available ang academic source. Subukan muli kapag nakakonekta na ito.',503);
    }
}

/** Explicit synthetic local adapter. No Registrar HTTP and no students.course/year fallback. */
final class FixtureReadyBillingCohortProvider implements ReadyBillingCohortProvider
{
    public function __construct(private readonly PDO $pdo,private readonly string $path){}

    public function students(array $term):array
    {
        $database=(string)$this->pdo->query('SELECT DATABASE()')->fetchColumn();
        if(!BillingStudentContextProviderFactory::developmentEnabled() || getenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED')!=='true'
            || !in_array($database,['pms_payment_db_test','ready_billing_workflow_test','ready_billing_api_test','ready_billing_race_test'],true))$this->unavailable();
        $real=realpath($this->path);
        if($real===false || !is_file($real) || filesize($real)>16777216)$this->unavailable();
        try{$source=json_decode((string)file_get_contents($real),true,512,JSON_THROW_ON_ERROR);}catch(Throwable){$this->unavailable();}
        if(($source['contract']??null)!=='ready.synthetic.v1' || ($source['synthetic']??null)!==true || !is_array($source['terms']??null))$this->unavailable();
        $rows=$source['terms'][(string)$term['academic_term_id']]??null;
        if(!is_array($rows) || !array_is_list($rows))$this->unavailable();
        $seen=[];$out=[];
        foreach($rows as $row){
            if(!is_array($row) || !is_int($row['student_id']??null) || $row['student_id']<1 || isset($seen[$row['student_id']]))$this->unavailable();
            $seen[$row['student_id']]=true;
            if(($row['payment_step']??false)!==true)continue;
            $out[]=['student_id'=>$row['student_id'],'student_number'=>(string)($row['student_number']??''),'full_name'=>(string)($row['full_name']??''),
                'academic_year'=>$term['ay_code'],'semester'=>$term['semester_type'],'program_code'=>self::nullable($row['program_code']??null),
                'program_name'=>(string)($row['program_name']??$row['program_code']??'Course unavailable'),'year_level'=>self::nullable($row['year_level']??null),
                'admission_type'=>self::nullable($row['admission_type']??null),'joined_at'=>(string)($row['joined_at']??''),
                'financially_eligible'=>true,'eligibility_source'=>'ready_synthetic_fixture','metadata'=>['program_code_canonical'=>true]];
        }
        foreach(array_chunk(array_column($out,'student_id'),1000) as $ids){
            $q=$this->pdo->prepare('SELECT COUNT(*) FROM students WHERE student_id IN ('.implode(',',array_fill(0,count($ids),'?')).')');$q->execute($ids);
            if((int)$q->fetchColumn()!==count($ids))$this->unavailable();
        }
        usort($out,static fn(array $a,array $b):int=>$a['student_id']<=>$b['student_id']);
        return $out;
    }
    private static function nullable(mixed $v):?string{return is_string($v)&&trim($v)!==''?trim($v):null;}
    private function unavailable():never{throw new PublishedBillingException('ACADEMIC_SOURCE_UNAVAILABLE','Hindi available ang academic source. I-refresh at subukan muli.',503);}
}
