#!/usr/bin/env bash
# 在主站（開發庫）把某個子站匯出成現場部署包，功能與 package-site.ps1 相同。
#
# 用法：
#   ./scripts/package-site.sh vendor_a                        匯出更新包（只需站代碼，會自動先驗證該站遷移）
#   ./scripts/package-site.sh vendor_a --type=full            首次完整包（全新現場才用）
#   ./scripts/package-site.sh vendor_a --output=/data/x       指定輸出位置
#   ./scripts/package-site.sh vendor_a --offline              離線包：附 vendor 與已編譯前端（給無網現場）
#   ./scripts/package-site.sh vendor_a --skip-migrate-check   不預先驗證遷移
set -euo pipefail

[ $# -ge 1 ] || { sed -n '2,10p' "$0"; exit 2; }
SITE_CODE="$1"; shift
TYPE="update"; OUTPUT=""; SKIP_CHECK=0; OFFLINE=0
for arg in "$@"; do
  case "$arg" in
    --type=*) TYPE="${arg#*=}" ;;
    --output=*) OUTPUT="${arg#*=}" ;;
    --skip-migrate-check) SKIP_CHECK=1 ;;
    --offline) OFFLINE=1 ;;
    *) echo "未知參數：$arg" >&2; exit 2 ;;
  esac
done
[ "$TYPE" = update ] || [ "$TYPE" = full ] || { echo "--type 只能是 update 或 full" >&2; exit 2; }

cd "$(dirname "$0")/.."
step() { echo; echo -e "\033[36m▶ $1\033[0m"; }
trap 'echo -e "\033[31m✘ 匯出失敗（第 $LINENO 行），已中止。\033[0m" >&2' ERR

if [ "$TYPE" = full ]; then
  echo -e "\033[33m⚠ 首次完整包含全新的 APP_KEY/JWT 密鑰，只能用在全新現場，不可覆蓋已運行的現場！\033[0m"
  read -r -p "確認要匯出首次完整包？(y/N) " ans
  [[ "$ans" =~ ^[yY] ]] || { echo "已取消。"; exit 0; }
fi

[[ "$SITE_CODE" =~ ^[a-z0-9_]+$ ]] || { echo "站代碼格式不正確：$SITE_CODE（只能是小寫英數與底線）" >&2; exit 2; }

# 用站代碼查出 site_id（site:migrate 只吃編號），同時確認這個站存在
SITE_ID=$(php artisan tinker --execute="echo App\\Hq\\Site\\Models\\Site::query()->where('code','$SITE_CODE')->value('site_id');" 2>/dev/null | tail -1 | tr -d '[:space:]' || true)
[[ "$SITE_ID" =~ ^[0-9]+$ ]] || { echo "✘ 找不到站代碼：$SITE_CODE（請確認主站資料庫有這個子站）" >&2; exit 1; }

if [ "$SKIP_CHECK" = 0 ]; then
  step "預先驗證 $SITE_CODE（site_id=$SITE_ID）的遷移（公版 + 專屬）"; php artisan site:migrate "$SITE_ID"
fi

step "匯出 $SITE_CODE 的 $TYPE 部署包"
ARGS=("$SITE_CODE" "--type=$TYPE"); [ -n "$OUTPUT" ] && ARGS+=("--output=$OUTPUT")
php artisan site:package "${ARGS[@]}"

# 離線包：在輸出目錄預先裝好 vendor、編譯前端（需要這台開發機有網路）
if [ "$OFFLINE" = 1 ]; then
  PKG_DIR="$OUTPUT"
  if [ -z "$PKG_DIR" ]; then
    PKG_DIR=$(ls -dt storage/app/packages/"${SITE_CODE}_${TYPE}_"* 2>/dev/null | head -1 || true)
  fi
  [ -n "$PKG_DIR" ] && [ -d "$PKG_DIR" ] || { echo "找不到剛匯出的部署包目錄，無法建立離線包。" >&2; exit 1; }
  PKG_DIR=$(cd "$PKG_DIR" && pwd)
  step "建立離線包內容：$PKG_DIR"
  (
    cd "$PKG_DIR"
    # --no-scripts：包內還沒有 .env，不能執行 package:discover；現場 update-site 會補做
    composer install --no-interaction --optimize-autoloader --no-dev --no-scripts
    npm ci
    npm run admin:build; npm run company:build; npm run vue:build
    rm -rf node_modules   # 體積大又與平台有關，不隨包帶
  )
  echo "（離線包含 vendor 與已編譯前端；dedicated 前台請另行建置）"
fi

echo
echo -e "\033[32m✔ 匯出完成。到現場後執行 ./scripts/update-site.sh（首次部署加 --first）\033[0m"
