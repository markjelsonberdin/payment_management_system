<?php
declare(strict_types=1);

/** Stable semantic fingerprints; money stays DECIMAL strings / integer centavos. */
final class ReadyBillingManifest
{
    public static function json(array $value):string
    {
        return json_encode(self::canonical($value),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
    }
    private static function canonical(mixed $v):mixed
    {
        if(!is_array($v))return $v;
        if(!array_is_list($v))ksort($v,SORT_STRING);
        foreach($v as $k=>$x)$v[$k]=self::canonical($x);
        return $v;
    }
    public static function hash(array $v):string{return hash('sha256',self::json($v));}
    public static function context(array $row):array
    {
        return array_intersect_key($row,array_flip(['student_id','student_number','full_name','academic_year','semester','program_code','year_level','admission_type','financially_eligible','eligibility_source','metadata']));
    }
    public static function plan(array $context,array $preview,?array $billing,array $items):string
    {
        // Include already-billed/One-Time exclusions and applicability, not update timestamps.
        $preview=array_intersect_key($preview,array_flip(['billing_id','has_legacy_items','amount','amount_centavos','items','skipped_items']));
        return self::hash(['context'=>self::context($context),'preview'=>$preview,'billing'=>$billing,'existing_items'=>$items]);
    }
    public static function financialState(PDO $pdo,array $context,int $term):array
    {
        $aliases=PublishedBillingSemester::aliases($context['semester']);$marks=implode(',',array_fill(0,count($aliases),'?'));
        $q=$pdo->prepare("SELECT billing_id,academic_term_id,discount_amount,total_amount,remaining_balance FROM billing WHERE student_id=? AND (assessment_term_key=? OR (academic_term_id IS NULL AND academic_year=? AND LOWER(TRIM(semester)) IN ($marks) AND billing_type IN ('Enrollment','Assessment'))) ORDER BY billing_id");
        $q->execute([$context['student_id'],$term,$context['academic_year'],...$aliases]);$rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if(count($rows)>1)throw new PublishedBillingException('AMBIGUOUS_LEGACY_BILLING','Kailangan ng Accounting review ang lumang billing.');
        $billing=$rows[0]??null;$items=[];
        if($billing){$q=$pdo->prepare('SELECT billing_item_id,fee_id,fee_group_version_id,fee_breakdown_line_id,amount,paid_amount FROM billing_items WHERE billing_id=? ORDER BY billing_item_id');$q->execute([$billing['billing_id']]);$items=$q->fetchAll(PDO::FETCH_ASSOC);}
        return [$billing,$items];
    }
}
