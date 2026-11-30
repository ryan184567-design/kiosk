// 將本機服務（server/）與所有相依套件打包成單一檔案 dist/server.mjs
//
// 由 npm run build 在 vite build 之後執行，產出：
//   dist/
//   ├─ server.mjs       本機服務（含 express、socket.io 等套件，現場不需 node_modules）
//   ├─ raw-print.ps1    Windows RAW 列印腳本
//   ├─ version.json     建置時間與版本（方便確認現場是哪一版）
//   └─ public/          網頁檔（vite build）
//
// 現場執行：node dist/server.mjs（.env、logs/ 放在 dist/ 的上一層）
import { execSync } from 'node:child_process'
import fs from 'node:fs'
import path from 'node:path'
import { fileURLToPath } from 'node:url'
import { build } from 'rolldown'

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..')
const distDir = path.join(root, 'dist')
const pkg = JSON.parse(fs.readFileSync(path.join(root, 'package.json'), 'utf8'))

function gitRevision() {
  try {
    const rev = execSync('git rev-parse --short HEAD', { cwd: root, stdio: ['ignore', 'pipe', 'ignore'] })
      .toString()
      .trim()
    const dirty = execSync('git status --porcelain', { cwd: root, stdio: ['ignore', 'pipe', 'ignore'] })
      .toString()
      .trim()
    return dirty ? `${rev}-dirty` : rev
  } catch {
    return null
  }
}

// 清掉 dist/ 中 public/ 以外的舊檔（public/ 剛由 vite build 產生；也清掉舊版直接放在 dist/ 根目錄的網頁檔）
if (!fs.existsSync(path.join(distDir, 'public', 'index.html'))) {
  console.error('[build-server] 找不到 dist/public/index.html，請先執行 vite build（npm run build 會依序執行）')
  process.exit(1)
}
for (const name of fs.readdirSync(distDir)) {
  if (name !== 'public') fs.rmSync(path.join(distDir, name), { recursive: true, force: true })
}

await build({
  input: path.join(root, 'server', 'index.js'),
  platform: 'node',
  // ws 的選用原生加速套件：未安裝時 ws 會自動改用純 JS 實作
  external: ['bufferutil', 'utf-8-validate'],
  transform: {
    define: {
      __KIOSK_BUNDLED__: 'true',
      'process.env.NODE_ENV': '"production"',
    },
  },
  output: {
    file: path.join(distDir, 'server.mjs'),
    format: 'esm',
    codeSplitting: false,
    minify: false, // 保留可讀性，現場排查錯誤時堆疊較好對照
    // 打包進來的 CommonJS 套件需要 require（例如 node 內建模組）
    banner: "import { createRequire as __kioskCreateRequire } from 'node:module';\nconst require = __kioskCreateRequire(import.meta.url);",
  },
  logLevel: 'warn',
})

fs.copyFileSync(path.join(root, 'scripts', 'windows', 'raw-print.ps1'), path.join(distDir, 'raw-print.ps1'))

const info = {
  name: pkg.name,
  version: pkg.version,
  revision: gitRevision(),
  builtAt: new Date().toISOString(),
}
fs.writeFileSync(path.join(distDir, 'version.json'), `${JSON.stringify(info, null, 2)}\n`)

const size = (fs.statSync(path.join(distDir, 'server.mjs')).size / 1024).toFixed(0)
console.log(`[build-server] dist/server.mjs (${size} kB)  ${info.version} ${info.revision ?? ''}`)
