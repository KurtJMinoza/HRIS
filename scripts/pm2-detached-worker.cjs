/**
 * Long-running HR process supervisor. Started by Win32_Process.Create so it is
 * not in the Cursor console job. That job was killing the PM2 daemon (and :5173)
 * whenever the shell that spawned it closed.
 *
 * Health-checks Vite + Octane. Restarts only the process that failed — not the
 * whole PM2 stack — so Cloudflare → Apache does not see 502 while the other
 * service is still healthy.
 */
const fs = require('fs');
const http = require('http');
const path = require('path');
const { spawnSync } = require('child_process');

const root = path.join(__dirname, '..');
const pm2Home = path.join(root, '.pm2');
const logPath = path.join(pm2Home, 'detached-start.log');
const pidFile = path.join(pm2Home, 'watchdog.pid');
const { frontendDevPort, octanePort } = require('./dev-ports.cjs').resolveDevPorts();
const { freeListeningPort } = require('./free-listening-port.cjs');

function log(message) {
  fs.mkdirSync(pm2Home, { recursive: true });
  fs.appendFileSync(logPath, `[${new Date().toISOString()}] ${message}\n`);
}

function pidAlive(pid) {
  if (!pid || pid === process.pid) {
    return false;
  }
  try {
    process.kill(pid, 0);
    return true;
  } catch (error) {
    return error.code === 'EPERM';
  }
}

function readPid(file) {
  try {
    const pid = Number.parseInt(fs.readFileSync(file, 'utf8').trim(), 10);
    return Number.isFinite(pid) ? pid : 0;
  } catch {
    return 0;
  }
}

const existing = readPid(pidFile);
if (pidAlive(existing)) {
  log(`watchdog already running pid ${existing}`);
  process.exit(0);
}

fs.writeFileSync(pidFile, String(process.pid));

function run(args) {
  log(`run ${args.join(' ')}`);
  const result = spawnSync(process.execPath, args, {
    cwd: root,
    env: { ...process.env, PM2_HOME: pm2Home, PM2_DETACHED: '1' },
    encoding: 'utf8',
    windowsHide: true,
    timeout: 300000,
  });
  if (result.stdout) {
    log(result.stdout.trim().slice(-2000));
  }
  if (result.stderr) {
    log(result.stderr.trim().slice(-2000));
  }
  if (result.error) {
    log(String(result.error.message || result.error));
  }
  log(`exit ${result.status}`);
  return result.status ?? 1;
}

function portUp(port, requestPath, timeoutMs = 5000) {
  return new Promise((resolve) => {
    const req = http.get(
      { host: '127.0.0.1', port, path: requestPath, timeout: timeoutMs },
      (res) => {
        res.resume();
        resolve(res.statusCode >= 200 && res.statusCode < 500);
      },
    );
    req.on('error', () => resolve(false));
    req.on('timeout', () => {
      req.destroy();
      resolve(false);
    });
  });
}

// Cold boots take well over one 15s tick. Restarting mid-boot caused restart storms.
const STARTUP_GRACE_MS = 180000;
const FAILURES_BEFORE_RESTART = 3;
const VITE_HEALTH_TIMEOUT_MS = 12000;
const OCTANE_HEALTH_TIMEOUT_MS = 10000;

let restarting = false;
let lastRestartAt = 0;
let viteOnlyFailures = 0;
let octaneOnlyFailures = 0;
let bothDownFailures = 0;

function pm2Restart(appName, { port } = {}) {
  if (process.platform === 'win32' && port) {
    freeListeningPort(port, { label: `watchdog-${appName}` });
  }
  run([path.join('scripts', 'pm2.cjs'), 'restart', appName]);
}

function replaceDaemon() {
  log(`full stack down (vite:${frontendDevPort} octane:${octanePort}); replacing daemon`);
  run([path.join('scripts', 'pm2.cjs'), 'kill']);
  spawnSync(process.execPath, ['-e', 'setTimeout(() => {}, 1500)'], { windowsHide: true });
  run([path.join('scripts', 'ensure-redis-windows.cjs')]);
  run([path.join('scripts', 'pm2.cjs'), 'start', 'ecosystem.config.cjs', '--update-env']);
  run([path.join('scripts', 'pm2.cjs'), 'save']);
}

async function ensureStack() {
  if (restarting) {
    return;
  }
  if (lastRestartAt && Date.now() - lastRestartAt < STARTUP_GRACE_MS) {
    return;
  }

  const viteUp = await portUp(frontendDevPort, '/', VITE_HEALTH_TIMEOUT_MS);
  const octaneUp = await portUp(octanePort, '/api/public-settings', OCTANE_HEALTH_TIMEOUT_MS);

  if (viteUp && octaneUp) {
    viteOnlyFailures = 0;
    octaneOnlyFailures = 0;
    bothDownFailures = 0;
    return;
  }

  restarting = true;
  lastRestartAt = Date.now();

  try {
    if (!viteUp && octaneUp) {
      viteOnlyFailures += 1;
      octaneOnlyFailures = 0;
      bothDownFailures = 0;
      if (viteOnlyFailures < FAILURES_BEFORE_RESTART) {
        return;
      }
      viteOnlyFailures = 0;
      log(`vite down on :${frontendDevPort} (octane ok); restarting frontend-dev only`);
      pm2Restart('frontend-dev', { port: frontendDevPort });
      return;
    }

    if (viteUp && !octaneUp) {
      octaneOnlyFailures += 1;
      viteOnlyFailures = 0;
      bothDownFailures = 0;
      if (octaneOnlyFailures < FAILURES_BEFORE_RESTART) {
        return;
      }
      octaneOnlyFailures = 0;
      log(`octane down on :${octanePort} (vite ok); restarting laravel-octane only`);
      pm2Restart('laravel-octane', { port: octanePort });
      return;
    }

    bothDownFailures += 1;
    viteOnlyFailures = 0;
    octaneOnlyFailures = 0;
    if (bothDownFailures < FAILURES_BEFORE_RESTART) {
      return;
    }
    bothDownFailures = 0;
    replaceDaemon();
  } finally {
    lastRestartAt = Date.now();
    restarting = false;
  }
}

log(`watchdog start pid ${process.pid} (vite:${frontendDevPort} octane:${octanePort})`);
ensureStack();
setInterval(() => {
  ensureStack().catch((error) => log(`ensure failed ${error.message || error}`));
}, 15000);