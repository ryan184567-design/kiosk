// 其他電腦連線的存取限制（網頁、API、socket 一律適用；本機 localhost 永遠允許）
//
// .env 設定（每次請求時讀取，系統設定修改後立即生效）：
//   REMOTE_ACCESS     off（預設）= 只允許本機 | on = 允許 REMOTE_ALLOW_IPS 內的電腦
//   REMOTE_ALLOW_IPS  允許的 IP，逗號分隔，可用 CIDR，例 192.168.1.20,192.168.1.0/24
//                     留空 = 所有私有網段（10.0.0.0/8、172.16.0.0/12、192.168.0.0/16）
//
// 與 http / https 無關：不論其他電腦經哪一種連線進來，都要通過這裡的檢查（https 設定見 server/https.js）。
import net from 'node:net'
import { logger } from './logger.js'

const PRIVATE_V4 = ['10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']
const PRIVATE_V6 = ['fc00::/7', 'fe80::/10']

/** IPv4-mapped IPv6（::ffff:192.168.1.5）轉回 IPv4 */
export const normalizeIp = (ip) => String(ip || '').replace(/^::ffff:(?=\d+\.\d+\.\d+\.\d+$)/i, '')

export const isLoopback = (ip) => {
  const a = normalizeIp(ip)
  return a === '::1' || /^127\./.test(a)
}

export function readRemoteConfig(env = process.env) {
  return {
    enabled: String(env.REMOTE_ACCESS || 'off').trim().toLowerCase() === 'on',
    allowIps: String(env.REMOTE_ALLOW_IPS || '')
      .split(/[,\s]+/)
      .map((s) => s.trim())
      .filter(Boolean),
  }
}

// 依設定字串快取 BlockList（設定修改後自動重建）
let cachedKey = null
let cachedList = null
let invalidEntries = []

function allowList(allowIps) {
  const key = allowIps.join(',')
  if (key === cachedKey) return cachedList
  const list = new net.BlockList()
  invalidEntries = []
  const entries = allowIps.length ? allowIps : [...PRIVATE_V4, ...PRIVATE_V6]
  for (const entry of entries) {
    const [addr, bits] = entry.split('/')
    const family = net.isIPv4(addr) ? 'ipv4' : net.isIPv6(addr) ? 'ipv6' : null
    if (!family) {
      invalidEntries.push(entry)
      continue
    }
    try {
      if (bits === undefined) list.addAddress(addr, family)
      else list.addSubnet(addr, Number(bits), family)
    } catch {
      invalidEntries.push(entry)
    }
  }
  if (invalidEntries.length) logger.warning('Access', `REMOTE_ALLOW_IPS 有無效的項目，已忽略：${invalidEntries.join(', ')}`)
  cachedKey = key
  cachedList = list
  return list
}

/** 此 IP 是否允許連線 */
export function isAllowed(ip, config = readRemoteConfig()) {
  const addr = normalizeIp(ip)
  if (isLoopback(addr)) return true
  if (!config.enabled) return false
  const family = net.isIPv4(addr) ? 'ipv4' : net.isIPv6(addr) ? 'ipv6' : null
  return !!family && allowList(config.allowIps).check(addr, family)
}

// 拒絕記錄：同一 IP 每 10 分鐘最多記一次，避免被掃描時灌爆記錄檔
const lastLogged = new Map()
function logDenied(ip, what) {
  const now = Date.now()
  if (now - (lastLogged.get(ip) || 0) < 10 * 60 * 1000) return
  lastLogged.set(ip, now)
  if (lastLogged.size > 1000) lastLogged.clear()
  logger.warning('Access', `拒絕其他電腦連線 ${ip}（${what}；REMOTE_ACCESS / REMOTE_ALLOW_IPS 未允許）`)
}

/** Express 中介層：未允許的電腦回 403（/health 不限制，供監控使用） */
export function remoteAccessMiddleware(req, res, next) {
  if (req.path === '/health') return next()
  const ip = normalizeIp(req.socket.remoteAddress)
  if (isAllowed(ip)) return next()
  logDenied(ip, `${req.method} ${req.path}`)
  if (req.path.startsWith('/api/')) {
    return res.status(403).json({ ok: false, code: 'REMOTE_DENIED', message: '此電腦未被允許連線訪客機' })
  }
  res
    .status(403)
    .type('html')
    .send(
      `<!doctype html><meta charset="utf-8"><title>403</title>` +
        `<p style="font:18px sans-serif;margin:3em">此電腦（${ip}）未被允許連線訪客機。<br>` +
        `請在訪客機的「系統設定 → 安全」開放其他電腦連線並加入此 IP。</p>`,
    )
}

/** socket.io 的 allowRequest：未允許的電腦拒絕建立連線 */
export function allowSocketRequest(req, callback) {
  const ip = normalizeIp(req.socket?.remoteAddress)
  if (isAllowed(ip)) return callback(null, true)
  logDenied(ip, 'socket')
  callback('REMOTE_DENIED', false)
}
