/**
 * Launch the HR PM2 stack outside the current console job, then wait until Vite answers.
 * On Windows the in-shell daemon dies with the shell (ERR_CONNECTION_REFUSED on :5173).
 */
const { spawnSync } = require('child_process');
const http = require('http');
const path = require('path');

const root = path.join(__dirname, '..');
const worker = path.join(__dirname, 'pm2-detached-worker.cjs');
const { frontendDevPort } = require('./dev-ports.cjs').resolveDevPorts();

function waitForVite(timeoutMs) {
  const started = Date.now();
  return new Promise((resolve) => {
    const attempt = () => {
      const req = http.get(`http://127.0.0.1:${frontendDevPort}/`, (res) => {
        res.resume();
        resolve(res.statusCode || 0);
      });
      req.setTimeout(2000, () => req.destroy());
      req.on('error', () => {
        if (Date.now() - started > timeoutMs) {
          resolve(0);
          return;
        }
        setTimeout(attempt, 500);
      });
    };
    attempt();
  });
}

if (process.platform !== 'win32') {
  const inline = spawnSync(process.execPath, [worker], { cwd: root, stdio: 'inherit' });
  process.exit(inline.status ?? 1);
}

const commandLine = `"${process.execPath}" "${worker}"`;
const ps = `
$r = Invoke-CimMethod -ClassName Win32_Process -MethodName Create -Arguments @{
  CommandLine = '${commandLine.replace(/'/g, "''")}'
  CurrentDirectory = '${root.replace(/'/g, "''")}'
}
if ($r.ReturnValue -ne 0) { Write-Error "Win32_Process.Create failed: $($r.ReturnValue)"; exit 1 }
Write-Output $r.ProcessId
`;

const created = spawnSync(
  'powershell.exe',
  ['-NoProfile', '-Command', ps],
  { cwd: root, encoding: 'utf8' },
);
process.stdout.write(created.stdout || '');
process.stderr.write(created.stderr || '');
if (created.status) {
  process.exit(created.status);
}

waitForVite(150000).then((status) => {
  if (!status) {
    console.error(`[pm2-launch] Vite did not answer on http://127.0.0.1:${frontendDevPort}/. See .pm2/detached-start.log`);
    process.exit(1);
  }
  console.log(`[pm2-launch] http://127.0.0.1:${frontendDevPort} responded ${status}`);
  process.exit(0);
});
