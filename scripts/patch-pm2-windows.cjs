/**
 * PM2 on Windows uses one global named pipe (rpc.sock), which breaks when another
 * Windows user already runs PM2. Patch the project-local PM2 (and optionally global).
 */
const fs = require('fs');
const path = require('path');
const { execSync } = require('child_process');

const pathsWin32Block =
  /if \(process\.platform === 'win32'\) \{\s*\/\/@todo instead of static unique rpc\/pub file custom with PM2_HOME or UID\s*pm2_file_stucture\.DAEMON_RPC_PORT = '[^']+';\s*pm2_file_stucture\.DAEMON_PUB_PORT = '[^']+';\s*pm2_file_stucture\.INTERACTOR_RPC_PORT = '[^']+';\s*\}/;

const constantsWin32Block =
  /if \(process\.platform === 'win32'\)\s*\{\s*\/\/ @todo instead of static unique rpc\/pub file custom with PM2_HOME or UID\s*cst\.DAEMON_RPC_PORT = '[^']+'\s*cst\.DAEMON_PUB_PORT = '[^']+'\s*cst\.INTERACTOR_RPC_PORT = '[^']+'\s*\}/;

const pathsReplacement = `if (process.platform === 'win32') {
    const winPipeId = (process.env.USERNAME || 'pm2').toLowerCase();
    pm2_file_stucture.DAEMON_RPC_PORT = '\\\\\\\\.\\\\pipe\\\\' + winPipeId + '-rpc.sock';
    pm2_file_stucture.DAEMON_PUB_PORT = '\\\\\\\\.\\\\pipe\\\\' + winPipeId + '-pub.sock';
    pm2_file_stucture.INTERACTOR_RPC_PORT = '\\\\\\\\.\\\\pipe\\\\' + winPipeId + '-interactor.sock';
  }`;

const constantsReplacement = `if (process.platform === 'win32') {
    const winPipeId = (process.env.USERNAME || 'pm2').toLowerCase()
    cst.DAEMON_RPC_PORT = '\\\\\\\\.\\\\pipe\\\\' + winPipeId + '-rpc.sock'
    cst.DAEMON_PUB_PORT = '\\\\\\\\.\\\\pipe\\\\' + winPipeId + '-pub.sock'
    cst.INTERACTOR_RPC_PORT = '\\\\\\\\.\\\\pipe\\\\' + winPipeId + '-interactor.sock'
  }`;

/**
 * @param {string} file
 * @param {{ quiet?: boolean }} [options]
 * @returns {boolean} true if file was patched now
 */
function patchFile(file, options = {}) {
  const quiet = options.quiet === true;
  if (!fs.existsSync(file)) {
    return false;
  }

  let text = fs.readFileSync(file, 'utf8');
  if (text.includes("'+ winPipeId +'") || text.includes("'+ winPipeId + \"")) {
    return false;
  }

  const isPaths = file.endsWith('paths.js');
  const pattern = isPaths ? pathsWin32Block : constantsWin32Block;
  const replacement = isPaths ? pathsReplacement : constantsReplacement;

  if (!pattern.test(text)) {
    if (!quiet) {
      console.warn(`[pm2-patch] Unexpected PM2 file format, manual check needed: ${file}`);
    }
    return false;
  }

  text = text.replace(pattern, replacement);
  fs.writeFileSync(file, text, 'utf8');
  if (!quiet) {
    console.log(`[pm2-patch] Patched: ${file}`);
  }
  return true;
}

/**
 * @param {{ root?: string, quiet?: boolean, patchGlobal?: boolean }} [options]
 * @returns {number} files patched
 */
function patchPm2Windows(options = {}) {
  const quiet = options.quiet === true;
  const root = options.root || path.join(__dirname, '..');
  const targets = [
    path.join(root, 'node_modules', 'pm2', 'paths.js'),
    path.join(root, 'node_modules', 'pm2', 'modules', 'pm2-io-agent', 'constants.js'),
  ];

  if (options.patchGlobal === true && process.platform === 'win32') {
    try {
      const npmRoot = execSync('npm root -g', { encoding: 'utf8', windowsHide: true }).trim();
      targets.push(
        path.join(npmRoot, 'pm2', 'paths.js'),
        path.join(npmRoot, 'pm2', 'modules', 'pm2-io-agent', 'constants.js'),
      );
    } catch {
      // global npm not available
    }
  }

  let patched = 0;
  for (const file of targets) {
    if (patchFile(file, { quiet })) {
      patched += 1;
    }
  }

  if (!quiet && patched > 0) {
    const winPipeId = (process.env.USERNAME || 'pm2').toLowerCase();
    console.log(`[pm2-patch] Done (${patched} file(s)). User pipe: ${winPipeId}-rpc.sock`);
  } else if (!quiet && patched === 0 && process.platform === 'win32') {
    console.log('[pm2-patch] No changes needed.');
  }

  return patched;
}

module.exports = { patchPm2Windows };

if (require.main === module) {
  if (process.platform !== 'win32') {
    console.log('[pm2-patch] Skipped (not Windows).');
    process.exit(0);
  }
  patchPm2Windows({ patchGlobal: process.argv.includes('--global') });
}