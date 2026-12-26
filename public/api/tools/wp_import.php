<?php

require_once __DIR__ . '/../../core/DataBoundary.php';
// Suppress PHP error output that breaks JSON
require_once __DIR__ . '/../../security.php';
require_once __DIR__ . '/../public_cache_helper.php';
require_once __DIR__ . '/../publication_time_helper.php';
require_once __DIR__ . '/../../core/RelatedPostIndex.php';
require_once __DIR__ . '/../content_embed_helper.php';
require_once __DIR__ . '/../content_slug_helper.php';
require_once __DIR__ . '/../../seo_schema_helper.php';
require_once __DIR__ . '/../../seo_response_helper.php';
require_once __DIR__ . '/../redirect_loop_helper.php';
define('VONCMS_WP_IMPORT_CONTEXT', true);
require_once __DIR__ . '/wp_wxr_reader_helper.php';
require_once __DIR__ . '/wp_content_helper.php';
require_once __DIR__ . '/wp_image_helper.php';
sendApiHeaders('POST, OPTIONS');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

const VONCMS_WP_IMPORT_MAX_XML_BYTES = 64 * 1024 * 1024;

if (file_exists(__DIR__ . '/../../von_config.php')) {
  require_once __DIR__ . '/../../von_config.php';
}

debug_log('Import script started');

$configPath = __DIR__ . '/../../von_config.php';
if (!file_exists($configPath)) {
  ResponseHelper::sendError('Server Config Error: Config file not found', 500);
}

require_once $configPath;
// SECURITY: Require Admin Session
SessionManager::requireValidSession();
SessionManager::requirePrimaryAdmin();
CSRFProtection::requireToken();

$importUserId = (int) DataBoundary::userText('id');
$importUsername = trim(DataBoundary::userText('username')) ?: 'Admin';
if (session_status() === PHP_SESSION_ACTIVE) {
  session_write_close();
}

$input = json_decode(CSRFProtection::getRequestBody(), true);
if (!is_array($input)) {
  ResponseHelper::sendError('Invalid JSON payload', 400);
}

$filename = is_string($input['temp_file'] ?? null) ? trim($input['temp_file']) : '';
$batchIndex = filter_var($input['batch_index'] ?? 0, FILTER_VALIDATE_INT);
$limit = filter_var($input['limit'] ?? 10, FILTER_VALIDATE_INT);
$batchIndex = $batchIndex === false ? -1 : $batchIndex;
$limit = $limit === false ? 0 : $limit;
$sourceSiteUrl = normalize_import_url(DataBoundary::inputText($input['source_site_url'] ?? ''));
$sourceBlogUrl = normalize_import_url(DataBoundary::inputText($input['source_blog_url'] ?? ''));

if (!preg_match('/\Awp_import_[a-f0-9]{32}\.xml\z/', $filename)) {
  ResponseHelper::sendError('Invalid temporary import filename', 400);
}

if ($batchIndex < 0 || $batchIndex > 100000 || $limit < 1 || $limit > 50) {
  ResponseHelper::sendError('Invalid import batch parameters', 400);
}

$filePath = __DIR__ . '/../../uploads/temp/' . $filename;
if (!file_exists($filePath)) {
  ResponseHelper::sendError('Temp file not found', 404);
}

$xmlSize = @filesize($filePath);
if ($xmlSize === false || $xmlSize <= 0 || $xmlSize > VONCMS_WP_IMPORT_MAX_XML_BYTES) {
  @unlink($filePath);
  ResponseHelper::sendError('WordPress XML file exceeds the 64MB import limit', 400);
}

// Security: Validate File Extension
$ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
if (strtolower($ext) !== 'xml') {
  ResponseHelper::sendError('Invalid file type. Only XML allowed.', 400);
}

// Helper to get DB connection from global scope (since von_config.php creates $pdo)
/**
 * @return PDO|null
 */
function get_db_connection()
{
  global $pdo;
  if (isset($pdo)) {
    return $pdo;
  }
  return null;
}

$conn = get_db_connection();
if (!$conn) {
  ResponseHelper::sendError('DB Connection Failed', 500);
}
debug_log('DB Connected');

$sourceBaseUrls = collect_source_base_urls($sourceSiteUrl, $sourceBlogUrl);
$targetSiteUrl = get_target_site_url($conn);
$permalinkStructure = get_permalink_structure($conn);

$processed = 0;
$imported = 0;
$skipped = 0;
$localizedMedia = 0;
$errors = [];
$warnings = [];
$batchFailed = false;
$importLock = null;
$reader = null;
$statePath = $filePath . '.state.json';
$GLOBALS['voncms_wp_import_created_media'] = [];

try {
  $importLock = @fopen($filePath . '.lock', 'c+');
  if ($importLock === false || !flock($importLock, LOCK_EX | LOCK_NB)) {
    throw new RuntimeException('This import is already running. Please try again.', 409);
  }
  $fingerprint = hash_file('sha256', $filePath);
  if (is_file($statePath)) {
    if (filesize($statePath) > 16 * 1024 * 1024) {
      throw new RuntimeException(
        'Import checkpoint exceeds its size limit. Rescan a smaller export.',
      );
    }
    $state = voncms_wp_validate_import_state(
      json_decode((string) file_get_contents($statePath), true, 512, JSON_THROW_ON_ERROR),
    );
    if (
      ($state['version'] ?? null) !== 1 ||
      ($state['fingerprint'] ?? '') !== $fingerprint ||
      ($state['target'] ?? '') !== $targetSiteUrl ||
      ($state['permalinks'] ?? '') !== $permalinkStructure
    ) {
      throw new RuntimeException(
        'The import file, target or permalink configuration changed. Rescan before continuing.',
      );
    }
  } else {
    $inspection = voncms_wp_inspect_document($filePath, voncms_wp_item_address(...));
    $state = [
      'version' => 1,
      'fingerprint' => $fingerprint,
      'target' => $targetSiteUrl,
      'permalinks' => $permalinkStructure,
      'inspection' => $inspection,
      'offset' => 0,
      'imported' => 0,
      'skipped' => 0,
      'records' => [],
      'import_complete' => false,
      'links_offset' => 0,
      'warning_count' => 0,
      'missing_media' => 0,
    ];
    voncms_wp_save_import_state($statePath, $state);
  }
  $inspection = $state['inspection'];
  $sourceSiteUrl = $inspection['source_site_url'] ?: $state['source_site_url'] ?? $sourceSiteUrl;
  $sourceBlogUrl = $inspection['source_blog_url'] ?: $state['source_blog_url'] ?? $sourceBlogUrl;
  $sourceBaseUrls = collect_source_base_urls($sourceSiteUrl, $sourceBlogUrl);
  if ($state['import_complete']) {
    $complete = voncms_wp_finalize_links(
      $conn,
      $state,
      $sourceBaseUrls,
      $targetSiteUrl,
      $limit,
      $warnings,
    );
    $state['warning_count'] += count($warnings);
    voncms_wp_save_import_state($statePath, $state);
    voncms_public_cache_clear();
    if ($complete) {
      @unlink($filePath);
      @unlink($statePath);
    }
    echo json_encode([
      'success' => true,
      'phase' => 'links',
      'has_more' => !$complete,
      'processed_in_batch' => 0,
      'imported_in_batch' => 0,
      'skipped_in_batch' => 0,
      'processed_total' => $state['offset'],
      'imported_total' => $state['imported'],
      'skipped_total' => $state['skipped'],
      'next_batch_index' => (int) floor($state['offset'] / $limit),
      'warnings' => $warnings,
      'warning_count' => $state['warning_count'],
      'errors' => [],
      'source_site_url' => $sourceSiteUrl,
      'source_blog_url' => $sourceBlogUrl,
    ]);
    return;
  }
  // XXE Protection - disable external entity loading
  if (PHP_VERSION_ID < 80000 && function_exists('libxml_disable_entity_loader')) {
    call_user_func('libxml_disable_entity_loader', true);
  }
  libxml_use_internal_errors(true);

  // --- PASS 0: Pre-scan attachments to build { wp_post_id -> attachment_url } map ---
  // This is needed because WordPress stores featured images as _thumbnail_id postmeta
  // referencing attachment post IDs, not as <image> tags or <img> in content.
  /** @var array<string, string> $attachmentMap */
  $attachmentMap = $inspection['attachments'];

  $reader = new XMLReader();
  if (!$reader->open($filePath, null, LIBXML_NONET | LIBXML_COMPACT)) {
    throw new Exception("Cannot open XML at $filePath");
  }
  debug_log("XML Reader opened for batch $batchIndex");

  // Skip to correct batch
  $count = 0;
  $startIndex = $state['offset'];

  while (($node = voncms_wp_read_next_item($reader)) !== null) {
    // Process Item
    $dom = new DOMDocument();
    $n = $dom->importNode($node, true);
    $dom->appendChild($n);
    $sxe = simplexml_import_dom($n);
    if (!($sxe instanceof SimpleXMLElement)) {
      throw new RuntimeException('Unable to read the import item.');
    }

    // Safety: Check if namespaces exist
    $wp = voncms_wp_fields($sxe);
    // XML namespace identity is its URI; exporters may choose any prefix (or a default).
    $content = $sxe->children('http://purl.org/rss/1.0/modules/content/');

    $postType = '';
    $postStatus = 'publish';
    $slug = '';
    $date = '';

    // 1. Try WP Format (Namespace)
    if ($wp !== null) {
      $postType = (string) $wp->post_type;
      $postStatus = (string) $wp->status;
      $slug = (string) $wp->post_name;
      $date = (string) $wp->post_date;
    }

    // 2. Try Generic Format (Flat tags)
    if (empty($postType)) {
      if (isset($sxe->post_type)) {
        $postType = (string) $sxe->post_type;
      } elseif ($node->nodeName === 'post') {
        $postType = 'post'; // Implicit
      }

      // Untyped <item> records are not implicit posts; keep scan/import offsets aligned.
      $postStatus =
        $wp !== null
          ? (string) $wp->status
          : (isset($sxe->status)
            ? (string) $sxe->status
            : 'publish');
      $slug = ''; // Generic items have no address, so the title gives one below.

      // Try parsing date
      $date = (string) $sxe->date;
    }

    if (!in_array($postType, ['post', 'page', 'attachment'], true)) {
      continue;
    }

    if ($count < $startIndex) {
      $count++;
      continue;
    }

    if ($processed >= $limit) {
      break;
    }

    // Handle WordPress attachment items (media library entries)
    if ($postType === 'attachment') {
      $count++;
      if ($wp && isset($wp->attachment_url)) {
        $attachmentUrl = (string) $wp->attachment_url;
        // Infer source base URLs from attachment URL if not yet set
        if (empty($sourceBaseUrls) && preg_match('~^https?://~i', $attachmentUrl)) {
          $inferredOrigin = get_url_origin($attachmentUrl);
          if ($inferredOrigin !== '') {
            $sourceBaseUrls = collect_source_base_urls($inferredOrigin, '');
            debug_log("Inferred source base URLs from attachment: $inferredOrigin");
          }
        }
        $uploadBy = $importUserId;
        $missingImages = [];
        $localized = rehost_import_image_url(
          $attachmentUrl,
          $sourceBaseUrls,
          $targetSiteUrl,
          $conn,
          $uploadBy,
          $missingImages,
        );
        if ($localized) {
          $localizedMedia++;
          save_imported_media_text($conn, $localized, voncms_wp_attachment_text($sxe, $wp));
          debug_log("Localized attachment: $attachmentUrl -> $localized");
        } else {
          $state['missing_media'] += count($missingImages);
          debug_log("Skipped attachment: $attachmentUrl");
        }
      }
      $processed++;
      continue;
    }

    if (empty($sourceBaseUrls) && isset($sxe->link)) {
      $inferredSourceUrl = normalize_import_url((string) $sxe->link);
      $sourceBaseUrls = collect_source_base_urls($inferredSourceUrl, '');
      if ($sourceSiteUrl === '') {
        $sourceSiteUrl = get_url_origin($inferredSourceUrl) ?: $inferredSourceUrl;
      }
    }

    // Unsupported types and attachments returned above; only Post/Page reach this block.
    $title = mb_substr(trim((string) $sxe->title), 0, 255);
    if ($postStatus === 'trash') {
      $warnings[] = 'Skipped an item from the WordPress Trash: ' . $title;
      $skipped++;
      $processed++;
      $count++;
      continue;
    }
    $sourceAddress = $slug !== '' ? $slug : $title;
    $slug = voncms_wp_item_address($sourceAddress)['slug'];
    if ($title === '' || $slug === '') {
      $errors[] = 'Skipped an item with an empty title or no supported slug: ' . $title;
      $skipped++;
      $processed++;
      $count++;
      continue;
    }

    $protected = voncms_wp_item_is_protected($sxe);
    $targetStatus = $postStatus === 'publish' && !$protected ? 'published' : 'draft';
    if ($protected) {
      $warnings[] =
        'Password-protected item imported as Draft; WordPress passwords are not transferred: ' .
        $title;
    }
    // An item without a date gets the time of its import, which says nothing about the next one.
    $sourceDate = voncms_wp_source_date($date);
    $date = voncms_wp_import_date($date);

    $sourceSlug = $slug;
    $slug = voncms_wp_available_slug(
      $conn,
      $postType,
      $sourceAddress,
      $title,
      $sourceDate,
      (string) $sxe->link,
      voncms_wp_redirected_items($conn, $postType, (string) $sxe->link, $targetSiteUrl),
      $state['inspection']['addresses'],
      $state['records'],
    );
    $table = $postType === 'post' ? 'posts' : 'pages';
    $existingCategory = $postType === 'post' ? ', category' : '';
    $stmt = $conn->prepare(
      "SELECT id, title, created_at, status{$existingCategory} FROM $table WHERE slug = ?",
    );
    $stmt->execute([$slug]);
    $existing = DataBoundary::row($stmt->fetch(PDO::FETCH_ASSOC));

    // Normalize author logic
    $authorName = $importUsername;
    $authorId = $importUserId;
    $insertedId = $existing ? (string) $existing['id'] : '';
    $category = $existing['category'] ?? 'Uncategorized';
    $encodedContent = '';
    $created = false;

    if ($existing) {
      $skipped++;
      debug_log("Skipped duplicate (Check): $slug");
      if (
        (string) $existing['title'] !== $title ||
        ($sourceDate !== '' && (string) $existing['created_at'] !== $sourceDate)
      ) {
        $warnings[] = "Skipped '$title' because '{$existing['title']}' already uses its address '$slug'.";
      }

      // Self-Healing: Fix invisible posts from previous partial imports
      if ($postType === 'post') {
        $fix = $conn->prepare('UPDATE posts SET author_id = ? WHERE id = ? AND author_id IS NULL');
        $fix->execute([$authorId, $existing['id']]);
        if ($fix->rowCount() > 0) {
          debug_log("Fixed missing author for: $slug");
        }
      } elseif ($postType === 'page') {
        $fix = $conn->prepare('UPDATE pages SET author_id = ? WHERE id = ? AND author_id IS NULL');
        $fix->execute([$authorId, $existing['id']]);
        if ($fix->rowCount() > 0) {
          debug_log("Fixed missing author for: $slug");
        }
      }
    } else {
      if ($slug !== $sourceSlug) {
        $warnings[] = "The address '$sourceSlug' belongs to another item. '$title' was imported as '$slug'.";
      }
      $createdMedia = $GLOBALS['voncms_wp_import_created_media'] ?? [];
      $mediaCheckpoint = is_array($createdMedia) ? count($createdMedia) : 0;
      // Try INSERT. If it fails with duplicate, handle it.
      try {
        // Content fallback: encoded -> content (generic) -> description -> empty
        if ($content && isset($content->encoded)) {
          $rawContent = (string) $content->encoded;
        } elseif (isset($sxe->content)) {
          $rawContent = (string) $sxe->content;
        } else {
          $rawContent = (string) $sxe->description;
        }

        if (strlen($rawContent) > 1048576) {
          throw new RuntimeException(
            'Article exceeds the 1MB editor limit. Split or shorten this item before importing.',
          );
        }
        $metadata = voncms_wp_import_metadata($sxe, $wp, $warnings);
        $missingImages = [];
        $localizedContent = localize_imported_media_references(
          $rawContent,
          $sourceBaseUrls,
          $targetSiteUrl,
          $conn,
          $authorId,
          $missingImages,
        );
        $GLOBALS['voncms_wp_import_current_url'] = (string) $sxe->link;
        try {
          $encodedContent = normalize_imported_content(
            $localizedContent['html'] ?? $rawContent,
            $sourceBaseUrls,
            $targetSiteUrl,
          );
        } finally {
          unset($GLOBALS['voncms_wp_import_current_url']);
        }
        $localizedMedia += (int) ($localizedContent['localized'] ?? 0);

        $category = 'Uncategorized';
        if ($postType === 'post') {
          // Handle Category
          if (isset($sxe->category)) {
            foreach ($sxe->category as $c) {
              // 1. WP Style: Check for domain="category"
              if (isset($c['domain']) && (string) $c['domain'] === 'category') {
                $category = mb_substr(trim((string) $c), 0, 100);
                break;
              }
              // 2. Generic Style: Just take the first <category> tag found if it has no attributes or domain isn't 'post_tag'
              // We wait to see if we find a better one, but keep this as fallback
              if (!isset($c['domain']) && $category === 'Uncategorized') {
                $category = mb_substr(trim((string) $c), 0, 100);
              }
            }
            // If still 'Uncategorized' but we found a fallback, use it (logic simplified above)
          }

          // Image Strategy: 1. _thumbnail_id postmeta (WordPress), 2. <image> Tag, 3. Content Regex
          $imageUrl = '';

          // Strategy 1: Resolve _thumbnail_id from WordPress postmeta
          if ($wp && isset($wp->postmeta) && !empty($attachmentMap)) {
            $thumbnailId = '';
            foreach ($wp->postmeta as $pm) {
              if (isset($pm->meta_key) && (string) $pm->meta_key === '_thumbnail_id') {
                $thumbnailId = trim((string) $pm->meta_value);
                break;
              }
            }
            if ($thumbnailId !== '' && isset($attachmentMap[$thumbnailId])) {
              $featuredImageUrl = $attachmentMap[$thumbnailId];
              $localizedFeaturedImage = rehost_import_image_url(
                $featuredImageUrl,
                $sourceBaseUrls,
                $targetSiteUrl,
                $conn,
                $authorId,
                $missingImages,
              );
              if ($localizedFeaturedImage !== null) {
                $imageUrl = $localizedFeaturedImage;
                $localizedMedia++;
                debug_log("Featured image resolved via _thumbnail_id $thumbnailId -> $imageUrl");
              }
            }
          }

          // Strategy 2: Explicit <image> Tag (Generic XML)
          if (empty($imageUrl) && isset($sxe->image) && !empty($sxe->image)) {
            $localizedFeaturedImage = rehost_import_image_url(
              (string) $sxe->image,
              $sourceBaseUrls,
              $targetSiteUrl,
              $conn,
              $authorId,
              $missingImages,
            );
            if ($localizedFeaturedImage !== null) {
              $imageUrl = $localizedFeaturedImage;
              $localizedMedia++;
            } else {
              $imageUrl = voncms_normalize_public_media_url((string) $sxe->image);
            }
          }

          // Strategy 3: First <img> in content fallback
          if (empty($imageUrl)) {
            $imageUrl = voncms_wp_first_content_image($encodedContent);
          }

          // Insert with author_id AND image_url
          $hasPostPublishedAt = voncms_has_publication_column($conn, 'posts');
          $postPublishedColumn = $hasPostPublishedAt ? ', published_at' : '';
          $postPublishedPlaceholder = $hasPostPublishedAt ? ', ?' : '';
          $insert = $conn->prepare(
            "INSERT INTO posts (title, slug, content, status, author, author_id, category, created_at, updated_at, image_url, excerpt, keywords, meta_description{$postPublishedColumn}) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?{$postPublishedPlaceholder})",
          );
          $postInsertValues = [
            $title,
            $slug,
            $encodedContent,
            $targetStatus,
            $authorName,
            $authorId,
            $category,
            $date,
            $date,
            $imageUrl,
            $metadata['excerpt'],
            $metadata['keywords'],
            $metadata['meta_description'],
          ];
          if ($hasPostPublishedAt) {
            $postInsertValues[] = $targetStatus === 'published' ? $date : null;
          }
          $insertedId = voncms_insert_with_slug_reservation(
            $conn,
            'post',
            $slug,
            $insert,
            $postInsertValues,
          );
          RelatedPostIndex::syncAfterResponse($conn, (int) $insertedId);
          $created = true;
          $imported++;
          debug_log("Imported Post: $title" . ($imageUrl ? ' [Has Image]' : ''));
        } elseif ($postType === 'page') {
          // Insert with author_id
          $hasPagePublishedAt = voncms_has_publication_column($conn, 'pages');
          $pagePublishedColumn = $hasPagePublishedAt ? ', published_at' : '';
          $pagePublishedPlaceholder = $hasPagePublishedAt ? ', ?' : '';
          $insert = $conn->prepare(
            "INSERT INTO pages (title, slug, content, status, author, author_id, created_at, updated_at, excerpt, keywords, meta_description{$pagePublishedColumn}) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?{$pagePublishedPlaceholder})",
          );
          $pageInsertValues = [
            $title,
            $slug,
            $encodedContent,
            $targetStatus,
            $authorName,
            $authorId,
            $date,
            $date,
            $metadata['excerpt'],
            $metadata['keywords'],
            $metadata['meta_description'],
          ];
          if ($hasPagePublishedAt) {
            $pageInsertValues[] = $targetStatus === 'published' ? $date : null;
          }
          $insertedId = voncms_insert_with_slug_reservation(
            $conn,
            'page',
            $slug,
            $insert,
            $pageInsertValues,
          );
          $created = true;
          $imported++;
          debug_log("Imported Page: $title");
        }
        if ($missingImages !== []) {
          $warnings[] = describe_missing_import_images($missingImages, $title);
        }
      } catch (Throwable $e) {
        rollback_imported_media_since($conn, $mediaCheckpoint);
        $duplicate = $conn->prepare(
          "SELECT id, created_at, status{$existingCategory} FROM $table WHERE slug = ?",
        );
        $duplicate->execute([$slug]);
        $racedItem = DataBoundary::row($duplicate->fetch(PDO::FETCH_ASSOC));
        if ($e instanceof PDOException && $e->getCode() == '23000' && $racedItem) {
          // Duplicate detected during INSERT (race condition or check failed)
          $skipped++;
          $existing = $racedItem;
          $insertedId = (string) $racedItem['id'];
          debug_log("Skipped duplicate (Insert Catch): $slug");

          // Run Self-Healing here too
          $table = $postType === 'post' ? 'posts' : 'pages';
          $fix = $conn->prepare(
            "UPDATE $table SET author_id = ? WHERE slug = ? AND author_id IS NULL",
          );
          $fix->execute([$authorId, $slug]);
          if ($fix->rowCount() > 0) {
            debug_log("Fixed missing author for: $slug");
          }
        } else {
          // Actual error
          $errors[] =
            "Import paused at $postType: $title. " .
            ($e instanceof PDOException
              ? 'Database write failed. Check server logs before resuming.'
              : $e->getMessage());
          $batchFailed = true;
          debug_log('Insert Error: ' . $e->getMessage());
        }
      }
    }
    if ($batchFailed) {
      break;
    }
    if ($insertedId !== '') {
      $recordDate = (string) ($existing['created_at'] ?? $date);
      $recordCategory = (string) ($existing['category'] ?? $category);
      $state['records'][(string) $count] = [
        'type' => $postType,
        'id' => $insertedId,
        'slug' => $slug,
        'source' => (string) $sxe->link,
        'path' => build_import_target_path(
          $postType,
          $insertedId,
          $slug,
          $recordDate,
          $recordCategory,
          $permalinkStructure,
        ),
        'hash' => hash('sha256', $encodedContent),
        'created' => $created,
        'public' => $targetStatus === 'published',
      ];
    }

    $processed++;
    $count++;
  }
  $reader->close();

  $hasMore = $processed >= $limit;
  $state['offset'] = $startIndex + $processed;
  $state['imported'] += $imported;
  $state['skipped'] += $skipped;
  $state['import_complete'] = !$hasMore && !$batchFailed;
  if ($state['import_complete'] && $state['missing_media'] > 0) {
    $warnings[] =
      "Could not copy {$state['missing_media']} Media Library " .
      ($state['missing_media'] === 1 ? 'file' : 'files') .
      ' from the old site.';
  }
  $state['warning_count'] += count($warnings);
  $state['source_site_url'] = $sourceSiteUrl;
  $state['source_blog_url'] = $sourceBlogUrl;
  voncms_wp_save_import_state($statePath, $state);
  if ($imported > 0) {
    voncms_public_cache_clear();
  }

  echo json_encode([
    'success' => true,
    'paused' => $batchFailed,
    'phase' => $state['import_complete'] ? 'links' : 'import',
    'batch_index' => $batchIndex,
    'processed_in_batch' => $processed,
    'imported_in_batch' => $imported,
    'skipped_in_batch' => $skipped,
    'total_imported' => $imported,
    'total_skipped' => $skipped,
    'next_batch_index' => (int) floor($state['offset'] / $limit),
    'has_more' => true, // The server checkpoint owns import and final link-resolution cursors.
    'processed_total' => $state['offset'],
    'imported_total' => $state['imported'],
    'skipped_total' => $state['skipped'],
    'errors' => $errors,
    'warnings' => $warnings,
    'warning_count' => $state['warning_count'],
    'localized_media_in_batch' => $localizedMedia,
    'source_site_url' => $sourceSiteUrl,
    'source_blog_url' => $sourceBlogUrl,
    'target_site_url' => $targetSiteUrl,
    'debug_start' => $startIndex,
  ]);
} catch (Throwable $e) {
  error_log('VonCMS WordPress import stopped: ' . $e->getMessage());
  ResponseHelper::sendError(
    $e instanceof PDOException
      ? 'WordPress import paused because a database operation failed.'
      : $e->getMessage(),
    $e->getCode() === 409 ? 409 : 400,
  );
} finally {
  if ($reader instanceof XMLReader) {
    $reader->close();
  }
  if (is_resource($importLock)) {
    flock($importLock, LOCK_UN);
    fclose($importLock);
  }
}
