@{
    Severity     = @('Error', 'Warning')
    ExcludeRules = @(
        # Skrip interaktif untuk manusia: keluaran berwarna lewat Write-Host memang disengaja.
        'PSAvoidUsingWriteHost'
    )
}
