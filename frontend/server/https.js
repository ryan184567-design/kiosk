// HTTPS（給其他電腦連線）
//
// .env 設定（修改後需重新啟動服務）：
//   HTTPS_ENABLED  true = 啟用 | false（預設）= 只提供 http
//   HTTPS_PORT     https 埠號，預設 3443
//   HTTPS_CERT     憑證檔（PEM，含中繼憑證），預設 certs/server.crt
//   HTTPS_KEY      私鑰檔（PEM），預設 certs/server.key
//   相對路徑以專案根目錄（.env 所在，即打包目錄）為準。
//
// 啟用且憑證可讀取時（網頁、API、即時同步全部走 https，本機也是，見 server/index.js）：
//   ‧ https 監聽 HOST:HTTPS_PORT；本機 Kiosk 瀏覽器用 https://localhost:<HTTPS_PORT>
//   ‧ http 只監聽 127.0.0.1:PORT，僅回應 /health（啟動 / 重啟腳本健康檢查），其他請求 308 轉到 https
//   ‧ 憑證需包含 localhost 與其他電腦連線用的 IP / 主機名稱；自建 CA 時以 scripts/windows/trust-cert.ps1
//     將根憑證加入訪客機的受信任根憑證，Kiosk 瀏覽器才不會出現警告
// 啟用但憑證讀不到或格式錯誤（或 https 埠號啟動失敗）時：記錄錯誤並退回 http，避免訪客機無法開啟。
// 其他電腦能否連線另由 server/remoteAccess.js 控制。
import { X509Certificate } from 'node:crypto'
import fs from 'node:fs'
import path from 'node:path'
import tls from 'node:tls'
import { ROOT_DIR } from './paths.js'

const resolvePath = (p) => (path.isAbsolute(p) ? p : path.join(ROOT_DIR, p))

export function readHttpsConfig(env = process.env) {
  return {
    enabled: String(env.HTTPS_ENABLED || 'false').trim().toLowerCase() === 'true',
    port: Number(env.HTTPS_PORT) || 3443,
    certPath: resolvePath(String(env.HTTPS_CERT || '').trim() || 'certs/server.crt'),
    keyPath: resolvePath(String(env.HTTPS_KEY || '').trim() || 'certs/server.key'),
  }
}

/**
 * 讀取憑證
 * @returns {{ ok: true, cert: Buffer, key: Buffer, info: string } | { ok: false, reason: string }}
 */
export function loadCertificate({ certPath, keyPath }) {
  let cert, key
  try {
    cert = fs.readFileSync(certPath)
  } catch (err) {
    return { ok: false, reason: `無法讀取憑證 ${certPath}（${err.code || err.message}）` }
  }
  try {
    key = fs.readFileSync(keyPath)
  } catch (err) {
    return { ok: false, reason: `無法讀取私鑰 ${keyPath}（${err.code || err.message}）` }
  }
  try {
    // 先驗證憑證與私鑰可以搭配，錯誤時才能退回 http，而不是讓 https 伺服器啟動失敗
    tls.createSecureContext({ cert, key })
  } catch (err) {
    return { ok: false, reason: `憑證或私鑰格式錯誤，或兩者不相符：${err.message}` }
  }
  let info = ''
  try {
    const x = new X509Certificate(cert)
    info = `${x.subject.replace(/\n/g, ', ')}；有效至 ${new Date(x.validTo).toISOString().slice(0, 10)}`
    if (new Date(x.validTo) < new Date()) info += '（已過期！）'
  } catch {
    /* 僅供顯示 */
  }
  return { ok: true, cert, key, info }
}
