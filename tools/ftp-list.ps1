param(
    [string]$FtpHost = 'ftpupload.net',
    [string]$FtpUser = 'if0_43012814',
    [string]$FtpPass = ''
)

if (-not $FtpPass -and $env:SMS2_FTP_PASS) { $FtpPass = $env:SMS2_FTP_PASS }
if ($env:SMS2_FTP_USER) { $FtpUser = $env:SMS2_FTP_USER }

if (-not $FtpPass) {
    $FtpPass = Read-Host "Enter FTP Password for $FtpUser" -AsSecureString
    $BSTR = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($FtpPass)
    $FtpPass = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($BSTR)
}

[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
[Net.ServicePointManager]::ServerCertificateValidationCallback = { $true }

function List-FtpDir([string]$remotePath) {
    $uri = "ftp://${FtpHost}${remotePath}"
    $request = [System.Net.FtpWebRequest]::Create($uri)
    $request.Method = [System.Net.WebRequestMethods+Ftp]::ListDirectory
    $request.Credentials = New-Object System.Net.NetworkCredential($FtpUser, $FtpPass)
    $request.EnableSsl = $true
    $request.UsePassive = $true
    $response = $request.GetResponse()
    $reader = New-Object System.IO.StreamReader($response.GetResponseStream())
    $listing = $reader.ReadToEnd()
    $reader.Close()
    $response.Close()
    return $listing
}

Write-Host '=== / ==='
List-FtpDir '/' | Write-Host
Write-Host '=== /htdocs ==='
List-FtpDir '/htdocs/' | Write-Host
