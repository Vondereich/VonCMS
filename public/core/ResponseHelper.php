<?php

// Internal module only; even a server without rewrite rules must refuse direct requests.
if (
  !defined('VONCMS_CORE_LOADED') ||
  (is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
    realpath((string) $_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
) {
  http_response_code(403);
  echo 'Forbidden';
  exit();
}

/**
 * Helper class for standard JSON responses
 * @phpstan-import-type SqlRow from DataBoundary
 */
class ResponseHelper
{
  /**
   * Send Error Response (Secure)
   *
   * @param Throwable|string|scalar|null $e The throwable object or error message
   * @param int $statusCode HTTP Status code (default 500)
   * @return never
   */
  public static function sendError($e, $statusCode = 500): never
  {
    // Ensure headers are sent
    sendApiHeaders();

    // Clear any previous output buffering
    if (ob_get_length()) {
      ob_clean();
    }

    http_response_code($statusCode);

    if ($e instanceof Throwable) {
      $message = $e->getMessage();
    } elseif (is_scalar($e) || $e === null) {
      $message = (string) ($e ?? '');
    } else {
      $message = 'Unexpected error';
    }

    $message = trim($message);
    if ($message === '') {
      $message = 'Unexpected error';
    }

    $encodedMessage = json_encode($message, JSON_INVALID_UTF8_SUBSTITUTE);
    if (is_string($encodedMessage)) {
      $decodedMessage = json_decode($encodedMessage, true);
      if (is_string($decodedMessage)) {
        $message = $decodedMessage;
      }
    }

    if (strlen($message) > 2000) {
      $message = function_exists('mb_strcut')
        ? mb_strcut($message, 0, 2000, 'UTF-8')
        : substr($message, 0, 2000);
    }

    $isAdmin = SessionManager::isAdmin();
    $debugEnabled = defined('VONCMS_DEBUG') && constant('VONCMS_DEBUG') === true;

    // Log the full error internally
    error_log('VonCMS API Error: ' . $message);

    if ($isAdmin || ($statusCode >= 400 && $statusCode < 500)) {
      // Admins or validation errors (4xx) see the actual message
      echo json_encode(
        [
          'success' => false,
          'error' => $message,
          'debug_trace' =>
            $isAdmin && $debugEnabled && $e instanceof Throwable ? $e->getTraceAsString() : null,
        ],
        JSON_INVALID_UTF8_SUBSTITUTE,
      );
    } else {
      // Public users see generic message for 5xx to prevent info disclosure
      echo json_encode(
        [
          'success' => false,
          'error' => 'An internal server error occurred. Please contact support.',
          'code' => 'INTERNAL_ERROR',
        ],
        JSON_INVALID_UTF8_SUBSTITUTE,
      );
    }
    exit();
  }

  /**
   * Automatically upgrades http:// to https:// for internal assets
   * to prevent Mixed Content warnings.
   *
   * @param string|null $url The URL to scrub
   * @return string|null
   */
  public static function scrubUrl($url)
  {
    if (empty($url) || !is_string($url)) {
      return $url;
    }

    // Only upgrade if we are on HTTPS
    if (is_https() && strpos($url, 'http://') === 0) {
      return 'https://' . substr($url, 7);
    }

    return $url;
  }

  /**
   * Scrub user/avatar URLs more strictly than normal content assets.
   * External avatars must be HTTPS; relative local upload paths remain allowed.
   *
   * @param mixed $url Raw stored/request avatar values are checked before use.
   * @return string
   */
  public static function scrubAvatarUrl(mixed $url): string
  {
    if (empty($url) || !is_string($url)) {
      return '';
    }

    $url = trim($url);
    if ($url === '' || preg_match('/^(javascript|data):/i', $url)) {
      return '';
    }

    if (preg_match('/^https:\/\//i', $url)) {
      return self::scrubUrl($url) ?: '';
    }

    if (strpos($url, '/') === 0 && strpos($url, '//') !== 0) {
      return self::scrubUrl($url) ?: '';
    }

    if (preg_match('/^(?:\.\.\/)?(?:public\/)?uploads\//i', $url)) {
      return self::scrubUrl($url) ?: '';
    }

    return '';
  }

  /**
   * Keep a stored byline independent of whether its original account still exists.
   * @param SqlRow $row A content row with the optional users LEFT JOIN.
   * @return SqlRow
   */
  public static function normalizeContentAuthor(array $row): array
  {
    $text = static fn(mixed $value): string => is_scalar($value) ? trim((string) $value) : '';
    $username = $text($row['author_username'] ?? null);
    $hasProfile = $username !== '';
    $name = $hasProfile
      ? ($text($row['author_name'] ?? null) ?:
      $username)
      : $text($row['author'] ?? null);
    $row['author_name'] = $name !== '' ? $name : 'Former author';
    $row['author_username'] = $username;
    $row['author_display_name'] = $hasProfile ? $text($row['author_display_name'] ?? null) : '';
    $row['author_avatar'] = $hasProfile ? self::scrubAvatarUrl($row['author_avatar'] ?? '') : '';
    $row['author_has_profile'] = $hasProfile;
    return $row;
  }

  /**
   * Shape post/page payloads so public callers never receive internal author IDs.
   * The published status field is intentionally preserved because public themes use it.
   *
   * @param array<string, mixed> $payload
   * @param bool $isAdmin
   * @return array<string, mixed>
   */
  public static function shapeContentPayload($payload, $isAdmin)
  {
    if (!$isAdmin) {
      unset($payload['author_id']);
    }

    return $payload;
  }

  /**
   * Shape comment payloads consistently for public, staff, and primary-admin callers.
   *
   * @param array<string, mixed> $payload
   * @param bool $isStaff
   * @param bool $isPrimaryAdmin
   * @return array<string, mixed>
   */
  public static function shapeCommentPayload($payload, $isStaff, $isPrimaryAdmin)
  {
    // Persisted comments use one HTML-entity layer; API consumers render ordinary text.
    foreach (['username', 'content'] as $field) {
      if (isset($payload[$field]) && is_string($payload[$field])) {
        $payload[$field] = html_entity_decode($payload[$field], ENT_QUOTES | ENT_HTML5, 'UTF-8');
      }
    }
    if (!$isStaff) {
      unset($payload['dbId'], $payload['userId'], $payload['status'], $payload['emailHash']);
      return $payload;
    }

    if (!$isPrimaryAdmin) {
      $emailHash = $payload['emailHash'] ?? null;
      $hasEmailHash = is_scalar($emailHash) && trim((string) $emailHash) !== '';
      unset($payload['emailHash']);
      if ($hasEmailHash) {
        $payload['hasEmail'] = true;
      }
    }

    return $payload;
  }
}
