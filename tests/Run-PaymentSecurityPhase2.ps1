#requires -Version 5.1
[CmdletBinding()]
param([string]$Php = 'php', [switch]$SkipHttp)
$ErrorActionPreference = 'Stop'
$root = [IO.Path]::GetFullPath((Join-Path $PSScriptRoot '..'))
$phpPath = (Get-Command $Php -ErrorAction Stop).Source
$extensionDir = Join-Path (Split-Path $phpPath) 'ext'
foreach ($extension in @('php_openssl.dll','php_pdo_sqlite.dll','php_sqlite3.dll','php_mbstring.dll')) {
    if (!(Test-Path -LiteralPath (Join-Path $extensionDir $extension))) { throw "Required isolated PHP extension missing: $extension" }
}
if (Test-Path -LiteralPath (Join-Path $root 'modules/payment/.env')) { throw 'Refusing checkout containing Payment runtime .env.' }
$tempRoot = Join-Path ([IO.Path]::GetTempPath()) ('payment-phase2-' + [guid]::NewGuid().ToString('N'))
[IO.Directory]::CreateDirectory($tempRoot) | Out-Null
$oldTemp = $env:TEMP; $oldTmp = $env:TMP
$env:TEMP = $tempRoot; $env:TMP = $tempRoot
$common = @('-n','-d',"extension_dir=$extensionDir",'-d','extension=openssl','-d','extension=pdo_sqlite','-d','extension=sqlite3',
    '-d','extension=mbstring',
    '-d',("open_basedir='" + $root + ';' + $tempRoot + "'"),'-d','log_errors=0','-d','display_errors=stdout',
    '-d','zend.exception_ignore_args=1',
    '-d',"session.save_path=$tempRoot")
$offline = @('-d','allow_url_fopen=0','-d','disable_functions=fsockopen,pfsockopen,stream_socket_client,stream_socket_server,curl_exec,curl_multi_exec,exec,shell_exec,system,passthru,popen,proc_open')
$tests = @(
    'core-auth-crypto-hardening-regression.php',
    'payment-staff-access-policy-regression.php',
    'payment-staff-identity-adapter-regression.php',
    'payment-staff-dev-routing-gate-regression.php',
    'payment-staff-auth-assurance-regression.php',
    'payment-staff-dev-login-handoff-regression.php',
    'payment-staff-dev-core-login-bridge-regression.php',
    'payment-staff-core-pdo-regression.php',
    'payment-staff-mfa-gate-regression.php',
    'payment-staff-object-scope-regression.php',
    'payment-security-phase2b-regression.php',
    'payment-security-phase2c-regression.php',
    'payment-readonly-endpoint-regression.php',
    'payment-bank-import-error-regression.php',
    'payment-receipt-intent-regression.php',
    'payment-paymongo-status-request-regression.php',
    'payment-staff-dev-route-enforcement-regression.php',
    'payment-security-phase2-regression.php',
    'payment-security-service-scope-regression.php',
    'payment-security-core-boundary-regression.php',
    'payment-rbac-enforcement-remediation-regression.php',
    'payment-permission-management-regression.php',
    'payment-mis-role-permissions-regression.php',
    'payment-accounting-role-matrix-regression.php',
    'payment-allocation-integrity-regression.php',
    'payment-paymongo-webhook-signature-regression.php'
)
Push-Location $root
try {
    # No MySQL driver or inherited php.ini; memory-only SQLite in these tests.
    & $phpPath @common @offline -r "if(PDO::getAvailableDrivers()!==['sqlite'] || ini_get('allow_url_fopen') || function_exists('stream_socket_client')){exit(1);} echo 'Isolation: SQLite-only; offline transports disabled.', PHP_EOL;"
    if ($LASTEXITCODE -ne 0) { throw 'PHP isolation preflight failed.' }
    foreach ($test in $tests) {
        # Windows PowerShell 5.1 wraps native stderr as ErrorRecord. Capture it
        # for inspection without turning an expected fail-closed log into a
        # terminating PowerShell error before the PHP exit code is checked.
        $ErrorActionPreference = 'Continue'
        try { $testOutput = @(& $phpPath @common @offline (Join-Path $PSScriptRoot $test) 2>&1) }
        finally { $ErrorActionPreference = 'Stop' }
        $code = $LASTEXITCODE
        $summary = @($testOutput | Where-Object { $_ -match '^(PASS:|Payment .*passed\.|PayMongo .*passed\.|Core .*passed\.|Batch .*passed\.|SESSION CLEANUP: PASS)' })
        $unexpected = @($testOutput | ForEach-Object { [string]$_ } | Where-Object {
            $_ -notmatch '^(PASS:|Payment .*passed\.|PayMongo .*passed\.|Core .*passed\.|Batch .*passed\.|SESSION CLEANUP: PASS)' -and
            !($test -eq 'payment-mis-role-permissions-regression.php' -and $_ -eq 'Payment permission matrix Core lookup unavailable: PDOException')
        })
        if ($code -ne 0 -or !$summary -or $unexpected.Count -gt 0) {
            throw "Security regression failed or gave no trustworthy success result: $test"
        }
        $summary | ForEach-Object { Write-Output $_ }
    }
    # Run the unmodified cashier receipt handler in a disposable overlay with
    # synthetic bootstrap functions and memory-only SQLite. This is handler
    # execution, not real Core authentication or a network HTTP request.
    $receiptCases = @(
        @{ scenario='normal'; status=200; events=1; audits=1; html=$true; reprint=$false },
        @{ scenario='refresh'; status=200; events=2; audits=1; html=$true; reprint=$true },
        @{ scenario='prefetch'; status=204; events=0; audits=0; html=$false; reprint=$false },
        @{ scenario='prefetch_existing'; status=204; events=1; audits=0; html=$false; reprint=$false },
        @{ scenario='unauth'; status=401; events=0; audits=0; html=$false; reprint=$false },
        @{ scenario='method_post'; status=405; events=0; audits=0; html=$false; reprint=$false },
        @{ scenario='bad_id'; status=422; events=0; audits=0; html=$false; reprint=$false },
        @{ scenario='cashier_other'; status=403; events=0; audits=0; html=$false; reprint=$false },
        @{ scenario='student_own'; status=200; events=1; audits=1; html=$true; reprint=$false },
        @{ scenario='student_other'; status=403; events=0; audits=0; html=$false; reprint=$false },
        @{ scenario='staff_denied'; status=403; events=0; audits=0; html=$false; reprint=$false }
    )
    $receiptAssertions = 0
    foreach ($case in $receiptCases) {
        $ErrorActionPreference = 'Continue'
        try { $output = @(& $phpPath @common @offline (Join-Path $PSScriptRoot 'payment-receipt-handler-synthetic.php') $case.scenario 2>&1) }
        finally { $ErrorActionPreference = 'Stop' }
        if ($LASTEXITCODE -ne 0 -or $output.Count -ne 1) { throw "Receipt handler scenario failed: $($case.scenario)" }
        try { $actual = [string]$output[0] | ConvertFrom-Json -ErrorAction Stop }
        catch { throw "Receipt handler returned invalid evidence: $($case.scenario)" }
        if ($actual.scenario -ne $case.scenario -or [int]$actual.status -ne $case.status -or
            [int]$actual.events -ne $case.events -or [int]$actual.audits -ne $case.audits -or
            [bool]$actual.receipt_html -ne $case.html -or [bool]$actual.reprint -ne $case.reprint -or
            [bool]$actual.cleanup -ne $true) { throw "Receipt handler assertion failed: $($case.scenario)" }
        $receiptAssertions += 7
    }
    Write-Output "Payment cashier receipt handler: $receiptAssertions assertions passed."
    $endpointCases = @(
        @{ scenario='viewer_allowed'; status=200; payload=$true },
        @{ scenario='viewer_post'; status=405; payload=$false },
        @{ scenario='viewer_bad_id'; status=422; payload=$false },
        @{ scenario='viewer_unauth'; status=401; payload=$false },
        @{ scenario='viewer_denied'; status=403; payload=$false },
        @{ scenario='viewer_missing'; status=404; payload=$false },
        @{ scenario='viewer_storage_down'; status=503; payload=$false },
        @{ scenario='history_post'; status=405; payload=$false },
        @{ scenario='history_unauth'; status=401; payload=$false },
        @{ scenario='history_denied'; status=403; payload=$false },
        @{ scenario='cashier_export_post'; status=405; payload=$false },
        @{ scenario='cashier_export_unauth'; status=401; payload=$false },
        @{ scenario='cashier_export_denied'; status=403; payload=$false },
        @{ scenario='accounting_export_post'; status=405; payload=$false },
        @{ scenario='accounting_export_unauth'; status=401; payload=$false },
        @{ scenario='accounting_export_denied'; status=403; payload=$false },
        @{ scenario='bank_method'; status=405; payload=$false },
        @{ scenario='bank_no_csrf'; status=403; payload=$false },
        @{ scenario='bank_no_file'; status=400; payload=$false },
        @{ scenario='bank_unauth'; status=401; payload=$false },
        @{ scenario='bank_denied'; status=403; payload=$false }
    )
    $endpointAssertions = 0
    foreach ($case in $endpointCases) {
        $ErrorActionPreference = 'Continue'
        try { $output = @(& $phpPath @common @offline (Join-Path $PSScriptRoot 'payment-endpoint-handler-synthetic.php') $case.scenario 2>&1) }
        finally { $ErrorActionPreference = 'Stop' }
        if ($LASTEXITCODE -ne 0 -or $output.Count -ne 1) { throw "Payment endpoint scenario failed: $($case.scenario)" }
        try { $actual = [string]$output[0] | ConvertFrom-Json -ErrorAction Stop }
        catch { throw "Payment endpoint returned invalid evidence: $($case.scenario)" }
        if ($actual.scenario -ne $case.scenario -or [int]$actual.status -ne $case.status -or
            [int]$actual.events -ne 0 -or [int]$actual.audits -ne 0 -or
            [bool]$actual.receipt_payload -ne $case.payload -or [bool]$actual.safe_response -ne $true -or
            [bool]$actual.cleanup -ne $true) { throw "Payment endpoint assertion failed: $($case.scenario)" }
        $endpointAssertions += 7
    }
    Write-Output "Payment endpoint handler negative paths: $endpointAssertions assertions passed."
    if (!$SkipHttp) {
        # This reviewed runner has fixed loopback targets and a credential-free,
        # network-disabled child process. It never boots the real application.
        & $phpPath @common (Join-Path $PSScriptRoot 'payment-staff-http-regression.php')
        if ($LASTEXITCODE -ne 0) { throw 'Synthetic loopback HTTP regression failed.' }
    }
} finally {
    Pop-Location
    $env:TEMP = $oldTemp; $env:TMP = $oldTmp
    $resolved = [IO.Path]::GetFullPath($tempRoot)
    if ($resolved -ne $tempRoot -or !(Split-Path $resolved -Leaf).StartsWith('payment-phase2-')) { throw 'Unsafe temporary cleanup path.' }
    # Core regression may leave empty PHP session placeholders in this unique
    # runner-owned folder. Never remove nonempty or unexpected artifacts.
    foreach ($entry in @(Get-ChildItem -LiteralPath $resolved -Force)) {
        if ($entry.Name -match '^sess_[a-zA-Z0-9]+$' -and !$entry.PSIsContainer -and $entry.Length -eq 0) {
            Remove-Item -LiteralPath $entry.FullName
        }
    }
    if (@(Get-ChildItem -LiteralPath $resolved -Force).Count -eq 0) {
        Remove-Item -LiteralPath $resolved
    } else { throw 'Test-owned temporary residue preserved for investigation.' }
}
