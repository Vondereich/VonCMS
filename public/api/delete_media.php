<?php
/**
 * VonCMS - Delete Media API
 * Deletes a file from both database and /uploads/ folder
 */
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../media_variants.php';
require_once __DIR__ . '/media_library_filter_helper.php';
require_once __DIR__ . '/../core/media-storage/MediaOffloadService.php';
require_once __DIR__ . '/role_capability_helper.php';
require_once __DIR__ . '/activity/ActivityLog.php';
sendApiHeaders('POST, DELETE, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}

// Enforce Security
SessionManager::requirePrimaryAdmin();
if (!voncms_role_has_capability(DataBoundary::userText('role'), 'media.admin_tools')) {
  ResponseHelper::sendError('Media administration access required', 403);
}
CSRFProtection::requireToken();

if ($_SERVER['REQUEST_METHOD'] !== 'POST' && $_SERVER['REQUEST_METHOD'] !== 'DELETE') {
  ResponseHelper::sendError('Method not allowed', 405);
}

// Get input
$input = json_decode(CSRFProtection::getRequestBody(), true);
if (!is_array($input)) {
  ResponseHelper::sendError('Invalid JSON payload', 400);
}

$inputPath = isset($input['path']) && is_scalar($input['path']) ? (string) $input['path'] : '';
$cleanRelativePath = voncms_normalize_media_library_path($inputPath);
if ($cleanRelativePath === '') {
  ResponseHelper::sendError('File path required', 400);
}
if (!voncms_is_safe_media_relative_path($cleanRelativePath)) {
  ResponseHelper::sendError('Invalid media path', 400);
}

$uploadsDir = dirname(__DIR__) . '/uploads/';
$isRegisteredGeneratedVariant = voncms_is_registered_generated_media_variant(
  $cleanRelativePath,
  $uploadsDir,
);
$generatedVariantRelativePaths = $isRegisteredGeneratedVariant
  ? []
  : voncms_get_registered_generated_media_variants_for_source($cleanRelativePath, $uploadsDir);
$keptVariantCount = count($generatedVariantRelativePaths);
try {
  // A copy that something else uses directly stays when its original goes.
  $generatedVariantRelativePaths = voncms_unused_media_paths(
    DataBoundary::database($pdo ?? null),
    $generatedVariantRelativePaths,
  );
  $keptVariantCount -= count($generatedVariantRelativePaths);
} catch (Throwable $usageError) {
  error_log('Media reference check failed: ' . $usageError->getMessage());
  ResponseHelper::sendError('Could not check media usage. Retry after Database Repair.', 503);
}
$targetRelativePaths = array_values(
  array_unique(array_merge($generatedVariantRelativePaths, [$cleanRelativePath])),
);

foreach ($targetRelativePaths as $targetRelativePath) {
  if (voncms_resolve_media_path_within_uploads($targetRelativePath, $uploadsDir) === null) {
    ResponseHelper::sendError('Media path escapes the uploads directory', 400);
  }
}

$deletedPaths = [];
$removedVariantPaths = [];
if (($input['confirmReferenced'] ?? false) !== true) {
  try {
    if (voncms_media_is_referenced(DataBoundary::database($pdo ?? null), $targetRelativePaths)) {
      http_response_code(409);
      echo json_encode([
        'success' => false,
        'requiresConfirmation' => true,
        'error' =>
          'This media is referenced by Post/Page content. Deleting it can break images or links. Confirm permanent deletion to continue.',
      ]);
      exit();
    }
  } catch (Throwable $usageError) {
    error_log('Media reference check failed: ' . $usageError->getMessage());
    ResponseHelper::sendError('Could not check media usage. Retry after Database Repair.', 503);
  }
}
voncms_apply_site_timezone($pdo ?? null);
$activity = isset($pdo) ? new VonCmsActivityLog(DataBoundary::database($pdo)) : null;
$remoteRemoved = true;
try {
  if (
    isset($pdo) &&
    VonCmsMediaOffloadService::hasRecord(DataBoundary::database($pdo), $cleanRelativePath)
  ) {
    // Do not hold the user's other requests while remote storage answers.
    session_write_close();
    $remoteRemoved = VonCmsMediaOffloadService::removeRemote(
      DataBoundary::database($pdo),
      $cleanRelativePath,
      microtime(true) + 25,
      forgetWhenRefused: ($input['confirmLocalOnly'] ?? false) === true,
    );
  }
} catch (Throwable $error) {
  error_log('VonCMS media storage: remote delete failed: ' . $error->getMessage());
  $activity?->recordMedia(DataBoundary::actor(), $cleanRelativePath, 'failed', [
    'file_deleted' => false,
    'reason' => 'remote_storage_failure',
  ]);
  if ($error instanceof VonCmsMediaStorageException && $error->reason === 'credentials') {
    http_response_code(409);
    echo json_encode([
      'success' => false,
      'requiresLocalOnlyConfirmation' => true,
      'error' =>
        'Cloudflare R2 refused the saved keys, so the image cannot be removed there. Remove it from this site only? Its files may stay in R2.',
    ]);
    exit();
  }
  ResponseHelper::sendError(
    $error->getCode() === 409
      ? $error->getMessage()
      : 'The image could not be removed from remote storage. Nothing was deleted here. Try again.',
    $error->getCode() === 409 ? 409 : 503,
  );
}
foreach ($targetRelativePaths as $targetRelativePath) {
  $targetPath = voncms_resolve_media_path_within_uploads($targetRelativePath, $uploadsDir);
  if ($targetPath === null || !file_exists($targetPath)) {
    if ($targetRelativePath !== $cleanRelativePath || $isRegisteredGeneratedVariant) {
      $removedVariantPaths[] = $targetRelativePath;
    }
    continue;
  }
  if (!is_file($targetPath) || !unlink($targetPath)) {
    if (!empty($removedVariantPaths)) {
      voncms_unregister_generated_media_variant_paths($removedVariantPaths, $uploadsDir);
    }
    $activity?->recordMedia(
      DataBoundary::actor(),
      $cleanRelativePath,
      $deletedPaths === [] ? 'failed' : 'partial',
      [
        'file_deleted' => false,
        'variants_deleted' => count($deletedPaths),
        'reason' => 'filesystem_failure',
      ],
    );
    ResponseHelper::sendError(
      'Media deletion stopped before the original file was removed. Rebuildable variants may already be gone.',
      500,
    );
  }

  $deletedPaths[] = $targetRelativePath;
  if ($targetRelativePath !== $cleanRelativePath || $isRegisteredGeneratedVariant) {
    $removedVariantPaths[] = $targetRelativePath;
  }
}

if (!empty($removedVariantPaths)) {
  voncms_unregister_generated_media_variant_paths(array_unique($removedVariantPaths), $uploadsDir);
}

$lookupPaths = [];
foreach ($targetRelativePaths as $targetRelativePath) {
  $dbLookupPath = 'uploads/' . ltrim($targetRelativePath, '/');
  $legacyDbLookupPath = preg_replace('#^uploads/#', 'uploads//', $dbLookupPath, 1);
  $lookupPaths = array_merge($lookupPaths, [
    $targetRelativePath,
    '/' . $targetRelativePath,
    $dbLookupPath,
    '/' . $dbLookupPath,
    $legacyDbLookupPath,
    '/' . $legacyDbLookupPath,
  ]);
}
$lookupPaths = array_values(array_unique(array_filter($lookupPaths)));

$dbDeleted = false;
if (isset($pdo) && !empty($lookupPaths)) {
  try {
    $tableCheck = $pdo->query("SHOW TABLES LIKE 'media'");
    if ($tableCheck && $tableCheck->rowCount() > 0) {
      $mediaIds = array_column(voncms_media_rows_at($pdo, $lookupPaths), 'id');
      if ($mediaIds !== []) {
        $placeholders = implode(', ', array_fill(0, count($mediaIds), '?'));
        $stmt = $pdo->prepare("DELETE FROM media WHERE id IN ($placeholders)");
        $stmt->execute($mediaIds);
        $dbDeleted = $stmt->rowCount() > 0;
      }
    }
  } catch (Throwable $e) {
    error_log('Delete media database cleanup failed: ' . $e->getMessage());
    $activity?->recordMedia(
      DataBoundary::actor(),
      $cleanRelativePath,
      $deletedPaths === [] ? 'failed' : 'partial',
      [
        'file_deleted' => in_array($cleanRelativePath, $deletedPaths, true),
        'variants_deleted' => count(array_diff($deletedPaths, [$cleanRelativePath])),
        'reason' => 'database_cleanup_failure',
      ],
    );
    ResponseHelper::sendError(
      'The files were removed, but the image is still listed in the Gallery. Delete it again to remove it from the list.',
      500,
    );
  }
}

// Success if either DB or file was deleted
if ($dbDeleted || !empty($deletedPaths)) {
  @unlink(dirname(__DIR__) . '/data/storage_usage.json');
  $activity?->recordMedia(DataBoundary::actor(), $cleanRelativePath, 'success', [
    ...$remoteRemoved ? [] : ['reason' => 'remote_files_may_remain'],
    'file_deleted' => in_array($cleanRelativePath, $deletedPaths, true),
    'database_deleted' => $dbDeleted,
    'variants_deleted' => count(array_diff($deletedPaths, [$cleanRelativePath])),
  ]);
  echo json_encode([
    'success' => true,
    'message' => 'Deleted successfully',
    'deletedPath' => $cleanRelativePath,
    'dbDeleted' => $dbDeleted,
    'fileDeleted' => in_array($cleanRelativePath, $deletedPaths, true),
    'deletedVariants' => count(array_diff($deletedPaths, [$cleanRelativePath])),
    'keptVariants' => $keptVariantCount,
  ]);
} else {
  $activity?->recordMedia(DataBoundary::actor(), $cleanRelativePath, 'failed', [
    'reason' => 'nothing_to_delete',
  ]);
  ResponseHelper::sendError('Nothing to delete', 404);
}
