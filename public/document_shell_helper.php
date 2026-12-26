<?php
/**
 * VonCMS - Public Document Shell Helpers
 * Static HTML, critical styles and the reading view for visitors without JavaScript, printed by
 * index.php. Status codes, headers and exits stay there.
 */

$documentShellHelperPath = realpath(__FILE__);
$requestedScriptPath = realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? ''));
if ($documentShellHelperPath !== false && $requestedScriptPath === $documentShellHelperPath) {
  http_response_code(403);
  exit('Forbidden');
}
unset($documentShellHelperPath, $requestedScriptPath);

if (!function_exists('voncms_render_maintenance_page')) {
  /** Standalone page for file-based maintenance mode. */
  function voncms_render_maintenance_page(): void
  {
    ?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
      <meta charset="UTF-8">
      <meta name="viewport" content="width=device-width, initial-scale=1.0">
      <title>Site Maintenance</title>
      <style>
        body {
          font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif;
          background: #f8fafc;
          color: #334155;
          display: flex;
          align-items: center;
          justify-content: center;
          height: 100vh;
          margin: 0;
        }

        .card {
          background: white;
          padding: 2.5rem;
          border-radius: 1rem;
          box-shadow: 0 10px 15px -3px rgba(0, 0, 0, 0.1);
          text-align: center;
          max-width: 450px;
          width: 90%;
        }

        h1 {
          color: #0f172a;
          margin: 0 0 1rem 0;
          font-size: 1.8rem;
        }

        p {
          margin: 0;
          line-height: 1.6;
        }

        .icon {
          font-size: 3rem;
          margin-bottom: 1rem;
        }
      </style>
    </head>

    <body>
      <div class="card">
        <div class="icon">&#128736;&#65039;</div>
        <h1>Under Maintenance</h1>
        <p>We are currently performing scheduled maintenance to improve our systems. We will be back shortly.</p>
      </div>
    </body>

    </html>
    <?php
  }
}

if (!function_exists('voncms_render_database_error_page')) {
  /** Generic outage page; never prints credentials or driver details. */
  function voncms_render_database_error_page(): void
  {
    ?>
      <!DOCTYPE html>
      <html lang="en">

      <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Database Error</title>
        <style>
          body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100vh;
            margin: 0;
            background: #f1f5f9;
          }

          .error-box {
            text-align: center;
            padding: 40px;
            background: white;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0, 0, 0, 0.1);
            max-width: 500px;
          }

          h1 {
            color: #dc2626;
            margin: 0 0 16px;
            font-size: 24px;
          }

          p {
            color: #64748b;
            margin: 0;
            line-height: 1.6;
          }
        </style>
      </head>

      <body>
        <div class="error-box">
          <h1>Error establishing a database connection</h1>
          <p>This either means that the database server is down, or the database credentials are incorrect.</p>
        </div>
      </body>

      </html>
<?php
  }
}

if (!function_exists('voncms_render_content_unavailable_page')) {
  /** Neutral page for a failed content lookup, which must not be reported as a missing URL. */
  function voncms_render_content_unavailable_page(): void
  {
    echo <<<'HTML'
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex, nofollow">
  <title>Temporarily unavailable</title>
</head>
<body>
  <h1>Temporarily unavailable</h1>
  <p>Please try again shortly.</p>
</body>
</html>
HTML;
  }
}

if (!function_exists('voncms_render_critical_shell_styles')) {
  /** First-paint colours and the boot loader. Keep aligned with index.html. */
  function voncms_render_critical_shell_styles(): void
  {
    ?>
  <style>
    /* Critical shell colours prevent a white first paint before bundled CSS loads. */
    html {
      background-color: #f8fafc;
      color-scheme: light;
    }

    body {
      background-color: #f8fafc;
      color: #1e293b;
    }

    html.dark {
      background-color: #181819;
      color-scheme: dark;
    }

    html.dark body {
      background-color: #181819;
      color: #f1f5f9;
    }

    html[data-public-theme-scheme],
    html[data-public-theme-scheme] body {
      background-color: var(--von-public-boot-bg);
      color: var(--von-public-boot-text);
    }
    html[data-public-theme-scheme='dark'] {
      color-scheme: dark;
    }
    html[data-public-theme-scheme='light'] {
      color-scheme: light;
    }

    /* Keep this boot-loader block aligned with index.html. */
    .voncms-boot-canvas {
      display: grid;
      min-height: 100vh;
      min-height: 100dvh;
      place-items: center;
      background: inherit;
    }

    .voncms-loader-spinner {
      width: 26px;
      height: 26px;
      border: 2px solid #d8dce2;
      border-top-color: #64748b;
      border-radius: 50%;
      animation: voncms-loader-spin 900ms linear infinite;
    }

    html.dark:not([data-public-theme-scheme='light']) .voncms-loader-spinner,
    html[data-public-theme-scheme='dark'] .voncms-loader-spinner {
      border-color: #34343a;
      border-top-color: #b4b4bd;
    }

    .voncms-boot-spinner {
      opacity: 0;
      animation:
        voncms-loader-spin 900ms linear infinite,
        voncms-loader-reveal 160ms 300ms ease-out forwards;
    }

    @keyframes voncms-loader-spin {
      to {
        transform: rotate(360deg);
      }
    }

    @keyframes voncms-loader-reveal {
      to {
        opacity: 0.74;
      }
    }

    @media (prefers-reduced-motion: reduce) {
      .voncms-loader-spinner {
        animation: none;
      }

      .voncms-boot-spinner {
        opacity: 0.74;
      }
    }

    ::-webkit-scrollbar {
      width: 8px;
      height: 8px;
    }

    ::-webkit-scrollbar-track {
      background: transparent;
    }

    ::-webkit-scrollbar-thumb {
      background: #cbd5e1;
      border-radius: 99px;
    }

    ::-webkit-scrollbar-thumb:hover {
      background: #94a3b8;
    }

    .dark ::-webkit-scrollbar-thumb {
      background: #475569;
    }

    body {
      font-family: 'Inter', sans-serif;
      scroll-behavior: smooth;
    }

    .prose img {
      border-radius: 0.75rem;
      box-shadow: 0 4px 6px -1px rgb(0 0 0 / 0.1);
    }
  </style>
<?php
  }
}

if (!function_exists('voncms_noscript_text')) {
  /** Stored titles and names can hold entities, so decode once before escaping. */
  function voncms_noscript_text(mixed $value): string
  {
    $text = is_scalar($value) ? trim((string) $value) : '';
    return htmlspecialchars(
      html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
      ENT_QUOTES | ENT_SUBSTITUTE,
      'UTF-8',
    );
  }
}

if (!function_exists('voncms_noscript_time')) {
  /** Site-time value in the same formats as src/utils/dateFormat.ts. */
  function voncms_noscript_time(mixed $value, string $dateFormat): string
  {
    $timestamp = is_string($value) && $value !== '' ? strtotime($value) : false;
    if ($timestamp === false) {
      return '';
    }
    $format = match ($dateFormat) {
      'month_day_year_short' => 'M j, Y',
      'day_month_year_long' => 'j F Y',
      'day_month_year_short' => 'j M Y',
      'day_month_year_numeric' => 'd/m/Y',
      'month_day_year_numeric' => 'm/d/Y',
      'iso' => 'Y-m-d',
      default => 'F j, Y',
    };
    return '<time datetime="' . date('c', $timestamp) . '">' . date($format, $timestamp) . '</time>';
  }
}

if (!function_exists('voncms_noscript_category_link')) {
  function voncms_noscript_category_link(mixed $category, string $basePath): string
  {
    $name = is_scalar($category)
      ? html_entity_decode(trim((string) $category), ENT_QUOTES | ENT_HTML5, 'UTF-8')
      : '';
    if ($name === '') {
      return '';
    }
    $href = rtrim($basePath, '/') . '/?' . voncms_build_public_page_query('', 1, $name);
    return '<a href="' .
      htmlspecialchars($href, ENT_QUOTES, 'UTF-8') .
      '">' .
      htmlspecialchars($name, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
      '</a>';
  }
}

if (!function_exists('voncms_render_noscript_byline')) {
  /**
   * Author, dates and category. The dates match datePublished and dateModified in the schema.
   *
   * @param array<string, mixed> $post Author-normalized row; a listing row can leave the author out.
   */
  function voncms_render_noscript_byline(array $post, string $basePath, string $dateFormat): string
  {
    $parts = [];
    $author = voncms_noscript_text($post['author_name'] ?? '');
    if ($author !== '') {
      $username = is_string($post['author_username'] ?? null) ? $post['author_username'] : '';
      $parts[] =
        'By ' .
        (!empty($post['author_has_profile']) && $username !== ''
          ? '<a href="' .
            htmlspecialchars(rtrim($basePath, '/'), ENT_QUOTES, 'UTF-8') .
            '/profile/' .
            rawurlencode($username) .
            '" rel="author">' .
            $author .
            '</a>'
          : $author);
    }

    $published = voncms_publication_value($post, 'post');
    $publishedTime = voncms_noscript_time($published, $dateFormat);
    if ($publishedTime !== '') {
      $parts[] = 'Published ' . $publishedTime;
      $updated = $post['updated_at'] ?? null;
      $updatedTime = voncms_noscript_time($updated, $dateFormat);
      if (
        $updatedTime !== '' &&
        date('Ymd', (int) strtotime((string) $updated)) >
          date('Ymd', (int) strtotime((string) $published))
      ) {
        $parts[] = 'Updated ' . $updatedTime;
      }
    }

    $category = voncms_noscript_category_link($post['category'] ?? null, $basePath);
    if ($category !== '') {
      $parts[] = $category;
    }
    return $parts === []
      ? ''
      : '<p class="voncms-noscript-meta">' . implode(' · ', $parts) . '</p>';
  }
}

if (!function_exists('voncms_render_noscript_item')) {
  /**
   * One article in a homepage, category, search or profile listing.
   *
   * @param array<string, mixed> $item Needs its site path in "url".
   */
  function voncms_render_noscript_item(array $item, string $basePath, string $dateFormat): string
  {
    $title = voncms_noscript_text($item['title'] ?? '');
    $image = voncms_noscript_safe_image_src($item['image_url'] ?? '', $basePath);
    $url = is_string($item['url'] ?? null) ? $item['url'] : '/';
    $excerpt = voncms_truncate_word_safe(
      voncms_extract_plaintext_for_noscript($item['excerpt'] ?? ''),
      200,
    );
    return '<article class="voncms-noscript-item">' .
      ($image === ''
        ? ''
        : '<img src="' .
          htmlspecialchars($image, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') .
          '" alt="' .
          $title .
          '">') .
      '<h2><a href="' .
      htmlspecialchars(rtrim($basePath, '/') . $url, ENT_QUOTES, 'UTF-8') .
      '">' .
      $title .
      '</a></h2>' .
      voncms_render_noscript_byline(
        array_diff_key($item, ['author_name' => true, 'updated_at' => true]),
        $basePath,
        $dateFormat,
      ) .
      ($excerpt === ''
        ? ''
        : '<p>' . htmlspecialchars($excerpt, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</p>') .
      '</article>';
  }
}

if (!function_exists('voncms_render_noscript_categories')) {
  /** Links from every reading view to the homepage and the categories that have articles. */
  function voncms_render_noscript_categories(mixed $categories, string $basePath): string
  {
    $links = '';
    foreach (array_slice(is_array($categories) ? $categories : [], 0, 50) as $category) {
      $links .= voncms_noscript_category_link($category, $basePath);
    }
    if ($links === '') {
      return '';
    }
    return '<nav class="voncms-noscript-categories" aria-label="Categories"><a href="' .
      htmlspecialchars(rtrim($basePath, '/') . '/', ENT_QUOTES, 'UTF-8') .
      '">Home</a>' .
      $links .
      '</nav>';
  }
}

if (!function_exists('voncms_render_noscript_profile')) {
  /**
   * Public profile from the fields of voncms_resolve_public_profile() only.
   *
   * @param array<string, mixed> $profileUser
   * @param array<int, array<string, mixed>> $posts
   */
  function voncms_render_noscript_profile(
    array $profileUser,
    array $posts,
    string $basePath,
    string $dateFormat,
  ): void {
    $name =
      voncms_noscript_text($profileUser['display_name'] ?? '') ?:
      voncms_noscript_text($profileUser['username'] ?? '');
    $avatar = voncms_noscript_safe_image_src($profileUser['avatar'] ?? '', $basePath);
    $bio = voncms_extract_plaintext_for_noscript($profileUser['bio'] ?? '');
    ?>
        <header class="voncms-noscript-header">
          <a class="voncms-noscript-home" href="<?php echo htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8'); ?>">Back to Home</a>
          <?php if ($avatar !== ''): ?>
            <img class="voncms-noscript-avatar" src="<?php echo htmlspecialchars($avatar, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo $name; ?>">
          <?php endif; ?>
          <h1><?php echo $name; ?></h1>
          <?php if ($bio !== ''): ?>
            <p><?php echo nl2br(htmlspecialchars($bio, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')); ?></p>
          <?php endif; ?>
        </header>
        <?php if ($posts !== []): ?>
          <main class="voncms-noscript-list" aria-label="Latest articles">
            <?php foreach ($posts as $post) {
              echo voncms_render_noscript_item($post, $basePath, $dateFormat);
            } ?>
          </main>
        <?php endif; ?>
    <?php
  }
}

if (!function_exists('voncms_render_noscript_script_required')) {
  /** Sign-in, installer and dashboard run in the browser; say so instead of a blank page. */
  function voncms_render_noscript_script_required(string $basePath, string $path): void
  {
    $isInstaller = strtolower(trim($path, '/')) === 'install'; ?>
      <main class="voncms-noscript-notice">
        <h1>JavaScript is off</h1>
        <p>Turn on JavaScript in your browser settings, then reload this page <?php echo $isInstaller
          ? 'to install VonCMS.'
          : 'to sign in.'; ?></p>
        <?php if (!$isInstaller): ?>
          <a href="<?php echo htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8'); ?>">Back to Home</a>
        <?php endif; ?>
      </main>
    <?php
  }
}

if (!function_exists('voncms_render_noscript_not_found')) {
  function voncms_render_noscript_not_found(string $basePath): void
  {
    ?>
        <header class="voncms-noscript-header">
          <a class="voncms-noscript-home" href="<?php echo htmlspecialchars($basePath, ENT_QUOTES, 'UTF-8'); ?>">Back to Home</a>
          <h1>Page not found</h1>
          <p>The page you are looking for does not exist or has been moved.</p>
        </header>
    <?php
  }
}
