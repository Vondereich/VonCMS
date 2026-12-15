<?php

if (
  is_string($_SERVER['SCRIPT_FILENAME'] ?? null) &&
  realpath($_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__)
) {
  http_response_code(403);
  exit('Forbidden');
}

function voncms_is_reserved_username(string $username): bool
{
  return in_array(
    strtolower(trim($username)),
    ['admin', 'administrator', 'root', 'moderator', 'system', 'voncms'],
    true,
  );
}
