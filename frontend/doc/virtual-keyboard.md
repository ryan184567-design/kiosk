# 螢幕鍵盤（VirtualKeyboard）維護說明

訪客機現場是觸控螢幕，平常不接鍵盤滑鼠。訪客螢幕上任何輸入框取得焦點時，畫面下方會自動升起螢幕鍵盤，可輸入注音、英文、符號與數字。

本文說明程式放在哪裡、怎麼運作，以及常見調整要改哪裡。一般使用方式（各欄位用哪種鍵盤）見 [README「螢幕鍵盤（觸控輸入）」](../README.md#螢幕鍵盤觸控輸入)。

> 本文以函式、常數名稱標示位置，不寫行號（行號會隨修改變動）。請用編輯器搜尋名稱。

---

## 1. 檔案位置

| 檔案 | 負責 |
| --- | --- |
| [src/components/VirtualKeyboard.vue](../src/components/VirtualKeyboard.vue) | 鍵盤元件本體：開關時機、按鍵處理、候選字列、樣式、版面避讓 |
| [src/keyboard/layouts.js](../src/keyboard/layouts.js) | 各種鍵盤的按鍵配列（`rowsOf`）與每列寬度（`columnsOf`） |
| [src/keyboard/zhuyin.js](../src/keyboard/zhuyin.js) | 注音組字：聲母／介音／韻母／聲調的位置、查候選字 |
| [src/keyboard/zhuyinDict.js](../src/keyboard/zhuyinDict.js) | 注音字庫（**自動產生，請勿手改**） |
| [src/keyboard/zhuyinCustom.js](../src/keyboard/zhuyinCustom.js) | 自訂候選字（**手動維護**）：補字庫沒有的字、讓特定字排到最前面 |
| [src/keyboard/target.js](../src/keyboard/target.js) | 和輸入框之間的橋接：判斷哪些輸入框要開鍵盤、決定鍵盤類型、寫入文字、找下一欄 |
| [scripts/build-zhuyin-dict.mjs](../scripts/build-zhuyin-dict.mjs) | 產生注音字庫的腳本 |
| [src/App.vue](../src/App.vue) | 掛載 `<VirtualKeyboard />`（只在訪客螢幕 `isVisitor`，且開關 `appConfig.virtualKeyboard` 開啟時） |
| [src/config.js](../src/config.js)、[server/envSettings.js](../server/envSettings.js) | 開關 `VITE_VIRTUAL_KEYBOARD`：系統設定欄位（`SCHEMA`）與注入前端的值（`getClientConfig`），見 3.12 |
| [src/styles/global.css](../src/styles/global.css) | `body.kb-open` 規則：鍵盤開啟時頁面與對話框讓出空間 |
| `src/i18n/locales/*.js` | 鍵盤上的文字（`keyboard.*`：注音／ABC／符號／空白／下一項…） |

使用螢幕鍵盤的輸入框：

| 畫面 | 欄位 | `data-keyboard` |
| --- | --- | --- |
| [walkin/CompanyView.vue](../src/views/walkin/CompanyView.vue) | 公司搜尋 | （不指定，文字） |
| [walkin/FormView.vue](../src/views/walkin/FormView.vue) | 姓名、訪客公司 | （不指定，文字） |
| | 手機號碼 | `numeric` |
| | 電子郵件 | `email` |
| [IdentityView.vue](../src/views/IdentityView.vue)（手動輸入對話框） | 姓名 | （不指定，文字） |
| | 證件號碼 | `alnum` |

不使用螢幕鍵盤的地方：
- 有預約的速通碼：頁面內建的 [NumericKeypad.vue](../src/components/NumericKeypad.vue)，和本鍵盤無關。
- 掃描頁（QR Code、門禁卡）：掃描器是模擬鍵盤輸入，由 [useKeyboardScanner.js](../src/composables/useKeyboardScanner.js) 處理。焦點在頁面容器，不在輸入框上，所以不會開鍵盤。
- 櫃台螢幕 `/staff`（包含系統設定抽屜）：假設有實體鍵盤。

---

## 2. 運作流程

```
點輸入框
  │ pointerdown（捕獲階段）── onPointerDown → suppressNativeKeyboard：設 inputmode="none"，避免 Windows 觸控鍵盤跳出
  ▼
focusin ── onFocusIn → isKeyboardTarget？ → open(el)
  │          open：layoutOf(el) 決定鍵盤類型、重設 Shift／組字、計算有沒有「下一項」
  ▼
鍵盤顯示（transition），ResizeObserver 量鍵盤高度
  │   setKeyboardHeight：設 CSS 變數 --kb-height，body 加上 kb-open
  │   scrollTargetIntoView：輸入框被擋住才捲動
  ▼
按鍵 click → onKeyClick
  ├─ 一般字元 → pressChar
  │     ├─ 注音模式且是注音符號 → composer.input（組字，還沒寫進輸入框）
  │     └─ 其他 → insertText(el, 字元)
  ├─ 候選字 → commit(字) → insertText
  └─ 功能鍵 → pressFn（backspace / space / shift / mode / next / clear / text）
  ▼
insertText / deleteBackward（target.js）
  用原生 value setter 設值，再送出 input 事件 → Vue v-model／Ant Design a-input 更新
  ▼
焦點離開（點別處、按收起／完成、換頁）
  focusout → 延遲 200ms → 新焦點不是輸入框就 close()
```

### 2.1 按鍵為什麼不會搶走輸入框的焦點

鍵盤根元素有 `@pointerdown.prevent @mousedown.prevent`。取消這兩個事件的預設行為，瀏覽器就不會把焦點移到按鈕上，輸入框的游標和選取範圍都會保留。**不要移除這兩個修飾。** 移除後每按一下鍵輸入框就會失焦，鍵盤也會跟著收起。

### 2.2 為什麼用原生 setter 寫值

直接寫 `el.value = 'x'` 不會觸發 Vue 的 v-model。`target.js` 的 `setValue` 先呼叫 `HTMLInputElement.prototype` 上的 value setter，再 `dispatchEvent(new Event('input'))`，Ant Design 的 `a-input` 就會照一般打字的方式更新。

另外，程式寫入不會被瀏覽器的 `maxlength` 擋下，所以 `insertText` 會自己讀 `el.maxLength` 截斷。

---

## 3. 常見修改方向

### 3.1 新增輸入框／指定鍵盤類型

訪客螢幕上新增的 `<input>`、`<textarea>`、`<a-input>` **不用另外寫程式**，取得焦點就會自動開鍵盤。只需要：

```vue
<a-input v-model:value="form.xxx" data-keyboard="numeric" autocomplete="off" :maxlength="10" />
```

- `data-keyboard`：`text`（預設，可省略）、`numeric`、`email`、`alnum`、`off`（不開鍵盤）。
- 沒有指定時，`layoutOf` 會依 `inputmode`／`type` 判斷：`numeric`、`tel` → 數字鍵盤；`email` → Email 鍵盤。
- **請加 `autocomplete="off"`**：瀏覽器的自動填入清單會露出前一位訪客輸入過的資料。
- `readonly`、`disabled` 的輸入框不會開鍵盤（例如非搜尋型的 `a-select`）。判斷條件在 `isKeyboardTarget`。

### 3.2 調整按鍵配列

改 [layouts.js](../src/keyboard/layouts.js)。每一列是一個陣列，元素格式：

| 寫法 | 意義 |
| --- | --- |
| `'ㄅ'`、`'a'`、`'@'` | 輸入這個字元（英文字母會依 Shift 狀態轉大寫） |
| `{ fn: 'backspace' }` | 功能鍵，`fn` 的種類見 3.3 |
| `{ fn: 'text', text: '.com', w: 2 }` | 一次輸入一串文字 |
| `w` | 寬度，以一般按鍵為 1，例如 `w: 1.5` |

- 各列置中排列，不必補滿。按鍵單位寬度 = 鍵盤寬度 ÷ `columnsOf(layout)`，文字鍵盤是 11、數字鍵盤是 3。如果新的配列一列超過 11 個單位，請一起調整 `columnsOf`，否則會超出畫面。
- 已有的配列常數：`ZHUYIN`（大千配列＋一聲鍵）、`QWERTY`、`SYMBOLS`、`SYMBOLS_ZH`（全形標點）、`SYMBOLS_EN`。
- 最下面一列（切換鍵、空白、下一項）在 `rowsOf` 裡依鍵盤類型組合。

範例：Email 鍵盤再加一個 `.com.tw` 鍵：

```js
if (layout === 'email') {
  return [...QWERTY, [MODE('sym'), '@', '_', { fn: 'text', text: '.com', w: 2 }, { fn: 'text', text: '.com.tw', w: 2 }, NEXT]]
}
```

### 3.3 新增或修改功能鍵

功能鍵的處理集中在 [VirtualKeyboard.vue](../src/components/VirtualKeyboard.vue)：

| 要改的地方 | 位置 |
| --- | --- |
| 按下後做什麼 | `pressFn` 的 `switch (key.fn)` |
| 鍵上顯示的文字 | `fnLabel` |
| 樣式（例如主要按鈕的藍底） | `keyClass` ＋ `<style>` 的 `.vkb__key--*` |
| 長按連續觸發（目前只有 ⌫） | `startRepeat` |

目前有的 `fn`：`backspace`、`space`、`shift`（單次大寫 → 鎖定 → 關閉）、`mode`（切換 `zh`／`en`／`sym`，用 `to` 指定）、`next`（下一項／完成）、`clear`（清空欄位）、`text`。

新增功能鍵的步驟：在 `layouts.js` 放 `{ fn: 'xxx' }` → 在 `pressFn` 加 `case 'xxx'` → 在 `fnLabel` 加顯示文字（需要多語系就到三個語系檔加 `keyboard.xxx`）。

### 3.4 新增一種鍵盤類型

以新增「只有大寫英文字母」的 `upper` 為例：

1. `layouts.js` 的 `rowsOf`：加上 `if (layout === 'upper') return [...]`。如果寬度不是 11 欄，也要改 `columnsOf`。
2. `VirtualKeyboard.vue` 的 `open`：決定預設 `mode` 和 `shift`。目前 `alnum` 的寫法是 `shift.value = 'lock'`，可以參考。
3. 需要特別寬度時，在 `<style>` 加 `.vkb--upper { --kb-width: ... }`。根元素已經有 `vkb--{layout}` class，數字鍵盤的 `.vkb--numeric` 就是這樣寫的。
4. 在輸入框上使用 `data-keyboard="upper"`，並更新 README 和本文的表格。

### 3.5 外觀與尺寸

都在 `VirtualKeyboard.vue` 的 `<style scoped>` 裡：

| 變數／規則 | 用途 | 目前的值 |
| --- | --- | --- |
| `--kb-width` | 鍵盤寬度 | `min(1180px, 100vw - 32px)`；數字鍵盤 `min(520px, …)` |
| `--key-h` | 按鍵與候選字列的高度 | `clamp(48px, 6.4vh, 70px)` |
| `--gap` | 按鍵間距 | `8px` |
| `.vkb__key` `font-size` | 按鍵文字大小 | `26px`（功能鍵 `20px`） |
| `.vkb__key--tone` | 聲調鍵顏色 | 橘色 |
| `z-index` | 圖層 | `1200`：高於 Ant Design 對話框（1000）和訊息（1010），低於離線提示（1500）和廣告（2000） |

如果現場螢幕是**直向**，或解析度和 1920×1080 差很多，優先調 `--key-h` 和 `--kb-width`。

### 3.6 候選字

| 調整 | 位置 |
| --- | --- |
| 每頁幾個候選字 | `VirtualKeyboard.vue` 的 `PAGE_SIZE`（目前 10） |
| 候選字查詢方式（有沒有打聲調） | `zhuyin.js` 的 `candidates` |
| 打完聲調再打注音時自動選第一個字 | `VirtualKeyboard.vue` 的 `pressChar` |
| 空白鍵選第一個字 | `pressFn` 的 `case 'space'` |
| 一聲鍵的符號 | `zhuyin.js` 的 `TONE_1`（`ˉ`，查字庫時會去掉） |
| 「查無此讀音」等提示文字 | 語系檔 `keyboard.noCandidates`、`keyboard.hint` |
| 加入特殊字、調整個別字的順序 | `zhuyinCustom.js`，見 3.7 |

### 3.7 自訂候選字（特殊字、人名用字、公司名用字）

遇到下面兩種情況時，修改 [src/keyboard/zhuyinCustom.js](../src/keyboard/zhuyinCustom.js)：

- **字庫沒有這個字**：例如「峯」。字庫只收 Big5 字，部分異體字不在裡面。
- **字庫有，但排很後面**：例如「媗」在 ㄒㄩㄢ 排第 28 個，要翻好幾頁。進駐公司名稱裡的字、常見訪客的姓名用字，也可以用同樣方式提前。

```js
export default {
  'ㄈㄥ': '峯',      // 一聲不加符號
  'ㄒㄩㄢ': '媗',    // 人名用字，提到最前面
  'ㄒㄩㄢˊ': '玄璿', // 可以放多個字，依序排列
}
```

規則：

- **key 是含聲調的讀音**，一聲不加符號（不要寫 `ˉ`）；輕聲寫在最後，例如 `'ㄉㄜ˙'`。
- **value 是字串**，可以放多個字，會依序排在該讀音候選字的最前面（空白會被忽略）。字庫原本就有的字會移到前面，不會重複出現。
- 不打聲調時（只打 ㄒㄩㄢ），同音節所有聲調的自訂字也會排在最前面。打了聲調後，只顯示該聲調的自訂字。
- 同一個字有多個讀音時，每個讀音各寫一筆。
- 改完重新建置（`npm run build`）就會生效，不需要重跑字庫腳本。

> **不要直接改 `zhuyinDict.js`**：那是腳本產生的檔案，下次重新產生時會被覆蓋。

合併邏輯在 [zhuyin.js](../src/keyboard/zhuyin.js) 的 `customByReading`、`customBySyllable` 與 `merge`。

**罕用字的字型**：新增的字要先確認訪客機的字型（Noto Sans TC、微軟正黑體）顯示得出來。顯示不出來的話，候選字和輸入框會出現方框（豆腐字）。字型設定在 `App.vue` 的 `theme.token.fontFamily` 和 `global.css` 的 `body`。

**要大量加字時**：與其一筆一筆寫進自訂檔，不如改字庫腳本的 `ENCODINGS`（見 3.8）擴大收字範圍。

### 3.8 更新注音字庫或排序

字庫由 [build-zhuyin-dict.mjs](../scripts/build-zhuyin-dict.mjs) 從小麥注音 McBopomofo（MIT 授權）的資料產生，產生結果已納入版控。

```bash
node scripts/build-zhuyin-dict.mjs   # 需連網
```

- **更新資料版本**：改腳本裡的 `COMMIT`（固定版本，重跑結果才會一致）。
- **收字範圍**：`ENCODINGS`，目前是 `big5` 和 `big5e`，排除簡體等 `utf8` 字。若要收更多罕用字，可以加 `big5-hkscs`、`cns`，字庫會變大。
- **排序方式**：同一個「字＋讀音」在各詞的詞頻加總；單字本身的詞頻算在該字最常用的讀音上。要改排序就改腳本中段的計分邏輯。
- **輸出內容**：兩份對照表。`byReading`：含聲調的讀音 → 字，一聲不加符號。`bySyllable`：不分聲調的音節 → 字。
- 檔頭保留了 MIT 授權聲明（`/*! … */`），請不要刪掉。
- 字庫約 110 kB（gzip 約 70 kB），會直接打包進前端。專案刻意不使用延遲載入（原因見 [src/router/index.js](../src/router/index.js)），所以**不要改成 dynamic import**。

### 3.9 版面避讓（鍵盤擋住內容）

| 行為 | 位置 |
| --- | --- |
| 鍵盤開啟時頁面底部留出鍵盤高度 | `global.css`：`body.kb-open .kiosk { padding-bottom: var(--kb-height) }` |
| 對話框移到鍵盤上方置中 | `global.css`：`body.kb-open .ant-modal-wrap { bottom: var(--kb-height) }` |
| 輸入框被擋住時捲動 | `VirtualKeyboard.vue` 的 `scrollTargetIntoView`：捲到可見區域的上方 1/3，下方內容（例如搜尋結果）也看得到 |

注意：Ant Design 的 reset 設了 `box-sizing: border-box`，所以 padding 加在 `body` 上**沒有用**（會被吃進 100% 高度裡），要加在 `.kiosk`（[KioskLayout](../src/components/KioskLayout.vue) 的根元素）上。新畫面如果沒有用 KioskLayout，需要自己處理避讓。

### 3.10 收起鍵盤的時機

- 點畫面其他地方：`onFocusOut` 延遲 **200ms** 才收。這是為了避免鍵盤收起、版面位移時，同一次點擊（例如「送出登記」）點錯位置。
- 「收起」按鈕：`hide`。最後一欄的「完成」：`pressFn` 的 `case 'next'`。
- 換頁：`router.afterEach`。

### 3.11 讓櫃台螢幕也使用

[App.vue](../src/App.vue) 裡 `<VirtualKeyboard />` 放在 `<template v-if="isVisitor">` 中，移到外面即可。注意：櫃台的系統設定是 Ant Design `a-drawer`，目前避讓規則只處理對話框；抽屜被擋住的話要在 `global.css` 補 `.ant-drawer` 的規則。

### 3.12 關閉內建鍵盤、改用 Windows 觸控鍵盤

開關為 `.env` 的 `VITE_VIRTUAL_KEYBOARD`（預設 `true`），可在櫃台「系統設定 → 訪客機 → 螢幕鍵盤（內建注音）」切換，訪客畫面回到首頁重新整理後生效（`apply: 'reload'`）。

串接方式：
- `server/envSettings.js`：`SCHEMA` 的 `kiosk` 群組定義欄位；`getClientConfig` 轉成 `virtualKeyboard` 注入 index.html。
- `src/config.js`：`appConfig.virtualKeyboard`（開發模式讀 `import.meta.env`，未設定視為開啟）。
- `src/App.vue`：`<VirtualKeyboard v-if="appConfig.virtualKeyboard" />`。

關閉時元件不會掛載，所以 `suppressNativeKeyboard` 不會執行，輸入框不會被設成 `inputmode="none"`，Windows 觸控鍵盤可以正常跳出。注意：
- `data-keyboard` 只對內建鍵盤有效。要讓 Windows 鍵盤顯示對應配列，請在輸入框另外加 `inputmode`（手機 `tel`、Email `email`；`FormView.vue` 已加）。內建鍵盤開啟時以 `data-keyboard` 為準，`inputmode` 會先存到 `data-inputmode`，不衝突。
- Windows 鍵盤不會通知網頁自己的高度，`body.kb-open` 的版面避讓與自動捲動都不會作用；輸入框被擋住時要靠 Windows 或瀏覽器自己處理。
- Windows 觸控鍵盤是否自動跳出，取決於 Windows 設定（平板模式、「未連接鍵盤時顯示觸控鍵盤」），網頁無法強制叫出。
- Windows 鍵盤上有設定、語言切換等按鈕，kiosk 環境請評估訪客是否可能藉此離開畫面。

---

## 4. 注意事項

- **不要移除鍵盤根元素的 `@pointerdown.prevent @mousedown.prevent`**（見 2.1）。
- **`data-keyboard` 要放在 `<a-input>` 上**：Ant Design 會把它轉給內部的 `<input>`。用了 `allow-clear` 或 suffix 時外面會多包一層，屬性也一樣會轉給 input。
- **閒置倒數**：[useIdleReset.js](../src/composables/useIdleReset.js) 監聽 window 的 `pointerdown`。按鍵盤會重設倒數，打字時不會被踢回首頁。
- **實體鍵盤仍可用**：螢幕鍵盤不攔截實體按鍵，維修人員接上鍵盤照樣可以打字。
- **組字中途換欄或收起**，未選字的注音會被丟棄（`open`／`close` 會呼叫 `composer.clear()`）。按「下一項」或切換模式則會先送出第一個候選字。
- **罕用字**：`deleteBackward` 以字元（code point）為單位刪除，避免罕用字（surrogate pair）只被刪掉一半，請保留這個寫法。

---

## 5. 測試方式

### 手動測試清單

1. **無預約 → 選樓層 → 公司搜尋**：用注音打「台」（ㄊㄞˊ），清單要能篩出公司，結果不會被鍵盤擋住。
2. **填寫資料**：
   - 姓名：打 ㄨㄤ（不打聲調）後選「王」；打 ㄒㄧㄠˇ 後直接打 ㄇㄧㄥˊ，「小」要自動送出。
   - 按「下一項」到手機：出現數字鍵盤，打第 11 碼要被擋下。
   - Email：用 `@`、`.com` 鍵輸入，按 ⌫ 刪除。
   - 訪客公司：切換 ABC、⇧、符號。最後一欄顯示「完成」，按下後鍵盤收起、版面復原。
3. **證件手動輸入對話框**：證件號碼預設大寫；對話框位於鍵盤上方，「確認」按得到。
4. **切換英文／日文介面**：文字鍵盤預設改為 ABC。
5. **櫃台螢幕 `/staff`**：不應出現鍵盤。
6. **開關**：系統設定關閉「螢幕鍵盤（內建注音）」→ 訪客畫面回首頁後，點輸入框不出現內建鍵盤、Windows 觸控鍵盤可跳出（手機欄位為數字配列）；再打開後恢復內建鍵盤。

### 自動化（Playwright）

開發時曾用 `playwright-core` 搭配 Edge 驗證（腳本沒有放進專案）。要點：

- `browser.newContext({ viewport: { width: 1920, height: 1080 }, hasTouch: true })`，用 `locator.tap()` 模擬觸控。
- 後端資料用 `page.route('**/api/factory/data_setting/index**', …)` 模擬樓層與公司。
- 要直接進入需要前置步驟的頁面（例如 `/identity`）時，可以在 Vite dev 模式下設定 store 再換頁：

  ```js
  await page.evaluate(async () => {
    const { visit } = await import('/src/stores/visit.js')
    visit.mode = 'appointment'
    visit.visitor = { name: '測試' }
    document.getElementById('app').__vue_app__.config.globalProperties.$router.push('/identity')
  })
  ```
