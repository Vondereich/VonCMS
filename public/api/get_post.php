<?php

require_once __DIR__ . '/../core/DataBoundary.php';
require_once __DIR__ . '/../core/ContentRevision.php';
/**
 * VonCMS - Get Single Post API
 * Fetch a single post by ID or slug
 */

require_once __DIR__ . '/../security.php';
global $pdo;
require_once __DIR__ . '/role_capability_helper.php';
sendApiHeaders('GET, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  http_response_code(405);
  echo json_encode(['success' => false, 'message' => 'Method Not Allowed']);
  exit();
}

ob_start(); // Buffer output to prevent warnings from corrupting JSON
if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}
require_once __DIR__ . '/../media_variants.php';
require_once __DIR__ . '/../content_metrics_helper.php';
require_once __DIR__ . '/../scheduler_helper.php';
require_once __DIR__ . '/publication_time_helper.php';

$id = isset($_GET['id']) ? trim(DataBoundary::inputText($_GET['id'])) : null;
$slug = isset($_GET['slug']) ? trim(DataBoundary::inputText($_GET['slug'])) : null;

if ($slug !== null && mb_strlen($slug) > 255) {
  ResponseHelper::sendError('Post slug is too long', 400);
}

if ($id !== null && $id !== '' && !preg_match('/^\d+$/', $id)) {
  ResponseHelper::sendError('Post ID must be numeric; use slug parameter for slugs', 400);
}

if (($id === null || $id === '') && ($slug === null || $slug === '')) {
  ResponseHelper::sendError('ID or slug required', 400);
}

if (!($pdo instanceof PDO)) {
  ResponseHelper::sendError('Database not configured', 503);
}

try {
  voncms_apply_site_timezone($pdo);
  $hasDisplayNameColumn = voncms_has_display_name_column($pdo);
  $authorNameSql = $hasDisplayNameColumn
    ? "COALESCE(NULLIF(u.display_name, ''), u.username)"
    : 'u.username';
  $authorDisplayNameSql = $hasDisplayNameColumn ? 'u.display_name' : 'NULL';

  $isAdmin = SessionManager::isAdmin();
  $hasValidSession = isset($_SESSION['user']) && SessionManager::isValid();
  $currentRole = $hasValidSession ? strtolower(DataBoundary::userText('role')) : '';
  $canReadAnyProtectedPost = voncms_role_has_capability($currentRole, 'posts.read_any_protected');
  $canReadOwnProtectedPost = voncms_role_has_capability($currentRole, 'posts.read_own_protected');
  $canReadProtectedPost = $canReadAnyProtectedPost || $canReadOwnProtectedPost;
  $mustOwnProtectedPost = $canReadOwnProtectedPost && !$canReadAnyProtectedPost;
  $currentUserId = DataBoundary::userText('id');
  $currentTimestamp = date('Y-m-d H:i:s');

  // Keep dashboard behavior practical: when admin opens edit view, due scheduled posts are advanced.
  if ($canReadProtectedPost) {
    voncms_run_scheduler_if_due($pdo, dirname(__DIR__) . '/data/scheduler.lock');
  }

  $publicStatusClause =
    "(p.status = 'published' OR p.status IS NULL) AND (p.scheduled_at IS NULL OR p.scheduled_at <= ?)";
  if ($canReadProtectedPost && $mustOwnProtectedPost) {
    $statusClause = " AND (($publicStatusClause) OR p.author_id = ?)";
  } elseif ($canReadProtectedPost) {
    $statusClause = '';
  } else {
    $statusClause = " AND $publicStatusClause";
  }

  if ($id !== null && $id !== '') {
    $sql =
      "SELECT p.*, 
            p.created_at AS createdAt, p.updated_at AS updatedAt, p.scheduled_at AS scheduledAt,
            $authorNameSql AS author_name,
            u.username AS author_username,
            $authorDisplayNameSql AS author_display_name,
            u.avatar AS author_avatar
            FROM posts p
            LEFT JOIN users u ON p.author_id = u.id
            WHERE p.id = ?" . $statusClause;
    $stmt = $pdo->prepare($sql);
    $params = [(int) $id];
    if (!$canReadProtectedPost || $mustOwnProtectedPost) {
      $params[] = $currentTimestamp;
    }
    if ($canReadProtectedPost && $mustOwnProtectedPost) {
      $params[] = $currentUserId;
    }
    $stmt->execute($params);
  } else {
    $sql =
      "SELECT p.*, 
            p.created_at AS createdAt, p.updated_at AS updatedAt, p.scheduled_at AS scheduledAt,
            $authorNameSql AS author_name,
            u.username AS author_username,
            $authorDisplayNameSql AS author_display_name,
            u.avatar AS author_avatar
            FROM posts p
            LEFT JOIN users u ON p.author_id = u.id
            WHERE p.slug = ?" . $statusClause;
    $stmt = $pdo->prepare($sql);
    $params = [$slug];
    if (!$canReadProtectedPost || $mustOwnProtectedPost) {
      $params[] = $currentTimestamp;
    }
    if ($canReadProtectedPost && $mustOwnProtectedPost) {
      $params[] = $currentUserId;
    }
    $stmt->execute($params);
  }

  $row = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));

  if (!$row) {
    ResponseHelper::sendError('Post not found', 404);
  }

  // Fetching content is not a view event. track_monolithic.php owns post/page view counters.

  $normalized = ResponseHelper::normalizeContentAuthor(array_change_key_case($row, CASE_LOWER));

  $authorName = $normalized['author_name'] ?? ($normalized['author'] ?? '');
  $authorUsername = $normalized['author_username'] ?? ($normalized['author'] ?? $authorName);
  $authorDisplayName = $normalized['author_display_name'] ?? '';
  $authorAvatar = ResponseHelper::scrubAvatarUrl($normalized['author_avatar'] ?? '');
  // Keep an absent creation date absent so clients can use the canonical slug fallback.
  $createdAt = $normalized['created_at'] ?? ($normalized['createdat'] ?? '');
  $updatedAt = $normalized['updated_at'] ?? ($normalized['updatedat'] ?? $createdAt);
  $scheduledAt = $normalized['scheduled_at'] ?? ($normalized['scheduledat'] ?? null);
  $publishedAt = $normalized['published_at'] ?? ($normalized['publishedat'] ?? null);

  $readTime = voncms_calculate_read_time((string) ($normalized['content'] ?? ''));

  $imagePath = (string) ($normalized['image_url'] ?? '');
  $responsiveImage = voncms_build_responsive_image_data($imagePath, dirname(__DIR__) . '/uploads/');

  $post = [
    'id' => (string) ($normalized['id'] ?? ''),
    'title' => $normalized['title'] ?? '',
    'slug' => $normalized['slug'] ?? '',
    'content' => $normalized['content'] ?? '',
    'excerpt' =>
      $normalized['excerpt'] ??
      (isset($normalized['content'])
        ? mb_substr(strip_tags((string) $normalized['content']), 0, 200, 'UTF-8')
        : ''),
    'readTime' => $readTime,
    'status' => $normalized['status'] ?? 'published',
    'category' => $normalized['category'] ?? 'Uncategorized',
    'views' => (int) ($normalized['views'] ?? 0),
    'image' => ResponseHelper::scrubUrl($imagePath),
    'imageSrcSet' => $responsiveImage['srcSet'],

    'author' => $authorName,
    'author_data' => [
      'username' => $authorUsername,
      'display_name' => $authorDisplayName,
      'avatar' => $authorAvatar,
      'hasProfile' => $normalized['author_has_profile'],
    ],
    'author_id' => $normalized['author_id'] ?? null,

    'created_at' => $createdAt,
    'updated_at' => $updatedAt,
    'scheduled_at' => $scheduledAt,
    'published_at' => $publishedAt,

    'keywords' => $normalized['keywords'] ?? '',
    'meta_description' => $normalized['meta_description'] ?? '',
  ];

  if ($canReadProtectedPost) {
    $post['contentRevision'] = ContentRevision::forRow('post', $normalized);
  }
  $post = ResponseHelper::shapeContentPayload($post, $isAdmin);

  if (isset($post['content']) && is_https()) {
    $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', DataBoundary::serverString('HTTP_HOST', ''));
    if ($host) {
      $post['content'] = str_replace(
        'http://' . $host,
        'https://' . $host,
        (string) DataBoundary::scalar($post['content']),
      );
    }
  }

  $post = voncms_with_content_image_sizes($post, dirname(__DIR__) . '/uploads/');

  echo json_encode(
    [
      'success' => true,
      'post' => $post,
    ],
    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
  );
} catch (Throwable $e) {
  ResponseHelper::sendError($e);
}
