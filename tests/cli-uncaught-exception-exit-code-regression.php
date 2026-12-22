<?php
declare(strict_types=1);

/*
 * T-SUITE-2 (review RV-1): an uncaught exception must fail a CLI run.
 *
 * config/config.php installs the application exception handler. Before T-SUITE-2 its CLI branch ended with `exit;`
 * (exit code 0), so tests/run-suite.sh counted a test that died on an uncaught exception as PASS. This test runs
 * child processes that load config/config.php:
 *   1. CLI child that throws  -> exit code is not 0, and stdout is exactly the generic one-line message
 *                                (no class name, message, file, path or stack trace on stdout)
 *   2. CLI child that ends normally -> exit code 0 (the handler does not affect a successful run)
 *   3. Web branch through php-cgi (REQUEST_METHOD set) -> HTTP 500 and the same generic web message, no detail.
 *      If php-cgi is not found: "SKIP: php-cgi not found"; only this check is NOT RUN.
 * No database. Child scripts are written to a private temporary folder and removed. Exit 0 = PASS, other = FAIL.
 */

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "CLI only\n");
    exit(2);
}

$root = str_replace('\\', '/', (string) realpath(__DIR__ . '/..'));
$config = $root . '/config/config.php';
$dir = rtrim(sys_get_temp_dir(), '\\/') . DIRECTORY_SEPARATOR . 't-suite-2-' . bin2hex(random_bytes(6));
$checks = 0;
$failures = [];
$notRun = [];

function cliCheck(bool $ok, string $message): void
{
    global $checks, $failures;
    $checks++;
    if (!$ok) $failures[] = $message;
}

/** @return array{rc:int, out:string, err:string} */
function runChild(array $cmd, ?array $env = null, string $stdin = ''): array
{
    global $dir;
    $in = $dir . DIRECTORY_SEPARATOR . 'in.txt';
    $out = $dir . DIRECTORY_SEPARATOR . 'out.txt';
    $err = $dir . DIRECTORY_SEPARATOR . 'err.txt';
    file_put_contents($in, $stdin);
    $proc = proc_open($cmd, [0 => ['file', $in, 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $err, 'w']], $pipes, $dir, $env);
    if (!is_resource($proc)) throw new RuntimeException('cannot start a child process');
    $rc = proc_close($proc);
    $result = ['rc' => $rc, 'out' => (string) file_get_contents($out), 'err' => (string) file_get_contents($err)];
    foreach ([$in, $out, $err] as $f) @unlink($f);
    return $result;
}

$marker = 'T-SUITE-2 secret marker ' . bin2hex(random_bytes(4));
$leaks = ['RuntimeException', $marker, 'Stack trace', '#0', 'config.php', 'throw-child.php', $root, str_replace('/', '\\', $root)];

try {
    if (!mkdir($dir, 0700)) throw new RuntimeException('cannot create the temporary folder');
    $throwChild = $dir . DIRECTORY_SEPARATOR . 'throw-child.php';
    $okChild = $dir . DIRECTORY_SEPARATOR . 'ok-child.php';
    file_put_contents($throwChild, "<?php\nrequire " . var_export($config, true) . ";\nthrow new RuntimeException(" . var_export($marker, true) . ");\n");
    file_put_contents($okChild, "<?php\nrequire " . var_export($config, true) . ";\necho \"T-SUITE-2 OK\\n\";\n");

    // 1. CLI, uncaught exception.
    $r = runChild([PHP_BINARY, $throwChild]);
    cliCheck($r['rc'] !== 0, "1: an uncaught exception in the CLI must not exit 0 (got {$r['rc']})");
    cliCheck($r['rc'] === 1, "1: the CLI exception handler exits 1 (got {$r['rc']})");
    cliCheck($r['out'] === "An unexpected system error occurred.\n", '1: stdout must be exactly the generic message, got: ' . json_encode(substr($r['out'], 0, 200)));
    foreach ($leaks as $leak) {
        cliCheck(!str_contains($r['out'], $leak), "1: stdout must not contain " . json_encode($leak));
    }

    // 2. CLI, normal end.
    $r = runChild([PHP_BINARY, $okChild]);
    cliCheck($r['rc'] === 0, "2: a successful CLI run exits 0 (got {$r['rc']})");
    cliCheck($r['out'] === "T-SUITE-2 OK\n", '2: the successful child printed its output');

    // 3. Web branch through php-cgi.
    $cgi = (string) (getenv('RBAC_EV_PHP_CGI') ?: '');
    if ($cgi === '' || !is_file($cgi)) {
        $cgi = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'php-cgi.exe' : 'php-cgi');
    }
    if (!is_file($cgi)) {
        echo "SKIP: php-cgi not found\n";
        $notRun[] = '3: web branch (php-cgi not found)';
    } else {
        $env = [];
        foreach (['SystemRoot', 'SYSTEMROOT', 'WINDIR', 'PATH', 'Path', 'TEMP', 'TMP'] as $k) {
            if (getenv($k) !== false) $env[$k] = getenv($k);
        }
        $env += ['GATEWAY_INTERFACE' => 'CGI/1.1', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'REQUEST_METHOD' => 'GET',
            'SCRIPT_FILENAME' => $throwChild, 'SCRIPT_NAME' => '/throw-child.php', 'REQUEST_URI' => '/throw-child.php',
            'QUERY_STRING' => '', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => '80', 'HTTP_HOST' => 'localhost',
            'REMOTE_ADDR' => '127.0.0.1', 'REDIRECT_STATUS' => '200'];
        $r = runChild([$cgi, '-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'error_log=' . $dir . DIRECTORY_SEPARATOR . 'cgi-error.log'], $env);
        $split = strpos($r['out'], "\r\n\r\n");
        $head = $split === false ? $r['out'] : substr($r['out'], 0, $split);
        $body = $split === false ? '' : substr($r['out'], $split + 4);
        cliCheck((bool) preg_match('/^Status:\s*500\b/mi', $head), '3: the web branch answers HTTP 500, headers: ' . json_encode(substr($head, 0, 200)));
        cliCheck($body === 'An unexpected system error occurred. Please try again later.', '3: the web body is exactly the generic message, got: ' . json_encode(substr($body, 0, 200)));
        foreach ($leaks as $leak) {
            cliCheck(!str_contains($body, $leak), "3: the web body must not contain " . json_encode($leak));
        }
    }
} catch (Throwable $e) {
    $failures[] = 'unexpected ' . get_class($e) . ': ' . $e->getMessage();
} finally {
    foreach (glob($dir . DIRECTORY_SEPARATOR . '*') ?: [] as $f) @unlink($f);
    @rmdir($dir);
}

if ($failures !== []) {
    foreach ($failures as $f) echo "FAIL: $f\n";
    echo 'FAIL: ' . count($failures) . " of $checks CLI exit-code checks failed.\n";
    exit(1);
}
foreach ($notRun as $n) echo "NOT RUN: $n\n";
echo "PASS: $checks CLI exit-code checks (uncaught exception exits 1 with only the generic message; success exits 0"
    . ($notRun === [] ? '; web branch HTTP 500 unchanged' : '') . ").\n";
exit(0);
