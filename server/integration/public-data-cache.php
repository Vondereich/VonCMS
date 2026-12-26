<?php
declare(strict_types=1);

// Actual public projections and the file cache, isolated from every installed CMS.
if (PHP_SAPI !== 'cli') {
  http_response_code(403);
  exit('Forbidden');
}

$cacheFixture = sys_get_temp_dir() . '/voncms-public-data-' . bin2hex(random_bytes(8));
if (!mkdir($cacheFixture, 0700)) {
  throw new RuntimeException('Could not create cache fixture');
}
function voncms_public_cache_directory(): string
{
  return $GLOBALS['cacheFixture'];
}

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['SCRIPT_NAME'] = '/index.php';
$_SERVER['REQUEST_URI'] = '/qa';
require_once dirname(__DIR__, 2) . '/public/security.php';
require_once dirname(__DIR__, 2) . '/public/public_render_helper.php';
require_once dirname(__DIR__, 2) . '/public/api/public_cache_helper.php';

final class PublicDataCacheDb extends PDO
{
  public int $settingsReads = 0;
  public int $articleReads = 0;

  public function prepare(string $query, array $options = []): PDOStatement|false
  {
    if (
      str_contains(
        $query,
        'SELECT setting_group, setting_key, setting_value, setting_type FROM settings',
      )
    ) {
      $this->settingsReads++;
    } elseif (str_contains($query, 'SELECT p.id, p.title, p.slug, p.content,')) {
      $this->articleReads++;
    }
    return parent::prepare($query, $options);
  }
}

function cacheCheck(bool $condition, string $message): void
{
  if (!$condition) {
    throw new RuntimeException($message);
  }
}

try {
  $db = new PublicDataCacheDb('sqlite::memory:');
  $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
  $db->exec(
    'CREATE TABLE settings(setting_group TEXT, setting_key TEXT, setting_value TEXT, setting_type TEXT)',
  );
  $db->exec(
    'CREATE TABLE users(id INTEGER PRIMARY KEY, username TEXT, display_name TEXT, avatar TEXT)',
  );
  $db->exec('CREATE TABLE pages(id INTEGER PRIMARY KEY, slug TEXT, status TEXT)');
  $db->exec(
    'CREATE TABLE posts(id INTEGER PRIMARY KEY, title TEXT, slug TEXT, content TEXT, excerpt TEXT, author TEXT, author_id INTEGER, meta_description TEXT, keywords TEXT, image_url TEXT, category TEXT, created_at TEXT, updated_at TEXT, scheduled_at TEXT, published_at TEXT, status TEXT)',
  );
  $db->exec("INSERT INTO users VALUES(1, 'qa-author', 'QA Author', '/uploads/qa-avatar.png')");
  $db->exec("INSERT INTO pages VALUES(1, 'qa-page', 'published')");
  $insert = $db->prepare('INSERT INTO posts VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
  $add = static function (
    int $id,
    string $slug,
    string $status,
    ?string $scheduled = null,
    string $content = 'QA body',
  ) use ($insert): void {
    $insert->execute([
      $id,
      'QA ' . $id,
      $slug,
      $content,
      'Excerpt',
      'qa-author',
      1,
      'Meta',
      'keyword',
      '/uploads/qa.webp',
      'Tech',
      '2026-01-01 00:00:00',
      '2026-01-01 00:00:00',
      $scheduled,
      '2026-01-01 00:00:00',
      $status,
    ]);
  };
  $add(1, 'article', 'published');
  $add(2, 'draft', 'draft');
  $add(3, 'future', 'published', '2027-01-01 00:00:00');
  $add(4, '123', 'published');
  $add(5, 'large', 'published', null, str_repeat('x', 270000));
  $settings = $db->prepare('INSERT INTO settings VALUES(?,?,?,?)');
  foreach (
    [
      ['general', 'site_name', 'QA Site', 'string'],
      ['general', 'admin_profile', '{"name":"QA","email":"qa-private@example.invalid"}', 'json'],
      ['api', 'config', '{"apiKey":"QA_PRIVATE_SENTINEL"}', 'json'],
      [
        'navigation',
        'menu_items',
        '[{"url":"post:1","title":"Article"},{"url":"page:1","title":"Page"}]',
        'json',
      ],
      ['sidebar', 'layout', '[]', 'json'],
    ]
    as $setting
  ) {
    $settings->execute($setting);
  }

  // API and HTML use the same cache key and the same already-masked projection.
  $fresh = voncms_build_public_settings_projection($db);
  $freshJson = json_encode($fresh, JSON_THROW_ON_ERROR);
  $db->settingsReads = 0;
  $cold = voncms_get_cached_public_settings_projection($db);
  $warm = voncms_get_cached_public_settings_projection($db);
  cacheCheck($db->settingsReads === 1, 'Warm SSR repeated settings query');
  cacheCheck(
    json_encode($cold) === $freshJson && json_encode($warm) === $freshJson,
    'Settings projection changed on cache roundtrip',
  );
  cacheCheck(
    json_encode($warm['theme']) === '{}' && json_encode($warm['pluginConfig']) === '{}',
    'Empty maps lost their JSON object contract',
  );
  cacheCheck(
    voncms_public_cache_get(voncms_public_settings_cache_key(), 60) === $freshJson,
    'Guest API would read a different projection',
  );
  cacheCheck(
    !str_contains($freshJson, 'QA_PRIVATE_SENTINEL') &&
      !str_contains($freshJson, 'qa-private@example.invalid'),
    'Public settings contain private fields',
  );
  $db->exec("UPDATE settings SET setting_value='Changed Site' WHERE setting_key='site_name'");
  voncms_public_cache_clear();
  cacheCheck(
    voncms_get_cached_public_settings_projection($db)['siteName'] === 'Changed Site',
    'Settings remained stale after purge',
  );
  file_put_contents(
    voncms_public_cache_path(voncms_public_settings_cache_key()),
    '{"invalid":true}',
  );
  cacheCheck(
    voncms_get_cached_public_settings_projection($db)['siteName'] === 'Changed Site',
    'Malformed settings cache did not fall back',
  );

  $themeKeys = [
    'theme-default' => 'default',
    'theme-prism' => 'prism',
    'theme-techpress' => 'techpress',
    'theme-portfolio' => 'portfolio',
    'theme-digest' => 'digest',
    'theme-corporate-pro' => 'corporatePro',
  ];
  $themeCustomization = ['primaryColor' => '#123456'];
  foreach ($themeKeys as $themeKey) {
    $themeCustomization[$themeKey] = ['title' => $themeKey, 'showHero' => false];
  }
  $settings->execute(['theme', 'active_theme_id', 'theme-default', 'string']);
  $settings->execute(['theme', 'customization', json_encode($themeCustomization), 'json']);
  $switchTheme = $db->prepare(
    "UPDATE settings SET setting_value=? WHERE setting_key='active_theme_id'",
  );
  foreach (['', '/qa'] as $basePath) {
    foreach ($themeKeys as $themeId => $themeKey) {
      $switchTheme->execute([$themeId]);
      voncms_public_cache_clear();
      $context = static function (bool $cache) use ($db, $basePath): array {
        $value = voncms_load_public_runtime_context(
          $db,
          $basePath,
          'article',
          1,
          'https://example.test' . $basePath,
          'QA',
          'Description',
          $cache,
        );
        unset($value['publicContentCurrentTime']);
        return $value;
      };
      $freshContext = $context(false);
      $coldContext = $context(true);
      $warmContext = $context(true);
      cacheCheck(
        $warmContext['activeThemeId'] === $themeId &&
          $warmContext['themeCustomization'][$themeKey]['title'] === $themeKey &&
          json_encode($coldContext) === json_encode($freshContext) &&
          json_encode($warmContext) === json_encode($freshContext),
        'Cached SSR context drift for ' . $basePath . '/' . $themeId,
      );
    }
  }

  $post = static fn(string $token, bool $id = false): ?array => voncms_fetch_public_post(
    $db,
    $token,
    $id,
    '2026-12-21 04:00:00',
    "COALESCE(NULLIF(u.display_name, ''), u.username)",
    'u.display_name',
  );
  // Articles are read live: one indexed query costs less than keeping a file for each article.
  $filesBefore = glob($cacheFixture . '/*');
  $db->articleReads = 0;
  cacheCheck(
    $post('article')['content'] === 'QA body' &&
      strlen($post('large')['content']) === 270000 &&
      $post('missing') === null &&
      $db->articleReads === 3,
    'An article needed more than one database read',
  );
  cacheCheck(glob($cacheFixture . '/*') === $filesBefore, 'Opening articles wrote cache files');
  cacheCheck(
    $post('draft') === null && $post('future') === null,
    'A draft or future article is public',
  );
  $db->exec("UPDATE posts SET status='draft' WHERE id=1");
  cacheCheck($post('article') === null, 'An unpublished article is still public');
  $db->exec("UPDATE posts SET status='published', content='Edited body' WHERE id=1");
  cacheCheck($post('article')['content'] === 'Edited body', 'An edited article is still old');
  $db->exec('DELETE FROM posts WHERE id=1');
  cacheCheck($post('article') === null, 'A deleted article is still public');

  cacheCheck($post('123', true)['id'] === 4, 'Numeric legacy route did not fall back to slug');
  $add(123, 'new-id', 'published');
  cacheCheck(
    $post('123', true)['id'] === 123 && $post('123')['id'] === 4,
    'ID/slug identity drift after insertion',
  );
  // A mutation drops only the projections that read the changed records.
  $settingsKey = voncms_public_settings_cache_key();
  $listKey = voncms_public_cache_key('posts-list', ['page' => 1]);
  $scopes = [
    'page' => [$settingsKey => null, $listKey => '{"list":1}'],
    'user' => [$settingsKey => '{"settings":1}', $listKey => null],
    'settings' => [$settingsKey => null, $listKey => null],
    'all' => [$settingsKey => null, $listKey => null],
    'unknown-change' => [$settingsKey => null, $listKey => null],
  ];
  foreach ($scopes as $change => $expected) {
    voncms_public_cache_set($settingsKey, '{"settings":1}');
    voncms_public_cache_set($listKey, '{"list":1}');
    $purge = voncms_public_cache_clear($change);
    cacheCheck($purge['errors'] === [], 'Scoped purge failed: ' . $change);
    foreach ($expected as $key => $json) {
      cacheCheck(
        voncms_public_cache_get($key, 60) === $json,
        'Purge scope drift for ' . $change . '/' . $key,
      );
    }
  }

  // A rebuild that read the old record before a commit must not publish it after the purge.
  $record = 'old';
  $rebuild = static function (string $change) use (&$record, $listKey): array {
    return (array) voncms_public_cache_remember_array(
      $listKey,
      static function () use (&$record, $change): array {
        $seen = ['value' => $record];
        $record = 'new';
        voncms_public_cache_clear($change);
        return $seen;
      },
      static fn(array $cached): bool => true,
    );
  };
  voncms_public_cache_clear();
  cacheCheck($rebuild('user') === ['value' => 'old'], 'In-flight rebuild lost its own result');
  cacheCheck(
    voncms_public_cache_get($listKey, 60) === null,
    'A rebuild reintroduced an obsolete projection after the purge',
  );
  cacheCheck(
    $rebuild('page') === ['value' => 'new'] &&
      voncms_public_cache_get($listKey, 60) === '{"value":"new"}',
    'An unrelated purge discarded a valid rebuild',
  );

  // Unrelated rebuilds do not queue: each key has its own lock file.
  voncms_public_cache_clear();
  $held = voncms_public_cache_acquire_gate($listKey);
  cacheCheck(is_array($held), 'Per-key gate could not be acquired');
  $isFree = static function (string $key): bool {
    $handle = fopen(voncms_public_cache_gate_path($key), 'c+');
    $free = flock($handle, LOCK_EX | LOCK_NB);
    fclose($handle);
    return $free;
  };
  cacheCheck(!$isFree($listKey), 'Two rebuilds acquired the same key');
  cacheCheck($isFree($settingsKey), 'An unrelated key waited for the held rebuild');
  voncms_public_cache_release_gate($held);

  // Storage faults fail open to live reads and never serve an entry of unknown age.
  $siteName = static fn(): string => voncms_get_cached_public_settings_projection($db)['siteName'];
  $lockPath = voncms_public_cache_gate_path($settingsKey);
  if (is_file($lockPath)) {
    unlink($lockPath);
  }
  mkdir($lockPath);
  cacheCheck(
    $siteName() === 'Changed Site' && voncms_public_cache_get($settingsKey, 60) === null,
    'A failed rebuild lock did not fall back to a live read',
  );
  rmdir($lockPath);
  cacheCheck(
    $siteName() === 'Changed Site' && voncms_public_cache_get($settingsKey, 60) !== null,
    'Cache did not recover after the lock became available',
  );
  $generationPath = voncms_public_cache_generation_path('settings-public');
  unlink($generationPath);
  mkdir($generationPath);
  cacheCheck(
    voncms_public_cache_get($settingsKey, 60) === null && $siteName() === 'Changed Site',
    'An unreadable purge marker served or blocked the settings',
  );
  cacheCheck(
    in_array('cache-generation', voncms_public_cache_clear()['errors'], true),
    'A failed purge marker was not reported',
  );
  rmdir($generationPath);

  // Cleaning scans the whole folder, so a busy site must not pay for it on every write.
  voncms_public_cache_clear();
  $pruneMarker = $cacheFixture . '/.pruned';
  $oldFile = $cacheFixture . '/posts-list-' . str_repeat('a', 64) . '.json';
  $write = static function (int $markerAge) use ($pruneMarker, $listKey): void {
    touch($pruneMarker, time() - $markerAge);
    voncms_public_cache_set($listKey, '{"list":1}');
    clearstatcache();
  };
  touch($oldFile, time() - 120);
  $write(0);
  cacheCheck(is_file($oldFile), 'A write scanned the cache folder again within seconds');
  $write(10);
  cacheCheck(!is_file($oldFile), 'Expired cache files are never removed');
  touch($oldFile, time() - 120);
  $write(-3600);
  cacheCheck(!is_file($oldFile), 'A clock change stopped the cleaning');
  for ($i = 0; $i < 300; $i++) {
    touch($cacheFixture . '/posts-list-' . hash('sha256', (string) $i) . '.json', time() - 5);
  }
  $write(10);
  cacheCheck(
    count(glob($cacheFixture . '/*.json') ?: []) <= 251,
    'The cache folder exceeds its limit',
  );
  cacheCheck(
    voncms_public_cache_get($listKey, 60) === '{"list":1}',
    'Cleaning removed the entry that was just written',
  );

  echo "PASS Public data cache: shared settings/SSR queries, six-theme root/subfolder JSON parity, live article reads without cache files, per-change purge scope, obsolete in-flight rebuilds, per-key rebuild locks, storage faults, bounded cleanup, ID/slug precedence and protected inputs; disposable SQLite only.\n";
} finally {
  foreach (array_diff(scandir($cacheFixture) ?: [], ['.', '..']) as $entry) {
    $path = $cacheFixture . '/' . $entry;
    is_dir($path) ? rmdir($path) : unlink($path);
  }
  rmdir($cacheFixture);
}
