// 螢幕鍵盤與輸入框之間的橋接：判斷哪些輸入框要開鍵盤、寫入文字並通知 Vue / Ant Design 更新
//
// 輸入框可用 data-keyboard 指定鍵盤類型：
//   text（預設，注音 / 英文 / 符號）| email | numeric（數字鍵盤）| alnum（大寫英數，例如證件號碼）| off（不開鍵盤）
// 未指定時依 inputmode / type 判斷（numeric、tel → numeric；email → email）

const TEXT_TYPES = new Set(['text', 'search', 'email', 'tel', 'url', 'password', 'number'])

/** 是否為需要螢幕鍵盤的輸入框 */
export function isKeyboardTarget(el) {
  if (!el || el.disabled || el.readOnly) return false
  if (el.dataset?.keyboard === 'off') return false
  if (el.tagName === 'TEXTAREA') return true
  return el.tagName === 'INPUT' && TEXT_TYPES.has(el.type)
}

/** 依輸入框屬性決定鍵盤類型 */
export function layoutOf(el) {
  const declared = el.dataset.keyboard
  if (declared) return declared
  const mode = el.getAttribute('inputmode') || el.dataset.inputmode
  if (mode === 'numeric' || mode === 'tel' || mode === 'decimal' || el.type === 'tel' || el.type === 'number') {
    return 'numeric'
  }
  if (mode === 'email' || el.type === 'email') return 'email'
  return 'text'
}

/**
 * 不讓作業系統的觸控鍵盤（Windows 觸控鍵盤等）跳出來：inputmode="none"
 * 原本的 inputmode 保留到 data-inputmode，供 layoutOf 判斷鍵盤類型
 */
export function suppressNativeKeyboard(el) {
  const mode = el.getAttribute('inputmode')
  if (mode === 'none') return
  if (mode) el.dataset.inputmode = mode
  el.setAttribute('inputmode', 'none')
}

// 直接設定 value 不會觸發 Vue 的 v-model，需透過原生 setter 設定後再送出 input 事件
function setValue(el, value) {
  const proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype
  Object.getOwnPropertyDescriptor(proto, 'value').set.call(el, value)
  el.dispatchEvent(new Event('input', { bubbles: true }))
}

// email / number 類型不支援 selectionStart，一律視為游標在最後
function selection(el) {
  try {
    if (typeof el.selectionStart === 'number') return [el.selectionStart, el.selectionEnd]
  } catch {
    /* 不支援選取範圍的類型 */
  }
  return [el.value.length, el.value.length]
}

function setCaret(el, pos) {
  try {
    el.setSelectionRange(pos, pos)
  } catch {
    /* 不支援選取範圍的類型 */
  }
}

/** 在游標位置插入文字（取代選取範圍），超過 maxlength 的部分捨棄 */
export function insertText(el, text) {
  const [start, end] = selection(el)
  const value = el.value
  const max = el.maxLength > 0 ? el.maxLength : Infinity
  const room = max - (value.length - (end - start))
  const chars = [...text].slice(0, Math.max(0, room)).join('')
  if (!chars && start === end) return
  setValue(el, value.slice(0, start) + chars + value.slice(end))
  setCaret(el, start + chars.length)
}

/** 刪除游標前一個字（有選取範圍時刪除選取的文字） */
export function deleteBackward(el) {
  const [start, end] = selection(el)
  const value = el.value
  if (start !== end) {
    setValue(el, value.slice(0, start) + value.slice(end))
    setCaret(el, start)
    return
  }
  if (start === 0) return
  // 以字元（code point）為單位刪除，避免罕用字（surrogate pair）只刪一半
  const before = [...value.slice(0, start)]
  before.pop()
  const head = before.join('')
  setValue(el, head + value.slice(start))
  setCaret(el, head.length)
}

/** 清空輸入框 */
export function clearText(el) {
  if (!el.value) return
  setValue(el, '')
}

/** 同一個表單（或對話框 / 頁面）中的下一個輸入框；沒有則回傳 null */
export function nextTarget(el) {
  const scope = el.closest('form, .ant-modal, .kiosk') || document.body
  const inputs = [...scope.querySelectorAll('input, textarea')].filter(isKeyboardTarget)
  const i = inputs.indexOf(el)
  return i >= 0 ? inputs[i + 1] || null : null
}
