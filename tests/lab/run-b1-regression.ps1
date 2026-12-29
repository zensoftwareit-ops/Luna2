param([Parameter(Mandatory)][string]$MariaDbBin, [string]$Php = 'php', [string]$BaselineArchive, [string]$ScreenshotDirectory)
$ErrorActionPreference = 'Stop'
if (!$IsWindows) { throw 'Use PowerShell 7 on the Windows lab host.' }
$bin = (Resolve-Path -LiteralPath $MariaDbBin).Path
$phpPath = (Get-Command $Php -CommandType Application).Source
$ext = Join-Path (Split-Path $phpPath) ext
if (Get-NetTCPConnection -LocalPort 33329,38029,38030,38032,38034,38035 -State Listen -ErrorAction SilentlyContinue) { throw 'A lab port is already in use.' }
$nonce = [guid]::NewGuid().ToString('N').Substring(0,24)
$temp = Join-Path ([IO.Path]::GetTempPath()) "luna-b1-$nonce"
New-Item -ItemType Directory -Path $temp | Out-Null
New-Item -ItemType File -Path (Join-Path $temp ".luna-b1-$nonce") | Out-Null
$data = Join-Path $temp $nonce
& (Join-Path $bin 'mariadb-install-db.exe') "--datadir=$data" --port=33329
if ($LASTEXITCODE) { throw 'MariaDB bootstrap failed.' }
$server = Start-Process -FilePath (Join-Path $bin 'mariadbd.exe') -ArgumentList @('--no-defaults',"--datadir=""$data""",'--port=33329','--bind-address=127.0.0.1') -WindowStyle Hidden -PassThru
try {
    $ready = $false
    for ($i=0; $i -lt 40 -and !$server.HasExited; $i++) {
        $listener = Get-NetTCPConnection -LocalAddress 127.0.0.1 -LocalPort 33329 -State Listen -ErrorAction SilentlyContinue
        if ($listener -and @($listener.OwningProcess) -contains $server.Id) { $ready=$true; break }
        Start-Sleep -Milliseconds 250
    }
    if (!$ready -or $server.HasExited) { throw 'The spawned database did not open the lab port.' }
    & $phpPath -n -d "extension_dir=$ext" -d extension=pdo_mysql -d extension=mbstring (Join-Path $PSScriptRoot 'b1-regression.php') $temp $nonce
    if ($LASTEXITCODE -ne 0) { throw 'B1 regression failed.' }
    & $phpPath -n -d "extension_dir=$ext" -d extension=pdo_mysql -d extension=mbstring (Join-Path $PSScriptRoot 'b1-recovery.php') $temp $nonce $bin
    if ($LASTEXITCODE -ne 0) { throw 'B1 recovery regression failed.' }
    $app = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
    $clone = Join-Path $temp 'web'
    New-Item -ItemType Directory -Path $clone | Out-Null
    foreach ($directory in 'app','bootstrap','config','public','views','vendor') {
        Copy-Item -LiteralPath (Join-Path $app $directory) -Destination $clone -Recurse
    }
    New-Item -ItemType Directory -Path (Join-Path $clone 'storage/imports'),(Join-Path $clone 'storage/sessions') -Force | Out-Null
    if ($BaselineArchive) {
        $baseline = (Resolve-Path -LiteralPath $BaselineArchive).Path
        $hash = (Get-FileHash -LiteralPath $baseline).Hash
        if ($hash -ne '3EDBAE4A4507923BBC1E8C045047F4BF1B4B98117A1E8627FDA0737AAC282684') { throw 'Unexpected B2 baseline archive.' }
        Expand-Archive -LiteralPath $baseline -DestinationPath (Join-Path $temp 'baseline-b2')
        $env:LUNA_B3_BROWSER_RUNNER = Join-Path $PSScriptRoot 'b3-browser.cjs'
        if ($ScreenshotDirectory) { $env:LUNA_B3_SCREENSHOTS = (New-Item -ItemType Directory -Force -Path $ScreenshotDirectory).FullName }
    }
    & $phpPath -n -d "extension_dir=$ext" -d extension=pdo_mysql -d extension=mbstring -d extension=zip (Join-Path $PSScriptRoot 'b1-acl.php') $temp $nonce
    if ($LASTEXITCODE -ne 0) { throw 'B1 ACL regression failed.' }
    & $phpPath -n -d "extension_dir=$ext" -d extension=pdo_mysql -d extension=mbstring (Join-Path $PSScriptRoot 'b2-regression.php') $temp $nonce
    if ($LASTEXITCODE -ne 0) { throw 'B2 autonomy regression failed.' }
    $datevRuntime = @('-n','-d',"extension_dir=$ext",'-d','extension=pdo_mysql','-d','extension=mbstring','-d','extension=zip','-d','extension=gd')
    & $phpPath @datevRuntime (Join-Path $PSScriptRoot 'datev/reader.php') $app $temp
    if ($LASTEXITCODE -ne 0) { throw 'B1 DATEV readers failed.' }
    & $phpPath @datevRuntime (Join-Path $PSScriptRoot 'datev/integration.php') $temp $nonce
    if ($LASTEXITCODE -ne 0) { throw 'B1 DATEV ingestion failed.' }
} finally {
    if (!$server.HasExited) {
        & (Join-Path $bin 'mariadb-admin.exe') --no-defaults --host=127.0.0.1 --port=33329 --user=root --skip-password shutdown 2>$null
        if (!$server.WaitForExit(5000)) { $server.Kill() }
    }
}
