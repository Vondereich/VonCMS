<?php

require_once __DIR__ . '/../core/DataBoundary.php';
/**
 * VonCMS - Save Redirect API
 * Create or update 301 redirect rules.
 */

require_once __DIR__ . '/../security.php';
sendApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

require_once __DIR__ . '/../von_config.php';
require_once __DIR__ . '/redirect_loop_helper.php';

// Security: Admin Only
SessionManager::requireAdmin();
CSRFProtection::requireToken();

// Get JSON payload
$data = json_decode(CSRFProtection::getRequestBody(), true);
if (!is_array($data) || array_is_list($data)) {
  ResponseHelper::sendError('Invalid redirect payload.', 400);
}
if (
  !is_string($data['source_url'] ?? '') ||
  !is_string($data['target_url'] ?? '') ||
  (!is_int($data['redirect_type'] ?? 301) && !is_string($data['redirect_type'] ?? 301))
) {
  ResponseHelper::sendError('Invalid redirect fields.', 400);
}

$idValue = $data['id'] ?? null;
$id = null;
// Retain legacy create sentinels; every actual update ID must be validated.
if ($idValue !== null && $idValue !== '' && $idValue !== 0 && $idValue !== '0') {
  $id = voncms_parse_redirect_id($idValue);
  if ($id === null) {
    ResponseHelper::sendError('Invalid redirect ID.', 400);
  }
}
$sourceUrl = trim($data['source_url'] ?? '');
$targetUrl = trim($data['target_url'] ?? '');
$redirectType = (int) ($data['redirect_type'] ?? 301);

if (mb_strlen($sourceUrl) > 500 || mb_strlen($targetUrl) > 500) {
  ResponseHelper::sendError('Redirect URL is too long.', 400);
}

// Validation
if (empty($sourceUrl) || empty($targetUrl)) {
  ResponseHelper::sendError('Source URL and Target URL are required.', 400);
}

// Sanitize: Ensure source starts with /
if (strpos($sourceUrl, '/') !== 0) {
  $sourceUrl = '/' . $sourceUrl;
}

// Remove trailing slash (except root)
if ($sourceUrl !== '/' && substr($sourceUrl, -1) === '/') {
  $sourceUrl = rtrim($sourceUrl, '/');
}

// Normalize target path for loop detection. The redirect engine matches by path only,
// so query strings or fragments cannot be treated as a different destination.
$currentHost =
  preg_replace('/[^a-zA-Z0-9.\-:]/', '', DataBoundary::serverString('HTTP_HOST', '')) ?? '';
$pdo = DataBoundary::database($GLOBALS['pdo'] ?? null);
$basePath = voncms_get_redirect_loop_base_path($pdo);
$targetPath = voncms_normalize_redirect_loop_path($targetUrl, $currentHost, $basePath);

// Prevent obvious redirect loops
if ($sourceUrl === $targetUrl || ($targetPath !== '' && $sourceUrl === $targetPath)) {
  ResponseHelper::sendError('Source and Target URLs cannot be the same (redirect loop).', 400);
}

// Prevent simple and multi-hop local loops like /a -> /b and /b -> /a
// or /a -> /b -> /c -> /a.
if ($targetPath !== '') {
  $lookupStmt = $pdo->prepare(
    'SELECT id, source_url, target_url FROM redirects WHERE source_url = ?' .
      ($id ? ' AND id != ?' : '') .
      ' LIMIT 1',
  );

  $visitedPaths = [$sourceUrl => true];
  $currentPath = $targetPath;

  for ($hop = 0; $hop < 20 && $currentPath !== ''; $hop++) {
    if (isset($visitedPaths[$currentPath])) {
      ResponseHelper::sendError('This redirect would create a loop with an existing rule.', 400);
    }

    $visitedPaths[$currentPath] = true;
    $lookupStmt->execute($id ? [$currentPath, $id] : [$currentPath]);
    $existingRule = DataBoundary::row($lookupStmt->fetch(PDO::FETCH_ASSOC));

    if (!$existingRule) {
      break;
    }

    $currentPath = voncms_normalize_redirect_loop_path(
      (string) ($existingRule['target_url'] ?? ''),
      $currentHost,
      $basePath,
    );
  }
}

// Valid redirect types
if (!in_array($redirectType, [301, 302, 307, 308])) {
  $redirectType = 301;
}

try {
  if ($id) {
    // Update existing
    $stmt = $pdo->prepare(
      'UPDATE redirects SET source_url = ?, target_url = ?, redirect_type = ? WHERE id = ?',
    );
    $stmt->execute([$sourceUrl, $targetUrl, $redirectType, $id]);
    echo json_encode(['success' => true, 'message' => 'Redirect updated.']);
  } else {
    // Create new
    $stmt = $pdo->prepare(
      'INSERT INTO redirects (source_url, target_url, redirect_type) VALUES (?, ?, ?)',
    );
    $stmt->execute([$sourceUrl, $targetUrl, $redirectType]);
    $newId = $pdo->lastInsertId();
    echo json_encode(['success' => true, 'message' => 'Redirect created.', 'id' => $newId]);
  }
} catch (PDOException $e) {
  if (strpos($e->getMessage(), 'Duplicate') !== false) {
    ResponseHelper::sendError('A redirect for this source URL already exists.', 409);
  } else {
    ResponseHelper::sendError($e);
  }
}
