/**
 * Long-running HR process supervisor. Started by Win32_Process.Create so it is
 * not in the Cursor console job. That job was killing the PM2 daemon (and :5173)
 * whenever the shell that spawned it closed.
 *
 * This process stays up and owns the daemon: if Vite or Octane drop, it kills
 * whatever daemon is on the pipe and starts a new one as its own child.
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

// Cold Vite/Octane boots (after a reboot) take well over one 15s tick. Restarting
// before they finish kills them mid-boot, so every tick flashed new console windows.
const STARTUP_GRACE_MS = 180000;
const FAILURES_BEFORE_RESTART = 3;

let restarting = false;
let lastRestartAt = 0;
let consecutiveFailures = 0;

async function ensureStack() {
  if (restarting) {
    return;
  }
  const viteUp = await portUp(frontendDevPort, '/');
  const octaneUp = await portUp(octanePort, '/api/public-settings', 8000);
  if (viteUp && octaneUp) {
    consecutiveFailures = 0;
    return;
  }
  // ponytail: heavy pages (e.g. Attendance Corrections approval tab) can stall Octane for a
  // few seconds. Killing the whole PM2 stack while Vite is still up looks like "HRIS restarted".
  if (viteUp) {
    consecutiveFailures = 0;
    return;
  }
  if (lastRestartAt && Date.now() - lastRestartAt < STARTUP_GRACE_MS) {
    return;
  }
  consecutiveFailures += 1;
  if (lastRestartAt && consecutiveFailures < FAILURES_BEFORE_RESTART) {
    return;
  }
  consecutiveFailures = 0;
  restarting = true;
  lastRestartAt = Date.now();
  log(`ports down vite:${frontendDevPort}=${viteUp} octane:${octanePort}=${octaneUp}; replacing daemon`);
  run([path.join('scripts', 'pm2.cjs'), 'kill']);
  spawnSync(process.execPath, ['-e', 'setTimeout(() => {}, 1500)'], { windowsHide: true });
  run([path.join('scripts', 'ensure-redis-windows.cjs')]);
  run([path.join('scripts', 'pm2.cjs'), 'start', 'ecosystem.config.cjs', '--update-env']);
  run([path.join('scripts', 'pm2.cjs'), 'save']);
  lastRestartAt = Date.now();
  restarting = false;
}

log(`watchdog start pid ${process.pid}`);
ensureStack();
setInterval(() => {
  ensureStack().catch((error) => log(`ensure failed ${error.message || error}`));
}, 15000);
