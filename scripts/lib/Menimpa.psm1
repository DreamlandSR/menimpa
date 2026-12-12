# Fungsi bantu bersama untuk scripts/setup.ps1 dan scripts/dev.ps1.
# Kompatibel Windows PowerShell 5.1 dan PowerShell 7. Berkas ini sengaja ASCII saja
# karena PowerShell 5.1 membaca skrip tanpa BOM sebagai ANSI.

Set-StrictMode -Version Latest

$script:Utf8NoBom = New-Object System.Text.UTF8Encoding($false)

function Write-Step {
    param([Parameter(Mandatory)][string]$Message)
    Write-Host "==> $Message" -ForegroundColor Cyan
}

function Write-Ok {
    param([Parameter(Mandatory)][string]$Message)
    Write-Host "    [ok] $Message" -ForegroundColor Green
}

function Write-Warn {
    param([Parameter(Mandatory)][string]$Message)
    Write-Host "    [peringatan] $Message" -ForegroundColor Yellow
}

function Write-Fail {
    param([Parameter(Mandatory)][string]$Message)
    Write-Host "    [gagal] $Message" -ForegroundColor Red
}

function Get-DotEnvValue {
    <#
    .SYNOPSIS
    Membaca nilai KEY dari berkas .env. Mengembalikan $null bila kunci tidak ada.
    Tanda kutip pembungkus ("..." atau '...') dibuang.
    #>
    [CmdletBinding()]
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][string]$Key
    )
    if (-not (Test-Path -LiteralPath $Path)) { return $null }
    $pattern = '^\s*' + [regex]::Escape($Key) + '\s*=(.*)$'
    foreach ($line in [System.IO.File]::ReadAllLines($Path, $script:Utf8NoBom)) {
        $m = [regex]::Match($line, $pattern)
        if ($m.Success) {
            $value = $m.Groups[1].Value.Trim()
            if ($value.Length -ge 2 -and (($value[0] -eq '"' -and $value[-1] -eq '"') -or ($value[0] -eq "'" -and $value[-1] -eq "'"))) {
                $value = $value.Substring(1, $value.Length - 2)
            }
            return $value
        }
    }
    return $null
}

function Set-DotEnvValue {
    <#
    .SYNOPSIS
    Menulis KEY=Value ke berkas .env (mengganti baris yang ada atau menambah di akhir).
    Menjaga akhir baris yang dipakai berkas dan menulis UTF-8 tanpa BOM.
    #>
    [CmdletBinding(SupportsShouldProcess)]
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][string]$Key,
        [Parameter(Mandatory)][AllowEmptyString()][string]$Value
    )
    $text = ''
    if (Test-Path -LiteralPath $Path) { $text = [System.IO.File]::ReadAllText($Path, $script:Utf8NoBom) }
    $newline = "`n"
    if ($text.Contains("`r`n")) { $newline = "`r`n" }

    $pattern = '(?m)^[ \t]*' + [regex]::Escape($Key) + '[ \t]*=.*?(?=\r?$)'
    $replacement = "$Key=$Value"
    $regex = New-Object System.Text.RegularExpressions.Regex($pattern)
    if ($regex.IsMatch($text)) {
        # "$" digandakan agar nilai diperlakukan harfiah, bukan sebagai referensi grup regex.
        $text = $regex.Replace($text, $replacement.Replace('$', '$$'), 1)
    }
    else {
        if ($text.Length -gt 0 -and -not $text.EndsWith("`n")) { $text += $newline }
        $text += $replacement + $newline
    }
    if ($PSCmdlet.ShouldProcess($Path, "Set $Key")) {
        [System.IO.File]::WriteAllText($Path, $text, $script:Utf8NoBom)
    }
}

function Get-RandomToken {
    <#
    .SYNOPSIS
    Token acak kriptografis berbentuk heksadesimal (default 32 byte = 64 karakter).
    #>
    [CmdletBinding()]
    [OutputType([string])]
    param([ValidateRange(16, 128)][int]$Bytes = 32)
    $buffer = New-Object byte[] $Bytes
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    try { $rng.GetBytes($buffer) } finally { $rng.Dispose() }
    return (($buffer | ForEach-Object { $_.ToString('x2') }) -join '')
}

function ConvertFrom-IniSize {
    <#
    .SYNOPSIS
    Mengubah nilai ukuran php.ini ("12M", "1G", "512K", "8388608") menjadi byte.
    Nilai 0 atau -1 (tanpa batas) dikembalikan sebagai [long]::MaxValue.
    #>
    [CmdletBinding()]
    [OutputType([long])]
    param([Parameter(Mandatory)][string]$Value)
    $v = $Value.Trim()
    if ($v -eq '' ) { return [long]0 }
    if ($v -eq '0' -or $v -eq '-1') { return [long]::MaxValue }
    $m = [regex]::Match($v, '^(\d+)\s*([KkMmGg]?)$')
    if (-not $m.Success) { throw "Nilai ukuran php.ini tidak dikenali: '$Value'" }
    $n = [long]$m.Groups[1].Value
    switch ($m.Groups[2].Value.ToUpperInvariant()) {
        'K' { return $n * 1KB }
        'M' { return $n * 1MB }
        'G' { return $n * 1GB }
        default { return $n }
    }
}

function Test-MinVersion {
    <#
    .SYNOPSIS
    True bila versi (mis. "v22.13.1", "8.4.3") >= minimum.
    #>
    [CmdletBinding()]
    [OutputType([bool])]
    param(
        [Parameter(Mandatory)][AllowEmptyString()][string]$Actual,
        [Parameter(Mandatory)][string]$Minimum
    )
    $m = [regex]::Match($Actual, '(\d+)(\.\d+){0,3}')
    if (-not $m.Success) { return $false }
    return ([version](Expand-VersionString $m.Value)) -ge ([version](Expand-VersionString $Minimum))
}

function Expand-VersionString {
    param([Parameter(Mandatory)][string]$Value)
    $parts = @($Value.Split('.'))
    while ($parts.Count -lt 2) { $parts += '0' }
    return ($parts -join '.')
}

function Test-TcpPort {
    <#
    .SYNOPSIS
    True bila ada yang menerima koneksi TCP di host:port dalam batas waktu.
    #>
    [CmdletBinding()]
    [OutputType([bool])]
    param(
        [string]$HostName = '127.0.0.1',
        [Parameter(Mandatory)][int]$Port,
        [int]$TimeoutMs = 1500
    )
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $task = $client.ConnectAsync($HostName, $Port)
        if (-not $task.Wait($TimeoutMs)) { return $false }
        return $client.Connected
    }
    catch { return $false }
    finally { $client.Dispose() }
}

function Get-PortOwner {
    <#
    .SYNOPSIS
    Proses yang sedang LISTEN di port tertentu (semua alamat). Kosong bila port bebas.
    #>
    [CmdletBinding()]
    param([Parameter(Mandatory)][int]$Port)
    $conns = @(Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue)
    foreach ($pid_ in ($conns | Select-Object -ExpandProperty OwningProcess -Unique)) {
        $proc = Get-Process -Id $pid_ -ErrorAction SilentlyContinue
        $name = '(tidak diketahui)'
        if ($proc) { $name = $proc.ProcessName }
        [pscustomobject]@{ Port = $Port; Pid = [int]$pid_; Name = $name }
    }
}

function Stop-ProcessTree {
    <#
    .SYNOPSIS
    Menghentikan SATU proses yang dimulai skrip ini beserta proses anaknya (taskkill /T).
    Dipakai karena `php artisan serve`, `npm` dan `uv` menjalankan proses anak.
    #>
    [CmdletBinding(SupportsShouldProcess)]
    param([Parameter(Mandatory)][int]$Id)
    if (-not (Get-Process -Id $Id -ErrorAction SilentlyContinue)) { return }
    if ($PSCmdlet.ShouldProcess("PID $Id", 'Hentikan beserta proses anak')) {
        & taskkill.exe /PID $Id /T /F 2>&1 | Out-Null
    }
}

function Remove-StaleViteHotFile {
    <#
    .SYNOPSIS
    Menghapus public/hot sisa Vite yang berhenti paksa. Selama berkas ini ada, Laravel memuat aset dari
    server Vite; bila Vite mati, halaman tampil kosong dan Inertia mencoba SSR ke port yang tertutup.
    Hanya dihapus bila tidak ada proses yang LISTEN di port Vite. Mengembalikan $true bila dihapus.
    #>
    [CmdletBinding(SupportsShouldProcess)]
    [OutputType([bool])]
    param(
        [Parameter(Mandatory)][string]$Path,
        [Parameter(Mandatory)][int]$VitePort
    )
    if (-not (Test-Path -LiteralPath $Path -PathType Leaf)) { return $false }
    if (Test-TcpPort -Port $VitePort -TimeoutMs 300) { return $false }
    if ($PSCmdlet.ShouldProcess($Path, 'Hapus berkas hot Vite yang usang')) {
        Remove-Item -LiteralPath $Path -Force
        return $true
    }
    return $false
}

function Get-PhpOpcacheWarning {
    <#
    .SYNOPSIS
    Pesan peringatan bila OPcache tidak aktif (tanpa OPcache setiap permintaan Laravel mengompilasi ulang
    semua berkas PHP: unggah -> editor bisa 3x lebih lambat). $null bila aktif.
    #>
    [CmdletBinding()]
    [OutputType([string])]
    param([string]$PhpExe = 'php')
    $state = (& $PhpExe -r "echo extension_loaded('Zend OPcache') ? (ini_get('opcache.enable') ? 'on' : 'disabled') : 'missing';" 2>$null)
    if ($state -eq 'on') { return $null }
    $ini = (& $PhpExe -r 'echo php_ini_loaded_file();' 2>$null)
    if ([string]::IsNullOrEmpty($ini)) { $ini = 'php.ini' }
    return "OPcache PHP tidak aktif ($state). Menimpa jauh lebih lambat tanpanya. Di $ini set 'zend_extension=opcache' dan 'opcache.enable=1' (Laragon: Menu > PHP > Extensions > opcache), lalu restart Laragon."
}

function Resolve-VisionConcurrency {
    <#
    .SYNOPSIS
    Nilai VISION_MAX_CONCURRENCY yang dipakai dev.ps1: minimal 2 agar LaMa (antrean refine) tidak membuat
    deteksi/hapus cepat menunggu (T-16). Nilai kosong/tidak valid -> 2; nilai >= 2 dipertahankan.
    #>
    [CmdletBinding()]
    [OutputType([int])]
    param([AllowEmptyString()][AllowNull()][string]$Value)
    $parsed = 0
    if ([int]::TryParse("$Value", [ref]$parsed) -and $parsed -ge 2) { return $parsed }
    return 2
}

Export-ModuleMember -Function Write-Step, Write-Ok, Write-Warn, Write-Fail, Get-DotEnvValue, Set-DotEnvValue,
    Get-RandomToken, ConvertFrom-IniSize, Test-MinVersion, Test-TcpPort, Get-PortOwner, Stop-ProcessTree,
    Remove-StaleViteHotFile, Get-PhpOpcacheWarning, Resolve-VisionConcurrency
