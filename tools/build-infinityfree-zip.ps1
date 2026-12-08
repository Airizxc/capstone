param(
    [string]$Password = '',
    [string]$MySqlHost = '',
    [string]$DbName = ''
)

if (-not $Password -and $env:SMS2_FTP_PASS) { $Password = $env:SMS2_FTP_PASS }
if (-not $MySqlHost) { $MySqlHost = if ($env:SMS2_DB_HOST) { $env:SMS2_DB_HOST } else { 'sql303.infinityfree.com' } }
if (-not $DbName) { $DbName = if ($env:SMS2_DB_NAME) { $env:SMS2_DB_NAME } else { 'if0_43012814_sms2cocurricular' } }


$ErrorActionPreference = 'Stop'
$src  = Split-Path $PSScriptRoot -Parent
$dest = Join-Path (Split-Path $src -Parent) 'sms2_deploy_staging'
$zip  = Join-Path (Split-Path $src -Parent) 'sms2_deploy.zip'

Write-Host "Preparing deployment staging directory: $dest"
if (Test-Path $dest) { Remove-Item $dest -Recurse -Force }
New-Item -ItemType Directory -Path $dest | Out-Null

# Robocopy with strict production-safe exclusions
# Note: Use full path for root cocurricular junction so modules/cocurricular is NOT excluded
$excludeDirs = @(
    '.git',
    '.cursor',
    '.github',
    'scratch',
    'tools',
    (Join-Path $src 'cocurricular'),
    'storage\backups',
    'storage\keys',
    'storage\uploads'
)

$excludeFiles = @(
    '.env',
    '.env.*',
    'config\local.php',
    'config\local.infinityfree.php',
    'firebase-service-account.json',
    '*.log',
    '*.sqlite',
    '*.db',
    'php-lint-errors.txt',
    'Dockerfile',
    '.git-sync.*',
    'sms2_deploy.zip'
)

Write-Host "Copying production files..."
& robocopy $src $dest /E /XJ /XD $excludeDirs /XF $excludeFiles /NFL /NDL /NJH /NJS /nc /ns /np | Out-Null

# Explicitly ensure modules/cocurricular is complete and .env stripped
$cocurricularSrc = Join-Path $src 'modules\cocurricular'
$cocurricularDest = Join-Path $dest 'modules\cocurricular'
if (-not (Test-Path $cocurricularDest)) { New-Item -ItemType Directory -Path $cocurricularDest -Force | Out-Null }
Copy-Item "$cocurricularSrc\*" $cocurricularDest -Recurse -Force
Get-ChildItem -Path $cocurricularDest -Filter '.env*' -Recurse | Remove-Item -Force
Get-ChildItem -Path $cocurricularDest -Filter '*service-account*.json' -Recurse | Remove-Item -Force

# Copy production .htaccess specifically tuned for InfinityFree
Copy-Item (Join-Path $src '.htaccess.infinityfree') (Join-Path $dest '.htaccess') -Force

# Create backwards-compatible cocurricular/ redirect directory
$cocurricularDir = Join-Path $dest 'cocurricular'
if (-not (Test-Path $cocurricularDir)) { New-Item -ItemType Directory -Path $cocurricularDir | Out-Null }
$cocurricularRedirect = @'
<?php
require_once __DIR__ . '/../config/config.php';
header('Location: ' . BASE_URL . '/modules/cocurricular/');
exit;
'@
Set-Content -Path (Join-Path $cocurricularDir 'index.php') -Value $cocurricularRedirect -Encoding UTF8

# Ensure storage directories with protective .htaccess exist
$storageDirs = @('storage/backups', 'storage/keys', 'storage/uploads')
foreach ($sDir in $storageDirs) {
    $targetDir = Join-Path $dest $sDir
    if (-not (Test-Path $targetDir)) { New-Item -ItemType Directory -Path $targetDir -Force | Out-Null }
    $denyHtaccess = Join-Path $targetDir '.htaccess'
    if ($sDir -ne 'storage/uploads') {
        Set-Content -Path $denyHtaccess -Value "Deny from all`n" -Encoding UTF8 -Force
    } else {
        # Uploads: Prevent PHP execution in uploads folder
        Set-Content -Path $denyHtaccess -Value "<Files *.php>`n    Order Deny,Allow`n    Deny from all`n</Files>`n" -Encoding UTF8 -Force
    }
}

# Clean config/local.php for production
$localTarget = Join-Path $dest 'config\local.php'
Copy-Item (Join-Path $src 'config\local.infinityfree.example.php') $localTarget -Force

$localContent = Get-Content $localTarget -Raw
if ($Password) {
    $localContent = $localContent.Replace('your_hosting_password', $Password)
}
if ($MySqlHost) {
    $localContent = [regex]::Replace($localContent, "define\('DB_HOST',\s*'[^']+'\);", "define('DB_HOST', '$MySqlHost');")
}
if ($DbName) {
    $localContent = [regex]::Replace($localContent, "define\('([A-Z_]*DB_NAME)',\s*'[^']+'\);", "define('`$1', '$DbName');")
}
$localContent | Set-Content $localTarget -NoNewline

# Ensure database SQL files needed for migration runner are present
$destDb = Join-Path $dest 'database'
if (-not (Test-Path $destDb)) { New-Item -ItemType Directory -Path $destDb | Out-Null }
Copy-Item (Join-Path $src 'database\sms2_db.sql') (Join-Path $destDb 'sms2_db.sql') -Force

$destCradDb = Join-Path $dest 'modules\crad\database'
if (-not (Test-Path $destCradDb)) { New-Item -ItemType Directory -Path $destCradDb -Force | Out-Null }
Copy-Item (Join-Path $src 'modules\crad\database\crad_db.sql') (Join-Path $destCradDb 'crad_db.sql') -Force

$destCocurrDb = Join-Path $dest 'modules\cocurricular\database'
if (-not (Test-Path $destCocurrDb)) { New-Item -ItemType Directory -Path $destCocurrDb -Force | Out-Null }
Copy-Item (Join-Path $src 'modules\cocurricular\database\cocurricular.sql') (Join-Path $destCocurrDb 'cocurricular.sql') -Force

# Verify no .env or secret files leaked into staging
$leakedSecrets = Get-ChildItem -Path $dest -Recurse -Force | Where-Object {
    $_.Name -like '.env*' -or
    $_.Name -eq 'firebase-service-account.json' -or
    $_.Name -like '*.pem' -or
    $_.Name -like '*.key'
}

if ($leakedSecrets) {
    Write-Error "SECURITY ALERT: Leaked secret files detected in staging! Aborting build.`n$($leakedSecrets.FullName -join "`n")"
}

Write-Host "Creating clean deployment ZIP: $zip"
if (Test-Path $zip) { Remove-Item $zip -Force }
Compress-Archive -Path (Join-Path $dest '*') -DestinationPath $zip

$zipItem = Get-Item $zip
Write-Host "Deployment package ready: $zip ($([math]::Round($zipItem.Length / 1MB, 2)) MB)"

$moduleZip = Join-Path (Split-Path $src -Parent) 'sms2_cocurricular_module.zip'
if (Test-Path $moduleZip) { Remove-Item $moduleZip -Force }
Compress-Archive -Path (Join-Path $dest 'modules\cocurricular') -DestinationPath $moduleZip -Force

$moduleZipItem = Get-Item $moduleZip
Write-Host "Focused Co-Curricular module package ready: $moduleZip ($([math]::Round($moduleZipItem.Length / 1KB, 2)) KB)"

