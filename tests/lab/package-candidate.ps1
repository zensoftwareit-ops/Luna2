param(
    [Parameter(Mandatory)][ValidatePattern('\A[0-9a-f]{7,40}\z')][string]$Commit,
    [Parameter(Mandatory)][ValidateSet('B1','B2','B3','B4','B5','B6','B6.2','B6.2-Completo','B6.3')][string]$Milestone,
    [Parameter(Mandatory)][string]$ComposerPhar,
    [string]$Php = 'php'
)
$ErrorActionPreference = 'Stop'
if (!$IsWindows) { throw 'Build runner tested on Windows PowerShell 7.' }
$repo = (Resolve-Path -LiteralPath (Join-Path $PSScriptRoot '../..')).Path
$ref = git -C $repo rev-parse "$Commit^{commit}"
if ($LASTEXITCODE -or !$ref) { throw 'Unknown commit.' }
git -C $repo merge-base --is-ancestor $ref refs/heads/luna2-macro-update
if ($LASTEXITCODE) { throw 'Commit is not on the Macro Update branch.' }
git -C $repo merge-base --is-ancestor refs/tags/luna2-pre-macro-update $ref
if ($LASTEXITCODE -or $ref -eq (git -C $repo rev-parse 'refs/tags/luna2-pre-macro-update^{commit}')) { throw 'Refusing to package the stable line here.' }
$composer = (Resolve-Path -LiteralPath $ComposerPhar).Path
$phpPath = (Get-Command $Php -CommandType Application).Source
$ext = Join-Path (Split-Path $phpPath) ext
$opts = @('-n','-d',"extension_dir=$ext")
foreach ($e in 'mbstring','pdo_mysql','zip','gd','fileinfo','openssl','curl') { $opts += @('-d',"extension=$e") }
$temp = Join-Path ([IO.Path]::GetTempPath()) ('luna-macro-build-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $temp | Out-Null
$source = Join-Path $temp 'source.zip'
$expanded = Join-Path $temp 'app'
$short = $ref.Substring(0,7)
$out = New-Item -ItemType Directory -Force -Path (Join-Path $repo 'output/macro-update')
$target = Join-Path $out.FullName "Luna2-Macro-$Milestone-$short-con-dipendenze.zip"
if (Test-Path -LiteralPath $target) { throw 'Archive already exists.' }
git -C $repo archive --format=zip --output=$source $ref
if ($LASTEXITCODE) { throw 'git archive failed.' }
Expand-Archive -LiteralPath $source -DestinationPath $expanded
if (Test-Path -LiteralPath (Join-Path $expanded '.env')) { throw 'Private environment file in archive.' }
if (Test-Path -LiteralPath (Join-Path $expanded 'tests/lab/check-release-catalog.php')) {
    & $phpPath @opts (Join-Path $expanded 'tests/lab/check-release-catalog.php')
    if ($LASTEXITCODE) { throw 'Release catalog validation failed.' }
}
$env:COMPOSER_DISABLE_NETWORK = '1'
& $phpPath @opts $composer --working-dir=$expanded install --prefer-dist --no-interaction --no-scripts --no-plugins --no-dev
if ($LASTEXITCODE) { throw 'Offline Composer installation failed; check the cache and lock.' }
& $phpPath @opts $composer --working-dir=$expanded check-platform-reqs --no-dev
if ($LASTEXITCODE) { throw 'Platform requirements not met.' }
& $phpPath @opts (Join-Path $expanded 'bin/luna') storage:init
if ($LASTEXITCODE) { throw 'Storage initialization failed.' }
[IO.Compression.ZipFile]::CreateFromDirectory($expanded,$target,[IO.Compression.CompressionLevel]::Optimal,$false)
Get-FileHash -LiteralPath $target
