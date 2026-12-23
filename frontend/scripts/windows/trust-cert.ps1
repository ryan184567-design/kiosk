# 將簽發 HTTPS 憑證的根憑證（CA）加入本機「受信任的根憑證授權單位」，
# 讓 Kiosk 瀏覽器（Chrome / Edge）開啟 https://localhost 時不出現安全警告。
# 用於自建 CA；由公司憑證機構簽發的憑證通常已由網管派送根憑證，不需執行。
#
# 用法（以系統管理員身分開啟 PowerShell）：
#   powershell -ExecutionPolicy Bypass -File scripts\windows\trust-cert.ps1            # 加入
#   powershell -ExecutionPolicy Bypass -File scripts\windows\trust-cert.ps1 -Remove    # 移除
#   powershell -ExecutionPolicy Bypass -File scripts\windows\trust-cert.ps1 -CertPath D:\ssl\ca.crt
#
# 預設匯入 certs\ca.crt；沒有時改用伺服器憑證檔（.env 的 HTTPS_CERT 或 certs\server.crt）中的最後一張
# （完整憑證鏈的最後一張為根憑證；單張自簽憑證則為其本身）。
# 加入後需重新開啟瀏覽器。其他要連線的電腦若也要免警告：複製 ca.crt 過去，在該電腦執行本腳本並指定 -CertPath。
# ※ 防毒軟體的「HTTPS 掃描」（例 Avast Web Shield）會攔截並改簽憑證，造成瀏覽器仍出現警告，請將 localhost 與本機服務排除。
param(
    [string]$CertPath = '',
    [switch]$Remove
)

$ErrorActionPreference = 'Stop'

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Error '請以「系統管理員身分」執行 PowerShell 後再執行此腳本'
    exit 1
}

# 憑證路徑：參數 > certs\ca.crt > .env 的 HTTPS_CERT > certs\server.crt（相對路徑以專案根目錄為準，與服務相同）
$projectDir = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
if (-not $CertPath -and (Test-Path (Join-Path $projectDir 'certs\ca.crt'))) { $CertPath = 'certs\ca.crt' }
if (-not $CertPath) {
    $envFile = Join-Path $projectDir '.env'
    if (Test-Path $envFile) {
        $line = Get-Content $envFile | Where-Object { $_ -match '^\s*HTTPS_CERT\s*=\s*(.*)$' } | Select-Object -First 1
        if ($line -and ($line -match '^\s*HTTPS_CERT\s*=\s*(.*)$')) { $CertPath = $Matches[1].Trim().Trim('"').Trim("'") }
    }
}
if (-not $CertPath) { $CertPath = 'certs\server.crt' }
if (-not [System.IO.Path]::IsPathRooted($CertPath)) { $CertPath = Join-Path $projectDir $CertPath }
if (-not (Test-Path $CertPath)) {
    Write-Error "找不到憑證：$CertPath"
    exit 1
}

# 讀取 PEM 憑證：取最後一張（憑證鏈的根憑證）
$pem = Get-Content $CertPath -Raw
$blocks = [regex]::Matches($pem, '-----BEGIN CERTIFICATE-----\s*([A-Za-z0-9+/=\s]+?)\s*-----END CERTIFICATE-----')
if ($blocks.Count -eq 0) {
    Write-Error "不是 PEM 格式的憑證：$CertPath"
    exit 1
}
$bytes = [Convert]::FromBase64String(($blocks[$blocks.Count - 1].Groups[1].Value -replace '\s', ''))
$cert = New-Object System.Security.Cryptography.X509Certificates.X509Certificate2(, $bytes)
Write-Host "憑證檔：$CertPath"
if ($cert.Subject -ne $cert.Issuer) {
    Write-Warning "這張憑證不是根憑證（簽發者：$($cert.Issuer)），加入後瀏覽器可能仍不信任；請改用簽發它的 CA 根憑證（-CertPath）"
}

$store = New-Object System.Security.Cryptography.X509Certificates.X509Store('Root', 'LocalMachine')
$store.Open('ReadWrite')
try {
    $existing = $store.Certificates | Where-Object { $_.Thumbprint -eq $cert.Thumbprint }
    if ($Remove) {
        if ($existing) {
            $store.Remove($cert)
            Write-Host "已移除受信任的憑證：$($cert.Subject)（$($cert.Thumbprint)）"
        } else {
            Write-Host "受信任的根憑證中沒有這張憑證：$($cert.Subject)"
        }
    } elseif ($existing) {
        Write-Host "已是受信任的憑證，不需重複加入：$($cert.Subject)"
    } else {
        $store.Add($cert)
        Write-Host "已加入受信任的根憑證授權單位：$($cert.Subject)"
        Write-Host "  指紋：$($cert.Thumbprint)"
        Write-Host "  有效：$($cert.NotBefore.ToString('yyyy-MM-dd')) ~ $($cert.NotAfter.ToString('yyyy-MM-dd'))"
        Write-Host '請重新開啟瀏覽器（或重新登入 kiosk 帳號）後生效'
    }
} finally {
    $store.Close()
}
