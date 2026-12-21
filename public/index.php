<?php

/**
 * VonCMS - Server-Side SEO Engine
 * Handles dynamic meta tags for better search engine crawling
 */

// PHP Version Enforcement (clear HTML error page)
if (version_compare(PHP_VERSION, '8.2.0', '<')) {
  http_response_code(500);
  exit('<!DOCTYPE html><html><head><meta charset="UTF-8"><title>VonCMS - PHP Version Error</title><style>body{font-family:system-ui,sans-serif;max-width:600px;margin:60px auto;padding:0 20px;line-height:1.6}h1{color:#dc2626}code{background:#f3f4f6;padding:2px 6px;border-radius:4px}</style></head><body><h1>VonCMS Requires PHP 8.2+</h1><p>Your server is running <code>' . htmlspecialchars(PHP_VERSION) . '</code>.</p><p>Please upgrade to <strong>PHP 8.2</strong> or higher via your hosting control panel, then refresh this page. PHP 8.3+ is recommended.</p></body></html>');
}

$rawDir = dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
$scriptDir = trim(str_replace('\\', '/', $rawDir), '/.');
$basePath = $scriptDir === '' ? '/' : '/' . $scriptDir . '/';

require_once __DIR__ . '/seo_route_helper.php';
require_once __DIR__ . '/seo_response_helper.php';

// ============================================
// ULTRA-EARLY INTERCEPTOR: Robots, Sitemap & RSS
// ============================================
// Catch exact install-root crawler routes before heavy security and SEO logic.
if (isset($_SERVER['REQUEST_URI'])) {
  $seoEndpointFile = voncms_match_seo_endpoint($_SERVER['REQUEST_URI'], $basePath);
  if ($seoEndpointFile !== null) {
    $seoEndpointTarget = __DIR__ . '/' . $seoEndpointFile;
    if (file_exists($seoEndpointTarget)) {
      header('X-VonCMS-Source: SEO-Engine-Ultra');
      require_once $seoEndpointTarget;
      exit();
    }
  }
}

// ============================================
// SECURITY: Block /install if already installed
// ============================================
$requestUri = $_SERVER['REQUEST_URI'] ?? '';
$currentPath = voncms_request_path($requestUri);
if ($basePath !== '/' && stripos($currentPath, $basePath) === 0) {
  $currentPath = substr($currentPath, strlen($basePath));
}
$currentPath = trim($currentPath, '/');
$path = $currentPath;

if (in_array(strtolower($currentPath), ['index.html', 'index.php'], true)) {
  voncms_send_redirect($basePath);
}

// ============================================
// CANONICAL REDIRECT (Trailing Slashes & Double Slashes)
// ============================================
$canonicalRedirectLocation = voncms_canonical_redirect_location(
  $requestUri,
  $_SERVER['QUERY_STRING'] ?? '',
  $basePath,
  $currentPath,
);
if ($canonicalRedirectLocation !== null) {
  voncms_send_redirect($canonicalRedirectLocation);
}

// ============================================
// CORE RUNTIME HELPERS
// ============================================
// Initialise the security layer before installation and maintenance checks.
require_once __DIR__ . '/security.php';
require_once __DIR__ . '/media_variants.php';
require_once __DIR__ . '/content_metrics_helper.php';
require_once __DIR__ . '/scheduler_helper.php';
require_once __DIR__ . '/seo_schema_helper.php';
require_once __DIR__ . '/public_render_helper.php';
require_once __DIR__ . '/api/analytics_consent_helper.php';

$maintenanceFlag = __DIR__ . '/data/maintenance.flag';

// ============================================
// INSTALLATION ENFORCER (Fix for Nested Path Loophole)
// ============================================
$configFile = __DIR__ . '/von_config.php';
$lockFile = __DIR__ . '/install.lock';

if (!file_exists($configFile)) {
  // If config is missing but LOCK exists, block everything (Security Clamp)
  if (file_exists($lockFile)) {
    http_response_code(403);
    die('<h1>System Locked</h1><p>Manual intervention required. Configuration missing but installation is locked. Please restore <code>von_config.php</code>.</p>');
  }

  if (!InstallBootstrap::ensureKey()) {
    http_response_code(500);
    die('<h1>Installer unavailable</h1><p>VonCMS could not create <code>data/install_setup.key.php</code>. Check that the data directory is writable, then reload this page.</p>');
  }

  // Allow only: /install, /api/*, /assets/*
  // We use strict checking to prevent /install/install/ loops
  $isInstall = strtolower($currentPath) === 'install';
  $isApi = stripos($currentPath, 'api/') === 0;
  $isAssets = stripos($currentPath, 'assets/') === 0;

  if (!$isInstall && !$isApi && !$isAssets) {
    header('Location: ' . $basePath . 'install');
    exit();
  }
}
// ============================================
// MAINTENANCE MODE (File-based Check)
// ============================================
if (file_exists($maintenanceFlag)) {
  // SECURITY BYPASS:
  // 1. Allow /login and /admin (so you can reach the door)
  // 2. Allow logged-in ADMINS (so you can see the whole house)

  $isLoginOrAdminPath = preg_match('/^(login|admin)(\/|$)/i', $currentPath);
  $isAdminUser = SessionManager::isAdmin();

  $bypass = $isLoginOrAdminPath || $isAdminUser;

  if (!$bypass) {

    http_response_code(503);
    header('Retry-After: 3600');
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    // Simple standalone HTML
?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title>Site Maintenance</title>
      <style>
        body {
          font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
          background: #f8fafc;
          color: #334155;
          display: flex;
          align-items: center;
          justify-content: center;
          height: 100vh;
          margin: 0;
        }

        .card {
          background: white;
          padding: 2.5rem;
          border-radius: 1rem;
          box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
          text-align: center;
          max-width: 450px;
          width: 90%;
        }

        h1 {
          color: #0f172a;
          margin: 0 0 1rem 0;
          font-size: 1.8rem;
        }

        p {
          margin: 0;
          line-height: 1.6;
        }

        .icon {
          font-size: 3rem;
          margin-bottom: 1rem;
        }
      </style>
    </head>

    <body>
      <div class="card">
        <div class="icon">&#128736;&#65039;</div>
        <h1>Under Maintenance</h1>
        <p>We are currently performing scheduled maintenance to improve our systems. We will be back shortly.</p>
      </div>
    </body>

    </html>
    <?php exit();
  }
}

// SECURITY: Block /install route if config file exists (= already installed)
// We check file existence, not DB connection, because:
// - Config file or LOCK file presence = installation completed
// - DB may be temporarily down (maintenance/restart)
// - Don't want users accessing install wizard during DB outage
if (strtolower($currentPath) === 'install') {
  if (file_exists($configFile) || file_exists($lockFile)) {
    header('Location: ' . $basePath);
    exit();
  }
}
// ============================================
// DATABASE CONNECTION CHECK
// ============================================
$isInstallPath = preg_match('/^install(\/|$)/i', $currentPath) === 1;

// Only check if config exists AND not on install page
if (file_exists($configFile) && !$isInstallPath) {
  require_once $configFile;
  voncms_apply_site_timezone($pdo ?? null);

  // If config exists but $pdo is null = DB connection failed
  if (!isset($pdo) || $pdo === null) {
    // Check if credentials are actually configured (not empty defaults)
    if (!empty($db_host) && !empty($db_name)) {
      // Credentials exist but connection failed = show error
      http_response_code(503); ?>
      <!DOCTYPE html>
      <html lang="en">

      <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Database Error</title>
        <style>
          body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
            background: #f1f5f9;
          }

          .error-box {
            text-align: center;
            padding: 40px;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
            max-width: 500px;
          }

          h1 {
            color: #dc2626;
            margin: 0 0 16px;
            font-size: 24px;
          }

          p {
            color: #64748b;
            margin: 0;
            line-height: 1.6;
          }
        </style>
      </head>

      <body>
        <div class="error-box">
          <h1>Error establishing a database connection</h1>
          <p>This either means that the database server is down, or the database credentials are incorrect.</p>
        </div>
      </body>

      </html>
<?php exit();
    }
    // If credentials empty = not installed yet, let it continue to install wizard
  }

  // ============================================
  if (isset($pdo) && $pdo) {
    voncms_run_scheduler_if_due($pdo, __DIR__ . '/data/scheduler.lock');
  }

  // VONSEO REDIRECT ENGINE (INTEGRATED)
  // ============================================
  if (isset($pdo) && $pdo) {
    try {
      $publicRedirect = voncms_resolve_public_redirect(
        $pdo,
        $_SERVER['REQUEST_URI'] ?? '/',
        $basePath,
        $_SERVER['HTTP_HOST'] ?? '',
      );
      if ($publicRedirect !== null) {
        voncms_record_public_redirect_hit($pdo, $publicRedirect['sourcePath']);
        voncms_send_redirect(
          $publicRedirect['location'],
          $publicRedirect['status'],
          'VonCMS-Public',
        );
      }
    } catch (Throwable $e) {
      /* Silent fail */
    }
  }
}

// ============================================
// BRANDING
// ============================================
header('X-Powered-By: VonCMS', true);

// ============================================
// SERVER-SIDE SEO ENGINE
// ============================================

// Default SEO values (white-label friendly)
$seoTitle = 'My Website';
$seoDescription = 'Built with CMS Core';
$seoImage = '';
$seoImageKind = '';
$seoOgType = 'website';
$seoRobots = 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1';
$schemaData = null;
$homepagePosts = [];
$categoryLandingPosts = [];
$publicListingPage = 1;
$publicListingLimit = 6;
$publicListingOffset = 0;
$publicListingHasNextPage = false;
$publicListingPageInRange = true;
$htmlLang = 'en'; // Global fallback for site language
$schemaLanguage = '';
$openGraphLocale = '';
$publicSettingsSnapshot = [];
$hasPublicSettingsSnapshot = false;
$permalinkStructureValue = 'slug';
$activeThemeId = '';
$themeCustomization = null;
$discussionEnabledValue = true;
$timeZoneValue = 'UTC';
$dateFormatValue = 'month_day_year_long';
$siteName = $seoTitle;
$siteDescription = $seoDescription;
$logoUrl = '';
$headerIdentityMode = 'logo_and_text';
$useLogoAsTitle = false;
$invertLogoInDarkMode = false;
$faviconUrl = '';
$faviconVersion = '';
$adsenseVerification = '';
$seo = [];
$articleSchemaType = 'Article';
$rawDiscoveryQueryString = $_SERVER['QUERY_STRING'] ?? '';
$firstCategoryQueryValue = voncms_first_query_value($rawDiscoveryQueryString, 'category', 100);
$firstSearchQueryValue = voncms_first_query_value($rawDiscoveryQueryString, 'search', 120);
$firstPageQueryValue = voncms_first_query_value($rawDiscoveryQueryString, 'page', 10);
$publicListingPage = voncms_normalize_public_page(
  $firstPageQueryValue ?? ($_GET['page'] ?? 1),
);
$selectedCategoryParam = $firstCategoryQueryValue ??
  voncms_normalize_discovery_query($_GET['category'] ?? '', 100);
$isCategoryLanding = $selectedCategoryParam !== '';
$selectedCategoryName = '';
$categoryPostCount = 0;
$categoryCaseFolded = false;
$homepageDiscoveryCategory = $selectedCategoryParam;
$homepageDiscoverySearch = $firstSearchQueryValue ??
  voncms_normalize_discovery_query($_GET['search'] ?? '', 120);
$hasHomepageDiscoverySearchQuery = voncms_has_nonempty_query_value(
  $rawDiscoveryQueryString,
  'search',
);
$hasHomepageDiscoveryQuery =
  $homepageDiscoveryCategory !== '' ||
  $hasHomepageDiscoverySearchQuery ||
  $publicListingPage > 1;
if (voncms_is_private_spa_shell_route($path)) {
  $seoRobots = 'noindex, nofollow';
} elseif (voncms_is_homepage_path($path) && $hasHomepageDiscoverySearchQuery) {
  $seoRobots = 'noindex, follow';
}

// Public installs use the configured canonical Domain URL. Request-derived
// origins remain available only for loopback/private development hosts.
$domainUrl = voncms_resolve_public_base_url('', $basePath);
$seoUrl = $domainUrl !== '' ? $domainUrl . '/' : '';

// Try to load site settings from database
try {
  if (file_exists($configFile)) {
    require_once $configFile;
    $publicContentCurrentTime = date('Y-m-d H:i:s');

    if (isset($pdo)) {
      $runtimeContext = voncms_load_public_runtime_context(
        $pdo,
        $basePath,
        $path,
        $publicListingPage,
        $domainUrl,
        $seoTitle,
        $seoDescription,
        !voncms_is_private_spa_shell_route($path),
      );
      $publicSettingsSnapshot = $runtimeContext['publicSettingsSnapshot'];
      $hasPublicSettingsSnapshot = true;
      $publicContentCurrentTime = $runtimeContext['publicContentCurrentTime'];
      $permalinkStructureValue = $runtimeContext['permalinkStructureValue'];
      $publicListingLimit = $runtimeContext['publicListingLimit'];
      $publicListingOffset = $runtimeContext['publicListingOffset'];
      $timeZoneValue = $runtimeContext['timeZoneValue'];
      $dateFormatValue = $runtimeContext['dateFormatValue'];
      $activeThemeId = $runtimeContext['activeThemeId'];
      $themeCustomization = $runtimeContext['themeCustomization'];
      $discussionEnabledValue = $runtimeContext['discussionEnabledValue'];
      $htmlLang = $runtimeContext['htmlLang'];
      $schemaLanguage = $runtimeContext['schemaLanguage'];
      $openGraphLocale = $runtimeContext['openGraphLocale'];
      $siteName = $runtimeContext['siteName'];
      $siteDescription = $runtimeContext['siteDescription'];
      $seoTitle = $runtimeContext['seoTitle'];
      $seoDescription = $runtimeContext['seoDescription'];
      $domainUrl = $runtimeContext['domainUrl'];
      $seoUrl = $runtimeContext['seoUrl'];
      $logoUrl = $runtimeContext['logoUrl'];
      $headerIdentityMode = $runtimeContext['headerIdentityMode'];
      $useLogoAsTitle = $runtimeContext['useLogoAsTitle'];
      $invertLogoInDarkMode = $runtimeContext['invertLogoInDarkMode'];
      $faviconUrl = $runtimeContext['faviconUrl'];
      $faviconVersion = $runtimeContext['faviconVersion'];
      $adsenseVerification = $runtimeContext['adsenseVerification'];
      $seo = $runtimeContext['seo'];
      $articleSchemaType = $runtimeContext['articleSchemaType'];
      $schemaData = $runtimeContext['schemaData'];

      if ($domainUrl === '') {
        $seoRobots = 'noindex, nofollow';
        $seoUrl = '';
        $schemaData = null;
      }

      if ($isCategoryLanding && voncms_is_homepage_path($path)) {
        $selectedCategoryName = $selectedCategoryParam;
        if ($selectedCategoryName === '') {
          $selectedCategoryName = 'Uncategorized';
        }

        try {
          $categoryMatch = voncms_fetch_public_category_match(
            $pdo,
            $selectedCategoryName,
            $publicContentCurrentTime,
          );
          $storedCategoryName = $categoryMatch['name'] ?? '';
          $categoryPostCount = $categoryMatch['postCount'] ?? 0;
          $categoryCaseFolded = $categoryMatch['caseFolded'] ?? false;
          if ($categoryPostCount > 0) {
            $canonicalCategoryQuery = voncms_build_category_canonical_query(
              $rawDiscoveryQueryString,
              $storedCategoryName,
              $publicListingPage,
            );
            if (
              $storedCategoryName !== '' &&
              ($storedCategoryName !== $selectedCategoryName ||
                $canonicalCategoryQuery !== $rawDiscoveryQueryString)
            ) {
              voncms_send_redirect($domainUrl . '/?' . $canonicalCategoryQuery);
            }
            if ($storedCategoryName !== '') {
              $selectedCategoryName = $storedCategoryName;
            }
          }
        } catch (Throwable $categorySeoError) {
          $categoryPostCount = 0;
          $categoryLandingPosts = [];
        }

        $categoryPageSuffix = $publicListingPage > 1
          ? ' - Page ' . $publicListingPage
          : '';
        $seoTitle = $selectedCategoryName . $categoryPageSuffix . ' - ' . $siteName;
        $categoryDescriptionContext = trim((string) $siteDescription) !== ''
          ? $siteDescription
          : $siteName;
        $seoDescription = voncms_truncate_word_safe(
          $selectedCategoryName . ' - ' . $categoryDescriptionContext,
          160,
        );
        $categorySeoQuery = voncms_build_public_page_query(
          '',
          $publicListingPage,
          $selectedCategoryName,
        );
        $seoUrl = $domainUrl . '/?' . $categorySeoQuery;
        $seoRobots = $categoryPostCount > 0 ? 'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1' : 'noindex, follow';
        if ($hasHomepageDiscoverySearchQuery) {
          $seoRobots = 'noindex, follow';
        }
        $schemaData = [
          '@context' => 'https://schema.org',
          '@type' => 'CollectionPage',
          'name' => $seoTitle,
          'url' => $seoUrl,
          'description' => $seoDescription,
        ];
      }

      $hasDisplayNameColumn = voncms_has_display_name_column($pdo);
      $authorNameSql = $hasDisplayNameColumn
        ? "COALESCE(NULLIF(u.display_name, ''), u.username)"
        : 'u.username';
      $authorDisplayNameSql = $hasDisplayNameColumn ? 'u.display_name' : 'NULL';

      // Parse URL to detect post/page slug
      $requestUri = $_SERVER['REQUEST_URI'] ?? '';
      $path = voncms_request_path($requestUri);

      // Remove base path from URL
      if ($basePath !== '/' && strpos($path, $basePath) === 0) {
        $path = substr($path, strlen($basePath));
      }
      $path = trim($path, '/');
      $publicRouteSegments = voncms_public_route_segments($path);
      $isPublicContentRoute = voncms_is_public_content_path($path);

      // Check for /post/{slug} or /blog/{slug} pattern
      if ($isPublicContentRoute && preg_match('/^(post|blog)\/([^\/]+)$/i', $path, $matches)) {
        $slugOrId = $matches[2];
        // Only canonical integer tokens can be legacy IDs; leading zeros/exponents are slugs.
        $isId = preg_match('/^[1-9][0-9]*$/D', $slugOrId) === 1;

        $post = voncms_fetch_public_post(
          $pdo,
          $slugOrId,
          $isId,
          $publicContentCurrentTime,
          $authorNameSql,
          $authorDisplayNameSql,
          true,
        );

        if ($post) {
          // Collapse any legacy /post|/blog route to the configured canonical permalink,
          // but avoid redirecting when the request is already on the canonical path.
          if ((string) ($post['slug'] ?? '') !== '') {
            $targetPath = buildCanonicalContentPath(
              $post,
              $permalinkStructureValue,
              'post',
            );
            $normalizedRequestPath = '/' . ltrim($path, '/');
            if ($normalizedRequestPath !== $targetPath) {
              $queryString =
                isset($_SERVER['QUERY_STRING']) && !empty($_SERVER['QUERY_STRING'])
                  ? '?' . $_SERVER['QUERY_STRING']
                  : '';
              voncms_send_redirect($domainUrl . $targetPath . $queryString);
            }
          }

          $post = ResponseHelper::normalizeContentAuthor($post);
          $cleanTitle = html_entity_decode($post['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
          $seoTitle = $cleanTitle . ' | ' . $seoTitle;

          $desc = voncms_pick_seo_description($post);
          $cleanDesc = voncms_clean_seo_description($desc);
          if ($cleanDesc !== '') {
            $seoDescription = $cleanDesc;
          }

          $seoImage = $post['image_url'] ?? '';
          $seoImageKind = 'featured';

          $seoOgType = 'article';

          // --------------------------------------------
          // Construct Absolute URLs for Open Graph
          // --------------------------------------------

          // Construct Full URL for og:url & Canonical
          // FIX: Use calculated permalink instead of mirroring the request path
          $canonicalPath = buildCanonicalContentPath(
            $post,
            $permalinkStructureValue,
            'post',
          );
          $seoUrl = $domainUrl . $canonicalPath;
          voncms_apply_content_schema(
            $schemaData,
            $post,
            'post',
            $seoDescription,
            $seoImage,
            $seoUrl,
            $domainUrl,
            $articleSchemaType,
            $schemaLanguage,
          );
        }
      }

      // Check for public profile route. Keep SSR profile SEO on public-safe fields only:
      // username, display_name, avatar, and bio. Do not expose role/email/joined date/internal IDs here.
      elseif (
        $publicRouteSegments !== null &&
        count($publicRouteSegments) === 2 &&
        strtolower($publicRouteSegments[0]) === 'profile'
      ) {
        $profileUsername = $publicRouteSegments[1];
        $profileUser = voncms_resolve_public_profile($pdo, $profileUsername);

        if ($profileUser) {
          $profileDisplayName = trim((string) ($profileUser['display_name'] ?? ''));
          $profileName = html_entity_decode($profileDisplayName !== '' ? $profileDisplayName : (string) ($profileUser['username'] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
          $profileBio = trim((string) ($profileUser['bio'] ?? ''));
          $profileDescription = voncms_clean_seo_description($profileBio);
          if ($profileDescription === '') {
            $profileDescription = voncms_truncate_word_safe(
              'Profile of ' . $profileName . ' on ' . ($siteName ?? $seoTitle),
              160,
            );
          }
          $profileAvatar = ResponseHelper::scrubAvatarUrl((string) ($profileUser['avatar'] ?? ''));
          $profileAvatar = voncms_normalize_public_media_url($profileAvatar);
          $profileAvatar = voncms_absolute_public_url($profileAvatar, $domainUrl);
          $profilePath = '/profile/' . rawurlencode((string) $profileUser['username']);

          $seoTitle = $profileName . ' | ' . $seoTitle;
          $seoDescription = $profileDescription;
          $seoImage = $profileAvatar;
          $seoImageKind = 'profile';
          $seoUrl = $domainUrl . $profilePath;
          $seoOgType = 'profile';
          $schemaPerson = [
            '@type' => 'Person',
            'name' => $profileName,
            'url' => $seoUrl,
          ];
          if ($profileDescription !== '') {
            $schemaPerson['description'] = $profileDescription;
          }
          if (!empty($profileAvatar)) {
            $schemaPerson['image'] = $profileAvatar;
          }
          $schemaData = [
            '@context' => 'https://schema.org',
            '@type' => 'ProfilePage',
            'name' => $profileName . ' | ' . ($siteName ?? 'Profile'),
            'url' => $seoUrl,
            'description' => $profileDescription,
            'mainEntity' => $schemaPerson,
          ];
        }
      }

      // Check for plain slug (could be post or page)
      // Apply the same normalized admission policy as the SPA before basename lookup.
      elseif ($path !== '' && $isPublicContentRoute) {
        // Handle Permalink Structures (Date/Category/Plain)
        // e.g. /2023/12/my-slug or /category/my-slug -> extract 'my-slug'
        $slugOrId = basename($path);
        $resolvedContentType = 'post';

        // Only the Page fallback namespace uses Page IDs; ordinary numeric slugs stay exact.
        $pageIdRoute = voncms_is_explicit_page_id_request($path, (string) ($_SERVER['QUERY_STRING'] ?? ''));
        $post = $pageIdRoute ? false : voncms_fetch_public_post(
          $pdo,
          $slugOrId,
          false,
          $publicContentCurrentTime,
          $authorNameSql,
          $authorDisplayNameSql,
          true,
        );

        if (!$post) {
          // Try pages
          $pagePublishedAtSql = voncms_publication_column_sql($pdo, 'pages', 'p');
          $pageLookup = $pageIdRoute ? 'p.id = ?' : 'p.slug = ?';
          $stmt = $pdo->prepare(
            "SELECT p.id, p.title, p.slug, p.content, p.excerpt, p.author, p.author_id, p.meta_description, p.keywords, p.created_at, p.updated_at, {$pagePublishedAtSql}, p.status, $authorNameSql AS author_name, u.username AS author_username, $authorDisplayNameSql AS author_display_name, u.avatar AS author_avatar FROM pages p LEFT JOIN users u ON p.author_id = u.id WHERE {$pageLookup} AND p.status = 'published' LIMIT 1"
          );
          $stmt->execute([$pageIdRoute ? $slugOrId : $path]);
          $post = $stmt->fetch(PDO::FETCH_ASSOC);
          if ($post) {
            $resolvedContentType = 'page';
          }
        }

        if ($post) {
          $post = ResponseHelper::normalizeContentAuthor($post);
          $cleanTitle = html_entity_decode($post['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
          $seoTitle = $cleanTitle . ' | ' . $seoTitle;

          $desc = voncms_pick_seo_description($post);
          $cleanDesc = voncms_clean_seo_description($desc);
          if ($cleanDesc !== '') {
            $seoDescription = $cleanDesc;
          }

          $seoImage = $post['image_url'] ?? '';
          $seoImageKind = $resolvedContentType === 'post' ? 'featured' : '';

          // --------------------------------------------
          // Construct Absolute URLs for Open Graph (Plain Slug)
          // --------------------------------------------
          // $domainUrl is now defined globally above
          $canonicalQueryString =
            isset($_SERVER['QUERY_STRING']) && !empty($_SERVER['QUERY_STRING'])
              ? '?' . $_SERVER['QUERY_STRING']
              : '';

          if ($resolvedContentType === 'post') {
            $canonicalPath = buildCanonicalContentPath(
              $post,
              $permalinkStructureValue,
              'post',
            );
            $normalizedRequestPath = '/' . ltrim($path, '/');

            // Canonical Permalink Redirect: keep fallback slug matching, but always collapse to the official permalink.
            if ($normalizedRequestPath !== $canonicalPath) {
              voncms_send_redirect($domainUrl . $canonicalPath . $canonicalQueryString);
            }

            $seoUrl = $domainUrl . $canonicalPath;
          } else {
            $canonicalPath = buildCanonicalContentPath($post, 'slug', 'page');
            if ('/' . ltrim($path, '/') !== parse_url($canonicalPath, PHP_URL_PATH)) {
              voncms_send_redirect($domainUrl . $canonicalPath);
            }
            $seoUrl = $domainUrl . $canonicalPath;
          }
          $seoOgType = $resolvedContentType === 'page' ? 'website' : 'article';
          voncms_apply_content_schema(
            $schemaData,
            $post,
            $resolvedContentType,
            $seoDescription,
            $seoImage,
            $seoUrl,
            $domainUrl,
            $articleSchemaType,
            $schemaLanguage,
          );
        }
      }

      $isPreheadNotFoundRoute =
        $path !== '' &&
        empty($post) &&
        empty($profileUser) &&
        !voncms_is_spa_shell_route($path);

      if ($isPreheadNotFoundRoute) {
        voncms_apply_not_found_response($seoTitle, $seoDescription, $seoUrl, $seoRobots, $schemaData, $siteName ?? $seoTitle, $domainUrl, $path);
      }

      // ============================================
      // HOMEPAGE SEO: Latest posts for noscript + Schema
      // ============================================
      if ($path === '') {
        try {
          $publicListing = voncms_fetch_public_listing_page(
            $pdo,
            $publicContentCurrentTime,
            $publicListingPage,
            $publicListingLimit,
            $isCategoryLanding ? $selectedCategoryName : '',
            $homepageDiscoverySearch,
            $hasDisplayNameColumn,
            $categoryCaseFolded,
          );
          $homepagePosts = $publicListing['posts'];
          $publicListingHasNextPage = $publicListing['hasNext'];
          $publicListingOffset = $publicListing['offset'];
          $publicListingPageInRange = $publicListing['inRange'];

          foreach ($homepagePosts as &$hp) {
            $hp = ResponseHelper::normalizeContentAuthor($hp);
            $responsiveImage = voncms_build_responsive_image_data($hp['image_url'] ?? '', __DIR__ . '/uploads/');
            $hp['image'] = !empty($hp['image_url']) ? ResponseHelper::scrubUrl($hp['image_url']) : '';
            $hp['imageSrcSet'] = $responsiveImage['srcSet'];

            // Smart Author Detection: display byline can differ from stable username route.
            $hp['author'] = $hp['author_name'] ?? ($hp['author'] ?? '');
            $hp['author_data'] = [
              'username' => $hp['author_username'] ?? ($hp['author'] ?? ''),
              'display_name' => $hp['author_display_name'] ?? '',
              'avatar'   => ResponseHelper::scrubAvatarUrl($hp['author_avatar'] ?? ''),
              'hasProfile' => $hp['author_has_profile'],
            ];

            $hp['readTime'] = voncms_format_read_time((int) ($hp['content_chars'] ?? 0));
            unset($hp['content_chars']);
            $hp['url'] = buildCanonicalContentPath($hp, $permalinkStructureValue, 'post');

            $hp = ResponseHelper::shapeContentPayload($hp, false);
          }
          unset($hp);
          if ($isCategoryLanding) {
            $categoryLandingPosts = $homepagePosts;
          }

          if ($publicListingPage > 1) {
            if (!$isCategoryLanding && !$hasHomepageDiscoverySearchQuery) {
              $seoTitle = $siteName . ' - Page ' . $publicListingPage;
              $seoUrl = $domainUrl . '/?page=' . $publicListingPage;
              $schemaData = [
                '@context' => 'https://schema.org',
                '@type' => 'CollectionPage',
                'name' => $seoTitle,
                'url' => $seoUrl,
                'description' => $siteDescription,
              ];
            }
            if (!$publicListingPageInRange || empty($homepagePosts)) {
              $seoRobots = 'noindex, follow';
            }
            if (!$publicListingPageInRange) {
              voncms_apply_discovery_overflow_response($seoRobots, $schemaData);
            }
          }
        } catch (Throwable $e) {
          $homepagePosts = [];
          $categoryLandingPosts = [];
          $publicListingHasNextPage = false;
          if ($publicListingPage > 1) {
            $seoRobots = 'noindex, follow';
          }
        }
      }
    }
  }
} catch (Exception $e) {
  // A failed content lookup cannot establish that a permalink is missing.
  if (
    $e instanceof PDOException &&
    empty($post) &&
    $path !== '' &&
    voncms_is_public_content_path($path) &&
    !voncms_is_spa_shell_route($path) &&
    strtolower(voncms_public_route_segments($path)[0] ?? '') !== 'profile'
  ) {
    error_log('VonCMS public content lookup failed (PDO driver code ' . (int) ($e->errorInfo[1] ?? 0) . ').');
    http_response_code(503);
    header('Retry-After: 300');
    header('Cache-Control: private, no-store');
    header('X-Robots-Tag: noindex, nofollow');
    header('Content-Type: text/html; charset=UTF-8');
    echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Temporarily unavailable</title>
</head>
<body>
  <h1>Temporarily unavailable</h1>
  <p>Please try again shortly.</p>
</body>
</html>
HTML;
    return;
  }
  // Retain default rendering for other exceptions.
}

// A public request without a configured canonical origin must not publish
// request-Host-derived canonical or schema URLs. Local development retains its
// exact loopback/private fallback through voncms_resolve_public_base_url().
if ($domainUrl === '') {
  $seoRobots = 'noindex, nofollow';
  $seoUrl = '';
  $schemaData = null;
}

$socialSchema = voncms_enrich_public_social_schema(
  $schemaData,
  [
    ['url' => $seoImage, 'kind' => $seoImageKind],
    ['url' => $publicSettingsSnapshot['ogImageUrl'] ?? '', 'kind' => 'large'],
    ['url' => $publicSettingsSnapshot['ogImageSquareUrl'] ?? '', 'kind' => 'square'],
    ['url' => $logoUrl, 'kind' => 'logo'],
  ],
  $domainUrl,
  __DIR__,
);
$schemaData = $socialSchema['schemaData'];
$seoImage = $socialSchema['seoImage'];
$twitterCard = $socialSchema['twitterCard'];
$seoImageWidth = $socialSchema['width'];
$seoImageHeight = $socialSchema['height'];

$publicAssets = voncms_resolve_public_assets(
  __DIR__ . '/assets/',
  defined('VON_ROOT_SHIM') && VON_ROOT_SHIM,
);
$assetPrefix = $publicAssets['assetPrefix'];
$jsFile = $publicAssets['jsFile'];
$cssFile = $publicAssets['cssFile'];
?>
<!DOCTYPE html>
<html lang="<?php echo htmlspecialchars($htmlLang ?? 'en', ENT_COMPAT, 'UTF-8', false); ?>">

<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <?php echo voncms_tracking_document_meta($voncmsStatelessRead); ?>
  <meta name="robots" content="<?php echo htmlspecialchars($seoRobots, ENT_COMPAT, 'UTF-8', false); ?>"
    data-voncms-ssr-route="<?php echo htmlspecialchars((string) ($_SERVER['REQUEST_URI'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); ?>"
    data-voncms-ssr-robots="<?php echo htmlspecialchars($seoRobots, ENT_QUOTES, 'UTF-8'); ?>"
    data-voncms-ssr-canonical="<?php echo htmlspecialchars($seoUrl, ENT_QUOTES, 'UTF-8'); ?>"
    data-voncms-ssr-title="<?php echo htmlspecialchars($seoTitle, ENT_QUOTES, 'UTF-8'); ?>" />
  <?php
  $faviconHref = !empty($faviconUrl)
    ? $faviconUrl
    : (is_file(__DIR__ . '/favicon.ico') ? $basePath . 'favicon.ico' : '');
  if (!empty($faviconVersion)) {
    $faviconHref .= (strpos($faviconHref, '?') !== false ? '&' : '?') . 'v=' . $faviconVersion;
  }
  ?>
  <?php if ($faviconHref !== ''): ?>
  <link rel="icon" href="<?php echo htmlspecialchars($faviconHref, ENT_COMPAT, 'UTF-8', false); ?>" />
  <?php endif; ?>

  <!-- Dynamic SEO Meta Tags -->
  <title><?php echo htmlspecialchars($seoTitle, ENT_COMPAT, 'UTF-8'); ?></title>
  <?php if (session_status() === PHP_SESSION_ACTIVE): ?>
  <meta name="csrf-token" content="<?php echo CSRFProtection::getToken(); ?>">
  <?php endif; ?>
  <meta name="description" content="<?php echo htmlspecialchars($seoDescription, ENT_COMPAT, 'UTF-8', false); ?>">
  <?php if (isset($post) && (!empty($post['author_name']) || !empty($post['author']))): ?>
    <meta name="author" content="<?php echo htmlspecialchars($post['author_name'] ?? $post['author'], ENT_COMPAT, 'UTF-8', false); ?>">
  <?php endif; ?>

  <!-- Open Graph / Social Media -->
  <meta property="og:title" content="<?php echo htmlspecialchars($seoTitle, ENT_COMPAT, 'UTF-8'); ?>">
  <meta property="og:description" content="<?php echo htmlspecialchars($seoDescription, ENT_COMPAT, 'UTF-8', false); ?>">
  <?php $socialImage = $seoImage; ?>
  <?php if ($socialImage !== ''): ?>
  <meta property="og:image" content="<?php echo htmlspecialchars($socialImage, ENT_COMPAT, 'UTF-8', false); ?>">
  <meta property="og:image:alt" content="<?php echo htmlspecialchars($seoTitle, ENT_COMPAT, 'UTF-8'); ?>">
  <?php if ($seoImageWidth > 0 && $seoImageHeight > 0): ?>
  <meta property="og:image:width" content="<?php echo $seoImageWidth; ?>">
  <meta property="og:image:height" content="<?php echo $seoImageHeight; ?>">
  <?php endif; ?>
  <?php endif; ?>
  <?php if ($domainUrl !== '' && $seoUrl !== ''): ?>
  <meta property="og:url" content="<?php echo htmlspecialchars($seoUrl, ENT_COMPAT, 'UTF-8', false); ?>">
  <link rel="canonical" href="<?php echo htmlspecialchars($seoUrl, ENT_COMPAT, 'UTF-8', false); ?>">
  <?php endif; ?>
  <?php if (isset($domainUrl) && $domainUrl !== ''): ?>
  <link rel="alternate" type="application/rss+xml" href="<?php echo htmlspecialchars($domainUrl, ENT_COMPAT, 'UTF-8', false); ?>/rss.xml" title="<?php echo htmlspecialchars($siteName ?? 'RSS Feed', ENT_COMPAT, 'UTF-8'); ?> RSS Feed">
  <?php endif; ?>
  <meta property="og:site_name" content="<?php echo htmlspecialchars($siteName ?? $seoTitle, ENT_COMPAT, 'UTF-8'); ?>">
  <meta property="og:type" content="<?php echo htmlspecialchars($seoOgType, ENT_COMPAT, 'UTF-8', false); ?>">
  <?php if ($openGraphLocale !== ''): ?>
  <meta property="og:locale" content="<?php echo htmlspecialchars($openGraphLocale, ENT_COMPAT, 'UTF-8', false); ?>">
  <?php endif; ?>

  <!-- Twitter Card -->
  <meta name="twitter:card" content="<?php echo $twitterCard; ?>">
  <meta name="twitter:title" content="<?php echo htmlspecialchars($seoTitle, ENT_COMPAT, 'UTF-8'); ?>">
  <meta name="twitter:description" content="<?php echo htmlspecialchars($seoDescription, ENT_COMPAT, 'UTF-8', false); ?>">
  <?php if ($socialImage !== ''): ?>
  <meta name="twitter:image" content="<?php echo htmlspecialchars($socialImage, ENT_COMPAT, 'UTF-8', false); ?>">
  <meta name="twitter:image:alt" content="<?php echo htmlspecialchars($seoTitle, ENT_COMPAT, 'UTF-8'); ?>">
  <?php endif; ?>

  <!-- Google Search Console Verification -->
  <?php if (!empty($seo['googleSearchConsole'])):

    $gsc = $seo['googleSearchConsole'];
    // Smart Extract: If user pasted full tag, get only the content attribute
    if (preg_match('/content=["\']([^"\']+)["\']/', $gsc, $m)) {
      $gsc = $m[1];
    }
  ?>
    <meta name="google-site-verification" content="<?php echo htmlspecialchars($gsc, ENT_COMPAT, 'UTF-8', false); ?>">
  <?php
  endif; ?>

  <?php if (!empty($adsenseVerification)):
    $adv = $adsenseVerification;
    // Smart Extract: If user pasted full tag, get only the content attribute
    if (preg_match('/content=["\']([^"\']+)["\']/', $adv, $m)) {
      $adv = $m[1];
    }
    // Also handle if user pasted "ca-pub-..." or "pub-..." directly.
    // Ensure we have the "ca-pub" prefix if it's missing.
    // SMART FIX: If user pasted a full ads.txt line (domain, pub-id, relation, cert), extract only the pub-id.
    if (preg_match('/pub-\d+/', $adv, $m)) {
      $adv = $m[0];
    }
    // Prepend 'ca-' if it's missing but pub- is present
    if (stripos($adv, 'pub-') === 0) {
      $adv = 'ca-' . $adv;
    }
  ?>
    <!-- Google AdSense Verification -->
    <meta name="google-adsense-account" content="<?php echo htmlspecialchars($adv, ENT_COMPAT, 'UTF-8', false); ?>">
    <?php if (!empty($publicSettingsSnapshot['ads']['adsEnabled'])): ?>
    <script async src="https://pagead2.googlesyndication.com/pagead/js/adsbygoogle.js?client=<?php echo htmlspecialchars($adv, ENT_COMPAT, 'UTF-8', false); ?>" crossorigin="anonymous"></script>
    <?php endif; ?>
  <?php
  endif; ?>

  <?php if (!empty($schemaData) && $domainUrl !== '' && $seoUrl !== ''): ?>
    <!-- Schema.org JSON-LD (VonSEO) -->
    <script type="application/ld+json" class="vp-seo" data-voncms-schema-source="ssr" data-voncms-schema-url="<?php echo htmlspecialchars($seoUrl, ENT_QUOTES, 'UTF-8'); ?>">
      <?php
      $schemaData = voncms_build_public_schema_graph($schemaData, [
        'path' => $path,
        'isCategoryLanding' => $isCategoryLanding,
        'categoryPosts' => $categoryLandingPosts,
        'categoryPostCount' => $categoryPostCount,
        'articleSchemaType' => $articleSchemaType,
        'domainUrl' => $domainUrl,
        'listingOffset' => $publicListingOffset,
        'hasHomepageDiscoveryQuery' => $hasHomepageDiscoveryQuery,
        'homepagePosts' => $homepagePosts,
        'siteName' => $siteName ?? $seoTitle,
        'siteDescription' => $siteDescription ?? $seoDescription,
        'logoUrl' => $logoUrl,
        'post' => isset($post) && is_array($post) ? $post : null,
        'resolvedContentType' => $resolvedContentType ?? 'post',
        'seoTitle' => $seoTitle,
        'seoDescription' => $seoDescription,
        'seoUrl' => $seoUrl,
      ]);
      echo json_encode($schemaData, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
      ?>
    </script>
  <?php endif; ?>


  <script>
    window.VON_BASE = <?php echo json_encode($basePath, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
  </script>
  <?php
  // 1.20.0 FIX: Settings Hydration to prevent default fallbacks in bot crawls
  $homepageHeroStrategy = '';
  $homepageHeroSizes = '100vw';

  $themeManifest = voncms_load_public_theme_manifest(__DIR__, $activeThemeId);
  $publicThemeStartup = voncms_public_theme_startup($themeManifest);
  $themePerformance = is_array($themeManifest['performance'] ?? null)
    ? $themeManifest['performance'] : [];
  $manifestHeroStrategy = $themePerformance['homepageHero'] ?? '';
  $homepageHeroStrategy = $manifestHeroStrategy === 'first-post-image'
    ? 'first-post-image'
    : '';
  $manifestHeroSizes = $themePerformance['homepageHeroSizes'] ?? null;
  if (
    $homepageHeroStrategy === 'first-post-image' &&
    is_string($manifestHeroSizes) &&
    $manifestHeroSizes !== '' &&
    strlen($manifestHeroSizes) <= 256 &&
    !preg_match('/[\x00-\x1F\x7F<>"\']/', $manifestHeroSizes)
  ) {
    $homepageHeroSizes = $manifestHeroSizes;
  }

  $heroPreloadHref = '';
  $heroPreloadSrcSet = '';
  if (
    voncms_is_homepage_path($path) &&
    !$hasHomepageDiscoveryQuery &&
    $homepageHeroStrategy === 'first-post-image' &&
    !empty($homepagePosts[0]['image'])
  ) {
    $normalizedHeroPreload = voncms_normalize_public_media_url($homepagePosts[0]['image']);
    $heroPreloadHref = voncms_absolute_public_url($normalizedHeroPreload, $domainUrl);
    $rawHeroSrcSet = trim((string) ($homepagePosts[0]['imageSrcSet'] ?? ''));
    if ($rawHeroSrcSet !== '') {
      $absoluteCandidates = [];
      foreach (explode(',', $rawHeroSrcSet) as $candidate) {
        if (preg_match('/^\s*(.+?)\s+(\d+w)\s*$/', $candidate, $matches)) {
          $normalizedCandidateUrl = voncms_normalize_public_media_url($matches[1]);
          $candidateUrl = voncms_absolute_public_url($normalizedCandidateUrl, $domainUrl);
          if ($candidateUrl !== '') {
            $absoluteCandidates[] = $candidateUrl . ' ' . $matches[2];
          }
        }
      }
      $heroPreloadSrcSet = implode(', ', $absoluteCandidates);
    }
  }
  ?>
  <?php if ($heroPreloadHref !== ''): ?>
    <link rel="preload" as="image" href="<?php echo htmlspecialchars($heroPreloadHref, ENT_QUOTES, 'UTF-8'); ?>"<?php if ($heroPreloadSrcSet !== ''): ?> imagesrcset="<?php echo htmlspecialchars($heroPreloadSrcSet, ENT_QUOTES, 'UTF-8'); ?>"<?php endif; ?> imagesizes="<?php echo htmlspecialchars($homepageHeroSizes, ENT_QUOTES, 'UTF-8'); ?>" fetchpriority="high">
  <?php endif; ?>
  <script>
    window.__PUBLIC_THEME_STARTUP__ = <?php echo json_encode(
      $publicThemeStartup === null ? (object) [] : [$activeThemeId => $publicThemeStartup],
      JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP,
    ); ?>;
    window.__INITIAL_SETTINGS__ = <?php echo json_encode(array_merge($publicSettingsSnapshot, [
                                     'siteName'             => $siteName ?? 'My Website',
                                     'siteDescription'      => $publicSettingsSnapshot['siteDescription'] ?? $siteDescription ?? '',
                                     'domainUrl'            => $domainUrl ?? '',
                                      'siteUrl'              => $domainUrl ?? '',
                                      'activeThemeId'        => $activeThemeId ?: '',
                                       'faviconUrl'           => $faviconUrl ?? '',
                                       'logoUrl'              => $logoUrl ?? '',
                                       'ogImageUrl'            => $publicSettingsSnapshot['ogImageUrl'] ?? '',
                                       'ogImageSquareUrl'      => $publicSettingsSnapshot['ogImageSquareUrl'] ?? '',
                                     'headerIdentityMode'   => $headerIdentityMode ?? 'logo_and_text',
                                     'useLogoAsTitle'       => $useLogoAsTitle ?? false,
                                     'invertLogoInDarkMode' => $invertLogoInDarkMode ?? false,
                                     'theme'                => $themeCustomization ?? (object)[],
                                     'seo'                  => array_merge(
                                       is_array($publicSettingsSnapshot['seo'] ?? null) ? $publicSettingsSnapshot['seo'] : [],
                                       ['articleSchemaType' => $articleSchemaType],
                                     ),
                                       'permalinkStructure'   => $permalinkStructureValue,
                                       'timeZone'              => $timeZoneValue,
                                       'dateFormat'            => $dateFormatValue,
                                       'postsPerPage'           => $publicListingLimit,
                                     'discussionEnabled'      => $discussionEnabledValue,
                                   ]), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
    window.__INITIAL_SETTINGS_READY__ = <?php echo $hasPublicSettingsSnapshot ? 'true' : 'false'; ?>;
  </script>
  <?php if (!empty($homepagePosts)): ?>
    <!-- Homepage posts seed - prevents "No results found" on slow API -->
    <script>
      window.__INITIAL_DATA__ = <?php echo json_encode($homepagePosts, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE); ?>;
    </script>
  <?php endif; ?>

  <?php
  // ============================================================
  // CONTENT HYDRATION (Prevent Soft 404 / Wrong First Render)
  // ============================================================
  $initialState = ['status' => 'idle', 'contentType' => null, 'post' => null, 'page' => null];

  if ($path !== '' && isset($post) && $post) {
    $hydratedType = ($resolvedContentType ?? 'post') === 'page' ? 'page' : 'post';

    if ($hydratedType === 'page') {
      $initialPagePayload = [
        'id'               => $post['id'] ?? 0,
        'title'            => $post['title'] ?? '',
        'slug'             => $post['slug'] ?? '',
        'content'          => $post['content'] ?? '',
        'excerpt'          => $post['excerpt'] ?? '',
        'meta_description' => $post['meta_description'] ?? '',
        'keywords'         => $post['keywords'] ?? '',
        'author'           => $post['author_name'] ?? ($post['author'] ?? ''),
        'author_data'      => [
          'username' => $post['author_username'] ?? ($post['author'] ?? ($post['author_name'] ?? '')),
          'display_name' => $post['author_display_name'] ?? '',
          'avatar'   => ResponseHelper::scrubAvatarUrl($post['author_avatar'] ?? ''),
          'hasProfile' => $post['author_has_profile'],
        ],
        'author_id'        => isset($post['author_id']) ? (string) $post['author_id'] : null,
        'created_at'       => $post['created_at'] ?? '',
        'updated_at'       => $post['updated_at'] ?? '',
        'published_at'     => $post['published_at'] ?? null,
        'status'           => $post['status'] ?? 'published',
      ];
      $initialState = [
        'status'      => 'loaded',
        'contentType' => 'page',
        'slug'        => basename($path),
        'page'        => ResponseHelper::shapeContentPayload($initialPagePayload, false),
        'post'        => null,
      ];
    } else {
      // PHP fetched the post for SEO -> Pass it to React
      $initialResponsiveImage = voncms_build_responsive_image_data($post['image_url'] ?? '', __DIR__ . '/uploads/');
      $initialPostPayload = [
        'id'               => $post['id']               ?? 0,
        'title'            => $post['title']            ?? '',
        'slug'             => $post['slug']             ?? '',
        'content'          => $post['content']          ?? '',
        'excerpt'          => $post['excerpt']          ?? '',
        'readTime'         => voncms_calculate_read_time((string) ($post['content'] ?? '')),
        'meta_description' => $post['meta_description'] ?? '',
        'image_url'        => $post['image_url']        ?? '',
        'imageSrcSet'      => $initialResponsiveImage['srcSet'],
        'category'         => $post['category']         ?? 'Uncategorized',
        'author'           => $post['author_name']      ?? ($post['author'] ?? ''),
        'author_data'      => [
          'username' => $post['author_username'] ?? ($post['author'] ?? ($post['author_name'] ?? '')),
          'display_name' => $post['author_display_name'] ?? '',
          'avatar'   => ResponseHelper::scrubAvatarUrl($post['author_avatar'] ?? ''),
          'hasProfile' => $post['author_has_profile'],
        ],
        'author_id'        => isset($post['author_id']) ? (string) $post['author_id'] : null,
        'created_at'       => $post['created_at']       ?? '',
        'updated_at'       => $post['updated_at']       ?? '',
        'scheduled_at'     => $post['scheduled_at']     ?? null,
        'published_at'     => $post['published_at']     ?? null,
        'keywords'         => $post['keywords']         ?? '',
      ];
      $initialState = [
        'status'      => 'loaded',
        'contentType' => 'post',
        'slug'        => basename($path),
        'post'        => ResponseHelper::shapeContentPayload($initialPostPayload, false),
        'page'        => null,
      ];
    }
  } elseif ($path !== '' && empty($post) && empty($profileUser)) {
    // SPA ROUTE SAFETY CHECK:
    // Don't mark as 404 if it's a known React shell route. Auth/setup routes are exact.
    // This prevents "Killer 404" where /login renders the NotFound page while
    // keeping /login/not-a-real-route, /register/*, and /install/* as real 404s.
    $isSpaRoute = voncms_is_spa_shell_route($path);

    if (!$isSpaRoute) {
      // URL exists but post not found AND not an App route -> It's a real 404
      if (empty($isPreheadNotFoundRoute)) {
        voncms_apply_not_found_response($seoTitle, $seoDescription, $seoUrl, $seoRobots, $schemaData, $siteName ?? $seoTitle, $domainUrl, $path);
      }
      $initialState = [
        'status'      => 'not_found',
        'contentType' => null,
        'slug'        => basename($path),
        'post'        => null,
        'page'        => null,
      ];
    }
  }
  ?>
  <!-- Single post hydration - prevents race condition NotFound on first render -->
  <script>
    window.__INITIAL_STATE__ = <?php echo json_encode(
                                  $initialState,
                                  JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE
                                ); ?>;
  </script>
  <style>
    /* Critical shell colours prevent a white first paint before bundled CSS loads. */
    html {
      background-color: #f8fafc;
      color-scheme: light;
    }

    body {
      background-color: #f8fafc;
      color: #1e293b;
    }

    html.dark {
      background-color: #181819;
      color-scheme: dark;
    }

    html.dark body {
      background-color: #181819;
      color: #f1f5f9;
    }

    html[data-public-theme-scheme],
    html[data-public-theme-scheme] body {
      background-color: var(--von-public-boot-bg);
      color: var(--von-public-boot-text);
    }
    html[data-public-theme-scheme='dark'] {
      color-scheme: dark;
    }
    html[data-public-theme-scheme='light'] {
      color-scheme: light;
    }

    /* Keep this boot-loader block aligned with index.html. */
    .voncms-boot-canvas {
      display: grid;
      min-height: 100vh;
      min-height: 100dvh;
      place-items: center;
      background: inherit;
    }

    .voncms-loader-spinner {
      width: 26px;
      height: 26px;
      border: 2px solid #d8dce2;
      border-top-color: #64748b;
      border-radius: 50%;
      animation: voncms-loader-spin 900ms linear infinite;
    }

    html.dark:not([data-public-theme-scheme='light']) .voncms-loader-spinner,
    html[data-public-theme-scheme='dark'] .voncms-loader-spinner {
      border-color: #34343a;
      border-top-color: #b4b4bd;
    }

    .voncms-boot-spinner {
      opacity: 0;
      animation:
        voncms-loader-spin 900ms linear infinite,
        voncms-loader-reveal 160ms 300ms ease-out forwards;
    }

    @keyframes voncms-loader-spin {
      to {
        transform: rotate(360deg);
      }
    }

    @keyframes voncms-loader-reveal {
      to {
        opacity: 0.74;
      }
    }

    @media (prefers-reduced-motion: reduce) {
      .voncms-loader-spinner {
        animation: none;
      }

      .voncms-boot-spinner {
        opacity: 0.74;
      }
    }

    ::-webkit-scrollbar {
      width: 8px;
      height: 8px;
    }

    ::-webkit-scrollbar-track {
      background: transparent;
    }

    ::-webkit-scrollbar-thumb {
      background: #cbd5e1;
      border-radius: 99px;
    }

    ::-webkit-scrollbar-thumb:hover {
      background: #94a3b8;
    }

    .dark ::-webkit-scrollbar-thumb {
      background: #475569;
    }

    body {
      font-family: 'Inter', sans-serif;
      scroll-behavior: smooth;
    }

    .prose img {
      border-radius: 0.75rem;
      box-shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1);
    }
  </style>

  <link rel="stylesheet" href="<?php echo $basePath . 'skeleton.css'; ?>" />
  <link rel="stylesheet" href="<?php echo $basePath . 'fonts/inter/inter.css'; ?>" />

  <!-- Theme Guard: Instant Dark Mode detection to prevent FOUC -->
  <script>
    (function() {
      try {
        const basePath = window.VON_BASE || '/';
        const appPath = window.location.pathname.startsWith(basePath)
          ? window.location.pathname.slice(basePath.length)
          : window.location.pathname;
        const privateEntry = /^(?:admin|login|install)(?:\/|$)/i.test(appPath.replace(/^\/+/, ''));
        if (!privateEntry) {
          const themeId = window.__INITIAL_SETTINGS__?.activeThemeId || localStorage.getItem('von_active_theme_id');
          const startup = window.__PUBLIC_THEME_STARTUP__?.[themeId];
          if (startup && ['light', 'dark'].includes(startup.colorScheme) &&
              typeof startup.background === 'string' && startup.background.length === 7 &&
              typeof startup.text === 'string' && startup.text.length === 7 &&
              /^#[\da-f]{6}$/i.test(startup.background) && /^#[\da-f]{6}$/i.test(startup.text)) {
            const root = document.documentElement;
            root.style.setProperty('--von-public-boot-bg', startup.background);
            root.style.setProperty('--von-public-boot-text', startup.text);
            root.dataset.publicThemeScheme = startup.colorScheme;
          }
        }
        const darkMode = localStorage.getItem('von_dark_mode') === 'true';
        if (darkMode) {
          document.documentElement.classList.add('dark');
        }

        const adminPalette = localStorage.getItem(
          'von_admin_palette:' + <?php echo json_encode($basePath, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>
        );
        if (['charcoal-blue', 'meadow-gold', 'harbour-amber'].includes(adminPalette)) {
          document.documentElement.dataset.adminPalette = adminPalette;
        }
      } catch {
        // Storage can be unavailable in hardened browser contexts.
      }
    })();
  </script>
  <link rel="stylesheet" crossorigin href="<?php echo $basePath . $assetPrefix . $cssFile; ?>">

</head>

<body class="bg-slate-50 dark:bg-[#181819] text-slate-800 dark:text-slate-100 antialiased transition-colors duration-200">
  <?php
  $noscriptListing = voncms_build_noscript_listing_model([
    'path' => $path,
    'isCategoryLanding' => $isCategoryLanding,
    'categoryPosts' => $categoryLandingPosts,
    'homepagePosts' => $homepagePosts,
    'hasSearchQuery' => $hasHomepageDiscoverySearchQuery,
    'page' => $publicListingPage,
    'pageInRange' => $publicListingPageInRange,
    'hasNextPage' => $publicListingHasNextPage,
    'rawQuery' => $rawDiscoveryQueryString,
    'basePath' => $basePath,
    'categoryName' => $selectedCategoryName,
    'logoUrl' => $logoUrl,
    'headerIdentityMode' => $headerIdentityMode,
  ]);
  $noscriptListingPosts = $noscriptListing['listingPosts'];
  $noscriptDiscoveryLanding = $noscriptListing['discoveryLanding'];
  $noscriptPreviousHref = $noscriptListing['previousHref'];
  $noscriptNextHref = $noscriptListing['nextHref'];
  $showNoscriptLogo = $noscriptListing['showLogo'];
  $showNoscriptTitle = $noscriptListing['showTitle'];
  ?>
  <?php if (isset($post) && !empty($post)): ?>
    <?php
    $noscriptPostContent = voncms_render_noscript_post_content($post['content'] ?? '');
    ?>
    <noscript>
      <article class="voncms-noscript voncms-noscript-article">
        <header class="voncms-noscript-header">
          <a class="voncms-noscript-home" href="<?php echo htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8'); ?>">Back to Home</a>
          <h1><?php echo htmlspecialchars($post['title'] ?? '', ENT_QUOTES, 'UTF-8'); ?></h1>
        </header>
        <div class="voncms-noscript-content"><?php
          // Constructed from escaped text and allowlisted HTML in the helper.
          echo $noscriptPostContent;
        ?></div>
      </article>
    </noscript>
  <?php elseif ($noscriptDiscoveryLanding): ?>
    <noscript>
      <div class="voncms-noscript">
        <header class="voncms-noscript-header">
          <?php if ($showNoscriptLogo): ?>
            <img class="voncms-noscript-logo" src="<?php echo htmlspecialchars($logoUrl, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8'); ?>">
          <?php endif; ?>
          <?php if ($showNoscriptTitle): ?>
            <h1><?php echo htmlspecialchars($seoTitle, ENT_QUOTES, 'UTF-8'); ?></h1>
          <?php else: ?>
            <h1 class="voncms-noscript-sr-only"><?php echo htmlspecialchars($seoTitle, ENT_QUOTES, 'UTF-8'); ?></h1>
          <?php endif; ?>
          <p><?php echo htmlspecialchars($seoDescription, ENT_QUOTES, 'UTF-8'); ?></p>
        </header>
        <main class="voncms-noscript-list">
          <?php foreach ($noscriptListingPosts as $hp): ?>
            <article class="voncms-noscript-item">
              <h2><a href="<?php echo htmlspecialchars(rtrim($basePath, '/') . $hp['url'], ENT_QUOTES, 'UTF-8'); ?>"><?php echo htmlspecialchars($hp['title'], ENT_QUOTES, 'UTF-8'); ?></a></h2>
              <?php if (!empty($hp['excerpt'])): ?>
                <p><?php echo htmlspecialchars(voncms_truncate_word_safe(voncms_extract_plaintext_for_noscript($hp['excerpt']), 200), ENT_QUOTES, 'UTF-8'); ?></p>
              <?php endif; ?>
            </article>
          <?php endforeach; ?>
          <?php if (empty($noscriptListingPosts)): ?>
            <p class="voncms-noscript-empty">No published articles were found on this page.</p>
          <?php endif; ?>
        </main>
        <?php if ($noscriptPreviousHref !== '' || $noscriptNextHref !== ''): ?>
          <nav class="voncms-noscript-pagination" aria-label="Article pages">
            <?php if ($noscriptPreviousHref !== ''): ?>
              <a rel="prev" href="<?php echo htmlspecialchars($noscriptPreviousHref, ENT_QUOTES, 'UTF-8'); ?>">Newer articles</a>
            <?php endif; ?>
            <span>Page <?php echo $publicListingPage; ?></span>
            <?php if ($noscriptNextHref !== ''): ?>
              <a rel="next" href="<?php echo htmlspecialchars($noscriptNextHref, ENT_QUOTES, 'UTF-8'); ?>">Older articles</a>
            <?php endif; ?>
          </nav>
        <?php endif; ?>
      </div>
    </noscript>
  <?php endif; ?>
  <noscript>
    <style>
      #root {
        display: none !important;
      }
    </style>
  </noscript>
  <div id="root">
    <div class="voncms-boot-canvas" aria-hidden="true">
      <span class="voncms-loader-spinner voncms-boot-spinner"></span>
    </div>
  </div>
  <script type="module" crossorigin src="<?php echo $basePath . $assetPrefix . $jsFile; ?>"></script>
</body>

</html>
