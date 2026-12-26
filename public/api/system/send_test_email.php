<?php
/**
 * VonCMS - Send Test Email API
 * Primary-admin-only delivery check for the saved mail settings.
 * The recipient is always the signed-in owner's own account address.
 */

require_once __DIR__ . '/../../security.php';
sendApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

SessionManager::requirePrimaryAdmin();
CSRFProtection::requireToken();

if (file_exists(__DIR__ . '/../../von_config.php')) {
  require_once __DIR__ . '/../../von_config.php';
}
require_once __DIR__ . '/../mail_helper.php';

$pdo = DataBoundary::optionalDatabase($GLOBALS['pdo'] ?? null);
if ($pdo === null) {
  ResponseHelper::sendError('Database not configured', 503);
}

try {
  $statement = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
  $statement->execute([DataBoundary::row($_SESSION['user'] ?? null)['id'] ?? '']);
  $recipient = trim((string) $statement->fetchColumn());
} catch (PDOException $e) {
  ResponseHelper::sendError($e);
}

if (filter_var($recipient, FILTER_VALIDATE_EMAIL) === false) {
  ResponseHelper::sendError('Add a valid email address to your own account first.', 400);
}

// A slow mail server must not hold the owner's session for other admin requests.
session_write_close();

$result = vonSendMail(
  $recipient,
  'VonCMS test email',
  'This is a test email from your VonCMS site. Your saved mail settings can send email.',
);

if (!$result['success']) {
  echo json_encode([
    'success' => false,
    'method' => $result['method'],
    'error' => 'Test email was not sent. ' . $result['message'],
  ]);
  exit();
}

echo json_encode([
  'success' => true,
  'method' => $result['method'],
  'message' =>
    $result['method'] === 'smtp'
      ? 'The SMTP server accepted a test email for ' . $recipient . '. Check the inbox and spam.'
      : 'SMTP is not configured. PHP mail() accepted a test email for ' .
        $recipient .
        '. Check the inbox and spam.',
]);
