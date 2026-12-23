// 證件掃描器測試：依 .env 的 SCANNER_* 設定連線 Plustek WebFXScan，等待插入一張證件，
// 在畫面上列出「原始辨識資料」與轉換後的結果，用於確認欄位對應（見 parse.js）。
// 用法：npm run idcard:test                    （等待插入證件，自動掃描）
//       npm run idcard:test -- --now           （立即掃描已放入的證件）
//       npm run idcard:test -- --save-image    （另將疑似圖片的 base64 欄位存成檔案到系統暫存資料夾）
//       npm run idcard:test -- --type passport （指定辨識類型，預設依 SCANNER_RECOGNIZE_TYPE）
//         頁面可選：twid（身分證）| passport（護照）；僅測試用：insurance（健保卡）、twrc（居留證）等 SDK 支援的 recognize-type
// ※ 原始資料含個資，只輸出到畫面，不寫入記錄檔；請勿截圖外傳。存下的圖片確認後請刪除。
import dotenv from 'dotenv'
import fs from 'node:fs'
import os from 'node:os'
import path from 'node:path'
import { fileURLToPath } from 'node:url'

const __dirname = path.dirname(fileURLToPath(import.meta.url))
dotenv.config({ path: path.resolve(__dirname, '../../.env'), quiet: true })

const { DOC_TYPES, ScannerService, readScannerConfig } = await import('./index.js')

const typeArg = (() => {
  const i = process.argv.findIndex((a) => a === '--type' || a.startsWith('--type='))
  if (i < 0) return ''
  return process.argv[i].includes('=') ? process.argv[i].split('=')[1] : process.argv[i + 1] || ''
})()
const config = { ...readScannerConfig(), type: 'plustek', ...(typeArg && { recognizeType: typeArg }) }
const scanNowFlag = process.argv.includes('--now')
const saveImageFlag = process.argv.includes('--save-image')
const WAIT_SECONDS = 120

// base64 開頭 → 圖片格式
const IMAGE_SIGNATURES = [
  ['/9j/', 'jpg'],
  ['iVBORw0KGgo', 'png'],
  ['Qk', 'bmp'],
  ['SUkq', 'tif'],
  ['TU0AKg', 'tif'],
  ['JVBERi', 'pdf'],
]
const detectImage = (s) => {
  const body = s.replace(/^data:[^;]+;base64,/, '').replace(/\s+/g, '')
  const hit = IMAGE_SIGNATURES.find(([sig]) => body.startsWith(sig))
  return hit ? { ext: hit[1], body } : null
}

/** 列出 LIBWFX_NOTIFY_IMAGE_DONE 的資料結構：欄位路徑、型別、長度（不印出內容，recognizedata 除外已於上方列出） */
function describeRaw(value, prefix = '', images = []) {
  if (value === null || value === undefined) {
    console.log(`  ${prefix || '(root)'}: ${value}`)
  } else if (Array.isArray(value)) {
    console.log(`  ${prefix}: array[${value.length}]`)
    value.forEach((v, i) => describeRaw(v, `${prefix}[${i}]`, images))
  } else if (typeof value === 'object') {
    for (const [k, v] of Object.entries(value)) {
      const p = prefix ? `${prefix}.${k}` : k
      if (k === 'recognizedata') console.log(`  ${p}: （辨識資料，見上方）`)
      else describeRaw(v, p, images)
    }
  } else if (typeof value === 'string') {
    const img = value.length > 200 ? detectImage(value) : null
    const info = img ? `★ 疑似 ${img.ext} 圖片（base64）` : value.length > 200 ? `開頭 ${JSON.stringify(value.slice(0, 16))}…` : ''
    console.log(`  ${prefix}: string(${value.length}) ${info}`)
    if (img) images.push({ path: prefix, ...img })
  } else {
    console.log(`  ${prefix}: ${typeof value} = ${value}`)
  }
  return images
}

let rawNo = 0
function onRawImageDone(data) {
  rawNo += 1
  console.log(`\n── 第 ${rawNo} 則 IMAGE_DONE 原始資料結構 ──`)
  const images = describeRaw(data)
  if (!images.length) {
    console.log('  （未發現 base64 圖片欄位）')
    return
  }
  if (!saveImageFlag) {
    console.log('  發現圖片欄位；加上 --save-image 可存成檔案查看')
    return
  }
  const dir = path.join(os.tmpdir(), 'kiosk-idcard-test')
  fs.mkdirSync(dir, { recursive: true })
  images.forEach((img, i) => {
    const file = path.join(dir, `scan-${Date.now()}-${rawNo}-${i}.${img.ext}`)
    fs.writeFileSync(file, Buffer.from(img.body, 'base64'))
    console.log(`  已存檔 ${img.path} → ${file}`)
  })
}

console.log(`連線 Plustek WebFXScan：ws://${config.host}:${config.port}/webscan2`)
console.log(`辨識類型：${config.recognizeType}${DOC_TYPES.includes(config.recognizeType) ? '' : '（僅測試用，頁面尚未提供）'}；裝置：${config.device || '（自動）'}；來源：${config.source || '（自動）'}\n`)

let pageNo = 0
let started = false
const done = (code) => {
  service.stop()
  setTimeout(() => process.exit(code), 200)
}

const service = new ScannerService(config, {
  onStatus: (s) => {
    if (s.ready && !started) {
      started = true
      console.log(`✔ 掃描器就緒：${s.device}（${s.source}）`)
      if (scanNowFlag) {
        service.scanNow().catch(() => {})
      } else {
        console.log(`請在 ${WAIT_SECONDS} 秒內插入證件…`)
        service.arm()
      }
    }
  },
  onScanning: () => console.log('… 掃描中'),
  onRawImageDone,
  onPage: (data) => {
    pageNo += 1
    console.log(`\n── 第 ${pageNo} 頁原始辨識資料（recognizedata）──`)
    console.dir(data, { depth: 10 })
  },
  onResult: (card) => {
    console.log('\n── 轉換結果（存入系統的資料）──')
    console.log(card)
    done(0)
  },
  onError: (err) => {
    console.error(`\n✕ 掃描失敗：${err.message}（${err.code}）`)
    if (err.code === 'NO_DATA') console.error('  請將上方原始資料的欄位名稱提供給開發人員調整 server/idscanner/parse.js')
    done(1)
  },
})
// 測試時允許頁面未提供的辨識類型（例 insurance）：直接指定，不經 setDocType 的白名單
service.docType = service.defaultDocType = config.recognizeType
service.start()

setTimeout(() => {
  const s = service.getStatus()
  console.error(
    `\n✕ ${WAIT_SECONDS} 秒內未完成：${
      !s.connected ? '無法連線掃描服務（請確認已安裝 Plustek SDK、服務已啟動、埠號正確）' : s.error || '未偵測到證件'
    }`,
  )
  done(1)
}, WAIT_SECONDS * 1000)
