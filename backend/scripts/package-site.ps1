<#
.SYNOPSIS
  在主站（開發庫）把某個子站匯出成現場部署包（更新包／首次完整包）。

.DESCRIPTION
  1. 先在開發庫對該子站跑 site:migrate，驗證公版 + 專屬 migration 都能正常執行
  2. 執行 site:package 匯出到指定目錄（預設 storage/app/packages/...）
  3. 提示現場要執行的更新指令

.EXAMPLE
  .\scripts\package-site.ps1 vendor_a 2                        # 匯出更新包（site_id=2 用於預先驗證遷移）
  .\scripts\package-site.ps1 vendor_a 2 -Type full             # 首次完整包（全新現場才用！）
  .\scripts\package-site.ps1 vendor_a 2 -Output D:\deploy\vendor_a
  .\scripts\package-site.ps1 vendor_a -SkipMigrateCheck        # 不預先驗證遷移
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory, Position = 0)][string]$SiteCode,   # 子站代碼
    [Parameter(Position = 1)][int]$SiteId = 0,               # 子站 site_id（預先驗證遷移用）
    [ValidateSet('update', 'full')][string]$Type = 'update',
    [string]$Output = '',
    [switch]$SkipMigrateCheck
)

$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)

function Invoke-Step([string]$title, [scriptblock]$cmd) {
    Write-Host ""
    Write-Host "▶ $title" -ForegroundColor Cyan
    & $cmd
    if ($LASTEXITCODE -ne 0) {
        Write-Host "✘ 失敗：$title（結束代碼 $LASTEXITCODE），已中止。" -ForegroundColor Red
        exit $LASTEXITCODE
    }
}

if ($Type -eq 'full') {
    Write-Host '⚠ 首次完整包含全新的 APP_KEY/JWT 密鑰，只能用在「全新現場」，不可覆蓋已運行的現場！' -ForegroundColor Yellow
    $ans = Read-Host '確認要匯出首次完整包？(y/N)'
    if ($ans -notmatch '^[yY]') { Write-Host '已取消。'; exit 0 }
}

if (-not $SkipMigrateCheck) {
    if ($SiteId -gt 0) {
        Invoke-Step "預先驗證子站 $SiteId 的遷移（公版 + 專屬）" { php artisan site:migrate $SiteId }
    }
    else {
        Write-Host '（未帶 SiteId，略過預先驗證遷移）' -ForegroundColor DarkGray
    }
}

Invoke-Step "匯出 $SiteCode 的 $Type 部署包" {
    if ($Output) { php artisan site:package $SiteCode "--type=$Type" "--output=$Output" }
    else { php artisan site:package $SiteCode "--type=$Type" }
}

Write-Host ""
Write-Host '✔ 匯出完成。到現場後：' -ForegroundColor Green
if ($Type -eq 'update') {
    Write-Host '  1. 備份現場資料庫與程式目錄'
    Write-Host '  2. 把更新包覆蓋到現場程式目錄（不含 .env / storage / uploads）'
    Write-Host '  3. 在現場執行：  .\scripts\update-site.ps1   （Linux：./scripts/update-site.sh）'
}
else {
    Write-Host '  1. 調整 .env 的 DB_* 與 APP_URL'
    Write-Host '  2. 在現場執行：  .\scripts\update-site.ps1 -First   （Linux：./scripts/update-site.sh --first）'
}
