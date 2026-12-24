# visitor-front

訪客機（Kiosk）報到導覽介面。Vue 3 + Ant Design Vue 4 + Vite 前端專案，正式環境由 Node.js (Express) 提供網頁服務，支援 Windows / Linux，並可設定開機自動啟動。不使用 Docker。

## 報到流程

首頁 `/`（`src/views/HomeView.vue`）：選擇有預約 / 無預約、切換語系（中文 / English / 日本語）。

### 有預約訪客

報到後取得訪客證，即可進入大樓。

| 步驟 | 路徑 | 畫面 | 檔案 |
| --- | --- | --- | --- |
| ② | `/appointment` | 掃描 QR Code 或以數字鍵盤輸入速通碼（QR Code 內容即為速通碼，預設 10 碼數字） | `src/views/AppointmentScanView.vue` |
| ③ | `/appointment/verifying` | 系統驗證中（失敗顯示查無預約） | `src/views/VerifyingView.vue` |
| ④ | `/appointment/verified` | 驗證通過，2 秒後自動下一步 | `src/views/VerifiedView.vue` |
| ⑤ | `/identity` | 身份驗證：插入證件自動掃描辨識（Plustek，見〈證件掃描器〉；可手動輸入）；人臉辨識目前註解停用，兩者擇一即可 | `src/views/IdentityView.vue` |
| ⑤-1 | `/locker` | 證件存放：**訪客自行點選可使用的格位**，放入證件後按「確認存放」，顯示格號後自動進入下一步 | `src/views/LockerView.vue` |
| ⑥ | `/agreement` | 訪客須知與同意條款 | `src/views/AgreementView.vue` |
| ⑦ | `/printing` | 列印訪客證，完成後通知員工 | `src/views/PrintingView.vue` |
| ⑧ | `/notified` | 已通知被拜訪員工，10 秒後回首頁 | `src/views/NotifiedView.vue` |

### 無預約訪客

自助登記後系統通知受訪公司，待受訪公司同意後訪客始可進入大樓。

| 步驟 | 路徑 | 畫面 | 檔案 |
| --- | --- | --- | --- |
| ② | `/walk-in` | 選擇到訪樓層 | `src/views/walkin/FloorView.vue` |
| ③ | `/walk-in/company` | 選擇受訪公司（可搜尋） | `src/views/walkin/CompanyView.vue` |
| ④ | `/walk-in/form` | 填寫姓名、手機、Email、訪客公司、拜訪事由 | `src/views/walkin/FormView.vue` |
| ⑤ | `/walk-in/done` | 已通知受訪公司，15 秒後回首頁 | `src/views/walkin/DoneView.vue` |

- 路由守衛：未完成前一步驟時直接輸入網址會被導回首頁（`src/router/index.js`）。
- 閒置重置：無操作 `VITE_IDLE_SECONDS` 秒（預設 120）自動清除資料、恢復中文並回首頁。
- QR Code 掃描器：支援「鍵盤模擬」型掃描器（快速輸入 + Enter），在步驟 ② 畫面直接掃描即可。
- 多語系文字：`src/i18n/locales/`。

### 雙螢幕：訪客螢幕（前方）＋ 櫃台螢幕（後方）

同一台電腦接兩個螢幕，各開一個全螢幕視窗：

| 畫面 | 網址 | 操作者 | 功能 |
| --- | --- | --- | --- |
| 訪客螢幕 | `/` | 訪客 | 上述所有報到步驟 |
| 櫃台螢幕 | `/staff` | 櫃台人員 | 即時顯示訪客進度與資料（含訪客選擇的證件存放格位）、取消 / 重置本次報到 |

兩個畫面透過 **socket.io** 即時同步（伺服器端 `server/realtime.js`，前端 `src/realtime/`）：

| 方向 | 事件 | 說明 |
| --- | --- | --- |
| 訪客 → 櫃台 | `visitor:state` | 每次換頁 / 資料變更的訪客狀態快照（伺服器保存，櫃台重新整理後立即補發） |
| 櫃台 → 訪客 | `session:reset` | 櫃台取消本次報到，訪客畫面清除資料回首頁 |
| 伺服器 → 全部 | `presence` | 兩端是否在線 |

- 證件存放格位由訪客在訪客螢幕自行點選（格位 API `getLockers` / `assignLocker` 由訪客螢幕呼叫），結果隨 `visitor:state` 同步到櫃台螢幕。

### 列印訪客證（POS 熱感應出單機）

步驟 ⑦ 流程：

1. `issueBadge()`（`src/api/visitor.js`）：呼叫後端 `guest/done` 完成報到，取回 **門禁卡號**（QR Code 內容）、**預約單號**（預約單號）與 **來訪人數**（`guest_count`）。
2. `printBadge()` → 本機服務 `POST /api/print/badge` → `server/printer/`：組出 ESC/POS 指令送到印表機，**來訪幾人印幾張**：

   | 後端回傳 | 列印 |
   | --- | --- |
   | `access_card_no` 為陣列，或 `visitor[].access_card_no` 各有卡號 | 每張印各自的卡號（張數 = 卡號數） |
   | 單一 `access_card_no` | 依 `guest_count` 印相同 QR Code 的張數 |
   | 未回傳卡號 | QR Code 暫以預約單號代替，張數同上 |

   - 證件只收一人，**證件存放櫃位只印在第 1 張**；多張時每張印「張數：1 / 3」，訪客畫面顯示列印進度。
   - 中途列印失敗按重試時，從失敗的那一張接續，已印出的不重印。
3. `notifyHost()`：通知被拜訪員工。

列印內容（使用印表機內建 QR Code 指令，Epson 相容）：

```
            訪客證            ← 放大粗體
          [QR Code]           ← 內容 = 卡號
------------------------------------------------
預約單號：V616958
列印時間：2026/11/10 17:28:44
張數：1 / 3                   ← 多人時才印
------------------------------------------------
          證件存放櫃位         ← 有存放證件時，只印在第 1 張
             A01
     離開時請憑此證取回證件
------------------------------------------------
                              ← 進紙後自動裁切
```

`.env` 設定（修改後重新啟動服務）：

| 設定 | 說明 |
| --- | --- |
| `PRINTER_TYPE` | `mock`（預設，不實際列印，內容存到 `logs/print-last.bin`、`print-last.txt`）／**`usb`**／`device`／`cups`／`network` |
| `PRINTER_NAME` | `usb`（Windows）、`cups`：印表機名稱，用 `npm run print:list` 查詢 |
| `PRINTER_DEVICE` | `usb`（Linux）：裝置檔，預設 `/dev/usb/lp0`；`device`（Windows）：COM 埠，例 `COM9`，直接寫入序列埠、不經列印佇列 |
| `PRINTER_HOST`、`PRINTER_PORT` | `network`：網路印表機 IP 與埠號（通常 9100） |
| `PRINTER_ENCODING` | 中文編碼，繁中機型 `big5`（預設），簡中機型 `gb18030` |
| `PRINTER_CHINESE_MODE` | 是否送出中文模式指令（`FS &`），中文字變亂碼時可試著改為 `false` |
| `PRINTER_PAPER_WIDTH` | 紙寬 `80`（預設）或 `58` mm |
| `PRINTER_QR_SIZE` | QR Code 大小 1～16（預設 8） |
| `PRINTER_QR_MODE` | `image`（預設，點陣圖列印，所有機型可用）／`native`（印表機內建 QR 指令，部分機型印不出來） |
| `PRINTER_TITLE` | 標題文字（預設「訪客證」） |

#### 系統設定介面

櫃台螢幕（`/staff`）右上角「系統設定」可修改 `.env` 的所有設定（印表機、訪客機、記錄檔、服務、Kiosk 瀏覽器、PIN），並可偵測印表機 / COM 埠、測試列印、重新啟動服務：

- **直接寫回 `.env`**（保留註解與順序），寫入前備份為 `.env.bak`。
- 生效時機（介面上每個欄位都有標示）：

  | 設定 | 生效時機 |
  | --- | --- |
  | `PRINTER_*`、`LOG_LEVEL`、`LOG_DAYS`、`SETTINGS_PIN` | 立即 |
  | `VITE_*`（無操作秒數、速通碼長度、Debug、前端記錄等級） | 畫面重新整理後；訪客螢幕會在回到首頁時自動重新載入 |
  | `HOST`、`PORT`、`PUBLIC_HOST` | 重新啟動服務（介面有按鈕；需由 `start.bat` / systemd 啟動才會自動重啟） |
  | `KIOSK_*` | 下次開啟 Kiosk 瀏覽器 |

- `VITE_*` 由伺服器在執行時注入 `index.html`（`window.__APP_CONFIG__`，見 `src/config.js`），**不需重新 build**；開發模式（`npm run dev`）仍使用 build 時的值。
- 修改權限：有設 `SETTINGS_PIN` → 任何電腦輸入 PIN 即可修改；未設定 → 只允許本機（localhost）修改，其他電腦只能檢視。PIN 不會回傳給瀏覽器。

#### USB 印表機設定步驟

1. 安裝印表機廠商提供的 Windows 驅動程式（Linux 一般免驅動，會出現 `/dev/usb/lp0`）。
2. 查詢印表機名稱：`npm run print:list`
3. 設定 `.env`：

   ```ini
   PRINTER_TYPE=usb
   PRINTER_NAME=POS-80C        # Windows：填 print:list 顯示的名稱（Linux 免填，改用 PRINTER_DEVICE）
   ```

4. 測試列印：`npm run print:test`，成功後重新啟動服務。

- **Windows**：透過系統列印佇列以 RAW 模式送出 ESC/POS（`scripts/windows/raw-print.ps1`），**不需要設定共用印表機**；USB 或 USB 轉序列埠（COM）皆可。
  開機服務以 SYSTEM 帳號執行，預設印表機與登入帳號不同，請務必填 `PRINTER_NAME`。
- **Linux**：直接寫入 `/dev/usb/lp0`，執行服務的使用者需有寫入權限（`sudo usermod -aG lp 使用者`，重新登入後生效）；若印表機已加入 CUPS，也可改用 `PRINTER_TYPE=cups` 搭配 `PRINTER_NAME`。

測試列印（依 `.env` 設定印一張範例）：

```bash
npm run print:list                       # 列出印表機
npm run print:test                       # QR=123456789、證號 V000001
npm run print:test -- 987654321 V123456  # 自訂內容
```

- 重試時不會重複發卡；已列印成功只是通知失敗時，也不會重複列印。

### 證件掃描器（Plustek WebFXScan）

身份驗證步驟（`/identity`）進入後，**插入證件即自動掃描辨識**，姓名與證號自動帶入；「開始掃描」為重試，也可改用手動輸入。

- 由本機服務（`server/idscanner/`）以 WebSocket 連線 Plustek WebFXScan 服務 `ws://127.0.0.1:17778/webscan2`（協定移植自 SDK 範例 `DemoCode/WebFXScan/scan.js`），掃描結果經 socket 送到訪客螢幕；櫃台螢幕上方顯示掃描器狀態。
- **個資**：證號只保存與顯示遮罩後的值（`A123****89`），完整證號不會回傳瀏覽器、不會寫入記錄。
- 需 Node.js 22 以上（使用內建 WebSocket）。

安裝步驟：

1. 安裝掃描器驅動程式（例：SecureScan Series WebDriver）並接上掃描器。
2. 安裝 `PlustekSDK_LDSetup_xxxxx_x64.exe`，確認服務已啟動（埠號 17778 有在監聽）。
3. 測試並確認辨識欄位：`npm run idcard:test`，依提示插入證件；畫面會列出原始辨識資料與轉換結果。
   若顯示「無法辨識證件資料」，依原始資料的欄位名稱調整 `server/idscanner/parse.js` 的比對規則。
4. 櫃台「系統設定」→「證件掃描器」將掃描器改為 **Plustek**，並重新啟動服務。

| 設定 | 說明 |
| --- | --- |
| `SCANNER_TYPE` | `mock`（預設，回傳範例資料）／`plustek` |
| `SCANNER_HOST`、`SCANNER_PORT` | WebFXScan 服務位址，預設 `127.0.0.1`、`17778` |
| `SCANNER_RECOGNIZE_TYPE` | 預設證件類型：`twid`（台灣身分證，預設）／`insurance`（健保卡）／`passport`（護照 MRZ 機讀碼）；訪客可在身份驗證頁切換 |
| `SCANNER_DEVICE` | 裝置名稱，留空 = 第一台 |
| `SCANNER_SOURCE` | 掃描來源，留空 = 依裝置能力自動選擇（例 `Camera`〔A61~A64〕、`Sheetfed-Front`） |
| `SCANNER_TIMEOUT` | 單次掃描逾時秒數（預設 30） |
| `SCANNER_POLL_INTERVAL` | 攝影機式掃描器（`Camera`，例 A62）等待證件時的試掃間隔，毫秒（預設 1500） |

注意事項：

- 掃描服務同時只能給一個程式使用。開著瀏覽器中的 Plustek SDK 範例頁時，kiosk 會顯示「被其他程式佔用」（錯誤 1014），關閉後約 15 秒自動恢復。
- 進紙式掃描器插入證件時服務會主動通知；攝影機式（A62 等）不會通知，因此在身份驗證頁每隔 `SCANNER_POLL_INTERVAL` 試掃一次（未放證件時服務回覆 16，畫面不顯示）。
- 掃描服務會壓縮傳送的訊息，Node 內建 WebSocket 無法正確解壓，因此程式改用 `ws` 套件並關閉壓縮。
- 證件類型：身份驗證頁有「身分證／健保卡／護照」切換按鈕，伺服器在下一次掃描前以 `LibWFX_SetProperty` 切換 `recognize-type`。
  - 健保卡（`insurance`）沿用身分證的解析規則：需有姓名且證號檢查碼正確（欄位名稱待實測確認：`npm run idcard:test -- --now --type insurance`）。
  - 護照辨識 MRZ 機讀碼，並開啟 `passport-viz`：台灣護照另回傳中文姓名 `NativeName`（需安裝 Plustek OCR，不支援時自動改用基本參數）。
  - 護照姓名優先用中文姓名，否則用英文「姓 名」；號碼用護照號碼 `DocumentNo`。
  - 報到時送出證件類型 `guest_id_type`（`twid`／`insurance`／`passport`）；號碼依類型放 `guest_id_number`（身分證、健保卡）或 `passport_number`（護照），影像放 `guest_id_image`（見 `server/idcardFields.js`）。
  - 後端總開關 `GUEST_ID_STORE_ENABLED` 關閉（預設）時，號碼與影像不落地，報到照常成功。

```bash
npm run idcard:test                    # 等待插入證件（自動掃描）
npm run idcard:test -- --now           # 立即掃描已放入的證件
npm run idcard:test -- --type passport # 以護照辨識測試
```

### 廣告播放（首頁待機畫面）

訪客螢幕停在首頁、無操作 `VITE_AD_IDLE_SECONDS` 秒（預設 30，0 = 不播放）後，全螢幕輪播後台設定的圖片／影片，點一下畫面即回到首頁。

- 素材由本機服務從後端下載到 `data/ads/`（`server/ads.js`），播放時只讀本機檔案，**斷網時照常播放**
- 開機後同步一次，之後每 `ADS_SYNC_MINUTES` 分鐘（預設 5）同步；後端連線恢復時也立即同步
- 只下載新增或 `sha256` 不同的素材；先存 `.part`、驗證大小與 `sha256` 後才採用；支援 Range 續傳；全部成功才切換播放清單，失敗保留舊清單
- 播放時依每則的 `schedule`（有效期間、星期、每日時段，支援跨午夜）在本機判斷（`src/utils/adSchedule.js`），依 `order` 輪播；圖片顯示 `duration` 秒，影片 `duration` 空白時播完整長度
- 本機與後端時間相差超過 1 分鐘時，以後端 `server_time` 校正後的時間判斷時段
- 後台 App 需授權 scope：`advertisement.sync`、`advertisement.file`；同步規則見後端 `docs/ADVERTISEMENT_SYNC.MD`

### 網路中斷（離線）

本機服務持續偵測後端連線（`server/network.js`：呼叫後端的結果＋定時探測 `FACTORY_API_BASE/up`，連線正常時每 30 秒、離線時每 5 秒）。

- **訪客螢幕**（`src/components/OfflineOverlay.vue`，斷線超過 3 秒才顯示，恢復後自動消失）
  - 連不到**後端**：進入**離線模式**，畫面上方顯示提示條，報到、無預約登記照常操作；離場不受理，提示洽櫃台
  - 連不到**本機服務**（瀏覽器與本機服務斷線）：顯示「網路連線中斷」畫面並暫停所有作業
- **櫃台螢幕**：狀態列顯示「後端：正常／中斷（離線模式）」、離線暫存筆數、離線資料（當日預約筆數與下載時間）；點「離線資料」或「離線暫存」開啟明細視窗（`src/components/OfflineDataModal.vue`）：各項資料下載時間、待同步／同步失敗筆數、離線樓層卡清單與缺卡樓層、今日離線報到明細（單號、受訪公司、訪客、樓層卡、證件櫃），可按「立即更新」重新下載。暫存筆數等明細不在訪客畫面顯示
- **離線資料**（`server/offlineData.js`）：連線時每 5 分鐘、服務啟動時、連線恢復並補送後，下載當日預約單（`guest/data`）、證件櫃（`guest/slot`）、樓層與公司（`data_setting/index`）、離線樓層卡（`guest/card`；每層一張、已預先設定權限，訪客卡編號為「前綴 + 樓層」例 `VTOR15`，前綴 `FACTORY_SPECIAL_CARD_PREFIX` 預設 `VTOR`；設為空白時訪客卡編號直接是樓層例 `15`，改為逐層以樓層查詢、只留編號完全相符的卡）到 `data/offline-cache.json`。離線時由本機服務以這些資料回應：
  - 有預約：以速通碼查本機的當日預約單 → 選證件櫃 → 報到時配發受訪樓層的樓層卡並列印訪客證，暫存 `guest/done/offline`
  - 無預約：無法等受訪公司審核，本機以離線單號（訪客機代號 `FACTORY_KIOSK_CODE` + 日期 + 流水號，例 `GB202612150001`）建單（狀態 20 已通知），暫存 `guest/create/offline`，訪客接著直接報到
  - **離場一律由後台手動處理**：網路中斷期間的離場不受理也不暫存，畫面提示「請洽櫃台人員」；樓層卡多人共用、無法辨識訪客，連線恢復後感應樓層卡辦離場同樣提示洽櫃台（不送後端）
  - 訪客證每張都印有發證的訪客機編號（`FACTORY_KIOSK_ID`），方便櫃台查找
  - 離線期間的報到、占用的證件櫃記在 `data/offline-local.json`，同一張單不會重複報到、同一格證件櫃不會重複使用（占用的證件櫃保留到後端資料顯示為使用中為止）
  - 沒有樓層卡的樓層離線時無法報到（櫃台狀態列顯示缺少的樓層）。App 需授權 `guest.apply.card`
- **離線暫存**（`server/offlineQueue.js`）：上述離線新增／報到存到 `data/offline-queue.json`；連線恢復後依存入順序補送（同一張單的新增一定在進場之前）
  - 補送時後端回 4xx（資料錯誤）的請求移到 `data/offline-failed.json`，需人工處理
  - 報到逾時（後端可能已完成報到）不改走離線，避免發出兩張卡
- `data/` 放在專案根目錄，更新 `dist/` 時不會被刪除

### 螢幕鍵盤（觸控輸入）

現場為觸控螢幕、平常不接實體鍵盤，訪客螢幕上任何輸入框取得焦點時，畫面下方會自動升起螢幕鍵盤（`src/components/VirtualKeyboard.vue`）；點畫面其他地方、按「收起」或「完成」、換頁時收起。櫃台螢幕（`/staff`）不顯示。

- **文字**（預設）：注音（大千配列，可切換 ABC / 符號）。打注音即列出候選字，不打聲調也可以直接選字（依常用度排序），打了聲調再縮小範圍；打完聲調直接打下一個字、或按空白鍵，會自動選第一個候選字
- 輸入框以 `data-keyboard` 指定鍵盤類型（見 `src/keyboard/target.js`）：

  | 值 | 鍵盤 | 使用處 |
  | --- | --- | --- |
  | （不指定） / `text` | 注音 / ABC / 符號 | 姓名、訪客公司、公司搜尋 |
  | `numeric` | 數字鍵盤 | 手機號碼 |
  | `email` | 英數 + `@` `_` `.com` | 電子郵件 |
  | `alnum` | 英數（預設大寫） | 證件號碼 |
  | `off` | 不開螢幕鍵盤 | — |

- 「下一項」跳到同一表單的下一個輸入框；最後一欄顯示「完成」並收起鍵盤
- 鍵盤開啟時頁面內容改在鍵盤上方排版，輸入框被擋住時自動捲到可見位置；對話框（例如證件手動輸入）移到鍵盤上方置中
- 輸入框會設為 `inputmode="none"`，避免 Windows 觸控鍵盤同時跳出
- **開關**：櫃台「系統設定 → 訪客機 → 螢幕鍵盤（內建注音）」或 `.env` 的 `VITE_VIRTUAL_KEYBOARD`（預設 `true`）。設為 `false` 時不顯示內建鍵盤、也不再阻止 Windows 觸控鍵盤，訪客畫面回到首頁時重新整理生效。改用 Windows 觸控鍵盤時需：
  - Windows 設定開啟自動顯示觸控鍵盤（Win10：設定 → 裝置 → 輸入 →「不在平板模式且未連接鍵盤時顯示觸控鍵盤」；Win11：設定 → 時間與語言 → 輸入 → 觸控式鍵盤）
  - 中文輸入需安裝「中文（繁體，台灣）」語言與微軟注音
  - 手機、Email 欄位已設 `inputmode`，Windows 會顯示數字／Email 配列
- 有預約的速通碼使用頁面內建的數字鍵盤（`NumericKeypad.vue`），不使用螢幕鍵盤
- 注音字庫 `src/keyboard/zhuyinDict.js` 由 `node scripts/build-zhuyin-dict.mjs` 產生（資料來源：[小麥注音 McBopomofo](https://github.com/openvanilla/McBopomofo)，MIT License；約 13,000 字，打包後約 70 kB gzip），已納入版控，平常不需重跑
- 特殊字（字庫沒有的異體字、人名用字）或要提前的字，寫在 `src/keyboard/zhuyinCustom.js`（手動維護，排在候選字最前面）
- 程式位置與修改方式（調整配列、新增鍵盤類型、外觀尺寸、更新字庫等）見 [doc/virtual-keyboard.md](doc/virtual-keyboard.md)

### 模擬 API

目前所有後端呼叫皆為模擬資料，集中於 `src/api/visitor.js`，串接後端時替換其中函式即可：

- 預約驗證 `verifyAppointment({ passCode })`：掃描與手動輸入皆送出速通碼
  - 速通碼結尾為 `0000` → 模擬「查無預約」
  - 其他速通碼 → 驗證成功（回傳範例預約資料）
  - 格式不符（非 `VITE_PASS_CODE_LENGTH` 碼數字）的輸入或 QR Code 會在畫面上直接提示，不會送出
- 證件存放格位 `getLockers()`：回傳 `{ columns, slots: [{ id, label, status }] }`，status 為 `available` / `occupied` / `disabled`；`assignLocker(id)` 指派格位（後端可於此開啟格門）
- 樓層：B1、1F～15F；5F 有 5 家範例公司，其他樓層各 3 家測試公司
- 無預約送出登記 `registerWalkIn()`：後端應寄送通知 Email 給受訪公司

## 環境需求

- Node.js **22 以上 LTS**（證件掃描器需要；只做開發 / 建置的電腦 20.19 以上即可）
- 現場訪客機：Node.js 須為**系統層級安裝**（Windows `C:\Program Files\nodejs`），開機服務才找得到，見「現場部署 → 步驟 2」
- npm（僅開發 / 建置的電腦需要；現場訪客機只需 Node.js，見「現場部署」）

## 專案結構

```
├─ src/                 前端原始碼（Vue 3）
│  ├─ main.js
│  ├─ App.vue           主題、語系、頁面切換動畫、閒置重置
│  ├─ api/              後端 API（目前為模擬資料）
│  ├─ components/       共用元件（版型、狀態面板、數字鍵盤、螢幕鍵盤、Logo）
│  ├─ composables/      時鐘、閒置重置
│  ├─ keyboard/         螢幕鍵盤：配列、注音組字、注音字庫、輸入框橋接
│  ├─ i18n/             多語系（zh-TW / en / ja）
│  ├─ router/           vue-router（history 模式 + 步驟守衛）
│  ├─ stores/visit.js   本次訪客報到狀態
│  ├─ styles/           全域樣式
│  └─ views/            各步驟畫面
├─ doc/                 技術文件（各功能的程式位置與修改方向）
├─ public/              靜態資源
├─ server/index.js      正式環境服務（Express：提供 dist/public + SPA fallback + /health）
├─ server/paths.js      .env、logs、網頁檔等路徑（原始碼執行與打包後執行共用）
├─ dist/                npm run build 產出（現場更新只需替換此目錄）
│  ├─ server.mjs        打包後的本機服務（含所有套件，現場不需 node_modules）
│  ├─ raw-print.ps1     Windows RAW 列印腳本
│  ├─ version.json      版本、git 版號、建置時間
│  └─ public/           網頁檔
├─ scripts/
│  ├─ build-server.mjs  將 server/ 打包成 dist/server.mjs（npm run build 自動執行）
│  ├─ build-zhuyin-dict.mjs  產生螢幕鍵盤的注音字庫（需連網，平常不需執行）
│  ├─ linux/            systemd 開機自啟安裝 / 移除腳本
│  └─ windows/          工作排程器開機自啟安裝 / 移除腳本
├─ logs/                Windows 服務日誌（logs/service.log）
├─ .env.example         設定範本（HOST / PORT）
└─ vite.config.js
```

Ant Design Vue 元件已透過 `unplugin-vue-components` 自動按需引入，在 `.vue` 中可直接使用 `<a-button>` 等元件，不需手動 import。

## 設定

複製 `.env.example` 為 `.env`（安裝腳本會自動處理）：

```ini
HOST=0.0.0.0        # 監聽位址：0.0.0.0=所有網卡、127.0.0.1=僅本機、或指定某張網卡的 IP
PORT=3000           # 埠號
PUBLIC_HOST=        # 對外訪問的主機 IP / 網域（僅用於啟動訊息顯示），留空自動列出本機 IP
```

建議使用櫃台螢幕的「系統設定」修改（見〈系統設定介面〉，會標示各設定的生效時機）；直接編輯 `.env` 則需重新啟動服務。

### 其他電腦連線（存取限制與 HTTPS）

```ini
REMOTE_ACCESS=off       # off = 只允許本機；on = 允許 REMOTE_ALLOW_IPS 內的電腦（立即生效）
REMOTE_ALLOW_IPS=       # 例 192.168.1.20,192.168.1.0/24；留空 = 所有私有網段
HTTPS_ENABLED=false     # true = 其他電腦改走 https（需重新啟動服務）
HTTPS_PORT=3443
HTTPS_CERT=             # 留空 = certs/server.crt（相對於 .env 所在目錄）
HTTPS_KEY=              # 留空 = certs/server.key
```

- 存取限制涵蓋網頁、API 與即時同步（socket），http / https 都適用；本機（localhost）永遠允許。被拒絕的連線寫入記錄檔（Access）。
- 啟用 HTTPS 且憑證可讀取時，網頁、API、即時同步**全部走 https，本機也是**：
  - https 監聽 `HOST:HTTPS_PORT`；本機 Kiosk 瀏覽器為 `https://localhost:<HTTPS_PORT>`（`KIOSK_URL` 留空即可，會自動轉址）。
  - http（`PORT`）只監聽 `127.0.0.1`，僅回應 `/health`（啟動 / 重啟腳本的健康檢查），其他請求 308 轉到 https。
- 憑證讀不到、格式錯誤、與私鑰不符，或 https 埠號啟動失敗時，自動退回 http，原因寫在記錄檔。
- 憑證放在程式目錄的 `certs/`（與 `.env` 同層，更新 `dist/` 不會被刪除；已列入 .gitignore）：
  - `server.crt`：伺服器憑證＋中繼 / 根憑證（PEM），需包含 `localhost` 與其他電腦連線用的 IP / 主機名稱。
  - `server.key`：私鑰。
  - `ca.crt`：自建 CA 時的根憑證。以系統管理員執行 `scripts\windows\trust-cert.ps1` 加入訪客機的受信任根憑證，Kiosk 瀏覽器才不會出現警告；其他電腦複製 `ca.crt` 過去同樣執行（`-CertPath`）。
- 防毒軟體的「HTTPS 掃描」（例 Avast Web Shield）會攔截並改簽憑證，造成瀏覽器出現警告，訪客機上請排除 localhost。

前端設定（`VITE_` 開頭；正式服務於執行時讀取，畫面重新整理即生效，不需重新 build；開發模式需重啟 `npm run dev`）：

```ini
VITE_IDLE_SECONDS=120   # 無操作多少秒後自動回首頁
VITE_PASS_CODE_LENGTH=10 # 速通碼長度（QR Code 內容號碼，數字）
VITE_DEBUG=false        # true：將各流程資訊輸出到瀏覽器 console（F12）
```

### Debug 模式

`VITE_DEBUG=true` 時，瀏覽器 console 會依分類輸出：

| 分類 | 內容 |
| --- | --- |
| `[App]` | 啟動資訊、語系切換 |
| `[Route]` | 每次換頁（含當下完整訪客狀態）、被步驟守衛擋下的原因 |
| `[API]` | 每支 API 的呼叫參數 `→`、回傳結果 `←`（含耗時）、錯誤 `✕` |
| `[Flow]` | 各步驟操作：速通碼（掃描或輸入）、證件資料、選擇格位、送出登記、閒置重置等 |

記錄工具在 `src/utils/logger.js`，新增記錄可使用 `debug('Flow', '訊息', 資料)`。
**正式上線請設為 `false`**，記錄內容可能包含訪客個人資料。

### 記錄檔（類似 Laravel log）

前端（訪客螢幕、櫃台螢幕）與伺服器的記錄統一寫入 `logs/visitor-YYYY-MM-DD.log`，每天一個檔案，超過保留天數自動刪除：

```
[2026-11-10 17:43:29] production.INFO: [visitor][Flow] ② 掃描到 QR Code（11 字元）：10826280001
[2026-11-10 17:43:40] production.INFO: [staff][Flow] 櫃台：證件存放於 A03 {"id":"A03","label":"A03"}
[2026-11-10 17:43:46] production.INFO: [server][Printer] 列印訪客證（mock）V826453 / QR=186722610 {"printer":"mock","bytes":244}
[2026-11-10 17:44:57] production.ERROR: [visitor][App] 未處理的 Promise 錯誤：test rejection {"error":"Error","message":"test rejection","stack":"…"}
```

格式：`[時間] 環境.等級: [來源][分類] 訊息 {附加資料 JSON}`；來源為 `server` / `visitor` / `staff`。

| 設定 | 說明 |
| --- | --- |
| `VITE_LOG_LEVEL` | 前端送到伺服器的最低等級：`debug` / `info`（預設）/ `warning` / `error` / `off` |
| `LOG_LEVEL` | 伺服器寫入檔案的最低等級 |
| `LOG_DAYS` | 保留天數（預設 14） |

等級對應：

- `info`：報到流程各步驟（`[Flow]`）、啟動資訊、socket 連線、列印
- `warning`：驗證 / 列印 / 登記失敗、被步驟守衛擋下
- `error`：API 錯誤、未捕捉的 JavaScript / Vue / Promise 錯誤
- `debug`：API 參數與回傳內容、換頁與 socket 事件細節（量大，排查問題時再開啟）

前端每 2 秒批次送出，關閉 / 重新整理頁面前會以 `sendBeacon` 送出剩餘記錄；伺服器暫時無法連線時會保留在佇列稍後重送。
前端記錄以發生時間為準，因批次送出，檔案中可能與伺服器記錄的順序略有交錯。
程式中可使用 `debug()`（依分類決定等級）、`logWarning()`、`logError()`（`src/utils/logger.js`）；伺服器端使用 `logger.info / warning / error`（`server/logger.js`）。

> 記錄可能包含訪客個人資料（姓名、手機、證件號碼），請注意 `logs/` 目錄的存取權限與保留天數。

## 開發

```bash
npm install
npm run dev:server # 另開一個終端機：socket 同步服務（http://localhost:3000，修改 server/ 會自動重啟）
npm run dev        # http://localhost:5173（訪客螢幕）、http://localhost:5173/staff（櫃台螢幕）
```

開發模式下 `/socket.io` 會由 Vite 轉送到 `dev:server`。

## 正式執行（手動）

```bash
npm install
npm run build      # 產生 dist/（網頁檔 dist/public + 本機服務 dist/server.mjs）
npm start          # node dist/server.mjs → http://<本機IP>:3000
# 或一次完成：npm run serve
```

健康檢查：`GET /health` → `{"status":"ok",...}`

> 每次更新程式碼後都需重新 `npm run build`，並重新啟動服務。

## 現場部署

`npm run build` 會把網頁與本機服務（含 express、socket.io 等所有套件）都打包進 `dist/`，
現場訪客機**只需要 Node.js，不需要 npm install、`node_modules`、`src/`、`server/` 原始碼**。

現場目錄結構（`.env`、`logs/` 在 `dist/` 外面，更新不會被覆蓋）：

```text
C:\visitor-front\          （位置可自訂，路徑建議不含中文與空白）
├─ dist\                   ← 每次更新只替換這個目錄
├─ scripts\windows\        開機自啟、kiosk 腳本（首次安裝帶過去，腳本有改版時才需更新）
├─ .env.example            設定範本（安裝時若沒有 .env 會自動複製一份）
├─ .env                    現場設定（安裝後產生，更新時不要覆蓋）
└─ logs\                   自動產生
```

### 首次安裝（Windows）

完成後的效果：**開機 → 本機服務自動啟動（不需登入）→ 自動登入 Windows → 訪客螢幕、櫃台螢幕各自全螢幕開啟**。

#### 步驟 0：事前準備

| 項目 | 說明 |
| --- | --- |
| 後端 App 帳號 | 在後台「廠商 App 管理」為這台訪客機建立 App，取得 `app_id`（`app_` 開頭）與 `app_secret`。<br>授權 scope：`data_setting.doorplate.index`、`guest.apply.read`、`guest.apply.create`、`guest.apply.done`、`guest.apply.leave`、`guest.apply.slot`。<br>**每台訪客機各建一組**，停用某台時可單獨撤銷 |
| 後端網址 | 訪客機要能連到的後端網址（例 `http://kiosk.example.com`），先在現場電腦用瀏覽器確認打得開 |
| 安裝檔 | Node.js LTS（22 以上，證件掃描器需要）、印表機驅動程式、掃描器驅動程式與 `PlustekSDK_LDSetup_xxxxx_x64.exe`、Chrome（或使用內建 Edge） |
| 程式檔 | 開發機執行 `npm run build`，準備 `dist\`、`scripts\windows\`、`.env.example` 三項 |

#### 步驟 1：建立 kiosk 帳號與 Windows 基本設定

電腦上會有兩個帳號，分工如下：

| 帳號 | 類型 | 用途 |
| --- | --- | --- |
| 管理員帳號（現有帳號） | 系統管理員 | 安裝軟體、執行安裝腳本、維護時使用 |
| `kiosk`（新建） | **標準使用者** | 開機自動登入，只用來顯示訪客 / 櫃台畫面 |

> kiosk 帳號不要設為系統管理員：訪客機放在公共區域，萬一畫面被跳出，也無法安裝程式或修改系統。
> 若現場不需要區分（例如測試機），也可直接用目前帳號，後續步驟略過 `-KioskUser` 即可。

**1-1 建立 kiosk 帳號**（以管理員帳號登入）

方式 A：PowerShell（系統管理員）

```powershell
# 輸入要設定的密碼（自動登入會用到，請記錄下來）
$pw = Read-Host -AsSecureString '設定 kiosk 帳號密碼'
New-LocalUser -Name kiosk -Password $pw -FullName '訪客機' -PasswordNeverExpires -UserMayNotChangePassword
# 加入「Users」標準使用者群組（以 SID 指定，中英文版 Windows 皆適用）
Add-LocalGroupMember -SID 'S-1-5-32-545' -Member kiosk
```

方式 B：設定畫面

1. 「設定 → 帳戶 → 其他使用者（或 家庭與其他使用者）→ 新增帳戶」
2. 點「我沒有這位人員的登入資訊」→「新增沒有 Microsoft 帳戶的使用者」
3. 使用者名稱 `kiosk`，設定密碼與安全性問題，帳戶類型保持 **標準使用者**

> 請建立**本機帳戶**（不要用 Microsoft 帳戶），並一定要設定密碼，自動登入（步驟 6）時會用到。

**1-2 全電腦共用的設定**（管理員帳號）

1. **不要睡眠 / 關閉螢幕**：「設定 → 系統 → 電源」將「關閉螢幕」「睡眠」都設為 **永不**，或以系統管理員 PowerShell 執行：
   ```powershell
   powercfg /change monitor-timeout-ac 0
   powercfg /change standby-timeout-ac 0
   ```
2. **Windows Update**：設定「使用時段」涵蓋營業時間，避免營業中自動重新開機。
3. **雙螢幕**：「設定 → 系統 → 顯示器」選擇 **延伸這些顯示器**，並依實際擺放位置排列螢幕（螢幕編號依此排列由左到右算）。
4. **觸控螢幕：關閉邊緣撥動**：避免訪客從螢幕下緣上滑叫出工作列，或從左右邊緣滑出小工具 / 通知中心而離開 kiosk 畫面。以系統管理員 PowerShell 執行，**重新開機後生效**：
   ```powershell
   $key = 'HKLM:\SOFTWARE\Policies\Microsoft\Windows\EdgeUI'
   if (-not (Test-Path $key)) { New-Item -Path $key | Out-Null }
   New-ItemProperty -Path $key -Name AllowEdgeSwipe -Value 0 -PropertyType DWord -Force | Out-Null
   ```
   > 專業版 / 企業版也可用 `gpedit.msc`：「電腦設定 → 系統管理範本 → Windows 元件 → Edge UI」→「允許邊緣撥動」設為 **已停用**（與上面指令設定的是同一個值）。
   > 恢復：`Remove-ItemProperty 'HKLM:\SOFTWARE\Policies\Microsoft\Windows\EdgeUI' -Name AllowEdgeSwipe` 後重新開機。
   > 不要開啟「自動隱藏工作列」：kiosk 瀏覽器全螢幕時本來就會蓋住工作列，自動隱藏反而容易被滑出來。

**1-3 kiosk 帳號的個人設定**（登出，改以 `kiosk` 登入一次）

第一次登入會建立使用者設定檔，以下設定是「每個帳號各自一份」，需在 kiosk 帳號內設定：

1. **顯示器縮放**：「設定 → 系統 → 顯示器」兩個螢幕的縮放建議都設為 100%～125%，避免畫面過大；確認螢幕排列與管理員帳號相同。
2. **關閉通知**：「設定 → 系統 → 通知」關閉，避免彈出視窗蓋住訪客畫面；也可開啟「勿打擾」。
3. 關閉「設定 → 個人化 → 鎖定畫面」上的提示與建議（選用）。
4. **觸控螢幕：關閉多指手勢**：「設定 → 藍牙與裝置 → 觸控」關閉 **三指和四指觸控手勢**（邊緣撥動原則管不到多指手勢，不關的話訪客可用多指滑動切換視窗或回到桌面）。

設定完成後登出，**改回管理員帳號**繼續步驟 2～5。

#### 步驟 2：安裝 Node.js 與硬體驅動程式

1. 下載 [Node.js LTS](https://nodejs.org/) 的 Windows 安裝檔（`.msi`），使用預設路徑 `C:\Program Files\nodejs` 安裝。
   開新的系統管理員 PowerShell 確認（大小約數十 MB 才是 Node 本體）：

   ```powershell
   & "C:\Program Files\nodejs\node.exe" -v                          # 22 以上
   (Get-Item "C:\Program Files\nodejs\node.exe").Length / 1MB
   ```

   > **開機服務以 SYSTEM 帳號執行，只會使用 `C:\Program Files\nodejs\node.exe`。**
   > 用 nvm 安裝在使用者目錄（`C:\Users\...`）的 Node，SYSTEM 帳號找不到，開機後 3000 埠不會啟動（`logs\service.log` 出現 `'"node"' 不是內部或外部命令`）。
   > 電腦已裝 nvm 時可以並存，但仍須另外用 `.msi` 安裝系統層級的 Node；
   > **不要**把 nvm 的 `...\nvm\.nodejs\node.exe` 複製過去，新版 nvm 的這個檔案只是轉接程式，SYSTEM 帳號執行會出現 `No active Node.js version is configured`。
2. 安裝 POS 印表機驅動程式並接上印表機，在「設定 → 藍牙與裝置 → 印表機與掃描器」確認印表機名稱（例 `POS-80C`）。
3. 安裝證件掃描器驅動程式與 `PlustekSDK_LDSetup_xxxxx_x64.exe`，接上掃描器（服務會在 17778 埠監聽）。
4. QR Code / 感應卡讀取器為 USB 鍵盤模式，接上即可，不需安裝。

#### 步驟 3：複製程式檔

將開發機準備的檔案複製到現場目錄（例 `C:\visitor-front\`，路徑建議不含中文與空白）：

- `dist\`（整個目錄）
- `scripts\windows\`（整個目錄，**保持 `scripts\windows\` 這層結構**；`scripts\linux\`、`scripts\build-server.mjs` 不需要）
- `.env.example`

#### 步驟 4：安裝開機自動啟動 + Kiosk 畫面

以**管理員帳號**登入，用 **系統管理員身分** 開啟 PowerShell：

```powershell
cd C:\visitor-front
# Kiosk 畫面開在步驟 1 建立的 kiosk 帳號（電腦名稱\帳號）
powershell -ExecutionPolicy Bypass -File scripts\windows\install-task.ps1 -Kiosk -KioskUser "$env:COMPUTERNAME\kiosk"
# 不另建帳號、直接用目前帳號時：
# powershell -ExecutionPolicy Bypass -File scripts\windows\install-task.ps1 -Kiosk
```

> 必須加 `-KioskUser`，否則 kiosk 畫面會設定在「目前執行腳本的管理員帳號」，kiosk 帳號登入後不會開啟。
> 確認設定對象：`Get-ScheduledTask visitor-front-kiosk | Select-Object -ExpandProperty Principal`

腳本會：

- 檢查 Node：使用 `C:\Program Files\nodejs\node.exe`；只找到使用者目錄的 Node（nvm）時會停止並提示先完成步驟 2
- 沒有 `.env` 時由 `.env.example` 複製一份
- 建立工作排程 `visitor-front`：**開機即以 SYSTEM 身分啟動本機服務**（不需登入），程序結束 5 秒後自動重啟，記錄寫入 `logs\service.log`
- 開放防火牆的 `PORT`（預設 3000）
- 建立工作排程 `visitor-front-kiosk`：**指定帳號登入後**自動開啟全螢幕瀏覽器，記錄寫入 `logs\kiosk.log`
- 立即啟動服務

確認服務已啟動：

```powershell
Start-Sleep 5
Get-Content logs\service.log -Tail 10 -Encoding UTF8   # 應有 using node: C:\Program Files\nodejs\node.exe、server started
Invoke-WebRequest http://localhost:3000/health -UseBasicParsing | Select-Object -Expand Content   # {"status":"ok",...}
```

> 此時記錄中出現印表機（COM 埠）、掃描器（17778）、後端 API 未設定等訊息是正常的，完成步驟 5 後即消失；無法連線時見〈服務無法啟動排查〉。

#### 步驟 5：系統設定

瀏覽器開啟 `http://localhost:3000/staff` → 右上角 **系統設定**（在本機操作即可修改；也可直接編輯 `.env`，說明見 `.env.example`）：

| 群組 | 設定 |
| --- | --- |
| 後端 API | `FACTORY_API_BASE` 後端網址、`FACTORY_APP_ID`、`FACTORY_APP_SECRET`（步驟 0 取得）；**`FACTORY_KIOSK_ID` 每台填自己的編號**（例 KIOSK-01～KIOSK-04），呼叫後端時一律帶上 `kiosk_id`（GET 在 query string、POST 在請求內容） |
| 印表機 | 類型選 **usb**，印表機名稱從下拉選單選擇步驟 2 的印表機（沒出現時按重新偵測）（SYSTEM 帳號沒有預設印表機，**一定要指定名稱**）；USB 轉序列埠機型也可選 **device** 並指定 COM 埠（例 `COM9`，需與裝置管理員顯示的埠號一致）。按 **測試列印** 確認可印出 QR Code；中文亂碼時調整編碼 / 中文模式 |
| 證件掃描器 | 類型改為 **plustek**（存檔後需重新啟動服務），櫃台螢幕上方的掃描器狀態應顯示已連線 |
| 訪客機 | 速通碼長度、無操作回首頁秒數 |
| Kiosk 瀏覽器 | 模式 `dual`（雙螢幕）／`single`；訪客畫面、櫃台畫面所在螢幕編號（由左到右 1、2…） |
| 安全 | 建議設定 PIN（`SETTINGS_PIN`），之後櫃台可在其他電腦輸入 PIN 修改設定；未設定時只能在本機修改 |

需要重新啟動的設定（例如掃描器、`PORT`），在系統設定中按「重新啟動服務」即可。

#### 步驟 6：自動登入

讓開機後直接登入 kiosk 帳號、不需輸入密碼（否則會停在登入畫面，Kiosk 畫面不會開啟）。以**管理員帳號**設定：

**方式 A：netplwiz（建議，密碼加密保存）**

1. **Windows 11** 先關閉「僅允許 Windows Hello 登入」，否則 netplwiz 不會出現步驟 3 的勾選框（Windows 10 略過）。
   「設定 → 帳戶 → 登入選項」關閉「為了提高安全性，僅允許 Windows Hello 登入」，或以系統管理員 PowerShell 執行：

   ```powershell
   Set-ItemProperty 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\PasswordLess\Device' -Name DevicePasswordLessBuildVersion -Value 0 -Type DWord
   ```

2. `Win + R` 執行 `netplwiz`
3. 選擇 `kiosk` 帳號，取消勾選「使用者必須輸入使用者名稱和密碼，才能使用這台電腦」→ 套用
4. 使用者名稱填 `kiosk`，輸入 kiosk 帳號的密碼兩次 → 確定

**方式 B：指令設定**（無法使用 netplwiz 畫面時；系統管理員 PowerShell）

```powershell
$wl = 'HKLM:\SOFTWARE\Microsoft\Windows NT\CurrentVersion\Winlogon'
Set-ItemProperty $wl AutoAdminLogon '1'
Set-ItemProperty $wl DefaultUserName 'kiosk'
Set-ItemProperty $wl DefaultDomainName $env:COMPUTERNAME
Set-ItemProperty $wl DefaultPassword 'kiosk帳號的密碼'
Remove-ItemProperty $wl AutoLogonCount -ErrorAction SilentlyContinue
```

> 方式 B 的密碼以**明碼**存在登錄檔（管理員可讀取），能用方式 A 時優先使用方式 A。
> 取消自動登入：`uninstall-task.ps1 -RemoveAutoLogon`（兩種方式都適用）。

注意事項：

- kiosk 帳號**必須有密碼**；自動登入是開機時代為輸入，不是取消密碼。
- 修改 kiosk 帳號密碼後，需重新設定一次自動登入，否則開機會停在登入畫面。
- 自動登入後沒有開啟訪客畫面：查看 `logs\kiosk.log`，並確認 `Get-ScheduledTask visitor-front-kiosk | Select-Object -ExpandProperty Principal` 的 `UserId` 是 `電腦名稱\kiosk`（不是時重新執行步驟 4 並加上 `-KioskUser`）。
- 之後需要維護時：在 kiosk 畫面按 `Alt + F4` 關閉瀏覽器 → `Ctrl + Alt + Del` →「切換使用者」改登入管理員帳號。

#### 步驟 7：重新開機驗收

重新開機，確認：

- [ ] 自動登入，訪客螢幕顯示訪客機首頁、櫃台螢幕顯示 `/staff`（兩個都是全螢幕）
  - 畫面放反：系統設定中對調「訪客畫面」「櫃台畫面」的螢幕編號，再執行 `Start-ScheduledTask -TaskName visitor-front-kiosk` 或重新開機
  - 只開一個畫面：查看 `logs\kiosk.log` 偵測到幾個螢幕；只偵測到一個螢幕時只開訪客畫面
- [ ] 櫃台螢幕上方：訪客螢幕在線、掃描器已連線
- [ ] 觸控螢幕：從下緣上滑、左右邊緣滑入、三指 / 四指滑動，都不會叫出工作列或離開訪客畫面
- [ ] 有預約：掃描 QR Code（或輸入速通碼）→ 顯示訪客資料 → 插入證件自動辨識 → 選證件櫃 → 同意 → 印出訪客證
- [ ] 無預約：選樓層 → 選公司 → 填寫資料送出成功
- [ ] 離場：感應 / 掃描訪客證，顯示離場成功
- [ ] 後台確認預約單狀態、證件櫃使用狀態有更新

離開 kiosk 全螢幕：`Alt + F4`；手動重新開啟：`Start-ScheduledTask -TaskName visitor-front-kiosk`。
有問題時查看 `logs\service.log`（服務）、`logs\kiosk.log`（瀏覽器啟動）、`logs\visitor-YYYY-MM-DD.log`（操作流程與 API 錯誤）。

### 服務無法啟動排查（3000 埠連不上）

以系統管理員 PowerShell 依序執行（記錄檔為 UTF-8，Windows PowerShell 5.1 需加 `-Encoding UTF8`，否則中文顯示亂碼）：

```powershell
cd C:\visitor-front
Get-ScheduledTask visitor-front | Select-Object TaskName, State      # 應為 Running
Get-Content logs\service.log -Tail 30 -Encoding UTF8
Get-NetTCPConnection -LocalPort 3000 -State Listen -ErrorAction SilentlyContinue |
  Select-Object LocalAddress, @{n='Process';e={(Get-Process -Id $_.OwningProcess).ProcessName}}
```

手動執行可直接看到錯誤（先停止排程，確認後 `Ctrl + C` 結束，再 `Start-ScheduledTask -TaskName visitor-front`）：

```powershell
Stop-ScheduledTask -TaskName visitor-front
& "C:\Program Files\nodejs\node.exe" dist\server.mjs
```

| `service.log` 訊息 | 原因 | 處理 |
| --- | --- | --- |
| `'"node"' 不是內部或外部命令`（code 9009）／`ERROR: node.exe not found` | 沒有系統層級的 Node（只有 nvm 裝在使用者目錄） | 完成步驟 2 安裝 Node，再重新執行步驟 4 |
| `No active Node.js version is configured` | `C:\Program Files\nodejs\node.exe` 是從 nvm 複製來的轉接程式 | 刪除該檔後用 `.msi` 安裝 Node，再 `Stop-ScheduledTask` / `Start-ScheduledTask` 重啟服務 |
| `EADDRINUSE` | 埠號被其他程式佔用 | 用上方 `Get-NetTCPConnection` 查是哪個程式，或修改 `.env` 的 `PORT` 後重新執行步驟 4 |
| `EADDRNOTAVAIL` | `.env` 的 `HOST` 不是本機的 IP | 改回 `HOST=0.0.0.0` |
| 本機正常，其他電腦連不到 | 防火牆 | `Get-NetFirewallRule -DisplayName 'visitor-front*'` 確認規則存在且啟用 |

> 手動執行 `node dist\server.mjs` 正常、開機服務卻不行，幾乎都是 Node 路徑問題（前兩列）。

### 日常更新

1. 開發機執行 `npm run build`，確認 `dist\version.json` 的版號是要上線的版本
2. 將整個 `dist\` 複製到現場目錄，**整個取代**舊的 `dist\`（先刪除舊目錄再貼上，避免殘留舊檔）；`scripts\windows\` 有改版時一併取代，並重新執行步驟 4 的安裝指令
3. 重新啟動服務（擇一，見下方「重新啟動服務」）
4. 畫面會自動載入新版：櫃台畫面重新連線後立即重新載入；訪客畫面在首頁時立即載入，報到進行中則等回到首頁才載入
5. 新版本若新增設定，參考新的 `.env.example` 補到 `.env`，或於 `/staff` 系統設定填寫

### 重新啟動服務

| 方式 | 操作 | 說明 |
| --- | --- | --- |
| 櫃台畫面 | `/staff` → 系統設定 → 底部 **重新啟動服務** | 不需登入 Windows 管理員；有設 PIN 時需先輸入 PIN，未設 PIN 只能在本機操作 |
| 指令 | 系統管理員 PowerShell：`powershell -ExecutionPolicy Bypass -File scripts\windows\restart-service.ps1` | 會等待服務恢復並顯示目前版本（`dist\version.json`） |
| 重新開機 | — | 服務與 kiosk 畫面都會自動啟動 |

- 服務中斷約 5～10 秒，進行中的訪客報到會中斷，請在無訪客時操作。
- 系統設定底部另有 **重新整理訪客畫面**：訪客畫面卡住或顯示異常時，不必重啟服務，直接讓訪客畫面重新載入並回到首頁。
- 系統設定的「重新啟動服務」只在服務由開機自動啟動（`start.bat`）執行時可用；手動以 `npm start` 執行時按鈕會停用（滑鼠移上去會顯示原因）。

> 舊版現場（以 `server\index.js` 啟動）第一次改用此方式時，需同時更新 `scripts\windows\`
> （新版 `start.bat` 會優先執行 `dist\server.mjs`），之後就只需替換 `dist\`。
>
> `npm run print:test`、`print:list`、`idcard:test` 等測試工具仍使用原始碼，需在有 `node_modules` 的環境執行。

### 解除安裝（Windows）

以**管理員帳號**登入（不要用 kiosk 帳號），用 **系統管理員身分** 開啟 PowerShell：

```powershell
cd C:\visitor-front
# 只移除服務與 kiosk 畫面（保留 kiosk 帳號與自動登入，之後可重新安裝）
powershell -ExecutionPolicy Bypass -File scripts\windows\uninstall-task.ps1
# 完整移除：另外取消自動登入、刪除 kiosk 帳號與其使用者設定檔
powershell -ExecutionPolicy Bypass -File scripts\windows\uninstall-task.ps1 -All
# 帳號名稱不是 kiosk 時
powershell -ExecutionPolicy Bypass -File scripts\windows\uninstall-task.ps1 -RemoveAutoLogon -RemoveKioskUser 帳號名稱
```

| 項目 | 預設 | `-RemoveAutoLogon` | `-RemoveKioskUser` | `-All` |
| --- | :---: | :---: | :---: | :---: |
| 停止服務、移除工作排程 `visitor-front` | ✔ | | | ✔ |
| 移除工作排程 `visitor-front-kiosk`、關閉 kiosk 瀏覽器 | ✔ | | | ✔ |
| 移除防火牆規則 | ✔ | | | ✔ |
| 刪除 kiosk 瀏覽器設定檔（`%LOCALAPPDATA%\visitor-front`） | ✔ | | | ✔ |
| 取消 Windows 自動登入 | | ✔ | | ✔ |
| 刪除 kiosk 帳號與 `C:\Users\kiosk`（帳號登入中會先登出） | | | ✔ | ✔ |

最後手動刪除程式目錄（例 `C:\visitor-front`）。腳本不會刪除程式目錄，因為 `.env` 含 App 密鑰與現場設定、`logs\` 含操作記錄，請確認不需保留後再刪除。
另外建議到後台「廠商 App 管理」停用這台訪客機的 App，並視需要解除安裝 Node.js、印表機與掃描器驅動程式。

---

## 開機自動啟動

### Linux（systemd）

現場同樣只需 Node.js 與 `dist/`、`scripts/linux/`、`.env.example`（在開發機 `npm run build` 後複製過去），不需 npm install：

```bash
sudo bash scripts/linux/install-service.sh            # 預設以目前 sudo 的使用者身分執行
# 或指定執行身分：sudo bash scripts/linux/install-service.sh www-data
```

常用指令：

```bash
systemctl status visitor-front
sudo systemctl restart visitor-front     # 更新 build 後重啟
journalctl -u visitor-front -f           # 即時日誌
sudo bash scripts/linux/uninstall-service.sh
```

若有防火牆，記得開放埠號，例如：`sudo ufw allow 3000/tcp` 或
`sudo firewall-cmd --add-port=3000/tcp --permanent && sudo firewall-cmd --reload`。

> 若 Node 透過 nvm 安裝，安裝腳本會嘗試從使用者環境找到 node 路徑；建議改用系統層級安裝的 Node 較穩定。

### Windows（工作排程器）

現場電腦的完整安裝步驟見「現場部署 → 首次安裝」。目錄中需已有 `dist\server.mjs`（`npm run build` 產生），
以 **系統管理員身分** 開啟 PowerShell，於專案（或現場）目錄執行：

```powershell
powershell -ExecutionPolicy Bypass -File scripts\windows\install-task.ps1
```

腳本會：

- 建立工作排程 `visitor-front`：開機時以 SYSTEM 身分執行（**不需登入**）
- 透過 `scripts\windows\start.bat` 啟動，程序意外結束會 5 秒後自動重啟；使用的 node 路徑記錄在 `logs\service.log`（`using node: ...`）
- 新增防火牆規則開放 `.env` 中的 PORT
- 立即啟動服務；日誌寫入 `logs\service.log`

常用指令（系統管理員 PowerShell）：

```powershell
Get-ScheduledTask visitor-front | Select-Object TaskName, State
# 更新 dist 後重啟
Stop-ScheduledTask -TaskName visitor-front; Start-ScheduledTask -TaskName visitor-front
powershell -ExecutionPolicy Bypass -File scripts\windows\uninstall-task.ps1   # 停止並移除（完整移除選項見「現場部署 → 解除安裝」）
```

> 注意：Node 需以 `.msi` 安裝在系統層級（`C:\Program Files\nodejs`），SYSTEM 帳號才能使用。
> nvm 等安裝在使用者目錄的 Node 不支援，安裝腳本會拒絕並提示（說明見「現場部署 → 步驟 2」與〈服務無法啟動排查〉）。

---

## Kiosk 模式（開機自動全螢幕開啟訪客機畫面）

網頁服務在開機時於背景啟動（不需登入）；瀏覽器則需顯示在使用者桌面，因此 kiosk 設定為「**使用者登入後**」自動開啟。
搭配作業系統的**自動登入**，即可達成「開機 → 自動登入 → 全螢幕訪客機畫面」。

啟動腳本會先等待網頁服務 `/health` 就緒（最多 180 秒），再以獨立瀏覽器設定檔開啟 kiosk（無網址列、無還原分頁提示），網頁保有鍵盤焦點，QR Code 掃描器可直接使用。

`.env` 設定（皆可省略）：

```ini
KIOSK_URL=              # 網站根網址，留空 = http://localhost:<PORT>（服務在其他主機時填該主機網址）
KIOSK_BROWSER=auto      # auto（Chrome 優先）| chrome | edge | chromium | 瀏覽器執行檔完整路徑
KIOSK_MODE=dual         # dual：雙螢幕（訪客 / + 櫃台 /staff）| single：只開訪客畫面
KIOSK_VISITOR_DISPLAY=1 # 訪客畫面所在螢幕（由左到右 1、2…）
KIOSK_STAFF_DISPLAY=2   # 櫃台畫面所在螢幕
```

雙螢幕模式會偵測各螢幕位置（Windows：系統螢幕資訊；Linux：`xrandr`），在指定螢幕各開一個全螢幕視窗（各自使用獨立瀏覽器設定檔）。
螢幕編號依位置由左到右排列，啟動記錄（Windows `logs\kiosk.log`）會列出偵測到的螢幕，若訪客 / 櫃台畫面放反，對調兩個編號即可。
只偵測到一個螢幕時只開訪客畫面，櫃台可手動開啟 `/staff`。

### Windows

```powershell
# 安裝服務時一併設定 kiosk（系統管理員 PowerShell）
powershell -ExecutionPolicy Bypass -File scripts\windows\install-task.ps1 -Kiosk
# 指定 kiosk 帳號：... install-task.ps1 -Kiosk -KioskUser KIOSK-PC\kiosk

# 或只設定 kiosk（例如網頁服務在其他主機）
powershell -ExecutionPolicy Bypass -File scripts\windows\install-kiosk.ps1 [-User 帳號]

# 立即測試 / 移除
Start-ScheduledTask -TaskName visitor-front-kiosk
powershell -ExecutionPolicy Bypass -File scripts\windows\uninstall-kiosk.ps1
```

- 建立工作排程 `visitor-front-kiosk`：指定帳號登入後執行 `scripts\windows\start-kiosk.ps1`，日誌寫入 `logs\kiosk.log`
- 自動登入設定：見「現場部署 → 首次安裝 → 步驟 6：自動登入」（netplwiz 或指令設定、Windows 11 注意事項）
- 測試啟動指令但不開啟瀏覽器：`... start-kiosk.ps1 -DryRun`

### Linux（桌面環境 XDG autostart）

```bash
# 安裝服務時一併設定 kiosk
sudo bash scripts/linux/install-service.sh --kiosk [使用者]

# 或只設定 kiosk（以該桌面使用者執行，不需 sudo）
bash scripts/linux/install-kiosk.sh

# 立即測試 / 移除
bash scripts/linux/start-kiosk.sh
bash scripts/linux/uninstall-kiosk.sh
```

- 建立 `~/.config/autostart/visitor-front-kiosk.desktop`：登入桌面後執行 `scripts/linux/start-kiosk.sh`（GNOME、XFCE、LXDE、KDE 等皆支援）
- 啟動時會關閉 X11 螢幕保護與自動關閉螢幕（`xset s off -dpms`）
- 自動登入設定：
  - GNOME（GDM）：`/etc/gdm3/custom.conf` 的 `[daemon]` 加上 `AutomaticLoginEnable=true`、`AutomaticLogin=使用者`
  - LightDM：`/etc/lightdm/lightdm.conf` 的 `[Seat:*]` 加上 `autologin-user=使用者`
- 測試啟動指令但不開啟瀏覽器：`DRY_RUN=1 bash scripts/linux/start-kiosk.sh`

離開 kiosk 畫面：`Alt + F4`。
