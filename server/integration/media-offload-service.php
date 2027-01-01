<?php

declare(strict_types=1);
define('VONCMS_CORE_LOADED', true);
$root = dirname(__DIR__, 2);
require_once $root . '/public/core/ResponseHelper.php';
require_once $root . '/public/core/media-storage/MediaOffloadService.php';
require_once $root . '/public/api/media_library_filter_helper.php';
$_SERVER['HTTP_HOST'] = 'www.site.example.test';
function is_https(): bool
{
  return false;
}
$checks = 0;
function serviceCheck(bool $condition, string $description): void
{
  global $checks;
  $checks++;
  if (!$condition) {
    throw new RuntimeException($description);
  }
}
function serviceError(callable $run): string
{
  try {
    $run();
  } catch (VonCmsMediaStorageException $error) {
    return $error->reason;
  } catch (RuntimeException | InvalidArgumentException $error) {
    return $error->getMessage();
  }
  return '';
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$GLOBALS['pdo'] = $pdo;
$pdo->exec('PRAGMA foreign_keys=ON');
$pdo->exec('CREATE TABLE media (id INTEGER PRIMARY KEY, filepath TEXT COLLATE NOCASE)');
$pdo->exec('CREATE TABLE posts (image_url TEXT,content TEXT)');
$pdo->exec('CREATE TABLE pages (content TEXT)');
$install = (string) file_get_contents($root . '/public/install.sql');
foreach (['media_offload_config', 'media_offload_objects'] as $table) {
  if (
    preg_match(
      "/CREATE TABLE IF NOT EXISTS {$table}\\s*\\([\\s\\S]*?\\) ENGINE/",
      $install,
      $sql,
    ) !== 1
  ) {
    throw new RuntimeException('Missing installed offload schema.');
  }
  $statement = str_replace([' ENGINE', ' CHARACTER SET utf8mb4 COLLATE utf8mb4_bin'], '', $sql[0]);
  $statement = (string) preg_replace('/\s*INDEX idx_[a-z_]+ \([a-z_]+\),/', '', $statement);
  $pdo->exec((string) preg_replace('/UNIQUE KEY [a-z_]+\s*\(/', 'UNIQUE (', $statement));
}
$account = str_repeat('a', 32);
$installation = str_repeat('d', 32);
$binding = new ReflectionMethod(VonCmsMediaOffloadConfig::class, 'siteBinding');
$pdo
  ->prepare(
    "INSERT INTO media_offload_config (id,enabled,endpoint,account_id,bucket,installation_id,site_binding,delivery_origin,encrypted_credentials,revision)
     VALUES (1,0,?,?,'news-media',?,?,'https://assets.example.test','synthetic','rev')",
  )
  ->execute([
    VonCmsMediaObjectStorage::r2Endpoint($account),
    $account,
    $installation,
    $binding->invoke(null),
  ]);

$objects = [];
$calls = ['PUT' => 0, 'HEAD' => 0, 'DELETE' => 0];
$fail = '';
$states = [];
$deletes = 0;
$transport = static function (string $method, string $url, array $headers, $stream) use (
  &$objects,
  &$calls,
  &$fail,
  &$states,
  &$deletes,
  $pdo,
): array {
  $calls[$method]++;
  serviceCheck(!$pdo->inTransaction(), 'no database transaction is held during remote requests');
  $key = substr((string) parse_url($url, PHP_URL_PATH), strlen('/news-media/'));
  if ($method === 'PUT') {
    if ($fail === 'put-480' && str_contains($key, '_480w')) {
      throw new VonCmsMediaStorageException('Synthetic stall.', 'time');
    }
    if ($fail === 'network') {
      throw new VonCmsMediaStorageException('Synthetic drop.', 'network');
    }
    if ($fail === 'refused') {
      return ['status' => 403, 'headers' => []];
    }
    if (isset($objects[$key])) {
      return ['status' => 412, 'headers' => []];
    }
    stream_get_contents($stream);
    $objects[$key] = [
      'content-length' => $headers['content-length'],
      'content-type' => $headers['content-type'],
      'x-amz-meta-voncms-sha256' => $headers['x-amz-meta-voncms-sha256'],
      'x-amz-meta-voncms-write-id' => $headers['x-amz-meta-voncms-write-id'],
    ];
    return ['status' => 200, 'headers' => []];
  }
  if ($method === 'HEAD') {
    if ($fail === 'refuse-after-delete' && $deletes === 1) {
      return ['status' => 403, 'headers' => []];
    }
    if ($fail === 'refused') {
      return ['status' => 403, 'headers' => []];
    }
    if ($fail === 'delete-during-check') {
      $pdo->exec("UPDATE media_offload_objects SET state='deleting'");
    }
    if ($fail === 'head-503') {
      return ['status' => 503, 'headers' => []];
    }
    return isset($objects[$key])
      ? ['status' => 200, 'headers' => $objects[$key]]
      : ['status' => 404, 'headers' => []];
  }
  if ($fail === 'refuse-second-delete' && ++$deletes === 2) {
    return ['status' => 403, 'headers' => []];
  }
  if ($fail === 'refuse-after-delete') {
    $deletes++;
  }
  $states[] = $pdo->query('SELECT DISTINCT state FROM media_offload_objects')->fetchColumn();
  if ($fail === 'delete') {
    return ['status' => 503, 'headers' => []];
  }
  unset($objects[$key]);
  return ['status' => 204, 'headers' => []];
};
$driverFor = static fn(string $owner) => static fn() => VonCmsMediaObjectStorage::r2(
  $account,
  'news-media',
  str_repeat('b', 32),
  str_repeat('c', 64),
  $owner,
  'https://assets.example.test',
  $transport,
);
$factory = $driverFor($installation);
$verify = static function (string $url) use (&$objects, &$fail): void {
  if ($fail === 'delivery') {
    throw new VonCmsMediaStorageException('Synthetic public delivery rejection.', 'delivery');
  }
  serviceCheck(
    isset($objects[substr($url, strlen('https://assets.example.test/'))]),
    'the public address of the original is checked',
  );
};

$temporary = sys_get_temp_dir() . '/voncms-offload-service-' . bin2hex(random_bytes(8));
$upload = $temporary . '/uploads/';
foreach (['/uploads/2026/01', '/uploads/2026/02', '/data'] as $folder) {
  mkdir($temporary . $folder, 0777, true);
}
$image = static function (string $path, int $width, int $height = 100) use ($upload): void {
  $canvas = imagecreate($width, $height);
  imagecolorallocate($canvas, random_int(0, 255), random_int(0, 255), 3);
  imagepng($canvas, $upload . $path);
};
$makeSet = static function (int $id, string $path) use ($pdo, $image, $upload): void {
  $pdo->prepare('INSERT INTO media(id,filepath) VALUES (?,?)')->execute([$id, 'uploads/' . $path]);
  $image($path, 1200, 800);
  $variants = [];
  foreach ([480, 768] as $width) {
    $variant = voncms_build_responsive_variant_relative_path($path, $width);
    $image($variant, $width, (int) ($width / 1.5));
    $variants[] = $upload . $variant;
  }
  voncms_record_generated_media_variants($upload . $path, $variants, $upload);
};
$send = static fn(
  int $id,
  string $path,
  ?Closure $driver = null,
) => VonCmsMediaOffloadService::send(
  $pdo,
  $id,
  $path,
  $upload,
  microtime(true) + 20,
  $driver ?? $factory,
  $verify,
);
$rows = static fn(string $where = '1=1') => (int) $pdo
  ->query('SELECT COUNT(*) FROM media_offload_objects WHERE ' . $where)
  ->fetchColumn();

try {
  $hero = '2026/01/hero.png';
  $makeSet(1, $hero);
  serviceCheck(!$send(1, $hero) && array_sum($calls) === 0, 'R2 off: nothing is sent');
  $pdo->exec('UPDATE media_offload_config SET enabled=1');
  $_SERVER['HTTP_HOST'] = 'staging.example.test';
  serviceCheck(
    !$send(1, $hero) && array_sum($calls) === 0,
    'a copy at another address sends nothing',
  );
  $_SERVER['HTTP_HOST'] = 'site.example.test:443';

  // An interrupted send keeps its records and continues with the same objects.
  $fail = 'put-480';
  serviceCheck(
    serviceError(static fn() => $send(1, $hero)) === 'time',
    'a stalled part ends the send',
  );
  serviceCheck(
    $rows() === 3 && $rows("state='active'") === 0,
    'records of the interrupted send stay',
  );
  serviceCheck(
    VonCmsMediaOffloadService::active($pdo, $hero) === null,
    'an unfinished set is not used',
  );
  serviceCheck($calls['DELETE'] === 0, 'no remote cleanup runs inside the upload request');
  $fail = 'delivery';
  $batch = $pdo->query('SELECT batch_id FROM media_offload_objects')->fetchColumn();
  serviceCheck(
    serviceError(static fn() => $send(1, $hero)) === 'delivery',
    'unopened address is not used',
  );
  $fail = '';
  serviceCheck($send(1, $hero) && $rows("state='active'") === 3, 'the retry completes the set');
  serviceCheck(
    count($objects) === 3 &&
      $batch === $pdo->query('SELECT batch_id FROM media_offload_objects')->fetchColumn(),
    'the retry leaves no duplicate or orphan object',
  );
  $before = $calls;
  serviceCheck($send(1, $hero) && $calls === $before, 'sending again does nothing');
  serviceCheck(is_file($upload . $hero), 'the server copy stays');

  // A changed file starts again instead of mixing two versions.
  $second = '2026/02/hero.png';
  $makeSet(2, $second);
  $fail = 'put-480';
  serviceError(static fn() => $send(2, $second));
  $fail = '';
  $image($second, 1000);
  serviceCheck(
    $send(2, $second) && count($objects) === 6,
    'a changed file replaces the unfinished set',
  );

  // Addresses, sizes and identity.
  $url = VonCmsMediaOffloadService::active($pdo, '/uploads/' . $hero)['delivery_url'] ?? '';
  serviceCheck(
    str_ends_with($url, '/uploads/' . $hero),
    'the remote address keeps the upload path',
  );
  serviceCheck(
    voncms_resolve_upload_relative_path($url) ===
      voncms_resolve_upload_relative_path('/uploads/' . $hero),
    'remote and local addresses name the same picture',
  );
  serviceCheck(
    VonCmsMediaOffloadService::active($pdo, str_replace('assets.', 'other.', $url)) === null &&
      VonCmsMediaOffloadService::active($pdo, 'https://other.example.test/uploads/' . $hero) ===
        null,
    'an address on another site is not ours',
  );
  $remote = voncms_build_responsive_image_data($url, $upload);
  serviceCheck(
    array_column($remote['candidates'], 'width') === [480, 768, 1200] &&
      $remote['candidates'][2]['url'] === $url,
    'the remote size list includes the full image',
  );
  $local = voncms_build_responsive_image_data('/uploads/' . $hero, $upload);
  serviceCheck(
    $local['candidates'] !== [] && !str_contains((string) $local['srcSet'], 'assets.example.test'),
    'an existing post keeps its local addresses',
  );
  $html = '<img src="' . $url . '"><img src="/uploads/' . $second . '">';
  VonCmsMediaOffloadService::removeLocalCopies($pdo, $second, $upload);
  VonCmsMediaOffloadService::removeLocalCopies($pdo, $hero, $upload);
  serviceCheck(
    !is_file($upload . $hero) && !is_file($upload . $second),
    'confirmed copies can be removed',
  );
  serviceCheck(
    voncms_content_image_sizes($html, $upload) === [
      $url => [1200, 800],
      '/uploads/' . $second => [1000, 100],
    ],
    'page space is still reserved without the local files',
  );

  // Existing images, with a plain reason for those that stay.
  $makeSet(3, '2026/01/old.png');
  $makeSet(4, '2026/01/Old Name.PNG');
  $pdo->exec("INSERT INTO media(id,filepath) VALUES (5,'uploads/2026/01/gone.png')");
  $pdo->exec("INSERT INTO media(id,filepath) VALUES (6,'uploads/2026/01/old_480w.png')");
  $counts = VonCmsMediaOffloadService::counts($pdo, $upload);
  serviceCheck(
    $counts === ['library' => 5, 'sent' => 2, 'waiting' => 2, 'unsupported' => 1],
    'library counts add up',
  );
  $run = static fn(int $after = 0) => VonCmsMediaOffloadService::sendBatch(
    $pdo,
    $upload,
    $after,
    15,
    $factory,
    $verify,
  );
  $fail = 'refused';
  $batch = $run();
  serviceCheck(
    $batch['problem'] === 'credentials' && $batch['failed'] === 1 && $batch['after'] === null,
    'a refused key stops the run with its cause',
  );
  // One image that cannot be sent does not hold back the images after it.
  $fail = 'put-480';
  $makeSet(7, '2026/02/small.png');
  foreach (glob($upload . '2026/02/small_*') ?: [] as $file) {
    unlink($file);
  }
  $batch = $run();
  serviceCheck(
    $batch['failed'] === 1 && $batch['sent'] === 1 && $batch['problem'] === '',
    'a slow image is skipped and the next one is sent',
  );
  $fail = 'network';
  $batch = VonCmsMediaOffloadService::sendBatch($pdo, $upload, 0, 15, $factory, $verify, 2);
  serviceCheck(
    $batch['problem'] === 'network' && $batch['failed'] === 1 && $batch['after'] === 3,
    'three failures in a row stop the run and the next run can continue after them',
  );
  $fail = '';
  $batch = $run();
  serviceCheck(
    [$batch['sent'], $batch['unsupported'], $batch['missing'], $batch['failed']] === [1, 1, 1, 0],
    'every library image is sent or explained',
  );
  serviceCheck(is_file($upload . '2026/01/old.png'), 'an older image keeps its server copy');
  $before = $calls;
  serviceCheck($run()['sent'] === 0 && $calls === $before, 'a second run sends nothing twice');

  // Health check.
  $check = static fn(bool $repair) => VonCmsMediaOffloadService::checkBatch(
    $pdo,
    $upload,
    '',
    $repair,
    15,
    $factory,
  );
  $total = count($objects);
  serviceCheck($check(false)['present'] === $total, 'all stored files are found');
  foreach (array_keys($objects) as $key) {
    if (str_ends_with($key, '/01/old.png') || str_ends_with($key, $hero)) {
      unset($objects[$key]);
    }
  }
  $before = $calls['PUT'];
  $fail = 'delete-during-check';
  $result = $check(true);
  serviceCheck(
    $calls['PUT'] === $before && $result['repaired'] === 0,
    'an image deleted during the check is not sent again',
  );
  $pdo->exec("UPDATE media_offload_objects SET state='active'");
  $fail = '';
  $result = $check(false);
  serviceCheck($result['missing'] === 2 && $calls['PUT'] === $before, 'the check only reports');
  $result = $check(true);
  serviceCheck(
    $result['repaired'] === 1 && $result['missing'] === 1,
    'a missing file is sent again to its address when a copy exists',
  );
  $fail = 'head-503';
  $result = $check(true);
  serviceCheck(
    $result['unknown'] === 5 && $result['missing'] === 0 && $result['after'] === null,
    'an outage is not treated as missing files',
  );
  $fail = '';

  // A restored database: records follow the upload path, not the old number.
  $pdo->exec('PRAGMA foreign_keys=OFF');
  $pdo->exec('DELETE FROM media WHERE id IN (2,3)');
  // MySQL ignores capitals in the media table; the other image must not become the owner.
  $pdo->exec(
    "INSERT INTO media(id,filepath) VALUES (29,'uploads/2026/01/OLD.png'),(30,'uploads/2026/01/old.png')",
  );
  $pdo->exec('PRAGMA foreign_keys=ON');
  VonCmsMediaOffloadConfig::disconnect($pdo);
  VonCmsMediaOffloadService::relink($pdo);
  serviceCheck(
    $rows('media_id=30') === 3 && $rows('media_id IS NULL') === 3 && $rows('media_id=1') === 3,
    'records are linked again and unmatched ones are kept',
  );
  serviceCheck(
    VonCmsMediaOffloadService::active($pdo, $hero) !== null &&
      !VonCmsMediaOffloadConfig::status($pdo)['connected'],
    'restored images still show while storage is paused',
  );
  $delete = static fn(
    string $path,
    ?Closure $driver = null,
  ) => VonCmsMediaOffloadService::removeRemote(
    $pdo,
    $path,
    microtime(true) + 20,
    $driver ?? $factory,
  );
  $before = $calls;
  serviceCheck(
    str_contains(serviceError(static fn() => $delete('2026/01/old.png')), 'Confirm this site') &&
      $calls === $before,
    'nothing is deleted before the site is confirmed',
  );
  VonCmsMediaOffloadConfig::connect($pdo, 'moved', 'rev');
  $config = VonCmsMediaOffloadConfig::read($pdo);
  serviceCheck(
    $config !== null && $config['installation_id'] === $installation && $config['enabled'] === 0,
    'the same site keeps its objects and stays off until tested',
  );

  // Database Repair accepts records without an owner and still finds broken ones.
  $helper = (string) file_get_contents($root . '/public/api/schema_repair_helper.php');
  preg_match("/'(SELECT 1 FROM media_offload_objects o[^']*)'/", $helper, $orphans);
  serviceCheck(
    isset($orphans[1]) && $pdo->query($orphans[1])->fetchColumn() === false,
    'records without a library entry do not stop Database Repair',
  );
  $pdo->exec('PRAGMA foreign_keys=OFF');
  $pdo->exec('UPDATE media_offload_objects SET media_id=999 WHERE media_id IS NULL');
  serviceCheck(
    $pdo->query($orphans[1])->fetchColumn() !== false,
    'a record of a deleted library entry is found',
  );
  $pdo->exec('UPDATE media_offload_objects SET media_id=NULL WHERE media_id=999');
  $pdo->exec('PRAGMA foreign_keys=ON');

  // Delete.
  $pdo->exec("INSERT INTO posts VALUES ('','<img src=\"{$url}\">')");
  serviceCheck(
    voncms_media_is_referenced($pdo, [$hero]) &&
      !voncms_media_is_referenced($pdo, ['2026/02/hero.png']),
    'a remote address counts as use of that picture only',
  );
  serviceCheck(
    serviceError(static fn() => $delete('2026/01/old_480w.png')) !== '',
    'a single size cannot be deleted on its own',
  );
  $fail = 'delete';
  $states = [];
  serviceCheck(
    serviceError(static fn() => $delete('2026/01/old.png')) !== '',
    'a failed remote delete is reported',
  );
  serviceCheck(
    $rows("state='deleting'") === 3 &&
      VonCmsMediaOffloadService::active($pdo, '2026/01/old.png') === null,
    'the set stops being used and can be deleted again',
  );
  $fail = '';
  $delete('2026/01/old.png');
  serviceCheck(
    !VonCmsMediaOffloadService::hasRecord($pdo, '2026/01/old.png') &&
      preg_grep('~/01/old~', array_keys($objects)) === [],
    'the repeated delete completes',
  );

  // Cloudflare access is gone: the owner can still remove the image from this site.
  $fail = 'refused';
  $small = '2026/02/small.png';
  serviceCheck(
    serviceError(static fn() => $delete($small)) === 'credentials' &&
      VonCmsMediaOffloadService::hasRecord($pdo, $small),
    'refused keys are named and nothing is removed',
  );
  $kept = $objects;
  serviceCheck(
    VonCmsMediaOffloadService::removeRemote($pdo, $small, microtime(true) + 20, $factory, true) ===
      false &&
      !VonCmsMediaOffloadService::hasRecord($pdo, $small) &&
      $objects === $kept,
    'after confirmation only the record is removed',
  );
  $fail = '';

  // Keys refused halfway: an incomplete set must not be used again.
  $half = '2026/02/half.png';
  $makeSet(8, $half);
  $pdo->exec('UPDATE media_offload_config SET enabled=1');
  serviceCheck($send(8, $half), 'a set to delete is stored');
  foreach (['refuse-after-delete', 'refuse-second-delete'] as $fail) {
    $deletes = 0;
    serviceCheck(
      serviceError(static fn() => $delete($half)) !== '' &&
        VonCmsMediaOffloadService::active($pdo, $half) === null &&
        VonCmsMediaOffloadService::hasRecord($pdo, $half),
      'a partly deleted image stays out of use and can be deleted again',
    );
  }
  $fail = '';
  $delete($half);
  serviceCheck(
    !VonCmsMediaOffloadService::hasRecord($pdo, $half) &&
      preg_grep('~/02/half~', array_keys($objects)) === [],
    'the repeated delete removes the rest',
  );

  // A copy of the site never touches the original's objects.
  $revision = (string) (VonCmsMediaOffloadConfig::read($pdo)['revision'] ?? '');
  VonCmsMediaOffloadConfig::connect($pdo, 'copy', $revision);
  $copy = (string) (VonCmsMediaOffloadConfig::read($pdo)['installation_id'] ?? '');
  serviceCheck($copy !== $installation, 'a copy gets its own storage folder');
  $kept = $objects;
  $before = $calls;
  $delete($hero, $driverFor($copy));
  serviceCheck(
    $objects === $kept && $calls === $before && !VonCmsMediaOffloadService::hasRecord($pdo, $hero),
    'deleting on the copy removes only its own record',
  );
} finally {
  foreach (
    ['/uploads/2026/01/*', '/uploads/2026/02/*', '/data/*', '/uploads/*', '/data/.*']
    as $pattern
  ) {
    foreach (glob($temporary . $pattern) ?: [] as $file) {
      if (is_file($file)) {
        unlink($file);
      }
    }
  }
  foreach (
    ['/uploads/2026/01', '/uploads/2026/02', '/uploads/2026', '/uploads', '/data', '']
    as $folder
  ) {
    @rmdir($temporary . $folder);
  }
}
echo "PASS Media offload service: {$checks} checks; synthetic SQLite and controlled transport only.\n";
