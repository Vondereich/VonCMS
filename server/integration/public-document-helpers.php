<?php
/** Runtime contract for the builders and static pages that index.php prints. No database or site files. */
define('VONCMS_CORE_LOADED', true);
[, $publicDirectory] = $argv;
$_SERVER['SCRIPT_FILENAME'] = $publicDirectory . '/index.php';
require $publicDirectory . '/core/DataBoundary.php';
require $publicDirectory . '/core/ResponseHelper.php';
require $publicDirectory . '/document_shell_helper.php';
require $publicDirectory . '/document_seo_helper.php';
require $publicDirectory . '/public_render_helper.php';

$checks = 0;
$same = static function (mixed $expected, mixed $actual, string $label) use (&$checks): void {
  $checks++;
  if ($expected !== $actual) {
    fwrite(STDERR, $label . ': ' . json_encode([$expected, $actual]));
    exit(1);
  }
};
$print = static function (callable $render): string {
  ob_start();
  $render();
  return str_replace("\r\n", "\n", (string) ob_get_clean());
};

foreach (
  [
    ['tok-1', 'tok-1'],
    ['<meta name="google-site-verification" content="tok-1" />', 'tok-1'],
    ["<meta content='tok-2'>", 'tok-2'],
    ['content=""', 'content=""'],
  ]
  as [$input, $expected]
) {
  $same($expected, voncms_extract_verification_content($input), 'verification ' . $input);
}
foreach (
  [
    ['pub-1234567890123456', 'ca-pub-1234567890123456'],
    ['ca-pub-1234567890123456', 'ca-pub-1234567890123456'],
    ['google.com, pub-1234567890123456, DIRECT, f08c47fec0942fa0', 'ca-pub-1234567890123456'],
    ['<meta content="ca-pub-1234567890123456">', 'ca-pub-1234567890123456'],
    ['PUB-12', 'ca-pub-12'],
    ['other', 'other'],
  ]
  as [$input, $expected]
) {
  $same($expected, voncms_normalize_adsense_publisher($input), 'publisher ' . $input);
}
$googleCodes = json_decode((string) file_get_contents(__DIR__ . '/google-code-cases.json'), true);
foreach ($googleCodes['searchConsole'] as $input => $expected) {
  $same($expected, voncms_extract_verification_content((string) $input), 'pasted ' . $input);
}
foreach ($googleCodes['adsense'] as $input => $expected) {
  $same($expected, voncms_normalize_adsense_publisher((string) $input), 'pasted ' . $input);
}

$post = ResponseHelper::normalizeContentAuthor([
  'id' => 7,
  'title' => 'A &amp; B',
  'slug' => 'a-b',
  'content' => '<p>Body text</p>',
  'excerpt' => 'Excerpt',
  'meta_description' => '',
  'image_url' => '',
  'category' => null,
  'author' => 'owner',
  'author_id' => 9,
  'author_username' => 'owner',
  'author_name' => 'Owner Name',
  'author_display_name' => 'Owner Name',
  'created_at' => '2025-01-01 00:00:00',
  'updated_at' => '2025-02-02 00:00:00',
  'published_at' => '2025-01-03 00:00:00',
]);
$same(
  ['seoTitle' => 'A & B | Site', 'seoDescription' => 'Excerpt', 'seoImage' => ''],
  voncms_build_content_document_seo($post, 'Site', 'Site description'),
  'content metadata',
);
$same(
  'Site description',
  voncms_build_content_document_seo(['title' => 'T'], 'Site', 'Site description')['seoDescription'],
  'site description fallback',
);

$profile = voncms_build_profile_document_seo(
  ['username' => 'Jo Doe', 'display_name' => '', 'avatar' => '', 'bio' => ''],
  'Site',
  'Site',
  'https://example.test/blog',
);
$same('Jo Doe | Site', $profile['seoTitle'], 'profile title');
$same('Profile of Jo Doe on Site', $profile['seoDescription'], 'profile description');
$same('https://example.test/blog/profile/Jo%20Doe', $profile['seoUrl'], 'profile URL');
$same('ProfilePage', $profile['schemaData']['@type'], 'profile schema');
$same(false, isset($profile['schemaData']['mainEntity']['image']), 'empty profile image');

$state = voncms_build_initial_content_state('news/a-b', $post, 'post', __DIR__ . '/missing/');
$same(
  ['loaded', 'post', 'a-b', null],
  [$state['status'], $state['contentType'], $state['slug'], $state['page']],
  'post state',
);
$same(false, array_key_exists('author_id', $state['post']), 'post internal author ID');
$same('Uncategorized', $state['post']['category'], 'post category fallback');
$same('2025-01-01 00:00:00', $state['post']['created_at'], 'post created date');
$same('2025-02-02 00:00:00', $state['post']['updated_at'], 'post updated date');
$same('2025-01-03 00:00:00', $state['post']['published_at'], 'post published date');
$state = voncms_build_initial_content_state('a-b', $post, 'page', __DIR__ . '/missing/');
$same(['page', null], [$state['contentType'], $state['post']], 'page state');
$same(false, array_key_exists('author_id', $state['page']), 'page internal author ID');
$same('2025-02-02 00:00:00', $state['page']['updated_at'], 'page updated date');

// Article images: real upload sizes travel beside the saved content, never inside it.
$uploads = sys_get_temp_dir() . '/voncms-image-sizes-' . bin2hex(random_bytes(6)) . '/';
mkdir($uploads . '2026/12', 0700, true);
$png = static fn(int $width, int $height): string => "\x89PNG\r\n\x1a\n" .
  pack('N', 13) .
  'IHDR' .
  pack('NNC5', $width, $height, 8, 6, 0, 0, 0) .
  pack('N', 0);
file_put_contents($uploads . '2026/12/wide.png', $png(1200, 675));
file_put_contents($uploads . '2026/12/tall photo.png', $png(400, 800));
file_put_contents($uploads . '2026/12/broken.png', 'not an image');
$same([], voncms_content_image_sizes('<p>No images</p>', $uploads), 'no images');
$content =
  '<p><img src="/uploads/2026/12/wide.png" alt="a > b"><img class="x" src=\'https://site.test/blog/uploads/2026/12/tall%20photo.png?a=1&amp;b=2\'>' .
  '<img src="/uploads/2026/12/broken.png"><img src="/uploads/2026/12/gone.png"><img src="https://cdn.test/other.png">' .
  '<img src="/uploads/../../secret.png"><img data-src="/uploads/2026/12/wide.png"><IMG SRC="/uploads/2026/12/wide.png"></p>';
$sizes = [
  '/uploads/2026/12/wide.png' => [1200, 675],
  'https://site.test/blog/uploads/2026/12/tall%20photo.png?a=1&b=2' => [400, 800],
];
$same($sizes, voncms_content_image_sizes($content, $uploads), 'image sizes');
$row = ['content' => $content] + $post;
foreach (['post', 'page'] as $type) {
  $state = voncms_build_initial_content_state('a-b', $row, $type, $uploads);
  $same($sizes, $state[$type]['contentImageSizes'], $type . ' image sizes');
  $same($content, $state[$type]['content'], $type . ' content stays as saved');
}
$state = voncms_build_initial_content_state('a-b', $post, 'post', $uploads);
$same(false, array_key_exists('contentImageSizes', $state['post']), 'no size field without images');
foreach (glob($uploads . '2026/12/*') ?: [] as $file) {
  unlink($file);
}
rmdir($uploads . '2026/12');
rmdir($uploads . '2026');
rmdir($uploads);

// Visitors and bots without JavaScript read the article from this projection.
foreach (
  [
    'saved image' => [
      '<p><img src="/site/uploads/a.jpg" alt="A &quot;red&quot; car" width="800" height="450" style="float:left" onerror="alert(1)" class="x"></p>',
      '<p><img src="/site/uploads/a.jpg" alt="A &quot;red&quot; car" width="800" height="450"></p>',
    ],
    'relative address' => ['<img src="uploads/a.jpg">', '<img src="/site/uploads/a.jpg" alt="">'],
    'other site' => [
      '<img src="https://img.example/a.jpg?w=1&amp;h=2" alt="x">',
      '<img src="https://img.example/a.jpg?w=1&amp;h=2" alt="x">',
    ],
    'loose sizes' => ['<img src="/a.jpg" width="50%" height="0">', '<img src="/a.jpg" alt="">'],
    'script address' => ['<p>a<img src="javascript:alert(1)">b</p>', '<p>ab</p>'],
    'hidden script address' => ["<p>a<img src=\"java\tscript:alert(1)\">b</p>", '<p>ab</p>'],
    'inline data' => ['<p>a<img src="data:image/png;base64,AAAA">b</p>', '<p>ab</p>'],
    'protocol-relative' => ['<p>a<img src="//evil.example/a.jpg">b</p>', '<p>ab</p>'],
    'backslash' => ['<p>a<img src="/\\evil.example/a.jpg">b</p>', '<p>ab</p>'],
    'credentials' => ['<p>a<img src="https://u:p@evil.example/a.jpg">b</p>', '<p>ab</p>'],
    'caption' => [
      '<figure class="x"><a href="/full"><img src="/a.jpg" alt="A"></a><figcaption>Source: <em>QA</em></figcaption></figure>',
      '<figure><a href="/full"><img src="/a.jpg" alt="A"></a><figcaption>Source: <em>QA</em></figcaption></figure>',
    ],
    'YouTube video' => [
      '<div><iframe src="https://www.youtube-nocookie.com/embed/abcDEF_-123?start=4" title="Launch &amp; test" onload="x()"></iframe></div>',
      '<div><a href="https://www.youtube.com/watch?v=abcDEF_-123">Video: Launch &amp; test</a><br></div>',
    ],
    'Vimeo video' => [
      '<iframe src="https://player.vimeo.com/video/12345"></iframe>',
      '<a href="https://vimeo.com/12345">Video: vimeo.com</a><br>',
    ],
    'other embed' => [
      '<iframe src="https://maps.example/embed?a=1&amp;b=2"></iframe>',
      '<a href="https://maps.example/embed?a=1&amp;b=2">Embedded content: maps.example</a><br>',
    ],
    'uploaded video' => [
      '<video controls><source src="uploads/a.mp4"><p>Old browser</p></video>',
      '<a href="/site/uploads/a.mp4">Video: a.mp4</a><br>',
    ],
    'YouTube playlist' => [
      '<iframe src="https://www.youtube.com/embed/videoseries?list=PL_abc-1"></iframe>',
      '<a href="https://www.youtube.com/playlist?list=PL_abc-1">Video: youtube.com</a><br>',
    ],
    'YouTube live channel' => [
      '<iframe src="https://www.youtube.com/embed/live_stream?channel=UC1"></iframe>',
      '<a href="https://www.youtube.com/embed/live_stream?channel=UC1">Video: youtube.com</a><br>',
    ],
    'unlisted Vimeo video' => [
      '<iframe src="https://player.vimeo.com/video/12345?h=ab12cd&amp;x=1"></iframe>',
      '<a href="https://vimeo.com/12345/ab12cd">Video: vimeo.com</a><br>',
    ],
    'space in a file name' => [
      '<img src="/uploads/my photo.jpg" alt="">',
      '<img src="/uploads/my%20photo.jpg" alt="">',
    ],
    'unsafe embeds' => [
      '<iframe src="javascript:alert(1)"></iframe><iframe srcdoc="<b>x</b>"></iframe><video src="data:video/mp4;base64,AA"></video>',
      '',
    ],
    'list that continues its numbers' => [
      '<ol start="4" class="x"><li>Four</li></ol><ol start="x"><li>One</li></ol>',
      '<ol start="4"><li>Four</li></ol><ol><li>One</li></ol>',
    ],
    'table' => [
      '<table class="x"><caption>Prices</caption><thead><tr><th colspan="2" scope="col">Item</th></tr></thead><tbody><tr><td>Rice</td><td rowspan="x">RM5</td></tr></tbody></table>',
      '<table><caption>Prices</caption><thead><tr><th colspan="2">Item</th></tr></thead><tbody><tr><td>Rice</td><td>RM5</td></tr></tbody></table>',
    ],
  ]
  as $label => [$input, $expected]
) {
  $same(
    $expected,
    voncms_render_noscript_post_content($input, '/site/'),
    'no-JavaScript ' . $label,
  );
}
$heroPost = ['title' => 'Tom &amp; "Jerry"', 'image_url' => 'uploads/2026/12/hero.jpg'];
$heroHtml = '<p><img src="/site/uploads/2026/12/hero.jpg" alt="Tom &amp; &quot;Jerry&quot;"></p>';
$external = ['title' => 'T', 'image_url' => 'https://img.example/a.jpg?x=1&y=2'];
$externalText = '<p><img src="https://img.example/a.jpg?x=1&amp;y=2" alt=""></p>';
$otherText = '<p><img src="/site/uploads/2025/12/hero.jpg" alt=""></p>';
foreach (
  [
    'featured image' => [$heroPost, '<p>Text</p>', $heroHtml . '<p>Text</p>'],
    // The saved address can keep an old domain, so the working featured address replaces it.
    'same upload in the text' => [
      $heroPost,
      '<p>a</p><p><img src="http://old.example/uploads/2026/12/hero.jpg" alt="Mine"></p>',
      '<p>a</p><p><img src="/site/uploads/2026/12/hero.jpg" alt="Mine"></p>',
    ],
    'other upload in the text' => [$heroPost, $otherText, $heroHtml . $otherText],
    'same external image in the text' => [$external, $externalText, $externalText],
    'image code shown as text' => [
      $heroPost,
      '<p>&lt;img src="/site/uploads/2026/12/hero.jpg"&gt;</p>',
      $heroHtml . '<p>&lt;img src="/site/uploads/2026/12/hero.jpg"&gt;</p>',
    ],
    'no featured image' => [['title' => 'T', 'image_url' => ''], '<p>Text</p>', '<p>Text</p>'],
    'unsafe featured image' => [
      ['title' => 'T', 'image_url' => 'javascript:alert(1)'],
      '<p>Text</p>',
      '<p>Text</p>',
    ],
  ]
  as $label => [$input, $content, $expected]
) {
  $same(
    $expected,
    voncms_add_noscript_featured_image($content, $input, '/site/'),
    'hero ' . $label,
  );
}

// Reading details, listings, profiles and missing pages for the same visitors.
$dated = ['created_at' => '2026-12-05 09:07:00'];
foreach (
  [
    'month_day_year_long' => 'December 5, 2026',
    'month_day_year_short' => 'Dec 5, 2026',
    'day_month_year_long' => '5 December 2026',
    'day_month_year_short' => '5 Dec 2026',
    'day_month_year_numeric' => '05/12/2026',
    'month_day_year_numeric' => '12/05/2026',
    'iso' => '2026-12-05',
    'unknown' => 'December 5, 2026',
  ]
  as $format => $expected
) {
  $same(
    '<time datetime="' . date('c', strtotime('2026-12-05 09:07:00')) . '">' . $expected . '</time>',
    voncms_noscript_time('2026-12-05 09:07:00', $format),
    'date ' . $format,
  );
}
$same('', voncms_noscript_time('not a date', 'iso'), 'broken date');
$same('', voncms_noscript_time(null, 'iso'), 'missing date');

$byline =
  [
    'author_name' => 'Aina &amp; Co',
    'author_username' => 'aina b',
    'author_has_profile' => true,
    'category' => 'Nasional &amp; Dunia',
    'updated_at' => '2026-12-06 10:00:00',
  ] + $dated;
$published = voncms_noscript_time('2026-12-05 09:07:00', 'iso');
$updated = voncms_noscript_time('2026-12-06 10:00:00', 'iso');
$category = '<a href="/site/?category=Nasional%20%26%20Dunia">Nasional &amp; Dunia</a>';
foreach (
  [
    'complete' => [
      $byline,
      'By <a href="/site/profile/aina%20b" rel="author">Aina &amp; Co</a> · Published ' .
      $published .
      ' · Updated ' .
      $updated .
      ' · ' .
      $category,
    ],
    'same day edit' => [
      ['updated_at' => '2026-12-05 11:00:00', 'category' => ''] + $byline,
      'By <a href="/site/profile/aina%20b" rel="author">Aina &amp; Co</a> · Published ' .
      $published,
    ],
    'former author' => [
      ['author_has_profile' => false, 'updated_at' => null, 'category' => null] + $byline,
      'By Aina &amp; Co · Published ' . $published,
    ],
    'publication time wins' => [
      ['published_at' => '2026-12-06 10:00:00', 'author_name' => '', 'category' => ''] + $byline,
      'Published ' . $updated,
    ],
    'markup in a name' => [
      [
        'author_name' => '<b onclick="x">A</b>',
        'author_has_profile' => false,
        'category' => '"><i>',
      ],
      'By &lt;b onclick=&quot;x&quot;&gt;A&lt;/b&gt; · <a href="/site/?category=%22%3E%3Ci%3E">&quot;&gt;&lt;i&gt;</a>',
    ],
  ]
  as $label => [$input, $expected]
) {
  $same(
    '<p class="voncms-noscript-meta">' . $expected . '</p>',
    voncms_render_noscript_byline($input, '/site/', 'iso'),
    'byline ' . $label,
  );
}
$same('', voncms_render_noscript_byline([], '/site/', 'iso'), 'byline without details');

$item = [
  'title' => 'A &amp; <b>',
  'url' => '/a-b',
  'image_url' => 'uploads/a.jpg',
  'excerpt' => '<p>Hi</p>',
];
$same(
  '<article class="voncms-noscript-item"><img src="/site/uploads/a.jpg" alt="A &amp; &lt;b&gt;"><h2><a href="/site/a-b">A &amp; &lt;b&gt;</a></h2><p class="voncms-noscript-meta">Published ' .
    $published .
    '</p><p>Hi</p></article>',
  voncms_render_noscript_item($item + $dated, '/site/', 'iso'),
  'listing item',
);
$same(
  '<article class="voncms-noscript-item"><h2><a href="/x">X</a></h2></article>',
  voncms_render_noscript_item(
    ['title' => 'X', 'url' => '/x', 'image_url' => 'javascript:1'],
    '/',
    'iso',
  ),
  'bare listing item',
);

$same('', voncms_render_noscript_categories([], '/site/'), 'no categories');
// Sign-in, installer and dashboard need JavaScript. Without it they must say so, not stay blank.
foreach (
  [
    ['login', 'to sign in.', true],
    ['admin/posts', 'to sign in.', true],
    ['Install', 'to install VonCMS.', false],
  ]
  as [$route, $purpose, $home]
) {
  ob_start();
  voncms_render_noscript_script_required('/a"b/', $route);
  $notice = (string) ob_get_clean();
  $same(
    [true, true, $home, false],
    [
      str_contains($notice, '<h1>JavaScript is off</h1>'),
      str_contains($notice, 'then reload this page ' . $purpose),
      str_contains($notice, 'href="/a&quot;b/"'),
      str_contains($notice, '/a"b/'),
    ],
    'JavaScript notice for ' . $route,
  );
}
$same(
  '<nav class="voncms-noscript-categories" aria-label="Categories"><a href="/site/">Home</a><a href="/site/?category=News">News</a></nav>',
  voncms_render_noscript_categories(['News', '', ['x']], '/site/'),
  'category links',
);
$same(
  51,
  substr_count(voncms_render_noscript_categories(range(1, 200), '/'), '<a '),
  'bounded category links',
);

$profileHtml = $print(
  static fn() => voncms_render_noscript_profile(
    [
      'username' => 'aina',
      'display_name' => 'Aina &amp; Co',
      'avatar' => '/site/uploads/me.jpg',
      'bio' => "Writer <script>x</script>\nof news",
      'email' => 'secret@example.test',
      'role' => 'Admin',
    ],
    [$item + $dated],
    '/site/',
    'iso',
  ),
);
foreach (
  [
    '<h1>Aina &amp; Co</h1>',
    '<img class="voncms-noscript-avatar" src="/site/uploads/me.jpg" alt="Aina &amp; Co">',
    'Writer',
    'of news',
    '<a href="/site/a-b">',
  ]
  as $marker
) {
  $same(true, str_contains($profileHtml, $marker), 'profile ' . $marker);
}
foreach (['secret@example.test', 'Admin', '<script'] as $private) {
  $same(false, str_contains($profileHtml, $private), 'profile hides ' . $private);
}
$bareProfile = $print(
  static fn() => voncms_render_noscript_profile(['username' => 'aina'], [], '/', 'iso'),
);
$same(true, str_contains($bareProfile, '<h1>aina</h1>'), 'profile without details');
$same(false, str_contains($bareProfile, 'Latest articles'), 'profile without articles');

$missing = $print(static fn() => voncms_render_noscript_not_found('/site/'));
$same(true, str_contains($missing, '<h1>Page not found</h1>'), 'missing page heading');
$same(true, str_contains($missing, 'href="/site/"'), 'missing page home link');

$pdo = new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, username TEXT)');
$pdo->exec(
  'CREATE TABLE posts (id INTEGER PRIMARY KEY, title TEXT, slug TEXT, content TEXT, excerpt TEXT, image_url TEXT, category TEXT, author_id INTEGER, status TEXT, scheduled_at TEXT, published_at TEXT, created_at TEXT, updated_at TEXT)',
);
$pdo->exec("INSERT INTO users VALUES (1, 'aina'), (2, 'other')");
$insert = $pdo->prepare(
  "INSERT INTO posts (slug, title, content, author_id, status, scheduled_at, created_at) VALUES (?, ?, 'Body', ?, ?, ?, ?)",
);
foreach (
  [
    ['old', 1, 'published', null, '2026-12-01 00:00:00'],
    ['new', 1, 'published', null, '2026-12-03 00:00:00'],
    ['draft', 1, 'draft', null, '2026-12-04 00:00:00'],
    ['future', 1, 'published', '2030-01-01 00:00:00', '2026-12-04 00:00:00'],
    ['theirs', 2, 'published', null, '2026-12-04 00:00:00'],
  ]
  as [$slug, $author, $status, $scheduled, $created]
) {
  $insert->execute([$slug, $slug, $author, $status, $scheduled, $created]);
}
$profilePosts = static fn(int $limit = 10): array => array_column(
  voncms_fetch_public_profile_posts($pdo, 'aina', '2026-12-25 00:00:00', 'slug', $limit),
  'url',
);
$same(['/new', '/old'], $profilePosts(), 'profile lists only its published articles, newest first');
$same(['/new'], $profilePosts(1), 'profile article limit');

foreach (
  [
    ['voncms_render_maintenance_page', '<title>Site Maintenance</title>'],
    ['voncms_render_database_error_page', '<title>Database Error</title>'],
    ['voncms_render_content_unavailable_page', '<meta name="robots" content="noindex, nofollow">'],
  ]
  as [$page, $marker]
) {
  $html = $print($page);
  $same(1, preg_match('/^\s*<!doctype html>.*<\/html>\s*$/is', $html), $page . ' document');
  $same(true, str_contains($html, $marker), $page . ' marker');
}
$css = $print('voncms_render_critical_shell_styles');
$same(1, preg_match('/^  <style>\n.*\n  <\/style>\n$/s', $css), 'critical styles boundary');
$same(200, http_response_code() ?: 200, 'helpers never choose a status');
echo "Public document helpers: {$checks} checks";
