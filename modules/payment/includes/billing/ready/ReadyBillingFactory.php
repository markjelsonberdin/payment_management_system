<?php
declare(strict_types=1);
require_once __DIR__.'/ReadyBillingService.php';
require_once __DIR__.'/../PublishedBillingTermResolver.php';

final class ReadyBillingFactory
{
    public static function service(PDO $pdo,array &$session,string $sessionKey):ReadyBillingService
    {
        $source=getenv('PAYMENT_READY_BILLING_FIXTURES_ENABLED')==='true'
            ?new FixtureReadyBillingCohortProvider($pdo,(string)getenv('PAYMENT_READY_BILLING_FIXTURE_FILE'))
            :new ProductionReadyBillingCohortProvider();
        return new ReadyBillingService($pdo,PublishedBillingTermResolver::fromPdo($pdo),$source,$session,$sessionKey);
    }
    public static function openTermId(PDO $pdo):int
    {
        require_once __DIR__.'/../../BillingTermActivityReader.php';require_once __DIR__.'/../../PaymentTermCloseBlockerReader.php';
        $outbox=new PaymentAuditOutboxService($pdo,null);
        $terms=new AcademicTermService($pdo,new SchoolSalesCatalogMutationInfrastructure($pdo,$outbox),$outbox,new BillingTermActivityReader($pdo),new PaymentTermCloseBlockerReader($pdo));
        $open=array_values(array_filter($terms->terms(),static fn(array $t):bool=>$t['status']==='OPEN'));
        if(count($open)!==1)throw new PublishedBillingException('NO_OPEN_TERM','No Open academic term is available for billing.',409);
        return (int)$open[0]['academic_term_id'];
    }
}
