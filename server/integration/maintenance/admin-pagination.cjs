// Real read endpoints/session guards with disposable SQLite, never installed data.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');
const { spawnSync } = require('node:child_process');
const { findPhpBinary } = require('../../lint-php.cjs');
const root = path.resolve(__dirname, '../../..');
const php = findPhpBinary();
if (!php) throw new Error('Admin pagination requires PHP; set PHP_BIN.');
assert.ok(!fs.existsSync(path.join(root, 'public/von_config.php')), 'Use unconfigured QA source.');
const fixture = fs.mkdtempSync(path.join(os.tmpdir(), 'voncms-admin-pagination-'));
let cases = 0;
try {
  fs.mkdirSync(path.join(fixture, 'api'));
  fs.mkdirSync(path.join(fixture, 'core'));
  for (const endpoint of ['newsletter_list', 'list_redirects']) {
    fs.copyFileSync(
      path.join(root, 'public/api', endpoint + '.php'),
      path.join(fixture, 'api', endpoint + '.php')
    );
  }
  fs.writeFileSync(
    path.join(fixture, 'core/DataBoundary.php'),
    `<?php require_once ${JSON.stringify(path.join(root, 'public/core/DataBoundary.php'))};`
  );
  fs.writeFileSync(
    path.join(fixture, 'security.php'),
    `<?php require_once ${JSON.stringify(path.join(root, 'public/security.php'))};`
  );
  fs.writeFileSync(path.join(fixture, 'von_config.php'), '<?php // Worker owns the in-memory PDO.');
  fs.writeFileSync(
    path.join(fixture, 'worker.php'),
    `<?php
ini_set('session.save_path', __DIR__);
ini_set('error_log', __DIR__ . '/php-errors.log');
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['PHP_SELF'] = $argv[1] . '.php';
$_SERVER['SCRIPT_NAME'] = '/api/' . $argv[1] . '.php';
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['HTTP_USER_AGENT'] = 'VonCMS admin pagination QA';
require __DIR__ . '/security.php';
if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) exit(2);
$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE users(id INTEGER PRIMARY KEY,username TEXT,role TEXT,password TEXT)');
$password = password_hash('Pagination-QA1!', PASSWORD_BCRYPT, ['cost' => 4]);
$role = $argv[2];
$pdo->prepare('INSERT INTO users VALUES(7,?,?,?)')->execute(['pagination_qa',$role,$password]);
$pdo->exec('CREATE TABLE newsletter_subscribers(id INTEGER,email TEXT,status TEXT,subscribed_at TEXT,unsubscribed_at TEXT,source TEXT)');
$pdo->exec("INSERT INTO newsletter_subscribers VALUES(41,'qa@example.invalid','active','2026-01-02',NULL,'qa')");
$pdo->exec('CREATE TABLE redirects(id INTEGER,source_url TEXT,target_url TEXT,created_at TEXT)');
$pdo->exec("INSERT INTO redirects VALUES(42,'/qa-from','/qa-to','2026-01-02')");
if ($role !== 'guest') SessionManager::establishAuthenticatedSession(['id'=>7,'username'=>'pagination_qa','role'=>$role], $password);
$_GET = json_decode($argv[3], true, 512, JSON_THROW_ON_ERROR);
$before = [$pdo->query('SELECT * FROM newsletter_subscribers')->fetchAll(), $pdo->query('SELECT * FROM redirects')->fetchAll()];
ob_start();
register_shutdown_function(static function() use ($pdo, $before): void {
  $out = ob_get_clean();
  $after = [$pdo->query('SELECT * FROM newsletter_subscribers')->fetchAll(), $pdo->query('SELECT * FROM redirects')->fetchAll()];
  if (session_status() === PHP_SESSION_ACTIVE) SessionManager::destroy();
  echo json_encode(['status'=>http_response_code() ?: 200,'body'=>json_decode($out,true),'unchanged'=>$after === $before]);
});
require __DIR__ . '/api/' . $argv[1] . '.php';
`
  );
  for (const endpoint of ['newsletter_list', 'list_redirects']) {
    const defaultLimit = endpoint === 'newsletter_list' ? 20 : 50;
    for (const [page, expectedPage, count] of [
      [1, 1, 1],
      [0, 1, 1],
      [-9, 1, 1],
      [2, 2, 0],
      [1000001, 1000000, 0],
      ['9223372036854775807', 1000000, 0],
    ]) {
      const run = spawnSync(
        php,
        [path.join(fixture, 'worker.php'), endpoint, 'root', JSON.stringify({ page })],
        { encoding: 'utf8' }
      );
      assert.equal(run.status, 0, run.stderr || run.stdout);
      assert.equal(run.stderr, '');
      const result = JSON.parse(run.stdout);
      assert.equal(result.status, 200);
      assert.equal(result.body.success, true);
      assert.equal(result.body.pagination.page, expectedPage);
      assert.equal(result.body.pagination.limit, defaultLimit);
      assert.equal((result.body.subscribers || result.body.data).length, count);
      assert.equal(result.unchanged, true);
      cases++;
    }
    for (const [role, query, expectedStatus] of [
      ['guest', { page: '9223372036854775807' }, 401],
      ['member', { page: 1 }, 403],
      ['root', { page: [] }, 400],
    ]) {
      const run = spawnSync(
        php,
        [path.join(fixture, 'worker.php'), endpoint, role, JSON.stringify(query)],
        { encoding: 'utf8' }
      );
      assert.equal(run.status, 0, run.stderr || run.stdout);
      const result = JSON.parse(run.stdout);
      assert.equal(result.status, expectedStatus);
      assert.notEqual(result.body.success, true);
      assert.ok(result.body.error || result.body.message);
      assert.equal(result.body.subscribers, undefined);
      assert.equal(result.body.data, undefined);
      assert.equal(result.unchanged, true);
      cases++;
    }
  }
  // Exercise the real repair loop. Only SHOW COLUMNS metadata is adapted to SQLite.
  fs.writeFileSync(
    path.join(fixture, 'repair.php'),
    `<?php
require ${JSON.stringify(path.join(root, 'public/api/schema_repair_helper.php'))};
class AuthorRepairPDO extends PDO {
  public function __construct() { parent::__construct('sqlite::memory:'); $this->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); }
  public function query(string $query, ?int $fetchMode=null, mixed ...$args): PDOStatement|false {
    if (preg_match('/^SHOW COLUMNS FROM \\x60([a-z_]+)\\x60$/', $query, $m)) {
      $rows = [];
      if ($m[1] === 'pages') {
        foreach (parent::query('PRAGMA table_info(pages)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
          $rows[]=['Field'=>$c['name'],'Type'=>strtolower($c['type']),'Null'=>$c['notnull']?'NO':'YES','Default'=>strtoupper((string)$c['dflt_value']) === 'NULL' ? null : $c['dflt_value']];
        }
      } else {
        foreach (voncms_schema_core_column_specs()[$m[1]] as $name=>$s) $rows[]=['Field'=>$name,'Type'=>$s['type'],'Null'=>$s['nullable']?'YES':'NO','Default'=>$s['default'] ?? null];
      }
      $select=[];
      foreach ($rows as $r) {
        $fields=[];
        foreach ($r as $key=>$value) $fields[]=($value === null ? 'NULL' : $this->quote((string)$value)).' AS '.chr(96).$key.chr(96);
        $select[]='SELECT '.implode(',',$fields);
      }
      return parent::query(implode(' UNION ALL ',$select));
    }
    return $fetchMode === null ? parent::query($query) : parent::query($query,$fetchMode,...$args);
  }
}
$db=new AuthorRepairPDO();
$db->exec('CREATE TABLE pages(id INTEGER,title TEXT,published_at DATETIME DEFAULT NULL,views BIGINT DEFAULT 0,featured_image VARCHAR(255) DEFAULT NULL)');
$db->exec("INSERT INTO pages VALUES(9,'Original page','2001-02-03 04:05:06',12,'original.png')");
$before=$db->query('SELECT * FROM pages')->fetchAll(PDO::FETCH_ASSOC);
$first=voncms_schema_repair_core_columns($db);
if ($first !== ['Schema: Added pages.author.']) throw new RuntimeException('Missing author repair not isolated');
$rows=$db->query('SELECT * FROM pages')->fetchAll(PDO::FETCH_ASSOC);
if ($rows[0]['author'] !== null) throw new RuntimeException('Invented author credit');
unset($rows[0]['author']);
if ($rows !== $before) throw new RuntimeException('Repair altered existing data');
if (voncms_schema_repair_core_columns($db) !== []) throw new RuntimeException('Repair not idempotent');
$db->exec("UPDATE pages SET author='Historical credit'");
if (voncms_schema_repair_core_columns($db) !== [] || $db->query('SELECT author FROM pages')->fetchColumn() !== 'Historical credit') throw new RuntimeException('Repair changed stored credit');
echo 'ok';
`
  );
  const repair = spawnSync(php, [path.join(fixture, 'repair.php')], { encoding: 'utf8' });
  assert.equal(repair.status, 0, repair.stderr || repair.stdout);
  assert.equal(repair.stdout, 'ok');
  cases++;
  console.log(
    `PASS Admin pagination and Page author repair: ${cases} runtime cases (real endpoints/session guards; SQLite and adapted schema metadata).`
  );
} finally {
  assert.ok(path.resolve(fixture).startsWith(path.resolve(os.tmpdir()) + path.sep));
  fs.rmSync(fixture, { recursive: true, force: true });
}
