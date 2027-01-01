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

require_once __DIR__ . '/MediaOffloadConfig.php';
require_once __DIR__ . '/MediaOffloadRegistry.php';

/**
 * Sends local images to remote storage and answers where a stored image can be opened.
 * The local file stays the original; a set is only used once every part is confirmed.
 *
 * @phpstan-type MediaRow array<array-key, scalar|null>
 * @phpstan-type RemoteImage array{logical_path: string, source_path: string, width: int, image_width: int, image_height: int, delivery_url: string}
 */
final class VonCmsMediaOffloadService
{
  private const EXTENSIONS = 'jpg|jpeg|png|gif|webp|ico';

  private static function registryAvailable(PDO $pdo): bool
  {
    /** @var WeakMap<PDO,bool>|null $availability */
    static $availability = null;
    $availability ??= new WeakMap();
    if (!isset($availability[$pdo])) {
      $availability[$pdo] = VonCmsMediaOffloadConfig::tableExists($pdo, 'media_offload_objects');
    }
    return $availability[$pdo] === true;
  }

  public static function isManagedPath(string $path): bool
  {
    return strlen($path) <= 255 &&
      preg_match('~^(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:' . self::EXTENSIONS . ')$~D', $path) ===
        1;
  }

  /**
   * Send one original with its generated sizes, or finish an interrupted send. A failure keeps
   * the records, so the next attempt continues with the same objects.
   *
   * @param null|Closure(): ?VonCmsMediaObjectStorage $driverFactory
   * @param null|Closure(string, float): void $deliveryVerifier
   * @return bool False when remote storage is off or not connected to this site.
   */
  public static function send(
    PDO $pdo,
    int $mediaId,
    string $path,
    string $uploadsDir,
    float $deadline,
    ?Closure $driverFactory = null,
    ?Closure $deliveryVerifier = null,
  ): bool {
    $config = VonCmsMediaOffloadConfig::read($pdo);
    if (
      $config === null ||
      $config['enabled'] !== 1 ||
      !VonCmsMediaOffloadConfig::isConnected($config)
    ) {
      return false;
    }
    if (!self::isManagedPath($path)) {
      throw new InvalidArgumentException('This file name cannot be stored remotely.');
    }
    return VonCmsMediaOffloadConfig::withOperationLock($pdo, static function () use (
      $pdo,
      $mediaId,
      $path,
      $uploadsDir,
      $deadline,
      $driverFactory,
      $deliveryVerifier,
    ): bool {
      $driver = $driverFactory !== null ? $driverFactory() : VonCmsMediaOffloadConfig::driver($pdo);
      if ($driver === null) {
        return false;
      }
      $driver->setDeadline($deadline);
      $files = self::localSet($path, $uploadsDir);
      $rows = self::rows($pdo, $path);
      $states = array_unique(array_column($rows, 'state'));
      if ($states === ['active']) {
        return true;
      }
      if (in_array('deleting', $states, true)) {
        throw new RuntimeException('This image is being deleted.');
      }
      if ($rows !== [] && !self::canResume($rows, $files, $mediaId, $driver)) {
        self::removeObjects($rows, $driver);
        self::forget($pdo, $rows);
        $rows = [];
      }
      $registry = new VonCmsMediaOffloadRegistry($pdo);
      $batch = (string) ($rows[0]['batch_id'] ?? VonCmsMediaObjectStorage::newVersion());
      if ($rows === []) {
        $parts = [];
        foreach ($files as $relative => $file) {
          $parts[] = [
            'path' => $relative,
            'source' => $path,
            'width' => $file['width'],
            'size' => voncms_image_display_size($file['file']) ?? [0, 0],
            'object' => $driver->prepareObject($batch, $relative, $file['file'], $file['mime']),
          ];
        }
        $registry->prepare($mediaId, $batch, $parts, $driver);
      }
      foreach ($files as $relative => $file) {
        $registry->uploadPart($batch, $relative, $file['file'], $driver);
      }
      $original = self::rows($pdo, $path)[0];
      $verify = $deliveryVerifier ?? VonCmsMediaOffloadConfig::verifyDelivery(...);
      $verify((string) $original['delivery_url'], max(1.0, min(8.0, $deadline - microtime(true))));
      $registry->activate($batch, $mediaId);
      return true;
    });
  }

  /** @return non-empty-array<string, array{file: string, width: int, mime: string}> */
  private static function localSet(string $path, string $uploadsDir): array
  {
    $uploadsDir = rtrim(str_replace('\\', '/', $uploadsDir), '/') . '/';
    $widths = voncms_get_responsive_widths();
    foreach (
      voncms_get_registered_generated_media_variants_for_source($path, $uploadsDir)
      as $variant
    ) {
      if (preg_match('/_(\d{1,5})w\.[a-z]+$/D', (string) $variant, $match) === 1) {
        $widths[] = (int) $match[1];
      }
    }
    $set = [$path => 0];
    foreach (array_unique($widths) as $width) {
      $set[voncms_build_responsive_variant_relative_path($path, $width)] = $width;
    }
    $type = new finfo(FILEINFO_MIME_TYPE);
    $files = [];
    foreach ($set as $relative => $width) {
      $file = $uploadsDir . $relative;
      if (
        is_file($file) &&
        !is_link($file) &&
        ($width === 0 || voncms_fits_small_copy($path, $relative, $width, $uploadsDir))
      ) {
        $files[$relative] = [
          'file' => $file,
          'width' => $width,
          'mime' => (string) $type->file($file),
        ];
      } elseif ($width === 0) {
        throw new RuntimeException('Local image is missing.', 404);
      }
    }
    if ($files === []) {
      throw new RuntimeException('Local image is missing.', 404);
    }
    return $files;
  }

  /**
   * @param list<MediaRow> $rows
   * @param array<string, array{file: string, width: int, mime: string}> $files
   */
  private static function canResume(
    array $rows,
    array $files,
    int $mediaId,
    VonCmsMediaObjectStorage $driver,
  ): bool {
    if (count($rows) !== count($files) || count($rows) !== (int) $rows[0]['part_count']) {
      return false;
    }
    foreach ($rows as $row) {
      $file = $files[(string) $row['logical_path']] ?? null;
      if (
        $file === null ||
        (int) $row['media_id'] !== $mediaId ||
        $row['batch_id'] !== $rows[0]['batch_id'] ||
        !$driver->owns(self::object($row)) ||
        $driver->publicUrl(self::object($row)) !== $row['delivery_url'] ||
        !hash_equals((string) $row['sha256'], (string) hash_file('sha256', $file['file']))
      ) {
        return false;
      }
    }
    return true;
  }

  /** @return list<MediaRow> The original first, then its sizes. */
  private static function rows(PDO $pdo, string $source): array
  {
    $statement = $pdo->prepare(
      'SELECT * FROM media_offload_objects WHERE source_path=? ORDER BY width',
    );
    $statement->execute([$source]);
    return DataBoundary::rows($statement->fetchAll(PDO::FETCH_ASSOC));
  }

  /** @param MediaRow $row */
  private static function object(array $row): VonCmsMediaObject
  {
    foreach (['storage_id', 'object_key', 'bytes', 'mime', 'sha256', 'write_id'] as $key) {
      if (!is_scalar($row[$key] ?? null)) {
        throw new RuntimeException('Invalid remote media record.');
      }
    }
    return new VonCmsMediaObject(
      (string) $row['storage_id'],
      (string) $row['object_key'],
      (int) $row['bytes'],
      (string) $row['mime'],
      (string) $row['sha256'],
      (string) $row['write_id'],
    );
  }

  /**
   * Objects written by another installation, such as the original of a copied site, are left alone.
   * @param list<MediaRow> $rows
   * @param int $removed Counts the removed objects, also when a later one fails
   */
  private static function removeObjects(
    array $rows,
    VonCmsMediaObjectStorage $driver,
    int &$removed = 0,
  ): void {
    foreach ($rows as $row) {
      $object = self::object($row);
      if ($driver->owns($object)) {
        $driver->removeOwnedObject($object);
        $removed++;
      }
    }
  }

  /** @param non-empty-list<MediaRow> $rows */
  private static function forget(PDO $pdo, array $rows): void
  {
    $delete = $pdo->prepare('DELETE FROM media_offload_objects WHERE source_path=?');
    $delete->execute([(string) $rows[0]['source_path']]);
  }

  /** Remove the server copies of a new upload that remote storage has confirmed. */
  public static function removeLocalCopies(PDO $pdo, string $path, string $uploadsDir): void
  {
    $rows = self::rows($pdo, $path);
    if (array_unique(array_column($rows, 'state')) !== ['active']) {
      return;
    }
    foreach ($rows as $row) {
      $file = $uploadsDir . (string) $row['logical_path'];
      if (is_file($file) && !is_link($file)) {
        @unlink($file);
      }
    }
    voncms_unregister_generated_media_variants_for_source($path, $uploadsDir);
  }

  /**
   * Remove an original and its sizes from remote storage before the local delete continues.
   * The set stops being used first, and a failed delete can be repeated.
   *
   * @param null|Closure(): ?VonCmsMediaObjectStorage $driverFactory
   * @param bool $forgetWhenRefused Remove only the records when remote storage refuses the keys.
   * @return bool False when files may remain in remote storage.
   */
  public static function removeRemote(
    PDO $pdo,
    string $path,
    float $deadline,
    ?Closure $driverFactory = null,
    bool $forgetWhenRefused = false,
  ): bool {
    return VonCmsMediaOffloadConfig::withOperationLock($pdo, static function () use (
      $pdo,
      $path,
      $deadline,
      $driverFactory,
      $forgetWhenRefused,
    ): bool {
      $removed = true;
      $rows = self::rows($pdo, $path);
      if ($rows === []) {
        throw new RuntimeException('Delete the original image to remove its sizes.', 409);
      }
      $config = VonCmsMediaOffloadConfig::read($pdo);
      if ($config !== null && !VonCmsMediaOffloadConfig::isConnected($config)) {
        throw new RuntimeException('Confirm this site address in Settings > Media > Storage.', 409);
      }
      $own = $config === null ? '' : VonCmsMediaOffloadConfig::storageId($config);
      if (in_array($own, array_column($rows, 'storage_id'), true)) {
        $driver =
          $driverFactory !== null
            ? $driverFactory()
            : VonCmsMediaOffloadConfig::driver($pdo, false);
        if ($driver === null) {
          throw new RuntimeException('Media storage configuration unavailable.');
        }
        $driver->setDeadline($deadline);
        $mark = $pdo->prepare('UPDATE media_offload_objects SET state=? WHERE source_path=?');
        $mark->execute(['deleting', $path]);
        $removedObjects = 0;
        try {
          self::removeObjects($rows, $driver, $removedObjects);
        } catch (VonCmsMediaStorageException $error) {
          if ($error->reason !== 'credentials') {
            throw $error;
          }
          if (!$forgetWhenRefused) {
            // When nothing was removed, an image that was in use stays in use.
            if (
              $removedObjects === 0 &&
              array_unique(array_column($rows, 'state')) === ['active']
            ) {
              $mark->execute(['active', $path]);
            }
            throw $error;
          }
          $removed = false;
        }
      }
      self::forget($pdo, $rows);
      return $removed;
    });
  }

  /** True for every known part, including unfinished sends and unfinished deletes. */
  public static function hasRecord(PDO $pdo, string $path): bool
  {
    if (!self::isManagedPath($path) || !self::registryAvailable($pdo)) {
      return false;
    }
    $statement = $pdo->prepare('SELECT 1 FROM media_offload_objects WHERE logical_path=?');
    $statement->execute([$path]);
    return $statement->fetchColumn() !== false;
  }

  /**
   * The upload path inside a stored address: `/uploads/...` here, or a remote address made by
   * VonCMS. Addresses on other sites give null.
   */
  private static function pathOf(string $address): ?string
  {
    if (
      preg_match(
        '~^https://[^/]+/voncms/[a-f0-9]{32}/[a-f0-9]{32}/uploads/([^?#]+)$~D',
        $address,
        $match,
      ) === 1
    ) {
      $path = $match[1];
    } elseif (preg_match('~^(?:https?:)?//~i', $address) === 1) {
      return null;
    } else {
      $path = voncms_resolve_upload_relative_path($address) ?? $address;
    }
    return self::isManagedPath($path) ? $path : null;
  }

  /**
   * Confirmed remote images for stored addresses, in one lookup.
   *
   * @param array<array-key, string> $addresses Upload paths, local addresses or remote addresses
   * @return array<string, RemoteImage>
   */
  public static function activeFor(PDO $pdo, array $addresses): array
  {
    $paths = [];
    foreach ($addresses as $address) {
      $path = self::pathOf($address);
      if ($path !== null) {
        $paths[$address] = $path;
      }
    }
    if ($paths === [] || !self::registryAvailable($pdo)) {
      return [];
    }
    $found = [];
    foreach (array_chunk(array_values(array_unique($paths)), 200) as $chunk) {
      $statement = $pdo->prepare(
        'SELECT logical_path,source_path,width,image_width,image_height,delivery_url
         FROM media_offload_objects WHERE state=\'active\' AND logical_path IN (' .
          implode(',', array_fill(0, count($chunk), '?')) .
          ')',
      );
      $statement->execute($chunk);
      foreach (DataBoundary::rows($statement->fetchAll(PDO::FETCH_ASSOC)) as $row) {
        $image = self::image($row);
        $found[$image['logical_path']] = $image;
      }
    }
    $result = [];
    foreach ($paths as $address => $path) {
      $image = $found[$path] ?? null;
      if (
        $image !== null &&
        (!str_starts_with($address, 'https://') || $address === $image['delivery_url'])
      ) {
        $result[$address] = $image;
      }
    }
    return $result;
  }

  /** @return RemoteImage|null */
  public static function active(PDO $pdo, string $address): ?array
  {
    return self::activeFor($pdo, [$address])[$address] ?? null;
  }

  /** @return array<int, string> Addresses by image width, for the original and its sizes. */
  public static function widths(PDO $pdo, string $address): array
  {
    $image = self::active($pdo, $address);
    if ($image === null || $image['width'] !== 0) {
      return [];
    }
    $widths = [];
    foreach (self::rows($pdo, $image['source_path']) as $row) {
      $part = self::image($row);
      if ($part['image_width'] > 0) {
        $widths[$part['image_width']] = $part['delivery_url'];
      }
    }
    ksort($widths, SORT_NUMERIC);
    return $widths;
  }

  /**
   * @param MediaRow $row
   * @return RemoteImage
   */
  private static function image(array $row): array
  {
    $path = $row['logical_path'] ?? null;
    $source = $row['source_path'] ?? null;
    $url = $row['delivery_url'] ?? null;
    if (
      !is_string($path) ||
      !is_string($source) ||
      !is_string($url) ||
      !self::isManagedPath($path) ||
      !self::isManagedPath($source) ||
      preg_match(
        '~^https://[A-Za-z0-9.-]+/voncms/[a-f0-9]{32}/[a-f0-9]{32}/uploads/' .
          preg_quote($path, '~') .
          '$~D',
        $url,
      ) !== 1
    ) {
      throw new RuntimeException('Invalid remote media record.');
    }
    return [
      'logical_path' => $path,
      'source_path' => $source,
      'width' => (int) $row['width'],
      'image_width' => (int) $row['image_width'],
      'image_height' => (int) $row['image_height'],
      'delivery_url' => $url,
    ];
  }

  /**
   * Send a limited number of library images that are not in remote storage yet. The caller
   * repeats with the returned `after` until it is null. An image that cannot be sent is skipped;
   * three storage failures in a row, also across calls, stop the run.
   *
   * @param null|Closure(): ?VonCmsMediaObjectStorage $driverFactory
   * @param null|Closure(string, float): void $deliveryVerifier
   * @return array{after: int|null, sent: int, failed: int, unsupported: int, missing: int, failedInRow: int, problem: string}
   */
  public static function sendBatch(
    PDO $pdo,
    string $uploadsDir,
    int $after,
    float $seconds = 15.0,
    ?Closure $driverFactory = null,
    ?Closure $deliveryVerifier = null,
    int $failedInRow = 0,
  ): array {
    $result = [
      'after' => null,
      'sent' => 0,
      'failed' => 0,
      'unsupported' => 0,
      'missing' => 0,
      'failedInRow' => $failedInRow,
      'problem' => '',
    ];
    $stop = microtime(true) + $seconds;
    foreach (self::library($pdo, $after) as $id => $path) {
      if (microtime(true) >= $stop) {
        $result['after'] = $after;
        return $result;
      }
      $after = $id;
      if ($path === null) {
        $result['unsupported']++;
        continue;
      }
      if (
        self::active($pdo, $path) !== null ||
        voncms_is_registered_generated_media_variant($path, $uploadsDir)
      ) {
        continue;
      }
      try {
        $sent = self::send(
          $pdo,
          $id,
          $path,
          $uploadsDir,
          microtime(true) + 40,
          $driverFactory,
          $deliveryVerifier,
        );
        if (!$sent) {
          $result['problem'] = 'off';
          return $result;
        }
        $result['sent']++;
        $result['failedInRow'] = 0;
      } catch (InvalidArgumentException $error) {
        $result['unsupported']++;
      } catch (VonCmsMediaStorageException $error) {
        $result['failed']++;
        if (in_array($error->reason, ['credentials', 'bucket'], true)) {
          // Every following image would fail for the same reason.
          $result['problem'] = $error->reason;
          return $result;
        }
        if (++$result['failedInRow'] >= 3) {
          $result['problem'] = $error->reason;
          $result['after'] = $after;
          return $result;
        }
      } catch (Throwable $error) {
        if ($error->getCode() === 404) {
          $result['missing']++;
          continue;
        }
        if ($error->getCode() === 409) {
          $result['problem'] = 'busy';
          return $result;
        }
        error_log('VonCMS media storage: an image was not sent: ' . $error->getMessage());
        $result['failed']++;
      }
    }
    return $result;
  }

  /** @return array{library: int, sent: int, waiting: int, unsupported: int} */
  public static function counts(PDO $pdo, string $uploadsDir): array
  {
    $counts = ['library' => 0, 'sent' => 0, 'waiting' => 0, 'unsupported' => 0];
    if (!self::registryAvailable($pdo)) {
      return $counts;
    }
    $active = $pdo->query(
      "SELECT logical_path FROM media_offload_objects WHERE state='active' AND width=0",
    );
    $sent = $active === false ? [] : array_flip($active->fetchAll(PDO::FETCH_COLUMN));
    foreach (self::library($pdo, 0) as $path) {
      if ($path !== null && voncms_is_registered_generated_media_variant($path, $uploadsDir)) {
        continue;
      }
      $counts['library']++;
      if ($path === null) {
        $counts['unsupported']++;
      } elseif (isset($sent[$path])) {
        $counts['sent']++;
      } else {
        $counts['waiting']++;
      }
    }
    return $counts;
  }

  /** @return Generator<int, string|null> Media id to upload path, or null when it stays local. */
  private static function library(PDO $pdo, int $after): Generator
  {
    do {
      $statement = $pdo->prepare('SELECT id,filepath FROM media WHERE id>? ORDER BY id LIMIT 500');
      $statement->execute([$after]);
      $rows = DataBoundary::rows($statement->fetchAll(PDO::FETCH_ASSOC));
      foreach ($rows as $row) {
        $after = (int) $row['id'];
        $file = (string) $row['filepath'];
        $path = str_starts_with($file, 'uploads/') ? substr($file, 8) : '';
        yield $after => self::isManagedPath($path) ? $path : null;
      }
    } while (count($rows) === 500);
  }

  /**
   * Ask remote storage whether confirmed images are still there. Only a clear "not found" counts
   * as missing. With $repair, a missing image is sent again to the same address.
   *
   * @param null|Closure(): ?VonCmsMediaObjectStorage $driverFactory
   * @return array{after: string|null, present: int, missing: int, repaired: int, unknown: int}
   */
  public static function checkBatch(
    PDO $pdo,
    string $uploadsDir,
    string $after,
    bool $repair,
    float $seconds = 15.0,
    ?Closure $driverFactory = null,
  ): array {
    $result = ['after' => null, 'present' => 0, 'missing' => 0, 'repaired' => 0, 'unknown' => 0];
    $config = VonCmsMediaOffloadConfig::read($pdo);
    $driver =
      $driverFactory !== null ? $driverFactory() : VonCmsMediaOffloadConfig::driver($pdo, false);
    if ($config === null || $driver === null) {
      throw new RuntimeException('Confirm the storage settings first.', 409);
    }
    $stop = microtime(true) + $seconds;
    $driver->setDeadline($stop + 25);
    $statement = $pdo->prepare(
      "SELECT * FROM media_offload_objects
       WHERE state='active' AND storage_id=? AND logical_path>? ORDER BY logical_path LIMIT 100",
    );
    $statement->execute([VonCmsMediaOffloadConfig::storageId($config), $after]);
    $rows = DataBoundary::rows($statement->fetchAll(PDO::FETCH_ASSOC));
    $unknownInRow = 0;
    foreach ($rows as $index => $row) {
      if (microtime(true) >= $stop) {
        $result['after'] = $after;
        return $result;
      }
      $after = (string) $row['logical_path'];
      try {
        $object = self::object($row);
        if ($driver->verify($object)) {
          $result['present']++;
        } elseif ($repair && self::sendAgain($pdo, $object, $after, $uploadsDir, $driver)) {
          $result['repaired']++;
        } else {
          $result['missing']++;
        }
        $unknownInRow = 0;
      } catch (Throwable $error) {
        $result['unknown']++;
        if (++$unknownInRow === 5) {
          return $result;
        }
      }
    }
    $result['after'] = count($rows) === 100 ? $after : null;
    return $result;
  }

  /** The image can be deleted while it is being checked, so its record is read again first. */
  private static function sendAgain(
    PDO $pdo,
    VonCmsMediaObject $object,
    string $path,
    string $uploadsDir,
    VonCmsMediaObjectStorage $driver,
  ): bool {
    if (!is_file($uploadsDir . $path)) {
      return false;
    }
    return VonCmsMediaOffloadConfig::withOperationLock($pdo, static function () use (
      $pdo,
      $object,
      $path,
      $uploadsDir,
      $driver,
    ): bool {
      $statement = $pdo->prepare(
        "SELECT 1 FROM media_offload_objects WHERE state='active' AND logical_path=? AND object_key=?",
      );
      $statement->execute([$path, $object->key]);
      if ($statement->fetchColumn() === false) {
        return false;
      }
      $driver->upload($object, $uploadsDir . $path);
      return true;
    });
  }

  /**
   * A restored database can give the same upload another media id. Records follow the upload
   * path; records without a library entry keep their remote images and have no owner.
   */
  public static function relink(PDO $pdo): void
  {
    if (!VonCmsMediaOffloadConfig::tableExists($pdo, 'media_offload_objects')) {
      return;
    }
    $sources = $pdo->query('SELECT DISTINCT source_path FROM media_offload_objects');
    if ($sources === false) {
      throw new RuntimeException('Remote media records unavailable.');
    }
    $update = $pdo->prepare('UPDATE media_offload_objects SET media_id=? WHERE source_path=?');
    foreach (array_chunk($sources->fetchAll(PDO::FETCH_COLUMN), 200) as $chunk) {
      $statement = $pdo->prepare(
        'SELECT filepath,id FROM media WHERE filepath IN (' .
          implode(',', array_fill(0, count($chunk), '?')) .
          ') ORDER BY id DESC',
      );
      $statement->execute(array_map(static fn($path): string => 'uploads/' . $path, $chunk));
      $owners = $statement->fetchAll(PDO::FETCH_KEY_PAIR);
      foreach ($chunk as $path) {
        $update->execute([$owners['uploads/' . $path] ?? null, $path]);
      }
    }
  }
}
