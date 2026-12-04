# 重新啟動 visitor-front 本機服務（例如替換 dist 後套用新版）
# 用法（以系統管理員身分開啟 PowerShell）：
#   powershell -ExecutionPolicy Bypass -File scripts\windows\restart-service.ps1
#
# 做法：結束 node 程序，由 start.bat 的重啟迴圈約 5 秒後自動重新啟動；
#       服務沒在執行時改為啟動工作排程。最後等待 /health 回應確認服務恢復。
# 訪客 / 櫃台畫面重新連線後會自動重新載入新版（訪客畫面在回到首頁時才載入，不中斷報到）。
param(
    [string]$TaskName = 'visitor-front',
    [int]$TimeoutSeconds = 60
)

$ErrorActionPreference = 'Stop'

$principal = New-Object Security.Principal.WindowsPrincipal([Security.Principal.WindowsIdentity]::GetCurrent())
if (-not $principal.IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)) {
    Write-Error '請以「系統管理員身分」執行 PowerShell 後再執行此腳本'
    exit 1
}

$task = Get-ScheduledTask -TaskName $TaskName -ErrorAction SilentlyContinue
if (-not $task) {
    Write-Error "找不到工作排程 $TaskName，請先執行 install-task.ps1 安裝服務"
    exit 1
}

# 讀取 .env 的 PORT
$projectDir = (Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$port = 3000
$envFile = Join-Path $projectDir '.env'
if (Test-Path $envFile) {
    $portLine = Get-Content $envFile | Where-Object { $_ -match '^\s*PORT\s*=\s*(\d+)' } | Select-Object -First 1
    if ($portLine -and ($portLine -match '(\d+)')) { $port = [int]$Matches[1] }
}

$healthUrl = "http://127.0.0.1:$port/health"
function Test-Health {
    try {
        $r = Invoke-WebRequest -Uri $healthUrl -UseBasicParsing -TimeoutSec 3
        return $r.StatusCode -eq 200
    } catch {
        return $false
    }
}

if ($task.State -eq 'Running') {
    $pids = Get-NetTCPConnection -LocalPort $port -State Listen -ErrorAction SilentlyContinue |
        Select-Object -ExpandProperty OwningProcess -Unique |
        Where-Object { (Get-Process -Id $_ -ErrorAction SilentlyContinue).ProcessName -eq 'node' }
    if ($pids) {
        $pids | ForEach-Object { Stop-Process -Id $_ -Force }
        Write-Host "已結束服務程序（PID $($pids -join ', ')），等待自動重新啟動…"
    } else {
        # 工作排程在執行但沒有 node 在監聽（可能正在重啟中），重新啟動整個工作排程
        Stop-ScheduledTask -TaskName $TaskName
        Start-Sleep -Seconds 2
        Start-ScheduledTask -TaskName $TaskName
        Write-Host '已重新啟動工作排程，等待服務啟動…'
    }
    Start-Sleep -Seconds 3
} else {
    Start-ScheduledTask -TaskName $TaskName
    Write-Host "工作排程原本未執行（$($task.State)），已啟動，等待服務啟動…"
}

$deadline = (Get-Date).AddSeconds($TimeoutSeconds)
while ((Get-Date) -lt $deadline) {
    if (Test-Health) {
        Write-Host "服務已恢復：$healthUrl"
        $versionFile = Join-Path $projectDir 'dist\version.json'
        if (Test-Path $versionFile) {
            $v = Get-Content $versionFile -Raw -Encoding UTF8 | ConvertFrom-Json
            Write-Host "  版本：$($v.version) $($v.revision)（建置時間 $($v.builtAt)）"
        }
        exit 0
    }
    Start-Sleep -Seconds 1
}

Write-Error "服務未在 $TimeoutSeconds 秒內恢復，請查看 $projectDir\logs\service.log"
exit 1
