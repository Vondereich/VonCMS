<?php

require_once __DIR__ . '/../core/DataBoundary.php';
require_once __DIR__ . '/../security.php';
global $pdo;
require_once __DIR__ . '/public_cache_helper.php';
require_once __DIR__ . '/schema_repair_helper.php';
require_once __DIR__ . '/role_capability_helper.php';
require_once __DIR__ . '/username_policy_helper.php';
sendApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}

// Enforce Security
SessionManager::requireValidSession();
CSRFProtection::requireToken();

$currentRole = DataBoundary::userText('role');
if (!voncms_role_has_capability($currentRole, 'users.manage')) {
  ResponseHelper::sendError('User management access required', 403);
}

// Get JSON input
$input = json_decode(CSRFProtection::getRequestBody(), true);

if (!is_array($input) || $input === []) {
  ResponseHelper::sendError('Invalid JSON input', 400);
}

if (!isset($input['username']) || !isset($input['email'])) {
  ResponseHelper::sendError('Username and Email are required', 400);
}
if (!is_string($input['username']) || !is_string($input['email'])) {
  ResponseHelper::sendError('Invalid username or email', 400);
}
$rawUsername = trim($input['username']);
$rawEmail = trim($input['email']);
if (isset($input['display_name']) && !is_string($input['display_name'])) {
  ResponseHelper::sendError('Display name must be text.', 400);
}
$rawDisplayName = trim((string) ($input['display_name'] ?? ''));
if (isset($input['bio']) && !is_string($input['bio'])) {
  ResponseHelper::sendError('Bio must be text.', 400);
}
$rawBio = trim((string) ($input['bio'] ?? ''));

/**
 * Preserve unchanged legacy identities, but validate each new or edited identity.
 * @param array{username: string, email: string} $input
 * @param array<array-key, scalar|null> $existing
 */
function voncms_validate_managed_user_identity(PDO $pdo, array $input, array $existing = []): void
{
  $usernameChanged = $input['username'] !== ($existing['username'] ?? null);
  if ($usernameChanged && voncms_is_reserved_username($input['username'])) {
    $pdo->rollBack();
    ResponseHelper::sendError('Username not available', 400);
  }
  if ($usernameChanged && !preg_match('/^[a-zA-Z0-9_]{3,50}$/', $input['username'])) {
    ResponseHelper::sendError('Username must be 3-50 letters, numbers, or underscores.', 400);
  }
  if (
    ($input['email'] ?? '') !== ($existing['email'] ?? null) &&
    (strlen($input['email']) > 100 || !filter_var($input['email'], FILTER_VALIDATE_EMAIL))
  ) {
    ResponseHelper::sendError('Please enter a valid email address (maximum 100 characters).', 400);
  }
}

/**
 * Refresh only this session's own presentation fields, never authentication authority.
 * @param array<array-key, scalar|null> $user
 */
function voncms_sync_managed_user_profile(array $user): void
{
  if (DataBoundary::userText('id') !== (string) ($user['id'] ?? '') || empty($user['id'])) {
    return;
  }
  if (!is_array($_SESSION['user'] ?? null)) {
    return;
  }
  foreach (['username', 'display_name', 'email', 'avatar', 'bio'] as $field) {
    $_SESSION['user'][$field] = $user[$field] ?? '';
  }
}

// Sanitize input
if (function_exists('sanitize_input')) {
  // PRESERVE RAW PASSWORD: Passwords containing <, >, &, " symbols must not be HTML-escaped
  // before hashing, otherwise login (which uses raw input) will fail.
  $rawPassword = $input['password'] ?? null;

  $input = sanitize_input($input);

  // Restore raw password if it existed
  if ($rawPassword !== null) {
    $input['password'] = $rawPassword;
  }
}

$input['username'] = $rawUsername;
$input['email'] = $rawEmail;
$input['display_name'] = $rawDisplayName;
$input['bio'] = $rawBio;
$passwordValue = $input['password'] ?? '';
$hasNewPassword = $passwordValue !== '';
if ($hasNewPassword) {
  $passwordValue = SecurityHelper::requireNewPasswordLength($passwordValue);
}
$input['password'] = $passwordValue;

$displayName = trim((string) ($input['display_name'] ?? ''));
$displayNameLength = function_exists('mb_strlen') ? mb_strlen($displayName) : strlen($displayName);
if ($displayNameLength > 100) {
  ResponseHelper::sendError('Display name must be 100 characters or fewer', 400);
}

// Check if database connection exists
if (!($pdo instanceof PDO)) {
  ResponseHelper::sendError('Database not configured', 503);
}

try {
  $pdo->beginTransaction();

  $input['avatar'] = ResponseHelper::scrubAvatarUrl($input['avatar'] ?? '');

  $inputIdValue = $input['id'] ?? null;
  if ($inputIdValue !== null && !is_string($inputIdValue) && !is_int($inputIdValue)) {
    $pdo->rollBack();
    ResponseHelper::sendError('Invalid user ID', 400);
  }
  $inputId = trim((string) ($inputIdValue ?? ''));
  if ($inputId !== '' && !ctype_digit($inputId)) {
    $pdo->rollBack();
    ResponseHelper::sendError('Invalid user ID', 400);
  }
  $currentUserId = DataBoundary::userText('id');
  $currentUserRole = strtolower(DataBoundary::userText('role'));
  $isPrimaryAdminActor = $currentUserId === '1' || $currentUserRole === 'root';
  $approveEmail = !empty($input['approve_email']);
  $roleValue = $input['role'] ?? '';
  if (!is_string($roleValue)) {
    ResponseHelper::sendError('Invalid user role', 400);
  }
  $requestedRole = strtolower(trim($roleValue));
  $allowedNonPrimaryRoles = ['member', 'writer', 'moderator'];
  $assignableRoles = [
    'member' => 'Member',
    'writer' => 'Writer',
    'moderator' => 'Moderator',
    'admin' => 'Admin',
  ];

  if ($approveEmail && !$isPrimaryAdminActor) {
    $pdo->rollBack();
    ResponseHelper::sendError(
      'System owner permission is required to approve email verification',
      403,
    );
  }

  // Create requests omit the database ID. Any supplied ID owns the update path,
  // so a stale or deleted user can never fall through into account creation.
  $isNewUser = $inputId === '';

  if ($isNewUser) {
    $requestedRole = $requestedRole !== '' ? $requestedRole : 'member';
    if (!isset($assignableRoles[$requestedRole])) {
      $pdo->rollBack();
      ResponseHelper::sendError('Invalid user role', 400);
    }

    voncms_validate_managed_user_identity($pdo, $input);
    // Check for duplicate username/email - LOCKING READ
    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? OR email = ? FOR UPDATE');
    $stmt->execute([$input['username'], $input['email']]);
    if ($stmt->fetch()) {
      $pdo->rollBack(); // Release lock
      ResponseHelper::sendError('Username or email already exists', 400);
    }

    // Password strength validation for new users
    $password = $passwordValue;
    if (
      strlen($password) < 8 ||
      !preg_match('/[A-Z]/', $password) ||
      !preg_match('/[0-9]/', $password) ||
      !SecurityHelper::hasPasswordSpecialCharacter($password)
    ) {
      $pdo->rollBack();
      ResponseHelper::sendError(
        'Password must be at least 8 characters with uppercase, number, and special character',
        400,
      );
    }

    if (!$isPrimaryAdminActor && !in_array($requestedRole, $allowedNonPrimaryRoles, true)) {
      $pdo->rollBack();
      ResponseHelper::sendError(
        'System owner permission is required to assign admin-level roles',
        403,
      );
    }

    // Determine if the new user should be auto-verified (staff roles created by admin)
    $newRole = $assignableRoles[$requestedRole];
    $isStaffRole = in_array($newRole, ['Admin', 'Root', 'Moderator', 'Writer'], true);

    voncms_apply_site_timezone($pdo);
    // Insert new user (ID handled by DB AUTO_INCREMENT)
    $stmt = $pdo->prepare(
      'INSERT INTO users (username, display_name, email, password, role, avatar, bio, email_verified, verification_token, verification_token_expires, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL, NULL, ?)',
    );
    $stmt->execute([
      $input['username'],
      $displayName !== '' ? $displayName : null,
      $input['email'],
      password_hash($passwordValue, PASSWORD_BCRYPT),
      $newRole,
      $input['avatar'] ?? '',
      $input['bio'] ?? '',
      $isStaffRole ? 1 : 0,
      date('Y-m-d H:i:s'),
    ]);

    $userId = $pdo->lastInsertId();

    $pdo->commit();
    voncms_public_cache_clear('user');
    echo json_encode([
      'success' => true,
      'id' => (string) $userId,
      'message' => 'User created successfully',
      'user' => [
        'id' => (string) $userId,
        'username' => (string) $input['username'],
        'display_name' => $displayName !== '' ? $displayName : null,
        'email' => (string) $input['email'],
        'role' => (string) $newRole,
        'avatar' => (string) ($input['avatar'] ?? ''),
        'bio' => (string) ($input['bio'] ?? ''),
        'email_verified' => $isStaffRole ? 1 : 0,
      ],
    ]);
  } else {
    $targetStmt = $pdo->prepare(
      'SELECT id, username, display_name, email, role, avatar, bio FROM users WHERE id = ? FOR UPDATE',
    );
    $targetStmt->execute([$inputId]);
    $targetUser = DataBoundary::row($targetStmt->fetch(PDO::FETCH_ASSOC));

    if (!$targetUser) {
      $pdo->rollBack();
      ResponseHelper::sendError('User not found', 404);
    }

    $targetUserId = (string) ($targetUser['id'] ?? '');
    $targetUserRole = strtolower((string) ($targetUser['role'] ?? ''));

    if (
      $targetUserId !== $currentUserId &&
      !$isPrimaryAdminActor &&
      voncms_user_target_requires_primary_admin($targetUserId, $targetUserRole)
    ) {
      $pdo->rollBack();
      ResponseHelper::sendError(
        'System owner permission is required to modify this protected account',
        403,
      );
    }

    $requestedRole = $requestedRole !== '' ? $requestedRole : $targetUserRole;
    $preservingExistingRoot = $targetUserRole === 'root' && $requestedRole === 'root';
    if (!isset($assignableRoles[$requestedRole]) && !$preservingExistingRoot) {
      $pdo->rollBack();
      ResponseHelper::sendError('Invalid user role', 400);
    }

    if ($targetUserId === $currentUserId && $requestedRole !== $targetUserRole) {
      $pdo->rollBack();
      ResponseHelper::sendError('You cannot change your own role', 403);
    }

    if (
      !$isPrimaryAdminActor &&
      !in_array($requestedRole, $allowedNonPrimaryRoles, true) &&
      $requestedRole !== $targetUserRole
    ) {
      $pdo->rollBack();
      ResponseHelper::sendError(
        'System owner permission is required to assign admin-level roles',
        403,
      );
    }

    // PROTECTION: Prevent modification of Super Admin (ID 1)
    if ($targetUserId === '1') {
      if (
        isset($input['role']) &&
        !(strtolower($roleValue) === 'admin' || strtolower($roleValue) === 'root')
      ) {
        $pdo->rollBack();
        ResponseHelper::sendError('Cannot change role of Super Admin', 400);
      }
    }

    // Update existing user
    voncms_validate_managed_user_identity($pdo, $input, $targetUser);
    $duplicateStmt = $pdo->prepare(
      'SELECT id FROM users WHERE (username = ? OR email = ?) AND id <> ? LIMIT 1 FOR UPDATE',
    );
    $duplicateStmt->execute([$input['username'], $input['email'], $inputId]);
    if ($duplicateStmt->fetch()) {
      $pdo->rollBack();
      ResponseHelper::sendError('Username or email already exists', 400);
    }
    $emailChanged = strcasecmp((string) ($targetUser['email'] ?? ''), $input['email']) !== 0;
    $sql =
      'UPDATE users SET username = ?, display_name = ?, email = ?, role = ?, avatar = ?, bio = ?';
    $roleToPersist = $preservingExistingRoot
      ? (string) ($targetUser['role'] ?? 'Root')
      : $assignableRoles[$requestedRole];
    if (
      !$isPrimaryAdminActor &&
      !in_array(strtolower((string) $roleToPersist), $allowedNonPrimaryRoles, true)
    ) {
      $roleToPersist = $targetUser['role'] ?? $roleToPersist;
    }
    $params = [
      $input['username'],
      $displayName !== '' ? $displayName : null,
      $input['email'],
      $roleToPersist,
      $input['avatar'] ?? '',
      $input['bio'] ?? '',
    ];

    if ($approveEmail) {
      $sql .= ', email_verified = 1, verification_token = NULL, verification_token_expires = NULL';
    } elseif ($emailChanged) {
      $sql .= ', email_verified = 0, verification_token = NULL, verification_token_expires = NULL';
    }
    if ($emailChanged || $hasNewPassword) {
      $sql .= ', reset_token = NULL, reset_token_expires = NULL';
    }

    // Only update password if provided
    if ($hasNewPassword) {
      // Validate password strength
      $password = $passwordValue;
      if (
        strlen($password) < 8 ||
        !preg_match('/[A-Z]/', $password) ||
        !preg_match('/[0-9]/', $password) ||
        !SecurityHelper::hasPasswordSpecialCharacter($password)
      ) {
        $pdo->rollBack();
        ResponseHelper::sendError(
          'Password must be at least 8 characters with uppercase, number, and special character',
          400,
        );
      }
      $sql .= ', password = ?';
      $params[] = password_hash($passwordValue, PASSWORD_BCRYPT);
    }

    $sql .= ' WHERE id = ?';
    $params[] = $inputId;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    // The target row is already locked and verified above. A zero count here means
    // the submitted values match the stored values, so treat the request as an
    // idempotent no-op instead of reporting a false missing-user error.
    if ($stmt->rowCount() === 0) {
      $pdo->rollBack();
      voncms_sync_managed_user_profile($targetUser);
      echo json_encode([
        'success' => true,
        'unchanged' => true,
        'id' => $inputId,
        'message' => 'No changes detected.',
        'user' => [
          'id' => (string) ($targetUser['id'] ?? $inputId),
          'username' => (string) ($targetUser['username'] ?? ''),
          'display_name' => $targetUser['display_name'] ?? null,
          'email' => (string) ($targetUser['email'] ?? ''),
          'role' => (string) ($targetUser['role'] ?? ''),
          'avatar' => (string) ($targetUser['avatar'] ?? ''),
          'bio' => (string) ($targetUser['bio'] ?? ''),
        ],
      ]);
      exit();
    }

    if ($hasNewPassword) {
      $revokeRememberStmt = $pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ?');
      $revokeRememberStmt->execute([$inputId]);
    }

    $pdo->commit();
    voncms_sync_managed_user_profile([
      'id' => $inputId,
      'username' => (string) $input['username'],
      'display_name' => $displayName !== '' ? $displayName : null,
      'email' => (string) $input['email'],
      'avatar' => (string) ($input['avatar'] ?? ''),
      'bio' => (string) ($input['bio'] ?? ''),
    ]);
    voncms_public_cache_clear('user');
    echo json_encode([
      'success' => true,
      'id' => $inputId,
      'message' => 'User updated successfully',
      'user' => [
        'id' => $inputId,
        'username' => (string) $input['username'],
        'display_name' => $displayName !== '' ? $displayName : null,
        'email' => (string) $input['email'],
        'role' => (string) $roleToPersist,
        'avatar' => (string) ($input['avatar'] ?? ''),
        'bio' => (string) ($input['bio'] ?? ''),
      ],
    ]);
  }
} catch (Throwable $e) {
  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
  if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
    ResponseHelper::sendError('Username or email already exists', 400);
  }
  if (voncms_schema_mutation_error_requires_repair($e)) {
    ResponseHelper::sendError('Database schema update required. Run Database Repair first.', 503);
  }
  ResponseHelper::sendError($e);
}
