# Dedicated FTPS Deployment Script for Co-Curricular Module
param(
    [string]$FtpUser = 'if0_43012814',
    [string]$FtpPass = $env:SMS2_FTP_PASS,
    [string]$LocalSource = 'C:\xampp\htdocs\sms2_deploy_staging\modules\cocurricular',
    [string]$RemoteDir = '/htdocs/modules/cocurricular'
)

$ftpHosts = @('ftpupload.net', 'ftp.epizy.com', '185.27.134.11')
$ErrorActionPreference = 'Stop'

if (-not $FtpPass) {
    Write-Error "Please provide -FtpPass or set SMS2_FTP_PASS environment variable."
    exit 1
}

if (-not (Test-Path $LocalSource)) {
    Write-Error "Local staging directory not found: $LocalSource. Run tools/build-infinityfree-zip.ps1 first."
    exit 1
}

[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
[Net.ServicePointManager]::ServerCertificateValidationCallback = { $true }

function New-FtpReq([string]$hostCandidate, [string]$remotePath, [string]$method) {
    $uri = "ftp://${hostCandidate}${remotePath}"
    $req = [System.Net.FtpWebRequest]::Create($uri)
    $req.Method = $method
    $req.Credentials = New-Object System.Net.NetworkCredential($FtpUser, $FtpPass)
    $req.EnableSsl = $true
    $req.UseBinary = $true
    $req.UsePassive = $true
    $req.KeepAlive = $false
    $req.Timeout = 20000
    return $req
}

function Test-Ftp([string]$h) {
    $req = New-FtpReq $h '/htdocs' ([System.Net.WebRequestMethods+Ftp]::ListDirectory)
    $res = $req.GetResponse()
    $r = New-Object System.IO.StreamReader($res.GetResponseStream())
    $dummy = $r.ReadToEnd()
    $r.Close()
    $res.Close()
    return $true
}

$activeHost = $null
foreach ($h in $ftpHosts) {
    Write-Host "Connecting to ${h} for user ${FtpUser}..."
    try {
        if (Test-Ftp $h) {
            Write-Host "Connected successfully to ${h}!"
            $activeHost = $h
            break
        }
    } catch {
        Write-Host "Failed to connect to ${h}: $($_.Exception.Message)"
    }
}

if (-not $activeHost) {
    Write-Error "Could not log in via FTPS to any known InfinityFree host for user ${FtpUser}. Please check password."
    exit 1
}

function Ensure-RemoteDir([string]$h, [string]$dirPath) {
    try {
        $req = New-FtpReq $h $dirPath ([System.Net.WebRequestMethods+Ftp]::MakeDirectory)
        $res = $req.GetResponse()
        $res.Close()
    } catch {
        # Directory already exists or cannot be created
    }
}

function Upload-File([string]$h, [string]$localPath, [string]$remotePath) {
    $bytes = [System.IO.File]::ReadAllBytes($localPath)
    $req = New-FtpReq $h $remotePath ([System.Net.WebRequestMethods+Ftp]::UploadFile)
    $req.ContentLength = $bytes.Length
    $stream = $req.GetRequestStream()
    $stream.Write($bytes, 0, $bytes.Length)
    $stream.Close()
    $res = $req.GetResponse()
    $res.Close()
}

function Deploy-Directory([string]$h, [string]$localDir, [string]$remoteBase) {
    Ensure-RemoteDir $h $remoteBase
    $items = Get-ChildItem -Path $localDir -Force
    foreach ($item in $items) {
        $rPath = $remoteBase.TrimEnd('/') + '/' + $item.Name
        if ($item.PSIsContainer) {
            Deploy-Directory $h $item.FullName $rPath
        } else {
            Write-Host "Uploading: $rPath"
            Upload-File $h $item.FullName $rPath
        }
    }
}

Write-Host "Starting deployment of Co-Curricular module to ${RemoteDir}..."
Deploy-Directory $activeHost $LocalSource $RemoteDir
Write-Host "Co-Curricular module deployment complete!"
