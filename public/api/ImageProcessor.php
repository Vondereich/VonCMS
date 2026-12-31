<?php

if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}
/**
 * VonCMS - Image Processor
 *
 * Handles image resize, compression, and optional WebP conversion.
 * Uses PHP GD library for image manipulation.
 *
 * @package VonCMS
 */

// Prevent direct access
if (
  is_string($_SERVER['PHP_SELF'] ?? null) &&
  basename($_SERVER['PHP_SELF']) === basename(__FILE__)
) {
  die('Direct access not allowed');
}

require_once __DIR__ . '/../media_variants.php';
require_once __DIR__ . '/media/LocationMetadata.php';

/**
 * @phpstan-type Settings array{enabled: bool, maxWidth: int, maxHeight: int, quality: int, convertToWebP: bool, generateResponsiveVariants: bool, responsiveWidths: array<int,int>, skipAbsolute?: bool, compressionLevel?: string}
 * @phpstan-type Result array{success: bool, original: string, processed: string, resized: bool, compressed: bool, message: string, responsiveVariants: array<int,string>, responsiveVariantStatus: string, responsiveVariantMessage: string, convertedToWebP?: bool, webpPath?: string}
 */
class ImageProcessor
{
  /** @var array<string,int> Supported MIME types */
  private const SUPPORTED_TYPES = [
    'image/jpeg' => IMAGETYPE_JPEG,
    'image/png' => IMAGETYPE_PNG,
    'image/gif' => IMAGETYPE_GIF,
    'image/webp' => IMAGETYPE_WEBP,
  ];

  private const MAX_PROCESSING_PIXELS = 50000000;

  /** Copies that the last generateResponsiveVariants() call could not write. */
  public int $failedCopies = 0;

  /** @var Settings Default settings */
  private array $settings;

  /**
   * Constructor
   *
   * @param array{enabled?: bool, maxWidth?: int, maxHeight?: int, quality?: int, convertToWebP?: bool, generateResponsiveVariants?: bool, responsiveWidths?: array<int,int>, skipAbsolute?: bool, compressionLevel?: string} $settings Media optimization settings
   */
  public function __construct(array $settings = [])
  {
    $this->settings = array_merge(
      [
        'enabled' => true,
        'maxWidth' => 1920,
        'maxHeight' => 1080,
        'quality' => 85,
        'convertToWebP' => false,
        'generateResponsiveVariants' => true,
        'responsiveWidths' => [480, 768, 960, 1920],
      ],
      $settings,
    );
  }

  /**
   * Process an uploaded image file
   *
   * @param string $filePath Absolute path to uploaded file
   * @return Result Result with processed file info
   */
  public function processUpload(string $filePath): array
  {
    $result = [
      'success' => false,
      'original' => $filePath,
      'processed' => $filePath,
      'resized' => false,
      'compressed' => false,
      'message' => '',
      'responsiveVariants' => [],
      'responsiveVariantStatus' => empty($this->settings['generateResponsiveVariants'])
        ? 'disabled'
        : 'not_processed',
      'responsiveVariantMessage' => '',
    ];

    // Validate file exists
    if (!file_exists($filePath)) {
      $result['message'] = 'File not found.';
      return $result;
    }

    // Get image info
    $imageInfo = @getimagesize($filePath);
    if ($imageInfo === false) {
      $result['message'] = 'Unable to read image dimensions.';
      return $result;
    }

    $mimeType = $imageInfo['mime'];
    $originalWidth = $imageInfo[0];
    $originalHeight = $imageInfo[1];

    // Check if supported type
    if (!isset(self::SUPPORTED_TYPES[$mimeType])) {
      $result['success'] = true;
      $result['message'] = 'Unsupported image type, saved as-is.';
      return $result;
    }

    try {
      VonCmsLocationMetadata::cleanFile($filePath, $mimeType);
    } catch (RuntimeException $error) {
      $result['message'] = $error->getMessage();
      return $result;
    }
    if (!$this->settings['enabled']) {
      $result['success'] = true;
      $result['message'] = 'Optimization disabled; location metadata removed without re-encoding.';
      return $result;
    }

    // GD only decodes a GIF's first frame. Preserve GIF bytes and animation.
    // Without EXIF support, preserve JPEG orientation metadata rather than flattening it.
    if (
      $mimeType === 'image/gif' ||
      ($mimeType === 'image/jpeg' && !function_exists('exif_read_data'))
    ) {
      $result['success'] = true;
      $result['message'] = 'Original image preserved for animation or orientation compatibility.';
      $result['responsiveVariantStatus'] = 'fallback_original';
      return $result;
    }

    if (!self::hasProcessingMemoryBudget($originalWidth, $originalHeight)) {
      $result['success'] = true;
      $result['message'] =
        'Image saved as-is because processing would exceed the safe memory budget.';
      $result['responsiveVariantStatus'] = 'fallback_original';
      $result['responsiveVariantMessage'] =
        'Responsive processing was skipped to protect server memory.';
      return $result;
    }

    // Create image resource from file
    $sourceImage = $this->createImageFromFile($filePath, $mimeType);
    if ($sourceImage === null) {
      $result['message'] = 'Failed to create image resource.';
      return $result;
    }

    $originalWidth = imagesx($sourceImage);
    $originalHeight = imagesy($sourceImage);

    // Preserve transparency for PNG/GIF/WebP
    if ($mimeType !== 'image/jpeg') {
      imagealphablending($sourceImage, false);
      imagesavealpha($sourceImage, true);
    }

    // Calculate new dimensions (maintain aspect ratio)
    $maxWidth = (int) $this->settings['maxWidth'];
    $maxHeight = (int) $this->settings['maxHeight'];

    $newWidth = $originalWidth;
    $newHeight = $originalHeight;
    $needsResize = false;

    if ($originalWidth > $maxWidth || $originalHeight > $maxHeight) {
      $ratio = min($maxWidth / $originalWidth, $maxHeight / $originalHeight);
      $newWidth = max(1, (int) round($originalWidth * $ratio));
      $newHeight = max(1, (int) round($originalHeight * $ratio));
      $needsResize = true;
    }

    // Resize if needed
    if ($needsResize) {
      $resizedImage = $this->resizeImage(
        $sourceImage,
        $originalWidth,
        $originalHeight,
        $newWidth,
        $newHeight,
      );
      if ($resizedImage !== null) {
        $sourceImage = $resizedImage;
        unset($resizedImage);
        $result['resized'] = true;
      }
    }

    // Convert to WebP if enabled and supported
    $convertToWebP = $this->settings['convertToWebP'] ?? false;
    $webpPath = null;

    if ($convertToWebP && function_exists('imagewebp') && $mimeType !== 'image/webp') {
      // Generate WebP version with same name but .webp extension
      $pathInfo = pathinfo($filePath);
      $webpPath = ($pathInfo['dirname'] ?? '.') . '/' . $pathInfo['filename'] . '.webp';

      $quality = (int) $this->settings['quality'];
      $webpSuccess = imagewebp($sourceImage, $webpPath, $quality);

      clearstatcache(true, $webpPath);
      if ($webpSuccess && (int) @filesize($webpPath) === 0) {
        // Never replace the original with an empty conversion.
        @unlink($webpPath);
        $webpSuccess = false;
      }

      if ($webpSuccess) {
        $result['convertedToWebP'] = true;
        $result['webpPath'] = $webpPath;

        // Ensure WebP file is world-readable (Apache needs 0644, not 0600 from restrictive umask)
        @chmod($webpPath, 0644);

        // Absolute Conversion (Replace original with WebP)
        // Skip deletion if it's a "System Asset" (Logo/Favicon) requiring max compatibility
        $skipAbsolute = $this->settings['skipAbsolute'] ?? false;
        if (!$skipAbsolute) {
          @unlink($filePath);
          $filePath = $webpPath;
          $mimeType = 'image/webp';
          $result['processed'] = $filePath;
        }
      }
    }

    // Save processed image (with compression) - keep original format too
    $quality = (int) $this->settings['quality'];
    $saveSuccess = $this->saveImage($sourceImage, $filePath, $mimeType, $quality);
    unset($sourceImage);

    if ($saveSuccess) {
      $result['compressed'] = true;
      $result['success'] = true;
      $result['message'] = 'Image processed successfully.';
    } else {
      $result['message'] = 'Failed to save processed image.';
    }

    if (!empty($this->settings['generateResponsiveVariants']) && $result['success']) {
      $responsiveWidths = $this->settings['responsiveWidths'] ?? [];
      $result['responsiveVariants'] = $this->generateResponsiveVariants(
        $filePath,
        $responsiveWidths,
      );

      if (!empty($result['responsiveVariants'])) {
        $result['responsiveVariantStatus'] = 'generated';
        $result['responsiveVariantMessage'] = 'Responsive variants generated.';
      } else {
        $candidateWidths = array_values(
          array_filter(array_map('intval', $responsiveWidths), function ($width) {
            return $width > 0;
          }),
        );
        $smallestWidth = !empty($candidateWidths) ? min($candidateWidths) : 0;
        if ($smallestWidth > 0 && $originalWidth <= $smallestWidth) {
          $result['responsiveVariantStatus'] = 'not_needed';
          $result['responsiveVariantMessage'] =
            'Source image is already smaller than the responsive floor.';
        } else {
          $result['responsiveVariantStatus'] = 'fallback_original';
          $result['responsiveVariantMessage'] =
            'Responsive variant generation failed; original optimized image is being served.';
        }
      }
    }

    // Cleanup

    return $result;
  }

  /**
   * Create GD image resource from file
   *
   * @param string $filePath File path
   * @param string $mimeType MIME type
   * @return GdImage|null
   */
  private function createImageFromFile(string $filePath, string $mimeType): ?GdImage
  {
    $image = match ($mimeType) {
      'image/jpeg' => @imagecreatefromjpeg($filePath),
      'image/png' => @imagecreatefrompng($filePath),
      'image/gif' => @imagecreatefromgif($filePath),
      'image/webp' => @imagecreatefromwebp($filePath),
      default => false,
    };

    if ($image === false) {
      return null;
    }
    // GD writes an empty WebP file from an indexed-colour image, such as a TinyPNG export.
    if (!imageistruecolor($image)) {
      imagepalettetotruecolor($image);
    }
    if ($mimeType === 'image/jpeg' && function_exists('exif_read_data')) {
      $exif = @exif_read_data($filePath, 'IFD0');
      $orientation = is_array($exif) ? (int) ($exif['Orientation'] ?? 1) : 1;
      if (in_array($orientation, [2, 4, 5, 7], true)) {
        imageflip(
          $image,
          in_array($orientation, [2, 5, 7], true) ? IMG_FLIP_HORIZONTAL : IMG_FLIP_VERTICAL,
        );
      }
      $angle = match ($orientation) {
        3 => 180,
        5, 8 => 90,
        6, 7 => -90,
        default => 0,
      };
      if ($angle !== 0) {
        $rotated = imagerotate($image, $angle, 0);
        if ($rotated === false) {
          unset($image);
          return null;
        }
        $image = $rotated;
        unset($rotated);
      }
    }
    return $image;
  }

  /**
   * Resize image to new dimensions
   *
   * @param GdImage $source Source image
   * @param int $srcWidth Original width
   * @param int $srcHeight Original height
   * @param int $dstWidth Target width
   * @param int $dstHeight Target height
   * @return GdImage|null
   */
  private function resizeImage(
    GdImage $source,
    int $srcWidth,
    int $srcHeight,
    int $dstWidth,
    int $dstHeight,
  ): ?GdImage {
    if ($dstWidth <= 0 || $dstHeight <= 0) {
      return null;
    }
    $destination = imagecreatetruecolor($dstWidth, $dstHeight);
    if ($destination === false) {
      return null;
    }

    // Preserve transparency for PNG/GIF
    imagealphablending($destination, false);
    imagesavealpha($destination, true);
    $transparent = imagecolorallocatealpha($destination, 0, 0, 0, 127);
    if ($transparent === false) {
      return null;
    }
    imagefill($destination, 0, 0, $transparent);

    // High-quality resize
    $success = imagecopyresampled(
      $destination,
      $source,
      0,
      0,
      0,
      0,
      $dstWidth,
      $dstHeight,
      $srcWidth,
      $srcHeight,
    );

    if (!$success) {
      unset($destination);
      return null;
    }

    return $destination;
  }

  /**
   * Save image to file with compression
   *
   * @param GdImage $image Image resource
   * @param string $filePath Target path
   * @param string $mimeType MIME type
   * @param int $quality Quality (1-100)
   * @return bool
   */
  private function saveImage(
    GdImage $image,
    ?string $filePath,
    string $mimeType,
    int $quality,
  ): bool {
    // Clamp quality to valid range
    $quality = max(1, min(100, $quality));

    $result = match ($mimeType) {
      'image/jpeg' => imagejpeg($image, $filePath, $quality),
      'image/png' => imagepng(
        $image,
        $filePath,
        6,
      ), // Always use level 6 (balanced) for PNG to ensure reasonable file size
      'image/gif' => imagegif($image, $filePath),
      'image/webp' => imagewebp($image, $filePath, $quality),
      default => false,
    };

    // Ensure saved image is world-readable (Apache needs 0644, not 0600 from restrictive umask)
    if ($filePath !== null) {
      @chmod($filePath, 0644);
    }

    return $result;
  }

  /**
   * Generate responsive width variants for a processed content image.
   *
   * @param string $sourcePath Path to the canonical processed image
   * @param array<int> $widths Width candidates to generate
   * @param null|Closure(string): bool $mayClaim Whether an identical file without a record may count
   *   as VonCMS's own copy; without this check it never does
   * @param bool $record False when the caller records the copies of several images at once
   * @return array<int, string>
   */
  public function generateResponsiveVariants(
    string $sourcePath,
    array $widths = [],
    bool $record = true,
    ?Closure $mayClaim = null,
  ): array {
    $this->failedCopies = 0;
    $imageInfo = @getimagesize($sourcePath);
    if ($imageInfo === false) {
      return [];
    }

    $mimeType = $imageInfo['mime'];
    $sourceWidth = (int) $imageInfo[0];
    $sourceHeight = (int) $imageInfo[1];

    if (
      !isset(self::SUPPORTED_TYPES[$mimeType]) ||
      $mimeType === 'image/gif' ||
      ($mimeType === 'image/jpeg' && !function_exists('exif_read_data'))
    ) {
      return [];
    }

    if (!self::hasProcessingMemoryBudget($sourceWidth, $sourceHeight)) {
      return [];
    }

    // GD keeps one frame at most, so a small copy would lose the animation.
    if ($mimeType === 'image/webp' && self::isAnimatedWebP($sourcePath)) {
      return [];
    }

    // WebP images from WordPress imports can be very large — GD needs ~3× file size
    // in temporary memory. Skip WebP files over 10MB to prevent fatal OOM crashes.
    if ($mimeType === 'image/webp') {
      $fileSize = @filesize($sourcePath);
      if ($fileSize !== false && $fileSize > 10 * 1024 * 1024) {
        return [];
      }
      // Also skip very high-res images (>4K) to prevent GD buffer allocation failures.
      if ($sourceWidth > 4000 || $sourceHeight > 4000) {
        return [];
      }
      // WebP decoding needs ~3× raw pixel memory. Check if enough memory is available.
      // Raw pixels: width × height × 4 (RGBA). 3× for GD temp buffers.
      $neededBytes = (int) ($sourceWidth * $sourceHeight * 4 * 3);
      $memoryLimit = ini_get('memory_limit');
      $limitBytes = -1;
      if ($memoryLimit !== false && $memoryLimit !== '-1') {
        $val = trim($memoryLimit);
        $multiplier = 1;
        if (preg_match('/^(\d+)([GgMmKk])$/', $val, $m)) {
          $multiplier = ['K' => 1024, 'M' => 1048576, 'G' => 1073741824][strtoupper($m[2])] ?? 1;
        }
        $limitBytes = ((int) $val) * $multiplier;
      }
      if ($limitBytes > 0 && $neededBytes > $limitBytes - memory_get_usage(true)) {
        return [];
      }
    }

    $sourceImage = $this->createImageFromFile($sourcePath, $mimeType);
    if ($sourceImage === null) {
      return [];
    }
    $sourceWidth = imagesx($sourceImage);
    $sourceHeight = imagesy($sourceImage);

    $uniqueWidths = array_values(array_unique(array_map('intval', $widths)));
    sort($uniqueWidths, SORT_NUMERIC);

    $generated = [];
    foreach ($uniqueWidths as $targetWidth) {
      if ($targetWidth <= 0 || $targetWidth >= $sourceWidth) {
        continue;
      }

      $pathInfo = pathinfo($sourcePath);
      $variantPath =
        ($pathInfo['dirname'] ?? '.') .
        '/' .
        $pathInfo['filename'] .
        '_' .
        $targetWidth .
        'w.' .
        ($pathInfo['extension'] ?? '');
      $targetHeight = max(1, (int) round($sourceHeight * ($targetWidth / $sourceWidth)));
      if (is_link($variantPath)) {
        continue;
      }
      // Without a record, only the content can show that a file is VonCMS's own copy.
      $unproven =
        is_file($variantPath) &&
        filesize($variantPath) > 0 &&
        !voncms_is_registered_generated_media_variant($variantPath);
      if ($unproven && !self::hasImageSize($variantPath, $targetWidth, $targetHeight)) {
        continue;
      }

      $variantImage = $this->resizeImage(
        $sourceImage,
        $sourceWidth,
        $sourceHeight,
        $targetWidth,
        $targetHeight,
      );

      if ($variantImage === null) {
        $this->failedCopies++;
        continue;
      }

      $quality = (int) $this->settings['quality'];
      ob_start();
      $encoded = $this->saveImage($variantImage, null, $mimeType, $quality);
      $bytes = (string) ob_get_clean();
      unset($variantImage);
      if (!$encoded || $bytes === '') {
        $this->failedCopies++;
        continue;
      }
      $isOwnCopy = $unproven
        ? $mayClaim !== null &&
          $bytes === @file_get_contents($variantPath) &&
          $mayClaim($variantPath)
        : self::replaceFile($variantPath, $bytes);
      if ($isOwnCopy) {
        $generated[$targetWidth] = $variantPath;
      } elseif (!$unproven) {
        $this->failedCopies++;
      }
    }

    unset($sourceImage);

    if ($record && !empty($generated)) {
      voncms_record_generated_media_variants($sourcePath, array_values($generated));
    }

    return $generated;
  }

  private static function hasImageSize(string $path, int $width, int $height): bool
  {
    $size = @getimagesize($path);
    return $size !== false && $size[0] === $width && $size[1] === $height;
  }

  /** Puts a finished file in place, so a stop halfway never leaves half an image. */
  private static function replaceFile(string $path, string $bytes): bool
  {
    $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
    if (@file_put_contents($temporary, $bytes) !== strlen($bytes) || !@rename($temporary, $path)) {
      @unlink($temporary);
      return false;
    }
    @chmod($path, 0644);
    return true;
  }

  /** The animation flag in the extended WebP header. */
  private static function isAnimatedWebP(string $path): bool
  {
    $header = (string) @file_get_contents($path, false, null, 0, 21);
    return strlen($header) === 21 &&
      substr($header, 12, 4) === 'VP8X' &&
      (ord($header[20]) & 2) !== 0;
  }

  private static function hasProcessingMemoryBudget(
    int $width,
    int $height,
    int $bufferMultiplier = 4,
  ): bool {
    if ($width <= 0 || $height <= 0) {
      return false;
    }

    $pixels = $width * $height;
    if ($pixels > self::MAX_PROCESSING_PIXELS) {
      return false;
    }

    $memoryLimit = ini_get('memory_limit');
    if ($memoryLimit === false || trim($memoryLimit) === '-1') {
      return true;
    }

    $value = trim($memoryLimit);
    if (!preg_match('/^(\d+)([GgMmKk]?)$/', $value, $matches)) {
      return true;
    }

    $multiplier = match (strtoupper($matches[2])) {
      'G' => 1073741824,
      'M' => 1048576,
      'K' => 1024,
      default => 1,
    };
    $limitBytes = (int) $matches[1] * $multiplier;
    $estimatedBytes = $pixels * 4 * max(2, $bufferMultiplier);
    $availableBytes = max(0, $limitBytes - memory_get_usage(true) - 16 * 1024 * 1024);

    return $estimatedBytes <= $availableBytes;
  }

  /** Inspect bounded JPEG metadata segments without decoding pixels or rewriting orientation.
   * Native EXIF owns TIFF/GPS parsing. Unverifiable metadata fails closed on as-is fallback only.
   */
  public static function canPreserveJpegMetadata(string $path): bool
  {
    $handle = @fopen($path, 'rb');
    if ($handle === false) {
      return false;
    }
    $hasExif = false;
    try {
      if (fread($handle, 2) !== "\xff\xd8") {
        return false;
      }
      for ($segments = 0; $segments < 1024; $segments++) {
        if (fread($handle, 1) !== "\xff") {
          return false;
        }
        $marker = fread($handle, 1);
        $padding = 0;
        while ($marker === "\xff" && $padding++ < 1024) {
          $marker = fread($handle, 1);
        }
        if ($marker === "\xda" || $marker === "\xd9") {
          if (!$hasExif) {
            return true;
          }
          if (!function_exists('exif_read_data')) {
            return false;
          }
          // Requiring the GPS section returns false for valid orientation-only EXIF.
          $metadata = @exif_read_data($path, null, true, false);
          return is_array($metadata) && empty($metadata['GPS']);
        }
        if (!is_string($marker) || $marker === '' || $marker === "\x00") {
          return false;
        }
        if ($marker === "\x01" || (ord($marker) >= 0xd0 && ord($marker) <= 0xd7)) {
          continue;
        }
        $bytes = fread($handle, 2);
        if (!is_string($bytes) || strlen($bytes) !== 2) {
          return false;
        }
        $length = ((ord($bytes[0]) << 8) | ord($bytes[1])) - 2;
        if ($length < 0) {
          return false;
        }
        $data = $length > 0 ? fread($handle, $length) : '';
        if (!is_string($data) || strlen($data) !== $length) {
          return false;
        }
        if ($marker === "\xe1") {
          if (str_starts_with($data, "Exif\0\0")) {
            if ($hasExif) {
              return false;
            }
            $hasExif = true;
          } elseif (
            !str_starts_with($data, "http://ns.adobe.com/xap/1.0/\0") ||
            preg_match(
              '/\b(?:GPSLatitude|GPSLongitude|GPSPosition|Latitude|Longitude|Location)\b/i',
              $data,
            )
          ) {
            return false;
          }
        }
      }
      return false;
    } finally {
      fclose($handle);
    }
  }
  /**
   * Get settings
   *
   * @return Settings
   */
  public function getSettings(): array
  {
    return $this->settings;
  }

  /**
   * Check if GD library is available
   *
   * @return bool
   */
  public static function isGdAvailable(): bool
  {
    return extension_loaded('gd') && function_exists('imagecreatetruecolor');
  }
}
