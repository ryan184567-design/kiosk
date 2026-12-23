<#
.SYNOPSIS
  在主站（開發庫）把某個子站匯出成現場部署包（更新包／首次完整包）。

.DESCRIPTION
  1. 先在開發庫對該子站跑 site:migrate，驗證公版 + 專屬 migration 都能正常執行
  2. 執行 site:package 匯出到指定目錄（預設 storage/app/packages/...）
  3. 提示現場要執行的更新指令

.EXAMPLE
  .\scripts\package-site.ps1 vendor_a                          # 匯出更新包（只需站代碼，會自動先驗證該站遷移）
  .\scripts\package-site.ps1 vendor_a -Type full               # 首次完整包（全新現場才用！）
  .\scripts\package-site.ps1 vendor_a -Output D:\deploy\vendor_a
  .\scripts\package-site.ps1 vendor_a -Offline                 # 離線包：附 vendor 與已編譯前端（給無網現場）
  .\scripts\package-site.ps1 vendor_a -SkipMigrateCheck        # 不預先驗證遷移
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory, Position = 0)][string]$SiteCode,   # 站代碼（sites.code）
    [ValidateSet('update', 'full')][string]$Type = 'update',
    [string]$Output = '',
    [switch]$SkipMigrateCheck,
    [switch]$Offline             # 離線包：在包內預先安裝 vendor（--no-dev）並編譯前端，給無網現場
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

if ($SiteCode -notmatch '^[a-z0-9_]+$') { throw "站代碼格式不正確：$SiteCode（只能是小寫英數與底線）" }

# 用站代碼查出 site_id（site:migrate 只吃編號），同時確認這個站存在
$siteId = ''
$out = php artisan tinker --execute="echo App\Hq\Site\Models\Site::query()->where('code','$SiteCode')->value('site_id');" 2>&1
if ($LASTEXITCODE -eq 0) { $siteId = "$($out | Select-Object -Last 1)".Trim() }
if ($siteId -notmatch '^\d+$') {
    Write-Host "✘ 找不到站代碼：$SiteCode（請確認主站資料庫有這個子站）" -ForegroundColor Red
    exit 1
}

if (-not $SkipMigrateCheck) {
    Invoke-Step "預先驗證 $SiteCode（site_id=$siteId）的遷移（公版 + 專屬）" { php artisan site:migrate $siteId }
}

Invoke-Step "匯出 $SiteCode 的 $Type 部署包" {
    if ($Output) { php artisan site:package $SiteCode "--type=$Type" "--output=$Output" }
    else { php artisan site:package $SiteCode "--type=$Type" }
}

# 離線包：在輸出目錄預先裝好 vendor、編譯前端（需要這台開發機有網路）
if ($Offline) {
    $pkgDir = $Output
    if (-not $pkgDir) {
        $pkgDir = (Get-ChildItem storage/app/packages -Directory -Filter "${SiteCode}_${Type}_*" |
            Sort-Object LastWriteTime -Descending | Select-Object -First 1).FullName
    }
    if (-not $pkgDir -or -not (Test-Path $pkgDir)) { throw '找不到剛匯出的部署包目錄，無法建立離線包。' }
    $pkgDir = (Resolve-Path $pkgDir).Path
    Write-Host ""
    Write-Host "▶ 建立離線包內容：$pkgDir" -ForegroundColor Cyan
    Push-Location $pkgDir
    try {
        # --no-scripts：包內還沒有 .env，不能執行 package:discover；現場 update-site 會補做
        Invoke-Step '包內 composer install（--no-dev）' { composer install --no-interaction --optimize-autoloader --no-dev --no-scripts }
        Invoke-Step '包內 npm ci' { npm ci }
        Invoke-Step '包內建置子站後台(admin)' { npm run admin:build }
        Invoke-Step '包內建置公司端口(company)' { npm run company:build }
        Invoke-Step '包內建置前台(vue)' { npm run vue:build }
        # node_modules 體積大又與平台有關，不隨包帶；現場離線時會直接使用已編譯的前端
        Remove-Item node_modules -Recurse -Force
    }
    finally { Pop-Location }
    Write-Host '（離線包含 vendor 與已編譯前端；dedicated 前台請另行建置）' -ForegroundColor DarkGray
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
