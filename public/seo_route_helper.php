<?php
/**
 * VonCMS - Public SEO Route Helpers
 * Shared crawler endpoint, route, permalink, and metadata fallback behavior.
 */

$seoRouteHelperPath = realpath(__FILE__);
$requestedScriptPath = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($seoRouteHelperPath !== false && $requestedScriptPath === $seoRouteHelperPath) {
  http_response_code(403);
  exit('Forbidden');
}
unset($seoRouteHelperPath, $requestedScriptPath);

/** Stop crawler endpoints before they load missing configuration or start a session. */
function voncms_require_discovery_configuration(): void
{
  if (is_file(__DIR__ . '/von_config.php')) {
    return;
  }

  $locked = file_exists(__DIR__ . '/install.lock');
  http_response_code($locked ? 403 : 503);
  header('Content-Type: text/plain; charset=utf-8');
  header('Cache-Control: no-store');
  if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
    echo $locked ? 'Site unavailable.' : 'Installation required.';
  }
  exit();
}

require_once __DIR__ . '/api/publication_time_helper.php';
require_once __DIR__ . '/api/post_query_helper.php';
require_once __DIR__ . '/search_query_helper.php';

if (!function_exists('voncms_request_path')) {
  /**
   * Extract the origin-form request path without treating a leading double
   * slash as a scheme-relative host.
   *
   * @param mixed $requestUri
   * @return string
   */
  function voncms_request_path($requestUri): string
  {
    $uri = (string) $requestUri;
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $uri)) {
      $absolutePath = parse_url($uri, PHP_URL_PATH);
      return is_string($absolutePath) ? $absolutePath : '';
    }
    $pathLength = strcspn($uri, '?#');

    return substr($uri, 0, $pathLength);
  }
}

if (!function_exists('voncms_normalize_public_base_url')) {
  /**
   * Accept only one absolute HTTP(S) site base without credentials, query, or fragment.
   *
   * @param mixed $candidate
   * @return string
   */
  function voncms_normalize_public_base_url($candidate): string
  {
    $candidate = trim((string) $candidate);
    if (
      $candidate === '' ||
      preg_match('/[\x00-\x20]/', $candidate) ||
      str_contains($candidate, '\\')
    ) {
      return '';
    }

    $parts = parse_url($candidate);
    if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
      return '';
    }

    $scheme = strtolower((string) $parts['scheme']);
    if (
      !in_array($scheme, ['http', 'https'], true) ||
      isset($parts['user']) ||
      isset($parts['pass']) ||
      isset($parts['query']) ||
      isset($parts['fragment'])
    ) {
      return '';
    }

    $host = strtolower(trim((string) $parts['host'], '[]'));
    if ($host === '' || preg_match('/[^a-z0-9.:-]/i', $host)) {
      return '';
    }

    $authority = str_contains($host, ':') ? '[' . $host . ']' : $host;
    if (isset($parts['port'])) {
      $port = (int) $parts['port'];
      if ($port < 1 || $port > 65535) {
        return '';
      }
      $authority .= ':' . $port;
    }

    $path = str_replace('\\', '/', (string) ($parts['path'] ?? ''));
    $path = preg_replace('#/{2,}#', '/', $path) ?? '';
    if (preg_match('#(^|/)\.\.?(/|$)#', $path)) {
      return '';
    }
    $path = $path === '' || $path === '/' ? '' : '/' . trim($path, '/');

    return $scheme . '://' . $authority . $path;
  }
}

if (!function_exists('voncms_local_request_base_url')) {
  /**
   * Keep request-derived origins for local development only. Public installs
   * must use General Settings > Domain URL so Host headers cannot own SEO URLs.
   *
   * @param mixed $basePath
   * @return string
   */
  function voncms_local_request_base_url($basePath): string
  {
    $rawHost = trim((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if (
      $rawHost === '' ||
      preg_match('/[\x00-\x20\/@?#]/', $rawHost) ||
      str_contains($rawHost, '\\')
    ) {
      return '';
    }

    $parts = parse_url('http://' . $rawHost);
    if (!is_array($parts) || empty($parts['host'])) {
      return '';
    }

    $host = strtolower(trim((string) $parts['host'], '[]'));
    $isLoopback = in_array($host, ['localhost', '127.0.0.1', '::1'], true);
    $isPrivateIp =
      filter_var($host, FILTER_VALIDATE_IP) !== false &&
      filter_var(
        $host,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE,
      ) === false;
    $isLocalName = preg_match('/\.(?:local|test|localhost)$/i', $host) === 1;
    if (!$isLoopback && !$isPrivateIp && !$isLocalName) {
      return '';
    }

    $authority = str_contains($host, ':') ? '[' . $host . ']' : $host;
    if (isset($parts['port'])) {
      $port = (int) $parts['port'];
      if ($port < 1 || $port > 65535) {
        return '';
      }
      $authority .= ':' . $port;
    }

    $normalizedBasePath = '/' . trim(str_replace('\\', '/', (string) $basePath), '/');
    $normalizedBasePath = $normalizedBasePath === '/' ? '' : $normalizedBasePath;
    $protocol = function_exists('is_https') && is_https() ? 'https://' : 'http://';

    return $protocol . $authority . $normalizedBasePath;
  }
}

if (!function_exists('voncms_resolve_public_base_url')) {
  /**
   * Prefer the configured canonical site URL and allow request fallback only
   * on a local development host.
   *
   * @param mixed $configuredUrl
   * @param mixed $basePath
   * @return string
   */
  function voncms_resolve_public_base_url($configuredUrl, $basePath): string
  {
    $configured = voncms_normalize_public_base_url($configuredUrl);
    return $configured !== '' ? $configured : voncms_local_request_base_url($basePath);
  }
}

if (!function_exists('voncms_sitemap_page_count')) {
  /**
   * @param int $totalItems
   * @param int $pageSize
   * @return int
   */
  function voncms_sitemap_page_count($totalItems, $pageSize = 1000): int
  {
    $totalItems = max(0, (int) $totalItems);
    $pageSize = max(1, (int) $pageSize);
    return max(1, (int) ceil($totalItems / $pageSize));
  }
}

if (!function_exists('voncms_sitemap_page_window')) {
  /**
   * @param int $requestedPage
   * @param int $totalItems
   * @param int $pageSize
   * @return array{valid: bool, offset: int, limit: int, pages: int}
   */
  function voncms_sitemap_page_window($requestedPage, $totalItems, $pageSize = 1000): array
  {
    $page = max(1, (int) $requestedPage);
    $limit = max(1, (int) $pageSize);
    $pages = voncms_sitemap_page_count($totalItems, $limit);
    return [
      'valid' => $page <= $pages,
      'offset' => ($page - 1) * $limit,
      'limit' => $limit,
      'pages' => $pages,
    ];
  }
}

if (!function_exists('voncms_match_seo_endpoint')) {
  /**
   * Resolve crawler endpoints only at the installation root.
   *
   * @param mixed $requestUri
   * @param mixed $basePath
   * @return string|null
   */
  function voncms_match_seo_endpoint($requestUri, $basePath): ?string
  {
    $uriPath = voncms_request_path($requestUri);
    if ($uriPath === '') {
      return null;
    }

    $normalizedBasePath = '/' . trim(str_replace('\\', '/', (string) $basePath), '/');
    if ($normalizedBasePath === '/') {
      if (!str_starts_with($uriPath, '/')) {
        return null;
      }
      $relativePath = substr($uriPath, 1);
    } else {
      if ($uriPath === $normalizedBasePath) {
        $relativePath = '';
      } elseif (str_starts_with($uriPath, $normalizedBasePath . '/')) {
        $relativePath = substr($uriPath, strlen($normalizedBasePath) + 1);
      } else {
        return null;
      }
    }

    $route = strtolower($relativePath);
    $routes = [
      'robots.txt' => 'robots.php',
      'llms.txt' => 'llms.php',
      'sitemap.xml' => 'sitemap.php',
      'sitemap-news.xml' => 'sitemap.php',
      'rss' => 'rss.php',
      'rss.xml' => 'rss.php',
      'feed' => 'rss.php',
      'feed.xml' => 'rss.php',
    ];

    return $routes[$route] ?? null;
  }
}

if (!function_exists('voncms_canonical_redirect_location')) {
  /**
   * Return the canonical path redirect for public page requests, or null when
   * the path is already canonical or belongs to an API/assets boundary.
   *
   * @param mixed $requestUri
   * @param mixed $queryString
   * @param mixed $basePath
   * @param mixed $currentPath
   * @return string|null
   */
  function voncms_canonical_redirect_location(
    $requestUri,
    $queryString,
    $basePath,
    $currentPath,
  ): ?string {
    $rawPath = voncms_request_path($requestUri);
    $collapsedPath = preg_replace('#/{2,}#', '/', $rawPath);
    if (!is_string($collapsedPath)) {
      return null;
    }

    $hasDuplicateSlash = $collapsedPath !== $rawPath;
    $hasTrailingSlash = $rawPath !== '/' && str_ends_with($rawPath, '/');
    if (!$hasDuplicateSlash && !$hasTrailingSlash) {
      return null;
    }

    $normalizedBasePath = '/' . trim(str_replace('\\', '/', (string) $basePath), '/');
    if ($normalizedBasePath !== '/') {
      $normalizedBasePath .= '/';
    }

    $collapsedRoute = $collapsedPath;
    if ($normalizedBasePath !== '/' && str_starts_with($collapsedPath, $normalizedBasePath)) {
      $collapsedRoute = substr($collapsedPath, strlen($normalizedBasePath));
    }
    $boundaryPath = trim((string) $currentPath, '/');
    $collapsedBoundaryPath = trim($collapsedRoute, '/');
    if (
      preg_match('#^(api|assets)(/|$)#i', $boundaryPath) ||
      preg_match('#^(api|assets)(/|$)#i', $collapsedBoundaryPath)
    ) {
      return null;
    }

    $cleanPath =
      $normalizedBasePath !== '/' && $collapsedPath === $normalizedBasePath
        ? $normalizedBasePath
        : rtrim($collapsedPath, '/');
    if ($cleanPath === '') {
      $cleanPath = '/';
    }
    if ($cleanPath === $rawPath) {
      return null;
    }

    $rawQueryString = is_string($queryString) ? $queryString : '';

    return $cleanPath . ($rawQueryString !== '' ? '?' . $rawQueryString : '');
  }
}

if (!function_exists('voncms_normalize_query_whitespace')) {
  /**
   * @param mixed $value
   * @return string
   */
  function voncms_normalize_query_whitespace($value): string
  {
    $normalized = preg_replace(
      '/[\x{0009}-\x{000D}\x{0020}\x{0085}\x{00A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}]+/u',
      ' ',
      (string) $value,
    );

    return trim($normalized ?? (string) $value);
  }
}

if (!function_exists('voncms_normalize_discovery_query')) {
  /**
   * @param mixed $value
   * @param int $maxLength
   * @return string
   */
  function voncms_normalize_discovery_query($value, int $maxLength): string
  {
    if (!is_string($value)) {
      return '';
    }

    $withoutForbiddenContent = preg_replace(
      '#<(script|style|noscript|template)\b[^>]*>.*?(?:</\1\s*>|$)#is',
      '',
      $value,
    );
    $normalized = html_entity_decode(
      strip_tags($withoutForbiddenContent ?? $value),
      ENT_QUOTES | ENT_HTML5,
      'UTF-8',
    );
    $normalized = voncms_normalize_query_whitespace($normalized);

    return mb_substr($normalized, 0, max(0, $maxLength));
  }
}

if (!function_exists('voncms_has_nonempty_query_value')) {
  /**
   * Conservatively detect a non-empty scalar or bracketed query value while
   * preserving duplicate parameters instead of inheriting PHP's last-value
   * collapse.
   *
   * @param mixed $queryString
   * @param string $key
   * @return bool
   */
  function voncms_has_nonempty_query_value($queryString, string $key): bool
  {
    if (!is_string($queryString) || $queryString === '') {
      return false;
    }

    foreach (preg_split('/&/', $queryString) ?: [] as $queryPart) {
      [$rawKey, $rawValue] = array_pad(explode('=', $queryPart, 2), 2, '');
      $decodedKey = urldecode($rawKey);
      if ($decodedKey !== $key && !str_starts_with($decodedKey, $key . '[')) {
        continue;
      }

      $decodedValue = urldecode($rawValue);
      if (voncms_normalize_query_whitespace($decodedValue) !== '') {
        return true;
      }
    }

    return false;
  }
}

if (!function_exists('voncms_first_query_value')) {
  /**
   * Read the first exact query value to match URLSearchParams.get() during
   * hydration. A null result means the key was absent; an empty string means
   * the first value was present but empty after discovery normalization.
   *
   * @param mixed $queryString
   * @param string $key
   * @param int $maxLength
   * @return string|null
   */
  function voncms_first_query_value($queryString, string $key, int $maxLength): ?string
  {
    if (!is_string($queryString) || $queryString === '') {
      return null;
    }

    foreach (preg_split('/&/', $queryString) ?: [] as $queryPart) {
      [$rawKey, $rawValue] = array_pad(explode('=', $queryPart, 2), 2, '');
      if (urldecode($rawKey) !== $key) {
        continue;
      }

      return voncms_normalize_discovery_query(urldecode($rawValue), $maxLength);
    }

    return null;
  }
}

if (!function_exists('voncms_normalize_public_page')) {
  /**
   * Keep public discovery pagination bounded and deterministic across PHP and
   * React. Invalid, empty, or non-scalar values resolve to the first page.
   *
   * @param mixed $value
   * @param int $maxPage
   * @return int
   */
  function voncms_normalize_public_page($value, int $maxPage = 1000000): int
  {
    if (!is_scalar($value) || is_bool($value)) {
      return 1;
    }

    $normalized = trim((string) $value);
    if ($normalized === '' || !ctype_digit($normalized)) {
      return 1;
    }

    return max(1, min(max(1, $maxPage), (int) $normalized));
  }
}

if (!function_exists('voncms_build_public_page_query')) {
  /**
   * Replace pagination with one canonical page value while preserving the
   * current public discovery scope and raw query ordering.
   *
   * @param mixed $queryString
   * @param int $page
   * @param mixed $category
   * @return string
   */
  function voncms_build_public_page_query($queryString, int $page, $category = null): string
  {
    $queryParts = [];
    $replaceCategory = is_string($category) && $category !== '';
    if ($replaceCategory) {
      $queryParts[] = 'category=' . rawurlencode($category);
    }

    if (is_string($queryString) && $queryString !== '') {
      foreach (preg_split('/&/', $queryString) ?: [] as $queryPart) {
        if ($queryPart === '') {
          continue;
        }

        [$rawKey] = explode('=', $queryPart, 2);
        $decodedKey = urldecode($rawKey);
        if (
          $decodedKey === 'page' ||
          str_starts_with($decodedKey, 'page[') ||
          ($replaceCategory &&
            ($decodedKey === 'category' || str_starts_with($decodedKey, 'category[')))
        ) {
          continue;
        }
        if (str_contains($queryPart, "\r") || str_contains($queryPart, "\n")) {
          continue;
        }

        $queryParts[] = $queryPart;
      }
    }

    $normalizedPage = voncms_normalize_public_page($page);
    if ($normalizedPage > 1) {
      $queryParts[] = 'page=' . $normalizedPage;
    }

    return implode('&', $queryParts);
  }
}

if (!function_exists('voncms_build_noscript_listing_model')) {
  /**
   * Build the data model used by the public no-JavaScript listing fallback.
   * HTML emission remains in index.php.
   *
   * @param array<string, mixed> $context
   * @return array{
   *   listingPosts:array<int, array<string, mixed>>,
   *   discoveryLanding:bool,
   *   previousHref:string,
   *   nextHref:string,
   *   showLogo:bool,
   *   showTitle:bool
   * }
   */
  function voncms_build_noscript_listing_model(array $context): array
  {
    $path = (string) ($context['path'] ?? '');
    $isHomepage = voncms_is_homepage_path($path);
    $isCategoryLanding = !empty($context['isCategoryLanding']) && $isHomepage;
    $categoryPosts = is_array($context['categoryPosts'] ?? null) ? $context['categoryPosts'] : [];
    $homepagePosts = is_array($context['homepagePosts'] ?? null) ? $context['homepagePosts'] : [];
    $listingPosts = $isCategoryLanding ? $categoryPosts : $homepagePosts;
    $page = max(1, (int) ($context['page'] ?? 1));
    $pageInRange = !empty($context['pageInRange']);
    $rootHref = rtrim((string) ($context['basePath'] ?? '/'), '/') . '/';
    $category = $isCategoryLanding ? (string) ($context['categoryName'] ?? '') : null;
    $rawQuery = (string) ($context['rawQuery'] ?? '');
    $previousHref = '';
    $nextHref = '';

    if ($page > 1 && $pageInRange) {
      $previousQuery = voncms_build_public_page_query($rawQuery, $page - 1, $category);
      $previousHref = $rootHref . ($previousQuery !== '' ? '?' . $previousQuery : '');
    }
    if (!empty($context['hasNextPage'])) {
      $nextQuery = voncms_build_public_page_query($rawQuery, $page + 1, $category);
      $nextHref = $rootHref . ($nextQuery !== '' ? '?' . $nextQuery : '');
    }

    $logoUrl = (string) ($context['logoUrl'] ?? '');
    $headerIdentityMode = (string) ($context['headerIdentityMode'] ?? 'logo_and_text');

    return [
      'listingPosts' => $listingPosts,
      'discoveryLanding' =>
        $isHomepage &&
        ($isCategoryLanding ||
          !empty($context['hasSearchQuery']) ||
          $page > 1 ||
          $listingPosts !== []),
      'previousHref' => $previousHref,
      'nextHref' => $nextHref,
      'showLogo' => $logoUrl !== '' && $headerIdentityMode !== 'text_only',
      'showTitle' => $headerIdentityMode !== 'logo_only' || $logoUrl === '',
    ];
  }
}

if (!function_exists('voncms_build_category_canonical_query')) {
  /**
   * Collapse duplicate category keys to one stored spelling while preserving
   * other raw query pairs, including duplicate search values and their order.
   *
   * @param mixed $queryString
   * @param mixed $category
   * @param int $page
   * @return string
   */
  function voncms_build_category_canonical_query($queryString, $category, int $page = 1): string
  {
    return voncms_build_public_page_query($queryString, $page, (string) $category);
  }
}

if (!function_exists('voncms_category_slug')) {
  /**
   * @param mixed $category
   * @return string
   */
  function voncms_category_slug($category)
  {
    $categorySlug = html_entity_decode(trim((string) $category), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if ($categorySlug === '') {
      return 'uncategorized';
    }

    $categorySlug = function_exists('mb_strtolower')
      ? mb_strtolower($categorySlug, 'UTF-8')
      : strtolower($categorySlug);
    $categorySlug = preg_replace('/[^\p{L}\p{N}\s_-]+/u', '', $categorySlug);
    $categorySlug = str_replace('_', ' ', $categorySlug ?? '');
    $categorySlug = preg_replace('/\s+/u', '-', $categorySlug);
    $categorySlug = preg_replace('/-+/', '-', $categorySlug);
    $categorySlug = trim((string) $categorySlug, '-');

    return $categorySlug !== '' ? $categorySlug : 'uncategorized';
  }
}

if (!function_exists('voncms_is_bundled_permalink_folder')) {
  /** Match built-in folder names without changing the published slug. */
  function voncms_is_bundled_permalink_folder(
    string $segment,
    bool $includeSourceRoot = false,
  ): bool {
    $name = strtolower(rawurldecode($segment));
    return in_array(
      $name,
      ['api', 'assets', 'backups', 'core', 'data', 'docs', 'fonts', 'themes', 'uploads'],
      true,
    ) ||
      ($includeSourceRoot && in_array($name, ['public', 'server', 'src'], true));
  }
}

if (!function_exists('voncms_category_permalink_conflicts')) {
  /** Category slugs are already normalized; preserve system and legacy route ownership. */
  function voncms_category_permalink_conflicts(string $categorySlug, string $postSlug): bool
  {
    return !voncms_is_public_content_path($categorySlug . '/article') ||
      voncms_is_bundled_permalink_folder($categorySlug) ||
      $categorySlug === 'profile' ||
      (in_array($categorySlug, ['post', 'blog'], true) &&
        preg_match('/^[1-9][0-9]*$/D', $postSlug) === 1);
  }
}

if (!function_exists('voncms_is_homepage_path')) {
  /**
   * @param mixed $path
   * @return bool
   */
  function voncms_is_homepage_path($path): bool
  {
    return $path === '' || $path === '/';
  }
}

if (!function_exists('voncms_is_explicit_page_id_request')) {
  /** Explicit discriminator preserves existing /page/<numeric-slug> article URLs. */
  function voncms_is_explicit_page_id_request(string $path, string $query): bool
  {
    return preg_match('~^/?page/[1-9][0-9]*/?$~iD', $path) === 1 &&
      preg_match('/(?:^|&)voncms_page=1(?:&|$)/D', $query) === 1 &&
      preg_match_all('/(?:^|&)voncms_page(?:=|(?=&|$))/', $query) === 1;
  }
}

if (!function_exists('voncms_is_safe_generated_content_path')) {
  /** System-owned root paths must never be emitted as article/Page permalinks. */
  function voncms_is_safe_generated_content_path(string $path): bool
  {
    $parts = voncms_public_route_segments($path);
    return $parts !== null &&
      $parts !== [] &&
      voncms_is_public_content_path($path) &&
      !(count($parts) === 1 && voncms_is_bundled_permalink_folder(trim($path, '/'), true));
  }
}

if (!function_exists('buildCanonicalContentPath')) {
  /**
   * @param array<string, mixed> $content
   * @param string $permalinkStyle
   * @param string $contentType
   * @return string
   */
  function buildCanonicalContentPath($content, $permalinkStyle, $contentType = 'post')
  {
    if ($contentType !== 'post') {
      $pagePath = '/' . ltrim((string) ($content['slug'] ?? ''), '/');
      return count(voncms_public_route_segments($pagePath) ?? []) === 1 &&
        voncms_is_safe_generated_content_path($pagePath)
        ? $pagePath
        : '/page/' . $content['id'] . '?voncms_page=1';
    }

    $postSlug = (string) ($content['slug'] ?? '');
    if ($postSlug === '') {
      $postSlug = (string) $content['id'];
    }
    if (count(voncms_public_route_segments('/' . $postSlug) ?? []) !== 1) {
      return '/post/' . $content['id'];
    }
    switch ($permalinkStyle) {
      case 'category':
        $catSlug = voncms_category_slug($content['category'] ?? 'uncategorized');
        if (voncms_category_permalink_conflicts($catSlug, $postSlug)) {
          return voncms_is_safe_generated_content_path('/' . $postSlug)
            ? '/' . $postSlug
            : '/post/' . $content['id'];
        }
        return '/' . $catSlug . '/' . $postSlug;
      case 'date':
      case 'day_name':
      case 'month_name':
        // Use the stored calendar date, not an edit timestamp or the current clock.
        if (
          preg_match(
            '/^(\d{4})-(\d{2})-(\d{2})(?:[ T](?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d(?:\.\d+)?)?(?:Z|[+-](?:[01]\d|2[0-3]):?[0-5]\d)?)?$/D',
            trim((string) ($content['created_at'] ?? '')),
            $parts,
          ) === 1 &&
          checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
        ) {
          $datePath = $parts[1] . '/' . $parts[2];
          if ($permalinkStyle !== 'month_name') {
            $datePath .= '/' . $parts[3];
          }
          $datePath = '/' . $datePath . '/' . $postSlug;
          if (voncms_is_safe_generated_content_path($datePath)) {
            return $datePath;
          }
        }
        // Fall back to the ordinary slug policy when the creation date is unavailable.
        return voncms_is_safe_generated_content_path('/' . $postSlug)
          ? '/' . $postSlug
          : '/post/' . $content['id'];
      case 'post_name':
      case 'slug':
        return voncms_is_safe_generated_content_path('/' . $postSlug)
          ? '/' . $postSlug
          : '/post/' . $content['id'];
      case 'plain':
        return '/post/' . $content['id'];
      default:
        return voncms_is_safe_generated_content_path('/' . $postSlug)
          ? '/' . $postSlug
          : '/post/' . $content['id'];
    }
  }
}

if (!function_exists('voncms_encode_url_path')) {
  /**
   * Browsers send letters such as "Ä" percent-encoded, while stored slugs keep the letters.
   * Encode only those bytes, so an ASCII path (including its own escapes) stays unchanged.
   */
  function voncms_encode_url_path(string $path): string
  {
    return (string) preg_replace_callback(
      '/%[89a-f][0-9a-f]|[\x80-\xFF]/i',
      static fn(array $match): string => strlen($match[0]) === 1
        ? rawurlencode($match[0])
        : strtoupper($match[0]),
      $path,
    );
  }
}

if (!function_exists('voncms_content_slug_redirect_paths')) {
  /**
   * Redirect Manager stores installation-relative sources, while browser-facing
   * targets need the installation prefix for subfolder deployments.
   *
   * @param array<string, mixed> $oldContent
   * @param array<string, mixed> $newContent
   * @return array{source: string, target: string, targetSource: string}|null
   */
  function voncms_content_slug_redirect_paths(
    array $oldContent,
    array $newContent,
    string $permalinkStyle,
    string $basePath,
    string $contentType,
  ): ?array {
    $source = buildCanonicalContentPath($oldContent, $permalinkStyle, $contentType);
    $targetPath = buildCanonicalContentPath($newContent, $permalinkStyle, $contentType);
    if ($source === $targetPath) {
      return null;
    }

    $normalizedBasePath = '/' . trim(str_replace('\\', '/', $basePath), '/');
    $basePrefix = $normalizedBasePath === '/' ? '' : $normalizedBasePath;
    return [
      'source' => $source,
      'target' => $basePrefix . $targetPath,
      'targetSource' => $targetPath,
    ];
  }
}

if (!function_exists('voncms_post_slug_redirect_paths')) {
  /**
   * @param array<string, mixed> $oldPost
   * @param array<string, mixed> $newPost
   * @return array{source: string, target: string, targetSource: string}|null
   */
  function voncms_post_slug_redirect_paths(
    array $oldPost,
    array $newPost,
    string $permalinkStyle,
    string $basePath,
  ): ?array {
    return voncms_content_slug_redirect_paths(
      $oldPost,
      $newPost,
      $permalinkStyle,
      $basePath,
      'post',
    );
  }
}

if (!function_exists('voncms_page_slug_redirect_paths')) {
  /**
   * @param array<string, mixed> $oldPage
   * @param array<string, mixed> $newPage
   * @return array{source: string, target: string, targetSource: string}|null
   */
  function voncms_page_slug_redirect_paths(array $oldPage, array $newPage, string $basePath): ?array
  {
    // The ID alias resolves the live Page and redirects itself after a later rename.
    // A path-only Redirect Manager row here would also redirect an unrelated Post.
    if (str_contains(buildCanonicalContentPath($oldPage, 'slug', 'page'), '?voncms_page=1')) {
      return null;
    }
    return voncms_content_slug_redirect_paths($oldPage, $newPage, 'slug', $basePath, 'page');
  }
}

if (!function_exists('voncms_fetch_public_post')) {
  /**
   * @param PDO $pdo
   * @param string $slugOrId
   * @param bool $isId Prefer a legacy ID, then retry the exact slug when no visible ID matches.
   * @param string $currentTime
   * @param string $authorNameSql
   * @param string $authorDisplayNameSql
   * @param bool $usePublicCache
   * @return array<string, mixed>|null
   */
  function voncms_fetch_public_post(
    $pdo,
    $slugOrId,
    $isId,
    $currentTime,
    $authorNameSql,
    $authorDisplayNameSql,
    $usePublicCache = false,
  ) {
    $lookupColumns = $isId ? ['p.id', 'p.slug'] : ['p.slug'];
    $find = static function (string $projection, string $join = '') use (
      $pdo,
      $lookupColumns,
      $slugOrId,
      $currentTime,
    ): ?array {
      foreach ($lookupColumns as $lookupColumn) {
        $sql =
          'SELECT ' .
          $projection .
          ' FROM posts p' .
          $join .
          ' WHERE ' .
          $lookupColumn .
          " = ? AND (p.status = 'published' OR p.status IS NULL) AND (p.scheduled_at IS NULL OR p.scheduled_at <= ?) LIMIT 1";
        $stmt = $pdo->prepare($sql);
        $stmt->bindValue(1, (string) $slugOrId, PDO::PARAM_STR);
        $stmt->bindValue(2, $currentTime, PDO::PARAM_STR);
        $stmt->execute();
        $post = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($post)) {
          return $post;
        }
      }
      return null;
    };
    $load = static function () use ($pdo, $find, $authorNameSql, $authorDisplayNameSql): ?array {
      $publishedAtSql = voncms_publication_column_sql($pdo, 'posts', 'p');
      return $find(
        'p.id, p.title, p.slug, p.content, p.excerpt, p.author, p.author_id, p.meta_description, p.keywords, p.image_url, p.category, p.created_at, p.updated_at, p.scheduled_at, ' .
          $publishedAtSql .
          ', ' .
          $authorNameSql .
          ' as author_name, u.username as author_username, ' .
          $authorDisplayNameSql .
          ' as author_display_name, u.avatar as author_avatar',
        ' LEFT JOIN users u ON p.author_id = u.id',
      );
    };
    if (!$usePublicCache) {
      return $load();
    }

    require_once __DIR__ . '/api/public_cache_helper.php';
    return voncms_public_cache_remember_array(
      voncms_public_cache_key('post-public-row-v1', [
        'mode' => $isId ? 'id-or-slug' : 'slug',
        'value' => (string) $slugOrId,
      ]),
      $load,
      static function (array $cached) use ($find): bool {
        if (!isset($cached['id'], $cached['slug']) || !array_key_exists('content', $cached)) {
          return false;
        }
        // A failed filesystem purge cannot turn a draft, deleted or future post into a public hit.
        // Resolve the same ID/slug precedence and compare lightweight identity and timestamps.
        $current = $find(
          'p.id, p.slug, p.updated_at, p.created_at, p.scheduled_at, p.author_id, p.category',
        );
        if ($current === null) {
          return false;
        }
        foreach (
          ['id', 'slug', 'updated_at', 'created_at', 'scheduled_at', 'author_id', 'category']
          as $field
        ) {
          if ((string) ($cached[$field] ?? '') !== (string) ($current[$field] ?? '')) {
            return false;
          }
        }
        return true;
      },
      // Unknown slugs also reach this lookup, so a 404 or static page must not queue here.
      false,
    );
  }
}

if (!function_exists('voncms_fetch_public_listing_page')) {
  /**
   * @param PDO $pdo
   * @param string $currentTime
   * @param int $page
   * @param int $limit
   * @param string $category
   * @param string $search
   * @param bool $hasDisplayNameColumn
   * @param bool $categoryCaseFolded
   * @return array{posts: array<int, array<string, mixed>>, hasNext: bool, offset: int, inRange: bool, total: int|null}
   */
  function voncms_fetch_public_listing_page(
    PDO $pdo,
    string $currentTime,
    int $page,
    int $limit,
    string $category = '',
    string $search = '',
    bool $hasDisplayNameColumn = false,
    bool $categoryCaseFolded = false,
  ): array {
    $normalizedPage = voncms_normalize_public_page($page);
    $normalizedLimit = max(6, min(50, $limit));
    $offset = ($normalizedPage - 1) * $normalizedLimit;
    $publicationExpression = voncms_publication_expression_sql($pdo, 'posts', 'p');
    $publishedAtSql = voncms_publication_column_sql($pdo, 'posts', 'p');
    $authorNameSql = $hasDisplayNameColumn
      ? "COALESCE(NULLIF(u.display_name, ''), u.username)"
      : 'u.username';
    $authorDisplayNameSql = $hasDisplayNameColumn ? 'u.display_name' : 'NULL';
    $where = "WHERE p.status = 'published'
      AND (p.scheduled_at IS NULL OR p.scheduled_at <= :currentTime)";
    $searchTerm = null;
    $searchLike = null;

    if ($category !== '') {
      $where .= $categoryCaseFolded
        ? ' AND LOWER(p.category) = LOWER(:category)'
        : ' AND p.category = :category';
    }
    $normalizedSearch = trim($search);
    if ($normalizedSearch !== '' && strlen($normalizedSearch) >= 2) {
      $fulltextSearch = voncms_build_required_fulltext_search($normalizedSearch);
      $searchLike = '%' . voncms_escape_like_search($normalizedSearch) . '%';
      $driverName = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
      if ($driverName === 'mysql' && $fulltextSearch !== '' && strlen($fulltextSearch) >= 2) {
        $where .=
          " AND (MATCH(p.title, p.content) AGAINST(:searchTerm IN BOOLEAN MODE) OR p.title LIKE :searchLike ESCAPE '\\\\')";
        $searchTerm = $fulltextSearch;
      } elseif ($driverName === 'mysql') {
        $where .= " AND p.title LIKE :searchLike ESCAPE '\\\\'";
      } else {
        $where .= ' AND (p.title LIKE :searchLike OR p.content LIKE :searchLike)';
      }
    }

    $bindDiscoveryValues = static function (PDOStatement $statement, string $sql) use (
      $currentTime,
      $category,
      $searchTerm,
      $searchLike,
    ): void {
      if (str_contains($sql, ':currentTime')) {
        $statement->bindValue(':currentTime', $currentTime);
      }
      if (str_contains($sql, ':category')) {
        $statement->bindValue(':category', $category);
      }
      if (str_contains($sql, ':searchTerm')) {
        $statement->bindValue(':searchTerm', $searchTerm);
      }
      if (str_contains($sql, ':searchLike')) {
        $statement->bindValue(':searchLike', $searchLike);
      }
    };

    $total = null;
    if ($normalizedPage > 1) {
      $countSql = "SELECT COUNT(*) FROM posts p {$where}";
      $countStatement = $pdo->prepare($countSql);
      $bindDiscoveryValues($countStatement, $countSql);
      $countStatement->execute();
      $total = (int) $countStatement->fetchColumn();
      if ($offset >= $total) {
        return [
          'posts' => [],
          'hasNext' => false,
          'offset' => $offset,
          'inRange' => false,
          'total' => $total,
        ];
      }
    }

    $projection = "p.id, p.title, p.slug, CHAR_LENGTH(p.content) AS content_chars,
              COALESCE(NULLIF(p.excerpt, ''), SUBSTRING(p.content, 1, 200)) AS excerpt,
              p.author, p.author_id, p.meta_description, p.keywords, p.image_url,
              p.category, p.views, p.created_at, p.updated_at, p.scheduled_at,
              {$publishedAtSql},
              {$publicationExpression} AS effective_publish_at,
              {$authorNameSql} AS author_name,
              u.username AS author_username,
              {$authorDisplayNameSql} AS author_display_name,
              u.avatar AS author_avatar";
    $listingSql = voncms_post_listing_sql($pdo, $projection, $where);
    $statement = $pdo->prepare($listingSql);
    $bindDiscoveryValues($statement, $listingSql);
    $statement->bindValue(':limit', $normalizedLimit + 1, PDO::PARAM_INT);
    $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
    $statement->execute();
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
    $hasNext = count($rows) > $normalizedLimit;

    return [
      'posts' => array_slice($rows, 0, $normalizedLimit),
      'hasNext' => $hasNext,
      'offset' => $offset,
      'inRange' => true,
      'total' => $total,
    ];
  }
}

if (!function_exists('voncms_fetch_public_category_match')) {
  /**
   * Resolve the stored category spelling and published count. The indexed
   * equality path covers normal VonCMS collations; the fallback also repairs
   * case variants on installations using a case-sensitive collation.
   *
   * @param PDO $pdo
   * @param string $category
   * @param string $currentTime
   * @return array{name: string, postCount: int, caseFolded: bool}|null
   */
  function voncms_fetch_public_category_match(
    PDO $pdo,
    string $category,
    string $currentTime,
  ): ?array {
    $normalizeMatches = static function ($matches, bool $caseFolded): ?array {
      if (!is_array($matches) || empty($matches)) {
        return null;
      }

      $name = '';
      $postCount = 0;
      foreach ($matches as $match) {
        if (!is_array($match)) {
          continue;
        }
        $candidateName = trim((string) ($match['category'] ?? ''));
        $candidateCount = (int) ($match['post_count'] ?? 0);
        if ($candidateName === '' || $candidateCount < 1) {
          continue;
        }
        if ($name === '') {
          $name = $candidateName;
        }
        $postCount += $candidateCount;
      }

      if ($name === '' || $postCount < 1) {
        return null;
      }

      return ['name' => $name, 'postCount' => $postCount, 'caseFolded' => $caseFolded];
    };

    if ((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
      $exactStatement = $pdo->prepare(
        "SELECT category, COUNT(*) AS post_count, MIN(COLLATION(category)) AS category_collation
         FROM posts
         WHERE status = 'published'
           AND (scheduled_at IS NULL OR scheduled_at <= :currentTime)
           AND category = :category
         GROUP BY category
         ORDER BY post_count DESC, category ASC
         LIMIT 1",
      );
      $exactStatement->bindValue(':currentTime', $currentTime);
      $exactStatement->bindValue(':category', $category);
      $exactStatement->execute();
      $exactRows = $exactStatement->fetchAll(PDO::FETCH_ASSOC);
      $exactCollation = strtolower((string) ($exactRows[0]['category_collation'] ?? ''));
      if ($exactCollation !== '' && str_ends_with($exactCollation, '_ci')) {
        return $normalizeMatches($exactRows, false);
      }
    }

    $foldedStatement = $pdo->prepare(
      "SELECT category, COUNT(*) AS post_count
       FROM posts
       WHERE status = 'published'
         AND (scheduled_at IS NULL OR scheduled_at <= :currentTime)
         AND LOWER(category) = LOWER(:category)
       GROUP BY category
       ORDER BY post_count DESC, category ASC",
    );
    $foldedStatement->bindValue(':currentTime', $currentTime);
    $foldedStatement->bindValue(':category', $category);
    $foldedStatement->execute();

    return $normalizeMatches($foldedStatement->fetchAll(PDO::FETCH_ASSOC), true);
  }
}

if (!function_exists('voncms_public_route_segments')) {
  /** Decode each installation-relative segment once, without changing lookup bytes.
   * @param mixed $path
   * @return list<string>|null
   */
  function voncms_public_route_segments($path): ?array
  {
    $route = trim((string) $path, '/');
    if ($route === '') {
      return [];
    }
    if (preg_match('/%(?![0-9a-f]{2})/i', $route) === 1) {
      return null;
    }
    $segments = [];
    foreach (explode('/', $route) as $segment) {
      $segment = rawurldecode($segment);
      if (
        $segment === '' ||
        preg_match('//u', $segment) !== 1 ||
        str_contains($segment, '/') ||
        str_contains($segment, '\\') ||
        preg_match('/\p{Cc}/u', $segment) === 1
      ) {
        return null;
      }
      $segments[] = $segment;
    }
    return $segments;
  }
}

if (!function_exists('voncms_is_public_content_path')) {
  /** Mirror the SPA admission policy before any public permalink lookup.
   * @param mixed $path
   * @return bool
   */
  function voncms_is_public_content_path($path): bool
  {
    $parts = voncms_public_route_segments($path);
    if ($parts === null) {
      return false;
    }
    if ($parts === []) {
      return true;
    }
    $count = count($parts);
    $first = strtolower($parts[0]);
    if ($first === 'profile') {
      return $count === 2;
    }
    if (
      in_array(
        $first,
        [
          'admin',
          'api',
          'api.php',
          'assets',
          'core',
          'data',
          'index.php',
          'index.html',
          'install',
          'login',
          'register',
          'reset-password',
          'temp_update',
          'uploads',
        ],
        true,
      ) ||
      ($count === 1 &&
        in_array(
          $first,
          [
            'robots.txt',
            'llms.txt',
            'sitemap.xml',
            'sitemap-news.xml',
            'rss',
            'rss.xml',
            'feed',
            'feed.xml',
          ],
          true,
        )) ||
      ($count > 1 && str_contains($first, '%'))
    ) {
      return false;
    }
    if ($count <= 2) {
      return true;
    }
    if (
      $count > 4 ||
      preg_match('/^\d{4}$/D', $first) !== 1 ||
      preg_match('/^(0[1-9]|1[0-2])$/D', $parts[1]) !== 1
    ) {
      return false;
    }
    if ($count === 3) {
      return true;
    }
    return preg_match('/^(0[1-9]|[12]\d|3[01])$/D', $parts[2]) === 1 &&
      (int) $first >= 100 &&
      checkdate((int) $parts[1], (int) $parts[2], (int) $first);
  }
}

if (!function_exists('voncms_is_spa_shell_route')) {
  /**
   * @param mixed $path
   * @return bool
   */
  function voncms_is_spa_shell_route($path): bool
  {
    return voncms_public_route_segments($path) === [] || voncms_is_private_spa_shell_route($path);
  }
}

if (!function_exists('voncms_is_private_spa_shell_route')) {
  /**
   * @param mixed $path
   * @return bool
   */
  function voncms_is_private_spa_shell_route($path): bool
  {
    $parts = voncms_public_route_segments($path);
    if ($parts === null || $parts === []) {
      return false;
    }
    $first = strtolower($parts[0]);
    return $first === 'admin' ||
      (count($parts) === 1 && in_array($first, ['login', 'install'], true));
  }
}

if (!function_exists('voncms_pick_seo_description')) {
  /**
   * @param array<string, mixed> $content
   * @return string
   */
  function voncms_pick_seo_description(array $content): string
  {
    foreach (['meta_description', 'excerpt', 'content'] as $field) {
      $value = (string) ($content[$field] ?? '');
      if (trim($value) === '') {
        continue;
      }

      if (function_exists('voncms_clean_seo_description')) {
        $visibleValue = voncms_clean_seo_description($value);
      } else {
        $visibleValue = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $visibleValue = str_replace("\u{00A0}", ' ', $visibleValue);
        $visibleValue = trim((string) preg_replace('/\s+/u', ' ', $visibleValue));
      }

      if ($visibleValue !== '') {
        return $value;
      }
    }

    return '';
  }
}
