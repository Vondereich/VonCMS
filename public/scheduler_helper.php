<?php
/**
 * VonCMS - Scheduler Helper
 * Centralized scheduled-post publishing and periodic maintenance helpers.
 */

$schedulerHelperPath = realpath(__FILE__);
$requestedScriptPath = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($schedulerHelperPath !== false && $requestedScriptPath === $schedulerHelperPath) {
  http_response_code(403);
  exit('Forbidden');
}
unset($schedulerHelperPath, $requestedScriptPath);

require_once __DIR__ . '/api/public_cache_helper.php';
require_once __DIR__ . '/api/publication_time_helper.php';

/**
 * Submit newly live articles after the visitor's response. IndexNow is optional and never stops
 * publishing. PHP-FPM and LiteSpeed close the response first; elsewhere it stays open up to 3 seconds.
 * @param list<int> $postIds
 */
function voncms_submit_published_posts(PDO $pdo, array $postIds): void
{
  register_shutdown_function(static function () use ($pdo, $postIds): void {
    try {
      if (!class_exists('IndexNow', false)) {
        $indexNowFile = __DIR__ . '/api/system/IndexNow.php';
        if (!is_file($indexNowFile)) {
          return;
        }
        require_once $indexNowFile;
      }
      $indexNow = new IndexNow($pdo);
      if (!$indexNow->isEnabled()) {
        return;
      }
      // Send the page and release the session before the outside request.
      if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
      }
      if (function_exists('fastcgi_finish_request')) {
        fastcgi_finish_request();
      } elseif (function_exists('litespeed_finish_request')) {
        litespeed_finish_request();
      } else {
        while (ob_get_level() > 0 && ob_end_flush());
        flush();
      }
      // A post may have been deleted or unpublished since; that must not cost the others theirs.
      $isLive = $pdo->prepare("SELECT 1 FROM posts WHERE id = ? AND status = 'published'");
      $urls = [];
      foreach ($postIds as $postId) {
        $isLive->execute([$postId]);
        if ($isLive->fetchColumn() !== false) {
          $urls[] = $indexNow->buildPostUrlForPost($postId);
        }
      }
      $indexNow->pingBatch($urls);
    } catch (Throwable $error) {
      error_log('VonCMS IndexNow after scheduled publishing failed: ' . $error->getMessage());
    }
  });
}

function voncms_publish_scheduled_posts(PDO $pdo): int
{
  $now = date('Y-m-d H:i:s');
  $due = $pdo->prepare(
    "SELECT id FROM posts WHERE status = 'scheduled' AND scheduled_at IS NOT NULL AND scheduled_at <= ? ORDER BY scheduled_at, id",
  );
  $due->execute([$now]);
  $dueIds = array_map('intval', $due->fetchAll(PDO::FETCH_COLUMN));
  if ($dueIds === []) {
    return 0;
  }
  $publicationAssignment = voncms_has_publication_column($pdo, 'posts')
    ? 'published_at = COALESCE(published_at, scheduled_at), '
    : '';
  $stmt = $pdo->prepare(
    "UPDATE posts SET status = 'published', {$publicationAssignment}updated_at = scheduled_at WHERE id = ? AND status = 'scheduled' AND scheduled_at IS NOT NULL AND scheduled_at <= ?",
  );
  // Cron and visitor traffic can overlap. Publishing one ID at a time shows which posts are ours.
  $publishedIds = [];
  $pdo->beginTransaction();
  try {
    foreach ($dueIds as $dueId) {
      $stmt->execute([$dueId, $now]);
      if ($stmt->rowCount() === 1) {
        $publishedIds[] = $dueId;
      }
    }
    $pdo->commit();
  } catch (Throwable $error) {
    if ($pdo->inTransaction()) {
      $pdo->rollBack();
    }
    throw $error;
  }
  if ($publishedIds !== []) {
    voncms_public_cache_clear();
    voncms_submit_published_posts($pdo, $publishedIds);
  }

  return count($publishedIds);
}

function voncms_purge_expired_security_logs(PDO $pdo, int $retentionDays = 30): int
{
  if ($retentionDays < 1) {
    return 0;
  }
  $retentionDays = min($retentionDays, 3650);

  $driver = (string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
  if ($driver === 'mysql') {
    // Keep TIMESTAMP comparisons in the database session timezone.
    $stmt = $pdo->prepare(
      sprintf(
        'DELETE FROM security_logs WHERE created_at < DATE_SUB(NOW(), INTERVAL %d DAY)',
        $retentionDays,
      ),
    );
    $stmt->execute();
  } else {
    // Portable path used by the SQLite runtime regression probe.
    $cutoffDate = new DateTimeImmutable('now');
    $cutoff = $cutoffDate->modify(sprintf('-%d days', $retentionDays))->format('Y-m-d H:i:s');
    $stmt = $pdo->prepare('DELETE FROM security_logs WHERE created_at < ?');
    $stmt->execute([$cutoff]);
  }

  return (int) $stmt->rowCount();
}

function voncms_run_security_retention_if_due(
  mixed $pdo,
  string $lockFile,
  int $intervalSeconds = 86400,
  int $retentionDays = 30,
): int {
  if (!($pdo instanceof PDO) || $intervalSeconds < 1 || $retentionDays < 1) {
    return 0;
  }

  clearstatcache(true, $lockFile);
  if (file_exists($lockFile) && time() - filemtime($lockFile) <= $intervalSeconds) {
    return 0;
  }

  $lockCreated = false;
  $fp = @fopen($lockFile, 'x+');
  if ($fp !== false) {
    $lockCreated = true;
  } else {
    $fp = @fopen($lockFile, 'c+');
  }
  if (!$fp) {
    return 0;
  }

  try {
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
      return 0;
    }

    if (!$lockCreated) {
      clearstatcache(true, $lockFile);
      if (file_exists($lockFile) && time() - filemtime($lockFile) <= $intervalSeconds) {
        return 0;
      }
    }

    try {
      $purgedCount = voncms_purge_expired_security_logs($pdo, $retentionDays);
      touch($lockFile);
      return $purgedCount;
    } catch (Throwable $e) {
      // Keep the marker stale so a transient database failure can retry on later traffic.
      @touch($lockFile, time() - $intervalSeconds - 1);
      error_log('VonCMS security retention failed: ' . $e->getMessage());
      return 0;
    }
  } finally {
    flock($fp, LOCK_UN);
    fclose($fp);
  }
}

/**
 * @param PDO $pdo
 * @param string $lockFile
 * @param int $intervalSeconds
 * @return int
 */
function voncms_run_scheduler_if_due($pdo, string $lockFile, int $intervalSeconds = 60): int
{
  if (!($pdo instanceof PDO) || $intervalSeconds < 1) {
    return 0;
  }

  clearstatcache(true, $lockFile);
  if (file_exists($lockFile) && time() - filemtime($lockFile) <= $intervalSeconds) {
    return 0;
  }

  $lockCreated = false;
  $fp = @fopen($lockFile, 'x+');
  if ($fp !== false) {
    $lockCreated = true;
  } else {
    $fp = @fopen($lockFile, 'c+');
  }
  if (!$fp) {
    return 0;
  }

  try {
    if (!flock($fp, LOCK_EX | LOCK_NB)) {
      return 0;
    }

    if (!$lockCreated) {
      clearstatcache(true, $lockFile);
      if (file_exists($lockFile) && time() - filemtime($lockFile) <= $intervalSeconds) {
        return 0;
      }
    }

    try {
      $publishedCount = voncms_publish_scheduled_posts($pdo);
      touch($lockFile);
      voncms_run_security_retention_if_due($pdo, $lockFile . '.security-retention');
      return $publishedCount;
    } catch (Throwable $e) {
      // Publishing is traffic-driven maintenance; a database error must not break the public page.
      @touch($lockFile, time() - $intervalSeconds - 1);
      error_log('VonCMS scheduled publishing failed: ' . $e->getMessage());
      return 0;
    }
  } finally {
    flock($fp, LOCK_UN);
    fclose($fp);
  }
}
