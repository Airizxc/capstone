# Production Deployment Packager for Co-Curricular Module
# Packages modules/cocurricular with clean root structure (pages, includes, assets, endpoints, config, index.php)
# Completely strips .env, keys, service-account JSON, logs, and temp files.

$ErrorActionPreference = 'Stop'
$baseDir = Split-Path $PSScriptRoot -Parent
$moduleSrc = Join-Path $baseDir 'modules\cocurricular'
$stagingDir = Join-Path $baseDir 'storage\backups\staging_cocurricular'
$zipOut = Join-Path $baseDir 'storage\backups\cocurricular_attendance_yesno_deploy.zip'
$zipRootCopy = Join-Path $baseDir 'cocurricular_attendance_yesno_deploy.zip'

Write-Host "--- Packaging Co-Curricular Attendance Yes/No Module ---" -ForegroundColor Cyan

if (Test-Path $stagingDir) {
    Remove-Item $stagingDir -Recurse -Force
}
New-Item -ItemType Directory -Path $stagingDir -Force | Out-Null

$excludeDirs = @('.git', '.cursor', '.github', 'scratch', 'docs')
$excludeFiles = @('.env*', '*service-account*.json', '*.log', '*.db', '*.sqlite', '.gitignore')

Write-Host "Staging clean module files..." -ForegroundColor White
& robocopy $moduleSrc $stagingDir /E /XJ /XD $excludeDirs /XF $excludeFiles /NFL /NDL /NJH /NJS /nc /ns /np | Out-Null

# Clean any residual sensitive files
Get-ChildItem -Path $stagingDir -Filter '.env*' -Recurse -Force | Remove-Item -Force
Get-ChildItem -Path $stagingDir -Filter '*service-account*.json' -Recurse -Force | Remove-Item -Force

# Verify critical attendance files exist in staging
$criticalFiles = @(
    'pages\student-attendance.php',
    'pages\student-attendance-process.php',
    'pages\event-attendance.php',
    'pages\faculty-adviser.php',
    'includes\cocurricular-db.php',
    'assets\css\cocurricular.css'
)

foreach ($f in $criticalFiles) {
    $fullP = Join-Path $stagingDir $f
    if (-not (Test-Path $fullP)) {
        Write-Error "Critical file missing from staging: $f"
        exit 1
    }
}

# Create zip package using .NET ZipFile (ensures flat root structure without nested directory)
Add-Type -AssemblyName System.IO.Compression.FileSystem
if (Test-Path $zipOut) { Remove-Item $zipOut -Force }
[System.IO.Compression.ZipFile]::CreateFromDirectory($stagingDir, $zipOut, [System.IO.Compression.CompressionLevel]::Optimal, $false)
Copy-Item $zipOut $zipRootCopy -Force

$zipBytes = (Get-Item $zipOut).Length
Write-Host "Package created: $zipOut ($([Math]::Round($zipBytes / 1KB, 2)) KB)" -ForegroundColor Green
Write-Host "Copied to: $zipRootCopy" -ForegroundColor Green

# Remove staging directory
Start-Sleep -Milliseconds 500
Remove-Item $stagingDir -Recurse -Force -ErrorAction SilentlyContinue
Write-Host "Staging cleaned up." -ForegroundColor Gray
