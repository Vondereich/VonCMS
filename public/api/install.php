<?php

/**
 * VonCMS - Multi-Stage Safe Installer
 * Version: 1.29 "Banyan Root"
 */

// PHP Version Enforcement
if (version_compare(PHP_VERSION, '8.2.0', '<')) {
  header('Content-Type: application/json');
  echo json_encode([
    'success' => false,
    'error' =>
      'VonCMS requires PHP 8.2 or higher; PHP 8.3+ is recommended. Current version: ' . PHP_VERSION,
  ]);
  exit();
}

// 1. Load Security Layer FIRST
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/schema_repair_helper.php';
require_once __DIR__ . '/../core/RelatedPostIndex.php';
require_once __DIR__ . '/../core/UploadsShield.php';
require_once __DIR__ . '/publication_time_helper.php';
require_once __DIR__ . '/username_policy_helper.php';

// 2. Send Headers immediately
sendApiHeaders('POST, OPTIONS');

// 3. Exit for Preflight
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit(0);
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
  ResponseHelper::sendError('Method not allowed', 405);
}

// 4. CRITICAL SECURITY: Block reinstallation if configuration exists
$configFile = __DIR__ . '/../von_config.php';
$lockFile = __DIR__ . '/../install.lock';

// 1.4 Installer lockout (Fix)
// Check both config existence AND an immutable lock file
if (file_exists($configFile) || file_exists($lockFile)) {
  ResponseHelper::sendError(
    'Installation blocked: System already installed. To reinstall, manually delete von_config.php and install.lock.',
    403,
  );
}

// Check HTML-save prerequisites before reserving setup ownership or touching the database.
if (!class_exists('DOMDocument') || !class_exists('DOMXPath')) {
  ResponseHelper::sendError(
    'Installation requires the PHP DOM extension. Ask your hosting provider to enable DOM before continuing.',
    400,
  );
}

// 1. Validate Input
$input = json_decode(CSRFProtection::getRequestBody(), true);
if (!is_array($input)) {
  ResponseHelper::sendError('No data received.', 400);
}

$setupKeyValue = $input['setupKey'] ?? '';
$setupKey = is_string($setupKeyValue) ? trim($setupKeyValue) : '';
if (!InstallBootstrap::ensureKey()) {
  ResponseHelper::sendError(
    'Installer setup key is unavailable. Check data directory permissions.',
    503,
  );
}
if (!InstallBootstrap::claim($setupKey)) {
  ResponseHelper::sendError(
    'Invalid installer setup key or installation already in progress.',
    403,
  );
}

$dbHost = DataBoundary::inputText($input['dbHost'] ?? 'localhost');
$dbName = DataBoundary::inputText($input['dbName'] ?? '');
$dbUser = DataBoundary::inputText($input['dbUser'] ?? '');
$dbPass = DataBoundary::inputText($input['dbPass'] ?? '');
$siteTitle = $input['siteTitle'] ?? 'My Website';
$adminUsername = trim(DataBoundary::inputText($input['adminUsername'] ?? ''));
$adminEmail = trim(DataBoundary::inputText($input['adminEmail'] ?? ''));
$adminPass = $input['adminPass'] ?? '';

if (!$dbName || !$dbUser || !$adminUsername || !$adminEmail || !$adminPass) {
  ResponseHelper::sendError('Missing required fields.', 400);
}

if (voncms_is_reserved_username($adminUsername)) {
  ResponseHelper::sendError('Username not available', 400);
}
if (preg_match('/^[A-Za-z0-9_]{3,50}$/D', $adminUsername) !== 1) {
  ResponseHelper::sendError(
    'Admin username must contain 3 to 50 letters, numbers or underscores.',
    400,
  );
}
if (strlen($adminEmail) > 100 || !filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
  ResponseHelper::sendError('Please enter a valid admin email address.', 400);
}

// Password strength validation
$adminPass = SecurityHelper::requireNewPasswordLength($adminPass);
if (
  strlen($adminPass) < 8 ||
  !preg_match('/[A-Z]/', $adminPass) ||
  !preg_match('/[0-9]/', $adminPass) ||
  !SecurityHelper::hasPasswordSpecialCharacter($adminPass)
) {
  ResponseHelper::sendError(
    'Password must be at least 8 characters with uppercase letter, number, and a punctuation mark or symbol.',
    400,
  );
}

// 2. Try DB Connection
try {
  $dsn = "mysql:host=$dbHost;dbname=$dbName;charset=utf8mb4";
  $pdo = new PDO($dsn, $dbUser, $dbPass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
} catch (PDOException) {
  ResponseHelper::sendError(
    'Could not connect to the database. Check the host, database name, username and password.',
    400,
  );
}

// 3. Create Tables (Complete Schema)
$installWarnings = [];
try {
  // Users Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        username VARCHAR(50) NOT NULL UNIQUE,
        email VARCHAR(100) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        role VARCHAR(20) DEFAULT 'Member',
        display_name VARCHAR(100) DEFAULT NULL,
        avatar VARCHAR(255),
        bio TEXT,
        email_verified TINYINT(1) DEFAULT 0,
        verification_token VARCHAR(64) DEFAULT NULL,
        verification_token_expires DATETIME DEFAULT NULL,
        reset_token VARCHAR(64) DEFAULT NULL,
        reset_token_expires DATETIME DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Posts Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS posts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        slug VARCHAR(255) NOT NULL UNIQUE,
        content LONGTEXT,
        excerpt TEXT,
        image_url VARCHAR(255),
        author VARCHAR(100),
        author_id INT,
        status VARCHAR(20) DEFAULT 'draft',
        scheduled_at DATETIME DEFAULT NULL,
        published_at DATETIME DEFAULT NULL,
        category VARCHAR(100) DEFAULT 'Uncategorized',
        keywords VARCHAR(255),
        meta_description TEXT,
        views BIGINT DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        posts_status_idx VARCHAR(20) GENERATED ALWAYS AS (status) VIRTUAL,
        FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL,
        INDEX idx_status_date (status, created_at),
        INDEX idx_scheduled (status, scheduled_at),
        INDEX idx_category (category),
        INDEX idx_slug (slug),
        FULLTEXT INDEX ft_title_content (title, content)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Pages Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS pages (
        id INT AUTO_INCREMENT PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        slug VARCHAR(255) NOT NULL UNIQUE,
        content LONGTEXT,
        excerpt TEXT,
        author VARCHAR(100),
        author_id INT,
        status VARCHAR(20) DEFAULT 'draft',
        published_at DATETIME DEFAULT NULL,
        featured_image VARCHAR(255) DEFAULT NULL,
        keywords VARCHAR(255),
        meta_description TEXT,
        views BIGINT DEFAULT 0,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (author_id) REFERENCES users(id) ON DELETE SET NULL,
        INDEX idx_status (status),
        FULLTEXT INDEX ft_title_content (title, content)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Comments/Discussions Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS comments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        post_id INT NOT NULL,
        parent_id INT DEFAULT NULL,
        user_id INT,
        user_name VARCHAR(100),
        user_avatar VARCHAR(255),
        content TEXT NOT NULL,
        likes INT DEFAULT 0,
        status VARCHAR(20) DEFAULT 'approved',
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (post_id) REFERENCES posts(id) ON DELETE CASCADE,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (parent_id) REFERENCES comments(id) ON DELETE CASCADE,
        INDEX idx_post_id (post_id),
        INDEX idx_status (status),
        INDEX idx_created_at (created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Settings Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS settings (
        id INT AUTO_INCREMENT PRIMARY KEY,
        setting_group VARCHAR(50) NOT NULL,
        setting_key VARCHAR(100) NOT NULL,
        setting_value LONGTEXT,
        setting_type VARCHAR(20) DEFAULT 'string',
        is_sensitive BOOLEAN DEFAULT FALSE,
        is_public BOOLEAN DEFAULT TRUE,
        description VARCHAR(255) DEFAULT NULL,
        default_value LONGTEXT NULL,
        version INT DEFAULT 1,
        created_by INT DEFAULT NULL,
        updated_by INT DEFAULT NULL,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY unique_group_key (setting_group, setting_key),
        INDEX idx_group (setting_group),
        INDEX idx_key (setting_key),
        INDEX idx_public (is_public),
        INDEX idx_updated (updated_at),
        INDEX idx_version (version),
        FOREIGN KEY (created_by) REFERENCES users(id) ON DELETE SET NULL,
        FOREIGN KEY (updated_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Settings Audit Log Table (Rollback Support)
  $pdo->exec("CREATE TABLE IF NOT EXISTS settings_audit_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        setting_id INT NOT NULL,
        setting_group VARCHAR(50) NOT NULL,
        setting_key VARCHAR(100) NOT NULL,
        old_value LONGTEXT,
        new_value LONGTEXT,
        changed_by INT DEFAULT NULL,
        actor_username VARCHAR(255) NOT NULL DEFAULT '',
        actor_role VARCHAR(64) NOT NULL DEFAULT '',
        changed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        change_type ENUM('INSERT', 'UPDATE', 'DELETE') DEFAULT 'UPDATE',
        ip_address VARCHAR(45) DEFAULT NULL,
        user_agent TEXT NULL,
        INDEX idx_setting_id (setting_id),
        INDEX idx_changed_at (changed_at),
        INDEX idx_changed_by (changed_by),
        INDEX idx_group_key (setting_group, setting_key),
        FOREIGN KEY (setting_id) REFERENCES settings(id) ON DELETE CASCADE,
        FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Media Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS media (
        id INT AUTO_INCREMENT PRIMARY KEY,
        filename VARCHAR(255) NOT NULL,
        filepath VARCHAR(255) NOT NULL,
        filetype VARCHAR(100) DEFAULT NULL,
        filesize BIGINT DEFAULT 0,
        alt_text VARCHAR(255) DEFAULT NULL,
        caption TEXT NULL,
        description TEXT NULL,
        uploaded_by INT,
        uploaded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (uploaded_by) REFERENCES users(id) ON DELETE SET NULL,
        INDEX idx_filename (filename),
        INDEX idx_uploaded_at (uploaded_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Newsletter Subscribers Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS newsletter_subscribers (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(255) NOT NULL UNIQUE,
        status ENUM('active', 'unsubscribed') DEFAULT 'active',
        subscribed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
        unsubscribed_at DATETIME NULL,
        ip_address VARCHAR(45),
        source VARCHAR(50) DEFAULT 'widget',
        INDEX idx_email (email),
        INDEX idx_status (status),
        INDEX idx_subscribed_at (subscribed_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // CONTACT FORMS Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS contact_forms (
        id VARCHAR(50) PRIMARY KEY,
        title VARCHAR(255) NOT NULL,
        template LONGTEXT,
        mail_to VARCHAR(255),
        mail_from VARCHAR(255),
        mail_subject VARCHAR(255),
        mail_body LONGTEXT,
        msg_success TEXT,
        msg_error TEXT,
        msg_validation TEXT,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // CONTACT SUBMISSIONS Table
  $pdo->exec("CREATE TABLE IF NOT EXISTS contact_submissions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        form_id VARCHAR(50),
        data LONGTEXT,
        ip_address VARCHAR(45),
        user_agent TEXT,
        referrer TEXT,
        is_read BOOLEAN DEFAULT FALSE,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX idx_form_id (form_id),
        INDEX idx_created (created_at),
        FOREIGN KEY (form_id) REFERENCES contact_forms(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Redirects Table SEO Velocity
  $pdo->exec("CREATE TABLE IF NOT EXISTS redirects (
        id INT AUTO_INCREMENT PRIMARY KEY,
        source_url VARCHAR(500) NOT NULL,
        target_url VARCHAR(500) NOT NULL,
        redirect_type INT DEFAULT 301,
        hit_count INT DEFAULT 0,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY unique_source (source_url(255))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");

  // Shared runtime capabilities are installed once here and repaired only by Database Repair.
  voncms_schema_repair_runtime_capabilities($pdo);
  voncms_schema_seed_ai_config($pdo);
  $listingIndexResult = voncms_schema_repair_listing_indexes($pdo);
  $installWarnings = $listingIndexResult['warnings'];

  // DDL above can commit implicitly in MySQL. Keep all seed data transactional so
  // a late configuration write failure can be retried without duplicate owners.
  $pdo->beginTransaction();

  // 4. Create Admin User (auto-verified — no email verification needed for fresh install)
  $hashedPass = password_hash($adminPass, PASSWORD_BCRYPT);
  $stmt = $pdo->prepare(
    "INSERT INTO users (username, email, password, role, email_verified, verification_token, verification_token_expires) VALUES (:username, :email, :pass, 'Admin', 1, NULL, NULL)",
  );
  $stmt->execute(['username' => $adminUsername, 'email' => $adminEmail, 'pass' => $hashedPass]);

  // 5. Detect Base URL for domain_url setting
  $protocol = is_https() ? 'https://' : 'http://';
  $host = preg_replace('/[^a-zA-Z0-9.\-:]/', '', DataBoundary::serverString('HTTP_HOST')) ?? '';
  // SCRIPT_NAME is like /voncms/api/install.php
  $scriptPath = DataBoundary::serverString('SCRIPT_NAME');
  // Subdirectory detection (Path Agnostic Standard)
  $subDir = preg_replace('#/api(/.*)?$#i', '', $scriptPath) ?? '';
  $subDir = rtrim($subDir, '/');
  $detectedDomainUrl = $protocol . $host . ($subDir === '/' ? '' : $subDir);

  // 6. Insert Default Settings
  $defaultSettings = [
    ['general', 'domain_url', $detectedDomainUrl, 'string'],
    ['general', 'site_name', $siteTitle, 'string'],
    ['general', 'site_description', 'A modern content management system', 'string'],
    ['general', 'site_tagline', 'Modern Content Management', 'string'],
    ['general', 'posts_per_page', '6', 'number'],
    ['general', 'maintenance_mode', 'false', 'boolean'],
    ['general', 'email_smtp', '', 'string'],
    ['general', 'logo_url', '', 'string'],
    ['general', 'header_identity_mode', 'logo_and_text', 'string'],
    ['general', 'use_logo_as_title', 'false', 'boolean'],
    ['general', 'invert_logo_in_dark_mode', 'false', 'boolean'],
    ['general', 'favicon_url', '', 'string'],
    ['general', 'discussion_enabled', 'true', 'boolean'],
    ['general', 'registration_enabled', 'true', 'boolean'],
    ['general', 'permalink_structure', 'slug', 'string'],
    ['general', 'time_zone', 'UTC', 'string'],
    ['general', 'date_format', 'month_day_year_long', 'string'],
    [
      'ads',
      'ads_config',
      '{"adsEnabled":false,"headerAd":"","sidebarAd":"","inFeedAd":"","popupAd":""}',
      'json',
    ],
    ['theme', 'active_theme_id', 'theme-default', 'string'],
    [
      'theme',
      'customization',
      '{"primaryColor":"#0ea5ff","fontFamily":"Inter, sans-serif","borderRadius":"0.5rem"}',
      'json',
    ],
    [
      'media',
      'optimization',
      '{"enabled":false,"compressionLevel":"medium","convertToWebP":false,"maxWidth":1920,"maxHeight":1080}',
      'json',
    ],
    ['media', 'storage', '{"location":"local","folderStructure":"year_month","cdnUrl":""}', 'json'],
    ['media', 'performance', '{"lazyLoadImages":true,"lazyLoadIframes":true}', 'json'],
    [
      'navigation',
      'menu_items',
      '[{"id":"nav1","label":"Home","url":"home","type":"internal"}]',
      'json',
    ],
    [
      'sidebar',
      'layout',
      '[{"id":"w1","type":"trending","title":"Latest Stories","isVisible":true}]',
      'json',
    ],
    ['content', 'categories', '["Uncategorized","News","Updates"]', 'json'],
    ['plugins', 'active_plugins', '[]', 'json'],
    ['plugins', 'custom_plugins', '[]', 'json'],
    [
      'plugins',
      'plugin_config',
      '{"vp_promo_bar":{"text":"","linkUrl":"#","linkText":"Learn More"},"vp_gift_widget":{"targetUrl":"","tooltipText":""}}',
      'json',
    ],
    ['share', 'share_placement', 'none', 'string'],
  ];

  $settingsStmt = $pdo->prepare(
    'INSERT INTO settings (setting_group, setting_key, setting_value, setting_type, is_public) VALUES (?, ?, ?, ?, ?)',
  );
  foreach ($defaultSettings as $setting) {
    // Determine public status dynamically
    $isPublic = SecurityHelper::isSensitiveKey($setting[1]) ? 0 : 1;
    $setting[] = $isPublic;
    $settingsStmt->execute($setting);
  }
} catch (Throwable $e) {
  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
  ResponseHelper::sendError($e);
}

// 5. Write Config File
$configContent =
  "<?php
// VonCMS Configuration
// Generated by Installer on " .
  date('Y-m-d H:i:s') .
  "

// Keep safe host logging even during a files-only rollback without the optional helper.
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
    ini_set('log_errors', '1');
}
\$runtimeLogging = __DIR__ . '/core/RuntimeLogging.php';
if (is_file(\$runtimeLogging)) {
    require_once \$runtimeLogging;
    RuntimeLogging::configure(__DIR__);
}
unset(\$runtimeLogging);

\$db_host = " .
  var_export($dbHost, true) .
  ";
\$db_name = " .
  var_export($dbName, true) .
  ";
\$db_user = " .
  var_export($dbUser, true) .
  ";
\$db_pass = " .
  var_export($dbPass, true) .
  ";

try {
    \$dsn = \"mysql:host=\$db_host;dbname=\$db_name;charset=utf8mb4\";
    \$pdo = new PDO(\$dsn, \$db_user, \$db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC
    ]);
} catch (PDOException \$e) {
    // Soft fail - let index.php handle the error page display
    \$pdo = null;
}

// Helper functions (Added to ensure compatibility)
if (!function_exists('check_auth')) {
    function check_auth() {
        // Managed by security.php series
        return isset(\$_SESSION['user_id']); 
    }
}

if (!function_exists('sanitize_input')) {
    function sanitize_input(\$data) {
        if (is_array(\$data)) {
            foreach (\$data as \$key => \$value) {
                \$data[\$key] = sanitize_input(\$value);
            }
        } else {
            \$data = trim((string) (\$data ?? ''));
            \$data = stripslashes(\$data);
            \$data = htmlspecialchars(\$data, ENT_QUOTES, 'UTF-8');
        }
        return \$data;
    }
}
";

/**
 * @param string $existingContent
 * @param string $newBlock
 * @return string
 */
function mergeManagedHtaccessContent($existingContent, $newBlock)
{
  $blockPattern = '/^[ \t]*# BEGIN VonCMS\r?$[\s\S]*?^[ \t]*# END VonCMS\r?\n?/im';
  $managedBlockCount = preg_match_all('/^[ \t]*# BEGIN VonCMS\r?$/m', $existingContent);

  if ($managedBlockCount > 0) {
    $remainingContent = trim((string) preg_replace($blockPattern, '', $existingContent));
    return $remainingContent === ''
      ? rtrim($newBlock) . "\n"
      : $remainingContent . "\n\n" . rtrim($newBlock) . "\n";
  }

  if (strpos($existingContent, '## VonCMS Universal .htaccess') !== false) {
    $parts = explode('## VonCMS Universal .htaccess', $existingContent, 2);
    $prefixContent = trim($parts[0]);
    return $prefixContent === ''
      ? rtrim($newBlock) . "\n"
      : $prefixContent . "\n\n" . rtrim($newBlock) . "\n";
  }

  $existingContent = trim($existingContent);
  return $existingContent === ''
    ? rtrim($newBlock) . "\n"
    : $existingContent . "\n\n" . rtrim($newBlock) . "\n";
}

/**
 * @param string $filePath
 * @param string $htaccessContent
 * @return int|false
 */
function writeManagedHtaccess($filePath, $htaccessContent)
{
  if (!file_exists($filePath)) {
    return file_put_contents($filePath, rtrim($htaccessContent) . "\n");
  }

  $existingContent = (string) file_get_contents($filePath);
  @copy($filePath, $filePath . '.bak');

  return file_put_contents(
    $filePath,
    mergeManagedHtaccessContent($existingContent, $htaccessContent),
  );
}

/** Write a complete file through a same-directory temporary path before exposing it. */
function writeInstallerFileAtomically(string $filePath, string $contents, int $mode = 0644): bool
{
  $temporaryPath = $filePath . '.tmp-' . bin2hex(random_bytes(8));
  try {
    $written = @file_put_contents($temporaryPath, $contents, LOCK_EX);
    if ($written !== strlen($contents)) {
      return false;
    }
    @chmod($temporaryPath, $mode);

    if (file_exists($filePath) || !@rename($temporaryPath, $filePath)) {
      return false;
    }

    return true;
  } finally {
    if (is_file($temporaryPath)) {
      @unlink($temporaryPath);
    }
  }
}

if (writeInstallerFileAtomically($configFile, $configContent, 0600)) {
  try {
    $pdo->commit();
  } catch (Throwable $commitError) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    @unlink($configFile);
    ResponseHelper::sendError('Installation could not finalize database ownership.', 500);
  }

  // Also update site_settings.json with the Site Title if possible,
  // but currently that's handled by Node/PHP API separate from this config.
  // We will return success.
  // 6. Generate Universal .htaccess (Dynamic Base)
  // Works on root OR any subfolder without editing!

  $htaccessContent = <<<EOT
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
    RewriteCond %{REQUEST_URI}::$1 ^(/.+)/(.*)::\\2$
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
    RewriteRule ^index\.html$ index.php [L,QSA]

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
    RewriteRule ^(api\.php|index\.php)$ $1 [L]

    # Existing endpoint files were served above; missing API paths are not SPA routes.
    RewriteRule ^api/ - [R=404,L,NC]

    # Dynamic robots.txt
    RewriteRule ^robots\.txt$ robots.php [L]

    # Dynamic llms.txt (AI/LLM-friendly site summary)
    RewriteRule ^llms\.txt$ llms.php [L]

    # Dynamic sitemap.xml
    RewriteRule ^sitemap\.xml$ sitemap.php [L]

    # RSS feed (clean URL)
    RewriteRule ^rss$ rss.php [L]
    RewriteRule ^rss\.xml$ rss.php [L]
    RewriteRule ^feed$ rss.php [L]
    RewriteRule ^feed\.xml$ rss.php [L]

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

  // Write .htaccess to parent directory (root where index.php is)
  if (writeManagedHtaccess(__DIR__ . '/../.htaccess', $htaccessContent) === false) {
    $installWarnings[] =
      'Apache rules could not be written automatically. Check .htaccess permissions or run Repair .htaccess after signing in.';
  }

  // 7. Generate Uploads Shield
  $uploadsShieldPath = __DIR__ . '/../public/uploads';
  if (!is_dir($uploadsShieldPath)) {
    $uploadsShieldPath = __DIR__ . '/../uploads';
  }

  if (is_dir($uploadsShieldPath)) {
    $uploadsShieldFile = $uploadsShieldPath . '/.htaccess';
    $existingShield = is_file($uploadsShieldFile) ? @file_get_contents($uploadsShieldFile) : '';
    $shieldPlan = $existingShield === false ? null : UploadsShield::plan($existingShield);
    if ($shieldPlan !== null && in_array($shieldPlan['status'], ['markers', 'base'], true)) {
      $installWarnings[] =
        'uploads/.htaccess already holds other rules and was kept. Review it before accepting uploads: sign in, run Repair .htaccess and follow its message.';
    } elseif (
      $shieldPlan === null ||
      ($shieldPlan['status'] === 'write' &&
        ((is_file($uploadsShieldFile) && !@copy($uploadsShieldFile, $uploadsShieldFile . '.bak')) ||
          file_put_contents($uploadsShieldFile, $shieldPlan['content']) === false))
    ) {
      $installWarnings[] =
        'The uploads execution shield could not be written. Check uploads/.htaccess permissions before accepting uploads.';
    }
  }

  // 7. Create Installer Lock File (Security Patch)
  voncms_mark_publication_columns_ready(
    voncms_schema_listing_capabilities($pdo),
    voncms_schema_has_capability($pdo, 'post_daily_views'),
  );
  $lockContents = 'VonCMS Installed: ' . date('Y-m-d H:i:s') . "\n";
  if (!writeInstallerFileAtomically($lockFile, $lockContents)) {
    $installWarnings[] =
      'The installer lock file could not be written. von_config.php still blocks reinstallation; check file permissions.';
  }
  RelatedPostIndex::repair($pdo);
  InstallBootstrap::consume();

  echo json_encode([
    'success' => true,
    'message' => empty($installWarnings)
      ? 'Installation successful! Config written.'
      : 'Installation completed with server-rule warnings.',
    'warnings' => $installWarnings,
  ]);
} else {
  if ($pdo->inTransaction()) {
    $pdo->rollBack();
  }
  ResponseHelper::sendError('Failed to write von_config.php. Check permissions.', 500);
}
