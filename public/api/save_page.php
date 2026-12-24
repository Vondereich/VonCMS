<?php

require_once __DIR__ . '/../core/DataBoundary.php';
require_once __DIR__ . '/../core/ContentMetadata.php';
require_once __DIR__ . '/../core/ContentRevision.php';
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../seo_schema_helper.php';
require_once __DIR__ . '/content_audit_helper.php';
require_once __DIR__ . '/content_embed_helper.php';
require_once __DIR__ . '/content_slug_helper.php';
require_once __DIR__ . '/public_cache_helper.php';
require_once __DIR__ . '/publication_time_helper.php';
require_once __DIR__ . '/redirect_loop_helper.php';
require_once __DIR__ . '/role_capability_helper.php';
sendApiHeaders('POST, OPTIONS');

// Enforce Security
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}

$hasPublishedAtColumn =
  isset($pdo) && $pdo instanceof PDO ? voncms_has_publication_column($pdo, 'pages') : false;
$publishedAtSelect =
  isset($pdo) && $pdo instanceof PDO
    ? voncms_publication_column_sql($pdo, 'pages')
    : 'NULL AS published_at';

SessionManager::requireValidSession();
CSRFProtection::requireToken();

$currentUser = DataBoundary::actor();
$currentRole = strtolower((string) ($currentUser['role'] ?? ''));
$canManagePages = voncms_role_has_capability($currentRole, 'pages.create');

if (!$canManagePages) {
  ResponseHelper::sendError('Page management access required', 403);
}

voncms_apply_site_timezone($pdo ?? null);

$input = json_decode(CSRFProtection::getRequestBody(), true);
if (!is_array($input)) {
  ResponseHelper::sendError('Invalid JSON payload', 400);
}

foreach (
  [
    'id',
    'baseUpdatedAt',
    'title',
    'slug',
    'content',
    'excerpt',
    'metaDescription',
    'meta_description',
    'keywords',
    'status',
  ]
  as $field
) {
  if (array_key_exists($field, $input) && $input[$field] !== null && !is_scalar($input[$field])) {
    ResponseHelper::sendError('Invalid page payload', 400);
  }
}

$clientUpdatedAt = trim((string) ($input['baseUpdatedAt'] ?? ''));
$clientRevision = $input['baseRevision'] ?? null;
if (array_key_exists('baseRevision', $input) && !ContentRevision::isValid($clientRevision)) {
  ResponseHelper::sendError('Invalid content revision. Reload before saving again.', 400);
}

if (!isset($input['title']) || trim((string) $input['title']) === '') {
  ResponseHelper::sendError('Title is required', 400);
}
if (trim((string) ($input['slug'] ?? '')) === '') {
  $input['slug'] = voncms_normalize_ascii_content_slug((string) $input['title']);
  if ($input['slug'] === '') {
    ResponseHelper::sendError('A valid slug is required.', 400);
  }
}

// Content length limit (prevent DoS - max 1MB)
if (isset($input['content']) && strlen((string) $input['content']) > 1048576) {
  ResponseHelper::sendError('Content too large. Maximum 1MB allowed.', 400);
}

// Sanitize input - but preserve fields that should not be HTML encoded
$rawContent = (string) ($input['content'] ?? '');
$rawTitle = (string) ($input['title'] ?? '');
$rawSlug = (string) ($input['slug'] ?? '');
$rawExcerpt = (string) ($input['excerpt'] ?? '');
$rawMeta = (string) ($input['metaDescription'] ?? ($input['meta_description'] ?? ''));
$rawKeywords = (string) ($input['keywords'] ?? '');

if (function_exists('mb_strlen') ? mb_strlen($rawTitle) > 255 : strlen($rawTitle) > 255) {
  ResponseHelper::sendError('Title is too long. Maximum 255 characters allowed.', 400);
}
if (mb_strlen($rawSlug) > 255) {
  ResponseHelper::sendError('Slug is too long. Maximum 255 characters allowed.', 400);
}
if (mb_strlen($rawExcerpt) > 220) {
  ResponseHelper::sendError('Excerpt is too long. Maximum 220 characters allowed.', 400);
}
if (mb_strlen($rawMeta) > 5000 || mb_strlen($rawKeywords) > 255) {
  ResponseHelper::sendError('Page metadata exceeds the allowed length.', 400);
}
$rawKeywords = ContentMetadata::keywords($rawKeywords);
if (mb_strlen($rawKeywords) > 255) {
  ResponseHelper::sendError('Page metadata exceeds the allowed length.', 400);
}

// SECURITY: Match post-save hardening for page content too
if (!SessionManager::isAdmin()) {
  $allowedTags =
    '<h1><h2><h3><h4><h5><h6><p><b><strong><i><em><u><ul><ol><li><a><img><figure><figcaption><iframe><blockquote><pre><code><br><hr><table><thead><tbody><tr><th><td><span><div>';
  $rawContent = strip_tags($rawContent, $allowedTags);
}

try {
  $rawContent = voncms_sanitize_content_iframes($rawContent);
  $rawContent = voncms_sanitize_content_attributes($rawContent);
} catch (InvalidArgumentException $error) {
  ResponseHelper::sendError($error, 400);
} catch (RuntimeException $error) {
  ResponseHelper::sendError($error, 503);
}

if (function_exists('sanitize_input')) {
  $input = sanitize_input($input);
}

$input['content'] = $rawContent;
$input['title'] = $rawTitle;
$input['slug'] = $rawSlug;
$input['excerpt'] = $rawExcerpt;
$input['metaDescription'] = $rawMeta;
$input['meta_description'] = $rawMeta;
$input['keywords'] = $rawKeywords;

// Auto-generate excerpt from content if not provided
if (trim($input['excerpt'] ?? '') === '' && $rawContent !== '') {
  // Match the editor's 200-character Auto Fill target without cutting UTF-8 bytes.
  $input['excerpt'] = voncms_clean_seo_description($rawContent, 200, true);
}

$contentSlugLock = null;
try {
  if (!isset($pdo)) {
    ResponseHelper::sendError('Database not configured', 503);
  }
  $metaDescriptionLimit = ContentMetadata::metaDescriptionLimit($pdo);

  // Use the same namespace lock as Post saves, before taking transaction row locks.
  $contentSlugLock = VonCmsContentSlugLock::acquire($pdo);
  // Start Transaction (Critical for Atomic Slug Check)
  $pdo->beginTransaction();
  $writeTime = date('Y-m-d H:i:s');

  $pageId = $input['id'] ?? null;
  $isUpdate = $pageId && is_numeric($pageId);
  $existingPage = [];

  // Get meta description and keywords
  $metaDescription = $input['meta_description'] ?? '';
  $keywords = $input['keywords'] ?? '';

  if ($isUpdate) {
    // SECURITY: Check ownership before update
    $checkOwner = $pdo->prepare(
      "SELECT id, author_id, status, slug, meta_description, updated_at, title, content, excerpt, keywords, created_at, {$publishedAtSelect} FROM pages WHERE id = ? FOR UPDATE",
    );
    $checkOwner->execute([$pageId]);
    $existingPage = DataBoundary::row($checkOwner->fetch(PDO::FETCH_ASSOC));

    if (!$existingPage) {
      ResponseHelper::sendError('Page not found', 404);
    }

    $isOwner = $existingPage['author_id'] == $currentUser['id'];
    $isAdminOrModerator = voncms_role_has_capability($currentRole, 'pages.edit_any');

    if (!$isOwner && !$isAdminOrModerator) {
      ResponseHelper::sendError('Not authorized to edit this page', 403);
    }

    if (
      !ContentMetadata::metaDescriptionAllowed(
        $rawMeta,
        isset($existingPage['meta_description'])
          ? DataBoundary::inputText($existingPage['meta_description'])
          : null,
        $metaDescriptionLimit,
      )
    ) {
      $pdo->rollBack();
      ResponseHelper::sendError(
        "Meta description is limited to {$metaDescriptionLimit} characters.",
        400,
      );
    }

    if (
      $clientRevision !== null &&
      !hash_equals(ContentRevision::forRow('page', $existingPage), $clientRevision)
    ) {
      $pdo->rollBack();
      ResponseHelper::sendError('Content changed in another tab. Reload before saving again.', 409);
    }

    // Timestamp fallback is only for older clients without a content revision.
    if (
      $clientRevision === null &&
      $clientUpdatedAt !== '' &&
      !empty($existingPage['updated_at'])
    ) {
      $clientTimestamp = strtotime($clientUpdatedAt);
      $serverTimestamp = strtotime((string) $existingPage['updated_at']);
      if (
        $clientTimestamp !== false &&
        $serverTimestamp !== false &&
        $serverTimestamp > $clientTimestamp
      ) {
        $pdo->rollBack();
        http_response_code(409);
        echo json_encode([
          'success' => false,
          'error' => 'Content changed in another tab. Reload before saving again.',
        ]);
        exit();
      }
    }
  }

  // Preserve unchanged saved slugs and the existing Unicode Page API contract.
  if (
    ($existingPage['slug'] ?? null) !== $rawSlug &&
    preg_match('/^[\x00-\x7F]*$/D', $rawSlug) === 1
  ) {
    $input['slug'] = voncms_normalize_ascii_content_slug($rawSlug);
    if ($input['slug'] === '') {
      $pdo->rollBack();
      $contentSlugLock->release();
      ResponseHelper::sendError('A valid slug is required.', 400);
    }
  }

  // Test the effective slug under the shared lock, including after normalization.
  $checkSlug = $pdo->prepare('SELECT id FROM pages WHERE slug = ? AND id != ? FOR UPDATE');
  $checkSlug->execute([$input['slug'], $pageId ?? 0]);
  if ($checkSlug->fetch()) {
    $input['slug'] .= '-' . time();
  }

  if (voncms_content_slug_conflicts($pdo, 'page', $input['slug'])) {
    $pdo->rollBack();
    $contentSlugLock->release();
    ResponseHelper::sendError(
      'This slug is already reserved by a post. Choose a different slug.',
      409,
    );
  }

  if ($isUpdate) {
    $status = $input['status'] ?? 'draft';
    $validStatuses = ['published', 'draft', 'archived'];
    if (!in_array($status, $validStatuses, true)) {
      $status = 'draft';
    }

    if (
      voncms_should_store_public_slug_redirect(
        (string) ($existingPage['status'] ?? ''),
        $status,
        false,
        (string) ($existingPage['slug'] ?? ''),
        (string) $input['slug'],
      )
    ) {
      try {
        $newPage = $existingPage;
        $newPage['slug'] = $input['slug'];
        $redirectPaths = voncms_page_slug_redirect_paths(
          $existingPage,
          $newPage,
          voncms_get_redirect_loop_base_path($pdo),
        );
        if ($redirectPaths !== null) {
          $redirectConflict = voncms_store_permalink_redirect($pdo, $redirectPaths);
          if ($redirectConflict !== null) {
            $pdo->rollBack();
            ResponseHelper::sendError(
              $redirectConflict === 'target'
                ? 'The new page permalink already has a redirect. Review that rule before changing the slug.'
                : 'The old page permalink already has a redirect. Review that rule before changing the slug.',
              409,
            );
          }
        }
      } catch (Throwable $redirectError) {
        if ($pdo->inTransaction()) {
          $pdo->rollBack();
        }
        $isDuplicate =
          $redirectError instanceof PDOException && (string) $redirectError->getCode() === '23000';
        ResponseHelper::sendError(
          $isDuplicate
            ? 'A redirect for this page permalink appeared while saving. Review the redirects and try again.'
            : 'Could not verify or save the page permalink redirect. The page was not changed.',
          $isDuplicate ? 409 : 503,
        );
      }
    }

    // Update existing page
    // Match the CMS-local first-publication convention without rewriting old dates.
    $publishedAtAssignment = $hasPublishedAtColumn
      ? "published_at = CASE WHEN :publish_now = 1 AND published_at IS NULL THEN :publication_now ELSE published_at END,\n            "
      : '';
    $stmt = $pdo->prepare("UPDATE pages SET 
            title = :title, 
            slug = :slug, 
            content = :content, 
            excerpt = :excerpt, 
            status = :status, 
            keywords = :keywords,
            meta_description = :meta_description,
            {$publishedAtAssignment}
            updated_at = :modified_now
        WHERE id = :id");

    $updateParams = [
      'title' => $input['title'],
      'slug' => $input['slug'],
      'content' => $input['content'] ?? '',
      'excerpt' => $input['excerpt'] ?? '',
      'status' => $status,
      'keywords' => $keywords,
      'modified_now' => $writeTime,
      'meta_description' => $metaDescription,
      'id' => $pageId,
    ];
    if ($hasPublishedAtColumn) {
      $updateParams['publish_now'] = $status === 'published' ? 1 : 0;
      $updateParams['publication_now'] = $writeTime;
    }
    $stmt->execute($updateParams);

    try {
      $oldStatus = strtolower((string) ($existingPage['status'] ?? ''));
      $newStatus = $status;
      $summary =
        $oldStatus !== '' && $oldStatus !== $newStatus
          ? sprintf(
            'Page updated: status changed from %s to %s',
            ucfirst($oldStatus),
            ucfirst($newStatus),
          )
          : 'Page updated';

      voncms_record_content_audit($pdo, 'page', (int) $pageId, 'update', $currentUser, $summary, [
        'title' => (string) ($input['title'] ?? ''),
        'old_status' => $oldStatus,
        'new_status' => $newStatus,
        'old_slug' => (string) ($existingPage['slug'] ?? ''),
        'new_slug' => (string) ($input['slug'] ?? ''),
      ]);
    } catch (Throwable $auditError) {
      error_log('VonCMS Audit Update: ' . $auditError->getMessage());
    }

    // Commit Transaction
    $savedUpdatedAt = date('Y-m-d H:i:s');
    $savedUpdatedAtStmt = $pdo->prepare(
      "SELECT id, author_id, status, slug, meta_description, updated_at, title, content, excerpt, keywords, created_at, {$publishedAtSelect} FROM pages WHERE id = ?",
    );
    $savedUpdatedAtStmt->execute([$pageId]);
    $savedTimestamps = DataBoundary::row($savedUpdatedAtStmt->fetch(PDO::FETCH_ASSOC));
    $savedTimestamps = is_array($savedTimestamps) ? $savedTimestamps : [];
    $savedUpdatedAt = (string) ($savedTimestamps['updated_at'] ?? null ?: $savedUpdatedAt);
    $savedPublishedAt = $savedTimestamps['published_at'] ?? null;
    $savedRevision = ContentRevision::forRow('page', $savedTimestamps);

    $pdo->commit();
    $contentSlugLock->release();
    voncms_public_cache_clear('page');

    if (ob_get_length()) {
      ob_clean();
    }
    echo json_encode([
      'success' => true,
      'message' => 'Page updated',
      'keywords' => $keywords,
      'id' => (string) $pageId,
      'slug' => $input['slug'],
      'status' => $status,
      'published_at' => $savedPublishedAt,
      'publishedAt' => $savedPublishedAt,
      'updated_at' => $savedUpdatedAt,
      'updatedAt' => $savedUpdatedAt,
      'contentRevision' => $savedRevision,
    ]);
  } else {
    if (!ContentMetadata::metaDescriptionAllowed($rawMeta, null, $metaDescriptionLimit)) {
      $pdo->rollBack();
      ResponseHelper::sendError(
        "Meta description is limited to {$metaDescriptionLimit} characters.",
        400,
      );
    }
    // Insert new page
    $publishedAtColumn = $hasPublishedAtColumn ? ', published_at' : '';
    $publishedAtValue = $hasPublishedAtColumn
      ? ', CASE WHEN :publish_now = 1 THEN :publication_now ELSE NULL END'
      : '';
    $stmt = $pdo->prepare(
      "INSERT INTO pages (title, slug, content, excerpt, status, keywords, meta_description, author_id{$publishedAtColumn}, created_at, updated_at) VALUES (:title, :slug, :content, :excerpt, :status, :keywords, :meta_description, :author_id{$publishedAtValue}, :created_now, :modified_now)",
    );
    $status = $input['status'] ?? 'draft';
    $validStatuses = ['published', 'draft', 'archived'];
    if (!in_array($status, $validStatuses, true)) {
      $status = 'draft';
    }

    $insertParams = [
      'title' => $input['title'],
      'slug' => $input['slug'],
      'content' => $input['content'] ?? '',
      'excerpt' => $input['excerpt'] ?? '',
      'status' => $status,
      'keywords' => $keywords,
      'meta_description' => $metaDescription,
      'author_id' => $currentUser['id'],
      'created_now' => $writeTime,
      'modified_now' => $writeTime,
    ];
    if ($hasPublishedAtColumn) {
      $insertParams['publish_now'] = $status === 'published' ? 1 : 0;
      $insertParams['publication_now'] = $writeTime;
    }
    $stmt->execute($insertParams);

    $newId = $pdo->lastInsertId();

    try {
      voncms_record_content_audit(
        $pdo,
        'page',
        (int) $newId,
        'create',
        $currentUser,
        sprintf('Page created as %s', ucfirst($status)),
        [
          'title' => (string) ($input['title'] ?? ''),
          'new_status' => $status,
          'new_slug' => (string) ($input['slug'] ?? ''),
        ],
      );
    } catch (Throwable $auditError) {
      error_log('VonCMS Audit Create: ' . $auditError->getMessage());
    }

    // Commit Transaction
    $savedUpdatedAt = date('Y-m-d H:i:s');
    $savedUpdatedAtStmt = $pdo->prepare(
      "SELECT id, author_id, status, slug, meta_description, updated_at, title, content, excerpt, keywords, created_at, {$publishedAtSelect} FROM pages WHERE id = ?",
    );
    $savedUpdatedAtStmt->execute([$newId]);
    $savedTimestamps = DataBoundary::row($savedUpdatedAtStmt->fetch(PDO::FETCH_ASSOC));
    $savedTimestamps = is_array($savedTimestamps) ? $savedTimestamps : [];
    $savedUpdatedAt = (string) ($savedTimestamps['updated_at'] ?? null ?: $savedUpdatedAt);
    $savedPublishedAt = $savedTimestamps['published_at'] ?? null;
    $savedRevision = ContentRevision::forRow('page', $savedTimestamps);

    $pdo->commit();
    $contentSlugLock->release();
    voncms_public_cache_clear('page');

    if (ob_get_length()) {
      ob_clean();
    }
    echo json_encode([
      'success' => true,
      'message' => 'Page created',
      'keywords' => $keywords,
      'id' => (string) $newId,
      'slug' => $input['slug'],
      'status' => $status,
      'published_at' => $savedPublishedAt,
      'publishedAt' => $savedPublishedAt,
      'updated_at' => $savedUpdatedAt,
      'updatedAt' => $savedUpdatedAt,
      'contentRevision' => $savedRevision,
    ]);
  }
} catch (Exception $e) {
  // Rollback on error
  if (isset($pdo) && $pdo->inTransaction()) {
    $pdo->rollBack();
  }
  $contentSlugLock?->release();
  if ($e instanceof PDOException && (int) ($e->errorInfo[1] ?? 0) === 1062) {
    ResponseHelper::sendError('Slug already exists. Choose a different slug and save again.', 409);
  }
  ResponseHelper::sendError($e);
}
