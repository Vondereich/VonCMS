<?php
/** Older defects found by the 1.28.12 full-file audit. No database server or site files are used. */
define('VONCMS_CORE_LOADED', true);
function is_https(): bool
{
  return false;
}
define('VONCMS_WP_IMPORT_CONTEXT', true);
[, $public] = $argv;
$_SERVER['SCRIPT_FILENAME'] = $public . '/index.php';
$_SERVER['PHP_SELF'] = '/qa.php';
require $public . '/core/DataBoundary.php';
require $public . '/core/ResponseHelper.php';
require $public . '/api/content_slug_helper.php';
require $public . '/api/contact_honeypot_helper.php';
require $public . '/api/tools/wp_content_helper.php';
require $public . '/media_variants.php';
require $public . '/seo_response_helper.php';

$checks = 0;
$failures = [];
$same = static function (mixed $expected, mixed $actual, string $label) use (
  &$checks,
  &$failures,
): void {
  $checks++;
  if ($expected !== $actual) {
    $failures[] =
      $label .
      ': ' .
      json_encode([$expected, $actual], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
  }
};
$call = static fn(string $function, mixed ...$arguments): mixed => function_exists($function)
  ? $function(...$arguments)
  : "missing $function()";

// Database restore: a value that ends with an escaped quote must not swallow the next statement.
$importSource = (string) file_get_contents($public . '/api/import_db.php');
foreach (['isSqlQuoteEscaped', 'iterateSqlStatementsFromFile'] as $name) {
  if (!preg_match('/^function ' . $name . '\(.*?^}/ms', $importSource, $match)) {
    fwrite(STDERR, "Could not read $name()");
    exit(1);
  }
  eval($match[0]);
}
$dump = tempnam(sys_get_temp_dir(), 'voncms-debt-');
foreach (
  [
    "'Dia kata \\'tak tahu\\''",
    "'\\''",
    "'\\'\\''",
    "'it''s'",
    "''''",
    "''",
    "'path\\\\'",
    "'C:\\\\''s'",
    "\"say \\\"hi\\\"\"",
    "\"a\"\"b\"",
    "'semi; colon\\''",
    "'baris\\'\nkedua\\''",
  ]
  as $value
) {
  $statements = ["INSERT INTO `t` VALUES ($value, 'x')", "INSERT INTO `t` VALUES ('next')"];
  file_put_contents($dump, implode(";\n", $statements) . ";\n");
  $same(
    $statements,
    array_map(
      static fn(string $sql): string => rtrim(trim($sql), ';'),
      iterator_to_array(iterateSqlStatementsFromFile($dump), false),
    ),
    'Restore splits ' . $value,
  );
}
unlink($dump);

// WordPress addresses: percent-encoded and non-Latin names follow the editor's slug rules.
foreach (
  [
    ['t%c3%bcrk%c3%a7e-ba%c5%9fl%c4%b1k', 'turkce-baslik'],
    ['Türkçe Başlık', 'turkce-baslik'],
    ['%ce%b5%ce%bb%ce%bb%ce%b7%ce%bd%ce%b9%ce%ba%ce%ac', 'ellinika'],
    ['Hello World_2', 'hello-world-2'],
    ['hello-world', 'hello-world'],
    ['100% sah', '100-sah'],
    ['bad-%ff-bytes', 'bad-ff-bytes'],
  ]
  as [$input, $expected]
) {
  $same($expected, trim(sanitize_title($input), '-'), 'WordPress slug ' . $input);
}
$same('2024-05-01 10:00:00', $call('voncms_wp_import_date', '2024-05-01 10:00:00'), 'WP date');
foreach (['0000-00-00 00:00:00', '', 'not a date'] as $input) {
  $date = $call('voncms_wp_import_date', $input);
  $same(true, is_string($date) && str_starts_with($date, date('Y-m-d')), 'WP undated ' . $input);
}
$same(
  '/uploads/a.jpg',
  $call(
    'voncms_wp_first_content_image',
    '<p><img class="x" data-src="lazy.jpg" src="/uploads/a.jpg"><img src="/uploads/b.jpg"></p><iframe src="https://v.test/1"></iframe>',
  ),
  'First WordPress image',
);

// Untracked-file cleanup: every linked upload counts, whatever its type or URL encoding.
// Names may hold spaces and quotes, so more than the real names can come back, never less.
$linked = $call(
  'voncms_collect_upload_references',
  '<a href="/uploads/2026/doc.pdf">d</a> <video src="https://s.test/uploads/2026/clip.webm?v=1.2"></video><img src="/uploads/2026/a%20b.jpg"><img src="/uploads/2026/Ali\'s photo.jpg"><img srcset="/uploads/2026/p.avif 480w, /uploads/2026/x.JPG 768w"> /uploads/../secret.txt',
);
$linked = is_array($linked) ? $linked : [];
$same(
  [],
  array_diff(
    [
      '2026/a b.jpg',
      '2026/a%20b.jpg',
      "2026/Ali's photo.jpg",
      '2026/clip.webm',
      '2026/doc.pdf',
      '2026/p.avif',
      '2026/x.JPG',
    ],
    $linked,
  ),
  'Upload references',
);
$same([], preg_grep('/secret/', $linked), 'Upload references outside uploads');
// Thousands of posts can carry long srcset lists, so addresses must not run into each other.
$srcset = $call(
  'voncms_collect_upload_references',
  '<img srcset="/uploads/a b_480w.jpg 480w, https://s.test/uploads/a b_768w.jpg 768w, //s.test/uploads/a b.jpg 1200w">',
);
$srcset = is_array($srcset) ? $srcset : [];
sort($srcset);
$same(['a b.jpg', 'a b_480w.jpg', 'a b_768w.jpg'], $srcset, 'Upload references in a srcset');

$adjacent = $call(
  'voncms_collect_upload_references',
  'background:url(/uploads/a.png),url(/uploads/b.png) /uploads/2026/uploads/c.png',
);
$same(
  [],
  array_diff(['a.png', 'b.png', '2026/uploads/c.png'], is_array($adjacent) ? $adjacent : []),
  'Adjacent upload references',
);
$minified = $call(
  'voncms_collect_upload_references',
  '.hero{background:url(/uploads/2025/hero.jpg);opacity:0.55}.b{background:url(/uploads/my.photo.png);margin:1.25em}',
);
$same(
  [],
  array_diff(['2025/hero.jpg', 'my.photo.png'], is_array($minified) ? $minified : []),
  'Upload references before a decimal value',
);

// The feed applies both helpers to what it reads, and user search takes % and _ literally.
$span = static function (string $file, string $start, string $end) use ($public): string {
  $source = str_replace("\r\n", "\n", (string) file_get_contents($public . $file));
  $from = strpos($source, $start);
  $to = $from === false ? false : strpos($source, $end, $from);
  return $from === false || $to === false ? '' : substr($source, $from, $to - $from);
};
$readFeed = static function (string $code): array {
  $_GET['category'] = ' Food & Drink ';
  $posts = [['title' => "Tom\x07", 'content' => "a\x0Bb", 'category' => 'Food & Drink']];
  $category = null;
  eval($code);
  unset($_GET['category']);
  return [$category, $posts];
};
$same(
  ['Food & Drink', [['title' => 'Tom', 'content' => 'ab', 'category' => 'Food & Drink']]],
  $readFeed(
    $span('/rss.php', '$category = ', '$offsetValue') .
      $span('/rss.php', 'foreach ($posts as &$feedPost)', '// Generate RSS'),
  ),
  'RSS category and text',
);
$userSearch = static function (string $search) use ($span): array {
  $hasDisplayNameColumn = true;
  $where = '';
  $searchBindings = [];
  eval($span('/api/get_users.php', "if (\$search !== '') {", '$countStmt'));
  $users = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $users->exec('CREATE TABLE users (username TEXT, display_name TEXT, email TEXT, role TEXT)');
  $users->exec("INSERT INTO users VALUES ('a_b','','x','Member'),('acb','50% off','y','Member')");
  // SQLite reads a backslash in a string literally; MySQL needs it doubled.
  $read = $users->prepare('SELECT username FROM users' . str_replace('\\\\', '\\', $where));
  $read->execute($searchBindings);
  return $read->fetchAll(PDO::FETCH_COLUMN);
};
$same(
  [['a_b'], ['acb'], ['a_b', 'acb']],
  array_map($userSearch, ['a_b', '%', 'member']),
  'User search',
);

// A host can turn set_time_limit() off, and calling it then ends the request. The updater is locked.
$unguarded = [];
$apiFiles = new RecursiveIteratorIterator(
  new RecursiveDirectoryIterator($public . '/api', FilesystemIterator::SKIP_DOTS),
);
foreach ($apiFiles as $apiFile) {
  $source = $apiFile->getExtension() === 'php' ? (string) file_get_contents($apiFile) : '';
  $guards = substr_count($source, "function_exists('set_time_limit')");
  if (
    substr_count($source, 'set_time_limit(') > $guards &&
    $apiFile->getFilename() !== 'updater.php'
  ) {
    $unguarded[] = $apiFile->getFilename();
  }
}
$same([], $unguarded, 'Unguarded time limits');

$long = '.a{background:url(/uploads/first.jpg)}' . str_repeat('.b{margin:1.25em;color:red}', 4000);
$longReferences = $call(
  'voncms_collect_upload_references',
  $long . 'url(/uploads/last.jpg);x:0.55',
);
$same(
  [],
  array_diff(['first.jpg', 'last.jpg'], is_array($longReferences) ? $longReferences : []),
  'Upload references in long minified CSS',
);

// RSS: control characters are not legal XML, and category names may hold any printable text.
$same("Tom & 'J'", $call('voncms_xml_clean_text', "Tom\x07 & 'J'\x0B"), 'XML control characters');
$same("a\tb\nc", $call('voncms_xml_clean_text', "a\tb\nc"), 'XML whitespace stays');
$same(
  'ok?',
  str_replace("\u{FFFD}", '?', (string) $call('voncms_xml_clean_text', "ok\xFF")),
  'XML bytes',
);
foreach (
  [
    ['Food & Drink', 'Food & Drink'],
    ["Kid's / Family", "Kid's / Family"],
    [' Sukan ', 'Sukan'],
    ['', null],
    [['x'], null],
    ["a\x00b", null],
    [str_repeat('x', 101), null],
  ]
  as [$input, $expected]
) {
  $same($expected, $call('voncms_rss_category', $input), 'RSS category ' . json_encode($input));
}

// Contact form text is stored encoded, so every reader decodes it exactly once.
$typed = "Tom's & Co <3 \"hi\"";
$same(
  $typed,
  $call('voncms_contact_stored_text', htmlspecialchars($typed, ENT_QUOTES, 'UTF-8')),
  'Contact text round trip',
);
foreach (
  ['get_forms.php' => 4, 'get_form.php' => 4, '../submit_contact.php' => 3]
  as $file => $count
) {
  $source = (string) file_get_contents($public . '/api/contact/' . $file);
  $same(
    true,
    substr_count($source, 'voncms_contact_stored_text(') >= $count,
    basename($file) . ' decodes stored contact text',
  );
}
$pick = static fn(array $rows): mixed => $call('voncms_contact_site_email', $rows);
$same(
  'news@s.test',
  $pick(['smtpUser' => 'apikey', 'smtpFromEmail' => 'news@s.test']),
  'From first',
);
$same('me@s.test', $pick(['smtpUser' => 'me@s.test', 'smtpFromEmail' => '']), 'SMTP login email');
$same('', $pick(['smtpUser' => 'apikey']), 'API-key login is not an address');

// Renaming or merging a category is not an edit of every article inside it.
$categories = (string) file_get_contents($public . '/api/manage_categories.php');
$same(
  2,
  preg_match_all('/SET category = :\w+,\s+updated_at = updated_at/', $categories),
  'Category changes keep article dates',
);
$redirects = (string) file_get_contents($public . '/api/save_redirect.php');
$same(
  true,
  str_contains($redirects, 'mb_strlen($targetUrl) > 500'),
  'Redirect limit matches storage',
);

// An expired login must not hand out a token that the session check then throws away.
$sessions = sys_get_temp_dir() . '/voncms-debt-' . bin2hex(random_bytes(6));
mkdir($sessions);
$sessionRequest = static function (string $prepare, string $script) use (
  $public,
  $sessions,
): array {
  $code =
    'session_save_path(' .
    var_export($sessions, true) .
    ');session_id("qadebtsession");' .
    '$_COOKIE=[session_name()=>"qadebtsession"];$_GET=["action"=>"get_csrf_token"];' .
    '$_SERVER["REQUEST_METHOD"]="GET";$_SERVER["HTTP_USER_AGENT"]="QA Browser";$_SERVER["SCRIPT_NAME"]="/' .
    $script .
    '";' .
    $prepare .
    'require ' .
    var_export($public . '/' . $script, true) .
    ';';
  $process = proc_open(
    // PHP 8.6 rejects a made-up session id by default; this fixture depends on one.
    [PHP_BINARY, '-d', 'log_errors=0', '-d', 'session.use_strict_mode=0', '-r', $code],
    [1 => ['pipe', 'w']],
    $pipes,
  );
  $output = (string) stream_get_contents($pipes[1]);
  proc_close($process);
  return json_decode($output, true) ?? ['output' => $output];
};
foreach (['expired' => 7200, 'active' => 60] as $state => $age) {
  $first = $sessionRequest(
    'session_start();$_SESSION=["user"=>["id"=>"1","role"=>"Root"],"csrf_token"=>"' .
      str_repeat('a', 64) .
      '","ua_bind"=>hash("sha256","QA Browser"),"last_activity"=>time()-' .
      $age .
      ',"auth_started_at"=>time()-' .
      $age .
      '];session_write_close();session_id("qadebtsession");',
    'api.php',
  );
  if ($state === 'expired') {
    $check = $sessionRequest('', 'api/check_auth.php');
    $same(false, $check['authenticated'] ?? null, 'Expired login is signed out');
  }
  $second = $sessionRequest('', 'api.php');
  $same(
    [64, $first['csrf_token'] ?? null],
    [strlen((string) ($first['csrf_token'] ?? '')), $second['csrf_token'] ?? null],
    "Token after an $state login",
  );
}
array_map('unlink', glob($sessions . '/*') ?: []);
rmdir($sessions);

// One settings map serves saving, the admin reader and the guest reader.
require_once $public . '/core/SettingsStorage.php';
require_once $public . '/public_render_helper.php';
foreach (voncms_settings_mappings() as [$name, $group, $key]) {
  $value = match ($name) {
    'postsPerPage' => 12,
    'metaDescriptionLimit' => 150,
    'activePlugins', 'customPlugins', 'pluginConfig' => [],
    default => 'value',
  };
  $read = [];
  voncms_assign_setting($read, $group, $key, $value);
  $same($value, $read[$name] ?? null, "Setting $name is read under the name it was saved");
}
$read = [];
foreach (
  [
    ['ads', 'ads_config', ''],
    ['ads', 'configuration', 'old'],
    ['share', 'sharePlacement', 'top'],
    ['share', 'share_placement', 'none'],
    ['weird', 'thing', 'x'],
  ]
  as [$group, $key, $value]
) {
  voncms_assign_setting($read, $group, $key, $value);
}
$same(['ads' => '', 'sharePlacement' => 'top'], $read, 'Older setting rows keep their priority');
// Guests see exactly these rows. Extending the list is a privacy decision.
$same(
  [
    'general' => [
      'site_name',
      'site_description',
      'site_tagline',
      'site_language',
      'posts_per_page',
      'meta_description_limit',
      'maintenance_mode',
      'logo_url',
      'header_identity_mode',
      'use_logo_as_title',
      'invert_logo_in_dark_mode',
      'favicon_url',
      'og_image_url',
      'og_image_square_url',
      'discussion_enabled',
      'auto_toc_enabled',
      'registration_enabled',
      'permalink_structure',
      'domain_url',
      'time_zone',
      'date_format',
      'admin_profile',
    ],
    'share' => ['share_placement', 'sharePlacement'],
    'seo' => ['site_config'],
    'theme' => ['active_theme_id', 'customization'],
    'navigation' => ['menu_items'],
    'sidebar' => ['layout'],
    'content' => ['categories'],
    'plugins' => ['active_plugins', 'custom_plugins', 'plugin_config'],
    'footer' => ['links'],
    'ads' => ['ads_config', 'configuration'],
    'newsletter' => ['newsletter_config', 'configuration'],
    'analytics' => ['config'],
    'media' => ['optimization', 'performance'],
  ],
  voncms_public_setting_keys(),
  'Guest settings allowlist',
);

// AI Check returns the whole article, so its token allowance follows the article size. The model
// reasons for about as long on a short article, so the waiting time does not.
require_once $public . '/api/ai_provider_helper.php';
foreach (
  [[0, 32768, 120], [20000, 42768, 120], [60000, 62768, 120], [500000, 65536, 120]]
  as [$bytes, $tokens, $seconds]
) {
  $same(
    ['tokens' => $tokens, 'seconds' => $seconds],
    $call('voncms_ai_rewrite_limits', $bytes),
    "AI Check allowance for $bytes bytes",
  );
}
// A slow or busy provider is not an unreachable one, and the writer can simply try again.
foreach (['AI_TIMEOUT' => 'took too long', 'AI_PROVIDER_BUSY' => 'busy'] as $code => $words) {
  $message = $call('voncms_ai_failure_message', $code);
  $same(
    [true, true],
    [str_contains($message, $words), str_contains($message, 'try again')],
    "AI failure message for $code",
  );
}

// Scheduled articles reach IndexNow when they go live, not only when an editor presses Publish.
final class IndexNow
{
  public static array $pinged = [];
  public function __construct(private PDO $pdo) {}
  public function isEnabled(): bool
  {
    return true;
  }
  public function buildPostUrlForPost(int $id): string
  {
    $post = $this->pdo->prepare('SELECT id FROM posts WHERE id = ?');
    $post->execute([$id]);
    if ($post->fetchColumn() === false) {
      throw new RuntimeException('Post not found');
    }
    return 'https://s.test/' . $id;
  }
  public function pingBatch(array $urls): array
  {
    self::$pinged = [...self::$pinged, ...$urls];
    return ['success' => true, 'message' => ''];
  }
}
/** Runs one competing change after the due posts are read and before the first is published. */
final class SchedulerRacePdo extends PDO
{
  public string $competing = '';
  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    if ($this->competing !== '' && str_starts_with($query, 'UPDATE posts')) {
      $change = $this->competing;
      $this->competing = '';
      $this->exec($change);
    }
    return parent::prepare($query, $options);
  }
}
require $public . '/scheduler_helper.php';
if (extension_loaded('pdo_sqlite')) {
  $pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
  $pdo->exec(
    "CREATE TABLE posts (id INTEGER PRIMARY KEY, status TEXT, scheduled_at TEXT, updated_at TEXT, published_at TEXT);
     INSERT INTO posts VALUES (1,'scheduled','2020-01-01 00:00:00',NULL,NULL),(2,'scheduled','2999-01-01 00:00:00',NULL,NULL),(3,'draft',NULL,NULL,NULL)",
  );
  $same(1, voncms_publish_scheduled_posts($pdo), 'One due article');
  $same([], IndexNow::$pinged, 'The visitor is not kept waiting for IndexNow');
  $same(0, voncms_publish_scheduled_posts($pdo), 'Nothing left to publish');
  $sent = static function (string $label, array $ids) use (&$checks, &$failures): void {
    register_shutdown_function(static function () use ($label, $ids, &$checks, &$failures): void {
      $checks++;
      $expected = array_map(static fn(int $id): string => 'https://s.test/' . $id, $ids);
      if (IndexNow::$pinged !== $expected) {
        $failures[] = "IndexNow, $label: sent " . json_encode(IndexNow::$pinged);
      }
      IndexNow::$pinged = [];
    });
  };
  $sent('one due article', [1]);

  $scheduled = static function (int $count): SchedulerRacePdo {
    $pdo = new SchedulerRacePdo('sqlite::memory:', null, null, [
      PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
    $pdo->exec(
      'CREATE TABLE posts (id INTEGER PRIMARY KEY, status TEXT, scheduled_at TEXT, updated_at TEXT, published_at TEXT)',
    );
    $insert = $pdo->prepare(
      "INSERT INTO posts VALUES (?, 'scheduled', '2020-01-01 00:00:00', NULL, NULL)",
    );
    foreach (range(1, $count) as $id) {
      $insert->execute([$id]);
    }
    return $pdo;
  };
  foreach ([100, 101, 150] as $count) {
    $pdo = $scheduled($count);
    $same($count, voncms_publish_scheduled_posts($pdo), "$count due articles");
    $same(0, voncms_publish_scheduled_posts($pdo), "$count due articles, second run");
    $same(
      $count,
      (int) $pdo
        ->query(
          "SELECT COUNT(*) FROM posts WHERE status = 'published' AND updated_at = scheduled_at",
        )
        ->fetchColumn(),
      "$count due articles keep their scheduled time",
    );
    $sent("$count due articles", range(1, $count));
  }

  // Another worker or an editor may take a post first; only this run's own posts are submitted.
  foreach (['published', 'draft'] as $status) {
    $pdo = $scheduled(3);
    $pdo->competing = "UPDATE posts SET status = '$status' WHERE id = 2";
    $same(2, voncms_publish_scheduled_posts($pdo), "One article became $status first");
    $sent("one article became $status first", [1, 3]);
  }

  // Changes made before the submission starts count too, and never cost the other posts theirs.
  $pdo = $scheduled(4);
  $same(4, voncms_publish_scheduled_posts($pdo), 'Four due articles');
  $pdo->exec("DELETE FROM posts WHERE id = 1; UPDATE posts SET status = 'draft' WHERE id = 3");
  $sent('one deleted and one unpublished afterwards', [2, 4]);
}

register_shutdown_function(static function () use (&$checks, &$failures): void {
  if ($failures !== []) {
    fwrite(STDERR, implode("\n", $failures) . "\n");
    exit(1);
  }
  echo "PASS Older defects: $checks restore, WordPress, media, RSS, contact, category, redirect, session and scheduler checks.\n";
});
