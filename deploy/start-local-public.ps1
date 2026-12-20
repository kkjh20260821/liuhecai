$ErrorActionPreference = 'Stop'
$taskName = 'Dafuhao Local Public Web'
$root = Split-Path -Parent $PSScriptRoot
$runtime = Join-Path $root 'backend/runtime/local-public'
if (Test-Path -LiteralPath (Join-Path $runtime 'stop.request')) {
    throw 'Stop request is pending; wait for the previous supervisor to finish.'
}
Start-ScheduledTask -TaskName $taskName
Write-Output 'Started local web supervisor. Status: backend/runtime/local-public/processes.json'
