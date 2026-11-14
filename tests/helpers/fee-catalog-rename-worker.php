<?php

declare(strict_types=1);

/*
 * FS-T7 race worker (pms_payment_db_test only): renames ONE group to a given name at a given start
 * time, so two processes hit the unique active-name key at the same moment. Prints the outcome.
 * Usage: php fee-catalog-rename-worker.php <groupId> <newName> <startAtMicrotime>
 */

require_once __DIR__ . '/academic-term-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeCatalogService.php';

[$groupId, $name, $startAt] = [(int) ($argv[1] ?? 0), (string) ($argv[2] ?? ''), (float) ($argv[3] ?? 0)];
$pdo = academicTestPdo();
$pdo->exec('SET SESSION innodb_lock_wait_timeout = 10');
$outbox = new PaymentAuditOutboxService($pdo, null);
$svc = new FeeCatalogService($pdo, new SchoolSalesCatalogMutationInfrastructure($pdo, $outbox), $outbox);
$actor = ['user_id' => 990700 + $groupId % 100, 'role_key' => 'accounting_admin', 'permissions' => ['fee.manage']];
while (microtime(true) < $startAt) usleep(200);
try {
    $svc->updateGroup($groupId, CatalogCorrelationId::generate(), ['group_name' => $name, 'reason' => 'race test'], $actor);
    echo "OK\n";
} catch (Throwable $e) {
    echo get_class($e), ':', $e->getMessage(), "\n";
}
