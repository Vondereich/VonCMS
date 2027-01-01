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
require_once dirname(__DIR__, 2) . '/media_variants.php';

/**
 * Durable object registry. All parts are recorded before
 * network I/O; the complete set becomes visible in one DB transaction. The local upload
 * remains authoritative until activation. This registry never removes the local files.
 */
final class VonCmsMediaOffloadRegistry
{
  public function __construct(private readonly PDO $pdo)
  {
    if ($pdo->getAttribute(PDO::ATTR_ERRMODE) !== PDO::ERRMODE_EXCEPTION) {
      throw new InvalidArgumentException('Media offload requires transactional database errors.');
    }
  }

  /**
   * @param list<array{path: string, source: string, width: int, size: array{int, int}, object: VonCmsMediaObject}> $parts
   */
  public function prepare(
    int $mediaId,
    string $batchId,
    array $parts,
    VonCmsMediaObjectStorage $storage,
  ): void {
    if (
      $mediaId < 1 ||
      !preg_match('/^[a-f0-9]{32}$/D', $batchId) ||
      $parts === [] ||
      count($parts) > 32
    ) {
      throw new InvalidArgumentException('Invalid media offload set.');
    }
    $sources = [];
    $paths = [];
    $widths = [];
    $storageId = $parts[0]['object']->storageId;
    foreach ($parts as $part) {
      $object = $part['object'];
      $this->requireLogicalPath($part['path']);
      $this->requireLogicalPath($part['source']);
      // Validates the installation/bucket identity as well as the canonical object key.
      $storage->publicUrl($object);
      if (
        $part['width'] < 0 ||
        $part['width'] > 16384 ||
        ($part['width'] === 0) !== ($part['path'] === $part['source']) ||
        ($part['width'] > 0 &&
          $part['path'] !==
            voncms_build_responsive_variant_relative_path($part['source'], $part['width'])) ||
        isset($paths[$part['path']]) ||
        isset($widths[$part['source']][$part['width']]) ||
        $object->storageId !== $storageId ||
        explode('/', $object->key)[2] !== $batchId ||
        !str_ends_with($object->key, '/uploads/' . $part['path'])
      ) {
        throw new InvalidArgumentException('Invalid media offload part.');
      }
      $paths[$part['path']] = true;
      $widths[$part['source']][$part['width']] = true;
      if ($part['width'] === 0) {
        $sources[$part['path']] = true;
      }
    }
    foreach ($parts as $part) {
      if (!isset($sources[$part['source']])) {
        throw new InvalidArgumentException('An offload variant has no matching source.');
      }
    }

    $this->pdo->beginTransaction();
    try {
      $primary = $this->lockMediaPath($mediaId);
      if (array_keys($sources) !== [$primary]) {
        throw new RuntimeException('Offload parts do not belong to the media owner.');
      }
      $statement = $this->pdo->prepare(
        'SELECT batch_id FROM media_offload_objects WHERE batch_id = ?' . $this->lockSuffix(),
      );
      $statement->execute([$batchId]);
      if ($statement->fetchColumn() !== false) {
        throw new RuntimeException('Media offload set already exists.');
      }
      $statement->closeCursor();
      $insert = $this->pdo->prepare(
        'INSERT INTO media_offload_objects
          (batch_id, media_id, logical_path, source_path, width, image_width, image_height, storage_id, object_key,
           delivery_url, bytes, mime, sha256, write_id, part_count, state)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
      );
      foreach ($parts as $part) {
        $object = $part['object'];
        $insert->execute([
          $batchId,
          $mediaId,
          $part['path'],
          $part['source'],
          $part['width'],
          $part['size'][0],
          $part['size'][1],
          $object->storageId,
          $object->key,
          $storage->publicUrl($object),
          $object->bytes,
          $object->mime,
          $object->sha256,
          $object->writeId,
          count($parts),
          'pending',
        ]);
      }
      $this->pdo->commit();
    } catch (Throwable $error) {
      if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
      }
      throw $error;
    }
  }

  /**
   * Upload the exact prepared object. If the remote write succeeded but this DB update fails,
   * the durable pending record remains available for an idempotent recovery.
   */
  public function uploadPart(
    string $batchId,
    string $path,
    string $localFile,
    VonCmsMediaObjectStorage $storage,
  ): void {
    $statement = $this->pdo->prepare(
      'SELECT storage_id, object_key, bytes, mime, sha256, write_id, state, delivery_url
       FROM media_offload_objects WHERE batch_id = ? AND logical_path = ?',
    );
    $statement->execute([$batchId, $path]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    $statement->closeCursor();
    if (!is_array($row)) {
      throw new RuntimeException('Prepared media object is missing.');
    }
    if ($row['state'] === 'verified' || $row['state'] === 'active') {
      return;
    }
    if ($row['state'] !== 'pending') {
      throw new RuntimeException('Media object is not pending.');
    }
    $bytes = filter_var($row['bytes'] ?? null, FILTER_VALIDATE_INT);
    if (
      !is_string($row['storage_id'] ?? null) ||
      !is_string($row['object_key'] ?? null) ||
      !is_int($bytes) ||
      !is_string($row['mime'] ?? null) ||
      !is_string($row['sha256'] ?? null) ||
      !is_string($row['write_id'] ?? null)
    ) {
      throw new RuntimeException('Prepared media object metadata is invalid.');
    }
    $object = new VonCmsMediaObject(
      $row['storage_id'],
      $row['object_key'],
      $bytes,
      $row['mime'],
      $row['sha256'],
      $row['write_id'],
    );
    if ($storage->publicUrl($object) !== $row['delivery_url']) {
      throw new RuntimeException('Media delivery configuration changed during upload.');
    }
    $storage->upload($object, $localFile);
    $update = $this->pdo->prepare(
      "UPDATE media_offload_objects SET state = 'verified'
       WHERE batch_id = ? AND logical_path = ? AND write_id = ? AND state = 'pending'",
    );
    $update->execute([$batchId, $path, $object->writeId]);
    if ($update->rowCount() !== 1) {
      // A concurrent retry may already have verified this exact record.
      $statement->execute([$batchId, $path]);
      $current = $statement->fetch(PDO::FETCH_ASSOC);
      $statement->closeCursor();
      if (
        !is_array($current) ||
        $current['write_id'] !== $object->writeId ||
        !in_array($current['state'], ['verified', 'active'], true)
      ) {
        throw new RuntimeException('Media verification record changed.');
      }
    }
  }

  /**
   * The caller must also have verified the public delivery origin before activation.
   * No network work runs while the database transaction is held.
   */
  public function activate(string $batchId, int $mediaId): void
  {
    $this->pdo->beginTransaction();
    try {
      $primary = $this->lockMediaPath($mediaId);
      $statement = $this->pdo->prepare(
        'SELECT media_id, source_path, part_count, state FROM media_offload_objects
         WHERE batch_id = ?' . $this->lockSuffix(),
      );
      $statement->execute([$batchId]);
      $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
      $statement->closeCursor();
      if ($rows === []) {
        throw new RuntimeException('Media offload set is missing.');
      }
      $states = [];
      foreach ($rows as $row) {
        if (
          (int) $row['media_id'] !== $mediaId ||
          $row['source_path'] !== $primary ||
          (int) $row['part_count'] !== count($rows)
        ) {
          throw new RuntimeException('Media offload set is incomplete.');
        }
        $states[$row['state']] = true;
      }
      if (array_keys($states) === ['active']) {
        $this->pdo->commit();
        return;
      }
      if (array_keys($states) !== ['verified']) {
        throw new RuntimeException('Every object must be verified before activation.');
      }
      $update = $this->pdo->prepare(
        "UPDATE media_offload_objects SET state = 'active'
         WHERE batch_id = ? AND media_id = ? AND state = 'verified'",
      );
      $update->execute([$batchId, $mediaId]);
      if ($update->rowCount() !== count($rows)) {
        throw new RuntimeException('Media offload activation was incomplete.');
      }
      $this->pdo->commit();
    } catch (Throwable $error) {
      if ($this->pdo->inTransaction()) {
        $this->pdo->rollBack();
      }
      throw $error;
    }
  }

  private function requireLogicalPath(string $path): void
  {
    if (
      strlen($path) > 255 ||
      !preg_match('~^(?:[A-Za-z0-9_-]+/)*[A-Za-z0-9_-]+\.(?:jpg|jpeg|png|gif|webp|ico)$~D', $path)
    ) {
      throw new InvalidArgumentException('Invalid managed media path.');
    }
  }

  private function lockMediaPath(int $mediaId): string
  {
    $statement = $this->pdo->prepare(
      'SELECT filepath FROM media WHERE id = ?' . $this->lockSuffix(),
    );
    $statement->execute([$mediaId]);
    $filepath = $statement->fetchColumn();
    $statement->closeCursor();
    // Only the canonical path written by the new-upload controller is eligible.
    if (!is_string($filepath) || !str_starts_with($filepath, 'uploads/')) {
      throw new RuntimeException('Media owner is missing or uses a legacy path.');
    }
    $path = substr($filepath, 8);
    $this->requireLogicalPath($path);
    return $path;
  }

  private function lockSuffix(): string
  {
    return $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql' ? ' FOR UPDATE' : '';
  }
}
