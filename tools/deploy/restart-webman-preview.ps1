[CmdletBinding(SupportsShouldProcess = $true, ConfirmImpact = 'High')]
param(
    [int]$Port = 8896,
    [string]$BackendRoot = (Join-Path $PSScriptRoot '..\..\backend'),
    [string]$StatePath = '',
    [string]$Php = 'php',
    [switch]$Restart
)

$ErrorActionPreference = 'Stop'
$backend = (Resolve-Path -LiteralPath $BackendRoot).Path
$runtime = Join-Path $backend 'runtime'
if ([string]::IsNullOrWhiteSpace($StatePath)) {
    $StatePath = Join-Path $runtime 'preview-final-20261125.json'
}
$state = (Resolve-Path -LiteralPath $StatePath).Path
$runtimeFull = (Resolve-Path -LiteralPath $runtime).Path
$runtimePrefix = $runtimeFull.TrimEnd('\') + '\'
if (-not $state.StartsWith($runtimePrefix, [System.StringComparison]::OrdinalIgnoreCase)) {
    throw "StatePath must stay inside backend/runtime: $state"
}

$listener = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)
if ($listener.Count -ne 1) { throw "Expected exactly one listener on port $Port; found $($listener.Count)" }
$processId = [int]$listener[0].OwningProcess
$process = Get-CimInstance Win32_Process -Filter "ProcessId=$processId"
if (-not $process -or $process.CommandLine -notmatch '(?i)(^|\s)windows\.php(\s|$)') {
    throw "Refusing to stop PID $processId because it is not a windows.php Webman process"
}

$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$backup = "$state.before-restart-$stamp"
$security = "$state.security"
if ($Restart -and $PSCmdlet.ShouldProcess($state, "backup runtime state to $backup")) {
    Copy-Item -LiteralPath $state -Destination $backup
    if (Test-Path -LiteralPath $security) { Copy-Item -LiteralPath $security -Destination "$backup.security" }
}

if ($Restart -and $PSCmdlet.ShouldProcess("PID $processId on port $Port", 'stop and restart Webman')) {
    Stop-Process -Id $processId
    for ($i = 0; $i -lt 40; $i++) {
        if (-not (Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)) { break }
        Start-Sleep -Milliseconds 250
    }
    if (Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue) { throw "Port $Port did not close after stopping PID $processId" }

    $stdout = Join-Path $runtime "preview-$Port.stdout.log"
    $stderr = Join-Path $runtime "preview-$Port.stderr.log"
    $env:DFH_STATE_PATH = $state
    $env:DB_DRIVER = 'json'
    $env:APP_HOST = '127.0.0.1'
    $env:APP_PORT = [string]$Port
    Start-Process -FilePath $Php -ArgumentList 'windows.php' -WorkingDirectory $backend -WindowStyle Hidden -RedirectStandardOutput $stdout -RedirectStandardError $stderr | Out-Null
    for ($i = 0; $i -lt 40; $i++) {
        try {
            if ((Invoke-WebRequest -UseBasicParsing "http://127.0.0.1:$Port/health").StatusCode -eq 200) { break }
        } catch { }
        Start-Sleep -Milliseconds 250
    }
    if (-not (Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)) {
        throw "Webman did not start on port $Port; inspect $stderr"
    }
    Write-Output "Restarted Webman on $Port; backup: $backup"
} else {
    Write-Output "Dry run: PID $processId on port $Port is a windows.php process; use -Restart to apply; backup would be $backup"
}
