<#
.SYNOPSIS
Menyalakan seluruh layanan Menimpa untuk pengembangan/pemakaian lokal.

.DESCRIPTION
Memeriksa prasyarat dan port yang bentrok, menjalankan pembersihan berkas lama, lalu menyalakan:
  - Laravel (php artisan serve)          127.0.0.1:8000
  - Vite (npm run dev)                   127.0.0.1:5173
  - Antrean (php artisan queue:work) + antrean LaMa (queue:work --queue=refine)
  - Penjadwal (php artisan schedule:work)
  - Layanan vision (python -m menimpa_vision)  127.0.0.1:8100
Log tiap proses: storage/logs/dev-<nama>.log dan dev-<nama>.err.log.
Tekan Ctrl+C untuk berhenti; hanya proses yang dimulai skrip ini (beserta anaknya) yang dihentikan.

.PARAMETER NoVite
Jangan menyalakan Vite; pakai aset hasil `npm run build`.

.PARAMETER DirectML
Jalankan vision dengan VISION_PROVIDER=directml (butuh ./scripts/setup.ps1 -DirectML sebelumnya;
bila tidak tersedia, vision otomatis memakai CPU).

.PARAMETER UseLaragonWeb
Jangan menyalakan `php artisan serve`; pakai web server Laragon (Apache/Nginx) yang sudah berjalan.

.PARAMETER LaravelPort
Port Laravel (default 8000).

.EXAMPLE
./scripts/dev.ps1
./scripts/dev.ps1 -NoVite
#>
[CmdletBinding()]
param(
    [switch]$NoVite,
    [switch]$DirectML,
    [switch]$UseLaragonWeb,
    [ValidateRange(1, 65535)][int]$LaravelPort = 8000
)

$ErrorActionPreference = 'Stop'
Set-StrictMode -Version Latest
Import-Module (Join-Path $PSScriptRoot 'lib/Menimpa.psm1') -Force

$Root = Split-Path -Parent $PSScriptRoot
$VisionDir = Join-Path $Root 'vision'
$EnvFile = Join-Path $Root '.env'
$VisionEnvFile = Join-Path $VisionDir '.env'
$LogDir = Join-Path $Root 'storage/logs'
$VitePort = 5173
$HotFile = Join-Path $Root 'public/hot'

$Started = New-Object System.Collections.Generic.List[object]

function Start-DevProcess {
    [CmdletBinding(SupportsShouldProcess)]
    param(
        [Parameter(Mandatory)][string]$Name,
        [Parameter(Mandatory)][string]$FilePath,
        [Parameter(Mandatory)][string[]]$Arguments,
        [Parameter(Mandatory)][string]$WorkingDirectory
    )
    $out = Join-Path $LogDir "dev-$Name.log"
    $err = Join-Path $LogDir "dev-$Name.err.log"
    if (-not $PSCmdlet.ShouldProcess($Name, 'Start')) { return }
    $proc = Start-Process -FilePath $FilePath -ArgumentList $Arguments -WorkingDirectory $WorkingDirectory `
        -RedirectStandardOutput $out -RedirectStandardError $err -WindowStyle Hidden -PassThru
    # Akses Handle segera agar ExitCode tetap terbaca setelah proses berhenti (kebiasaan .NET Framework).
    $null = $proc.Handle
    $Started.Add([pscustomobject]@{ Name = $Name; Process = $proc; ErrLog = $err; OutLog = $out })
    Write-Ok "$Name dimulai (PID $($proc.Id))"
}

function Stop-AllStarted {
    [CmdletBinding(SupportsShouldProcess)]
    param()
    if ($Started.Count -eq 0) { return }
    if (-not $PSCmdlet.ShouldProcess("$($Started.Count) proses", 'Hentikan')) { return }
    Write-Step 'Menghentikan proses yang dimulai skrip ini'
    for ($i = $Started.Count - 1; $i -ge 0; $i--) {
        $item = $Started[$i]
        Stop-ProcessTree -Id $item.Process.Id
        Write-Ok "$($item.Name) dihentikan (PID $($item.Process.Id))"
    }
    $Started.Clear()
}

function Show-LogTail {
    param([Parameter(Mandatory)]$Item)
    foreach ($log in @($Item.ErrLog, $Item.OutLog)) {
        if ((Test-Path -LiteralPath $log) -and (Get-Item -LiteralPath $log).Length -gt 0) {
            Write-Host "    --- $log (20 baris terakhir) ---" -ForegroundColor DarkGray
            Get-Content -LiteralPath $log -Tail 20 | ForEach-Object { Write-Host "    $_" -ForegroundColor DarkGray }
        }
    }
}

function Get-ExitedProcess {
    foreach ($item in $Started) {
        if ($item.Process.HasExited) { return $item }
    }
    return $null
}

function Wait-HttpOk {
    param(
        [Parameter(Mandatory)][string]$Name,
        [Parameter(Mandatory)][string]$Url,
        [int]$TimeoutSeconds = 60
    )
    $deadline = (Get-Date).AddSeconds($TimeoutSeconds)
    while ((Get-Date) -lt $deadline) {
        $exited = Get-ExitedProcess
        if ($exited) {
            Write-Fail "$($exited.Name) berhenti saat menyala (kode $($exited.Process.ExitCode))."
            Show-LogTail $exited
            throw "$($exited.Name) gagal menyala."
        }
        try {
            $res = Invoke-WebRequest -Uri $Url -UseBasicParsing -TimeoutSec 3
            if ($res.StatusCode -eq 200) { Write-Ok "$Name siap: $Url"; return }
        }
        catch {
            Start-Sleep -Milliseconds 500
        }
    }
    throw "$Name tidak siap dalam $TimeoutSeconds detik ($Url)."
}

Push-Location $Root
try {
    # ---------------------------------------------------------------- prasyarat
    Write-Step 'Memeriksa prasyarat'
    $missing = New-Object System.Collections.Generic.List[string]
    if (-not (Test-Path -LiteralPath $EnvFile)) { $missing.Add('.env') }
    if (-not (Test-Path -LiteralPath $VisionEnvFile)) { $missing.Add('vision/.env') }
    if (-not (Test-Path -LiteralPath (Join-Path $Root 'vendor/autoload.php'))) { $missing.Add('vendor/ (composer install)') }
    if (-not $NoVite -and -not (Test-Path -LiteralPath (Join-Path $Root 'node_modules'))) { $missing.Add('node_modules/ (npm ci)') }
    $visionPython = Join-Path $VisionDir '.venv/Scripts/python.exe'
    if (-not (Test-Path -LiteralPath $visionPython)) { $missing.Add('vision/.venv (uv sync)') }
    if ($NoVite -and -not (Test-Path -LiteralPath (Join-Path $Root 'public/build/manifest.json'))) {
        $missing.Add('public/build (npm run build), dibutuhkan oleh -NoVite')
    }
    if ($missing.Count -gt 0) {
        foreach ($m in $missing) { Write-Fail "Belum ada: $m" }
        throw 'Jalankan ./scripts/setup.ps1 terlebih dahulu.'
    }
    foreach ($cmd in @('php', 'npm')) {
        if (-not (Get-Command $cmd -ErrorAction SilentlyContinue)) { throw "$cmd tidak ditemukan di PATH." }
    }

    $token = Get-DotEnvValue -Path $EnvFile -Key 'VISION_TOKEN'
    if ([string]::IsNullOrEmpty($token) -or $token -ne (Get-DotEnvValue -Path $VisionEnvFile -Key 'VISION_TOKEN')) {
        throw 'VISION_TOKEN kosong atau berbeda antara .env dan vision/.env. Jalankan ./scripts/setup.ps1.'
    }
    Write-Ok 'Berkas lingkungan & dependensi lengkap'

    # Cek cepat model (memakai cache verifikasi; hanya menghitung SHA-256 untuk berkas yang berubah).
    & $visionPython -m menimpa_vision.tools.download_models --verify-only --models-dir (Join-Path $VisionDir 'models') | Out-Null
    if ($LASTEXITCODE -eq 0) { Write-Ok 'Model ONNX lengkap & terverifikasi' }
    else { Write-Warn 'Model ONNX belum lengkap/valid; fitur AI akan gagal. Jalankan ./scripts/download-models.ps1' }

    $visionPort = [int](Get-DotEnvValue -Path $VisionEnvFile -Key 'VISION_PORT')
    if ($visionPort -eq 0) { $visionPort = 8100 }

    $allowLan = (Get-DotEnvValue -Path $EnvFile -Key 'MENIMPA_ALLOW_LAN') -eq 'true'
    $webHost = '127.0.0.1'
    if ($allowLan) {
        $webHost = '0.0.0.0'
        Write-Warn 'MENIMPA_ALLOW_LAN=true: Laravel & Vite bisa diakses dari jaringan lokal. Layanan vision tetap hanya 127.0.0.1.'
    }

    # ------------------------------------------------------------- cek port
    Write-Step 'Memeriksa port'
    $ports = New-Object System.Collections.Generic.List[int]
    if (-not $UseLaragonWeb) { $ports.Add($LaravelPort) }
    if (-not $NoVite) { $ports.Add($VitePort) }
    $ports.Add($visionPort)
    $conflicts = @($ports | ForEach-Object { Get-PortOwner -Port $_ })
    if ($conflicts.Count -gt 0) {
        foreach ($c in $conflicts) { Write-Fail "Port $($c.Port) dipakai oleh $($c.Name) (PID $($c.Pid))" }
        throw 'Port bentrok. Hentikan proses di atas atau ubah port, lalu jalankan ulang. Skrip ini tidak menghentikan proses lain.'
    }
    Write-Ok "Port bebas: $($ports -join ', ')"

    # Vite yang dihentikan paksa meninggalkan public/hot: halaman kosong & Inertia mencoba SSR ke Vite.
    if (Remove-StaleViteHotFile -Path $HotFile -VitePort $VitePort) { Write-Ok 'Berkas public/hot usang dihapus' }

    $opcacheWarning = Get-PhpOpcacheWarning
    if ($opcacheWarning) { Write-Warn $opcacheWarning }

    $dbHost = Get-DotEnvValue -Path $EnvFile -Key 'DB_HOST'
    $dbPort = [int](Get-DotEnvValue -Path $EnvFile -Key 'DB_PORT')
    if ((Get-DotEnvValue -Path $EnvFile -Key 'DB_CONNECTION') -in @('mysql', 'mariadb')) {
        if (-not (Test-TcpPort -HostName $dbHost -Port $dbPort)) {
            throw "MySQL tidak menjawab di ${dbHost}:$dbPort. Nyalakan MySQL dari Laragon."
        }
        Write-Ok "MySQL menjawab di ${dbHost}:$dbPort"
    }

    # ------------------------------------------------------- pembersihan awal
    $artisanList = (& php artisan list --raw 2>$null) -join "`n"
    if ($artisanList -match '(?m)^menimpa:prune\b') {
        Write-Step 'Membersihkan berkas sesi kedaluwarsa'
        & php artisan menimpa:prune
        if ($LASTEXITCODE -ne 0) { Write-Warn 'menimpa:prune gagal; lanjut menyalakan layanan.' }
    }
    if ($artisanList -match '(?m)^menimpa:fonts-sync\b') {
        Write-Step 'Menyinkronkan pustaka font'
        & php artisan menimpa:fonts-sync
        if ($LASTEXITCODE -ne 0) { Write-Warn 'menimpa:fonts-sync gagal; pemilih font mungkin kosong.' }
    }

    # --------------------------------------------------------------- nyalakan
    Write-Step 'Menyalakan layanan'
    if (-not (Test-Path -LiteralPath $LogDir)) { New-Item -ItemType Directory -Path $LogDir | Out-Null }
    $php = (Get-Command php).Source

    $previousProvider = $env:VISION_PROVIDER
    $previousConcurrency = $env:VISION_MAX_CONCURRENCY
    if ($DirectML) { $env:VISION_PROVIDER = 'directml' }
    # LaMa (antrean refine) berjalan bersamaan dengan deteksi/hapus cepat: vision butuh >= 2 slot.
    $configured = Get-DotEnvValue -Path $VisionEnvFile -Key 'VISION_MAX_CONCURRENCY'
    $concurrency = Resolve-VisionConcurrency -Value $configured
    if ("$concurrency" -ne "$configured" -and -not [string]::IsNullOrEmpty($configured)) {
        Write-Warn "VISION_MAX_CONCURRENCY=$configured di vision/.env terlalu kecil; dipakai $concurrency."
    }
    $env:VISION_MAX_CONCURRENCY = "$concurrency"
    try {
        Start-DevProcess -Name 'vision' -FilePath $visionPython -Arguments @('-m', 'menimpa_vision') -WorkingDirectory $VisionDir
    }
    finally {
        $env:VISION_PROVIDER = $previousProvider
        $env:VISION_MAX_CONCURRENCY = $previousConcurrency
    }

    if (-not $UseLaragonWeb) {
        Start-DevProcess -Name 'laravel' -FilePath $php -WorkingDirectory $Root `
            -Arguments @('artisan', 'serve', "--host=$webHost", "--port=$LaravelPort", '--no-reload')
    }
    Start-DevProcess -Name 'queue' -FilePath $php -WorkingDirectory $Root `
        -Arguments @('artisan', 'queue:work', '--sleep=1', '--tries=2', '--timeout=120')
    # Worker kedua khusus LaMa (run refine, T-16) agar tahap lambat tidak menahan antrean utama.
    Start-DevProcess -Name 'queue-refine' -FilePath $php -WorkingDirectory $Root `
        -Arguments @('artisan', 'queue:work', '--queue=refine', '--sleep=1', '--tries=2', '--timeout=120')
    Start-DevProcess -Name 'scheduler' -FilePath $php -WorkingDirectory $Root -Arguments @('artisan', 'schedule:work')
    if (-not $NoVite) {
        $viteArgs = @('/d', '/c', 'npm', 'run', 'dev')
        if ($allowLan) { $viteArgs += @('--', '--host', '0.0.0.0') }
        Start-DevProcess -Name 'vite' -FilePath $env:ComSpec -Arguments $viteArgs -WorkingDirectory $Root
    }

    # ----------------------------------------------------------- tunggu siap
    Write-Step 'Menunggu layanan siap'
    Wait-HttpOk -Name 'Vision' -Url "http://127.0.0.1:$visionPort/health"
    $appUrl = Get-DotEnvValue -Path $EnvFile -Key 'APP_URL'
    if (-not $UseLaragonWeb) {
        $appUrl = "http://127.0.0.1:$LaravelPort"
        Wait-HttpOk -Name 'Laravel' -Url "$appUrl/up"
    }
    if (-not $NoVite) {
        Wait-HttpOk -Name 'Vite' -Url "http://127.0.0.1:$VitePort/@vite/client"
    }

    Write-Host ''
    Write-Host "Menimpa siap di $appUrl" -ForegroundColor Green
    Write-Host "Log: $LogDir\dev-*.log   |   Tekan Ctrl+C untuk berhenti." -ForegroundColor Green

    while ($true) {
        $exited = Get-ExitedProcess
        if ($exited) {
            Write-Fail "$($exited.Name) berhenti tak terduga (kode $($exited.Process.ExitCode))."
            Show-LogTail $exited
            break
        }
        Start-Sleep -Seconds 1
    }
}
finally {
    Stop-AllStarted
    if (-not $NoVite) { [void](Remove-StaleViteHotFile -Path $HotFile -VitePort $VitePort) }
    Pop-Location
}
