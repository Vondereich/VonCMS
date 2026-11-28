<?php

if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}

/** Optimistic edit version, not an authentication or authorization token. */
final class ContentRevision
{
  /** @param array<string, mixed> $row Raw persisted fields, before API presentation changes. */
  public static function forRow(string $type, array $row): string
  {
    if (!in_array($type, ['post', 'page'], true)) {
      throw new InvalidArgumentException('Invalid content revision type');
    }
    $fields = [
      'id',
      'author_id',
      'title',
      'slug',
      'content',
      'excerpt',
      'status',
      'keywords',
      'meta_description',
      'created_at',
      'updated_at',
      'published_at',
    ];
    if ($type === 'post') {
      $fields = [...$fields, 'image_url', 'category', 'scheduled_at'];
    }
    $hash = hash_init('sha256');
    hash_update($hash, 'voncms-content-r1:' . $type . ':');
    foreach ($fields as $field) {
      $value = $row[$field] ?? null;
      if ($value !== null && !is_scalar($value)) {
        throw new UnexpectedValueException('Invalid persisted content field');
      }
      // Length prefixes avoid separator ambiguity; PDO integer/string IDs agree.
      hash_update($hash, $value === null ? 'N;' : strlen((string) $value) . ':' . (string) $value);
    }
    return 'r1:' . hash_final($hash);
  }

  public static function isValid(mixed $value): bool
  {
    return is_string($value) && preg_match('/\Ar1:[a-f0-9]{64}\z/', $value) === 1;
  }
}
