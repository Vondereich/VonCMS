<?php

// Shared persistence side effects; never an HTTP endpoint.
if (
  !defined('VONCMS_CORE_LOADED') ||
  (is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
    realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
) {
  http_response_code(403);
  exit('Forbidden');
}
require_once __DIR__ . '/DataBoundary.php';

/**
 * Apply the public maintenance flag without allowing a silent filesystem failure.
 */
function voncms_apply_maintenance_flag(string $flagFile, bool $enabled): void
{
  $flagDirectory = dirname($flagFile);

  if ($enabled) {
    if (!is_dir($flagDirectory) && !@mkdir($flagDirectory, 0755, true) && !is_dir($flagDirectory)) {
      throw new RuntimeException('Maintenance mode storage is unavailable.');
    }

    $written = @file_put_contents($flagFile, "MAINTENANCE_ON\n", LOCK_EX);
    if ($written === false || !is_file($flagFile)) {
      throw new RuntimeException('Maintenance mode could not be enabled.');
    }
    return;
  }

  if (is_file($flagFile) && !@unlink($flagFile) && is_file($flagFile)) {
    throw new RuntimeException('Maintenance mode could not be disabled.');
  }
}

/** Credentials belong to the database/private credential store, never the JSON mirror.
 * @param array<array-key, mixed> $settings
 * @return array<array-key, mixed>
 */
function voncms_filter_settings_mirror(array $settings): array
{
  foreach ($settings as $key => $value) {
    if (
      in_array(
        strtolower(str_replace('_', '', (string) $key)),
        [
          'aiapikey',
          'indexnowkey',
          'encryptstoredaikey',
          'replaceaikey',
          'aikeystorage',
          'smtppass',
          'smtppassword',
        ],
        true,
      )
    ) {
      unset($settings[$key]);
    } elseif (is_array($value)) {
      $settings[$key] = voncms_filter_settings_mirror($value);
    }
  }
  return $settings;
}

/** @param array<array-key, mixed> $settingsForFile */
function voncms_write_settings_json_mirror(string $settingsFile, array $settingsForFile): void
{
  $settingsDir = dirname($settingsFile);
  if (!is_dir($settingsDir) && !@mkdir($settingsDir, 0755, true) && !is_dir($settingsDir)) {
    throw new Exception('Could not create settings data directory.');
  }

  $json = json_encode(
    voncms_filter_settings_mirror($settingsForFile),
    JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
  );

  if ($json === false || strlen($json) <= 2) {
    throw new Exception('Could not encode settings mirror JSON.');
  }

  $tempFile = $settingsFile . '.' . bin2hex(random_bytes(6)) . '.tmp';

  try {
    // Create empty private staging before writing any credential bytes.
    $previousUmask = umask(0077);
    try {
      $handle = @fopen($tempFile, 'x+b');
    } finally {
      umask($previousUmask);
    }
    if ($handle === false) {
      throw new Exception('Could not create private settings mirror.');
    }
    try {
      if (!@chmod($tempFile, 0600)) {
        throw new Exception('Could not protect settings mirror.');
      }
      $written = 0;
      while ($written < strlen($json)) {
        $bytes = @fwrite($handle, substr($json, $written));
        if ($bytes === false || $bytes === 0) {
          throw new Exception('Incomplete settings mirror write.');
        }
        $written += $bytes;
      }
      if (!@fflush($handle)) {
        throw new Exception('Could not flush settings mirror.');
      }
    } finally {
      fclose($handle);
    }
    if (file_exists($settingsFile) && !@chmod($settingsFile, 0600)) {
      throw new Exception('Could not protect existing settings mirror.');
    }
    // Do not copy secret bytes into a potentially public destination on rename failure.
    if (!@rename($tempFile, $settingsFile)) {
      throw new Exception('Failed to commit private settings mirror.');
    }
  } finally {
    if (file_exists($tempFile)) {
      @unlink($tempFile);
    }
  }
}

/** @param array<array-key, mixed> $settingsForFile
 * @return array<array-key, mixed>
 */
function voncms_prepare_settings_domain_mirror(array $settingsForFile, string $domainUrl): array
{
  $settingsForFile['domainUrl'] = rtrim(trim($domainUrl), '/');
  if (isset($settingsForFile['system']) && is_array($settingsForFile['system'])) {
    unset($settingsForFile['system']['domainUrl']);
    if ($settingsForFile['system'] === []) {
      unset($settingsForFile['system']);
    }
  }
  return $settingsForFile;
}

/**
 * Every setting once: name, group, key and type. A trailing `true` lets guests read it;
 * without it only admins do. Saving, both settings readers and the JSON mirror use this list.
 *
 * @return list<array{0: string, 1: string, 2: string, 3: string, 4?: bool}>
 */
function voncms_settings_mappings(): array
{
  return [
    // General
    ['siteName', 'general', 'site_name', 'string', true],
    ['siteDescription', 'general', 'site_description', 'string', true],
    ['siteTagline', 'general', 'site_tagline', 'string', true],
    ['site_language', 'general', 'site_language', 'string', true],
    ['postsPerPage', 'general', 'posts_per_page', 'number', true],
    ['metaDescriptionLimit', 'general', 'meta_description_limit', 'number', true],
    ['maintenanceMode', 'general', 'maintenance_mode', 'boolean', true],
    ['emailSmtp', 'general', 'email_smtp', 'string'],
    ['logoUrl', 'general', 'logo_url', 'string', true],
    ['headerIdentityMode', 'general', 'header_identity_mode', 'string', true],
    ['useLogoAsTitle', 'general', 'use_logo_as_title', 'boolean', true],
    ['invertLogoInDarkMode', 'general', 'invert_logo_in_dark_mode', 'boolean', true],
    ['faviconUrl', 'general', 'favicon_url', 'string', true],
    ['ogImageUrl', 'general', 'og_image_url', 'string', true], // Social Share Image
    ['ogImageSquareUrl', 'general', 'og_image_square_url', 'string', true], // Social Share Square (WhatsApp)
    ['discussionEnabled', 'general', 'discussion_enabled', 'boolean', true],
    ['autoTocEnabled', 'general', 'auto_toc_enabled', 'boolean', true],
    ['registrationEnabled', 'general', 'registration_enabled', 'boolean', true],
    ['permalinkStructure', 'general', 'permalink_structure', 'string', true],
    ['spamKeywords', 'general', 'spam_keywords', 'string'],
    ['domainUrl', 'general', 'domain_url', 'string', true],
    ['timeZone', 'general', 'time_zone', 'string', true],
    ['dateFormat', 'general', 'date_format', 'string', true],
    ['adminPalette', 'general', 'admin_palette', 'string'],
    // SMTP Settings
    ['smtpHost', 'smtp', 'smtpHost', 'string'],
    ['smtpPort', 'smtp', 'smtpPort', 'number'],
    ['smtpUser', 'smtp', 'smtpUser', 'string'],
    ['smtpPass', 'smtp', 'smtpPass', 'string'],
    ['smtpEncryption', 'smtp', 'smtpEncryption', 'string'],
    ['smtpFromName', 'smtp', 'smtpFromName', 'string'],
    ['smtpFromEmail', 'smtp', 'smtpFromEmail', 'string'],
    // Share Settings
    ['shareScript', 'share', 'shareScript', 'string'],
    ['sharePlacement', 'share', 'share_placement', 'string', true],
    // Contact Settings
    ['contactForms', 'contact', 'forms', 'json'],
    // SEO & API
    ['api', 'api', 'config', 'json'],
    ['seo', 'seo', 'site_config', 'json', true],
    // IndexNow (Instant Indexing)
    ['indexnowEnabled', 'seo', 'indexnow_enabled', 'boolean'],
    ['indexnowKey', 'seo', 'indexnow_key', 'string'],
    // Theme
    ['activeThemeId', 'theme', 'active_theme_id', 'string', true],
    ['theme', 'theme', 'customization', 'json', true],
    // Navigation & Sidebar
    ['navigation', 'navigation', 'menu_items', 'json', true],
    ['sidebarLayout', 'sidebar', 'layout', 'json', true],
    ['shareTemplates', 'share', 'templates', 'json'],
    // Categories
    ['categories', 'content', 'categories', 'json', true],
    // Plugins
    ['activePlugins', 'plugins', 'active_plugins', 'json', true],
    ['customPlugins', 'plugins', 'custom_plugins', 'json', true],
    ['pluginConfig', 'plugins', 'plugin_config', 'json', true],
    // Footer
    ['footerLinks', 'footer', 'links', 'json', true],
    // Admin Profile
    ['adminProfile', 'general', 'admin_profile', 'json', true],
    // Ads Settings
    ['ads', 'ads', 'ads_config', 'json', true],
    // Newsletter Settings
    ['newsletter', 'newsletter', 'newsletter_config', 'json', true],
    // Analytics (Modern)
    ['analytics', 'analytics', 'config', 'json', true],
  ];
}

/**
 * Rows a guest may read, by group. Older row names are listed beside the current ones.
 *
 * @return array<string, list<string>>
 */
function voncms_public_setting_keys(): array
{
  $keys = [];
  foreach (voncms_settings_mappings() as $mapping) {
    if ($mapping[4] ?? false) {
      $keys[$mapping[1]][] = $mapping[2];
    }
  }
  $keys['ads'][] = 'configuration';
  $keys['newsletter'][] = 'configuration';
  $keys['share'][] = 'sharePlacement';
  $keys['media'] = ['optimization', 'performance'];
  return $keys;
}

/**
 * Place one decoded settings row under the name the dashboard and themes use.
 * Rows must arrive ordered by group and key, so current names win over older ones.
 *
 * @param array<string, mixed> $settings
 */
function voncms_assign_setting(array &$settings, string $group, string $key, mixed $value): void
{
  /** @var array<string, string>|null $names */
  static $names = null;
  if ($names === null) {
    $names = [];
    foreach (voncms_settings_mappings() as [$name, $mappedGroup, $mappedKey]) {
      $names[$mappedGroup . '.' . $mappedKey] = $name;
    }
  }
  $camelKey = lcfirst(str_replace('_', '', ucwords($key, '_')));

  switch ($group . '.' . $key) {
    case 'general.posts_per_page':
      $settings['postsPerPage'] = max(6, min(50, (int) DataBoundary::scalar($value)));
      return;
    case 'general.meta_description_limit':
      $limit = filter_var($value, FILTER_VALIDATE_INT);
      $settings['metaDescriptionLimit'] =
        is_int($limit) && $limit >= 1 && $limit <= 250 ? $limit : 160;
      return;
    case 'general.site_language':
      $settings['site_language'] = $value;
      $settings['siteLanguage'] = $value;
      return;
    case 'plugins.active_plugins':
    case 'plugins.custom_plugins':
    case 'plugins.plugin_config':
      $settings[$names[$group . '.' . $key]] = voncms_normalize_plugin_settings_value($key, $value);
      return;
    case 'ads.configuration':
    case 'newsletter.configuration':
      // Canonical rows remain authoritative even when intentionally empty.
      if (!array_key_exists($group, $settings)) {
        $settings[$group] = $value;
      }
      return;
    case 'share.share_placement':
      // Older saves wrote the real choice to sharePlacement.
      $settings['sharePlacement'] ??= $value;
      return;
    case 'seo.robots_txt':
      $seo = is_array($settings['seo'] ?? null) ? $settings['seo'] : [];
      $seo['robotsTxt'] = $value;
      $settings['seo'] = $seo;
      return;
  }

  if (
    $group === 'general' &&
    in_array(strtolower($key), ['domain_url', 'domainurl', 'siteurl'], true)
  ) {
    $settings['domainUrl'] = $value;
    $settings['siteUrl'] = ResponseHelper::scrubUrl((string) DataBoundary::scalar($value));
  } elseif ($group === 'media') {
    $media = is_array($settings['media'] ?? null) ? $settings['media'] : [];
    $media[$camelKey] =
      $key === 'logo_url' || $key === 'favicon_url'
        ? ResponseHelper::scrubUrl((string) DataBoundary::scalar($value))
        : $value;
    $settings['media'] = $media;
  } elseif (isset($names[$group . '.' . $key])) {
    $settings[$names[$group . '.' . $key]] = $value;
  } elseif (in_array($group, ['general', 'smtp', 'share'], true)) {
    // Rows from older versions stay readable under their camelCase name.
    $settings[$camelKey] = $value;
  }
}

/** Rebuild the compatibility snapshot from committed database state, never from a stale draft.
 * @return array<string, mixed>
 */
function voncms_read_settings_mirror(PDO $pdo): array
{
  $statement = $pdo->query(
    'SELECT setting_group, setting_key, setting_value, setting_type FROM settings',
  );
  if (!$statement) {
    throw new RuntimeException('Could not read committed Settings for the compatibility mirror.');
  }
  $rows = DataBoundary::rows($statement->fetchAll(PDO::FETCH_ASSOC));
  $index = [];
  foreach ($rows as $row) {
    $index[(string) $row['setting_group'] . '.' . (string) $row['setting_key']] = $row;
  }
  $settings = [];
  foreach (voncms_settings_mappings() as [$name, $group, $key, $type]) {
    $row = $index[$group . '.' . $key] ?? null;
    if ($row === null) {
      continue;
    }
    $value = $row['setting_value'];
    $settings[$name] = match ($type) {
      'json' => json_decode((string) $value, true, 512, JSON_THROW_ON_ERROR),
      'boolean' => in_array($value, ['1', 'true', 1, true], true),
      'number' => (int) $value,
      default => $value,
    };
  }
  $media = [];
  foreach (['optimization', 'storage', 'performance', 'default_view'] as $key) {
    if (!isset($index['media.' . $key])) {
      continue;
    }
    $row = $index['media.' . $key];
    $name = $key === 'default_view' ? 'defaultView' : $key;
    $media[$name] =
      $row['setting_type'] === 'json'
        ? json_decode((string) $row['setting_value'], true, 512, JSON_THROW_ON_ERROR)
        : $row['setting_value'];
  }
  if ($media !== []) {
    $settings['media'] = $media;
  }
  if (isset($settings['postsPerPage'])) {
    $settings['postsPerPage'] = max(6, min(50, $settings['postsPerPage']));
    $settings['posts_per_page'] = $settings['postsPerPage'];
  }
  $domainUrl = $settings['domainUrl'] ?? '';
  if (!is_string($domainUrl)) {
    throw new RuntimeException('Canonical Domain URL is invalid for the settings mirror.');
  }
  return voncms_prepare_settings_domain_mirror($settings, $domainUrl);
}
