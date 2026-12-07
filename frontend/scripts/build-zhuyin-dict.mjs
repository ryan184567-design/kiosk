// 產生螢幕鍵盤注音輸入用的字庫：src/keyboard/zhuyinDict.js
//
// 資料來源：小麥注音輸入法 McBopomofo（MIT License）的 Source/Data
//   BPMFBase.txt      單字與讀音（字 注音 拼音 鍵位 編碼）
//   BPMFMappings.txt  詞與逐字讀音（詞 讀音1 讀音2 ...）
//   phrase.occ        詞頻（詞 次數）
//
// 常用度：同一個「字＋讀音」出現在各詞中的詞頻加總；單字本身的詞頻算在該字最常用的讀音上。
// 只收 Big5 範圍的字（排除簡體等 utf8 字），候選字依常用度排序。
//
// 用法：node scripts/build-zhuyin-dict.mjs（需連網；字庫已產生並納入版控，平常不需重跑）
import { writeFile } from 'node:fs/promises'
import { fileURLToPath } from 'node:url'

// 固定版本，重跑結果才會一致；要更新字庫時改成新的 commit
const COMMIT = 'd2ab27f4cb637307ec19cb0ac0ec04c8869f5439'
const BASE = `https://raw.githubusercontent.com/openvanilla/McBopomofo/${COMMIT}`
const OUT = fileURLToPath(new URL('../src/keyboard/zhuyinDict.js', import.meta.url))
const ENCODINGS = new Set(['big5', 'big5e'])
const isBopomofo = (ch) => /^[㄀-ㄯˇˊˋ˙]+$/u.test(ch)

async function fetchText(path) {
  const res = await fetch(`${BASE}/${path}`)
  if (!res.ok) throw new Error(`下載失敗 ${path}：HTTP ${res.status}`)
  return res.text()
}

const lines = (text) => text.split(/\r?\n/).filter((l) => l && !l.startsWith('#'))

const [base, mappings, occText, license] = await Promise.all([
  fetchText('Source/Data/BPMFBase.txt'),
  fetchText('Source/Data/BPMFMappings.txt'),
  fetchText('Source/Data/phrase.occ'),
  fetchText('LICENSE.txt'),
])

const occ = new Map()
for (const l of lines(occText)) {
  const [word, n] = l.split(/\s+/)
  occ.set(word, Number(n) || 0)
}

// 字 → { 讀音 → 分數 }，依 BPMFBase 的順序保留
const chars = new Map()
for (const l of lines(base)) {
  const [ch, reading, , , enc] = l.split(/\s+/)
  if (!ENCODINGS.has(enc) || [...ch].length !== 1 || isBopomofo(ch)) continue
  if (!chars.has(ch)) chars.set(ch, new Map())
  chars.get(ch).set(reading, 0)
}

// 詞中的字：詞頻加到該字在此詞的讀音上
for (const l of lines(mappings)) {
  const [word, ...readings] = l.split(/\s+/)
  const glyphs = [...word]
  if (glyphs.length < 2 || glyphs.length !== readings.length) continue
  const n = occ.get(word) || 0
  if (!n) continue
  glyphs.forEach((ch, i) => {
    const r = chars.get(ch)
    if (r?.has(readings[i])) r.set(readings[i], r.get(readings[i]) + n)
  })
}

// 單字本身的詞頻：算在分數最高（最常用）的讀音上
for (const [ch, r] of chars) {
  const n = occ.get(ch) || 0
  if (!n) continue
  let best = null
  for (const [reading, score] of r) if (best === null || score > r.get(best)) best = reading
  r.set(best, r.get(best) + n)
}

// 讀音 → [[字, 分數]]；不分聲調的音節 → { 字 → 最高分 }（同字多個聲調只列一次）
const byReading = new Map()
const bySyllable = new Map()
for (const [ch, r] of chars) {
  for (const [reading, score] of r) {
    if (!byReading.has(reading)) byReading.set(reading, [])
    byReading.get(reading).push([ch, score])

    const syllable = reading.replace(/[ˊˇˋ˙]/gu, '')
    if (!bySyllable.has(syllable)) bySyllable.set(syllable, new Map())
    const s = bySyllable.get(syllable)
    s.set(ch, Math.max(s.get(ch) ?? 0, score))
  }
}

// Array.prototype.sort 為穩定排序：同分時保留 BPMFBase 原順序
const toDict = (map, entries) => {
  const out = {}
  for (const key of [...map.keys()].sort()) {
    out[key] = entries(map.get(key))
      .sort((a, b) => b[1] - a[1])
      .map(([ch]) => ch)
      .join('')
  }
  return out
}
const dict = toDict(byReading, (list) => list)
const syllables = toDict(bySyllable, (m) => [...m])

const header = `/*! 注音字庫：由 scripts/build-zhuyin-dict.mjs 產生，請勿手動修改
 * 資料來源：McBopomofo ${COMMIT.slice(0, 7)} (https://github.com/openvanilla/McBopomofo)
 *
${license
  .trim()
  .split(/\r?\n/)
  .map((l) => ` * ${l}`.trimEnd())
  .join('\n')}
 */
`
await writeFile(
  OUT,
  `${header}
// 讀音（含聲調，一聲不加符號）→ 候選字（依常用度排序）
export const byReading = ${JSON.stringify(dict)}

// 音節（不分聲調）→ 候選字（依常用度排序）
export const bySyllable = ${JSON.stringify(syllables)}
`,
)

const total = Object.values(dict).reduce((s, v) => s + [...v].length, 0)
console.log(
  `已產生 ${OUT}：${Object.keys(dict).length} 個讀音、${Object.keys(syllables).length} 個音節、${chars.size} 字（${total} 筆字音）`,
)
