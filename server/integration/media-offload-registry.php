<?php

declare(strict_types=1);

define('VONCMS_CORE_LOADED', true);
require_once dirname(__DIR__, 2) . '/public/core/media-storage/MediaOffloadRegistry.php';

$checks = 0;
function check(bool $condition, string $description): void
{
  global $checks;
  $checks++;
  if (!$condition) {
    throw new RuntimeException($description);
  }
}

function reject(callable $operation, string $description): void
{
  try {
    $operation();
  } catch (InvalidArgumentException | RuntimeException $error) {
    check(true, $description);
    return;
  }
  check(false, $description);
}

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('PRAGMA foreign_keys = ON');
$pdo->exec('CREATE TABLE media (id INT PRIMARY KEY, filepath VARCHAR(255) NOT NULL)');
$pdo->exec("INSERT INTO media VALUES (1, 'uploads/2026/12/hero.png'), (2, 'uploads/other.png')");
$install = file_get_contents(dirname(__DIR__, 2) . '/public/install.sql');
if (
  !is_string($install) ||
  !preg_match(
    '/CREATE TABLE IF NOT EXISTS media_offload_objects\s*\([\s\S]*?\)\s*ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;/',
    $install,
    $match,
  )
) {
  throw new RuntimeException('Missing installed offload schema.');
}
$schema = preg_replace('/\s*INDEX idx_offload_[a-z]+ \([a-z_]+\),/', '', $match[0]);
$schema = preg_replace('/UNIQUE KEY [a-z_]+\s*\(/', 'UNIQUE (', (string) $schema);
$schema = str_replace(
  [' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4', ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'],
  '',
  (string) $schema,
);
$pdo->exec($schema);
$registry = new VonCmsMediaOffloadRegistry($pdo);
$active = static function (string $path) use ($pdo): ?array {
  $statement = $pdo->prepare(
    "SELECT delivery_url AS url,width FROM media_offload_objects WHERE state='active' AND logical_path=?",
  );
  $statement->execute([$path]);
  return $statement->fetch(PDO::FETCH_ASSOC) ?: null;
};

$objects = [];
$puts = 0;
$failNext = false;
$transport = static function (
  string $method,
  string $url,
  array $headers,
  $stream,
  int $bytes,
) use (&$objects, &$puts, &$failNext, $pdo): array {
  if ($method === 'PUT') {
    $puts++;
    $matching = $pdo->prepare('SELECT state FROM media_offload_objects WHERE write_id = ?');
    $matching->execute([$headers['x-amz-meta-voncms-write-id']]);
    check($matching->fetchColumn() === 'pending', 'Durable pending row precedes remote PUT');
    check($headers['if-none-match'] === '*', 'Immutable PUT');
    if ($failNext) {
      $failNext = false;
      return ['status' => 503, 'headers' => []];
    }
    if (isset($objects[$url])) {
      return ['status' => 412, 'headers' => []];
    }
    $body = stream_get_contents($stream);
    check(is_string($body) && strlen($body) === $bytes, 'Payload streamed');
    check(
      hash('sha256', $body) === $headers['x-amz-meta-voncms-sha256'],
      'Payload matches SHA-256',
    );
    $objects[$url] = [
      'content-length' => (string) $bytes,
      'content-type' => $headers['content-type'],
      'x-amz-meta-voncms-sha256' => $headers['x-amz-meta-voncms-sha256'],
      'x-amz-meta-voncms-write-id' => $headers['x-amz-meta-voncms-write-id'],
    ];
    return ['status' => 200, 'headers' => []];
  }
  if ($method === 'HEAD') {
    return isset($objects[$url])
      ? ['status' => 200, 'headers' => $objects[$url]]
      : ['status' => 404, 'headers' => []];
  }
  throw new RuntimeException('Unexpected remote operation.');
};
$makeStorage = static fn(
  string $origin = 'https://media.example.test',
  string $bucket = 'news-media',
) => VonCmsMediaObjectStorage::r2(
  str_repeat('a', 32),
  $bucket,
  str_repeat('x', 32),
  str_repeat('y', 64),
  str_repeat('b', 32),
  $origin,
  $transport,
);
$storage = $makeStorage();
$file = tempnam(sys_get_temp_dir(), 'von-offload-registry-');
if ($file === false) {
  throw new RuntimeException('Cannot create test file.');
}
try {
  $png = base64_decode(
    'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jM1sAAAAASUVORK5CYII=',
    true,
  );
  file_put_contents($file, $png);
  $batch = VonCmsMediaObjectStorage::newVersion();
  $original = $storage->prepareObject($batch, '2026/12/hero.png', $file, 'image/png');
  $variant = $storage->prepareObject($batch, '2026/12/hero_480w.png', $file, 'image/png');
  $parts = [
    [
      'path' => '2026/12/hero.png',
      'source' => '2026/12/hero.png',
      'width' => 0,
      'size' => [1, 1],
      'object' => $original,
    ],
    [
      'path' => '2026/12/hero_480w.png',
      'source' => '2026/12/hero.png',
      'width' => 480,
      'size' => [1, 1],
      'object' => $variant,
    ],
  ];
  reject(fn() => $registry->prepare(3, $batch, $parts, $storage), 'Missing media owner');
  reject(fn() => $registry->prepare(2, $batch, $parts, $storage), 'Unrelated existing media owner');
  reject(fn() => $registry->prepare(1, $batch, [$parts[1]], $storage), 'Orphan variant');
  reject(fn() => $registry->prepare(1, $batch, [$parts[0], $parts[0]], $storage), 'Duplicate path');
  check(
    $pdo->query('SELECT COUNT(*) FROM media_offload_objects')->fetchColumn() === 0,
    'Failed prepare leaves no rows',
  );
  $pdo->exec("CREATE TRIGGER fail_prepare BEFORE INSERT ON media_offload_objects
    WHEN NEW.width = 480 BEGIN SELECT RAISE(ABORT, 'fixture'); END");
  reject(
    fn() => $registry->prepare(1, $batch, $parts, $storage),
    'DB failure during second part insert',
  );
  check(
    (int) $pdo->query('SELECT COUNT(*) FROM media_offload_objects')->fetchColumn() === 0,
    'Entire prepare rolls back',
  );
  $pdo->exec('DROP TRIGGER fail_prepare');
  $registry->prepare(1, $batch, $parts, $storage);
  check($puts === 0, 'Preparation performs no remote work');
  check(
    (int) $pdo->query('SELECT COUNT(*) FROM media_offload_objects')->fetchColumn() === 2,
    'Entire set persisted',
  );
  reject(fn() => $registry->prepare(2, $batch, $parts, $storage), 'Duplicate batch rejected');
  reject(fn() => $registry->activate($batch, 1), 'Pending set cannot activate');
  check($active($parts[0]['path']) === null, 'Pending original is invisible');
  check($active('other.png') === null, 'Unmapped legacy media keeps local fallback');
  reject(
    fn() => $registry->uploadPart(
      $batch,
      $parts[0]['path'],
      $file,
      $makeStorage('https://new.example.test'),
    ),
    'Changed delivery origin',
  );
  reject(
    fn() => $registry->uploadPart(
      $batch,
      $parts[0]['path'],
      $file,
      $makeStorage('https://media.example.test', 'different-bucket'),
    ),
    'Changed bucket',
  );
  check($puts === 0, 'Configuration mismatch issues no PUT');
  $registry->uploadPart($batch, $parts[0]['path'], $file, $storage);
  check($active($parts[0]['path']) === null, 'Verified original alone is invisible');
  reject(fn() => $registry->activate($batch, 1), 'Partially verified set cannot activate');
  $failNext = true;
  reject(
    fn() => $registry->uploadPart($batch, $parts[1]['path'], $file, $storage),
    'Provider failure is surfaced',
  );
  check($active($parts[1]['path']) === null, 'Failed variant invisible');
  check(is_file($file) && file_get_contents($file) === $png, 'Local fallback stays intact');

  // A write can succeed remotely and then fail while saving its verification status.
  $pdo->exec("CREATE TRIGGER fail_verification BEFORE UPDATE ON media_offload_objects
    WHEN NEW.state = 'verified' AND NEW.width = 480 BEGIN SELECT RAISE(ABORT, 'fixture'); END");
  reject(
    fn() => $registry->uploadPart($batch, $parts[1]['path'], $file, $storage),
    'DB verification failure',
  );
  check(
    (int) $pdo
      ->query("SELECT COUNT(*) FROM media_offload_objects WHERE state = 'pending'")
      ->fetchColumn() === 1,
    'Durable pending row survives DB failure',
  );
  $pdo->exec('DROP TRIGGER fail_verification');
  $registry->uploadPart($batch, $parts[1]['path'], $file, $storage);
  check(
    (int) $pdo
      ->query("SELECT COUNT(*) FROM media_offload_objects WHERE state = 'verified'")
      ->fetchColumn() === 2,
    'Exact-record retry recovers remote write',
  );
  reject(fn() => $registry->activate($batch, 2), 'Wrong media identity cannot activate');
  $pdo->exec("UPDATE media SET filepath = 'uploads/replaced.png' WHERE id = 1");
  reject(fn() => $registry->activate($batch, 1), 'Changed primary path cannot activate');
  $pdo->exec("UPDATE media SET filepath = 'uploads/2026/12/hero.png' WHERE id = 1");
  $pdo->exec("CREATE TRIGGER fail_activation BEFORE UPDATE ON media_offload_objects
    WHEN NEW.state = 'active' AND NEW.width = 480 BEGIN SELECT RAISE(ABORT, 'fixture'); END");
  reject(fn() => $registry->activate($batch, 1), 'Atomic activation failure');
  check(
    $active($parts[0]['path']) === null && $active($parts[1]['path']) === null,
    'Failed activation exposes no objects',
  );
  $pdo->exec('DROP TRIGGER fail_activation');
  $registry->activate($batch, 1);
  $registry->activate($batch, 1);
  check(
    $active($parts[0]['path'])['url'] === $storage->publicUrl($original),
    'Active original maps to verified URL',
  );
  check($active($parts[1]['path'])['width'] === 480, 'Active variant preserves width');
  $previousPuts = $puts;
  $registry->uploadPart($batch, $parts[0]['path'], $file, $storage);
  check($previousPuts === $puts, 'Active retry sends no further PUT');
  check(file_get_contents($file) === $png, 'Activation never removes staging bytes');
  check(
    $pdo->query('SELECT filepath FROM media WHERE id = 1')->fetchColumn() ===
      'uploads/2026/12/hero.png',
    'Legacy logical media identity remains stable',
  );
  reject(
    fn() => $pdo->exec('DELETE FROM media WHERE id = 1'),
    'Remote records prevent premature media owner deletion',
  );
  $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
  reject(fn() => new VonCmsMediaOffloadRegistry($pdo), 'Silent database errors rejected');
  echo "PASS Media offload registry: $checks checks; SQLite + controlled storage transport; no live CMS or bucket.\n";
} finally {
  unlink($file);
}
