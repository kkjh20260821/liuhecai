param()
$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$runtime = Join-Path $root 'backend/runtime/local-public'
$private = Join-Path $runtime 'private'
$cfg = Join-Path $private 'environment.json'
$statusPath = Join-Path $runtime 'processes.json'
$stop = Join-Path $runtime 'stop.request'
$backupScript = Join-Path $root 'backend/scripts/backup-local-business-state.php'
$task = 'Dafuhao Local Public Web'
$settingsText=[IO.File]::ReadAllText($cfg)
$config = $settingsText | ConvertFrom-Json
if ($config.environment.DB_DRIVER -ne 'json') { throw 'Expected JSON runtime configuration.' }
if (Test-Path -LiteralPath $stop) { throw 'A previous stop request is present.' }
$old = [IO.File]::ReadAllText($statusPath) | ConvertFrom-Json
if (!(Get-Process -Id $old.supervisorPid -ErrorAction SilentlyContinue) -or (Get-ScheduledTask -TaskName $task).State -ne 'Running') { throw 'Existing supervisor not running.' }
$tag = Get-Date -Format 'yyyyMMdd-HHmmss'
$pre = Join-Path $private "performance-backup-$tag-live"
$offline = Join-Path $private "performance-backup-$tag-offline"
$flags = @{BACKGROUND_WORKERS_EXTERNAL='true'; WECHAT_ASYNC_AUTO_SUBMIT_ENABLED='true'}
foreach ($flag in $flags.Keys) { $config.environment | Add-Member -NotePropertyName $flag -NotePropertyValue $flags[$flag] -Force }
$switched = $false
function Save-Snapshot([string]$Destination) {
    & $config.php $backupScript $cfg $Destination
    if ($LASTEXITCODE -ne 0) { throw 'Business snapshot failed.' }
    Write-Output "snapshot=$Destination"
}
function Write-Config([string]$Contents) {
    $temporary = Join-Path $private ('environment.pending.' + [guid]::NewGuid().ToString('N'))
    $replaceBackup = $temporary + '.replaced'
    try {
        [IO.File]::WriteAllText($temporary, $Contents, [Text.UTF8Encoding]::new($false))
        [IO.File]::Replace($temporary, $cfg, $replaceBackup)
    } finally {
        foreach ($p in @($temporary,$replaceBackup)) { if (Test-Path -LiteralPath $p) { Remove-Item -LiteralPath $p } }
    }
}
function Stop-Supervisor {
    & (Join-Path $PSScriptRoot 'stop-local-public.ps1')
    $deadline = (Get-Date).AddSeconds(65)
    do {
        if (!(Test-Path -LiteralPath $stop) -and (Get-ScheduledTask -TaskName $task).State -ne 'Running') { return }
        Start-Sleep -Milliseconds 250
    } while ((Get-Date) -lt $deadline)
    throw 'Supervisor stop timed out.'
}
function Wait-Ready([bool]$ExpectExternal) {
    $deadline = (Get-Date).AddSeconds(60)
    do {
        Start-Sleep -Milliseconds 350
        try { $s = [IO.File]::ReadAllText($statusPath) | ConvertFrom-Json } catch { continue }
        $ids = @($s.supervisorPid,$s.apiPid,$s.nginxPid)
        if ($ExpectExternal) { $ids += @($s.businessPid,$s.monitorPid) }
        if ($config.environment.LOTTERY_SYNC_ENABLED -eq 'true') { $ids += $s.lotteryPid }
        $bad = $false
        foreach ($id in $ids) { if ($null -eq $id -or [string]$id -eq '' -or !(Get-Process -Id ([int]$id) -ErrorAction SilentlyContinue)) { $bad = $true; break } }
        if ($s.supervisorPid -eq $old.supervisorPid -or $bad) { continue }
        $status = & curl.exe -s -o NUL --connect-timeout 2 --max-time 4 -H 'Host: www.onetjh.shop' -w '%{http_code}' 'http://127.0.0.1:8896/health'
        if ($LASTEXITCODE -eq 0 -and $status -eq '200') { $s | Select-Object supervisorPid,apiPid,nginxPid,businessPid,monitorPid,lotteryPid; return }
    } while ((Get-Date) -lt $deadline)
    throw 'Restart health check timed out.'
}
Save-Snapshot $pre
Stop-Supervisor
try {
    Save-Snapshot $offline
    Write-Config ($config | ConvertTo-Json -Depth 20)
    $switched = $true
    & (Join-Path $PSScriptRoot 'start-local-public.ps1')
    Wait-Ready $true
} catch {
    Write-Warning $_.Exception.Message
    if ((Get-ScheduledTask -TaskName $task).State -eq 'Running') { Stop-Supervisor }
    if ($switched) { Write-Config ([IO.File]::ReadAllText((Join-Path $offline 'environment.json'))) }
    & (Join-Path $PSScriptRoot 'start-local-public.ps1')
    Wait-Ready ($old.businessPid -ne $null)
    throw 'Release did not pass startup checks; previous runtime flags restored without restoring over live business data.'
}
