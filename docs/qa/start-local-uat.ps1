$ErrorActionPreference = 'Stop'

$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '../..')).Path
$uatRoot = Join-Path $PSScriptRoot '.local-uat'
$php = (Get-Command php.exe -ErrorAction Stop).Source
$databaseGuard = Join-Path $PSScriptRoot 'uat-database-guard.php'
$repoRoot = (Resolve-Path $repoRoot).Path
$uatRoot = (Resolve-Path $uatRoot).Path
$allow = [System.Security.AccessControl.AccessControlType]::Allow
$inheritance = [System.Security.AccessControl.InheritanceFlags]::ContainerInherit -bor [System.Security.AccessControl.InheritanceFlags]::ObjectInherit
$propagation = [System.Security.AccessControl.PropagationFlags]::None
$currentIdentity = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
$allowedSids = @([System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value, 'S-1-5-18')

function Set-UatPrivateDirectory([string]$Path) {
    New-Item -ItemType Directory -Path $Path | Out-Null
    $acl = Get-Acl -LiteralPath $Path
    $acl.SetAccessRuleProtection($true, $false)
    $acl.AddAccessRule([System.Security.AccessControl.FileSystemAccessRule]::new($script:currentIdentity, [System.Security.AccessControl.FileSystemRights]::Modify, $script:inheritance, $script:propagation, $script:allow))
    $acl.AddAccessRule([System.Security.AccessControl.FileSystemAccessRule]::new('NT AUTHORITY\SYSTEM', [System.Security.AccessControl.FileSystemRights]::FullControl, $script:inheritance, $script:propagation, $script:allow))
    Set-Acl -LiteralPath $Path -AclObject $acl

    $acl = Get-Acl -LiteralPath $Path
    $rules = $acl.GetAccessRules($true, $true, [System.Security.Principal.SecurityIdentifier])
    if (-not $acl.AreAccessRulesProtected -or $rules.Count -ne 2 -or @($rules | Where-Object { $_.AccessControlType -ne $script:allow -or $_.IdentityReference.Value -notin $script:allowedSids }).Count -gt 0) {
        throw 'UAT startup failed: a private UAT directory ACL is not restricted to this user and SYSTEM.'
    }
}

$guardDirectory = Join-Path $uatRoot ("guard-{0}" -f [Guid]::NewGuid().ToString('N'))
$credentialFile = Join-Path $guardDirectory 'database-password.txt'
$guardResult = $null
$guardOutput = $null
try {
    Set-UatPrivateDirectory $guardDirectory
    $previousErrorAction = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
    $guardOutput = @(& $php $databaseGuard --verify --credential-file $credentialFile 2>&1)
    $guardExitCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousErrorAction
    }
    if ($guardExitCode -ne 0 -or $guardOutput.Count -ne 1) {
        throw 'Guard verification did not return the expected result.'
    }
    $guardResult = [string]$guardOutput[0] | ConvertFrom-Json -ErrorAction Stop
    if ($guardResult.status -ne 'verified' -or $guardResult.identities.Count -ne 2) {
        throw 'Unexpected guard response.'
    }
    $expectedDatabases = @('sms2_core_test', 'payment_history_test')
    for ($i = 0; $i -lt $expectedDatabases.Count; $i++) {
        if ($guardResult.identities[$i].database -ne $expectedDatabases[$i] -or
            $guardResult.identities[$i].hostname -ne $env:COMPUTERNAME -or
            [int]$guardResult.identities[$i].port -ne 3307) {
            throw 'Unexpected database identity.'
        }
    }
    $rootPass = [System.IO.File]::ReadAllText($credentialFile, [Text.Encoding]::UTF8)
    $guardOutput = $null
} catch {
    throw 'UAT guard failed: the local test database identities could not be verified.'
} finally {
    if (Test-Path -LiteralPath $credentialFile) { Remove-Item -LiteralPath $credentialFile -Force }
    if (Test-Path -LiteralPath $guardDirectory) { Remove-Item -LiteralPath $guardDirectory -Recurse -Force }
    if ($guardResult) { $guardResult = $null }
    $guardOutput = $null
}

# Use the local root account only with these exact database names and the local
# endpoint. MariaDB's mysql.db index is corrupt, so GRANT could not create the
# narrower test accounts; no repair was attempted on existing system tables.
foreach ($pair in @(
    @{ Name = 'SMS2_DB_HOST'; Value = '127.0.0.1' }, @{ Name = 'SMS2_DB_PORT'; Value = '3307' },
    @{ Name = 'SMS2_DB_DATABASE'; Value = 'sms2_core_test' }, @{ Name = 'SMS2_DB_USER'; Value = 'root' },
    @{ Name = 'SMS2_DB_PASS'; Value = $rootPass }, @{ Name = 'SMS2_DB_CHARSET'; Value = 'utf8mb4' },
    @{ Name = 'PAYMENT_DB_HOST'; Value = '127.0.0.1' }, @{ Name = 'PAYMENT_DB_PORT'; Value = '3307' },
    @{ Name = 'PAYMENT_DB_DATABASE'; Value = 'payment_history_test' }, @{ Name = 'PAYMENT_DB_USER'; Value = 'root' },
    @{ Name = 'PAYMENT_DB_PASS'; Value = $rootPass }, @{ Name = 'PAYMENT_DB_CHARSET'; Value = 'utf8mb4' },
    @{ Name = 'DB_HOST'; Value = '127.0.0.1' }, @{ Name = 'DB_PORT'; Value = '3307' },
    @{ Name = 'DB_USERNAME'; Value = 'root' }, @{ Name = 'DB_PASSWORD'; Value = $rootPass }
)) { Set-Item -Path "Env:$($pair.Name)" -Value $pair.Value }

# Disable any inherited/locally configured external integration credentials.
foreach ($name in @(
    'PAYMONGO_PK_TEST','PAYMONGO_SK_TEST','PAYMONGO_WHSEC_TEST',
    'PAYMONGO_PK_LIVE','PAYMONGO_SK_LIVE','PAYMONGO_WHSEC_LIVE',
    'GOOGLE_APPLICATION_CREDENTIALS','GOOGLE_CLOUD_PROJECT'
)) { Set-Item -Path "Env:$name" -Value '' }

$port = $null
foreach ($candidatePort in 8097..8107) {
    $listener = [System.Net.Sockets.TcpListener]::new([System.Net.IPAddress]::Loopback, $candidatePort)
    try {
        $listener.Start()
        $listener.Stop()
        $port = $candidatePort
        break
    } catch {
        try { $listener.Stop() } catch { }
    }
}
if ($null -eq $port) { throw 'UAT startup failed: no available loopback port in the approved 8097-8107 range.' }

$sessionPath = Join-Path $uatRoot ("sessions-{0}-{1}" -f $port, [Guid]::NewGuid().ToString('N'))
Set-UatPrivateDirectory $sessionPath
$sessionProbe = Join-Path $sessionPath 'write-check.tmp'
[System.IO.File]::WriteAllText($sessionProbe, 'ok')
Remove-Item -LiteralPath $sessionProbe -Force

$stdout = Join-Path $uatRoot "server.$port.stdout.log"
$stderr = Join-Path $uatRoot "server.$port.stderr.log"
$server = Start-Process -WindowStyle Hidden -PassThru -FilePath $php `
    -ArgumentList @('-d', "session.save_path=$sessionPath", '-S', "127.0.0.1:$port", '-t', $repoRoot) `
    -RedirectStandardOutput $stdout -RedirectStandardError $stderr

$deadline = [DateTime]::UtcNow.AddSeconds(8)
$ready = $false
do {
    if ($server.HasExited) { break }
    $client = [System.Net.Sockets.TcpClient]::new()
    try {
        $client.Connect([System.Net.IPAddress]::Loopback, $port)
        $ready = $client.Connected
    } catch {
        Start-Sleep -Milliseconds 200
    } finally {
        $client.Dispose()
    }
} while (-not $ready -and [DateTime]::UtcNow -lt $deadline)
if (-not $ready) {
    throw 'UAT startup failed: the PHP process did not open its selected loopback port.'
}

$rootPass = $null
foreach ($name in @('SMS2_DB_PASS', 'PAYMENT_DB_PASS', 'DB_PASSWORD')) { Remove-Item -Path "Env:$name" -ErrorAction SilentlyContinue }

Write-Output "UAT server PID $($server.Id) on http://127.0.0.1:$port"
