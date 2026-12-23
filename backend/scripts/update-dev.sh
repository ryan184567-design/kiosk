#!/usr/bin/env bash
# 開發環境（多站模式：主站 hq + 子站）一鍵更新腳本，Linux/macOS 版。
# 功能與 update-dev.ps1 相同；任一步驟失敗就中止，重複執行沒有副作用。
#
# 用法：
#   ./scripts/update-dev.sh                  日常更新
#   ./scripts/update-dev.sh --pull           先 git pull 再更新
#   ./scripts/update-dev.sh --seed           重跑 SiteBaselineSeeder
#   ./scripts/update-dev.sh --skip-db-seed   不執行預設 db:seed（預設每次都會執行，多站模式 = 主站 HqDatabaseSeeder）
#   ./scripts/update-dev.sh --seed-class='Database\Seeders\DemoSeeder'   範例/自訂 seeder（可重複帶多次）
#   ./scripts/update-dev.sh --skip-build     只改後端，不重建前端
#   ./scripts/update-dev.sh --sites=1,2,3    權限同步涵蓋多個子站（預設 1）
#   ./scripts/update-dev.sh --only=db,perm   只跑指定階段（deps,db,perm,build,cache）
# 其他：--force-deps、--skip-deps、--skip-swagger、--cache、--admin=帳號
set -euo pipefail

PULL=0; FORCE_DEPS=0; SKIP_DEPS=0; SKIP_BUILD=0; SKIP_SWAGGER=0; SEED=0; CACHE=0
DB_SEED=1; SEED_CLASSES=()
SITES="1"; ADMIN="admin"; ONLY=""
for arg in "$@"; do
  case "$arg" in
    --pull) PULL=1 ;;
    --force-deps) FORCE_DEPS=1 ;;
    --skip-deps) SKIP_DEPS=1 ;;
    --skip-build) SKIP_BUILD=1 ;;
    --skip-swagger) SKIP_SWAGGER=1 ;;
    --seed) SEED=1 ;;
    --skip-db-seed) DB_SEED=0 ;;
    --seed-class=*) SEED_CLASSES+=("${arg#*=}") ;;
    --cache) CACHE=1 ;;
    --sites=*) SITES="${arg#*=}" ;;
    --admin=*) ADMIN="${arg#*=}" ;;
    --only=*) ONLY=",${arg#*=}," ;;
    -h|--help) sed -n '2,15p' "$0"; exit 0 ;;
    *) echo "未知參數：$arg" >&2; exit 2 ;;
  esac
done

cd "$(dirname "$0")/.."
START=$(date +%s)

step() { echo; echo -e "\033[36m▶ $1\033[0m"; }
stage() { [ -z "$ONLY" ] || [[ "$ONLY" == *",$1,"* ]]; }
trap 'echo -e "\033[31m✘ 更新失敗（第 $LINENO 行），已中止。\033[0m" >&2' ERR

[ -f artisan ] || { echo "找不到 artisan，請在 backend 專案內執行。" >&2; exit 1; }
[ -f .env ] || { echo "找不到 .env，請先由 .env.example 建立。" >&2; exit 1; }
grep -qE '^MULTI_SITE_ENABLED=true' .env || {
  echo "⚠ .env 的 MULTI_SITE_ENABLED 不是 true，此腳本給多站開發模式用；單站請用 update-site.sh。" >&2; exit 1; }

# 0. 取得最新程式碼
if [ "$PULL" = 1 ]; then step "git pull"; git pull --ff-only; fi

# 1. 套件（lock 檔有變才裝）
if stage deps && [ "$SKIP_DEPS" = 0 ]; then
  HASH_FILE="storage/framework/.update-deps-hash"
  NEW_HASH=$(cat composer.lock package-lock.json | sha256sum | cut -d' ' -f1)
  OLD_HASH=$(cat "$HASH_FILE" 2>/dev/null || true)
  if [ "$FORCE_DEPS" = 1 ] || [ "$NEW_HASH" != "$OLD_HASH" ] || [ ! -d vendor ] || [ ! -d node_modules ]; then
    step "composer install"; composer install --no-interaction
    step "npm install";      npm install
    printf '%s' "$NEW_HASH" > "$HASH_FILE"
  else
    echo; echo "▶ 套件：lock 檔沒有變動，略過（要強制重裝請加 --force-deps）"
  fi
fi

# 2. 資料庫（先主站、再所有子站）
if stage db; then
  step "主站資料庫遷移（database/hq/migrations）"; php artisan migrate --force
  step "所有子站資料庫遷移（公版 + 客製化專屬）";   php artisan site:migrate --all
  if [ "$SEED" = 1 ]; then
    step "重跑 SiteBaselineSeeder"
    php artisan site:migrate --all '--seed=Database\Seeders\SiteBaselineSeeder'
  fi
fi

# 預設 db:seed（DatabaseSeeder）與額外 seeder
if stage db && [ "$DB_SEED" = 1 ]; then
  step "預設 db:seed（DatabaseSeeder → 多站模式為主站 HqDatabaseSeeder）"
  php artisan db:seed --force
fi
if stage db; then
  for cls in "${SEED_CLASSES[@]+"${SEED_CLASSES[@]}"}"; do
    step "所有子站 seed：$cls"; php artisan site:migrate --all "--seed=$cls"
  done
fi

# 3. 模塊／選單／權限／API 文件（必須在遷移之後）
if stage perm; then
  step "同步模塊與各子站選單（module:sync）"; php artisan module:sync
  IFS=',' read -ra SITE_IDS <<< "$SITES"
  for id in "${SITE_IDS[@]}"; do
    step "同步 API 權限（子站 $id）"; php artisan permission:sync-api --site="$id" --assign-admin="$ADMIN"
    step "同步 Web 權限（子站 $id）"; php artisan permission:sync-web --site="$id" --assign-admin="$ADMIN"
    if [ "$SKIP_SWAGGER" = 0 ]; then
      step "產生 OpenAPI 文件（子站 $id）"; php artisan swagger:generate --pretty --site="$id"
    fi
  done
fi

# 4. 前端建置
if stage build && [ "$SKIP_BUILD" = 0 ]; then
  step "建置子站前台 + 子站後台(admin) + 公司端口(company)"; php artisan vue:build
  step "建置主站後台(hq)"; npm run hq:build
fi

# 5. 補目錄、清快取、重建 manifest
if stage cache; then
  step "補齊 storage 目錄骨架"; php artisan site:storage-init
  step "清除所有快取";          php artisan optimize:clear
  step "重建 package manifest"; php artisan package:discover
  if [ "$CACHE" = 1 ]; then
    step "建立 config／route／view 快取"
    php artisan config:cache; php artisan route:cache; php artisan view:cache
  fi
fi

echo
echo -e "\033[32m✔ 更新完成（耗時 $(( $(date +%s) - START )) 秒）\033[0m"
