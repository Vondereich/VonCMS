<?php

require_once __DIR__ . '/../core/DataBoundary.php';
/**
 * VonCMS - Newsletter Export API (Admin Only)
 * SECURITY: Admin authentication, CSRF protection
 */

// 1. Load Security Layer FIRST
require_once __DIR__ . '/../security.php';

// 2. Send Headers immediately
sendApiHeaders('POST, OPTIONS');

// 3. Exit for Preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
  exit();
}

// 4. Load Database Config LAST
if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}

// Authenticate, Authorize, and Verify CSRF
SessionManager::requireValidSession();
CSRFProtection::requireToken();

SessionManager::requireAdmin();
$pdo = DataBoundary::database($GLOBALS['pdo'] ?? null);

try {
  $input = json_decode(CSRFProtection::getRequestBody(), true);
  if (!is_array($input)) {
    ResponseHelper::sendError('Invalid newsletter export request', 400);
  }
  $status = $input['status'] ?? 'active';

  // Build query
  $where = '';
  $params = [];
  if ($status !== 'all' && in_array($status, ['active', 'unsubscribed'])) {
    $where = 'WHERE status = ?';
    $params[] = $status;
  }

  $stmt = $pdo->prepare(
    "SELECT email, status, subscribed_at, source FROM newsletter_subscribers $where ORDER BY subscribed_at DESC",
  );
  $stmt->execute($params);

  // Generate CSV - stream rows one-by-one instead of loading all into memory
  header('Content-Type: text/csv');
  header(
    'Content-Disposition: attachment; filename="newsletter_subscribers_' . date('Y-m-d') . '.csv"',
  );
  header('Pragma: no-cache');
  header('Expires: 0');

  $output = fopen('php://output', 'w');
  if ($output === false) {
    ResponseHelper::sendError('Cannot open newsletter export', 500);
  }

  // Header row
  // No escape character: a backslash before a quote must not end the cell.
  fputcsv($output, ['Email', 'Status', 'Subscribed At', 'Source'], escape: '');

  // Stream data rows - O(1) memory instead of O(N)
  while ($sub = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC))) {
    $csvRow = [$sub['email'], $sub['status'], $sub['subscribed_at'], $sub['source']];
    foreach ($csvRow as $index => $cell) {
      $cell = (string) $cell;
      if ($cell !== '' && preg_match('/^[=+\-@\t\r]/', $cell)) {
        $cell = "'" . $cell;
      }
      $csvRow[$index] = $cell;
    }
    fputcsv($output, $csvRow, escape: '');
  }

  fclose($output);
} catch (PDOException $e) {
  ResponseHelper::sendError($e);
}
