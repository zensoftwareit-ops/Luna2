param([Parameter(Mandatory)][string]$MariaDbBin, [string]$Php = 'php')
$ErrorActionPreference = 'Stop'
if (!$IsWindows) { throw 'Use the local Windows PowerShell 7 lab.' }
if (Get-NetTCPConnection -LocalPort 33317 -State Listen -ErrorAction SilentlyContinue) { throw 'Lab port 33317 is occupied.' }
$bin = (Resolve-Path -LiteralPath $MariaDbBin).Path
$phpPath = (Get-Command $Php -CommandType Application).Source
$ext = Join-Path (Split-Path $phpPath) 'ext'
$argsPhp = @('-n','-d',"extension_dir=$ext")
foreach ($extension in 'pdo_mysql','mbstring','gd','zip','fileinfo','openssl') { $argsPhp += @('-d',"extension=$extension") }
$lab = Join-Path ([IO.Path]::GetTempPath()) ('luna-b4-fiscal-' + [guid]::NewGuid().ToString('N'))
$data = Join-Path $lab 'data'
New-Item -ItemType Directory -Path $lab | Out-Null
& (Join-Path $bin 'mariadb-install-db.exe') "--datadir=$data" --port=33317
if ($LASTEXITCODE) { throw 'Fiscal lab bootstrap failed.' }
$server = Start-Process -FilePath (Join-Path $bin 'mariadbd.exe') -ArgumentList @('--no-defaults',"--datadir=""$data""",'--port=33317','--bind-address=127.0.0.1') -WindowStyle Hidden -PassThru
try {
    $ownsPort = $false
    for ($i=0; $i -lt 40 -and !$server.HasExited; $i++) {
        $listener = Get-NetTCPConnection -LocalAddress 127.0.0.1 -LocalPort 33317 -State Listen -ErrorAction SilentlyContinue
        if ($listener -and @($listener.OwningProcess) -contains $server.Id) { $ownsPort = $true; break }
        Start-Sleep -Milliseconds 250
    }
    if (!$ownsPort) { throw 'Fiscal test server did not own the lab port.' }
    $env:LUNA_FISCAL_LAB_STORAGE = $lab
    & $phpPath @argsPhp (Join-Path $PSScriptRoot '../fiscal_prints.php')
    if ($LASTEXITCODE) { throw 'Fiscal regression failed.' }
} finally {
    if (!$server.HasExited) { $server.Kill(); $server.WaitForExit(5000) | Out-Null }
}
