<#
.SYNOPSIS
  現場單站部署（MULTI_SITE_ENABLED=false）一鍵更新腳本，Windows 版。

.DESCRIPTION
  把更新包覆蓋到現場程式目錄之後執行。依序：套件安裝 → 資料庫遷移 → 權限同步
  → 前端建置 → 清快取、重建 manifest、建立正式環境快取。
  任一步驟失敗就中止。不會動 .env、storage、上傳檔案。

.EXAMPLE
  .\scripts\update-site.ps1                  # 一般更新
  .\scripts\update-site.ps1 -First           # 全新現場第一次部署（補 storage 骨架）
  .\scripts\update-site.ps1 -Dedicated       # 前台為 dedicated 建置（Tier 3）
  .\scripts\update-site.ps1 -Maintenance     # 更新期間進入維護模式
  .\scripts\update-site.ps1 -SkipBuild       # 沒改前端時省時間
  .\scripts\update-site.ps1 -Offline         # 強制離線模式（預設會自動偵測網路）
  .\scripts\update-site.ps1 -Online          # 強制視為有網（偵測誤判，例如只能走內部鏡像站時）
  .\scripts\update-site.ps1 -DbSeed         # 執行預設 db:seed（DatabaseSeeder → SiteBaselineSeeder）
  .\scripts\update-site.ps1 -SeedClass 'Database\Seeders\DemoSeeder'   # 明確指定要跑的 seeder
#>
[CmdletBinding()]
param(
    [switch]$First,         # 首次部署
    [switch]$Dedicated,     # 前台 vue_build_mode=dedicated（見 DEPLOY.md 第 6 點）
    [switch]$Maintenance,   # 更新期間 artisan down / up
    [switch]$SkipDeps,
    [switch]$SkipBuild,
    [switch]$SkipPermission,
    [switch]$Offline,       # 強制離線：不執行 composer/npm 安裝，沿用更新包內的 vendor 與已編譯前端
    [switch]$Online,        # 強制有網：略過網路偵測
    [switch]$DbSeed,             # 執行預設 php artisan db:seed（不加此參數＝不會執行）
    [string[]]$SeedClass = @()   # 明確指定要跑的 seeder（不加此參數＝不會執行，見 DEPLOY.md 第 5 點）
)

$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)
$script:Start = Get-Date
$script:Down = $false

function Invoke-Step([string]$title, [scriptblock]$cmd) {
    Write-Host ""
    Write-Host "▶ $title" -ForegroundColor Cyan
    & $cmd
    if ($LASTEXITCODE -ne 0) {
        Write-Host "✘ 失敗：$title（結束代碼 $LASTEXITCODE）。" -ForegroundColor Red
        if ($script:Down) { Write-Host '⚠ 站台仍在維護模式，修正後請執行 php artisan up' -ForegroundColor Yellow }
        exit $LASTEXITCODE
    }
}

# 網路偵測：能連上 packagist 與 npm registry 才算有網（各等 3 秒）
function Test-Network {
    foreach ($h in 'repo.packagist.org', 'registry.npmjs.org') {
        try {
            $c = New-Object Net.Sockets.TcpClient
            $a = $c.BeginConnect($h, 443, $null, $null)
            $ok = $a.AsyncWaitHandle.WaitOne(3000)
            if ($ok) { $c.EndConnect($a) }
            $c.Close()
            if (-not $ok) { return $false }
        }
        catch { return $false }
    }
    return $true
}

if (-not (Test-Path artisan)) { throw '找不到 artisan，請在部署目錄內執行。' }
if (-not (Test-Path .env)) { throw '找不到 .env：更新包不含 .env，請沿用現場原有的；首次部署請用完整包。' }
if (Select-String -Path .env -Pattern '^MULTI_SITE_ENABLED=true' -Quiet) {
    Write-Host '✘ 這是多站環境（MULTI_SITE_ENABLED=true），請改用 update-dev.ps1。' -ForegroundColor Red
    exit 1
}

# 站點代碼：用來判斷有沒有專屬 migration
$siteCode = ''
$m = Select-String -Path .env -Pattern '^SITE_TEMPLATE_NAMESPACE=(.+)$'
if ($m) { $siteCode = $m.Matches[0].Groups[1].Value.Trim('"', "'", ' ') }

if ($Maintenance) {
    Invoke-Step '進入維護模式' { php artisan down --retry=60 }
    $script:Down = $true
}

# 1. 套件（生產環境：不裝開發套件）
$isOffline = if ($Offline) { $true } elseif ($Online) { $false } else { -not (Test-Network) }
$canBuild = -not $SkipBuild

if ($isOffline) {
    Write-Host ''
    Write-Host '⚠ 離線模式：不執行 composer install／npm ci（npm ci 會先刪掉 node_modules，沒網路會把環境弄壞）。' -ForegroundColor Yellow
    Write-Host '  沿用更新包內的 vendor 與已編譯的前端，請確認更新包是用 package-site -Offline 匯出的離線包。' -ForegroundColor Yellow
    if (-not (Test-Path vendor/autoload.php)) {
        Write-Host '✘ 找不到 vendor/，離線無法安裝依賴。請改用離線更新包（內含 vendor），或把這台機器連上網路。' -ForegroundColor Red
        exit 1
    }
    # 沒有 node_modules 就無法在現場編譯，改檢查更新包附的編譯產物
    if ($canBuild -and -not (Test-Path node_modules)) {
        $missing = @('public/admin-assets', 'public/company-assets', 'public/vue') | Where-Object { -not (Test-Path $_) }
        if ($missing) {
            Write-Host "✘ 離線且沒有 node_modules，更新包也沒有已編譯的前端：$($missing -join '、')" -ForegroundColor Red
            exit 1
        }
        Write-Host '  沒有 node_modules：略過前端建置，沿用更新包內已編譯的前端。' -ForegroundColor Yellow
        $canBuild = $false
    }
}
elseif (-not $SkipDeps) {
    Invoke-Step 'composer install（正式環境）' { composer install --no-interaction --optimize-autoloader --no-dev }
    if ($canBuild) { Invoke-Step 'npm ci' { npm ci } }
}

# 2. 補 storage 骨架（只新增缺少的，可重複執行）
Invoke-Step '補齊 storage 目錄骨架' { php artisan site:storage-init }

# 3. 資料庫（正式環境絕對不跑 migrate:fresh / db:seed）
Invoke-Step '公版資料庫遷移' { php artisan migrate --force }
if ($siteCode -and (Test-Path "database/sites/$siteCode/migrations")) {
    Invoke-Step "站點 $siteCode 專屬遷移" { php artisan migrate "--path=database/sites/$siteCode/migrations" --force }
}

# 3.1 只跑明確指定的 seeder（正式環境預設不 seed，baseline seed 會重建初始帳號／模組授權）
if ($DbSeed) {
    Invoke-Step '預設 db:seed（DatabaseSeeder）' { php artisan db:seed --force }
}
foreach ($cls in $SeedClass) {
    Invoke-Step "執行 seeder：$cls" { php artisan db:seed "--class=$cls" --force }
}

# 4. 權限碼目錄（單站模式不需要 --site）
if (-not $SkipPermission) {
    Invoke-Step '同步 API 權限' { php artisan permission:sync-api }
    Invoke-Step '同步 Web 權限' { php artisan permission:sync-web }
}

# 5. 前端（單站包沒有主站後台 hq，不要建）
if ($canBuild) {
    if ($Dedicated -and $siteCode) {
        Invoke-Step "建置前台（dedicated：$siteCode）" { php artisan vue:build "--site=$siteCode" --output=public/vue }
        Invoke-Step '建置子站後台(admin)' { npm run admin:build }
        Invoke-Step '建置公司端口(company)' { npm run company:build }
    }
    else {
        Invoke-Step '建置子站後台(admin)' { npm run admin:build }
        Invoke-Step '建置公司端口(company)' { npm run company:build }
        Invoke-Step '建置前台(vue)' { npm run vue:build }
    }
}

# 6. 快取：先清、補 manifest、再建（順序不可顛倒，見 DEPLOY.md 第 7 點）
Invoke-Step '清除所有快取' { php artisan optimize:clear }
Invoke-Step '重建 package manifest' { php artisan package:discover }
Invoke-Step '建立 config 快取（.env 生效）' { php artisan config:cache }
Invoke-Step '建立 route 快取' { php artisan route:cache }
Invoke-Step '建立 view 快取' { php artisan view:cache }

if ($Maintenance) {
    Invoke-Step '離開維護模式' { php artisan up }
    $script:Down = $false
}

$sec = [int]((Get-Date) - $script:Start).TotalSeconds
Write-Host ""
Write-Host "✔ 現場更新完成（耗時 ${sec} 秒），請驗收主要功能。" -ForegroundColor Green
if ($First) {
    Write-Host '首次部署提醒：請確認 storage、bootstrap/cache 對服務帳號可寫，並立即更換初始密碼。' -ForegroundColor Yellow
}
