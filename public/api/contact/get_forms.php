<?php

require_once __DIR__ . '/../../core/DataBoundary.php';
/**
 * VonCMS - Get Contact Forms (Dedicated Table)
 */
require_once __DIR__ . '/../../security.php';
require_once __DIR__ . '/../contact_honeypot_helper.php';
sendApiHeaders('GET, OPTIONS');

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

SessionManager::requireAdmin();
$pdo = DataBoundary::database($GLOBALS['pdo'] ?? null);

try {
  try {
    $stmt = $pdo->query('SELECT * FROM contact_forms ORDER BY created_at DESC');
    $forms = $stmt === false ? [] : DataBoundary::rows($stmt->fetchAll(PDO::FETCH_ASSOC));
  } catch (Exception $e) {
    // Table might be missing in older versions, return empty array to allow migration
    $forms = [];
  }

  // Format for frontend (mapping DB columns to camelCase expected by ContactManager)
  $formattedForms = array_map(function ($f) {
    return [
      'id' => $f['id'],
      'title' => voncms_contact_stored_text($f['title']),
      'template' => $f['template'],
      'mail' => [
        'to' => html_entity_decode((string) $f['mail_to'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'from' => html_entity_decode((string) $f['mail_from'], ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'subject' => html_entity_decode(
          (string) $f['mail_subject'],
          ENT_QUOTES | ENT_HTML5,
          'UTF-8',
        ),
        'body' => $f['mail_body'],
      ],
      'messages' => [
        'success' => voncms_contact_stored_text($f['msg_success']),
        'error' => voncms_contact_stored_text($f['msg_error']),
        'validationError' => voncms_contact_stored_text($f['msg_validation']),
      ],
      'createdAt' => $f['created_at'],
    ];
  }, $forms);

  echo json_encode(['success' => true, 'forms' => $formattedForms]);
} catch (Exception $e) {
  ResponseHelper::sendError($e);
}
