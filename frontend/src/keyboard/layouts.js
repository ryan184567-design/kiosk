// 螢幕鍵盤配列
// 字串為輸入字元；物件為功能鍵：{ fn, w（寬度，以一般按鍵為 1）, to（切換到的模式）, text（輸入的字串） }
import { TONE_1 } from './zhuyin'

const BACKSPACE = { fn: 'backspace' }
const SHIFT = { fn: 'shift', w: 1.5 }
const NEXT = { fn: 'next', w: 3 }
const SPACE = (w = 5) => ({ fn: 'space', w })
const MODE = (to) => ({ fn: 'mode', to, w: 1.5 })

const DIGITS = [...'1234567890']

// 注音：大千配列（一般實體鍵盤上的注音位置），另加一聲鍵
const ZHUYIN = [
  ['ㄅ', 'ㄉ', 'ˇ', 'ˋ', 'ㄓ', 'ˊ', '˙', 'ㄚ', 'ㄞ', 'ㄢ', 'ㄦ'],
  ['ㄆ', 'ㄊ', 'ㄍ', 'ㄐ', 'ㄔ', 'ㄗ', 'ㄧ', 'ㄛ', 'ㄟ', 'ㄣ', BACKSPACE],
  ['ㄇ', 'ㄋ', 'ㄎ', 'ㄑ', 'ㄕ', 'ㄘ', 'ㄨ', 'ㄜ', 'ㄠ', 'ㄤ', TONE_1],
  ['ㄈ', 'ㄌ', 'ㄏ', 'ㄒ', 'ㄖ', 'ㄙ', 'ㄩ', 'ㄝ', 'ㄡ', 'ㄥ'],
]

const QWERTY = [
  [...DIGITS, BACKSPACE],
  [...'qwertyuiop'],
  [...'asdfghjkl'],
  [SHIFT, ...'zxcvbnm', '-', '.'],
]

const SYMBOLS = [
  [...DIGITS, BACKSPACE],
  ['@', '#', '$', '%', '&', '*', '(', ')', '-', '_'],
  ['+', '=', '/', '\\', ':', ';', "'", '"', '?', '!'],
]
const SYMBOLS_ZH = ['，', '。', '、', '？', '！', '：', '；', '「', '」', '～']
const SYMBOLS_EN = [',', '~', '^', '|', '<', '>', '[', ']', '{', '}']

/**
 * @param {string} layout text | email | alnum | numeric
 * @param {string} mode   zh | en | sym（numeric 不使用）
 * @param {string} textMode 文字鍵盤目前的語言（zh | en），符號頁「返回」用
 */
export function rowsOf(layout, mode, textMode) {
  if (layout === 'numeric') {
    return [[...'123'], [...'456'], [...'789'], [{ fn: 'clear' }, '0', BACKSPACE], [NEXT]]
  }

  if (mode === 'sym') {
    const back = layout === 'text' ? textMode : 'en'
    return [
      ...SYMBOLS,
      layout === 'text' ? SYMBOLS_ZH : SYMBOLS_EN,
      [MODE(back), SPACE(6.5), NEXT],
    ]
  }

  if (layout === 'email') {
    return [...QWERTY, [MODE('sym'), '@', '_', { fn: 'text', text: '.com', w: 2 }, NEXT]]
  }
  if (layout === 'alnum') {
    return [...QWERTY, [MODE('sym'), SPACE(), NEXT]]
  }
  if (mode === 'zh') {
    return [...ZHUYIN, [MODE('en'), MODE('sym'), SPACE(), NEXT]]
  }
  return [...QWERTY, [MODE('zh'), MODE('sym'), SPACE(), NEXT]]
}

/** 每列最多幾個一般按鍵寬（決定按鍵大小） */
export const columnsOf = (layout) => (layout === 'numeric' ? 3 : 11)
