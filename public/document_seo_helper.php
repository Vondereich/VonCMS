<?php
/**
 * VonCMS - Public Document SEO Helpers
 * Pure builders for the metadata and first-render data printed by index.php.
 * Route matching, redirects and 404/503 decisions stay in index.php.
 */

$documentSeoHelperPath = realpath(__FILE__);
$requestedScriptPath = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($documentSeoHelperPath !== false && $requestedScriptPath === $documentSeoHelperPath) {
  http_response_code(403);
  exit('Forbidden');
}
unset($documentSeoHelperPath, $requestedScriptPath);

require_once __DIR__ . '/media_variants.php';
require_once __DIR__ . '/content_metrics_helper.php';
require_once __DIR__ . '/seo_route_helper.php';
require_once __DIR__ . '/seo_schema_helper.php';

if (!function_exists('voncms_build_content_document_seo')) {
  /**
   * Title, description and image shared by every article and page route.
   *
   * @param array<string, mixed> $post Author-normalized content row.
   * @return array{seoTitle: string, seoDescription: string, seoImage: mixed}
   */
  function voncms_build_content_document_seo(
    array $post,
    string $seoTitle,
    string $seoDescription,
  ): array {
    $cleanTitle = html_entity_decode($post['title'], ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $cleanDescription = voncms_clean_seo_description(voncms_pick_seo_description($post));

    return [
      'seoTitle' => $cleanTitle . ' | ' . $seoTitle,
      'seoDescription' => $cleanDescription !== '' ? $cleanDescription : $seoDescription,
      'seoImage' => $post['image_url'] ?? '',
    ];
  }
}

if (!function_exists('voncms_build_profile_document_seo')) {
  /**
   * Profile metadata from public-safe fields only: username, display_name, avatar and bio.
   *
   * @param array<string, mixed> $profileUser
   * @return array{seoTitle: string, seoDescription: string, seoImage: string, seoUrl: string, schemaData: array<string, mixed>}
   */
  function voncms_build_profile_document_seo(
    array $profileUser,
    string $seoTitle,
    string $siteName,
    string $domainUrl,
  ): array {
    $displayName = trim((string) ($profileUser['display_name'] ?? ''));
    $name = html_entity_decode(
      $displayName !== '' ? $displayName : (string) ($profileUser['username'] ?? ''),
      ENT_QUOTES | ENT_HTML5,
      'UTF-8',
    );
    $description = voncms_clean_seo_description(trim((string) ($profileUser['bio'] ?? '')));
    if ($description === '') {
      $description = voncms_truncate_word_safe('Profile of ' . $name . ' on ' . $siteName, 160);
    }
    $avatar = ResponseHelper::scrubAvatarUrl((string) ($profileUser['avatar'] ?? ''));
    $avatar = voncms_normalize_public_media_url($avatar);
    $avatar = voncms_absolute_public_url($avatar, $domainUrl);
    $url = $domainUrl . '/profile/' . rawurlencode((string) $profileUser['username']);

    $person = [
      '@type' => 'Person',
      'name' => $name,
      'url' => $url,
    ];
    if ($description !== '') {
      $person['description'] = $description;
    }
    if (!empty($avatar)) {
      $person['image'] = $avatar;
    }

    return [
      'seoTitle' => $name . ' | ' . $seoTitle,
      'seoDescription' => $description,
      'seoImage' => $avatar,
      'seoUrl' => $url,
      'schemaData' => [
        '@context' => 'https://schema.org',
        '@type' => 'ProfilePage',
        'name' => $name . ' | ' . $siteName,
        'url' => $url,
        'description' => $description,
        'mainEntity' => $person,
      ],
    ];
  }
}

if (!function_exists('voncms_extract_verification_content')) {
  /** Accept a bare verification token, the DNS record text or the full pasted meta tag. */
  function voncms_extract_verification_content(string $value): string
  {
    $token = trim(
      preg_match('/content=["\']([^"\']+)["\']/', $value, $matches) ? $matches[1] : $value,
    );
    return preg_match('/^["\']?google-site-verification\s*=\s*([\w-]+)["\']?$/i', $token, $matches)
      ? $matches[1]
      : $token;
  }
}

if (!function_exists('voncms_normalize_adsense_publisher')) {
  /** Accept a publisher ID, its digits, the full pasted meta tag or a complete ads.txt line. */
  function voncms_normalize_adsense_publisher(string $value): string
  {
    $publisher = voncms_extract_verification_content($value);
    if (preg_match('/pub-\d+/i', $publisher, $matches)) {
      return 'ca-' . strtolower($matches[0]);
    }
    return preg_match('/^\d{16}$/', $publisher) ? 'ca-pub-' . $publisher : $publisher;
  }
}

if (!function_exists('voncms_build_initial_content_state')) {
  /**
   * First-render payload for a resolved article or page. Internal author IDs are removed.
   *
   * @param array<string, mixed> $post Author-normalized content row.
   * @return array<string, mixed>
   */
  function voncms_build_initial_content_state(
    string $path,
    array $post,
    string $contentType,
    string $uploadsDirectory,
  ): array {
    if ($contentType === 'page') {
      $pagePayload = [
        'id' => $post['id'] ?? 0,
        'title' => $post['title'] ?? '',
        'slug' => $post['slug'] ?? '',
        'content' => $post['content'] ?? '',
        'excerpt' => $post['excerpt'] ?? '',
        'meta_description' => $post['meta_description'] ?? '',
        'keywords' => $post['keywords'] ?? '',
        'author' => $post['author_name'] ?? ($post['author'] ?? ''),
        'author_data' => [
          'username' =>
            $post['author_username'] ?? ($post['author'] ?? ($post['author_name'] ?? '')),
          'display_name' => $post['author_display_name'] ?? '',
          'avatar' => ResponseHelper::scrubAvatarUrl($post['author_avatar'] ?? ''),
          'hasProfile' => $post['author_has_profile'],
        ],
        'author_id' => isset($post['author_id']) ? (string) $post['author_id'] : null,
        'created_at' => $post['created_at'] ?? '',
        'updated_at' => $post['updated_at'] ?? '',
        'published_at' => $post['published_at'] ?? null,
        'status' => $post['status'] ?? 'published',
      ];
      $pagePayload = voncms_with_content_image_sizes($pagePayload, $uploadsDirectory);
      return [
        'status' => 'loaded',
        'contentType' => 'page',
        'slug' => basename($path),
        'page' => ResponseHelper::shapeContentPayload($pagePayload, false),
        'post' => null,
      ];
    }

    $responsiveImage = voncms_build_responsive_image_data(
      $post['image_url'] ?? '',
      $uploadsDirectory,
    );
    $postPayload = [
      'id' => $post['id'] ?? 0,
      'title' => $post['title'] ?? '',
      'slug' => $post['slug'] ?? '',
      'content' => $post['content'] ?? '',
      'excerpt' => $post['excerpt'] ?? '',
      'readTime' => voncms_calculate_read_time((string) ($post['content'] ?? '')),
      'meta_description' => $post['meta_description'] ?? '',
      'image_url' => $post['image_url'] ?? '',
      'imageSrcSet' => $responsiveImage['srcSet'],
      'category' => $post['category'] ?? 'Uncategorized',
      'author' => $post['author_name'] ?? ($post['author'] ?? ''),
      'author_data' => [
        'username' => $post['author_username'] ?? ($post['author'] ?? ($post['author_name'] ?? '')),
        'display_name' => $post['author_display_name'] ?? '',
        'avatar' => ResponseHelper::scrubAvatarUrl($post['author_avatar'] ?? ''),
        'hasProfile' => $post['author_has_profile'],
      ],
      'author_id' => isset($post['author_id']) ? (string) $post['author_id'] : null,
      'created_at' => $post['created_at'] ?? '',
      'updated_at' => $post['updated_at'] ?? '',
      'scheduled_at' => $post['scheduled_at'] ?? null,
      'published_at' => $post['published_at'] ?? null,
      'keywords' => $post['keywords'] ?? '',
    ];
    $postPayload = voncms_with_content_image_sizes($postPayload, $uploadsDirectory);
    return [
      'status' => 'loaded',
      'contentType' => 'post',
      'slug' => basename($path),
      'post' => ResponseHelper::shapeContentPayload($postPayload, false),
      'page' => null,
    ];
  }
}
