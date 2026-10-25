$ErrorActionPreference = 'Stop'
$php = (Get-Command php.exe -ErrorAction Stop).Source
$repoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$guardPath = Join-Path $repoRoot 'docs/qa/uat-database-guard.php'
$databaseRegression = Join-Path $repoRoot 'tests/uat-database-guard-regression.php'
$tempDirectory = Join-Path $env:TEMP ('SMS2 UAT CLI Path Test ' + [Guid]::NewGuid().ToString('N'))
$checks = 0

function Assert-UatCheck([bool]$condition, [string]$name) {
    $script:checks++
    if (-not $condition) { throw "FAIL: $name" }
}

New-Item -ItemType Directory -Path $tempDirectory | Out-Null
try {
    $phpIni = Join-Path $tempDirectory 'test php.ini'
    $phpScript = Join-Path $tempDirectory 'path with spaces.php'
    Set-Content -LiteralPath $phpIni -Value '; isolated parser test' -Encoding ASCII
    Set-Content -LiteralPath $phpScript -Value '<?php echo "PATH_OK";' -Encoding ASCII

    $versionOutput = @(& $php -c $phpIni --version 2>$null)
    Assert-UatCheck ($LASTEXITCODE -eq 0 -and $versionOutput.Count -gt 0) 'PHP parses config path containing spaces'

    $pathOutput = @(& $php $phpScript 2>$null)
    Assert-UatCheck ($LASTEXITCODE -eq 0 -and (($pathOutput -join '') -eq 'PATH_OK')) 'PHP script path containing spaces is passed intact'

    $unitOutput = @(& $php $databaseRegression 2>$null)
    Assert-UatCheck ($LASTEXITCODE -eq 0 -and ($unitOutput -match '^PASS: \d+ UAT database guard regression checks\.$')) 'database guard unit tests run through PHP file arguments'

    $previousErrorAction = $ErrorActionPreference
    try {
        $ErrorActionPreference = 'Continue'
        $invalidModeOutput = @(& $php $guardPath --invalid-mode 2>&1)
        $invalidModeExitCode = $LASTEXITCODE
    } finally {
        $ErrorActionPreference = $previousErrorAction
    }
    Assert-UatCheck ($invalidModeExitCode -eq 2 -and ($invalidModeOutput -join '') -match '^Usage: php uat-database-guard\.php --verify') 'invalid guard mode fails closed with a nonzero exit code'

    Write-Output "PASS: $checks PowerShell/PHP invocation checks (PowerShell $($PSVersionTable.PSVersion))."
} finally {
    Remove-Item -LiteralPath $phpIni, $phpScript -Force -ErrorAction SilentlyContinue
    $resolvedTemp = [System.IO.Path]::GetFullPath($tempDirectory).TrimEnd('\')
    $tempBase = [System.IO.Path]::GetFullPath($env:TEMP).TrimEnd('\') + '\'
    if ($resolvedTemp.StartsWith($tempBase, [StringComparison]::OrdinalIgnoreCase)) {
        Remove-Item -LiteralPath $resolvedTemp -Force -ErrorAction SilentlyContinue
    }
}
