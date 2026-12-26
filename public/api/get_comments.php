<?php

require_once __DIR__ . '/../core/DataBoundary.php';
/**
 * VonCMS - Get Comments API
 * Returns all comments from database
 */
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/role_capability_helper.php';
sendApiHeaders('GET, OPTIONS');

// Handle preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  http_response_code(405);
  echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
  exit();
}

if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}
voncms_apply_site_timezone($pdo ?? null);

// Check database connection
if (!isset($pdo)) {
  ResponseHelper::sendError('Database not configured', 503);
}

try {
  // Get filter and pagination params
  $postId = isset($_GET['post_id']) ? (int) DataBoundary::inputText($_GET['post_id']) : null;
  $flat = isset($_GET['flat']) && $_GET['flat'] === 'true';
  $status = isset($_GET['status']) ? trim(DataBoundary::inputText($_GET['status'])) : '';
  $search = isset($_GET['search'])
    ? mb_substr(trim(DataBoundary::inputText($_GET['search'])), 0, 120)
    : '';
  $profileUserId = isset($_GET['user_id']) ? trim(DataBoundary::inputText($_GET['user_id'])) : '';
  $profileUsername = isset($_GET['user']) ? trim(DataBoundary::inputText($_GET['user'])) : '';
  $limit = isset($_GET['limit']) ? max(1, min(100, DataBoundary::inputInt($_GET['limit']))) : 10;
  $page = isset($_GET['page']) ? max(1, DataBoundary::inputInt($_GET['page'])) : 1;
  $allowedStatuses = ['approved', 'pending', 'spam'];
  if (!in_array($status, $allowedStatuses, true)) {
    $status = '';
  }

  // 1. Get Total Count (for hasMore logic)
  $countParams = [];
  $where = [];

  if ($postId) {
    $where[] = 'c.post_id = ?';
    $countParams[] = $postId;
  }

  // Security: Only staff can see pending/spam comments
  $isStaff = SessionManager::isStaff();
  $isPrimaryAdmin = SessionManager::isPrimaryAdmin();
  $includePostContext =
    $flat &&
    !$postId &&
    $isStaff &&
    voncms_role_has_capability(DataBoundary::userText('role'), 'posts.read_any_protected');
  $readerId = (int) DataBoundary::userText('id');
  if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
  }

  // Authorization is captured above; count and list queries no longer hold the session lock.
  if (!$isStaff) {
    $where[] = "c.status = 'approved'";
    // Approval of a reply does not make its hidden parent public.
    $where[] =
      "(c.parent_id IS NULL OR c.parent_id = 0 OR EXISTS (SELECT 1 FROM comments parent WHERE parent.id = c.parent_id AND parent.status = 'approved'))";
    $where[] =
      "EXISTS (SELECT 1 FROM posts p WHERE p.id = c.post_id AND (p.status = 'published' OR p.status IS NULL) AND (p.scheduled_at IS NULL OR p.scheduled_at <= ?))";
    $countParams[] = date('Y-m-d H:i:s');
  } elseif ($flat && !$postId && $status !== '' && $search === '') {
    $where[] = 'c.status = ?';
    $countParams[] = $status;
  }

  if ($flat && !$postId && $search !== '') {
    $escapedSearch = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $search);
    $searchLike = '%' . $escapedSearch . '%';
    $where[] = "(c.content LIKE ? ESCAPE '\\\\' OR c.user_name LIKE ? ESCAPE '\\\\')";
    $countParams[] = $searchLike;
    $countParams[] = $searchLike;
  }

  if ($flat && !$postId && $profileUserId !== '' && preg_match('/^\d+$/', $profileUserId)) {
    $where[] = 'c.user_id = ?';
    $countParams[] = $profileUserId;
  } elseif (
    $flat &&
    !$postId &&
    $profileUsername !== '' &&
    preg_match('/^[a-zA-Z0-9_.-]+$/', $profileUsername)
  ) {
    $where[] = 'c.user_name = ?';
    $countParams[] = $profileUsername;
  }

  $whereSql = !empty($where) ? ' WHERE ' . implode(' AND ', $where) : '';

  $countStmt = $pdo->prepare('SELECT COUNT(*) FROM comments c' . $whereSql);
  $countStmt->execute($countParams);
  $totalComments = (int) $countStmt->fetchColumn();
  $totalPages = max(1, (int) ceil($totalComments / $limit));
  if ($page > $totalPages) {
    $page = $totalPages;
  }
  $offset = ($page - 1) * $limit;

  // 2. Fetch Paginated Comments
  // Fetch ALL comments with user email (via JOIN)
  $orderBy =
    $flat && !$postId
      ? ' ORDER BY c.created_at DESC, c.id DESC'
      : ' ORDER BY c.created_at ASC, c.id ASC';
  $postFields = $includePostContext
    ? ', p.id AS linked_post_id, p.title AS linked_post_title, p.slug AS linked_post_slug,
        p.category AS linked_post_category, p.created_at AS linked_post_created_at,
        p.status AS linked_post_status, p.scheduled_at AS linked_post_scheduled_at'
    : '';
  $postJoin = $includePostContext ? ' LEFT JOIN posts p ON p.id = c.post_id' : '';
  $query =
    "SELECT c.id, c.post_id AS postId, c.user_id AS userId, c.parent_id AS parentId, 
                     c.user_name AS username, c.user_avatar AS userAvatar, c.content, c.likes, c.status, 
                     c.created_at AS createdAt,
                     u.email AS user_email,
                     u.avatar AS user_live_avatar" .
    $postFields .
    " FROM comments c
              LEFT JOIN users u ON c.user_id = u.id" .
    $postJoin .
    $whereSql .
    $orderBy .
    " LIMIT $limit OFFSET $offset";

  $stmt = $pdo->prepare($query);

  // Bind parameters for WHERE clause
  foreach ($countParams as $idx => $val) {
    $stmt->bindValue($idx + 1, $val);
  }

  $stmt->execute();
  $allComments = DataBoundary::rows($stmt->fetchAll(PDO::FETCH_ASSOC));

  // Signed-in readers see their own likes on any device.
  $likedIds = null;
  if ($postId && $readerId > 0 && $allComments) {
    try {
      $likedStmt = $pdo->prepare(
        'SELECT comment_id FROM comment_likes WHERE user_id = ? AND comment_id IN (' .
          implode(',', array_fill(0, count($allComments), '?')) .
          ')',
      );
      $likedStmt->execute([$readerId, ...array_column($allComments, 'id')]);
      $likedIds = array_fill_keys(
        array_map(
          static fn(mixed $id): string => DataBoundary::inputText($id),
          DataBoundary::column($likedStmt->fetchAll(PDO::FETCH_COLUMN)),
        ),
        true,
      );
    } catch (PDOException $e) {
      // Comments stay readable until Database Repair creates the like table.
    }
  }

  // 2. Process comments into a lookup map
  $commentMap = [];
  foreach ($allComments as $c) {
    $id = (string) $c['id'];
    // Only a linked account's current avatar is eligible; legacy guest URLs are not emitted.
    $email = $isStaff && isset($c['user_email']) ? $c['user_email'] : '';
    $emailHash = $email ? hash('sha256', strtolower(trim((string) $email))) : '';

    $commentAvatar = $c['user_live_avatar'] ?? '';

    $commentMap[$id] = [
      'id' => ($c['parentId'] ? 'r-' : 'c-') . $id,
      'dbId' => $c['id'],
      'postId' => (string) $c['postId'],
      'userId' => $c['userId'],
      'hasProfile' => !empty($c['userId']),
      'parentId' => $c['parentId'],
      'username' => $c['username'],
      'userAvatar' => ResponseHelper::scrubAvatarUrl($commentAvatar),
      'emailHash' => $emailHash,
      'content' => $c['content'],
      'likes' => (int) $c['likes'],
      'status' => $c['status'] ?? 'approved',
      'createdAt' => $c['createdAt'],
      'replies' => [],
    ];
    if ($likedIds !== null) {
      $commentMap[$id]['liked'] = isset($likedIds[$id]);
    }

    if ($includePostContext) {
      $commentMap[$id]['post'] =
        $c['linked_post_id'] === null
          ? null
          : [
            'id' => (string) $c['linked_post_id'],
            'title' => html_entity_decode(
              (string) $c['linked_post_title'],
              ENT_QUOTES | ENT_HTML5,
              'UTF-8',
            ),
            'slug' => (string) ($c['linked_post_slug'] ?? ''),
            'category' => (string) ($c['linked_post_category'] ?? ''),
            'createdAt' => (string) ($c['linked_post_created_at'] ?? ''),
            'isPublic' =>
              ($c['linked_post_status'] === null || $c['linked_post_status'] === 'published') &&
              ($c['linked_post_scheduled_at'] === null ||
                $c['linked_post_scheduled_at'] <= date('Y-m-d H:i:s')),
          ];
    }

    $commentMap[$id] = ResponseHelper::shapeCommentPayload(
      $commentMap[$id],
      $isStaff,
      $isPrimaryAdmin,
    );
  }

  // 4. Build Tree or return Flat list
  if ($flat) {
    // Flat pages let public post comments append safely without re-sending prior pages.
    echo json_encode([
      'comments' => array_values($commentMap),
      'meta' => [
        'total' => (int) $totalComments,
        'page' => $page,
        'limit' => $limit,
        'totalPages' => $totalPages,
        'hasMore' => $page * $limit < $totalComments,
      ],
      'success' => true,
    ]);
    exit();
  }

  $tree = [];
  // Use a separate tracker for root comments in this batch
  $rootComments = [];

  foreach ($commentMap as $id => &$comment) {
    $parentId = $comment['parentId'] ?? null;
    $parentKey = is_scalar($parentId) ? (string) $parentId : '';
    if ($parentId && isset($commentMap[$parentKey])) {
      if (!is_array($commentMap[$parentKey]['replies'] ?? null)) {
        $commentMap[$parentKey]['replies'] = [];
      }
      $commentMap[$parentKey]['replies'][] = &$comment;
    } else {
      // It's a root comment in this batch (or orphan from previous page parent)
      $rootComments[] = &$comment;
    }
  }

  echo json_encode([
    'comments' => $rootComments,
    'meta' => [
      'total' => (int) $totalComments,
      'page' => $page,
      'limit' => $limit,
      'totalPages' => $totalPages,
      'hasMore' => $page * $limit < $totalComments,
    ],
    'success' => true,
  ]);
} catch (Exception $e) {
  ResponseHelper::sendError($e);
}
