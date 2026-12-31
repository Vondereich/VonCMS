<?php

if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}

require_once __DIR__ . '/../media_variants.php';

/** @param list<string> $relativePaths */
function voncms_media_is_referenced(PDO $pdo, array $relativePaths): bool
{
  $patterns = [];
  foreach ($relativePaths as $path) {
    $plain = ltrim($path, '/');
    $encoded = implode('/', array_map('rawurlencode', explode('/', $plain)));
    foreach (array_unique([$plain, $encoded]) as $candidate) {
      $patterns[] = '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $candidate) . '%';
    }
  }
  foreach (array_chunk(array_values(array_unique($patterns)), 32) as $chunk) {
    foreach (['posts' => ['image_url', 'content'], 'pages' => ['content']] as $table => $columns) {
      $where = [];
      $parameters = [];
      foreach ($columns as $column) {
        foreach ($chunk as $pattern) {
          $where[] = "$column LIKE ? ESCAPE '!'";
          $parameters[] = $pattern;
        }
      }
      $statement = $pdo->prepare(
        'SELECT 1 FROM ' . $table . ' WHERE ' . implode(' OR ', $where) . ' LIMIT 1',
      );
      $statement->execute($parameters);
      if ($statement->fetchColumn() !== false) {
        return true;
      }
    }
  }
  return false;
}

/**
 * Library rows stored under exactly these paths. The database may ignore capitals and accents,
 * but `Foto.png` and `foto.png` can be two images.
 *
 * @param list<string> $paths
 * @return list<array{id: int, filepath: string}>
 */
function voncms_media_rows_at(PDO $pdo, array $paths): array
{
  if ($paths === []) {
    return [];
  }
  $placeholders = implode(', ', array_fill(0, count($paths), '?'));
  $statement = $pdo->prepare(
    "SELECT id, filepath FROM media WHERE filepath IN ($placeholders) ORDER BY id",
  );
  $statement->execute($paths);
  $rows = [];
  foreach (DataBoundary::rows($statement->fetchAll(PDO::FETCH_ASSOC)) as $row) {
    if (in_array($row['filepath'], $paths, true)) {
      $rows[] = ['id' => (int) $row['id'], 'filepath' => (string) $row['filepath']];
    }
  }
  return $rows;
}

function voncms_normalize_media_library_path(string $path): string
{
  $path = str_replace('\\', '/', trim($path));
  if ($path === '') {
    return '';
  }

  if (preg_match('~^https?://~i', $path)) {
    $path = (string) (parse_url($path, PHP_URL_PATH) ?? '');
  }

  $uploadsPos = stripos($path, '/uploads/');
  if ($uploadsPos !== false) {
    $path = substr($path, $uploadsPos + 9);
  } elseif (strpos($path, 'uploads/') === 0) {
    $path = substr($path, 8);
  }

  $path = ltrim(preg_replace('#/+#', '/', $path) ?? $path, '/');
  return $path;
}

/**
 * @param mixed $value
 */
function voncms_normalize_media_search($value, int $maxLength = 120): string
{
  if (!is_scalar($value)) {
    return '';
  }

  return mb_substr(trim((string) $value), 0, max(1, $maxLength));
}

function voncms_escape_media_like(string $value): string
{
  return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
}

function voncms_is_safe_media_relative_path(string $path): bool
{
  $normalized = voncms_normalize_media_library_path($path);
  if ($normalized === '' || str_contains($normalized, "\0")) {
    return false;
  }

  foreach (explode('/', $normalized) as $segment) {
    if ($segment === '' || str_starts_with($segment, '.')) {
      return false;
    }
  }

  return true;
}

function voncms_resolve_media_path_within_uploads(string $path, string $uploadsDir): ?string
{
  $relativePath = voncms_normalize_media_library_path($path);
  if (!voncms_is_safe_media_relative_path($relativePath)) {
    return null;
  }

  $realUploadsDir = realpath($uploadsDir);
  if ($realUploadsDir === false) {
    return null;
  }

  $candidatePath =
    rtrim($realUploadsDir, '/\\') .
    DIRECTORY_SEPARATOR .
    str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
  if (!file_exists($candidatePath)) {
    return $candidatePath;
  }

  $realCandidatePath = realpath($candidatePath);
  if ($realCandidatePath === false) {
    return null;
  }

  $rootPrefix = rtrim(str_replace('\\', '/', $realUploadsDir), '/') . '/';
  $normalizedCandidate = str_replace('\\', '/', $realCandidatePath);
  return str_starts_with($normalizedCandidate, $rootPrefix) ? $realCandidatePath : null;
}

function voncms_is_legacy_generated_media_variant_path(
  string $path,
  ?string $uploadsDir = null,
): bool {
  $relativePath = voncms_normalize_media_library_path($path);
  if ($relativePath === '') {
    return false;
  }

  $pathInfo = pathinfo($relativePath);
  $filename = (string) ($pathInfo['filename'] ?? '');
  $extension = (string) ($pathInfo['extension'] ?? '');
  if ($filename === '' || $extension === '') {
    return false;
  }

  if (!preg_match('/^(.*?)(?:_thumb|_[1-9][0-9]{1,4}w)$/i', $filename, $matches)) {
    return false;
  }

  $sourceFilename = trim($matches[1]);
  if ($sourceFilename === '') {
    return false;
  }

  $sourceRelativePath =
    (($pathInfo['dirname'] ?? '.') !== '.' ? $pathInfo['dirname'] . '/' : '') .
    $sourceFilename .
    '.' .
    $extension;
  $normalizedUploadsDir = $uploadsDir
    ? rtrim(str_replace('\\', '/', $uploadsDir), '/') . '/'
    : dirname(__DIR__) . '/uploads/';

  return is_file($normalizedUploadsDir . $sourceRelativePath);
}

function voncms_is_generated_media_variant_path(string $path, ?string $uploadsDir = null): bool
{
  $relativePath = voncms_normalize_media_library_path($path);
  if ($relativePath === '') {
    return false;
  }

  $normalizedUploadsDir = $uploadsDir
    ? rtrim(str_replace('\\', '/', $uploadsDir), '/') . '/'
    : dirname(__DIR__) . '/uploads/';

  return voncms_is_registered_generated_media_variant($relativePath, $normalizedUploadsDir) ||
    voncms_is_legacy_generated_media_variant_path($relativePath, $normalizedUploadsDir);
}

function voncms_is_generated_media_variant(string $fullPath): bool
{
  return voncms_is_generated_media_variant_path($fullPath, dirname(__DIR__) . '/uploads/');
}
