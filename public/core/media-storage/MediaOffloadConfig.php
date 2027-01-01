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

require_once __DIR__ . '/MediaObjectStorage.php';
require_once dirname(__DIR__) . '/CredentialStore.php';
require_once dirname(__DIR__) . '/DataBoundary.php';
require_once dirname(__DIR__, 2) . '/api/ai_provider_helper.php';

final class VonCmsMediaOffloadConfig
{
  public const CONTEXT = 'voncms:media-r2:v1';

  public static function tableExists(PDO $pdo, string $table = 'media_offload_config'): bool
  {
    if (!in_array($table, ['media_offload_config', 'media_offload_objects'], true)) {
      throw new InvalidArgumentException('Invalid media storage table.');
    }
    $sql =
      $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'
        ? "SELECT 1 FROM sqlite_master WHERE type='table' AND name=?"
        : 'SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?';
    $statement = $pdo->prepare($sql);
    $statement->execute([$table]);
    return $statement->fetchColumn() !== false;
  }

  /** @return array{enabled:bool,connected:bool,keysReadable:bool,removeLocal:bool,euJurisdiction:bool,accountId:string,bucket:string,deliveryOrigin:string,accessKeyConfigured:bool,secretConfigured:bool,revision:string} */
  public static function status(PDO $pdo): array
  {
    $row = self::read($pdo);
    $readable = true;
    if ($row !== null) {
      try {
        self::credentials($row);
      } catch (Throwable $error) {
        $readable = false;
      }
    }
    return [
      'enabled' => $row !== null && (int) $row['enabled'] === 1 && self::isConnected($row),
      'connected' => $row === null || self::isConnected($row),
      'keysReadable' => $readable,
      'removeLocal' => $row !== null && $row['remove_local'] === 1,
      'euJurisdiction' =>
        $row !== null &&
        $row['endpoint'] === VonCmsMediaObjectStorage::r2Endpoint($row['account_id'], true),
      'accountId' => $row['account_id'] ?? '',
      'bucket' => $row['bucket'] ?? '',
      'deliveryOrigin' => $row['delivery_origin'] ?? '',
      'accessKeyConfigured' => $row !== null,
      'secretConfigured' => $row !== null,
      'revision' => $row['revision'] ?? '',
      'inUse' => $row !== null && self::hasStoredImages($pdo),
    ];
  }

  /** Images that the site shows from R2, or whose removal there is not finished. */
  private static function hasStoredImages(PDO $pdo): bool
  {
    if (!self::tableExists($pdo, 'media_offload_objects')) {
      return false;
    }
    $objects = $pdo->query(
      "SELECT 1 FROM media_offload_objects WHERE state IN ('active','deleting') LIMIT 1",
    );
    if ($objects === false) {
      throw new RuntimeException('Media storage records unavailable.');
    }
    $found = $objects->fetchColumn() !== false;
    $objects->closeCursor();
    return $found;
  }

  /** @return array{enabled:int,provider:string,endpoint:string,region:string,account_id:string,bucket:string,installation_id:string,site_binding:string,remove_local:int,delivery_origin:string,encrypted_credentials:string,revision:string}|null */
  public static function read(PDO $pdo, bool $lock = false): ?array
  {
    if (!self::tableExists($pdo)) {
      return null;
    }
    $suffix = $lock && $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) !== 'sqlite' ? ' FOR UPDATE' : '';
    $statement = $pdo->query('SELECT * FROM media_offload_config WHERE id=1' . $suffix);
    if ($statement === false) {
      throw new RuntimeException('Media storage settings unavailable.');
    }
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    if ($row === false) {
      return null;
    }
    if (
      ($row['provider'] ?? null) !== 'r2' ||
      !is_string($row['endpoint'] ?? null) ||
      !is_string($row['region'] ?? null) ||
      !is_string($row['account_id'] ?? null) ||
      !is_string($row['bucket'] ?? null) ||
      !is_string($row['installation_id'] ?? null) ||
      !is_string($row['site_binding'] ?? null) ||
      !is_string($row['delivery_origin'] ?? null) ||
      !is_string($row['encrypted_credentials'] ?? null) ||
      !is_string($row['revision'] ?? null)
    ) {
      throw new RuntimeException('Media storage configuration invalid.');
    }
    $enabled = filter_var($row['enabled'] ?? null, FILTER_VALIDATE_INT);
    if (!in_array($enabled, [0, 1], true)) {
      throw new RuntimeException('Invalid media storage state.');
    }
    return [
      'enabled' => $enabled,
      'provider' => $row['provider'],
      'endpoint' => $row['endpoint'],
      'region' => $row['region'],
      'account_id' => $row['account_id'],
      'bucket' => $row['bucket'],
      'installation_id' => $row['installation_id'],
      'site_binding' => $row['site_binding'],
      'remove_local' => filter_var($row['remove_local'] ?? 0, FILTER_VALIDATE_INT) === 1 ? 1 : 0,
      'delivery_origin' => $row['delivery_origin'],
      'encrypted_credentials' => $row['encrypted_credentials'],
      'revision' => $row['revision'],
    ];
  }

  /**
   * A copied site keeps the database and keys of the original. The copy must not add to or
   * delete from the original's storage, so the settings only work where they were confirmed.
   */
  private static function siteBinding(): string
  {
    $host = strtolower(DataBoundary::serverString('HTTP_HOST', ''));
    $host = preg_replace('/^www\.|:\d+$/', '', $host) ?? $host;
    $root = str_replace('\\', '/', (string) realpath(dirname(__DIR__, 2)));
    return hash('sha256', $host . '|' . $root);
  }

  /** @param array<string,string|int> $row */
  public static function isConnected(array $row): bool
  {
    return hash_equals(self::siteBinding(), (string) $row['site_binding']);
  }

  /** @param array<string,string|int> $row */
  public static function storageId(array $row): string
  {
    return VonCmsMediaObjectStorage::storageId(
      (string) $row['endpoint'],
      (string) $row['bucket'],
      (string) $row['installation_id'],
    );
  }

  /**
   * The Primary Admin says what a site at a new address is. A moved site keeps its objects;
   * a copy gets its own storage folder and never touches the original's objects.
   */
  public static function connect(PDO $pdo, string $kind, string $revision): void
  {
    if (!in_array($kind, ['moved', 'copy'], true)) {
      throw new InvalidArgumentException('Invalid storage connection.');
    }
    self::withOperationLock($pdo, static function () use ($pdo, $kind, $revision): void {
      $row = self::read($pdo);
      if ($row === null || !hash_equals($row['revision'], $revision)) {
        throw new RuntimeException('Storage settings changed. Reload Settings.', 409);
      }
      $statement = $pdo->prepare(
        'UPDATE media_offload_config SET enabled=0,site_binding=?,installation_id=?,revision=? WHERE id=1',
      );
      $statement->execute([
        self::siteBinding(),
        $kind === 'copy' ? VonCmsMediaObjectStorage::newVersion() : $row['installation_id'],
        VonCmsMediaObjectStorage::newVersion(),
      ]);
    });
  }

  /**
   * Removes the account details and both keys, with the records of uploads that never finished.
   * Images in R2 need the details, so those must be deleted first.
   */
  public static function forget(PDO $pdo, string $revision): void
  {
    self::withOperationLock($pdo, static function () use ($pdo, $revision): void {
      if (!self::tableExists($pdo) || !self::tableExists($pdo, 'media_offload_objects')) {
        throw new RuntimeException('Media storage requires Database Repair.', 503);
      }
      $pdo->beginTransaction();
      try {
        voncms_ai_lock_config($pdo, true);
        $row = self::read($pdo, true);
        if ($row === null || !hash_equals($row['revision'], $revision)) {
          throw new RuntimeException('Storage settings changed. Reload Settings.', 409);
        }
        if ($row['enabled'] === 1) {
          throw new RuntimeException('Turn off R2 first.', 409);
        }
        if (self::hasStoredImages($pdo)) {
          throw new RuntimeException('Images in R2 still need these details.', 409);
        }
        $pdo->exec("DELETE FROM media_offload_objects WHERE state IN ('pending','verified')");
        $pdo->exec('DELETE FROM media_offload_config WHERE id=1');
        $pdo->commit();
      } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
          $pdo->rollBack();
        }
        throw $error;
      }
    });
  }

  /** After a restore, images stay visible but nothing is sent or deleted until confirmed. */
  public static function disconnect(PDO $pdo): void
  {
    if (self::tableExists($pdo)) {
      $pdo->exec("UPDATE media_offload_config SET enabled=0,site_binding='' WHERE id=1");
    }
  }

  /** @param array<string,string|int> $row
   * @return array{accessKey:string,secretKey:string}
   */
  private static function credentials(array $row): array
  {
    $value = json_decode(
      VonCmsCredentialStore::decrypt((string) $row['encrypted_credentials'], self::CONTEXT),
      true,
    );
    if (
      !is_array($value) ||
      !is_string($value['accessKey'] ?? null) ||
      !is_string($value['secretKey'] ?? null)
    ) {
      throw new RuntimeException('Media storage credentials invalid.');
    }
    return ['accessKey' => $value['accessKey'], 'secretKey' => $value['secretKey']];
  }

  public static function driver(PDO $pdo, bool $onlyEnabled = true): ?VonCmsMediaObjectStorage
  {
    $snapshot = self::read($pdo);
    if (
      $snapshot === null ||
      !self::isConnected($snapshot) ||
      ($onlyEnabled && $snapshot['enabled'] !== 1)
    ) {
      return null;
    }
    $pdo->beginTransaction();
    try {
      voncms_ai_lock_config($pdo, false);
      $row = self::read($pdo);
      if ($row === null || ($onlyEnabled && (int) $row['enabled'] !== 1)) {
        $pdo->commit();
        return null;
      }
      $credentials = self::credentials($row);
      $driver = VonCmsMediaObjectStorage::r2(
        (string) $row['account_id'],
        (string) $row['bucket'],
        $credentials['accessKey'],
        $credentials['secretKey'],
        (string) $row['installation_id'],
        (string) $row['delivery_origin'],
        endpoint: (string) $row['endpoint'],
      );
      $pdo->commit();
      return $driver;
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $error;
    }
  }

  /** Shared database-level mutual exclusion for configuration, upload and deletion operations.
   * @template T
   * @param callable(): T $operation
   * @return T
   */
  public static function withOperationLock(
    PDO $pdo,
    callable $operation,
    int $waitSeconds = 3,
  ): mixed {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite') {
      return $operation();
    }
    $db = $pdo->query('SELECT DATABASE()');
    $name = $db ? $db->fetchColumn() : false;
    if (!is_string($name) || $name === '') {
      throw new RuntimeException('Media storage database unavailable.');
    }
    $key = 'vonmedia:' . substr(hash('sha256', $name), 0, 48);
    $statement = $pdo->prepare('SELECT GET_LOCK(?,?)');
    $statement->execute([$key, $waitSeconds]);
    if ((string) $statement->fetchColumn() !== '1') {
      throw new RuntimeException('Another media storage operation is running.', 409);
    }
    $statement->closeCursor();
    try {
      return $operation();
    } finally {
      $release = $pdo->prepare('SELECT RELEASE_LOCK(?)');
      $release->execute([$key]);
      $release->closeCursor();
    }
  }

  /** @param array<string,mixed> $input */
  public static function save(PDO $pdo, #[SensitiveParameter] array $input): void
  {
    self::withOperationLock($pdo, static function () use ($pdo, $input): void {
      if (!self::tableExists($pdo) || !self::tableExists($pdo, 'media_offload_objects')) {
        throw new RuntimeException('Media storage requires Database Repair.', 503);
      }
      $enabled = $input['enabled'] ?? null;
      $eu = $input['euJurisdiction'] ?? false;
      $removeLocal = $input['removeLocal'] ?? false;
      if (
        !is_bool($enabled) ||
        !is_bool($eu) ||
        !is_bool($removeLocal) ||
        !is_string($input['revision'] ?? null)
      ) {
        throw new InvalidArgumentException('Invalid storage configuration.');
      }
      $pdo->beginTransaction();
      try {
        voncms_ai_lock_config($pdo, true);
        $old = self::read($pdo, true);
        if (!hash_equals((string) ($old['revision'] ?? ''), $input['revision'])) {
          throw new RuntimeException('Storage settings changed. Reload Settings.', 409);
        }
        if ($old !== null && !self::isConnected($old)) {
          throw new RuntimeException('Confirm this site address first.', 409);
        }
        if (
          !$enabled &&
          $old === null &&
          ($input['accountId'] ?? '') === '' &&
          ($input['bucket'] ?? '') === '' &&
          ($input['deliveryOrigin'] ?? '') === '' &&
          ($input['accessKey'] ?? '') === '' &&
          ($input['secretKey'] ?? '') === ''
        ) {
          $pdo->commit();
          return;
        }
        if (
          !$enabled &&
          $old !== null &&
          ($input['accountId'] ?? '') === $old['account_id'] &&
          ($input['bucket'] ?? '') === $old['bucket'] &&
          ($input['deliveryOrigin'] ?? '') === $old['delivery_origin'] &&
          $old['endpoint'] === VonCmsMediaObjectStorage::r2Endpoint($old['account_id'], $eu) &&
          empty($input['accessKey']) &&
          empty($input['secretKey'])
        ) {
          $statement = $pdo->prepare(
            'UPDATE media_offload_config SET enabled=0,remove_local=?,revision=? WHERE id=1',
          );
          $statement->execute([$removeLocal ? 1 : 0, VonCmsMediaObjectStorage::newVersion()]);
          $pdo->commit();
          return;
        }
        // New keys replace the saved ones, also when those can no longer be read here.
        $replacesKeys =
          is_string($input['accessKey'] ?? null) &&
          $input['accessKey'] !== '' &&
          is_string($input['secretKey'] ?? null) &&
          $input['secretKey'] !== '';
        $credentials =
          $old !== null && !$replacesKeys
            ? self::credentials($old)
            : ['accessKey' => '', 'secretKey' => ''];
        foreach (['accessKey', 'secretKey'] as $key) {
          if (isset($input[$key]) && !is_string($input[$key])) {
            throw new InvalidArgumentException('Invalid credential input.');
          }
          if (is_string($input[$key] ?? null) && $input[$key] !== '') {
            $credentials[$key] = $input[$key];
          }
        }
        $account = $input['accountId'] ?? '';
        $bucket = $input['bucket'] ?? '';
        $origin = $input['deliveryOrigin'] ?? '';
        if (!is_string($account) || !is_string($bucket) || !is_string($origin)) {
          throw new InvalidArgumentException('Invalid storage configuration.');
        }
        $origin = rtrim($origin, '/');
        $endpoint = VonCmsMediaObjectStorage::r2Endpoint($account, $eu);
        $installation =
          (string) ($old['installation_id'] ?? VonCmsMediaObjectStorage::newVersion());
        $driver = VonCmsMediaObjectStorage::r2(
          $account,
          $bucket,
          $credentials['accessKey'],
          $credentials['secretKey'],
          $installation,
          $origin,
          endpoint: $endpoint,
        );
        $objects = $pdo->prepare('SELECT 1 FROM media_offload_objects WHERE storage_id=? LIMIT 1');
        $objects->execute([$old === null ? '' : self::storageId($old)]);
        $hasObjects = $objects->fetchColumn() !== false;
        $objects->closeCursor();
        if (
          $old !== null &&
          $hasObjects &&
          ($endpoint !== $old['endpoint'] ||
            $account !== $old['account_id'] ||
            $bucket !== $old['bucket'] ||
            $origin !== $old['delivery_origin'])
        ) {
          throw new RuntimeException(
            'Images already in R2 use this account, bucket and address, so these cannot be changed.',
            409,
          );
        }
        $pdo->commit();
      } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
          $pdo->rollBack();
        }
        throw $error;
      }
      // Never hold a database transaction while waiting on external services.
      if ($enabled) {
        self::probe($driver);
      }
      $pdo->beginTransaction();
      try {
        $ai = voncms_ai_lock_config($pdo, true);
        $current = self::read($pdo, true);
        if (($current['revision'] ?? '') !== ($old['revision'] ?? '')) {
          throw new RuntimeException('Storage settings changed. Reload Settings.', 409);
        }
        $encrypted = VonCmsCredentialStore::encrypt(
          json_encode($credentials, JSON_THROW_ON_ERROR),
          self::CONTEXT,
          ($current === null || $replacesKeys) &&
            voncms_ai_can_create_master($pdo, $ai, $replacesKeys),
        );
        if ($current === null) {
          $statement = $pdo->prepare(
            'INSERT INTO media_offload_config (id,enabled,endpoint,account_id,bucket,installation_id,delivery_origin,encrypted_credentials,revision,site_binding,remove_local,provider,region) VALUES (1,?,?,?,?,?,?,?,?,?,?,\'r2\',\'auto\')',
          );
        } else {
          $statement = $pdo->prepare(
            'UPDATE media_offload_config SET enabled=?,endpoint=?,account_id=?,bucket=?,installation_id=?,delivery_origin=?,encrypted_credentials=?,revision=?,site_binding=?,remove_local=? WHERE id=1',
          );
        }
        $statement->execute([
          $enabled ? 1 : 0,
          $endpoint,
          $account,
          $bucket,
          $installation,
          $origin,
          $encrypted,
          VonCmsMediaObjectStorage::newVersion(),
          self::siteBinding(),
          $removeLocal ? 1 : 0,
        ]);
        $pdo->commit();
      } catch (Throwable $error) {
        if ($pdo->inTransaction()) {
          $pdo->rollBack();
        }
        throw $error;
      }
    });
  }

  private static function probe(VonCmsMediaObjectStorage $driver): void
  {
    $temporary = tempnam(sys_get_temp_dir(), 'von-r2-probe-');
    if ($temporary === false) {
      throw new RuntimeException('Media verification file unavailable.');
    }
    $object = null;
    try {
      $png = base64_decode(
        'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jM1sAAAAASUVORK5CYII=',
        true,
      );
      if ($png === false || file_put_contents($temporary, $png) !== strlen($png)) {
        throw new RuntimeException('Media verification file unavailable.');
      }
      $object = $driver->prepareObject(
        VonCmsMediaObjectStorage::newVersion(),
        'verify.png',
        $temporary,
        'image/png',
      );
      $driver->upload($object, $temporary);
      self::verifyDelivery($driver->publicUrl($object));
      $driver->removeOwnedObject($object);
    } catch (Throwable $error) {
      if ($object !== null) {
        try {
          $driver->removeOwnedObject($object);
        } catch (Throwable $cleanupError) {
          // The first failure is the one the administrator can act on.
        }
      }
      throw $error;
    } finally {
      unlink($temporary);
    }
  }

  /**
   * The signed check already proved the stored bytes. This proves that visitors can open the
   * image, without credentials and only over a checked public IPv4 address. The new random key
   * makes a different image at this address impossible, and Cloudflare may recompress images,
   * so the bytes are not compared.
   */
  public static function verifyDelivery(string $url, float $seconds = 8.0): void
  {
    $host = parse_url($url, PHP_URL_HOST);
    if (
      parse_url($url, PHP_URL_SCHEME) !== 'https' ||
      !is_string($host) ||
      !function_exists('curl_init')
    ) {
      throw new VonCmsMediaStorageException('Public media delivery unavailable.', 'delivery');
    }
    $ips = gethostbynamel($host);
    if ($ips === false || $ips === []) {
      throw new VonCmsMediaStorageException('Public media delivery DNS unavailable.', 'delivery');
    }
    foreach ($ips as $ip) {
      // GLOBAL_RANGE also rejects shared/CGNAT, documentation and special-use ranges.
      if (
        filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === false
      ) {
        throw new VonCmsMediaStorageException(
          'Public media delivery requires a public address.',
          'delivery',
        );
      }
    }
    $curl = curl_init($url);
    if ($curl === false) {
      throw new VonCmsMediaStorageException('Public media verification unavailable.', 'delivery');
    }
    $options = [
      CURLOPT_RESOLVE => [$host . ':443:' . $ips[0]],
      CURLOPT_PROXY => '',
      CURLOPT_FOLLOWLOCATION => false,
      CURLOPT_SSL_VERIFYPEER => true,
      CURLOPT_SSL_VERIFYHOST => 2,
      CURLOPT_NOSIGNAL => true,
      CURLOPT_NOBODY => true,
      CURLOPT_USERAGENT => 'VonCMS-Media-Check',
      CURLOPT_CONNECTTIMEOUT_MS => (int) min(5000, $seconds * 1000),
      CURLOPT_TIMEOUT_MS => (int) ($seconds * 1000),
    ];
    if (defined('CURLOPT_PROTOCOLS_STR')) {
      $options[CURLOPT_PROTOCOLS_STR] = 'HTTPS';
    } else {
      $options[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
    }
    $completed = curl_setopt_array($curl, $options) && curl_exec($curl) !== false;
    $status = (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $type = strtolower((string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
    unset($curl);
    if ($completed && $status === 403) {
      throw new VonCmsMediaStorageException(
        'Public media delivery was refused.',
        'delivery-blocked',
      );
    }
    if (!$completed || $status !== 200 || !str_starts_with($type, 'image/')) {
      throw new VonCmsMediaStorageException(
        'Public media delivery could not be verified.',
        'delivery',
      );
    }
  }
}
