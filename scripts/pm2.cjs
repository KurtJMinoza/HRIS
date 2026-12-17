#!/usr/bin/env node
/**
 * HRIS PM2 CLI: project-local PM2_HOME + Windows pipe patch + HR-only "all".
 * Usage: node scripts/pm2.cjs start ecosystem.config.cjs --update-env
 *        npm run pm2 -- status
 */
const { spawnSync, execSync } = require('child_process');
const fs = require('fs');
const path = require('path');

const root = path.join(__dirname, '..');
const ecosystem = 'ecosystem.config.cjs';

if (!process.env.PM2_HOME) {
  process.env.PM2_HOME = path.join(root, '.pm2');
}

const { patchPm2Windows } = require('./patch-pm2-windows.cjs');
if (process.platform === 'win32') {
  patchPm2Windows({ root, quiet: true });
}

function resolvePm2Bin() {
  const local = path.join(root, 'node_modules', 'pm2', 'bin', 'pm2');
  if (fs.existsSync(local)) {
    return local;
  }
  const npmBin = execSync('npm prefix -g', { encoding: 'utf8', windowsHide: true }).trim();
  return path.join(npmBin, 'node_modules', 'pm2', 'bin', 'pm2');
}

/** "restart all" / "restart ecosystem" → HR ecosystem only (not ERP or other apps). */
function normalizeArgs(args) {
  const cmd = args[0];
  const target = args[1];
  const ecosystemTargets = new Set([
    'all',
    'ecosystem',
    'ecosystem.config.cjs',
    'ecosystem.config.js',
  ]);

  if (args.length >= 2 && ecosystemTargets.has(target)) {
    if (cmd === 'restart') {
      return ['__ecosystem_cycle__'];
    }
    if (cmd === 'start') {
      return ['start', ecosystem, '--update-env', ...args.slice(2).filter((a) => a !== '--update-env')];
    }
    if (cmd === 'stop') {
      return ['__ecosystem_stop__'];
    }
    if (cmd === 'delete') {
      return [cmd, ecosystem];
    }
  }

  return args;
}

const pm2Bin = resolvePm2Bin();
const args = normalizeArgs(process.argv.slice(2));

if (args[0] === '__ecosystem_cycle__') {
  require('./pm2-ecosystem-restart.cjs');
  process.exit(0);
}

if (args[0] === '__ecosystem_stop__' && process.env.PM2_SKIP_STOP_BRIDGE !== '1') {
  require('./pm2-stop-all.cjs');
  process.exit(0);
}

const raw = process.argv.slice(2);
const startTargets = new Set(['all', 'ecosystem', 'ecosystem.config.cjs', 'ecosystem.config.js']);
if (
  process.platform === 'win32'
  && process.env.PM2_DETACHED !== '1'
  && raw[0] === 'start'
  && startTargets.has(raw[1])
) {
  // ponytail: Cursor's shell job kills the PM2 daemon when this command exits, which
  // drops :5173. Win32_Process.Create breaks out of that job.
  require('./pm2-launch-detached.cjs');
} else {
const result = spawnSync(process.execPath, [pm2Bin, ...args], {
  stdio: 'inherit',
  env: process.env,
  shell: false,
  cwd: root,
  windowsHide: true,
});

process.exit(result.status ?? 1);
}
