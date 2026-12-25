<?php

if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}
/**
 * VonCMS - Lightweight Public JSON Cache Helper
 *
 * Server-side cache for guest-safe public JSON responses only. All read/write
 * failures intentionally fail open so public APIs fall back to live database reads.
 */

if (!function_exists('voncms_public_cache_directory')) {
  function voncms_public_cache_directory(): string
  {
    return dirname(__DIR__) . '/data/public-cache';
  }
}

if (!function_exists('voncms_public_cache_normalize_value')) {
  /**
   * @param mixed $value
   * @return mixed
   */
  function voncms_public_cache_normalize_value($value)
  {
    if (is_array($value)) {
      ksort($value);
      $normalized = [];
      foreach ($value as $key => $item) {
        $normalized[(string) $key] = voncms_public_cache_normalize_value($item);
      }
      return $normalized;
    }

    if (is_bool($value) || is_int($value) || is_float($value) || $value === null) {
      return $value;
    }

    if (is_string($value) || is_resource($value) || $value instanceof Stringable) {
      return trim((string) $value);
    }
    throw new InvalidArgumentException('Invalid public cache key value.');
  }
}

if (!function_exists('voncms_public_cache_key')) {
  /**
   * @param array<string, mixed> $params
   */
  function voncms_public_cache_key(string $bucket, array $params = []): string
  {
    $safeBucket = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $bucket);
    $safeBucket = trim((string) $safeBucket, '-_');
    if ($safeBucket === '') {
      $safeBucket = 'public-json';
    }

    ksort($params);
    $encoded = json_encode(voncms_public_cache_normalize_value($params));
    if (!is_string($encoded)) {
      $encoded = '';
    }

    return strtolower($safeBucket) . '-' . hash('sha256', $encoded) . '.json';
  }
}

if (!function_exists('voncms_public_cache_bucket')) {
  function voncms_public_cache_bucket(string $cacheKey): ?string
  {
    return preg_match(
      '/^([a-z0-9_-]+)-[a-f0-9]{64}\.json(?:\.[a-f0-9]+\.tmp)?$/D',
      $cacheKey,
      $match,
    ) === 1
      ? $match[1]
      : null;
  }
}

if (!function_exists('voncms_public_cache_buckets_for_change')) {
  /**
   * Map a committed change to the projections that read it.
   * - settings-public: settings, post categories, and post/page navigation targets
   * - posts-list: posts, authors, and site settings such as the time zone
   * Any other or unknown change invalidates everything.
   * @return array<int, string>
   */
  function voncms_public_cache_buckets_for_change(string $change): array
  {
    return match ($change) {
      'page' => ['settings-public'],
      'user' => ['posts-list'],
      default => ['settings-public', 'posts-list'],
    };
  }
}

if (!function_exists('voncms_public_cache_ensure_directory')) {
  function voncms_public_cache_ensure_directory(): bool
  {
    $cacheDir = voncms_public_cache_directory();
    if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
      return false;
    }

    // On Windows, let the actual file open/write decide rather than the directory attribute.
    return PHP_OS_FAMILY === 'Windows' || is_writable($cacheDir);
  }
}

if (!function_exists('voncms_public_cache_generation_path')) {
  function voncms_public_cache_generation_path(string $bucket): string
  {
    return voncms_public_cache_directory() . '/.generation-' . $bucket;
  }
}

if (!function_exists('voncms_public_cache_generation')) {
  /**
   * Every purge replaces the bucket's random token. Entries are stored under the token that was
   * current before their data was read, so an older rebuild can never become visible afterwards.
   */
  function voncms_public_cache_generation(string $bucket): ?string
  {
    $path = voncms_public_cache_generation_path($bucket);
    clearstatcache(true, $path);
    if (!file_exists($path)) {
      return 'initial';
    }

    $token = is_file($path) ? @file_get_contents($path) : false;
    return is_string($token) && preg_match('/^[a-f0-9]{32}$/D', $token) === 1 ? $token : null;
  }
}

if (!function_exists('voncms_public_cache_advance_generation')) {
  function voncms_public_cache_advance_generation(string $bucket): bool
  {
    if (!voncms_public_cache_ensure_directory()) {
      return false;
    }

    // Overwrite in place: a reader sees the old token, the new one, or a mix that matches no entry.
    $handle = @fopen(voncms_public_cache_generation_path($bucket), 'c');
    if (!is_resource($handle)) {
      return false;
    }
    try {
      return @fwrite($handle, bin2hex(random_bytes(16))) === 32 && @fflush($handle);
    } catch (Throwable $e) {
      return false;
    } finally {
      @fclose($handle);
    }
  }
}

if (!function_exists('voncms_public_cache_path')) {
  /** Resolve the file for a key in its current generation. */
  function voncms_public_cache_path(string $cacheKey): ?string
  {
    $bucket = voncms_public_cache_bucket($cacheKey);
    $generation = $bucket === null ? null : voncms_public_cache_generation($bucket);
    if ($bucket === null || $generation === null) {
      return null;
    }

    return voncms_public_cache_directory() .
      '/' .
      $bucket .
      '-' .
      hash('sha256', $cacheKey . '|' . $generation) .
      '.json';
  }
}

if (!function_exists('voncms_public_settings_cache_key')) {
  function voncms_public_settings_cache_key(): string
  {
    return voncms_public_cache_key('settings-public', [
      'scope' => 'guest',
      'profileProjection' => 4,
    ]);
  }
}

if (!function_exists('voncms_public_cache_is_known_file')) {
  function voncms_public_cache_is_known_file(string $fileName, bool $includeTemp = true): bool
  {
    if (preg_match('/^[a-z0-9_-]+-[a-f0-9]{64}\.json$/', $fileName) === 1) {
      return true;
    }

    return $includeTemp &&
      preg_match('/^[a-z0-9_-]+-[a-f0-9]{64}\.json\.[a-f0-9]+\.tmp$/', $fileName) === 1;
  }
}

if (!function_exists('voncms_public_cache_gate_path')) {
  /** Spread keys over 64 fixed lock files so request-controlled keys cannot grow the directory. */
  function voncms_public_cache_gate_path(string $cacheKey): string
  {
    $stripe = hexdec(substr(hash('sha256', $cacheKey), 0, 2)) % 64;
    return voncms_public_cache_directory() . sprintf('/.rebuild-%02d.lock', $stripe);
  }
}

if (!function_exists('voncms_public_cache_acquire_gate')) {
  /**
   * Claim one key's rebuild. The storage path is resolved before the caller reads live data.
   * Purges do not take this lock; the generation in the path keeps an older rebuild out.
   * @return array{handle: resource, path: string}|null
   */
  function voncms_public_cache_acquire_gate(string $cacheKey): ?array
  {
    if (!voncms_public_cache_ensure_directory()) {
      return null;
    }

    $handle = @fopen(voncms_public_cache_gate_path($cacheKey), 'c+');
    if (!is_resource($handle)) {
      return null;
    }

    if (!@flock($handle, LOCK_EX)) {
      @fclose($handle);
      return null;
    }

    $path = voncms_public_cache_path($cacheKey);
    if ($path === null) {
      @flock($handle, LOCK_UN);
      @fclose($handle);
      return null;
    }

    return ['handle' => $handle, 'path' => $path];
  }
}

if (!function_exists('voncms_public_cache_release_gate')) {
  /**
   * @param array{handle: resource, path: string}|null $gate
   */
  function voncms_public_cache_release_gate(?array $gate): void
  {
    if ($gate === null || !is_resource($gate['handle'])) {
      return;
    }

    @flock($gate['handle'], LOCK_UN);
    @fclose($gate['handle']);
  }
}

if (!function_exists('voncms_public_cache_prune')) {
  function voncms_public_cache_prune(int $ttlSeconds = 60, int $maxFiles = 250): void
  {
    $cacheDir = voncms_public_cache_directory();
    if (!is_dir($cacheDir)) {
      return;
    }

    $entries = glob($cacheDir . '/*');
    if (!is_array($entries)) {
      return;
    }

    $maxFiles = max(1, $maxFiles);
    $now = time();
    $freshCacheFiles = [];

    foreach ($entries as $entry) {
      $fileName = basename((string) $entry);
      if (!voncms_public_cache_is_known_file($fileName)) {
        continue;
      }

      clearstatcache(true, $entry);
      if (!is_file($entry)) {
        continue;
      }

      $modifiedAt = @filemtime($entry);
      $isTempFile = str_ends_with($fileName, '.tmp');
      if ($isTempFile) {
        if ($modifiedAt !== false && $now - $modifiedAt > $ttlSeconds) {
          @unlink($entry);
        }
        continue;
      }

      if ($modifiedAt === false || $now - $modifiedAt > $ttlSeconds) {
        @unlink($entry);
        continue;
      }

      $freshCacheFiles[] = [
        'path' => (string) $entry,
        'modifiedAt' => $modifiedAt,
      ];
    }

    if (count($freshCacheFiles) <= $maxFiles) {
      return;
    }

    usort(
      $freshCacheFiles,
      static fn(array $left, array $right): int => $left['modifiedAt'] <=> $right['modifiedAt'],
    );

    foreach (array_slice($freshCacheFiles, 0, count($freshCacheFiles) - $maxFiles) as $cacheEntry) {
      @unlink($cacheEntry['path']);
    }
  }
}

if (!function_exists('voncms_public_cache_prune_if_due')) {
  /**
   * Cleaning reads every file in the folder, so writes share one cleaning every few seconds.
   * Between cleanings a busy site can briefly hold more files than the limit.
   */
  function voncms_public_cache_prune_if_due(): void
  {
    $marker = voncms_public_cache_directory() . '/.pruned';
    clearstatcache(true, $marker);
    // abs() keeps cleaning alive when the server clock moves backwards.
    if (is_file($marker) && abs(time() - (int) @filemtime($marker)) < 5) {
      return;
    }
    @touch($marker);
    voncms_public_cache_prune(60, 250);
  }
}

if (!function_exists('voncms_public_cache_get')) {
  function voncms_public_cache_get(string $cacheKey, int $ttlSeconds): ?string
  {
    if ($ttlSeconds < 1) {
      return null;
    }

    $cacheFile = voncms_public_cache_path($cacheKey);
    if ($cacheFile === null) {
      return null;
    }

    clearstatcache(true, $cacheFile);
    if (!is_file($cacheFile) || !is_readable($cacheFile)) {
      return null;
    }

    // Purge may remove the file between the checks and the actual read.
    $modifiedAt = @filemtime($cacheFile);
    if ($modifiedAt === false || time() - $modifiedAt > $ttlSeconds) {
      return null;
    }

    $json = @file_get_contents($cacheFile);
    if (!is_string($json) || trim($json) === '') {
      return null;
    }

    json_decode($json, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
      return null;
    }

    return $json;
  }
}

if (!function_exists('voncms_public_cache_set')) {
  /**
   * @param array{handle: resource, path: string}|null $gate Gate acquired before reading live data.
   */
  function voncms_public_cache_set(string $cacheKey, string $json, ?array $gate = null): void
  {
    if (trim($json) === '') {
      return;
    }

    json_decode($json, true);
    if (json_last_error() !== JSON_ERROR_NONE) {
      return;
    }

    $ownsGate = $gate === null;
    $gate ??= voncms_public_cache_acquire_gate($cacheKey);
    if ($gate === null) {
      return;
    }

    $cacheFile = $gate['path'];
    if ($cacheFile !== voncms_public_cache_path($cacheKey)) {
      // Purged during the rebuild: the entry would already be unreachable.
      if ($ownsGate) {
        voncms_public_cache_release_gate($gate);
      }
      return;
    }
    $tempFile = null;
    try {
      voncms_public_cache_prune_if_due();
      $tempFile = $cacheFile . '.' . bin2hex(random_bytes(6)) . '.tmp';
      $bytesWritten = @file_put_contents($tempFile, $json, LOCK_EX);
      if ($bytesWritten === false || $bytesWritten !== strlen($json)) {
        return;
      }

      clearstatcache(true, $tempFile);
      if (!is_file($tempFile) || filesize($tempFile) <= 0) {
        return;
      }

      if (!@rename($tempFile, $cacheFile)) {
        @unlink($tempFile);
        return;
      }
    } catch (Throwable $e) {
      // Cache writes are best-effort.
    } finally {
      if (isset($tempFile) && is_file($tempFile)) {
        @unlink($tempFile);
      }
      if ($ownsGate) {
        voncms_public_cache_release_gate($gate);
      }
    }
  }
}

if (!function_exists('voncms_public_cache_remember_array')) {
  /**
   * Read a positive public projection or rebuild it under its own key.
   * With $wait off, a request that finds the key busy reads live data instead of queueing.
   * Keep large full-text records out of the bounded file cache.
   * @param callable(): (array<string, mixed>|null) $load
   * @param callable(array<string, mixed>): bool $validate
   * @return array<string, mixed>|null
   */
  function voncms_public_cache_remember_array(
    string $cacheKey,
    callable $load,
    callable $validate,
  ): ?array {
    $read = static function () use ($cacheKey, $validate): ?array {
      $json = voncms_public_cache_get($cacheKey, 60);
      $value = $json === null ? null : json_decode($json, true);
      if (!is_array($value)) {
        return null;
      }
      $projection = [];
      foreach ($value as $name => $item) {
        if (!is_string($name)) {
          return null;
        }
        $projection[$name] = $item;
      }
      return $validate($projection) ? $projection : null;
    };

    $cached = $read();
    if ($cached !== null) {
      return $cached;
    }

    $gate = voncms_public_cache_acquire_gate($cacheKey);
    if ($gate === null) {
      return $load();
    }

    try {
      $cached = $read();
      if ($cached !== null) {
        return $cached;
      }
      $value = $load();
      if ($value !== null) {
        $json = json_encode($value);
        if (is_string($json) && strlen($json) <= 256 * 1024) {
          voncms_public_cache_set($cacheKey, $json, $gate);
        }
      }
      return $value;
    } finally {
      voncms_public_cache_release_gate($gate);
    }
  }
}

if (!function_exists('voncms_public_cache_clear_files')) {
  /**
   * @param array<int, string>|null $buckets
   * @return array{removed: int, errors: array<int, string>}
   */
  function voncms_public_cache_clear_files(?array $buckets = null): array
  {
    $cacheDir = voncms_public_cache_directory();
    $result = ['removed' => 0, 'errors' => []];

    if (!is_dir($cacheDir)) {
      return $result;
    }

    $entries = glob($cacheDir . '/*');
    if (!is_array($entries)) {
      return $result;
    }

    foreach ($entries as $entry) {
      $fileName = basename((string) $entry);
      $bucket = voncms_public_cache_bucket($fileName);
      if ($bucket === null || ($buckets !== null && !in_array($bucket, $buckets, true))) {
        continue;
      }

      if (@unlink($entry)) {
        $result['removed']++;
      } elseif (file_exists($entry)) {
        $result['errors'][] = $fileName;
      }
    }

    return $result;
  }
}

if (!function_exists('voncms_public_cache_clear')) {
  /**
   * Invalidate after a commit. $change is 'page', 'user', 'settings', or 'all'.
   * Advancing the generation is what invalidates; removing the files only reclaims space.
   * @return array{removed: int, errors: array<int, string>}
   */
  function voncms_public_cache_clear(string $change = 'all'): array
  {
    $buckets = voncms_public_cache_buckets_for_change($change);
    $advanced = true;
    foreach ($buckets as $bucket) {
      $advanced = voncms_public_cache_advance_generation($bucket) && $advanced;
    }

    $result = voncms_public_cache_clear_files($change === 'all' ? null : $buckets);
    if (!$advanced) {
      $result['errors'][] = 'cache-generation';
    }
    return $result;
  }
}
