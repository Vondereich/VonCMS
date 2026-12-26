<?php

if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}

require_once __DIR__ . '/../api/publication_time_helper.php';
require_once __DIR__ . '/DataBoundary.php';

/** @phpstan-import-type SqlRow from DataBoundary */
final class RelatedPostIndex
{
  private const STATE_SUFFIX = '.related-posts';
  private const TABLE = 'related_post_keywords';

  /** @return list<string> */
  private static function terms(string $csv): array
  {
    $terms = array_map(self::normalize(...), explode(',', $csv));
    return array_values(
      array_unique(array_filter($terms, static fn(string $term): bool => $term !== '')),
    );
  }

  private static function normalize(string $value): string
  {
    return mb_strtolower(trim(preg_replace('/[\s\x{FEFF}]+/u', ' ', $value) ?? ''), 'UTF-8');
  }

  private static function supported(PDO $pdo): bool
  {
    return $pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
  }

  public static function isConfigured(): bool
  {
    return is_file(voncms_publication_capability_path() . self::STATE_SUFFIX . '.state');
  }

  /**
   * @param int<0, 7> $mode
   * @return resource|null
   */
  private static function lock(string $name, int $mode, bool $create = false)
  {
    $path = voncms_publication_capability_path() . self::STATE_SUFFIX . $name;
    if (!$create && !is_file($path)) {
      return null;
    }
    $file = @fopen($path, $create ? 'c+b' : 'r+b');
    if ($file === false) {
      return null;
    }
    if (!flock($file, $mode)) {
      fclose($file);
      return null;
    }
    return $file;
  }

  /** @param resource $file */
  private static function store($file, string $value): void
  {
    if (
      !rewind($file) ||
      !ftruncate($file, 0) ||
      fwrite($file, $value) !== strlen($value) ||
      !fflush($file)
    ) {
      throw new RuntimeException('Related Posts index state could not be written.');
    }
  }

  private static function generation(bool $invalidate = false): string
  {
    // This lock covers one small file read or write. No database calls occur while it is held.
    $file = self::lock('.generation', $invalidate ? LOCK_EX : LOCK_SH, $invalidate);
    if ($file === null) {
      return '';
    }
    try {
      if ($invalidate) {
        self::store($file, bin2hex(random_bytes(16)));
      }
      rewind($file);
      return (string) stream_get_contents($file, 32);
    } finally {
      fclose($file);
    }
  }

  /** @param resource $file
   *  @return array{generation: string, cursor: int, ready: bool}
   */
  private static function state($file): array
  {
    rewind($file);
    $data = json_decode((string) stream_get_contents($file, 2048), true);
    if (!is_array($data)) {
      $data = [];
    }
    return [
      'generation' => is_string($data['generation'] ?? null) ? $data['generation'] : '',
      'cursor' => is_int($data['cursor'] ?? null) ? max(0, $data['cursor']) : 0,
      'ready' => ($data['ready'] ?? false) === true,
    ];
  }

  private static function invalidate(): void
  {
    try {
      self::generation(true);
    } catch (Throwable $error) {
      error_log('Related Posts index state could not be invalidated: ' . $error->getMessage());
    }
  }

  /**
   * Keep archive reads disabled through SQL restore, including failed imports.
   * @return resource|null
   */
  public static function beforeRestore(PDO $pdo)
  {
    if (!self::supported($pdo)) {
      return null;
    }
    $guard = self::lock('.restore', LOCK_SH, true);
    self::invalidate();
    return $guard;
  }

  /** @param resource|null $guard */
  public static function afterRestore($guard): void
  {
    if (is_resource($guard)) {
      self::invalidate();
      fclose($guard);
    }
  }

  private static function restoring(bool $create = true): bool
  {
    $guard = self::lock('.restore', LOCK_EX | LOCK_NB, $create);
    if ($guard === null) {
      return true;
    }
    fclose($guard);
    return false;
  }

  /** @param list<string> $terms */
  private static function replace(PDO $pdo, int $postId, array $terms): void
  {
    $pdo->beginTransaction();
    try {
      $pdo->prepare('DELETE FROM related_post_keywords WHERE post_id = ?')->execute([$postId]);
      if ($terms !== []) {
        $slots = implode(',', array_fill(0, count($terms), '(?, ?)'));
        $values = [];
        foreach ($terms as $term) {
          $values[] = $postId;
          $values[] = $term;
        }
        $pdo
          ->prepare("INSERT INTO related_post_keywords (post_id, keyword) VALUES {$slots}")
          ->execute($values);
      }
      $pdo->commit();
    } catch (Throwable $error) {
      if ($pdo->inTransaction()) {
        $pdo->rollBack();
      }
      throw $error;
    }
  }

  private static function refreshPost(PDO $pdo, int $postId, int $waitSeconds): bool
  {
    // Only workers for this post contend. Read the source after acquiring its lock
    // so a repair or a delayed request cannot overwrite a newer edit.
    $lockName = hash('sha256', __DIR__ . ':' . $postId);
    $acquire = $pdo->prepare('SELECT GET_LOCK(?, ?)');
    $acquire->execute([$lockName, $waitSeconds]);
    if ((int) DataBoundary::scalar($acquire->fetchColumn()) !== 1) {
      return false;
    }
    try {
      $stmt = $pdo->prepare('SELECT keywords FROM posts WHERE id = ?');
      $stmt->execute([$postId]);
      $keywords = DataBoundary::scalar($stmt->fetchColumn());
      self::replace($pdo, $postId, self::terms((string) $keywords));
      return true;
    } finally {
      $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([$lockName]);
    }
  }

  /** @return array{int, int} */
  private static function limitWait(PDO $pdo): array
  {
    $row = DataBoundary::row(
      DataBoundary::statement(
        $pdo->query(
          'SELECT @@SESSION.innodb_lock_wait_timeout AS row_wait, @@SESSION.lock_wait_timeout AS metadata_wait',
        ),
      )->fetch(PDO::FETCH_ASSOC),
    );
    $pdo->exec('SET SESSION innodb_lock_wait_timeout = 1, SESSION lock_wait_timeout = 2');
    return [max(1, (int) ($row['row_wait'] ?? 1)), max(1, (int) ($row['metadata_wait'] ?? 2))];
  }

  /** @param array{int, int} $timeouts */
  private static function restoreWait(PDO $pdo, array $timeouts): void
  {
    [$rowWait, $metadataWait] = $timeouts;
    $pdo->exec(
      "SET SESSION innodb_lock_wait_timeout = {$rowWait}, SESSION lock_wait_timeout = {$metadataWait}",
    );
  }

  public static function syncAfterResponse(PDO $pdo, int $postId): void
  {
    register_shutdown_function(static function () use ($pdo, $postId): void {
      try {
        if (!self::supported($pdo) || !self::isConfigured() || self::generation() === '') {
          return;
        }
        $timeouts = self::limitWait($pdo);
        try {
          if (!self::refreshPost($pdo, $postId, 1)) {
            throw new RuntimeException('Another worker still owns this post index.');
          }
        } finally {
          self::restoreWait($pdo, $timeouts);
        }
      } catch (Throwable $error) {
        self::invalidate();
        error_log('Related Posts indexing deferred: ' . $error->getMessage());
      }
    });
  }

  private static function tableExists(PDO $pdo): bool
  {
    return DataBoundary::statement(
      $pdo->query(
        "SELECT 1 FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'related_post_keywords'",
      ),
    )->fetchColumn() !== false;
  }

  /** Read-only readiness for the owner database status. Unsupported drivers need no archive index. */
  public static function isReady(PDO $pdo): bool
  {
    if (!self::supported($pdo)) {
      return true;
    }
    $file = self::lock('.state', LOCK_SH | LOCK_NB);
    if ($file === null) {
      return false;
    }
    try {
      $state = self::state($file);
    } finally {
      fclose($file);
    }
    $generation = self::generation();
    if (!$state['ready'] || $generation === '' || $state['generation'] !== $generation) {
      return false;
    }
    // A status check must never create the restore lock file or initialize schema.
    if (
      is_file(voncms_publication_capability_path() . self::STATE_SUFFIX . '.restore') &&
      self::restoring(false)
    ) {
      return false;
    }
    return self::tableExists($pdo) && self::generation() === $generation;
  }

  /** Returns whether the optional index is ready after this repair step. */
  public static function repair(PDO $pdo): bool
  {
    if (!self::supported($pdo)) {
      return true;
    }
    $file = self::lock('.state', LOCK_EX | LOCK_NB, true);
    if ($file === null) {
      return false;
    }
    $timeouts = null;
    try {
      if (self::restoring()) {
        return false;
      }
      $generation = self::generation() ?: self::generation(true);
      if ($generation === '') {
        return false;
      }
      $timeouts = self::limitWait($pdo);
      if (!self::tableExists($pdo)) {
        $generation = self::generation(true);
        if ($generation === '') {
          return false;
        }
      }
      $pdo->exec(
        'CREATE TABLE IF NOT EXISTS related_post_keywords (
          post_id INT NOT NULL,
          keyword VARBINARY(1020) NOT NULL,
          PRIMARY KEY (post_id, keyword),
          KEY idx_related_keyword (keyword, post_id)
        ) ENGINE=InnoDB ROW_FORMAT=DYNAMIC',
      );
      $state = self::state($file);
      $cursor = $state['generation'] === $generation && !$state['ready'] ? $state['cursor'] : 0;
      $deadline = microtime(true) + 2;
      $batch = $pdo->prepare('SELECT id FROM posts WHERE id > ? ORDER BY id LIMIT 100');
      do {
        $batch->execute([$cursor]);
        $ids = DataBoundary::column($batch->fetchAll(PDO::FETCH_COLUMN));
        $ready = count($ids) < 100;
        $paused = false;
        foreach ($ids as $id) {
          if (microtime(true) >= $deadline || !self::refreshPost($pdo, (int) $id, 0)) {
            $ready = false;
            $paused = true;
            break;
          }
          $cursor = (int) $id;
        }
        if (self::generation() !== $generation || self::restoring()) {
          return false;
        }
        self::store(
          $file,
          json_encode(
            ['generation' => $generation, 'cursor' => $cursor, 'ready' => $ready],
            JSON_THROW_ON_ERROR,
          ),
        );
      } while (!$ready && !$paused && microtime(true) < $deadline);
      return $ready;
    } catch (Throwable $error) {
      self::invalidate();
      error_log('Related Posts index repair deferred: ' . $error->getMessage());
      return false;
    } finally {
      fclose($file);
      if ($timeouts !== null) {
        try {
          self::restoreWait($pdo, $timeouts);
        } catch (Throwable $error) {
          error_log(
            'Related Posts could not restore the database timeouts: ' . $error->getMessage(),
          );
        }
      }
    }
  }

  /** @return list<SqlRow> */
  public static function candidates(
    PDO $pdo,
    int $postId,
    int $limit,
    string $now,
    string $cutoff,
  ): array {
    if (!self::supported($pdo)) {
      return [];
    }
    $file = self::lock('.state', LOCK_SH | LOCK_NB);
    if ($file === null) {
      return [];
    }
    $state = self::state($file);
    fclose($file);
    $generation = self::generation();
    if (
      !$state['ready'] ||
      $generation === '' ||
      $state['generation'] !== $generation ||
      self::restoring()
    ) {
      return [];
    }
    try {
      $rows = self::queryCandidates($pdo, $postId, $limit, $now, $cutoff);
    } catch (PDOException $error) {
      if (($error->errorInfo[0] ?? null) === '42S02') {
        self::invalidate();
      }
      throw $error;
    }
    return self::generation() === $generation && !self::restoring() ? $rows : [];
  }

  /** @return list<SqlRow> */
  private static function queryCandidates(
    PDO $pdo,
    int $postId,
    int $limit,
    string $now,
    string $cutoff,
  ): array {
    $public =
      "(p.status = 'published' OR p.status IS NULL) AND (p.scheduled_at IS NULL OR p.scheduled_at <= ?)";
    $seed = $pdo->prepare(
      "SELECT p.category, p.keywords FROM posts p WHERE p.id = ? AND {$public}",
    );
    $seed->execute([$postId, $now]);
    $current = DataBoundary::row($seed->fetch(PDO::FETCH_ASSOC));
    $terms = self::terms((string) ($current['keywords'] ?? ''));
    $category = (string) ($current['category'] ?? '');
    $normalizedCategory = self::normalize($category);
    if ($terms === [] || $normalizedCategory === '') {
      return [];
    }
    $keywords = implode(',', array_fill(0, count($terms), '?'));
    $date = voncms_publication_expression_sql($pdo, 'posts', 'p');
    $published = voncms_publication_column_sql($pdo, 'posts', 'p');
    $limit = in_array($limit, [3, 4, 6, 8], true) ? $limit : 6;
    $statement = $pdo->prepare(
      "SELECT p.id, p.title, p.slug, p.category, p.keywords, p.image_url, p.status,
         p.created_at, p.updated_at, p.scheduled_at, {$published},
         COALESCE(NULLIF(p.excerpt, ''), SUBSTRING(p.content, 1, 200)) AS excerpt,
         hits.match_count
       FROM (
         SELECT p.id, COUNT(*) AS match_count, {$date} AS effective_date
         FROM related_post_keywords k JOIN posts p ON p.id = k.post_id
         WHERE {$public} AND p.category = ?
           AND CAST(LOWER(TRIM(p.category)) AS BINARY) = CAST(LOWER(TRIM(?)) AS BINARY)
           AND p.id <> ? AND {$date} < ?
           AND k.keyword IN ({$keywords})
         GROUP BY p.id, effective_date
         ORDER BY match_count DESC, effective_date DESC, p.id DESC LIMIT {$limit}
       ) hits JOIN posts p ON p.id = hits.id
       ORDER BY hits.match_count DESC, hits.effective_date DESC, hits.id DESC",
    );
    $statement->execute([$now, $category, $category, $postId, $cutoff, ...$terms]);
    $rows = DataBoundary::rows($statement->fetchAll(PDO::FETCH_ASSOC));
    foreach ($rows as $row) {
      $score = count(array_intersect($terms, self::terms((string) $row['keywords'])));
      if ($score !== (int) $row['match_count']) {
        self::invalidate();
        return [];
      }
    }
    return array_values(
      array_filter(
        $rows,
        static fn(array $row): bool => self::normalize((string) $row['category']) ===
          $normalizedCategory,
      ),
    );
  }

  public static function isDerivedTable(string $table): bool
  {
    return $table === self::TABLE;
  }
}
