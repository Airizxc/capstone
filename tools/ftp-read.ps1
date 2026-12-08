param(
    [string]$RemotePath = '/.override',
    [string]$FtpHost = 'ftpupload.net',
    [string]$FtpUser = ($env:SMS2_FTP_USER ? $env:SMS2_FTP_USER : 'if0_43012814'),
    [string]$FtpPass = $env:SMS2_FTP_PASS
)

if (-not $FtpPass) {
    $FtpPass = Read-Host "Enter FTP Password for $FtpUser" -AsSecureString
    $BSTR = [System.Runtime.InteropServices.Marshal]::SecureStringToBSTR($FtpPass)
    $FtpPass = [System.Runtime.InteropServices.Marshal]::PtrToStringAuto($BSTR)
}

[Net.ServicePointManager]::SecurityProtocol = [Net.SecurityProtocolType]::Tls12
[Net.ServicePointManager]::ServerCertificateValidationCallback = { $true }

$local = Join-Path $env:TEMP 'ftp-download.tmp'
$uri = "ftp://${FtpHost}${RemotePath}"
$request = [System.Net.FtpWebRequest]::Create($uri)
$request.Method = [System.Net.WebRequestMethods+Ftp]::DownloadFile
$request.Credentials = New-Object System.Net.NetworkCredential($FtpUser, $FtpPass)
$request.EnableSsl = $true
$request.UsePassive = $true
$response = $request.GetResponse()
$stream = $response.GetResponseStream()
$file = [System.IO.File]::Create($local)
$stream.CopyTo($file)
$file.Close()
$stream.Close()
$response.Close()
Get-Content $local -Raw
