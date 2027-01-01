<?php

declare(strict_types=1);
// Manual test on a real, disposable MySQL or MariaDB; the full suite only has SQLite.
// Creates and drops its own random schema on loopback and never reads von_config.php:
//   VONCMS_TEST_MYSQL_DSN="mysql:host=127.0.0.1;port=33991;charset=utf8mb4" php <this file>
if (PHP_SAPI !== 'cli') {
  exit(1);
}
define('VONCMS_CORE_LOADED', true);
$root = dirname(__DIR__, 2);
require_once $root . '/public/core/ResponseHelper.php';
require_once $root . '/public/core/media-storage/MediaOffloadService.php';
require_once $root . '/public/api/media_library_filter_helper.php';
require_once $root . '/public/api/schema_repair_helper.php';
$_SERVER['HTTP_HOST'] = 'www.site.example.test';
function is_https(): bool
{
  return false;
}
$checks = 0;
function mysqlCheck(bool $condition, string $description): void
{
  global $checks;
  $checks++;
  if (!$condition) {
    throw new RuntimeException($description);
  }
}
$dsn = (string) getenv('VONCMS_TEST_MYSQL_DSN');
if (preg_match('/^mysql:host=127\.0\.0\.1;port=\d+;charset=utf8mb4$/D', $dsn) !== 1) {
  throw new RuntimeException('Set VONCMS_TEST_MYSQL_DSN to a disposable loopback server.');
}
$connect = static fn(string $value, bool $emulate): PDO => new PDO(
  $value,
  (string) (getenv('VONCMS_TEST_MYSQL_USER') ?: 'root'),
  (string) getenv('VONCMS_TEST_MYSQL_PASSWORD'),
  [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => $emulate],
);
$setup = $connect($dsn, true);
$version = (string) $setup->getAttribute(PDO::ATTR_SERVER_VERSION);
// The sample file selects its own database; keep everything in the random schema.
$installSql = (string) preg_replace(
  '/^\s*(?:CREATE DATABASE|USE)\b[^;]*;/m',
  '',
  (string) file_get_contents($root . '/public/install.sql'),
);
$folder = sys_get_temp_dir() . '/voncms-offload-mysql-' . bin2hex(random_bytes(8));
foreach (['upper' => 'Foto.png', 'lower' => 'foto.png'] as $case => $file) {
  // Separate folders, because Windows cannot hold both names in one.
  mkdir("{$folder}/{$case}/uploads", 0777, true);
  $canvas = imagecreate(40, 40);
  imagecolorallocate($canvas, $case === 'upper' ? 200 : 20, 9, 9);
  imagepng($canvas, "{$folder}/{$case}/uploads/{$file}");
}
$account = str_repeat('a', 32);
$installation = str_repeat('d', 32);

try {
  foreach (['install', 'missing', 'ascii', 'insensitive', 'latin1-empty'] as $scenario) {
    $schema = 'voncms_offload_qa_' . bin2hex(random_bytes(6));
    $setup->exec("CREATE DATABASE `{$schema}` CHARACTER SET utf8mb4");
    try {
      $setup->exec("USE `{$schema}`");
      $load = $setup->query($installSql);
      while ($load !== false && $load->nextRowset());
      $pdo = $connect("{$dsn};dbname={$schema}", false);
      $repair = static function () use ($pdo): void {
        voncms_schema_repair_runtime_capabilities($pdo);
        voncms_schema_repair_core_structures($pdo);
      };
      $change = static function (string $text) use ($pdo): void {
        $columns = [];
        foreach (voncms_schema_exact_text_columns()['media_offload_objects'] as $column => $type) {
          $columns[] = "MODIFY {$column} {$type} {$text} NOT NULL";
        }
        $pdo->exec('ALTER TABLE media_offload_objects ' . implode(',', $columns));
      };
      if ($scenario === 'missing') {
        $pdo->exec('DROP TABLE media_offload_objects');
      } elseif ($scenario === 'latin1-empty') {
        $pdo->exec('ALTER TABLE media_offload_objects DEFAULT CHARACTER SET latin1');
      } elseif ($scenario === 'ascii') {
        $change('CHARACTER SET ascii COLLATE ascii_bin');
      } elseif ($scenario === 'insensitive') {
        $change('CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
      }
      $populated = in_array($scenario, ['ascii', 'insensitive'], true);
      if (!$populated) {
        $repair();
      }

      $binding = new ReflectionMethod(VonCmsMediaOffloadConfig::class, 'siteBinding');
      $pdo
        ->prepare(
          "INSERT INTO media_offload_config (id,enabled,endpoint,account_id,bucket,installation_id,site_binding,delivery_origin,encrypted_credentials,revision)
           VALUES (1,1,?,?,'news-media',?,?,'https://assets.example.test','synthetic','rev')",
        )
        ->execute([
          VonCmsMediaObjectStorage::r2Endpoint($account),
          $account,
          $installation,
          $binding->invoke(null),
        ]);
      $pdo->exec(
        "INSERT INTO media (id,filename,filepath) VALUES (1,'Foto.png','uploads/Foto.png'),(2,'foto.png','uploads/foto.png')",
      );
      $objects = [];
      $deletes = 0;
      $transport = static function (string $method, string $url, array $headers, $stream) use (
        &$objects,
        &$deletes,
      ): array {
        $key = (string) parse_url($url, PHP_URL_PATH);
        if ($method === 'PUT') {
          stream_get_contents($stream);
          $objects[$key] = $headers;
          return ['status' => 200, 'headers' => []];
        }
        if ($method === 'HEAD') {
          return isset($objects[$key])
            ? ['status' => 200, 'headers' => $objects[$key]]
            : ['status' => 404, 'headers' => []];
        }
        $deletes++;
        unset($objects[$key]);
        return ['status' => 204, 'headers' => []];
      };
      $factory = static fn() => VonCmsMediaObjectStorage::r2(
        $account,
        'news-media',
        str_repeat('b', 32),
        str_repeat('c', 64),
        $installation,
        'https://assets.example.test',
        $transport,
      );
      $send = static fn(int $id, string $path, string $case) => VonCmsMediaOffloadService::send(
        $pdo,
        $id,
        $path,
        "{$folder}/{$case}/uploads/",
        microtime(true) + 20,
        $factory,
        static fn() => null,
      );
      $remove = static fn(string $path) => VonCmsMediaOffloadService::removeRemote(
        $pdo,
        $path,
        microtime(true) + 20,
        $factory,
      );
      $paths = static fn(): array => $pdo
        ->query('SELECT source_path,media_id FROM media_offload_objects ORDER BY media_id')
        ->fetchAll(PDO::FETCH_KEY_PAIR);

      $send(1, 'Foto.png', 'upper');
      if ($populated) {
        mysqlCheck(
          voncms_schema_missing_capability($pdo, 'media_offload_objects') !== [],
          "{$scenario}: the Repair alert sees the wrong comparison",
        );
        $repair();
      }
      mysqlCheck(
        voncms_schema_missing_capability($pdo, 'media_offload_objects') === [],
        "{$scenario}: Repair clears its alert",
      );
      $repair();
      mysqlCheck($paths() === ['Foto.png' => 1], "{$scenario}: Repair keeps the stored record");

      mysqlCheck(
        !VonCmsMediaOffloadService::hasRecord($pdo, 'foto.png'),
        "{$scenario}: foto.png is not Foto.png",
      );
      try {
        $remove('foto.png');
        mysqlCheck(false, "{$scenario}: removing foto.png must find nothing");
      } catch (RuntimeException $error) {
        mysqlCheck($error->getCode() === 409, "{$scenario}: " . $error->getMessage());
      }
      mysqlCheck(
        $paths() === ['Foto.png' => 1] && $deletes === 0 && count($objects) === 1,
        "{$scenario}: removing foto.png keeps Foto.png",
      );
      $send(2, 'foto.png', 'lower');
      VonCmsMediaOffloadService::relink($pdo);
      mysqlCheck(
        $paths() === ['Foto.png' => 1, 'foto.png' => 2] && count($objects) === 2,
        "{$scenario}: both images are stored with their own library entry",
      );
      $remove('foto.png');
      mysqlCheck(
        $paths() === ['Foto.png' => 1] && count($objects) === 1,
        "{$scenario}: only foto.png is removed",
      );
    } finally {
      $setup->exec("DROP DATABASE `{$schema}`");
    }
  }
} finally {
  foreach (['upper' => 'Foto.png', 'lower' => 'foto.png'] as $case => $file) {
    unlink("{$folder}/{$case}/uploads/{$file}");
    rmdir("{$folder}/{$case}/uploads");
    array_map(unlink(...), glob("{$folder}/{$case}/data/*") ?: []);
    is_dir("{$folder}/{$case}/data") && rmdir("{$folder}/{$case}/data");
    rmdir("{$folder}/{$case}");
  }
  rmdir($folder);
}
echo "PASS Media Offload MySQL {$version}: {$checks} checks; install, Repair, send, relink and remove tell Foto.png from foto.png. R2 is simulated.\n";
