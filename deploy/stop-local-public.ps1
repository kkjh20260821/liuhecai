$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
$runtime = Join-Path $root 'backend/runtime/local-public'
New-Item -ItemType File -Path (Join-Path $runtime 'stop.request') -Force | Out-Null
Write-Output 'Stop requested. The supervisor will stop only its API and proxy processes.'
