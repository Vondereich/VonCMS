<?php
// Disposable boundary probes; --mysql uses ONLY the dedicated localhost QA instance.
if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  exit('Forbidden');
}
$root = dirname(__DIR__, 2);
$checks = 0;
function check(bool $ok, string $message): void
{
  global $checks;
  if (!$ok) {
    throw new RuntimeException($message);
  }
  $checks++;
}
function declaration(string $file, string $needle): string
{
  $source = file_get_contents($file);
  $offset = strpos($source, $needle);
  if ($offset === false) {
    throw new RuntimeException('Missing declaration: ' . $needle);
  }
  $tokens = token_get_all('<?php ' . substr($source, $offset));
  $result = '';
  $depth = 0;
  $opened = false;
  foreach (array_slice($tokens, 1) as $token) {
    $result .= is_array($token) ? $token[1] : $token;
    if (
      $token === '{' ||
      (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))
    ) {
      $depth++;
      $opened = true;
    } elseif ($token === '}' && --$depth === 0 && $opened) {
      return $result;
    }
  }
  throw new RuntimeException('Incomplete declaration');
}
function between(string $source, string $start, string $end): string
{
  $offset = strpos($source, $start);
  if ($offset === false) {
    throw new RuntimeException('Missing start: ' . $start);
  }
  $limit = strpos($source, $end, $offset + strlen($start));
  if ($limit === false) {
    throw new RuntimeException('Missing end: ' . $end);
  }
  return substr($source, $offset, $limit - $offset);
}

// Explicit opt-in: exercise the complete backup controller against owned MySQL schemas.
if (in_array('--backup-mysql', $argv, true)) {
  $serverDsn = (string) getenv('VONCMS_TEST_MYSQL_DSN');
  if (!preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;charset=utf8mb4$/', $serverDsn)) {
    throw new RuntimeException(
      'Set VONCMS_TEST_MYSQL_DSN to the explicit loopback fixture server.',
    );
  }
  $server = new PDO(
    $serverDsn,
    getenv('VONCMS_TEST_MYSQL_USER') ?: 'root',
    getenv('VONCMS_TEST_MYSQL_PASSWORD') ?: '',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
  );
  $schema = 'voncms_backup_qa_' . bin2hex(random_bytes(6));
  $restoreSchema = $schema . '_restore';
  $fixture = sys_get_temp_dir() . '/voncms-backup-qa-' . bin2hex(random_bytes(6));
  $db = $restore = null;
  $ownedSchemas = [];
  try {
    foreach ([$schema, $restoreSchema] as $name) {
      $server->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
      $ownedSchemas[] = $name;
    }
    $fixtureDsn = str_replace(';charset=', ";dbname=$schema;charset=", $serverDsn);
    $db = new PDO(
      $fixtureDsn,
      getenv('VONCMS_TEST_MYSQL_USER') ?: 'root',
      getenv('VONCMS_TEST_MYSQL_PASSWORD') ?: '',
      [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
    );
    $db->exec(
      'CREATE TABLE settings (setting_group VARCHAR(30), setting_key VARCHAR(30), setting_value TEXT)',
    );
    $db->exec("INSERT INTO settings VALUES ('general','site_name','Backup QA')");
    $db->exec(
      'CREATE TABLE items (id INT PRIMARY KEY, body LONGTEXT, note TEXT NULL, number_value INT)',
    );
    $db->exec('CREATE TABLE empty_items (id INT PRIMARY KEY)');
    $installer = file_get_contents($root . '/public/api/install.php');
    foreach (['users', 'posts', 'pages'] as $table) {
      check(
        preg_match(
          '/CREATE TABLE IF NOT EXISTS ' . $table . ' \(.*?\) ENGINE=InnoDB[^;\"]*/s',
          $installer,
          $ddl,
        ) === 1,
        'Installer table missing',
      );
      $db->exec($ddl[0]);
    }
    $db->exec(
      'ALTER TABLE posts ADD COLUMN listing_at DATETIME GENERATED ALWAYS AS (COALESCE(published_at, scheduled_at, created_at)) VIRTUAL',
    );
    $db->exec('ALTER TABLE posts ADD COLUMN stored_zero INT GENERATED ALWAYS AS (0) STORED');
    $db->exec(
      "INSERT INTO users(username,email,password,created_at) VALUES ('backup-qa','qa@example.invalid','fixture only','2001-02-03 04:05:06')",
    );
    $db->exec(
      "INSERT INTO posts(title,slug,status,author_id,published_at,created_at,updated_at) VALUES ('Restore QA','restore-qa','published',1,'2002-03-04 05:06:07','2001-02-03 04:05:06','2003-04-05 06:07:08')",
    );
    $db->exec(
      "INSERT INTO pages(title,slug,status,author_id,published_at,created_at,updated_at) VALUES ('Restore Page QA','restore-page-qa','published',1,'2002-03-04 05:06:07','2001-02-03 04:05:06','2003-04-05 06:07:08')",
    );
    $nativeBefore = $db->query('SELECT * FROM posts')->fetchAll(PDO::FETCH_ASSOC);
    $insert = $db->prepare('INSERT INTO items VALUES (?, ?, ?, ?)');
    $body =
      'QA_ROW_FAIL_MARKER ' .
      str_repeat("Unicode 界, 'quotes', backslash \\ and newline\n", 130000);
    $insert->execute([1, $body, null, 0]);
    $insert->execute([2, '0', '', -7]);
    $before = $db->query('SELECT * FROM items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    mkdir($fixture . '/api', 0700, true);
    mkdir($fixture . '/core', 0700, true);
    $backupSource = getenv('VONCMS_BACKUP_TEST_SOURCE') ?: $root . '/public/api/backup_db.php';
    copy($backupSource, $fixture . '/api/backup_db.php');
    copy($root . '/public/core/DataBoundary.php', $fixture . '/core/DataBoundary.php');
    copy($root . '/public/core/DatabaseBackup.php', $fixture . '/core/DatabaseBackup.php');
    copy($root . '/public/core/RelatedPostIndex.php', $fixture . '/core/RelatedPostIndex.php');
    foreach (
      [
        'import_db.php',
        'public_cache_helper.php',
        'publication_time_helper.php',
        'schema_definitions_helper.php',
        'schema_repair_helper.php',
      ]
      as $helper
    ) {
      $source =
        $helper === 'import_db.php'
          ? (getenv('VONCMS_IMPORT_TEST_SOURCE') ?:
          $root . '/public/api/' . $helper)
          : $root . '/public/api/' . $helper;
      copy($source, $fixture . '/api/' . $helper);
    }
    mkdir($fixture . '/api/activity', 0700);
    copy($root . '/public/api/activity/schema.php', $fixture . '/api/activity/schema.php');
    file_put_contents(
      $fixture . '/security.php',
      <<<'PHP'
      <?php
      define('VONCMS_CORE_LOADED', true);
      $_SERVER['REQUEST_METHOD'] = 'POST';
      $_SERVER['HTTP_HOST'] = 'backup-qa.invalid';
      function sendApiHeaders($methods) {}
      class SessionManager {
        public static function requireValidSession(): void {}
        public static function requirePrimaryAdmin(): void {}
      }
      class CSRFProtection { public static function requireToken(): void {} }
      class ResponseHelper {
        public static function sendError($error, $status = 500): never {
          echo json_encode(['success' => false, 'error' => $error instanceof Throwable ? $error->getMessage() : $error]);
          exit;
        }
      }
      PHP
      ,
    );
    file_put_contents(
      $fixture . '/von_config.php',
      <<<'PHP'
      <?php
      $attribute = defined('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')
        ? constant('Pdo\Mysql::ATTR_USE_BUFFERED_QUERY')
        : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');
      class BackupFixturePDO extends PDO {
        public array $streamModes = [];
        public function query(string $query, ?int $fetchMode = null, mixed ...$args): PDOStatement|false {
          global $attribute;
          if (str_starts_with($query, 'SELECT `') || str_starts_with($query, 'SELECT * FROM ')) $this->streamModes[] = (bool) $this->getAttribute($attribute);
          if (getenv('VONCMS_BACKUP_SCENARIO') === 'count-failure' && str_starts_with($query, 'SELECT COUNT(*) FROM ')) throw new RuntimeException('Controlled count failure');
          return parent::query($query, $fetchMode, ...$args);
        }
        public function prepare(string $query, array $options = []): PDOStatement|false {
          if (getenv('VONCMS_BACKUP_SCENARIO') === 'metadata-failure' && str_contains($query, 'information_schema.COLUMNS')) throw new RuntimeException('Controlled metadata failure');
          return parent::prepare($query, $options);
        }
        public function quote(string $string, int $type = PDO::PARAM_STR): string|false {
          if (getenv('VONCMS_BACKUP_SCENARIO') === 'row-failure' && str_contains($string, 'QA_ROW_FAIL_MARKER')) throw new RuntimeException('Controlled row failure');
          return parent::quote($string, $type);
        }
      }
      $pdo = new BackupFixturePDO(getenv('VONCMS_BACKUP_FIXTURE_DSN'), getenv('VONCMS_TEST_MYSQL_USER') ?: 'root', getenv('VONCMS_TEST_MYSQL_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
      register_shutdown_function(static function () use ($pdo, $attribute): void {
        $state = ['buffered' => (bool) $pdo->getAttribute($attribute), 'streamModes' => $pdo->streamModes];
        try { $state['reusable'] = $pdo->query('SELECT 1')->fetchAll(PDO::FETCH_COLUMN) === [1]; }
        catch (Throwable $error) { $state['reusable'] = false; }
        file_put_contents(getenv('VONCMS_BACKUP_STATE'), json_encode($state, JSON_THROW_ON_ERROR));
      });
      PHP
      ,
    );
    chmod($fixture . '/von_config.php', 0600);
    foreach (['success', 'count-failure', 'row-failure', 'metadata-failure'] as $scenario) {
      $statePath = $fixture . '/state-' . $scenario . '.json';
      $process = proc_open(
        [PHP_BINARY, $fixture . '/api/backup_db.php'],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        array_merge(getenv(), [
          'VONCMS_BACKUP_FIXTURE_DSN' => $fixtureDsn,
          'VONCMS_BACKUP_SCENARIO' => $scenario,
          'VONCMS_BACKUP_STATE' => $statePath,
        ]),
      );
      $output = stream_get_contents($pipes[1]);
      $stderr = stream_get_contents($pipes[2]);
      fclose($pipes[1]);
      fclose($pipes[2]);
      check(proc_close($process) === 0 && $stderr === '', 'Backup worker failed: ' . $stderr);
      $state = json_decode(file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR);
      if ($scenario === 'success') {
        check(
          str_starts_with($output, "-- VonCMS Database Backup\n"),
          'Backup generation failed: ' . substr($output, 0, 400),
        );
        check(str_ends_with($output, "-- End of backup\n"), 'Incomplete SQL download');
        check(strlen($output) > 5242880, 'Fixture did not exercise disk-spilled temporary output');
        check(
          count($state['streamModes']) === 5 && !in_array(true, $state['streamModes'], true),
          'Backup stopped streaming table data',
        );
        $restore = new PDO(
          str_replace(';charset=', ";dbname=$restoreSchema;charset=", $serverDsn),
          getenv('VONCMS_TEST_MYSQL_USER') ?: 'root',
          getenv('VONCMS_TEST_MYSQL_PASSWORD') ?: '',
          [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $restore->exec($output);
        check(
          $restore->query('SELECT * FROM items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) ===
            $before,
          'SQL round-trip changed Unicode, quotes, zero, null or row bytes',
        );
        check(
          (int) $restore->query('SELECT COUNT(*) FROM empty_items')->fetchColumn() === 0,
          'Empty table definition missing',
        );
        check(
          $restore->query('SELECT setting_value FROM settings')->fetchColumn() === 'Backup QA',
          'Settings table missing from backup',
        );
        check(
          $restore->query('SELECT * FROM posts')->fetchAll(PDO::FETCH_ASSOC) === $nativeBefore,
          'Generated columns or original timestamps changed',
        );
        check(
          $restore->query('SELECT created_at FROM users')->fetchColumn() === '2001-02-03 04:05:06',
          'DEFAULT_GENERATED ordinary column was lost',
        );
        file_put_contents($fixture . '/restore.sql', $output);
        file_put_contents(
          $fixture . '/restore-worker.php',
          <<<'PHP'
          <?php
          $_POST['confirm_destructive_import'] = 'yes';
          $sql = getenv('VONCMS_RESTORE_SQL');
          $_FILES['sqlfile'] = ['name' => 'qa.sql', 'tmp_name' => $sql, 'size' => filesize($sql), 'error' => UPLOAD_ERR_OK];
          register_shutdown_function(static function():void {
            global $pdo;
            try {
              $expression=voncms_publication_expression_sql($pdo,'posts');
              file_put_contents(__DIR__.'/publication-state.json',json_encode(['published'=>$pdo->query('SELECT '.$expression.' FROM posts LIMIT 1')->fetchColumn()]));
            } catch (Throwable $error) {}
          });
          require __DIR__ . '/api/import_db.php';
          PHP
          ,
        );
        $restoreDsn = str_replace(';charset=', ";dbname=$restoreSchema;charset=", $serverDsn);
        $runImport = static function (string $sql, string $scenario = 'success') use (
          $fixture,
          $restoreDsn,
        ): array {
          $process = proc_open(
            [PHP_BINARY, $fixture . '/restore-worker.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_merge(getenv(), [
              'VONCMS_BACKUP_FIXTURE_DSN' => $restoreDsn,
              'VONCMS_BACKUP_STATE' => $fixture . '/restore-state.json',
              'VONCMS_BACKUP_SCENARIO' => $scenario,
              'VONCMS_RESTORE_SQL' => $sql,
            ]),
          );
          $output = stream_get_contents($pipes[1]);
          $stderr = stream_get_contents($pipes[2]);
          fclose($pipes[1]);
          fclose($pipes[2]);
          check(proc_close($process) === 0 && $stderr === '', 'Import worker failed: ' . $stderr);
          return json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        };
        $response = $runImport($fixture . '/restore.sql');
        check(
          ($response['success'] ?? false) === true,
          'Actual restore rejected fresh backup: ' . json_encode($response),
        );
        check(
          ($response['repairRequired'] ?? true) === false,
          'Restored publication columns still require Repair',
        );
        $publicationState = json_decode(
          file_get_contents($fixture . '/publication-state.json'),
          true,
          512,
          JSON_THROW_ON_ERROR,
        );
        check(
          ($publicationState['published'] ?? '') === '2002-03-04 05:06:07',
          'Public publication expression fell back to creation after import',
        );
        $capabilities = json_decode(
          file_get_contents($fixture . '/data/schema-capabilities.json'),
          true,
          512,
          JSON_THROW_ON_ERROR,
        );
        check(
          ($capabilities['published_at']['posts'] ?? false) === true &&
            ($capabilities['published_at']['pages'] ?? false) === true,
          'Import did not restore publication capabilities',
        );
        check(
          $restore->query('SELECT * FROM posts')->fetchAll(PDO::FETCH_ASSOC) === $nativeBefore,
          'Actual importer changed native post rows',
        );
        $safetyFiles = glob($fixture . '/data/backups/pre_import_*.sql');
        check(count($safetyFiles) === 1, 'Safety backup missing');
        $response = $runImport($safetyFiles[0]);
        check(
          ($response['success'] ?? false) === true &&
            $restore->query('SELECT * FROM posts')->fetchAll(PDO::FETCH_ASSOC) === $nativeBefore,
          'Safety backup was not restorable',
        );
        $safetyCount = count(glob($fixture . '/data/backups/pre_import_*.sql'));
        $response = $runImport($fixture . '/restore.sql', 'metadata-failure');
        check(
          ($response['success'] ?? null) === false &&
            str_contains($response['error'] ?? '', 'Controlled metadata failure'),
          'Safety backup ignored metadata failure',
        );
        check(
          $restore->query('SELECT * FROM posts')->fetchAll(PDO::FETCH_ASSOC) === $nativeBefore &&
            count(glob($fixture . '/data/backups/pre_import_*.sql')) === $safetyCount,
          'Failed safety backup changed rows or retained a partial SQL file',
        );
        file_put_contents(
          $fixture . '/legacy.sql',
          'DROP TABLE IF EXISTS posts; CREATE TABLE posts (id INT, generated_value INT GENERATED ALWAYS AS (0) VIRTUAL); INSERT INTO posts(id, generated_value) VALUES (1, 0);',
        );
        $response = $runImport($fixture . '/legacy.sql');
        check(
          ($response['success'] ?? null) === false &&
            str_contains($response['error'] ?? '', 'generated column'),
          'Unsafe legacy backup was accepted',
        );
        check(
          $restore->query('SELECT * FROM posts')->fetchAll(PDO::FETCH_ASSOC) === $nativeBefore,
          'Legacy rejection happened after destructive DDL',
        );
      } else {
        $error = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        check(
          ($error['success'] ?? null) === false &&
            str_contains(
              $error['error'] ?? '',
              match ($scenario) {
                'count-failure' => 'Controlled count failure',
                'metadata-failure' => 'Controlled metadata failure',
                default => 'Controlled row failure',
              },
            ),
          'Wrong controlled failure: ' . substr($output, 0, 400),
        );
        check(
          !str_contains($output, '-- VonCMS Database Backup'),
          'Failed backup leaked partial SQL as a download',
        );
      }
      check(
        $state['buffered'] === true && $state['reusable'] === true,
        'Backup did not release its cursor and restore the connection after ' . $scenario,
      );
      check(
        $db->query('SELECT * FROM items ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $before,
        'Backup changed its source rows',
      );
    }
    echo 'PASS MySQL backup controller: ' .
      $checks .
      ' checks; complete SQL round-trip and failure cleanup, fixture auth/CSRF only. MySQL ' .
      $server->getAttribute(PDO::ATTR_SERVER_VERSION) .
      PHP_EOL;
  } finally {
    $insert = $restore = $db = null;
    foreach (array_reverse($ownedSchemas) as $name) {
      if (!preg_match('/^voncms_backup_qa_[a-f0-9]{12}(?:_restore)?$/', $name)) {
        throw new RuntimeException('Unsafe schema cleanup');
      }
      $server->exec("DROP DATABASE IF EXISTS `$name`");
    }
    if (is_dir($fixture)) {
      if (
        dirname(str_replace('\\', '/', $fixture)) !== str_replace('\\', '/', sys_get_temp_dir()) ||
        !str_starts_with(basename($fixture), 'voncms-backup-qa-')
      ) {
        throw new RuntimeException('Unsafe fixture cleanup');
      }
      $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
      );
      foreach ($entries as $entry) {
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
      }
      rmdir($fixture);
    }
  }
  exit();
}

class ResponseHelper
{
  public static function sendError(mixed $error, int $status = 500): never
  {
    throw new RuntimeException(
      $error instanceof Throwable ? $error->getMessage() : (string) $error,
      $status,
    );
  }
  public static function scrubAvatarUrl($value): string
  {
    return '';
  }
}
class SessionManager
{
  public static function isStaff(): bool
  {
    return false;
  }
}
function rejects(callable $test, int $status): void
{
  try {
    $test();
  } catch (RuntimeException $error) {
    check($error->getCode() === $status, 'Wrong rejection: ' . $error->getMessage());
    return;
  }
  throw new RuntimeException('Expected rejection ' . $status);
}
require $root . '/public/seo_schema_helper.php';
eval(declaration($root . '/public/security.php', 'class SecurityHelper'));
eval(
  declaration(
    $root . '/public/public_render_helper.php',
    'function voncms_mask_settings_projection(',
  )
);
eval(
  declaration(
    $root . '/public/api/save_settings.php',
    'function voncms_preserve_theme_placeholders(',
  )
);
$originalTheme = [
  'corporatePro' => [
    'contactEmail' => 'public@example.invalid',
    'showAuthor' => false,
    'customApiKey' => 'PRIVATE',
    'heroTitle' => 'Original',
  ],
];
$projection = ['theme' => $originalTheme, 'smtpPass' => 'PRIVATE_SMTP'];
voncms_mask_settings_projection($projection);
check(
  $projection['theme']['corporatePro']['contactEmail'] === 'public@example.invalid',
  'Public theme email was masked as a credential',
);
check(
  $projection['smtpPass'] === '******** (PROTECTED)' &&
    $projection['theme']['corporatePro']['customApiKey'] === '******** (PROTECTED)',
  'Theme exception disclosed unrelated credentials',
);
$projection['theme']['corporatePro']['heroTitle'] = 'Edited heading';
$savedTheme = voncms_preserve_theme_placeholders($projection['theme'], $originalTheme);
check(
  $savedTheme['corporatePro']['showAuthor'] === false &&
    $savedTheme['corporatePro']['customApiKey'] === 'PRIVATE' &&
    $savedTheme['corporatePro']['contactEmail'] === 'public@example.invalid' &&
    $savedTheme['corporatePro']['heroTitle'] === 'Edited heading',
  'Theme draft save persisted protected placeholders or discarded edits',
);
$placeholderRejected = false;
try {
  voncms_preserve_theme_placeholders(['unknown' => '******** (PROTECTED)'], []);
} catch (InvalidArgumentException $error) {
  $placeholderRejected = true;
}
check($placeholderRejected, 'New protected placeholder was silently stored');
eval(
  str_replace(
    'class ResponseHelper',
    'class ActualResponseHelper',
    declaration($root . '/public/core/ResponseHelper.php', 'class ResponseHelper'),
  )
);
$commentPayloadMethod = new ReflectionMethod('ActualResponseHelper', 'shapeCommentPayload');
$shapeCommentPayload = $commentPayloadMethod->getClosure();
if ($shapeCommentPayload === null) {
  throw new RuntimeException('Actual comment payload helper is unavailable');
}
eval(
  declaration(
    $root . '/public/api/save_user.php',
    'function voncms_validate_managed_user_identity(',
  )
);
require_once $root . '/public/api/username_policy_helper.php';

$body =
  '<p>Syarat kelayakan: jika x&lt;y maka keputusan adalah benar dan ayat seterusnya cukup panjang untuk ringkasan.</p>';
$expected =
  'Syarat kelayakan: jika x<y maka keputusan adalah benar dan ayat seterusnya cukup panjang untuk ringkasan.';
foreach (['save_post.php', 'save_page.php'] as $file) {
  $input = ['excerpt' => ''];
  $excerpt = '';
  $rawContent = $body;
  $source = file_get_contents($root . '/public/api/' . $file);
  eval(
    between(
      $source,
      '// Auto-generate excerpt from content if not provided',
      $file === 'save_post.php' ? '$db = null;' : '$contentSlugLock = null;',
    )
  );
  $text = $file === 'save_post.php' ? $excerpt : $input['excerpt'];
  check($text === $expected, 'Automatic excerpt changed');
  check(
    voncms_clean_seo_description(voncms_pick_seo_description(['excerpt' => $text])) === $expected,
    'Meta lost comparison',
  );
  check(
    voncms_pick_listing_schema_description(['excerpt' => $text]) === $expected,
    'Listing lost comparison',
  );
  check(voncms_extract_plaintext_for_noscript($text) === $expected, 'Noscript lost comparison');
}
check(
  voncms_clean_seo_description('<script>hidden</script><p>Visible &amp; safe.</p>') ===
    'Visible & safe.',
  'Hidden markup regression',
);
check(voncms_clean_seo_description('x<y and a<b') === 'x<y and a<b', 'Multiple comparisons lost');
check(voncms_clean_seo_description('x<y and y>z') === 'x<y and y>z', 'Closing comparison lost');
check(
  voncms_clean_seo_description('<p class="example">Visible</p><video controls>Video</video>') ===
    'Visible Video',
  'Ordinary attribute markup lost block text spacing',
);

foreach ([str_repeat('a', 69) . 'A1!', str_repeat('界', 23) . 'A1!'] as $password) {
  check(
    SecurityHelper::requireNewPasswordLength($password) === $password,
    'Password validation changed bytes',
  );
  check(strlen($password) === 72, 'Boundary password fixture');
  rejects(fn() => SecurityHelper::requireNewPasswordLength($password . 'x'), 400);
}
rejects(fn() => SecurityHelper::requireNewPasswordLength("Valid1!\0bad"), 400);
foreach (
  [
    'register.php' => '$password',
    'reset_password.php' => '$newPassword',
    'update_profile.php' => '$newPasswordValue',
    'install.php' => '$adminPass',
    'save_user.php' => '$passwordValue',
  ]
  as $file => $value
) {
  check(
    str_contains(
      file_get_contents($root . '/public/api/' . $file),
      'SecurityHelper::requireNewPasswordLength(' . $value . ')',
    ),
    'Unprotected credential writer: ' . $file,
  );
  check(
    str_contains(file_get_contents($root . '/public/api/' . $file), 'PASSWORD_BCRYPT') &&
      !str_contains(file_get_contents($root . '/public/api/' . $file), 'PASSWORD_DEFAULT'),
    'Credential writer algorithm disagrees with the shared 72-byte policy: ' . $file,
  );
}
check(
  str_contains(file_get_contents($root . '/public/api/login.php'), 'strlen($password) > 4096'),
  'Legacy login compatibility changed',
);
$usernameFixture = new PDO('sqlite::memory:');
$usernameFixture->exec(
  'CREATE TABLE settings (setting_group TEXT, setting_key TEXT, setting_value TEXT)',
);
voncms_validate_managed_user_identity($usernameFixture, [
  'username' => 'valid_qa',
  'email' => 'qa@example.invalid',
]);
rejects(
  fn() => voncms_validate_managed_user_identity($usernameFixture, [
    'username' => 'bad space',
    'email' => 'qa@example.invalid',
  ]),
  400,
);
rejects(
  fn() => voncms_validate_managed_user_identity($usernameFixture, [
    'username' => 'valid_qa',
    'email' => 'not-an-email',
  ]),
  400,
);
$legacy = ['username' => 'legacy.name', 'email' => 'legacy-value'];
voncms_validate_managed_user_identity($usernameFixture, $legacy, $legacy);
check(true, 'Unchanged legacy identity remains editable');
foreach ([[false, false], [true, false], [true, true]] as [$staff, $primary]) {
  $text = $shapeCommentPayload(
    [
      'username' => 'Tom &amp; Jerry&#039;s',
      'content' => '&lt;img src=x onerror=alert(1)&gt; &amp;amp;',
    ],
    $staff,
    $primary,
  );
  check($text['username'] === "Tom & Jerry's", 'Username entities still visible');
  check(
    $text['content'] === '<img src=x onerror=alert(1)> &amp;',
    'Must decode exactly one layer for text rendering',
  );
}

check(
  voncms_clean_seo_description('<!-- hidden --><p>Visible</p>') === 'Visible',
  'HTML comment leaked into description',
);
$uploadSource = file_get_contents($root . '/public/api/upload_file.php');
if (!function_exists('voncms_get_responsive_widths')) {
  function voncms_get_responsive_widths($width): array
  {
    return [];
  }
}
$mediaSettings = [];
eval(between($uploadSource, '  $mediaSettings = [', '  // CDN URL'));
check(
  isset($mediaSettings['enabled']) && is_bool($mediaSettings['enabled']),
  'Missing upload defaults',
);
$defaultEnabled = $mediaSettings['enabled'];
$enabledAssignment = between(
  $uploadSource,
  "      \$enabled =",
  "      \$mediaSettings['maxWidth']",
);
foreach (
  [
    [null, false],
    [[], false],
    [['enabled' => false], false],
    [['enabled' => true], true],
    [['enabled' => 'false'], false],
  ]
  as [$opt, $expectedEnabled]
) {
  $mediaSettings = ['enabled' => $defaultEnabled];
  if ($opt !== null) {
    eval($enabledAssignment);
  }
  check(
    $mediaSettings['enabled'] === $expectedEnabled,
    'Optimization fallback changed explicit ON/OFF',
  );
}

$mysql = in_array('--mysql', $argv, true);
if ($mysql) {
  $pdo = new PDO('mysql:host=127.0.0.1;port=33079;charset=utf8mb4', 'root', '', [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  ]);
  $pdo->exec('CREATE DATABASE IF NOT EXISTS voncms_patch_fixture');
  $pdo->exec('USE voncms_patch_fixture');
  check(
    $pdo->query('SELECT DATABASE()')->fetchColumn() === 'voncms_patch_fixture',
    'QA schema boundary',
  );
  $pdo->exec("SET SESSION sql_mode = 'STRICT_TRANS_TABLES'");
} else {
  require_once __DIR__ . '/sqlite-compat.php';
  $pdo = new VonCmsFixtureSqlitePDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  ]);
  $pdo->createFunction('NOW', fn() => date('Y-m-d H:i:s'));
}
$pdo->exec('CREATE TABLE IF NOT EXISTS settings(setting_key VARCHAR(100), setting_value TEXT)');
$pdo->exec(
  'CREATE TABLE IF NOT EXISTS posts(id INT PRIMARY KEY, status VARCHAR(20), scheduled_at DATETIME NULL)',
);
$pdo->exec('DELETE FROM posts');
$pdo->exec("INSERT INTO posts VALUES(1,'published',NULL)");
$idColumn = $mysql ? 'INT AUTO_INCREMENT PRIMARY KEY' : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$pdo->exec(
  "CREATE TABLE IF NOT EXISTS comments(id $idColumn, post_id INT, user_id INT, parent_id INT, user_name VARCHAR(100) CHECK (length(user_name)<=100), user_avatar TEXT, content TEXT, likes INT, status VARCHAR(20), created_at DATETIME)",
);
$pdo->exec(
  'CREATE TABLE IF NOT EXISTS security_logs(event_type VARCHAR(50),ip_address VARCHAR(45),user_agent TEXT,endpoint TEXT,severity VARCHAR(20),details TEXT,blocked INT)',
);
$commentSource = str_replace(
  "\r\n",
  "\n",
  file_get_contents($root . '/public/api/save_comments.php'),
);
$add = between($commentSource, '    $postIdRaw =', '    echo json_encode([');
$add = str_replace('__DIR__', var_export($root . '/public/api', true), $add);
foreach (
  [
    ['ordinary', ['content' => "Tom & Jerry's comment"], null, 'approved'],
    ['short', ['content' => '<<<<<'], 400, null],
    ['escaped-name', ['username' => str_repeat("'", 100)], 400, null],
    [
      'honeypot-keyword',
      ['content' => 'this casino needs review', 'hp_field' => 'bot'],
      null,
      'spam',
    ],
    [
      'links-caps',
      ['content' => 'ALL UPPERCASE TEXT WWW.A WWW.B WWW.C WWW.D WWW.E WWW.F'],
      null,
      'spam',
    ],
    ['keyword', ['content' => 'this casino needs review'], null, 'pending'],
    ['hidden-parent', ['parentId' => 'r-9'], 404, null],
    ['approved-parent', ['parentId' => 'r-10'], null, 'approved'],
    ['other-post-parent', ['parentId' => 'r-11'], 400, null],
  ]
  as [$label, $values, $statusCode, $expectedStatus]
) {
  $pdo->exec('DELETE FROM comments');
  $pdo->exec(
    "INSERT INTO comments(id,post_id,user_name,content,status) VALUES(9,1,'QA','Hidden','pending'),(10,1,'QA','Visible','approved'),(11,2,'QA','Other post','approved')",
  );
  $input = $values + ['postId' => '1', 'username' => 'QA', 'content' => 'Ordinary comment text'];
  $hasValidSession = false;
  if ($statusCode) {
    rejects(function () use ($add, $input, $pdo, $hasValidSession) {
      eval($add);
    }, $statusCode);
  } else {
    eval($add);
    $row = $pdo->query('SELECT * FROM comments ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
    check($row['status'] === $expectedStatus, 'Moderation priority: ' . $label);
    $visible = $shapeCommentPayload(['content' => $row['content']], false, false);
    check($visible['content'] === $input['content'], 'Comment text round trip: ' . $label);
  }
}
$pdo->exec('DELETE FROM comments');
$input = [
  'comments' => [
    ['postId' => '1', 'username' => 'First', 'content' => 'Valid first row'],
    ['postId' => '1', 'username' => str_repeat('x', 101), 'content' => 'Invalid second row'],
  ],
];
$action = null;
$hasValidSession = false;
$outer = substr($commentSource, strpos($commentSource, "try {\n  // Handle single comment add"));
rejects(function () use ($outer, $input, $pdo, $action, $hasValidSession) {
  eval($outer);
}, 500);
check(
  (int) $pdo->query('SELECT COUNT(*) FROM comments')->fetchColumn() === 0,
  'Bulk migration partially committed',
);

if ($mysql) {
  // This schema exists only on the dedicated QA port created for this test.
  $pdo->exec('DROP TABLE IF EXISTS users');
  $pdo->exec(
    'CREATE TABLE users(id INT PRIMARY KEY, username VARCHAR(50) UNIQUE, display_name VARCHAR(100), email VARCHAR(100) UNIQUE, password VARCHAR(255), role VARCHAR(20), avatar TEXT, bio TEXT, email_verified INT, verification_token VARCHAR(64), verification_token_expires DATETIME, reset_token VARCHAR(64), reset_token_expires DATETIME)',
  );
  $pdo->exec(
    "INSERT INTO users(id,username,email,role,email_verified) VALUES(1,'owner','owner@example.invalid','Root',1),(2,'qa_member','old@example.invalid','Member',1),(3,'other_qa','duplicate@example.invalid','Member',1)",
  );
  $managedUpdate = between(
    file_get_contents($root . '/public/api/save_user.php'),
    '    // Update existing user',
    '    // The target row is already locked',
  );
  $projection = [];
  preg_match(
    '/email_verified, (.+?) AS has_pending_verification/',
    file_get_contents($root . '/public/api/get_users.php'),
    $projection,
  );
  check(isset($projection[1]), 'Pending verification projection missing');
  $inputId = '2';
  $displayName = '';
  $requestedRole = 'member';
  $preservingExistingRoot = false;
  $isPrimaryAdminActor = true;
  $allowedNonPrimaryRoles = ['member', 'writer', 'moderator'];
  $assignableRoles = ['member' => 'Member'];
  $approveEmail = false;
  $hasNewPassword = false;
  foreach (
    [
      ['old@example.invalid', false, 1],
      ['new@example.invalid', false, 0],
      ['approved@example.invalid', true, 1],
    ]
    as [$email, $approveEmail, $verified]
  ) {
    $pdo->exec(
      "UPDATE users SET email='old@example.invalid', email_verified=1, verification_token='old-link', reset_token='old-reset' WHERE id=2",
    );
    $targetUser = $pdo->query('SELECT * FROM users WHERE id=2')->fetch(PDO::FETCH_ASSOC);
    $input = [
      'username' => 'qa_member',
      'email' => $email,
      'bio' => 'Changed bio',
      'password' => '',
    ];
    $pdo->beginTransaction();
    eval($managedUpdate);
    $pdo->commit();
    $row = $pdo->query('SELECT * FROM users WHERE id=2')->fetch(PDO::FETCH_ASSOC);
    check((int) $row['email_verified'] === $verified, 'Email verification state transition');
    check(
      (bool) $pdo->query('SELECT ' . $projection[1] . ' FROM users WHERE id=2')->fetchColumn() ===
        ($verified === 0 || $email === 'old@example.invalid'),
      'Owner approval visibility',
    );
    if ($email !== 'old@example.invalid') {
      check(
        $row['reset_token'] === null && $row['verification_token'] === null,
        'Stale account-action tokens survived email change',
      );
    }
  }
  $input['email'] = 'duplicate@example.invalid';
  $pdo->beginTransaction();
  rejects(function () use (
    $managedUpdate,
    $input,
    $inputId,
    $targetUser,
    $displayName,
    $requestedRole,
    $preservingExistingRoot,
    $isPrimaryAdminActor,
    $allowedNonPrimaryRoles,
    $assignableRoles,
    $approveEmail,
    $hasNewPassword,
    $pdo,
  ) {
    eval($managedUpdate);
  }, 400);
  check(!$pdo->inTransaction(), 'Duplicate update failed to roll back');
  $pdo->exec(
    'CREATE TABLE IF NOT EXISTS remember_tokens(id INT AUTO_INCREMENT PRIMARY KEY,user_id INT,selector VARCHAR(24),token_hash VARCHAR(64),expires_at DATETIME,last_used_at DATETIME NULL)',
  );
  eval(declaration($root . '/public/api/mail_helper.php', 'function voncms_account_token_digest('));
  eval(declaration($root . '/public/api/login.php', 'function voncms_issue_login_credentials('));
  $clockPasswordHash = password_hash('FixtureClockPass9!', PASSWORD_BCRYPT, ['cost' => 4]);
  $seedPassword = $pdo->prepare('UPDATE users SET password = ? WHERE id = 1');
  $seedPassword->execute([$clockPasswordHash]);
  $user = ['id' => 1];
  foreach (
    [['UTC', '+00:00'], ['Asia/Kuala_Lumpur', '+00:00'], ['UTC', '+08:00']]
    as [$phpZone, $sqlZone]
  ) {
    date_default_timezone_set($phpZone);
    $pdo->exec("SET SESSION time_zone = '$sqlZone'");
    eval(
      between(
        file_get_contents($root . '/public/api/reset_password.php'),
        '    $token = bin2hex(random_bytes(32));',
        '    $resetUrl =',
      )
    );
    $remaining = (int) $pdo
      ->query('SELECT TIMESTAMPDIFF(SECOND,NOW(),reset_token_expires) FROM users WHERE id=1')
      ->fetchColumn();
    check(abs($remaining - 3600) < 3, 'Reset expiry depends on PHP timezone');
    $pdo->exec('DELETE FROM remember_tokens');
    $remember = voncms_issue_login_credentials($pdo, $user, $clockPasswordHash, true);
    check(
      is_array($remember) && isset($remember['selector'], $remember['validator']),
      'Current credential issuer did not return remember credentials',
    );
    $rememberTokenHash = hash('sha256', $remember['validator']);
    check(preg_match('/^[a-f0-9]{64}$/', $rememberTokenHash) === 1, 'Missing remember token hash');
    $issuedToken = $pdo->prepare(
      'SELECT id, token_hash FROM remember_tokens WHERE selector = ? AND user_id = ?',
    );
    $issuedToken->execute([$remember['selector'], $user['id']]);
    $rememberRow = $issuedToken->fetch(PDO::FETCH_ASSOC);
    check(
      is_array($rememberRow) && hash_equals($rememberTokenHash, $rememberRow['token_hash']),
      'Issued validator does not match the stored remember token',
    );
    $remaining = (int) $pdo
      ->query('SELECT TIMESTAMPDIFF(SECOND,NOW(),expires_at) FROM remember_tokens')
      ->fetchColumn();
    check(abs($remaining - 2592000) < 3, 'Remember creation expiry mismatch');
    $rememberUser = [
      'remember_token_id' => $rememberRow['id'],
      'token_hash' => $rememberTokenHash,
    ];
    eval(
      between(
        file_get_contents($root . '/public/api/check_auth.php'),
        '          $nextValidator = bin2hex(random_bytes(32));',
        '          if ($rotateStmt->rowCount()',
      )
    );
    $remaining = (int) $pdo
      ->query('SELECT TIMESTAMPDIFF(SECOND,NOW(),expires_at) FROM remember_tokens')
      ->fetchColumn();
    check(abs($remaining - 2592000) < 3, 'Remember rotation expiry mismatch');
  }
}
echo 'PASS Maintenance Boundaries: ' .
  $checks .
  ' checks (' .
  ($mysql ? 'MySQL 8 runtime' : 'SQLite fixture; MySQL expiry excluded') .
  ").\n";
