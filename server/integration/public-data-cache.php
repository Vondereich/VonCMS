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
  public int $visibilityReads = 0;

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
    } elseif (str_contains($query, 'SELECT p.id, p.slug, p.updated_at, p.created_at,')) {
      $this->visibilityReads++;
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

  $post = static fn(
    string $token,
    bool $id = false,
    bool $cache = true,
  ): ?array => voncms_fetch_public_post(
    $db,
    $token,
    $id,
    '2026-12-21 04:00:00',
    "COALESCE(NULLIF(u.display_name, ''), u.username)",
    'u.display_name',
    $cache,
  );
  $live = $post('article', false, false);
  $db->articleReads = 0;
  $db->visibilityReads = 0;
  cacheCheck($post('article') === $live, 'Cold post differs from live projection');
  cacheCheck($post('article') === $live, 'Warm post differs from live projection');
  cacheCheck(
    $db->articleReads === 1 && $db->visibilityReads === 1,
    'Warm article did not replace full-body query with the visibility guard',
  );
  cacheCheck(
    $post('draft') === null && $post('future') === null,
    'Protected or future content cached',
  );
  $missingKey = voncms_public_cache_key('post-public-row-v1', [
    'mode' => 'slug',
    'value' => 'missing',
  ]);
  cacheCheck(
    $post('missing') === null && voncms_public_cache_get($missingKey, 60) === null,
    'Missing article must not become a negative cache entry',
  );

  // Simulate a failed or skipped purge. A cached full article must never bypass live admission.
  $db->exec("UPDATE posts SET status='draft' WHERE id=1");
  cacheCheck(
    $post('article') === null,
    'Unpublished cached post escaped the live visibility guard',
  );
  $db->exec("UPDATE posts SET status='published', scheduled_at='2027-01-01 00:00:00' WHERE id=1");
  cacheCheck($post('article') === null, 'Future cached post escaped the live visibility guard');
  $db->exec(
    "UPDATE posts SET scheduled_at=NULL, content='Edited body', updated_at='2026-12-21 03:00:00' WHERE id=1",
  );
  cacheCheck(
    $post('article')['content'] === 'Edited body',
    'Live revision guard missed changed content',
  );
  $db->exec("UPDATE posts SET category='News' WHERE id=1");
  cacheCheck(
    $post('article')['category'] === 'News',
    'Live route guard missed a category change without a timestamp change',
  );
  $db->exec("UPDATE posts SET content='Same-second change' WHERE id=1");
  voncms_public_cache_clear();
  cacheCheck(
    $post('article')['content'] === 'Same-second change',
    'Existing write purge failed to invalidate cached article',
  );
  $db->exec("UPDATE users SET display_name='Changed author' WHERE id=1");
  voncms_public_cache_clear();
  cacheCheck(
    $post('article')['author_name'] === 'Changed author',
    'Profile mutation purge did not update author',
  );
  $db->exec('DELETE FROM posts WHERE id=1');
  cacheCheck($post('article') === null, 'Deleted cached article escaped the live guard');

  cacheCheck($post('123', true)['id'] === 4, 'Numeric legacy route did not fall back to slug');
  $add(123, 'new-id', 'published');
  cacheCheck(
    $post('123', true)['id'] === 123 && $post('123')['id'] === 4,
    'ID/slug identity drift after insertion',
  );
  $largeKey = voncms_public_cache_key('post-public-row-v1', ['mode' => 'slug', 'value' => 'large']);
  cacheCheck(
    strlen($post('large')['content']) === 270000 && voncms_public_cache_get($largeKey, 60) === null,
    'Oversized article must render without persisting a full cache file',
  );
  $db->exec("UPDATE posts SET status='published', scheduled_at=NULL WHERE id=3");
  voncms_public_cache_clear();
  cacheCheck($post('future')['id'] === 3, 'Newly published scheduled article remained unavailable');

  // A mutation drops only the projections that read the changed records.
  $settingsKey = voncms_public_settings_cache_key();
  $listKey = voncms_public_cache_key('posts-list', ['page' => 1]);
  $articleKey = voncms_public_cache_key('post-public-row-v1', [
    'mode' => 'slug',
    'value' => 'scope',
  ]);
  $scopes = [
    'page' => [$settingsKey => null, $listKey => '{"list":1}', $articleKey => '{"article":1}'],
    'user' => [$settingsKey => '{"settings":1}', $listKey => null, $articleKey => null],
    'settings' => [$settingsKey => null, $listKey => null, $articleKey => '{"article":1}'],
    'all' => [$settingsKey => null, $listKey => null, $articleKey => null],
    'unknown-change' => [$settingsKey => null, $listKey => null, $articleKey => null],
  ];
  foreach ($scopes as $change => $expected) {
    voncms_public_cache_set($settingsKey, '{"settings":1}');
    voncms_public_cache_set($listKey, '{"list":1}');
    voncms_public_cache_set($articleKey, '{"article":1}');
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
  $rebuild = static function (string $change) use (&$record, $articleKey): array {
    return (array) voncms_public_cache_remember_array(
      $articleKey,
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
    voncms_public_cache_get($articleKey, 60) === null,
    'A rebuild reintroduced an obsolete projection after the purge',
  );
  cacheCheck(
    $rebuild('page') === ['value' => 'new'] &&
      voncms_public_cache_get($articleKey, 60) === '{"value":"new"}',
    'An unrelated purge discarded a valid rebuild',
  );

  // Unrelated rebuilds do not queue. A busy article lookup, including a 404, reads live instead.
  voncms_public_cache_clear();
  $held = voncms_public_cache_acquire_gate($missingKey);
  cacheCheck(is_array($held), 'Per-key gate could not be acquired');
  cacheCheck(
    voncms_public_cache_acquire_gate($missingKey, false) === null,
    'Two rebuilds acquired the same key',
  );
  $other = voncms_public_cache_acquire_gate($settingsKey, false);
  cacheCheck(is_array($other), 'An unrelated key waited for the held rebuild');
  voncms_public_cache_release_gate($other);
  $db->articleReads = 0;
  cacheCheck(
    $post('missing') === null && $db->articleReads === 1,
    'A missing article waited for another request',
  );
  $busyKey = voncms_public_cache_key('post-public-row-v1', ['mode' => 'slug', 'value' => 'future']);
  $busy = voncms_public_cache_acquire_gate($busyKey);
  cacheCheck(
    $post('future')['id'] === 3 && voncms_public_cache_get($busyKey, 60) === null,
    'A busy article must read live without storing a competing entry',
  );
  voncms_public_cache_release_gate($busy);
  voncms_public_cache_release_gate($held);

  // Storage faults fail open to live reads and never serve an entry of unknown age.
  $lockPath = voncms_public_cache_gate_path($busyKey);
  unlink($lockPath);
  mkdir($lockPath);
  cacheCheck(
    $post('future')['id'] === 3 && voncms_public_cache_get($busyKey, 60) === null,
    'A failed rebuild lock did not fall back to a live read',
  );
  rmdir($lockPath);
  cacheCheck(
    $post('future')['id'] === 3 && voncms_public_cache_get($busyKey, 60) !== null,
    'Cache did not recover after the lock became available',
  );
  $generationPath = voncms_public_cache_generation_path('post-public-row-v1');
  unlink($generationPath);
  mkdir($generationPath);
  cacheCheck(
    voncms_public_cache_get($busyKey, 60) === null && $post('future')['id'] === 3,
    'An unreadable purge marker served or blocked an article',
  );
  cacheCheck(
    in_array('cache-generation', voncms_public_cache_clear()['errors'], true),
    'A failed purge marker was not reported',
  );
  rmdir($generationPath);

  echo "PASS Public data cache: shared settings/SSR queries, six-theme root/subfolder JSON parity, warm full-body avoidance with live visibility guard, per-change purge scope, obsolete in-flight rebuilds, per-key rebuild locks, storage faults, ID/slug precedence, protected/expired and oversized inputs; disposable SQLite only.\n";
} finally {
  foreach (array_diff(scandir($cacheFixture) ?: [], ['.', '..']) as $entry) {
    $path = $cacheFixture . '/' . $entry;
    is_dir($path) ? rmdir($path) : unlink($path);
  }
  rmdir($cacheFixture);
}
