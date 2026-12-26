<?php
/**
 * VonCMS - WordPress Import Content Helpers
 * Source addresses, internal links, embeds, content cleanup and item metadata for wp_import.php.
 */

if (!defined('VONCMS_WP_IMPORT_CONTEXT')) {
  http_response_code(403);
  exit('Forbidden');
}

// Debug Logger
/**
 * @param mixed $msg
 * @return void
 */
function debug_log($msg)
{
  // Production mode: logging disabled
  // file_put_contents(__DIR__ . '/../../uploads/wp_debug.log', $msg . "\n", FILE_APPEND);
}

// Helper: Sanitize Title for Slug fallback
/**
 * @param string $str
 * @return string
 */
function sanitize_title($str)
{
  // WordPress exports non-Latin addresses percent-encoded. Read them like the editor does.
  $decoded = rawurldecode((string) $str);
  if (preg_match('/[^\x00-\x7F]/', $decoded) === 1 && mb_check_encoding($decoded, 'UTF-8')) {
    return voncms_normalize_ascii_content_slug($decoded);
  }

  $str = strtolower(trim($str));
  $str = preg_replace('/[^a-z0-9-]/', '-', $str) ?? '';
  return preg_replace('/-+/', '-', $str) ?? '';
}

/** The form in which versions before 1.29 stored a non-Latin address. It is long but never shared. */
function voncms_wp_encoded_slug(string $source): string
{
  $encoded = strtolower(rawurlencode(rawurldecode($source)));
  return mb_substr(trim(preg_replace('/[^a-z0-9]+/', '-', $encoded) ?? '', '-'), 0, 255);
}

/**
 * The address for one exported address or title. It is not exact when non-Latin text had to be
 * converted, because another item can then get the same result.
 * @return array{slug: string, exact: bool}
 */
function voncms_wp_item_address(string $source): array
{
  $exact = preg_match('/[^\x00-\x7F]/', rawurldecode($source)) !== 1;
  $slug = mb_substr(trim(sanitize_title($source), '-'), 0, 255);
  // A symbol has no Latin spelling, and without PHP's intl extension most scripts have none.
  return [
    'slug' => $slug === '' && !$exact ? voncms_wp_encoded_slug($source) : $slug,
    'exact' => $exact,
  ];
}

/** The exported date, or '' without one. A WordPress draft can carry the date 0000-00-00. */
function voncms_wp_source_date(string $value): string
{
  $timestamp = str_starts_with(trim($value), '0000') ? false : strtotime($value);
  return $timestamp === false ? '' : date('Y-m-d H:i:s', $timestamp);
}

/** Every item needs a date that a database column accepts. */
function voncms_wp_import_date(string $value): string
{
  return voncms_wp_source_date($value) ?: date('Y-m-d H:i:s');
}

/** The first image of an article, used when the export names no featured image. */
function voncms_wp_first_content_image(string $html): string
{
  return preg_match('/<img\b[^>]*?\ssrc=(["\'])(.+?)\1/is', $html, $match) === 1 ? $match[2] : '';
}

/**
 * @param string $url
 * @return string
 */
function normalize_import_url($url)
{
  $trimmed = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  return $trimmed !== '' ? rtrim($trimmed, '/') : '';
}

/**
 * @param string $url
 * @return string
 */
function get_url_origin($url)
{
  $parts = parse_url((string) $url);
  if (empty($parts['scheme']) || empty($parts['host'])) {
    return '';
  }

  $origin = $parts['scheme'] . '://' . $parts['host'];
  if (!empty($parts['port'])) {
    $origin .= ':' . $parts['port'];
  }

  return rtrim($origin, '/');
}

/**
 * @param string $sourceSiteUrl
 * @param string $sourceBlogUrl
 * @return array<int, string>
 */
function collect_source_base_urls($sourceSiteUrl, $sourceBlogUrl)
{
  $urls = [];

  foreach ([$sourceSiteUrl, $sourceBlogUrl] as $sourceUrl) {
    $normalized = normalize_import_url($sourceUrl);
    if ($normalized === '') {
      continue;
    }

    $urls[$normalized] = true;

    $origin = get_url_origin($normalized);
    if ($origin !== '') {
      $urls[$origin] = true;
    }
  }

  return array_keys($urls);
}

/**
 * @param array<int, string> $sourceBaseUrls
 * @return string
 */
function get_primary_source_origin($sourceBaseUrls)
{
  foreach ($sourceBaseUrls as $sourceBaseUrl) {
    $origin = get_url_origin($sourceBaseUrl);
    if ($origin !== '') {
      return $origin;
    }
  }

  return '';
}

/**
 * @param PDO $conn
 * @return string
 */
function get_target_site_url($conn)
{
  try {
    $stmt = $conn->prepare(
      "SELECT setting_value FROM settings WHERE setting_group = 'general' AND setting_key = 'domain_url' LIMIT 1",
    );
    $stmt->execute();
    $row = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));
    $configured = normalize_import_url((string) ($row['setting_value'] ?? ''));
    if ($configured !== '') {
      return $configured;
    }
  } catch (Throwable $e) {
    debug_log('Target URL lookup failed: ' . $e->getMessage());
  }

  $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', DataBoundary::serverString('HTTP_HOST', ''));
  if ($host === '') {
    return '';
  }

  $scriptName = str_replace('\\', '/', DataBoundary::serverString('SCRIPT_NAME', ''));
  $basePath = trim(dirname(dirname(dirname($scriptName))), '/.');
  $protocol = is_https() ? 'https://' : 'http://';

  return rtrim($protocol . $host . ($basePath !== '' ? '/' . $basePath : ''), '/');
}

/**
 * @param PDO $conn
 * @return string
 */
function get_permalink_structure($conn)
{
  try {
    $stmt = $conn->prepare(
      "SELECT setting_value FROM settings WHERE setting_group = 'general' AND setting_key = 'permalink_structure' LIMIT 1",
    );
    $stmt->execute();
    $row = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));
    $value = (string) ($row['setting_value'] ?? '');
    return $value !== '' ? $value : 'slug';
  } catch (Throwable $e) {
    debug_log('Permalink lookup failed: ' . $e->getMessage());
    return 'slug';
  }
}

/**
 * @param string $postType
 * @param int|string $postId
 * @param string $slug
 * @param string $date
 * @param string $category
 * @param string $permalinkStructure
 * @return string
 */
function build_import_target_path($postType, $postId, $slug, $date, $category, $permalinkStructure)
{
  return buildCanonicalContentPath(
    [
      'id' => $postId,
      'slug' => trim((string) $slug, '/'),
      'created_at' => $date,
      'category' => $category,
    ],
    $permalinkStructure,
    $postType,
  );
}

/** Match an actual source authority, not a host/path prefix lookalike.
 * @param array<int,string> $bases
 * @return array{key: string, path: string, query: string, fragment: string, url: string}|null
 */
function voncms_wp_source_link(string $url, array $bases, string $currentUrl = ''): ?array
{
  $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  if ($url === '' || $url[0] === '#' || preg_match('/[\x00-\x20\\\\]/', $url)) {
    return null;
  }
  $base = $currentUrl !== '' ? $currentUrl : (string) ($bases[0] ?? '');
  $baseParts = parse_url($base);
  if (str_starts_with($url, '//')) {
    $url = ($baseParts['scheme'] ?? 'https') . ':' . $url;
  } elseif (!preg_match('~^[a-z][a-z0-9+.-]*:~i', $url)) {
    if (empty($baseParts['host'])) {
      return null;
    }
    $origin =
      ($baseParts['scheme'] ?? 'https') .
      '://' .
      $baseParts['host'] .
      (isset($baseParts['port']) ? ':' . $baseParts['port'] : '');
    $path = (string) ($baseParts['path'] ?? '/');
    $url =
      $origin .
      ($url[0] === '/'
        ? $url
        : ($url[0] === '?'
          ? $path . $url
          : preg_replace('~/[^/]*$~', '/', $path) . $url));
  }
  $parts = parse_url($url);
  if (
    !is_array($parts) ||
    !in_array(strtolower($parts['scheme'] ?? ''), ['http', 'https'], true) ||
    isset($parts['user']) ||
    isset($parts['pass']) ||
    empty($parts['host'])
  ) {
    return null;
  }
  $authority =
    strtolower(rtrim((string) ($parts['host'] ?? ''), '.')) .
    ':' .
    (int) ($parts['port'] ?? (($parts['scheme'] ?? '') === 'http' ? 80 : 443));
  $trusted = false;
  foreach ($bases as $candidate) {
    $candidateParts = parse_url($candidate);
    $candidateAuthority =
      strtolower(rtrim((string) ($candidateParts['host'] ?? ''), '.')) .
      ':' .
      (int) ($candidateParts['port'] ?? (($candidateParts['scheme'] ?? '') === 'http' ? 80 : 443));
    if ($authority === $candidateAuthority) {
      $trusted = true;
      break;
    }
  }
  if (!$trusted) {
    return null;
  }
  $segments = [];
  foreach (explode('/', (string) ($parts['path'] ?? '/')) as $segment) {
    if ($segment === '..') {
      array_pop($segments);
    } elseif ($segment !== '' && $segment !== '.') {
      $segments[] = $segment;
    }
  }
  $path = '/' . implode('/', $segments);
  $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';
  $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';
  $absolute =
    ($parts['scheme'] ?? 'https') .
    '://' .
    $parts['host'] .
    (isset($parts['port']) ? ':' . $parts['port'] : '') .
    $path .
    $query .
    $fragment;
  return [
    'key' => $authority . $path . $query,
    'path' => $path,
    'query' => $query,
    'fragment' => $fragment,
    'url' => $absolute,
  ];
}

/** Keep supported metadata in the editor's existing columns, with explicit cap warnings.
 * @param list<string> $warnings
 * @return array{excerpt: string, meta_description: string, keywords: string}
 */
function voncms_wp_import_metadata(
  SimpleXMLElement $item,
  ?SimpleXMLElement $wp,
  array &$warnings,
): array {
  $excerpt = (string) ($item->excerpt ?? '');
  foreach ($item->getNamespaces(true) as $namespace) {
    if (preg_match('~^https?://wordpress\.org/export/1\.[012]/excerpt/$~', $namespace)) {
      $excerpt = (string) $item->children($namespace)->encoded;
      break;
    }
  }
  $description = '';
  $tags = [];
  foreach ($item->category as $category) {
    if ((string) $category['domain'] === 'post_tag') {
      $tag = trim((string) $category);
      if ($tag !== '') {
        $tags[$tag] = $tag;
      }
    }
  }
  if ($wp !== null) {
    foreach ($wp->postmeta as $meta) {
      if (
        in_array(
          (string) $meta->meta_key,
          ['_yoast_wpseo_metadesc', 'rank_math_description'],
          true,
        ) &&
        $description === ''
      ) {
        $description = (string) $meta->meta_value;
      }
    }
  }
  $values = [
    'excerpt' => $excerpt,
    'meta_description' => $description,
    'keywords' => implode(', ', $tags),
  ];
  foreach (['excerpt' => 220, 'meta_description' => 5000, 'keywords' => 255] as $key => $limit) {
    $plain = voncms_clean_seo_description($values[$key], max(5000, mb_strlen($values[$key])), true);
    if (mb_strlen($plain) > $limit) {
      $warnings[] =
        ucfirst(str_replace('_', ' ', $key)) .
        ' shortened to the editor limit (' .
        $limit .
        ' characters): ' .
        (string) $item->title;
      $plain = voncms_truncate_word_safe($plain, $limit, '');
    }
    $values[$key] = $plain;
  }
  return $values;
}

/**
 * @param string $url
 * @return string|null
 */
function build_embed_html_from_url($url)
{
  $normalizedUrl = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  if ($normalizedUrl === '') {
    return null;
  }

  $portraitStyle =
    'width:100%; max-width:380px; aspect-ratio: 9 / 16; height:auto; border:none; overflow:hidden;';

  if (preg_match('/youtube\.com\/shorts\/([^"&?\/\s]{11})/i', $normalizedUrl, $ytShortsMatch)) {
    return '<div style="max-width: 380px; margin-left: auto; margin-right: auto;"><iframe width="100%" height="676" src="https://www.youtube.com/embed/' .
      htmlspecialchars($ytShortsMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') .
      '?playsinline=1&amp;von_vertical=shorts" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen style="' .
      $portraitStyle .
      '" title="YouTube Shorts embed"></iframe></div>';
  }

  if (
    preg_match(
      '/(?:youtube\.com\/(?:[^\/]+\/.+\/|(?:v|e(?:mbed)?)\/|.*[?&]v=)|youtu\.be\/)([^"&?\/\s]{11})/i',
      $normalizedUrl,
      $ytMatch,
    )
  ) {
    return '<iframe width="100%" height="400" src="https://www.youtube.com/embed/' .
      htmlspecialchars($ytMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') .
      '" frameborder="0" allow="accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture" allowfullscreen class="rounded-lg shadow-lg"></iframe>';
  }

  if (
    preg_match('/tiktok\.com\/(?:@[^\/]+\/video\/|player\/v1\/)(\d+)/i', $normalizedUrl, $ttMatch)
  ) {
    return '<div style="max-width: 380px; margin-left: auto; margin-right: auto;"><iframe width="100%" height="676" src="https://www.tiktok.com/player/v1/' .
      htmlspecialchars($ttMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') .
      '" frameborder="0" scrolling="no" allowfullscreen title="TikTok video embed" style="' .
      $portraitStyle .
      '" class="rounded-lg shadow-lg"></iframe></div>';
  }

  if (preg_match('/instagram\.com\/(?:reel|reels)\/([a-zA-Z0-9_-]+)/i', $normalizedUrl, $igMatch)) {
    return '<div style="max-width: 380px; margin-left: auto; margin-right: auto;"><iframe width="100%" height="676" src="https://www.instagram.com/reel/' .
      htmlspecialchars($igMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') .
      '/embed" frameborder="0" scrolling="no" allowfullscreen title="Instagram Reel embed" style="' .
      $portraitStyle .
      '"></iframe></div>';
  }

  if (preg_match('/(?:vimeo\.com\/(?:video\/)?)(\d+)/i', $normalizedUrl, $vimeoMatch)) {
    return '<iframe width="100%" height="400" src="https://player.vimeo.com/video/' .
      htmlspecialchars($vimeoMatch[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') .
      '" frameborder="0" allow="autoplay; fullscreen; picture-in-picture" allowfullscreen class="rounded-lg shadow-lg"></iframe>';
  }

  if (
    stripos($normalizedUrl, 'facebook.com') !== false ||
    stripos($normalizedUrl, 'fb.watch') !== false
  ) {
    $isFacebookReel = preg_match('/facebook\.com\/(?:reel|reels)\//i', $normalizedUrl) === 1;
    return '<iframe src="https://www.facebook.com/plugins/video.php?href=' .
      rawurlencode($normalizedUrl) .
      '&show_text=false&width=' .
      ($isFacebookReel ? '380' : '560') .
      '" width="100%" height="' .
      ($isFacebookReel ? '676' : '400') .
      '" style="' .
      ($isFacebookReel ? $portraitStyle : 'border:none;overflow:hidden') .
      '" scrolling="no" frameborder="0" allowfullscreen="true" allow="autoplay; clipboard-write; encrypted-media; picture-in-picture; web-share" allowFullScreen="true" class="rounded-lg shadow-lg"></iframe>';
  }

  return null;
}

/**
 * @param string $html
 * @return string
 */
function convert_supported_embeds($html)
{
  $patterns = [
    '/<figure\b[^>]*wp-block-embed[^>]*>[\s\S]*?<div\b[^>]*wp-block-embed__wrapper[^>]*>\s*(?<url>https?:\/\/[^<\s]+)\s*<\/div>[\s\S]*?<\/figure>/i',
    '/<div\b[^>]*wp-block-embed__wrapper[^>]*>\s*(?<url>https?:\/\/[^<\s]+)\s*<\/div>/i',
    '/<p>\s*(?<url>https?:\/\/(?:www\.)?(?:youtube\.com|youtu\.be|tiktok\.com|instagram\.com|facebook\.com|fb\.watch|vimeo\.com)[^<\s]*)\s*<\/p>/i',
    '/<p>\s*<a\b[^>]*href=(["\'])(?<href>https?:\/\/(?:www\.)?(?:youtube\.com|youtu\.be|tiktok\.com|instagram\.com|facebook\.com|fb\.watch|vimeo\.com)[^"\']*)\1[^>]*>.*?<\/a>\s*<\/p>/is',
  ];

  foreach ($patterns as $pattern) {
    $html =
      preg_replace_callback(
        $pattern,
        /**
         * @param array<string|int, string> $matches
         * @return string
         */
        function ($matches) {
          $rawUrl = $matches['href'] ?? $matches['url'];
          $embedHtml = build_embed_html_from_url($rawUrl);
          return $embedHtml ?: $matches[0];
        },
        $html,
      ) ?? $html;
  }

  return $html;
}

/**
 * @param string $html
 * @return string
 */
function strip_gutenberg_comments($html)
{
  return preg_replace('/<!--\s*\/?wp:[\s\S]*?-->/i', '', $html) ?? $html;
}

/**
 * @param string $href
 * @return bool
 */
function should_remap_internal_href($href)
{
  $path = (string) (parse_url($href, PHP_URL_PATH) ?? '');
  if ($path === '') {
    return true;
  }

  if (preg_match('~/(wp-admin|wp-content|wp-includes)(/|$)~i', $path)) {
    return false;
  }

  if (
    preg_match(
      '/\.(?:jpe?g|png|gif|webp|svg|pdf|zip|rar|docx?|xlsx?|pptx?|mp3|mp4|avi|mov|webm)$/i',
      $path,
    )
  ) {
    return false;
  }

  return true;
}

/**
 * @param string $html
 * @param array<int, string> $sourceBaseUrls
 * @param string $targetBaseUrl
 * @return string
 */
function remap_internal_links($html, $sourceBaseUrls, $targetBaseUrl)
{
  if (empty($sourceBaseUrls) || empty($targetBaseUrl)) {
    return $html;
  }

  return preg_replace_callback(
    '/<a\b([^>]*?)href=(["\'])(?<href>[^"\']+)\2([^>]*)>/i',
    /**
     * @param array<string|int, string> $matches
     * @return string
     */
    function ($matches) use ($sourceBaseUrls) {
      $href = html_entity_decode($matches['href'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
      if (!should_remap_internal_href($href)) {
        return $matches[0];
      }

      $source = voncms_wp_source_link(
        $href,
        $sourceBaseUrls,
        is_string($GLOBALS['voncms_wp_import_current_url'] ?? null)
          ? $GLOBALS['voncms_wp_import_current_url']
          : '',
      );
      $rawMap = $GLOBALS['voncms_wp_import_link_map'] ?? [];
      $map = is_array($rawMap) ? array_filter($rawMap, 'is_string') : [];
      $newHref = $source !== null ? $map[$source['key']] ?? null : null;
      if ($source !== null && $map === [] && !empty($GLOBALS['voncms_wp_import_current_url'])) {
        // Preserve legitimate query/directory-relative links through the existing URL sanitizer.
        return str_replace(
          $matches['href'],
          htmlspecialchars($source['url'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
          $matches[0],
        );
      }
      if ($source !== null && $newHref === null && $source['query'] !== '') {
        $keyWithoutQuery = substr($source['key'], 0, -strlen($source['query']));
        if (isset($map[$keyWithoutQuery])) {
          $newHref = $map[$keyWithoutQuery] . $source['query'];
        }
      }
      if ($source !== null && $newHref !== null) {
        return str_replace(
          $matches['href'],
          htmlspecialchars($newHref . $source['fragment'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
          $matches[0],
        );
      }

      return $matches[0];
    },
    $html,
  ) ?? $html;
}

/** Strip active imported HTML before storage; public rendering retains its own safeguards. */
function sanitize_imported_content_html(string $html): string
{
  return voncms_sanitize_content_attributes($html, true);
}

/**
 * Normalize both post/page imports before their prepared INSERT statements.
 * @param string $html
 * @param array<int, string> $sourceBaseUrls
 * @param string $targetBaseUrl
 * @return string
 */
function normalize_imported_content($html, $sourceBaseUrls, $targetBaseUrl)
{
  $cleaned = convert_supported_embeds((string) $html);
  $cleaned = strip_gutenberg_comments($cleaned);
  $cleaned = remap_internal_links($cleaned, $sourceBaseUrls, $targetBaseUrl);
  $cleaned = preg_replace('/<p>\s*(?:&nbsp;|\s|<br\s*\/?>)*<\/p>/i', '', $cleaned) ?? $cleaned;
  $cleaned = preg_replace('/\n{3,}/', "\n\n", $cleaned) ?? $cleaned;

  return trim(sanitize_imported_content_html(voncms_sanitize_content_iframes((string) $cleaned)));
}

/** An automatic migration redirect must not replace a destination site's existing route.
 * @param array{type: string, id: string} $record
 */
function voncms_wp_redirect_path_reserved(
  PDO $conn,
  string $path,
  string $style,
  array $record,
): bool {
  if ($path === '/' || voncms_is_private_spa_shell_route($path)) {
    return true;
  }
  $slug = rawurldecode(basename($path));
  if (substr_count(trim($path, '/'), '/') === 0) {
    $page = $conn->prepare('SELECT id FROM pages WHERE slug = ? LIMIT 1');
    $page->execute([$slug]);
    $id = $page->fetchColumn();
    if ($id !== false && !($record['type'] === 'page' && (string) $id === (string) $record['id'])) {
      return true;
    }
  }
  $idHint = preg_match('~^/post/([0-9]+)$~', $path, $match) === 1 ? ltrim($match[1], '0') : '';
  $posts = $conn->prepare(
    'SELECT id, slug, category, created_at FROM posts WHERE slug = ? OR id = ? LIMIT 2',
  );
  $posts->execute([$slug, $idHint !== '' ? $idHint : '0']);
  foreach (DataBoundary::rows($posts->fetchAll(PDO::FETCH_ASSOC)) as $post) {
    if ($record['type'] === 'post' && (string) $post['id'] === (string) $record['id']) {
      continue;
    }
    if (
      ($idHint !== '' && (string) $post['id'] === $idHint) ||
      buildCanonicalContentPath($post, $style, 'post') === $path
    ) {
      return true;
    }
  }
  return false;
}

/**
 * Items to which this old link already redirects. An earlier import may have stored the redirect,
 * but an owner may also have, so the caller must still recognise the item.
 * @return list<array<array-key, bool|float|int|string|null>>
 */
function voncms_wp_redirected_items(
  PDO $conn,
  string $postType,
  string $link,
  string $target,
): array {
  $path = (string) (parse_url($link, PHP_URL_PATH) ?: '');
  // Redirects are never stored for a link that needs its query to name the item.
  if ($path === '' || parse_url($link, PHP_URL_QUERY) !== null) {
    return [];
  }
  $basePath = (string) (parse_url($target, PHP_URL_PATH) ?: '/');
  $lookup = $conn->prepare('SELECT target_url FROM redirects WHERE source_url = ? LIMIT 1');
  $lookup->execute([voncms_normalize_public_redirect_path($path, $basePath)]);
  $destination = $lookup->fetchColumn();
  if (!is_string($destination)) {
    return [];
  }
  $host = voncms_normalize_redirect_host($destination);
  if ($host !== '' && $host !== voncms_normalize_redirect_host($target)) {
    return []; // Another website.
  }
  // Most permalink styles end in the article's slug, the ID style in its number.
  $name = rawurldecode(basename($destination));
  $isId = $postType === 'post' && preg_match('~/post/[0-9]+$~', $destination) === 1;
  $table = $postType === 'post' ? 'posts' : 'pages';
  $find = $conn->prepare("SELECT slug, title, created_at FROM $table WHERE slug = ? OR id = ?");
  $find->execute([$name, $isId ? $name : '0']);
  return DataBoundary::rows($find->fetchAll(PDO::FETCH_ASSOC));
}

/**
 * Find the address an exported item gets here. Two items can want the same one: WordPress lets a
 * Post and a Page share it, and different non-Latin addresses can read the same in Latin letters.
 * The later item gets a numbered address that no other item in the export uses. An item imported
 * earlier keeps the address it received then.
 * @param string $date The exported date, or '' without one.
 * @param list<array<array-key, bool|float|int|string|null>> $redirected Items its old link redirects to.
 * @param array<array-key, bool> $addresses Addresses in the export; true for a real one.
 * @param array<array-key, array{type: string, id: string, source: string, ...}> $records Items of this import.
 */
function voncms_wp_available_slug(
  PDO $conn,
  string $postType,
  string $source,
  string $title,
  string $date,
  string $link,
  array $redirected,
  array $addresses,
  array $records,
): string {
  ['slug' => $slug, 'exact' => $exact] = voncms_wp_item_address($source);
  $table = $postType === 'post' ? 'posts' : 'pages';
  $find = $conn->prepare("SELECT id, title, created_at FROM $table WHERE slug = ?");
  $read = static function (string $candidate) use ($find): array|false {
    $find->execute([$candidate]);
    return DataBoundary::row($find->fetch(PDO::FETCH_ASSOC));
  };
  // One equal field can be chance, so both must fit. Without a date only the title is left.
  $looksSame = static fn(array $row): bool => $row['title'] === $title &&
    ($date === '' || (string) $row['created_at'] === $date);
  $isThisItem = static function (array $row, bool $trustSlug) use (
    $records,
    $postType,
    $date,
    $link,
    $looksSame,
  ): bool {
    foreach ($records as $record) {
      if ($record['type'] === $postType && $record['id'] === (string) $row['id']) {
        return $link !== '' ? $record['source'] === $link : $date !== '' && $looksSame($row);
      }
    }
    return $trustSlug || $looksSame($row);
  };
  $numbered = static function (int $number) use ($slug): string {
    $suffix = $number === 1 ? '' : '-' . $number;
    return mb_substr($slug, 0, 255 - strlen($suffix)) . $suffix;
  };
  // A converted address must not take the one another item really has.
  $isReserved = static fn(int $number): bool => $number === 1
    ? !$exact && ($addresses[$slug] ?? false)
    : isset($addresses[$numbered($number)]);

  // The redirect of an earlier import finds an item that was edited since. An owner can redirect an
  // old path anywhere, so the target must have the address this item would get now, or its title
  // and date. A number counts only while every lower address is taken: "covid-19" is not "covid".
  foreach ($redirected as $row) {
    $rowSlug = (string) $row['slug'];
    if ($looksSame($row)) {
      return $rowSlug;
    }
    for ($number = 1; $number < 1000; $number++) {
      $candidate = $numbered($number);
      if ($candidate === $rowSlug) {
        return $rowSlug;
      }
      if (
        !$isReserved($number) &&
        !$read($candidate) &&
        !voncms_content_slug_conflicts($conn, $postType, $candidate)
      ) {
        break;
      }
    }
  }
  if (!$exact) {
    // Versions before 1.29 stored the encoded form.
    $encoded = voncms_wp_encoded_slug($source);
    $row = $read($encoded);
    if ($row && $isThisItem($row, true)) {
      return $encoded;
    }
  }
  $row = $read($slug);
  if ($row && $isThisItem($row, $exact)) {
    return $slug;
  }
  if (!$row && !$isReserved(1) && !voncms_content_slug_conflicts($conn, $postType, $slug)) {
    return $slug;
  }
  for ($number = 2; ; $number++) {
    $candidate = $numbered($number);
    if ($isReserved($number) || voncms_content_slug_conflicts($conn, $postType, $candidate)) {
      continue;
    }
    $row = $read($candidate);
    if (!$row || $isThisItem($row, false)) {
      return $candidate;
    }
  }
}

/** Resolve forward links only after all destinations (including numeric IDs) are known.
 * @param array{records: array<array-key,array{type: string, id: string, slug: string, source: string, path: string, hash: string, created: bool, public: bool}>, links_offset: int, permalinks: string, offset: int, imported: int, skipped: int, warning_count: int, ...} $state
 * @param array<int,string> $bases
 * @param list<string> $warnings
 */
function voncms_wp_finalize_links(
  PDO $conn,
  array &$state,
  array $bases,
  string $target,
  int $limit,
  array &$warnings,
): bool {
  $records = array_values($state['records']);
  $map = [];
  $targetPaths = [];
  foreach ($records as $record) {
    $link = voncms_wp_source_link($record['source'], $bases);
    if ($link !== null) {
      $map[$link['key']] = rtrim($target, '/') . $record['path'];
    }
    $targetPaths[$record['path']] = true;
  }
  $GLOBALS['voncms_wp_import_link_map'] = $map;
  $end = min(count($records), $state['links_offset'] + $limit);
  for ($index = $state['links_offset']; $index < $end; $index++) {
    $record = $records[$index];
    if (!$record['created']) {
      $state['links_offset'] = $index + 1;
      continue;
    }
    $table = $record['type'] === 'post' ? 'posts' : 'pages';
    $conn->beginTransaction();
    try {
      $lockSql = $conn->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite' ? '' : ' FOR UPDATE';
      $read = $conn->prepare("SELECT slug, content FROM $table WHERE id = ?" . $lockSql);
      $read->execute([$record['id']]);
      $row = DataBoundary::row($read->fetch(PDO::FETCH_ASSOC));
      if (
        !$row ||
        $row['slug'] !== $record['slug'] ||
        !hash_equals($record['hash'], hash('sha256', (string) $row['content']))
      ) {
        $warnings[] =
          'Link update skipped because the imported item changed or was removed: ' .
          $record['slug'];
      } else {
        $GLOBALS['voncms_wp_import_current_url'] = $record['source'];
        $updated = remap_internal_links((string) $row['content'], $bases, $target);
        if ($updated !== $row['content']) {
          $write = $conn->prepare(
            "UPDATE $table SET content = ?, updated_at = updated_at WHERE id = ?",
          );
          $write->execute([$updated, $record['id']]);
        }
      }
      $conn->commit();
    } catch (Throwable $error) {
      if ($conn->inTransaction()) {
        $conn->rollBack();
      }
      throw $error;
    }
    if ($record['public']) {
      $shadow = $conn->prepare('SELECT 1 FROM redirects WHERE source_url = ? LIMIT 1');
      $shadow->execute([$record['path']]);
      if ($shadow->fetchColumn() !== false) {
        $warnings[] =
          'An existing redirect sends visitors of this address elsewhere: ' . $record['path'];
      }
    }
    $source = voncms_wp_source_link($record['source'], $bases);
    if ($record['public'] && $source !== null) {
      $basePath = (string) (parse_url($target, PHP_URL_PATH) ?? '/');
      $oldPath = voncms_normalize_public_redirect_path($source['path'], $basePath);
      $destination = $record['path'];
      if ($source['query'] !== '') {
        $warnings[] =
          'Query-based source URL was mapped in article links but needs a server-level redirect for external visitors: ' .
          $record['slug'];
      } elseif ($oldPath !== $destination && !voncms_is_public_redirect_ignored_path($oldPath)) {
        if (
          isset($targetPaths[$oldPath]) ||
          voncms_wp_redirect_path_reserved($conn, $oldPath, $state['permalinks'], $record)
        ) {
          $warnings[] =
            'Redirect skipped because its old path belongs to an existing route: ' .
            $record['slug'];
        } else {
          try {
            $lookup = $conn->prepare(
              'SELECT target_url FROM redirects WHERE source_url = ? LIMIT 1',
            );
            $lookup->execute([$oldPath]);
            $existing = $lookup->fetchColumn();
            $browserTarget = rtrim($basePath, '/') . $destination;
            if ($existing === false) {
              $conflict = voncms_store_permalink_redirect($conn, [
                'source' => $oldPath,
                'target' => $browserTarget,
                'targetSource' => $destination,
              ]);
              if ($conflict !== null) {
                $warnings[] = 'Redirect conflict left unchanged: ' . $record['slug'];
              }
            } elseif ($existing !== $browserTarget) {
              $warnings[] = 'Existing redirect left unchanged: ' . $record['slug'];
            }
          } catch (Throwable $error) {
            throw new RuntimeException(
              'Unable to save imported redirects. Resume after checking database availability.',
              0,
              $error,
            );
          }
        }
      }
    }
    $state['links_offset'] = $index + 1;
  }
  unset($GLOBALS['voncms_wp_import_current_url'], $GLOBALS['voncms_wp_import_link_map']);
  return $state['links_offset'] >= count($records);
}
