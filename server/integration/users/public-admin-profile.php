<?php

// Run the production projection and renderer with synthetic, in-memory settings.
define('VONCMS_CORE_LOADED', true);
$GLOBALS['voncms_publication_capability_cache'] = [];
$root = dirname(__DIR__, 3);
require $root . '/public/core/DataBoundary.php';
require $root . '/public/core/ResponseHelper.php';
require $root . '/public/public_render_helper.php';

function is_https(): bool
{
  return false;
}

// Sessions, rate limiting and HTTP admission are outside this CLI fixture.
$security = (string) file_get_contents($root . '/public/security.php');
$classStart = strpos($security, 'class SecurityHelper');
$classEnd = strpos($security, "if (!function_exists('voncms_apply_site_timezone'))");
if ($classStart === false || $classEnd === false || $classStart >= $classEnd) {
  throw new RuntimeException('Could not load the production settings mask.');
}
eval(substr($security, $classStart, $classEnd - $classStart));

function verify_profile_fixture(bool $result, string $message): void
{
  if (!$result) {
    throw new RuntimeException($message);
  }
}

function render_profile_fixture_settings(string $root, array $publicSettingsSnapshot): array
{
  $index = (string) file_get_contents($root . '/public/index.php');
  $assignment = 'window.__INITIAL_SETTINGS__ = ';
  $start = strpos($index, $assignment);
  $end = $start === false ? false : strpos($index, '?>;', $start);
  if ($start === false || $end === false) {
    throw new RuntimeException('Could not find the production settings bootstrap.');
  }
  $activeThemeId = 'theme-default';
  $articleSchemaType = 'Article';
  $permalinkStructureValue = 'slug';
  $timeZoneValue = 'UTC';
  $dateFormatValue = 'month_day_year_long';
  $publicListingLimit = 6;
  $discussionEnabledValue = true;
  ob_start();
  try {
    eval('?>' . substr($index, $start, $end + 3 - $start));
    $script = (string) ob_get_contents();
  } finally {
    ob_end_clean();
  }
  return json_decode(substr($script, strlen($assignment), -1), true, flags: JSON_THROW_ON_ERROR);
}

$pdo = new PDO('sqlite::memory:');
$pdo->sqliteCreateCollation('fixture_accent_insensitive', static function (
  string $left,
  string $right,
): int {
  $normalize = static fn(string $text): string => str_replace(
    'é',
    'e',
    mb_strtolower($text, 'UTF-8'),
  );
  return strcmp($normalize($left), $normalize($right));
});
$pdo->exec(
  'CREATE TABLE settings (setting_group TEXT, setting_key TEXT, setting_value TEXT, setting_type TEXT)',
);
$pdo->exec('CREATE TABLE posts (category TEXT, status TEXT, scheduled_at TEXT)');
$pdo->exec(
  'CREATE TABLE users (username TEXT COLLATE fixture_accent_insensitive, display_name TEXT, avatar TEXT, bio TEXT)',
);
$pdo->exec("INSERT INTO users VALUES ('registered', 'Registered User', '', 'Regular bio')");
$pdo->exec("INSERT INTO users VALUES ('Cafe', 'Registered Cafe', '', 'Account bio')");
$email = 'qa-private-profile@example.invalid';
$name = 'Skrip Global Media Team';
$persona = ['name' => $name, 'bio' => 'Fixture bio', 'avatar' => '/uploads/qa-avatar.png'];
$save = $pdo->prepare("INSERT INTO settings VALUES (?, ?, ?, 'json')");
$save->execute(['general', 'admin_profile', '{}']);
$save->execute(['sidebar', 'layout', '[]']);
$update = $pdo->prepare(
  "UPDATE settings SET setting_value = ? WHERE setting_key = 'admin_profile'",
);
$widgets = $pdo->prepare("UPDATE settings SET setting_value = ? WHERE setting_group = 'sidebar'");
$stored = $pdo->prepare("SELECT setting_value FROM settings WHERE setting_key = 'admin_profile'");
$index = (string) file_get_contents($root . '/public/index.php');
verify_profile_fixture(
  preg_match('/^\s*\$profilePath = [^\r\n]+;/m', $index, $profilePathAssignment) === 1,
  'Could not find the production canonical profile path.',
);

foreach (
  [
    'empty' => [[], null],
    'bio only' => [
      ['bio' => $persona['bio']],
      ['name' => '', 'bio' => $persona['bio'], 'avatar' => ''],
    ],
    'named' => [$persona + ['email' => $email], $persona],
    'email only' => [['email' => $email], null],
  ]
  as $case => [$fields, $card]
) {
  $update->execute([json_encode($fields, JSON_THROW_ON_ERROR)]);
  foreach (
    [
      [[['type' => 'trending']], false],
      [[['type' => 'profile', 'isVisible' => false]], false],
      [[['type' => 'profile', 'isVisible' => true]], true],
      [[['type' => 'profile']], true],
    ]
    as [$layout, $visible]
  ) {
    $widgets->execute([json_encode($layout, JSON_THROW_ON_ERROR)]);
    $settings = voncms_build_public_settings_projection($pdo);
    foreach ([$settings, render_profile_fixture_settings($root, $settings)] as $projected) {
      $expected = $visible ? $card : null;
      verify_profile_fixture(
        array_key_exists('adminProfile', $projected) === ($expected !== null) &&
          ($projected['adminProfile'] ?? null) === $expected &&
          !str_contains(json_encode($projected, JSON_THROW_ON_ERROR), $email),
        'Wrong public Profile Card projection: ' . $case,
      );
    }
    verify_profile_fixture(
      voncms_resolve_public_profile($pdo, $name) === null &&
        voncms_resolve_public_profile($pdo, 'Admin') === null,
      'About Card created a public profile route: ' . $case,
    );
  }
  $stored->execute();
  verify_profile_fixture(
    json_decode((string) $stored->fetchColumn(), true) === $fields,
    'Public reads modified the stored profile.',
  );
}

$update->execute([json_encode(['name' => 'ADMIN', 'bio' => 'Persona bio'])]);
verify_profile_fixture(
  voncms_resolve_public_profile($pdo, 'ADMIN') === null,
  'A configured Admin spelling recreated the removed alias.',
);
$pdo->exec("INSERT INTO users VALUES ('Admin', 'Registered Admin', '', 'Registered bio')");
$admin = voncms_resolve_public_profile($pdo, 'Admin');
verify_profile_fixture(
  ($admin['username'] ?? null) === 'Admin' &&
    !isset($admin['alias']) &&
    $admin['bio'] === 'Registered bio',
  'A real legacy Admin account lost its profile.',
);
$update->execute([json_encode(['name' => 'REGISTERED', 'bio' => 'Unrelated persona'])]);
$collision = voncms_resolve_public_profile($pdo, 'REGISTERED');
$profileUser = $collision;
eval($profilePathAssignment[0]);
verify_profile_fixture(
  ($collision['username'] ?? null) === 'registered' &&
    $collision['bio'] === 'Regular bio' &&
    $profilePath === '/profile/registered',
  'The About Card shadowed an account or changed its canonical route.',
);
$update->execute([json_encode(['name' => 'Café', 'bio' => 'Sidebar biography'])]);
$accented = voncms_resolve_public_profile($pdo, 'Café');
$account = voncms_resolve_public_profile($pdo, 'CAFE');
verify_profile_fixture(
  $accented === null && ($account['username'] ?? null) === 'Cafe',
  'Accent-insensitive SQL matched an unrelated username.',
);
$widgets->execute(['[{"type":"profile","isVisible":true}]']);
$theme = $pdo->prepare("INSERT INTO settings VALUES ('theme', 'active_theme_id', ?, 'string')");
$theme->execute(['theme-prism']);
verify_profile_fixture(
  !isset(voncms_build_public_settings_projection($pdo)['adminProfile']),
  'A theme with no sidebar received the card fields.',
);
$pdo->exec(
  "UPDATE settings SET setting_value = 'theme-digest' WHERE setting_key = 'active_theme_id'",
);
$save->execute(['theme', 'customization', '{}']);
$updateTheme = $pdo->prepare(
  "UPDATE settings SET setting_value = ? WHERE setting_group = 'theme' AND setting_key = 'customization'",
);
foreach (
  [
    ['omitted', [], true],
    ['enabled', ['showSidebar' => true], true],
    ['disabled', ['showSidebar' => false], false],
    ['null', ['showSidebar' => null], false],
    ['zero', ['showSidebar' => 0], false],
    ['decimal zero', ['showSidebar' => 0.0], false],
    ['empty string', ['showSidebar' => ''], false],
    ['string zero', ['showSidebar' => '0'], true],
    ['empty array', ['showSidebar' => []], true],
  ]
  as [$case, $digest, $visible]
) {
  $updateTheme->execute([
    json_encode(['digest' => $digest], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
  ]);
  $projection = voncms_build_public_settings_projection($pdo);
  foreach ([$projection, render_profile_fixture_settings($root, $projection)] as $settings) {
    verify_profile_fixture(
      isset($settings['adminProfile']) === $visible,
      'Digest About Card projection differs from sidebar visibility: ' . $case,
    );
  }
}
echo "PASS About Profile Card PHP: public projection, hidden card/sidebar, private email, no synthetic profiles, and registered legacy/collation controls.\n";
