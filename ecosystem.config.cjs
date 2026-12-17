const path = require('path');
const { execSync } = require('child_process');
const { resolveBinary } = require('./scripts/resolve-binaries.cjs');

const root = __dirname;
const isWin = process.platform === 'win32';

/** Override with env: PHP_BIN, FACE_SERVICE_PYTHON, FACE_SERVICE_PORTS, NODE_BIN, OCTANE_HOST, OCTANE_PORT */
const php = resolveBinary('PHP_BIN', isWin ? 'C:\\xampp\\php\\php.exe' : 'php', ['php']);
const python = resolveBinary('FACE_SERVICE_PYTHON', isWin ? 'python' : 'python3', ['python', 'python3']);
const node = resolveBinary('NODE_BIN', 'node', ['node']);
const octaneHost = process.env.OCTANE_HOST || '127.0.0.1';
// Repo defaults 8200/5100; frontend/.env pins this checkout to 8000/5173.
const { octanePort, frontendDevPort } = require('./scripts/dev-ports.cjs').resolveDevPorts();
const frontendVite = path.join(root, 'frontend', 'node_modules', 'vite', 'bin', 'vite.js');
const payrollQueueMemoryLimit = process.env.PAYROLL_QUEUE_MEMORY_LIMIT || '1536M';
const backendDir = path.join(root, 'backend');
const faceServiceDir = path.join(root, 'face_service');

// Match backend/.env FACE_VERIFICATION_URLS (2000-2004). Override with FACE_SERVICE_PORTS.
const faceServicePorts = (process.env.FACE_SERVICE_PORTS || '2000,2001,2002,2003,2004')
  .split(',')
  .map((p) => p.trim())
  .filter(Boolean);

// ponytail: vizion runs git on every restart and flashes cmd.exe on Windows; windowsHide keeps fork spawns headless
const pm2Defaults = {
  autorestart: true,
  max_restarts: 8,
  // Redis outage must not spin queue workers into a visible cmd restart storm on Windows.
  restart_delay: 15000,
  min_uptime: '10s',
  windowsHide: true,
  vizion: false,
};

function laravelApp(name, args, options = {}) {
  const phpArgs = [];
  if (options.memoryLimit) {
    phpArgs.push('-d', `memory_limit=${options.memoryLimit}`);
  }

  return {
    name,
    cwd: backendDir,
    script: php,
    args: [...phpArgs, ...args],
    interpreter: 'none',
    ...pm2Defaults,
  };
}

function octaneApp() {
  if (isWin) {
    return {
      name: 'laravel-octane',
      cwd: root,
      script: node,
      args: [
        path.join(root, 'scripts', 'octane-start-windows.cjs'),
        `--host=${octaneHost}`,
        `--port=${octanePort}`,
      ],
      interpreter: 'none',
      ...pm2Defaults,
    };
  }

  return laravelApp('laravel-octane', [
    'artisan',
    'octane:start',
    '--server=roadrunner',
    `--host=${octaneHost}`,
    `--port=${octanePort}`,
  ]);
}

function faceServiceApp(port) {
  const shared = {
    name: `face-service-${port}`,
    windowsHide: true,
    vizion: false,
    autorestart: true,
    max_restarts: 10,
    restart_delay: 5000,
    min_uptime: '10s',
  };

  if (isWin) {
    return {
      ...shared,
      cwd: root,
      script: node,
      args: [path.join(root, 'scripts', 'face-service-start-windows.cjs'), `--port=${port}`],
      interpreter: 'none',
      env: {
        FACE_SERVICE_PYTHON: python,
        FACE_SERVICE_HOST: '127.0.0.1',
      },
    };
  }

  return {
    ...shared,
    cwd: faceServiceDir,
    script: python,
    args: ['-m', 'uvicorn', 'main:app', '--host', '127.0.0.1', '--port', String(port)],
    interpreter: 'none',
  };
}

module.exports = {
  apps: [
    octaneApp(),
    isWin
      ? {
          name: 'frontend-dev',
          cwd: root,
          script: node,
          args: [path.join(root, 'scripts', 'vite-start-windows.cjs')],
          interpreter: 'none',
          env: {
            FRONTEND_DEV_PORT: frontendDevPort,
            OCTANE_PORT: octanePort,
            VITE_DEV_API_PROXY_TARGET: `http://127.0.0.1:${octanePort}`,
            // hris.agctek.co → Vite dev: HMR/full-reload through Cloudflare breaks on 2nd reload.
            FRONTEND_DEV_DISABLE_HMR: '1',
          },
          ...pm2Defaults,
        }
      : {
          name: 'frontend-dev',
          cwd: path.join(root, 'frontend'),
          script: frontendVite,
          interpreter: node,
          env: {
            FRONTEND_DEV_PORT: frontendDevPort,
            OCTANE_PORT: octanePort,
            VITE_DEV_API_PROXY_TARGET: `http://127.0.0.1:${octanePort}`,
            FRONTEND_DEV_DISABLE_HMR: '1',
          },
          ...pm2Defaults,
        },
    ...faceServicePorts.map(faceServiceApp),
    laravelApp('queue-face-registration', [
      'artisan',
      'queue:work',
      'redis',
      '--queue=face-registration',
      '--timeout=180',
      '--sleep=1',
      '--tries=2',
    ]),
    laravelApp(
      'queue-payroll',
      [
        'artisan',
        'queue:work',
        'redis',
        '--queue=payroll',
        '--timeout=300',
        '--sleep=1',
        '--tries=1',
        '--max-jobs=100',
      ],
      { memoryLimit: payrollQueueMemoryLimit },
    ),
    // Bulk attendance-correction follow-up (log sync + daily payroll). Without this, approved
    // corrections stay unsynced forever — AttendanceCorrectionBulkFollowUpJob uses this queue.
    laravelApp('queue-attendance-corrections', [
      'artisan',
      'queue:work',
      'redis',
      '--queue=attendance-corrections',
      '--timeout=120',
      '--sleep=1',
      '--tries=1',
    ]),
    laravelApp('queue-payslip-pdf', [
      'artisan',
      'queue:work',
      'redis',
      '--queue=payslip-pdf',
      '--timeout=600',
      '--sleep=1',
      '--tries=2',
    ]),
    laravelApp('queue-emails', [
      'artisan',
      'queue:work',
      'redis',
      '--queue=emails',
      '--timeout=60',
      '--sleep=1',
      '--tries=3',
    ]),
    laravelApp('scheduler', ['artisan', 'schedule:work']),
  ],
};
