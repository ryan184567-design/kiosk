<#
.SYNOPSIS
  開發環境（多站模式：主站 hq + 子站）一鍵更新腳本。

.DESCRIPTION
  依序執行：git pull → composer/npm 套件 → 主站與子站資料庫遷移 → 模塊/選單/權限同步
  → swagger → 前端建置（子站前台/後台/公司端口 + 主站後台）→ 清除快取並重建 package manifest。
  任一步驟失敗就立即中止，不會往下跑。重複執行沒有副作用。

.EXAMPLE
  .\scripts\update-dev.ps1                 # 日常更新（拉完程式碼後直接跑）
  .\scripts\update-dev.ps1 -Pull           # 先 git pull 再更新
  .\scripts\update-dev.ps1 -Seed           # 同時重跑 SiteBaselineSeeder（對方改了端口/選單分組/字典時）
  .\scripts\update-dev.ps1 -SkipDbSeed     # 不執行預設 db:seed（預設每次都會執行，多站模式 = 主站 HqDatabaseSeeder）
  .\scripts\update-dev.ps1 -SeedClass 'Database\Seeders\DemoSeeder'   # 範例/自訂 seeder（沒掛在 DatabaseSeeder 的）
  .\scripts\update-dev.ps1 -SkipBuild      # 只改後端，不重建前端（省時間）
  .\scripts\update-dev.ps1 -Sites 1,2,3    # 權限同步要涵蓋多個子站
  .\scripts\update-dev.ps1 -Only Db,Perm   # 只跑指定階段
#>
[CmdletBinding()]
param(
    [switch]$Pull,                 # 先執行 git pull
    [switch]$ForceDeps,            # 強制重裝 composer/npm（預設只在 lock 檔變動時才裝）
    [switch]$SkipDeps,             # 完全跳過套件安裝
    [switch]$SkipBuild,            # 跳過前端建置
    [switch]$SkipSwagger,          # 跳過 swagger:generate
    [switch]$Seed,                 # 重跑 SiteBaselineSeeder（所有子站）
    [switch]$SkipDbSeed,           # 不執行預設 php artisan db:seed（不加此參數＝每次都會執行）
    [string[]]$SeedClass = @(),    # 額外的子站 seeder 類別（範例資料等沒掛在 DatabaseSeeder 的），可多個
    [switch]$Cache,                # 最後改為 config/route/view:cache（開發環境預設只清除不快取）
    [int[]]$Sites = @(1),          # 權限／swagger 要同步的子站 site_id
    [string]$Admin = 'admin',      # 權限併入哪個帳號的角色
    [ValidateSet('Deps', 'Db', 'Perm', 'Build', 'Cache')]
    [string[]]$Only                # 只跑指定階段（Deps、Db、Perm、Build、Cache）
)

$ErrorActionPreference = 'Stop'
Set-Location (Split-Path -Parent $PSScriptRoot)   # 切到 backend 根目錄
$script:Start = Get-Date

function Test-Stage([string]$name) { return (-not $Only) -or ($Only -contains $name) }

function Invoke-Step([string]$title, [scriptblock]$cmd) {
    Write-Host ""
    Write-Host "▶ $title" -ForegroundColor Cyan
    & $cmd
    if ($LASTEXITCODE -ne 0) {
        Write-Host "✘ 失敗：$title（結束代碼 $LASTEXITCODE），已中止。" -ForegroundColor Red
        exit $LASTEXITCODE
    }
}

if (-not (Test-Path artisan)) { throw '找不到 artisan，請在 backend 專案內執行。' }
if (-not (Test-Path .env)) { throw '找不到 .env，請先由 .env.example 建立。' }
if ((Select-String -Path .env -Pattern '^MULTI_SITE_ENABLED=true' -Quiet) -eq $false) {
    Write-Host '⚠ .env 的 MULTI_SITE_ENABLED 不是 true，此腳本是給多站開發模式用的；單站請用 update-site.ps1。' -ForegroundColor Yellow
    exit 1
}

# ───────── 0. 取得最新程式碼 ─────────
if ($Pull) {
    Invoke-Step 'git pull' { git pull --ff-only }
}

# ───────── 1. 套件（lock 檔有變才裝） ─────────
if ((Test-Stage 'Deps') -and -not $SkipDeps) {
    $hashFile = 'storage/framework/.update-deps-hash'
    $lockHash = (Get-FileHash composer.lock).Hash + (Get-FileHash package-lock.json).Hash
    $oldHash = if (Test-Path $hashFile) { (Get-Content $hashFile -Raw).Trim() } else { '' }

    if ($ForceDeps -or $lockHash -ne $oldHash -or -not (Test-Path vendor) -or -not (Test-Path node_modules)) {
        Invoke-Step 'composer install' { composer install --no-interaction }
        Invoke-Step 'npm install' { npm install }
        Set-Content -Path $hashFile -Value $lockHash -NoNewline
    }
    else {
        Write-Host ''
        Write-Host '▶ 套件：composer.lock / package-lock.json 沒有變動，略過（要強制重裝請加 -ForceDeps）' -ForegroundColor DarkGray
    }
}

# ───────── 2. 資料庫（先主站、再所有子站） ─────────
if (Test-Stage 'Db') {
    Invoke-Step '主站資料庫遷移（database/hq/migrations）' { php artisan migrate --force }
    Invoke-Step '所有子站資料庫遷移（公版 + 客製化專屬）' { php artisan site:migrate --all }
    if ($Seed) {
        Invoke-Step '重跑 SiteBaselineSeeder（端口、選單分組、設定項、字典）' {
            php artisan site:migrate --all '--seed=Database\Seeders\SiteBaselineSeeder'
        }
    }
}

# 預設 db:seed（DatabaseSeeder）與額外 seeder
if ((Test-Stage 'Db') -and -not $SkipDbSeed) {
    Invoke-Step '預設 db:seed（DatabaseSeeder → 多站模式為主站 HqDatabaseSeeder）' { php artisan db:seed --force }
}
if (Test-Stage 'Db') {
    foreach ($cls in $SeedClass) {
        Invoke-Step "所有子站 seed：$cls" { php artisan site:migrate --all "--seed=$cls" }
    }
}

# ───────── 3. 模塊／選單／權限／API 文件（必須在遷移之後） ─────────
if (Test-Stage 'Perm') {
    Invoke-Step '同步模塊與各子站選單（module:sync）' { php artisan module:sync }
    foreach ($id in $Sites) {
        Invoke-Step "同步 API 權限（子站 $id）" { php artisan permission:sync-api "--site=$id" "--assign-admin=$Admin" }
        Invoke-Step "同步 Web 權限（子站 $id）" { php artisan permission:sync-web "--site=$id" "--assign-admin=$Admin" }
        if (-not $SkipSwagger) {
            Invoke-Step "產生 OpenAPI 文件（子站 $id）" { php artisan swagger:generate --pretty "--site=$id" }
        }
    }
}

# ───────── 4. 前端建置 ─────────
if ((Test-Stage 'Build') -and -not $SkipBuild) {
    Invoke-Step '建置子站前台 + 子站後台(admin) + 公司端口(company)' { php artisan vue:build }
    Invoke-Step '建置主站後台(hq)' { npm run hq:build }
}

# ───────── 5. 補目錄、清快取、重建 manifest ─────────
if (Test-Stage 'Cache') {
    Invoke-Step '補齊 storage 目錄骨架' { php artisan site:storage-init }
    Invoke-Step '清除所有快取（.env/config、路由、view、事件）' { php artisan optimize:clear }
    # optimize:clear 會刪掉 bootstrap/cache 的 manifest，一定要補回，否則併發請求會 500
    Invoke-Step '重建 package manifest' { php artisan package:discover }
    if ($Cache) {
        Invoke-Step '建立 config 快取' { php artisan config:cache }
        Invoke-Step '建立 route 快取' { php artisan route:cache }
        Invoke-Step '建立 view 快取' { php artisan view:cache }
    }
}

$sec = [int]((Get-Date) - $script:Start).TotalSeconds
Write-Host ""
Write-Host "✔ 更新完成（耗時 ${sec} 秒）" -ForegroundColor Green
