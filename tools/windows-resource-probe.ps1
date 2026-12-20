param([Parameter(Mandatory=$true)][int]$TargetPid,[string]$OutputPath='',[string]$ErrorPath='')
$ErrorActionPreference='Stop'
try {
if(-not $OutputPath){[Console]::OutputEncoding=[System.Text.UTF8Encoding]::new($false)}
Add-Type -TypeDefinition @'
using System;
using System.Runtime.InteropServices;
public static class DfhSystemResource {
 [StructLayout(LayoutKind.Sequential)] public struct Ft { public uint low, high; public ulong Value { get { return ((ulong)high << 32) | low; } } }
 [StructLayout(LayoutKind.Sequential)] public class Mem { public uint length=(uint)Marshal.SizeOf(typeof(Mem)); public uint load; public ulong total, available, totalPage, availablePage, totalVirtual, availableVirtual, extended; }
 [DllImport("kernel32.dll",SetLastError=true)] public static extern bool GetSystemTimes(out Ft idle,out Ft kernel,out Ft user);
 [DllImport("kernel32.dll",SetLastError=true)] public static extern bool GlobalMemoryStatusEx([In,Out] Mem memory);
}
'@
$idle=[DfhSystemResource+Ft]::new();$kernel=[DfhSystemResource+Ft]::new();$user=[DfhSystemResource+Ft]::new()
if(-not [DfhSystemResource]::GetSystemTimes([ref]$idle,[ref]$kernel,[ref]$user)){throw 'System CPU counters unavailable'}
$memory=[DfhSystemResource+Mem]::new()
if(-not [DfhSystemResource]::GlobalMemoryStatusEx($memory)){throw 'System memory unavailable'}
$process=[System.Diagnostics.Process]::GetProcessById($TargetPid)
$process.Refresh()
$result=[ordered]@{
 platform='Windows';observedAt=[DateTimeOffset]::UtcNow.ToUnixTimeMilliseconds()/1000.0
 targetPid=$TargetPid;processStart=$process.StartTime.ToUniversalTime().Ticks.ToString()
 processors=[Environment]::ProcessorCount;systemTotal=([double]$kernel.Value+[double]$user.Value);systemIdle=[double]$idle.Value
 memoryTotal=[double]$memory.total;memoryFree=[double]$memory.available
 processSeconds=$process.TotalProcessorTime.TotalSeconds;residentBytes=[double]$process.WorkingSet64;threads=$process.Threads.Count
}
$json=$result|ConvertTo-Json -Compress
if($OutputPath){[System.IO.File]::WriteAllText($OutputPath,$json,[System.Text.UTF8Encoding]::new($false))}else{$json}
} catch {
    if($ErrorPath){[System.IO.File]::WriteAllText($ErrorPath,$_.Exception.Message,[System.Text.UTF8Encoding]::new($false))}else{[Console]::Error.WriteLine($_.Exception.Message)}
    exit 1
}
