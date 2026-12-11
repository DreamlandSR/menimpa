<#
.SYNOPSIS
Mengunduh model ONNX Menimpa ke vision/models dan memverifikasi SHA-256 setiap berkas.

.DESCRIPTION
Membaca vision/models/models.toml. Berkas yang sudah valid dilewati; berkas rusak diunduh ulang.
Bila checksum hasil unduhan tidak cocok, berkas dibuang dan skrip berhenti dengan kode 2.

.PARAMETER IncludeOptional
Ikut unduh model opsional (pembanding untuk spike performa).

.PARAMETER Only
Hanya model dengan nama tertentu (lihat models.toml), mis. -Only ocr_det,lama

.PARAMETER VerifyOnly
Hanya memeriksa (menghitung SHA-256 bila perlu) tanpa mengunduh.

.EXAMPLE
./scripts/download-models.ps1
./scripts/download-models.ps1 -VerifyOnly
#>
[CmdletBinding()]
param(
    [switch]$IncludeOptional,
    [string[]]$Only = @(),
    [switch]$VerifyOnly
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest

$Root = Split-Path -Parent $PSScriptRoot
$VisionDir = Join-Path $Root 'vision'
$python = Join-Path $VisionDir '.venv/Scripts/python.exe'
if (-not (Test-Path -LiteralPath $python)) {
    throw 'vision/.venv belum ada. Jalankan ./scripts/setup.ps1 (atau: uv sync --directory vision --extra cpu).'
}

$arguments = New-Object System.Collections.Generic.List[string]
$arguments.Add('-m')
$arguments.Add('menimpa_vision.tools.download_models')
if ($IncludeOptional) { $arguments.Add('--include-optional') }
if ($VerifyOnly) { $arguments.Add('--verify-only') }
if ($Only.Count -gt 0) {
    $arguments.Add('--only')
    foreach ($name in $Only) { $arguments.Add($name) }
}

Push-Location $VisionDir
try {
    & $python @arguments
    $code = $LASTEXITCODE
}
finally {
    Pop-Location
}
exit $code
