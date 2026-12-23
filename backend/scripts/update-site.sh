#!/usr/bin/env bash
# 現場單站部署（MULTI_SITE_ENABLED=false）一鍵更新腳本，Linux 版。
# 把更新包覆蓋到現場程式目錄之後執行；任一步驟失敗就中止。不會動 .env、storage、上傳檔案。
#
# 用法：
#   ./scripts/update-site.sh                 一般更新
#   ./scripts/update-site.sh --first         全新現場第一次部署
#   ./scripts/update-site.sh --dedicated     前台為 dedicated 建置（Tier 3）
#   ./scripts/update-site.sh --maintenance   更新期間進入維護模式
#   ./scripts/update-site.sh --skip-build    沒改前端時省時間
#   --db-seed                                    執行預設 db:seed（不加此參數＝不會執行）
#   --seed-class='Database\Seeders\DemoSeeder'  明確指定要跑的 seeder（可帶多次；不加＝不會執行）
#   --offline                                    強制離線模式（預設會自動偵測網路）
#   --online                                     強制視為有網（偵測誤判時用）
#   其他：--skip-deps、--skip-permission
set -euo pipefail

OFFLINE=0; ONLINE=0; SEED_CLASSES=(); DB_SEED=0; FIRST=0; DEDICATED=0; MAINT=0; SKIP_DEPS=0; SKIP_BUILD=0; SKIP_PERM=0
for arg in "$@"; do
  case "$arg" in
    --first) FIRST=1 ;;
    --offline) OFFLINE=1 ;;
    --online) ONLINE=1 ;;
    --db-seed) DB_SEED=1 ;;
    --seed-class=*) SEED_CLASSES+=("${arg#*=}") ;;
    --dedicated) DEDICATED=1 ;;
    --maintenance) MAINT=1 ;;
    --skip-deps) SKIP_DEPS=1 ;;
    --skip-build) SKIP_BUILD=1 ;;
    --skip-permission) SKIP_PERM=1 ;;
    -h|--help) sed -n '2,16p' "$0"; exit 0 ;;
    *) echo "未知參數：$arg" >&2; exit 2 ;;
  esac
done

cd "$(dirname "$0")/.."
START=$(date +%s)
DOWN=0

step() { echo; echo -e "\033[36m▶ $1\033[0m"; }
on_error() {
  echo -e "\033[31m✘ 更新失敗（第 $1 行），已中止。\033[0m" >&2
  [ "$DOWN" = 1 ] && echo -e "\033[33m⚠ 站台仍在維護模式，修正後請執行 php artisan up\033[0m" >&2
  exit 1
}
trap 'on_error $LINENO' ERR

[ -f artisan ] || { echo "找不到 artisan，請在部署目錄內執行。" >&2; exit 1; }
[ -f .env ] || { echo "找不到 .env：更新包不含 .env，請沿用現場原有的；首次部署請用完整包。" >&2; exit 1; }
if grep -qE '^MULTI_SITE_ENABLED=true' .env; then
  echo "這是多站環境（MULTI_SITE_ENABLED=true），請改用 update-dev.ps1。" >&2; exit 1
fi

SITE_CODE=$(grep -E '^SITE_TEMPLATE_NAMESPACE=' .env | head -1 | cut -d= -f2- | tr -d "\"' \r" || true)

if [ "$MAINT" = 1 ]; then step "進入維護模式"; php artisan down --retry=60; DOWN=1; fi

# 網路偵測：能連上 packagist 與 npm registry 才算有網（各等 3 秒）
has_network() {
  for h in repo.packagist.org registry.npmjs.org; do
    timeout 3 bash -c "exec 3<>/dev/tcp/$h/443" 2>/dev/null || return 1
  done
}
if [ "$OFFLINE" = 1 ]; then IS_OFFLINE=1
elif [ "$ONLINE" = 1 ]; then IS_OFFLINE=0
elif has_network; then IS_OFFLINE=0
else IS_OFFLINE=1; fi
CAN_BUILD=$(( 1 - SKIP_BUILD ))

if [ "$IS_OFFLINE" = 1 ]; then
  echo
  echo -e "\033[33m⚠ 離線模式：不執行 composer install／npm ci（npm ci 會先刪掉 node_modules，沒網路會把環境弄壞）。\033[0m"
  echo -e "\033[33m  沿用更新包內的 vendor 與已編譯的前端，請確認更新包是用 package-site --offline 匯出的離線包。\033[0m"
  if [ ! -f vendor/autoload.php ]; then
    echo "✘ 找不到 vendor/，離線無法安裝依賴。請改用離線更新包（內含 vendor），或把這台機器連上網路。" >&2; exit 1
  fi
  # 沒有 node_modules 就無法在現場編譯，改檢查更新包附的編譯產物
  if [ "$CAN_BUILD" = 1 ] && [ ! -d node_modules ]; then
    MISSING=""
    for d in public/admin-assets public/company-assets public/vue; do [ -d "$d" ] || MISSING="$MISSING $d"; done
    if [ -n "$MISSING" ]; then
      echo "✘ 離線且沒有 node_modules，更新包也沒有已編譯的前端：$MISSING" >&2; exit 1
    fi
    echo -e "\033[33m  沒有 node_modules：略過前端建置，沿用更新包內已編譯的前端。\033[0m"
    CAN_BUILD=0
  fi
elif [ "$SKIP_DEPS" = 0 ]; then
  step "composer install（正式環境）"
  composer install --no-interaction --optimize-autoloader --no-dev
  if [ "$CAN_BUILD" = 1 ]; then step "npm ci"; npm ci; fi
fi

step "補齊 storage 目錄骨架"
php artisan site:storage-init
chmod -R ug+rwX storage bootstrap/cache 2>/dev/null || true

step "公版資料庫遷移"
php artisan migrate --force
if [ -n "$SITE_CODE" ] && [ -d "database/sites/$SITE_CODE/migrations" ]; then
  step "站點 $SITE_CODE 專屬遷移"
  php artisan migrate --path="database/sites/$SITE_CODE/migrations" --force
fi

if [ "$DB_SEED" = 1 ]; then step "預設 db:seed（DatabaseSeeder）"; php artisan db:seed --force; fi
for cls in "${SEED_CLASSES[@]+"${SEED_CLASSES[@]}"}"; do
  step "執行 seeder：$cls"; php artisan db:seed --class="$cls" --force
done

if [ "$SKIP_PERM" = 0 ]; then
  step "同步 API 權限";  php artisan permission:sync-api
  step "同步 Web 權限";  php artisan permission:sync-web
fi

if [ "$CAN_BUILD" = 1 ]; then
  if [ "$DEDICATED" = 1 ] && [ -n "$SITE_CODE" ]; then
    step "建置前台（dedicated：$SITE_CODE）"; php artisan vue:build --site="$SITE_CODE" --output=public/vue
    step "建置子站後台(admin)";  npm run admin:build
    step "建置公司端口(company)"; npm run company:build
  else
    step "建置子站後台(admin)";  npm run admin:build
    step "建置公司端口(company)"; npm run company:build
    step "建置前台(vue)";         npm run vue:build
  fi
fi

step "清除所有快取";            php artisan optimize:clear
step "重建 package manifest";   php artisan package:discover
step "建立 config 快取";        php artisan config:cache
step "建立 route 快取";         php artisan route:cache
step "建立 view 快取";          php artisan view:cache

if [ "$MAINT" = 1 ]; then step "離開維護模式"; php artisan up; DOWN=0; fi

echo
echo -e "\033[32m✔ 現場更新完成（耗時 $(( $(date +%s) - START )) 秒），請驗收主要功能。\033[0m"
[ "$FIRST" = 1 ] && echo -e "\033[33m首次部署提醒：請確認 storage、bootstrap/cache 對 Web 服務帳號可寫，並立即更換初始密碼。\033[0m"
exit 0
