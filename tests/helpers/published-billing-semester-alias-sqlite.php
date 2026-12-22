<?php
declare(strict_types=1);

/** Owner-approved FT-2 test amendment: alias TEXT fixture only; no MariaDB schema alteration. */
function pbSemesterAliasSqliteChecks(): array
{
    // SQLite has no FOR UPDATE. Only this isolated fixture strips that suffix; MariaDB tests prove locking.
    $pdo = new class extends PDO {
        public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
        public function prepare(string $query, array $options = []): PDOStatement|false
        {
            return parent::prepare((string)preg_replace('/ FOR UPDATE$/D', '', $query), $options);
        }
    };
    $pdo->exec("CREATE TABLE billing (
        billing_id INTEGER PRIMARY KEY, student_id INTEGER, academic_year TEXT, semester TEXT,
        academic_term_id INTEGER, billing_type TEXT, discount_amount TEXT, total_amount TEXT,
        remaining_balance TEXT, billing_status TEXT, generated_by INTEGER, updated_at TEXT,
        assessment_term_key INTEGER GENERATED ALWAYS AS (CASE WHEN billing_type IN ('Enrollment','Assessment') THEN academic_term_id END) STORED
    )");
    $pdo->exec("CREATE TABLE billing_items (
        billing_item_id INTEGER PRIMARY KEY, billing_id INTEGER, fee_id INTEGER, fee_name TEXT,
        amount TEXT, paid_amount TEXT, remaining_amount TEXT, status TEXT, source_context TEXT, added_by INTEGER,
        fee_group_version_id INTEGER, fee_breakdown_line_id INTEGER, billing_student_id INTEGER,
        billing_academic_term_id INTEGER, category_code_snapshot TEXT, fee_catalog_group_id_snapshot INTEGER,
        group_name_snapshot TEXT, behavior_snapshot TEXT, allocation_priority_snapshot INTEGER,
        line_order_snapshot INTEGER, excluded_from_enrollment_priority_snapshot INTEGER
    )");
    $pdo->exec("INSERT INTO billing(billing_id,student_id,academic_year,semester,billing_type,discount_amount,total_amount,remaining_balance,billing_status)
        VALUES(1,1,'2609-2610','1st Semester','Enrollment','1.00','8.00','5.00','Partial')");
    $pdo->exec("INSERT INTO billing_items(billing_id,fee_id,fee_name,amount,paid_amount,remaining_amount,status,source_context)
        VALUES(1,99,'Synthetic legacy alias item','8.00','2.00','6.00','Partial','Enrollment')");
    $reader = new class implements PublishedBillingTermReader {
        public function resolve(?int $academicTermId, ?string $academicYear = null, ?string $semester = null): ?array
        {
            return ['term'=>['academic_term_id'=>1,'ay_code'=>'2609-2610','semester_type'=>'1st','status'=>'OPEN'],
                'has_published_schedule'=>true,'schedule'=>['groups'=>[[
                    'fee_group_version_id'=>1,'category_code'=>'NON_ACADEMIC','fee_catalog_group_id'=>1,
                    'group_name'=>'Synthetic alias fixture','allocation_priority'=>1,'excluded_from_enrollment_priority'=>false,
                    'applies_to_all_programs'=>true,'applies_to_all_year_levels'=>true,'programs'=>[],'year_levels'=>[],
                    'lines'=>[['fee_id'=>55,'fee_breakdown_line_id'=>1,'breakdown_name'=>'Synthetic append',
                        'amount'=>'3.21','amount_centavos'=>321,'behavior'=>'Standard','line_order'=>1,'programs'=>null,'year_levels'=>null]],
                ]]]];
        }
    };
    $writer = new PublishedScheduleBillingWriter($pdo, $reader);
    $r = $writer->generate(1,['student_id'=>1,'student_number'=>'ALIAS-TEST','full_name'=>'Synthetic alias fixture',
        'academic_year'=>'2609-2610','semester'=>'1st','program_code'=>'ALIAS','year_level'=>'1',
        'financially_eligible'=>true,'eligibility_source'=>'synthetic','metadata'=>['program_code_canonical'=>true]],990801);
    return [
        [$r['billing_id']===1 && $r['has_legacy_items'], 'FT-2 SQLite alias billing is found and reused by the actual writer'],
        [(int)$pdo->query('SELECT COUNT(*) FROM billing')->fetchColumn()===1, 'FT-2 SQLite alias never creates a second billing'],
        [$pdo->query('SELECT semester FROM billing')->fetchColumn()==='1st Semester', 'FT-2 SQLite alias preserves the stored historical semester text'],
        [$r['billing_summary']['total_amount']==='11.21' && $r['billing_summary']['remaining_balance']==='8.21', 'FT-2 SQLite alias append preserves gross, paid and discount semantics'],
    ];
}
