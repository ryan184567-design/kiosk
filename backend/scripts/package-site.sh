#!/usr/bin/env bash
# 在主站（開發庫）把某個子站匯出成現場部署包，功能與 package-site.ps1 相同。
#
# 用法：
#   ./scripts/package-site.sh vendor_a 2                      匯出更新包（2=site_id，先驗證遷移）
#   ./scripts/package-site.sh vendor_a 2 --type=full          首次完整包（全新現場才用）
#   ./scripts/package-site.sh vendor_a 2 --output=/data/x     指定輸出位置
#   ./scripts/package-site.sh vendor_a --skip-migrate-check   不預先驗證遷移
set -euo pipefail

[ $# -ge 1 ] || { sed -n '2,9p' "$0"; exit 2; }
SITE_CODE="$1"; shift
SITE_ID=""; TYPE="update"; OUTPUT=""; SKIP_CHECK=0
for arg in "$@"; do
  case "$arg" in
    --type=*) TYPE="${arg#*=}" ;;
    --output=*) OUTPUT="${arg#*=}" ;;
    --skip-migrate-check) SKIP_CHECK=1 ;;
    [0-9]*) SITE_ID="$arg" ;;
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

if [ "$SKIP_CHECK" = 0 ] && [ -n "$SITE_ID" ]; then
  step "預先驗證子站 $SITE_ID 的遷移（公版 + 專屬）"; php artisan site:migrate "$SITE_ID"
fi

step "匯出 $SITE_CODE 的 $TYPE 部署包"
ARGS=("$SITE_CODE" "--type=$TYPE"); [ -n "$OUTPUT" ] && ARGS+=("--output=$OUTPUT")
php artisan site:package "${ARGS[@]}"

echo
echo -e "\033[32m✔ 匯出完成。到現場後執行 ./scripts/update-site.sh（首次部署加 --first）\033[0m"
