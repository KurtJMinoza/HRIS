/**
 * One clean HR ecosystem cycle (stop → start). Avoids PM2 "pid already exists" races
 * from `restart` on Windows when many fork apps restart at once.
 */
const { execSync } = require('child_process');
const path = require('path');

const root = path.join(__dirname, '..');
const pm2 = 'node ./scripts/pm2.cjs';
const ecosystem = 'ecosystem.config.cjs';

function run(cmd) {
  execSync(cmd, { cwd: root, stdio: 'inherit', windowsHide: true });
}

function pm2HasHrApps() {
  try {
    const out = execSync(`${pm2} jlist`, {
      cwd: root,
      encoding: 'utf8',
      stdio: ['ignore', 'pipe', 'ignore'],
      windowsHide: true,
    });
    const list = JSON.parse(out || '[]');
    return Array.isArray(list) && list.length > 0;
  } catch {
    try {
      execSync(`${pm2} describe laravel-octane`, { cwd: root, stdio: 'ignore', windowsHide: true });
      return true;
    } catch {
      return false;
    }
  }
}

function waitMs(ms) {
  try {
    const seconds = Math.max(1, Math.ceil(ms / 1000));
    execSync(`ping 127.0.0.1 -n ${seconds + 1}`, { stdio: 'ignore', windowsHide: true });
  } catch {
    // ignore
  }
}

if (pm2HasHrApps()) {
  execSync('node ./scripts/pm2-stop-all.cjs', { cwd: root, stdio: 'inherit', windowsHide: true });
  waitMs(1500);
}

run(`${pm2} start ${ecosystem} --update-env`);