<?php
/**
 * VonCMS - Central API Router (Legacy Bridge)
 * Standardized to "Breeze" Standards
 */

require_once __DIR__ . '/security.php';

// Standardize Headers
sendApiHeaders();

$actionValue = $_GET['action'] ?? ($_POST['action'] ?? '');
$action = is_scalar($actionValue) ? (string) $actionValue : '';

if (is_file(__DIR__ . '/von_config.php')) {
  require_once __DIR__ . '/von_config.php';
} elseif ($action !== 'get_csrf_token') {
  http_response_code(503);
  echo json_encode([
    'success' => false,
    'error' => 'Installation required.',
    'code' => 'INSTALL_REQUIRED',
  ]);
  exit();
}

switch ($action) {
  case 'get_settings':
    // Delegate to the specialized database-aware endpoint
    // This ensures the frontend gets the source-of-truth from DB
    require_once __DIR__ . '/api/get_settings.php';
    break;

  case 'get_csrf_token':
    // Clear an expired login first; otherwise the next session check discards this token.
    SessionManager::isValid();
    echo json_encode(['csrf_token' => CSRFProtection::getToken()]);
    break;

  case 'save_settings':
    // Delegate to the specialized database-aware endpoint
    // This fixes the "Settings Reset" issue where api.php was only saving to JSON
    require_once __DIR__ . '/api/save_settings.php';
    break;

  default:
    ResponseHelper::sendError('Invalid action', 400);
    break;
}
