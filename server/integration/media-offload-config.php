<?php

declare(strict_types=1);
define('VONCMS_CORE_LOADED', true);
$temporary = sys_get_temp_dir() . '/voncms-r2-config-' . bin2hex(random_bytes(8));
mkdir($temporary);
define('VONCMS_CREDENTIAL_KEY_FILE', $temporary . '/credential_master.key.php');
require_once dirname(__DIR__, 2) . '/public/core/media-storage/MediaOffloadConfig.php';
$checks = 0;
function configCheck(bool $condition, string $description): void
{
  global $checks;
  $checks++;
  if (!$condition) {
    throw new RuntimeException($description);
  }
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->sqliteCreateFunction('NOW', static fn() => gmdate('Y-m-d H:i:s'), 0);
$pdo->exec(
  'CREATE TABLE settings(setting_group TEXT,setting_key TEXT,setting_value TEXT,is_public INT,updated_by INT,version INT,updated_at TEXT)',
);
$pdo->exec("INSERT INTO settings VALUES('api','config','{}',0,1,1,'')");
$pdo->exec('CREATE TABLE user_ai_keys(id INT,user_id INT,provider TEXT,encrypted_key TEXT)');
$pdo->exec('CREATE TABLE media_offload_objects(storage_id TEXT,state TEXT)');
$pdo->exec(
  'CREATE TABLE media_offload_config(id INT PRIMARY KEY,enabled INT,provider TEXT,endpoint TEXT,region TEXT,account_id TEXT,bucket TEXT,installation_id TEXT,site_binding TEXT,remove_local INT DEFAULT 0,delivery_origin TEXT,encrypted_credentials TEXT,revision TEXT)',
);
$access = str_repeat('a', 32);
$secret = str_repeat('z', 64);
$request = [
  'enabled' => false,
  'accountId' => str_repeat('b', 32),
  'bucket' => 'news-media',
  'deliveryOrigin' => 'https://media.example.test',
  'accessKey' => $access,
  'secretKey' => $secret,
  'revision' => '',
];
try {
  configCheck(!VonCmsMediaOffloadConfig::status($pdo)['enabled'], 'disabled default');
  configCheck(VonCmsMediaOffloadConfig::driver($pdo) === null, 'default has no remote driver');
  // Disabled empty saves are a no-op; disabled credential drafts are encrypted and do
  // not contact a provider. Only actual enabling invokes the external lifecycle probe.
  $draft = $request;
  VonCmsMediaOffloadConfig::save($pdo, $draft);
  $status = VonCmsMediaOffloadConfig::status($pdo);
  configCheck(
    $status['accessKeyConfigured'] && $status['secretConfigured'] && !$status['enabled'],
    'disabled configured credentials',
  );
  configCheck(
    !str_contains(json_encode($status), $secret) && !str_contains(json_encode($status), $access),
    'masked projection',
  );
  $row = VonCmsMediaOffloadConfig::read($pdo);
  configCheck(
    $row !== null && VonCmsCredentialStore::isEncrypted($row['encrypted_credentials']),
    'encrypted persistence',
  );
  configCheck(
    $row['provider'] === 'r2' &&
      $row['region'] === 'auto' &&
      $row['endpoint'] === str_repeat('b', 32) . '.r2.cloudflarestorage.com' &&
      $status['euJurisdiction'] === false,
    'provider, endpoint and region are recorded',
  );
  configCheck(
    !str_contains((string) $row['encrypted_credentials'], $secret),
    'no plaintext in storage',
  );
  configCheck(
    VonCmsMediaOffloadConfig::driver($pdo) === null &&
      VonCmsMediaOffloadConfig::driver($pdo, false) instanceof VonCmsMediaObjectStorage,
    'disabled stops new uploads but retains deletion capability',
  );
  try {
    VonCmsMediaOffloadConfig::save($pdo, $request);
    configCheck(false, 'stale config revision');
  } catch (RuntimeException $error) {
    configCheck($error->getCode() === 409, 'stale config revision');
  }
  $global = VonCmsCredentialStore::encrypt('qa-fake-gemini-key', 'voncms:global-gemini:v1');
  $pdo
    ->prepare(
      "UPDATE settings SET setting_value=? WHERE setting_group='api' AND setting_key='config'",
    )
    ->execute([json_encode(['aiApiKey' => $global])]);
  voncms_ai_rotate_global_key($pdo, hash('sha256', $global), 1);
  $rotated = VonCmsMediaOffloadConfig::read($pdo);
  configCheck(
    $rotated !== null && $rotated['encrypted_credentials'] !== $row['encrypted_credentials'],
    'AI rotation also rotates R2 ciphertext',
  );
  configCheck(
    VonCmsMediaOffloadConfig::driver($pdo, false) instanceof VonCmsMediaObjectStorage,
    'R2 credential remains decryptable after rotation',
  );
  $eu = ['revision' => $rotated['revision'], 'euJurisdiction' => true] + $request;
  VonCmsMediaOffloadConfig::save($pdo, $eu);
  $rotated = VonCmsMediaOffloadConfig::read($pdo);
  configCheck(
    $rotated !== null &&
      $rotated['endpoint'] === str_repeat('b', 32) . '.eu.r2.cloudflarestorage.com' &&
      VonCmsMediaOffloadConfig::status($pdo)['euJurisdiction'] === true,
    'an EU bucket keeps its own endpoint',
  );
  $pdo->exec("UPDATE media_offload_config SET endpoint='evil.example.test'");
  try {
    VonCmsMediaOffloadConfig::driver($pdo, false);
    configCheck(false, 'a changed endpoint never receives the credentials');
  } catch (InvalidArgumentException $error) {
    configCheck(true, 'a changed endpoint never receives the credentials');
  }
  $pdo->prepare('UPDATE media_offload_config SET endpoint=?')->execute([$rotated['endpoint']]);
  $request['euJurisdiction'] = true;
  $request['revision'] = $rotated['revision'];
  $request['accountId'] = str_repeat('c', 32);
  $pdo
    ->prepare('INSERT INTO media_offload_objects(storage_id) VALUES (?)')
    ->execute([VonCmsMediaOffloadConfig::storageId($rotated)]);
  try {
    VonCmsMediaOffloadConfig::save($pdo, $request);
    configCheck(false, 'existing object identity immutable');
  } catch (RuntimeException $error) {
    configCheck($error->getCode() === 409, 'existing object identity immutable');
  }
  $request['accountId'] = str_repeat('b', 32);
  $request['euJurisdiction'] = false;
  try {
    VonCmsMediaOffloadConfig::save($pdo, $request);
    configCheck(false, 'jurisdiction is part of the storage target');
  } catch (RuntimeException $error) {
    configCheck($error->getCode() === 409, 'jurisdiction is part of the storage target');
  }
  configCheck(
    VonCmsMediaOffloadConfig::read($pdo)['account_id'] === str_repeat('b', 32),
    'failed config preserves original target',
  );
  // The private key file is gone, as after moving only the database.
  $pdo->exec("UPDATE settings SET setting_value='{}'");
  foreach (glob($temporary . '/*') ?: [] as $file) {
    unlink($file);
  }
  configCheck(
    !VonCmsMediaOffloadConfig::status($pdo)['keysReadable'],
    'unreadable keys are reported',
  );
  $request['euJurisdiction'] = true;
  $request['revision'] = VonCmsMediaOffloadConfig::read($pdo)['revision'];
  $withoutKeys = ['accessKey' => '', 'bucket' => 'news-media'] + $request;
  try {
    VonCmsMediaOffloadConfig::save($pdo, $withoutKeys);
    configCheck(false, 'unreadable keys are not replaced by blanks');
  } catch (RuntimeException $error) {
    configCheck(true, 'unreadable keys are not replaced by blanks');
  }
  VonCmsMediaOffloadConfig::save($pdo, $request);
  configCheck(
    VonCmsMediaOffloadConfig::status($pdo)['keysReadable'] &&
      VonCmsMediaOffloadConfig::driver($pdo, false) instanceof VonCmsMediaObjectStorage,
    'entering both keys again restores the connection',
  );
  $probe = new ReflectionMethod(VonCmsMediaOffloadConfig::class, 'probe');
  foreach ([403 => 'credentials', 404 => 'bucket', 503 => 'provider'] as $code => $expected) {
    $driver = VonCmsMediaObjectStorage::r2(
      str_repeat('b', 32),
      'news-media',
      $access,
      $secret,
      str_repeat('d', 32),
      'https://media.example.test',
      static fn(): array => ['status' => $code, 'headers' => []],
    );
    try {
      $probe->invoke(null, $driver);
      $reason = '';
    } catch (Throwable $error) {
      $reason = $error instanceof VonCmsMediaStorageException ? $error->reason : get_class($error);
    }
    configCheck($reason === $expected, "setup test reports {$expected}, not {$reason}");
  }
  // Removing the saved connection: never with an old screen, while R2 is on, or with images in R2.
  $saved = (string) VonCmsMediaOffloadConfig::read($pdo)['revision'];
  $refused = static function (string $revision) use ($pdo): bool {
    try {
      VonCmsMediaOffloadConfig::forget($pdo, $revision);
    } catch (RuntimeException $error) {
      return $error->getCode() === 409 && VonCmsMediaOffloadConfig::read($pdo) !== null;
    }
    return false;
  };
  configCheck($refused('old'), 'an old screen does not remove the connection');
  $pdo->exec('UPDATE media_offload_config SET enabled=1');
  configCheck($refused($saved), 'a connection in use is not removed');
  $pdo->exec('UPDATE media_offload_config SET enabled=0');
  foreach (['active', 'deleting'] as $state) {
    $pdo->exec("INSERT INTO media_offload_objects VALUES('any','{$state}')");
    configCheck(
      $refused($saved) && VonCmsMediaOffloadConfig::status($pdo)['inUse'],
      "{$state} images keep their connection",
    );
    $pdo->exec('DELETE FROM media_offload_objects');
  }
  // Uploads that never finished are not shown from R2, so they do not hold the details.
  $pdo->exec("INSERT INTO media_offload_objects VALUES('any','pending'),('any','verified')");
  configCheck(!VonCmsMediaOffloadConfig::status($pdo)['inUse'], 'failed uploads are not in use');
  VonCmsMediaOffloadConfig::forget($pdo, $saved);
  configCheck(
    (int) $pdo->query('SELECT COUNT(*) FROM media_offload_objects')->fetchColumn() === 0,
    'records of failed uploads go as well',
  );
  $status = VonCmsMediaOffloadConfig::status($pdo);
  configCheck(
    (int) $pdo->query('SELECT COUNT(*) FROM media_offload_config')->fetchColumn() === 0 &&
      !$status['accessKeyConfigured'] &&
      !$status['secretConfigured'] &&
      $status['accountId'] === '' &&
      $status['revision'] === '',
    'the connection and both keys are gone',
  );
  VonCmsMediaOffloadConfig::save($pdo, ['revision' => '', 'euJurisdiction' => false] + $request);
  configCheck(VonCmsMediaOffloadConfig::status($pdo)['keysReadable'], 'R2 can be set up again');
} finally {
  foreach (glob($temporary . '/*') ?: [] as $file) {
    if (is_file($file)) {
      unlink($file);
    }
  }
  rmdir($temporary);
}
echo "PASS Media offload config: {$checks} checks; encrypted SQLite fixture, no provider requests.\n";
