<?php

declare(strict_types=1);

/*
 * FS-T11 race worker (pms_payment_db_test only): reads the published schedule of one term in a tight loop on
 * its own autocommit connection while another process activates replacement versions. Prints one JSON line per
 * read: the Active version ids it saw and, per version, the line amounts. The test checks every read is one
 * consistent state (never two Active versions of a group, never lines of one version under another).
 * Usage: php published-schedule-reader-worker.php <termId> <stopAtMicrotime>
 */

require_once __DIR__ . '/academic-term-test-db.php';
require_once ROOT_PATH . '/modules/payment/includes/FeeSchedulePublishedReader.php';

[$termId, $stopAt] = [(int) ($argv[1] ?? 0), (float) ($argv[2] ?? 0)];
$pdo = academicTestPdo();               // autocommit: the reader runs outside any caller transaction
$reader = new FeeSchedulePublishedReader($pdo);
$reads = 0;
while (microtime(true) < $stopAt) {
    try {
        $s = $reader->publishedSchedule($termId);
        $seen = [];
        foreach ($s['groups'] as $g) {
            $seen[] = ['group' => $g['fee_catalog_group_id'], 'version' => $g['fee_group_version_id'],
                'amounts' => array_column($g['lines'], 'amount'), 'total' => $g['total_amount']];
        }
        echo json_encode(['ok' => true, 'groups' => $seen]), "\n";
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'error' => get_class($e) . ':' . $e->getMessage()]), "\n";
    }
    $reads++;
}
