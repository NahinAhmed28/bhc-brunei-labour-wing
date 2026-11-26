# Cleanup after app.zip update + dependency/setup commands
Set-Location 'F:\personal\bhc-brunei-labour-wing\platform'
$log = Join-Path (Get-Location) 'setup-log.txt'
Set-Content $log "Run started $(Get-Date)"
function Log($m) { Write-Host $m; Add-Content $log $m }
function Run($cmd) {
    Log "`n===== $cmd ====="
    $out = & cmd /c "$cmd 2>&1"
    $code = $LASTEXITCODE
    $out | ForEach-Object { Write-Host $_ }
    $out | Add-Content $log
    Log "exit code: $code"
}

Add-Type -AssemblyName Microsoft.VisualBasic
foreach ($d in 'Http','Models','Providers','Services') {
    if (Test-Path $d -PathType Container) {
        [Microsoft.VisualBasic.FileIO.FileSystem]::DeleteDirectory((Resolve-Path $d).Path, 'OnlyErrorDialogs', 'SendToRecycleBin')
        Log "Moved folder to Recycle Bin: $d"
    } else { Log "Not found (skipped): $d" }
}
foreach ($f in 'app\artisan','tests\Feature\TokenCategorySeederTest.php','tests\Feature\WorkerSeederTest.php') {
    if (Test-Path $f -PathType Leaf) {
        [Microsoft.VisualBasic.FileIO.FileSystem]::DeleteFile((Resolve-Path $f).Path, 'OnlyErrorDialogs', 'SendToRecycleBin')
        Log "Moved file to Recycle Bin: $f"
    } else { Log "Not found (skipped): $f" }
}

Run 'composer install --no-interaction'
Run 'npm install'
Run 'php artisan optimize:clear'
Run 'php artisan migrate --no-interaction'

Log "`nRun finished $(Get-Date)"
Read-Host 'All done - press Enter to close'
