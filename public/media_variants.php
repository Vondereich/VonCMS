<?php
/**
 * VonCMS - Responsive Media Helpers
 */

$mediaVariantsPath = realpath(__FILE__);
$requestedScriptPath = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($mediaVariantsPath !== false && $requestedScriptPath === $mediaVariantsPath) {
  http_response_code(403);
  exit('Forbidden');
}
unset($mediaVariantsPath, $requestedScriptPath);

function voncms_get_responsive_widths(int $maxWidth = 1920): array
{
  $maxWidth = max(1, $maxWidth);
  $candidates = [480, 768, 960, 1920];
  $widths = [];

  foreach ($candidates as $candidate) {
    if ($candidate < $maxWidth) {
      $widths[] = $candidate;
    }
  }

  $widths[] = $maxWidth;
  $widths = array_values(array_unique(array_map('intval', $widths)));
  sort($widths, SORT_NUMERIC);

  return $widths;
}

function voncms_build_responsive_variant_relative_path(string $relativePath, int $width): string
{
  $pathInfo = pathinfo($relativePath);
  $dirname = ($pathInfo['dirname'] ?? '.') !== '.' ? rtrim($pathInfo['dirname'], '/\\') . '/' : '';

  return $dirname . $pathInfo['filename'] . '_' . $width . 'w.' . $pathInfo['extension'];
}

function voncms_build_responsive_variant_url(string $imageUrl, int $width): string
{
  $imageUrl = trim($imageUrl);
  if ($imageUrl === '') {
    return '';
  }

  if (preg_match('~^https?://~i', $imageUrl)) {
    $parts = parse_url($imageUrl);
    if (!$parts || empty($parts['path'])) {
      return ResponseHelper::scrubUrl($imageUrl);
    }

    $pathInfo = pathinfo($parts['path']);
    $dirname =
      ($pathInfo['dirname'] ?? '.') !== '.' ? rtrim($pathInfo['dirname'], '/\\') . '/' : '';
    $variantPath = $dirname . $pathInfo['filename'] . '_' . $width . 'w.' . $pathInfo['extension'];

    $rebuilt = ($parts['scheme'] ?? 'https') . '://' . ($parts['host'] ?? '');
    if (!empty($parts['port'])) {
      $rebuilt .= ':' . $parts['port'];
    }
    $rebuilt .= $variantPath;
    if (!empty($parts['query'])) {
      $rebuilt .= '?' . $parts['query'];
    }
    if (!empty($parts['fragment'])) {
      $rebuilt .= '#' . $parts['fragment'];
    }

    return ResponseHelper::scrubUrl($rebuilt);
  }

  $pathPart = $imageUrl;
  $query = '';
  $fragment = '';

  $fragmentPos = strpos($pathPart, '#');
  if ($fragmentPos !== false) {
    $fragment = substr($pathPart, $fragmentPos);
    $pathPart = substr($pathPart, 0, $fragmentPos);
  }

  $queryPos = strpos($pathPart, '?');
  if ($queryPos !== false) {
    $query = substr($pathPart, $queryPos);
    $pathPart = substr($pathPart, 0, $queryPos);
  }

  $pathInfo = pathinfo($pathPart);
  $dirname = ($pathInfo['dirname'] ?? '.') !== '.' ? rtrim($pathInfo['dirname'], '/\\') . '/' : '';
  $variantPath = $dirname . $pathInfo['filename'] . '_' . $width . 'w.' . $pathInfo['extension'];

  return ResponseHelper::scrubUrl($variantPath . $query . $fragment);
}

function voncms_resolve_upload_relative_path(?string $imagePath): ?string
{
  $imagePath = trim((string) $imagePath);
  if ($imagePath === '' || preg_match('~^data:~i', $imagePath)) {
    return null;
  }

  $parsedPath = parse_url($imagePath, PHP_URL_PATH);
  if (!is_string($parsedPath)) {
    return null;
  }
  $pathPart = $parsedPath;

  $pathPart = str_replace('\\', '/', $pathPart);

  $uploadsPos = stripos($pathPart, '/uploads/');
  if ($uploadsPos !== false) {
    $pathPart = substr($pathPart, $uploadsPos + 9);
  } elseif (strpos($pathPart, 'uploads/') === 0) {
    $pathPart = substr($pathPart, 8);
  } else {
    return null;
  }

  $relativePath = ltrim($pathPart, '/');
  return voncms_is_safe_upload_relative_path($relativePath) ? $relativePath : null;
}

/**
 * Uploads that stored text links to, in any file type, as written and as URL-decoded names.
 * @return list<string>
 */
function voncms_collect_upload_references(string $text): array
{
  $text = html_entity_decode(str_replace('\/', '/', $text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
  $paths = [];
  preg_match_all('/uploads\//i', $text, $starts, PREG_OFFSET_CAPTURE);
  foreach ($starts[0] as [, $start]) {
    $link = substr($text, $start, 1024);
    // A name may hold spaces and single quotes, so neither ends the link. The next address does,
    // or every srcset would add long texts that are no file names.
    $link = substr($link, 0, strcspn($link, "\t\r\n\v\f\"<>\\"));
    $link = preg_split('~\s(?:https?:/)?/~i', $link, 2)[0] ?? $link;
    // Unquoted CSS runs on, and a later number can look like an extension:
    // url(hero.jpg);opacity:0.55. Every possible ending counts, so no used file is missed.
    preg_match_all('/\.[a-z0-9]{2,5}(?![a-z0-9])/i', $link, $endings, PREG_OFFSET_CAPTURE);
    foreach ($endings[0] as [$ending, $offset]) {
      $relativePath = voncms_resolve_upload_relative_path(
        '/' . substr($link, 0, $offset + strlen($ending)),
      );
      if ($relativePath !== null) {
        $paths[$relativePath] = true;
        $paths[rawurldecode($relativePath)] = true;
      }
    }
  }
  return array_map('strval', array_keys($paths));
}

function voncms_is_safe_upload_relative_path(string $relativePath): bool
{
  $decodedPath = str_replace('\\', '/', rawurldecode(trim($relativePath)));
  return $decodedPath !== '' &&
    preg_match('/[\x00-\x1F\x7F]/', $decodedPath) !== 1 &&
    preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $decodedPath) !== 1;
}

function voncms_normalize_generated_media_variant_uploads_dir(?string $uploadsDir = null): string
{
  $uploadsDir = $uploadsDir !== null ? $uploadsDir : __DIR__ . '/uploads';
  $uploadsDir = rtrim(str_replace('\\', '/', $uploadsDir), '/');
  return $uploadsDir . '/';
}

function voncms_get_generated_media_variant_registry_path(?string $uploadsDir = null): string
{
  $normalizedUploadsDir = voncms_normalize_generated_media_variant_uploads_dir($uploadsDir);
  $publicDir = rtrim(str_replace('\\', '/', dirname(rtrim($normalizedUploadsDir, '/'))), '/');
  return $publicDir . '/data/generated_media_variants.php';
}

function voncms_get_generated_media_variant_registry_lock_path(?string $uploadsDir = null): string
{
  return dirname(voncms_get_generated_media_variant_registry_path($uploadsDir)) .
    '/generated_media_variants.lock';
}

/**
 * @return resource|false
 */
function voncms_acquire_generated_media_variant_registry_lock(
  ?string $uploadsDir = null,
  int $operation = LOCK_SH,
) {
  $lockPath = voncms_get_generated_media_variant_registry_lock_path($uploadsDir);
  $lockDir = dirname($lockPath);
  if (!is_dir($lockDir) && !@mkdir($lockDir, 0755, true) && !is_dir($lockDir)) {
    return false;
  }

  $handle = @fopen($lockPath, 'c+');
  if ($handle === false || !flock($handle, $operation)) {
    if (is_resource($handle)) {
      fclose($handle);
    }
    return false;
  }

  return $handle;
}

/**
 * @param resource|false $handle
 */
function voncms_release_generated_media_variant_registry_lock($handle): void
{
  if (is_resource($handle)) {
    flock($handle, LOCK_UN);
    fclose($handle);
  }
}

function voncms_normalize_generated_media_variant_relative_path(?string $path): ?string
{
  $relativePath = voncms_resolve_upload_relative_path($path);
  if ($relativePath !== null) {
    return ltrim(str_replace('\\', '/', $relativePath), '/');
  }

  $path = ltrim(str_replace('\\', '/', trim((string) $path)), '/');
  return $path !== '' && voncms_is_safe_upload_relative_path($path) ? $path : null;
}

function voncms_normalize_generated_media_variant_registry(array $registry): array
{
  $normalized = [
    'version' => 1,
    'sources' => [],
    'variants' => [],
  ];

  $sources = $registry['sources'] ?? [];
  if (!is_array($sources)) {
    return $normalized;
  }

  foreach ($sources as $sourcePath => $sourceEntry) {
    $normalizedSourcePath = voncms_normalize_generated_media_variant_relative_path(
      (string) $sourcePath,
    );
    if ($normalizedSourcePath === null) {
      continue;
    }

    $sourceEntry = is_array($sourceEntry) ? $sourceEntry : [];
    $variantEntries = $sourceEntry['variants'] ?? [];
    if (!is_array($variantEntries)) {
      $variantEntries = [];
    }

    $normalizedVariantEntries = [];
    foreach ($variantEntries as $variantPath => $variantEntry) {
      $candidateVariantPath = is_string($variantPath)
        ? $variantPath
        : (is_array($variantEntry)
          ? (string) ($variantEntry['path'] ?? '')
          : (string) $variantEntry);
      $normalizedVariantPath = voncms_normalize_generated_media_variant_relative_path(
        $candidateVariantPath,
      );
      if ($normalizedVariantPath === null) {
        continue;
      }

      $variantEntry = is_array($variantEntry) ? $variantEntry : [];
      $hash = strtolower(trim((string) ($variantEntry['hash'] ?? '')));
      $size = isset($variantEntry['size']) ? (int) $variantEntry['size'] : null;

      $normalizedVariantEntries[$normalizedVariantPath] = [
        'hash' => $hash,
        'size' => $size,
      ];
      $normalized['variants'][$normalizedVariantPath] = [
        'source' => $normalizedSourcePath,
        'hash' => $hash,
        'size' => $size,
      ];
    }

    $normalized['sources'][$normalizedSourcePath] = [
      'updatedAt' => trim((string) ($sourceEntry['updatedAt'] ?? '')),
      'variants' => $normalizedVariantEntries,
    ];
  }

  ksort($normalized['sources'], SORT_STRING);
  ksort($normalized['variants'], SORT_STRING);

  return $normalized;
}

/**
 * OPcache can hold an older record for some seconds, and saving that one loses newer entries.
 * Only for saves: each call uses up OPcache memory.
 */
function voncms_forget_compiled_generated_media_variant_registry(string $registryPath): void
{
  if (function_exists('opcache_invalidate')) {
    @opcache_invalidate($registryPath, true);
  }
}

function voncms_load_generated_media_variant_registry_file(string $registryPath): array
{
  $registry = [];
  if (is_file($registryPath)) {
    try {
      $loaded = @include $registryPath;
      if (is_array($loaded)) {
        $registry = $loaded;
      }
    } catch (Throwable $e) {
      error_log('Generated media variant registry read failed: ' . $e->getMessage());
    }
  }

  return voncms_normalize_generated_media_variant_registry($registry);
}

function voncms_load_generated_media_variant_registry(?string $uploadsDir = null): array
{
  $registryPath = voncms_get_generated_media_variant_registry_path($uploadsDir);
  if (
    isset($GLOBALS['voncms_generated_media_variant_registry_cache'][$registryPath]) &&
    is_array($GLOBALS['voncms_generated_media_variant_registry_cache'][$registryPath])
  ) {
    return $GLOBALS['voncms_generated_media_variant_registry_cache'][$registryPath];
  }

  $lockHandle = voncms_acquire_generated_media_variant_registry_lock($uploadsDir, LOCK_SH);
  if ($lockHandle === false) {
    return voncms_normalize_generated_media_variant_registry([]);
  }

  try {
    $normalized = voncms_load_generated_media_variant_registry_file($registryPath);
  } finally {
    voncms_release_generated_media_variant_registry_lock($lockHandle);
  }

  if (!isset($GLOBALS['voncms_generated_media_variant_registry_cache'])) {
    $GLOBALS['voncms_generated_media_variant_registry_cache'] = [];
  }
  $GLOBALS['voncms_generated_media_variant_registry_cache'][$registryPath] = $normalized;

  return $normalized;
}

/**
 * @param resource $handle
 */
function voncms_write_generated_media_variant_registry_bytes($handle, string $content): bool
{
  $length = strlen($content);
  $written = 0;
  while ($written < $length) {
    $result = fwrite($handle, substr($content, $written));
    if ($result === false || $result === 0) {
      return false;
    }
    $written += $result;
  }

  return $written === $length && fflush($handle);
}

function voncms_write_generated_media_variant_registry_unlocked(
  array $registry,
  ?string $uploadsDir = null,
): bool {
  $registryPath = voncms_get_generated_media_variant_registry_path($uploadsDir);
  $registryDir = dirname($registryPath);
  if (!is_dir($registryDir) && !@mkdir($registryDir, 0755, true) && !is_dir($registryDir)) {
    return false;
  }

  $normalized = voncms_normalize_generated_media_variant_registry($registry);
  $content = "<?php\nreturn " . var_export($normalized, true) . ";\n";

  try {
    $suffix = bin2hex(random_bytes(8));
  } catch (Throwable $e) {
    $suffix = str_replace('.', '', uniqid('', true));
  }

  $tempPath = $registryPath . '.tmp.' . $suffix;
  $handle = @fopen($tempPath, 'xb');
  if ($handle === false) {
    return false;
  }

  $writeOk = false;
  try {
    $writeOk = voncms_write_generated_media_variant_registry_bytes($handle, $content);
    if ($writeOk && function_exists('fsync')) {
      $writeOk = fsync($handle);
    }
  } finally {
    $closeOk = fclose($handle);
    $writeOk = $writeOk && $closeOk;
  }

  clearstatcache(true, $tempPath);
  if (!$writeOk || !is_file($tempPath) || filesize($tempPath) !== strlen($content)) {
    @unlink($tempPath);
    return false;
  }

  if (!@rename($tempPath, $registryPath)) {
    $targetHandle = @fopen($registryPath, 'c+b');
    if ($targetHandle === false) {
      @unlink($tempPath);
      return false;
    }

    $fallbackOk = false;
    try {
      $fallbackOk = ftruncate($targetHandle, 0);
      if ($fallbackOk) {
        rewind($targetHandle);
        $fallbackOk = voncms_write_generated_media_variant_registry_bytes($targetHandle, $content);
      }
      if ($fallbackOk && function_exists('fsync')) {
        $fallbackOk = fsync($targetHandle);
      }
    } finally {
      $closeOk = fclose($targetHandle);
      $fallbackOk = $fallbackOk && $closeOk;
      @unlink($tempPath);
    }

    clearstatcache(true, $registryPath);
    if (!$fallbackOk || !is_file($registryPath) || filesize($registryPath) !== strlen($content)) {
      return false;
    }
  }

  @chmod($registryPath, 0640);
  voncms_forget_compiled_generated_media_variant_registry($registryPath);
  if (!isset($GLOBALS['voncms_generated_media_variant_registry_cache'])) {
    $GLOBALS['voncms_generated_media_variant_registry_cache'] = [];
  }
  $GLOBALS['voncms_generated_media_variant_registry_cache'][$registryPath] = $normalized;

  return true;
}

function voncms_write_generated_media_variant_registry(
  array $registry,
  ?string $uploadsDir = null,
): bool {
  $lockHandle = voncms_acquire_generated_media_variant_registry_lock($uploadsDir, LOCK_EX);
  if ($lockHandle === false) {
    return false;
  }

  try {
    return voncms_write_generated_media_variant_registry_unlocked($registry, $uploadsDir);
  } finally {
    voncms_release_generated_media_variant_registry_lock($lockHandle);
  }
}

function voncms_build_generated_media_variant_registry_entry(string $absoluteVariantPath): ?array
{
  $absoluteVariantPath = str_replace('\\', '/', $absoluteVariantPath);
  if (!is_file($absoluteVariantPath)) {
    return null;
  }

  $hash = @sha1_file($absoluteVariantPath);
  if (!is_string($hash) || $hash === '') {
    return null;
  }

  return [
    'hash' => strtolower($hash),
    'size' => (int) filesize($absoluteVariantPath),
  ];
}

function voncms_record_generated_media_variants(
  string $sourcePath,
  array $variantPaths,
  ?string $uploadsDir = null,
): bool {
  return voncms_record_generated_media_variant_sets([$sourcePath => $variantPaths], $uploadsDir);
}

/**
 * Records the copies of several images with one save.
 *
 * @param array<string, array<array-key, string>> $sets Copies by original image
 */
function voncms_record_generated_media_variant_sets(array $sets, ?string $uploadsDir = null): bool
{
  $normalizedUploadsDir = voncms_normalize_generated_media_variant_uploads_dir($uploadsDir);
  $lockHandle = voncms_acquire_generated_media_variant_registry_lock(
    $normalizedUploadsDir,
    LOCK_EX,
  );
  if ($lockHandle === false) {
    return false;
  }

  try {
    $registryPath = voncms_get_generated_media_variant_registry_path($normalizedUploadsDir);
    voncms_forget_compiled_generated_media_variant_registry($registryPath);
    $registry = voncms_load_generated_media_variant_registry_file($registryPath);
    $changed = false;

    foreach ($sets as $sourcePath => $variantPaths) {
      $sourceRelativePath = voncms_normalize_generated_media_variant_relative_path(
        (string) $sourcePath,
      );
      if ($sourceRelativePath === null) {
        continue;
      }

      $sourceEntry = $registry['sources'][$sourceRelativePath] ?? ['variants' => []];
      $sourceVariants = is_array($sourceEntry['variants'] ?? null) ? $sourceEntry['variants'] : [];

      foreach (array_keys($sourceVariants) as $existingVariantRelativePath) {
        $variantEntry = $registry['variants'][$existingVariantRelativePath] ?? null;
        $absoluteVariantPath = $normalizedUploadsDir . $existingVariantRelativePath;
        $expectedHash = is_array($variantEntry)
          ? strtolower(trim((string) ($variantEntry['hash'] ?? '')))
          : '';
        $currentHash = is_file($absoluteVariantPath) ? @sha1_file($absoluteVariantPath) : false;
        if (
          $expectedHash === '' ||
          !is_string($currentHash) ||
          !hash_equals($expectedHash, strtolower($currentHash))
        ) {
          unset($sourceVariants[$existingVariantRelativePath]);
          unset($registry['variants'][$existingVariantRelativePath]);
        }
      }

      foreach ($variantPaths as $variantPath) {
        $variantRelativePath = voncms_normalize_generated_media_variant_relative_path(
          (string) $variantPath,
        );
        if ($variantRelativePath === null || $variantRelativePath === $sourceRelativePath) {
          continue;
        }

        $variantEntry = voncms_build_generated_media_variant_registry_entry(
          $normalizedUploadsDir . $variantRelativePath,
        );
        if ($variantEntry === null) {
          continue;
        }

        $previousSourcePath =
          (string) ($registry['variants'][$variantRelativePath]['source'] ?? '');
        if (
          $previousSourcePath !== '' &&
          $previousSourcePath !== $sourceRelativePath &&
          isset($registry['sources'][$previousSourcePath]['variants'][$variantRelativePath])
        ) {
          unset($registry['sources'][$previousSourcePath]['variants'][$variantRelativePath]);
          if (empty($registry['sources'][$previousSourcePath]['variants'])) {
            unset($registry['sources'][$previousSourcePath]);
          }
        }

        $sourceVariants[$variantRelativePath] = $variantEntry;
        $registry['variants'][$variantRelativePath] = [
          'source' => $sourceRelativePath,
          'hash' => $variantEntry['hash'],
          'size' => $variantEntry['size'],
        ];
      }

      if (empty($sourceVariants)) {
        continue;
      }

      ksort($sourceVariants, SORT_STRING);
      $registry['sources'][$sourceRelativePath] = [
        'updatedAt' => gmdate('c'),
        'variants' => $sourceVariants,
      ];
      $changed = true;
    }

    return $changed &&
      voncms_write_generated_media_variant_registry_unlocked($registry, $normalizedUploadsDir);
  } finally {
    voncms_release_generated_media_variant_registry_lock($lockHandle);
  }
}

function voncms_unregister_generated_media_variants_for_source(
  string $sourcePath,
  ?string $uploadsDir = null,
): bool {
  $sourceRelativePath = voncms_normalize_generated_media_variant_relative_path($sourcePath);
  if ($sourceRelativePath === null) {
    return false;
  }

  $normalizedUploadsDir = voncms_normalize_generated_media_variant_uploads_dir($uploadsDir);
  $lockHandle = voncms_acquire_generated_media_variant_registry_lock(
    $normalizedUploadsDir,
    LOCK_EX,
  );
  if ($lockHandle === false) {
    return false;
  }

  try {
    $registryPath = voncms_get_generated_media_variant_registry_path($normalizedUploadsDir);
    voncms_forget_compiled_generated_media_variant_registry($registryPath);
    $registry = voncms_load_generated_media_variant_registry_file($registryPath);
    $sourceEntry = $registry['sources'][$sourceRelativePath] ?? null;
    if (!is_array($sourceEntry)) {
      return true;
    }

    foreach (array_keys($sourceEntry['variants'] ?? []) as $variantRelativePath) {
      unset($registry['variants'][$variantRelativePath]);
    }
    unset($registry['sources'][$sourceRelativePath]);

    return voncms_write_generated_media_variant_registry_unlocked($registry, $normalizedUploadsDir);
  } finally {
    voncms_release_generated_media_variant_registry_lock($lockHandle);
  }
}

function voncms_unregister_generated_media_variant_paths(
  array $variantPaths,
  ?string $uploadsDir = null,
): bool {
  $normalizedUploadsDir = voncms_normalize_generated_media_variant_uploads_dir($uploadsDir);
  $lockHandle = voncms_acquire_generated_media_variant_registry_lock(
    $normalizedUploadsDir,
    LOCK_EX,
  );
  if ($lockHandle === false) {
    return false;
  }

  try {
    $registryPath = voncms_get_generated_media_variant_registry_path($normalizedUploadsDir);
    voncms_forget_compiled_generated_media_variant_registry($registryPath);
    $registry = voncms_load_generated_media_variant_registry_file($registryPath);
    $changed = false;

    foreach ($variantPaths as $variantPath) {
      $variantRelativePath = voncms_normalize_generated_media_variant_relative_path(
        (string) $variantPath,
      );
      if ($variantRelativePath === null || !isset($registry['variants'][$variantRelativePath])) {
        continue;
      }

      $sourceRelativePath = (string) ($registry['variants'][$variantRelativePath]['source'] ?? '');
      unset($registry['variants'][$variantRelativePath]);

      if (
        $sourceRelativePath !== '' &&
        isset($registry['sources'][$sourceRelativePath]['variants'][$variantRelativePath])
      ) {
        unset($registry['sources'][$sourceRelativePath]['variants'][$variantRelativePath]);
        if (empty($registry['sources'][$sourceRelativePath]['variants'])) {
          unset($registry['sources'][$sourceRelativePath]);
        } else {
          $registry['sources'][$sourceRelativePath]['updatedAt'] = gmdate('c');
        }
      }

      $changed = true;
    }

    return !$changed ||
      voncms_write_generated_media_variant_registry_unlocked($registry, $normalizedUploadsDir);
  } finally {
    voncms_release_generated_media_variant_registry_lock($lockHandle);
  }
}

/** @return list<string> */
function voncms_get_registered_generated_media_variants_for_source(
  string $sourcePath,
  ?string $uploadsDir = null,
): array {
  $sourceRelativePath = voncms_normalize_generated_media_variant_relative_path($sourcePath);
  if ($sourceRelativePath === null) {
    return [];
  }

  $registry = voncms_load_generated_media_variant_registry($uploadsDir);
  $variantEntries = $registry['sources'][$sourceRelativePath]['variants'] ?? [];
  $uploads = voncms_normalize_generated_media_variant_uploads_dir($uploadsDir);
  // A file that changed since it was recorded is no longer VonCMS's own copy.
  $variantPaths = array_filter(
    array_map('strval', array_keys(is_array($variantEntries) ? $variantEntries : [])),
    static fn(string $path): bool => !is_file($uploads . $path) ||
      voncms_is_registered_generated_media_variant($path, $uploads),
  );
  sort($variantPaths, SORT_STRING);

  return $variantPaths;
}

function voncms_is_registered_generated_media_variant(
  string $path,
  ?string $uploadsDir = null,
): bool {
  $variantRelativePath = voncms_normalize_generated_media_variant_relative_path($path);
  if ($variantRelativePath === null) {
    return false;
  }

  $normalizedUploadsDir = voncms_normalize_generated_media_variant_uploads_dir($uploadsDir);
  $registry = voncms_load_generated_media_variant_registry($normalizedUploadsDir);
  $variantEntry = $registry['variants'][$variantRelativePath] ?? null;
  if (!is_array($variantEntry)) {
    return false;
  }

  $expectedHash = strtolower(trim((string) ($variantEntry['hash'] ?? '')));
  if ($expectedHash === '') {
    return false;
  }

  $absolutePath = $normalizedUploadsDir . $variantRelativePath;
  if (!is_file($absolutePath)) {
    return false;
  }

  $currentHash = @sha1_file($absolutePath);
  return is_string($currentHash) && $currentHash !== ''
    ? hash_equals($expectedHash, strtolower($currentHash))
    : false;
}

/** @return array{uploadsDir: string|null, sources: list<string>, variants: list<array{path: string, source: string, size: int, modified: string}>} */
function voncms_collect_registered_generated_media_variant_inventory(
  ?string $uploadsDir = null,
): array {
  $normalizedUploadsDir = voncms_normalize_generated_media_variant_uploads_dir($uploadsDir);
  if (!is_dir($normalizedUploadsDir)) {
    return [
      'uploadsDir' => null,
      'sources' => [],
      'variants' => [],
    ];
  }

  $registry = voncms_load_generated_media_variant_registry($normalizedUploadsDir);
  $sources = [];
  $variants = [];

  foreach ($registry['variants'] as $variantRelativePath => $variantEntry) {
    if (
      !voncms_is_registered_generated_media_variant($variantRelativePath, $normalizedUploadsDir)
    ) {
      continue;
    }

    $absolutePath = $normalizedUploadsDir . $variantRelativePath;
    $sourceRelativePath = (string) ($variantEntry['source'] ?? '');
    if ($sourceRelativePath !== '') {
      $sources[$sourceRelativePath] = $sourceRelativePath;
    }

    $variants[$variantRelativePath] = [
      'path' => $variantRelativePath,
      'source' => $sourceRelativePath,
      'size' => (int) filesize($absolutePath),
      'modified' => date('Y-m-d H:i:s', filemtime($absolutePath)),
    ];
  }

  ksort($sources, SORT_STRING);
  ksort($variants, SORT_STRING);

  return [
    'uploadsDir' => $normalizedUploadsDir,
    'sources' => array_values($sources),
    'variants' => array_values($variants),
  ];
}

/**
 * Read the remote image records. Without a database, or before Database Repair has added the
 * records, every image is simply a local one.
 *
 * @template T
 * @param Closure(PDO): array<array-key, T> $read
 * @return array<array-key, T>
 */
function voncms_remote_media(Closure $read): array
{
  $pdo = $GLOBALS['pdo'] ?? null;
  if (!defined('VONCMS_CORE_LOADED') || !($pdo instanceof PDO)) {
    return [];
  }
  try {
    require_once __DIR__ . '/core/media-storage/MediaOffloadService.php';
    return $read($pdo);
  } catch (Throwable $error) {
    return [];
  }
}

/** @return array{int, int}|null Width and height as a browser shows the image. */
function voncms_image_display_size(string $file): ?array
{
  $imageInfo = is_file($file) ? @getimagesize($file) : false;
  if (!is_array($imageInfo) || $imageInfo[0] <= 0 || $imageInfo[1] <= 0) {
    return null;
  }
  [$width, $height, $type] = $imageInfo;
  // Browsers turn a photo by its camera orientation, so its sides can be swapped.
  if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
    $exif = @exif_read_data($file, 'IFD0');
    if (is_array($exif) && (int) ($exif['Orientation'] ?? 1) >= 5) {
      [$width, $height] = [$height, $width];
    }
  }
  return [$width, $height];
}

/**
 * True when a file named like a small copy of an image can be one. A recorded copy is known by its
 * content. Older copies have no record, so their width and shape must fit the original; another
 * picture can have such a name too.
 *
 * @param array<array-key, mixed>|false|null $sourceInfo getimagesize() of the original, if known.
 */
function voncms_fits_small_copy(
  string $source,
  string $copyPath,
  int $width,
  string $uploadsDir,
  array|false|null $sourceInfo = null,
): bool {
  $sourceFile = $uploadsDir . $source;
  $copyFile = $uploadsDir . $copyPath;
  $copy = is_file($copyFile) ? @getimagesize($copyFile) : false;
  if (!is_array($copy)) {
    return false;
  }
  if ($copy[0] === $width) {
    // Rounding can move the height by a pixel, or more when the original was made smaller later:
    // then both of its sides were rounded too.
    $fits = static fn(int $sourceWidth, int $sourceHeight): bool => $sourceWidth > 0 &&
      abs($copy[1] - ($sourceHeight * $width) / $sourceWidth) <=
        max(1, ($width / $sourceWidth) * max(1, $sourceHeight / $sourceWidth));
    $sourceInfo ??= is_file($sourceFile) ? @getimagesize($sourceFile) : false;
    if (is_array($sourceInfo) && $fits((int) $sourceInfo[0], (int) $sourceInfo[1])) {
      return true;
    }
    // Reading the camera orientation is slower, so only when the plain sides do not fit.
    $displaySize = voncms_image_display_size($sourceFile);
    if ($displaySize !== null && $fits($displaySize[0], $displaySize[1])) {
      return true;
    }
  }
  return voncms_is_registered_generated_media_variant($copyPath, $uploadsDir);
}

function voncms_build_responsive_image_data(
  ?string $imagePath,
  string $uploadsDir,
  ?array $widths = null,
): array {
  $imagePath = trim((string) $imagePath);
  if ($imagePath === '') {
    return ['srcSet' => null, 'candidates' => []];
  }

  $relativePath = voncms_resolve_upload_relative_path($imagePath);
  $uploadsDir = rtrim(str_replace('\\', '/', $uploadsDir), '/') . '/';
  $absolutePath = $uploadsDir . $relativePath;
  $hasLocalFile = $relativePath !== null && file_exists($absolutePath);
  // A remote image lists the sizes that were sent, not the ones on this server.
  $isRemoteAddress = preg_match('~^https://[^/]+/voncms/~', $imagePath) === 1;
  if (!$hasLocalFile || $isRemoteAddress) {
    $remote = voncms_remote_media(
      static fn(PDO $pdo): array => VonCmsMediaOffloadService::widths($pdo, $imagePath),
    );
    if ($remote !== [] || $isRemoteAddress) {
      $candidates = [];
      $parts = [];
      foreach (count($remote) > 1 ? $remote : [] as $width => $url) {
        $candidates[] = ['width' => $width, 'url' => $url];
        $parts[] = $url . ' ' . $width . 'w';
      }
      return [
        'srcSet' => $parts === [] ? null : implode(', ', $parts),
        'candidates' => $candidates,
      ];
    }
  }
  if (!$hasLocalFile) {
    return ['srcSet' => null, 'candidates' => []];
  }

  $widths = $widths ?: voncms_get_responsive_widths();
  $candidatesByWidth = [];
  $imageInfo = @getimagesize($absolutePath);

  foreach ($widths as $width) {
    $width = (int) $width;
    if ($width <= 0) {
      continue;
    }

    $copyPath = voncms_build_responsive_variant_relative_path($relativePath, $width);
    if (voncms_fits_small_copy($relativePath, $copyPath, $width, $uploadsDir, $imageInfo)) {
      $candidatesByWidth[$width] = voncms_build_responsive_variant_url($imagePath, $width);
    }
  }

  if (is_array($imageInfo) && !empty($imageInfo[0])) {
    $candidatesByWidth[(int) $imageInfo[0]] = ResponseHelper::scrubUrl($imagePath);
  }

  if (count($candidatesByWidth) < 2) {
    return ['srcSet' => null, 'candidates' => []];
  }

  ksort($candidatesByWidth, SORT_NUMERIC);
  $parts = [];
  $candidates = [];
  foreach ($candidatesByWidth as $width => $url) {
    $parts[] = $url . ' ' . $width . 'w';
    $candidates[] = ['width' => $width, 'url' => $url];
  }

  return [
    'srcSet' => implode(', ', $parts),
    'candidates' => $candidates,
  ];
}

/**
 * Real sizes of local uploads used in an article, keyed by the saved address. The browser uses
 * them to hold each image's space before it loads. The saved content itself is never changed.
 *
 * @return array<string, array{int, int}>
 */
function voncms_content_image_sizes(string $content, string $uploadsDir): array
{
  $maxImages = 60;
  if (
    !preg_match_all(
      '/<img\b(?:[^>"\']|"[^"]*"|\'[^\']*\')*+>/i',
      $content,
      $tags,
      PREG_PATTERN_ORDER,
    )
  ) {
    return [];
  }

  $uploadsDir = rtrim(str_replace('\\', '/', $uploadsDir), '/') . '/';
  $sizes = [];
  $notLocal = [];
  foreach (array_slice($tags[0], 0, $maxImages) as $tag) {
    if (!preg_match('/\ssrc\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $source)) {
      continue;
    }
    $address = html_entity_decode($source[2] ?? $source[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $relativePath = voncms_resolve_upload_relative_path($address);
    if ($relativePath === null || isset($sizes[$address])) {
      continue;
    }
    $size = voncms_image_display_size($uploadsDir . rawurldecode($relativePath));
    if ($size === null) {
      $notLocal[] = $address;
      continue;
    }
    $sizes[$address] = $size;
  }

  if ($notLocal !== []) {
    $remote = voncms_remote_media(
      static fn(PDO $pdo): array => VonCmsMediaOffloadService::activeFor($pdo, $notLocal),
    );
    foreach ($remote as $address => $image) {
      if ($image['image_width'] > 0 && $image['image_height'] > 0) {
        $sizes[$address] = [$image['image_width'], $image['image_height']];
      }
    }
  }

  return $sizes;
}

/**
 * Add the sizes to a public payload only when the content has local images.
 *
 * @param array<string, mixed> $payload
 * @return array<string, mixed>
 */
function voncms_with_content_image_sizes(array $payload, string $uploadsDir): array
{
  $content = $payload['content'] ?? '';
  $sizes = is_string($content) ? voncms_content_image_sizes($content, $uploadsDir) : [];
  return $sizes === [] ? $payload : ['contentImageSizes' => $sizes] + $payload;
}
