param(
    [Parameter(Mandatory)][string]$Archive,
    [Parameter(Mandatory)][string]$MariaDbBin,
    [string]$Php = 'php',
    [string[]]$PreviousArchives = @()
)
$ErrorActionPreference = 'Stop'
if (!$IsWindows) { throw 'Use PowerShell 7 on the Windows lab host.' }
$Archive = (Resolve-Path -LiteralPath $Archive).Path
$MariaDbBin = (Resolve-Path -LiteralPath $MariaDbBin).Path
$phpPath = (Get-Command $Php -CommandType Application).Source
$ext = Join-Path (Split-Path $phpPath) ext
$opts = @('-n','-d',"extension_dir=$ext")
foreach ($e in 'mbstring','pdo_mysql','zip','gd','fileinfo','openssl') { $opts += @('-d',"extension=$e") }
if (Get-NetTCPConnection -LocalPort 33328,38028 -State Listen -ErrorAction SilentlyContinue) { throw 'A lab port is already in use.' }
$tmp = Join-Path ([IO.Path]::GetTempPath()) ('luna-stable-verify-' + [guid]::NewGuid().ToString('N'))
$install = Join-Path $tmp 'install'
$data = Join-Path $tmp 'data'
Expand-Archive -LiteralPath $Archive -DestinationPath $install
foreach ($file in 'vendor/autoload.php','composer.lock','.env.example','docs/PLESK_DEPLOY.md','database/migrations/039_lipe_article_classification.sql') {
    if (!(Test-Path -LiteralPath (Join-Path $install $file))) { throw "Missing $file" }
}
if (Test-Path -LiteralPath (Join-Path $install '.env')) { throw 'The archive includes a private configuration.' }
$expectedMigrations = @(Get-ChildItem -LiteralPath (Join-Path $install 'database/migrations') -Filter '*.sql').Count
$priorRoots = @()
foreach ($previous in $PreviousArchives) {
    $prior = (Resolve-Path -LiteralPath $previous).Path
    $folder = Join-Path $tmp ('previous-' + $priorRoots.Count)
    Expand-Archive -LiteralPath $prior -DestinationPath $folder
    if ((Test-Path -LiteralPath (Join-Path $folder '.env')) -or !(Test-Path -LiteralPath (Join-Path $folder 'vendor/autoload.php'))) {
        throw 'Use an offline full baseline archive without a private .env.'
    }
    $priorRoots += $folder
}
& (Join-Path $MariaDbBin 'mariadb-install-db.exe') "--datadir=$data" --port=33328
if ($LASTEXITCODE) { throw 'MariaDB bootstrap failed.' }
$server = Start-Process -FilePath (Join-Path $MariaDbBin 'mariadbd.exe') -ArgumentList @('--no-defaults',"--datadir=""$data""",'--port=33328','--bind-address=127.0.0.1') -WindowStyle Hidden -PassThru
function Wait-LocalProcess($Process, [int]$Port) {
    for ($i=0; $i -lt 40 -and !$Process.HasExited; $i++) {
        $listener = Get-NetTCPConnection -LocalAddress 127.0.0.1 -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
        if ($listener -and @($listener.OwningProcess) -contains $Process.Id) { return }
        Start-Sleep -Milliseconds 250
    }
    throw "The spawned lab process did not own port $Port."
}
$http = $null
try {
    Wait-LocalProcess $server 33328
    $mysql = Join-Path $MariaDbBin 'mariadb.exe'
    $dbArgs = @('--no-defaults','--host=127.0.0.1','--port=33328','--user=root','--skip-password')
    & $mysql @dbArgs -e 'CREATE DATABASE luna_stable_fresh CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;'
    if ($LASTEXITCODE) { throw 'Could not create fresh schema.' }
    $env:DB_HOST = '127.0.0.1'
    $env:DB_PORT = '33328'
    $env:DB_DATABASE = 'luna_stable_fresh'
    $env:DB_USERNAME = 'root'
    Set-Item -Path 'Env:DB_PASSWORD' -Value ([string]::Empty)
    $env:APP_ENV = 'local'
    $env:APP_DEBUG = 'false'
    $env:APP_URL = 'http://127.0.0.1:38028'
    $env:LUNA_LICENSE_API_URL = ''
    $env:SDI_DRIVER = 'manual'
    foreach ($pass in 1,2) {
        # Capture the generated lab-only bootstrap password without printing it.
        $result = & $phpPath @opts (Join-Path $install 'bin/luna') migrate 2>&1
        if ($LASTEXITCODE) {
            $filtered = @($result | Where-Object { $_ -match 'Migrazione .*non completata|Connessione|Fatal error' })
            throw "Migration failed: $filtered"
        }
        $applied = @($result | Where-Object { $_ -match '^Applicata:' }).Count
        if (($pass -eq 1 -and $applied -ne $expectedMigrations) -or ($pass -eq 2 -and $applied -ne 0)) { throw "Unexpected migration count: $applied" }
        "PASS migrate #$pass : $applied new migrations"
    }
    $shape = & $mysql @dbArgs -N luna_stable_fresh -e "SELECT CONCAT((SELECT COUNT(*) FROM migrations),':',(SELECT COUNT(*) FROM instance_identity),':',(SELECT COUNT(*) FROM users WHERE role='SUPERUSER'));"
    if ($LASTEXITCODE -or $shape -ne "${expectedMigrations}:1:1") { throw 'Schema or bootstrap mismatch.' }
    "PASS $expectedMigrations migration records, 1 instance identity and 1 superuser"
    $httpArgs = @('-n','-d',"extension_dir=""$ext""",'-d','extension=mbstring','-d','extension=pdo_mysql','-S','127.0.0.1:38028','-t','public','public/index.php')
    $http = Start-Process -FilePath $phpPath -ArgumentList $httpArgs -WorkingDirectory $install -WindowStyle Hidden -PassThru -RedirectStandardError (Join-Path $tmp 'http-lab.err')
    Wait-LocalProcess $http 38028
    $login = Invoke-WebRequest -UseBasicParsing -TimeoutSec 5 -Uri 'http://127.0.0.1:38028/login'
    if ($login.StatusCode -ne 200 -or $login.Content -notmatch 'type="password"') { throw 'Baseline login did not render.' }
    'PASS login from complete stable archive over loopback HTTP'
    if ($priorRoots.Count) {
        & $phpPath @opts (Join-Path $PSScriptRoot 'b6-upgrade.php') $tmp $MariaDbBin @priorRoots
        if ($LASTEXITCODE) { throw 'B6 populated upgrade and restore failed.' }
    }
} finally {
    if ($http -and !$http.HasExited) { $http.Kill(); $http.WaitForExit(5000) | Out-Null }
    if (!$server.HasExited) {
        & (Join-Path $MariaDbBin 'mariadb-admin.exe') --no-defaults --host=127.0.0.1 --port=33328 --user=root --skip-password shutdown 2>$null
        if (!$server.WaitForExit(5000)) { $server.Kill() }
    }
}
