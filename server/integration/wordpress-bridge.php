<?php
/** Real importer controller in disposable SQLite or explicit loopback MySQL sites. */
if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  exit('Forbidden');
}
$root = getenv('VONCMS_WP_BRIDGE_ROOT') ?: dirname(__DIR__, 2);
require_once __DIR__ . '/sqlite-compat.php';
$mysqlMode = in_array('--mysql', $argv, true);
$mysqlServer = null;
$mysqlSchema = null;
$fixture = sys_get_temp_dir() . '/voncms-wp-bridge-' . bin2hex(random_bytes(8));
mkdir($fixture . '/api/tools', 0700, true);
mkdir($fixture . '/uploads/temp', 0700, true);
mkdir($fixture . '/data', 0700, true);
mkdir($fixture . '/core', 0700, true);
file_put_contents(
  $fixture . '/core/DataBoundary.php',
  '<?php require_once ' . var_export($root . '/public/core/DataBoundary.php', true) . ';',
);
register_shutdown_function(static function () use ($fixture, &$mysqlServer, &$mysqlSchema) {
  // An open statement keeps the SQLite file locked on Windows.
  foreach ($GLOBALS as $name => $value) {
    if ($value instanceof PDOStatement) {
      $GLOBALS[$name] = null;
    }
  }
  $value = null;
  $GLOBALS['pdo'] = null;
  gc_collect_cycles();
  if ($mysqlServer instanceof PDO && $mysqlSchema !== null) {
    $mysqlServer->exec("DROP DATABASE `{$mysqlSchema}`");
  }
  $iterator = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($fixture, FilesystemIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST,
  );
  foreach ($iterator as $file) {
    $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
  }
  rmdir($fixture);
});
$checks = 0;
function bridgeCheck(bool $value, string $message): void
{
  global $checks;
  if (!$value) {
    throw new RuntimeException($message);
  }
  $checks++;
}
function bridgeRequest(string $file, int $limit = 50): array
{
  global $fixture;
  $body = json_encode(['temp_file' => $file, 'batch_index' => 0, 'limit' => $limit]);
  $process = proc_open(
    [PHP_BINARY, $fixture . '/api/tools/wp_import.php', $body],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
  );
  $output = stream_get_contents($pipes[1]);
  $error = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $status = proc_close($process);
  $decoded = json_decode($output, true);
  bridgeCheck(
    $status === 0 && is_array($decoded),
    'Importer response failed: ' . $error . ' ' . $output,
  );
  return $decoded;
}
function bridgeItem(
  string $slug,
  string $type = 'post',
  string $password = '',
  string $status = 'publish',
  string $prefix = 'wp',
  string $extraPassword = '',
): string {
  return '<item><title>' .
    $slug .
    '</title><link>https://source.invalid/2025/01/02/' .
    $slug .
    '/</link><content:encoded><![CDATA[<!-- wp:paragraph --><p>R&amp;D café <a href="https://source.invalid/2025/01/02/later-post/?view=all#part">Later query</a><a href="https://source.invalid/2025/01/02/later-post/#part">Later</a><a href="?view=all#relative">Relative query</a><a href="https://source.invalid.other.invalid/path">Foreign</a></p><!-- /wp:paragraph -->]]></content:encoded><excerpt:encoded><![CDATA[Manual R&D summary.]]></excerpt:encoded><' .
    $prefix .
    ':post_type>' .
    $type .
    '</' .
    $prefix .
    ':post_type><' .
    $prefix .
    ':post_name>' .
    $slug .
    '</' .
    $prefix .
    ':post_name><' .
    $prefix .
    ':status>' .
    $status .
    '</' .
    $prefix .
    ':status><' .
    $prefix .
    ':post_password>' .
    htmlspecialchars($password, ENT_XML1) .
    '</' .
    $prefix .
    ':post_password>' .
    $extraPassword .
    '<' .
    $prefix .
    ':post_date>2025-01-02 09:30:00</' .
    $prefix .
    ':post_date><category domain="category">R&amp;D News</category><category domain="post_tag">First</category><category domain="post_tag">Café</category><' .
    $prefix .
    ':postmeta><' .
    $prefix .
    ':meta_key>_yoast_wpseo_metadesc</' .
    $prefix .
    ':meta_key><' .
    $prefix .
    ':meta_value><![CDATA[Compare x<y and R&D.]]></' .
    $prefix .
    ':meta_value></' .
    $prefix .
    ':postmeta></item>';
}
function bridgeXml(string $items, string $scheme = 'https', string $prefix = 'wp'): string
{
  return '<?xml version="1.0" encoding="UTF-8"?><rss version="2.0" xmlns:' .
    $prefix .
    '="' .
    $scheme .
    '://wordpress.org/export/1.2/" xmlns:excerpt="' .
    $scheme .
    '://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel><' .
    $prefix .
    ':wxr_version>1.2</' .
    $prefix .
    ':wxr_version><' .
    $prefix .
    ':base_site_url>https://source.invalid</' .
    $prefix .
    ':base_site_url><' .
    $prefix .
    ':base_blog_url>https://source.invalid</' .
    $prefix .
    ':base_blog_url>' .
    $items .
    '</channel></rss>';
}
// Only bootstrap/session/CSRF transport is stubbed; controller, XML, HTML, slug and redirect owners are real.
file_put_contents(
  $fixture . '/security.php',
  '<?php
$_SERVER["REQUEST_METHOD"] = "POST";
$_SESSION["user"] = ["id" => 1, "username" => "FixtureOwner"];
function sendApiHeaders($methods) {}
function is_https() { return true; }
function voncms_has_publication_column(PDO $pdo, string $table): bool { return true; }
class SessionManager { static function requireValidSession() {} static function requirePrimaryAdmin() {} }
class CSRFProtection { static function requireToken() {} static function getRequestBody() { return $GLOBALS["argv"][1]; } }
class ResponseHelper { static function sendError($message, $status = 500) { echo json_encode(["success" => false, "status" => $status, "message" => is_string($message) ? $message : $message->getMessage()]); exit; } }
',
);
file_put_contents(
  $fixture . '/api/public_cache_helper.php',
  '<?php function voncms_public_cache_clear() { return []; }',
);
foreach (
  [
    'public/api/publication_time_helper.php',
    'public/api/content_embed_helper.php',
    'public/api/content_slug_helper.php',
    'public/api/redirect_loop_helper.php',
    'public/core/RelatedPostIndex.php',
    'public/seo_schema_helper.php',
    'public/seo_response_helper.php',
  ]
  as $relative
) {
  $destination = $fixture . '/' . substr($relative, 7);
  file_put_contents(
    $destination,
    '<?php require_once ' . var_export($root . '/' . $relative, true) . ';',
  );
}
foreach (
  ['wp_import.php', 'wp_content_helper.php', 'wp_image_helper.php', 'wp_wxr_reader_helper.php']
  as $name
) {
  copy($root . '/public/api/tools/' . $name, $fixture . '/api/tools/' . $name);
}
$databaseClass = 'VonCmsFixtureSqlitePDO';
$databaseDsn = 'sqlite:' . $fixture . '/fixture.sqlite';
$databaseUser = $databasePassword = null;
if ($mysqlMode) {
  // Never load application config or use a supplied existing schema.
  $serverDsn = (string) getenv('VONCMS_TEST_MYSQL_DSN');
  if (!preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;charset=utf8mb4$/', $serverDsn)) {
    throw new RuntimeException('Set VONCMS_TEST_MYSQL_DSN to an explicit loopback fixture server');
  }
  $databaseClass = 'PDO';
  $databaseUser = (string) (getenv('VONCMS_TEST_MYSQL_USER') ?: 'root');
  $databasePassword = (string) getenv('VONCMS_TEST_MYSQL_PASSWORD');
  $mysqlServer = new PDO($serverDsn, $databaseUser, $databasePassword, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
  ]);
  $newSchema = 'voncms_bridge_qa_' . bin2hex(random_bytes(6));
  $mysqlServer->exec(
    "CREATE DATABASE `{$newSchema}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci",
  );
  $mysqlSchema = $newSchema;
  $databaseDsn = str_replace(';charset=', ";dbname={$mysqlSchema};charset=", $serverDsn);
}
$databaseArgs = implode(
  ', ',
  array_map('var_export', [$databaseDsn, $databaseUser, $databasePassword], [true, true, true]),
);
file_put_contents(
  $fixture . '/von_config.php',
  '<?php require_once ' .
    var_export(__DIR__ . '/sqlite-compat.php', true) .
    '; $pdo = new ' .
    $databaseClass .
    '(' .
    $databaseArgs .
    ', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);',
);
chmod($fixture . '/von_config.php', 0600);
$pdo = new $databaseClass($databaseDsn, $databaseUser, $databasePassword, [
  PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
]);
$identityColumn = $mysqlMode
  ? 'INTEGER PRIMARY KEY AUTO_INCREMENT'
  : 'INTEGER PRIMARY KEY AUTOINCREMENT';
$contentColumn = $mysqlMode ? 'LONGTEXT' : 'TEXT';
$metadataColumns = $mysqlMode
  ? 'excerpt TEXT, keywords TEXT, meta_description TEXT'
  : "excerpt TEXT DEFAULT '', keywords TEXT DEFAULT '', meta_description TEXT DEFAULT ''";
foreach (['posts', 'pages'] as $table) {
  $pdo->exec(
    "CREATE TABLE $table (id $identityColumn, title TEXT, slug VARCHAR(255) UNIQUE, content $contentColumn, status TEXT, author TEXT, author_id INTEGER, category TEXT, created_at TEXT, updated_at TEXT, image_url TEXT, published_at TEXT, $metadataColumns)",
  );
}
$pdo->exec('CREATE TABLE settings (setting_group TEXT, setting_key TEXT, setting_value TEXT)');
$pdo->exec(
  "CREATE TABLE redirects (id $identityColumn, source_url VARCHAR(700) UNIQUE, target_url TEXT, redirect_type INTEGER, created_at TEXT)",
);
define('VONCMS_WP_IMPORT_CONTEXT', true);
require $root . '/public/api/tools/wp_wxr_reader_helper.php';

// A namespace prefix is an alias, not the identity of the exported article body.
foreach (['content', 'body', 'articleBody'] as $bodyPrefix) {
  $items =
    bridgeItem('body-prefix-post-' . strtolower($bodyPrefix)) .
    bridgeItem('body-prefix-page-' . strtolower($bodyPrefix), 'page');
  $xml = str_replace(
    ['xmlns:content=', '<content:encoded>', '</content:encoded>'],
    [
      'xmlns:' . $bodyPrefix . '=',
      '<' . $bodyPrefix . ':encoded>',
      '</' . $bodyPrefix . ':encoded>',
    ],
    bridgeXml($items),
  );
  if ($bodyPrefix !== 'content') {
    $xml = str_replace('<channel>', '<channel xmlns:content="urn:not-the-body">', $xml);
    $xml = str_replace(
      '<item>',
      '<item><content:encoded>Wrong namespace decoy</content:encoded>',
      $xml,
    );
  }
  $file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
  file_put_contents($fixture . '/uploads/temp/' . $file, $xml);
  $inspection = voncms_wp_inspect_document($fixture . '/uploads/temp/' . $file);
  bridgeCheck(
    $inspection['stats']['posts'] === 1 && $inspection['stats']['pages'] === 1,
    'Aliased-body WXR must pass the same scan',
  );
  $response = bridgeRequest($file);
  bridgeCheck(
    ($response['success'] ?? false) && !($response['paused'] ?? false),
    'Aliased-body import failed',
  );
  foreach (['posts' => 'post', 'pages' => 'page'] as $table => $type) {
    $read = $pdo->prepare("SELECT content FROM $table WHERE slug=?");
    $read->execute(['body-prefix-' . $type . '-' . strtolower($bodyPrefix)]);
    $body = $read->fetchColumn();
    $read->closeCursor();
    $read = null;
    bridgeCheck(
      is_string($body) &&
        str_contains($body, 'café') &&
        str_contains($body, 'Foreign') &&
        !str_contains($body, 'Wrong namespace decoy'),
      'Article body lost or replaced because its prefix is ' . $bodyPrefix,
    );
  }
  $response = bridgeRequest($file);
  bridgeCheck(
    ($response['success'] ?? false) && !$response['has_more'],
    'Aliased-body finalization failed',
  );
}

foreach (['https', 'http'] as $scheme) {
  foreach (['wp', 'alias'] as $prefix) {
    foreach (['', '/blog'] as $base) {
      foreach (['slug', 'category', 'date', 'plain'] as $style) {
        $pdo->exec(
          'DELETE FROM posts; DELETE FROM pages; DELETE FROM redirects; DELETE FROM settings',
        );
        $setting = $pdo->prepare('INSERT INTO settings VALUES (?, ?, ?)');
        $setting->execute(['general', 'domain_url', 'https://target.invalid' . $base]);
        $setting->execute(['general', 'permalink_structure', $style]);
        $items =
          bridgeItem('first-post', 'post', '', 'publish', $prefix) .
          bridgeItem('later-post', 'post', '', 'publish', $prefix);
        foreach (['post', 'page'] as $type) {
          foreach (['secret', '0', '   ', '&'] as $n => $password) {
            $items .= bridgeItem(
              'protected-' . $type . '-' . $n,
              $type,
              $password,
              'publish',
              $prefix,
            );
          }
          $items .= bridgeItem(
            'duplicate-password-' . $type,
            $type,
            '',
            'publish',
            $prefix,
            '<' . $prefix . ':post_password><![CDATA[not-empty]]></' . $prefix . ':post_password>',
          );
          $items .= bridgeItem('private-' . $type, $type, '', 'private', $prefix);
          $items .= bridgeItem('public-' . $type, $type, '', 'publish', $prefix);
        }
        $file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
        file_put_contents($fixture . '/uploads/temp/' . $file, bridgeXml($items, $scheme, $prefix));
        $first = bridgeRequest($file);
        bridgeCheck(
          (int) $pdo
            ->query(
              "SELECT COUNT(*) FROM posts WHERE slug LIKE 'protected-%' AND status = 'published'",
            )
            ->fetchColumn() === 0,
          'Baseline trigger: password-protected WordPress content became public',
        );
        bridgeCheck(
          ($first['success'] ?? false) &&
            !($first['paused'] ?? false) &&
            $first['phase'] === 'links',
          'Valid WXR import failed',
        );
        $last = bridgeRequest($file);
        bridgeCheck(($last['success'] ?? false) && !$last['has_more'], 'Link finalization failed');
        bridgeCheck(
          !is_file($fixture . '/uploads/temp/' . $file),
          'Successful XML was not cleaned',
        );
        foreach (['posts', 'pages'] as $table) {
          $unsafeCount = $pdo
            ->query(
              "SELECT COUNT(*) FROM $table WHERE (slug LIKE 'protected-%' OR slug LIKE 'duplicate-password-%' OR slug LIKE 'private-%') AND (status != 'draft' OR published_at IS NOT NULL)",
            )
            ->fetchColumn();
          bridgeCheck((int) $unsafeCount === 0, 'Protected/private content became public');
          $public = $pdo
            ->query("SELECT * FROM $table WHERE slug LIKE 'public-%'")
            ->fetch(PDO::FETCH_ASSOC);
          bridgeCheck(
            $public && $public['status'] === 'published' && $public['published_at'] !== null,
            'Public control was rejected',
          );
          bridgeCheck(
            $public['excerpt'] === 'Manual R&D summary.' &&
              $public['keywords'] === 'First, Café' &&
              $public['meta_description'] === 'Compare x<y and R&D.',
            'Native/plugin metadata did not survive',
          );
        }
        $laterId = $pdo->query("SELECT id FROM posts WHERE slug = 'later-post'")->fetchColumn();
        $path = [
          'slug' => '/later-post',
          'category' => '/rd-news/later-post',
          'date' => '/2025/01/02/later-post',
          'plain' => '/post/' . $laterId,
        ][$style];
        $body = $pdo->query("SELECT content FROM posts WHERE slug = 'first-post'")->fetchColumn();
        bridgeCheck(
          str_contains($body, 'https://target.invalid' . $base . $path . '#part'),
          'Forward link/fragment destination differs from canonical',
        );
        bridgeCheck(
          str_contains($body, 'https://target.invalid' . $base . $path . '?view=all#part'),
          'Ordinary query/fragment was lost',
        );
        $firstId = $pdo->query("SELECT id FROM posts WHERE slug = 'first-post'")->fetchColumn();
        $firstPath = [
          'slug' => '/first-post',
          'category' => '/rd-news/first-post',
          'date' => '/2025/01/02/first-post',
          'plain' => '/post/' . $firstId,
        ][$style];
        bridgeCheck(
          str_contains($body, 'https://target.invalid' . $base . $firstPath . '?view=all#relative'),
          'Query-relative href lost its query or fragment: ' . $body,
        );
        bridgeCheck(
          str_contains($body, 'https://source.invalid.other.invalid/path'),
          'Foreign prefix lookalike was rewritten',
        );
        $redirect = $pdo
          ->query("SELECT target_url FROM redirects WHERE source_url = '/2025/01/02/later-post'")
          ->fetchColumn();
        bridgeCheck(
          $path === '/2025/01/02/later-post' ? $redirect === false : $redirect === $base . $path,
          'Actual exported redirect or subfolder prefix is wrong',
        );
        bridgeCheck(
          !str_contains(json_encode($last), 'not-empty') &&
            !str_contains(json_encode($first), 'secret'),
          'Password bytes leaked in import response',
        );
      }
    }
  }
}

// Failure and retry cross a real database error, not a substituted importer branch.
$pdo->exec('DELETE FROM posts; DELETE FROM pages; DELETE FROM redirects; DELETE FROM settings');
$pdo->exec(
  "INSERT INTO settings VALUES ('general','domain_url','https://target.invalid/blog'), ('general','permalink_structure','plain')",
);
$pdo->exec(
  $mysqlMode
    ? "CREATE TRIGGER reject_once BEFORE INSERT ON posts FOR EACH ROW BEGIN IF NEW.slug = 'retry-post' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'controlled fixture failure'; END IF; END"
    : "CREATE TRIGGER reject_once BEFORE INSERT ON posts WHEN NEW.slug = 'retry-post' BEGIN SELECT RAISE(ABORT, 'controlled fixture failure'); END",
);
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
file_put_contents(
  $fixture . '/uploads/temp/' . $file,
  bridgeXml(
    bridgeItem('first-post') .
      bridgeItem('prefix-post') .
      bridgeItem('retry-post') .
      bridgeItem('later-post'),
  ),
);
$prefixResult = bridgeRequest($file, 2);
$checkpointPath = $fixture . '/uploads/temp/' . $file . '.state.json';
$checkpointBytes = file_get_contents($checkpointPath);
$checkpoint = json_decode($checkpointBytes, true, 512, JSON_THROW_ON_ERROR);
$rowsBeforeCorruption = [];
foreach (['posts', 'pages', 'redirects', 'settings'] as $table) {
  $rowsBeforeCorruption[$table] = $pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC);
}
foreach (['offset', 'record-id', 'record-public', 'attachment-url', 'links-offset'] as $case) {
  $damaged = $checkpoint;
  $firstRecord = array_key_first($damaged['records']);
  switch ($case) {
    case 'offset':
      $damaged['offset'] = [];
      break;
    case 'record-id':
      $damaged['records'][$firstRecord]['id'] = [];
      break;
    case 'record-public':
      $damaged['records'][$firstRecord]['public'] = 'yes';
      break;
    case 'attachment-url':
      $damaged['inspection']['attachments']['123'] = [];
      break;
    case 'links-offset':
      $damaged['links_offset'] = count($damaged['records']) + 1;
      break;
  }
  $damagedBytes = json_encode($damaged, JSON_THROW_ON_ERROR);
  file_put_contents($checkpointPath, $damagedBytes);
  $rejectedCheckpoint = bridgeRequest($file, 2);
  bridgeCheck(
    !($rejectedCheckpoint['success'] ?? false) && ($rejectedCheckpoint['status'] ?? null) === 400,
    "Damaged checkpoint $case was not rejected before resume",
  );
  foreach ($rowsBeforeCorruption as $table => $rows) {
    bridgeCheck(
      $pdo->query("SELECT * FROM $table")->fetchAll(PDO::FETCH_ASSOC) === $rows,
      "Damaged checkpoint $case wrote to $table",
    );
  }
  bridgeCheck(
    file_get_contents($checkpointPath) === $damagedBytes,
    'Rejected checkpoint was overwritten',
  );
}
file_put_contents($checkpointPath, $checkpointBytes);
$paused = bridgeRequest($file, 2);
bridgeCheck(
  ($paused['paused'] ?? false) &&
    $paused['processed_total'] === 2 &&
    is_file($fixture . '/uploads/temp/' . $file),
  'Failed item did not preserve the exact retry cursor/source',
);
bridgeCheck(
  count($paused['errors']) === 1 &&
    !str_contains($paused['errors'][0], 'controlled fixture failure'),
  'Raw database error leaked or failure was silent',
);
$pdo->exec('DROP TRIGGER reject_once');
$resumed = [];
for ($attempt = 0; $attempt < 8; $attempt++) {
  $resumed = bridgeRequest($file, 2);
  if (!($resumed['has_more'] ?? false)) {
    break;
  }
}
bridgeCheck(
  $resumed['success'] &&
    !$resumed['has_more'] &&
    $resumed['processed_total'] === 4 &&
    $resumed['imported_total'] === 4,
  'Retry duplicated/skipped records or failed to finish',
);
bridgeCheck(
  (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn() === 4,
  'Retry inserted duplicate content',
);

// Images copied from the old server by hand are used even when the old site is offline.
$uploadedImages = $fixture . '/wp-content/uploads/2025/03';
mkdir($uploadedImages, 0700, true);
$png = base64_decode(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jF9sAAAAASUVORK5CYII=',
);
foreach (['photo one.png', 'cover.png'] as $name) {
  file_put_contents($uploadedImages . '/' . $name, $png);
}
file_put_contents($uploadedImages . '/fake.png', '<?php echo 1;');
file_put_contents($fixture . '/outside.png', $png);
$imageBase = 'https://source.invalid/wp-content/uploads/';
$imageSources = [
  'copied' => $imageBase . '2025/03/photo%20one.png',
  'other-scheme' => 'http://www.source.invalid/wp-content/uploads/2025/03/cover.png',
  'same-domain' => 'https://target.invalid/blog/wp-content/uploads/2025/03/cover.png',
  'broken-name' => $imageBase . '2025/03/%ff.png',
  'missing' => $imageBase . '2025/03/missing.png',
  'not-an-image' => $imageBase . '2025/03/fake.png',
  'traversal' => $imageBase . '../../outside.png',
  'encoded-traversal' => $imageBase . '%2e%2e/%2e%2e/outside.png',
  'other-site' => 'https://other.invalid/wp-content/uploads/2025/03/cover.png',
  'same-domain-missing' => 'https://target.invalid/blog/wp-content/uploads/2025/03/gone.png',
  'missing-again' => $imageBase . '2025/03/missing.png',
  'external' => 'https://cdn.invalid/banner.png',
  'inline' => 'data:image/png;base64,' . base64_encode($png),
];
$imageItem = str_replace(
  ['<p>R&amp;D café ', '<wp:postmeta>'],
  [
    '<p>' .
    implode(
      '',
      array_map(
        static fn($name, $src) => '<img alt="' . $name . '" src="' . $src . '">',
        array_keys($imageSources),
        $imageSources,
      ),
    ),
    '<wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>77</wp:meta_value></wp:postmeta><wp:postmeta>',
  ],
  bridgeItem('uploaded-images'),
);
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
file_put_contents(
  $fixture . '/uploads/temp/' . $file,
  bridgeXml(
    $imageItem .
      '<item><title>Cover</title><wp:post_id>77</wp:post_id><wp:post_type>attachment</wp:post_type><wp:attachment_url>' .
      $imageBase .
      '2025/03/cover.png</wp:attachment_url></item><item><title>Guide</title><wp:post_id>78</wp:post_id><wp:post_type>attachment</wp:post_type><wp:attachment_url>' .
      $imageBase .
      '2025/03/guide.pdf</wp:attachment_url></item>',
  ),
);
$response = bridgeRequest($file);
bridgeCheck(
  ($response['success'] ?? false) && !($response['paused'] ?? false),
  'Import with copied images failed: ' . json_encode($response),
);
// Seven different old uploads are missing: a repeated one counts once, outside images never do.
bridgeCheck(
  $response['warnings'] === [
    "Could not copy 7 images of 'uploaded-images' from the old site: ?.png, missing.png, fake.png and more. Add them to the article again.",
    'Could not copy 1 Media Library file from the old site.',
  ],
  'Images that were not copied must be named: ' . json_encode($response['warnings']),
);
$imageRow = $pdo
  ->query("SELECT content, image_url FROM posts WHERE slug = 'uploaded-images'")
  ->fetch(PDO::FETCH_ASSOC);
foreach ($imageSources as $name => $src) {
  preg_match('/<img[^>]*alt="' . $name . '"[^>]*>/', (string) $imageRow['content'], $tag);
  $isLocal =
    preg_match('~src="(/blog/uploads/\d{4}/\d{2}/[^"]+\.png)"~', $tag[0] ?? '', $local) === 1;
  bridgeCheck(
    $isLocal === in_array($name, ['copied', 'other-scheme', 'same-domain'], true),
    "Copied image rule is wrong for $name: " . ($tag[0] ?? 'image lost'),
  );
  bridgeCheck(
    !$isLocal || file_get_contents($fixture . substr($local[1], 5)) === $png,
    "Copied image bytes are wrong for $name",
  );
}
bridgeCheck(
  str_starts_with((string) $imageRow['image_url'], '/blog/uploads/'),
  'The featured image was not taken from the copied folder: ' . $imageRow['image_url'],
);
bridgeCheck(
  file_get_contents($uploadedImages . '/cover.png') === $png,
  'The copied folder must stay as the owner left it',
);

// Copies from an earlier import are reused, also from another month, once the old site is gone.
preg_match('~/uploads/(\d{4}/\d{2}/photo20one_[^"]+\.png)~', (string) $imageRow['content'], $copy);
mkdir($fixture . '/uploads/2020/01', 0700, true);
$olderCopy = '2020/01/' . basename($copy[1]);
rename($fixture . '/uploads/' . $copy[1], $fixture . '/uploads/' . $olderCopy);
rename($fixture . '/wp-content', $fixture . '/wp-content-gone');
$blank = 'data:image/gif;base64,R0lGODlhAQABAAAAACw=';
$cover = $imageBase . '2025/03/cover.png';
$lazyImages = [
  'lazy-inline' => [$blank, $cover, '~^/blog/uploads/.*/cover_~'],
  'lazy-old-placeholder' => [$imageSources['copied'], $cover, '~^/blog/uploads/.*/cover_~'],
  'lazy-outside-blank' => ['https://cdn.invalid/blank.gif', $cover, '~^/blog/uploads/.*/cover_~'],
  'lazy-outside' => [$blank, 'https://cdn.invalid/real.png', '~^https://cdn\.invalid/real\.png$~'],
  'lazy-gone' => [$blank, $imageBase . '2025/03/lazy-gone.png', '~/2025/03/lazy-gone\.png$~'],
  'lazy-good-src' => [
    $imageSources['copied'],
    $imageBase . '2025/03/large-gone.png',
    '~^/blog/uploads/.*/photo20one_~',
  ],
];
$lazyHtml = '';
foreach ($lazyImages as $name => [$src, $dataSrc]) {
  $lazyHtml .= '<img alt="' . $name . '" src="' . $src . '" data-src="' . $dataSrc . '">';
}
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
file_put_contents(
  $fixture . '/uploads/temp/' . $file,
  bridgeXml(
    str_replace(
      '<p>R&amp;D café ',
      '<p><img src="' .
        $imageSources['copied'] .
        '">' .
        $lazyHtml .
        '<img src="https://cdn.invalid/resize?src=' .
        $imageBase .
        '2025/03/a.png">',
      bridgeItem('later-images'),
    ) .
      implode(
        '',
        array_map(
          static fn(
            $url,
          ) => '<item><title>File</title><wp:post_id>80</wp:post_id><wp:post_type>attachment</wp:post_type><wp:attachment_url>' .
            $url .
            '</wp:attachment_url></item>',
          [$imageBase . '2025/03/cover.png', 'https://cdn.invalid/outside.png', ''],
        ),
      ),
  ),
);
$response = bridgeRequest($file);
rename($fixture . '/wp-content-gone', $fixture . '/wp-content');
bridgeCheck(
  $response['warnings'] === [
    "Could not copy 2 images of 'later-images' from the old site: lazy-gone.png, large-gone.png. Add them to the article again.",
  ],
  'Only a really missing image may be reported: ' . json_encode($response['warnings']),
);
$laterContent = (string) $pdo
  ->query("SELECT content FROM posts WHERE slug = 'later-images'")
  ->fetchColumn();
bridgeCheck(
  str_contains($laterContent, 'src="/blog/uploads/' . $olderCopy . '"') &&
    preg_match('~src="/blog/uploads/\d{4}/\d{2}/cover_[^"]+\.png"~', $laterContent) === 1,
  'An earlier copy was not reused: ' . $laterContent,
);
foreach ($lazyImages as $name => [, , $expected]) {
  preg_match('/<img[^>]*alt="' . $name . '"[^>]*>/', $laterContent, $tag);
  preg_match('/ src="([^"]*)"/', $tag[0] ?? '', $shown);
  bridgeCheck(
    preg_match($expected, $shown[1] ?? '') === 1,
    "Wrong picture for $name: " . ($tag[0] ?? 'image lost'),
  );
}

// WordPress lets a Page and a Post share one address and keeps trashed items in its export.
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
$sharedXml = bridgeXml(
  bridgeItem('shared', 'page') .
    bridgeItem('shared') .
    bridgeItem('shared-2') .
    bridgeItem('gone__trashed', 'post', '', 'trash') .
    bridgeItem('gone-page__trashed', 'page', '', 'trash') .
    bridgeItem('kept-draft', 'post', '', 'draft'),
);
$sharedRuns = [];
for ($run = 0; $run < 2; $run++) {
  file_put_contents($fixture . '/uploads/temp/' . $file, $sharedXml);
  $warnings = [];
  for ($attempt = 0; $attempt < 12; $attempt++) {
    $response = bridgeRequest($file, 2);
    bridgeCheck(
      ($response['success'] ?? false) && !($response['paused'] ?? false),
      'A shared address or a trashed item stopped the import: ' . json_encode($response),
    );
    $warnings = array_merge($warnings, $response['warnings']);
    if (!$response['has_more']) {
      break;
    }
  }
  $sharedRuns[] = [$response['imported_total'], $response['skipped_total'], $warnings];
}
$slugs = $pdo
  ->query("SELECT slug FROM posts WHERE slug LIKE 'shared%' OR slug LIKE 'gone%' ORDER BY id")
  ->fetchAll(PDO::FETCH_COLUMN);
bridgeCheck(
  $slugs === ['shared-3', 'shared-2'],
  'A shared address lost an article or reused the address of another one: ' . json_encode($slugs),
);
bridgeCheck(
  $sharedRuns[0][0] === 4 &&
    $sharedRuns[0][1] === 2 &&
    $sharedRuns[1][0] === 0 &&
    $sharedRuns[1][1] === 6,
  'A repeated import must not copy the renamed article: ' . json_encode($sharedRuns),
);
bridgeCheck(
  count(preg_grep('/shared-3/', $sharedRuns[0][2]) ?: []) >= 1 &&
    count(preg_grep('/Trash/', $sharedRuns[0][2]) ?: []) === 2,
  'The new address and the skipped Trash items must be reported',
);
bridgeCheck(
  (int) $pdo->query("SELECT COUNT(*) FROM pages WHERE slug LIKE 'gone%'")->fetchColumn() === 0 &&
    $pdo->query("SELECT status FROM posts WHERE slug = 'kept-draft'")->fetchColumn() === 'draft',
  'Trashed Pages must stay out while drafts are kept',
);

// Different non-Latin addresses can read the same in Latin letters, or have no Latin spelling at
// all. Every item must still arrive once, with and without PHP's intl extension.
$encode = static fn(string $slug): string => strtolower(rawurlencode($slug));
$namedItem = static fn(string $slug, string $title, string $link = ''): string => strtr(
  bridgeItem($encode($slug)),
  [
    '<title>' . $encode($slug) => '<title>' . $title,
    '/01/02/' . $encode($slug) . '/<' => '/01/02/' . $encode($slug) . '/' . $link . '<',
  ],
);
$similar = [
  '会议' => 'Meeting',
  '回忆' => 'Memory',
  'pesta-🎉' => 'Party one',
  'pesta-🎂' => 'Party two',
  'pesta' => 'Party',
  '2024年报告' => 'Report',
  '2024-نتائج' => 'Results',
  '🎉' => 'Only a symbol',
];
$similarItems = '';
foreach ($similar as $slug => $title) {
  $similarItems .= $namedItem((string) $slug, $title);
}
// Two untitled drafts share a title, and one export can hold the same item twice.
$similarItems .= $namedItem('tanpa-tajuk', 'Untitled', '?p=1');
$similarItems .= $namedItem('tanpa-tajuk', 'Untitled', '?p=2');
$similarItems .= $namedItem('tanpa-tajuk', 'Untitled', '?p=2');
// An older version stored this address in its encoded form.
$pdo->exec(
  "INSERT INTO posts (title,slug,content,status,author_id,created_at,updated_at) VALUES ('Older import','e6-96-b0-e9-97-bb','Kept','published',1,'2024-05-05 00:00:00','2024-05-05 00:00:00')",
);
$similarItems .= $namedItem('新闻', 'Renamed since');
$similarRuns = [];
$postCount = static fn(): int => (int) $pdo->query('SELECT COUNT(*) FROM posts')->fetchColumn();
$before = $postCount();
for ($run = 0; $run < 2; $run++) {
  $file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
  file_put_contents($fixture . '/uploads/temp/' . $file, bridgeXml($similarItems));
  $warnings = [];
  for ($attempt = 0; $attempt < 20; $attempt++) {
    $response = bridgeRequest($file, 5);
    bridgeCheck(
      ($response['success'] ?? false) && ($response['errors'] ?? []) === [],
      'A non-Latin address stopped the import: ' . json_encode($response),
    );
    $warnings = array_merge($warnings, $response['warnings']);
    if (!$response['has_more']) {
      break;
    }
  }
  $similarRuns[] = [
    $response['imported_total'],
    $response['skipped_total'],
    $postCount() - $before,
  ];
}
unset($postCount); // It holds the connection, which would keep the fixture file locked.
bridgeCheck(
  $similarRuns === [[10, 2, 10], [0, 12, 10]],
  'Similar addresses lost or copied an article: ' . json_encode($similarRuns),
);
bridgeCheck(
  $pdo->query("SELECT title FROM posts WHERE slug = 'pesta'")->fetchColumn() === 'Party',
  'An article lost its own address to a similar one',
);

// The addresses are read once with the first scan, not again for every batch.
file_put_contents($fixture . '/uploads/temp/' . $file, bridgeXml($similarItems));
bridgeRequest($file, 1);
$checkpoint = $fixture . '/uploads/temp/' . $file . '.state.json';
$addresses =
  json_decode((string) file_get_contents($checkpoint), true)['inspection']['addresses'] ?? [];
bridgeCheck(
  ($addresses['pesta'] ?? null) === true && in_array(false, $addresses, true),
  'The first scan must record real and converted addresses',
);
unlink($fixture . '/uploads/temp/' . $file);
unlink($checkpoint);

// An item that was edited after its import is still the same item, known by its old address.
$meeting = $pdo
  ->query("SELECT id, slug FROM posts WHERE title = 'Meeting'")
  ->fetch(PDO::FETCH_ASSOC);
$pdo->exec(
  "UPDATE posts SET title = 'Edited', created_at = '2025-03-03 00:00:00' WHERE id = " .
    (int) $meeting['id'],
);
// A new article that wants the address of an existing one is skipped, but never silently.
$pdo->exec(
  "INSERT INTO posts (title,slug,content,status,author_id,created_at,updated_at) VALUES ('Unrelated','taken','Kept','published',1,'2024-05-05 00:00:00','2024-05-05 00:00:00')",
);
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
file_put_contents(
  $fixture . '/uploads/temp/' . $file,
  bridgeXml($namedItem('会议', 'Meeting') . $namedItem('taken', 'Wants it')),
);
$response = bridgeRequest($file);
bridgeCheck(
  $response['imported_total'] === 0 && $response['skipped_total'] === 2,
  'An edited article was imported again: ' . json_encode($response),
);
bridgeCheck(
  count(preg_grep('/Wants it.*Unrelated/', $response['warnings']) ?: []) === 1,
  'An article skipped for its address must be named: ' . json_encode($response['warnings']),
);

// Two articles from the same second: the redirect of the old link tells them apart next time.
foreach (
  ['plain' => ['新年', 'xin-nian'], 'category' => ['春天', 'chun-tian']]
  as $style => $names
) {
  $pdo->exec(
    "UPDATE settings SET setting_value = '$style' WHERE setting_key = 'permalink_structure'",
  );
  $twins = bridgeXml(
    $namedItem($names[0], 'Converted twin') .
      str_replace('/01/02/', '/03/04/', $namedItem($names[1], 'Real twin')),
  );
  $twinRuns = [];
  for ($run = 0; $run < 2; $run++) {
    $file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
    file_put_contents($fixture . '/uploads/temp/' . $file, $twins);
    $warnings = [];
    do {
      $response = bridgeRequest($file);
      $warnings = array_merge($warnings, $response['warnings']);
    } while ($response['has_more']);
    $twinRuns[] = [
      $response['imported_total'],
      $response['skipped_total'],
      count(preg_grep('/^Skipped/', $warnings) ?: []),
    ];
  }
  bridgeCheck(
    $twinRuns === [[2, 0, 0], [0, 2, 0]],
    "Articles of the same second were mixed up ($style): " . json_encode($twinRuns),
  );
}
$pdo->exec("UPDATE settings SET setting_value = 'plain' WHERE setting_key = 'permalink_structure'");

// A redirect alone proves nothing: its target can be renamed, unrelated or another website.
$pdo->exec(
  "INSERT INTO posts (title,slug,content,status,author_id,created_at,updated_at) VALUES ('Launch 2024','launch-event','Kept','published',1,'2024-05-05 00:00:00','2024-05-05 00:00:00'),('Yearly launch','start-2024','Kept','published',1,'2024-05-05 00:00:00','2024-05-05 00:00:00')",
);
foreach (['launch' => '/blog/launch-event', 'start' => '/blog/start-2024'] as $old => $to) {
  $pdo->exec("INSERT INTO redirects (source_url,target_url) VALUES ('/2025/01/02/$old','$to')");
}
$hello = $pdo->query("SELECT id FROM posts WHERE title = 'Party'")->fetchColumn();
$pdo->exec(
  "INSERT INTO posts (title,slug,content,status,author_id,created_at,updated_at) VALUES ('Number','$hello','Kept','published',1,'2024-05-05 00:00:00','2024-05-05 00:00:00')",
);
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
file_put_contents(
  $fixture . '/uploads/temp/' . $file,
  bridgeXml(
    $namedItem('launch', 'New shop') .
      $namedItem('start', 'New start') .
      $namedItem('pesta', 'Party'),
  ),
);
$response = bridgeRequest($file);
bridgeCheck(
  [$response['imported_total'], $response['skipped_total'], $response['warnings']] === [2, 1, []],
  'A redirect hid a new article: ' . json_encode($response),
);

// One coincidence must not hide a new article or send its links to another one.
$importItems = static function (string $items) use ($fixture): array {
  $file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
  file_put_contents($fixture . '/uploads/temp/' . $file, bridgeXml($items));
  $warnings = [];
  do {
    $response = bridgeRequest($file);
    bridgeCheck(
      ($response['success'] ?? false) && ($response['errors'] ?? []) === [],
      'An identity case stopped the import: ' . json_encode($response),
    );
    $warnings = array_merge($warnings, $response['warnings']);
  } while ($response['has_more']);
  return [$response['imported_total'], $response['skipped_total'], $warnings];
};
$addPost = $pdo->prepare(
  "INSERT INTO posts (title,slug,content,status,author_id,created_at,updated_at) VALUES (?,?,'Kept','published',1,?,?)",
);
$addRedirect = $pdo->prepare('INSERT INTO redirects (source_url,target_url) VALUES (?,?)');
$sameSecond = '2025-01-02 09:30:00';
$otherDate = '2024-05-05 00:00:00';
foreach (
  [
    // New slug, its title, the redirect target, and the unrelated article already there.
    ['toko', 'New shop', '/blog/kedai', 'kedai', 'Old shop', $sameSecond],
    ['warung', 'New stall', '/blog/gerai', 'gerai', 'New stall', $otherDate],
    ['covid', 'Covid', '/blog/covid-19', 'covid-19', 'Covid 19', $otherDate],
    ['tiket', 'Ticket', 'https://tickets.invalid/tiket-lama', 'tiket-lama', 'Ticket', $sameSecond],
  ]
  as [$slug, $title, $to, $otherSlug, $otherTitle, $date]
) {
  $addPost->execute([$otherTitle, $otherSlug, $date, $date]);
  $addRedirect->execute(['/2025/01/02/' . $slug, $to]);
  $result = $importItems(
    $namedItem($slug, $title) . str_replace('later-post', $slug, bridgeItem('links-to-' . $slug)),
  );
  $newId = $pdo->query("SELECT id FROM posts WHERE slug = '$slug'")->fetchColumn();
  $body = (string) $pdo
    ->query("SELECT content FROM posts WHERE slug = 'links-to-$slug'")
    ->fetchColumn();
  bridgeCheck(
    array_slice($result, 0, 2) === [2, 0] &&
      $newId !== false &&
      str_contains($body, 'href="https://target.invalid/blog/post/' . $newId . '#part"'),
    "New article '$slug' was lost or its links go elsewhere: " . json_encode($result) . $body,
  );
}

// The same item again, also after an edit here, must stay one article.
$longSlug = str_repeat('a', 255);
$pdo
  ->prepare(
    "INSERT INTO pages (title,slug,content,status,created_at,updated_at) VALUES ('Long',?,'Kept','published',?,?)",
  )
  ->execute([$longSlug, $otherDate, $otherDate]);
$undated = static fn(
  string $slug,
  string $title,
  string $status = 'publish',
): string => str_replace(
  $sameSecond,
  '0000-00-00 00:00:00',
  str_replace(
    $encode($slug) . '</title>',
    $title . '</title>',
    bridgeItem($encode($slug), 'post', '', $status),
  ),
);
$noLink = static fn(string $item): string => preg_replace('~<link>.*?</link>~', '', $item) ?? '';
$importItems($namedItem('majlis', 'Majlis'));
foreach (
  [
    'a similar address in another file' => [$namedItem('majlis-🎉', 'Party'), 1, 'majlis-2'],
    'two items with one address' => [
      str_replace(
        ['<wp:post_type>post', '.invalid/2025/01/02/team/'],
        ['<wp:post_type>page', '.invalid/team/'],
        $namedItem('team', 'Team page'),
      ) . $namedItem('team', 'Team post'),
      2,
      'team-2',
    ],
    'a full-length address' => [$namedItem($longSlug, 'Long post'), 1, substr($longSlug, 2) . '-2'],
    'an undated draft' => [$undated('草稿', 'Draft', 'draft'), 1, null],
    'two undated items without a link' => [
      $noLink($undated('活动-🎉', 'Event')) . $noLink($undated('活动-🎂', 'Event')),
      2,
      null,
    ],
  ]
  as $case => [$items, $total, $numberedSlug]
) {
  $first = $importItems($items);
  sleep($numberedSlug === null ? 1 : 0); // An undated item gets the time of its import.
  $second = $importItems($items);
  bridgeCheck(
    array_slice($first, 0, 2) === [$total, 0] && array_slice($second, 0, 2) === [0, $total],
    "Import and repeat of $case: " . json_encode([$first, $second]),
  );
  if ($numberedSlug !== null) {
    $edit = $pdo->prepare(
      "UPDATE posts SET title = 'Edited here', created_at = '2026-02-02 00:00:00' WHERE slug = ?",
    );
    $edit->execute([$numberedSlug]);
    $edited = $edit->rowCount();
    $third = $importItems($items);
    bridgeCheck(
      $edited === 1 && array_slice($third, 0, 2) === [0, $total],
      "An edited item was imported again, $case: " . json_encode([$edited, $third]),
    );
  }
}

// An address that is taken by another article is named, also when the titles are equal.
$addPost->execute(['Weekly', 'mingguan', $otherDate, $otherDate]);
$weekly = $importItems($namedItem('mingguan', 'Weekly'));
bridgeCheck(
  array_slice($weekly, 0, 2) === [0, 1] && preg_grep('/^Skipped.*mingguan/', $weekly[2]) !== [],
  'An article with an equal title was skipped silently: ' . json_encode($weekly),
);
// With date permalinks the new article can get the very path that a redirect already uses.
$pdo->exec("UPDATE settings SET setting_value = 'date' WHERE setting_key = 'permalink_structure'");
$addPost->execute(['Old stage', 'pentas-lama', $sameSecond, $sameSecond]);
$addRedirect->execute(['/2025/01/02/pentas', '/blog/2025/01/02/pentas-lama']);
$shadowed = $importItems($namedItem('pentas', 'New stage'));
bridgeCheck(
  $shadowed[0] === 1 && preg_grep('~existing redirect.*/2025/01/02/pentas~', $shadowed[2]) !== [],
  'A redirect that hides the imported article was not reported: ' . json_encode($shadowed),
);
$pdo->exec("UPDATE settings SET setting_value = 'plain' WHERE setting_key = 'permalink_structure'");
unset($addPost, $addRedirect, $edit);

$original = $pdo->query("SELECT content FROM posts WHERE slug = 'first-post'")->fetchColumn();
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
file_put_contents(
  $fixture . '/uploads/temp/' . $file,
  bridgeXml(bridgeItem('first-post') . bridgeItem('concurrent-post')),
);
$result = bridgeRequest($file);
bridgeCheck(
  $result['imported_total'] === 1 && $result['skipped_total'] === 1,
  'Existing duplicate was not skipped',
);
$pdo->exec("UPDATE posts SET content = 'Owner edit must survive' WHERE slug = 'concurrent-post'");
$finished = bridgeRequest($file);
bridgeCheck(
  $pdo->query("SELECT content FROM posts WHERE slug = 'first-post'")->fetchColumn() === $original,
  'Existing article was rewritten',
);
bridgeCheck(
  $pdo->query("SELECT content FROM posts WHERE slug = 'concurrent-post'")->fetchColumn() ===
    'Owner edit must survive' && $finished['warning_count'] > 0,
  'Concurrent edit was overwritten or hidden',
);

foreach (['1.0', '1.1'] as $version) {
  $path = $fixture . '/legacy.xml';
  file_put_contents(
    $path,
    str_replace(
      ['export/1.2/', '>1.2<'],
      ['export/' . $version . '/', '>' . $version . '<'],
      bridgeXml(bridgeItem('legacy'), 'http'),
    ),
  );
  bridgeCheck(
    voncms_wp_inspect_document($path)['stats']['posts'] === 1,
    'Supported legacy WXR namespace was rejected',
  );
}
$mixedPassword = simplexml_load_string(
  '<item xmlns:a="http://wordpress.org/export/1.2/" xmlns:b="https://wordpress.org/export/1.2/"><a:post_password/><b:post_password>0</b:post_password></item>',
);
bridgeCheck(
  voncms_wp_item_is_protected($mixedPassword),
  'Alternate namespace password was ignored',
);

foreach (
  [
    '<html><p>Not WXR</p></html>',
    substr(bridgeXml(bridgeItem('broken')), 0, -13),
    '<!DOCTYPE rss [<!ENTITY remote SYSTEM "file:///not-read">]><rss><channel/></rss>',
  ]
  as $badXml
) {
  $path = $fixture . '/bad.xml';
  file_put_contents($path, $badXml);
  $rejected = false;
  try {
    voncms_wp_inspect_document($path);
  } catch (Throwable $error) {
    $rejected = true;
  }
  bridgeCheck($rejected, 'Unrelated/malformed/entity XML was accepted');
}
// Flat generic Post/Page passwords retain the same veto, including zero.
foreach (['post', 'page'] as $type) {
  $file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
  file_put_contents(
    $fixture . '/uploads/temp/' . $file,
    '<posts><post><title>flat-' .
      $type .
      '</title><post_type>' .
      $type .
      '</post_type><status>publish</status><post_password>0</post_password><content>Keep</content></post></posts>',
  );
  $result = bridgeRequest($file);
  $table = $type === 'post' ? 'posts' : 'pages';
  bridgeCheck(
    $pdo->query("SELECT status FROM $table WHERE slug = 'flat-$type'")->fetchColumn() === 'draft',
    'Generic zero password was published',
  );
  bridgeRequest($file);
}
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
$queryA = str_replace(
  'https://source.invalid/2025/01/02/query-a/',
  'https://source.invalid/?p=101',
  bridgeItem('query-a'),
);
$queryB = str_replace(
  'https://source.invalid/2025/01/02/query-b/',
  'https://source.invalid/?p=102',
  bridgeItem('query-b'),
);
$queryA = str_replace('?view=all#relative', '?p=102#query-link', $queryA);
file_put_contents($fixture . '/uploads/temp/' . $file, bridgeXml($queryA . $queryB));
bridgeRequest($file);
$queryResult = bridgeRequest($file);
$queryBId = $pdo->query("SELECT id FROM posts WHERE slug = 'query-b'")->fetchColumn();
bridgeCheck(
  str_contains(
    $pdo->query("SELECT content FROM posts WHERE slug = 'query-a'")->fetchColumn(),
    '/blog/post/' . $queryBId . '#query-link',
  ),
  'Query-based WordPress source destination was lost',
);
bridgeCheck(
  $pdo->query("SELECT COUNT(*) FROM redirects WHERE source_url = '/'")->fetchColumn() == 0 &&
    $queryResult['warning_count'] > 0,
  'Query source became a homepage redirect or had no limitation warning',
);

$pdo->exec(
  "INSERT INTO pages (title,slug,content,status,author_id,created_at,updated_at) VALUES ('Existing page','123','Existing page content','published',1,'2025-01-01','2025-01-01')",
);
$collision = str_replace(
  'https://source.invalid/2025/01/02/collision-import/',
  'https://source.invalid/123/',
  bridgeItem('collision-import'),
);
$home = str_replace(
  'https://source.invalid/2025/01/02/source-home/',
  'https://source.invalid/',
  bridgeItem('source-home', 'page'),
);
$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
file_put_contents($fixture . '/uploads/temp/' . $file, bridgeXml($collision . $home));
bridgeRequest($file);
$collisionResult = bridgeRequest($file);
bridgeCheck(
  $pdo->query("SELECT COUNT(*) FROM redirects WHERE source_url IN ('/123','/')")->fetchColumn() ==
    0,
  'Bridge redirect would hide unrelated existing content or the homepage',
);
bridgeCheck($collisionResult['warning_count'] > 0, 'Redirect collision did not produce a warning');

$file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
$mixedXml =
  '<posts><post><title>typed-count-control</title><content>Keep</content></post><item><title>must-not-import-untyped</title><content>Not a typed record</content></item></posts>';
file_put_contents($fixture . '/uploads/temp/' . $file, $mixedXml);
bridgeCheck(
  voncms_wp_inspect_document($fixture . '/uploads/temp/' . $file)['stats']['posts'] === 1,
  'Mixed scan counted an untyped item',
);
$mixed = bridgeRequest($file);
bridgeCheck(
  $mixed['processed_total'] === 1 &&
    $pdo
      ->query("SELECT COUNT(*) FROM posts WHERE slug = 'must-not-import-untyped'")
      ->fetchColumn() == 0,
  'Importer counted or wrote an untyped item',
);
bridgeRequest($file);

foreach (['post', 'page'] as $zeroType) {
  $file = 'wp_import_' . bin2hex(random_bytes(16)) . '.xml';
  $zeroItem = str_replace(
    ['<title>0</title>', 'https://source.invalid/2025/01/02/0/'],
    [
      '<title>Different zero title</title>',
      'https://source.invalid/literal-zero-' . $zeroType . '/',
    ],
    bridgeItem('0', $zeroType),
  );
  file_put_contents($fixture . '/uploads/temp/' . $file, bridgeXml($zeroItem));
  bridgeRequest($file);
  bridgeRequest($file);
  $zeroTable = $zeroType === 'post' ? 'posts' : 'pages';
  $zeroRead = $pdo->prepare("SELECT id, title FROM $zeroTable WHERE slug = ?");
  $zeroRead->execute(['0']);
  $zeroRow = $zeroRead->fetch(PDO::FETCH_ASSOC);
  $zeroRead->closeCursor();
  bridgeCheck(
    is_array($zeroRow) && $zeroRow['title'] === 'Different zero title',
    'WordPress ' . $zeroType . ' import replaced literal zero with a title-derived slug',
  );
  $zeroDelete = $pdo->prepare("DELETE FROM $zeroTable WHERE id = ?");
  $zeroDelete->execute([$zeroRow['id']]);
  $zeroDelete->closeCursor();
  $zeroRead = null;
  $zeroDelete = null;
}

// Media Library alt text and captions follow the copied image without replacing local edits.
require_once $root . '/public/api/tools/wp_image_helper.php';
$pdo->exec(
  "CREATE TABLE media (id $identityColumn, filename TEXT, filepath VARCHAR(255), alt_text VARCHAR(255), caption TEXT, description TEXT)",
);
$mediaItem = simplexml_load_string(
  '<item xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:wp="http://wordpress.org/export/1.2/">' .
    '<title>photo</title><excerpt:encoded><![CDATA[ Tasik <a href="https://x.test">Kenyir</a> &amp; bukit ]]></excerpt:encoded>' .
    '<wp:postmeta><wp:meta_key>_wp_attached_file</wp:meta_key><wp:meta_value>a.jpg</wp:meta_value></wp:postmeta>' .
    '<wp:postmeta><wp:meta_key>_wp_attachment_image_alt</wp:meta_key><wp:meta_value><![CDATA[Bot <b>merah</b> &amp; "biru" — 中文]]></wp:meta_value></wp:postmeta></item>',
);
$mediaText = voncms_wp_attachment_text($mediaItem, voncms_wp_fields($mediaItem));
bridgeCheck(
  $mediaText === ['alt_text' => 'Bot merah & "biru" — 中文', 'caption' => 'Tasik Kenyir & bukit'],
  'WordPress attachment alt text or caption was not read as plain text',
);
$emptyItem = simplexml_load_string('<item><title>photo</title></item>');
bridgeCheck(
  voncms_wp_attachment_text($emptyItem, null) === ['alt_text' => '', 'caption' => ''],
  'An attachment without text must stay empty',
);
$mediaInsert = $pdo->prepare(
  'INSERT INTO media (filename, filepath, alt_text, caption) VALUES (?, ?, ?, ?)',
);
$mediaInsert->execute(['new.jpg', 'uploads/2026/12/new.jpg', null, '']);
$mediaInsert->execute(['edited.jpg', 'uploads/2026/12/edited.jpg', 'Edited here', null]);
$mediaInsert->execute(['other.jpg', 'uploads/2026/12/other.jpg', null, null]);
foreach (['', '/blog', '/uploads'] as $mediaBase) {
  save_imported_media_text($pdo, $mediaBase . '/uploads/2026/12/new.jpg', $mediaText);
}
save_imported_media_text($pdo, '/uploads/2026/12/edited.jpg', $mediaText);
save_imported_media_text($pdo, '/uploads/2026/12/other.jpg', ['alt_text' => '', 'caption' => '']);
save_imported_media_text($pdo, '/uploads/2026/12/missing.jpg', $mediaText);
$mediaRows = $pdo
  ->query('SELECT alt_text, caption FROM media ORDER BY id')
  ->fetchAll(PDO::FETCH_NUM);
bridgeCheck(
  $mediaRows === [
    [$mediaText['alt_text'], $mediaText['caption']],
    ['Edited here', $mediaText['caption']],
    [null, null],
  ],
  'Imported media text was lost, replaced a local edit or reached another image',
);
$longItem = simplexml_load_string(
  '<item xmlns:wp="http://wordpress.org/export/1.2/"><wp:postmeta><wp:meta_key>_wp_attachment_image_alt</wp:meta_key><wp:meta_value>' .
    str_repeat('é', 300) .
    '</wp:meta_value></wp:postmeta></item>',
);
bridgeCheck(
  voncms_wp_attachment_text($longItem, voncms_wp_fields($longItem))['alt_text'] ===
    str_repeat('é', 255),
  'Imported alt text exceeded the Media Library limit',
);
$importSource = (string) file_get_contents($root . '/public/api/tools/wp_import.php');
bridgeCheck(
  str_contains($importSource, 'save_imported_media_text('),
  'The attachment import no longer saves its alt text and caption',
);

echo 'WordPress Bridge runtime: ' .
  $checks .
  ' assertions passed.' .
  ($mysqlMode ? ' MySQL ' . $mysqlServer->getAttribute(PDO::ATTR_SERVER_VERSION) : '') .
  "\n";
$setting = null;
$pdo = null;
