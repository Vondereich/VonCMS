<?php
/**
 * VonCMS - WordPress Import Image Helpers
 * Safe remote image downloads, local copies, Media Library rows and rollback for wp_import.php.
 * Remote hosts are resolved to public addresses and pinned before every request.
 */

if (!defined('VONCMS_WP_IMPORT_CONTEXT')) {
  http_response_code(403);
  exit('Forbidden');
}

require_once __DIR__ . '/wp_content_helper.php';

const VONCMS_WP_IMPORT_MAX_IMAGE_BYTES = 10 * 1024 * 1024;

/**
 * @param string $url
 * @param array<int, string> $sourceBaseUrls
 * @return string
 */
function absolutize_import_media_url($url, $sourceBaseUrls)
{
  $normalized = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  if ($normalized === '' || preg_match('/^(?:data:|mailto:|tel:|javascript:)/i', $normalized)) {
    return '';
  }

  if (preg_match('~^https?://~i', $normalized)) {
    return $normalized;
  }

  $origin = get_primary_source_origin($sourceBaseUrls);
  if ($origin === '') {
    return '';
  }

  if (strpos($normalized, '//') === 0) {
    $scheme = parse_url($origin, PHP_URL_SCHEME) ?: 'https';
    return $scheme . ':' . $normalized;
  }

  if (strpos($normalized, '/') === 0) {
    return rtrim($origin, '/') . $normalized;
  }

  if (preg_match('~^(?:\.?/)?(?:wp-content/|uploads/)~i', $normalized)) {
    return rtrim($origin, '/') . '/' . ltrim($normalized, './');
  }

  return '';
}

/**
 * @param string $absoluteUrl
 * @param array<int, string> $sourceBaseUrls
 * @param string $targetSiteUrl
 * @return bool
 */
function should_rehost_import_image($absoluteUrl, $sourceBaseUrls, $targetSiteUrl)
{
  if ($absoluteUrl === '' || !preg_match('~^https?://~i', $absoluteUrl)) {
    return false;
  }

  $normalizedTarget = normalize_import_url($targetSiteUrl);
  if ($normalizedTarget !== '' && stripos($absoluteUrl, $normalizedTarget) === 0) {
    return false;
  }

  foreach ($sourceBaseUrls as $sourceBaseUrl) {
    if ($sourceBaseUrl !== '' && stripos($absoluteUrl, $sourceBaseUrl) === 0) {
      return true;
    }
  }

  $path = (string) (parse_url($absoluteUrl, PHP_URL_PATH) ?? '');
  return stripos($path, '/wp-content/uploads/') !== false;
}

/**
 * @param string $targetSiteUrl
 * @return array{absolute_dir: string, relative_dir: string, url_prefix: string}|null
 */
function get_import_upload_context($targetSiteUrl)
{
  /** @var array<string, array{absolute_dir: string, relative_dir: string, url_prefix: string}> $contexts */
  static $contexts = [];

  $cacheKey = $targetSiteUrl !== '' ? $targetSiteUrl : '_default';
  if (isset($contexts[$cacheKey])) {
    return $contexts[$cacheKey];
  }

  $year = date('Y');
  $month = date('m');
  $baseUploadDir = __DIR__ . '/../../uploads/';
  $absoluteDir = $baseUploadDir . $year . '/' . $month . '/';

  if (!is_dir($absoluteDir) && !mkdir($absoluteDir, 0755, true) && !is_dir($absoluteDir)) {
    debug_log('Media localizer could not create upload directory: ' . $absoluteDir);
    return null;
  }

  $path = trim((string) (parse_url($targetSiteUrl, PHP_URL_PATH) ?? ''), '/');
  $basePath = $path !== '' ? '/' . $path : '';

  $contexts[$cacheKey] = [
    'absolute_dir' => $absoluteDir,
    'relative_dir' => $year . '/' . $month . '/',
    'url_prefix' => $basePath . '/uploads/' . $year . '/' . $month . '/',
  ];

  return $contexts[$cacheKey];
}

/**
 * @param PDO $conn
 * @return bool
 */
function import_media_table_exists($conn)
{
  /** @var bool $checked */
  static $checked = false;

  /** @var bool $exists */
  static $exists = false;

  if ($checked) {
    return $exists;
  }

  try {
    $stmt = $conn->query("SHOW TABLES LIKE 'media'");
    $exists = $stmt && $stmt->rowCount() > 0;
  } catch (Throwable $e) {
    $exists = false;
  }

  $checked = true;
  return $exists;
}

/**
 * @param PDO $conn
 * @param string $relativePath
 * @param string $mimeType
 * @param int|float $size
 * @param int $uploadedBy
 * @param string $filename
 * @return void
 */
function register_imported_media($conn, $relativePath, $mimeType, $size, $uploadedBy, $filename)
{
  if (!$conn || !$uploadedBy || !import_media_table_exists($conn)) {
    return;
  }

  try {
    $storedPath = 'uploads/' . ltrim(str_replace('\\', '/', $relativePath), '/');
    $existing = $conn->prepare('SELECT id FROM media WHERE filepath = ? LIMIT 1');
    $existing->execute([$storedPath]);
    if (DataBoundary::row($existing->fetch(PDO::FETCH_ASSOC))) {
      return;
    }

    $stmt = $conn->prepare(
      'INSERT INTO media (filename, filepath, filetype, filesize, uploaded_by) VALUES (?, ?, ?, ?, ?)',
    );
    $stmt->execute([$filename, $storedPath, $mimeType, (int) $size, $uploadedBy]);
  } catch (Throwable $e) {
    debug_log('Media register skipped: ' . $e->getMessage());
  }
}

/**
 * Read a WordPress attachment's alt text and caption as Media Library plain text.
 *
 * @return array{alt_text: string, caption: string}
 */
function voncms_wp_attachment_text(SimpleXMLElement $item, ?SimpleXMLElement $wp): array
{
  $alt = '';
  if ($wp !== null) {
    foreach ($wp->postmeta as $meta) {
      if ((string) $meta->meta_key === '_wp_attachment_image_alt') {
        $alt = (string) $meta->meta_value;
        break;
      }
    }
  }
  $caption = '';
  foreach ($item->getNamespaces(true) as $namespace) {
    if (preg_match('~^https?://wordpress\.org/export/1\.[012]/excerpt/$~', $namespace)) {
      $caption = (string) $item->children($namespace)->encoded;
      break;
    }
  }
  // The same limits as an edit in the Media Library.
  $plain = static fn(string $value, int $limit): string => mb_substr(
    trim(strip_tags(html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
    0,
    $limit,
  );
  return ['alt_text' => $plain($alt, 255), 'caption' => $plain($caption, 5000)];
}

/**
 * Fill only empty fields, so a repeated import never replaces text edited in VonCMS.
 *
 * @param array{alt_text: string, caption: string} $text
 */
function save_imported_media_text(PDO $conn, string $localUrl, array $text): void
{
  $position = strrpos($localUrl, '/uploads/');
  if ($position === false) {
    return;
  }
  $storedPath = substr($localUrl, $position + 1);
  foreach ($text as $field => $value) {
    if ($value === '') {
      continue;
    }
    try {
      // Column names come only from the fixed keys above.
      $stmt = $conn->prepare(
        "UPDATE media SET $field = ? WHERE filepath = ? AND ($field IS NULL OR $field = '')",
      );
      $stmt->execute([$value, $storedPath]);
    } catch (Throwable $e) {
      debug_log('Media text skipped: ' . $e->getMessage());
    }
  }
}

/**
 * @param string $sourceUrl
 * @param string $fallback
 * @return string
 */
function sanitize_import_media_name($sourceUrl, $fallback = 'wp-image')
{
  $path = (string) (parse_url($sourceUrl, PHP_URL_PATH) ?? '');
  $name = pathinfo($path, PATHINFO_FILENAME);
  $name = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $name) ?? '';

  if ($name === '') {
    $name = $fallback;
  }

  return substr($name, 0, 50);
}

/**
 * @param string $sourceUrl
 * @param string $mimeType
 * @return string
 */
function get_import_image_extension($sourceUrl, $mimeType)
{
  $allowedExtensions = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'ico'];
  $path = (string) (parse_url($sourceUrl, PHP_URL_PATH) ?? '');
  $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

  if (in_array($extension, $allowedExtensions, true)) {
    return $extension;
  }

  $mimeMap = [
    'image/jpeg' => 'jpg',
    'image/png' => 'png',
    'image/gif' => 'gif',
    'image/webp' => 'webp',
    'image/x-icon' => 'ico',
  ];

  return $mimeMap[$mimeType] ?? '';
}

/**
 * @param string $url
 * @return string
 */
function normalize_import_remote_fetch_url($url)
{
  $normalized = trim(html_entity_decode((string) $url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  if ($normalized === '') {
    return '';
  }

  $scheme = strtolower((string) (parse_url($normalized, PHP_URL_SCHEME) ?? ''));
  $host = (string) (parse_url($normalized, PHP_URL_HOST) ?? '');

  if ($scheme !== 'http' && $scheme !== 'https') {
    debug_log('Unsupported WordPress media redirect protocol: ' . $normalized);
    return '';
  }

  if ($host === '') {
    return '';
  }

  return $normalized;
}

/**
 * @param string $ip
 * @return bool
 */
function import_remote_ip_is_public($ip)
{
  $ip = trim((string) $ip);
  $ip = trim($ip, '[]');

  if ($ip === '') {
    return false;
  }

  $packedIp = @inet_pton($ip);
  if ($packedIp === false) {
    return false;
  }

  // HTTP media origins must be unicast, not multicast destinations.
  if (strlen($packedIp) === 4 && (ord($packedIp[0]) & 0xf0) === 0xe0) {
    return false;
  }
  if (strlen($packedIp) === 16) {
    // Inspect embedded IPv4 bytes, including hexadecimal mapped-address aliases.
    $prefix = substr($packedIp, 0, 12);
    if (
      $prefix === str_repeat("\0", 10) . "\xff\xff" ||
      $prefix === hex2bin('0064ff9b0000000000000000')
    ) {
      $embeddedIp = inet_ntop(substr($packedIp, 12));
      return is_string($embeddedIp) && import_remote_ip_is_public($embeddedIp);
    }
    // Local-use translation, deprecated tunnels and IPv4-compatible addresses
    // are not ordinary globally routable media origins.
    if (
      $prefix === str_repeat("\0", 12) ||
      (ord($packedIp[0]) & 0xe0) !== 0x20 ||
      (substr($packedIp, 0, 2) === hex2bin('3fff') && (ord($packedIp[2]) & 0xf0) === 0) ||
      substr($packedIp, 0, 6) === hex2bin('0064ff9b0001') ||
      substr($packedIp, 0, 2) === hex2bin('2002') ||
      substr($packedIp, 0, 4) === hex2bin('20010000')
    ) {
      return false;
    }
  }

  // PHP 8.2+ excludes shared, documentation and benchmark ranges as well as LANs.
  return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
}

/**
 * @param string $host
 * @return array<int, string>
 */
function import_remote_resolve_public_ips($host)
{
  $host = strtolower(trim((string) $host));
  $host = trim($host, '[]');
  $host = rtrim($host, '.');

  if (
    $host === '' ||
    $host === 'localhost' ||
    $host === 'localhost.localdomain' ||
    substr($host, -10) === '.localhost'
  ) {
    return [];
  }

  if (filter_var($host, FILTER_VALIDATE_IP)) {
    return import_remote_ip_is_public($host) ? [$host] : [];
  }

  $ips = [];

  if (function_exists('dns_get_record')) {
    $records = @dns_get_record($host, DNS_A + DNS_AAAA);
    if (is_array($records)) {
      foreach ($records as $record) {
        if (!empty($record['ip'])) {
          $ips[] = $record['ip'];
        }
        if (!empty($record['ipv6'])) {
          $ips[] = $record['ipv6'];
        }
      }
    }
  }

  $ipv4s = @gethostbynamel($host);
  if (is_array($ipv4s)) {
    $ips = array_merge($ips, $ipv4s);
  }

  if (empty($ips)) {
    $resolved = @gethostbyname($host);
    if ($resolved !== $host) {
      $ips[] = $resolved;
    }
  }

  $ips = array_values(array_unique($ips));
  if (empty($ips)) {
    debug_log('Remote import host did not resolve: ' . $host);
    return [];
  }

  $publicIps = [];
  foreach ($ips as $ip) {
    if (!import_remote_ip_is_public($ip)) {
      debug_log(
        'Blocked SSRF attempt: host resolved to private/reserved IP ' . $host . ' -> ' . $ip,
      );
      return [];
    }
    $publicIps[] = $ip;
  }

  return array_values(array_unique($publicIps));
}

/**
 * @param string $host
 * @return bool
 */
function import_remote_host_resolves_publicly($host)
{
  return !empty(import_remote_resolve_public_ips($host));
}

/**
 * @param string $url
 * @return string
 */
function validate_import_remote_fetch_url($url)
{
  $normalized = normalize_import_remote_fetch_url($url);
  if ($normalized === '') {
    return '';
  }

  $host = (string) (parse_url($normalized, PHP_URL_HOST) ?? '');
  if (!import_remote_host_resolves_publicly($host)) {
    debug_log('Blocked SSRF attempt: private/reserved URL ' . $normalized);
    return '';
  }

  return $normalized;
}

/**
 * @param string $location
 * @param string $currentUrl
 * @return string
 */
function resolve_import_remote_redirect_url($location, $currentUrl)
{
  $location = trim(html_entity_decode((string) $location, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
  if ($location === '') {
    return '';
  }

  if (preg_match('~^[a-z][a-z0-9+.-]*:~i', $location)) {
    return $location;
  }

  $parts = parse_url($currentUrl);
  if (empty($parts['scheme']) || empty($parts['host'])) {
    return '';
  }

  $scheme = strtolower((string) $parts['scheme']);
  if (strpos($location, '//') === 0) {
    return $scheme . ':' . $location;
  }

  $origin = $scheme . '://' . $parts['host'];
  if (!empty($parts['port'])) {
    $origin .= ':' . $parts['port'];
  }

  if (strpos($location, '/') === 0) {
    return $origin . $location;
  }

  $path = (string) ($parts['path'] ?? '/');
  $basePath = preg_replace('~/[^/]*$~', '/', $path);
  if ($basePath === null || $basePath === '') {
    $basePath = '/';
  }

  return $origin . $basePath . $location;
}

/**
 * @param int $httpCode
 * @return bool
 */
function import_remote_http_code_is_redirect($httpCode)
{
  return in_array((int) $httpCode, [301, 302, 303, 307, 308], true);
}

/**
 * @param string $url
 * @param string $tempPath
 * @return array{transport_failed?: bool, success?: bool, error?: string, http_code?: int, redirect?: bool, location?: string}
 */
function fetch_import_image_hop_with_curl($url, $tempPath)
{
  $handle = @fopen($tempPath, 'wb');
  if (!$handle) {
    return ['transport_failed' => true, 'error' => 'Unable to open temp media file'];
  }

  $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
  $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));
  $port = (int) (parse_url($url, PHP_URL_PORT) ?: ($scheme === 'https' ? 443 : 80));
  $publicIps = import_remote_resolve_public_ips($host);
  if ($host === '' || empty($publicIps)) {
    fclose($handle);
    return ['transport_failed' => true, 'error' => 'Remote host did not resolve publicly'];
  }

  $ch = curl_init($url);
  if ($ch === false) {
    fclose($handle);
    return ['transport_failed' => true, 'error' => 'Unable to initialize cURL'];
  }

  $httpCode = 0;
  $redirectLocation = '';
  $currentStatus = 0;
  $downloadedBytes = 0;

  $options = [
    CURLOPT_CONNECTTIMEOUT => 10,
    CURLOPT_TIMEOUT => 30,
    CURLOPT_USERAGENT => 'VonCMS WP Importer/1.25.2',
    CURLOPT_FAILONERROR => false,
    CURLOPT_HEADER => false,
    CURLOPT_FOLLOWLOCATION => false,
    /**
     * @param CurlHandle|resource $curlHandle
     * @param string $headerLine
     * @return int
     */
    CURLOPT_HEADERFUNCTION => function ($curlHandle, $headerLine) use (
      &$redirectLocation,
      &$currentStatus,
    ) {
      $trimmed = trim($headerLine);
      if (preg_match('~^HTTP/\S+\s+(\d{3})~i', $trimmed, $matches)) {
        $currentStatus = (int) $matches[1];
        $redirectLocation = '';
      } elseif (stripos($trimmed, 'Location:') === 0) {
        $redirectLocation = trim(substr($trimmed, 9));
      }

      return strlen($headerLine);
    },
    /**
     * @param CurlHandle|resource $curlHandle
     * @param string $data
     * @return int
     */
    CURLOPT_WRITEFUNCTION => function ($curlHandle, $data) use (
      $handle,
      &$currentStatus,
      &$downloadedBytes,
    ) {
      if ($currentStatus >= 300 && $currentStatus < 400) {
        return strlen($data);
      }

      $chunkLength = strlen($data);
      if ($downloadedBytes + $chunkLength > VONCMS_WP_IMPORT_MAX_IMAGE_BYTES) {
        return 0;
      }

      $written = fwrite($handle, $data);
      if ($written !== false) {
        $downloadedBytes += $written;
      }
      return $written === false ? 0 : $written;
    },
  ];

  if (defined('CURLOPT_RESOLVE')) {
    $options[CURLOPT_RESOLVE] = [$host . ':' . $port . ':' . $publicIps[0]];
  }

  if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTP') && defined('CURLPROTO_HTTPS')) {
    $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
  }

  if (
    defined('CURLOPT_REDIR_PROTOCOLS') &&
    defined('CURLPROTO_HTTP') &&
    defined('CURLPROTO_HTTPS')
  ) {
    $options[CURLOPT_REDIR_PROTOCOLS] = CURLPROTO_HTTP | CURLPROTO_HTTPS;
  }

  curl_setopt_array($ch, $options);

  $exec = curl_exec($ch);
  $httpCode = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
  $redirectInfo = defined('CURLINFO_REDIRECT_URL') ? curl_getinfo($ch, CURLINFO_REDIRECT_URL) : '';
  if ($redirectLocation === '' && is_string($redirectInfo)) {
    $redirectLocation = $redirectInfo;
  }
  $curlError = curl_error($ch);

  $ch = null;
  fclose($handle);

  if ($exec !== false && $httpCode >= 200 && $httpCode < 300) {
    return ['success' => true, 'http_code' => $httpCode];
  }

  if ($exec !== false && import_remote_http_code_is_redirect($httpCode)) {
    return ['redirect' => true, 'location' => $redirectLocation, 'http_code' => $httpCode];
  }

  return [
    'success' => false,
    'http_code' => $httpCode,
    'error' => $curlError !== '' ? $curlError : 'HTTP ' . $httpCode,
  ];
}

/**
 * @param string $url
 * @param string $tempPath
 * @return bool
 */
function fetch_import_image_url_with_redirect_validation($url, $tempPath)
{
  $currentUrl = validate_import_remote_fetch_url($url);
  if ($currentUrl === '') {
    return false;
  }

  if (!function_exists('curl_init')) {
    debug_log('WordPress media import skipped: cURL is required for DNS-pinned remote fetch.');
    return false;
  }

  $maxRedirects = 5;

  for ($redirects = 0; $redirects <= $maxRedirects; $redirects++) {
    $hop = fetch_import_image_hop_with_curl($currentUrl, $tempPath);

    if (!empty($hop['success'])) {
      return true;
    }

    if (!empty($hop['redirect'])) {
      if ($redirects >= $maxRedirects) {
        debug_log('Maximum WordPress media redirect depth exceeded for: ' . $url);
        return false;
      }

      $nextUrl = resolve_import_remote_redirect_url($hop['location'] ?? '', $currentUrl);
      $currentUrl = validate_import_remote_fetch_url($nextUrl);
      if ($currentUrl === '') {
        return false;
      }

      @file_put_contents($tempPath, '');
      continue;
    }

    debug_log(
      'Media download failed for ' . $currentUrl . ': ' . ($hop['error'] ?? 'unknown error'),
    );
    return false;
  }

  debug_log('Maximum WordPress media redirect depth exceeded for: ' . $url);
  return false;
}

/**
 * @param string $url
 * @return string|null
 */
function fetch_remote_import_image_to_temp($url)
{
  $safeUrl = validate_import_remote_fetch_url($url);
  if ($safeUrl === '') {
    return null;
  }

  $tempPath = tempnam(sys_get_temp_dir(), 'vonwp_');
  if ($tempPath === false) {
    return null;
  }

  if (!fetch_import_image_url_with_redirect_validation($safeUrl, $tempPath)) {
    @unlink($tempPath);
    return null;
  }

  return $tempPath;
}

/**
 * Find an image in a wp-content/uploads folder that the owner copied into this installation, so
 * images survive after the old site goes offline. Only addresses of the exported site count:
 * another WordPress site can use the same folder and file name for a different picture.
 *
 * @param array<int, string> $siteUrls
 */
function find_copied_import_image(string $absoluteUrl, array $siteUrls): ?string
{
  $hostName = static fn(string $url): string => (string) preg_replace(
    '/^www\./',
    '',
    strtolower((string) parse_url($url, PHP_URL_HOST)),
  );
  $host = $hostName($absoluteUrl);
  if ($host === '' || !in_array($host, array_map($hostName, $siteUrls), true)) {
    return null;
  }
  $path = rawurldecode((string) parse_url($absoluteUrl, PHP_URL_PATH));
  $marker = '/wp-content/uploads/';
  $position = stripos($path, $marker);
  $folder = realpath(__DIR__ . '/../../wp-content/uploads');
  if ($position === false || $folder === false || str_contains($path, "\0")) {
    return null;
  }
  $file = realpath($folder . '/' . substr($path, $position + strlen($marker)));
  if (
    $file === false ||
    !str_starts_with($file, $folder . DIRECTORY_SEPARATOR) ||
    !is_file($file) ||
    filesize($file) > VONCMS_WP_IMPORT_MAX_IMAGE_BYTES
  ) {
    return null;
  }
  return $file;
}

/**
 * Find the copy an earlier import made of this address, also in another month's folder.
 *
 * @return array{path: string, stored: string, mime: string}|null
 */
function find_earlier_import_copy(string $fileStem, string $absoluteUrl): ?array
{
  /** @var list<string>|null $folders */
  static $folders = null;
  $uploads = __DIR__ . '/../../uploads/';
  $folders ??= glob($uploads . '[0-9][0-9][0-9][0-9]/[0-9][0-9]', GLOB_ONLYDIR) ?: [];
  $known = get_import_image_extension($absoluteUrl, '');
  $extensions = $known !== '' ? [$known] : ['jpg', 'png', 'gif', 'webp'];
  foreach (array_reverse($folders) as $folder) {
    foreach ($extensions as $extension) {
      $path = $folder . '/' . $fileStem . '.' . $extension;
      $image = is_file($path) ? @getimagesize($path) : false;
      if ($image !== false) {
        return [
          'path' => $path,
          'stored' => substr($folder, strlen($uploads)) . '/' . basename($path),
          'mime' => $image['mime'],
        ];
      }
    }
  }
  return null;
}

/**
 * @param string $url
 * @param array<int, string> $sourceBaseUrls
 * @param string $targetSiteUrl
 * @param PDO $conn
 * @param int $uploadedBy
 * @param array<string, true> $missing Addresses of old uploads that could not be copied
 * @return string|null
 */
function rehost_import_image_url(
  $url,
  $sourceBaseUrls,
  $targetSiteUrl,
  $conn,
  $uploadedBy,
  array &$missing = [],
) {
  /** @var array<string, array{url: string, physical_path: string}> $cache */
  static $cache = [];

  $absoluteUrl = absolutize_import_media_url($url, $sourceBaseUrls);
  $copiedImage = find_copied_import_image($absoluteUrl, [...$sourceBaseUrls, $targetSiteUrl]);
  if (
    $copiedImage === null &&
    !should_rehost_import_image($absoluteUrl, $sourceBaseUrls, $targetSiteUrl)
  ) {
    // An old upload on this same domain has no other server to be copied from.
    $path = (string) (parse_url($absoluteUrl, PHP_URL_PATH) ?? '');
    if (stripos($path, '/wp-content/uploads/') !== false) {
      $missing[$absoluteUrl] = true;
    }
    return null;
  }

  if (isset($cache[$absoluteUrl])) {
    // An earlier item in this batch may have rolled back and deleted this image.
    if (is_file($cache[$absoluteUrl]['physical_path'])) {
      return $cache[$absoluteUrl]['url'];
    }
    unset($cache[$absoluteUrl]);
  }

  // Missing until a copy is in place, whichever step below fails.
  $missing[$absoluteUrl] = true;
  $uploadContext = get_import_upload_context($targetSiteUrl);
  if (!$uploadContext) {
    return null;
  }

  $fileStem =
    sanitize_import_media_name($absoluteUrl) . '_' . substr(hash('sha256', $absoluteUrl), 0, 16);
  $earlier = find_earlier_import_copy($fileStem, $absoluteUrl);
  if ($earlier !== null) {
    register_imported_media(
      $conn,
      $earlier['stored'],
      $earlier['mime'],
      (int) filesize($earlier['path']),
      $uploadedBy,
      basename($earlier['path']),
    );
    $basePath = substr($uploadContext['url_prefix'], 0, -strlen($uploadContext['relative_dir']));
    $localUrl = $basePath . $earlier['stored'];
    $cache[$absoluteUrl] = ['url' => $localUrl, 'physical_path' => $earlier['path']];
    unset($missing[$absoluteUrl]);
    return $localUrl;
  }

  $tempPath = null;
  if ($copiedImage !== null) {
    $tempPath = tempnam(sys_get_temp_dir(), 'vonwp_') ?: null;
    if ($tempPath !== null && !@copy($copiedImage, $tempPath)) {
      @unlink($tempPath);
      $tempPath = null;
    }
  }
  $tempPath ??= fetch_remote_import_image_to_temp($absoluteUrl);
  if ($tempPath === null) {
    return null;
  }

  $size = @filesize($tempPath);
  if ($size === false || $size <= 0 || $size > VONCMS_WP_IMPORT_MAX_IMAGE_BYTES) {
    debug_log('Media localizer skipped unsupported file size for: ' . $absoluteUrl);
    @unlink($tempPath);
    return null;
  }

  $imageInfo = @getimagesize($tempPath);
  $mimeType = is_array($imageInfo) ? $imageInfo['mime'] : '';
  $allowedMimes = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

  if (!in_array($mimeType, $allowedMimes, true)) {
    debug_log('Media localizer skipped unsupported mime type for: ' . $absoluteUrl);
    @unlink($tempPath);
    return null;
  }

  $extension = get_import_image_extension($absoluteUrl, $mimeType);
  if ($extension === '') {
    @unlink($tempPath);
    return null;
  }

  $filename = $fileStem . '.' . $extension;
  $targetPath = $uploadContext['absolute_dir'] . $filename;

  if (is_file($targetPath)) {
    @unlink($tempPath);
    $relativePath = $uploadContext['relative_dir'] . $filename;
    register_imported_media($conn, $relativePath, $mimeType, $size, $uploadedBy, $filename);
    $localUrl = $uploadContext['url_prefix'] . $filename;
    $cache[$absoluteUrl] = ['url' => $localUrl, 'physical_path' => $targetPath];
    unset($missing[$absoluteUrl]);
    return $localUrl;
  }

  if (!@rename($tempPath, $targetPath)) {
    if (!@copy($tempPath, $targetPath)) {
      if (is_file($targetPath)) {
        // A half-written file must never be reused as an earlier copy.
        @unlink($targetPath);
        @unlink(__DIR__ . '/../../data/storage_usage.json');
      }
      debug_log('Media localizer failed to move downloaded image for: ' . $absoluteUrl);
      @unlink($tempPath);
      return null;
    }
    @unlink($tempPath);
  }

  // Attachment-only batches also change disk usage, even when no article is inserted.
  @unlink(__DIR__ . '/../../data/storage_usage.json');

  // Ensure uploaded media is world-readable (Apache needs 0644, not 0600 from restrictive umask)
  @chmod($targetPath, 0644);

  $relativePath = $uploadContext['relative_dir'] . $filename;
  register_imported_media($conn, $relativePath, $mimeType, $size, $uploadedBy, $filename);

  if (!is_array($GLOBALS['voncms_wp_import_created_media'] ?? null)) {
    $GLOBALS['voncms_wp_import_created_media'] = [];
  }
  $GLOBALS['voncms_wp_import_created_media'][] = [
    'physical_path' => $targetPath,
    'stored_path' => 'uploads/' . ltrim(str_replace('\\', '/', $relativePath), '/'),
  ];

  $localUrl = $uploadContext['url_prefix'] . $filename;
  $cache[$absoluteUrl] = ['url' => $localUrl, 'physical_path' => $targetPath];
  unset($missing[$absoluteUrl]);

  return $localUrl;
}

/**
 * @param DOMNode $node
 * @return string
 */
function get_dom_inner_html($node)
{
  $document = $node->ownerDocument;
  if (!($document instanceof DOMDocument)) {
    throw new RuntimeException('Imported HTML has no owner document.');
  }
  $html = '';
  foreach ($node->childNodes as $childNode) {
    $html .= $document->saveHTML($childNode);
  }

  return $html;
}

/**
 * @param string $html
 * @param array<int, string> $sourceBaseUrls
 * @param string $targetSiteUrl
 * @param PDO $conn
 * @param int $uploadedBy
 * @param array<string, true> $missing Addresses of old uploads that could not be copied
 * @return array{html: string, localized: int}
 */
function localize_imported_media_references(
  $html,
  $sourceBaseUrls,
  $targetSiteUrl,
  $conn,
  $uploadedBy,
  array &$missing = [],
) {
  $html = (string) $html;
  if ($html === '' || !class_exists('DOMDocument')) {
    return ['html' => $html, 'localized' => 0];
  }

  $dom = new DOMDocument('1.0', 'UTF-8');
  $wrapperId = 'voncms-import-root';
  $markup =
    '<!DOCTYPE html><html><body><div id="' . $wrapperId . '">' . $html . '</div></body></html>';

  if (
    !@$dom->loadHTML(
      '<?xml encoding="UTF-8" ?>' . $markup,
      LIBXML_HTML_NODEFDTD | LIBXML_HTML_NOIMPLIED,
    )
  ) {
    libxml_clear_errors();
    return ['html' => $html, 'localized' => 0];
  }

  $root = null;
  foreach ($dom->getElementsByTagName('div') as $div) {
    if (!($div instanceof DOMElement)) {
      continue;
    }

    if ($div->getAttribute('id') === $wrapperId) {
      $root = $div;
      break;
    }
  }

  if (!$root) {
    libxml_clear_errors();
    return ['html' => $html, 'localized' => 0];
  }

  $localized = 0;

  /** @var array<string, string> $replacements */
  $replacements = [];

  foreach ($root->getElementsByTagName('img') as $img) {
    if (!($img instanceof DOMElement)) {
      continue;
    }

    // Lazy loading keeps the real picture in data-src and a placeholder in src.
    $candidates = [];
    foreach (['data-src', 'data-lazy-src', 'src'] as $attr) {
      $address = absolutize_import_media_url($img->getAttribute($attr), $sourceBaseUrls);
      if ($address !== '') {
        $candidates[$address] = $img->getAttribute($attr);
      }
    }
    if ($candidates === []) {
      continue;
    }

    $localUrl = null;
    $failed = [];
    $sourceValue = '';
    foreach ($candidates as $sourceValue) {
      $localUrl = rehost_import_image_url(
        $sourceValue,
        $sourceBaseUrls,
        $targetSiteUrl,
        $conn,
        $uploadedBy,
        $failed,
      );
      if ($localUrl !== null) {
        break;
      }
    }
    // One picture is one missing file, named by its best address.
    $missing += array_slice($failed, 0, 1, true);
    if ($localUrl === null) {
      if (absolutize_import_media_url($img->getAttribute('src'), $sourceBaseUrls) === '') {
        $img->setAttribute('src', (string) array_key_first($candidates));
      }
      continue;
    }

    $absoluteSource = absolutize_import_media_url($sourceValue, $sourceBaseUrls);
    if ($absoluteSource !== '') {
      $replacements[$absoluteSource] = $localUrl;
    }

    foreach (['src', 'data-src', 'data-lazy-src'] as $attr) {
      if ($img->hasAttribute($attr)) {
        $img->setAttribute($attr, $localUrl);
      }
    }

    foreach (['srcset', 'data-srcset', 'data-lazy-srcset', 'sizes'] as $attr) {
      if ($img->hasAttribute($attr)) {
        $img->removeAttribute($attr);
      }
    }

    $localized++;
  }

  foreach ($root->getElementsByTagName('a') as $anchor) {
    if (!($anchor instanceof DOMElement)) {
      continue;
    }

    $href = $anchor->getAttribute('href');
    $absoluteHref = absolutize_import_media_url($href, $sourceBaseUrls);
    if ($absoluteHref !== '' && isset($replacements[$absoluteHref])) {
      $anchor->setAttribute('href', $replacements[$absoluteHref]);
    }
  }

  $updatedHtml = get_dom_inner_html($root);
  libxml_clear_errors();

  return ['html' => $updatedHtml, 'localized' => $localized];
}

/**
 * @param array<string, true> $missing
 */
function describe_missing_import_images(array $missing, string $title): string
{
  $count = count($missing);
  $names = array_map(
    // A name with broken bytes would make the whole JSON response fail.
    static fn(string $url): string => mb_substr(
      mb_scrub(rawurldecode(basename((string) parse_url($url, PHP_URL_PATH))), 'UTF-8'),
      0,
      80,
    ),
    array_slice(array_keys($missing), 0, 3),
  );
  return "Could not copy $count " .
    ($count === 1 ? 'image' : 'images') .
    " of '$title' from the old site: " .
    implode(', ', $names) .
    ($count > 3 ? ' and more' : '') .
    '. Add ' .
    ($count === 1 ? 'it' : 'them') .
    ' to the article again.';
}

function rollback_imported_media_since(PDO $conn, int $checkpoint): void
{
  $createdMedia = $GLOBALS['voncms_wp_import_created_media'] ?? [];
  if (!is_array($createdMedia) || $checkpoint < 0 || $checkpoint >= count($createdMedia)) {
    return;
  }

  $rollbackItems = array_slice($createdMedia, $checkpoint);
  foreach (array_reverse($rollbackItems) as $item) {
    if (!is_array($item)) {
      throw new RuntimeException('Invalid import media rollback record.');
    }
    $physicalPath = is_string($item['physical_path'] ?? null) ? $item['physical_path'] : '';
    $storedPath = is_string($item['stored_path'] ?? null) ? $item['stored_path'] : '';
    if ($physicalPath !== '' && @unlink($physicalPath)) {
      @unlink(__DIR__ . '/../../data/storage_usage.json');
    }
    if ($storedPath !== '' && import_media_table_exists($conn)) {
      try {
        $deleteStmt = $conn->prepare('DELETE FROM media WHERE filepath = ?');
        $deleteStmt->execute([$storedPath]);
      } catch (Throwable $error) {
        debug_log('Media rollback row cleanup skipped: ' . $error->getMessage());
      }
    }
  }

  $GLOBALS['voncms_wp_import_created_media'] = array_slice($createdMedia, 0, $checkpoint);
}
