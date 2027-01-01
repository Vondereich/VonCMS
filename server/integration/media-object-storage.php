<?php

declare(strict_types=1);

/** Driver contract tests: fake credentials, synthetic files, and transport fixture only. */
define('VONCMS_CORE_LOADED', true);
require_once dirname(__DIR__, 2) . '/public/core/media-storage/MediaObjectStorage.php';

$checks = 0;
function storageCheck(bool $condition, string $description): void
{
  global $checks;
  $checks++;
  if (!$condition) {
    throw new RuntimeException($description);
  }
}

function storageReject(callable $operation, string $description): void
{
  try {
    $operation();
  } catch (InvalidArgumentException | RuntimeException | LogicException $error) {
    storageCheck(true, $description);
    return;
  }
  storageCheck(false, $description);
}

// Published AWS single-chunk SigV4 examples: GET Object and PUT Object.
$awsId = 'AKIAIOSFODNN7EXAMPLE';
$awsSecret = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';
$timestamp = '20130524T000000Z';
$getAuthorization = VonCmsS3Signer::authorization(
  'GET',
  '/test.txt',
  'us-east-1',
  $awsId,
  $awsSecret,
  ['host' => 'examplebucket.s3.amazonaws.com', 'range' => 'bytes=0-9'],
  VonCmsS3Signer::EMPTY_HASH,
  $timestamp,
);
storageCheck(
  str_ends_with(
    $getAuthorization,
    'Signature=f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41',
  ),
  'AWS GET Object known signature',
);
$putAuthorization = VonCmsS3Signer::authorization(
  'PUT',
  '/test%24file.text',
  'us-east-1',
  $awsId,
  $awsSecret,
  [
    'host' => 'examplebucket.s3.amazonaws.com',
    'date' => 'Fri, 24 May 2013 00:00:00 GMT',
    'x-amz-storage-class' => 'REDUCED_REDUNDANCY',
  ],
  hash('sha256', 'Welcome to Amazon S3.'),
  $timestamp,
);
storageCheck(
  str_ends_with(
    $putAuthorization,
    'Signature=98ad721746da40c64f1a55b78f14c238d841ea1380cd77a1b5971af0ece108bd',
  ),
  'AWS PUT Object known signature',
);

$objects = [];
$calls = [];
$mode = '';
$lastPut = null;
$transport = static function (
  string $method,
  string $url,
  array $headers,
  $stream,
  int $bytes,
) use (&$objects, &$calls, &$mode, &$lastPut): array {
  $calls[] = $method;
  storageCheck(
    str_starts_with(
      $url,
      'https://' . str_repeat('a', 32) . '.r2.cloudflarestorage.com/news-media/voncms/',
    ),
    'fixed R2 API endpoint and bucket',
  );
  $expected = VonCmsS3Signer::authorization(
    $method,
    (string) parse_url($url, PHP_URL_PATH),
    'auto',
    str_repeat('b', 32),
    str_repeat('c', 64),
    array_diff_key($headers, ['authorization' => true]),
    $headers['x-amz-content-sha256'],
    $headers['x-amz-date'],
  );
  storageCheck($headers['authorization'] === $expected, 'exact signed request');
  if ($method === 'PUT') {
    storageCheck($headers['if-none-match'] === '*', 'immutable create');
    storageCheck($headers['x-amz-storage-class'] === 'STANDARD', 'R2 Standard storage');
    storageCheck(
      ($headers['cache-control'] ?? '') === 'public, max-age=31536000, immutable',
      'long browser and edge cache for keys that never change',
    );
    if ($mode === 'wrong-key') {
      return ['status' => 403, 'headers' => []];
    }
    if ($mode === 'wrong-bucket') {
      return ['status' => 404, 'headers' => []];
    }
    $payload = stream_get_contents($stream);
    storageCheck(
      strlen($payload) === $bytes && (string) $bytes === $headers['content-length'],
      'stream length',
    );
    storageCheck(
      hash('sha256', $payload) === $headers['x-amz-content-sha256'],
      'signed payload hash',
    );
    storageCheck(
      $headers['x-amz-content-sha256'] === $headers['x-amz-meta-voncms-sha256'],
      'stored hash metadata',
    );
    $lastPut = $url;
    if (isset($objects[$url])) {
      return ['status' => 412, 'headers' => []];
    }
    if ($mode === 'provider-failure') {
      return ['status' => 503, 'headers' => []];
    }
    if ($mode === 'lost-without-commit') {
      throw new RuntimeException('Synthetic connection error.');
    }
    if ($mode === 'success-without-object') {
      return ['status' => 200, 'headers' => []];
    }
    $objects[$url] = [
      'content-length' => (string) $bytes,
      'content-type' => $headers['content-type'],
      'x-amz-meta-voncms-sha256' => $headers['x-amz-meta-voncms-sha256'],
      'x-amz-meta-voncms-write-id' => $headers['x-amz-meta-voncms-write-id'],
    ];
    if ($mode === 'lost-response') {
      throw new RuntimeException('Synthetic connection error after commit.');
    }
    return ['status' => 200, 'headers' => []];
  }
  storageCheck($stream === null && $bytes === 0, 'no request payload for read/delete');
  storageCheck(
    $headers['x-amz-content-sha256'] === VonCmsS3Signer::EMPTY_HASH,
    'signed empty payload',
  );
  if ($method === 'HEAD') {
    if ($mode === 'head-error') {
      return ['status' => 403, 'headers' => []];
    }
    return isset($objects[$url])
      ? ['status' => 200, 'headers' => $objects[$url]]
      : ['status' => 404, 'headers' => []];
  }
  storageCheck($method === 'DELETE', 'bounded method set');
  if ($mode === 'delete-failure') {
    return ['status' => 503, 'headers' => []];
  }
  unset($objects[$url]);
  if ($mode === 'delete-response-lost') {
    throw new RuntimeException('Synthetic lost deletion response.');
  }
  return ['status' => 204, 'headers' => []];
};

$create = static function (
  string $origin = 'https://media.example.test',
  string $bucket = 'news-media',
  string $installation = '',
) use ($transport): VonCmsMediaObjectStorage {
  return VonCmsMediaObjectStorage::r2(
    str_repeat('a', 32),
    $bucket,
    str_repeat('b', 32),
    str_repeat('c', 64),
    $installation === '' ? str_repeat('d', 32) : $installation,
    $origin,
    $transport,
  );
};
$storage = $create();
$temporary = tempnam(sys_get_temp_dir(), 'voncms-storage-qa-');
if ($temporary === false) {
  throw new RuntimeException('Cannot create temporary media fixture.');
}
$png = base64_decode(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jM1sAAAAASUVORK5CYII=',
  true,
);
if ($png === false) {
  throw new RuntimeException('Invalid PNG fixture.');
}

try {
  file_put_contents($temporary, $png);
  $version = $storage::newVersion();
  $original = $storage->prepareObject($version, 'photo.png', $temporary, 'image/png');
  storageCheck($calls === [], 'prepare has no network operation');
  storageCheck(
    $original->bytes === strlen($png) && $original->sha256 === hash('sha256', $png),
    'prepared content metadata',
  );
  storageCheck(
    $original->key === 'voncms/' . str_repeat('d', 32) . '/' . $version . '/uploads/photo.png',
    'installation-owned versioned key',
  );
  storageCheck(
    $storage->publicUrl($original) === 'https://media.example.test/' . $original->key,
    'public origin separate from API',
  );
  storageCheck(
    $create('https://assets.example.test')->publicUrl($original) ===
      'https://assets.example.test/' . $original->key,
    'delivery origin can change without object identity changing',
  );
  storageReject(static fn() => serialize($storage), 'driver credential serialization rejected');
  storageCheck(
    !str_contains(print_r($storage, true), str_repeat('c', 64)),
    'driver debug output masks secret',
  );
  $before = count($calls);
  storageReject(
    static fn() => $create('https://media.example.test', 'other-bucket')->verify($original),
    'different bucket rejected',
  );
  storageReject(
    static fn() => $create('https://media.example.test', 'news-media', str_repeat('e', 32))->verify(
      $original,
    ),
    'different installation rejected',
  );
  foreach (
    [
      '../bad.png',
      'a//b.png',
      '/a.png',
      str_repeat('a/', 90) . 'b.png',
      'a%2fb.png',
      'photo.php',
      'bad..png',
      'bad\\a.png',
    ]
    as $name
  ) {
    storageReject(
      static fn() => $storage->prepareObject($version, $name, $temporary, 'image/png'),
      'unsafe filename rejected',
    );
  }
  storageReject(
    static fn() => $storage->prepareObject($version, 'photo.jpg', $temporary, 'image/png'),
    'extension/MIME mismatch',
  );
  storageReject(
    static fn() => $storage->prepareObject($version, 'photo.jpg', $temporary, 'image/jpeg'),
    'actual file type mismatch',
  );
  foreach (
    [
      'http://media.example.test',
      'https://user@media.example.test',
      'https://127.0.0.1',
      'https://media.example.test/path',
      'https://media.example.test?a=1',
      'https://media.example.test#fragment',
      'https://media.example.test:9000',
      'https://' . str_repeat('a', 32) . '.r2.cloudflarestorage.com',
    ]
    as $origin
  ) {
    storageReject(static fn() => $create($origin), 'invalid delivery origin rejected');
  }
  storageCheck(
    count($calls) === $before,
    'configuration or path rejection performs no remote access',
  );

  $storage->upload($original, $temporary);
  storageCheck(array_slice($calls, -2) === ['PUT', 'HEAD'], 'upload verified before completion');
  storageCheck($storage->verify($original), 'verified object');
  $originalUrl = $lastPut;
  $originalMetadata = $objects[$originalUrl];
  $storage->upload($original, $temporary);
  storageCheck(
    $objects[$originalUrl] === $originalMetadata,
    'conditional same-record recovery has no overwrite',
  );

  $collision = $storage->prepareObject($version, 'photo.png', $temporary, 'image/png');
  storageReject(
    static fn() => $storage->upload($collision, $temporary),
    'key collision with differing owner rejected',
  );
  storageReject(
    static fn() => $storage->removeOwnedObject($collision),
    'foreign token cannot delete',
  );
  storageCheck(
    $objects[$originalUrl] === $originalMetadata,
    'collision leaves existing object untouched',
  );
  $objects[$originalUrl]['content-length'] = (string) ($original->bytes - 1);
  storageReject(static fn() => $storage->verify($original), 'partial/truncated object rejected');
  storageReject(
    static fn() => $storage->removeOwnedObject($original),
    'mismatched object cannot be deleted',
  );
  $objects[$originalUrl] = $originalMetadata;
  foreach (['content-type', 'x-amz-meta-voncms-sha256', 'x-amz-meta-voncms-write-id'] as $field) {
    $objects[$originalUrl][$field] = 'changed';
    storageReject(static fn() => $storage->verify($original), 'altered remote metadata rejected');
    $objects[$originalUrl] = $originalMetadata;
  }

  $nested = $storage->prepareObject($version, '2026/01/photo.png', $temporary, 'image/png');
  storageCheck(
    str_ends_with($storage->publicUrl($nested), '/uploads/2026/01/photo.png'),
    'public address keeps the upload path',
  );
  $storage->setDeadline(microtime(true) - 1);
  $before = count($calls);
  storageReject(static fn() => $storage->verify($original), 'nothing starts after the time limit');
  storageCheck(count($calls) === $before, 'time limit sends no request');
  $storage->setDeadline(null);
  $eu = null;
  $euStorage = VonCmsMediaObjectStorage::r2(
    str_repeat('a', 32),
    'news-media',
    str_repeat('b', 32),
    str_repeat('c', 64),
    str_repeat('d', 32),
    'https://media.example.test',
    static function (string $method, string $url) use (&$eu): array {
      $eu = $url;
      return ['status' => 404, 'headers' => []];
    },
    str_repeat('a', 32) . '.eu.r2.cloudflarestorage.com',
  );
  storageReject(
    static fn() => $euStorage->verify($original),
    'an EU bucket is a different storage identity',
  );
  storageCheck(
    !$euStorage->verify($euStorage->prepareObject($version, 'photo.png', $temporary, 'image/png')),
    'EU object lookup',
  );
  storageCheck(
    str_starts_with(
      (string) $eu,
      'https://' . str_repeat('a', 32) . '.eu.r2.cloudflarestorage.com/news-media/',
    ),
    'EU jurisdiction endpoint',
  );
  foreach (
    [
      'evil.example.test',
      str_repeat('b', 32) . '.r2.cloudflarestorage.com',
      str_repeat('a', 32) . '.xx.r2.cloudflarestorage.com',
    ]
    as $endpoint
  ) {
    storageReject(
      static fn() => VonCmsMediaObjectStorage::r2(
        str_repeat('a', 32),
        'news-media',
        str_repeat('b', 32),
        str_repeat('c', 64),
        str_repeat('d', 32),
        'https://media.example.test',
        $transport,
        $endpoint,
      ),
      'credentials only go to this account on R2',
    );
  }
  $reason = static function (callable $run): string {
    try {
      $run();
    } catch (VonCmsMediaStorageException $error) {
      return $error->reason;
    }
    return '';
  };
  $probe = $storage->prepareObject($version, 'reason.png', $temporary, 'image/png');
  foreach (
    ['wrong-key' => 'credentials', 'wrong-bucket' => 'bucket', 'provider-failure' => 'provider']
    as $mode => $expected
  ) {
    storageCheck(
      $reason(static fn() => $storage->upload($probe, $temporary)) === $expected,
      'setup failure names its cause: ' . $expected,
    );
  }
  $mode = '';

  $variant = $storage->prepareObject($version, 'photo-w480.png', $temporary, 'image/png');
  foreach (['provider-failure', 'lost-without-commit', 'success-without-object'] as $failure) {
    $mode = $failure;
    storageReject(
      static fn() => $storage->upload($variant, $temporary),
      'failure or missing response object rejected',
    );
    storageCheck(!$storage->verify($variant), 'failed variant absent');
    storageCheck(
      $objects[$originalUrl] === $originalMetadata,
      'failed variant preserves prior object',
    );
  }
  $before = count($calls);
  file_put_contents($temporary, $png . 'changed');
  storageReject(
    static fn() => $storage->upload($variant, $temporary),
    'local file changed after prepare',
  );
  storageCheck(count($calls) === $before, 'changed local file blocks request');
  file_put_contents($temporary, $png);
  $mode = 'lost-response';
  storageReject(
    static fn() => $storage->upload($variant, $temporary),
    'lost PUT response surfaced',
  );
  storageCheck($storage->verify($variant), 'prepared record reconciles an uncertain commit');
  $mode = '';
  $storage->upload($variant, $temporary);
  storageCheck($storage->verify($variant), 'conditional retry recovers exact owned object');

  $mode = 'head-error';
  storageReject(static fn() => $storage->verify($original), '403 is not a missing object');
  storageReject(
    static fn() => $storage->removeOwnedObject($original),
    'unverified object deletion blocked',
  );
  storageCheck(end($calls) === 'HEAD', 'no delete attempted after failed verification');
  $mode = 'delete-failure';
  storageReject(static fn() => $storage->removeOwnedObject($original), 'delete failure surfaced');
  storageCheck($storage->verify($original), 'failed delete preserves object');
  $mode = 'delete-response-lost';
  storageReject(static fn() => $storage->removeOwnedObject($variant), 'uncertain delete surfaced');
  storageCheck(!$storage->verify($variant), 'uncertain deleted object is absent');
  $mode = '';
  $storage->removeOwnedObject($variant);
  storageCheck(end($calls) === 'HEAD', 'absent delete retry is harmless');
  $storage->removeOwnedObject($original);
  storageCheck(array_slice($calls, -3) === ['HEAD', 'DELETE', 'HEAD'], 'verify delete and absence');
  storageCheck($objects === [], 'fixture objects fully cleaned');
  storageCheck(
    file_get_contents($temporary) === $png,
    'driver never removes or changes local media',
  );
} finally {
  unlink($temporary);
}
echo "PASS S3-compatible media driver: {$checks} checks; AWS signatures and controlled R2 transport, no provider or installed CMS.\n";
