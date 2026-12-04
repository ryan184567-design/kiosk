# 解除安裝 visitor-front：停止服務、移除工作排程（服務 + kiosk）、防火牆規則、關閉 kiosk 瀏覽器並刪除其設定檔
# 用法（以系統管理員身分開啟 PowerShell）：
#   powershell -ExecutionPolicy Bypass -File scripts\windows\uninstall-task.ps1
#   加上 -RemoveAutoLogon        ：一併取消 Windows 自動登入
#   加上 -RemoveKioskUser kiosk  ：一併刪除 kiosk 帳號與其使用者設定檔（C:\Users\kiosk）
#   加上 -All                    ：以上全部（帳號名稱預設 kiosk，可用 -RemoveKioskUser 指定）
# ※ 程式目錄（dist、scripts、.env、logs）不會刪除，確認不需要後再手動刪除整個目錄
param(
    [string]$TaskName = 'visitor-front',
    [switch]$RemoveAutoLogon,
    [string]$RemoveKioskUser = '',
    [switch]$All
)

if ($All) {
    $RemoveAutoLogon = $true
    if (-not $RemoveKioskUser) { $RemoveKioskUser = 'kiosk' }
}

$ErrorActionPreference = 'Stop'

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Error '請以「系統管理員身分」執行 PowerShell 後再執行此腳本'
    exit 1
}

$projectDir = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path

if (Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue) {
    Stop-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName $TaskName -Confirm:$false
    Write-Host "已移除工作排程：$TaskName"
}

# 讀取 .env 的 PORT
$port = 3000
$envFile = Join-Path $projectDir '.env'
if (Test-Path $envFile) {
    $portLine = Get-Content $envFile | Where-Object { $_ -match '^\s*PORT\s*=\s*(\d+)' } | Select-Object -First 1
    if ($portLine -and ($portLine -match '(\d+)')) { $port = [int]$Matches[1] }
}

# 先結束 start.bat 的重啟迴圈（cmd.exe），再結束佔用該埠號的 node 程序
$startBat = Join-Path $projectDir 'scripts\windows\start.bat'
Get-CimInstance Win32_Process -Filter "Name = 'cmd.exe'" |
    Where-Object { $_.CommandLine -and $_.CommandLine.Contains($startBat) } |
    ForEach-Object { try { Stop-Process -Id $_.ProcessId -Force -ErrorAction Stop } catch {} }

Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue |
    Select-Object -ExpandProperty OwningProcess -Unique |
    ForEach-Object {
        $p = Get-Process -Id $_ -ErrorAction SilentlyContinue
        if ($p -and $p.ProcessName -eq 'node') { Stop-Process -Id $_ -Force -ErrorAction SilentlyContinue }
    }

Get-NetFirewallRule -DisplayName "$TaskName (TCP *" -ErrorAction SilentlyContinue |
    Remove-NetFirewallRule

Write-Host '已停止服務並移除防火牆規則'

# 一併移除 kiosk 工作排程（若有）
if (Get-ScheduledTask -TaskName "$TaskName-kiosk" -ErrorAction SilentlyContinue) {
    Stop-ScheduledTask -TaskName "$TaskName-kiosk" -ErrorAction SilentlyContinue
    Unregister-ScheduledTask -TaskName "$TaskName-kiosk" -Confirm:$false
    Write-Host "已移除 kiosk 工作排程：$TaskName-kiosk"
}

# 關閉 kiosk 瀏覽器（以獨立設定檔 visitor-front\kiosk-profile-* 開啟）與等待中的啟動腳本
Get-CimInstance Win32_Process |
    Where-Object { $_.CommandLine -and ($_.CommandLine -match 'visitor-front\\kiosk-profile-' -or $_.CommandLine -match 'start-kiosk\.ps1') } |
    ForEach-Object { try { Stop-Process -Id $_.ProcessId -Force -ErrorAction Stop } catch {} }

# 刪除各帳號的 kiosk 瀏覽器設定檔（%LOCALAPPDATA%\visitor-front）
Start-Sleep -Seconds 1
Get-CimInstance Win32_UserProfile | Where-Object { -not $_.Special -and $_.LocalPath } | ForEach-Object {
    $dir = Join-Path $_.LocalPath 'AppData\Local\visitor-front'
    if (Test-Path $dir) {
        try {
            Remove-Item $dir -Recurse -Force -ErrorAction Stop
            Write-Host "已刪除 kiosk 瀏覽器設定檔：$dir"
        } catch {
            Write-Warning "無法刪除 $dir（可能仍在使用中，重新開機後再刪除）：$($_.Exception.Message)"
        }
    }
}

# 取消 Windows 自動登入（netplwiz 設定的自動登入）
if ($RemoveAutoLogon) {
    $winlogon = 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon'
    Set-ItemProperty -Path $winlogon -Name AutoAdminLogon -Value '0'
    Remove-ItemProperty -Path $winlogon -Name DefaultPassword -ErrorAction SilentlyContinue
    Remove-ItemProperty -Path $winlogon -Name AutoLogonCount -ErrorAction SilentlyContinue
    Write-Host '已取消 Windows 自動登入'
}

# 刪除 kiosk 帳號與其使用者設定檔
if ($RemoveKioskUser) {
    $user = Get-LocalUser -Name $RemoveKioskUser -ErrorAction SilentlyContinue
    if (-not $user) {
        Write-Host "找不到帳號：$RemoveKioskUser（略過）"
    } elseif ($user.SID.Value -eq [Security.Principal.WindowsIdentity]::GetCurrent().User.Value) {
        Write-Warning "無法刪除目前登入中的帳號 $RemoveKioskUser，請改用管理員帳號執行"
    } else {
        # 該帳號若仍登入中（例如切換使用者），先登出
        # quser 每行：使用者名稱 [工作階段名稱] 識別碼 狀態 ...（狀態文字依語系不同，只取第一個純數字欄位當識別碼）
        $line = @(quser 2>$null) | Where-Object { $_ -match "^\s*>?$([regex]::Escape($RemoveKioskUser))\s" } | Select-Object -First 1
        if ($line) {
            $sessionId = ($line.Trim().TrimStart('>') -split '\s+') | Select-Object -Skip 1 | Where-Object { $_ -match '^\d+$' } | Select-Object -First 1
            if ($sessionId) {
                logoff $sessionId
                Write-Host "已登出 $RemoveKioskUser（工作階段 $sessionId）"
                Start-Sleep -Seconds 3
            }
        }
        $userProfile = Get-CimInstance Win32_UserProfile | Where-Object { $_.SID -eq $user.SID.Value }
        Remove-LocalUser -Name $RemoveKioskUser
        Write-Host "已刪除帳號：$RemoveKioskUser"
        if ($userProfile) {
            try {
                $userProfile | Remove-CimInstance -ErrorAction Stop
                Write-Host "已刪除使用者設定檔：$($userProfile.LocalPath)"
            } catch {
                Write-Warning "無法刪除使用者設定檔 $($userProfile.LocalPath)，重新開機後可手動刪除：$($_.Exception.Message)"
            }
        }
    }
}

Write-Host ''
Write-Host "解除安裝完成。程式目錄未刪除：$projectDir"
Write-Host '確認不需要後可手動刪除整個目錄（.env 含 App 密鑰，刪除前請確認不需保留）'
