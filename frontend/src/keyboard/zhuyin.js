// 螢幕鍵盤的注音組字：聲母 + 介音 + 韻母 + 聲調，同一位置再按會取代
// 不打聲調也會列出候選字（不分聲調、依常用度排序），打了聲調再縮小範圍
import { computed, reactive } from 'vue'
import { byReading, bySyllable } from './zhuyinDict'
import custom from './zhuyinCustom'

const INITIALS = 'ㄅㄆㄇㄈㄉㄊㄋㄌㄍㄎㄏㄐㄑㄒㄓㄔㄕㄖㄗㄘㄙ'
const MEDIALS = 'ㄧㄨㄩ'
const FINALS = 'ㄚㄛㄜㄝㄞㄟㄠㄡㄢㄣㄤㄥㄦ'
/** 一聲鍵（字庫中一聲不加符號，查詢時去掉） */
export const TONE_1 = 'ˉ'
const TONES = `${TONE_1}ˊˇˋ˙`

const slotOf = (sym) => {
  if (INITIALS.includes(sym)) return 'initial'
  if (MEDIALS.includes(sym)) return 'medial'
  if (FINALS.includes(sym)) return 'final'
  if (TONES.includes(sym)) return 'tone'
  return null
}

// 自訂候選字（zhuyinCustom.js）：依讀音、以及不分聲調的音節各整理一份，查詢時排在字庫結果前面
const customByReading = {}
const customBySyllable = {}
for (const [reading, chars] of Object.entries(custom)) {
  const list = [...chars.replace(/\s/g, '')]
  const syllable = reading.replace(/[ˊˇˋ˙]/gu, '')
  customByReading[reading] = [...(customByReading[reading] || []), ...list]
  customBySyllable[syllable] = [...(customBySyllable[syllable] || []), ...list]
}

/** 合併自訂字與字庫：自訂字在前，去除重複 */
const merge = (extra = [], dict = '') => [...new Set([...extra, ...dict])]

export const isZhuyin = (sym) => slotOf(sym) !== null
export const isTone = (sym) => slotOf(sym) === 'tone'

export function createComposer() {
  const s = reactive({ initial: '', medial: '', final: '', tone: '' })

  const syllable = computed(() => s.initial + s.medial + s.final)
  const composing = computed(() => !!(syllable.value || s.tone))
  /** 畫面上顯示的組字（一聲顯示 ˉ） */
  const display = computed(() => syllable.value + s.tone)

  const candidates = computed(() => {
    if (!syllable.value) return []
    if (s.tone) {
      const reading = syllable.value + (s.tone === TONE_1 ? '' : s.tone)
      return merge(customByReading[reading], byReading[reading])
    }
    return merge(customBySyllable[syllable.value], bySyllable[syllable.value])
  })

  /** 已打聲調（一個字的讀音已完整） */
  const complete = computed(() => !!(syllable.value && s.tone))

  /** 輸入一個注音符號；沒有聲母/介音/韻母時不接受聲調 */
  const input = (sym) => {
    const slot = slotOf(sym)
    if (!slot || (slot === 'tone' && !syllable.value)) return
    s[slot] = sym
  }

  /** 由後往前刪除一個符號；回傳是否有刪除 */
  const backspace = () => {
    for (const slot of ['tone', 'final', 'medial', 'initial']) {
      if (s[slot]) {
        s[slot] = ''
        return true
      }
    }
    return false
  }

  const clear = () => {
    s.initial = s.medial = s.final = s.tone = ''
  }

  return { composing, complete, display, candidates, input, backspace, clear }
}
