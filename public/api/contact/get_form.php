<?php

require_once __DIR__ . '/../../core/DataBoundary.php';
/**
 * VonCMS - Get Public Contact Form (By ID)
 */
require_once __DIR__ . '/../../security.php';
require_once __DIR__ . '/../contact_honeypot_helper.php';
sendApiHeaders('GET, OPTIONS');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  http_response_code(405);
  echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
  exit();
}

if (file_exists(__DIR__ . '/../../von_config.php')) {
  require_once __DIR__ . '/../../von_config.php';
}

// Public access allowed (Read-only)
$id = $_GET['id'] ?? '';

if (!is_string($id) || !preg_match('/^[a-zA-Z0-9_-]{1,50}$/', $id)) {
  ResponseHelper::sendError('Invalid form ID', 400);
}

$pdo = DataBoundary::database($GLOBALS['pdo'] ?? null);
try {
  $stmt = $pdo->prepare(
    'SELECT id, title, template, msg_success, msg_error, msg_validation FROM contact_forms WHERE id = ?',
  );
  $stmt->execute([$id]);
  $f = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));

  if (!$f) {
    // Fallback to settings (for transition)
    $stmt = $pdo->prepare(
      "SELECT setting_value FROM settings WHERE setting_group = 'contact' AND setting_key = 'forms' LIMIT 1",
    );
    $stmt->execute();
    $row = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));

    $forms = $row ? json_decode((string) $row['setting_value'], true) : [];
    $found = null;
    if (is_array($forms)) {
      foreach ($forms as $item) {
        if (is_array($item) && ($item['id'] ?? null) === $id) {
          $found = [
            'id' => $item['id'],
            'title' => $item['title'],
            'template' => $item['template'],
            'messages' => $item['messages'],
          ];
          break;
        }
      }
    }

    if (!$found) {
      ResponseHelper::sendError('Form not found', 404);
    }
    echo json_encode([
      'success' => true,
      'form' => $found,
      'antiBot' => voncms_contact_honeypot_issue($id),
    ]);
    exit();
  }

  $form = [
    'id' => $f['id'],
    'title' => voncms_contact_stored_text($f['title']),
    'template' => $f['template'],
    'messages' => [
      'success' => voncms_contact_stored_text($f['msg_success']),
      'error' => voncms_contact_stored_text($f['msg_error']),
      'validationError' => voncms_contact_stored_text($f['msg_validation']),
    ],
  ];

  echo json_encode([
    'success' => true,
    'form' => $form,
    'antiBot' => voncms_contact_honeypot_issue($id),
  ]);
} catch (Exception $e) {
  ResponseHelper::sendError('Database error', 500);
}
