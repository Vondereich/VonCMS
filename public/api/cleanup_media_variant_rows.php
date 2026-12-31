<?php

require_once __DIR__ . '/../core/DataBoundary.php';
/**
 * VonCMS - Cleanup generated media variant rows from the media table.
 * This removes library noise without deleting physical files.
 */

require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../von_config.php';
require_once __DIR__ . '/media_library_filter_helper.php';
require_once __DIR__ . '/../core/media-storage/MediaOffloadService.php';
require_once __DIR__ . '/role_capability_helper.php';
sendApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

SessionManager::requirePrimaryAdmin();
if (!voncms_role_has_capability(DataBoundary::userText('role'), 'media.admin_tools')) {
  ResponseHelper::sendError('Media administration access required', 403);
}
CSRFProtection::requireToken();

$uploadsDir = dirname(__DIR__) . '/uploads/';
$pdo = DataBoundary::database($GLOBALS['pdo'] ?? null);

try {
  $tableCheck = $pdo->query("SHOW TABLES LIKE 'media'");
  if (!$tableCheck || $tableCheck->rowCount() === 0) {
    echo json_encode([
      'success' => true,
      'message' => 'Media table not found. Nothing to clean.',
      'deleted' => 0,
      'scanned' => 0,
    ]);
    exit();
  }

  $stmt = $pdo->query('SELECT id, filepath FROM media ORDER BY id ASC');
  $rows = $stmt ? DataBoundary::rows($stmt->fetchAll(PDO::FETCH_ASSOC)) : [];

  $variantIds = [];
  $variantPaths = [];
  foreach ($rows as $row) {
    $filepath = (string) ($row['filepath'] ?? '');
    $relative = voncms_normalize_media_library_path($filepath);
    if (VonCmsMediaOffloadService::hasRecord($pdo, $relative)) {
      continue;
    }
    // A name alone does not show that a picture is a copy, so only recorded copies leave the list,
    // and entries of copies that no longer exist.
    if (
      voncms_is_registered_generated_media_variant($relative, $uploadsDir) ||
      (!file_exists($uploadsDir . $relative) &&
        voncms_is_legacy_generated_media_variant_path($relative, $uploadsDir))
    ) {
      $variantPaths[(int) ($row['id'] ?? 0)] = $relative;
    }
  }
  // A copy that a post, page or setting uses stays in the Gallery.
  $unusedPaths = voncms_unused_media_paths($pdo, array_values($variantPaths));
  $variantIds = array_keys(array_intersect($variantPaths, $unusedPaths));

  if (empty($variantIds)) {
    echo json_encode([
      'success' => true,
      'message' => 'No generated variant rows found in the media library.',
      'deleted' => 0,
      'scanned' => count($rows),
    ]);
    exit();
  }

  $placeholders = implode(', ', array_fill(0, count($variantIds), '?'));
  $deleteStmt = $pdo->prepare("DELETE FROM media WHERE id IN ($placeholders)");
  $deleteStmt->execute($variantIds);

  echo json_encode([
    'success' => true,
    'message' => 'Generated variant rows removed from the media library.',
    'deleted' => $deleteStmt->rowCount(),
    'scanned' => count($rows),
  ]);
} catch (Throwable $e) {
  ResponseHelper::sendError($e);
}
