<?php
/**
 * VonCMS - File Upload API
 * Uploads images to /uploads/ folder with optional folder structure
 * Also saves to media database table for persistence
 */

// 1. Load Security Layer FIRST
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/role_capability_helper.php';

// 2. Send Headers immediately
sendApiHeaders('POST, OPTIONS');

// 3. Exit for Preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

// 4. Load Database Config LAST
if (file_exists(__DIR__ . '/../von_config.php')) {
  require_once __DIR__ . '/../von_config.php';
}

require_once __DIR__ . '/../media_variants.php';
require_once __DIR__ . '/ImageProcessor.php';
require_once __DIR__ . '/media/LocationMetadata.php';
require_once __DIR__ . '/../core/SettingsStorage.php';
require_once __DIR__ . '/../core/media-storage/MediaOffloadService.php';
voncms_apply_site_timezone($pdo ?? null);

function voncms_build_cdn_media_url(string $cdnUrl, string $relativePath): string
{
  $cdnBase = rtrim($cdnUrl, '/');
  $relativePath = ltrim($relativePath, '/');

  if (preg_match('#/uploads$#i', parse_url($cdnBase, PHP_URL_PATH) ?: '')) {
    return $cdnBase . '/' . $relativePath;
  }

  return $cdnBase . '/uploads/' . $relativePath;
}

/**
 * @param array<int, mixed> $paths
 */
function voncms_cleanup_failed_media_upload(array $paths, ?string $registrySource = null): void
{
  foreach (array_unique(array_filter($paths, 'is_string')) as $path) {
    if ($path !== '' && is_file($path)) {
      @unlink($path);
    }
  }

  if ($registrySource !== null && $registrySource !== '') {
    voncms_unregister_generated_media_variants_for_source($registrySource);
  }
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

// Enforce Security
SessionManager::requireValidSession();
if (!voncms_role_has_capability(DataBoundary::userText('role'), 'media.access')) {
  ResponseHelper::sendError('Media access required', 403);
}
CSRFProtection::requireToken();

if (!isset($_FILES['file'])) {
  ResponseHelper::sendError('No file uploaded', 400);
}

$file = $_FILES['file'];
if (
  !is_array($file) ||
  !is_int($file['error'] ?? null) ||
  !is_string($file['tmp_name'] ?? null) ||
  !is_string($file['name'] ?? null) ||
  !is_int($file['size'] ?? null)
) {
  ResponseHelper::sendError('Invalid image upload data.', 400);
}
$baseUploadDir = dirname(__DIR__) . '/uploads/'; // Standardised to __DIR__ based resolution

$uploadError = $file['error'];
if ($uploadError !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
  ResponseHelper::sendError('The image upload did not complete successfully.', 400);
}

// All upload callers share the saved storage preference, including editor/system images.
$settingsFile = dirname(__DIR__) . '/data/site_settings.json';
$allSettings = is_file($settingsFile)
  ? json_decode((string) file_get_contents($settingsFile), true)
  : [];
$allSettings = is_array($allSettings) ? $allSettings : [];
// Committed DB preferences own uploads; the private mirror is only an availability fallback.
if (isset($pdo) && $pdo instanceof PDO) {
  try {
    $committedSettings = voncms_read_settings_mirror($pdo);
    $allSettings['media'] = is_array($committedSettings['media'] ?? null)
      ? $committedSettings['media']
      : [];
  } catch (Throwable $settingsError) {
    error_log('VonCMS media: committed settings unavailable; using compatibility mirror.');
  }
}
$savedMedia = is_array($allSettings['media'] ?? null) ? $allSettings['media'] : [];
$savedStorage = is_array($savedMedia['storage'] ?? null) ? $savedMedia['storage'] : [];
$folderStructure = $_POST['folderStructure'] ?? ($savedStorage['folderStructure'] ?? 'year_month');

// Determine upload directory based on folder structure setting
$relativeDirectory = $folderStructure === 'year_month' ? date('Y/m/') : '';
if ($folderStructure === 'year_month') {
  $uploadDir = $baseUploadDir . $relativeDirectory;

  // Auto-detect base URL
  $scriptDir = dirname(DataBoundary::serverString('SCRIPT_NAME'));
  // dirname($scriptDir) gets us to /VonCMS/ (parent of api)
  $parentBase = dirname($scriptDir);
  // Fix backslashes for Windows
  $parentBase = str_replace('\\', '/', $parentBase);
  // Prevent double slash (which creates protocol-relative URL //uploads)
  $parentBase = rtrim($parentBase, '/');

  $urlPrefix = $parentBase . '/uploads/' . $relativeDirectory;
} else {
  // Flat structure
  $uploadDir = $baseUploadDir;

  // Auto-detect base URL (same logic as above)
  $scriptDir = dirname(DataBoundary::serverString('SCRIPT_NAME'));
  $parentBase = dirname($scriptDir);
  $parentBase = str_replace('\\', '/', $parentBase);
  // Prevent double slash
  $parentBase = rtrim($parentBase, '/');

  $urlPrefix = $parentBase . '/uploads/';
}

// Validate file type with matching server-sniffed MIME and extension pairs.
$extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
$rawSystemImageType = $_POST['systemImageType'] ?? '';
$rawUploadContext = $_POST['context'] ?? '';
$systemImageType = is_string($rawSystemImageType) ? trim($rawSystemImageType) : '';
$isSystemUpload = is_string($rawUploadContext) && $rawUploadContext === 'system';
$standardImageTypes = [
  'jpg' => ['image/jpeg'],
  'jpeg' => ['image/jpeg'],
  'png' => ['image/png'],
  'gif' => ['image/gif'],
  'webp' => ['image/webp'],
  'ico' => ['image/x-icon', 'image/vnd.microsoft.icon'],
];
$systemImageTypes = [
  'logo' => [
    ...$standardImageTypes,
    'svg' => ['image/svg+xml', 'application/xml', 'text/xml', 'text/plain'],
  ],
  'favicon' => [
    'png' => ['image/png'],
    'ico' => ['image/x-icon', 'image/vnd.microsoft.icon'],
  ],
  'ogImage' => [
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png' => ['image/png'],
  ],
  'ogImageSquare' => [
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png' => ['image/png'],
  ],
];

if ($isSystemUpload && !isset($systemImageTypes[$systemImageType])) {
  ResponseHelper::sendError('Invalid system image type.', 400);
}
$allowedImageTypes = $isSystemUpload ? $systemImageTypes[$systemImageType] : $standardImageTypes;
$isSvgLogo = $isSystemUpload && $systemImageType === 'logo' && $extension === 'svg';
if ($isSvgLogo) {
  SessionManager::requireAdmin();
}

// Server-side MIME sniffing
$finfo = finfo_open(FILEINFO_MIME_TYPE);
$realMime = $finfo ? finfo_file($finfo, $file['tmp_name']) : false;

if (
  !is_string($realMime) ||
  !isset($allowedImageTypes[$extension]) ||
  !in_array($realMime, $allowedImageTypes[$extension], true)
) {
  ResponseHelper::sendError('Invalid or mismatched image file type.', 400);
}

// Validate file size (max 10MB)
$maxSize = 10 * 1024 * 1024; // 10MB
if ($file['size'] > $maxSize) {
  ResponseHelper::sendError('File too large. Maximum size is 10MB.', 400);
}

if ($isSvgLogo) {
  require_once __DIR__ . '/media/SvgLogo.php';
  try {
    $svgBytes = file_get_contents($file['tmp_name'], false, null, 0, SvgLogo::MAX_BYTES + 1);
    if (!is_string($svgBytes)) {
      throw new RuntimeException('Unable to read SVG logo.');
    }
    $safeSvg = SvgLogo::sanitize($svgBytes);
    // Never move unvalidated XML into the public uploads directory, even briefly.
    if (file_put_contents($file['tmp_name'], $safeSvg, LOCK_EX) !== strlen($safeSvg)) {
      throw new RuntimeException('Unable to prepare SVG logo.');
    }
    $realMime = 'image/svg+xml';
  } catch (InvalidArgumentException $error) {
    ResponseHelper::sendError($error->getMessage(), 400);
  } catch (Throwable $error) {
    ResponseHelper::sendError(
      'SVG logo processing unavailable. Check PHP DOM and mbstring support.',
      503,
    );
  }
} else {
  $imageInfo = @getimagesize($file['tmp_name']);
  if ($imageInfo === false || empty($imageInfo[0]) || empty($imageInfo[1])) {
    ResponseHelper::sendError('The uploaded file is not a readable image.', 400);
  }
}

// A rejected upload must not create filesystem entries.
if (!is_dir($uploadDir) && !@mkdir($uploadDir, 0755, true) && !is_dir($uploadDir)) {
  ResponseHelper::sendError('Upload storage is unavailable.', 503);
}

// Generate unique filename (preserve original extension)
$extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
$originalName = pathinfo($file['name'], PATHINFO_FILENAME);
// Sanitize original name
$safeName = preg_replace('/[^a-zA-Z0-9_-]/', '', $originalName) ?? '';
$safeName = substr($safeName, 0, 50); // Limit length
$filename = $safeName . '_' . uniqid() . '.' . $extension;
$targetPath = $uploadDir . $filename;

if (move_uploaded_file($file['tmp_name'], $targetPath)) {
  // Ensure uploaded file is world-readable (Apache needs 0644, not 0600 from restrictive umask)
  @chmod($targetPath, 0644);

  // ========================================
  // IMAGE PROCESSING
  // ========================================
  $processResult = null;

  // Load media optimization settings
  $mediaSettings = [
    'enabled' => false, // Match fresh-install and Settings defaults.
    'maxWidth' => 1920,
    'maxHeight' => 1080,
    'quality' => 85,
    'convertToWebP' => false,
    'generateResponsiveVariants' => true,
    'responsiveWidths' => voncms_get_responsive_widths(1920),
  ];

  // CDN URL for prefixing
  $cdnUrl = null;

  // Reuse the same settings snapshot used to choose the upload directory.
  if ($allSettings !== []) {
    if (is_array($savedMedia['optimization'] ?? null)) {
      $opt = $savedMedia['optimization'];
      $enabled = $opt['enabled'] ?? false;
      $mediaSettings['enabled'] = filter_var($enabled, FILTER_VALIDATE_BOOLEAN);
      $mediaSettings['maxWidth'] = is_numeric($opt['maxWidth'] ?? null)
        ? (int) $opt['maxWidth']
        : 1920;
      $mediaSettings['maxHeight'] = is_numeric($opt['maxHeight'] ?? null)
        ? (int) $opt['maxHeight']
        : 1080;
      // Convert compressionLevel (low/medium/high) to numeric quality
      $mediaSettings['compressionLevel'] = is_string($opt['compressionLevel'] ?? null)
        ? $opt['compressionLevel']
        : 'medium';
      $qualityMap = ['low' => 90, 'medium' => 75, 'high' => 60];
      $mediaSettings['quality'] = is_numeric($opt['quality'] ?? null)
        ? (int) $opt['quality']
        : $qualityMap[$mediaSettings['compressionLevel']] ?? 85;
      $mediaSettings['convertToWebP'] = filter_var(
        $opt['convertToWebP'] ?? false,
        FILTER_VALIDATE_BOOLEAN,
      );
    }
    // Get CDN URL if configured
    if (is_string($savedStorage['cdnUrl'] ?? null) && $savedStorage['cdnUrl'] !== '') {
      $configuredCdnUrl = rtrim($savedStorage['cdnUrl'], '/');
      $configuredCdnScheme = strtolower((string) parse_url($configuredCdnUrl, PHP_URL_SCHEME));
      if (
        filter_var($configuredCdnUrl, FILTER_VALIDATE_URL) !== false &&
        in_array($configuredCdnScheme, ['http', 'https'], true)
      ) {
        $cdnUrl = $configuredCdnUrl;
      }
    }
  }

  if (($_POST['context'] ?? '') === 'system') {
    $mediaSettings['skipAbsolute'] = true;
    $mediaSettings['convertToWebP'] = false;
    $mediaSettings['generateResponsiveVariants'] = false;
  }

  $mediaSettings['responsiveWidths'] = voncms_get_responsive_widths($mediaSettings['maxWidth']);

  // Privacy does not depend on compression, GD availability or the pixel budget.
  if (!$isSvgLogo) {
    try {
      VonCmsLocationMetadata::cleanFile($targetPath, $realMime);
    } catch (RuntimeException $error) {
      voncms_cleanup_failed_media_upload([$targetPath]);
      ResponseHelper::sendError(
        'Image metadata could not be cleaned safely. Please export the image again.',
        400,
      );
    }
  }

  // Process image if GD available and optimization enabled
  $webpUrl = null;
  $responsiveVariantStatus = !empty($mediaSettings['generateResponsiveVariants'])
    ? 'not_processed'
    : 'disabled';
  $responsiveVariantMessage = '';
  if (!$isSvgLogo && ImageProcessor::isGdAvailable() && $mediaSettings['enabled']) {
    $processor = new ImageProcessor($mediaSettings);
    // Only these exact names can be created for this newly moved upload.
    $processingSources = [$targetPath];
    if ($mediaSettings['convertToWebP'] && $extension !== 'webp') {
      $processingSources[] =
        dirname($targetPath) . '/' . pathinfo($targetPath, PATHINFO_FILENAME) . '.webp';
    }
    $processingPaths = $processingSources;
    if ($mediaSettings['generateResponsiveVariants']) {
      foreach ($processingSources as $sourcePath) {
        foreach ($mediaSettings['responsiveWidths'] as $width) {
          $processingPaths[] = voncms_build_responsive_variant_relative_path($sourcePath, $width);
        }
      }
    }
    $ownedProcessingPaths = array_values(
      array_filter(
        $processingPaths,
        static fn(string $path): bool => $path === $targetPath ||
          (!file_exists($path) && !is_link($path)),
      ),
    );
    try {
      $processResult = $processor->processUpload($targetPath);
    } catch (Throwable $e) {
      foreach ($processingSources as $sourcePath) {
        if (in_array($sourcePath, $ownedProcessingPaths, true)) {
          voncms_cleanup_failed_media_upload($ownedProcessingPaths, $sourcePath);
        }
      }
      error_log('Image processing stopped safely: ' . get_class($e));
      ResponseHelper::sendError('Image processing failed safely. Please try another image.', 422);
    }
    if (empty($processResult['success'])) {
      voncms_cleanup_failed_media_upload(
        array_merge(
          [$targetPath, $processResult['processed'] ?? '', $processResult['webpPath'] ?? ''],
          array_values($processResult['responsiveVariants'] ?? []),
        ),
        $targetPath,
      );
      ResponseHelper::sendError(
        $processResult['message'] ?? 'Image processing failed safely.',
        422,
      );
    }
    $responsiveVariantStatus =
      $processResult['responsiveVariantStatus'] ?? $responsiveVariantStatus;
    $responsiveVariantMessage =
      $processResult['responsiveVariantMessage'] ?? $responsiveVariantMessage;

    // Get WebP URL if converted
    if (!empty($processResult['webpPath'])) {
      $webpFilename = basename($processResult['webpPath']);
      $webpUrl = $urlPrefix . $webpFilename;

      // Absolute Conversion Support
      // If the processor replaced the original file, update our pointers
      if (
        !empty($processResult['convertedToWebP']) &&
        $processResult['processed'] === $processResult['webpPath']
      ) {
        $filename = $webpFilename;
        $targetPath = $processResult['processed'];
        $extension = 'webp';
        $realMime = 'image/webp';
      }
    }
  }
  // ========================================

  // Get file size for response (after processing)
  $size = filesize($targetPath);
  $sizeFormatted =
    $size >= 1048576
      ? number_format($size / 1048576, 2) . ' MB'
      : number_format($size / 1024, 2) . ' KB';

  // Build relative path for storage
  $relativePath = $relativeDirectory . $filename;

  // Save to database (if available)
  $mediaId = null;
  if (isset($pdo)) {
    // Save to Database
    try {
      // Check if media table exists
      $tableCheck = $pdo->query("SHOW TABLES LIKE 'media'");
      if ($tableCheck->rowCount() > 0) {
        $uploadedAt = date('Y-m-d H:i:s');
        $stmt = $pdo->prepare(
          'INSERT INTO media (filename, filepath, filetype, filesize, uploaded_by, alt_text, caption, uploaded_at, created_at)
           VALUES (:filename, :filepath, :filetype, :filesize, :user_id, :alt, :caption, :uploaded_at, :created_at)',
        );
        $stmt->execute([
          'filename' => $filename,
          'filepath' => 'uploads/' . $relativePath,
          'filetype' => $realMime,
          'filesize' => $size,
          'user_id' => DataBoundary::userText('id'),
          'alt' => pathinfo($filename, PATHINFO_FILENAME),
          'caption' => pathinfo($filename, PATHINFO_FILENAME),
          'uploaded_at' => $uploadedAt,
          'created_at' => $uploadedAt,
        ]);
        $mediaId = $pdo->lastInsertId();
      }
    } catch (Exception $e) {
      // CRITICAL: Database insert failed.
      // We must DELETE the uploaded file to prevent "Orphaned Files" (Disk Usage Leak)
      voncms_cleanup_failed_media_upload(
        array_merge(
          [$targetPath, $processResult['webpPath'] ?? ''],
          array_values($processResult['responsiveVariants'] ?? []),
        ),
        $targetPath,
      );
      ResponseHelper::sendError($e);
    }
  }

  // The upload is complete and usable here. Sending it to remote storage has its own time
  // limit; an image that is not sent stays local and waits for Settings > Media > Storage.
  $remote = null;
  if (!$isSystemUpload && !$isSvgLogo && isset($pdo) && (int) $mediaId > 0) {
    try {
      $offload = VonCmsMediaOffloadConfig::read($pdo);
      if ($offload !== null && $offload['enabled'] === 1) {
        // Do not hold the user's other requests while the image is being sent.
        session_write_close();
        $uploadsDirectory = dirname(__DIR__) . '/uploads/';
        if (
          VonCmsMediaOffloadService::send(
            $pdo,
            (int) $mediaId,
            $relativePath,
            $uploadsDirectory,
            microtime(true) + 20,
          )
        ) {
          $remote = VonCmsMediaOffloadService::active($pdo, $relativePath);
          if ($remote !== null && $offload['remove_local'] === 1) {
            VonCmsMediaOffloadService::removeLocalCopies($pdo, $relativePath, $uploadsDirectory);
          }
        }
      }
    } catch (Throwable $error) {
      error_log('VonCMS media storage: image kept on this server: ' . $error->getMessage());
    }
  }

  // Build final URL with optional CDN prefix
  $finalUrl = $urlPrefix . $filename;
  $finalImageSrcSet = null;
  if ($remote !== null) {
    $finalUrl = $remote['delivery_url'];
    if ($webpUrl !== null && $extension === 'webp') {
      $webpUrl = $finalUrl;
    }
  } elseif ($cdnUrl !== null) {
    // CDN URL configured - prefix all URLs
    $finalUrl = voncms_build_cdn_media_url($cdnUrl, $relativePath);
    if ($webpUrl !== null) {
      $webpRelativeDir = dirname($relativePath);
      if ($webpRelativeDir === '.' || $webpRelativeDir === DIRECTORY_SEPARATOR) {
        $webpRelativeDir = '';
      }
      $webpRelativePath =
        ($webpRelativeDir !== ''
          ? rtrim(str_replace('\\', '/', $webpRelativeDir), '/') . '/'
          : '') . basename((string) (parse_url($webpUrl, PHP_URL_PATH) ?: $webpUrl));
      $webpUrl = voncms_build_cdn_media_url($cdnUrl, $webpRelativePath);
    }
  }
  if (!empty($mediaSettings['generateResponsiveVariants'])) {
    $responsiveImage = voncms_build_responsive_image_data(
      $finalUrl,
      dirname(__DIR__) . '/uploads/',
      $mediaSettings['responsiveWidths'],
    );
    $finalImageSrcSet = $responsiveImage['srcSet'] ?? null;
  }
  if (
    !empty($mediaSettings['generateResponsiveVariants']) &&
    empty($finalImageSrcSet) &&
    $responsiveVariantStatus === 'not_processed'
  ) {
    $responsiveVariantStatus = 'fallback_original';
    $responsiveVariantMessage =
      'Responsive variants were not generated; original optimized image is being served.';
  }
  $responsiveVariantFallback = $responsiveVariantStatus === 'fallback_original';
  @unlink(dirname(__DIR__) . '/data/storage_usage.json');
  if ($responsiveVariantFallback) {
    error_log('Responsive variant generation fallback: ' . $relativePath);
  }
  echo json_encode([
    'success' => true,
    'url' => $finalUrl,
    'webpUrl' => $webpUrl,
    'imageSrcSet' => $finalImageSrcSet,
    'responsiveVariantStatus' => $responsiveVariantStatus,
    'responsiveVariantMessage' => $responsiveVariantMessage,
    'responsiveVariantFallback' => $responsiveVariantFallback,
    'filename' => $filename,
    'path' => $relativePath,
    'size' => $sizeFormatted,
    'type' => 'image',
    'extension' => $extension,
    'uploadedAt' => date('Y-m-d'),
    'id' => $mediaId,
    'cdnEnabled' => $remote !== null || $cdnUrl !== null,
    'mediaStorage' => $remote !== null ? 'r2' : 'local',
    'processed' =>
      $processResult !== null
        ? [
          'resized' => $processResult['resized'] ?? false,
          'compressed' => $processResult['compressed'] ?? false,
          'convertedToWebP' => $processResult['convertedToWebP'] ?? false,
          'responsiveVariantStatus' => $responsiveVariantStatus,
          'responsiveVariantMessage' => $responsiveVariantMessage,
        ]
        : null,
  ]);
} else {
  ResponseHelper::sendError('Failed to move uploaded file', 500);
}
