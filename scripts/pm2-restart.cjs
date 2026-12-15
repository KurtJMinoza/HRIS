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

execSync('node ./scripts/ensure-redis-windows.cjs', { cwd: root, stdio: 'inherit' })

if (process.platform === 'win32') {
  freeListeningPort(frontendDevPort, { label: 'pm2-restart' })
  freeListeningPort(octanePort, { label: 'pm2-restart' })
}

const pm2 = 'node ./scripts/pm2.cjs'
const waitScript = path.join(__dirname, 'wait-for-backend.cjs')

function run(cmd) {
  execSync(cmd, { cwd: root, stdio: 'inherit' })
}

/** ponytail: PM2 daemon can respawn with an empty process list; restart then no-ops and localhost dies. */
function pm2HasHrApps() {
  try {
    const out = execSync(`${pm2} jlist`, { cwd: root, encoding: 'utf8', stdio: ['ignore', 'pipe', 'ignore'] })
    const list = JSON.parse(out || '[]')
    return Array.isArray(list) && list.length > 0
  } catch {
    return false
  }
}

function orderedRestart() {
  if (pm2HasHrApps()) {
    run(`${pm2} restart ecosystem.config.cjs --update-env`)
  } else {
    console.log('[pm2-restart] PM2 has no saved apps; starting ecosystem instead of restart.')
    run(`${pm2} start ecosystem.config.cjs --update-env`)
  }
  run(`node "${waitScript}"`)
}

try {
  orderedRestart()
} catch {
  // Recover when frontend-dev is stuck errored after a config change.
  try {
    execSync(`${pm2} delete frontend-dev`, { cwd: root, stdio: 'ignore' })
  } catch {
    // already removed
  }
  execSync(`${pm2} start ecosystem.config.cjs --update-env`, { cwd: root, stdio: 'inherit' })
  try {
    run(`node "${waitScript}"`)
  } catch {
    // Octane may still be booting; frontend launcher waits as well.
  }
}
