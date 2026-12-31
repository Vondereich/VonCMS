<?php

declare(strict_types=1);

if (
  !defined('VONCMS_CORE_LOADED') ||
  (is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
    realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
) {
  http_response_code(403);
  exit('Forbidden');
}

/** Signature Version 4 for S3 single-request operations without query parameters. */
final class VonCmsS3Signer
{
  public const EMPTY_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

  /** @param array<string, string> $headers */
  public static function authorization(
    string $method,
    string $canonicalUri,
    string $region,
    #[SensitiveParameter] string $accessKey,
    #[SensitiveParameter] string $secret,
    array $headers,
    string $payloadHash,
    string $timestamp,
  ): string {
    $headers['x-amz-date'] = $timestamp;
    $headers['x-amz-content-sha256'] = $payloadHash;
    $normalized = [];
    foreach ($headers as $name => $value) {
      if (!preg_match('/^[a-zA-Z0-9-]+$/D', $name) || preg_match('/[\r\n]/', $value)) {
        throw new InvalidArgumentException('Invalid object request header.');
      }
      $name = strtolower($name);
      if (isset($normalized[$name])) {
        throw new InvalidArgumentException('Duplicate object request header.');
      }
      $normalized[$name] = preg_replace('/[ \t]+/', ' ', trim($value));
    }
    if (
      !isset($normalized['host']) ||
      !preg_match('/^[0-9]{8}T[0-9]{6}Z$/D', $timestamp) ||
      !preg_match('/^[a-f0-9]{64}$/D', $payloadHash) ||
      !str_starts_with($canonicalUri, '/') ||
      preg_match('/[\r\n?#]/', $canonicalUri)
    ) {
      throw new InvalidArgumentException('Invalid object signature input.');
    }
    ksort($normalized, SORT_STRING);
    $canonicalHeaders = '';
    foreach ($normalized as $name => $value) {
      $canonicalHeaders .= $name . ':' . $value . "\n";
    }
    $signedHeaders = implode(';', array_keys($normalized));
    $request = implode("\n", [
      $method,
      $canonicalUri,
      '',
      $canonicalHeaders,
      $signedHeaders,
      $payloadHash,
    ]);
    $date = substr($timestamp, 0, 8);
    $scope = $date . '/' . $region . '/s3/aws4_request';
    $toSign = "AWS4-HMAC-SHA256\n" . $timestamp . "\n" . $scope . "\n" . hash('sha256', $request);
    $dateKey = hash_hmac('sha256', $date, 'AWS4' . $secret, true);
    $regionKey = hash_hmac('sha256', $region, $dateKey, true);
    $serviceKey = hash_hmac('sha256', 's3', $regionKey, true);
    $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);
    $signature = hash_hmac('sha256', $toSign, $signingKey);
    return 'AWS4-HMAC-SHA256 Credential=' .
      $accessKey .
      '/' .
      $scope .
      ',SignedHeaders=' .
      $signedHeaders .
      ',Signature=' .
      $signature;
  }
}

/** A remote storage failure with a cause the administrator can act on. */
final class VonCmsMediaStorageException extends RuntimeException
{
  /** @param 'credentials'|'bucket'|'provider'|'network'|'time'|'delivery'|'delivery-blocked' $reason */
  public function __construct(string $message, public readonly string $reason)
  {
    parent::__construct($message, 503);
  }
}

/** Canonical server-owned identity; no local filesystem path or credentials are persisted. */
final class VonCmsMediaObject
{
  public function __construct(
    public readonly string $storageId,
    public readonly string $key,
    public readonly int $bytes,
    public readonly string $mime,
    public readonly string $sha256,
    public readonly string $writeId,
  ) {}
}

/**
 * First provider preset: Cloudflare R2 Standard. The authenticated endpoint and public
 * delivery origin are deliberately separate. The caller still owns record persistence,
 * whole-set activation, reference checks, and recovery.
 */
final class VonCmsMediaObjectStorage
{
  private const MAX_BYTES = 32 * 1024 * 1024;
  /** Every upload gets a new key, so a stored object never changes under the same address. */
  private const CACHE_CONTROL = 'public, max-age=31536000, immutable';
  private const MEDIA_TYPES = [
    'jpg' => ['image/jpeg'],
    'jpeg' => ['image/jpeg'],
    'png' => ['image/png'],
    'gif' => ['image/gif'],
    'webp' => ['image/webp'],
    'ico' => ['image/x-icon', 'image/vnd.microsoft.icon'],
  ];
  private readonly string $host;
  private readonly string $storageId;
  private readonly string $prefix;
  private readonly string $origin;
  private ?float $deadline = null;

  /**
   * @param null|Closure(string, string, array<string, string>, resource|null, int, float): array{status: int, headers: array<string, string>} $transport
   */
  private function __construct(
    string $accountId,
    private readonly string $bucket,
    #[SensitiveParameter] private readonly string $accessKey,
    #[SensitiveParameter] private readonly string $secret,
    string $installationId,
    string $origin,
    private readonly ?Closure $transport,
    ?string $endpoint,
  ) {
    if (
      !preg_match('/^[a-f0-9]{32}$/D', $accountId) ||
      !preg_match('/^[a-z0-9][a-z0-9-]{1,61}[a-z0-9]$/D', $bucket) ||
      !preg_match('/^[A-Za-z0-9]{16,128}$/D', $accessKey) ||
      !preg_match('/^[!-~]{16,256}$/D', $secret) ||
      !preg_match('/^[a-f0-9]{32}$/D', $installationId)
    ) {
      throw new InvalidArgumentException('Invalid R2 configuration.');
    }
    $parsed = parse_url($origin);
    if (
      !is_array($parsed) ||
      ($parsed['scheme'] ?? null) !== 'https' ||
      !is_string($parsed['host'] ?? null) ||
      !preg_match(
        '/^(?:[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/D',
        $parsed['host'],
      ) ||
      count(array_diff(array_keys($parsed), ['scheme', 'host', 'path'])) !== 0 ||
      !in_array($parsed['path'] ?? '', ['', '/'], true)
    ) {
      throw new InvalidArgumentException('Media delivery must use a separate HTTPS origin.');
    }
    $this->host = $endpoint ?? self::r2Endpoint($accountId);
    if (
      !in_array(
        $this->host,
        [self::r2Endpoint($accountId), self::r2Endpoint($accountId, true)],
        true,
      )
    ) {
      throw new InvalidArgumentException('Invalid R2 endpoint.');
    }
    $publicHost = strtolower($parsed['host']);
    if (
      strlen($publicHost) > 253 ||
      $publicHost === 'r2.cloudflarestorage.com' ||
      str_ends_with($publicHost, '.r2.cloudflarestorage.com') ||
      str_ends_with($publicHost, '.localhost') ||
      str_ends_with($publicHost, '.local') ||
      str_ends_with($publicHost, '.internal')
    ) {
      throw new InvalidArgumentException('Media delivery must use a separate HTTPS origin.');
    }
    $this->origin = 'https://' . $publicHost;
    $this->prefix = 'voncms/' . $installationId . '/';
    $this->storageId = self::storageId($this->host, $bucket, $installationId);
  }

  /**
   * Only the account's own R2 endpoints are usable: the default one, or the EU one for a
   * bucket created with EU jurisdiction. The optional transport exists for controlled
   * driver fixtures, never an HTTP or settings input.
   *
   * @param null|Closure(string, string, array<string, string>, resource|null, int, float): array{status: int, headers: array<string, string>} $transport
   */
  public static function r2(
    string $accountId,
    string $bucket,
    #[SensitiveParameter] string $accessKey,
    #[SensitiveParameter] string $secret,
    string $installationId,
    string $origin,
    ?Closure $transport = null,
    ?string $endpoint = null,
  ): self {
    return new self(
      $accountId,
      $bucket,
      $accessKey,
      $secret,
      $installationId,
      $origin,
      $transport,
      $endpoint,
    );
  }

  public static function r2Endpoint(string $accountId, bool $euJurisdiction = false): string
  {
    return $accountId . ($euJurisdiction ? '.eu' : '') . '.r2.cloudflarestorage.com';
  }

  /** Identifies one installation's own objects in one bucket. */
  public static function storageId(string $endpoint, string $bucket, string $installationId): string
  {
    return hash('sha256', 'r2:' . $endpoint . '/' . $bucket . '/' . $installationId);
  }

  /** No request starts or keeps running after this time (microtime). */
  public function setDeadline(?float $deadline): void
  {
    $this->deadline = $deadline;
  }

  public function __debugInfo(): array
  {
    return ['provider' => 'r2', 'storageId' => $this->storageId];
  }

  public function __serialize(): array
  {
    throw new LogicException('Remote credentials cannot be serialized.');
  }

  public static function newVersion(): string
  {
    return bin2hex(random_bytes(16));
  }

  /**
   * The key keeps the upload path, so the public address still names the same upload as
   * the local `/uploads/...` address.
   */
  public function prepareObject(
    string $version,
    string $path,
    string $localFile,
    string $mime,
  ): VonCmsMediaObject {
    $key = $this->prefix . $version . '/uploads/' . $path;
    if (!$this->ownsKey($key) || !self::mimeMatchesKey($key, $mime)) {
      throw new InvalidArgumentException('Invalid media object key or MIME.');
    }
    [$stream, $bytes, $sha256] = self::openLocal($localFile, $key);
    fclose($stream);
    return new VonCmsMediaObject(
      $this->storageId,
      $key,
      $bytes,
      $mime,
      $sha256,
      bin2hex(random_bytes(16)),
    );
  }

  /** Persist the prepared record before this call. A lost result can be reconciled by verify(). */
  public function upload(VonCmsMediaObject $object, string $localFile): void
  {
    $this->assertOwned($object);
    [$stream, $bytes, $sha256] = self::openLocal($localFile, $object->key);
    try {
      if ($bytes !== $object->bytes || !hash_equals($object->sha256, $sha256)) {
        throw new RuntimeException('Local object changed after preparation.');
      }
      $response = $this->request(
        'PUT',
        $object,
        [
          'content-type' => $object->mime,
          'content-length' => (string) $object->bytes,
          'cache-control' => self::CACHE_CONTROL,
          'if-none-match' => '*',
          'x-amz-meta-voncms-sha256' => $object->sha256,
          'x-amz-meta-voncms-write-id' => $object->writeId,
          'x-amz-storage-class' => 'STANDARD',
        ],
        $stream,
      );
      // An earlier uncertain attempt may have committed exactly this object. No overwrite is permitted.
      if (!in_array($response['status'], [200, 412], true)) {
        throw self::failure($response['status']);
      }
      if (!$this->verify($object)) {
        throw new VonCmsMediaStorageException(
          'Remote object upload could not be verified.',
          'provider',
        );
      }
    } finally {
      fclose($stream);
    }
  }

  private static function failure(int $status): VonCmsMediaStorageException
  {
    return match ($status) {
      400, 401, 403 => new VonCmsMediaStorageException(
        'Remote storage refused these credentials.',
        'credentials',
      ),
      404 => new VonCmsMediaStorageException('Remote bucket was not found.', 'bucket'),
      default => new VonCmsMediaStorageException(
        'Remote storage did not accept the object.',
        'provider',
      ),
    };
  }

  /** True only for matching metadata. A mismatch is an error, not absence. */
  public function verify(VonCmsMediaObject $object): bool
  {
    $this->assertOwned($object);
    $response = $this->request('HEAD', $object);
    if ($response['status'] === 404) {
      return false;
    }
    if ($response['status'] !== 200) {
      throw self::failure($response['status']);
    }
    $headers = $response['headers'];
    if (
      ($headers['content-length'] ?? null) !== (string) $object->bytes ||
      strtolower($headers['content-type'] ?? '') !== $object->mime ||
      !hash_equals($object->sha256, $headers['x-amz-meta-voncms-sha256'] ?? '') ||
      !hash_equals($object->writeId, $headers['x-amz-meta-voncms-write-id'] ?? '')
    ) {
      throw new RuntimeException('Remote object identity could not be verified.');
    }
    return true;
  }

  /** Call only after the CMS reference gate, or rollback of a known prepared record. */
  public function removeOwnedObject(VonCmsMediaObject $object): void
  {
    if (!$this->verify($object)) {
      return;
    }
    $response = $this->request('DELETE', $object);
    if ($response['status'] !== 204) {
      throw self::failure($response['status']);
    }
    try {
      $remains = $this->verify($object);
    } catch (VonCmsMediaStorageException $error) {
      // The object is probably gone, so the caller must not treat this as an untouched image.
      $remains = true;
    }
    if ($remains) {
      throw new RuntimeException('Remote object deletion could not be verified.');
    }
  }

  public function publicUrl(VonCmsMediaObject $object): string
  {
    $this->assertOwned($object);
    $url = $this->origin . '/' . self::encodePath($object->key);
    // Existing post/page image and avatar columns are VARCHAR(255).
    if (strlen($url) > 255) {
      throw new InvalidArgumentException('Media delivery URL exceeds CMS content limits.');
    }
    return $url;
  }

  private function ownsKey(string $key): bool
  {
    if (strlen($key) > 240 || !str_starts_with($key, $this->prefix)) {
      return false;
    }
    $relative = substr($key, strlen($this->prefix));
    return preg_match(
      '~^[a-f0-9]{32}/uploads/(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|gif|webp|ico)$~D',
      $relative,
    ) === 1;
  }

  public function owns(VonCmsMediaObject $object): bool
  {
    return hash_equals($this->storageId, $object->storageId);
  }

  private function assertOwned(VonCmsMediaObject $object): void
  {
    if (
      !hash_equals($this->storageId, $object->storageId) ||
      !$this->ownsKey($object->key) ||
      $object->bytes < 1 ||
      $object->bytes > self::MAX_BYTES ||
      !self::mimeMatchesKey($object->key, $object->mime) ||
      !preg_match('/^[a-f0-9]{64}$/D', $object->sha256) ||
      !preg_match('/^[a-f0-9]{32}$/D', $object->writeId)
    ) {
      throw new InvalidArgumentException('Object is not owned by this storage installation.');
    }
  }

  private static function mimeMatchesKey(string $key, string $mime): bool
  {
    $extension = pathinfo($key, PATHINFO_EXTENSION);
    return in_array($mime, self::MEDIA_TYPES[$extension] ?? [], true);
  }

  /** @return array{resource, int, string} */
  private static function openLocal(string $localFile, string $key): array
  {
    $stream = is_file($localFile) && !is_link($localFile) ? @fopen($localFile, 'rb') : false;
    if ($stream === false) {
      throw new RuntimeException('Local media file is unavailable.');
    }
    try {
      $info = fstat($stream);
      $bytes = $info['size'] ?? 0;
      if ($bytes < 1 || $bytes > self::MAX_BYTES) {
        throw new RuntimeException('Local media file is outside the object size limit.');
      }
      $sample = fread($stream, 16384);
      if ($sample === false || !rewind($stream)) {
        throw new RuntimeException('Local media read could not be verified.');
      }
      $fileInfo = new finfo(FILEINFO_MIME_TYPE);
      $detectedType = $fileInfo->buffer($sample);
      if (!is_string($detectedType) || !self::mimeMatchesKey($key, $detectedType)) {
        throw new RuntimeException('Local media type could not be verified.');
      }
      $context = hash_init('sha256');
      $read = hash_update_stream($context, $stream, self::MAX_BYTES + 1);
      if ($read !== $bytes || !rewind($stream)) {
        throw new RuntimeException('Local media read could not be verified.');
      }
      return [$stream, $bytes, hash_final($context)];
    } catch (Throwable $error) {
      fclose($stream);
      throw $error;
    }
  }

  private static function encodePath(string $path): string
  {
    return implode('/', array_map('rawurlencode', explode('/', $path)));
  }

  /**
   * @param array<string, string> $headers
   * @param resource|null $stream
   * @return array{status: int, headers: array<string, string>}
   */
  private function request(
    string $method,
    VonCmsMediaObject $object,
    array $headers = [],
    $stream = null,
  ): array {
    $path = '/' . rawurlencode($this->bucket) . '/' . self::encodePath($object->key);
    $headers['host'] = $this->host;
    $hash = $method === 'PUT' ? $object->sha256 : VonCmsS3Signer::EMPTY_HASH;
    $date = gmdate('Ymd\THis\Z');
    $headers['x-amz-date'] = $date;
    $headers['x-amz-content-sha256'] = $hash;
    $headers['authorization'] = VonCmsS3Signer::authorization(
      $method,
      $path,
      'auto',
      $this->accessKey,
      $this->secret,
      $headers,
      $hash,
      $date,
    );
    $seconds = $method === 'PUT' ? 45.0 : 8.0;
    if ($this->deadline !== null) {
      $seconds = min($seconds, $this->deadline - microtime(true));
      if ($seconds < 0.5) {
        throw new VonCmsMediaStorageException('Remote media time limit reached.', 'time');
      }
    }
    $transport = $this->transport ?? self::curlRequest(...);
    return $transport(
      $method,
      'https://' . $this->host . $path,
      $headers,
      $stream,
      $method === 'PUT' ? $object->bytes : 0,
      $seconds,
    );
  }

  /**
   * @param array<string, string> $headers
   * @param resource|null $stream
   * @return array{status: int, headers: array<string, string>}
   */
  private static function curlRequest(
    string $method,
    string $url,
    #[SensitiveParameter] array $headers,
    $stream,
    int $bytes,
    float $seconds,
  ): array {
    if (!in_array($method, ['PUT', 'HEAD', 'DELETE'], true)) {
      throw new InvalidArgumentException('Unsupported media object request.');
    }
    if (!function_exists('curl_init')) {
      throw new RuntimeException('PHP cURL is required for remote media storage.');
    }
    $curl = curl_init($url);
    if ($curl === false) {
      throw new RuntimeException('Remote media connection could not be opened.');
    }
    $responseHeaders = [];
    $headerBytes = 0;
    $bodyBytes = 0;
    try {
      $requestHeaders = ['Expect:'];
      foreach ($headers as $name => $value) {
        $requestHeaders[] = $name . ': ' . $value;
      }
      $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $requestHeaders,
        CURLOPT_PROXY => '',
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_CONNECTTIMEOUT_MS => (int) min(5000, $seconds * 1000),
        CURLOPT_TIMEOUT_MS => (int) ($seconds * 1000),
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (
          &$responseHeaders,
          &$headerBytes,
        ): int {
          $length = strlen($line);
          $headerBytes += $length;
          if ($headerBytes > 32768) {
            return 0;
          }
          if (str_starts_with($line, 'HTTP/')) {
            $responseHeaders = [];
          } elseif (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $responseHeaders[strtolower(trim($name))] = trim($value);
          }
          return $length;
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$bodyBytes): int {
          $bodyBytes += strlen($data);
          return $bodyBytes > 65536 ? 0 : strlen($data);
        },
      ];
      if (defined('CURLOPT_PROTOCOLS_STR')) {
        $options[CURLOPT_PROTOCOLS_STR] = 'HTTPS';
      } else {
        $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
      }
      if ($method === 'HEAD') {
        $options[CURLOPT_NOBODY] = true;
      } elseif ($method === 'PUT') {
        if (!is_resource($stream) || $bytes < 1) {
          throw new RuntimeException('Object upload stream is unavailable.');
        }
        $options[CURLOPT_UPLOAD] = true;
        $options[CURLOPT_INFILE] = $stream;
        $options[CURLOPT_INFILESIZE] = $bytes;
      }
      if (!curl_setopt_array($curl, $options) || curl_exec($curl) === false) {
        throw new VonCmsMediaStorageException('Remote media request did not complete.', 'network');
      }
      return [
        'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
        'headers' => $responseHeaders,
      ];
    } finally {
      unset($curl);
    }
  }
}
