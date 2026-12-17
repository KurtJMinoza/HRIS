/**
 * Stop the HR PM2 ecosystem without hanging forever on a dead daemon.
 * Falls back to killing PIDs recorded under .pm2/ when graceful stop times out.
 */
const { execSync, spawnSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const pm2Home = path.join(root, '.pm2');
const ecosystem = 'ecosystem.config.cjs';

process.env.PM2_HOME = pm2Home;

function killPidTree(pid) {
  const id = Number.parseInt(String(pid).trim(), 10);
  if (!Number.isFinite(id) || id <= 0) {
    return;
  }
  try {
    execSync(`taskkill /PID ${id} /T /F`, { stdio: 'ignore', windowsHide: true });
  } catch {
    // already gone
  }
}

function forceStopFromPm2Home() {
  const pidsDir = path.join(pm2Home, 'pids');
  if (fs.existsSync(pidsDir)) {
    for (const name of fs.readdirSync(pidsDir)) {
      if (!name.endsWith('.pid')) {
        continue;
      }
      try {
        killPidTree(fs.readFileSync(path.join(pidsDir, name), 'utf8'));
      } catch {
        // ignore
      }
    }
  }

  const godPidFile = path.join(pm2Home, 'pm2.pid');
  if (fs.existsSync(godPidFile)) {
    try {
      killPidTree(fs.readFileSync(godPidFile, 'utf8'));
    } catch {
      // ignore
    }
  }

  const { freeListeningPort } = require('./free-listening-port.cjs');
  const { frontendDevPort, octanePort } = require('./dev-ports.cjs').resolveDevPorts();
  freeListeningPort(octanePort, { label: 'pm2-stop' });
  freeListeningPort(frontendDevPort, { label: 'pm2-stop' });
  for (const port of [2000, 2001, 2002, 2003, 2004]) {
    freeListeningPort(port, { label: 'pm2-stop' });
  }
}

function pm2DaemonResponds() {
  const pm2Script = path.join(__dirname, 'pm2.cjs');
  try {
    execSync(`"${process.execPath}" "${pm2Script}" jlist`, {
      cwd: root,
      env: { ...process.env, PM2_HOME: pm2Home },
      windowsHide: true,
      timeout: 8000,
      stdio: 'ignore',
    });
    return true;
  } catch {
    return false;
  }
}

function gracefulStop(timeoutMs = 15_000) {
  const pm2Script = path.join(__dirname, 'pm2.cjs');
  const child = spawnSync(
    process.execPath,
    [pm2Script, 'stop', ecosystem],
    {
      cwd: root,
      env: { ...process.env, PM2_HOME: pm2Home, PM2_SKIP_STOP_BRIDGE: '1' },
      windowsHide: true,
      timeout: timeoutMs,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'pipe'],
    },
  );

  if (child.error && child.error.code === 'ETIMEDOUT') {
    return false;
  }

  return (child.status ?? 1) === 0;
}

if (pm2DaemonResponds()) {
  if (!gracefulStop()) {
    console.log('[pm2-stop] Graceful stop timed out or failed; forcing HR workers down.');
  }
} else {
  console.log('[pm2-stop] PM2 daemon not responding; forcing HR workers down.');
}
forceStopFromPm2Home();
console.log('[pm2-stop] HR ecosystem stopped.');