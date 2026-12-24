// Gathers what the app is made of into build/: cithiBox itself, PHP, certificates and the icon.
import { createHash } from 'node:crypto';
import { execFileSync } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';

const here = dirname(fileURLToPath(import.meta.url));
const root = dirname(here);
const build = join(here, 'build');
const PHP = { file: 'php-8.3.38-nts-Win32-vs16-x64.zip', sha: '609140c75d5a7af995ab350be3f5a0013940b9c36bfb5d7396ce11c94a50ca03' };
const PHP_AT = ['https://downloads.php.net/~windows/releases/', 'https://downloads.php.net/~windows/releases/archives/']; // older versions move to the second

const sha = (f) => createHash('sha256').update(readFileSync(f)).digest('hex');
async function download(url, to) {
  const r = await fetch(url);
  if (!r.ok) return false;
  writeFileSync(to, Buffer.from(await r.arrayBuffer()));
  return true;
}

mkdirSync(join(build, 'dl'), { recursive: true });

// PHP
const zip = join(build, 'dl', PHP.file);
if (!existsSync(zip)) {
  let got = false;
  for (const u of PHP_AT) got ||= await download(u + PHP.file, zip);
  if (!got) throw new Error('Could not download PHP');
}
if (sha(zip) !== PHP.sha) throw new Error(`${zip} is not the expected file. Delete it and try again.`);
const php = join(build, 'php');
rmSync(php, { recursive: true, force: true });
mkdirSync(php);
execFileSync(join(process.env.SystemRoot, 'System32', 'tar.exe'), ['-xf', zip, '-C', php]);
for (const x of ['dev', 'extras', 'lib', 'php-cgi.exe', 'php-win.exe', 'phpdbg.exe', 'deplister.exe', 'phar.phar.bat', 'pharcommand.phar']) rmSync(join(php, x), { recursive: true, force: true });
for (const dll of ['vcruntime140.dll', 'vcruntime140_1.dll']) cpSync(join(process.env.SystemRoot, 'System32', dll), join(php, dll)); // not every computer has them

// The certificates PHP trusts
const pem = join(build, 'dl', 'cacert.pem');
if (!existsSync(pem)) {
  const want = (await (await fetch('https://curl.se/ca/cacert.pem.sha256')).text()).split(' ')[0];
  if (!(await download('https://curl.se/ca/cacert.pem', pem)) || sha(pem) !== want) {
    rmSync(pem, { force: true });
    throw new Error('Could not download the certificate list');
  }
}
cpSync(pem, join(php, 'cacert.pem'));
writeFileSync(join(php, 'php.ini'), `; server.js adds the paths
${['openssl', 'pdo_sqlite', 'mbstring', 'fileinfo', 'sodium'].map((x) => `extension=${x}`).join('\n')}
memory_limit=512M
upload_max_filesize=64M
post_max_size=70M
max_execution_time=180
expose_php=0
display_errors=0
`);

// cithiBox
const app = join(build, 'app');
rmSync(app, { recursive: true, force: true });
for (const d of ['src', 'public', 'config.sample.php', 'composer.json', 'composer.lock', 'LICENSE', 'LICENSES', 'desktop/router.php', 'desktop/config.php']) cpSync(join(root, d), join(app, d), { recursive: true });
execFileSync('composer install --no-dev --no-interaction --quiet', { cwd: app, shell: true, stdio: 'inherit' });
if (!existsSync(join(here, 'build', 'icons', 'icon.png'))) {
  mkdirSync(join(build, 'icons'), { recursive: true });
  cpSync(join(here, 'icon.png'), join(build, 'icons', 'icon.png'));
}
console.log('ready');
