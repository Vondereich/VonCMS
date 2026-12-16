<?php

require_once __DIR__ . '/../security.php';
require_once __DIR__ . '/../core/RelatedPostIndex.php';
require_once __DIR__ . '/../media_variants.php';

sendApiHeaders('GET, OPTIONS');
if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
  exit();
}
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
  ResponseHelper::sendError('Method not allowed', 405);
}
header('Cache-Control: no-store');
if (session_status() === PHP_SESSION_ACTIVE) {
  session_write_close();
}

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT, [
  'options' => ['min_range' => 1, 'max_range' => 2147483647],
]);
$limit = filter_input(INPUT_GET, 'limit', FILTER_VALIDATE_INT) ?: 6;
$posts = [];
if ($id && RelatedPostIndex::isConfigured() && is_file(__DIR__ . '/../von_config.php')) {
  try {
    require_once __DIR__ . '/../von_config.php';
    $db = $GLOBALS['pdo'] ?? null;
    if ($db instanceof PDO) {
      voncms_apply_site_timezone($db);
      $now = new DateTimeImmutable();
      $posts = RelatedPostIndex::candidates(
        $db,
        $id,
        $limit,
        $now->format('Y-m-d H:i:s'),
        $now->modify('-31 days')->format('Y-m-d H:i:s'),
      );
      foreach ($posts as &$post) {
        $image = (string) $post['image_url'];
        $post['image'] = ResponseHelper::scrubUrl($image);
        $post['imageSrcSet'] = voncms_build_responsive_image_data($image, __DIR__ . '/../uploads/')[
          'srcSet'
        ];
        $post['excerpt'] = strip_tags((string) $post['excerpt']);
        unset($post['match_count'], $post['image_url']);
      }
      unset($post);
    }
  } catch (Throwable $error) {
    $posts = [];
    error_log('Related Posts archive unavailable: ' . $error->getMessage());
  }
}
echo json_encode(['posts' => $posts], JSON_INVALID_UTF8_SUBSTITUTE);
