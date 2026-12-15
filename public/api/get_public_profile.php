<?php

require_once __DIR__ . '/../core/DataBoundary.php';
/**
 * VonCMS - Public Profile API
 * Returns public profile data for any user (accessible by guests)
 * Only returns safe, public information - no email, numeric user ID, role, or sensitive data
 */

// 1. Load Security Layer FIRST
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../public_render_helper.php';

// 2. Send Headers immediately
sendApiHeaders('GET, OPTIONS');

// 3. Exit for Preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  http_response_code(405);
  echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
  exit();
}

// 4. Load Database Config LAST
if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}

// Get username from query parameter
$username = isset($_GET['username']) ? trim(DataBoundary::inputText($_GET['username'])) : '';

if ($username === '') {
  ResponseHelper::sendError('Username is required', 400);
}
if (voncms_public_route_segments('/profile/' . rawurlencode($username)) === null) {
  ResponseHelper::sendError('Invalid username', 400);
}

try {
  if (!isset($pdo)) {
    throw new Exception('Database connection not established.');
  }

  $user = voncms_resolve_public_profile($pdo, $username);
  if ($user !== null) {
    echo json_encode([
      'success' => true,
      'user' => $user,
    ]);
  } else {
    ResponseHelper::sendError('User not found', 404);
  }
} catch (Exception $e) {
  ResponseHelper::sendError($e);
}
