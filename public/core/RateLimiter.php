<?php

// Internal module only; even a server without rewrite rules must refuse direct requests.
if (
  !defined('VONCMS_CORE_LOADED') ||
  (is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
    realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
) {
  http_response_code(403);
  echo 'Forbidden';
  exit();
}

/**
 * Rate Limiting (IP-based)
 */
class RateLimiter
{
  /** @var string $storageDir */
  private static $storageDir = __DIR__ . '/../data/rate_limits/';
  /** @var int $maxAttempts */
  private static $maxAttempts = 5;
  /** @var int $lockoutTime */
  private static $lockoutTime = 900; // 15 minutes in seconds
  /** @var array<string, bool> $reportedStorageFailures */
  private static $reportedStorageFailures = [];

  private static function reportStorageFailure(string $operation, bool $failOpen = true): void
  {
    if (isset(self::$reportedStorageFailures[$operation])) {
      return;
    }

    self::$reportedStorageFailures[$operation] = true;
    error_log(
      'VonCMS Security: rate-limit storage unavailable during ' .
        $operation .
        ($failOpen
          ? '; this request is temporarily fail-open.'
          : '; the protected request is temporarily refused.'),
    );
  }

  private static function ensureStorageDirectory(): bool
  {
    if (is_dir(self::$storageDir)) {
      // Windows' directory Read-only attribute is not its write ACL. File I/O below
      // remains authoritative, with the existing fail-open/fail-closed contracts.
      return PHP_OS_FAMILY === 'Windows' || is_writable(self::$storageDir);
    }

    return @mkdir(self::$storageDir, 0755, true) || is_dir(self::$storageDir);
  }

  /**
   * Get client IP (secure - does NOT trust X-Forwarded-For)
   */
  private static function getClientIP(): string
  {
    // SECURITY: Only trust REMOTE_ADDR, not X-Forwarded-For
    // X-Forwarded-For can be spoofed by attackers to bypass rate limiting
    $address = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    return is_string($address) ? $address : '0.0.0.0';
  }

  /**
   * Get rate limit file path
   * @param string $identifier
   * @return string|null
   */
  private static function getFilePath($identifier, bool $failOpen = true)
  {
    if (!self::ensureStorageDirectory()) {
      self::reportStorageFailure('directory preparation', $failOpen);
      return null;
    }
    return self::$storageDir . md5($identifier) . '.json';
  }

  /**
   * Report whether the file-backed limiter can persist and lock a probe.
   *
   * @return array{healthy: bool, message: string}
   */
  public static function getStorageHealth(): array
  {
    if (!self::ensureStorageDirectory()) {
      self::reportStorageFailure('health check');
      return ['healthy' => false, 'message' => 'Rate-limit storage is not writable.'];
    }

    $probe = self::$storageDir . '.health-' . bin2hex(random_bytes(8));
    $handle = @fopen($probe, 'x');
    if ($handle === false) {
      self::reportStorageFailure('health check');
      return ['healthy' => false, 'message' => 'Rate-limit storage is not writable.'];
    }

    $healthy = false;
    try {
      if (@flock($handle, LOCK_EX)) {
        $healthy = @fwrite($handle, 'ok') === 2 && @fflush($handle);
        @flock($handle, LOCK_UN);
      }
    } finally {
      @fclose($handle);
      @unlink($probe);
    }

    if (!$healthy) {
      self::reportStorageFailure('health check');
      return ['healthy' => false, 'message' => 'Rate-limit storage cannot persist locks.'];
    }

    return ['healthy' => true, 'message' => 'Rate-limit storage is healthy.'];
  }

  /**
   * Consume one fixed-window attempt from a bounded, expiry-pruned ledger.
   * Fixed namespaces/shards prevent attacker-selected identifiers creating files.
   * Storage failures refuse this action only; login storage remains independent.
   *
   * @param string $identifier
   * @param int $maxAttempts
   * @param int $windowSeconds
   * @param string $namespace
   * @return bool
   */
  public static function consumeFixedWindow(
    $identifier,
    $maxAttempts,
    $windowSeconds,
    $namespace = 'recovery',
  ) {
    return self::consumeFixedWindows(
      [(string) $identifier => [$maxAttempts, $windowSeconds]],
      $namespace,
    );
  }

  /** Reserve every related quota together, without allocating keys on a denial.
   * @param array<string, array{0: int, 1: int}> $limits Identifier => [maximum, window seconds].
   */
  public static function consumeFixedWindows(array $limits, string $namespace = 'recovery'): bool
  {
    $submission = in_array(
      $namespace,
      [
        'submission-contact',
        'submission-comment',
        'submission-newsletter',
        'submission-comment-member',
      ],
      true,
    );
    $partitioned =
      in_array($namespace, ['analytics-request', 'analytics-issue', 'analytics-session'], true) ||
      $submission;
    if (
      $limits === [] ||
      count($limits) > 8 ||
      ($partitioned && count($limits) !== 1) ||
      (!$partitioned &&
        !in_array(
          $namespace,
          [
            'recovery',
            'recovery-trap',
            'login',
            'login-recovery',
            'analytics',
            'verification-resend',
            'registration',
            'security-log',
            'submission-contact',
            'submission-comment',
            'submission-newsletter',
          ],
          true,
        ))
    ) {
      return false;
    }
    // Keep the old login namespace for partial upgrades/rollback; new login code does not use it.
    $ledger = match ($namespace) {
      'login' => 'login-account-ledger:v1',
      'recovery-trap' => 'recovery-trap-ledger:v1',
      'login-recovery' => 'login-recovery-ledger:v1',
      'analytics' => 'analytics-admission-ledger:v1',
      'verification-resend' => 'verification-resend-ledger:v1',
      'registration' => 'registration-ledger:v1',
      'security-log' => 'security-event-ledger:v1',
      'submission-contact' => 'submission-contact-ledger:v1',
      'submission-comment' => 'submission-comment-ledger:v1',
      'submission-newsletter' => 'submission-newsletter-ledger:v1',
      default => 'fixed-window-ledger:v1',
    };
    $identifier = (string) array_key_first($limits);
    $shard = $partitioned
      ? hash('sha256', $submission ? self::submissionShardIdentity($identifier) : $identifier)[0]
      : '';
    if ($partitioned) {
      // Fixed 16 shards per purpose, never a file per attacker-selected address.
      $ledger = $namespace . '-ledger:v2:' . $shard;
    }
    $file = self::getFilePath($ledger, false);
    if ($file === null) {
      return false;
    }
    $handle = @fopen($file, 'c+');

    if ($handle === false) {
      self::reportStorageFailure('fixed-window open', false);
      return false;
    }

    if (!@flock($handle, LOCK_EX)) {
      self::reportStorageFailure('fixed-window lock', false);
      @fclose($handle);
      return false;
    }

    $accepted = false;
    try {
      rewind($handle);
      $raw = stream_get_contents($handle, 1048577);
      if (!is_string($raw)) {
        throw new RuntimeException('Unreadable fixed-window ledger.');
      }
      $now = time();
      $data = self::decodeFixedWindowLedger($raw, $now);
      if ($partitioned && !$submission && $raw === '') {
        // Import once while holding this shard's lock. Nonempty JSON marks initialization,
        // even when this first request is denied. Old/rollback writers keep their own ledger.
        $legacyFile = self::$storageDir . md5('analytics-admission-ledger:v1') . '.json';
        if (file_exists($legacyFile)) {
          $legacyHandle = @fopen($legacyFile, 'r');
          if ($legacyHandle === false) {
            throw new RuntimeException('Unreadable legacy analytics ledger.');
          }
          try {
            if (!@flock($legacyHandle, LOCK_SH)) {
              throw new RuntimeException('Unavailable legacy analytics lock.');
            }
            $legacyRaw = stream_get_contents($legacyHandle, 1048577);
            if (!is_string($legacyRaw)) {
              throw new RuntimeException('Unreadable legacy analytics ledger.');
            }
            foreach (self::decodeFixedWindowLedger($legacyRaw, $now) as $key => $bucket) {
              if ($key[0] === $shard) {
                $data[$key] = $bucket;
              }
            }
          } finally {
            @flock($legacyHandle, LOCK_UN);
            @fclose($legacyHandle);
          }
        }
        self::writeFixedWindowLedger($handle, $data);
      }
      $legacySubmission = [];
      if ($submission && !isset($data[hash('sha256', $identifier)])) {
        // Preserve active pre-upgrade counters for this exact identity, not the
        // old ledger's global capacity. Never allocate new keys in the old file.
        $legacyPurpose =
          $namespace === 'submission-comment-member' ? 'submission-comment' : $namespace;
        $legacyFile = self::$storageDir . md5($legacyPurpose . '-ledger:v1') . '.json';
        if (is_file($legacyFile)) {
          $legacyHandle = @fopen($legacyFile, 'r');
          if ($legacyHandle === false) {
            throw new RuntimeException('Unreadable legacy submission ledger.');
          }
          try {
            if (!@flock($legacyHandle, LOCK_SH)) {
              throw new RuntimeException('Unavailable legacy submission lock.');
            }
            $legacyRaw = stream_get_contents($legacyHandle, 1048577);
            if (!is_string($legacyRaw)) {
              throw new RuntimeException('Unreadable legacy submission ledger.');
            }
            $legacySubmission = self::decodeFixedWindowLedger($legacyRaw, $now);
          } finally {
            @flock($legacyHandle, LOCK_UN);
            @fclose($legacyHandle);
          }
        }
      }
      $pending = [];
      foreach ($limits as $identifier => [$maxAttempts, $windowSeconds]) {
        $maxAttempts = max(1, (int) $maxAttempts);
        $windowSeconds = max(1, (int) $windowSeconds);
        $key = hash('sha256', (string) $identifier);
        if (!isset($data[$key]) && isset($legacySubmission[$key])) {
          if (count($data) >= 4096) {
            return false;
          }
          $data[$key] = $legacySubmission[$key];
        }
        if (isset($data[$key])) {
          if ($data[$key]['attempts'] >= $maxAttempts) {
            return false;
          }
          continue;
        }
        if (count($data) + count($pending) >= 4096) {
          return false;
        }
        $bucket = [
          'attempts' => 0,
          'window_started_at' => $now,
          'window_seconds' => $windowSeconds,
        ];
        // Preserve active pre-upgrade quotas, without creating or deleting legacy files.
        $legacyFile = self::$storageDir . md5('fixed-window:' . (string) $identifier) . '.json';
        if ($namespace === 'recovery' && is_file($legacyFile)) {
          $legacyHandle = @fopen($legacyFile, 'r');
          if ($legacyHandle === false) {
            throw new RuntimeException('Unreadable legacy recovery quota.');
          }
          try {
            if (!@flock($legacyHandle, LOCK_SH)) {
              throw new RuntimeException('Unavailable legacy recovery lock.');
            }
            $legacyRaw = stream_get_contents($legacyHandle, 1025);
            $legacy = is_string($legacyRaw) ? json_decode($legacyRaw, true) : null;
            if (
              !is_string($legacyRaw) ||
              strlen($legacyRaw) > 1024 ||
              !is_array($legacy) ||
              !is_int($legacy['attempts'] ?? null) ||
              $legacy['attempts'] < 0 ||
              !is_int($legacy['window_started_at'] ?? null) ||
              $legacy['window_started_at'] <= 0
            ) {
              throw new RuntimeException('Invalid legacy recovery quota.');
            }
            if ($legacy['window_started_at'] > $now - $windowSeconds) {
              $bucket['attempts'] = $legacy['attempts'];
              $bucket['window_started_at'] = $legacy['window_started_at'];
            }
          } finally {
            @flock($legacyHandle, LOCK_UN);
            @fclose($legacyHandle);
          }
        }
        if ($bucket['attempts'] >= $maxAttempts) {
          return false;
        }
        $pending[$key] = $bucket;
      }
      // Admit all quotas or none. Rotating IPs cannot allocate pair keys after email denial.
      $data += $pending;
      foreach ($limits as $identifier => $limit) {
        $key = hash('sha256', (string) $identifier);
        if (!isset($data[$key])) {
          throw new RuntimeException('Missing reserved fixed-window bucket.');
        }
        $data[$key]['attempts']++;
      }
      self::writeFixedWindowLedger($handle, $data);
      $accepted = true;
    } catch (Throwable $e) {
      self::reportStorageFailure('fixed-window ledger', false);
      $accepted = false;
    } finally {
      @flock($handle, LOCK_UN);
      @fclose($handle);
    }

    return $accepted;
  }

  /**
   * Validate and expiry-prune both current and imported fixed-window buckets.
   * @return array<string, array{attempts: int, window_started_at: int, window_seconds: int}>
   */
  private static function decodeFixedWindowLedger(string $raw, int $now): array
  {
    $data = $raw === '' ? [] : json_decode($raw, true);
    if (strlen($raw) > 1048576 || !is_array($data) || count($data) > 4096) {
      throw new RuntimeException('Invalid fixed-window ledger.');
    }
    $validated = [];
    foreach ($data as $key => $bucket) {
      if (
        !is_string($key) ||
        strlen($key) !== 64 ||
        !ctype_xdigit($key) ||
        !is_array($bucket) ||
        !is_int($bucket['attempts'] ?? null) ||
        $bucket['attempts'] < 0 ||
        !is_int($bucket['window_started_at'] ?? null) ||
        $bucket['window_started_at'] <= 0 ||
        !is_int($bucket['window_seconds'] ?? null) ||
        $bucket['window_seconds'] < 1
      ) {
        throw new RuntimeException('Invalid fixed-window bucket.');
      }
      if ($bucket['window_started_at'] <= $now - $bucket['window_seconds']) {
        continue;
      }
      $validated[$key] = [
        'attempts' => $bucket['attempts'],
        'window_started_at' => $bucket['window_started_at'],
        'window_seconds' => $bucket['window_seconds'],
      ];
    }
    return $validated;
  }

  /**
   * @param resource $handle Caller holds LOCK_EX throughout read/reserve/write.
   * @param array<string, array{attempts: int, window_started_at: int, window_seconds: int}> $data
   */
  private static function writeFixedWindowLedger($handle, array $data): void
  {
    $payload = json_encode($data);
    rewind($handle);
    if (!is_string($payload) || strlen($payload) > 1048576 || !@ftruncate($handle, 0)) {
      throw new RuntimeException('Cannot persist fixed-window ledger.');
    }
    $written = 0;
    while ($written < strlen($payload)) {
      $bytes = @fwrite($handle, substr($payload, $written));
      if ($bytes === false || $bytes === 0) {
        throw new RuntimeException('Incomplete fixed-window ledger write.');
      }
      $written += $bytes;
    }
    if (!@fflush($handle)) {
      throw new RuntimeException('Cannot flush fixed-window ledger.');
    }
  }

  /** Refund only this authenticated request, never other failures on a shared IP. */
  public static function refundSuccessfulAttempt(string $identifier): void
  {
    $file = self::getFilePath($identifier);
    if ($file === null || !is_file($file)) {
      return;
    }
    $handle = @fopen($file, 'r+');
    if ($handle === false) {
      self::reportStorageFailure('success refund open');
      return;
    }
    try {
      if (!flock($handle, LOCK_EX)) {
        self::reportStorageFailure('success refund lock');
        return;
      }
      $data = json_decode((string) stream_get_contents($handle), true);
      if (!is_array($data) || !is_int($data['attempts'] ?? null) || $data['attempts'] < 1) {
        return;
      }
      if ($data['attempts'] === self::$maxAttempts) {
        $data['lockout_until'] = 0;
        $penalty = $data['penalty_level'] ?? 0;
        $data['penalty_level'] = max(0, (is_numeric($penalty) ? (int) $penalty : 0) - 1);
      }
      $data['attempts']--;
      $payload = json_encode($data);
      rewind($handle);
      if (
        !is_string($payload) ||
        !ftruncate($handle, 0) ||
        fwrite($handle, $payload) !== strlen($payload) ||
        !fflush($handle)
      ) {
        self::reportStorageFailure('success refund write');
      }
    } finally {
      flock($handle, LOCK_UN);
      fclose($handle);
    }
  }

  /** Seconds until this identity may try again, or 0 when it is not locked. */
  public static function retryAfterSeconds(string $identifier): int
  {
    $file = self::getFilePath($identifier);
    $handle = $file !== null && is_file($file) ? @fopen($file, 'r') : false;
    if ($handle === false) {
      return 0;
    }
    $data = flock($handle, LOCK_SH)
      ? json_decode((string) stream_get_contents($handle), true)
      : null;
    flock($handle, LOCK_UN);
    fclose($handle);
    $lockoutUntil = is_array($data) ? $data['lockout_until'] ?? 0 : 0;
    return is_numeric($lockoutUntil) ? max(0, (int) $lockoutUntil - time()) : 0;
  }

  /**
   * A completed email reset proves account ownership, so a locked address gets one
   * sign-in try. A wrong password starts a lock of the same length again, and three grants a day keep
   * repeated resets of an own account from buying guesses against other accounts. The original end of
   * the lock is kept, so the address has its normal tries again once the lock would have ended anyway.
   */
  public static function allowAttemptAfterRecovery(string $identifier): void
  {
    if (
      self::retryAfterSeconds($identifier) === 0 ||
      !self::consumeFixedWindow('login-recovery:' . $identifier, 3, 86400, 'login-recovery')
    ) {
      return;
    }
    $file = self::getFilePath($identifier);
    $handle = $file !== null ? @fopen($file, 'r+') : false;
    if ($handle === false) {
      self::reportStorageFailure('recovery grant open');
      return;
    }
    try {
      if (!flock($handle, LOCK_EX)) {
        self::reportStorageFailure('recovery grant lock');
        return;
      }
      $data = json_decode((string) stream_get_contents($handle), true);
      $lockoutUntil = is_array($data) ? $data['lockout_until'] ?? 0 : 0;
      if (!is_array($data) || !is_numeric($lockoutUntil) || (int) $lockoutUntil <= time()) {
        return;
      }
      $penalty = $data['penalty_level'] ?? 0;
      $payload = json_encode([
        'attempts' => self::$maxAttempts - 1,
        'lockout_until' => 0,
        'penalty_level' => max(0, (is_numeric($penalty) ? (int) $penalty : 0) - 1),
        'recovered_until' => (int) $lockoutUntil,
      ]);
      rewind($handle);
      if (
        !is_string($payload) ||
        !ftruncate($handle, 0) ||
        fwrite($handle, $payload) !== strlen($payload) ||
        !fflush($handle)
      ) {
        self::reportStorageFailure('recovery grant write');
      }
    } finally {
      flock($handle, LOCK_UN);
      fclose($handle);
    }
  }

  /** IPv6 privacy addresses share their subnet's login quota, not forwarded headers. */
  public static function normalizeLoginAddress(string $address): string
  {
    $packed = @inet_pton($address);
    if (
      $packed !== false &&
      strlen($packed) === 16 &&
      substr($packed, 0, 12) === str_repeat("\0", 10) . "\xff\xff"
    ) {
      return (string) inet_ntop(substr($packed, 12));
    }
    if ($packed !== false && strlen($packed) === 16) {
      return bin2hex(substr($packed, 0, 8)) . '/64';
    }
    return $packed !== false ? (string) inet_ntop($packed) : 'unknown';
  }

  /**
   * These prefixes are server-owned public submission identities, never namespaces
   * chosen by request data. Keep authenticated comment authors separate from guests.
   * @return array{identifier: string, namespace: string}|null
   */
  private static function getPublicSubmissionQuota(string $identifier): ?array
  {
    foreach (
      [
        'contact:' => 'submission-contact',
        'comment:ip:' => 'submission-comment',
        'newsletter:' => 'submission-newsletter',
      ]
      as $prefix => $namespace
    ) {
      if (str_starts_with($identifier, $prefix)) {
        return [
          'identifier' =>
            $prefix . self::normalizeLoginAddress(substr($identifier, strlen($prefix))),
          'namespace' => $namespace,
        ];
      }
    }
    return str_starts_with($identifier, 'comment:user:')
      ? ['identifier' => $identifier, 'namespace' => 'submission-comment-member']
      : null;
  }

  /** One rotating IPv6 /48 (or IPv4 /24) cannot choose all purpose shards.
   * Individual quotas remain /64/address; this is capacity placement, not a subnet ban.
   */
  private static function submissionShardIdentity(string $identifier): string
  {
    foreach (['contact:', 'comment:ip:', 'newsletter:'] as $prefix) {
      if (!str_starts_with($identifier, $prefix)) {
        continue;
      }
      $address = substr($identifier, strlen($prefix));
      if (preg_match('/^[a-f0-9]{16}\/64$/D', $address)) {
        return $prefix . substr($address, 0, 12) . '/48';
      }
      $packed = @inet_pton($address);
      return $packed !== false && strlen($packed) === 4
        ? $prefix . bin2hex(substr($packed, 0, 3)) . '/24'
        : $identifier;
    }
    return $identifier;
  }

  /** @param array{identifier: string, namespace: string} $quota */
  private static function consumePublicSubmissionQuota(array $quota): bool
  {
    return self::consumeFixedWindow(
      $quota['identifier'],
      self::$maxAttempts,
      self::$lockoutTime,
      $quota['namespace'],
    );
  }

  /**
   * Reserve an attempt under an exclusive lock. Public submissions use bounded
   * ledgers; an existing legacy public quota is additionally enforced until its
   * lockout expires. Never create a legacy file for a new submission identity.
   * The threshold attempt is allowed, then the escalating lockout applies.
   * Only authentication retains its existing fail-open storage contract.
   *
   * @param string|null $identifier
   * @return bool
   */
  public static function consumeAttempt($identifier = null)
  {
    $identifier = $identifier ?? self::getClientIP();
    $publicQuota = self::getPublicSubmissionQuota($identifier);
    $failOpen = $publicQuota === null;
    $file = self::getFilePath($identifier, $failOpen);
    if ($file === null) {
      return $failOpen;
    }
    if ($publicQuota !== null && (is_link($file) || (file_exists($file) && !is_file($file)))) {
      self::reportStorageFailure('public legacy path', false);
      return false;
    }
    $handle = $publicQuota === null ? @fopen($file, 'c+') : @fopen($file, 'r+');
    if ($handle === false) {
      if ($publicQuota !== null && !file_exists($file) && !is_link($file)) {
        return self::consumePublicSubmissionQuota($publicQuota);
      }
      self::reportStorageFailure('attempt open', $failOpen);
      return $failOpen;
    }

    if (!@flock($handle, LOCK_EX)) {
      self::reportStorageFailure('attempt lock', $failOpen);
      @fclose($handle);
      return $failOpen;
    }

    $accepted = true;
    $loginThrottleEvent = null;
    try {
      rewind($handle);
      $raw =
        $publicQuota === null ? stream_get_contents($handle) : @stream_get_contents($handle, 1025);
      $existing = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
      if (
        $publicQuota !== null &&
        (!is_string($raw) ||
          strlen($raw) > 1024 ||
          !is_array($existing) ||
          !is_int($existing['attempts'] ?? null) ||
          $existing['attempts'] < 0 ||
          !is_int($existing['lockout_until'] ?? null) ||
          $existing['lockout_until'] < 0 ||
          !is_int($existing['penalty_level'] ?? 0) ||
          ($existing['penalty_level'] ?? 0) < 0)
      ) {
        self::reportStorageFailure('public legacy state', false);
        return false;
      }
      $data = is_array($existing)
        ? $existing
        : ['attempts' => 0, 'lockout_until' => 0, 'penalty_level' => 0];
      $now = time();
      $lockoutValue = $data['lockout_until'] ?? 0;
      $lockoutUntil = is_numeric($lockoutValue) ? (int) $lockoutValue : 0;

      if ($lockoutUntil > $now) {
        // Observe only the trusted login namespace, without rewriting quota state.
        // Reservations include invalid input, not just wrong passwords: this is
        // a repeated-attempt signal, never proof of an attacker or a break-in.
        if (
          str_starts_with((string) $identifier, 'login:ip:') &&
          class_exists('SecurityLogger', false)
        ) {
          $loginThrottleEvent = [
            'signal' => 'repeated_login_attempts',
            'attempt_limit' => self::$maxAttempts,
            'retry_after_seconds' => $lockoutUntil - $now,
          ];
        }
        return false;
      }

      if ($publicQuota !== null) {
        if ($lockoutUntil > 0 || $data['attempts'] === 0) {
          // This exact public identity is known and its legacy quota has expired.
          // No directory scan or deletion of login/recovery/unknown quota files.
          // A deferred unlink is safe: the expired file still cannot bypass the ledger.
          @unlink($file);
          return self::consumePublicSubmissionQuota($publicQuota);
        }
        if (
          $data['attempts'] >= self::$maxAttempts ||
          !self::consumePublicSubmissionQuota($publicQuota)
        ) {
          return false;
        }
        // Both budgets must admit the request. The legacy lock stays held through
        // its reservation, retaining the old last allowance and active penalties.
      }

      $recoveredUntil = $data['recovered_until'] ?? 0;
      $recoveredUntil = is_numeric($recoveredUntil) ? (int) $recoveredUntil : 0;
      $liftedLockEnded = $lockoutUntil === 0 && $recoveredUntil > 0 && $recoveredUntil <= $now;
      if ($lockoutUntil > 0 || $liftedLockEnded) {
        $data['attempts'] = 0;
        $data['lockout_until'] = 0;
        unset($data['recovered_until']);
      }

      $attempts = $data['attempts'] ?? 0;
      $penalty = $data['penalty_level'] ?? 0;
      $data['attempts'] = (is_numeric($attempts) ? (int) $attempts : 0) + 1;
      // A grant lowers the penalty for its own try only; waiting out the lock would have kept it.
      $data['penalty_level'] =
        (is_numeric($penalty) ? (int) $penalty : 0) + ($liftedLockEnded ? 1 : 0);
      if ($data['attempts'] >= self::$maxAttempts) {
        $data['penalty_level']++;
        $multipliers = [1 => 1, 2 => 4];
        $multiplier = $multipliers[$data['penalty_level']] ?? 96;
        $data['lockout_until'] = $now + self::$lockoutTime * $multiplier;
      }

      $payload = json_encode($data);
      rewind($handle);
      $stored =
        is_string($payload) &&
        @ftruncate($handle, 0) &&
        @fwrite($handle, $payload) === strlen($payload) &&
        @fflush($handle);
      if (!$stored) {
        self::reportStorageFailure('attempt write', $failOpen);
        if (!$failOpen) {
          return false;
        }
      }
    } finally {
      @flock($handle, LOCK_UN);
      @fclose($handle);
      // Independent, bounded observation: never rewrite the denied login quota.
      // Cap at one event/network/15 minutes and 60 events/minute across the site.
      if ($loginThrottleEvent !== null) {
        try {
          if (
            self::consumeFixedWindows(
              ['security:login:' . $identifier => [1, 900], 'security:login:global' => [60, 60]],
              'security-log',
            )
          ) {
            SecurityLogger::log('login_rate_limited', 'high', $loginThrottleEvent, true);
          }
        } catch (Throwable $ignored) {
          // Observation failure must never admit a rejected authentication request.
        }
      }
    }

    return $accepted;
  }

  /**
   * Check if IP is rate limited
   * @param string|null $identifier
   * @return bool
   */
  public static function isLimited($identifier = null)
  {
    $identifier = $identifier ?? self::getClientIP();
    $file = self::getFilePath($identifier);
    if ($file === null) {
      return false;
    }

    if (!file_exists($file)) {
      return false;
    }

    $raw = @file_get_contents($file);
    if (!is_string($raw)) {
      self::reportStorageFailure('attempt read');
      return false;
    }
    $data = json_decode($raw, true);
    $data = is_array($data) ? $data : [];
    $attempts = $data['attempts'] ?? 0;
    $lockoutUntil = $data['lockout_until'] ?? 0;

    // Check if still locked out
    if ($lockoutUntil > time()) {
      return true;
    }

    // Reset attempts if lockout expired, but preserve penalty level
    if ($lockoutUntil > 0 && $lockoutUntil <= time()) {
      $data['attempts'] = 0;
      $data['lockout_until'] = 0;
      $payload = json_encode($data);
      if (!is_string($payload) || @file_put_contents($file, $payload, LOCK_EX) === false) {
        self::reportStorageFailure('attempt reset write');
      }
      return false;
    }

    return false;
  }

  /**
   * Record failed attempt
   * @param string|null $identifier
   * @return void
   */
  public static function recordAttempt($identifier = null)
  {
    self::consumeAttempt($identifier);
  }

  /**
   * Reset attempts (on successful login)
   * @param string|null $identifier
   * @return void
   */
  public static function reset($identifier = null)
  {
    $identifier = $identifier ?? self::getClientIP();
    $file = self::getFilePath($identifier);
    if ($file === null) {
      return;
    }

    if (file_exists($file) && !@unlink($file)) {
      self::reportStorageFailure('attempt reset');
    }
  }

  /**
   * Require not rate limited or die
   * @param string|null $identifier
   * @return void
   */
  public static function requireNotLimited($identifier = null)
  {
    if (
      defined('CRAWLER_PAGE_RENDER') &&
      CRAWLER_PAGE_RENDER === true &&
      ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    ) {
      return; // Avoid visitor rate-limit storage for a public crawler GET.
    }
    if (self::isLimited($identifier)) {
      sendApiHeaders();
      http_response_code(429);
      echo json_encode(['error' => 'Too many requests. Please try again later.']);
      exit();
    }
  }

  /**
   * Atomically reserve an authentication attempt or terminate when locked out.
   *
   * @param string|null $identifier
   * @return void
   */
  public static function requireAttempt($identifier = null)
  {
    if (!self::consumeAttempt($identifier)) {
      sendApiHeaders();
      $wait = self::retryAfterSeconds($identifier ?? self::getClientIP());
      if ($wait > 0) {
        header('Retry-After: ' . $wait);
      }
      http_response_code(429);
      echo json_encode(['error' => 'Too many requests. Please try again later.']);
      exit();
    }
  }
}
