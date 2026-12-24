<?php
/**
 * VonCMS - Public Render Helpers
 * Normalizes public runtime settings and resolves built frontend assets.
 */

$publicRenderHelperPath = realpath(__FILE__);
$requestedScriptPath = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($publicRenderHelperPath !== false && $requestedScriptPath === $publicRenderHelperPath) {
  http_response_code(403);
  exit('Forbidden');
}
unset($publicRenderHelperPath, $requestedScriptPath);

require_once __DIR__ . '/seo_route_helper.php';
require_once __DIR__ . '/seo_schema_helper.php';

/** Theme contact text is public content, not an SMTP/account credential.
 * Preserve only this bundled, explicitly public path across the conservative secret scrub.
 * @param array<string, mixed> $settings
 */
function voncms_mask_settings_projection(array &$settings): void
{
  $publicEmail = $settings['theme']['corporatePro']['contactEmail'] ?? null;
  SecurityHelper::maskSensitiveData($settings);
  if (is_string($publicEmail)) {
    $settings['theme']['corporatePro']['contactEmail'] = $publicEmail;
  }
}

if (!function_exists('voncms_project_public_admin_profile')) {
  function voncms_project_public_admin_profile(mixed $profile): ?array
  {
    if (!is_array($profile)) {
      return null;
    }

    $publicProfile = [
      'name' => is_scalar($profile['name'] ?? null) ? trim((string) $profile['name']) : '',
      'bio' => is_scalar($profile['bio'] ?? null) ? trim((string) $profile['bio']) : '',
      'avatar' => ResponseHelper::scrubAvatarUrl($profile['avatar'] ?? ''),
    ];

    if (
      $publicProfile['name'] === '' &&
      $publicProfile['bio'] === '' &&
      $publicProfile['avatar'] === ''
    ) {
      return null;
    }

    return $publicProfile;
  }
}

/** Resolve the registered account behind a public profile route. */
function voncms_resolve_public_profile(PDO $pdo, string $username): ?array
{
  $displayName = voncms_has_display_name_column($pdo) ? 'display_name' : 'NULL AS display_name';
  $stmt = DataBoundary::statement(
    $pdo->prepare(
      "SELECT username, $displayName, avatar, bio FROM users WHERE username = ? LIMIT 1",
    ),
  );
  $stmt->execute([$username]);
  $user = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));
  if (
    $user === false ||
    !is_string($user['username']) ||
    mb_strtolower($user['username'], 'UTF-8') !== mb_strtolower($username, 'UTF-8')
  ) {
    return null;
  }
  $user['avatar'] = ResponseHelper::scrubAvatarUrl($user['avatar'] ?? '');
  return $user;
}

if (!function_exists('voncms_fetch_public_profile_posts')) {
  /**
   * Newest published articles of one registered author, each with its site path in "url".
   *
   * @return array<int, array<string, mixed>>
   */
  function voncms_fetch_public_profile_posts(
    PDO $pdo,
    string $username,
    string $currentTime,
    string $permalinkStructure,
    int $limit = 10,
  ): array {
    $author = DataBoundary::statement(
      $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1'),
    );
    $author->execute([$username]);
    $authorId = (int) $author->fetchColumn();
    if ($authorId < 1) {
      return [];
    }

    // The shared listing query picks IDs from the author index before it reads article content.
    $publishedAtSql = voncms_publication_column_sql($pdo, 'posts', 'p');
    $statement = DataBoundary::statement(
      $pdo->prepare(
        voncms_post_listing_sql(
          $pdo,
          "p.id, p.title, p.slug, p.category, p.image_url, p.scheduled_at, p.created_at,
           COALESCE(NULLIF(p.excerpt, ''), SUBSTRING(p.content, 1, 200)) AS excerpt,
           {$publishedAtSql}",
          "WHERE p.author_id = :currentUserId AND p.status = 'published'
             AND (p.scheduled_at IS NULL OR p.scheduled_at <= :currentTime)",
          false,
        ),
      ),
    );
    $statement->bindValue(':currentUserId', $authorId, PDO::PARAM_INT);
    $statement->bindValue(':currentTime', $currentTime);
    $statement->bindValue(':limit', max(1, min(50, $limit)), PDO::PARAM_INT);
    $statement->bindValue(':offset', 0, PDO::PARAM_INT);
    $statement->execute();
    $posts = DataBoundary::rows($statement->fetchAll(PDO::FETCH_ASSOC));
    foreach ($posts as &$post) {
      $post['url'] = buildCanonicalContentPath($post, $permalinkStructure, 'post');
    }
    unset($post);
    return $posts;
  }
}

if (!function_exists('voncms_normalize_public_categories')) {
  /**
   * @param mixed $categories
   * @return array<int, string>
   */
  function voncms_normalize_public_categories($categories): array
  {
    if (!is_array($categories)) {
      return [];
    }

    $normalized = [];
    foreach ($categories as $rawCategory) {
      $category = trim((string) $rawCategory);
      if ($category === '') {
        continue;
      }

      $category = function_exists('mb_substr')
        ? mb_substr($category, 0, 100, 'UTF-8')
        : substr($category, 0, 100);

      $exists = false;
      foreach ($normalized as $existing) {
        if (strcasecmp($existing, $category) === 0) {
          $exists = true;
          break;
        }
      }

      if (!$exists) {
        $normalized[] = $category;
      }

      if (count($normalized) >= 200) {
        break;
      }
    }

    return $normalized;
  }
}

if (!function_exists('voncms_project_public_navigation_hrefs')) {
  /**
   * @param mixed $navigation
   * @return array<int, array<string, mixed>>
   */
  function voncms_project_public_navigation_hrefs(
    PDO $pdo,
    $navigation,
    bool $publicOnly = true,
  ): array {
    if (!is_array($navigation)) {
      return [];
    }

    $pageIds = [];
    $postIds = [];
    foreach ($navigation as $item) {
      if (!is_array($item)) {
        continue;
      }
      $target = trim((string) ($item['url'] ?? ''));
      if (str_starts_with($target, 'page:')) {
        $pageId = trim(substr($target, 5));
        if ($pageId !== '') {
          $pageIds[$pageId] = true;
        }
      } elseif (str_starts_with($target, 'post:')) {
        $postId = trim(substr($target, 5));
        if ($postId !== '') {
          $postIds[$postId] = true;
        }
      }
    }

    $pageHrefs = [];
    if ($pageIds !== []) {
      try {
        $pageIdHrefs = $pageSlugHrefs = [];
        foreach (array_chunk(array_keys($pageIds), 100) as $ids) {
          $numericIds = array_values(
            array_filter(
              $ids,
              static fn($id): bool => preg_match('/^[1-9][0-9]*$/D', (string) $id) === 1,
            ),
          );
          $placeholders = implode(',', array_fill(0, count($ids), '?'));
          $idClause =
            $numericIds === []
              ? '1=0'
              : 'id IN (' . implode(',', array_fill(0, count($numericIds), '?')) . ')';
          $stmt = $pdo->prepare(
            "SELECT id, slug FROM pages WHERE ($idClause OR slug IN ($placeholders)) AND (status = 'published' OR status IS NULL)",
          );
          $stmt->execute([...$numericIds, ...$ids]);
          foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $page) {
            $slug = trim((string) ($page['slug'] ?? ''));
            if ($slug !== '') {
              $href = buildCanonicalContentPath($page, 'slug', 'page');
              $pageIdHrefs[(string) ($page['id'] ?? '')] = $href;
              $pageSlugHrefs[$slug] = $href;
            }
          }
        }
        $pageHrefs = array_replace($pageSlugHrefs, $pageIdHrefs);
      } catch (Throwable $e) {
        $pageHrefs = [];
      }
    }

    $postHrefs = [];
    if ($postIds !== []) {
      try {
        $postIdHrefs = $postSlugHrefs = [];
        foreach (array_chunk(array_keys($postIds), 100) as $ids) {
          $numericIds = array_values(
            array_filter(
              $ids,
              static fn($id): bool => preg_match('/^[1-9][0-9]*$/D', (string) $id) === 1,
            ),
          );
          $placeholders = implode(',', array_fill(0, count($ids), '?'));
          $idClause =
            $numericIds === []
              ? '1=0'
              : 'id IN (' . implode(',', array_fill(0, count($numericIds), '?')) . ')';
          $stmt = $pdo->prepare(
            "SELECT id, slug FROM posts WHERE ($idClause OR slug IN ($placeholders)) AND (status = 'published' OR status IS NULL) AND (scheduled_at IS NULL OR scheduled_at <= ?)",
          );
          $stmt->execute([...$numericIds, ...$ids, date('Y-m-d H:i:s')]);
          foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $post) {
            $postId = trim((string) ($post['id'] ?? ''));
            if ($postId !== '') {
              $postIdHrefs[$postId] = '/post/' . rawurlencode($postId);
              $postSlugHrefs[(string) ($post['slug'] ?? '')] = '/post/' . rawurlencode($postId);
            }
          }
        }
        $postHrefs = array_replace($postSlugHrefs, $postIdHrefs);
      } catch (Throwable $e) {
        $postHrefs = [];
      }
    }

    return array_values(
      array_filter(
        array_map(static function ($item) use ($pageHrefs, $postHrefs, $publicOnly): array {
          if (!is_array($item)) {
            return [];
          }
          unset($item['resolvedHref']);
          $target = trim((string) ($item['url'] ?? ''));
          if ($target === 'home' || $target === '/') {
            $item['resolvedHref'] = '/';
          } elseif (str_starts_with($target, 'page:')) {
            $pageId = trim(substr($target, 5));
            if (isset($pageHrefs[$pageId])) {
              $item['resolvedHref'] = $pageHrefs[$pageId];
            } elseif ($publicOnly) {
              return [];
            }
          } elseif (str_starts_with($target, 'post:')) {
            $postId = trim(substr($target, 5));
            if (isset($postHrefs[$postId])) {
              $item['resolvedHref'] = $postHrefs[$postId];
            } elseif ($publicOnly) {
              return [];
            }
          }
          return $item;
        }, $navigation),
      ),
    );
  }
}

if (!function_exists('voncms_normalize_plugin_settings_value')) {
  function voncms_normalize_plugin_settings_value(string $key, mixed $value): array
  {
    if ($key === 'active_plugins') {
      if (!is_array($value)) {
        return [];
      }

      $pluginIds = array_filter(
        $value,
        static fn($pluginId): bool => is_string($pluginId) &&
          $pluginId !== '' &&
          strlen($pluginId) <= 100 &&
          preg_match('/^[A-Za-z0-9._-]+$/', $pluginId) === 1,
      );
      return array_values(array_unique($pluginIds));
    }

    if ($key === 'custom_plugins') {
      if (!is_array($value)) {
        return [];
      }

      $allowedLocations = ['header_top', 'footer_bottom', 'sidebar_top', 'post_after'];
      $plugins = array_filter($value, static function ($plugin) use ($allowedLocations): bool {
        return is_array($plugin) &&
          is_string($plugin['id'] ?? null) &&
          is_string($plugin['name'] ?? null) &&
          is_string($plugin['location'] ?? null) &&
          is_string($plugin['htmlContent'] ?? null) &&
          in_array($plugin['location'], $allowedLocations, true);
      });
      return array_values($plugins);
    }

    if (!is_array($value)) {
      return [];
    }

    if ($key === 'plugin_config' && isset($value['pluginStatus'])) {
      if (!is_array($value['pluginStatus'])) {
        unset($value['pluginStatus']);
        return $value;
      }

      $value['pluginStatus'] = array_filter(
        $value['pluginStatus'],
        static fn($status, $pluginId): bool => is_string($pluginId) &&
          $pluginId !== '' &&
          strlen($pluginId) <= 100 &&
          preg_match('/^[A-Za-z0-9._-]+$/', $pluginId) === 1 &&
          is_string($status) &&
          in_array($status, ['active', 'inactive', 'not_installed'], true),
        ARRAY_FILTER_USE_BOTH,
      );
    }

    return $value;
  }
}

if (!function_exists('voncms_project_public_plugin_settings')) {
  /**
   * Omit inactive plugin payloads without changing stored/admin settings or meaningful empty values.
   * @param array<string, mixed> $settings Normalized public settings.
   * @return array<string, mixed>
   */
  function voncms_project_public_plugin_settings(array $settings): array
  {
    $config = $settings['pluginConfig'] ?? [];
    $statuses = $config['pluginStatus'] ?? [];
    $activePlugins = array_values(
      array_filter(
        $settings['activePlugins'] ?? [],
        static fn(string $pluginId): bool => !isset($statuses[$pluginId]) ||
          $statuses[$pluginId] === 'active',
      ),
    );
    $activeKeys = array_fill_keys($activePlugins, true);
    $publicConfig = array_intersect_key($config, $activeKeys);
    $publicStatuses = array_intersect_key($statuses, $activeKeys);
    if ($publicStatuses !== []) {
      $publicConfig['pluginStatus'] = $publicStatuses;
    }

    $settings['activePlugins'] = $activePlugins;
    $settings['pluginConfig'] = $publicConfig === [] ? new stdClass() : $publicConfig;
    $settings['customPlugins'] = array_values(
      array_filter(
        $settings['customPlugins'] ?? [],
        static fn(array $plugin): bool => ($plugin['enabled'] ?? false) === true,
      ),
    );
    return $settings;
  }
}

if (!function_exists('voncms_project_public_runtime_settings')) {
  /**
   * Public read projection only. Never persist this reduced snapshot.
   * Theme IDs mirror the bundled React layout resolver, including its Default fallback.
   * @param array<string, mixed> $settings
   * @return array<string, mixed>
   */
  function voncms_project_public_runtime_settings(array $settings): array
  {
    $settings = voncms_project_public_plugin_settings($settings);
    $themeKeys = [
      'theme-default' => 'default',
      'theme-prism' => 'prism',
      'theme-techpress' => 'techpress',
      'theme-portfolio' => 'portfolio',
      'theme-digest' => 'digest',
      'theme-corporate-pro' => 'corporatePro',
    ];
    $themeId = $settings['activeThemeId'] ?? 'theme-default';
    if (!is_string($themeId) || !isset($themeKeys[$themeId])) {
      $themeId = 'theme-default';
    }
    $settings['activeThemeId'] = $themeId;
    $theme = is_array($settings['theme'] ?? null) ? $settings['theme'] : [];
    // Shared appearance/CSS compatibility fields plus exactly the active theme namespace.
    $publicTheme = array_intersect_key(
      $theme,
      array_fill_keys(['primaryColor', 'fontFamily', 'borderRadius', 'customCss'], true),
    );
    $themeKey = $themeKeys[$themeId];
    if (array_key_exists($themeKey, $theme)) {
      $publicTheme[$themeKey] = $theme[$themeKey];
    }
    $settings['theme'] = $publicTheme === [] ? new stdClass() : $publicTheme;
    $digestTheme = $publicTheme['digest'] ?? null;
    // Digest defaults to an open sidebar and uses JavaScript truthiness for saved values.
    $digestSidebarHidden =
      $themeKey === 'digest' &&
      is_array($digestTheme) &&
      array_key_exists('showSidebar', $digestTheme) &&
      in_array($digestTheme['showSidebar'], [false, null, 0, 0.0, ''], true);
    if (!in_array($themeKey, ['default', 'digest', 'techpress'], true) || $digestSidebarHidden) {
      unset($settings['adminProfile']);
    }

    // OFF is explicit. Remove unused content, not flags/zeroes or active empty values.
    if (is_array($settings['ads'] ?? null) && ($settings['ads']['adsEnabled'] ?? null) === false) {
      $settings['ads'] = array_diff_key(
        $settings['ads'],
        array_fill_keys(['headerAd', 'inFeedAd', 'popupAd'], true),
      );
    }
    if (
      is_array($settings['newsletter'] ?? null) &&
      ($settings['newsletter']['enabled'] ?? null) === false
    ) {
      $settings['newsletter'] = ['enabled' => false];
    }
    return $settings;
  }
}

if (!function_exists('voncms_decode_public_setting_value')) {
  function voncms_decode_public_setting_value(mixed $value, string $type): mixed
  {
    if ($type === 'json' || $type === 'array') {
      $decoded = json_decode((string) $value, true);
      return is_array($decoded) ? $decoded : [];
    }
    if ($type === 'number') {
      return is_numeric($value) ? (int) $value : $value;
    }
    if ($type === 'boolean') {
      return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }
    return $value;
  }
}

if (!function_exists('voncms_build_public_settings_projection')) {
  /**
   * Build the complete, safe settings projection used by both first render and the guest API.
   * Only explicitly public rendering keys are selected; credentials and admin-only settings never
   * enter this projection even if a database row is accidentally marked public.
   *
   * @return array<string, mixed>
   */
  function voncms_build_public_settings_projection(PDO $pdo): array
  {
    $stmt = $pdo->prepare(
      "SELECT setting_group, setting_key, setting_value, setting_type FROM settings
       WHERE (setting_group = 'general' AND setting_key IN (
         'site_language', 'site_name', 'site_description', 'site_tagline', 'domain_url',
         'logo_url', 'header_identity_mode', 'use_logo_as_title', 'invert_logo_in_dark_mode',
         'favicon_url', 'og_image_url', 'og_image_square_url', 'discussion_enabled',
         'registration_enabled', 'maintenance_mode', 'permalink_structure', 'time_zone',
         'date_format', 'posts_per_page', 'admin_profile', 'meta_description_limit'
       ))
       OR (setting_group = 'ads' AND setting_key IN ('ads_config', 'configuration'))
       OR (setting_group = 'analytics' AND setting_key = 'config')
       OR (setting_group = 'content' AND setting_key = 'categories')
       OR (setting_group = 'footer' AND setting_key = 'links')
       OR (setting_group = 'media' AND setting_key IN ('optimization', 'performance'))
       OR (setting_group = 'navigation' AND setting_key = 'menu_items')
       OR (setting_group = 'newsletter' AND setting_key IN ('newsletter_config', 'configuration'))
       OR (setting_group = 'plugins' AND setting_key IN ('active_plugins', 'custom_plugins', 'plugin_config'))
       OR (setting_group = 'seo' AND setting_key = 'site_config')
       OR (setting_group = 'share' AND setting_key IN ('share_placement', 'sharePlacement'))
       OR (setting_group = 'sidebar' AND setting_key = 'layout')
       OR (setting_group = 'theme' AND setting_key IN ('active_theme_id', 'customization'))
       ORDER BY setting_group, setting_key",
    );
    $stmt->execute();

    $settings = ['siteName' => voncms_normalize_public_site_name('')];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
      $group = (string) ($row['setting_group'] ?? '');
      $key = (string) ($row['setting_key'] ?? '');
      $value = voncms_decode_public_setting_value(
        $row['setting_value'] ?? '',
        (string) ($row['setting_type'] ?? 'string'),
      );

      switch ($group) {
        case 'general':
          if ($key === 'permalink_structure') {
            $settings['permalinkStructure'] = $value;
          } elseif ($key === 'admin_profile') {
            $settings['adminProfile'] = $value;
          } elseif ($key === 'domain_url') {
            $settings['domainUrl'] = $value;
            $settings['siteUrl'] = ResponseHelper::scrubUrl($value);
          } elseif ($key === 'posts_per_page') {
            $settings['postsPerPage'] = max(6, min(50, (int) $value));
          } elseif ($key === 'meta_description_limit') {
            $limit = filter_var($value, FILTER_VALIDATE_INT);
            $settings['metaDescriptionLimit'] =
              is_int($limit) && $limit >= 1 && $limit <= 250 ? $limit : 160;
          } elseif ($key === 'site_language') {
            $settings['site_language'] = $value;
            $settings['siteLanguage'] = $value;
          } elseif ($key === 'site_name') {
            // Resolve legacy entities once for SSR, its bootstrap and public API reads.
            $settings['siteName'] = voncms_normalize_public_site_name((string) $value);
          } else {
            $camelKey = lcfirst(str_replace('_', '', ucwords($key, '_')));
            $settings[$camelKey] = $value;
          }
          break;

        case 'ads':
          if (
            $key === 'ads_config' ||
            ($key === 'configuration' && !array_key_exists('ads', $settings))
          ) {
            $settings['ads'] = $value;
          }
          break;

        case 'analytics':
          if ($key === 'config') {
            $settings['analytics'] = $value;
          }
          break;

        case 'content':
          if ($key === 'categories') {
            $settings['categories'] = $value;
          }
          break;

        case 'footer':
          if ($key === 'links') {
            $settings['footerLinks'] = $value;
          }
          break;

        case 'media':
          $settings['media'] ??= [];
          $camelKey = lcfirst(str_replace('_', '', ucwords($key, '_')));
          $settings['media'][$camelKey] = $value;
          break;

        case 'navigation':
          if ($key === 'menu_items') {
            $settings['navigation'] = $value;
          }
          break;

        case 'newsletter':
          if (
            $key === 'newsletter_config' ||
            ($key === 'configuration' && !array_key_exists('newsletter', $settings))
          ) {
            $settings['newsletter'] = $value;
          }
          break;

        case 'plugins':
          if ($key === 'active_plugins') {
            $settings['activePlugins'] = voncms_normalize_plugin_settings_value($key, $value);
          } elseif ($key === 'custom_plugins') {
            $settings['customPlugins'] = voncms_normalize_plugin_settings_value($key, $value);
          } elseif ($key === 'plugin_config') {
            $settings['pluginConfig'] = voncms_normalize_plugin_settings_value($key, $value);
          }
          break;

        case 'seo':
          if ($key === 'site_config') {
            $settings['seo'] = $value;
          }
          break;

        case 'share':
          if ($key === 'sharePlacement') {
            $settings['sharePlacement'] = $value;
          } elseif ($key === 'share_placement' && !isset($settings['sharePlacement'])) {
            $settings['sharePlacement'] = $value;
          }
          break;

        case 'sidebar':
          if ($key === 'layout') {
            $settings['sidebarLayout'] = $value;
          }
          break;

        case 'theme':
          if ($key === 'active_theme_id') {
            $settings['activeThemeId'] = $value;
          } elseif ($key === 'customization') {
            $settings['theme'] = $value;
          }
          break;
      }
    }

    $currentTime = date('Y-m-d H:i:s');
    $categoryIndexHint = voncms_query_index_hint($pdo, 'posts', 'idx_listing_category');
    $categoryStmt = $pdo->prepare(
      "SELECT DISTINCT category FROM posts{$categoryIndexHint}
       WHERE (status = 'published' OR status IS NULL)
         AND (scheduled_at IS NULL OR scheduled_at <= :currentTime)
         AND category IS NOT NULL
         AND TRIM(category) <> ''
       ORDER BY category ASC",
    );
    $categoryStmt->bindValue(':currentTime', $currentTime);
    $categoryStmt->execute();
    $publicCategories = voncms_normalize_public_categories(
      $categoryStmt->fetchAll(PDO::FETCH_COLUMN) ?: [],
    );
    $settings['publicCategories'] = $publicCategories;
    $settings['categories'] = voncms_normalize_public_categories([
      'Uncategorized',
      ...$settings['categories'] ?? [],
      ...$publicCategories,
    ]);
    $settings['navigation'] = voncms_project_public_navigation_hrefs(
      $pdo,
      $settings['navigation'] ?? [],
    );

    $storedAdminProfile = $settings['adminProfile'] ?? null;
    unset($settings['adminProfile']);
    $sidebarLayout = $settings['sidebarLayout'] ?? null;
    foreach (is_array($sidebarLayout) ? $sidebarLayout : [] as $widget) {
      if (
        is_array($widget) &&
        ($widget['type'] ?? null) === 'profile' &&
        ($widget['isVisible'] ?? true) !== false
      ) {
        $profile = voncms_project_public_admin_profile($storedAdminProfile);
        if ($profile !== null) {
          $settings['adminProfile'] = $profile;
        }
        break;
      }
    }

    voncms_mask_settings_projection($settings);
    $settings['_canManageSecrets'] = false;

    return voncms_project_public_runtime_settings($settings);
  }
}

if (!function_exists('voncms_get_cached_public_settings_projection')) {
  /** @return array<string, mixed> */
  function voncms_get_cached_public_settings_projection(PDO $pdo): array
  {
    require_once __DIR__ . '/api/public_cache_helper.php';
    $settings =
      voncms_public_cache_remember_array(
        voncms_public_settings_cache_key(),
        static fn(): array => voncms_build_public_settings_projection($pdo),
        static fn(array $value): bool => ($value['_canManageSecrets'] ?? null) === false &&
          is_string($value['activeThemeId'] ?? null) &&
          is_array($value['publicCategories'] ?? null) &&
          is_array($value['navigation'] ?? null) &&
          array_key_exists('pluginConfig', $value) &&
          array_key_exists('theme', $value),
      ) ?? voncms_build_public_settings_projection($pdo);

    // These empty maps are deliberately JSON objects in the live public projection.
    foreach (['pluginConfig', 'theme'] as $map) {
      if (($settings[$map] ?? null) === []) {
        $settings[$map] = new stdClass();
      }
    }
    return $settings;
  }
}

if (!function_exists('voncms_load_public_runtime_context')) {
  /**
   * Load and normalize the complete allowlisted settings projection required by public SSR.
   * Response decisions, redirects, and HTML output remain owned by index.php.
   *
   * @return array<string, mixed>
   */
  function voncms_load_public_runtime_context(
    PDO $pdo,
    string $basePath,
    string $path,
    int $publicListingPage,
    string $defaultDomainUrl,
    string $defaultSeoTitle,
    string $defaultSeoDescription,
    bool $usePublicCache = false,
  ): array {
    if ($usePublicCache) {
      $publicSettings = voncms_get_cached_public_settings_projection($pdo);
    } else {
      $publicSettings = voncms_build_public_settings_projection($pdo);
    }
    $permalinkStructure = (string) ($publicSettings['permalinkStructure'] ?? 'slug');
    $listingLimit = max(6, min(50, (int) ($publicSettings['postsPerPage'] ?? 6)));
    $listingOffset = (max(1, $publicListingPage) - 1) * $listingLimit;

    $timeZone = 'UTC';
    $storedTimeZone = trim((string) ($publicSettings['timeZone'] ?? ''));
    if (in_array($storedTimeZone, timezone_identifiers_list(), true)) {
      $timeZone = $storedTimeZone;
    }

    $dateFormat = 'month_day_year_long';
    $storedDateFormat = (string) ($publicSettings['dateFormat'] ?? '');
    if (
      in_array(
        $storedDateFormat,
        [
          'month_day_year_long',
          'month_day_year_short',
          'day_month_year_long',
          'day_month_year_short',
          'day_month_year_numeric',
          'month_day_year_numeric',
          'iso',
        ],
        true,
      )
    ) {
      $dateFormat = $storedDateFormat;
    }

    $activeThemeId = (string) ($publicSettings['activeThemeId'] ?? '');
    $themeCustomization = is_array($publicSettings['theme'] ?? null)
      ? $publicSettings['theme']
      : null;

    $discussionEnabled = true;
    if (array_key_exists('discussionEnabled', $publicSettings)) {
      $discussionEnabled = (bool) $publicSettings['discussionEnabled'];
    }

    $schemaLanguage = '';
    $htmlLang = 'en';
    $openGraphLocale = '';
    $siteLanguage = (string) ($publicSettings['site_language'] ?? '');
    if ($siteLanguage !== '') {
      $schemaLanguage = voncms_normalize_schema_language($siteLanguage);
      if ($schemaLanguage !== '') {
        $htmlLang = $schemaLanguage;
        if ($schemaLanguage === 'ms') {
          $openGraphLocale = 'ms_MY';
        } elseif (preg_match('/^[a-z]{2,3}-[A-Z]{2}$/', $schemaLanguage)) {
          $openGraphLocale = str_replace('-', '_', $schemaLanguage);
        }
      }
    }

    $seoTitle = $defaultSeoTitle;
    $siteName = $defaultSeoTitle;
    $siteNameValue = trim((string) ($publicSettings['siteName'] ?? ''));
    if ($siteNameValue !== '') {
      $siteName = $siteNameValue;
      $seoTitle = $siteName;
    }

    $seoDescription = $defaultSeoDescription;
    $siteDescription = $defaultSeoDescription;
    $siteDescriptionValue = (string) ($publicSettings['siteDescription'] ?? $defaultSeoDescription);
    $siteDescription = voncms_clean_seo_description(
      $siteDescriptionValue,
      max(160, mb_strlen($siteDescriptionValue, 'UTF-8')),
    );
    $seoDescription = voncms_truncate_word_safe($siteDescription, 160);

    $domainUrl = function_exists('voncms_resolve_public_base_url')
      ? voncms_resolve_public_base_url($defaultDomainUrl, $basePath)
      : trim((string) $defaultDomainUrl);
    $configuredDomainUrl = trim((string) ($publicSettings['domainUrl'] ?? ''));
    if (function_exists('voncms_resolve_public_base_url')) {
      $domainUrl = voncms_resolve_public_base_url($configuredDomainUrl, $basePath) ?: $domainUrl;
    } elseif ($configuredDomainUrl !== '') {
      $domainUrl = rtrim($configuredDomainUrl, '/');
    }

    $logoUrl = (string) ($publicSettings['logoUrl'] ?? '');
    $useLogoAsTitle = filter_var(
      $publicSettings['useLogoAsTitle'] ?? false,
      FILTER_VALIDATE_BOOLEAN,
    );
    $headerIdentityMode = trim((string) ($publicSettings['headerIdentityMode'] ?? ''));
    if (!in_array($headerIdentityMode, ['logo_and_text', 'logo_only', 'text_only'], true)) {
      $headerIdentityMode = $useLogoAsTitle ? 'logo_only' : 'logo_and_text';
    }
    $useLogoAsTitle = $headerIdentityMode === 'logo_only';
    $invertLogoInDarkMode = filter_var(
      $publicSettings['invertLogoInDarkMode'] ?? false,
      FILTER_VALIDATE_BOOLEAN,
    );

    $faviconUrl = voncms_normalize_public_media_url($publicSettings['faviconUrl'] ?? '');
    $faviconUrl = voncms_absolute_public_url($faviconUrl, $domainUrl);
    $faviconVersion = '';
    if ($faviconUrl !== '') {
      $localPath =
        __DIR__ . '/' . ltrim((string) (parse_url($faviconUrl, PHP_URL_PATH) ?? ''), '/');
      $faviconVersion = file_exists($localPath)
        ? (string) filemtime($localPath)
        : substr(md5($faviconUrl), 0, 8);
    }

    $adsenseVerification = '';
    $adsSettings = $publicSettings['ads'] ?? null;
    if (is_array($adsSettings) && !empty($adsSettings['adsenseVerification'])) {
      $adsenseVerification = (string) $adsSettings['adsenseVerification'];
    }

    $seo = is_array($publicSettings['seo'] ?? null) ? $publicSettings['seo'] : [];
    $articleSchemaType = voncms_normalize_article_schema_type($seo['articleSchemaType'] ?? null);
    $seoUrl = $domainUrl . '/';
    $schemaData = voncms_is_private_spa_shell_route($path)
      ? null
      : [
        '@context' => 'https://schema.org',
        '@type' => 'WebSite',
        'name' => $seoTitle,
        'url' => $seoUrl,
        'description' => $seoDescription,
      ];

    return [
      'publicSettingsSnapshot' => $publicSettings,
      'publicContentCurrentTime' => date('Y-m-d H:i:s'),
      'permalinkStructureValue' => $permalinkStructure,
      'publicListingLimit' => $listingLimit,
      'publicListingOffset' => $listingOffset,
      'timeZoneValue' => $timeZone,
      'dateFormatValue' => $dateFormat,
      'activeThemeId' => $activeThemeId,
      'themeCustomization' => $themeCustomization,
      'discussionEnabledValue' => $discussionEnabled,
      'htmlLang' => $htmlLang,
      'schemaLanguage' => $schemaLanguage,
      'openGraphLocale' => $openGraphLocale,
      'siteName' => $siteName,
      'siteDescription' => $siteDescription,
      'seoTitle' => $seoTitle,
      'seoDescription' => $seoDescription,
      'domainUrl' => $domainUrl,
      'seoUrl' => $seoUrl,
      'logoUrl' => $logoUrl,
      'headerIdentityMode' => $headerIdentityMode,
      'useLogoAsTitle' => $useLogoAsTitle,
      'invertLogoInDarkMode' => $invertLogoInDarkMode,
      'faviconUrl' => $faviconUrl,
      'faviconVersion' => $faviconVersion,
      'adsenseVerification' => $adsenseVerification,
      'seo' => $seo,
      'articleSchemaType' => $articleSchemaType,
      'schemaData' => $schemaData,
    ];
  }
}

if (!function_exists('voncms_load_public_theme_manifest')) {
  /** @return array<array-key, mixed> */
  function voncms_load_public_theme_manifest(string $publicDirectory, string $themeId): array
  {
    if (!preg_match('/^theme-[a-z0-9][a-z0-9-]*$/D', $themeId)) {
      return [];
    }
    $paths = [$publicDirectory . '/themes/' . $themeId . '/theme.json'];
    $sourcePaths = glob(dirname($publicDirectory) . '/src/themes/*/theme.json');
    if (is_array($sourcePaths)) {
      $paths = array_merge($paths, $sourcePaths);
    }
    foreach ($paths as $file) {
      if (!is_file($file)) {
        continue;
      }
      $json = @file_get_contents($file, false, null, 0, 16385);
      if (!is_string($json) || strlen($json) > 16384) {
        continue;
      }
      $manifest = json_decode($json, true);
      if (is_array($manifest) && ($manifest['id'] ?? null) === $themeId) {
        return $manifest;
      }
    }
    return [];
  }
}

if (!function_exists('voncms_public_theme_startup')) {
  /** @return array{colorScheme: 'light'|'dark', background: string, text: string}|null */
  function voncms_public_theme_startup(mixed $manifest): ?array
  {
    $startup = is_array($manifest) ? $manifest['startup'] ?? null : null;
    if (!is_array($startup)) {
      return null;
    }
    $scheme = $startup['colorScheme'] ?? null;
    $background = $startup['background'] ?? null;
    $text = $startup['text'] ?? null;
    if (
      !in_array($scheme, ['light', 'dark'], true) ||
      !is_string($background) ||
      !preg_match('/^#[\da-f]{6}$/iD', $background) ||
      !is_string($text) ||
      !preg_match('/^#[\da-f]{6}$/iD', $text)
    ) {
      return null;
    }
    return ['colorScheme' => $scheme, 'background' => $background, 'text' => $text];
  }
}

if (!function_exists('voncms_resolve_public_assets')) {
  /**
   * @return array{assetPrefix:string, jsFile:string, cssFile:string}
   */
  function voncms_resolve_public_assets(string $assetsDir, bool $rootShim): array
  {
    $jsFile = '';
    $cssFile = '';
    $shell = dirname($assetsDir) . '/index.html';
    if (is_file($shell) && filesize($shell) <= 1048576) {
      $html = @file_get_contents($shell);
      if (
        is_string($html) &&
        preg_match_all('~\b(?:src|href)\s*=\s*["\x27]([^"\x27]+)["\x27]~i', $html, $references)
      ) {
        foreach ($references[1] as $reference) {
          $path = parse_url($reference, PHP_URL_PATH);
          if (!is_string($path) || basename(str_replace('\\', '/', dirname($path))) !== 'assets') {
            continue;
          }
          $file = basename($path);
          if (!is_file($assetsDir . '/' . $file)) {
            continue;
          }
          if (preg_match('/^index-[a-zA-Z0-9_-]+\.js$/D', $file)) {
            $jsFile = $file;
          }
          if (preg_match('/^index-[a-zA-Z0-9_-]+\.css$/D', $file)) {
            $cssFile = $file;
          }
        }
      }
    }
    $jsFromShell = $jsFile !== '';
    $cssFromShell = $cssFile !== '';
    if (is_dir($assetsDir)) {
      $files = scandir($assetsDir);
      if (is_array($files)) {
        foreach ($files as $file) {
          if (!$jsFromShell && preg_match('/^index-.*\.js$/', $file)) {
            $jsFile = $file;
          }
          if (!$cssFromShell && preg_match('/^index-.*\.css$/', $file)) {
            $cssFile = $file;
          }
        }
      }
    }

    return [
      'assetPrefix' => $rootShim ? 'dist/assets/' : 'assets/',
      'jsFile' => $jsFile !== '' ? $jsFile : 'index.js',
      'cssFile' => $cssFile !== '' ? $cssFile : 'index.css',
    ];
  }
}
