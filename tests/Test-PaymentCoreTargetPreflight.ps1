#requires -Version 5.1
[CmdletBinding()]
param(
    [Parameter(Mandatory)][string]$LabRoot,
    [Parameter(Mandatory)][string]$ServerExecutable,
    [Parameter(Mandatory)][string]$ClientExecutable,
    [Parameter(Mandatory)][string]$ServerConfig,
    [Parameter(Mandatory)][string]$ClientFile,
    [Parameter(Mandatory)][string]$ExpectedDataDir,
    [Parameter(Mandatory)][ValidatePattern('^[A-Fa-f0-9]{64}$')][string]$ApprovedServerSha256,
    [Parameter(Mandatory)][ValidatePattern('^[A-Fa-f0-9]{64}$')][string]$ApprovedClientSha256,
    [Parameter(Mandatory)][ValidatePattern('^[A-Fa-f0-9]{64}$')][string]$ApprovedConfigSha256,
    [Parameter(Mandatory)][ValidateRange(1,65535)][int]$Port,
    [Parameter(Mandatory)][string]$ApprovedTargetReference
)

$ErrorActionPreference = 'Stop'
# Read-only target inspection. A passing result does not authorize fixture writes
# or prove that the deployed schema matches an approved Core schema export.
function Resolve-LabPath([string]$Path, [string]$Root) {
    $resolved = (Resolve-Path -LiteralPath $Path -ErrorAction Stop).ProviderPath
    if (-not $resolved.StartsWith($Root + [IO.Path]::DirectorySeparatorChar,
            [StringComparison]::OrdinalIgnoreCase)) {
        throw 'BLOCKED: A required path is outside the approved lab root.'
    }
    $cursor = $resolved
    while ($cursor.Length -ge $Root.Length) {
        $item = Get-Item -LiteralPath $cursor -Force -ErrorAction Stop
        if (($item.Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
            throw 'BLOCKED: A lab path contains a junction or symbolic link.'
        }
        if ([string]::Equals($cursor,$Root,[StringComparison]::OrdinalIgnoreCase)) { break }
        $cursor = [IO.Path]::GetDirectoryName($cursor)
        if ([string]::IsNullOrWhiteSpace($cursor)) { throw 'BLOCKED: Lab path ancestry is unverified.' }
    }
    return $resolved
}

try {
    if ([string]::IsNullOrWhiteSpace($ApprovedTargetReference)) {
        throw 'BLOCKED: Approved isolated target reference is missing.'
    }
    $lab = (Resolve-Path -LiteralPath $LabRoot -ErrorAction Stop).ProviderPath.TrimEnd('\','/')
    if ($lab -ine 'D:\Payment-Rebuild-Lab') {
        throw 'BLOCKED: Unexpected lab root.'
    }
    if (((Get-Item -LiteralPath $lab -Force).Attributes -band [IO.FileAttributes]::ReparsePoint) -ne 0) {
        throw 'BLOCKED: Lab root is a junction or symbolic link.'
    }
    $server = Resolve-LabPath $ServerExecutable $lab
    $client = Resolve-LabPath $ClientExecutable $lab
    $config = Resolve-LabPath $ServerConfig $lab
    $clientIni = Resolve-LabPath $ClientFile $lab
    $dataDir = Resolve-LabPath $ExpectedDataDir $lab
    foreach ($file in @($server,$client,$config,$clientIni)) {
        if (-not [IO.File]::Exists($file)) { throw 'BLOCKED: Required lab file is unavailable.' }
    }
    foreach ($pair in @(@($server,$ApprovedServerSha256),@($client,$ApprovedClientSha256),@($config,$ApprovedConfigSha256))) {
        if (-not [string]::Equals((Get-FileHash -LiteralPath $pair[0] -Algorithm SHA256).Hash,
                $pair[1],[StringComparison]::OrdinalIgnoreCase)) {
            throw 'BLOCKED: Lab executable or configuration checksum differs from approved evidence.'
        }
    }

    $listeners = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction Stop)
    if ($listeners.Count -ne 1 -or $listeners[0].LocalAddress -ne '127.0.0.1') {
        throw 'BLOCKED: Database listener is absent, shared, or not loopback-only.'
    }
    $ownerPid = [int]$listeners[0].OwningProcess
    $process = Get-CimInstance Win32_Process -Filter "ProcessId=$ownerPid" -ErrorAction Stop
    if ($null -eq $process -or [string]::IsNullOrWhiteSpace($process.ExecutablePath) -or
        -not [string]::Equals($process.ExecutablePath,$server,[StringComparison]::OrdinalIgnoreCase)) {
        throw 'BLOCKED: MariaDB executable identity is unverified.'
    }
    # Inspect the command line in memory; never echo it because it may contain secrets.
    $match = [regex]::Match([string]$process.CommandLine,
        '(?i)(?:^|\s)--defaults-file=(?:"([^"]+)"|([^\s]+))')
    $actualConfig = if ($match.Groups[1].Success) { $match.Groups[1].Value } else { $match.Groups[2].Value }
    if (-not $match.Success -or
        -not [string]::Equals($actualConfig,$config,[StringComparison]::OrdinalIgnoreCase)) {
        throw 'BLOCKED: MariaDB startup configuration is unverified.'
    }

    $clientArgs = @("--defaults-extra-file=$clientIni",'--protocol=tcp','--host=127.0.0.1',
        "--port=$Port",'--database=sms2_core_test','--batch','--skip-column-names')
    $identity = @(& $client @clientArgs '--execute=SELECT DATABASE(), @@port, @@datadir, CURRENT_USER()' 2>$null)
    if ($LASTEXITCODE -ne 0 -or $identity.Count -ne 1) {
        throw 'BLOCKED: Read-only Core identity query failed.'
    }
    $fields = $identity[0] -split "`t"
    if ($fields.Count -ne 4 -or $fields[0] -ne 'sms2_core_test' -or
        $fields[1] -ne [string]$Port -or [string]::IsNullOrWhiteSpace($fields[3]) -or
        -not [string]::Equals($fields[2].TrimEnd('\','/'),$dataDir.TrimEnd('\','/'),
            [StringComparison]::OrdinalIgnoreCase)) {
        throw 'BLOCKED: Database, port, datadir, or effective account differs from the approved target.'
    }
    $tables = @(& $client @clientArgs "--execute=SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='sms2_core_test' AND TABLE_NAME IN ('users','roles','system_settings','user_authenticators','user_passkeys')" 2>$null)
    if ($LASTEXITCODE -ne 0 -or $tables.Count -ne 1 -or $tables[0].Trim() -ne '5') {
        throw 'BLOCKED: Required Core table names are unavailable; schema compatibility remains unverified.'
    }
    [pscustomobject]@{
        Status = 'TARGET_IDENTITY_ONLY_PASS'
        ProcessId = $ownerPid
        Host = '127.0.0.1'
        Port = $Port
        Database = 'sms2_core_test'
        SchemaCompatibility = 'UNVERIFIED'
        FixtureProvisioning = 'NOT_AUTHORIZED_BY_THIS_CHECK'
    }
} catch {
    # No raw native error, command line, client file, or secret is emitted.
    throw $_.Exception.Message
}
