const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { copyPublicToDist } = require('./copy-public-to-dist.cjs');
const { isForbiddenReleasePath } = require('./release-path-policy.cjs');
const root = path.resolve(__dirname, '..');
const php = process.argv[2] || 'php';
const cgi =
  process.env.PHP_CGI_BIN ||
  path.join(path.dirname(php), process.platform === 'win32' ? 'php-cgi.exe' : 'php-cgi');
const modules = [
  'InstallBootstrap',
  'PublicRead',
  'ContentViewDeduplicator',
  'RateLimiter',
  'ResponseHelper',
  'CredentialStore',
  'DataBoundary',
  'RuntimeLogging',
  'ContentMetadata',
  'ContentRevision',
  'UploadsShield',
];
const fixture = fs.mkdtempSync(path.join(os.tmpdir(), 'voncms-core-paths-'));
let assertions = 0;
const check = (condition) => {
  assert(condition);
  assertions++;
};
const phpCode = (source) => "base64_decode('" + Buffer.from(source).toString('base64') + "')";
function run(code, cwd = fixture) {
  const result = spawnSync(php, ['-r', code], { encoding: 'utf8', cwd });
  assert.equal(result.status, 0, result.stderr || result.stdout);
  return result.stdout.trim();
}
try {
  const publicFixture = path.join(fixture, 'Source', 'public');
  fs.mkdirSync(path.join(publicFixture, 'core'), { recursive: true });
  for (const name of [
    'security.php',
    '.htaccess',
    ...modules.map((name) => 'core/' + name + '.php'),
    'core/.htaccess',
  ]) {
    const destination = path.join(publicFixture, name);
    fs.mkdirSync(path.dirname(destination), { recursive: true });
    fs.copyFileSync(path.join(root, 'public', name), destination);
    check(!isForbiddenReleasePath('public/' + name));
  }
  const deployFixture = path.join(fixture, 'Deploy Root');
  copyPublicToDist(publicFixture, deployFixture);
  const subfolderFixture = path.join(fixture, 'Subfolder', 'newsroom');
  copyPublicToDist(publicFixture, subfolderFixture);
  const subdomainFixture = path.join(fixture, 'Subdomain');
  copyPublicToDist(publicFixture, subdomainFixture);
  const contexts = [
    [publicFixture, '/api/qa.php', 'localhost'],
    [deployFixture, '/api/qa.php', 'localhost'],
    [subfolderFixture, '/newsroom/api/qa.php', 'localhost'],
    [subdomainFixture, '/api/qa.php', 'news.example.test'],
  ];
  const repairSource = fs.readFileSync(
    path.join(root, 'public/api/system/repair_htaccess.php'),
    'utf8'
  );
  const repairFunctions = ['writeHtaccessAtomically', 'repairDataShield', 'repairUploadsShield']
    .map((name) => {
      const source = repairSource.match(
        new RegExp('^function ' + name + '[\\s\\S]*?^\\}', 'm')
      )?.[0];
      assert(source);
      return source;
    })
    .join('\n');
  for (const [app, script, host] of contexts) {
    fs.mkdirSync(path.join(app, 'sessions'), { recursive: true });
    fs.mkdirSync(path.join(app, 'data', 'rate_limits'), { recursive: true });
    const code = `
ini_set('session.save_path', ${phpCode(path.join(app, 'sessions'))});
$_SERVER['PHP_SELF'] = ${phpCode(script)};
$_SERVER['SCRIPT_NAME'] = $_SERVER['PHP_SELF'];
$_SERVER['SCRIPT_FILENAME'] = ${phpCode(path.join(app, 'api/qa.php'))};
$_SERVER['HTTP_HOST'] = ${phpCode(host)};
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['HTTP_USER_AGENT'] = 'core-path-regression';
require_once ${phpCode(path.join(app, 'security.php'))};
require_once ${phpCode(path.join(app, 'security.php'))};
eval(${phpCode(repairFunctions)});
if (SecurityHelper::isIntegrityCompromised()) exit(24);
unlink(${phpCode(path.join(app, 'core/.htaccess'))});
if (!SecurityHelper::isIntegrityCompromised()) exit(25);
$repair = repairDataShield(${phpCode(app)}, 'core');
if ($repair['status'] !== 'written' || SecurityHelper::isIntegrityCompromised()) exit(26);
if (repairDataShield(${phpCode(app)}, 'core')['status'] !== 'unchanged') exit(27);
if (repairDataShield(${phpCode(app)})['status'] !== 'written') exit(28);
try { repairDataShield(${phpCode(app)}, '../outside'); exit(29); } catch (InvalidArgumentException $expected) {}
require_once ${phpCode(path.join(app, 'core/UploadsShield.php'))};
$uploads = ${phpCode(path.join(app, 'uploads'))};
if (!is_dir($uploads)) mkdir($uploads);
$shield = $uploads . '/.htaccess';
$old = "# VonCMS Uploads Security v2\n# Block all script execution in this directory\n\n" . UploadsShield::DENY_SCRIPTS . "\n\nOptions -Indexes";
$repairShield = static function (string $content) use ($shield): array {
  file_put_contents($shield, $content);
  $status = repairUploadsShield(dirname($shield, 2), dirname($shield, 2))['status'];
  return [$status, (string) file_get_contents($shield)];
};
if ($repairShield('')[1] !== UploadsShield::fresh()) exit(50);
if ($repairShield(UploadsShield::fresh()) !== ['unchanged', UploadsShield::fresh()]) exit(51);
foreach (['', str_replace('denied', 'granted', UploadsShield::DENY_SCRIPTS)] as $bad) {
  $content = str_replace(UploadsShield::DENY_SCRIPTS, $bad, UploadsShield::fresh());
  if (UploadsShield::hasBaseRules($content) || $repairShield($content) !== ['base', $content]) exit(61);
}
file_put_contents($shield, str_replace(UploadsShield::DENY_SCRIPTS, '', UploadsShield::fresh()));
if (!SecurityHelper::isIntegrityCompromised()) exit(62);
preg_match_all('/<FilesMatch "(.+)">/', UploadsShield::HARDENING, $rules);
foreach (['a.php.jpg' => 1, 'A.PHP8.PNG' => 1, 'a.phtml.webp' => 1, 'a.php.' => 1, 'x.svg' => 2, 'x.svg.abc' => 2, 'x.html.avif' => 2, 'x.svg.avif' => 2, 'x.xhtml' => 2, 'x.xml' => 2, 'x.xsl' => 2, 'x' => 2, 'a.jpg' => 0, 'a.PDF' => 0, 'a.opus' => 0, 'a.mp4' => 0, 'node.js.png' => 0, 'onet.pl.jpg' => 0, 'v1.2.webp' => 0] as $name => $rule) {
  if ((bool) preg_match('~' . $rules[1][0] . '~', $name) !== ($rule === 1) || ($rule !== 1 && (bool) preg_match('~' . $rules[1][1] . '~', $name) !== ($rule === 2))) exit(63);
}
foreach (["\n", "\r\n"] as $eol) {
  $custom = str_replace("\n", $eol, "# owner rule\n<Files keep.txt>\n  Require ip 10.0.0.1\n</Files>\n\n" . $old . "\n\n# owner tail $1 \\\\1\n");
  if (UploadsShield::isHardened($custom)) exit(52);
  [$status, $upgraded] = $repairShield($custom);
  if ($status !== 'written' || !str_starts_with($upgraded, $custom) || !UploadsShield::isHardened($upgraded)) exit(53);
  if (file_get_contents($shield . '.bak') !== $custom) exit(54);
  if ($repairShield($upgraded) !== ['unchanged', $upgraded]) exit(55);
  $tail = $upgraded . 'Header set X-Owner "1"' . $eol;
  $weak = str_replace('Require all denied' . $eol . '</FilesMatch>' . $eol . $eol . '<FilesMatch "(?i)^', 'Require all granted' . $eol . '</FilesMatch>' . $eol . $eol . '<FilesMatch "(?i)^', $tail);
  if ($weak === $tail || UploadsShield::isHardened($weak)) exit(56);
  if ($repairShield($weak) !== ['written', $tail]) exit(57);
}
if (!UploadsShield::isHardened($repairShield($old)[1])) exit(58);
$block = UploadsShield::HARDENING;
foreach ([$block . "\n" . $block, UploadsShield::BEGIN, UploadsShield::END, UploadsShield::END . "\n" . UploadsShield::BEGIN] as $broken) {
  $content = $old . "\n" . $broken . "\n";
  if (UploadsShield::isHardened($content) || $repairShield($content) !== ['markers', $content]) exit(59);
  $content = 'Require ip 10.0.0.1' . "\n" . $broken;
  if ($repairShield($content) !== ['markers', $content]) exit(64);
}
foreach (["\n", "\r\n"] as $eol) {
  foreach (['Require ip 10.0.0.1', '# mine' . $eol . '<Files private.pdf>' . $eol . '  Require all denied' . $eol . '</Files>' . $eol] as $content) {
    if ($repairShield($content) !== ['base', $content]) exit(65);
  }
  foreach ((new ReflectionClassConstant(UploadsShield::class, 'LEGACY'))->getValue() as $legacy) {
    $legacy = str_replace("\n", $eol, $legacy) . $eol;
    if ($repairShield($legacy) !== ['written', UploadsShield::fresh()]) exit(66);
    if ($repairShield($legacy . '# mine') !== ['base', $legacy . '# mine']) exit(67);
  }
}
if ($repairShield(" \n") !== ['written', UploadsShield::fresh()]) exit(68);
unlink($shield);
if (repairUploadsShield(dirname($uploads), dirname($uploads))['status'] !== 'written' || SecurityHelper::isIntegrityCompromised()) exit(60);
foreach (['InstallBootstrap', 'ContentViewDeduplicator', 'RateLimiter', 'ResponseHelper', 'SessionManager', 'CSRFProtection', 'SecurityHelper'] as $class) if (!class_exists($class)) exit(11);
$expectedRoot = ${phpCode(app)};
require_once $expectedRoot . '/core/CredentialStore.php';
$encrypted = VonCmsCredentialStore::encrypt('qa-core-credential', 'qa:paths', true);
if (VonCmsCredentialStore::decrypt($encrypted, 'qa:paths') !== 'qa-core-credential') exit(30);
if (!is_file($expectedRoot . '/data/credential_master.key.php')) exit(31);
$rate = (new ReflectionClass(RateLimiter::class))->getStaticProperties()['storageDir'];
if (realpath($rate) !== realpath($expectedRoot . '/data/rate_limits')) exit(12);
$key = (new ReflectionMethod(InstallBootstrap::class, 'keyPath'))->invoke(null);
if (realpath(dirname($key)) !== realpath($expectedRoot . '/data') || basename($key) !== 'install_setup.key.php') exit(13);
if (!RateLimiter::consumeAttempt('core-path-qa')) exit(14);
if (!is_file($expectedRoot . '/data/rate_limits/' . md5('core-path-qa') . '.json')) exit(15);
if (is_dir($expectedRoot . '/core/data')) exit(16);
if (!InstallBootstrap::ensureKey() || !is_file($expectedRoot . '/data/install_setup.key.php')) exit(17);
$candidate = trim(explode("\n", file_get_contents($key), 2)[1] ?? '');
if (!InstallBootstrap::validate($candidate) || !InstallBootstrap::claim($candidate) || InstallBootstrap::claim($candidate)) exit(18);
InstallBootstrap::consume();
if (is_file($key)) exit(19);
if (!ContentViewDeduplicator::claim('post', 81, 1000) || ContentViewDeduplicator::claim('post', 81, 1001)) exit(20);
ContentViewDeduplicator::release('post', 81);
if (!ContentViewDeduplicator::claim('post', 81, 1002)) exit(21);
if (strlen(CSRFProtection::generateToken()) !== 64) exit(22);
if (ResponseHelper::shapeContentPayload(['id' => 1, 'author_id' => 7], false) !== ['id' => 1]) exit(23);
$_SERVER['HTTP_X_BOUNDARY_QA'] = ['not' => 'text'];
if (DataBoundary::serverString('HTTP_X_BOUNDARY_QA', 'fallback') !== 'fallback') exit(32);
$_SESSION['user'] = ['id' => 17, 'role' => 'Member', 'bio' => ['invalid']];
if (DataBoundary::userText('id') !== '17' || DataBoundary::userText('role') !== 'Member' || DataBoundary::userText('bio') !== '') exit(33);
if (DataBoundary::actor() !== ['id' => '17', 'username' => '', 'role' => 'Member']) exit(47);
unset($_SESSION['user']);
$boundaryDb = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$boundaryDb->exec('CREATE TABLE boundary_data (id INTEGER, name TEXT, missing TEXT)');
$boundaryDb->prepare('INSERT INTO boundary_data VALUES (?, ?, NULL)')->execute([17, "Nur’Aini & R&D"]);
$boundaryStatement = $boundaryDb->query('SELECT * FROM boundary_data');
if (DataBoundary::statement($boundaryStatement) !== $boundaryStatement) exit(48);
try { DataBoundary::statement(false); exit(49); } catch (UnexpectedValueException $expected) {}
$boundaryRow = DataBoundary::row($boundaryStatement->fetch(PDO::FETCH_ASSOC));
if ($boundaryRow !== ['id' => 17, 'name' => "Nur’Aini & R&D", 'missing' => null]) exit(34);
if (DataBoundary::rows([$boundaryRow]) !== [$boundaryRow] || DataBoundary::column([17, '17', false, null]) !== [17, '17', false, null]) exit(35);
if (DataBoundary::row(false) !== false || DataBoundary::optionalDatabase(null) !== null || DataBoundary::optionalDatabase($boundaryDb) !== $boundaryDb) exit(36);
foreach ([['id' => []], ['id' => new stdClass()]] as $invalidRow) {
  try { DataBoundary::row($invalidRow); exit(37); } catch (UnexpectedValueException $expected) {}
}
foreach ([false, [false], [['id' => []]]] as $invalidRows) {
  try { DataBoundary::rows($invalidRows); exit(38); } catch (UnexpectedValueException $expected) {}
}
$pdo = $boundaryDb;
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, role TEXT NOT NULL, password TEXT NOT NULL)');
$pdo->exec("INSERT INTO users VALUES (17, 'member', 'fixture-password-A')");
$authorization = new ReflectionProperty(SessionManager::class, 'authorizationState');
foreach (['root' => [true, true, true], 'admin' => [true, false, true], 'moderator' => [false, false, true], 'writer' => [false, false, true], 'member' => [false, false, false]] as $role => [$admin, $owner, $staff]) {
  $pdo->prepare('UPDATE users SET role=?, password=? WHERE id=17')->execute([$role, 'fixture-password-A']);
  SessionManager::establishAuthenticatedSession(['id' => 17, 'role' => $role], 'fixture-password-A');
  $authorization->setValue(null, 'unchecked');
  if (!SessionManager::isValid() || SessionManager::isAdmin() !== $admin || SessionManager::isPrimaryAdmin() !== $owner || SessionManager::isStaff() !== $staff || SessionManager::canAccessMedia() !== $staff) exit(39);
}
$pdo->exec("UPDATE users SET role='root' WHERE id=17");
SessionManager::establishAuthenticatedSession(['id' => 17, 'role' => 'root'], 'fixture-password-A');
$pdo->exec("UPDATE users SET role='member' WHERE id=17");
$authorization->setValue(null, 'unchecked');
if (SessionManager::isValid() || isset($_SESSION['user'])) exit(40);
SessionManager::establishAuthenticatedSession(['id' => 17, 'role' => 'member'], 'fixture-password-A');
$pdo->exec("UPDATE users SET password='fixture-password-B' WHERE id=17");
$authorization->setValue(null, 'unchecked');
if (SessionManager::isValid() || isset($_SESSION['user'])) exit(41);
SessionManager::establishAuthenticatedSession(['id' => 17, 'role' => 'member'], 'fixture-password-B');
$_SESSION['auth_started_at'] = [];
if (!SessionManager::isExpired()) exit(42);
$_SESSION['auth_started_at'] = time();
$_SESSION['last_activity'] = [];
if (!SessionManager::isExpired()) exit(43);
$_SESSION['last_activity'] = (string) time();
if (SessionManager::isExpired()) exit(44);
$_SESSION['auth_fingerprint'] = [];
$authorization->setValue(null, 'unchecked');
if (SessionManager::isValid() || isset($_SESSION['user'])) exit(45);
$guestToken = CSRFProtection::generateToken();
$authorization->setValue(null, 'unchecked');
if (SessionManager::isValid() || CSRFProtection::getToken() !== $guestToken) exit(46);
echo 'ok';`;
    check(run(code) === 'ok');
  }
  check(
    fs
      .readFileSync(path.join(deployFixture, 'core/.htaccess'), 'utf8')
      .includes('Require all denied')
  );
  check(
    fs.readFileSync(path.join(root, 'docs/VPS.md'), 'utf8').includes('^/(?:public/)?core(?:/|$)')
  );
  const rule = 'RewriteRule ^(?:public/)?core(/.*)?$ - [F,L,NC]';
  for (const file of [
    '.htaccess',
    'public/.htaccess',
    'public/api/install.php',
    'public/api/system/repair_htaccess.php',
  ]) {
    const source = fs.readFileSync(path.join(root, file), 'utf8');
    check(source.includes(rule));
    check(source.indexOf(rule) < source.indexOf('PRIORITY 1 - VVIP'));
  }
  const hiddenRule = 'RewriteRule (?:^|/)\\.(?!well-known(?:/|$)) - [F,L]';
  for (const file of [
    '.htaccess',
    'public/.htaccess',
    'public/api/install.php',
    'public/api/system/repair_htaccess.php',
  ]) {
    const source = fs.readFileSync(path.join(root, file), 'utf8');
    check(source.includes(hiddenRule));
    check(source.indexOf(hiddenRule) < source.indexOf('PRIORITY 1 - VVIP'));
  }
  const repairFunction = repairSource.match(/^function getHtaccessContent[\s\S]*?^\}/m)?.[0];
  assert(repairFunction);
  for (const prefix of ['', 'public/']) {
    const output = run(
      'eval(' + phpCode(repairFunction) + '); echo getHtaccessContent(' + phpCode(prefix) + ');'
    );
    check(output.includes(rule));
    check(output.indexOf(rule) < output.indexOf('PRIORITY 1 - VVIP'));
  }
  const preload = path.join(fixture, 'preload.php');
  const protectedClone = path.join(fixture, 'After encryption');
  copyPublicToDist(publicFixture, protectedClone);
  check(!fs.existsSync(path.join(protectedClone, 'data', 'credential_master.key.php')));
  for (const privatePath of [
    'data/credential_master.key.php',
    'public/data/credential_master.key.php',
    'custom/credential_master.key.php.backup',
  ])
    check(isForbiddenReleasePath(privatePath));
  fs.writeFileSync(preload, "<?php define('VONCMS_CORE_LOADED', true);");
  for (const name of modules) {
    const file = path.join(deployFixture, 'core', name + '.php');
    for (const preloaded of [false, true]) {
      if (!fs.existsSync(cgi)) {
        const direct = run(
          "register_shutdown_function(static function () { echo '|' . http_response_code(); }); $_SERVER['SCRIPT_FILENAME'] = " +
            phpCode(file) +
            '; ' +
            (preloaded ? "define('VONCMS_CORE_LOADED', true); " : '') +
            'require ' +
            phpCode(file) +
            ';'
        );
        check(direct === 'Forbidden|403');
        check(!direct.includes('class '));
        continue;
      }
      const result = spawnSync(cgi, preloaded ? ['-d', 'auto_prepend_file=' + preload] : [], {
        encoding: 'utf8',
        env: {
          ...process.env,
          REDIRECT_STATUS: '200',
          REQUEST_METHOD: 'GET',
          SCRIPT_FILENAME: file,
          SCRIPT_NAME: '/core/' + name + '.php',
          SERVER_PROTOCOL: 'HTTP/1.1',
          HTTP_HOST: 'localhost',
          QUERY_STRING: 'VONCMS_CORE_LOADED=1',
        },
      });
      assert.equal(result.status, 0, result.stderr);
      check(/^Status: 403 Forbidden/m.test(result.stdout) && result.stdout.endsWith('Forbidden'));
      check(!result.stdout.includes('Fatal error') && !result.stdout.includes('class '));
    }
  }
  if (process.platform === 'win32') {
    for (const readOnly of [false, true]) {
      const windowsRoot = path.join(fixture, readOnly ? 'Windows directory R' : 'Windows normal');
      const rateDir = path.join(windowsRoot, 'rate');
      const cacheDir = path.join(windowsRoot, 'cache');
      for (const dir of [rateDir, cacheDir]) fs.mkdirSync(dir, { recursive: true });
      try {
        if (readOnly) {
          for (const dir of [rateDir, cacheDir])
            assert.equal(spawnSync('attrib.exe', ['+R', dir]).status, 0);
        }
        const result = JSON.parse(
          run(`
define('VONCMS_CORE_LOADED', true);
define('VONCMS_CREDENTIAL_KEY_FILE', ${phpCode(path.join(rateDir, 'credential_master.key.php'))});
require ${phpCode(path.join(root, 'public/core/RateLimiter.php'))};
require ${phpCode(path.join(root, 'public/core/CredentialStore.php'))};
function voncms_public_cache_directory(): string { return ${phpCode(cacheDir)}; }
require ${phpCode(path.join(root, 'public/api/public_cache_helper.php'))};
$rate = ${phpCode(rateDir + path.sep)};
(new ReflectionProperty(RateLimiter::class, 'storageDir'))->setValue(null, $rate);
$written = file_put_contents($rate . 'direct.txt', 'ok');
$accepted = []; for ($i=0;$i<6;$i++) $accepted[] = RateLimiter::consumeAttempt('windows-attribute');
$key = voncms_public_cache_key('windows-qa');
$gate = voncms_public_cache_acquire_gate($key);
voncms_public_cache_set($key, '{"ok":true}', $gate);
voncms_public_cache_release_gate($gate);
$cacheRoundTrip = voncms_public_cache_get($key, 60) === '{"ok":true}';
$cipher = VonCmsCredentialStore::encrypt('qa-windows-secret', 'qa:windows', true);
$canRotate = VonCmsCredentialStore::canRotate();
VonCmsCredentialStore::rotateSecret($cipher, 'qa:windows', function($next) use (&$cipher) { $cipher = $next; });
$rotationWorks = VonCmsCredentialStore::decrypt($cipher, 'qa:windows') === 'qa-windows-secret';
// Directory attributes are only hints; failed real opens must still follow their old contracts.
mkdir($rate . md5('actual-open-failure') . '.json');
$loginFailure = RateLimiter::consumeAttempt('actual-open-failure');
mkdir($rate . md5('registration-ledger:v1') . '.json');
$protectedFailure = !RateLimiter::consumeFixedWindow('qa-protected-open', 1, 60, 'registration');
unlink(voncms_public_cache_gate_path($key)); mkdir(voncms_public_cache_gate_path($key));
$gateFailure = voncms_public_cache_acquire_gate($key) === null;
echo json_encode(['written'=>$written, 'accepted'=>$accepted,
 'ledger'=>is_file($rate . md5('windows-attribute') . '.json'),
 'health'=>RateLimiter::getStorageHealth()['healthy'], 'cache'=>$cacheRoundTrip,
 'canRotate'=>$canRotate,'rotation'=>$rotationWorks,'loginFailureRetainsPolicy'=>$loginFailure,'protectedFailureRetainsPolicy'=>$protectedFailure,'gateFailure'=>$gateFailure]);
`)
        );
        check(result.written === 2);
        assert.deepEqual(result.accepted, [true, true, true, true, true, false]);
        assertions++;
        for (const name of [
          'ledger',
          'health',
          'cache',
          'canRotate',
          'rotation',
          'loginFailureRetainsPolicy',
          'protectedFailureRetainsPolicy',
          'gateFailure',
        ])
          check(result[name] === true);
      } finally {
        for (const dir of [rateDir, cacheDir]) spawnSync('attrib.exe', ['-R', dir]);
      }
    }
  }
  // Exercise protected reads with the real SessionManager, including a partial identity-store fault.
  for (const name of [
    'api/get_post.php',
    'api/get_posts.php',
    'api/role_capability_helper.php',
    'api/publication_time_helper.php',
    'api/public_cache_helper.php',
    'api/post_query_helper.php',
    'media_variants.php',
    'content_metrics_helper.php',
    'scheduler_helper.php',
    'search_query_helper.php',
    'seo_schema_helper.php',
    'seo_route_helper.php',
  ]) {
    const destination = path.join(publicFixture, name);
    fs.mkdirSync(path.dirname(destination), { recursive: true });
    fs.copyFileSync(path.join(root, 'public', name), destination);
  }
  const postReadCode = `
ini_set('session.save_path', ${phpCode(path.join(publicFixture, 'sessions'))});
$case = json_decode($argv[1], true, 512, JSON_THROW_ON_ERROR);
$_SERVER['PHP_SELF'] = $case['endpoint'];
$_SERVER['SCRIPT_NAME'] = $case['base'] . 'api/' . $case['endpoint'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['HTTP_USER_AGENT'] = 'voncms-protected-post-fixture';
$_GET = $case['query'];
require ${phpCode(path.join(root, 'server/integration/sqlite-compat.php'))};
class ProtectedPostFixturePDO extends VonCmsFixtureSqlitePDO {
  public string $fault = '';
  public function prepare(string $query, array $options = []): PDOStatement|false {
    if ($this->fault === 'complete' || ($this->fault === 'identity' && $query === 'SELECT id, role, password FROM users WHERE id = ? LIMIT 1')) {
      throw new PDOException('Controlled identity-store failure');
    }
    return parent::prepare($query, $options);
  }
  public function query(string $query, ?int $fetchMode = null, mixed ...$fetchArgs): PDOStatement|false {
    if ($query === "SHOW COLUMNS FROM users LIKE 'display_name'") $query = "SELECT 'display_name' AS Field";
    return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchArgs);
  }
}
$pdo = new ProtectedPostFixturePDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->createFunction('CHAR_LENGTH', static fn($value) => mb_strlen((string) $value), 1);
$pdo->exec('CREATE TABLE settings(setting_group TEXT, setting_key TEXT, setting_value TEXT)');
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, avatar TEXT, role TEXT, password TEXT)');
$pdo->exec("INSERT INTO users VALUES(7, 'fixture', 'Fixture', '', 'Member', 'fixture-hash'), (8, 'other', 'Other', '', 'Writer', 'other-hash')");
$pdo->exec('CREATE TABLE posts(id INTEGER PRIMARY KEY, title TEXT, slug TEXT, content TEXT, excerpt TEXT, status TEXT, image_url TEXT, category TEXT, keywords TEXT, views INT, author_id INT, author TEXT, created_at TEXT, updated_at TEXT, scheduled_at TEXT, meta_description TEXT)');
$insert = $pdo->prepare('INSERT INTO posts VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
foreach ([[1,'published',7,null],[2,'draft',7,null],[3,'draft',8,null],[4,'published',8,'2099-01-01 00:00:00'],[5,'archived',8,null],[6,null,7,null]] as [$id,$status,$owner,$scheduled]) {
  $insert->execute([$id,'Post '.$id,'post-'.$id,'BODY_'.$id,'Excerpt',$status,'','News','',0,$owner,'fixture','2026-01-01','2026-01-01',$scheduled,'QA']);
}
require ${phpCode(path.join(publicFixture, 'security.php'))};
if ($case['role'] !== 'Guest') {
  $pdo->prepare('UPDATE users SET role=? WHERE id=7')->execute([$case['role']]);
  SessionManager::establishAuthenticatedSession(['id'=>'7','username'=>'fixture','role'=>$case['role']], 'fixture-hash');
  if (in_array($case['state'], ['revoked', 'identity'], true)) $pdo->exec("UPDATE users SET role='Member' WHERE id=7");
  if ($case['state'] === 'password') $pdo->exec("UPDATE users SET password='changed-hash' WHERE id=7");
  if ($case['state'] === 'expired') $_SESSION['auth_started_at'] = time() - 50000;
  (new ReflectionProperty(SessionManager::class, 'authorizationState'))->setValue(null, 'unchecked');
}
$pdo->fault = $case['state'];
touch(${phpCode(path.join(publicFixture, 'data/scheduler.lock'))}, time());
register_shutdown_function(static function (): void {
  $body = '';
  while (ob_get_level() > 0) $body = ob_get_clean() . $body;
  echo json_encode(['status'=>http_response_code() ?: 200, 'payload'=>json_decode($body, true)]);
  if (session_status() === PHP_SESSION_ACTIVE) { $_SESSION = []; session_destroy(); }
});
require ${phpCode(path.join(publicFixture, 'api'))} . '/' . $case['endpoint'];
`;
  const postReadCases = [
    ['get_post.php', 'Guest', '', { id: '1' }, 200, ['1']],
    ['get_post.php', 'Guest', '', { id: '3', role: 'Admin' }, 404, []],
    ['get_post.php', 'Member', '', { slug: 'post-3' }, 404, []],
    ['get_post.php', 'Admin', '', { id: '3' }, 200, ['3']],
    ['get_post.php', 'Root', '', { id: '3' }, 200, ['3']],
    ['get_post.php', 'Moderator', '', { slug: 'post-3' }, 200, ['3']],
    ['get_post.php', 'Writer', '', { id: '2' }, 200, ['2']],
    ['get_post.php', 'Writer', '', { id: '3' }, 404, []],
    ['get_post.php', 'Admin', 'revoked', { id: '3' }, 404, []],
    ['get_post.php', 'Admin', 'password', { id: '3' }, 404, []],
    ['get_post.php', 'Admin', 'expired', { id: '3' }, 404, []],
    ['get_post.php', 'Admin', 'identity', { id: '3' }, 404, []],
    ['get_post.php', 'Admin', 'identity', { slug: 'post-3' }, 404, []],
    ['get_post.php', 'Writer', 'identity', { id: '2' }, 404, []],
    ['get_post.php', 'Admin', 'identity', { id: '1' }, 200, ['1']],
    ['get_post.php', 'Admin', 'complete', { id: '3' }, 500, []],
    ['get_posts.php', 'Guest', '', {}, 200, ['1', '6'], 2],
    ['get_posts.php', 'Admin', '', {}, 200, ['1', '2', '3', '4', '5', '6'], 6],
    ['get_posts.php', 'Root', '', {}, 200, ['1', '2', '3', '4', '5', '6'], 6],
    ['get_posts.php', 'Moderator', '', {}, 200, ['1', '2', '3', '4', '5', '6'], 6],
    ['get_posts.php', 'Writer', '', {}, 200, ['1', '2', '6'], 3],
    ['get_posts.php', 'Admin', '', { public: 'true' }, 200, ['1', '6'], 2],
    ['get_posts.php', 'Admin', 'revoked', {}, 200, ['1', '6'], 2],
    ['get_posts.php', 'Admin', 'password', {}, 200, ['1', '6'], 2],
    ['get_posts.php', 'Admin', 'expired', {}, 200, ['1', '6'], 2],
    ['get_posts.php', 'Admin', 'identity', {}, 200, ['1', '6'], 2],
    ['get_posts.php', 'Writer', 'identity', {}, 200, ['1', '6'], 2],
    ['get_posts.php', 'Admin', 'identity', { countOnly: 'true', scope: 'all' }, 200, [], 2],
    ['get_posts.php', 'Admin', 'identity', { public: 'true' }, 200, ['1', '6'], 2],
  ];
  for (const base of ['/', '/newsroom/']) {
    for (const [endpoint, role, state, query, status, ids, total] of postReadCases) {
      const testCase = { endpoint, role, state, query, base };
      const result = spawnSync(php, ['-r', postReadCode, JSON.stringify(testCase)], {
        encoding: 'utf8',
        cwd: fixture,
        timeout: 15000,
      });
      const label = JSON.stringify(testCase);
      assert.equal(result.status, 0, label + ': ' + (result.stderr || result.stdout));
      const response = JSON.parse(result.stdout);
      assert.equal(response.status, status, label + ': ' + result.stdout);
      const payload = response.payload;
      const actualIds = (payload.post ? [payload.post] : payload.posts || [])
        .map((post) => String(post.id))
        .sort((a, b) => Number(a) - Number(b));
      assert.deepEqual(actualIds, ids, label);
      if (total !== undefined) assert.equal(payload.meta.total, total, label);
      if (payload.post) assert.equal(payload.post.content, 'BODY_' + payload.post.id, label);
      check(true);
    }
  }
  console.log(
    `PASS protected Post reads: ${postReadCases.length * 2} real-endpoint role, failure, public and path scenarios.`
  );
  console.log(
    'PASS core modules: ' +
      assertions +
      ' path, bootstrap, copy, rewrite and direct-access assertions.'
  );
} finally {
  assert(
    path.resolve(fixture).startsWith(path.resolve(os.tmpdir()) + path.sep + 'voncms-core-paths-')
  );
  fs.rmSync(fixture, { recursive: true, force: true });
}
