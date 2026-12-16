const fs = require('fs')
const path = require('path')

const root = path.join(__dirname, '..')

function readEnvValue(filePath, key) {
  if (!fs.existsSync(filePath)) {
    return ''
  }

  const match = fs.readFileSync(filePath, 'utf8').match(new RegExp(`^${key}=(.*)$`, 'm'))
  if (!match) {
    return ''
  }

  return match[1].trim().replace(/^['"]|['"]$/g, '')
}

function portFromUrl(value) {
  const match = String(value || '').match(/:(\d+)\s*$/)
  return match ? match[1] : ''
}

/** Keep this checkout's ports: backend/.env OCTANE_PORT and Vite's existing default. */
function resolveDevPorts() {
  const backendEnv = path.join(root, 'backend', '.env')
  const frontendEnv = path.join(root, 'frontend', '.env')

  const octanePort =
    process.env.OCTANE_PORT ||
    readEnvValue(backendEnv, 'OCTANE_PORT') ||
    readEnvValue(frontendEnv, 'OCTANE_PORT') ||
    portFromUrl(readEnvValue(frontendEnv, 'VITE_DEV_API_PROXY_TARGET')) ||
    '8200'

  const frontendDevPort =
    process.env.FRONTEND_DEV_PORT ||
    readEnvValue(frontendEnv, 'FRONTEND_DEV_PORT') ||
    readEnvValue(backendEnv, 'FRONTEND_DEV_PORT') ||
    '5100'

  return {
    octanePort: String(octanePort),
    frontendDevPort: String(frontendDevPort),
  }
}

module.exports = { resolveDevPorts }
