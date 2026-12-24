<?php

require_once __DIR__ . '/../core/DataBoundary.php';
require_once __DIR__ . '/../core/ContentRevision.php';
/**
 * VonCMS - Get Pages API
 */
require_once __DIR__ . '/../security.php';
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
require_once __DIR__ . '/../search_query_helper.php';
require_once __DIR__ . '/../media_variants.php';
require_once __DIR__ . '/publication_time_helper.php';
require_once __DIR__ . '/role_capability_helper.php';

// Check session
try {
  if (!isset($pdo)) {
    ResponseHelper::sendError('Database not configured', 503);
  }

  // 1.1 Draft pages exposed to unauthenticated users (Fix)
  $hasValidSession = isset($_SESSION['user']) && SessionManager::isValid();
  $currentRole = $hasValidSession ? strtolower(DataBoundary::userText('role')) : '';
  $canReadProtectedPages = voncms_role_has_capability($currentRole, 'pages.read_protected');
  $isAdmin = $canReadProtectedPages;
  if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
  }
  $hasDisplayNameColumn = voncms_has_display_name_column($pdo);
  $authorNameSql = $hasDisplayNameColumn
    ? "COALESCE(NULLIF(u.display_name, ''), u.username)"
    : 'u.username';
  $authorDisplayNameSql = $hasDisplayNameColumn ? 'u.display_name' : 'NULL';
  $whereClauses = [];
  $params = [];

  if (!$isAdmin || DataBoundary::inputText($_GET['view'] ?? '') === 'menu') {
    $whereClauses[] = "p.status = 'published'";
  }

  if (isset($_GET['id']) && $_GET['id'] !== '') {
    if (!preg_match('/^\d+$/', DataBoundary::inputText($_GET['id']))) {
      ResponseHelper::sendError('Page ID must be numeric', 400);
    }
    $whereClauses[] = 'p.id = :id';
    $params[':id'] = DataBoundary::inputText($_GET['id']);
  } elseif (isset($_GET['slug']) && $_GET['slug'] !== '') {
    $requestedSlug = mb_substr(trim(DataBoundary::inputText($_GET['slug'])), 0, 255);
    $whereClauses[] = 'p.slug = :slug';
    $params[':slug'] = $requestedSlug;
  }

  $search = trim(DataBoundary::inputText($_GET['search'] ?? ''));
  if ($search !== '') {
    $search = function_exists('mb_substr')
      ? mb_substr($search, 0, 120, 'UTF-8')
      : substr($search, 0, 120);
  }
  if ($search !== '' && strlen($search) >= 2) {
    $hasFulltextSearch = false;
    $fulltextSearch = voncms_build_required_fulltext_search($search);
    $searchLike = '%' . voncms_escape_like_search($search) . '%';

    try {
      $indexStmt = $pdo->query("SHOW INDEX FROM pages WHERE Key_name = 'ft_title_content'");
      $hasFulltextSearch =
        $indexStmt && DataBoundary::row($indexStmt->fetch(PDO::FETCH_ASSOC)) !== false;
    } catch (Throwable $e) {
      $hasFulltextSearch = false;
    }

    if ($hasFulltextSearch && $fulltextSearch !== '' && strlen($fulltextSearch) >= 2) {
      $whereClauses[] =
        "(p.title LIKE :searchLike ESCAPE '\\\\' OR p.content LIKE :searchLike ESCAPE '\\\\' OR MATCH(p.title, p.content) AGAINST(:searchTerm IN BOOLEAN MODE))";
      $params[':searchTerm'] = $fulltextSearch;
      $params[':searchLike'] = $searchLike;
    } else {
      $whereClauses[] =
        "(p.title LIKE :searchLike ESCAPE '\\\\' OR p.content LIKE :searchContentLike ESCAPE '\\\\')";
      $params[':searchLike'] = $searchLike;
      $params[':searchContentLike'] = $searchLike;
    }
  }

  $statusClause = $whereClauses ? ' WHERE ' . implode(' AND ', $whereClauses) : '';
  $page = isset($_GET['page']) ? max(1, DataBoundary::inputInt($_GET['page'])) : 1;
  $requestedLimit = isset($_GET['limit']) ? DataBoundary::inputInt($_GET['limit']) : 200;
  $limit = max(1, min(200, $requestedLimit));
  $offset = ($page - 1) * $limit;

  // Count total (same WHERE clause as SELECT below)
  $countSql = "SELECT COUNT(*) FROM pages p LEFT JOIN users u ON p.author_id = u.id $statusClause";
  $totalStmt = $pdo->prepare($countSql);
  foreach ($params as $key => $value) {
    $totalStmt->bindValue($key, $value, $key === ':id' ? PDO::PARAM_INT : PDO::PARAM_STR);
  }
  $totalStmt->execute();
  $total = (int) $totalStmt->fetchColumn();

  $publishedAtSql = voncms_publication_column_sql($pdo, 'pages', 'p');
  // Menu Quick Add needs identities and labels, not every Page body.
  $contentSql =
    DataBoundary::inputText($_GET['view'] ?? '') === 'menu' ? "'' AS content" : 'p.content';
  $stmt = $pdo->prepare(
    "SELECT p.id, p.title, p.slug, {$contentSql}, p.excerpt, p.status, p.keywords, p.meta_description, p.author, p.author_id, p.created_at, p.updated_at, {$publishedAtSql}, $authorNameSql as author_name, u.username as author_username, $authorDisplayNameSql as author_display_name
     FROM pages p
     LEFT JOIN users u ON p.author_id = u.id
     $statusClause
     ORDER BY p.created_at DESC, p.id DESC
     LIMIT :limit OFFSET :offset",
  );
  foreach ($params as $key => $value) {
    $stmt->bindValue($key, $value, $key === ':id' ? PDO::PARAM_INT : PDO::PARAM_STR);
  }
  $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
  $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
  $stmt->execute();
  $pages = DataBoundary::rows($stmt->fetchAll(PDO::FETCH_ASSOC));

  // Transform for frontend compatibility (Page interface)
  $isSinglePage =
    (isset($params[':id']) || isset($params[':slug'])) &&
    DataBoundary::inputText($_GET['view'] ?? '') !== 'menu';
  $includeRevision = $isAdmin && $isSinglePage;
  $result = array_map(function ($page) use ($isAdmin, $includeRevision, $isSinglePage) {
    $page = ResponseHelper::normalizeContentAuthor($page);
    $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', DataBoundary::serverString('HTTP_HOST', ''));
    $publicPage = [
      'id' => (string) $page['id'],
      'title' => $page['title'] ?? '',
      'slug' => $page['slug'] ?? '',
      'content' =>
        is_https() && $host && isset($page['content'])
          ? str_replace('http://' . $host, 'https://' . $host, (string) $page['content'])
          : $page['content'] ?? '',
      'excerpt' => $page['excerpt'] ?? '',
      'status' => $page['status'] ?? 'draft',
      'keywords' => $page['keywords'] ?? '',
      'meta_description' => $page['meta_description'] ?? '',
      'created_at' => $page['created_at'] ?? date('Y-m-d H:i:s'),
      'updated_at' => $page['updated_at'] ?? ($page['created_at'] ?? date('Y-m-d H:i:s')),
      'published_at' => $page['published_at'] ?? null,
      'author' => $page['author_name'] ?? '',
      'author_data' => [
        'username' => $page['author_username'] ?? ($page['author_name'] ?? ''),
        'display_name' => $page['author_display_name'] ?? '',
        'hasProfile' => $page['author_has_profile'],
      ],
      'author_id' => $isAdmin && isset($page['author_id']) ? (string) $page['author_id'] : null,
    ];

    if ($includeRevision) {
      $publicPage['contentRevision'] = ContentRevision::forRow('page', $page);
    }
    if ($isSinglePage) {
      $publicPage = voncms_with_content_image_sizes($publicPage, dirname(__DIR__) . '/uploads/');
    }
    return ResponseHelper::shapeContentPayload($publicPage, $isAdmin);
  }, $pages);

  echo json_encode(
    [
      'success' => true,
      'pages' => $result,
      'meta' => [
        'page' => $page,
        'limit' => $limit,
        'total' => $total,
        'totalPages' => ceil($total / $limit) ?: 1,
        'hasMore' => $page * $limit < $total,
      ],
    ],
    JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE,
  );
} catch (Throwable $e) {
  ResponseHelper::sendError($e);
}
