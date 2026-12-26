<?php

require_once __DIR__ . '/../core/DataBoundary.php';
/**
 * VonCMS - Save Comments API
 * Saves comments to database
 */
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/schema_repair_helper.php';
require_once __DIR__ . '/role_capability_helper.php';
sendApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

// Enforce Security
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}
voncms_apply_site_timezone($pdo ?? null);

// Get input data FIRST (before CSRF checks that use $input)
$input = json_decode(CSRFProtection::getRequestBody(), true);

if (!is_array($input) || $input === []) {
  ResponseHelper::sendError('Invalid JSON input', 400);
}

foreach (
  [
    'action',
    'postId',
    'username',
    'userAvatar',
    'parentId',
    'content',
    'hp_field',
    'website',
    'commentId',
    'delta',
    'status',
  ]
  as $field
) {
  if (array_key_exists($field, $input) && $input[$field] !== null && !is_scalar($input[$field])) {
    ResponseHelper::sendError('Invalid comment payload', 400);
  }
}

// Enforce Security for Moderation Actions
// Normalize action early so only known routes stay public.
$action = isset($input['action']) ? (string) $input['action'] : null;
$commentRateIdentifier = null;
$hasValidSession = false;

$isLegacyBulkMigration = isset($input['comments']) && is_array($input['comments']);
if (array_key_exists('comments', $input) && !$isLegacyBulkMigration) {
  ResponseHelper::sendError('Invalid comments migration payload', 400);
}
// Single-action writes and collection migrations have separate authorization contracts.
if ($isLegacyBulkMigration && $action !== null) {
  ResponseHelper::sendError('Cannot combine comment actions with migration payloads', 400);
}

if ($action !== null) {
  $hasValidSession = isset($_SESSION['user']) && SessionManager::isValid();

  // The signed-in UI must never retry a revoked identity as an anonymous comment.
  if (isset($input['requireAuth']) && !is_bool($input['requireAuth'])) {
    ResponseHelper::sendError('Invalid authentication requirement', 400);
  }
  if (($input['requireAuth'] ?? false) === true && !$hasValidSession) {
    ResponseHelper::sendError('Your session has expired. Please sign in again.', 401);
  }

  // Moderation actions: Mandatory Session + CSRF
  if (in_array($action, ['delete', 'updateStatus', 'like'], true)) {
    SessionManager::requireValidSession();
    CSRFProtection::requireToken();
  }

  // Add Comment: require same-site CSRF for both logged-in and guest writers.
  if ($action === 'add') {
    CSRFProtection::requireToken();
    $commentRateIdentifier = $hasValidSession
      ? 'comment:user:' . DataBoundary::userText('id')
      : 'comment:ip:' . DataBoundary::serverString('REMOTE_ADDR', '0.0.0.0');
    RateLimiter::requireAttempt($commentRateIdentifier);
  }
}

$allowedActions = ['add', 'like', 'delete', 'updateStatus'];
if ($action !== null && !in_array($action, $allowedActions, true)) {
  ResponseHelper::sendError('Unknown action or invalid input', 400);
}

if ($isLegacyBulkMigration) {
  // This compatibility importer may bind historical authors and timestamps.
  // Ordinary moderation must not grant authority to impersonate another account.
  SessionManager::requirePrimaryAdmin();
  CSRFProtection::requireToken();

  if (count($input['comments']) > 10000) {
    ResponseHelper::sendError('Comments migration payload is too large', 400);
  }

  $legacyScalarFields = [
    'postId',
    'userId',
    'username',
    'userAvatar',
    'content',
    'likes',
    'createdAt',
  ];
  $legacyReplyCount = 0;
  foreach ($input['comments'] as $comment) {
    if (!is_array($comment)) {
      ResponseHelper::sendError('Invalid comments migration payload', 400);
    }

    foreach ($legacyScalarFields as $field) {
      if (
        array_key_exists($field, $comment) &&
        $comment[$field] !== null &&
        !is_scalar($comment[$field])
      ) {
        ResponseHelper::sendError('Invalid comments migration payload', 400);
      }
    }

    if (array_key_exists('replies', $comment) && !is_array($comment['replies'])) {
      ResponseHelper::sendError('Invalid comments migration payload', 400);
    }

    foreach ($comment['replies'] ?? [] as $reply) {
      $legacyReplyCount++;
      if ($legacyReplyCount > 50000 || !is_array($reply)) {
        ResponseHelper::sendError('Comments migration payload is too large or malformed', 400);
      }

      foreach ($legacyScalarFields as $field) {
        if (
          array_key_exists($field, $reply) &&
          $reply[$field] !== null &&
          !is_scalar($reply[$field])
        ) {
          ResponseHelper::sendError('Invalid comments migration payload', 400);
        }
      }
    }
  }
}
// Check database connection
if (!isset($pdo)) {
  // Fallback to JSON storage (Legacy)
  $dataDir = __DIR__ . '/../data';
  $commentsFile = $dataDir . '/comments.json';

  if (!is_dir($dataDir)) {
    mkdir($dataDir, 0755, true);
  }

  if (!$isLegacyBulkMigration) {
    ResponseHelper::sendError('Comments JSON fallback only supports admin migration payloads', 400);
  }

  $comments = $input['comments'];
  if (count($comments) > 10000) {
    ResponseHelper::sendError('Comments migration payload is too large', 400);
  }
  $payload = json_encode(['comments' => $comments], JSON_PRETTY_PRINT);
  if (!is_string($payload) || strlen($payload) > 10 * 1024 * 1024) {
    ResponseHelper::sendError('Comments migration payload is too large', 400);
  }
  $tempCommentsFile = $commentsFile . '.tmp.' . bin2hex(random_bytes(6));
  $result = file_put_contents($tempCommentsFile, $payload, LOCK_EX);

  if ($result !== strlen($payload)) {
    @unlink($tempCommentsFile);
    ResponseHelper::sendError('Failed to save comments', 500);
  }

  $previousCommentsFile = null;
  if (is_file($commentsFile)) {
    $previousCommentsFile = $commentsFile . '.previous.' . bin2hex(random_bytes(6));
    if (!@rename($commentsFile, $previousCommentsFile)) {
      @unlink($tempCommentsFile);
      ResponseHelper::sendError('Failed to replace comments storage', 500);
    }
  }
  if (!@rename($tempCommentsFile, $commentsFile)) {
    if ($previousCommentsFile !== null) {
      @rename($previousCommentsFile, $commentsFile);
    }
    @unlink($tempCommentsFile);
    ResponseHelper::sendError('Failed to replace comments storage', 500);
  }
  if ($previousCommentsFile !== null) {
    @unlink($previousCommentsFile);
  }

  echo json_encode(['success' => true, 'message' => 'Comments saved to JSON', 'source' => 'json']);
  exit();
}

try {
  // Handle single comment add
  if ($action === 'add') {
    $postIdRaw = isset($input['postId']) ? (string) $input['postId'] : '';
    $postId = preg_match('/^\d+$/', $postIdRaw) ? (int) $postIdRaw : 0;
    if ($postId <= 0) {
      ResponseHelper::sendError('Valid post ID is required', 400);
    }

    $discussionEnabled = true;
    try {
      $stmt = $pdo->prepare(
        "SELECT setting_value FROM settings WHERE setting_key = 'discussion_enabled' LIMIT 1",
      );
      $stmt->execute();
      $row = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));
      if ($row && array_key_exists('setting_value', $row)) {
        $discussionEnabled = filter_var($row['setting_value'], FILTER_VALIDATE_BOOLEAN);
      }
    } catch (Exception $e) {
      // Use enabled default on lookup error.
    }

    if (!$discussionEnabled) {
      ResponseHelper::sendError('Comments are disabled for this site.', 403);
    }

    // 1.3 Comment impersonation via client-supplied userId (Fix)
    // derive identity from session if logged in, otherwise force null/anonymous
    $currentUser =
      $hasValidSession && is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : null;
    if (!SessionManager::isStaff()) {
      $postStmt = $pdo->prepare(
        "SELECT id FROM posts WHERE id = ? AND (status = 'published' OR status IS NULL) AND (scheduled_at IS NULL OR scheduled_at <= ?) LIMIT 1",
      );
      $postStmt->execute([$postId, date('Y-m-d H:i:s')]);
      if (!DataBoundary::row($postStmt->fetch(PDO::FETCH_ASSOC))) {
        ResponseHelper::sendError('Post is not available for comments', 404);
      }
    }
    if ($currentUser) {
      $userId = DataBoundary::scalar($currentUser['id']);
      $username = $currentUser['username'] ?? 'User-' . (string) $userId;
      $userAvatar = ResponseHelper::scrubAvatarUrl($currentUser['avatar'] ?? '');
    } else {
      $userId = null;
      $username = isset($input['username'])
        ? htmlspecialchars(
          mb_substr(trim((string) $input['username']), 0, 100),
          ENT_QUOTES,
          'UTF-8',
        )
        : 'Anonymous';
      if (mb_strlen($username) > 100) {
        ResponseHelper::sendError(
          'Name is too long after encoding. Please use a shorter name.',
          400,
        );
      }
      // Guests cannot make every reader request an arbitrary tracking image.
      $userAvatar = '';
    }

    // Flexible parentId handling (strips 'c-' or 'r-' prefixes)
    $parentIdRaw = isset($input['parentId']) ? (string) $input['parentId'] : null;
    $parentId = $parentIdRaw ? intval(preg_replace('/[^0-9]/', '', $parentIdRaw)) : null;
    if ($parentId) {
      $parentStmt = $pdo->prepare('SELECT post_id, status, parent_id FROM comments WHERE id = ?');
      do {
        $parentStmt->execute([$parentId]);
        $parentComment = DataBoundary::row($parentStmt->fetch(PDO::FETCH_ASSOC));

        if (!$parentComment) {
          ResponseHelper::sendError('Parent comment not found', 404);
        }

        if ((string) ($parentComment['post_id'] ?? '') !== (string) $postId) {
          ResponseHelper::sendError('Parent comment does not belong to this post', 400);
        }
        if (($parentComment['status'] ?? '') !== 'approved') {
          ResponseHelper::sendError('Parent comment is not available for replies', 404);
        }
        // Readers see one level of replies, so a reply to a reply joins the same thread.
        $threadId = DataBoundary::inputInt($parentComment['parent_id'] ?? 0);
        $isNestedReply = $threadId > 0 && $threadId < $parentId;
        $parentId = $isNestedReply ? $threadId : $parentId;
      } while ($isNestedReply);
    }

    $content = isset($input['content']) ? (string) $input['content'] : '';
    if (empty($content)) {
      ResponseHelper::sendError('Comment content is required', 400);
    }

    // Quality Check: Reject very short comments (Early Rejection)
    if (mb_strlen($content) < 10) {
      ResponseHelper::sendError('Comment is too short. Please write at least 10 characters.', 400);
    }
    if (mb_strlen($content) > 5000) {
      ResponseHelper::sendError('Comment is too long. Maximum 5000 characters allowed.', 400);
    }
    // Keep the existing encoded storage format, but measure the text the reader typed.
    $content = htmlspecialchars($content, ENT_QUOTES, 'UTF-8');

    // ============================================
    // AUTO SPAM DETECTION SYSTEM
    // ============================================
    $status = 'approved'; // Default: Auto-approve
    $spamReasons = [];
    $isLoggedIn = $hasValidSession;

    // 1. Honeypot Check (if field exists and is filled = bot)
    $honeypot = $input['hp_field'] ?? ($input['website'] ?? '');
    if (!empty($honeypot)) {
      $status = 'spam';
      $spamReasons[] = 'honeypot';
      require_once __DIR__ . '/security/SecurityLogger.php';
      SecurityLogger::log('honeypot_caught', 'high', [
        'post_id' => $postId,
        'username' => $username,
        'field' => !empty($input['hp_field']) ? 'hp_field' : 'website',
        'context' => 'comment_add',
      ]);
    }

    // 2. Spam Keywords Check (Blacklisted keywords always force moderation)
    $defaultKeywords =
      'viagra, cialis, casino, lottery, prize winner, click here, buy now, free money, make money fast, earn extra cash, work from home, crypto investment, bitcoin profit, forex trading, adult content, xxx, nigerian prince, wire transfer, western union';
    $keywordsString = $defaultKeywords;

    // Try to get from database settings
    try {
      $stmt = $pdo->prepare(
        "SELECT setting_value FROM settings WHERE setting_key = 'spam_keywords' LIMIT 1",
      );
      $stmt->execute();
      $row = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));
      if ($row && is_string($row['setting_value']) && trim($row['setting_value']) !== '') {
        $keywordsString = $row['setting_value'];
      }
    } catch (Exception $e) {
      // Use default on error
    }

    $spamKeywords = array_filter(
      array_map('trim', explode(',', mb_strtolower($keywordsString, 'UTF-8'))),
      static fn(string $keyword): bool => $keyword !== '',
    );
    // Keywords are typed text, while $content is already encoded for storage.
    $contentLower = mb_strtolower(html_entity_decode($content, ENT_QUOTES, 'UTF-8'), 'UTF-8');
    foreach ($spamKeywords as $keyword) {
      if (strpos($contentLower, $keyword) !== false) {
        if ($status !== 'spam') {
          $status = 'pending';
        }
        $spamReasons[] = "keyword:$keyword";
        break;
      }
    }

    // --- HEURISTICS: Only applies to GUESTS (Members are trusted) ---
    if (!$isLoggedIn) {
      // 3. Link Density Check
      $linkCount = preg_match_all('/(https?:\/\/|www\.)/i', $content);
      if ($linkCount > 5) {
        $status = 'spam'; // Excessive links = spam
        $spamReasons[] = "spam_links:$linkCount";
      } elseif ($linkCount > 2) {
        if ($status !== 'spam') {
          $status = 'pending';
        }
        $spamReasons[] = "links:$linkCount";
      }

      // 4. All Caps Check (more than 50% caps = suspicious for guests)
      $upperCount = preg_match_all('/[A-Z]/', $content);
      $letterCount = preg_match_all('/[a-zA-Z]/', $content);
      if ($letterCount > 10 && $upperCount / $letterCount > 0.5) {
        if ($status !== 'spam') {
          $status = 'pending';
        }
        $spamReasons[] = 'allcaps';
      }
    }
    // ============================================

    // Log spam detection
    if (!empty($spamReasons)) {
      error_log("Comment flagged ($status): " . implode(', ', $spamReasons));
    }
    // ============================================

    $stmt = $pdo->prepare("INSERT INTO comments (post_id, user_id, parent_id, user_name, user_avatar, content, likes, status, created_at) 
                               VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?)");
    $stmt->execute([
      $postId,
      $userId,
      $parentId,
      $username,
      $userAvatar,
      $content,
      $status,
      date('Y-m-d H:i:s'),
    ]);
    $newId = $pdo->lastInsertId();
    $prefix = $parentId ? 'r-' : 'c-';

    echo json_encode([
      'success' => true,
      'message' => $status === 'approved' ? 'Comment added' : 'Comment submitted for review',
      'id' => $prefix . $newId,
      'status' => $status,
      'source' => 'database',
    ]);
    exit();
  }

  // Handle like/unlike
  if ($action === 'like') {
    $currentUserId = (int) DataBoundary::userText('id');
    if ($currentUserId <= 0) {
      ResponseHelper::sendError('Authentication required to like comments', 401);
    }
    $commentId = isset($input['commentId'])
      ? intval(preg_replace('/[^0-9]/', '', (string) $input['commentId']))
      : 0;
    $delta = isset($input['delta']) ? intval($input['delta']) : 1;
    if (!in_array($delta, [1, -1], true)) {
      ResponseHelper::sendError('Invalid like delta', 400);
    }

    $commentExists = $pdo->prepare('SELECT id FROM comments WHERE id = ?');
    $commentExists->execute([$commentId]);
    if (!DataBoundary::row($commentExists->fetch(PDO::FETCH_ASSOC))) {
      ResponseHelper::sendError('Comment not found', 404);
    }

    $pdo->beginTransaction();

    if ($delta === 1) {
      $likeStmt = $pdo->prepare(
        'INSERT IGNORE INTO comment_likes (comment_id, user_id) VALUES (?, ?)',
      );
      $likeStmt->execute([$commentId, $currentUserId]);
      if ($likeStmt->rowCount() > 0) {
        $stmt = $pdo->prepare('UPDATE comments SET likes = likes + 1 WHERE id = ?');
        $stmt->execute([$commentId]);
      }
    } else {
      $likeStmt = $pdo->prepare('DELETE FROM comment_likes WHERE comment_id = ? AND user_id = ?');
      $likeStmt->execute([$commentId, $currentUserId]);
      if ($likeStmt->rowCount() > 0) {
        $stmt = $pdo->prepare('UPDATE comments SET likes = GREATEST(0, likes - 1) WHERE id = ?');
        $stmt->execute([$commentId]);
      }
    }

    $likesStmt = $pdo->prepare('SELECT likes FROM comments WHERE id = ?');
    $likesStmt->execute([$commentId]);
    $likes = (int) $likesStmt->fetchColumn();
    $pdo->commit();

    echo json_encode([
      'success' => true,
      'message' => 'Like updated',
      'likes' => $likes,
      'liked' => $delta === 1,
      'source' => 'database',
    ]);
    exit();
  }

  // Handle delete
  if ($action === 'delete') {
    $commentId = isset($input['commentId'])
      ? intval(preg_replace('/[^0-9]/', '', (string) $input['commentId']))
      : 0;

    // Owners can delete their own comments; only reviewers may delete another user's.
    $checkOwner = $pdo->prepare('SELECT user_id FROM comments WHERE id = ?');
    $checkOwner->execute([$commentId]);
    $existingComment = DataBoundary::row($checkOwner->fetch(PDO::FETCH_ASSOC));

    if (!$existingComment) {
      ResponseHelper::sendError('Comment not found', 404);
    }

    $isOwner =
      DataBoundary::userText('id') !== '' &&
      (string) $existingComment['user_id'] === DataBoundary::userText('id');
    $canModerateComments = voncms_role_has_capability(
      DataBoundary::userText('role'),
      'comments.moderate',
    );

    if (!$isOwner && !$canModerateComments) {
      ResponseHelper::sendError('Not authorized to delete this comment', 403);
    }

    // Both deletions succeed together, or the outer error handler rolls them back.
    $pdo->beginTransaction();
    // Delete replies first
    $pdo->prepare('DELETE FROM comments WHERE parent_id = ?')->execute([$commentId]);
    // Delete comment
    $pdo->prepare('DELETE FROM comments WHERE id = ?')->execute([$commentId]);
    $pdo->commit();

    echo json_encode(['success' => true, 'message' => 'Comment deleted', 'source' => 'database']);
    exit();
  }

  // Handle status update
  if ($action === 'updateStatus') {
    if (!voncms_role_has_capability(DataBoundary::userText('role'), 'comments.moderate')) {
      ResponseHelper::sendError('Comment moderation requires Admin or Moderator permission.', 403);
    }

    $commentIdValue = $input['commentId'] ?? null;
    if (!is_string($commentIdValue) && !is_int($commentIdValue)) {
      ResponseHelper::sendError('Invalid comment ID', 400);
    }
    $commentIdRaw = trim((string) $commentIdValue);
    if ($commentIdRaw === '' || !ctype_digit($commentIdRaw) || (int) $commentIdRaw <= 0) {
      ResponseHelper::sendError('Invalid comment ID', 400);
    }
    $commentId = (int) $commentIdRaw;

    $status = $input['status'] ?? null;
    if (!is_string($status) || !in_array($status, ['approved', 'pending', 'spam'], true)) {
      ResponseHelper::sendError('Invalid status', 400);
    }

    $pdo->beginTransaction();
    $checkComment = $pdo->prepare('SELECT status FROM comments WHERE id = ? FOR UPDATE');
    $checkComment->execute([$commentId]);
    $existingStatus = $checkComment->fetchColumn();
    if ($existingStatus === false) {
      $pdo->rollBack();
      ResponseHelper::sendError('Comment not found', 404);
    }

    if ((string) $existingStatus === $status) {
      $pdo->commit();
      echo json_encode([
        'success' => true,
        'unchanged' => true,
        'status' => $status,
        'message' => "Comment is already marked as $status",
        'source' => 'database',
      ]);
      exit();
    }

    $stmt = $pdo->prepare('UPDATE comments SET status = ? WHERE id = ?');
    $stmt->execute([$status, $commentId]);
    if ($stmt->rowCount() !== 1) {
      throw new RuntimeException('Comment status update did not affect the expected row.');
    }
    $pdo->commit();

    echo json_encode([
      'success' => true,
      'unchanged' => false,
      'status' => $status,
      'message' => "Comment status set to $status",
      'source' => 'database',
    ]);
    exit();
  }

  // Legacy: Bulk save all comments (for migration from JSON)
  if (isset($input['comments']) && is_array($input['comments'])) {
    $pdo->beginTransaction();
    $count = 0;
    foreach ($input['comments'] as $comment) {
      $postId = isset($comment['postId'])
        ? intval(preg_replace('/[^0-9]/', '', (string) $comment['postId']))
        : 0;
      $userId = isset($comment['userId']) ? $comment['userId'] : null;
      $username = isset($comment['username'])
        ? htmlspecialchars((string) $comment['username'], ENT_QUOTES, 'UTF-8')
        : 'Anonymous';
      $userAvatar = ResponseHelper::scrubAvatarUrl((string) ($comment['userAvatar'] ?? ''));
      $content = isset($comment['content'])
        ? htmlspecialchars((string) $comment['content'], ENT_QUOTES, 'UTF-8')
        : '';
      $likes = isset($comment['likes']) ? intval($comment['likes']) : 0;
      $createdAt = isset($comment['createdAt'])
        ? (string) $comment['createdAt']
        : date('Y-m-d H:i:s');

      $stmt = $pdo->prepare("INSERT INTO comments (post_id, user_id, user_name, user_avatar, content, likes, status, created_at) 
                                   VALUES (?, ?, ?, ?, ?, ?, 'approved', ?)");
      $stmt->execute([$postId, $userId, $username, $userAvatar, $content, $likes, $createdAt]);
      $count++;

      // Handle replies
      if (isset($comment['replies']) && is_array($comment['replies'])) {
        $parentId = $pdo->lastInsertId();
        foreach ($comment['replies'] as $reply) {
          if (!is_array($reply)) {
            ResponseHelper::sendError('Invalid comments migration payload', 400);
          }
          $rPostId = isset($reply['postId'])
            ? intval(preg_replace('/[^0-9]/', '', DataBoundary::inputText($reply['postId'])))
            : $postId;
          $rUserId = isset($reply['userId']) ? $reply['userId'] : null;
          $rUsername = isset($reply['username'])
            ? htmlspecialchars(DataBoundary::inputText($reply['username']), ENT_QUOTES, 'UTF-8')
            : 'Anonymous';
          $rUserAvatar = ResponseHelper::scrubAvatarUrl($reply['userAvatar'] ?? '');
          $rContent = isset($reply['content'])
            ? htmlspecialchars(DataBoundary::inputText($reply['content']), ENT_QUOTES, 'UTF-8')
            : '';
          $rLikes = isset($reply['likes']) ? DataBoundary::inputInt($reply['likes']) : 0;
          $rCreatedAt = isset($reply['createdAt'])
            ? DataBoundary::inputText($reply['createdAt'])
            : date('Y-m-d H:i:s');

          $stmt = $pdo->prepare("INSERT INTO comments (post_id, user_id, parent_id, user_name, user_avatar, content, likes, status, created_at) 
                                           VALUES (?, ?, ?, ?, ?, ?, ?, 'approved', ?)");
          $stmt->execute([
            $rPostId,
            $rUserId,
            $parentId,
            $rUsername,
            $rUserAvatar,
            $rContent,
            $rLikes,
            $rCreatedAt,
          ]);
          $count++;
        }
      }
    }

    $pdo->commit();
    echo json_encode([
      'success' => true,
      'message' => "Migrated $count comments to database",
      'source' => 'database',
    ]);
    exit();
  }

  // Handle other actions? No.
  ResponseHelper::sendError('Unknown action or invalid input', 400);
} catch (Throwable $e) {
  if ($pdo instanceof PDO && $pdo->inTransaction()) {
    $pdo->rollBack();
  }
  if (($action ?? '') === 'like' && voncms_schema_error_requires_repair($e)) {
    ResponseHelper::sendError('Comment likes require Database Repair by the primary admin.', 503);
  }
  ResponseHelper::sendError($e);
}
