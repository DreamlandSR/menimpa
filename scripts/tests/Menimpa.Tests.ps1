# Pester 5. Jalankan: Invoke-Pester scripts/tests
BeforeAll {
    Import-Module (Join-Path $PSScriptRoot '../lib/Menimpa.psm1') -Force
}

Describe 'Get-DotEnvValue / Set-DotEnvValue' {
    BeforeEach {
        $script:envFile = Join-Path $TestDrive '.env'
        [System.IO.File]::WriteAllText($envFile, "APP_NAME=Menimpa`nVISION_TOKEN=`nDB_PASSWORD=""rahasia ada spasi""`n")
    }

    It 'membaca nilai, termasuk yang berkutip dan yang kosong' {
        Get-DotEnvValue -Path $envFile -Key 'APP_NAME' | Should -Be 'Menimpa'
        Get-DotEnvValue -Path $envFile -Key 'DB_PASSWORD' | Should -Be 'rahasia ada spasi'
        Get-DotEnvValue -Path $envFile -Key 'VISION_TOKEN' | Should -Be ''
        Get-DotEnvValue -Path $envFile -Key 'TIDAK_ADA' | Should -BeNullOrEmpty
    }

    It 'mengganti nilai yang ada tanpa menyentuh baris lain' {
        Set-DotEnvValue -Path $envFile -Key 'VISION_TOKEN' -Value 'abc123'
        $text = [System.IO.File]::ReadAllText($envFile)
        $text | Should -Be "APP_NAME=Menimpa`nVISION_TOKEN=abc123`nDB_PASSWORD=""rahasia ada spasi""`n"
    }

    It 'tidak salah mengganti kunci yang hanya berawalan sama' {
        [System.IO.File]::WriteAllText($envFile, "VISION_TOKEN_OLD=x`nVISION_TOKEN=`n")
        Set-DotEnvValue -Path $envFile -Key 'VISION_TOKEN' -Value 'baru'
        Get-DotEnvValue -Path $envFile -Key 'VISION_TOKEN_OLD' | Should -Be 'x'
        Get-DotEnvValue -Path $envFile -Key 'VISION_TOKEN' | Should -Be 'baru'
    }

    It 'menambah kunci baru di akhir berkas' {
        Set-DotEnvValue -Path $envFile -Key 'BARU' -Value '1'
        Get-DotEnvValue -Path $envFile -Key 'BARU' | Should -Be '1'
    }

    It 'mempertahankan CRLF dan menulis tanpa BOM' {
        [System.IO.File]::WriteAllText($envFile, "A=1`r`nB=2`r`n")
        Set-DotEnvValue -Path $envFile -Key 'B' -Value '3'
        Set-DotEnvValue -Path $envFile -Key 'C' -Value '4'
        $bytes = [System.IO.File]::ReadAllBytes($envFile)
        $bytes[0] | Should -Not -Be 0xEF
        [System.IO.File]::ReadAllText($envFile) | Should -Be "A=1`r`nB=3`r`nC=4`r`n"
    }

    It 'memperlakukan nilai dengan karakter regex secara harfiah' {
        Set-DotEnvValue -Path $envFile -Key 'APP_NAME' -Value 'a$1\b'
        Get-DotEnvValue -Path $envFile -Key 'APP_NAME' | Should -Be 'a$1\b'
    }
}

Describe 'Get-RandomToken' {
    It 'menghasilkan 64 karakter heksadesimal yang berbeda tiap panggilan' {
        $a = Get-RandomToken
        $b = Get-RandomToken
        $a | Should -Match '^[0-9a-f]{64}$'
        $a | Should -Not -Be $b
    }
}

Describe 'ConvertFrom-IniSize' {
    It 'mengonversi <Value> menjadi <Expected>' -ForEach @(
        @{ Value = '12M'; Expected = 12MB }
        @{ Value = '2m'; Expected = 2MB }
        @{ Value = '512K'; Expected = 512KB }
        @{ Value = '1G'; Expected = 1GB }
        @{ Value = '8388608'; Expected = 8388608 }
        @{ Value = '0'; Expected = [long]::MaxValue }
        @{ Value = '-1'; Expected = [long]::MaxValue }
    ) {
        ConvertFrom-IniSize $Value | Should -Be $Expected
    }

    It 'menolak nilai yang tidak dikenali' {
        { ConvertFrom-IniSize 'dua belas' } | Should -Throw
    }
}

Describe 'Test-MinVersion' {
    It '<Actual> >= <Minimum> adalah <Expected>' -ForEach @(
        @{ Actual = '8.4.3'; Minimum = '8.3'; Expected = $true }
        @{ Actual = '8.3.0'; Minimum = '8.3'; Expected = $true }
        @{ Actual = '8.2.27'; Minimum = '8.3'; Expected = $false }
        @{ Actual = 'v24.10.0'; Minimum = '22'; Expected = $true }
        @{ Actual = 'v18.20.1'; Minimum = '22'; Expected = $false }
        @{ Actual = ''; Minimum = '22'; Expected = $false }
    ) {
        Test-MinVersion -Actual $Actual -Minimum $Minimum | Should -Be $Expected
    }
}

Describe 'Test-TcpPort / Get-PortOwner' {
    It 'mendeteksi port yang sedang LISTEN dan pemiliknya' {
        $listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
        $listener.Start()
        try {
            $port = $listener.LocalEndpoint.Port
            Test-TcpPort -Port $port | Should -BeTrue
            if (Get-Command Get-NetTCPConnection -ErrorAction SilentlyContinue) {
                $owner = @(Get-PortOwner -Port $port)
                $owner.Count | Should -BeGreaterThan 0
                $owner[0].Pid | Should -Be $PID
            }
        }
        finally { $listener.Stop() }
    }

    It 'mengembalikan false untuk port yang tertutup' {
        $listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
        $listener.Start()
        $port = $listener.LocalEndpoint.Port
        $listener.Stop()
        Test-TcpPort -Port $port -TimeoutMs 500 | Should -BeFalse
    }
}

Describe 'Remove-StaleViteHotFile' {
    BeforeEach {
        $hot = Join-Path $TestDrive 'hot'
        Set-Content -LiteralPath $hot -Value 'http://127.0.0.1:5173' -NoNewline
    }

    It 'menghapus berkas hot bila port Vite tertutup' {
        $listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
        $listener.Start(); $port = $listener.LocalEndpoint.Port; $listener.Stop()

        Remove-StaleViteHotFile -Path $hot -VitePort $port | Should -BeTrue
        Test-Path -LiteralPath $hot | Should -BeFalse
    }

    It 'membiarkan berkas hot bila Vite sedang berjalan' {
        $listener = New-Object System.Net.Sockets.TcpListener([System.Net.IPAddress]::Loopback, 0)
        $listener.Start()
        try {
            Remove-StaleViteHotFile -Path $hot -VitePort $listener.LocalEndpoint.Port | Should -BeFalse
            Test-Path -LiteralPath $hot | Should -BeTrue
        }
        finally { $listener.Stop() }
    }

    It 'tidak melakukan apa-apa bila berkas tidak ada' {
        Remove-StaleViteHotFile -Path (Join-Path $TestDrive 'tidak-ada') -VitePort 1 | Should -BeFalse
    }
}

Describe 'Resolve-VisionConcurrency' {
    It '<Value> menjadi <Expected>' -ForEach @(
        @{ Value = ''; Expected = 2 }
        @{ Value = '1'; Expected = 2 }
        @{ Value = '0'; Expected = 2 }
        @{ Value = 'dua'; Expected = 2 }
        @{ Value = '2'; Expected = 2 }
        @{ Value = '4'; Expected = 4 }
    ) {
        Resolve-VisionConcurrency -Value $Value | Should -Be $Expected
    }
}

Describe 'Get-PhpOpcacheWarning' {
    It 'mengembalikan string atau null tanpa galat' {
        if (-not (Get-Command php -ErrorAction SilentlyContinue)) { Set-ItResult -Skipped -Because 'php tidak ada di PATH' }
        $result = Get-PhpOpcacheWarning
        ($null -eq $result -or $result -match 'OPcache') | Should -BeTrue
    }
}

