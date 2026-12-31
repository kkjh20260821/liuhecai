param([string]$InstallDir = 'D:\dfh\Dafuhao', [string]$OutputDirectory = $env:TEMP)
$ErrorActionPreference = 'Stop'
$dir = [IO.Path]::GetFullPath($InstallDir)
$file = Join-Path $dir 'Uninstall Dafuhao.exe'
$out = Join-Path $OutputDirectory ('dafuhao-diagnostic-{0}-{1}.txt' -f (Get-Date -Format 'yyyyMMdd-HHmmssfff'),$PID)
$lines = [Collections.Generic.List[string]]::new()
function Log($text) { $lines.Add(('{0:o} {1}' -f (Get-Date),$text)) }
function Failure($stage,$err) {
    $e = $err.Exception.GetBaseException()
    Log ('{0}: HRESULT=0x{1:X8} message={2}' -f $stage,$e.HResult,$e.Message)
}
Log "user=$([Security.Principal.WindowsIdentity]::GetCurrent().Name) target=$file"
foreach ($path in @($dir,$file)) {
    try { Log "attributes=$([IO.File]::GetAttributes($path)) path=$path"; Log "acl=$((Get-Acl -LiteralPath $path).Sddl)" }
    catch { Failure "metadata path=$path" $_ }
}
# Open existing file, never create/truncate/delete it; release immediately.
try {
    $handle = [IO.File]::Open($file,'Open','Write','ReadWrite, Delete')
    try { Log 'existing-file write-access probe: OK (no bytes written)' } finally { $handle.Dispose() }
} catch { Failure 'existing-file write-access probe' $_ }
try {
    $prefix = $dir.TrimEnd('\') + '\'
    $procs = @(Get-CimInstance Win32_Process | Where-Object { $_.ExecutablePath -and $_.ExecutablePath.StartsWith($prefix,[StringComparison]::OrdinalIgnoreCase) })
    Log "visible processes launched from target directory=$($procs.Count)"
    foreach ($p in $procs) { Log "pid=$($p.ProcessId) exe=$($p.ExecutablePath)" }
} catch { Failure 'process snapshot' $_ }
[IO.File]::WriteAllLines($out,$lines,[Text.Encoding]::UTF8)
Write-Output $out
