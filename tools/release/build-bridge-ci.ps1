# Build the WeChat decrypt bridge (Nuitka one-file EXE) and publish it into the
# desktop resources. This is the same command the release-bridge workflow runs,
# so a local release and a CI release produce the same artifacts.
#
#   pwsh -File tools/release/build-bridge-ci.ps1 -Version 0.2.1
#
# The build needs Windows, Python 3.12 and the Nuitka toolchain:
#   python -m pip install nuitka ordered-set pycryptodome zstandard
param(
    [string]$Version = 'local',
    [string]$Python = 'python',
    [switch]$Check
)

$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
Push-Location $root
try {
    if ($Check) {
        & $Python tools/build-bridge.py --check --publish
        exit $LASTEXITCODE
    }
    & $Python tools/build-bridge.py --version $Version --publish
    if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }
    & $Python tools/build-bridge.py --check --publish
    exit $LASTEXITCODE
} finally {
    Pop-Location
}