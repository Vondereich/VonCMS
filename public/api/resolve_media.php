<?php

// Public, read-only fallback for canonical local upload URLs whose bytes were offloaded.
require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../core/media-storage/MediaOffloadService.php';
header('Cache-Control: no-store');
// Settings uses this to confirm that the web server passes missing uploads to VonCMS.
header('X-VonCMS-Media: lookup');
header('X-Content-Type-Options: nosniff');
if (!in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
  http_response_code(405);
  exit();
}
$path = $_GET['path'] ?? null;
if (
  !is_string($path) ||
  !VonCmsMediaOffloadService::isManagedPath($path) ||
  !is_file(__DIR__ . '/../von_config.php')
) {
  http_response_code(404);
  exit();
}
try {
  require_once __DIR__ . '/../von_config.php';
  $db = DataBoundary::database($GLOBALS['pdo'] ?? null);
  $record = VonCmsMediaOffloadService::active($db, $path);
  if ($record !== null) {
    header('Location: ' . $record['delivery_url'], true, 302);
    exit();
  }
} catch (Throwable $error) {
  http_response_code(503);
  exit();
}
http_response_code(404);
