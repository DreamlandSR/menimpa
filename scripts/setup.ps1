<#
.SYNOPSIS
Menyiapkan Menimpa pertama kali di Windows + Laragon.

.DESCRIPTION
Memeriksa prasyarat (PHP >= 8.3 dan ekstensinya, batas unggah php.ini, Composer, Node >= 22, uv, MySQL),
memasang dependensi (Composer, npm, uv), menyiapkan .env dan vision/.env (APP_KEY, VISION_TOKEN acak yang
sama di keduanya), membuat database bila belum ada, lalu menjalankan migrasi.
Aman dijalankan ulang: nilai yang sudah ada di .env tidak ditimpa.

.PARAMETER DirectML
Pasang onnxruntime-directml (GPU via DirectML) untuk layanan vision, bukan onnxruntime CPU.

.PARAMETER SkipInstall
Lewati composer install / npm ci / uv sync (hanya cek & konfigurasi).

.PARAMETER SkipMigrate
Lewati pembuatan database dan migrasi.

.PARAMETER SkipModels
Lewati pengunduhan model ONNX (+- 265 MB). Bisa dijalankan nanti dengan ./scripts/download-models.ps1.

.EXAMPLE
./scripts/setup.ps1
#>
[CmdletBinding()]
param(
    [switch]$DirectML,
    [switch]$SkipInstall,
    [switch]$SkipMigrate,
    [switch]$SkipModels
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Import-Module (Join-Path $PSScriptRoot 'lib/Menimpa.psm1') -Force

$Root = Split-Path -Parent $PSScriptRoot
$VisionDir = Join-Path $Root 'vision'
$EnvFile = Join-Path $Root '.env'
$VisionEnvFile = Join-Path $VisionDir '.env'

$RequiredPhpExtensions = @('mbstring', 'intl', 'pdo_mysql', 'gd', 'fileinfo', 'zip', 'curl', 'openssl')
$MinUploadBytes = 12MB

function Invoke-Checked {
    param(
        [Parameter(Mandatory)][string]$Description,
        [Parameter(Mandatory)][scriptblock]$Command
    )
    Write-Step $Description
    # Di PowerShell 5.1, keluaran stderr program native (progres composer/npm) yang dialihkan dianggap
    # error terminasi bila ErrorActionPreference=Stop. Keberhasilan dinilai dari kode keluar saja.
    $previous = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    try { & $Command }
    finally { $ErrorActionPreference = $previous }
    if ($LASTEXITCODE -ne 0) { throw "Langkah gagal (kode $LASTEXITCODE): $Description" }
}

Push-Location $Root
try {
    # ---------------------------------------------------------------- prasyarat
    Write-Step 'Memeriksa prasyarat'
    $problems = New-Object System.Collections.Generic.List[string]

    $php = Get-Command php -ErrorAction SilentlyContinue
    if (-not $php) {
        $problems.Add('PHP tidak ditemukan di PATH. Aktifkan PHP 8.3+ di Laragon (Menu > PHP > Version) lalu buka ulang terminal.')
    }
    else {
        $phpVersion = (& php -r 'echo PHP_VERSION;')
        if (Test-MinVersion -Actual $phpVersion -Minimum '8.3') { Write-Ok "PHP $phpVersion ($($php.Source))" }
        else { $problems.Add("PHP $phpVersion terlalu lama; butuh >= 8.3.") }

        $modules = @(& php -m | ForEach-Object { $_.Trim().ToLowerInvariant() })
        $missing = @($RequiredPhpExtensions | Where-Object { $modules -notcontains $_ })
        if ($missing.Count -gt 0) {
            $problems.Add("Ekstensi PHP belum aktif: $($missing -join ', '). Aktifkan di Laragon (Menu > PHP > Extensions).")
        }
        else { Write-Ok "Ekstensi PHP: $($RequiredPhpExtensions -join ', ')" }

        $iniFile = (& php -r 'echo php_ini_loaded_file();')
        if ([string]::IsNullOrEmpty($iniFile)) { $iniFile = '(php.ini tidak ditemukan)' }
        foreach ($key in @('upload_max_filesize', 'post_max_size')) {
            $raw = (& php -r "echo ini_get('$key');")
            if ((ConvertFrom-IniSize $raw) -lt $MinUploadBytes) {
                Write-Warn "$key = $raw (< 12M). Unggahan 10 MB akan gagal. Ubah di $iniFile menjadi 12M atau lebih, lalu restart Laragon."
            }
            else { Write-Ok "$key = $raw" }
        }

        $opcacheWarning = Get-PhpOpcacheWarning
        if ($opcacheWarning) { Write-Warn $opcacheWarning }
        else { Write-Ok 'OPcache aktif' }
    }

    if (Get-Command composer -ErrorAction SilentlyContinue) { Write-Ok 'Composer tersedia' }
    else { $problems.Add('Composer tidak ditemukan di PATH (tersedia di Laragon: Menu > Tools > Path > Add Laragon to Path).') }

    if (Get-Command node -ErrorAction SilentlyContinue) {
        $nodeVersion = (& node -v)
        if (Test-MinVersion -Actual $nodeVersion -Minimum '22') { Write-Ok "Node $nodeVersion" }
        else { $problems.Add("Node $nodeVersion terlalu lama; butuh >= 22.") }
    }
    else { $problems.Add('Node.js tidak ditemukan di PATH.') }

    if (Get-Command uv -ErrorAction SilentlyContinue) { Write-Ok "$(& uv --version)" }
    else { $problems.Add('uv tidak ditemukan. Pasang: powershell -ExecutionPolicy ByPass -c "irm https://astral.sh/uv/install.ps1 | iex"') }

    if ($problems.Count -gt 0) {
        foreach ($p in $problems) { Write-Fail $p }
        throw 'Prasyarat belum lengkap. Perbaiki hal di atas lalu jalankan ulang skrip ini.'
    }

    # ------------------------------------------------------------------- .env
    Write-Step 'Menyiapkan .env'
    if (-not (Test-Path -LiteralPath $EnvFile)) {
        Copy-Item (Join-Path $Root '.env.example') $EnvFile
        Write-Ok '.env dibuat dari .env.example'
    }
    else { Write-Ok '.env sudah ada (tidak ditimpa)' }

    if (-not (Test-Path -LiteralPath $VisionEnvFile)) {
        Copy-Item (Join-Path $VisionDir '.env.example') $VisionEnvFile
        Write-Ok 'vision/.env dibuat dari vision/.env.example'
    }
    else { Write-Ok 'vision/.env sudah ada (tidak ditimpa)' }

    # Laravel .env adalah sumber kebenaran VISION_TOKEN; vision/.env disamakan.
    $token = Get-DotEnvValue -Path $EnvFile -Key 'VISION_TOKEN'
    if ([string]::IsNullOrEmpty($token)) {
        $token = Get-RandomToken
        Set-DotEnvValue -Path $EnvFile -Key 'VISION_TOKEN' -Value $token
        Write-Ok 'VISION_TOKEN acak dibuat'
    }
    if ((Get-DotEnvValue -Path $VisionEnvFile -Key 'VISION_TOKEN') -ne $token) {
        Set-DotEnvValue -Path $VisionEnvFile -Key 'VISION_TOKEN' -Value $token
        Write-Ok 'VISION_TOKEN di vision/.env disamakan dengan .env'
    }
    else { Write-Ok 'VISION_TOKEN sudah sama di kedua .env' }

    $provider = 'cpu'
    if ($DirectML) { $provider = 'directml' }
    Set-DotEnvValue -Path $VisionEnvFile -Key 'VISION_PROVIDER' -Value $provider

    # ------------------------------------------------------------ dependensi
    if (-not $SkipInstall) {
        Invoke-Checked 'composer install' { composer install --no-interaction --prefer-dist }
        Invoke-Checked 'npm ci' { npm ci }
        Invoke-Checked "uv sync (vision, extra $provider)" { uv sync --directory $VisionDir --frozen --extra $provider }
    }
    else { Write-Warn 'Pemasangan dependensi dilewati (-SkipInstall)' }

    if ([string]::IsNullOrEmpty((Get-DotEnvValue -Path $EnvFile -Key 'APP_KEY'))) {
        Invoke-Checked 'php artisan key:generate' { php artisan key:generate --ansi }
    }
    else { Write-Ok 'APP_KEY sudah ada' }

    # --------------------------------------------------------------- database
    if (-not $SkipMigrate) {
        $dbHost = Get-DotEnvValue -Path $EnvFile -Key 'DB_HOST'
        $dbPort = [int](Get-DotEnvValue -Path $EnvFile -Key 'DB_PORT')
        Write-Step "Memeriksa MySQL di ${dbHost}:$dbPort"
        if (-not (Test-TcpPort -HostName $dbHost -Port $dbPort)) {
            throw "MySQL tidak menjawab di ${dbHost}:$dbPort. Nyalakan MySQL dari Laragon (Start All) lalu jalankan ulang."
        }
        Write-Ok 'MySQL menjawab'
        Invoke-Checked 'Membuat database bila belum ada' { php artisan menimpa:ensure-database }
        Invoke-Checked 'php artisan migrate' { php artisan migrate --force --ansi }
    }
    else { Write-Warn 'Database & migrasi dilewati (-SkipMigrate)' }

    # ------------------------------------------------------------------ model
    if (-not $SkipModels) {
        Write-Step 'Mengunduh & memverifikasi model ONNX (+- 265 MB, sekali saja)'
        & (Join-Path $PSScriptRoot 'download-models.ps1')
        if ($LASTEXITCODE -ne 0) {
            throw "Unduh model gagal (kode $LASTEXITCODE). Jalankan ulang ./scripts/download-models.ps1 setelah koneksi stabil."
        }
    }
    else { Write-Warn 'Unduh model dilewati (-SkipModels)' }

    Write-Host ''
    Write-Host 'Selesai. Jalankan aplikasi dengan:  ./scripts/dev.ps1' -ForegroundColor Green
}
finally {
    Pop-Location
}
