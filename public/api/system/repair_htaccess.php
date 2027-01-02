<?php

/**
 * VonCMS .htaccess Repair Tool
 * Usage: POST from an authenticated admin session with a CSRF token
 *
 * Purpose: Repairs VonCMS-managed .htaccess blocks and runtime-data shields.
 */

define('IN_API', true);

$publicPath = realpath(__DIR__ . '/../..');
if ($publicPath === false || !file_exists($publicPath . '/security.php')) {
  $publicPath = dirname(__DIR__, 2);
}

if (file_exists($publicPath . '/security.php')) {
  require_once $publicPath . '/security.php';
}
if (file_exists($publicPath . '/von_config.php')) {
  require_once $publicPath . '/von_config.php';
}

$projectRoot = $publicPath;
$sourceRootCandidate = dirname($publicPath);
$sourcePublicPath = realpath($sourceRootCandidate . '/public');
$isSourceLayout =
  strcasecmp(basename($publicPath), 'public') === 0 &&
  $sourcePublicPath !== false &&
  strcasecmp($sourcePublicPath, $publicPath) === 0 &&
  file_exists($sourceRootCandidate . '/package.json') &&
  is_dir($sourceRootCandidate . '/src');
if ($isSourceLayout) {
  $projectRoot = $sourceRootCandidate;
}

sendApiHeaders('POST, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  http_response_code(405);
  die(
    json_encode([
      'error' => 'Method Not Allowed. Please use POST from an authenticated admin session.',
      'method' => $_SERVER['REQUEST_METHOD'],
    ])
  );
}

require_once $publicPath . '/core/UploadsShield.php';
SessionManager::requirePrimaryAdmin();
CSRFProtection::requireToken();

$prefix = file_exists($projectRoot . '/public/index.php') ? 'public/' : '';

/**
 * @param string $prefix
 * @return string
 */
function getHtaccessContent($prefix)
{
  $apiRoute =
    $prefix === ''
      ? 'RewriteRule ^api/ - [R=404,L,NC]'
      : 'RewriteRule ^api/(.*)$ ' . $prefix . 'api/$1 [L]';
  return <<<EOT
  # BEGIN VonCMS
  # The directives (lines) between "# BEGIN VonCMS" and "# END VonCMS" are
  # dynamically generated, and should only be modified via VonCMS integrity tools.
  # Any changes to the directives between these markers will be overwritten.

  # Force PHP priority over static HTML when both exist in root
  DirectoryIndex index.php index.html

  <IfModule mod_rewrite.c>
    RewriteEngine On

    # OTA payloads and rollback files are never public, including crawler requests.
    RewriteRule ^(?:public/)?temp_update(?:/|$) - [F,L,NC]

    # Reject PHP PATH_INFO aliases before any crawler or file fast-path can exit.
    RewriteRule ^.+\.php/ - [R=404,L,NC]
    RewriteRule ^(?:public/)?core(/.*)?$ - [F,L,NC]

    # Hidden folders such as .git stay private when a site is deployed with Git.
    RewriteRule (?:^|/)\.(?!well-known(?:/|$)) - [F,L]

    # Redirect only absent, canonical raster upload files through the active offload registry.
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^uploads/((?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|gif|webp|ico))$ api/resolve_media.php?path=$1 [L]

    # =====================================================
    # PRIORITY 1 - VVIP LANE FOR SOCIAL CRAWLERS
    # =====================================================

    # Detect social bots (Mark them, don't stop processing)
    RewriteCond %{HTTP_USER_AGENT} (facebookexternalhit|Facebot|meta-externalagent|Twitterbot|Pinterest|LinkedInBot|WhatsApp|TelegramBot|Slackbot) [NC]
    RewriteRule ^ - [E=SOCIAL_BOT:1]

    # CRITICAL: Allow Facebook to fetch IMAGES immediately (Skip everything else)
    # Addresses: No cookie, No referer, Query string cache busting
    RewriteCond %{HTTP_USER_AGENT} ^(facebookexternalhit|Facebot|meta-externalagent) [NC]
    RewriteCond %{REQUEST_URI} \.(jpg|jpeg|png|webp|gif|ico|svg)$ [NC]
    RewriteRule ^ - [L]

    # =====================================================
    # NORMAL FLOW BELOW
    # =====================================================

    # Configure HTTPS and canonical-host redirects with a fixed hostname at the
    # hosting panel, virtual host, reverse proxy, or CDN. Never construct an
    # absolute redirect target from the request Host header.

    # Auto-detect base path (no manual RewriteBase needed!)
    RewriteCond %{REQUEST_URI}::\$1 ^(/.+)/(.*)::\\2$
    RewriteRule ^(.*) - [E=BASE:%1]

    # SECURITY BLOCK
    RewriteRule \.(sql|md|json|log|bak|env|zip|lock)$ - [F,L]

    RewriteRule ^von_config\.php$ - [F,L]

    RewriteRule ^composer\.lock$ - [F,L]

    RewriteRule ^package\.json$ - [F,L]

    RewriteRule ^api/(ai_provider_helper|analytics_consent_helper|contact_honeypot_helper|content_audit_helper|content_embed_helper|content_slug_helper|ImageProcessor|mail_helper|media_library_filter_helper|post_query_helper|post_views_helper|publication_time_helper|public_cache_helper|redirect_loop_helper|role_capability_helper|schema_repair_helper|settings_audit_helper)\.php$ - [F,L,NC]

    RewriteRule ^api/(system/IndexNow|security/SecurityLogger)\.php$ - [F,L,NC]

    RewriteRule ^api/tools/wp_wxr_reader_helper\.php$ - [F,L,NC]

    RewriteRule ^api/public-cache(/.*)?$ - [R=404,L,NC]

    # Route direct index.html requests through PHP hydration
    RewriteRule ^index\.html$ {$prefix}index.php [L,QSA]

    # Serve real files
    RewriteCond %{REQUEST_FILENAME} -f
    RewriteRule ^ - [L]

    # Keep missing upload paths out of the SPA/post fallback
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteCond %{REQUEST_FILENAME} !-d
    RewriteRule ^uploads/ - [R=404,L,NC]

    # Serve existing directories directly
    RewriteCond %{REQUEST_FILENAME} -d
    RewriteRule ^ - [L]

    # Keep PHP endpoints accessible
    RewriteRule ^(api\.php|index\.php)$ {$prefix}$1 [L]

    # Source layouts delegate to public/; Deploy rejects missing endpoint paths.
    {$apiRoute}

    # Dynamic robots.txt
    RewriteRule ^robots\.txt$ {$prefix}robots.php [L]

    # Dynamic llms.txt (AI/LLM-friendly site summary)
    RewriteRule ^llms\.txt$ {$prefix}llms.php [L]

    # Dynamic sitemap.xml
    RewriteRule ^sitemap\.xml$ {$prefix}sitemap.php [L]

    # RSS feed (clean URL)
    RewriteRule ^rss$ {$prefix}rss.php [L]
    RewriteRule ^rss\.xml$ {$prefix}rss.php [L]
    RewriteRule ^feed$ {$prefix}rss.php [L]
    RewriteRule ^feed\.xml$ {$prefix}rss.php [L]

    # Fallback to index.php for SPA routing
    RewriteRule ^ index.php [L,QSA]
  </IfModule>

  # Security Headers
  <IfModule mod_headers.c>
    Header set Strict-Transport-Security "max-age=31536000"
    Header set Permissions-Policy "camera=(), microphone=(), geolocation=(), payment=()"
    Header set X-Content-Type-Options "nosniff"
    Header set Referrer-Policy "strict-origin-when-cross-origin"
    Header set X-Frame-Options "SAMEORIGIN"
    Header unset Server
    Header unset X-Powered-By
  </IfModule>

  # Security - block hidden files
  <FilesMatch "^\.+">
    Require all denied
  </FilesMatch>

  <IfModule mod_mime.c>
  AddType application/javascript .js
  AddType text/css .css
  AddType image/webp .webp
  AddType font/woff2 .woff2
  </IfModule>

  # Cache fingerprinted build assets only. Dynamic routes and mutable public files stay uncached.
  <IfModule mod_setenvif.c>
    SetEnvIfNoCase Request_URI "(^|/)assets/[^/?]+-[A-Za-z0-9_-]{8,}\.(css|js|woff2?|ttf|otf|eot|svg|png|jpe?g|gif|webp|avif)$" VONCMS_FINGERPRINTED_ASSET=1
  </IfModule>
  <IfModule mod_headers.c>
    Header set Cache-Control "public, max-age=2592000, immutable" env=VONCMS_FINGERPRINTED_ASSET
  </IfModule>

  # Prevent directory listing globally
  Options -Indexes

  # ENABLE GZIP COMPRESSION
  <IfModule mod_deflate.c>
    AddOutputFilterByType DEFLATE text/html text/plain text/xml text/css
    AddOutputFilterByType DEFLATE application/javascript application/json
    AddOutputFilterByType DEFLATE application/xml image/svg+xml
  </IfModule>
  # END VonCMS
  EOT;
}

/**
 * @param string $content
 * @return int|null
 */
function findManagedNoiseStart($content)
{
  $signatures = [
    '# The directives (lines) between "# BEGIN VonCMS" and "# END VonCMS" are',
    'dynamically generated, and should only be modified via VonCMS integrity tools.',
    'PRIORITY 1 - VVIP LANE FOR SOCIAL CRAWLERS',
    '# NORMAL FLOW BELOW',
  ];

  $noiseStart = null;
  foreach ($signatures as $signature) {
    $pos = stripos($content, $signature);
    if ($pos !== false && ($noiseStart === null || $pos < $noiseStart)) {
      $noiseStart = $pos;
    }
  }

  return $noiseStart;
}

/**
 * @param string $content
 * @return string
 */
function stripCorruptedManagedPrefix($content)
{
  $content = (string) $content;
  $firstMarkerPos = strpos($content, '# BEGIN VonCMS');
  if ($firstMarkerPos === false || $firstMarkerPos === 0) {
    return $content;
  }

  $prefix = substr($content, 0, $firstMarkerPos);
  $noiseStart = findManagedNoiseStart($prefix);
  if ($noiseStart === null) {
    return $content;
  }

  $cleanPrefix = rtrim(substr($prefix, 0, $noiseStart));
  $managedAndAfter = ltrim(substr($content, $firstMarkerPos));

  return $cleanPrefix === '' ? $managedAndAfter : $cleanPrefix . "\n\n" . $managedAndAfter;
}

/**
 * @param string $content
 * @return string
 */
function normalizePreservedHtaccessContent($content)
{
  $normalized = trim((string) $content);
  if ($normalized === '') {
    return '';
  }

  if (
    strpos($normalized, '# BEGIN VonCMS') === false &&
    findManagedNoiseStart($normalized) !== null
  ) {
    return '';
  }

  return $normalized;
}

/**
 * @param string $filePath
 * @param string $content
 * @param string|null $backupPath
 * @return bool
 */
function writeHtaccessAtomically($filePath, $content, $backupPath = null)
{
  $directory = dirname($filePath);
  $lockPath = $directory . '/.' . basename($filePath) . '.voncms.lock';
  $lockHandle = @fopen($lockPath, 'c+');
  if ($lockHandle === false || !@flock($lockHandle, LOCK_EX)) {
    if (is_resource($lockHandle)) {
      fclose($lockHandle);
    }
    return false;
  }

  $tempPath = @tempnam($directory, '.voncms_htaccess_');
  $previousPath = null;

  try {
    if ($tempPath === false) {
      return false;
    }

    $handle = @fopen($tempPath, 'wb');
    if ($handle === false) {
      return false;
    }

    $length = strlen($content);
    $written = 0;
    while ($written < $length) {
      $chunkBytes = @fwrite($handle, substr($content, $written));
      if ($chunkBytes === false || $chunkBytes === 0) {
        fclose($handle);
        return false;
      }
      $written += $chunkBytes;
    }

    if (!@fflush($handle)) {
      fclose($handle);
      return false;
    }
    if (function_exists('fsync')) {
      @fsync($handle);
    }
    if (!@fclose($handle)) {
      return false;
    }

    clearstatcache(true, $tempPath);
    if (!is_file($tempPath) || @filesize($tempPath) !== $length) {
      return false;
    }

    if ($backupPath !== null && is_file($filePath)) {
      if (!@copy($filePath, $backupPath)) {
        return false;
      }
      clearstatcache(true, $filePath);
      clearstatcache(true, $backupPath);
      if (@filesize($backupPath) !== @filesize($filePath)) {
        @unlink($backupPath);
        return false;
      }
    }

    if (is_file($filePath)) {
      $previousPath = $filePath . '.replace.' . bin2hex(random_bytes(6));
      if (!@rename($filePath, $previousPath)) {
        return false;
      }
    }

    if (!@rename($tempPath, $filePath)) {
      if ($previousPath !== null && is_file($previousPath)) {
        @rename($previousPath, $filePath);
      }
      return false;
    }

    $tempPath = null;
    if ($previousPath !== null) {
      @unlink($previousPath);
    }
    @chmod($filePath, 0644);
    return true;
  } catch (Throwable $error) {
    if ($previousPath !== null && is_file($previousPath) && !is_file($filePath)) {
      @rename($previousPath, $filePath);
    }
    return false;
  } finally {
    if (is_string($tempPath) && is_file($tempPath)) {
      @unlink($tempPath);
    }
    @flock($lockHandle, LOCK_UN);
    fclose($lockHandle);
  }
}

/**
 * @param string $filePath
 * @param string $prefix
 * @return array{status: string, removedCorruptedPrefix: bool, path: string}
 */
function updateHtaccessWithBlock($filePath, $prefix)
{
  $newBlock = trim(getHtaccessContent($prefix));
  $existingContent = file_exists($filePath) ? (string) file_get_contents($filePath) : '';
  $sanitizedExistingContent = stripCorruptedManagedPrefix($existingContent);
  $blockPattern = '/^[ \t]*# BEGIN VonCMS\r?$[\s\S]*?^[ \t]*# END VonCMS\r?\n?/im';
  $managedBlockCount = preg_match_all('/^[ \t]*# BEGIN VonCMS\r?$/m', $sanitizedExistingContent);
  $removedCorruptedPrefix = $sanitizedExistingContent !== $existingContent;

  if ($managedBlockCount > 0) {
    $remainingContent = trim((string) preg_replace($blockPattern, '', $sanitizedExistingContent));
    $remainingContent = normalizePreservedHtaccessContent($remainingContent);
    $finalContent = $remainingContent === '' ? $newBlock : $remainingContent . "\n\n" . $newBlock;
  } elseif (strpos($sanitizedExistingContent, '## VonCMS Universal .htaccess') !== false) {
    $parts = explode('## VonCMS Universal .htaccess', $sanitizedExistingContent, 2);
    $prefixContent = normalizePreservedHtaccessContent($parts[0]);
    $finalContent = $prefixContent === '' ? $newBlock : $prefixContent . "\n\n" . $newBlock;
  } else {
    $preservedContent = normalizePreservedHtaccessContent($sanitizedExistingContent);
    $finalContent = $preservedContent === '' ? $newBlock : $preservedContent . "\n\n" . $newBlock;
  }

  $finalContent = rtrim($finalContent) . "\n";
  $currentContent = rtrim($existingContent) . "\n";

  if ($currentContent === $finalContent) {
    return [
      'status' => 'unchanged',
      'removedCorruptedPrefix' => false,
      'path' => $filePath,
    ];
  }

  if (!writeHtaccessAtomically($filePath, $finalContent, $filePath . '.bak')) {
    return [
      'status' => 'failed',
      'removedCorruptedPrefix' => $removedCorruptedPrefix,
      'path' => $filePath,
    ];
  }

  return [
    'status' => 'written',
    'removedCorruptedPrefix' => $removedCorruptedPrefix,
    'path' => $filePath,
  ];
}

/**
 * @param string $publicPath
 * @param string $projectRoot
 * @return array{status: string, path: string}
 */
function repairUploadsShield($publicPath, $projectRoot)
{
  $uploadsDir = $publicPath . '/uploads';
  if (!is_dir($uploadsDir)) {
    $fallbackDir = $projectRoot . '/uploads';
    if (is_dir($fallbackDir)) {
      $uploadsDir = $fallbackDir;
    }
  }

  if (!is_dir($uploadsDir)) {
    return [
      'status' => 'skipped',
      'path' => $uploadsDir,
    ];
  }

  $shieldPath = $uploadsDir . '/.htaccess';
  $shieldRule = UploadsShield::fresh();

  if (file_exists($shieldPath)) {
    $existing = @file_get_contents($shieldPath);
    if ($existing === false) {
      return [
        'status' => 'failed',
        'path' => $shieldPath,
      ];
    }
    $plan = UploadsShield::plan($existing);
    if ($plan['status'] !== 'write') {
      return [
        'status' => $plan['status'],
        'path' => $shieldPath,
      ];
    }
    $shieldRule = $plan['content'];
  }

  if (!writeHtaccessAtomically($shieldPath, $shieldRule, $shieldPath . '.bak')) {
    return [
      'status' => 'failed',
      'path' => $shieldPath,
    ];
  }

  return [
    'status' => 'written',
    'path' => $shieldPath,
  ];
}

/**
 * @param string $publicPath
 * @param 'data'|'core' $directory
 * @return array{status: string, path: string}
 */
function repairDataShield(string $publicPath, string $directory = 'data'): array
{
  if (!in_array($directory, ['data', 'core'], true)) {
    throw new InvalidArgumentException('Invalid internal shield directory.');
  }
  $dataDir = $publicPath . '/' . $directory;
  if (!is_dir($dataDir)) {
    return [
      'status' => 'skipped',
      'path' => $dataDir,
    ];
  }

  $shieldPath = $dataDir . '/.htaccess';
  $shieldRule =
    "<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n\n# Prevent directory listing\nOptions -Indexes\n";

  if (file_exists($shieldPath)) {
    $existing = (string) @file_get_contents($shieldPath);
    if (rtrim($existing) === rtrim($shieldRule)) {
      return [
        'status' => 'unchanged',
        'path' => $shieldPath,
      ];
    }
  }

  if (!writeHtaccessAtomically($shieldPath, $shieldRule, $shieldPath . '.bak')) {
    return [
      'status' => 'failed',
      'path' => $shieldPath,
    ];
  }

  return [
    'status' => 'written',
    'path' => $shieldPath,
  ];
}

$repairs = [];
$changesApplied = false;
$failed = false;

$projectRepair = updateHtaccessWithBlock($projectRoot . '/.htaccess', $prefix);
if ($projectRepair['removedCorruptedPrefix']) {
  $repairs[] =
    'WARN: Removed corrupted managed-fragment noise before rebuilding project root .htaccess.';
}
if ($projectRepair['status'] === 'written') {
  $repairs[] = 'OK: Project root .htaccess repaired.';
  $changesApplied = true;
} elseif ($projectRepair['status'] === 'unchanged') {
  $repairs[] = 'INFO: Project root .htaccess was already healthy.';
} else {
  $repairs[] = 'WARN: Failed to write project root .htaccess. Check file permissions.';
  $failed = true;
}

if ($publicPath !== $projectRoot) {
  $publicRepair = updateHtaccessWithBlock($publicPath . '/.htaccess', '');
  if ($publicRepair['removedCorruptedPrefix']) {
    $repairs[] =
      'WARN: Removed corrupted managed-fragment noise before rebuilding public .htaccess.';
  }
  if ($publicRepair['status'] === 'written') {
    $repairs[] = 'OK: Public .htaccess repaired.';
    $changesApplied = true;
  } elseif ($publicRepair['status'] === 'unchanged') {
    $repairs[] = 'INFO: Public .htaccess was already healthy.';
  } else {
    $repairs[] = 'WARN: Failed to write public .htaccess. Check file permissions.';
    $failed = true;
  }
}

$uploadsRepair = repairUploadsShield($publicPath, $projectRoot);
if ($uploadsRepair['status'] === 'written') {
  $repairs[] = 'OK: Uploads Shield .htaccess repaired.';
  $changesApplied = true;
} elseif ($uploadsRepair['status'] === 'unchanged') {
  $repairs[] = 'INFO: Uploads Shield was already healthy.';
} elseif ($uploadsRepair['status'] === 'skipped') {
  $repairs[] = 'INFO: Uploads directory not found. Shield repair skipped.';
} elseif ($uploadsRepair['status'] === 'base') {
  $repairs[] =
    'WARN: uploads/.htaccess was not changed. The VonCMS base rules are missing, and the file may hold your own rules. Save a copy outside uploads, then replace the file with uploads/.htaccess from the Deploy package followed by your own rules, and run Repair again.';
  $failed = true;
} elseif ($uploadsRepair['status'] === 'markers') {
  $repairs[] =
    'WARN: uploads/.htaccess was not changed. Its "VonCMS Uploads Hardening" markers are incomplete or repeated. Remove those marker blocks by hand, then run Repair again.';
  $failed = true;
} else {
  $repairs[] = 'WARN: Failed to repair Uploads Shield .htaccess.';
  $failed = true;
}

$dataRepair = repairDataShield($publicPath);
if ($dataRepair['status'] === 'written') {
  $repairs[] = 'OK: Runtime data .htaccess shield repaired.';
  $changesApplied = true;
} elseif ($dataRepair['status'] === 'unchanged') {
  $repairs[] = 'INFO: Runtime data .htaccess shield was already healthy.';
} elseif ($dataRepair['status'] === 'skipped') {
  $repairs[] = 'INFO: Runtime data directory not found. Shield repair skipped.';
} else {
  $repairs[] = 'WARN: Failed to repair runtime data .htaccess shield.';
  $failed = true;
}

$coreRepair = repairDataShield($publicPath, 'core');
if ($coreRepair['status'] === 'written') {
  $repairs[] = 'OK: Internal core .htaccess shield repaired.';
  $changesApplied = true;
} elseif ($coreRepair['status'] === 'unchanged') {
  $repairs[] = 'INFO: Internal core .htaccess shield was already healthy.';
} elseif ($coreRepair['status'] === 'skipped') {
  $repairs[] = 'INFO: Internal core directory not found. Shield repair skipped.';
} else {
  $repairs[] = 'WARN: Failed to repair internal core .htaccess shield.';
  $failed = true;
}

$response = [
  'status' => $failed ? 'warning' : 'success',
  'success' => !$failed,
  'mode' => 'repair_htaccess',
  'changesApplied' => $changesApplied,
  'message' => $failed
    ? 'Some .htaccess files were not repaired. Run System Tools > Repair .htaccess and read the details.'
    : ($changesApplied
      ? '.htaccess repair completed successfully.'
      : 'No .htaccess changes were needed.'),
  'repairs' => $repairs,
];

header('Content-Type: application/json');
echo json_encode($response);
