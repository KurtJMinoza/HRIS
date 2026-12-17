const { execSync } = require('child_process')
const fs = require('fs')
const path = require('path')

const root = path.join(__dirname, '..')
const viteCache = path.join(root, 'frontend', 'node_modules', '.vite')
const { freeListeningPort } = require('./free-listening-port.cjs')
const { frontendDevPort, octanePort } = require('./dev-ports.cjs').resolveDevPorts()

try {
  fs.rmSync(viteCache, { recursive: true, force: true })
} catch {
  // best-effort
}

execSync('node ./scripts/ensure-redis-windows.cjs', { cwd: root, stdio: 'inherit', windowsHide: true })

if (process.platform === 'win32') {
  freeListeningPort(frontendDevPort, { label: 'pm2-restart' })
  freeListeningPort(octanePort, { label: 'pm2-restart' })
}

const pm2 = 'node ./scripts/pm2.cjs'
const waitScript = path.join(__dirname, 'wait-for-backend.cjs')

function run(cmd, options = {}) {
  execSync(cmd, {
    cwd: root,
    stdio: 'inherit',
    windowsHide: true,
    ...options,
  })
}

/** ponytail: PM2 daemon can respawn with an empty process list; restart then no-ops and localhost dies. */
function pm2HasHrApps() {
  try {
    const out = execSync(`${pm2} jlist`, {
      cwd: root,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'ignore'],
      windowsHide: true,
    })
    const list = JSON.parse(out || '[]')
    if (Array.isArray(list) && list.length > 0) {
      return true
    }
  } catch {
    // fall through
  }

  try {
    execSync(`${pm2} describe laravel-octane`, {
      cwd: root,
      stdio: 'ignore',
      windowsHide: true,
    })
    return true
  } catch {
    return false
  }
}

function restartEcosystem() {
  run('node ./scripts/pm2-ecosystem-restart.cjs')
}

function recoverFrontendDev() {
  try {
    execSync(`${pm2} delete frontend-dev`, { cwd: root, stdio: 'ignore', windowsHide: true })
  } catch {
    // already removed
  }
  run(`${pm2} start ecosystem.config.cjs --only frontend-dev --update-env`)
}

try {
  restartEcosystem()
} catch (error) {
  console.warn('[pm2-restart] Ecosystem restart failed; recovering frontend-dev only.')
  try {
    recoverFrontendDev()
  } catch (recoverError) {
    console.error('[pm2-restart] Recovery failed:', recoverError.message || recoverError)
    process.exit(1)
  }
}

try {
  execSync(`node "${waitScript}"`, { cwd: root, stdio: 'inherit', windowsHide: true })
} catch {
  console.warn('[pm2-restart] Backend not ready yet; Octane may still be booting.')
}