<?php
declare(strict_types=1);

// Backward-compatible alias: the former cap-boundary test now verifies complete streaming output above 10,000 rows.
if (!isset($argv[1])) $argv[1] = '10001';
require __DIR__ . '/payment-history-export-reliability-regression.php';
