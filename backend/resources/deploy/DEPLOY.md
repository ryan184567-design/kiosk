# {{site_name}}（{{site_code}}）現場單站部署說明

本目錄是由主站 `site:package`（見開發庫 README.MD 6.4）產生的**單站部署包**：程式碼結構與 SaaS 開發庫完全一致，
只保留本客戶自己的客製化目錄（其他客戶的客製化程式碼與主站專屬的 `app/Hq` 都不在包內）。

| 項目 | 值 |
| --- | --- |
| 部署包類型 | **{{package_type}}** |
| 站點代碼 | `{{site_code}}` |
| 站點編號（site_id） | `{{site_id}}` |
| 站點類型 | `{{site_type}}` |
| 前台 Vue 建置模式 | `{{vue_build_mode}}` |
| 資料庫名稱 | `{{db_name}}` |

## 0. 先確認部署包類型

| 類型 | 用途 | 包含 | 不包含 |
| --- | --- | --- | --- |
| 首次完整包（full） | **全新現場**第一次部署 | 程式碼、自動產生的 `.env`、`storage/` 空目錄骨架 | `vendor/`、`node_modules/`、上傳檔案 |
| 更新包（update） | **已在運行的現場**更新程式碼 | 程式碼 | `.env`、`storage/`、`public/uploads`、`vendor/`、`node_modules/` |

- 首次完整包的 `.env` 含新產生的 `APP_KEY`／JWT 密鑰，**不可覆蓋到已在運行的現場**，否則所有登入狀態與已加密資料會失效。
- 更新包不含任何現場資料，可直接覆蓋到現場程式目錄；覆蓋前仍請先備份（見第 9 點）。
- 更新包請跳過第 3、4 點的「首次部署」項目，其餘步驟相同。

## 1. 環境需求

- PHP 8.2（與開發環境同一條基線，見開發庫 DEVELOP.MD 2.1）
- MySQL 8.4（`utf8mb4` / `utf8mb4_unicode_ci`）
- Web 伺服器的 **DocumentRoot 指向本目錄的 `public/`**（不是專案根目錄）
- 需要可執行 `composer`（本部署包刻意不含 `vendor/`，見第 2 點）

## 2. 安裝相依套件

```bash
composer install --no-interaction --optimize-autoloader --no-dev
```

`vendor/` 不隨部署包附上，原因是「依賴由 composer 依 `composer.lock` 還原」才能保證與開發庫一致，
且可避免不同作業系統（Windows 開發 / Linux 上線）的二進位差異。

## 3. `.env`

**首次完整包**：已附一份**可直接使用的 `.env`**（由 `.env.example` 產生），匯出時已寫入：

- `APP_ENV=production`、`APP_DEBUG=false`、`API_DOCS_ENABLED=false`（關閉 `/docs`）
- `APP_KEY`、`JWT_SITE_SECRET`、`JWT_HQ_SECRET`：**匯出當下自動產生**，每個部署包都不同。
  這幾個值變更會讓既有登入狀態與已加密資料失效，部署後請勿隨意更換。
- `MULTI_SITE_ENABLED=false`、`SITE_TEMPLATE_NAMESPACE={{site_code}}`、`SITE_ID={{site_id}}`
- `DB_DATABASE={{db_name}}`

現場只需依實際狀況調整 `DB_HOST`、`DB_PORT`、`DB_USERNAME`、`DB_PASSWORD`、`APP_URL`。
`DB_USERNAME` 請填實際帳號（常見錯誤：把 `root` 打成 `rot`，症狀是 `SQLSTATE[HY000] [1045] Access denied`）。

**更新包**：不含 `.env`，沿用現場既有的 `.env`，不要更換 `APP_KEY`／JWT 密鑰。
若本次更新新增了設定項，請對照包內 `.env.example` 手動補進現場 `.env`。

`bootstrap/site_modules.php` 是匯出時產生的「已開通模塊清單」，兩種部署包都有，單站環境靠它判斷哪些模塊可用；
**請勿刪除或搬動**，否則所有模塊會被視為未開通，log 會出現 `單站模式找不到模塊開通清單` 的警告。
（舊版部署包放在 `storage/app/site_modules.php`，新位置存在時以新位置為準，舊檔可保留不需處理。）

### 訪客身分證留存（個資法）

訪客機掃描身分證後，系統可加密留存證件號碼（身分證／健保卡／護照）與證件影像；姓名不屬敏感資料，明文儲存。**預設關閉**，要開啟需在 `.env` 設定：

| 設定 | 說明 |
|---|---|
| `GUEST_ID_STORE_ENABLED` | 總開關，`true` 才留存；`false` 時訪客機傳來的身分證欄位一律忽略、不落地 |
| `GUEST_ID_ENCRYPT_KEY` | AES-256-GCM 專用金鑰。產生：`php -r "echo 'base64:'.base64_encode(random_bytes(32));"` |
| `GUEST_ID_ENCRYPT_PREVIOUS_KEYS` | 輪替金鑰時放舊金鑰（逗號分隔），舊資料仍可解密 |
| `GUEST_ID_IMAGE_MAX_KB` | 影像大小上限（解碼後），預設 1024 |

- **金鑰遺失＝已留存資料永久無法解密。** 請把金鑰另外備份，不要和資料庫備份放在同一處；也不要與 `APP_KEY` 混用。
- 加密影像存在 `storage/app/private/uploads/guest_id_images/`，不在 `public` 之下，網址無法直接存取；該目錄請納入備份與權限控管。
- 查看證件號碼／影像的權限碼為 `api.guest.idInfo`、`api.guest.idImage`，查看日誌為 `api.guest.idViewLogs`，
  只授權給後台（admin 端口）必要角色；執行 `php artisan permission:sync-api` 登記權限碼。
- 到期清除：既有「訪客資料清除設定」排程（`guest:data-clear`）會一併實體刪除身分證密文與加密影像檔；查看日誌依稽核需求保留。
- 更新程式後需執行資料庫遷移（新增 `guest_id_documents`、`guest_id_view_logs`）。

## 4. `storage/` 與目錄權限

首次完整包已附 `storage/` 空目錄骨架；更新包不含 `storage/`，沿用現場既有目錄。
不論哪種，若 `storage/` 底下缺目錄（例如解壓時漏掉），執行下列指令補齊（只新增缺少的目錄，不會動到既有檔案）：

```bash
php artisan site:storage-init
```

`storage/` 與 `bootstrap/cache/` 需可寫入，Linux 上通常需要：

```bash
chmod -R 775 storage bootstrap/cache
```

Windows（IIS／Apache 服務帳號）請確認 `storage` 與 `bootstrap/cache` 對服務執行身分有「修改」權限
（Laravel 會在**請求期間**寫入 Blade 編譯檔與 package manifest，此目錄不可寫會直接 500，
見第 7 點的實測案例）。

## 5. 資料庫

若現場資料庫是**全新空庫**（第一次部署）：

```bash
php artisan migrate --force
php artisan migrate --path=database/sites/{{site_code}}/migrations --force   # 這個目錄存在時才需要
```

若現場資料庫是**從開發庫匯入的既有資料**（一般情況，客戶資料已存在），跑 `migrate` 只會補上缺少的
遷移，不會清空資料；仍建議先在測試庫驗證。另外，正式部署**不要**執行 `migrate:fresh` 或
`db:seed`（baseline seed 會重建初始帳號／模組授權，需自行確認影響，見開發庫 DEVELOP.MD 6.6）。

遷移完成後（全新空庫，或更新包新增了 API），請同步權限碼目錄；後台「角色管理」的權限勾選樹
讀的就是 `permissions` 資料表，沒有同步就只會看到空的端口節點、無法勾選任何權限：

```bash
php artisan permission:sync-api
php artisan permission:sync-web
```

（單站模式不需要 `--site`。）

## 6. 前端建置（Node.js）

部署包含前端原始碼與 `package.json`／`package-lock.json`，但**不含 `node_modules/`**，也不保證附帶編譯產物
（`public/vue`、`public/admin-assets`、`public/company-assets` 在開發庫的 `.gitignore` 內）。現場需有 Node.js 18+，並執行：

```bash
npm ci
npm run admin:build      # 子站後台 → public/admin-assets（/admin）
npm run company:build    # 公司端口 → public/company-assets（/company，訪客模組各公司帳號登入）
npm run vue:build        # 前台共用建置 → public/vue
```

- `{{vue_build_mode}}` 為 `shared`（Tier 1/2）：只需上面三行。
- `{{vue_build_mode}}` 為 `dedicated`（Tier 3）：前台改用獨立建置，並輸出到 `public/vue`：

```bash
php artisan vue:build --site={{site_code}} --output=public/vue
```

- 單站部署包**沒有主站後台**（`hq`），不要執行 `npm run hq:build`。
- 若 `/admin` 出現 404，通常是 `admin:build` 沒跑；`/company` 出現 404 則是 `company:build` 沒跑（見 7.1）。

## 7. 上線前最後一步

```bash
php artisan config:cache     # 設定快取，正式環境建議開啟
php artisan view:cache       # Blade 編譯快取
php artisan route:cache      # 路由快取（Laravel 12 已支援含閉包的路由，可安心使用）
```

若日後修改 `.env`，記得再執行一次 `php artisan config:clear`（或重跑 `config:cache`）才生效。

### 注意：`optimize:clear` 之後要先重建 package manifest（實測踩過）

`php artisan optimize:clear`（連同 `clear-compiled`）會**刪掉** `bootstrap/cache/packages.php` 與
`bootstrap/cache/services.php`。這兩個檔案會被「第一個進來的 HTTP 請求」即時重建，因此：

- `bootstrap/cache` 目錄必須可寫（見第 4 點），否則請求會直接 500。
- 在 Windows 上，若同時有多個請求一起重建，`rename()` 會因為檔案被另一個行程佔用而失敗，
  症狀是頁面 500、`storage/logs/laravel-日期.log` 出現
  `rename(...bootstrap\cache\pacXXXX.tmp, ...bootstrap\cache/packages.php): 存取被拒 (code: 5)`。
  這是「清完快取後又被併發請求同時重建」造成的一次性問題，不是每次都會發生，但一發生就很難查。

因此**建議順序**是：先 `composer install`（會自動執行 `package:discover` 產生這兩個檔案）→
`php artisan config:cache`／`view:cache`／`route:cache` → 再開放對外存取。
若真的需要 `optimize:clear`，清完請補一道指令把 manifest 重建回來：

```bash
php artisan package:discover
```

## 7.1 常見錯誤排查（實際遇過的症狀）

| 症狀 | 原因 | 處理 |
| --- | --- | --- |
| 頁面 500，log 顯示 `Please provide a valid cache path` 或找不到 `storage/framework/views` | `storage/` 骨架缺目錄（首次部署誤用更新包，或解壓時漏掉） | 執行 `php artisan site:storage-init` 補齊，並確認可寫（見第 4 點） |
| 頁面 500，log 顯示 `No application encryption key has been specified` | `.env` 的 `APP_KEY` 是空的 | 執行 `php artisan key:generate`（首次完整包已自動產生；若是誤用更新包做首次部署，請改用首次完整包，或對照 `.env.example` 建立 `.env` 後執行 `key:generate`、`jwt:secret`） |
| 頁面 500，log 顯示 `SQLSTATE[HY000] [1045] Access denied for user 'xxx'@'localhost'` | `.env` 的 `DB_USERNAME`／`DB_PASSWORD` 打錯（實際遇過把 `root` 打成 `rot`） | 修正 `.env` 後執行 `php artisan config:clear` |
| 頁面 500，log 顯示 `rename(...bootstrap\cache\...): 存取被拒 (code: 5)` | 清完快取後多個請求同時重建 package manifest（見第 7 點） | 執行 `php artisan package:discover`，並確認 `bootstrap/cache` 可寫 |
| 頁面顯示「Class \"view\" does not exist」 | 上述 manifest 寫入失敗的連鎖反應（facade 別名沒註冊成功），不是 view 相關設定有問題 | 同上 |
| 頁面 500，log 顯示 `Class "App\Hq\SiteModule\Models\Module" not found` | 共用層依賴主站模塊表，但單站部署包不含 `app/Hq`（見開發庫 DEVELOP.MD 6.8 第 8 點、6.9 第 6 點） | 以最新更新包覆蓋程式碼，並確認 `bootstrap/site_modules.php` 存在 |
| 頁面 500，log 顯示 `Access denied for user ''@'localhost'`（帳號與資料庫名都是空的） | 執行期 `env()` 在 `config:cache` 後回傳 null（見開發庫 DEVELOP.MD 6.4 第 4 點） | 以最新更新包覆蓋程式碼，重新 `config:clear`／`config:cache` |
| `/admin` 404 或空白頁 | 子站後台 SPA 未建置 | 執行 `npm ci && npm run admin:build` |
| `/company` 404 或空白頁 | 公司端口 SPA 未建置 | 執行 `npm ci && npm run company:build` |
| 首頁 302 轉到 `/admin` | 正常行為（裸網域導向後台入口，見 `SpaFallbackController`） | 無需處理 |

## 8. 登入帳號

初始帳號沿用匯出前該子站在多站環境下已 seed 的帳密（見 `config/initial_accounts.php`、開發庫 DEVELOP.MD 6.3／6.12）。
若客戶資料庫是從開發庫匯入的，帳號即為開發庫上該站的帳號。
**上線後請立即更換初始密碼**，並確認 `.env` 中不再需要保留 `HQ_ADMIN_PASSWORD` 等 seed 用變數。

## 9. 後續維護

**一鍵更新（建議）**：覆蓋更新包後，在程式目錄執行：

```powershell
.\scripts\update-site.ps1        # Windows
./scripts/update-site.sh         # Linux
```

它會依序完成第 2、4、5、6、7 節（依賴、目錄、遷移、權限、前端建置、快取），任一步失敗就中止，不會動 `.env`、`storage/`、上傳檔案。

| 參數（Linux 寫成 `--first`） | 用途 |
| --- | --- |
| `-First` | 全新現場第一次部署 |
| `-Maintenance` | 更新期間自動進出維護模式 |
| `-Dedicated` | 前台建置模式為 `dedicated` |
| `-SkipBuild` | 沒改前端，略過建置 |
| `-Offline`／`-Online` | 強制離線／強制有網（預設自動偵測） |
| `-DbSeed` | 執行預設 `db:seed`（單站為 `SiteBaselineSeeder`；不加此參數就不會執行） |
| `-SeedClass 類別` | 明確指定要跑的 seeder（不加此參數就不會執行） |

**無網路的現場**：請向開發端索取「離線包」（匯出時加 `-Offline`，內含 `vendor/` 與已編譯前端）。
腳本偵測到無網會自動改用包內的 `vendor/` 與前端，不執行 `composer install`／`npm ci`。
用一般更新包且現場沒有 `vendor/` 時，腳本會報錯中止。

備份與驗收仍需人工。舊版部署包沒有 `scripts/`，請從新的更新包複製腳本過去一次。

- 更新程式碼時，請主站匯出此站的**更新包**（`site:package {{site_code}} --type=update`，見開發庫 README.MD 6.4），
  先備份現場資料庫與程式目錄，再把更新包覆蓋到現場程式目錄。更新包不含 `.env`、`storage/`、`public/uploads`，
  覆蓋時不會動到現場設定與上傳檔案；**不要用首次完整包更新**（它的 `.env` 會換掉現場的 `APP_KEY`／JWT 密鑰）。
  覆蓋後依第 2、5、6、7 節安裝依賴、執行遷移、重建前端及快取，再驗收主要功能。
- 若只手動更新公版目錄，覆蓋共用目錄（`app/Api`、`app/Support`、`resources/views/{module}`、`public/vue` 等）時，
  **不要**覆蓋 `app/Sites/{{site_code}}` 底下的客製化檔案（見開發庫 DEVELOP.MD 6.8 第 6 點）。
- 追加客製化：直接在 `app/Sites/{{site_code}}`、`resources/views/sites/{{site_code}}`、
  `resources/vue_src/src/site-overrides/{{site_code}}` 加檔案，操作方式與 SaaS 開發模式相同。
- 共用程式碼不可寫死判斷其他 `site_code` 的例外邏輯，否則這個部署包會失去「只服務單一客戶」的前提
  （見開發庫 DEVELOP.MD 6.8 第 7 點）。
