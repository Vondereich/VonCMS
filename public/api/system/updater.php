<?php
/**
 * VonCMS System Updater
 *
 * Handles safe OTA updates from GitHub Releases.
 */

if (!defined('VONCMS_UPDATER_TESTING')) {
  // 1. LOAD SECURITY FIRST
  require_once __DIR__ . '/../../security.php';

  // 2. SEND HEADERS IMMEDIATELY
  sendApiHeaders('POST, OPTIONS');

  // 3. EXIT FOR PREFLIGHT
  if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
  }

  // 4. LOAD CONFIG LAST
  if (file_exists(__DIR__ . '/../../von_config.php')) {
    require_once __DIR__ . '/../../von_config.php';
  }

  // STRICT SECURITY CHECK: OTA updates can replace application code.
  SessionManager::requirePrimaryAdmin();
}

class SystemUpdater
{
  private const REPLACE_ON_UPDATE_DIRECTORIES = ['assets', 'docs'];

  /** @var string */
  private $rootPath;

  /** @var string */
  private $tempPath;

  /** @var string */
  private $backupPath;

  /** @var array<int, string> */
  private $logMessages = [];

  /** @var resource|null */
  private $lockHandle = null;

  /** @var int|null */
  private $testFailureAfterActivations = null;

  /** @var bool */
  private $testCleanupFailure = false;

  /** @var string|null Test-only failure at a specific payload deletion. */
  private $testRemovalFailurePath = null;

  // FILES TO NEVER TOUCH (Files AND Directories)
  /** @var array<int, string> */
  private $protected = [
    'von_config.php',
    '.htaccess',
    '.env',
    'data',
    'uploads',
    'backups',
    'temp_update',
    'public/data',
    'public/uploads',
    '.git',
    'node_modules',
  ];

  public function __construct()
  {
    // SMART ROOT DETECTION: Compatible with all VonCMS deployment structures
    // __DIR__ = .../api/system
    // /..     = .../api
    // /../..  = .../public (in standard deployment) or .../project_root (in Vite/dev)
    $this->rootPath = realpath(__DIR__ . '/../..') ?: dirname(__DIR__, 2);

    // SMART DETECTION: Are we sitting in a nested 'public' folder?
    // If so, our project root is actually one level up, but we want to update THIS level.
    // However, if we find another 'public/api' INSIDE here, it means we are in a dev structure.
    if (is_dir($this->rootPath . '/public/api')) {
      $this->rootPath = $this->rootPath . '/public';
    }

    $this->tempPath = $this->rootPath . '/temp_update';
    $this->backupPath = $this->rootPath . '/backups';

    // Ensure paths exist
    if (!defined('VONCMS_UPDATER_TESTING') && !file_exists($this->backupPath)) {
      mkdir($this->backupPath, 0755, true);
    }
  }

  /** Configure existing fault injection only in the isolated updater fixture. */
  public function configureTestFailures(
    ?int $afterActivations = null,
    ?string $removalPath = null,
    bool $cleanupFailure = false,
  ): void {
    if (!defined('VONCMS_UPDATER_TESTING') || VONCMS_UPDATER_TESTING !== true) {
      throw new LogicException('Updater fault injection is restricted to tests.');
    }
    $this->testFailureAfterActivations = $afterActivations;
    $this->testRemovalFailurePath = $removalPath;
    $this->testCleanupFailure = $cleanupFailure;
  }

  /**
   * @param string $msg
   * @return void
   */
  private function log($msg)
  {
    $entry = '[' . date('Y-m-d H:i:s') . '] ' . $msg;
    $this->logMessages[] = $entry;
    // Use PHP's configured error log; never create a plaintext log beside the endpoint.
    if (function_exists('error_log')) {
      @error_log('[VonCMS OTA] ' . str_replace(["\r", "\n", "\0"], ' ', $msg));
    }
  }

  /**
   * @return array<string, mixed>
   */
  public function checkPermissions()
  {
    $this->log('Checking permissions...');
    if (!class_exists('ZipArchive')) {
      return [
        'root_writable' => false,
        'root_path' => $this->rootPath,
        'error' => 'PHP ZipArchive extension is missing. Please enable it in php.ini.',
      ];
    }

    $rootWritable = is_writable($this->rootPath);

    // Double check for Windows: try to write a temp file
    if (!$rootWritable) {
      $testFile = $this->rootPath . '/.perm_test';
      if (@file_put_contents($testFile, 'test') !== false) {
        $rootWritable = true;
        @unlink($testFile);
      }
    }

    return [
      'root_writable' => $rootWritable,
      'root_path' => $this->rootPath, // Debug info
      'api_writable' => is_writable($this->rootPath . '/api'),
      'assets_writable' => is_writable($this->rootPath . '/assets'),
    ];
  }

  /**
   * @param string $version
   * @param string $downloadUrl
   * @param string|null $expectedHash
   * @return array<string, mixed>
   */
  public function startUpdate($version, $downloadUrl, $expectedHash = null)
  {
    $this->log("Starting update process to v$version...");
    ignore_user_abort(true); // Keep running even if connection drops
    set_time_limit(300);

    if (!$this->acquireUpdateLock()) {
      return [
        'status' => 'error',
        'message' => 'Another system update is already running.',
        'logs' => $this->logMessages,
      ];
    }

    $backupFile = null;

    try {
      // Pre-check ZipArchive
      if (!class_exists('ZipArchive')) {
        throw new Exception('PHP ZipArchive extension is missing. Please enable it in php.ini.');
      }

      // 0. Security Validation
      $this->validateOfficialReleaseUrl((string) $version, (string) $downloadUrl);
      $normalizedVersion = preg_replace('/^v\.?/i', '', trim((string) $version));
      if (!is_string($normalizedVersion) || !preg_match('/^\d+\.\d+\.\d+$/', $normalizedVersion)) {
        throw new Exception('Invalid update version.');
      }

      if (!$this->cleanup()) {
        throw new Exception('Could not clear previous temporary update files. Please retry.');
      }

      // 1. Pre-flight Checks
      $this->log('Step 1: Pre-flight checks');
      if (!is_writable($this->rootPath)) {
        throw new Exception('Root directory is not writable. Check permissions.');
      }

      // 2. Download Zip
      $this->log("Step 2: Downloading zip from $downloadUrl");
      $resolvedHash = $this->resolveExpectedHash($version, $downloadUrl, $expectedHash);
      $zipFile = $this->downloadFile($downloadUrl, $resolvedHash);
      $this->log("Download complete: $zipFile");

      // 3. Create Backup
      $this->log('Step 3: Creating backup');
      $backupFile = $this->createBackup();
      $this->log('Backup created');

      // 4. Extract & Verify
      $this->log('Step 4: Extracting update');
      $this->extractUpdate($zipFile);
      $this->log('Extraction complete');

      // 5. ATOMIC SWAP (The scary part)
      $this->log('Step 5: Performing swap');
      $this->performSwap($normalizedVersion);
      $this->log('Swap complete');

      // 6. Cleanup
      $this->log('Step 6: Cleanup');
      if (!$this->cleanup()) {
        $this->log(
          'Cleanup deferred: temporary update files could not be removed and will be retried on the next update.',
        );
      }
      $this->pruneBackups($backupFile);
      $this->log('Update Process Finished Successfully');

      return [
        'status' => 'success',
        'message' => "Successfully updated to $version",
        'backup' => $backupFile !== null ? basename($backupFile) : null,
        'logs' => $this->logMessages,
      ];
    } catch (Throwable $e) {
      $this->log('CRITICAL ERROR: ' . $e->getMessage());
      if (!$this->cleanup()) {
        $this->log('Cleanup deferred after failure: temporary update files remain.');
      }
      return [
        'status' => 'error',
        'message' => $e->getMessage(),
        'backup' => $backupFile !== null ? basename($backupFile) : null,
        'debug' => basename($e->getFile()) . ':' . $e->getLine(),
        'logs' => $this->logMessages,
      ];
    } finally {
      $this->releaseUpdateLock();
    }
  }

  private function acquireUpdateLock(): bool
  {
    $lockPath = $this->backupPath . '/.voncms-update.lock';
    $handle = @fopen($lockPath, 'c+');
    if ($handle === false) {
      return false;
    }
    $this->lockHandle = $handle;

    if (!@flock($this->lockHandle, LOCK_EX | LOCK_NB)) {
      fclose($this->lockHandle);
      $this->lockHandle = null;
      return false;
    }

    @ftruncate($this->lockHandle, 0);
    @fwrite($this->lockHandle, (string) getmypid());
    @fflush($this->lockHandle);
    return true;
  }

  private function releaseUpdateLock(): void
  {
    if (is_resource($this->lockHandle)) {
      @flock($this->lockHandle, LOCK_UN);
      @fclose($this->lockHandle);
    }
    $this->lockHandle = null;
  }

  /**
   * @param string $url
   * @return void
   */
  private function validateUrl($url)
  {
    $parts = parse_url((string) $url);
    if (
      !is_array($parts) ||
      isset($parts['user']) ||
      isset($parts['pass']) ||
      isset($parts['port']) ||
      isset($parts['fragment'])
    ) {
      throw new Exception('Invalid update URL.');
    }
    $host = (string) ($parts['host'] ?? '');
    $allowedHosts = [
      'github.com',
      'api.github.com',
      'codeload.github.com',
      'release-assets.githubusercontent.com',
      'objects.githubusercontent.com',
    ];

    if (!in_array($host, $allowedHosts)) {
      throw new Exception('Invalid download source. Only GitHub is allowed.');
    }

    // Additional protocol check
    if (!preg_match('/^https:\/\//', $url)) {
      throw new Exception('HTTPS is required for updates.');
    }
  }

  /**
   * @param string $location
   * @param string $currentUrl
   * @return string
   */
  private function resolveRedirectUrl($location, $currentUrl)
  {
    $location = trim((string) $location);
    if ($location === '') {
      throw new Exception('Download redirected without a Location header.');
    }

    if (preg_match('/^https?:\/\//i', $location)) {
      $this->validateUrl($location);
      return $location;
    }

    $scheme = (string) (parse_url($currentUrl, PHP_URL_SCHEME) ?? 'https');
    $host = (string) (parse_url($currentUrl, PHP_URL_HOST) ?? '');
    if (strpos($location, '//') === 0) {
      $resolved = $scheme . ':' . $location;
      $this->validateUrl($resolved);
      return $resolved;
    }

    if ($host === '') {
      throw new Exception('Download redirect could not be resolved.');
    }

    if (strpos($location, '/') === 0) {
      $resolved = $scheme . '://' . $host . $location;
    } else {
      $path = (string) (parse_url($currentUrl, PHP_URL_PATH) ?? '/');
      $basePath = rtrim(str_replace('\\', '/', dirname($path)), '/');
      $resolved = $scheme . '://' . $host . ($basePath === '' ? '' : $basePath) . '/' . $location;
    }

    $this->validateUrl($resolved);
    return $resolved;
  }

  /**
   * @param string $url
   * @param string $accept
   * @param string|null $saveTo
   * @param int $timeout
   * @param int $connectTimeout
   * @param int $maxBytes
   * @return array{status: int, body: string}
   */
  private function fetchWithValidatedRedirects(
    $url,
    $accept = 'application/octet-stream',
    $saveTo = null,
    $timeout = 60,
    $connectTimeout = 15,
    $maxBytes = 0,
  ) {
    $currentUrl = $url;
    $maxRedirects = 5;

    for ($redirects = 0; $redirects <= $maxRedirects; $redirects++) {
      $this->validateUrl($currentUrl);

      $handle = null;
      if ($saveTo !== null) {
        $handle = fopen($saveTo, 'w+');
        if (!$handle) {
          throw new Exception("Cannot create temp file: $saveTo");
        }
      }

      $redirectLocation = '';
      $currentStatus = 0;
      $responseBody = '';
      $downloadedBytes = 0;

      $ch = curl_init($currentUrl);
      curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => $saveTo === null,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_USERAGENT => 'VonCMS-Updater/1.0',
        CURLOPT_HTTPHEADER => ['Accept: ' . $accept],
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_TIMEOUT => $timeout,
        CURLOPT_CONNECTTIMEOUT => $connectTimeout,
        CURLOPT_HEADERFUNCTION => function ($curlHandle, $headerLine) use (
          &$redirectLocation,
          &$currentStatus,
        ) {
          $trimmed = trim($headerLine);
          if (preg_match('~^HTTP/\S+\s+(\d{3})~i', $trimmed, $matches)) {
            $currentStatus = (int) $matches[1];
            $redirectLocation = '';
          } elseif (stripos($trimmed, 'Location:') === 0) {
            $redirectLocation = trim(substr($trimmed, 9));
          }

          return strlen($headerLine);
        },
      ]);

      if ($handle !== null) {
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($curlHandle, $data) use (
          $handle,
          &$currentStatus,
          &$downloadedBytes,
          $maxBytes,
        ) {
          if ($currentStatus >= 300 && $currentStatus < 400) {
            return strlen($data);
          }

          $chunkLength = strlen($data);
          if ($maxBytes > 0 && $downloadedBytes + $chunkLength > $maxBytes) {
            return 0;
          }

          $written = fwrite($handle, $data);
          if ($written !== false) {
            $downloadedBytes += $written;
          }
          return $written === false ? 0 : $written;
        });
      }

      if (defined('CURLOPT_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
        curl_setopt($ch, CURLOPT_PROTOCOLS, CURLPROTO_HTTPS);
      }

      if (defined('CURLOPT_REDIR_PROTOCOLS') && defined('CURLPROTO_HTTPS')) {
        curl_setopt($ch, CURLOPT_REDIR_PROTOCOLS, CURLPROTO_HTTPS);
      }

      $result = curl_exec($ch);
      $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
      $curlError = curl_error($ch);

      if ($handle !== null) {
        fclose($handle);
      } elseif (is_string($result)) {
        $responseBody = $result;
      }

      if ($result === false || $curlError) {
        throw new Exception('Download failed: ' . ($curlError ?: 'Unknown cURL failure'));
      }

      if ($httpCode >= 300 && $httpCode < 400) {
        if ($redirects >= $maxRedirects) {
          throw new Exception('Download redirected too many times.');
        }

        if ($saveTo !== null) {
          @file_put_contents($saveTo, '');
        }
        $currentUrl = $this->resolveRedirectUrl($redirectLocation, $currentUrl);
        continue;
      }

      return [
        'status' => $httpCode,
        'body' => $responseBody,
      ];
    }

    throw new Exception('Download redirected too many times.');
  }

  /**
   * @return string Official release tag selected by the canonical Deploy URL.
   */
  private function validateOfficialReleaseUrl(string $version, string $downloadUrl): string
  {
    $normalized = preg_replace('/^v\.?/i', '', trim($version));
    if (!is_string($normalized) || !preg_match('/^\d+\.\d+\.\d+$/D', $normalized)) {
      throw new Exception('Invalid update version.');
    }
    $asset = 'VonCMS_v' . $normalized . '_Deploy.zip';
    foreach ([$normalized, 'v' . $normalized, 'v.' . $normalized] as $tag) {
      if (
        $downloadUrl ===
        'https://github.com/Vondereich/VonCMS/releases/download/' . $tag . '/' . $asset
      ) {
        return $tag;
      }
    }
    throw new Exception('Only the official VonCMS Deploy release asset is allowed.');
  }

  /** @param mixed $value */
  private function normalizeSha256($value): ?string
  {
    if (!is_string($value)) {
      return null;
    }
    $value = strtolower(trim((string) $value));
    if (strpos($value, 'sha256:') === 0) {
      $value = substr($value, 7);
    }

    return preg_match('/^[a-f0-9]{64}$/', $value) ? $value : null;
  }

  /**
   * @param string $url
   * @param string $accept
   * @return array{status: int, body: string}
   */
  protected function downloadRemoteBody($url, $accept = 'application/octet-stream')
  {
    return $this->fetchWithValidatedRedirects($url, $accept, null, 60, 15, 2097152);
  }

  /**
   * @param string $version
   * @param string $downloadUrl
   * @param string|null $expectedHash
   * @return string
   */
  private function resolveExpectedHash($version, $downloadUrl, $expectedHash = null)
  {
    // The request selects a release, never its trust anchor or checksum.
    $tag = $this->validateOfficialReleaseUrl((string) $version, (string) $downloadUrl);
    $release = $this->downloadRemoteBody(
      'https://api.github.com/repos/Vondereich/VonCMS/releases/tags/' . rawurlencode($tag),
      'application/vnd.github+json',
    );
    $releaseData = json_decode($release['body'], true);
    if (
      $release['status'] !== 200 ||
      !is_array($releaseData) ||
      ($releaseData['tag_name'] ?? '') !== $tag ||
      !empty($releaseData['draft']) ||
      !is_array($releaseData['assets'] ?? null)
    ) {
      throw new Exception('Official release metadata could not be verified.');
    }
    foreach ($releaseData['assets'] as $asset) {
      if (
        !is_array($asset) ||
        ($asset['browser_download_url'] ?? '') !== $downloadUrl ||
        ($asset['name'] ?? '') !== basename($downloadUrl)
      ) {
        continue;
      }
      $assetHash = $this->normalizeSha256($asset['digest'] ?? ($asset['sha256'] ?? ''));
      if ($assetHash) {
        $this->log('Resolved SHA256 digest from official GitHub release metadata.');
        return $assetHash;
      }
      $sidecarUrl = $downloadUrl . '.sha256';
      foreach ($releaseData['assets'] as $sidecarAsset) {
        if (
          !is_array($sidecarAsset) ||
          ($sidecarAsset['browser_download_url'] ?? '') !== $sidecarUrl
        ) {
          continue;
        }
        $sidecar = $this->downloadRemoteBody($sidecarUrl, 'text/plain');
        if (
          $sidecar['status'] === 200 &&
          preg_match(
            '/^([a-fA-F0-9]{64})(?:\\s+[^\\r\\n]+)?\\s*$/D',
            trim($sidecar['body']),
            $matches,
          )
        ) {
          return strtolower($matches[1]);
        }
      }
    }

    throw new Exception(
      'Integrity check failed: No SHA256 digest is available for this release package.',
    );
  }

  /** Seal the shared temporary root before writing any downloaded or staged payload. */
  private function prepareTemporaryDirectory(): void
  {
    if (is_link($this->tempPath) || (file_exists($this->tempPath) && !is_dir($this->tempPath))) {
      throw new Exception('Temporary update directory is not a regular directory.');
    }
    if (
      !is_dir($this->tempPath) &&
      !@mkdir($this->tempPath, 0755, true) &&
      !is_dir($this->tempPath)
    ) {
      throw new Exception('Could not create the private update directory.');
    }

    $shieldPath = $this->tempPath . '/.htaccess';
    $shield =
      "<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\nOptions -Indexes\n";
    if (is_link($shieldPath) || is_dir($shieldPath)) {
      throw new Exception('Temporary update protection is not a regular file.');
    }
    if (@file_get_contents($shieldPath) === $shield) {
      return;
    }

    $temporaryShield = $shieldPath . '.tmp-' . bin2hex(random_bytes(8));
    try {
      if (@file_put_contents($temporaryShield, $shield, LOCK_EX) !== strlen($shield)) {
        throw new Exception('Could not write temporary update protection.');
      }
      @chmod($temporaryShield, 0644);
      if (!@rename($temporaryShield, $shieldPath) || @file_get_contents($shieldPath) !== $shield) {
        throw new Exception('Could not activate temporary update protection.');
      }
    } finally {
      if (is_file($temporaryShield)) {
        @unlink($temporaryShield);
      }
    }
  }

  /**
   * @param string $url
   * @param string $expectedHash
   * @return string
   */
  private function downloadFile($url, $expectedHash)
  {
    // Increase execution time for large downloads
    set_time_limit(300); // 5 minutes

    $this->prepareTemporaryDirectory();
    $saveTo = $this->tempPath . '/update.zip';

    $download = $this->fetchWithValidatedRedirects(
      $url,
      'application/octet-stream',
      $saveTo,
      300,
      30,
      100 * 1024 * 1024,
    );
    $httpCode = $download['status'];

    if ($httpCode !== 200) {
      throw new Exception("Download failed: HTTP $httpCode");
    }

    // Verify file was downloaded
    if (!file_exists($saveTo) || filesize($saveTo) < 1000) {
      throw new Exception('Download incomplete or file too small');
    }
    // OTA updater integrity check
    $expectedHash = $this->normalizeSha256($expectedHash);
    if (!$expectedHash) {
      throw new Exception('Integrity check failed: Missing or invalid SHA256 digest.');
    }

    $actualHash = hash_file('sha256', $saveTo);
    if (!is_string($actualHash) || !hash_equals($expectedHash, $actualHash)) {
      throw new Exception('Integrity check failed: Update package hash mismatch.');
    }
    $this->log('Integrity check passed (SHA256 verified)');

    return $saveTo;
  }

  /**
   * @return string
   */
  private function createBackup()
  {
    $timestamp = date('Y-m-d_H-i-s');
    $backupFile = $this->backupPath . "/pre_update_$timestamp.zip";

    $zip = new ZipArchive();
    if ($zip->open($backupFile, ZipArchive::CREATE) !== true) {
      throw new Exception('Could not create backup zip.');
    }

    try {
      $items = @scandir($this->rootPath);
      if ($items === false) {
        throw new Exception('Could not read the current installation for backup.');
      }

      foreach ($items as $item) {
        if ($item === '.' || $item === '..' || $item === 'temp_update') {
          continue;
        }
        if ($this->isProtectedPath($item) && $item !== '.htaccess') {
          continue;
        }

        $path = $this->rootPath . '/' . $item;
        if (is_dir($path)) {
          $this->addFolderToZip($path, $zip, $item);
        } elseif (is_file($path) && !$zip->addFile($path, $item)) {
          throw new Exception('Could not add ' . $item . ' to the update backup.');
        }
      }

      if (!$zip->close() || !is_file($backupFile) || filesize($backupFile) <= 0) {
        throw new Exception('Update backup could not be finalized.');
      }
    } catch (Throwable $error) {
      $zip->close();
      @unlink($backupFile);
      throw $error;
    }

    return $backupFile;
  }

  /**
   * Keep the three newest update backups, always including the one from this update.
   * A backup that cannot be deleted is only logged; the update itself already succeeded.
   */
  private function pruneBackups(?string $currentBackup): void
  {
    $backups = [];
    foreach (@scandir($this->backupPath, SCANDIR_SORT_DESCENDING) ?: [] as $name) {
      if (
        preg_match('/^pre_update_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.zip$/D', $name) &&
        is_file($this->backupPath . '/' . $name)
      ) {
        $backups[] = $name;
      }
    }

    $current = $currentBackup !== null ? basename($currentBackup) : '';
    if (in_array($current, $backups, true)) {
      $backups = [$current, ...array_values(array_diff($backups, [$current]))];
    }

    foreach (array_slice($backups, 3) as $name) {
      $this->log(
        @unlink($this->backupPath . '/' . $name)
          ? "Removed old update backup: $name"
          : "Could not remove old update backup: $name",
      );
    }
  }

  /**
   * @param string $zipFile
   * @return void
   */
  private function extractUpdate($zipFile)
  {
    $this->prepareTemporaryDirectory();
    $zip = new ZipArchive();
    if ($zip->open($zipFile) === true) {
      $this->validateArchive($zip);
      $extractPath = $this->tempPath . '/extracted';
      if (!is_dir($extractPath) && !@mkdir($extractPath, 0755, true)) {
        $zip->close();
        throw new Exception('Failed to create update extraction directory.');
      }
      if (!$zip->extractTo($extractPath)) {
        $zip->close();
        throw new Exception('Failed to extract update ZIP.');
      }
      $zip->close();
    } else {
      throw new Exception('Failed to open update ZIP.');
    }
  }

  private function validateArchive(ZipArchive $zip): void
  {
    if ($zip->numFiles <= 0 || $zip->numFiles > 5000) {
      throw new Exception('Update archive contains an invalid number of entries.');
    }

    $totalSize = 0;
    for ($index = 0; $index < $zip->numFiles; $index++) {
      $stat = $zip->statIndex($index);
      if (!is_array($stat) || !isset($stat['name'])) {
        throw new Exception('Update archive contains an unreadable entry.');
      }

      $entryName = str_replace('\\', '/', (string) $stat['name']);
      if (
        $entryName === '' ||
        strpos($entryName, "\0") !== false ||
        strpos($entryName, '/') === 0 ||
        preg_match('/^[a-zA-Z]:\//', $entryName) ||
        preg_match('~(^|/)\.\.(/|$)~', $entryName)
      ) {
        throw new Exception('Update archive contains an unsafe path.');
      }

      $entrySize = (int) ($stat['size'] ?? 0);
      if ($entrySize < 0 || $entrySize > 100 * 1024 * 1024) {
        throw new Exception('Update archive contains an oversized entry.');
      }
      $totalSize += $entrySize;
      if ($totalSize > 512 * 1024 * 1024) {
        throw new Exception('Update archive is too large when extracted.');
      }
    }
  }

  /**
   * @param mixed $path
   * @return string
   */
  private function normalizeRelativePath($path)
  {
    if (!is_string($path)) {
      throw new InvalidArgumentException('Invalid update path.');
    }
    return trim(str_replace('\\', '/', ltrim((string) $path, './')), '/');
  }

  /**
   * @param string $relativePath
   * @return bool
   */
  private function isProtectedPath($relativePath)
  {
    $normalized = $this->normalizeRelativePath($relativePath);
    if ($normalized === '') {
      return false;
    }

    // Preserve any existing .htaccess file, even in nested custom folders.
    if (basename($normalized) === '.htaccess') {
      return true;
    }

    foreach ($this->protected as $item) {
      if ($normalized === $this->normalizeRelativePath($item)) {
        return true;
      }
    }

    return false;
  }

  /**
   * @return void
   */
  private function performSwap(string $expectedVersion)
  {
    $this->prepareTemporaryDirectory();
    $sourceBase = $this->tempPath . '/extracted';
    $this->log("Swap started. Base: $sourceBase");

    $source = $this->findDeepRoot($sourceBase);

    if (!$source) {
      $items = is_dir($sourceBase) ? scandir($sourceBase) : ['dir_not_found'];
      $this->log(
        'Error: Could not find valid update root. Items in base: ' . implode(', ', $items),
      );
      throw new Exception('Update package structure is invalid. Use the VonCMS Deploy ZIP.');
    }

    $metadataPath = $source . '/metadata.json';
    $metadata = json_decode((string) @file_get_contents($metadataPath), true);
    if (!is_array($metadata) || !is_string($metadata['version'] ?? null)) {
      throw new Exception('Update package version metadata is invalid.');
    }
    $packageVersion = $metadata['version'];
    if ($packageVersion !== $expectedVersion) {
      throw new Exception('Update package version does not match the requested release.');
    }
    $minPhp = null;
    if (array_key_exists('minPhp', $metadata)) {
      $declaredMinimum = $metadata['minPhp'];
      if (!is_string($declaredMinimum) || !preg_match('/^\d+\.\d+\.\d+$/D', $declaredMinimum)) {
        throw new Exception('Update package minimum PHP metadata is invalid.');
      }
      $minPhp = $declaredMinimum;
    }
    if ($minPhp !== null && version_compare(PHP_VERSION, $minPhp, '<')) {
      throw new Exception(
        'This update requires PHP ' .
          $minPhp .
          '+; current PHP is ' .
          PHP_VERSION .
          '. Upgrade PHP through your hosting provider before retrying. No live files were changed.',
      );
    }

    $this->log('Staging from discovered root: ' . $source);
    $stageRoot = $this->tempPath . '/staged-release';
    $rollbackRoot = $this->tempPath . '/rollback-release';
    $this->stageReleasePayload($source, $stageRoot);

    $this->log('Activating staged release with rollback journal.');
    $this->activateStagedPayload($stageRoot, $rollbackRoot);

    $this->log('Swap Finished Successfully');
  }

  private function stageReleasePayload(string $source, string $stageRoot): void
  {
    if ($this->pathExists($stageRoot) && !$this->removePath($stageRoot)) {
      throw new Exception('Could not clear the previous staged update payload.');
    }
    if (!@mkdir($stageRoot, 0755, true) && !is_dir($stageRoot)) {
      throw new Exception('Could not create the staged update payload directory.');
    }

    $items = @scandir($source);
    if ($items === false) {
      throw new Exception('Could not read the extracted update payload.');
    }

    foreach ($items as $item) {
      if ($item === '.' || $item === '..' || $item === '__MACOSX') {
        continue;
      }
      if ($this->isProtectedPath($item)) {
        $this->log("Skipping protected item: $item");
        continue;
      }

      $sourceItem = $source . '/' . $item;
      $stagedItem = $stageRoot . '/' . $item;
      if (is_dir($sourceItem) && !is_link($sourceItem)) {
        $this->recursiveCopy($sourceItem, $stagedItem, $item);
      } elseif (is_file($sourceItem) && !$this->forceCopyFile($sourceItem, $stagedItem)) {
        throw new Exception('Could not stage update file: ' . $item);
      } elseif (!is_file($sourceItem)) {
        throw new Exception('Update payload contains an unsupported item: ' . $item);
      }
    }
  }

  private function activateStagedPayload(string $stageRoot, string $rollbackRoot): void
  {
    $items = @scandir($stageRoot);
    if ($items === false) {
      throw new Exception('Could not read the staged update payload.');
    }

    $schemaHelper = __DIR__ . '/../publication_time_helper.php';
    if (is_file($schemaHelper)) {
      require_once $schemaHelper;
      if (function_exists('voncms_clear_display_name_cache')) {
        voncms_clear_display_name_cache(
          $this->rootPath . '/data/schema-capabilities.json.display-name-cache',
        );
      }
    }

    $journal = [];
    $activationCount = 0;

    try {
      foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
          continue;
        }
        if (in_array($item, self::REPLACE_ON_UPDATE_DIRECTORIES, true)) {
          $this->activateManagedReleaseDirectory(
            $stageRoot . '/' . $item,
            $this->rootPath . '/' . $item,
            $rollbackRoot,
            $journal,
            $activationCount,
          );
          continue;
        }
        $this->activateStagedPath(
          $stageRoot . '/' . $item,
          $this->rootPath . '/' . $item,
          $rollbackRoot,
          $journal,
          $activationCount,
        );
      }
    } catch (Throwable $error) {
      $rollbackErrors = $this->restoreActivationJournal($journal);
      if (!empty($rollbackErrors)) {
        throw new Exception(
          'Update activation failed and automatic rollback could not complete. The pre-update backup is retained for manual recovery.',
          0,
          $error,
        );
      }

      $this->log('Automatic rollback restored the pre-update release after activation failure.');
      throw $error;
    }
  }

  /** @param list<array{destination: string, previous: string|null}> $journal */
  private function activateStagedPath(
    string $stagedPath,
    string $destinationPath,
    string $rollbackRoot,
    array &$journal,
    int &$activationCount,
  ): void {
    if (is_dir($stagedPath) && !is_link($stagedPath)) {
      $this->ensureDestinationDirectory(
        $destinationPath,
        $rollbackRoot,
        $journal,
        $activationCount,
      );
      $items = @scandir($stagedPath);
      if ($items === false) {
        throw new Exception('Could not read staged directory: ' . basename($stagedPath));
      }
      foreach ($items as $item) {
        if ($item !== '.' && $item !== '..') {
          $this->activateStagedPath(
            $stagedPath . '/' . $item,
            $destinationPath . '/' . $item,
            $rollbackRoot,
            $journal,
            $activationCount,
          );
        }
      }
      return;
    }

    if (!is_file($stagedPath)) {
      throw new Exception('Staged update payload contains an unsupported item.');
    }

    $previousPath = $this->moveDestinationAside($destinationPath, $rollbackRoot, count($journal));
    if (!@rename($stagedPath, $destinationPath)) {
      if ($previousPath !== null && $this->pathExists($previousPath)) {
        @rename($previousPath, $destinationPath);
      }
      throw new Exception('Could not activate update file: ' . basename($destinationPath));
    }

    $this->recordActivation($journal, $destinationPath, $previousPath, $activationCount);
  }

  /** @param list<array{destination: string, previous: string|null}> $journal */
  private function activateManagedReleaseDirectory(
    string $stagedPath,
    string $destinationPath,
    string $rollbackRoot,
    array &$journal,
    int &$activationCount,
  ): void {
    if (!is_dir($stagedPath) || is_link($stagedPath)) {
      throw new Exception('Managed release directory is missing from the update payload.');
    }

    $previousPath = $this->moveDestinationAside($destinationPath, $rollbackRoot, count($journal));
    if (!@rename($stagedPath, $destinationPath)) {
      if ($previousPath !== null && $this->pathExists($previousPath)) {
        @rename($previousPath, $destinationPath);
      }
      throw new Exception(
        'Could not activate managed release directory: ' . basename($destinationPath),
      );
    }

    $this->recordActivation($journal, $destinationPath, $previousPath, $activationCount);
  }

  /** @param list<array{destination: string, previous: string|null}> $journal */
  private function ensureDestinationDirectory(
    string $destinationPath,
    string $rollbackRoot,
    array &$journal,
    int &$activationCount,
  ): void {
    if (is_dir($destinationPath) && !is_link($destinationPath)) {
      return;
    }

    $previousPath = $this->moveDestinationAside($destinationPath, $rollbackRoot, count($journal));
    if (!@mkdir($destinationPath, 0755, true) && !is_dir($destinationPath)) {
      if ($previousPath !== null && $this->pathExists($previousPath)) {
        @rename($previousPath, $destinationPath);
      }
      throw new Exception('Could not prepare update directory: ' . basename($destinationPath));
    }

    $this->recordActivation($journal, $destinationPath, $previousPath, $activationCount);
  }

  private function moveDestinationAside(
    string $destinationPath,
    string $rollbackRoot,
    int $sequence,
  ): ?string {
    if (!$this->pathExists($destinationPath)) {
      return null;
    }
    if (!is_dir($rollbackRoot) && !@mkdir($rollbackRoot, 0755, true)) {
      throw new Exception('Could not create the update rollback directory.');
    }

    $previousPath = $rollbackRoot . '/entry-' . $sequence . '-' . bin2hex(random_bytes(4));
    if (!@rename($destinationPath, $previousPath)) {
      throw new Exception('Could not preserve the existing release item for rollback.');
    }

    return $previousPath;
  }

  /** @param list<array{destination: string, previous: string|null}> $journal */
  private function recordActivation(
    array &$journal,
    string $destinationPath,
    ?string $previousPath,
    int &$activationCount,
  ): void {
    $journal[] = [
      'destination' => $destinationPath,
      'previous' => $previousPath,
    ];
    $activationCount++;

    if (
      $this->testFailureAfterActivations !== null &&
      $activationCount >= $this->testFailureAfterActivations
    ) {
      throw new Exception('Test failure injection after staged activation.');
    }
  }

  /** @param list<array{destination: string, previous: string|null}> $journal
   * @return list<string>
   */
  private function restoreActivationJournal(array $journal): array
  {
    $errors = [];
    foreach (array_reverse($journal) as $entry) {
      $destinationPath = (string) ($entry['destination'] ?? '');
      $previousPath = $entry['previous'] ?? null;
      if ($destinationPath === '') {
        continue;
      }

      if ($this->pathExists($destinationPath) && !$this->removePath($destinationPath)) {
        $errors[] = basename($destinationPath) . ': could not remove staged item';
        continue;
      }
      if (
        is_string($previousPath) &&
        $this->pathExists($previousPath) &&
        !@rename($previousPath, $destinationPath)
      ) {
        $errors[] = basename($destinationPath) . ': could not restore previous item';
      }
    }

    return $errors;
  }

  private function pathExists(string $path): bool
  {
    return file_exists($path) || is_link($path);
  }

  private function removePath(string $path): bool
  {
    if (defined('VONCMS_UPDATER_TESTING') && $this->testRemovalFailurePath === $path) {
      return false;
    }
    if (is_link($path) || is_file($path)) {
      return @unlink($path);
    }
    if (!is_dir($path)) {
      return true;
    }

    $items = @scandir($path);
    if ($items === false) {
      return false;
    }
    foreach ($items as $item) {
      if ($item !== '.' && $item !== '..' && !$this->removePath($path . '/' . $item)) {
        return false;
      }
    }

    return @rmdir($path);
  }

  /**
   * @param string $dir
   * @return string|null
   */
  private function findDeepRoot($dir)
  {
    if (!is_dir($dir)) {
      return null;
    }
    $items = @scandir($dir);
    if ($items === false) {
      return null;
    }

    $filtered = array_diff($items, ['.', '..', '__MACOSX']);

    // Check if this dir is a root
    if (
      in_array('assets', $filtered, true) &&
      in_array('api', $filtered, true) &&
      in_array('docs', $filtered, true) &&
      in_array('index.html', $filtered, true) &&
      in_array('metadata.json', $filtered, true)
    ) {
      return $dir;
    }

    // Search deeper
    foreach ($filtered as $item) {
      $path = $dir . '/' . $item;
      if (is_dir($path)) {
        $root = $this->findDeepRoot($path);
        if ($root) {
          return $root;
        }
      }
    }

    return null;
  }

  // Atomic Force Copy with Rename-Aside Strategy
  /**
   * @param string $src
   * @param string $dst
   * @return bool
   */
  private function forceCopyFile($src, $dst)
  {
    $destinationDirectory = dirname($dst);
    if (!is_dir($destinationDirectory) && !@mkdir($destinationDirectory, 0755, true)) {
      return false;
    }

    $temp = $dst . '.update.' . bin2hex(random_bytes(6));
    $previous = null;
    try {
      if (!@copy($src, $temp)) {
        return false;
      }

      clearstatcache(true, $src);
      clearstatcache(true, $temp);
      if (
        @filesize($src) !== @filesize($temp) ||
        @hash_file('sha256', $src) !== @hash_file('sha256', $temp)
      ) {
        return false;
      }

      if (is_file($dst)) {
        $previous = $dst . '.previous.' . bin2hex(random_bytes(6));
        if (!@rename($dst, $previous)) {
          return false;
        }
      }

      if (!@rename($temp, $dst)) {
        if ($previous !== null && is_file($previous)) {
          @rename($previous, $dst);
        }
        return false;
      }

      $temp = null;
      if ($previous !== null) {
        @unlink($previous);
      }
      return true;
    } finally {
      if (is_string($temp) && is_file($temp)) {
        @unlink($temp);
      }
    }
  }

  // --- Helpers ---

  /**
   * @param string $dir
   * @param ZipArchive $zipArchive
   * @param string $zipDir
   * @return void
   */
  private function addFolderToZip($dir, $zipArchive, $zipDir)
  {
    if (!is_dir($dir)) {
      return;
    }
    $files = new RecursiveIteratorIterator(
      new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
      RecursiveIteratorIterator::SELF_FIRST,
    );
    $resolvedDirectory = realpath($dir);
    if ($resolvedDirectory === false) {
      throw new Exception('Could not resolve backup directory.');
    }

    foreach ($files as $file) {
      if (!($file instanceof SplFileInfo) || ($resolvedFile = $file->getRealPath()) === false) {
        throw new Exception('Could not resolve backup item.');
      }
      $file = $resolvedFile;
      $relativePath = substr($file, strlen($resolvedDirectory) + 1);
      if ($file === $resolvedDirectory) {
        continue;
      } // Ignore self

      if (is_dir($file)) {
        if (!$zipArchive->addEmptyDir("$zipDir/$relativePath")) {
          throw new Exception('Could not add backup directory: ' . $zipDir . '/' . $relativePath);
        }
      } elseif (is_file($file)) {
        if (!$zipArchive->addFile($file, "$zipDir/$relativePath")) {
          throw new Exception('Could not add backup file: ' . $zipDir . '/' . $relativePath);
        }
      }
    }
  }

  /**
   * @param string $src
   * @param string $dst
   * @param string $relativeBase
   * @return void
   */
  private function recursiveCopy($src, $dst, $relativeBase = '')
  {
    if (!is_dir($src)) {
      throw new Exception("Source not found for copy: $src");
    }

    $dir = opendir($src);
    if ($dir === false) {
      throw new Exception("Failed to open directory: $src");
    }

    if (!file_exists($dst) && !@mkdir($dst, 0755, true)) {
      closedir($dir);
      throw new Exception("Failed to create directory: $dst");
    }

    while (false !== ($file = readdir($dir))) {
      if ($file != '.' && $file != '..') {
        $relativePath = $relativeBase === '' ? $file : $relativeBase . '/' . $file;

        if ($this->isProtectedPath($relativePath)) {
          $this->log('Skipping protected item: ' . $relativePath);
          continue;
        }

        if (is_dir($src . '/' . $file)) {
          $this->recursiveCopy($src . '/' . $file, $dst . '/' . $file, $relativePath);
        } else {
          if (!$this->forceCopyFile($src . '/' . $file, $dst . '/' . $file)) {
            closedir($dir);
            throw new Exception('Failed to copy ' . $relativePath);
          }
        }
      }
    }
    closedir($dir);
  }

  private function cleanup(): bool
  {
    if (!$this->pathExists($this->tempPath)) {
      return true;
    }

    try {
      $this->prepareTemporaryDirectory();
    } catch (Throwable $error) {
      // No new payload may be created when the directory cannot be sealed.
      return false;
    }

    if (defined('VONCMS_UPDATER_TESTING') && $this->testCleanupFailure) {
      return false;
    }

    for ($attempt = 1; $attempt <= 3; $attempt++) {
      if ($this->removeTemporaryTree()) {
        return true;
      }

      clearstatcache(true, $this->tempPath);
      if (!$this->pathExists($this->tempPath)) {
        return true;
      }

      if ($attempt < 3) {
        usleep(50000 * $attempt);
      }
    }

    return false;
  }

  /** A failed payload deletion must never remove the directory's HTTP shield. */
  private function removeTemporaryTree(): bool
  {
    $items = @scandir($this->tempPath);
    if ($items === false) {
      return false;
    }
    foreach ($items as $item) {
      if (
        $item !== '.' &&
        $item !== '..' &&
        $item !== '.htaccess' &&
        !$this->removePath($this->tempPath . '/' . $item)
      ) {
        return false;
      }
    }
    $shieldPath = $this->tempPath . '/.htaccess';
    if ($this->pathExists($shieldPath) && !@unlink($shieldPath)) {
      return false;
    }
    return @rmdir($this->tempPath);
  }
}

// REQUEST HANDLER - Wrapped in try-catch for safety
if (!defined('IN_API')) {
  ob_start(); // Start output buffering

  try {
    $action = $_GET['action'] ?? '';
    $updater = new SystemUpdater();

    if ($action === 'check') {
      $permissions = $updater->checkPermissions();
      // Return CSRF token for the next step
      ob_end_clean(); // Clear any stray output
      echo json_encode([
        'status' => 'success',
        'data' => $permissions,
        'csrf_token' => CSRFProtection::getToken(),
      ]);
    } elseif ($action === 'start') {
      // Only accept POST for destructive actions
      if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        ob_end_clean();
        ResponseHelper::sendError('POST required', 405);
      }

      // Read input ONCE and store it
      $rawInput = CSRFProtection::getRequestBody();
      $input = json_decode($rawInput, true);
      if (!is_array($input)) {
        ob_end_clean();
        ResponseHelper::sendError('Invalid update request payload.', 400);
      }

      CSRFProtection::requireToken();

      foreach (['download_url', 'version', 'expected_hash'] as $field) {
        if (
          array_key_exists($field, $input) &&
          $input[$field] !== null &&
          !is_scalar($input[$field])
        ) {
          ob_end_clean();
          ResponseHelper::sendError('Invalid update request payload.', 400);
        }
      }

      $url = trim((string) ($input['download_url'] ?? ''));
      $version = trim((string) ($input['version'] ?? 'unknown'));
      $expectedHash = isset($input['expected_hash'])
        ? trim((string) $input['expected_hash'])
        : null;

      if (!$url) {
        ob_end_clean();
        ResponseHelper::sendError('No download URL provided', 400);
      }

      $result = $updater->startUpdate($version, $url, $expectedHash);
      ob_end_clean(); // Clear buffer before output
      echo json_encode($result);
    } else {
      ob_end_clean();
      if (!isset($pdo)) {
        ResponseHelper::sendError('Database not configured', 503);
      }
    }
  } catch (Throwable $e) {
    // Catch ANY error (including fatal errors in PHP 7+)
    ob_end_clean(); // Clear buffer
    ResponseHelper::sendError('Server error: ' . $e->getMessage(), 500);
  }
}
