<?php
/** Runtime contract for the builders and static pages that index.php prints. No database or site files. */
define('VONCMS_CORE_LOADED', true);
[, $publicDirectory] = $argv;
$_SERVER['SCRIPT_FILENAME'] = $publicDirectory . '/index.php';
require $publicDirectory . '/core/DataBoundary.php';
require $publicDirectory . '/core/ResponseHelper.php';
require $publicDirectory . '/document_shell_helper.php';
require $publicDirectory . '/document_seo_helper.php';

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
