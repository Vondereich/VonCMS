#!/usr/bin/env node
const assert = require('assert/strict');
const fs = require('fs');
const os = require('os');
const path = require('path');
const { spawnSync } = require('child_process');
const { zipSync } = require('fflate');
const {
  createSecureExtractionDirectory,
  extractThemeArchiveSafely,
} = require('./theme-archive-security.cjs');

const rootDir = path.resolve(__dirname, '..');
const phpBinary = process.argv[2] || 'php';
const phpPath = (relativePath) => path.join(rootDir, relativePath).replace(/\\/g, '/');

function runPhp(code) {
  const result = spawnSync(phpBinary, ['-r', code], { encoding: 'utf8' });
  if (result.status !== 0) {
    throw new Error((result.stderr || result.stdout || 'PHP probe failed').trim());
  }
  return result.stdout.trim();
}

function testAccountActionUrls() {
  const output = runPhp(`
require ${JSON.stringify(phpPath('public/api/mail_helper.php'))};
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE settings (setting_group TEXT, setting_key TEXT, setting_value TEXT)');
$insert = $pdo->prepare('INSERT INTO settings VALUES (?, ?, ?)');
$insert->execute(['general', 'domain_url', 'https://example.test/newsroom']);
$_SERVER['HTTP_HOST'] = 'attacker.invalid';
$_SERVER['SCRIPT_NAME'] = '/zangetsu/api/reset_password.php';
$configured = voncms_resolve_trusted_public_base_url($pdo);
$action = voncms_build_account_action_url($configured, '/login', ['reset_token' => 'a&b']);
$pdo->exec('DELETE FROM settings');
putenv('VONCMS_ENV=development');
$_SERVER['HTTP_HOST'] = 'localhost:8080';
$loopback = voncms_resolve_trusted_public_base_url($pdo);
$_SERVER['HTTP_HOST'] = '[::1]:8080';
$ipv6 = voncms_resolve_trusted_public_base_url($pdo);
$_SERVER['HTTP_HOST'] = 'localhost.evil';
$lookalike = voncms_resolve_trusted_public_base_url($pdo);
putenv('VONCMS_ENV=production');
$_SERVER['HTTP_HOST'] = 'localhost:8080';
$productionLoopback = voncms_resolve_trusted_public_base_url($pdo);
$invalid = array_map('voncms_normalize_trusted_public_base_url', [
  'https://user:pass@example.test',
  'https://example.test/?next=evil',
  'javascript://example.test',
]);
echo json_encode(compact('configured', 'action', 'loopback', 'ipv6', 'lookalike', 'productionLoopback', 'invalid'));
`);
  const result = JSON.parse(output);
  assert.equal(result.configured, 'https://example.test/newsroom');
  assert.equal(result.action, 'https://example.test/newsroom/login?reset_token=a%26b');
  assert.equal(result.loopback, 'http://localhost:8080/zangetsu');
  assert.equal(result.ipv6, 'http://[::1]:8080/zangetsu');
  assert.equal(result.lookalike, '');
  assert.equal(result.productionLoopback, '');
  assert.deepEqual(result.invalid, ['', '', '']);
}

function testRegistrationStopsBeforePersistence() {
  const passwordLengthGuard = fs
    .readFileSync(path.join(rootDir, 'public/security.php'), 'utf8')
    .match(/^ {2}public static function requireNewPasswordLength[\s\S]*?^ {2}}/m);
  assert(passwordLengthGuard, 'Actual new-password guard must be available to the fixture');
  const passwordSymbolGuard = fs
    .readFileSync(path.join(rootDir, 'public/security.php'), 'utf8')
    .match(/^ {2}public static function hasPasswordSpecialCharacter[\s\S]*?^ {2}}/m);
  assert(passwordSymbolGuard, 'Actual shared password-symbol check must be available');
  const fixtureRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'voncms-register-origin-'));
  const apiDir = path.join(fixtureRoot, 'api');
  const databasePath = path.join(fixtureRoot, 'registration.sqlite').replace(/\\/g, '/');
  try {
    fs.mkdirSync(apiDir);
    fs.mkdirSync(path.join(fixtureRoot, 'core'));
    fs.copyFileSync(
      path.join(rootDir, 'public/core/DataBoundary.php'),
      path.join(fixtureRoot, 'core/DataBoundary.php')
    );
    fs.copyFileSync(
      path.join(rootDir, 'public/api/register.php'),
      path.join(apiDir, 'register.php')
    );
    fs.copyFileSync(
      path.join(rootDir, 'public/api/username_policy_helper.php'),
      path.join(apiDir, 'username_policy_helper.php')
    );
    fs.copyFileSync(
      path.join(rootDir, 'public/api/mail_helper.php'),
      path.join(apiDir, 'mail_helper.php')
    );
    fs.writeFileSync(path.join(apiDir, 'schema_repair_helper.php'), '<?php');
    fs.writeFileSync(
      path.join(fixtureRoot, 'security.php'),
      `<?php
function sendApiHeaders(string $methods): void {}
class CSRFProtection {
  public static function requireToken(): void {}
  public static function getRequestBody(): string { return (string) getenv('VON_REGISTER_BODY'); }
}
define('VONCMS_CORE_LOADED', true);
require ${JSON.stringify(phpPath('public/core/RateLimiter.php'))};
$rateStorage = new ReflectionProperty(RateLimiter::class, 'storageDir');
$rateStorage->setValue(null, __DIR__ . '/rates/');
class SecurityHelper { ${passwordLengthGuard[0]} ${passwordSymbolGuard[0]} }
class ResponseHelper {
  public static function sendError($message, int $status = 400): never {
    if ($message instanceof Throwable) $message = $message->getMessage();
    echo json_encode(['success' => false, 'message' => (string) $message, 'status' => $status]);
    exit(0);
  }
}
`
    );
    fs.writeFileSync(
      path.join(fixtureRoot, 'von_config.php'),
      `<?php
$pdo = new PDO('sqlite:' . getenv('VON_REGISTER_DB'));
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
`
    );
    runPhp(`
$pdo = new PDO('sqlite:${databasePath}');
$pdo->exec('CREATE TABLE settings (setting_group TEXT, setting_key TEXT, setting_value TEXT)');
$pdo->exec("INSERT INTO settings VALUES ('general', 'registration_enabled', 'true')");
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT, email TEXT)');
`);
    const result = spawnSync(
      phpBinary,
      [
        '-r',
        `$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
putenv('VONCMS_ENV=production');
$_SERVER['HTTP_HOST'] = 'localhost:8080';
$_SERVER['SCRIPT_NAME'] = '/api/register.php';
require ${JSON.stringify(path.join(apiDir, 'register.php').replace(/\\/g, '/'))};`,
      ],
      {
        encoding: 'utf8',
        env: {
          ...process.env,
          VON_REGISTER_DB: databasePath,
          VON_REGISTER_BODY: JSON.stringify({
            username: 'safe_user',
            email: 'safe@example.test',
            password: 'Strong1!Password',
            confirmPassword: 'Strong1!Password',
            hp_field: '',
          }),
        },
      }
    );
    assert.equal(result.status, 0, result.stderr);
    const response = JSON.parse(result.stdout);
    assert.equal(response.success, false);
    assert.equal(response.status, 503);
    assert.match(response.message, /temporarily unavailable/i);
    assert.equal(
      runPhp(
        `$pdo = new PDO('sqlite:${databasePath}'); echo $pdo->query('SELECT COUNT(*) FROM users')->fetchColumn();`
      ),
      '0'
    );
  } finally {
    fs.rmSync(fixtureRoot, { recursive: true, force: true });
  }
}

function testIframeBoundary() {
  const output = runPhp(`
require ${JSON.stringify(phpPath('public/api/content_embed_helper.php'))};
$allowed = [
  'https://www.youtube.com/embed/abc?start=7',
  'https://www.youtube-nocookie.com/embed/abc',
  'https://player.vimeo.com/video/123',
  'https://www.facebook.com/plugins/video.php?href=x',
  'https://www.tiktok.com/player/v1/123',
  'https://www.instagram.com/reel/abc/embed',
];
$blocked = [
  'https://attacker.invalid/embed/abc',
  'https://youtube.com.attacker.invalid/embed/abc',
  'https://user:pass@youtube.com/embed/abc',
  'https://youtube.com:444/embed/abc',
  '//youtube.com/embed/abc',
  'javascript:alert(1)',
];
$html = '<p>before</p><iframe src="https://www.youtube.com/embed/abc?start=7" onload="alert(1)" allow="autoplay; camera; fullscreen" style="width:100%;position:fixed;border:0" sandbox="allow-scripts"></iframe><iframe src="https://attacker.invalid/embed/x"></iframe><p>after</p>';
$sanitized = voncms_sanitize_content_iframes($html);
$malformed = voncms_sanitize_content_iframes('<div>before</div></div><iframe src="https://www.youtube.com/embed/abc"></iframe><p>after</p>');
echo json_encode([
  'allowed' => array_map('voncms_is_allowed_iframe_src', $allowed),
  'blocked' => array_map('voncms_is_allowed_iframe_src', $blocked),
  'sanitized' => $sanitized,
  'malformed' => $malformed,
]);
`);
  const result = JSON.parse(output);
  assert(result.allowed.every(Boolean));
  assert(result.blocked.every((value) => value === false));
  assert.match(result.sanitized, /youtube\.com\/embed\/abc\?start=7/);
  assert.match(result.sanitized, /allow="autoplay; fullscreen"/);
  assert.match(result.sanitized, /allowfullscreen/);
  assert.match(result.sanitized, /<p>before<\/p>/);
  assert.match(result.sanitized, /<p>after<\/p>/);
  assert.doesNotMatch(result.sanitized, /attacker\.invalid|onload|camera|position|sandbox/);
  assert.match(result.malformed, /<p>after<\/p>/);
  assert.match(result.malformed, /youtube\.com/);

  for (const helper of ['content_embed_helper.php', 'content_slug_helper.php']) {
    const direct = spawnSync(phpBinary, [phpPath(`public/api/${helper}`)], {
      encoding: 'utf8',
    });
    assert.equal(direct.status, 0);
    assert.equal(direct.stdout.trim(), 'Forbidden');
  }
}

function testThemeArchiveBoundary() {
  const fixtureRoot = fs.mkdtempSync(path.join(os.tmpdir(), 'voncms-theme-archive-'));
  try {
    const parentDir = path.join(fixtureRoot, 'themes');
    fs.mkdirSync(parentDir);
    const zipPath = path.join(fixtureRoot, 'valid.zip');
    fs.writeFileSync(
      zipPath,
      Buffer.from(
        zipSync({
          'theme.json': Buffer.from('{"name":"Safe"}', 'utf8'),
          'assets/theme.css': Buffer.from('body{}', 'utf8'),
        })
      )
    );

    const stagingDir = createSecureExtractionDirectory(parentDir);
    extractThemeArchiveSafely(zipPath, stagingDir);
    assert.equal(fs.readFileSync(path.join(stagingDir, 'theme.json'), 'utf8'), '{"name":"Safe"}');

    const freshDir = createSecureExtractionDirectory(parentDir);
    const forgedBytes = Buffer.from(zipSync({ expanded: Buffer.alloc(1024 * 1024, 65) }));
    const central = forgedBytes.indexOf(Buffer.from([0x50, 0x4b, 0x01, 0x02]));
    assert(central >= 0);
    forgedBytes.writeUInt32LE(0, central + 24);
    const forgedPath = path.join(fixtureRoot, 'forged.zip');
    fs.writeFileSync(forgedPath, forgedBytes);
    assert.throws(() => extractThemeArchiveSafely(forgedPath, freshDir), /do not match/);

    const duplicatePath = path.join(fixtureRoot, 'duplicate.zip');
    fs.writeFileSync(
      duplicatePath,
      Buffer.from(
        zipSync({
          'a/../theme.css': Buffer.from('a'),
          'theme.css': Buffer.from('b'),
        })
      )
    );
    assert.throws(() => extractThemeArchiveSafely(duplicatePath, freshDir), /Unsafe|Duplicate/);

    const traversalPath = path.join(fixtureRoot, 'traversal.zip');
    fs.writeFileSync(
      traversalPath,
      Buffer.from(zipSync({ '../../outside.txt': Buffer.from('owned') }))
    );
    assert.throws(() => extractThemeArchiveSafely(traversalPath, freshDir), /Unsafe|escapes/);

    const symbolicLinkPath = path.join(fixtureRoot, 'symbolic-link.zip');
    fs.writeFileSync(
      symbolicLinkPath,
      Buffer.from(
        zipSync({
          linked: [Buffer.from('../outside.txt'), { attrs: ((0xa000 | 0o777) << 16) >>> 0, os: 3 }],
        })
      )
    );
    assert.throws(() => extractThemeArchiveSafely(symbolicLinkPath, freshDir), /Unsafe/);

    const oversizedBytes = Buffer.from(zipSync({ 'large.bin': Buffer.from('a') }));
    const oversizedCentral = oversizedBytes.indexOf(Buffer.from([0x50, 0x4b, 0x01, 0x02]));
    const oversizedLocal = oversizedBytes.indexOf(Buffer.from([0x50, 0x4b, 0x03, 0x04]));
    const oversizedDeclaredSize = 65 * 1024 * 1024;
    oversizedBytes.writeUInt32LE(oversizedDeclaredSize, oversizedCentral + 24);
    oversizedBytes.writeUInt32LE(oversizedDeclaredSize, oversizedLocal + 22);
    const oversizedPath = path.join(fixtureRoot, 'oversized.zip');
    fs.writeFileSync(oversizedPath, oversizedBytes);
    assert.throws(() => extractThemeArchiveSafely(oversizedPath, freshDir), /size limit/);

    const corruptBytes = Buffer.from(
      zipSync({ 'corrupt.txt': [Buffer.from('safe'), { level: 0 }] })
    );
    const corruptLocal = corruptBytes.indexOf(Buffer.from([0x50, 0x4b, 0x03, 0x04]));
    const corruptNameLength = corruptBytes.readUInt16LE(corruptLocal + 26);
    const corruptExtraLength = corruptBytes.readUInt16LE(corruptLocal + 28);
    corruptBytes[corruptLocal + 30 + corruptNameLength + corruptExtraLength] ^= 0xff;
    const corruptPath = path.join(fixtureRoot, 'corrupt.zip');
    fs.writeFileSync(corruptPath, corruptBytes);
    assert.throws(() => extractThemeArchiveSafely(corruptPath, freshDir), /checksum/);

    fs.writeFileSync(path.join(freshDir, 'existing.txt'), 'sentinel');
    assert.throws(() => extractThemeArchiveSafely(zipPath, freshDir), /must be empty/);

    const outsideDir = path.join(fixtureRoot, 'outside');
    const linkedDestination = path.join(parentDir, 'linked-destination');
    fs.mkdirSync(outsideDir);
    fs.mkdirSync(linkedDestination);
    fs.symlinkSync(outsideDir, path.join(linkedDestination, 'assets'), 'junction');
    assert.throws(() => extractThemeArchiveSafely(zipPath, linkedDestination), /must be empty/);
    assert.equal(fs.existsSync(path.join(outsideDir, 'theme.css')), false);
  } finally {
    fs.rmSync(fixtureRoot, { recursive: true, force: true });
  }
}

testAccountActionUrls();
testRegistrationStopsBeforePersistence();
testIframeBoundary();
testThemeArchiveBoundary();
console.log('Security boundary smoke passed.');
