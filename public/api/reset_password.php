<?php

require_once __DIR__ . '/../core/DataBoundary.php';
/**
 * VonCMS - Password Reset API
 * Handles password reset request and token verification
 */

require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/schema_repair_helper.php';
sendApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  header('Allow: POST, OPTIONS');
  ResponseHelper::sendError('Method Not Allowed', 405);
}

if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}
require_once __DIR__ . '/mail_helper.php';

CSRFProtection::requireToken();

$input = json_decode(CSRFProtection::getRequestBody(), true);
if (!is_array($input)) {
  ResponseHelper::sendError('Invalid request body', 400);
}

$actionValue = $input['action'] ?? 'request';
$action = is_string($actionValue) ? $actionValue : '';
$honeypotValue = $input['hp_field'] ?? '';
$honeypot = is_scalar($honeypotValue) ? (string) $honeypotValue : '';
$clientIp = DataBoundary::serverString('REMOTE_ADDR', '0.0.0.0');
$recoveryTrapIdentifier = 'password-recovery-trap:' . $clientIp;

// Honeypot check
if ($honeypot !== '') {
  $shouldLogTrap = RateLimiter::consumeFixedWindow(
    $recoveryTrapIdentifier,
    20,
    900,
    'recovery-trap',
  );
  if ($shouldLogTrap) {
    error_log(
      'Honeypot triggered during password reset from IP: ' .
        DataBoundary::serverString('REMOTE_ADDR', 'unknown'),
    );
  }
  // Return fake success to not alert the bot (matching request-success pattern)
  echo json_encode([
    'success' => true,
    'message' => 'If this email exists, a reset link has been sent.',
  ]);
  exit();
}

// Check if database connection exists
if (!isset($pdo)) {
  ResponseHelper::sendError('Database not configured', 503);
}

if ($action === 'request') {
  // REQUEST PASSWORD RESET
  $emailValue = $input['email'] ?? '';
  $email = is_string($emailValue) ? trim($emailValue) : '';

  if (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
    ResponseHelper::sendError('Valid email required', 400);
  }

  $normalizedEmail = strtolower($email);
  $recoveryPairIdentifier =
    'password-recovery-pair:' . hash('sha256', $clientIp . "\0" . $normalizedEmail);
  $recoveryEmailIdentifier = 'password-recovery-email:' . hash('sha256', $normalizedEmail);
  try {
    // Find user by email
    $stmt = $pdo->prepare('SELECT id, username, email FROM users WHERE email = ?');
    $stmt->execute([$email]);
    $user = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));

    // Always return success to prevent email enumeration
    if (!$user) {
      echo json_encode([
        'success' => true,
        'message' => 'If this email exists, a reset link has been sent.',
      ]);
      exit();
    }

    // Unknown addresses allocate no state. Denial uses the same public response,
    // so quota capacity cannot expose which email addresses belong to accounts.
    if (
      !RateLimiter::consumeFixedWindows([
        $recoveryPairIdentifier => [3, 900],
        $recoveryEmailIdentifier => [5, 900],
      ])
    ) {
      echo json_encode([
        'success' => true,
        'message' => 'If this email exists, a reset link has been sent.',
      ]);
      exit();
    }

    $trustedBaseUrl = voncms_resolve_trusted_public_base_url($pdo);
    if ($trustedBaseUrl === '') {
      error_log('Password reset email skipped: canonical Domain URL is not configured.');
      echo json_encode([
        'success' => true,
        'message' => 'If this email exists, a reset link has been sent.',
      ]);
      exit();
    }

    // Generate reset token only after a trusted delivery origin is available.
    $token = bin2hex(random_bytes(32));
    // Bind publication to the stored email state that authorized the lookup.
    // Binary comparison avoids reviving a token after a collation-equivalent email edit.
    $stmt = $pdo->prepare(
      'UPDATE users SET reset_token = ?, reset_token_expires = DATE_ADD(NOW(), INTERVAL 1 HOUR) WHERE id = ? AND CAST(email AS BINARY) = CAST(? AS BINARY)',
    );
    $stmt->execute([voncms_account_token_digest($token), $user['id'], $user['email']]);
    if ($stmt->rowCount() !== 1) {
      echo json_encode([
        'success' => true,
        'message' => 'If this email exists, a reset link has been sent.',
      ]);
      exit();
    }

    $resetUrl = voncms_build_account_action_url($trustedBaseUrl, '/login', [
      'reset_token' => $token,
    ]);
    if ($resetUrl === '') {
      throw new RuntimeException('Unable to build trusted password reset URL.');
    }

    // Send email
    $subject = 'Password Reset - VonCMS';
    $htmlBody =
      '
        <!DOCTYPE html>
        <html>
        <head><meta charset="UTF-8"></head>
        <body style="font-family: Arial, sans-serif; background: #f5f5f5; padding: 20px;">
            <div style="max-width: 500px; margin: 0 auto; background: white; border-radius: 12px; overflow: hidden; box-shadow: 0 4px 20px rgba(0,0,0,0.1);">
                <div style="background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); padding: 30px; text-align: center;">
                    <h1 style="color: white; margin: 0; font-size: 24px;">Password Reset</h1>
                </div>
                <div style="padding: 30px;">
                    <p style="color: #333; font-size: 16px;">Hi <strong>' .
      htmlspecialchars((string) $user['username']) .
      '</strong>,</p>
                    <p style="color: #666;">You requested a password reset. Click the button below to set a new password:</p>
                    <div style="text-align: center; margin: 30px 0;">
                        <a href="' .
      htmlspecialchars($resetUrl, ENT_QUOTES, 'UTF-8') .
      '" style="display: inline-block; background: linear-gradient(135deg, #ef4444 0%, #dc2626 100%); color: white; padding: 15px 40px; border-radius: 8px; text-decoration: none; font-weight: bold; font-size: 16px;">Reset Password</a>
                    </div>
                    <p style="color: #999; font-size: 12px;">This link expires in 1 hour. If you didn\'t request this, ignore this email.</p>
                </div>
            </div>
        </body>
        </html>';
    $htmlBody =
      preg_replace(
        '~<h1 style="color: white; margin: 0; font-size: 24px;">.*?Password Reset</h1>~',
        '<h1 style="color: white; margin: 0; font-size: 24px;">Password Reset</h1>',
        $htmlBody,
        1,
      ) ?? $htmlBody;

    $mailResult = vonSendMail((string) $user['email'], $subject, $htmlBody);
    if (empty($mailResult['success'])) {
      error_log(
        'Password reset email delivery failed via ' .
          (string) ($mailResult['method'] ?? 'unknown') .
          ': ' .
          (string) ($mailResult['message'] ?? 'unknown mail error'),
      );
    }

    echo json_encode([
      'success' => true,
      'message' => 'If this email exists, a reset link has been sent.',
    ]);
  } catch (Throwable $e) {
    if (voncms_schema_mutation_error_requires_repair($e)) {
      ResponseHelper::sendError(
        'Password recovery requires Database Repair by the primary admin.',
        503,
      );
    }
    ResponseHelper::sendError($e);
  }
} elseif ($action === 'reset') {
  // RESET PASSWORD WITH TOKEN
  $tokenValue = $input['token'] ?? '';
  $passwordValue = $input['password'] ?? '';
  $token = is_string($tokenValue) ? $tokenValue : '';
  $newPassword = is_string($passwordValue) ? $passwordValue : '';

  if (preg_match('/^[a-f0-9]{64}$/iD', $token) !== 1) {
    ResponseHelper::sendError('Invalid token', 400);
  }

  // Password strength validation
  $newPassword = SecurityHelper::requireNewPasswordLength($newPassword);
  if (
    strlen($newPassword) < 8 ||
    !preg_match('/[A-Z]/', $newPassword) ||
    !preg_match('/[0-9]/', $newPassword) ||
    !SecurityHelper::hasPasswordSpecialCharacter($newPassword)
  ) {
    ResponseHelper::sendError(
      'Password must be at least 8 characters with uppercase letter, number, and special character',
      400,
    );
  }

  try {
    $pdo->beginTransaction();
    try {
      // Lock the bearer token row so only one concurrent reset can consume it.
      $stmt = $pdo->prepare(
        'SELECT id, reset_token FROM users WHERE reset_token IN (?, ?) AND reset_token_expires > NOW() FOR UPDATE',
      );
      $stmt->execute([voncms_account_token_digest($token), $token]);
      $user = $stmt->fetch();

      if (!$user || !voncms_account_token_matches((string) $user['reset_token'], $token)) {
        $pdo->rollBack();
        ResponseHelper::sendError('Invalid or expired token', 400);
      }

      // Update password
      $hashedPassword = password_hash($newPassword, PASSWORD_BCRYPT);
      $stmt = $pdo->prepare(
        'UPDATE users SET password = ?, reset_token = NULL, reset_token_expires = NULL WHERE id = ? AND reset_token IN (?, ?) AND reset_token_expires > NOW()',
      );
      $stmt->execute([$hashedPassword, $user['id'], voncms_account_token_digest($token), $token]);
      if ($stmt->rowCount() !== 1) {
        $pdo->rollBack();
        ResponseHelper::sendError('Invalid or expired token', 400);
      }

      $revokeRememberStmt = $pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ?');
      $revokeRememberStmt->execute([$user['id']]);

      $pdo->commit();
    } catch (Throwable $e) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $e;
    }

    RateLimiter::allowAttemptAfterRecovery(
      'login:ip:' . RateLimiter::normalizeLoginAddress($clientIp),
    );
    echo json_encode([
      'success' => true,
      'message' => 'Password updated successfully. You can now log in.',
    ]);
  } catch (Throwable $e) {
    if (voncms_schema_mutation_error_requires_repair($e)) {
      ResponseHelper::sendError(
        'Password reset requires Database Repair by the primary admin.',
        503,
      );
    }
    ResponseHelper::sendError($e);
  }
} else {
  ResponseHelper::sendError('Invalid action', 400);
}
