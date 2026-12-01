// 印表機狀態偵測：供訪客機狀態回報（server/kioskReporter.js）判斷「缺紙」「連接故障」
//
// 依 PRINTER_TYPE 用不同方式偵測，偵測不到（不支援或查詢失敗）回 null，呼叫端沿用上一次的結果：
//   mock     永遠正常
//   windows  Win32_Printer：找不到印表機、離線（WorkOffline／PrinterStatus=7／DetectedErrorState=9）→ 連接故障；
//            DetectedErrorState=4（No Paper）→ 缺紙。是否回報缺紙取決於印表機驅動程式
//   network  TCP 連線失敗 → 連接故障；連上後送 ESC/POS 即時狀態查詢 DLE EOT 4（紙張感測器），
//            回應 bit 5、6 為 1 → 缺紙；印表機不回應時只判斷連線
//   device   Linux：裝置檔不存在或不可寫 → 連接故障；Windows COM 埠：裝置管理員找不到或狀態不是 OK → 連接故障
//   cups     lpstat -p：查不到或為 disabled → 連接故障
import { execFile } from 'node:child_process'
import fs from 'node:fs/promises'
import net from 'node:net'
import { getPrinterSettings } from './settings.js'
import { isPrinting } from './index.js'

export const PRINTER_PAPER_OUT = 'PRINTER_PAPER_OUT'
export const PRINTER_DISCONNECTED = 'PRINTER_DISCONNECTED'

const run = (cmd, args) =>
  new Promise((resolve) => {
    execFile(cmd, args, { timeout: 15000, windowsHide: true }, (err, stdout) => resolve(err ? null : stdout.trim()))
  })

const ps = (script) =>
  run('powershell.exe', ['-NoProfile', '-Command', `[Console]::OutputEncoding=[Text.Encoding]::UTF8; ${script}`])

const parseJson = (s) => {
  try {
    return s ? [].concat(JSON.parse(s)) : []
  } catch {
    return null
  }
}

async function checkWindows({ name }) {
  const out = await ps(
    'Get-CimInstance Win32_Printer | Select-Object Name, Default, WorkOffline, PrinterStatus, DetectedErrorState | ConvertTo-Json -Compress',
  )
  const list = out === null ? null : parseJson(out)
  if (list === null) return null
  const p = name ? list.find((x) => x.Name === name) : list.find((x) => x.Default)
  if (!p) return { faults: [PRINTER_DISCONNECTED], detail: `找不到印表機 ${name || '（預設印表機）'}` }
  if (p.WorkOffline || p.PrinterStatus === 7 || p.DetectedErrorState === 9) {
    return { faults: [PRINTER_DISCONNECTED], detail: `印表機 ${p.Name} 離線` }
  }
  if (p.DetectedErrorState === 4) return { faults: [PRINTER_PAPER_OUT], detail: `印表機 ${p.Name} 缺紙` }
  return { faults: [], detail: '' }
}

function checkNetwork({ host, port }) {
  if (!host) return Promise.resolve({ faults: [PRINTER_DISCONNECTED], detail: 'PRINTER_HOST 未設定' })
  return new Promise((resolve) => {
    let connected = false
    let done = false
    const finish = (r) => {
      if (done) return
      done = true
      socket.destroy()
      resolve(r)
    }
    const socket = net.createConnection({ host, port })
    socket.setTimeout(3000)
    socket.on('connect', () => {
      connected = true
      socket.write(Buffer.from([0x10, 0x04, 0x04])) // DLE EOT 4：紙張感測器狀態
    })
    socket.on('data', (buf) => {
      const paperOut = (buf[0] & 0x60) === 0x60
      finish({ faults: paperOut ? [PRINTER_PAPER_OUT] : [], detail: paperOut ? `印表機 ${host} 缺紙` : '' })
    })
    // 連上但不回應狀態：只能確認連線正常
    socket.on('timeout', () =>
      finish(connected ? { faults: [], detail: '' } : { faults: [PRINTER_DISCONNECTED], detail: `連線印表機逾時 ${host}:${port}` }),
    )
    socket.on('error', (err) =>
      finish(connected ? { faults: [], detail: '' } : { faults: [PRINTER_DISCONNECTED], detail: `無法連線印表機 ${host}:${port}：${err.code || err.message}` }),
    )
  })
}

async function checkDevice({ device }) {
  if (!device) return { faults: [PRINTER_DISCONNECTED], detail: 'PRINTER_DEVICE 未設定' }
  if (process.platform === 'win32') {
    const com = /^(COM\d+):?$/i.exec(device)?.[1]?.toUpperCase()
    if (!com) return null
    const out = await ps(
      `Get-CimInstance Win32_PnPEntity -Filter "Name LIKE '%(${com})%'" | Select-Object Name, Status | ConvertTo-Json -Compress`,
    )
    const list = out === null ? null : parseJson(out)
    if (list === null) return null
    const hit = list.find((p) => new RegExp(`\\(${com}\\)`, 'i').test(p.Name))
    if (!hit) return { faults: [PRINTER_DISCONNECTED], detail: `找不到 ${com}（印表機未接上）` }
    if (hit.Status !== 'OK') return { faults: [PRINTER_DISCONNECTED], detail: `${com} 狀態異常：${hit.Status}` }
    return { faults: [], detail: '' }
  }
  try {
    await fs.access(device, fs.constants.W_OK)
    return { faults: [], detail: '' }
  } catch (err) {
    return { faults: [PRINTER_DISCONNECTED], detail: `無法存取 ${device}：${err.code || err.message}` }
  }
}

async function checkCups({ name }) {
  const out = await run('lpstat', name ? ['-p', name] : ['-d'])
  if (out === null) return { faults: [PRINTER_DISCONNECTED], detail: `查不到印表機 ${name || '（預設）'}` }
  if (name && /disabled/i.test(out)) return { faults: [PRINTER_DISCONNECTED], detail: `印表機 ${name} 已停用` }
  return { faults: [], detail: '' }
}

/**
 * 偵測印表機目前的故障
 * @returns {Promise<{ faults: string[], detail: string } | null>} null = 無法判斷（沿用上一次結果）
 */
export async function checkPrinterStatus() {
  const s = getPrinterSettings()
  let type = s.type
  if (type === 'usb') type = process.platform === 'win32' ? 'windows' : 'device'
  const device = s.device || (process.platform === 'win32' ? '' : '/dev/usb/lp0')

  switch (type) {
    case 'mock':
      return { faults: [], detail: '' }
    case 'windows':
      return checkWindows(s)
    case 'network':
      // 列印中不另開連線（多數網路印表機同時只接受一個連線）
      return isPrinting() ? null : checkNetwork(s)
    case 'device':
      return checkDevice({ device })
    case 'cups':
      return checkCups(s)
    default:
      return null
  }
}
