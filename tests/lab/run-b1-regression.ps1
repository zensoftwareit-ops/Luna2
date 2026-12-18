param([Parameter(Mandatory)][string]$MariaDbBin, [string]$Php = 'php')
$ErrorActionPreference = 'Stop'
if (!$IsWindows) { throw 'Use PowerShell 7 on the Windows lab host.' }
$bin = (Resolve-Path -LiteralPath $MariaDbBin).Path
$phpPath = (Get-Command $Php -CommandType Application).Source
$ext = Join-Path (Split-Path $phpPath) ext
if (Get-NetTCPConnection -LocalPort 33329,38029,38030 -State Listen -ErrorAction SilentlyContinue) { throw 'A lab port is already in use.' }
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
    & $phpPath -n -d "extension_dir=$ext" -d extension=pdo_mysql -d extension=mbstring (Join-Path $PSScriptRoot 'b1-acl.php') $temp $nonce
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
